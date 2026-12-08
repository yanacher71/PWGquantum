<?php
declare(strict_types=1);

function pwg_rfq_options(): array {
    return [
        'geometry' => ['0047'=>'0047 · Round','0047E'=>'0047E · Elliptical'],
        'material' => ['STD'=>'CuNi30','CN23'=>'CuNi23','CN10'=>'CuNi10','BE'=>'CuBe','PB'=>'Phosphor bronze'],
        'connector' => ['SMAM'=>'SMA male (SMAM)','SMPM'=>'SMPM','WSMP'=>'WSMP','NONE'=>'None / unterminated'],
        'feature' => ['NM'=>'Non-Magnetic (NM)','LN'=>'Low-Noise (LN)','PS'=>'Improved Phase Stability (PS, in development)'],
        'metal' => ['AG'=>'Silver (Ag)','AU'=>'Gold (Au)','PD'=>'Palladium (Pd)'],
    ];
}

function pwg_rfq_lines(string $json): array {
    $rows = json_decode($json, true, 8);
    if (!is_array($rows) || !array_is_list($rows) || count($rows) < 1 || count($rows) > 30) {
        throw new InvalidArgumentException('Add between 1 and 30 cable configurations.');
    }
    $options = pwg_rfq_options(); $clean = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new InvalidArgumentException('Check your cable list.');
        $line = [];
        foreach (['geometry'=>'geometry','inner'=>'material','outer'=>'material','end_a'=>'connector','end_b'=>'connector'] as $field=>$set) {
            $value = $row[$field] ?? null;
            if (!is_string($value) || !isset($options[$set][$value])) throw new InvalidArgumentException('Select the cable materials and connectors for each row.');
            $line[$field] = $value;
        }
        foreach (['length'=>9999,'quantity'=>99999] as $field=>$max) {
            $n = filter_var($row[$field] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>$max]]);
            if ($n === false) throw new InvalidArgumentException('Enter a positive whole-number length and quantity for each cable.');
            $line[$field] = $n;
        }
        $features = $row['features'] ?? null;
        if (!is_array($features) || !array_is_list($features) || count($features) > 3) throw new InvalidArgumentException('Check the construction options.');
        $line['features'] = [];
        foreach ($features as $feature) {
            if (!is_string($feature) || !isset($options['feature'][$feature])) throw new InvalidArgumentException('Check the construction options.');
            $line['features'][$feature] = $feature;
        }
        $line['features'] = array_values(array_intersect_key($options['feature'], $line['features']));
        $coatings = $row['plating'] ?? null;
        if (!is_array($coatings) || !array_is_list($coatings) || count($coatings) > 6) throw new InvalidArgumentException('You can specify up to six plating layers per configuration.');
        $line['plating'] = [];
        foreach ($coatings as $layer) {
            $metal = is_array($layer) ? ($layer['metal'] ?? null) : null;
            $thickness = is_array($layer) ? ($layer['thickness'] ?? null) : null;
            if (!is_string($metal) || !isset($options['metal'][$metal]) || !is_string($thickness)
                || !preg_match('/\A\d{1,3}(?:\.\d{1,3})?\z/D', $thickness) || (float)$thickness < 0.001) {
                throw new InvalidArgumentException('Enter a plating thickness from 0.001 to 999.999 µm for each layer.');
            }
            $line['plating'][] = $options['metal'][$metal] . ' ' . $thickness . ' µm';
        }
        $a = $line['end_a']; $b = $line['end_b'];
        $term = $a !== $b ? 'MIXED' : ($a === 'NONE' ? 'RAW' : $a);
        // This is a quote reference, not a promise of availability or a final part number.
        $line['base'] = 'PWG-C1-' . $line['geometry'] . '-' . $term . '-' . str_pad((string)$line['length'], 4, '0', STR_PAD_LEFT);
        $clean[] = $line;
    }
    return $clean;
}

function pwg_rfq_summary(array $rfq): string {
    $opts = pwg_rfq_options();
    $lines = json_decode($rfq['items'], true, 8, JSON_THROW_ON_ERROR);
    $body = "Request: {$rfq['subject']}\nCustomer: {$rfq['contact']}\nOrganization: {$rfq['company']}\nEmail: {$rfq['email']}\nRequested delivery: " . ($rfq['needed_by'] ?: 'Not specified') . "\n\n";
    $body .= "Line\tQty\tBase reference\tGeometry\tLength (mm)\tEnd A\tEnd B\tInner\tOuter\tOptions\tInner plating (from base outward)\n";
    foreach ($lines as $index=>$line) {
        $body .= implode("\t", [$index+1,$line['quantity'],$line['base'],$opts['geometry'][$line['geometry']],$line['length'],$opts['connector'][$line['end_a']],$opts['connector'][$line['end_b']],$opts['material'][$line['inner']],$opts['material'][$line['outer']],implode(', ', $line['features']),implode(' → ', $line['plating'])]) . "\n";
    }
    return $body . ($rfq['notes'] === '' ? '' : "\nNotes:\n" . $rfq['notes'] . "\n");
}

function pwg_rfq_mail(array $ctx, string $to, string $subject, string $body): bool {
    $config = $ctx['config'];
    $from = $config['rfq_from'] ?? 'info@pwgquantum.com';
    foreach ([$from,$to] as $email) {
        if (!is_string($email) || preg_match('/[\r\n,<>]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    }
    if ($ctx['test']) {
        $outbox = $config['rfq_test_outbox'] ?? null;
        if (!is_string($outbox)) return false;
        return file_put_contents($outbox, json_encode(compact('to','subject','body'), JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX) !== false;
    }
    return function_exists('mail') && mail($to, $subject, $body, [
        'From'=>$from,'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding'=>'8bit',
    ]);
}

function pwg_rfq_finalize(array $ctx, array $rfq): void {
    $db = $ctx['db']; $ticketId = null;
    $body = pwg_rfq_summary($rfq);
    $db->beginTransaction();
    try {
        $changed = pwg_portal_query($db, "UPDATE pwg_portal_rfq SET received_at=?,token_hash=NULL WHERE id=? AND received_at IS NULL", [pwg_portal_now(),$rfq['id']])->rowCount();
        if (!$changed) throw new InvalidArgumentException('This request was already submitted.');
        $owner = $rfq['customer_id'];
        // A public email verification never links a request to an existing account.
        if ($owner && pwg_portal_one($db, "SELECT id FROM pwg_portal_customers WHERE id=? AND status='approved'", [$owner])) {
            $ticketId = pwg_portal_id();
            pwg_portal_query($db, "INSERT INTO pwg_portal_tickets (id,customer_id,subject,status,created_at,updated_at)
                VALUES (?,?,?,'open',?,?)", [$ticketId,$owner,'Quote request: ' . $rfq['subject'],pwg_portal_now(),pwg_portal_now()]);
            pwg_portal_query($db, 'INSERT INTO pwg_portal_messages (id,ticket_id,author,body,created_at) VALUES (?,?,?,?,?)', [pwg_portal_id(),$ticketId,$owner,$body,pwg_portal_now()]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $sent = false;
    try {
        $sent = pwg_rfq_mail($ctx, $ctx['config']['rfq_recipient'] ?? 'info@pwgquantum.com',
            'PWG quote request ' . strtoupper(substr($rfq['id'], 0, 10)), $body);
    } catch (Throwable $e) { error_log('PWG RFQ: team notification failed.'); }
    pwg_portal_query($db, 'UPDATE pwg_portal_rfq SET notified=? WHERE id=?', [$sent ? 1 : 0,$rfq['id']]);
    pwg_portal_flash('Quote request received by PWG. This does not place an order.');
    if ($ticketId && ($ctx['customer']['id'] ?? '') === $rfq['customer_id']) pwg_portal_redirect('ticket', ['id'=>$ticketId]);
    pwg_portal_redirect('quote-configurator');
}

function pwg_rfq_action(array $ctx, string $action): void {
    $db = $ctx['db'];
    if ($action === 'rfq_confirm') {
        $token = pwg_portal_input('token', 64);
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) throw new InvalidArgumentException('This verification link is invalid or expired.');
        $rfq = pwg_portal_one($db, 'SELECT * FROM pwg_portal_rfq WHERE token_hash=? AND expires_at>? AND received_at IS NULL', [hash('sha256',$token),time()]);
        if (!$rfq) throw new InvalidArgumentException('This verification link is invalid, expired, or already used.');
        pwg_rfq_finalize($ctx, $rfq);
    }
    $subject = pwg_portal_input('subject', 160);
    $user = $ctx['customer'];
    $approved = ($user['status'] ?? '') === 'approved' ? $user : null;
    $contact = $approved ? $approved['name'] : pwg_portal_input('contact', 160);
    $company = $approved ? $approved['company'] : pwg_portal_input('company', 200);
    foreach ([$subject,$contact,$company] as $text) {
        if (preg_match('/[\r\n\t]/', $text)) throw new InvalidArgumentException('Use one line for the title, name and organization.');
    }
    $email = strtolower($approved ? $approved['email'] : pwg_portal_input('email', 254));
    if (preg_match('/[\r\n,<>]/', $email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
    $items = json_encode(pwg_rfq_lines(pwg_portal_input('items', 25000)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $notes = pwg_portal_input('notes', 2500, false); $needed = pwg_portal_input('needed_by', 10, false);
    if ($needed !== '') {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $needed);
        if (!$date || $date->format('Y-m-d') !== $needed) throw new InvalidArgumentException('Enter a valid requested delivery date.');
    }
    $trusted = $approved !== null;
    pwg_portal_rate($db, 'rfq:ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 8);
    if (!$trusted) {
        pwg_portal_rate($db, 'rfq:verify:' . $email, 2);
        pwg_portal_rate($db, 'rfq:verify:global', 6);
    }
    $db->prepare('DELETE FROM pwg_portal_rfq WHERE received_at IS NULL AND expires_at<?')->execute([time()]);
    $token = $trusted ? null : bin2hex(random_bytes(32)); $id = pwg_portal_id();
    pwg_portal_query($db, 'INSERT INTO pwg_portal_rfq (id,customer_id,subject,contact,company,email,items,notes,needed_by,token_hash,expires_at,created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$id,$approved['id'] ?? null,$subject,$contact,$company,$email,$items,$notes,$needed,$token ? hash('sha256',$token) : null,time()+3600,pwg_portal_now()]);
    if ($trusted) {
        $rfq = pwg_portal_one($db, 'SELECT * FROM pwg_portal_rfq WHERE id=?', [$id]);
        pwg_rfq_finalize($ctx, $rfq);
    }
    $url = 'https://pwgquantum.com' . pwg_portal_url('quote-verify',['token'=>$token]);
    if (!pwg_rfq_mail($ctx, $email, 'Verify your PWG Quantum quote request',
        "Confirm your email and send your quote request to PWG:\n\n" . $url . "\n\nThis link expires in one hour. If you didn't request a quote, ignore this email.")) {
        pwg_portal_query($db, 'DELETE FROM pwg_portal_rfq WHERE id=? AND received_at IS NULL', [$id]);
        throw new InvalidArgumentException('Verification email could not be sent. Please try again later or contact info@pwgquantum.com.');
    }
    pwg_portal_flash('Check your email for a verification link. PWG will receive your request after you confirm.');
    pwg_portal_redirect('quote-configurator');
}

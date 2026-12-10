<?php
declare(strict_types=1);
function ph(mixed $value): string { return pwg_portal_h($value); }
function posted(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }
function pu(string $page, array $params = []): string { return ph(pwg_portal_url($page, $params)); }
function pf(string $action): void {
    echo '<input type="hidden" name="csrf" value="' . ph($_SESSION['pwg_portal_csrf']) . '"><input type="hidden" name="action" value="' . ph($action) . '">';
}
function badge(string $status): string { return '<span class="badge badge-' . ph($status) . '">' . ph(ucfirst(str_replace('_', ' ', $status))) . '</span>'; }
function empty_panel(string $title, string $text): void { echo '<div class="empty"><h2>' . ph($title) . '</h2><p>' . ph($text) . '</p></div>'; }
function quote_validity(?string $until): string {
    if (!$until) return badge('awaiting_quote');
    $today = (new DateTimeImmutable('today', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    return badge($until < $today ? 'expired' : 'valid');
}
function quote_date(?string $until): string {
    if (!$until) return '—';
    return '<time datetime="' . ph($until) . '">' . ph((new DateTimeImmutable($until))->format('M j, Y')) . '</time>';
}
function customer_select(array $customers, string $selected = ''): void {
    echo '<label>Customer<select name="customer_id" required data-customer-select><option value="">Select a customer</option>';
    foreach ($customers as $customer) echo '<option value="' . ph($customer['id']) . '"' . ($selected === $customer['id'] ? ' selected' : '') . '>' . ph($customer['name'] . ' · ' . $customer['company'] . ' · ' . $customer['email']) . '</option>';
    echo '</select></label>';
}
function order_select(array $orders, string $selected = ''): void {
    echo '<label>Order (optional)<select name="order_id" data-order-select><option value="">No order selected</option>';
    foreach ($orders as $order) echo '<option value="' . ph($order['id']) . '" data-customer="' . ph($order['customer_id']) . '"' . ($selected === $order['id'] ? ' selected' : '') . '>' . ph($order['order_number']) . '</option>';
    echo '</select></label>';
}
function cable_link(array $row): string {
    $token = $row['public_token'] ?? '';
    if (!is_string($token) || !preg_match('/\A[a-f0-9]{32}\z/D', $token)) return '<span class="muted">Record link pending</span>';
    return '<a class="button primary small" href="/c/' . ph($token) . '">View Cable</a>';
}
function cable_table(array $rows): void {
    if (!$rows) { empty_panel('No cables assigned yet', 'Ask PWG to add your cable using its serial number.'); return; }
    echo '<div class="table-wrap"><table><thead><tr><th>Serial number</th><th>Model</th><th>Length</th><th>Status</th><th>Record & measurements</th></tr></thead><tbody>';
    foreach ($rows as $row) echo '<tr><td class="mono">' . ph($row['serial_number']) . '</td><td>' . ph($row['model_number']) . '</td><td>' . ($row['length_mm'] === null ? '—' : ph($row['length_mm']) . ' mm') . '</td><td>' . badge((string)$row['status']) . '</td><td>' . cable_link($row) . '</td></tr>';
    echo '</tbody></table></div>';
}
function customer_cables_for_view(PDO $db, string $owner, ?string $order = null): ?array {
    try { return pwg_portal_cables($db, $owner, $order); }
    catch (PDOException $e) {
        error_log('PWG portal assigned cables: ' . $e->getMessage());
        return null;
    }
}
function customer_cables_table(?array $rows, ?int $limit = null): void {
    if ($rows === null) {
        echo '<p class="notice error" role="alert">Cable records are temporarily unavailable. Refresh to try again.</p>';
        return;
    }
    cable_table($limit === null ? $rows : array_slice($rows, 0, $limit));
}
function document_table(array $rows): void {
    if (!$rows) { empty_panel('No documents yet', 'Invoices, order acknowledgments, specifications, and other PDFs shared with you will appear here.'); return; }
    echo '<div class="table-wrap"><table><thead><tr><th>Document</th><th>Category</th><th>Order</th><th>Added (UTC)</th><th></th></tr></thead><tbody>';
    foreach ($rows as $row) echo '<tr><td><strong>' . ph($row['title']) . '</strong><span class="cell-note">PDF · ' . ph(round((int)$row['size_bytes'] / 1024)) . ' KB</span></td><td>' . ph($row['category']) . '</td><td>' . ph($row['order_number'] ?? '—') . '</td><td>' . ph(substr($row['created_at'], 0, 10)) . '</td><td><a class="text-link" href="' . pu('download', ['id' => $row['id']]) . '">Download PDF</a></td></tr>';
    echo '</tbody></table></div>';
}
$titles = ['login' => 'Welcome back', 'register' => 'Request customer access', 'admin-login' => 'Staff sign-in', 'help' => 'Account help', 'reset' => 'Set a new password', 'pending' => 'Your access request', 'dashboard' => 'Your workspace', 'orders' => 'Orders', 'quote-request' => 'Request a quote', 'quote-history' => 'Your quote requests', 'quote-configurator' => 'Configure cables for a quote', 'quote-verify' => 'Verify your email', 'admin-rfq' => 'Quote requests', 'order' => 'Order details', 'cables' => 'Your cables', 'documents' => 'Documents', 'support' => 'Support', 'ticket' => 'Support request', 'account' => 'Your account', 'admin-organizations' => 'Organizations & workspaces', 'admin' => 'Customer access', 'admin-orders' => 'Manage orders', 'admin-cables' => 'Assign cables', 'admin-documents' => 'Share documents', 'admin-support' => 'Customer support'];
$title = $titles[$page] ?? 'Page not found';
if (!isset($titles[$page])) http_response_code(404);
$guestQuote = in_array($page, ['quote-configurator','quote-verify'], true) && !($ctx['customer'] || $ctx['admin']);
$authPage = $guestQuote || in_array($page, ['login', 'register', 'admin-login', 'help', 'reset'], true);
$customers = $ctx['admin'] ? pwg_portal_query($db, "SELECT id,name,email,company,status FROM pwg_portal_customers WHERE status='approved' ORDER BY company,name")->fetchAll() : [];
$allOrders = $ctx['admin'] ? pwg_portal_query($db, 'SELECT id,customer_id,order_number FROM pwg_portal_orders ORDER BY created_at DESC')->fetchAll() : [];
$owner = $ctx['customer']['id'] ?? '';
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title><?=ph($title)?> | PWG Customer Portal</title><link rel="icon" href="/favicon.ico"><link rel="stylesheet" href="/portal/assets/portal.css?v=8"><script src="/portal/assets/portal.js?v=2" defer></script><?php if(in_array($page,['quote-request','quote-configurator'],true)): ?><script src="/portal/assets/rfq.js?v=1" defer></script><?php endif; ?><?php if($page === 'cables'): ?><script src="/portal/assets/vendor/jsqr-1.4.0.js" defer></script><script src="/portal/assets/cable-scan.js?v=1" defer></script><?php endif; ?></head>
<body class="<?=$authPage ? 'auth-body' : 'workspace-body'?>">
<?php if ($authPage): ?>
<header class="auth-header"><a class="brand" href="/"><img src="/logo.gif" alt="" width="36" height="36"><span>PWG Quantum<small>Customer Portal</small></span></a><a href="/">Main website</a></header>
<main class="auth-layout<?=$guestQuote?' rfq-guest':''?>"><?php if(!$guestQuote): ?><section class="auth-intro"><p class="eyebrow">PRECISION. CONNECTED.</p><h1>Your hardware.<br>Your records.<br>One place.</h1><p>Access your orders, cable records, measurement data, and documentation. Stay connected with the team that builds your interconnects.</p><div class="intro-rule"></div><p class="intro-foot">PWG Quantum · Phononic Waveguides</p></section><?php endif; ?>
<section class="<?=$guestQuote?'rfq-guest-card':'auth-card'?>" aria-labelledby="page-title"><p class="eyebrow">PWG CUSTOMER PORTAL</p><h2 id="page-title"><?=ph($title)?></h2>
<?php else: ?>
<aside class="sidebar"><a class="brand" href="<?=$ctx['admin'] ? pu('admin') : pu('dashboard')?>"><img src="/logo.gif" alt="" width="36" height="36"><span>PWG Quantum<small><?=$ctx['admin'] ? 'Staff workspace' : 'Customer Portal'?></small></span></a>
<nav class="portal-nav" aria-label="Portal navigation">
<?php $nav = $ctx['admin'] ? ['admin-organizations'=>'Organizations','admin'=>'Customers','admin-orders'=>'Orders','admin-cables'=>'Cable assignments','admin-documents'=>'Documents','admin-support'=>'Support','admin-rfq'=>'Quote requests'] : ['dashboard'=>'Overview','orders'=>'Orders','cables'=>'Cables & measurements','documents'=>'Documents','support'=>'Support','account'=>'Account']; ?>
<?php foreach ($nav as $target=>$label): ?><a href="<?=pu($target)?>" <?=$page===$target?'aria-current="page"':''?>><?=ph($label)?></a><?php endforeach; ?>
<?php if ($ctx['admin']): ?><a href="/admin/cables.php">Cable Admin</a><a href="/admin/batches.php">Batch Admin</a><?php endif; ?>
</nav><div class="sidebar-bottom"><a href="/">Main website</a><form method="post"><?php pf('logout'); ?><button class="sidebar-logout" type="submit">Sign out</button></form></div></aside>
<main class="workspace"><header class="workspace-header"><div><p class="eyebrow"><?=$ctx['admin']?'PWG STAFF WORKSPACE':'CUSTOMER PORTAL'?></p><h1><?=ph($title)?></h1></div><div class="identity"><?=ph($ctx['admin'] ? 'PWG staff' : ($ctx['customer']['name'] ?? ''))?><span><?=ph($ctx['admin'] ? 'Customer management' : ($ctx['customer']['company'] ?? ''))?></span></div></header>
<?php endif; ?>
<?php if ($flash): ?><div class="notice success" role="status"><?=ph($flash)?></div><?php endif; ?>
<?php if ($error): ?><div class="notice error" role="alert"><?=ph($error)?></div><?php endif; ?>
<?php if ($page === 'login'): ?>
<p class="muted">Sign in to view your assigned cables, share cable serial numbers, download cable test PDFs, and request and track quotes.</p><form method="post" class="stack"><?php pf('login'); ?><label>Email address<input type="email" name="email" autocomplete="username" required maxlength="254"></label><label>Password<input type="password" name="password" autocomplete="current-password" required maxlength="72"></label><button class="button primary" type="submit">Sign in</button></form><div class="auth-links"><a href="<?=pu('help')?>">Forgot your password?</a><span>New to the portal? <a href="<?=pu('register')?>">Request access</a></span></div><p class="staff-link"><a href="<?=pu('admin-login')?>">PWG staff sign-in</a></p>
<?php elseif ($page === 'register'): ?>
<p class="muted">Create an account. PWG reviews and approves access before sharing customer records.</p><form method="post" class="stack"><?php pf('register'); ?><label>Full name<input name="name" autocomplete="name" required maxlength="160"></label><label>Company or institution<input name="company" autocomplete="organization" required maxlength="200"></label><label>Work email<input type="email" name="email" autocomplete="username" required maxlength="254"></label><label>Password<input type="password" name="password" autocomplete="new-password" required minlength="12" maxlength="72"><span class="field-help">Use at least 12 characters.</span></label><label>Confirm password<input type="password" name="password_confirm" autocomplete="new-password" required minlength="12" maxlength="72"></label><button class="button primary" type="submit">Request access</button></form><p class="staff-link">Already registered? <a href="<?=pu('login')?>">Sign in</a></p>
<?php elseif ($page === 'admin-login'): ?>
<p class="muted">Use your existing PWG Cable Admin password.</p><form method="post" class="stack"><?php pf('admin_login'); ?><label>Staff password<input type="password" name="password" autocomplete="current-password" required></label><button class="button primary" type="submit">Open staff workspace</button></form><p class="staff-link"><a href="<?=pu('login')?>">Customer sign-in</a></p>
<?php elseif ($page === 'help'): ?>
<p>For password recovery or help accessing your account, contact PWG from your registered email address.</p><a class="button primary" href="mailto:info@pwgquantum.com?subject=Customer%20Portal%20Account%20Help">Email PWG support</a><p class="muted">PWG can provide a secure, single-use recovery link. Support requests submitted inside the portal are also reviewed by the team.</p><p><a href="<?=pu('login')?>">Return to sign-in</a></p>
<?php elseif ($page === 'reset'): ?>
<?php $resetToken = is_string($_GET['token'] ?? null) ? $_GET['token'] : ''; ?>
<p class="muted">Recovery links expire after one hour and can be used once.</p><form method="post" class="stack"><?php pf('reset_password'); ?><input type="hidden" name="token" value="<?=ph($resetToken)?>"><label>New password<input type="password" name="password" autocomplete="new-password" required minlength="12" maxlength="72"></label><label>Confirm password<input type="password" name="password_confirm" autocomplete="new-password" required minlength="12" maxlength="72"></label><button class="button primary" type="submit">Set password</button></form>
<?php elseif ($page === 'pending'): ?>
<section class="panel pending-panel"><span class="badge badge-pending">Awaiting approval</span><h2>Thank you, <?=ph($ctx['customer']['name'])?>.</h2><p>Your account is registered. PWG will review your request before enabling access to customer records.</p><p>If you are expecting access to an existing order, email <a href="mailto:info@pwgquantum.com">info@pwgquantum.com</a> with its purchase order number.</p><a class="button secondary" href="<?=pu('pending')?>">Check access status</a></section>
<?php elseif ($page === 'dashboard'): ?>
<p class="page-intro">Welcome, <?=ph($ctx['customer']['name'])?>. Here is the hardware and documentation shared with your account.</p>
<?php $customerCables = customer_cables_for_view($db, $owner); ?>
<div class="stats">
<?php foreach (['orders'=>['Orders','orders'],'assignments'=>['Cables','cables'],'documents'=>['Documents','documents'],'tickets'=>['Support requests','support']] as $table=>[$label,$destination]):
    $count=$table==='assignments' ? ($customerCables === null ? '—' : count($customerCables)) : (int)pwg_portal_query($db,'SELECT COUNT(*) FROM pwg_portal_'.$table.' WHERE customer_id=?',[$owner])->fetchColumn(); ?>
<a class="stat" href="<?=pu($destination)?>"><span><?=ph($label)?></span><strong><?=$count?></strong><span class="stat-arrow" aria-hidden="true">→</span></a>
<?php endforeach; ?>
</div>
<section class="panel"><div class="section-heading"><h2>Your cables</h2><a href="<?=pu('cables')?>#request-cable">Register a Cable</a></div><?php customer_cables_table($customerCables, 5); ?><?php if(count($customerCables ?? [])>5): ?><p><a href="<?=pu('cables')?>">View all cables</a></p><?php endif; ?></section>
<section class="panel"><div class="section-heading"><h2>Recent orders</h2><a href="<?=pu('orders')?>">All orders</a></div><?php $rows=pwg_portal_query($db,'SELECT * FROM pwg_portal_orders WHERE customer_id=? ORDER BY created_at DESC LIMIT 5',[$owner])->fetchAll(); if (!$rows): empty_panel('Your orders will appear here','PWG will connect your orders to this account.'); else: ?><div class="order-list"><?php foreach($rows as $row): ?><a class="order-row" href="<?=pu('order',['id'=>$row['id']])?>"><div><strong><?=ph($row['order_number'])?></strong><span>Customer PO: <?=ph($row['customer_po']?:'—')?></span></div><?=badge($row['status'])?></a><?php endforeach; ?></div><?php endif; ?></section>
<div class="quick-grid"><a class="quick-card" href="<?=pu('cables')?>"><h2>Cable records & measurements</h2><p>Find your serial numbers, specifications, reports, and available measurement data.</p></a><a class="quick-card" href="<?=pu('support')?>"><h2>Talk to PWG</h2><p>Ask a technical question or follow up on an order.</p></a></div>
<?php elseif (in_array($page,['orders','quote-history'],true)): if ($page === 'orders'): $rows=pwg_portal_query($db,'SELECT * FROM pwg_portal_orders WHERE customer_id=? ORDER BY created_at DESC',[$owner])->fetchAll(); ?>
<section class="panel"><div class="section-heading"><h2>Need pricing for a new order?</h2><a class="button primary" href="<?=pu('quote-request')?>">Request a quote</a></div><p class="muted">Send your specifications and quantities to PWG right here in the portal.</p></section>
<section class="panel"><?php if (!$rows): empty_panel('No orders assigned yet','PWG will connect your orders to this account.'); else: ?><div class="table-wrap"><table><thead><tr><th>Order</th><th>Customer PO</th><th>Status</th><th>Total</th><th>Estimated shipment</th></tr></thead><tbody><?php foreach($rows as $row): ?><tr><td><a href="<?=pu('order',['id'=>$row['id']])?>"><?=ph($row['order_number'])?></a></td><td><?=ph($row['customer_po']?:'—')?></td><td><?=badge($row['status'])?></td><td><?=$row['total']===null?'—':ph($row['currency'].' '.number_format((float)$row['total'],2))?></td><td><?=ph($row['estimated_ship_date']?:'Not scheduled')?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php else: ?>
<p class="page-intro">Track your quote requests and see how long each issued quote is valid. Dates use Pacific Time.</p>
<?php endif;
$history = $page === 'quote-history';
$perPage = $history ? 30 : 5;
$pageNum = $history ? (filter_var($_GET['qpage'] ?? '1',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]) ?: 1) : 1;
$offset = ($pageNum - 1) * $perPage;
$quoteRequests = pwg_portal_query($db, "SELECT t.id,t.subject,t.created_at,q.quote_number,q.valid_until
    FROM pwg_portal_tickets t LEFT JOIN pwg_portal_quote_terms q ON q.ticket_id=t.id
    WHERE t.customer_id=? AND t.subject LIKE ? ORDER BY t.created_at DESC,t.id DESC LIMIT " . ($perPage+1) . " OFFSET " . $offset,
    [$owner,'Quote request: %'])->fetchAll();
$hasMore = count($quoteRequests)>$perPage;
?>
<section class="panel"><div class="section-heading"><h2><?=$history?'Quote history':'Your quote requests'?></h2>
<a href="<?=pu($history?'quote-request':'quote-history')?>"><?=$history?'Request a quote':'View all quote requests'?></a></div>
<?php if(!$quoteRequests): empty_panel('No quote requests here','Your requests and issued quote dates will appear here.'); else: ?>
<div class="table-wrap"><table><thead><tr><th scope="col">Request</th><th scope="col">Quote number</th><th scope="col">Status</th><th scope="col">Valid through</th></tr></thead><tbody>
<?php foreach(array_slice($quoteRequests,0,$perPage) as $quoteRequest): ?>
<tr><td><a href="<?=pu('ticket',['id'=>$quoteRequest['id']])?>"><?=ph($quoteRequest['subject'])?></a><span class="cell-note">Requested <?=ph(substr($quoteRequest['created_at'],0,10))?></span></td>
<td><?=ph($quoteRequest['quote_number'] ?: '—')?></td><td><?=quote_validity($quoteRequest['valid_until'])?></td><td><?=quote_date($quoteRequest['valid_until'])?></td></tr>
<?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php if($history && ($pageNum>1 || $hasMore)): ?><p>
<?php if($pageNum>1): ?><a class="button secondary" href="<?=pu('quote-history',['qpage'=>$pageNum-1])?>">Previous page</a><?php endif; ?>
<?php if($hasMore): ?><a class="button secondary" href="<?=pu('quote-history',['qpage'=>$pageNum+1])?>">Next page</a><?php endif; ?>
</p><?php endif; ?></section>
<?php elseif (in_array($page,['quote-request','quote-configurator','quote-verify','admin-rfq'],true)): require __DIR__ . '/customer-rfq-view.php'; ?>
<?php elseif ($page === 'order'): $row=$selectedRecord; if(!$row): empty_panel('Order not found','This order is not available to your account.'); else: ?>
<section class="panel"><div class="section-heading"><h2><?=ph($row['order_number'])?></h2><?=badge($row['status'])?></div><dl class="detail-grid"><div><dt>Customer PO</dt><dd><?=ph($row['customer_po']?:'—')?></dd></div><div><dt>Total</dt><dd><?=$row['total']===null?'—':ph($row['currency'].' '.number_format((float)$row['total'],2))?></dd></div><div><dt>Estimated shipment</dt><dd><?=ph($row['estimated_ship_date']?:'Not scheduled')?></dd></div></dl><?php if($row['tracking_url']): ?><a class="button secondary" href="<?=ph($row['tracking_url'])?>" target="_blank" rel="noopener noreferrer">Track shipment</a><?php endif; ?><?php if($row['notes']): ?><p class="preserve-lines"><?=ph($row['notes'])?></p><?php endif; ?></section>
<section class="panel"><h2>Cables in this order</h2><?php customer_cables_table(customer_cables_for_view($db,$owner,$row['id'])); ?></section><section class="panel"><h2>Order documents</h2><?php document_table(pwg_portal_query($db,'SELECT d.*,o.order_number FROM pwg_portal_documents d LEFT JOIN pwg_portal_orders o ON o.id=d.order_id WHERE d.order_id=? AND d.customer_id=? ORDER BY d.created_at DESC',[$row['id'],$owner])->fetchAll()); ?></section>
<?php endif; elseif ($page === 'cables'): $cablesForPage = customer_cables_for_view($db,$owner); ?>
<p class="page-intro">Cable records include specifications, available reports, and measurements. The QR labels on your hardware open the corresponding cable record.</p>
<section class="panel"><h2>Assigned cables</h2><label class="search-label">Find a serial number<input type="search" placeholder="Search your cables" data-table-search></label><?php customer_cables_table($cablesForPage); ?></section>
<section class="panel" id="request-cable"><h2>Register a Cable</h2><p class="muted">Already have a PWG cable? Scan its QR code or enter the printed serial number. PWG reviews the request before the cable appears in your account.</p>
<form method="post" class="form-grid" id="cable-request-form">
<?php pf('cable_request'); ?>
<input type="hidden" name="cable_qr" value="">
<label>Cable serial number<input name="serial_number" required maxlength="32" pattern="[A-Za-z0-9_\-]+" autocapitalize="characters" spellcheck="false"></label>
<div class="full-width cable-register-actions">
<button class="button primary" type="submit" id="cable-request-submit">Register a Cable</button>
<button class="button secondary" type="button" id="cable-scan-toggle" aria-controls="cable-scanner" aria-expanded="false" hidden>Scan QR Code</button>
<a class="button secondary" href="<?=pu('quote-request')?>">Request a Quote for Another Cable</a>
</div>
<div class="full-width cable-scanner" id="cable-scanner" hidden>
<video id="cable-scan-video" playsinline muted hidden aria-label="Camera preview for QR scanning"></video>
<div class="cable-register-actions">
<button class="button secondary" type="button" id="cable-scan-camera">Start Camera</button>
<label for="cable-qr-photo">Read a QR Code from a Photo<input id="cable-qr-photo" type="file" accept="image/*"></label>
<button class="button secondary" type="button" id="cable-scan-close">Close Scanner</button>
</div>
</div>
<p class="full-width cable-scan-status" id="cable-scan-status" role="status" aria-live="polite" hidden></p>
<button class="button secondary full-width" type="button" id="cable-scan-clear" hidden>Use Serial Number Instead</button>
</form>
<?php $requests = pwg_portal_query($db, 'SELECT serial_number,status FROM pwg_portal_cable_requests WHERE customer_id=? ORDER BY created_at DESC,id DESC LIMIT 50', [$owner])->fetchAll(); if ($requests): ?>
<h3>Your cable requests</h3><div class="table-wrap"><table><thead><tr><th>Serial number</th><th>Request status</th></tr></thead><tbody><?php foreach($requests as $request): ?><tr><td class="mono"><?=ph($request['serial_number'])?></td><td><?=badge($request['status'])?></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?></section>
<section class="panel" aria-label="Measurement PDF export"><h2>Download test data for AI analysis</h2><p class="muted">Create one PDF with cable specifications, published measurements and charts. Nothing is sent to an AI service.</p>
<?php if($cablesForPage): ?>
<form method="post" class="stack"><?php pf('cable_measurement_pdf'); ?>
<div class="table-wrap"><table><thead><tr><th scope="col">Select</th><th scope="col">Serial number</th><th scope="col">Model</th></tr></thead><tbody>
<?php foreach($cablesForPage as $item): ?><tr><td><input type="checkbox" name="serials[]" value="<?=ph($item['serial_number'])?>" aria-label="Select <?=ph($item['serial_number'])?>"></td><td class="mono"><?=ph($item['serial_number'])?></td><td><?=ph($item['model_number'])?></td></tr><?php endforeach; ?>
</tbody></table></div>
<div class="cable-register-actions"><button class="button primary" type="submit" name="scope" value="selected">Download Selected (PDF)</button><button class="button secondary" type="submit" name="scope" value="all">Download All (PDF)</button></div></form>
<?php else: ?><p class="muted"><?=$cablesForPage===null?'Cable records are temporarily unavailable. Try again later.':'There are no assigned cables to export yet.'?></p><?php endif; ?>
</section>
<?php elseif ($page === 'documents'): ?>
<section class="panel"><?php document_table(pwg_portal_query($db,'SELECT d.*,o.order_number FROM pwg_portal_documents d LEFT JOIN pwg_portal_orders o ON o.id=d.order_id WHERE d.customer_id=? ORDER BY d.created_at DESC',[$owner])->fetchAll()); ?></section>
<?php elseif ($page === 'support' || $page === 'admin-support'): ?>
<?php if(!$ctx['admin']): ?><section class="panel"><h2>New support request</h2><form method="post" class="stack"><?php pf('ticket_create'); ?><label>Subject<input name="subject" required maxlength="200" placeholder="Order number or cable serial, if relevant"></label><label>How can we help?<textarea name="message" required maxlength="10000" rows="5"></textarea></label><button class="button primary" type="submit">Send request</button></form></section><?php endif; ?>
<section class="panel"><h2><?=$ctx['admin']?'Customer requests':'Your requests'?></h2><?php $tickets=$ctx['admin']?pwg_portal_query($db,'SELECT t.*,c.company,c.email FROM pwg_portal_tickets t JOIN pwg_portal_customers c ON c.id=t.customer_id ORDER BY t.updated_at DESC')->fetchAll():pwg_portal_query($db,'SELECT * FROM pwg_portal_tickets WHERE customer_id=? ORDER BY updated_at DESC',[$owner])->fetchAll(); if(!$tickets): empty_panel('No support requests','Conversations with PWG will appear here.'); else: ?><div class="order-list"><?php foreach($tickets as $ticket): ?><a class="order-row" href="<?=pu('ticket',['id'=>$ticket['id']])?>"><div><strong><?=ph($ticket['subject'])?></strong><span><?=ph($ctx['admin']?$ticket['company'].' · '.$ticket['email']:'Updated '.$ticket['updated_at'].' UTC')?></span></div><?=badge($ticket['status'])?></a><?php endforeach; ?></div><?php endif; ?></section>
<?php elseif ($page === 'ticket'): $ticket=$selectedRecord; if(!$ticket): empty_panel('Request not found','This support request is not available to your account.'); else: ?>
<?php if(str_starts_with($ticket['subject'],'Quote request: ')):
$terms = pwg_portal_one($db, 'SELECT quote_number,valid_until FROM pwg_portal_quote_terms WHERE ticket_id=?', [$ticket['id']]); ?>
<section class="panel"><div class="section-heading"><h2>Quote validity</h2><?=quote_validity($terms['valid_until'] ?? null)?></div>
<?php if($terms): ?><p><?php if($terms['quote_number']!==''): ?>Quote <strong><?=ph($terms['quote_number'])?></strong> · <?php endif; ?>Valid through <strong><?=quote_date($terms['valid_until'])?></strong> (Pacific Time)</p>
<?php else: ?><p class="muted">PWG has not issued a validity date for this request yet.</p><?php endif; ?>
<?php if($ctx['admin']): ?><form method="post" class="form-grid"><?php pf('admin_quote_terms'); ?><input type="hidden" name="ticket_id" value="<?=ph($ticket['id'])?>">
<label>Quote number (optional)<input name="quote_number" maxlength="80" value="<?=ph($terms['quote_number'] ?? '')?>"></label>
<label>Valid through (Pacific Time)<input type="date" name="valid_until" required value="<?=ph($terms['valid_until'] ?? '')?>"></label>
<div class="full-width"><button type="submit" class="button primary">Save quote validity</button></div></form><?php else: ?><a href="<?=pu('quote-history')?>">All quote requests</a><?php endif; ?>
</section><?php endif; ?>
<section class="panel"><div class="section-heading"><h2><?=ph($ticket['subject'])?></h2><?=badge($ticket['status'])?></div><?php foreach(pwg_portal_query($db,'SELECT * FROM pwg_portal_messages WHERE ticket_id=? ORDER BY created_at,id',[$ticket['id']])->fetchAll() as $message): ?><article class="message <?=$message['author']==='admin'?'staff-message':''?>"><div class="message-heading"><strong><?=$message['author']==='admin'?'PWG support':'Customer'?></strong><time><?=ph($message['created_at'])?> UTC</time></div><p class="preserve-lines"><?=ph($message['body'])?></p></article><?php endforeach; ?><form method="post" class="stack"><?php pf('ticket_reply'); ?><input type="hidden" name="ticket_id" value="<?=ph($ticket['id'])?>"><label>Your reply<textarea name="message" rows="4" maxlength="10000" required></textarea></label><?php if($ctx['admin']): ?><label>Request status<select name="status"><?php foreach(['open','waiting_for_customer','resolved'] as $status): ?><option value="<?=ph($status)?>" <?=$ticket['status']===$status?'selected':''?>><?=ph(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></label><?php endif; ?><button class="button primary" type="submit">Send reply</button></form></section><?php endif; ?>
<?php elseif ($page === 'account'): ?>
<section class="panel"><h2>Account details</h2><dl class="detail-grid"><div><dt>Name</dt><dd><?=ph($ctx['customer']['name'])?></dd></div><div><dt>Email</dt><dd><?=ph($ctx['customer']['email'])?></dd></div><div><dt>Company</dt><dd><?=ph($ctx['customer']['company'])?></dd></div></dl><p class="muted">Contact PWG to update your account details.</p></section><section class="panel"><h2>Change password</h2><form method="post" class="stack compact-form"><?php pf('change_password'); ?><label>Current password<input type="password" name="current_password" autocomplete="current-password" required></label><label>New password<input type="password" name="password" autocomplete="new-password" required minlength="12" maxlength="72"></label><label>Confirm new password<input type="password" name="password_confirm" autocomplete="new-password" required minlength="12" maxlength="72"></label><button class="button primary" type="submit">Update password</button></form></section>
<?php elseif ($page === 'admin-organizations'): ?>
<?php $orgs=pwg_portal_query($db,'SELECT * FROM pwg_organizations ORDER BY updated_at DESC')->fetchAll();
$orgId=is_string($_GET['id']??null)?$_GET['id']:'';
$org=$orgId!==''?pwg_portal_one($db,'SELECT * FROM pwg_organizations WHERE id=?',[$orgId]):null;
$ws=$org?pwg_portal_one($db,'SELECT * FROM pwg_workspaces WHERE organization_id=? ORDER BY created_at',[$org['id']]):null; ?>
<p class="page-intro">Prepare an organization workspace before inviting its team. Drafts do not grant customer access.</p>
<section class="panel"><h2><?=$org?'Edit draft workspace':'Create customer workspace'?></h2>
<form method="post" class="form-grid"><?php pf('admin_org_save'); ?>
<input type="hidden" name="organization_id" value="<?=ph($org['id']??'')?>">
<label>Organization name<input name="organization_name" required maxlength="200" value="<?=ph($org['name']??'')?>"></label>
<label>Workspace / laboratory<input name="workspace_name" required maxlength="200" value="<?=ph($ws['name']??'General')?>"></label>
<label>Primary contact<input name="contact_name" maxlength="160" value="<?=ph($org['contact_name']??'')?>"></label>
<label>Contact email<input type="email" name="contact_email" maxlength="254" value="<?=ph($org['contact_email']??'')?>"></label>
<label>Billing address<textarea name="billing_address" maxlength="2000"><?=ph($org['billing_address']??'')?></textarea></label>
<label>Shipping address<textarea name="shipping_address" maxlength="2000"><?=ph($org['shipping_address']??'')?></textarea></label>
<label>Currency<select name="currency"><?php foreach(['USD','EUR','GBP'] as $currency): ?><option <?=($org['currency']??'USD')===$currency?'selected':''?>><?=ph($currency)?></option><?php endforeach; ?></select></label>
<div class="full-width"><button class="button primary" type="submit">Save draft</button> <a class="button secondary" href="<?=pu('admin-organizations')?>">New workspace</a></div>
</form></section>
<section class="panel"><h2>Organizations</h2><div class="order-list"><?php foreach($orgs as $row): ?><a class="order-row" href="<?=pu('admin-organizations',['id'=>$row['id']])?>"><div><strong><?=ph($row['name'])?></strong><span><?=ph($row['contact_email'])?></span></div><?=badge($row['status'])?></a><?php endforeach; ?></div></section>
<?php elseif ($page === 'admin'): ?>
<p class="page-intro">Review requests, approve access, and suspend accounts. Verify the person and institution before approving. Customer registrations do not grant access automatically.</p>
<?php if(isset($_SESSION['pwg_portal_recovery'])): $recovery=$_SESSION['pwg_portal_recovery']; unset($_SESSION['pwg_portal_recovery']); $recipient=pwg_portal_one($db,'SELECT email FROM pwg_portal_customers WHERE id=?',[$recovery['customer_id']]); ?><section class="notice"><h2>Single-use recovery link</h2><p>Share privately with <?=ph($recipient['email']??'the customer')?>. Valid for one hour. Creating another link invalidates this one.</p><input aria-label="Recovery link" readonly value="<?=ph('https://pwgquantum.com'.pwg_portal_url('reset',['token'=>$recovery['token']]))?>"></section><?php endif; ?>
<?php $allCustomers=pwg_portal_query($db,"SELECT id,name,email,company,status,created_at FROM pwg_portal_customers ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END,created_at DESC")->fetchAll(); ?>
<section class="panel"><h2>Customer accounts</h2><?php if(!$allCustomers): empty_panel('No registration requests yet','Customers can request access at pwgquantum.com/portal/.'); else: ?><div class="table-wrap"><table><thead><tr><th>Customer</th><th>Institution</th><th>Status</th><th>Access</th><th>Recovery</th><th>Archive / Delete</th></tr></thead><tbody><?php foreach($allCustomers as $customer): ?><tr><td><strong><?=ph($customer['name'])?></strong><span class="cell-note"><?=ph($customer['email'])?></span></td><td><?=ph($customer['company'])?></td><td><?=badge($customer['status'])?></td><td><form method="post" class="inline-form"><?php pf('admin_customer'); ?><input type="hidden" name="customer_id" value="<?=ph($customer['id'])?>"><label class="sr-only" for="status-<?=ph($customer['id'])?>">Account status for <?=ph($customer['name'])?></label><select id="status-<?=ph($customer['id'])?>" name="status"><?php foreach(['pending','approved','suspended'] as $status): ?><option value="<?=$status?>" <?=$customer['status']===$status?'selected':''?>><?=ucfirst($status)?></option><?php endforeach; ?></select><button class="button small" type="submit">Save</button></form></td><td><form method="post"><?php pf('admin_reset'); ?><input type="hidden" name="customer_id" value="<?=ph($customer['id'])?>"><button class="button small secondary" type="submit">Create reset link</button></form></td><td><form method="post"><?php pf('admin_archive_customer'); ?><input type="hidden" name="customer_id" value="<?=ph($customer['id'])?>"><button class="button small secondary" type="submit">Archive account</button></form><details><summary>Delete account</summary><form method="post" class="stack"><?php pf('admin_delete_customer'); ?><input type="hidden" name="customer_id" value="<?=ph($customer['id'])?>"><p class="muted">Permanent. Deletes the account, orders, quote requests, documents, support history and cable assignments. Production cable records, measurements and QR codes are preserved. Archive instead to retain history.</p><label>Type DELETE<input name="confirm_delete" required pattern="DELETE" autocomplete="off"></label><button class="button small secondary" type="submit">Delete account and all customer data</button></form></details></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section><section class="panel"><h2>Daily workflow</h2><p>Approve a customer, add their order, assign the existing cable serial numbers, then upload the documents you want them to see. Support requests arrive in the Support tab; check it for new messages.</p><p class="muted">Registration and approval do not send automatic email. Share the portal link with your customer after approving them. Existing printed cable QR links continue to work.</p></section>
<?php elseif ($page === 'admin-orders'): $editId=is_string($_GET['edit']??null)?$_GET['edit']:''; $edit=$editId!==''?pwg_portal_owner($db,'orders',$editId,$ctx):null; ?>
<section class="panel"><h2><?=$edit?'Edit order':'Add order'?></h2><?php if(!$customers): empty_panel('Approve a customer first','Approved customers will be available here.'); else: ?><form method="post" class="form-grid"><?php pf('admin_order'); ?><input type="hidden" name="order_id" value="<?=ph($edit['id']??'')?>"><?php customer_select($customers,$edit['customer_id']??''); ?><label>Order number<input name="order_number" required maxlength="80" value="<?=ph($edit['order_number']??'')?>"></label><label>Customer PO<input name="customer_po" maxlength="100" value="<?=ph($edit['customer_po']??'')?>"></label><label>Status<select name="status"><?php foreach(['acknowledged','in_production','shipped','delivered','on_hold'] as $status): ?><option value="<?=$status?>" <?=($edit['status']??'acknowledged')===$status?'selected':''?>><?=ph(ucfirst(str_replace('_',' ',$status)))?></option><?php endforeach; ?></select></label><label>Currency<select name="currency"><?php foreach(['USD','EUR','GBP'] as $currency): ?><option <?=($edit['currency']??'USD')===$currency?'selected':''?>><?=$currency?></option><?php endforeach; ?></select></label><label>Total (optional)<input name="total" type="number" min="0" step="0.01" max="999999999999.99" value="<?=ph($edit['total']??'')?>"></label><label>Estimated ship date<input name="estimated_ship_date" type="date" value="<?=ph($edit['estimated_ship_date']??'')?>"></label><label>Tracking URL (HTTPS)<input type="url" name="tracking_url" maxlength="2000" value="<?=ph($edit['tracking_url']??'')?>"></label><label class="full-width">Customer-facing notes<textarea name="notes" maxlength="4000" rows="3"><?=ph($edit['notes']??'')?></textarea></label><div class="full-width"><button class="button primary" type="submit">Save order</button><?php if($edit): ?> <a class="button secondary" href="<?=pu('admin-orders')?>">Cancel edit</a><?php endif; ?></div></form><?php endif; ?></section>
<section class="panel"><h2>Orders</h2><?php $rows=pwg_portal_query($db,'SELECT o.*,c.name,c.company FROM pwg_portal_orders o JOIN pwg_portal_customers c ON c.id=o.customer_id ORDER BY o.created_at DESC')->fetchAll(); if(!$rows): empty_panel('No orders yet','Add the first customer order above.'); else: ?><div class="table-wrap"><table><thead><tr><th>Order</th><th>Customer</th><th>PO</th><th>Status</th><th></th></tr></thead><tbody><?php foreach($rows as $row): ?><tr><td><?=ph($row['order_number'])?></td><td><?=ph($row['name'].' · '.$row['company'])?></td><td><?=ph($row['customer_po']?:'—')?></td><td><?=badge($row['status'])?></td><td><a href="<?=pu('admin-orders',['edit'=>$row['id']])?>">Edit</a></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif ($page === 'admin-cables'):
$prefillSerial = is_string($_GET['serial'] ?? null) ? $_GET['serial'] : '';
if (!preg_match('/\A[A-Za-z0-9_-]{1,32}\z/D', $prefillSerial)) $prefillSerial = '';
?>
<section class="panel"><h2>Cable requests to review</h2><p class="muted">Confirm the serial and the customer's right to access this cable before approving. Approval shares its record, reports and measurements with the named account.</p>
<?php $requests = pwg_portal_query($db, "SELECT r.id,r.serial_number,c.name,c.company,c.email,c.status AS account_status,
    EXISTS (SELECT 1 FROM pwg_cables c WHERE " . pwg_portal_cable_serial_match($db, 'r.serial_number') . ") AS cable_exists
    FROM pwg_portal_cable_requests r JOIN pwg_portal_customers c ON c.id=r.customer_id
    WHERE r.status='pending' ORDER BY r.created_at,r.id")->fetchAll();
if (!$requests): ?><p class="muted">No pending cable requests.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Serial number</th><th>Requested by</th><th>Review</th></tr></thead><tbody>
<?php foreach($requests as $request): $canApprove = $request['cable_exists'] && $request['account_status']==='approved'; ?>
<tr><td class="mono"><?=ph($request['serial_number'])?><?php if(!$request['cable_exists']): ?><span class="cell-note">No matching cable record</span><?php endif; ?></td>
<td><?=ph($request['name'].' · '.$request['company'])?><span class="cell-note"><?=ph($request['email'])?></span><?php if($request['account_status']!=='approved'): ?><span class="cell-note">Account not approved</span><?php endif; ?></td>
<td><form method="post" class="inline-form"><?php pf('admin_cable_review'); ?><input type="hidden" name="request_id" value="<?=ph($request['id'])?>"><button class="button small primary" type="submit" name="decision" value="approved" <?=$canApprove?'':'disabled'?>>Approve and assign</button><button class="button small secondary" type="submit" name="decision" value="declined">Decline</button></form></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<section class="panel"><h2>Assign an existing cable</h2><p class="muted">Create or update the cable itself in <a href="/admin/cables.php">Cable Admin</a>. Assigning it here shares its record with the selected customer.</p><?php if(!$customers): empty_panel('Approve a customer first','Approved customers will be available here.'); else: ?><form method="post" class="form-grid"><?php pf('admin_assign'); customer_select($customers); ?><label>Cable serial number<input name="serial_number" required maxlength="32" list="cable-serials" value="<?=ph($prefillSerial)?>" placeholder="Enter the existing serial"><datalist id="cable-serials"><?php foreach(pwg_portal_query($db,'SELECT serial_number FROM pwg_cables ORDER BY id DESC LIMIT 200')->fetchAll() as $row): ?><option value="<?=ph($row['serial_number'])?>"></option><?php endforeach; ?></datalist></label><?php order_select($allOrders); ?><div class="full-width"><button class="button primary" type="submit">Assign cable</button></div></form><?php endif; ?></section>
<section class="panel"><h2>Assignments</h2><?php $assignments=pwg_portal_query($db,'SELECT a.*,c.name,c.company,o.order_number FROM pwg_portal_assignments a JOIN pwg_portal_customers c ON c.id=a.customer_id LEFT JOIN pwg_portal_orders o ON o.id=a.order_id ORDER BY a.created_at DESC')->fetchAll(); if(!$assignments): empty_panel('No cables assigned yet','Use the form above to share an existing cable record.'); else: ?><div class="table-wrap"><table><thead><tr><th>Cable serial</th><th>Customer</th><th>Order</th><th></th></tr></thead><tbody><?php foreach($assignments as $row): ?><tr><td class="mono"><?=ph($row['serial_number'])?></td><td><?=ph($row['name'].' · '.$row['company'])?></td><td><?=ph($row['order_number']??'—')?></td><td><form method="post"><?php pf('admin_unassign'); ?><input type="hidden" name="customer_id" value="<?=ph($row['customer_id'])?>"><input type="hidden" name="serial_number" value="<?=ph($row['serial_number'])?>"><button class="button small secondary" type="submit">Unassign</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php elseif ($page === 'admin-documents'): ?>
<section class="panel"><h2>Upload a customer document</h2><p class="muted">PDF only, up to 10 MB. Documents are shared only with the selected approved customer.</p><?php if(!$customers): empty_panel('Approve a customer first','Approved customers will be available here.'); else: ?><form method="post" enctype="multipart/form-data" class="form-grid"><?php pf('admin_document'); customer_select($customers); order_select($allOrders); ?><label>Document title<input name="title" required maxlength="200"></label><label>Category<select name="category"><?php foreach(['Invoice','Order acknowledgment','Test report','Specification','Other'] as $category): ?><option><?=ph($category)?></option><?php endforeach; ?></select></label><label class="full-width">PDF file<input type="file" name="document" accept="application/pdf,.pdf" required></label><div class="full-width"><button class="button primary" type="submit">Upload document</button></div></form><?php endif; ?></section><section class="panel"><h2>Shared documents</h2><?php document_table(pwg_portal_query($db,'SELECT d.*,o.order_number FROM pwg_portal_documents d LEFT JOIN pwg_portal_orders o ON o.id=d.order_id ORDER BY d.created_at DESC')->fetchAll()); ?></section>
<?php elseif(!isset($titles[$page])): empty_panel('Page not found','Choose a page from the portal navigation.'); endif; ?>
<?php if($authPage): ?></section></main><footer class="auth-footer">© <?=date('Y')?> PWG Quantum · <a href="mailto:info@pwgquantum.com">info@pwgquantum.com</a></footer><?php else: ?><footer class="workspace-footer">PWG Quantum · Phononic Waveguides · <a href="mailto:info@pwgquantum.com">info@pwgquantum.com</a></footer></main><?php endif; ?>
</body></html>

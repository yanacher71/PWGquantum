<?php
declare(strict_types=1);
require_once __DIR__ . '/customer-rfq.php';
require_once __DIR__ . '/portal-organizations.php';

/* Customer accounts extend the existing cable database. Production secrets stay
 * in the existing pwg-db-config.php above the public document root. */
function pwg_portal_id(): string { return bin2hex(random_bytes(16)); }
function pwg_portal_now(): string { return gmdate('Y-m-d H:i:s'); }
function pwg_portal_h(mixed $value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function pwg_portal_url(string $page = 'dashboard', array $params = []): string {
    return '/portal/?' . http_build_query(['page' => $page] + $params);
}
function pwg_portal_redirect(string $page, array $params = []): never {
    header('Location: ' . pwg_portal_url($page, $params), true, 303); exit;
}
function pwg_portal_query(PDO $db, string $sql, array $params = []): PDOStatement {
    $statement = $db->prepare($sql); $statement->execute($params); return $statement;
}
function pwg_portal_one(PDO $db, string $sql, array $params = []): ?array {
    return pwg_portal_query($db, $sql, $params)->fetch() ?: null;
}
function pwg_portal_schema(PDO $db): void {
    $version = 0;
    try {
        $version = (int)$db->query('SELECT MAX(version) FROM pwg_portal_schema')->fetchColumn();
        if ($version >= 4) return;
    } catch (PDOException $e) {
        if (!in_array((string)$e->getCode(), ['42S02', 'HY000'], true)) throw $e;
    }
    $suffix = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $tables = [
        'schema' => 'version INTEGER NOT NULL PRIMARY KEY',
        'customers' => "id CHAR(32) PRIMARY KEY, name VARCHAR(160) NOT NULL, email VARCHAR(254) NOT NULL UNIQUE,
            company VARCHAR(200) NOT NULL, password_hash VARCHAR(255) NOT NULL, status VARCHAR(16) NOT NULL,
            auth_version INTEGER NOT NULL DEFAULT 1, created_at VARCHAR(19) NOT NULL, approved_at VARCHAR(19) NULL",
        'orders' => "id CHAR(32) PRIMARY KEY, customer_id CHAR(32) NOT NULL, order_number VARCHAR(80) NOT NULL UNIQUE,
            customer_po VARCHAR(100) NOT NULL, status VARCHAR(24) NOT NULL, currency CHAR(3) NOT NULL,
            total DECIMAL(14,2) NULL, estimated_ship_date VARCHAR(10) NOT NULL, tracking_url TEXT NOT NULL,
            notes TEXT NOT NULL, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL,
            FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)",
        'assignments' => "customer_id CHAR(32) NOT NULL, serial_number VARCHAR(32) NOT NULL, order_id CHAR(32) NULL,
            created_at VARCHAR(19) NOT NULL, PRIMARY KEY (customer_id, serial_number),
            FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id),
            FOREIGN KEY (order_id) REFERENCES pwg_portal_orders(id)",
        'documents' => "id CHAR(32) PRIMARY KEY, customer_id CHAR(32) NOT NULL, order_id CHAR(32) NULL,
            title VARCHAR(200) NOT NULL, category VARCHAR(40) NOT NULL, original_name VARCHAR(255) NOT NULL,
            storage_key CHAR(64) NOT NULL, size_bytes INTEGER NOT NULL, created_at VARCHAR(19) NOT NULL,
            FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id),
            FOREIGN KEY (order_id) REFERENCES pwg_portal_orders(id)",
        'tickets' => "id CHAR(32) PRIMARY KEY, customer_id CHAR(32) NOT NULL, subject VARCHAR(200) NOT NULL,
            status VARCHAR(24) NOT NULL, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL,
            FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)",
        'messages' => "id CHAR(32) PRIMARY KEY, ticket_id CHAR(32) NOT NULL, author VARCHAR(32) NOT NULL,
            body TEXT NOT NULL, created_at VARCHAR(19) NOT NULL,
            FOREIGN KEY (ticket_id) REFERENCES pwg_portal_tickets(id)",
        'attempts' => 'id CHAR(32) PRIMARY KEY, bucket CHAR(64) NOT NULL, created_at INTEGER NOT NULL',
        'resets' => "token_hash CHAR(64) PRIMARY KEY, customer_id CHAR(32) NOT NULL, expires_at INTEGER NOT NULL,
            used INTEGER NOT NULL DEFAULT 0, FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)",
        'audit' => 'id CHAR(32) PRIMARY KEY, actor VARCHAR(32) NOT NULL, action VARCHAR(60) NOT NULL,
            entity_id VARCHAR(80) NOT NULL, created_at VARCHAR(19) NOT NULL',
    ];
    $insert = $suffix === '' ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
    if ($version < 1) {
        foreach ($tables as $name => $columns) $db->exec('CREATE TABLE IF NOT EXISTS pwg_portal_' . $name . ' (' . $columns . ')' . $suffix);
        foreach (['attempts' => 'bucket, created_at', 'orders' => 'customer_id', 'assignments' => 'serial_number',
            'documents' => 'customer_id', 'tickets' => 'customer_id', 'messages' => 'ticket_id'] as $table => $columns) {
            try { $db->exec('CREATE INDEX pwg_portal_' . $table . '_lookup ON pwg_portal_' . $table . ' (' . $columns . ')'); }
            catch (PDOException $e) {
                $driverCode = (int)($e->errorInfo[1] ?? 0);
                if ($driverCode !== 1061 && !str_contains($e->getMessage(), 'already exists')) throw $e;
            }
        }
        $db->exec($insert . ' INTO pwg_portal_schema (version) VALUES (1)');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_portal_cable_requests (
        id CHAR(32) PRIMARY KEY, customer_id CHAR(32) NOT NULL, serial_number VARCHAR(32) NOT NULL,
        status VARCHAR(16) NOT NULL, created_at VARCHAR(19) NOT NULL, reviewed_at VARCHAR(19) NULL,
        UNIQUE (customer_id, serial_number), FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)
    )" . $suffix);
    $db->exec($insert . ' INTO pwg_portal_schema (version) VALUES (2)');
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_portal_rfq (
        id CHAR(32) PRIMARY KEY, customer_id CHAR(32) NULL, subject VARCHAR(160) NOT NULL,
        contact VARCHAR(160) NOT NULL, company VARCHAR(200) NOT NULL, email VARCHAR(254) NOT NULL,
        items TEXT NOT NULL, notes TEXT NOT NULL, needed_by VARCHAR(10) NOT NULL,
        token_hash CHAR(64) NULL UNIQUE, expires_at INTEGER NOT NULL, created_at VARCHAR(19) NOT NULL,
        received_at VARCHAR(19) NULL, notified INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY (customer_id) REFERENCES pwg_portal_customers(id)
    )" . $suffix);
    $db->exec($insert . ' INTO pwg_portal_schema (version) VALUES (3)');
    $db->exec("CREATE TABLE IF NOT EXISTS pwg_portal_quote_terms (
        ticket_id CHAR(32) PRIMARY KEY, quote_number VARCHAR(80) NOT NULL,
        valid_until VARCHAR(10) NOT NULL, updated_at VARCHAR(19) NOT NULL,
        FOREIGN KEY (ticket_id) REFERENCES pwg_portal_tickets(id)
    )" . $suffix);
    $db->exec($insert . ' INTO pwg_portal_schema (version) VALUES (4)');


}
function pwg_portal_start(): array {
    $file = getenv('PWG_PORTAL_CONFIG') ?: dirname(__DIR__, 2) . '/pwg-db-config.php';
    if (!is_file($file)) throw new RuntimeException('Portal database configuration is unavailable.');
    $config = require $file;
    if (!is_array($config) || empty($config['admin_password_hash'])) throw new RuntimeException('Portal administrator is not configured.');
    $test = ($config['portal_environment'] ?? '') === 'test' && PHP_SAPI === 'cli-server';
    $https = in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
    if (!$test && !$https) {
        header('Location: https://pwgquantum.com' . pwg_portal_url('login'), true, 303); exit;
    }
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => !$test, 'httponly' => true, 'samesite' => 'Lax']);
    if (!session_start()) throw new RuntimeException('Portal session storage is unavailable.');
    if (isset($_SESSION['pwg_portal_last_seen']) && time() - (int)$_SESSION['pwg_portal_last_seen'] > 3600) {
        $_SESSION = []; session_regenerate_id(true);
    }
    $_SESSION['pwg_portal_last_seen'] = time();
    $_SESSION['pwg_portal_csrf'] ??= bin2hex(random_bytes(32));
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    $dsn = $test && isset($config['portal_test_dsn']) ? $config['portal_test_dsn']
        : 'mysql:host=' . $config['host'] . ';dbname=' . $config['database'] . ';charset=utf8mb4';
    $db = new PDO($dsn, $config['username'] ?? null, $config['password'] ?? null, $options);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $db->exec('PRAGMA foreign_keys = ON');
    pwg_portal_schema($db);
    pwg_org_schema($db);
    $customer = null;
    if (!empty($_SESSION['pwg_customer_id'])) {
        $customer = pwg_portal_one($db, 'SELECT id,name,email,company,status,auth_version,created_at FROM pwg_portal_customers WHERE id=?', [$_SESSION['pwg_customer_id']]);
        if (!$customer || $customer['status'] === 'suspended' || (int)$customer['auth_version'] !== (int)($_SESSION['pwg_customer_version'] ?? 0)) {
            unset($_SESSION['pwg_customer_id'], $_SESSION['pwg_customer_version']); $customer = null;
        }
    }
    return ['db' => $db, 'config' => $config, 'customer' => $customer,
        'admin' => ($_SESSION['pwg_admin'] ?? false) === true, 'test' => $test];
}
function pwg_portal_input(string $name, int $max = 200, bool $required = true): string {
    $value = $_POST[$name] ?? '';
    if (!is_string($value)) throw new InvalidArgumentException('Invalid form value.');
    $value = trim($value);
    if (($required && $value === '') || strlen($value) > $max || str_contains($value, "\0")) throw new InvalidArgumentException('Check the ' . str_replace('_', ' ', $name) . ' field.');
    return $value;
}
function pwg_portal_password(): string {
    $password = $_POST['password'] ?? null;
    if (!is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new InvalidArgumentException('Use a password between 12 and 72 bytes.');
    }
    if ($password !== ($_POST['password_confirm'] ?? null)) throw new InvalidArgumentException('The passwords do not match.');
    return $password;
}
function pwg_portal_audit(PDO $db, array $ctx, string $action, string $id = ''): void {
    pwg_portal_query($db, 'INSERT INTO pwg_portal_audit (id,actor,action,entity_id,created_at) VALUES (?,?,?,?,?)',
        [pwg_portal_id(), $ctx['admin'] ? 'admin' : ($ctx['customer']['id'] ?? 'anonymous'), $action, $id, pwg_portal_now()]);
}
function pwg_portal_rate(PDO $db, string $bucket, int $limit): void {
    $key = hash('sha256', $bucket);
    $count = (int)pwg_portal_query($db, 'SELECT COUNT(*) FROM pwg_portal_attempts WHERE bucket=? AND created_at>?', [$key, time() - 900])->fetchColumn();
    if ($count >= $limit) { http_response_code(429); throw new InvalidArgumentException('Too many attempts. Please try again in 15 minutes.'); }
    pwg_portal_query($db, 'INSERT INTO pwg_portal_attempts (id,bucket,created_at) VALUES (?,?,?)', [pwg_portal_id(), $key, time()]);
}
function pwg_portal_require_customer(array $ctx): array {
    if (!$ctx['customer']) pwg_portal_redirect('login');
    if ($ctx['customer']['status'] !== 'approved') pwg_portal_redirect('pending');
    return $ctx['customer'];
}
function pwg_portal_owner(PDO $db, string $table, string $id, array $ctx): ?array {
    if (!in_array($table, ['orders', 'documents', 'tickets'], true) || !preg_match('/\A[a-f0-9]{32}\z/D', $id)) return null;
    if ($ctx['admin']) return pwg_portal_one($db, 'SELECT * FROM pwg_portal_' . $table . ' WHERE id=?', [$id]);
    if (!$ctx['customer'] || $ctx['customer']['status'] !== 'approved') return null;
    return pwg_portal_one($db, 'SELECT * FROM pwg_portal_' . $table . ' WHERE id=? AND customer_id=?', [$id, $ctx['customer']['id']]);
}
function pwg_portal_customer(PDO $db, string $id): array {
    $customer = pwg_portal_one($db, 'SELECT id,name,email,company,status FROM pwg_portal_customers WHERE id=?', [$id]);
    if (!$customer || $customer['status'] !== 'approved') throw new InvalidArgumentException('Select an approved customer.');
    return $customer;
}
function pwg_portal_order_for_customer(PDO $db, string $id, string $customer): ?string {
    if ($id === '') return null;
    if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_orders WHERE id=? AND customer_id=?', [$id, $customer])) throw new InvalidArgumentException('The order must belong to the selected customer.');
    return $id;
}
function pwg_portal_serial(string $serial): string {
    $serial = strtoupper($serial);
    if (!preg_match('/\A[A-Z0-9_-]{1,32}\z/D', $serial)) throw new InvalidArgumentException('Enter the serial number printed on the cable label.');
    return $serial;
}
function pwg_portal_cable_serial_match(PDO $db, string $column): string {
    // These are fixed internal SQL identifiers, not request values. The cable
    // catalog predates the portal and may use a different MySQL collation.
    if (!in_array($column, ['a.serial_number', 'r.serial_number'], true)) {
        throw new LogicException('Unexpected portal cable column.');
    }
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? 'CONVERT(c.serial_number USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(' . $column . ' USING utf8mb4) COLLATE utf8mb4_unicode_ci'
        : 'c.serial_number = ' . $column;
}
function pwg_portal_cables(PDO $db, string $customer, ?string $order = null): array {
    $sql = 'SELECT c.serial_number,c.model_number,c.length_mm,c.status,c.public_token
        FROM pwg_portal_assignments a JOIN pwg_cables c ON ' . pwg_portal_cable_serial_match($db, 'a.serial_number') . ' WHERE a.customer_id=?';
    return pwg_portal_query($db, $sql . ($order === null ? '' : ' AND a.order_id=?') . ' ORDER BY c.serial_number',
        $order === null ? [$customer] : [$customer, $order])->fetchAll();
}
function pwg_portal_storage(array $config): string {
    $directory = $config['portal_storage'] ?? dirname(__DIR__, 2) . '/pwg-portal-storage';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Private document storage is unavailable.');
    $directory = realpath($directory);
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__));
    if (!$directory || ($root && ($directory === $root || str_starts_with($directory, $root . DIRECTORY_SEPARATOR)))) throw new RuntimeException('Document storage must be outside the public website.');
    return $directory;
}
function pwg_portal_flash(string $message): void { $_SESSION['pwg_portal_flash'] = $message; }
function pwg_portal_reset_create(PDO $db, string $customerId): string {
    $token = bin2hex(random_bytes(32));
    pwg_portal_query($db, 'UPDATE pwg_portal_resets SET used=1 WHERE customer_id=? AND used=0', [$customerId]);
    pwg_portal_query($db, 'INSERT INTO pwg_portal_resets (token_hash,customer_id,expires_at,used) VALUES (?,?,?,0)', [hash('sha256', $token), $customerId, time() + 3600]);
    return $token;
}
function pwg_portal_action(array $ctx): void {
    $db = $ctx['db'];
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['pwg_portal_csrf'], $_POST['csrf'])) {
        http_response_code(403); throw new InvalidArgumentException('Your form expired. Refresh the page and try again.');
    }
    $action = pwg_portal_input('action', 40);
    if (in_array($action, ['rfq_submit','rfq_confirm'], true)) pwg_rfq_action($ctx, $action);
    if (str_starts_with($action, 'admin_') && $action !== 'admin_login' && !$ctx['admin']) { http_response_code(403); throw new InvalidArgumentException('Staff sign-in is required.'); }
    if ($action === 'logout') { $_SESSION = []; session_regenerate_id(true); pwg_portal_redirect('login'); }
    if (in_array($action, ['login', 'admin_login', 'register'], true)) {
        pwg_portal_rate($db, $action . ':ip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), $action === 'register' ? 8 : 30);
    }
    if ($action === 'login') {
        $email = strtolower(pwg_portal_input('email', 254));
        pwg_portal_rate($db, 'login:email:' . $email, 12);
        $user = pwg_portal_one($db, 'SELECT * FROM pwg_portal_customers WHERE email=?', [$email]);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (!$user || strlen($password) > 72 || !password_verify($password, $user['password_hash']) || $user['status'] === 'suspended') {
            throw new InvalidArgumentException('Email or password is incorrect, or access is unavailable.');
        }
        session_regenerate_id(true); unset($_SESSION['pwg_admin']);
        $_SESSION['pwg_customer_id'] = $user['id']; $_SESSION['pwg_customer_version'] = $user['auth_version'];
        pwg_portal_redirect($user['status'] === 'approved' ? 'dashboard' : 'pending');
    }
    if ($action === 'admin_login') {
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (!password_verify($password, $ctx['config']['admin_password_hash'])) throw new InvalidArgumentException('The staff password is incorrect.');
        session_regenerate_id(true); unset($_SESSION['pwg_customer_id'], $_SESSION['pwg_customer_version']);
        $_SESSION['pwg_admin'] = true; pwg_portal_redirect('admin');
    }
    if ($action === 'register') {
        $name = pwg_portal_input('name', 160); $company = pwg_portal_input('company', 200);
        $email = strtolower(pwg_portal_input('email', 254));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid email address.');
        $hash = password_hash(pwg_portal_password(), PASSWORD_DEFAULT);
        if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_customers WHERE email=?', [$email])) {
            $id = pwg_portal_id();
            pwg_portal_query($db, 'INSERT INTO pwg_portal_customers (id,name,email,company,password_hash,status,auth_version,created_at) VALUES (?,?,?,?,?,\'pending\',1,?)', [$id, $name, $email, $company, $hash, pwg_portal_now()]);
            pwg_portal_audit($db, $ctx, 'customer.registered', $id);
        }
        pwg_portal_flash('Your request has been received. PWG will review your access. If you already have an account, sign in.');
        pwg_portal_redirect('login');
    }
    if ($action === 'reset_password') {
        $token = pwg_portal_input('token', 64); $password = pwg_portal_password();
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $token)) throw new InvalidArgumentException('The recovery link is invalid or expired.');
        $db->beginTransaction();
        try {
            $hash = hash('sha256', $token);
            $record = pwg_portal_one($db, 'SELECT customer_id FROM pwg_portal_resets WHERE token_hash=? AND used=0 AND expires_at>?', [$hash, time()]);
            if (!$record || pwg_portal_query($db, 'UPDATE pwg_portal_resets SET used=1 WHERE token_hash=? AND used=0 AND expires_at>?', [$hash, time()])->rowCount() !== 1) {
                throw new InvalidArgumentException('The recovery link is invalid or expired.');
            }
            pwg_portal_query($db, 'UPDATE pwg_portal_customers SET password_hash=?,auth_version=auth_version+1 WHERE id=?', [password_hash($password, PASSWORD_DEFAULT), $record['customer_id']]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        unset($_SESSION['pwg_customer_id'], $_SESSION['pwg_customer_version']);
        pwg_portal_flash('Password updated. Sign in with your new password.'); pwg_portal_redirect('login');
    }
    if ($action === 'admin_org_save') pwg_org_save($ctx);
    if ($action === 'admin_archive_customer') {
        $id = pwg_portal_input('customer_id', 32);
        if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_customers WHERE id=?', [$id])) throw new InvalidArgumentException('Customer not found.');
        pwg_portal_query($db, "UPDATE pwg_portal_customers SET status='suspended',auth_version=auth_version+1 WHERE id=?", [$id]);
        pwg_portal_query($db, 'DELETE FROM pwg_portal_resets WHERE customer_id=?', [$id]);
        pwg_portal_audit($db, $ctx, 'customer.archived', $id);
        pwg_portal_flash('Account archived. Customer history is preserved.');
        pwg_portal_redirect('admin');
    }
    if ($action === 'admin_delete_customer') {
        $id = pwg_portal_input('customer_id', 32);
        if (pwg_portal_input('confirm_delete', 10) !== 'DELETE') throw new InvalidArgumentException('Type DELETE to confirm.');
        $db->beginTransaction();
        try {
            $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_customers WHERE id=?' . $lock, [$id])) throw new InvalidArgumentException('Customer not found.');
            $documents = pwg_portal_query($db, 'SELECT storage_key FROM pwg_portal_documents WHERE customer_id=?', [$id])->fetchAll();
            $storage = $documents ? pwg_portal_storage($ctx['config']) : null;
            foreach (['quote_terms','messages'] as $table) {
                pwg_portal_query($db, 'DELETE FROM pwg_portal_' . $table . ' WHERE ticket_id IN (SELECT id FROM pwg_portal_tickets WHERE customer_id=?)', [$id]);
            }
            foreach (['assignments','cable_requests','resets','documents','tickets','rfq','orders'] as $table) {
                pwg_portal_query($db, 'DELETE FROM pwg_portal_' . $table . ' WHERE customer_id=?', [$id]);
            }
            pwg_portal_query($db, 'DELETE FROM pwg_portal_customers WHERE id=?', [$id]);
            pwg_portal_audit($db, $ctx, 'customer.deleted', $id);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        $cleanupFailed = false;
        foreach ($documents as $document) {
            $key = $document['storage_key'];
            if (!preg_match('/\\A[a-f0-9]{64}\\z/D', $key)) { $cleanupFailed = true; continue; }
            $file = $storage . '/' . $key;
            if (is_file($file) && !unlink($file)) { $cleanupFailed = true; error_log('PWG portal: deleted customer document requires storage cleanup.'); }
        }
        unset($_SESSION['pwg_portal_recovery']);
        pwg_portal_flash($cleanupFailed ? 'Account deleted. Some private document files require staff storage cleanup.' : 'Customer account and portal history deleted. Production cables and measurements are unchanged.');
        pwg_portal_redirect('admin');
    }
    if ($action === 'admin_customer') {
        $id = pwg_portal_input('customer_id', 32); $status = pwg_portal_input('status', 16);
        if (!in_array($status, ['approved', 'pending', 'suspended'], true)) throw new InvalidArgumentException('Invalid account status.');
        if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_customers WHERE id=?', [$id])) throw new InvalidArgumentException('Customer not found.');
        pwg_portal_query($db, 'UPDATE pwg_portal_customers SET status=?,approved_at=?,auth_version=auth_version+1 WHERE id=?', [$status, $status === 'approved' ? pwg_portal_now() : null, $id]);
        pwg_portal_audit($db, $ctx, 'customer.' . $status, $id); pwg_portal_flash('Customer access updated.'); pwg_portal_redirect('admin');
    }
    if ($action === 'admin_reset') {
        $id = pwg_portal_input('customer_id', 32);
        if (!pwg_portal_one($db, 'SELECT id FROM pwg_portal_customers WHERE id=?', [$id])) throw new InvalidArgumentException('Customer not found.');
        $_SESSION['pwg_portal_recovery'] = ['customer_id' => $id, 'token' => pwg_portal_reset_create($db, $id)];
        pwg_portal_audit($db, $ctx, 'customer.recovery_created', $id); pwg_portal_redirect('admin');
    }
    if ($action === 'admin_order') {
        $customer = pwg_portal_customer($db, pwg_portal_input('customer_id', 32));
        $id = pwg_portal_input('order_id', 32, false); $number = pwg_portal_input('order_number', 80);
        $existing = $id !== '' ? pwg_portal_owner($db, 'orders', $id, $ctx) : null;
        if ($id !== '' && (!$existing || $existing['customer_id'] !== $customer['id'])) throw new InvalidArgumentException('The customer on an existing order cannot be changed.');
        $status = pwg_portal_input('status', 24);
        if (!in_array($status, ['acknowledged', 'in_production', 'shipped', 'delivered', 'on_hold'], true)) throw new InvalidArgumentException('Invalid order status.');
        $currency = pwg_portal_input('currency', 3); if (!in_array($currency, ['USD', 'EUR', 'GBP'], true)) throw new InvalidArgumentException('Invalid currency.');
        $total = pwg_portal_input('total', 16, false);
        if ($total !== '' && (!preg_match('/\A\d{1,12}(?:\.\d{1,2})?\z/D', $total) || (float)$total > 999999999999.99)) throw new InvalidArgumentException('Enter a valid order total.');
        $date = pwg_portal_input('estimated_ship_date', 10, false);
        if ($date !== '' && (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $date) || date('Y-m-d', (int)strtotime($date)) !== $date)) throw new InvalidArgumentException('Enter a valid shipment date.');
        $tracking = pwg_portal_input('tracking_url', 2000, false);
        if ($tracking !== '' && (!filter_var($tracking, FILTER_VALIDATE_URL) || parse_url($tracking, PHP_URL_SCHEME) !== 'https' || parse_url($tracking, PHP_URL_USER) !== null)) throw new InvalidArgumentException('Tracking links must use HTTPS.');
        $values = [$number, pwg_portal_input('customer_po', 100, false), $status, $currency, $total === '' ? null : $total, $date, $tracking, pwg_portal_input('notes', 4000, false), pwg_portal_now()];
        if ($existing) pwg_portal_query($db, 'UPDATE pwg_portal_orders SET order_number=?,customer_po=?,status=?,currency=?,total=?,estimated_ship_date=?,tracking_url=?,notes=?,updated_at=? WHERE id=?', [...$values, $id]);
        else { $id = pwg_portal_id(); pwg_portal_query($db, 'INSERT INTO pwg_portal_orders (order_number,customer_po,status,currency,total,estimated_ship_date,tracking_url,notes,updated_at,id,customer_id,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [...$values, $id, $customer['id'], pwg_portal_now()]); }
        pwg_portal_audit($db, $ctx, 'order.saved', $id); pwg_portal_flash('Order saved.'); pwg_portal_redirect('admin-orders');
    }
    if ($action === 'cable_measurement_pdf') {
        $user = pwg_portal_require_customer($ctx);
        $scope = pwg_portal_input('scope', 16);
        $authorized = array_column(pwg_portal_cables($db, $user['id']), null, 'serial_number');
        if ($scope === 'all') {
            $selected = $authorized;
        } elseif ($scope === 'selected') {
            $serials = $_POST['serials'] ?? [];
            if (!is_array($serials) || !array_is_list($serials)) throw new InvalidArgumentException('Choose cables from your account.');
            $selected = [];
            foreach ($serials as $serial) {
                if (!is_string($serial) || !isset($authorized[$serial])) {
                    http_response_code(403); throw new InvalidArgumentException('Choose cables from your account.');
                }
                $selected[$serial] = $authorized[$serial];
            }
        } else {
            throw new InvalidArgumentException('Choose selected cables or all cables.');
        }
        if (!$selected) throw new InvalidArgumentException('Select at least one cable to download.');
        pwg_portal_rate($db, 'cable_pdf:' . $user['id'], 10);
        require_once __DIR__ . '/measurements.php';
        require_once __DIR__ . '/measurement-pdf.php';
        $root = $ctx['test'] ? ($ctx['config']['portal_test_measurements'] ?? null) : null;
        $report = new PwgMeasurementPdf();
        foreach ($selected as $cable) {
            pwg_pdf_add_cable($report, $cable, pwg_measurement_read($cable['serial_number'], $root));
        }
        $report->download();
    }
    if ($action === 'cable_request') {
        $customer = pwg_portal_require_customer($ctx);
        $qr = pwg_portal_input('cable_qr', 180, false);
        if ($qr === '') {
            $serial = pwg_portal_serial(pwg_portal_input('serial_number', 32));
        } else {
            // A label is a published PWG capability URL, never a URL to fetch.
            // Resolve it server-side; the request still grants no assignment.
            pwg_portal_rate($db, 'cable_qr:' . $customer['id'], 12);
            if (!preg_match('~\Ahttps://(?:www\.)?(?:pwgquantum\.com|phononicwaveguides\.com)/c/([a-f0-9]{32})(?:/report)?/?\z~D', $qr, $match)) {
                throw new InvalidArgumentException('Scan a PWG cable label or enter the printed serial number.');
            }
            $labeled = pwg_portal_one($db, 'SELECT serial_number FROM pwg_cables WHERE public_token=?', [$match[1]]);
            if (!$labeled) throw new InvalidArgumentException('Scan a PWG cable label or enter the printed serial number.');
            $serial = pwg_portal_serial($labeled['serial_number']);
        }
        if (pwg_portal_one($db, 'SELECT customer_id FROM pwg_portal_assignments WHERE customer_id=? AND serial_number=?', [$customer['id'], $serial])) {
            pwg_portal_flash('This cable is already in your account.'); pwg_portal_redirect('cables');
        }
        pwg_portal_rate($db, 'cable_request:' . $customer['id'], 12);
        // Manual serial entry never looks up an unassigned cable.
        $duplicate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE id=id' : ' ON CONFLICT (customer_id,serial_number) DO NOTHING';
        $id = pwg_portal_id();
        $inserted = pwg_portal_query($db, "INSERT INTO pwg_portal_cable_requests
            (id,customer_id,serial_number,status,created_at) VALUES (?,?,?,'pending',?)" . $duplicate,
            [$id, $customer['id'], $serial, pwg_portal_now()])->rowCount();
        if ($inserted) pwg_portal_audit($db, $ctx, 'cable.requested', $id);
        pwg_portal_flash($inserted ? 'Request sent to PWG for review.' : 'A request for this serial is already in your request history.');
        pwg_portal_redirect('cables');
    }
    if ($action === 'admin_assign' || $action === 'admin_cable_review') {
        $review = $action === 'admin_cable_review';
        $request = null;
        if ($review) {
            $request = pwg_portal_one($db, "SELECT * FROM pwg_portal_cable_requests WHERE id=? AND status='pending'",
                [pwg_portal_input('request_id', 32)]);
            if (!$request) throw new InvalidArgumentException('This request is no longer pending.');
            $decision = pwg_portal_input('decision', 16);
            if (!in_array($decision, ['approved', 'declined'], true)) throw new InvalidArgumentException('Select a decision.');
        }
        $db->beginTransaction();
        try {
            if ($review && $decision === 'declined') {
                $changed = pwg_portal_query($db, "UPDATE pwg_portal_cable_requests SET status='declined',reviewed_at=? WHERE id=? AND status='pending'",
                    [pwg_portal_now(), $request['id']])->rowCount();
                if (!$changed) throw new InvalidArgumentException('This request is no longer pending.');
                pwg_portal_audit($db, $ctx, 'cable.request_declined', $request['id']);
            } else {
                $customer = pwg_portal_customer($db, $review ? $request['customer_id'] : pwg_portal_input('customer_id', 32));
                $serial = $review ? $request['serial_number'] : pwg_portal_serial(pwg_portal_input('serial_number', 32));
                $cable = pwg_portal_one($db, 'SELECT serial_number FROM pwg_cables WHERE serial_number=?', [$serial]);
                if (!$cable) throw new InvalidArgumentException('Select a serial number that exists in Cable Admin.');
                $canonical = $cable['serial_number'];
                $order = $review ? null : pwg_portal_order_for_customer($db, pwg_portal_input('order_id', 32, false), $customer['id']);
                if ($review) {
                    $changed = pwg_portal_query($db, "UPDATE pwg_portal_cable_requests SET status='approved',reviewed_at=? WHERE id=? AND status='pending'",
                        [pwg_portal_now(), $request['id']])->rowCount();
                    if (!$changed) throw new InvalidArgumentException('This request is no longer pending.');
                } else {
                    pwg_portal_query($db, "UPDATE pwg_portal_cable_requests SET status='approved',reviewed_at=? WHERE customer_id=? AND serial_number=? AND status='pending'",
                        [pwg_portal_now(), $customer['id'], $serial]);
                }
                // An approval without an order must not remove an existing order link.
                $duplicate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? ' ON DUPLICATE KEY UPDATE order_id=COALESCE(VALUES(order_id),order_id)'
                    : ' ON CONFLICT (customer_id,serial_number) DO UPDATE SET order_id=COALESCE(excluded.order_id,pwg_portal_assignments.order_id)';
                pwg_portal_query($db, 'INSERT INTO pwg_portal_assignments (customer_id,serial_number,order_id,created_at) VALUES (?,?,?,?)' . $duplicate,
                    [$customer['id'], $canonical, $order, pwg_portal_now()]);
                pwg_portal_audit($db, $ctx, $review ? 'cable.request_approved' : 'cable.assigned', $review ? $request['id'] : $canonical);
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        pwg_portal_flash(!$review ? 'Cable assigned.' : ($decision === 'approved' ? 'Request approved and cable assigned.' : 'Request declined.'));
        pwg_portal_redirect('admin-cables');
    }
    if ($action === 'admin_unassign') {
        $customer = pwg_portal_input('customer_id', 32); $serial = pwg_portal_input('serial_number', 32);
        pwg_portal_query($db, 'DELETE FROM pwg_portal_assignments WHERE customer_id=? AND serial_number=?', [$customer, $serial]);
        pwg_portal_audit($db, $ctx, 'cable.unassigned', $serial); pwg_portal_flash('Cable removed from this customer account.'); pwg_portal_redirect('admin-cables');
    }
    if ($action === 'admin_document') {
        $customer = pwg_portal_customer($db, pwg_portal_input('customer_id', 32));
        $order = pwg_portal_order_for_customer($db, pwg_portal_input('order_id', 32, false), $customer['id']);
        $title = pwg_portal_input('title', 200); $category = pwg_portal_input('category', 40);
        if (!in_array($category, ['Invoice', 'Order acknowledgment', 'Test report', 'Specification', 'Other'], true)) throw new InvalidArgumentException('Invalid document category.');
        $file = $_FILES['document'] ?? null;
        if (!is_array($file) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('Choose a PDF to upload.');
        $size = filesize($file['tmp_name']);
        if (!$size || $size > 10 * 1024 * 1024 || file_get_contents($file['tmp_name'], false, null, 0, 5) !== '%PDF-') throw new InvalidArgumentException('Upload a valid PDF no larger than 10 MB.');
        $key = bin2hex(random_bytes(32)); $target = pwg_portal_storage($ctx['config']) . '/' . $key;
        if (!move_uploaded_file($file['tmp_name'], $target)) throw new RuntimeException('The document could not be stored.');
        chmod($target, 0600); $id = pwg_portal_id();
        try { pwg_portal_query($db, 'INSERT INTO pwg_portal_documents (id,customer_id,order_id,title,category,original_name,storage_key,size_bytes,created_at) VALUES (?,?,?,?,?,?,?,?,?)', [$id, $customer['id'], $order, $title, $category, substr(basename((string)($file['name'] ?? 'document.pdf')), 0, 255), $key, $size, pwg_portal_now()]); }
        catch (Throwable $e) { unlink($target); throw $e; }
        pwg_portal_audit($db, $ctx, 'document.uploaded', $id); pwg_portal_flash('Document uploaded.'); pwg_portal_redirect('admin-documents');
    }
    if (in_array($action, ['ticket_create', 'quote_request'], true)) {
        $user = pwg_portal_require_customer($ctx);
        $quote = $action === 'quote_request';
        if ($quote) {
            $subject = 'Quote request: ' . pwg_portal_input('subject', 160);
            $details = pwg_portal_input('details', 8000);
            $reference = pwg_portal_input('reference', 100, false);
            $neededBy = pwg_portal_input('needed_by', 10, false);
            if ($neededBy !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $neededBy);
                if (!$date || $date->format('Y-m-d') !== $neededBy) throw new InvalidArgumentException('Enter a valid requested delivery date.');
            }
            $body = "Requested items and quantities:\n" . $details
                . ($reference === '' ? '' : "\n\nCustomer reference: " . $reference)
                . ($neededBy === '' ? '' : "\nRequested delivery date: " . $neededBy);
        } else {
            $subject = pwg_portal_input('subject', 200);
            $body = pwg_portal_input('message', 10000);
        }
        pwg_portal_rate($db, 'ticket:' . $user['id'], 15); $id = pwg_portal_id();
        $db->beginTransaction();
        try {
            pwg_portal_query($db, 'INSERT INTO pwg_portal_tickets (id,customer_id,subject,status,created_at,updated_at) VALUES (?,?,?,\'open\',?,?)', [$id, $user['id'], $subject, pwg_portal_now(), pwg_portal_now()]);
            pwg_portal_query($db, 'INSERT INTO pwg_portal_messages (id,ticket_id,author,body,created_at) VALUES (?,?,?,?,?)', [pwg_portal_id(), $id, $user['id'], $body, pwg_portal_now()]); $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        if ($quote) pwg_portal_flash('Quote request sent to PWG. This is not an order. Check this conversation for replies.');
        pwg_portal_redirect('ticket', ['id' => $id]);
    }
    if ($action === 'admin_quote_terms') {
        $id = pwg_portal_input('ticket_id', 32);
        $ticket = pwg_portal_owner($db, 'tickets', $id, $ctx);
        if (!$ticket || !str_starts_with($ticket['subject'], 'Quote request: ')) {
            http_response_code(404); throw new InvalidArgumentException('Quote request not found.');
        }
        $number = pwg_portal_input('quote_number', 80, false);
        $until = pwg_portal_input('valid_until', 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $until);
        if (!$date || $date->format('Y-m-d') !== $until) throw new InvalidArgumentException('Enter a valid quote expiration date.');
        $onDuplicate = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE quote_number=VALUES(quote_number),valid_until=VALUES(valid_until),updated_at=VALUES(updated_at)'
            : ' ON CONFLICT(ticket_id) DO UPDATE SET quote_number=excluded.quote_number,valid_until=excluded.valid_until,updated_at=excluded.updated_at';
        $db->beginTransaction();
        try {
            $now = pwg_portal_now();
            pwg_portal_query($db, 'INSERT INTO pwg_portal_quote_terms (ticket_id,quote_number,valid_until,updated_at) VALUES (?,?,?,?)' . $onDuplicate, [$id,$number,$until,$now]);
            pwg_portal_query($db, 'UPDATE pwg_portal_tickets SET updated_at=? WHERE id=?', [$now,$id]);
            pwg_portal_audit($db, $ctx, 'quote.terms_saved', $id);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        pwg_portal_flash('Quote validity saved and visible to this customer.');
        pwg_portal_redirect('ticket', ['id'=>$id]);
    }
    if ($action === 'ticket_reply') {
        if (!$ctx['admin']) pwg_portal_require_customer($ctx);
        $ticket = pwg_portal_owner($db, 'tickets', pwg_portal_input('ticket_id', 32), $ctx);
        if (!$ticket) { http_response_code(404); throw new InvalidArgumentException('Support request not found.'); }
        $body = pwg_portal_input('message', 10000);
        pwg_portal_rate($db, 'reply:' . ($ctx['customer']['id'] ?? 'admin'), 40);
        $status = $ctx['admin'] ? pwg_portal_input('status', 24) : 'open';
        if (!in_array($status, ['open', 'waiting_for_customer', 'resolved'], true)) throw new InvalidArgumentException('Invalid request status.');
        $db->beginTransaction();
        try {
            pwg_portal_query($db, 'INSERT INTO pwg_portal_messages (id,ticket_id,author,body,created_at) VALUES (?,?,?,?,?)', [pwg_portal_id(), $ticket['id'], $ctx['admin'] ? 'admin' : $ctx['customer']['id'], $body, pwg_portal_now()]);
            pwg_portal_query($db, 'UPDATE pwg_portal_tickets SET status=?,updated_at=? WHERE id=?', [$status, pwg_portal_now(), $ticket['id']]); $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        pwg_portal_redirect('ticket', ['id' => $ticket['id']]);
    }
    if ($action === 'change_password') {
        if (!$ctx['customer']) pwg_portal_redirect('login');
        $user = pwg_portal_one($db, 'SELECT password_hash FROM pwg_portal_customers WHERE id=?', [$ctx['customer']['id']]);
        $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        pwg_portal_rate($db, 'password:' . $ctx['customer']['id'], 10);
        if (!$user || !password_verify($current, $user['password_hash'])) throw new InvalidArgumentException('The current password is incorrect.');
        $password = pwg_portal_password();
        pwg_portal_query($db, 'UPDATE pwg_portal_customers SET password_hash=?,auth_version=auth_version+1 WHERE id=?', [password_hash($password, PASSWORD_DEFAULT), $ctx['customer']['id']]);
        $_SESSION['pwg_customer_version'] = (int)$ctx['customer']['auth_version'] + 1; session_regenerate_id(true);
        pwg_portal_flash('Password updated. Other sessions have been signed out.'); pwg_portal_redirect('account');
    }
    throw new InvalidArgumentException('Unknown action.');
}
function pwg_portal_download(array $ctx, string $id): never {
    $doc = pwg_portal_owner($ctx['db'], 'documents', $id, $ctx);
    if (!$doc || !preg_match('/\A[a-f0-9]{64}\z/D', $doc['storage_key'])) { http_response_code(404); exit('Document not found.'); }
    $path = pwg_portal_storage($ctx['config']) . '/' . $doc['storage_key'];
    if (!is_file($path)) { http_response_code(404); exit('Document not found.'); }
    session_write_close();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="document.pdf"; filename*=UTF-8\'\'' . rawurlencode($doc['original_name']));
    header('Content-Length: ' . filesize($path)); readfile($path); exit;
}

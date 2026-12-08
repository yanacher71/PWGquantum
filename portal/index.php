<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/customer-portal.php';
try { $ctx = pwg_portal_start(); }
catch (Throwable $e) {
    error_log('PWG portal initialization: ' . $e->getMessage());
    http_response_code(503); header('Cache-Control: no-store'); header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PWG Customer Portal</title><link rel="stylesheet" href="/portal/assets/portal.css"><main class="auth-card"><h1>Customer Portal</h1><p>The portal is temporarily unavailable. Please contact <a href="mailto:info@pwgquantum.com">info@pwgquantum.com</a>.</p><a href="/">Return to PWG Quantum</a></main></html>'; exit;
}
$db = $ctx['db'];
$page = $_GET['page'] ?? ($ctx['admin'] ? 'admin' : ($ctx['customer'] ? 'dashboard' : 'login'));
if (!is_string($page)) { http_response_code(400); exit('Invalid page.'); }
$public = ['login', 'register', 'reset', 'admin-login', 'help', 'quote-configurator', 'quote-verify'];
if ($page === 'pending') {
    if (!$ctx['customer']) pwg_portal_redirect('login');
    if ($ctx['customer']['status'] === 'approved') pwg_portal_redirect('dashboard');
} elseif (str_starts_with($page, 'admin')) {
    if ($page !== 'admin-login' && !$ctx['admin']) pwg_portal_redirect('admin-login');
} elseif (!in_array($page, $public, true)) {
    if ($ctx['admin'] && $page !== 'ticket' && $page !== 'download') pwg_portal_redirect('admin');
    if (!$ctx['admin']) pwg_portal_require_customer($ctx);
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 12 * 1024 * 1024) { http_response_code(413); $error = 'The upload exceeds 12 MB.'; }
    else {
        try { pwg_portal_action($ctx); }
        catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        catch (Throwable $e) {
            error_log('PWG portal action: ' . $e->getMessage());
            $error = 'The change could not be saved. Check the values and try again.';
        }
    }
}
if ($page === 'download') {
    pwg_portal_download($ctx, is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
}
$selectedRecord = null;
if (in_array($page, ['order', 'ticket'], true)) {
    $selectedRecord = pwg_portal_owner($db, $page === 'order' ? 'orders' : 'tickets', is_string($_GET['id'] ?? null) ? $_GET['id'] : '', $ctx);
    if (!$selectedRecord) http_response_code(404);
}
$flash = $_SESSION['pwg_portal_flash'] ?? ''; unset($_SESSION['pwg_portal_flash']);
require dirname(__DIR__) . '/includes/customer-portal-view.php';

<?php
declare(strict_types=1);
/** Front controller: every request that is not a file on disk comes here. */
foreach (['core', 'install', 'contacts', 'messages', 'billing', 'api_platform', 'api_business', 'public_pages', 'mcp', 'connect'] as $f) require __DIR__ . "/../app/$f.php";
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: strict-origin-when-cross-origin'); header('X-Frame-Options: SAMEORIGIN');
function out(mixed $x, int $c = 200): never { http_response_code($c); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
try {
    if (installed()) {
        date_default_timezone_set(platform_tz());
        if ($path === '/auxora-connect' || $path === '/auxora-connect.php') connect_serve();
        if (preg_match('#^/mcp/(\d+)-([a-f0-9]{40})$#', $path, $m)) { try { use_ws((int) $m[1]); } catch (Fail) { out(['error' => 'not found'], 404); } $k = is_demo() ? str_repeat('0', 40) : setting('mcp_token'); if ($k === '' || !hash_equals($k, $m[2])) out(['error' => 'not found'], 404); mcp_serve(); exit; }
        if (preg_match('#^/(u|r|c)/(\d+)-(\d+)-([a-f0-9]{24})$#', $path, $m)) public_link($m[1], (int) $m[2], (int) $m[3], $m[4]);
        if (preg_match('#^/(f|w)/(\d+)-(\d+)$#', $path, $m)) { use_ws((int) $m[2]); $f = row('SELECT * FROM forms WHERE id=? AND active=1', [(int) $m[3]]); if (!$f || !sub_ok(Ws::$row)) { if ($m[1] === 'w') { http_response_code(404); exit; } page('Closed', '<h1>This form is closed</h1>'); } $m[1] === 'w' ? widget_js($f) : signup_form($f, isset($_GET['embed'])); }
        if (preg_match('#^/hook/meta/(\d+)$#', $path, $m)) {
            use_ws((int) $m[1]); if ($_SERVER['REQUEST_METHOD'] === 'GET') { $k = setting('meta_verify'); if ($k !== '' && hash_equals($k, (string) ($_GET['hub_verify_token'] ?? ''))) { header('Content-Type: text/plain'); exit(preg_replace('/[^\w-]/', '', (string) ($_GET['hub_challenge'] ?? ''))); } http_response_code(403); exit; }
            $raw = file_get_contents('php://input'); $sec = setting('meta_app_secret'); if ($sec === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $sec), (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) out(['error' => 'bad signature'], 403);
            db()->beginTransaction(); meta_webhook(json_decode($raw, true) ?: []); db()->commit(); count_contacts(); out(['ok' => true]);
        }
        if ($path === '/api/v1/contacts') {
            if (!preg_match('/^Bearer rk_(\d+)_([a-f0-9]{40})$/', $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '', $m)) out(['error' => 'Send your API key as a Bearer token'], 401); try { use_ws((int) $m[1]); } catch (Fail) { out(['error' => 'Invalid key'], 401); } if (setting('api_key') === '' || !hash_equals(setting('api_key'), $m[2])) out(['error' => 'Invalid key'], 401); need_plan('api');
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'Use POST'], 405); if (is_demo()) throw new Fail('This is a demo'); $j = json_decode(file_get_contents('php://input'), true); if (!is_array($j)) throw new Fail('Send JSON'); $list = array_is_list($j) ? $j : [$j]; if (count($list) > 500) throw new Fail('Send up to 500 contacts at a time'); $r = [];
            db()->beginTransaction(); foreach ($list as $c) { $c = (array) $c; $ok = ($c['consent'] ?? false) === true; $r[] = save_contact(array_intersect_key($c, array_flip(['name', 'phone', 'email', 'city', 'tags'])) + ['source' => 'api', 'mail_ok' => $ok, 'wa_ok' => $ok]); } db()->commit(); count_contacts(); out(['contacts' => $r]);
        }
        if (preg_match('#^/pay/(\d+)$#', $path, $m)) { if ($p = crow('SELECT * FROM payments WHERE id=?', [(int) $m[1]])) try { verify_payment($p); } catch (Fail) { } header('Location: /#billing'); exit; }
    }
    $in = installed() && preg_match('#^/auxora-in/([a-f0-9]{48})$#', $path, $m) ? $m[1] : '';
    if ($in === '' && !str_starts_with($path, '/api/')) { if (preg_match('#\.\w+$#', $path)) { http_response_code(404); exit('Not found'); } header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-cache'); $t = installed() ? app_name() : 'Install'; echo strtr(file_get_contents(__DIR__ . '/app.html'), ['%APP%' => h($t), '%TAG%' => h(installed() ? conf('tagline', 'WhatsApp and mail that bring customers back') : ''), '%V%' => VERSION . '-' . filemtime(__DIR__ . '/assets/app.js')]); exit; }

    session_set_cookie_params(['lifetime' => 1209600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);
    if (!is_dir(STORE . '/sessions')) @mkdir(STORE . '/sessions', 0700, true); ini_set('session.save_path', STORE . '/sessions'); ini_set('session.gc_maxlifetime', '1209600'); ini_set('session.use_strict_mode', '1'); session_name('reach'); session_start();
    if ($in !== '') { header('Referrer-Policy: no-referrer'); $x = connect_enter($in); if (!$x) { http_response_code(410); exit('This link has been used or is too old. Open it again from Auxora Control.'); } session_regenerate_id(true); $_SESSION = $x; header('Location: /#' . (isset($x['as']) ? 'home' : 's-home')); exit; }
    $do = substr($path, 5); $ip = $_SERVER['REMOTE_ADDR'] ?? ''; $b = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_POST;
    // Downloads are plain links; everything else needs our header, which other sites cannot send.
    $dl = $_SERVER['REQUEST_METHOD'] === 'GET' && in_array($do, ['b/export', 's/backup'], true); if ($dl) $b = $_GET; elseif (($_SERVER['HTTP_X_REACH'] ?? '') !== '1') throw new Fail('Invalid request', 403);
    if (!installed()) { if ($do === 'install') { install($b); $_SESSION['uid'] = (int) cval('SELECT id FROM users WHERE super=1'); out(['ok' => true]); } out(['install' => true, 'requirements' => requirements(), 'zones' => DateTimeZone::listIdentifiers()]); }

    $u = isset($_SESSION['uid']) ? crow('SELECT id,name,email,super,verified FROM users WHERE id=? AND active=1', [$_SESSION['uid']]) : null; $as = $u && $u['super'] ? (int) ($_SESSION['as'] ?? 0) : 0;
    $mine = $u ? crows("SELECT w.id,w.name,m.role FROM members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.user_id=? AND w.status='active' ORDER BY w.id", [$u['id']]) : [];
    $cur = $as && ($x = crow('SELECT id,name FROM workspaces WHERE id=?', [$as])) ? $x + ['role' => 'owner'] : ($mine[array_search((int) ($_SESSION['wid'] ?? 0), array_column($mine, 'id'))] ?? null);
    if ($do === 'me') {
        if ($u && !is_demo()) cq('UPDATE users SET seen_at=? WHERE id=?', [cnow(), $u['id']]); $info = ['app' => app_name(), 'tagline' => conf('tagline', 'WhatsApp and mail that bring customers back'), 'support' => conf('support_email'), 'register' => conf('register_on', '1') === '1' && !is_demo(), 'landing' => conf('landing_on', '1') === '1', 'trial' => (int) conf('trial_days', '14'), 'demo' => is_demo(), 'terms' => conf('terms'), 'privacy' => conf('privacy')];
        $blocked = $u && !$u['super'] && !$mine && cval("SELECT 1 FROM members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.user_id=? AND w.status='suspended'", [$u['id']]);
        if ($cur) { $w = use_ws((int) $cur['id']); $cur += ['ok' => sub_ok($w), 'ends_at' => $w['ends_at'], 'kind' => $w['kind'], 'currency' => $w['currency'], 'plan' => plan_of($w)['name']]; use_ws(null); }
        out(['user' => $u, 'business' => $cur, 'businesses' => $mine, 'as' => (bool) $as, 'blocked' => (bool) $blocked, 'info' => $info, 'plans' => $u ? [] : ['currency' => conf('currency', 'USD'), 'rows' => crows('SELECT * FROM plans WHERE active=1 ORDER BY sort, month')], 'notices' => $u ? crows('SELECT id,title,body FROM notices WHERE active=1 ORDER BY id DESC LIMIT 3') : []]);
    }
    $enter = function (int $id): never { session_regenerate_id(true); $_SESSION = ['uid' => $id]; out(['ok' => true]); };
    switch ($do) {
        case 'login':
            too_many("login:$ip", 12); $e = strtolower(trim((string) ($b['email'] ?? ''))); too_many("login:$e", 12); $x = crow('SELECT * FROM users WHERE email=?', [$e]);
            if (!password_verify((string) ($b['password'] ?? ''), $x['pass'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG') || !$x) { attempt("login:$ip"); attempt("login:$e"); throw new Fail('Wrong email or password', 401); } if (!$x['active']) throw new Fail('This account is turned off', 403); $enter((int) $x['id']);
        case 'register':
            if (conf('register_on', '1') !== '1' || is_demo()) throw new Fail('New signups are closed', 403); too_many("signup:$ip", 6, 3600); attempt("signup:$ip"); $id = make_user($b['name'] ?? '', $b['email'] ?? '', $b['password'] ?? '');
            try { make_business($b['business'] ?? '', $id, $b['timezone'] ?? ''); } catch (Throwable $x) { cq('DELETE FROM users WHERE id=?', [$id]); throw $x; } send_token($id, 'verify'); audit($b['name'], 'Signed up'); $enter($id);
        case 'forgot': too_many("forgot:$ip", 5, 3600); attempt("forgot:$ip"); if ($x = crow('SELECT id FROM users WHERE email=? AND active=1', [strtolower(trim((string) ($b['email'] ?? '')))])) if (!is_demo()) send_token((int) $x['id'], 'reset'); out(['ok' => true, 'mail' => conf('smtp_host') !== '']);
        case 'reset': $x = use_token($b, 'reset'); if (is_demo()) throw new Fail('This is a demo'); if (strlen($b['password'] ?? '') < 8) throw new Fail('Use a password with at least 8 characters'); cq("UPDATE users SET pass=?, token='', verified=1 WHERE id=?", [password_hash($b['password'], PASSWORD_DEFAULT), $x['id']]); $enter((int) $x['id']);
        case 'verify': $x = use_token($b, 'verify'); cq("UPDATE users SET verified=1, token='' WHERE id=?", [$x['id']]); out(['ok' => true, 'gift' => apply_gift($x)]);
        case 'logout': $_SESSION = []; session_destroy(); out(['ok' => true]);
    }
    if (!$u) throw new Fail('Please sign in', 401);
    switch ($do) {
        case 'profile': if (is_demo()) throw new Fail('This is a demo. Changes are turned off.'); if (trim($b['name'] ?? '') === '') throw new Fail('Add your name'); if (($b['password'] ?? '') !== '') { if (!password_verify($b['old'] ?? '', (string) cval('SELECT pass FROM users WHERE id=?', [$u['id']]))) throw new Fail('The current password is wrong'); if (strlen($b['password']) < 8) throw new Fail('Use a password with at least 8 characters'); cq('UPDATE users SET pass=? WHERE id=?', [password_hash($b['password'], PASSWORD_DEFAULT), $u['id']]); } cq('UPDATE users SET name=? WHERE id=?', [mb_substr(trim($b['name']), 0, 80), $u['id']]); out(['ok' => true]);
        case 'resend': too_many("resend:{$u['id']}", 3, 3600); attempt("resend:{$u['id']}"); send_token((int) $u['id'], 'verify'); out(['ok' => true]);
        case 'switch': if (!in_array((int) $b['id'], array_column($mine, 'id'))) throw new Fail('Business not found', 404); $_SESSION['wid'] = (int) $b['id']; out(['ok' => true]);
        case 'enter': if (!$u['super']) throw new Fail('Not allowed', 403); $_SESSION['as'] = (int) (s_business($b, $u)['id']); audit($u['name'], 'Opened the business panel', $_SESSION['as']); out(['ok' => true]);
        case 'leave': unset($_SESSION['as']); out(['ok' => true]);
    }
    session_write_close();
    if (!preg_match('#^(b|s)/([a-z_]+)$#', $do, $m) || !function_exists($do = "$m[1]_$m[2]")) throw new Fail('Not found', 404); $act = $m[2];
    // The public demo is read-only.
    $write = preg_match('/^(save|delete|add|remove|import|upload|new|send|stop|submit|sync|test|reply|checkout|give|decide|backup)/', $act); if (is_demo() && ($write || $act === 'export')) throw new Fail('This is a demo. Changes are turned off.', 403);
    if ($m[1] === 's') { if (!$u['super']) throw new Fail('Not allowed', 403); out($do($b, $u)); }
    if (!$cur) throw new Fail('No business selected', 403); use_ws((int) $cur['id']);
    $admin = ['delete_template', 'submit_template', 'test', 'send_campaign', 'stop_campaign', 'save_automation', 'delete_automation', 'delete_media', 'delete_contact', 'delete_segment', 'delete_form', 'export', 'settings', 'save_settings', 'sync', 'new_key', 'team', 'add_member', 'remove_member', 'billing', 'quote', 'checkout', 'sync_templates'];
    if ($cur['role'] === 'staff' && in_array($act, $admin, true)) throw new Fail('Only an admin can do this', 403);
    out($do($b, $u));
} catch (Fail $e) { out(['error' => $e->getMessage()], $e->status); }
catch (Throwable $e) { foreach (Ws::$pool as $d) if ($d->inTransaction()) $d->rollBack(); error_log((string) $e); out(['error' => 'Something went wrong on the server. Please try again.'], 500); }

function send_token(int $id, string $for): void
{
    $u = crow('SELECT * FROM users WHERE id=?', [$id]); $t = bin2hex(random_bytes(20)); cq('UPDATE users SET token=?, token_until=? WHERE id=?', [hash('sha256', "$for:$t"), time() + ($for === 'reset' ? 3600 : 172800), $id]);
    $for === 'reset' ? system_mail($u['email'], 'Reset your password', "Hi {$u['name']}, use this button within one hour to choose a new password. If you did not ask for it, ignore this mail.", 'Choose a new password', base_url() . "/#reset-$id-$t") : system_mail($u['email'], 'Confirm your email', "Hi {$u['name']}, please confirm your email address.", 'Confirm email', base_url() . "/#verify-$id-$t");
}
function use_token(array $b, string $for): array { too_many('token:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 20); $x = crow('SELECT * FROM users WHERE id=? AND active=1', [(int) ($b['id'] ?? 0)]); if (!$x || $x['token'] === '' || $x['token_until'] < time() || !hash_equals($x['token'], hash('sha256', "$for:" . ($b['token'] ?? '')))) { attempt('token:' . ($_SERVER['REMOTE_ADDR'] ?? '')); throw new Fail('This link has expired. Ask for a new one.'); } return $x; }

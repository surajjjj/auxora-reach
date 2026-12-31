<?php
/**
 * Auxora Connect 1: lets Auxora Control (the main super admin) manage a product.
 *
 * Copy this one file into a product, add a route to it and answer the actions listed in CONNECT.md:
 *
 *     auxora_connect($secret, $folder, ['info' => fn($b) => [...], 'customers' => fn($b) => [...], ...]);
 *
 * Every call is signed with the product's secret key, is valid for five minutes and works once.
 * With an empty key the connection is off and the address answers 404.
 */
class ConnectError extends Exception {}

function auxora_connect(string $secret, string $folder, array $actions): never
{
    $say = function (array $x, int $code = 200): never { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); exit; };
    if (strlen($secret) < 32) $say(['error' => 'Not found'], 404);
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $say(['error' => 'Use POST'], 405);
    $body = (string) file_get_contents('php://input', false, null, 0, 1000001);
    $time = (string) ($_SERVER['HTTP_X_AUXORA_TIME'] ?? ''); $once = (string) ($_SERVER['HTTP_X_AUXORA_ONCE'] ?? ''); $sign = (string) ($_SERVER['HTTP_X_AUXORA_SIGN'] ?? '');
    if (strlen($body) > 1000000 || !ctype_digit($time) || !preg_match('/^[a-f0-9]{32}$/', $once) || !hash_equals(hash_hmac('sha256', "$time.$once.$body", $secret), $sign)) $say(['error' => 'The key does not match'], 401);
    if (abs(time() - (int) $time) > 300) $say(['error' => 'The clocks of the two servers differ by more than 5 minutes'], 401);
    // Remember each call for ten minutes so a copied request cannot be sent again.
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) $say(['error' => 'The connection folder cannot be written'], 500);
    foreach (glob("$folder/*.once") ?: [] as $f) if (@filemtime($f) < time() - 700) @unlink($f);
    $f = @fopen("$folder/$once.once", 'x'); if (!$f) $say(['error' => is_file("$folder/$once.once") ? 'This request was already used' : 'The connection folder cannot be written'], is_file("$folder/$once.once") ? 409 : 500); fclose($f);
    $b = json_decode($body, true); $do = is_array($b) ? (string) ($b['do'] ?? '') : '';
    if (!isset($actions[$do])) $say(['error' => "This product cannot do \"$do\""], 501);
    try { $say(['ok' => true] + (array) $actions[$do]($b) + ($do === 'info' ? ['can' => array_keys($actions)] : [])); }
    catch (ConnectError $e) { $say(['error' => $e->getMessage()], 422); }
    catch (Throwable $e) { error_log('Auxora Connect: ' . $e); $say(['error' => 'The product had a problem. See its error log.'], 500); }
}

/** Run a payment once. The marker file is made before the work and removed if the work fails. */
function auxora_once(string $folder, string $id, callable $work): bool
{
    if (strlen($id) < 8) throw new ConnectError('The payment id is missing');
    $f = $folder . '/' . hash('sha256', $id) . '.paid'; $h = @fopen($f, 'x');
    if (!$h) { if (is_file($f)) return false; throw new ConnectError('The connection folder cannot be written'); }
    fclose($h); try { $work(); } catch (Throwable $e) { @unlink($f); throw $e; }
    return true;
}
/** One-time sign-in links, valid for 60 seconds. */
function auxora_link(string $folder, array $data): string
{
    foreach (glob("$folder/*.in") ?: [] as $f) if (@filemtime($f) < time() - 120) @unlink($f);
    $t = bin2hex(random_bytes(24)); if (file_put_contents("$folder/" . hash('sha256', $t) . '.in', json_encode($data + ['until' => time() + 60])) === false) throw new ConnectError('The connection folder cannot be written');
    return $t;
}
function auxora_use_link(string $folder, string $t): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $t)) return null; $f = "$folder/" . hash('sha256', $t) . '.in'; $mine = $f . bin2hex(random_bytes(4));
    if (!@rename($f, $mine)) return null; // only one request can win the rename
    $d = json_decode((string) file_get_contents($mine), true); @unlink($mine); return is_array($d) && $d['until'] >= time() ? $d : null;
}
/** Small page where the product's super admin pastes or removes the key. $save gets the new key ('' = off). */
function auxora_key_page(string $product, bool $on, string $csrf, callable $save): never
{
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY'); $msg = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) { http_response_code(419); exit('Reload the page and try again.'); }
        $k = trim((string) ($_POST['key'] ?? '')); if (isset($_POST['off'])) { $save(''); $on = false; $msg = 'The connection is off.'; } elseif (!preg_match('/^[a-f0-9]{64}$/', $k)) $msg = 'The key has 64 letters and numbers. Copy it again from Auxora Control.'; else { $save($k); $on = true; $msg = 'Saved. Now choose Test and update in Auxora Control.'; }
    }
    $h = fn($x) => htmlspecialchars($x, ENT_QUOTES);
    exit('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Auxora Control</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#14161f;font:16px/1.5 system-ui,sans-serif;color:#161a26}form{background:#fff;border-radius:12px;padding:30px;width:min(440px,92vw);box-sizing:border-box;display:grid;gap:14px}h1{font-size:23px;margin:0}p{margin:0;color:#5b6377}input{font:inherit;padding:10px;border:1px solid #c3cad8;border-radius:8px;width:100%;box-sizing:border-box}button{font:inherit;font-weight:600;padding:10px 16px;border-radius:8px;border:1px solid #c3cad8;background:#fff;cursor:pointer}button.p{background:#2b59e8;border-color:#2b59e8;color:#fff}label{font-weight:600;display:grid;gap:5px}</style><form method="post"><h1>Connect ' . $h($product) . '</h1><p>' . ($on ? 'A key is saved. Auxora Control manages this product.' : 'Paste the key from Auxora Control, Products.') . '</p>' . ($msg ? '<p><b>' . $h($msg) . '</b></p>' : '') . '<input type="hidden" name="csrf" value="' . $h($csrf) . '"><label>Connection key<input type="password" name="key" autocomplete="off"></label><div><button class="p">Save key</button> ' . ($on ? '<button name="off" value="1">Turn off</button>' : '') . '</div></form></html>');
}

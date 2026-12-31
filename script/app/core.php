<?php
declare(strict_types=1);
/**
 * AuxoraReach core: databases, settings, encryption, HTTP and small helpers.
 *
 * One central SQLite database holds accounts, plans and payments.
 * Every business has its own SQLite file, so one business can never read another's contacts.
 */
define('ROOT', dirname(__DIR__));
define('STORE', getenv('REACH_STORAGE') ?: ROOT . '/storage');
const VERSION = '1.1.0';

class Fail extends Exception
{
    public function __construct(string $m, public int $status = 400) { parent::__construct($m); }
}

/** Current business. Everything tenant-related goes through this. */
final class Ws
{
    public static ?int $id = null;
    public static array $row = [];
    /** @var array<int,PDO> */
    public static array $pool = [];
}

function open_db(string $file, string $schema): PDO
{
    if (!is_dir(dirname($file))) mkdir(dirname($file), 0750, true);
    $d = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $d->exec('PRAGMA busy_timeout=8000; PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL; PRAGMA foreign_keys=ON');
    // Each schema file is a numbered list of steps separated by "-- step"; new releases only append steps.
    $steps = preg_split('/^-- step.*$/m', file_get_contents(ROOT . "/app/$schema.sql"), -1, PREG_SPLIT_NO_EMPTY);
    $have = (int) $d->query('PRAGMA user_version')->fetchColumn();
    if ($have < count($steps)) {
        $d->exec('BEGIN IMMEDIATE');
        $have = (int) $d->query('PRAGMA user_version')->fetchColumn();
        for ($i = $have; $i < count($steps); $i++) $d->exec($steps[$i]);
        $d->exec('PRAGMA user_version=' . count($steps));
        $d->exec('COMMIT');
    }
    return $d;
}
function cdb(): PDO { static $d; return $d ??= open_db(STORE . '/central.sqlite', 'schema_central'); }
function db(): PDO
{
    if (Ws::$id === null) throw new LogicException('No business selected');
    if (!isset(Ws::$pool[Ws::$id])) Ws::$pool = [Ws::$id => open_db(STORE . '/workspaces/' . Ws::$id . '.sqlite', 'schema_workspace')];
    return Ws::$pool[Ws::$id];
}
/** Select a business; all tenant times are kept in its own time zone. */
function use_ws(?int $id): array
{
    Ws::$id = null; Ws::$row = [];
    date_default_timezone_set(platform_tz());
    if ($id === null) return [];
    $w = crow('SELECT * FROM workspaces WHERE id=?', [$id]) ?? throw new Fail('Business not found', 404);
    Ws::$id = $id; Ws::$row = $w;
    date_default_timezone_set($w['timezone'] ?: 'UTC');
    return $w;
}

function run(PDO $d, string $sql, array $p): PDOStatement { $s = $d->prepare($sql); $s->execute($p); return $s; }
function put(PDO $d, string $t, array $r): int
{
    run($d, "INSERT INTO $t(" . implode(',', array_keys($r)) . ') VALUES(' . implode(',', array_fill(0, count($r), '?')) . ')', array_values($r));
    return (int) $d->lastInsertId();
}
// Business database
function q(string $s, array $p = []): PDOStatement { return run(db(), $s, $p); }
function rows(string $s, array $p = []): array { return q($s, $p)->fetchAll(); }
function row(string $s, array $p = []): ?array { return q($s, $p)->fetch() ?: null; }
function val(string $s, array $p = []): mixed { return q($s, $p)->fetchColumn(); }
function insert(string $t, array $r): int { return put(db(), $t, $r); }
// Central database
function cq(string $s, array $p = []): PDOStatement { return run(cdb(), $s, $p); }
function crows(string $s, array $p = []): array { return cq($s, $p)->fetchAll(); }
function crow(string $s, array $p = []): ?array { return cq($s, $p)->fetch() ?: null; }
function cval(string $s, array $p = []): mixed { return cq($s, $p)->fetchColumn(); }
function cinsert(string $t, array $r): int { return put(cdb(), $t, $r); }

function platform_tz(): string { static $t; return $t ??= (is_file(STORE . '/central.sqlite') ? conf('timezone', 'UTC') : 'UTC'); }
function now(): string { return date('Y-m-d H:i:s'); }
function ago(int $days): string { return date('Y-m-d H:i:s', time() - $days * 86400); }
function cnow(string $rel = 'now'): string { return (new DateTime($rel, new DateTimeZone(platform_tz())))->format('Y-m-d H:i:s'); }

const SECRETS = ['shopify_token', 'shopify_secret', 'woo_key', 'woo_secret', 'aisensy_key', 'meta_token', 'meta_app_secret', 'meta_verify', 'smtp_pass', 'mcp_token', 'api_key', 'stripe_secret', 'razorpay_secret', 'connect_key'];
function app_key(): string
{
    static $k;
    if ($k) return $k;
    $f = STORE . '/app.key';
    if (!is_file($f)) { if (!is_dir(STORE)) mkdir(STORE, 0750, true); file_put_contents($f, base64_encode(random_bytes(32)), LOCK_EX); chmod($f, 0600); }
    return $k = base64_decode(trim(file_get_contents($f)));
}
function seal(string $v): string { $n = random_bytes(24); return base64_encode($n . sodium_crypto_secretbox($v, $n, app_key())); }
function unseal(string $v): string { $r = base64_decode($v); $o = strlen($r) > 40 ? sodium_crypto_secretbox_open(substr($r, 24), substr($r, 0, 24), app_key()) : false; return $o === false ? '' : $o; }
function read_kv(PDO $d, string $k, string $default): string
{
    $v = run($d, 'SELECT v FROM settings WHERE k=?', [$k])->fetchColumn();
    if ($v === false || $v === null || $v === '') return $default;
    return in_array($k, SECRETS, true) ? (unseal($v) ?: $default) : (string) $v;
}
function write_kv(PDO $d, string $k, string $v): void
{
    if ($v !== '' && in_array($k, SECRETS, true)) $v = seal($v);
    run($d, 'INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$k, $v]);
}
function setting(string $k, string $default = ''): string { return read_kv(db(), $k, $default); }
function set_setting(string $k, string $v): void { write_kv(db(), $k, $v); }
function conf(string $k, string $default = ''): string { return read_kv(cdb(), $k, $default); }
function set_conf(string $k, string $v): void { write_kv(cdb(), $k, $v); }

function note(string $who, string $what): void { insert('activity', ['at' => now(), 'who' => $who, 'what' => mb_substr($what, 0, 300)]); }
function audit(string $who, string $what, ?int $ws = null): void { cinsert('audit', ['at' => cnow(), 'who' => $who, 'what' => mb_substr($what, 0, 300), 'workspace_id' => $ws]); }
function base_url(): string { return rtrim(conf('base_url', 'http://localhost'), '/'); }
function app_name(): string { return conf('app_name', 'AuxoraReach'); }
function is_demo(): bool { return conf('demo') === '1'; }
function h(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES); }

/**
 * Resolve a host that a customer typed (mail server, WooCommerce shop) and refuse private addresses,
 * so nobody can use this server to reach its own internal network.
 */
function public_ip(string $host): string
{
    if (getenv('REACH_ALLOW_LOCAL') === '1') return filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    foreach ($ips as $ip) if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $ip;
    throw new Fail("The server address \"$host\" cannot be used");
}
/** @return array{0:int,1:string,2:mixed} status, raw body, decoded JSON */
function http(string $method, string $url, array $headers = [], ?string $body = null, bool $untrusted = false): array
{
    $c = curl_init($url);
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
    if ($untrusted) {
        $u = parse_url($url); $port = $u['port'] ?? (($u['scheme'] ?? '') === 'http' ? 80 : 443);
        $opt[CURLOPT_RESOLVE] = [$u['host'] . ":$port:" . public_ip($u['host'])];
        $opt[CURLOPT_PROXY] = '';
    }
    if ($body !== null) $opt[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($c, $opt);
    $r = curl_exec($c);
    if ($r === false) throw new Fail('Could not connect: ' . curl_error($c), 502);
    return [(int) curl_getinfo($c, CURLINFO_HTTP_CODE), $r, json_decode($r, true)];
}
/** Phone to international digits without "+". Local numbers get the business country code. */
function phone_e164(?string $p, ?string $cc = null): string
{
    $p = trim((string) $p); $d = preg_replace('/\D/', '', $p);
    if ($d === '') return '';
    $cc ??= Ws::$id ? setting('country_code', '91') : '';
    if (str_starts_with($p, '+')) { /* already international */ }
    elseif (str_starts_with($d, '00')) $d = substr($d, 2);
    elseif (str_starts_with($d, '0')) $d = $cc . ltrim($d, '0');
    elseif (strlen($d) <= 10) $d = $cc . $d;
    return strlen($d) >= 8 && strlen($d) <= 15 ? $d : '';
}
function sign(string $for): string { return substr(hash_hmac('sha256', $for, app_key()), 0, 24); }
function csv_cell(mixed $v): string { $v = (string) $v; return preg_match('/^[=+\-@\t\r]/', $v) && !is_numeric($v) ? "'" . $v : $v; }
function too_many(string $what, int $max, int $secs = 900): void
{
    cq('DELETE FROM attempts WHERE at<?', [time() - 3600]);
    if (cval('SELECT COUNT(*) FROM attempts WHERE what=? AND at>?', [$what, time() - $secs]) >= $max) throw new Fail('Too many attempts. Please try again later.', 429);
}
function attempt(string $what): void { cinsert('attempts', ['what' => $what, 'at' => time()]); }

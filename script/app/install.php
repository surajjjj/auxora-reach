<?php
/** First-run setup, used by the web installer and by bin/install.php. */
function installed(): bool { return is_file(STORE . '/installed.lock'); }
function requirements(): array
{
    $dir = is_dir(STORE) ? STORE : dirname(STORE); $r = [['PHP 8.1 or newer', version_compare(PHP_VERSION, '8.1', '>='), PHP_VERSION]];
    foreach (['pdo_sqlite', 'curl', 'sodium', 'mbstring', 'fileinfo', 'openssl', 'zip'] as $e) $r[] = ["PHP extension: $e", extension_loaded($e), extension_loaded($e) ? 'on' : 'missing'];
    $v = class_exists('SQLite3') ? SQLite3::version()['versionString'] : (extension_loaded('pdo_sqlite') ? (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn() : '0'); $r[] = ['SQLite 3.35 or newer', version_compare($v, '3.35', '>='), $v];
    $r[] = ['Folder "storage" can be written', is_writable($dir), is_writable($dir) ? 'yes' : 'no']; $r[] = ['Folder "public/media" can be written', is_writable(ROOT . '/public/media'), is_writable(ROOT . '/public/media') ? 'yes' : 'no'];
    return $r;
}
function install(array $b): void
{
    if (installed()) throw new Fail('Already installed', 403); foreach (requirements() as $r) if (!$r[1]) throw new Fail("Not ready: {$r[0]}");
    if (!preg_match('#^https?://[^/\s]+$#', $b['base_url'] ?? '')) throw new Fail('The address looks like https://app.example.com'); if (!in_array($b['timezone'] ?? '', DateTimeZone::listIdentifiers(), true)) throw new Fail('Choose a time zone'); if (!preg_match('/^[A-Z]{3}$/', $b['currency'] ?? '')) throw new Fail('Choose a currency');
    if (cval('SELECT 1 FROM users')) throw new Fail('Already installed', 403);
    make_user($b['name'] ?? '', $b['email'] ?? '', $b['password'] ?? '', 1, 1);
    foreach (['base_url' => $b['base_url'], 'timezone' => $b['timezone'], 'currency' => $b['currency'], 'app_name' => trim($b['app_name'] ?? '') ?: 'AuxoraReach', 'manual_text' => 'Add your bank details in Super admin, Settings, Payments.'] as $k => $v) set_conf($k, $v);
    $x = $b['currency'] === 'INR' ? [999, 9990, 2499, 24990, 5999, 59990] : [15, 150, 39, 390, 99, 990];
    foreach ([['Starter', 'For a new shop', $x[0], $x[1], 2000, 5000, 2000, 2, 4, 1, 0, 0, 1], ['Growth', 'For a growing brand', $x[2], $x[3], 15000, 40000, 20000, 6, 15, 1, 1, 1, 2], ['Scale', 'For teams and agencies', $x[4], $x[5], -1, 200000, 100000, 25, -1, 1, 1, 0, 3]] as $p) cinsert('plans', array_combine(['name', 'about', 'month', 'year', 'contacts', 'mail', 'wa', 'members', 'automations', 'claude', 'api', 'popular', 'sort'], $p));
    file_put_contents(STORE . '/installed.lock', cnow()); audit('Installer', 'Installed version ' . VERSION);
}

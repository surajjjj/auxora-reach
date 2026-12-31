<?php
/** Set a new password from the server: php bin/password.php person@example.com */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../app/core.php';
$u = crow('SELECT id FROM users WHERE email=?', [strtolower($argv[1] ?? '')]) ?? exit("No such user\n");
echo 'New password: '; $p = trim((string) fgets(STDIN)); if (strlen($p) < 8) exit("Use at least 8 characters\n");
cq('UPDATE users SET pass=? WHERE id=?', [password_hash($p, PASSWORD_DEFAULT), $u['id']]); echo "Saved.\n";

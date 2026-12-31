<?php
/** Give free access from the server: php bin/free.php person@example.com 5 [plan name] */
if (PHP_SAPI !== 'cli') exit;
foreach (['core', 'install', 'contacts', 'messages', 'billing', 'api_platform'] as $f) require __DIR__ . "/../app/$f.php";
if (!installed()) exit("Install first\n");
if ($argc < 3) exit("Usage: php bin/free.php email years [plan]\n");
$plan = (int) cval('SELECT id FROM plans WHERE name=? COLLATE NOCASE OR (?=\'\' AND active=1) ORDER BY sort DESC LIMIT 1', [$argv[3] ?? '', $argv[3] ?? '']);
try { echo give_free($argv[1], $plan, (int) $argv[2]) === 'applied' ? "Free access is active now.\n" : "Saved. It starts when this email signs up and is confirmed.\n"; } catch (Fail $e) { exit($e->getMessage() . "\n"); }

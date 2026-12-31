<?php
if (PHP_SAPI !== 'cli') exit;
foreach (['core', 'install', 'contacts', 'messages', 'billing', 'api_platform', 'api_business'] as $f) require __DIR__ . "/app/$f.php";
if (!installed()) exit("Not installed\n");
date_default_timezone_set(platform_tz());
echo date('Y-m-d H:i:s'), ' ', json_encode(work_all()), "\n";

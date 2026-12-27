<?php // the settings page's preview, as plain text
header('Content-Type: text/plain; charset=utf-8');
passthru('SM_QUIET=1 timeout 300 /usr/bin/php ' . escapeshellarg(__DIR__ . '/engine.php') . ' preview 2>&1');

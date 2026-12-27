<?php // saves the settings page; Unraid checks the csrf token before this runs
require_once __DIR__ . '/engine.php';
$c = [];
foreach (array_keys(sm_read_cfg(__DIR__ . '/default.cfg')) as $k)
    $c[$k] = isset($_POST[$k]) ? str_replace(["\r", "\n"], '', trim((string)$_POST[$k])) : (sm_cfg()[$k] ?? '');
@mkdir(SM_CONF, 0700, true);
$text = '';
foreach ($c as $k => $v) $text .= "$k=\"$v\"\n";
try {
    sm_write(SM_CONF . '/' . SM . '.cfg', $text);
    sm_hold_all($c);
    echo 'Saved.';
} catch (Throwable $e) { http_response_code(500); echo htmlspecialchars($e->getMessage()); }

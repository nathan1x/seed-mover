<?php // php -S router: stand-in for qBittorrent 5.2+ (/qb), Transmission (/tr) and Deluge (/de), answering from $DIR/{qb,tr,de}.json; calls go to $DIR/calls
$dir = getenv('MOCK'); $u = parse_url($_SERVER['REQUEST_URI']); $path = $u['path']; $in = file_get_contents('php://input');
$log = fn($s) => file_put_contents("$dir/calls", "$s\n", FILE_APPEND);
$load = fn($f) => json_decode(file_get_contents("$dir/$f.json"), true);
$save = fn($f, $d) => file_put_contents("$dir/$f.json", json_encode($d));
if (str_starts_with($path, '/qb/')) {
    $op = basename($path); // as 5.3.1: 403 without a session, 401 for a wrong password
    if ($op === 'login') { $ok = $_POST['username'] === 'u' && $_POST['password'] === 'p'; http_response_code($ok ? 204 : 401); if ($ok) header('Set-Cookie: QBT_SID_8080=a/b+c==; HttpOnly; path=/'); return; }
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer k3y' && !str_contains($_SERVER['HTTP_COOKIE'] ?? '', 'QBT_SID_8080=a/b+c==')) { http_response_code(403); return; }
    if ($op === 'version') { echo 'v5.3.1'; return; }
    $d = $load('qb');
    if ($op === 'info') { echo json_encode(array_map(fn($t) => array_diff_key($t, ['files' => 1]), $d)); return; }
    if ($op === 'files') { foreach ($d as $t) if ($t['hash'] === $_GET['hash']) echo json_encode($t['files']); return; }
    if (in_array($op, ['stop', 'start', 'setForceStart'])) {
        $log("qb $op " . $_POST['hashes']);
        foreach ($d as &$t) if (in_array($t['hash'], explode('|', $_POST['hashes']))) $t['state'] = $op === 'stop' ? 'stoppedUP' : 'stalledUP';
        $save('qb', $d); http_response_code(204); return;
    }
    http_response_code(404); return; // pause and resume are gone
}
$r = json_decode($in, true);
if (str_starts_with($path, '/tr/')) {
    if (($_SERVER['HTTP_X_TRANSMISSION_SESSION_ID'] ?? '') !== 'sess') { http_response_code(409); header('X-Transmission-Session-Id: sess'); return; }
    $d = $load('tr');
    if ($r['method'] === 'torrent-get') $a = ['torrents' => $d];
    elseif ($r['method'] === 'session-get') $a = ['incomplete-dir-enabled' => false, 'incomplete-dir' => '/x'];
    else { $log("tr $r[method] " . implode('|', $r['arguments']['ids'])); foreach ($d as &$t) if (in_array($t['hashString'], $r['arguments']['ids'])) $t['status'] = $r['method'] === 'torrent-stop' ? 0 : 6; $save('tr', $d); $a = []; }
    echo json_encode(['result' => 'success', 'arguments' => (object)$a]); return;
}
if ($path === '/de/json') {
    $ok = ($_COOKIE['_session_id'] ?? '') === 'abc'; $m = $r['method']; $res = null;
    if ($m === 'auth.login') { $res = $r['params'][0] === 'pw'; if ($res) header('Set-Cookie: _session_id=abc; Path=/json'); }
    elseif (!$ok) { echo json_encode(['id' => 1, 'result' => null, 'error' => ['message' => 'Not authenticated']]); return; }
    elseif ($m === 'web.connected') $res = true;
    elseif ($m === 'core.get_torrents_status') $res = $load('de');
    else { $log("de $m " . implode('|', $r['params'][0])); $d = $load('de'); foreach ($r['params'][0] as $i) $d[$i]['state'] = $m === 'core.pause_torrents' ? 'Paused' : 'Seeding'; $save('de', $d); }
    echo json_encode(['id' => 1, 'result' => $res, 'error' => null]); return;
}
http_response_code(404);

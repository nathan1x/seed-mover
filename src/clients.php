<?php
// Torrent client adapters. Each one gives:
//   torrents(): list of [id, name, ratio (INF allowed), seed_s, done (bool), active (bool), forced (bool), roots [paths]]
//   files(id):  full paths, as the client sees them, of every file of the torrent, finished or not
//   stop(ids) / start(ids, forcedIds) / active(ids): which of the ids still run
// Every problem is thrown: the caller then holds everything.

class ClientError extends RuntimeException {}

function sm_http(string $url, array $opt = []): array {
    $headers = [];
    $c = curl_init($url);
    curl_setopt_array($c, $opt + [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60, CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
            $p = explode(':', $line, 2);
            if (count($p) === 2) $headers[strtolower(trim($p[0]))][] = trim($p[1]);
            return strlen($line);
        }]);
    $body = curl_exec($c);
    if ($body === false) throw new ClientError(curl_error($c));
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, $headers];
}

function sm_json(string $body): array {
    $d = json_decode($body, true);
    if (!is_array($d)) throw new ClientError('unexpected answer (not JSON)');
    return $d;
}

class QBittorrent {
    public string $name = 'qBittorrent';
    private array $headers = [];
    private array $byId = [];

    function __construct(private string $url, string $key, string $user, string $pass) {
        $this->url = rtrim($url, '/');
        $base = ['Referer: ' . $this->url];
        $why = 'it asks for a login, and none is set. Enter an API key, or the user name and password';
        if ($key !== '') {
            $this->headers = [...$base, "Authorization: Bearer $key"];
            $code = $this->probe();
            if ($code === 200) return;
            $why = 'it did not accept the API key. ' . (str_contains($key, '•')
                ? 'This one has dots in it, as qBittorrent shows it hidden: use the copy button beside the key instead of selecting the text'
                : (preg_match('/^qbt_.{28}$/', $key)
                ? 'Copy it again from qBittorrent\'s Web UI options, as making a new one ends the old one'
                : 'A key starts with qbt_ and has 32 characters, and this one does not, so the browser may have filled in something else'));
        }
        $this->headers = $base;
        if ($user !== '' || $pass !== '') {
            [$code, $body, $h] = sm_http("$this->url/api/v2/auth/login",
                [CURLOPT_HTTPHEADER => $this->headers, CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => $pass])]);
            // 200 "Ok." up to 5.1, 204 later; a wrong password is 200 "Fails." or 401; 403 is a ban after too many of them
            if ($code === 403) throw new ClientError('it has blocked this server for a while after too many wrong logins. Correct the login, then restart qBittorrent or wait');
            if (trim($body) === 'Fails.' || $code === 401) throw new ClientError('it did not accept the user name and password' . ($key !== '' ? ', nor the API key' : '') . $this->hostHint($code));
            if (!in_array($code, [200, 204])) throw new ClientError("login answered HTTP $code");
            $cookies = array_map(fn($v) => explode(';', $v)[0], $h['set-cookie'] ?? []);
            if ($cookies) $this->headers[] = 'Cookie: ' . implode('; ', $cookies);
            $why = 'the login passed, but the next request was refused';
        }
        $code = $this->probe();
        if ($code !== 200) throw new ClientError(in_array($code, [401, 403]) ? $why . $this->hostHint($code) : "it answered HTTP $code: is the address right?");
    }

    private function probe(): int { return sm_http("$this->url/api/v2/app/version", [CURLOPT_HTTPHEADER => $this->headers])[0]; }

    // 401 also comes from its Host header check, which refuses a port other than its own, as a container's mapped one
    private function hostHint(int $code): string {
        return $code === 401 ? '. If they are right, its "Host header validation" option may be refusing this address' : '';
    }

    private function call(string $path, ?array $post = null, array $okCodes = [200, 204]): array {
        $opt = [CURLOPT_HTTPHEADER => $this->headers];
        if ($post !== null) $opt[CURLOPT_POSTFIELDS] = http_build_query($post);
        [$code, $body] = sm_http("$this->url/api/v2/$path", $opt);
        if (!in_array($code, $okCodes)) throw new ClientError(strtok($path, '?') . " answered HTTP $code");
        return [$code, $body];
    }

    function torrents(): array {
        $out = [];
        foreach (sm_json($this->call('torrents/info')[1]) as $t) {
            $state = $t['state'];
            $busy = preg_match('/^(checking|moving|allocating|metaDL|forcedMetaDL|unknown)/', $state);
            $this->byId[$t['hash']] = $t;
            $out[] = [
                'id' => $t['hash'], 'name' => $t['name'],
                'ratio' => $t['ratio'] < 0 ? INF : (float)$t['ratio'], // -1: above qBittorrent's 9999 maximum
                'seed_s' => (int)($t['seeding_time'] ?? 0),
                'done' => !$busy && $t['progress'] >= 1 && $t['amount_left'] == 0,
                'active' => !preg_match('/^(paused|stopped)|^(error|missingFiles)$/', $state),
                'forced' => !empty($t['force_start']),
            ];
        }
        return $out;
    }

    function files(string $id): array {
        $t = $this->byId[$id];
        $dirs = array_unique(array_filter([$t['save_path'], $t['download_path'] ?? '']));
        $out = [];
        // 404/409: no metadata yet, so no files
        [$code, $body] = $this->call('torrents/files?hash=' . rawurlencode($id), null, [200, 404, 409]);
        if ($code !== 200) return [];
        foreach (sm_json($body) as $f)
            foreach ($dirs as $d) {
                $path = rtrim($d, '/') . '/' . $f['name'];
                $names = [$path];
                // a file not selected can sit in a .unwanted folder beside its place
                if (($f['priority'] ?? 1) == 0) $names[] = dirname($path) . '/.unwanted/' . basename($path);
                foreach ($names as $n) {
                    $out[] = $n;
                    if ($f['progress'] < 1) $out[] = "$n.!qB";
                }
            }
        return $out;
    }

    // 5.0 renamed pause/resume to stop/start
    private function either(string $new, string $old, array $ids): void {
        foreach (array_chunk($ids, 200) as $some) {
            $p = ['hashes' => implode('|', $some)];
            if ($this->call("torrents/$new", $p, [200, 204, 404])[0] === 404) $this->call("torrents/$old", $p);
        }
    }
    function stop(array $ids): void { $this->either('stop', 'pause', $ids); }
    function start(array $ids, array $forced): void {
        $this->either('start', 'resume', $ids);
        if ($forced) $this->call('torrents/setForceStart', ['hashes' => implode('|', $forced), 'value' => 'true']);
    }
}

class Transmission {
    public string $name = 'Transmission';
    private string $session = '';
    private array $byId = [];

    function __construct(private string $url, private string $user, private string $pass) {
        $this->url = rtrim($url, '/');
        if (!preg_match('#/rpc$#', $this->url)) $this->url .= '/transmission/rpc';
    }

    private function call(string $method, array $args): array {
        for ($try = 0; $try < 2; $try++) {
            $opt = [CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Transmission-Session-Id: $this->session"],
                CURLOPT_POSTFIELDS => json_encode(['method' => $method, 'arguments' => (object)$args])];
            if ($this->user !== '') $opt[CURLOPT_USERPWD] = "$this->user:$this->pass";
            [$code, $body, $h] = sm_http($this->url, $opt);
            if ($code !== 409) break;
            $this->session = $h['x-transmission-session-id'][0] ?? '';
        }
        if ($code !== 200) throw new ClientError("answered HTTP $code");
        $d = sm_json($body);
        if (($d['result'] ?? '') !== 'success') throw new ClientError("$method: " . ($d['result'] ?? 'no result'));
        return $d['arguments'] ?? [];
    }

    function torrents(): array {
        $out = [];
        $fields = ['hashString', 'name', 'uploadRatio', 'secondsSeeding', 'percentDone', 'leftUntilDone', 'metadataPercentComplete',
            'status', 'downloadDir', 'files'];
        $dirs = $this->call('session-get', []);
        $inc = !empty($dirs['incomplete-dir-enabled']) ? $dirs['incomplete-dir'] : '';
        foreach ($this->call('torrent-get', ['fields' => $fields])['torrents'] as $t) {
            $this->byId[$t['hashString']] = $t + ['inc' => $inc];
            $out[] = [
                'id' => $t['hashString'], 'name' => $t['name'],
                'ratio' => $t['uploadRatio'] == -2 ? INF : max(0.0, (float)$t['uploadRatio']), // -1 none, -2 infinite
                'seed_s' => (int)$t['secondsSeeding'],
                // status 1 and 2: waiting for a check, checking
                'done' => $t['metadataPercentComplete'] >= 1 && $t['leftUntilDone'] == 0 && $t['percentDone'] >= 1 && !in_array($t['status'], [1, 2]),
                'active' => $t['status'] != 0, 'forced' => false,
            ];
        }
        return $out;
    }

    function files(string $id): array {
        $t = $this->byId[$id];
        $out = [];
        foreach ($t['files'] as $f)
            foreach (array_filter([$t['downloadDir'], $t['inc']]) as $d) {
                $out[] = rtrim($d, '/') . '/' . $f['name'];
                if ($f['bytesCompleted'] < $f['length']) $out[] = rtrim($d, '/') . '/' . $f['name'] . '.part';
            }
        return $out;
    }

    function stop(array $ids): void { $this->call('torrent-stop', ['ids' => $ids]); }
    function start(array $ids, array $forced): void { $this->call('torrent-start', ['ids' => $ids]); }
}

class Deluge {
    public string $name = 'Deluge';
    private string $cookie = '';
    private array $byId = [];

    function __construct(private string $url, string $pass) {
        $this->url = rtrim($url, '/');
        if (!preg_match('#/json$#', $this->url)) $this->url .= '/json';
        if ($this->call('auth.login', [$pass]) !== true) throw new ClientError('login refused');
        if (!$this->call('web.connected', [])) {
            $hosts = $this->call('web.get_hosts', []);
            if (!$hosts) throw new ClientError('its web page knows no daemon');
            $this->call('web.connect', [$hosts[0][0]]);
            if (!$this->call('web.connected', [])) throw new ClientError('its web page is not connected to the daemon');
        }
    }

    private function call(string $method, array $params): mixed {
        [$code, $body, $h] = sm_http($this->url, [
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Cookie: $this->cookie"],
            CURLOPT_POSTFIELDS => json_encode(['id' => 1, 'method' => $method, 'params' => $params])]);
        if ($code !== 200) throw new ClientError("answered HTTP $code");
        foreach ($h['set-cookie'] ?? [] as $v) $this->cookie = explode(';', $v)[0];
        $d = sm_json($body);
        if (!empty($d['error'])) throw new ClientError("$method: " . ($d['error']['message'] ?? 'error'));
        return $d['result'] ?? null;
    }

    function torrents(): array {
        $keys = ['name', 'ratio', 'seeding_time', 'is_finished', 'progress', 'state', 'save_path', 'download_location', 'files'];
        $list = $this->call('core.get_torrents_status', [new stdClass, $keys]);
        if (!is_array($list)) throw new ClientError('gave no torrent list');
        $out = [];
        foreach ($list as $id => $t) {
            $this->byId[$id] = $t;
            $out[] = [
                'id' => (string)$id, 'name' => $t['name'],
                // -1: nothing downloaded, so no ratio: only the seed time can finish it
                'ratio' => max(0.0, (float)$t['ratio']), 'seed_s' => (int)$t['seeding_time'],
                'done' => $t['is_finished'] && $t['progress'] >= 100 && in_array($t['state'], ['Seeding', 'Paused', 'Queued']),
                'active' => $t['state'] !== 'Paused' && $t['state'] !== 'Error', 'forced' => false,
            ];
        }
        return $out;
    }

    function files(string $id): array {
        $t = $this->byId[$id];
        $out = [];
        foreach ($t['files'] ?? [] as $f)
            foreach (array_unique(array_filter([$t['download_location'] ?? '', $t['save_path'] ?? ''])) as $d)
                $out[] = rtrim($d, '/') . '/' . $f['path'];
        return $out;
    }

    function stop(array $ids): void { $this->call('core.pause_torrents', [$ids]); }
    function start(array $ids, array $forced): void { $this->call('core.resume_torrents', [$ids]); }
}

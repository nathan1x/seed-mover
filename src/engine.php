<?php
// Seed Mover: keeps torrents that still have to seed out of Mover Tuning's reach, through Mover Tuning's own ignore list.
//   before   (Mover Tuning's before script) writes the list, stops the torrents about to move
//   after    (Mover Tuning's after script) starts them again, but for those that moved (AFTER_MOVE), puts the list back to "hold everything"
//   preview  says what a run would hold and release, and what is not set up; changes nothing
//   idle     puts the list back to "hold everything"
// The list holds everything whenever no run is on, and whenever anything goes wrong: a problem delays a move, never causes one.

const SM = 'seed.mover';
const SM_CODE = '@VERSION@'; // build.sh fills it in
define('SM_CONF', getenv('SM_CONF') ?: '/boot/config/plugins/' . SM);
define('SM_RUN', getenv('SM_RUN') ?: '/boot/config/plugins/' . SM);
define('SM_MNT', getenv('SM_MNT') ?: '/mnt');
define('SM_POOLS', getenv('SM_POOLS') ?: '/boot/config/pools');
define('SM_SHARES', getenv('SM_SHARES') ?: '/boot/config/shares');
define('SM_MT', getenv('SM_MT') ?: '/boot/config/plugins/ca.mover.tuning');
const SM_LIST = SM_CONF . '/hold.txt';
const SM_STOPPED = SM_RUN . '/stopped.json';
require_once __DIR__ . '/clients.php';

class Hold extends RuntimeException {} // nothing of the watched shares may move

function sm_read_cfg(string $file): array {
    $out = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $l)
        if (preg_match('/^(\w+)="(.*)"\s*$/', $l, $m)) $out[$m[1]] = $m[2];
    return $out;
}
function sm_cfg(): array { return array_merge(sm_read_cfg(__DIR__ . '/default.cfg'), sm_read_cfg(SM_CONF . '/' . SM . '.cfg')); }
function sm_shares(array $c): array { return array_values(array_filter(array_map(fn($s) => trim(trim($s), '/'), explode(',', $c['SHARES'])))); }

function sm_log(string $s): void {
    echo "$s\n";
    if (PHP_SAPI === 'cli' && !getenv('SM_QUIET')) { openlog(SM, 0, LOG_USER); syslog(LOG_NOTICE, $s); }
}
function sm_notify(string $s): void {
    $n = '/usr/local/emhttp/webGui/scripts/notify';
    if (is_executable($n)) exec(escapeshellarg($n) . ' -e "Seed Mover" -s "Seed Mover" -i warning -d ' . escapeshellarg($s));
}
function sm_write(string $file, string $text): void {
    if (@file_get_contents($file) === $text) return; // spare the flash drive
    if (@file_put_contents("$file.new", $text) !== strlen($text) || !rename("$file.new", $file)) throw new RuntimeException("cannot write $file");
}

/** The user's own ignore list lines, kept in every list written */
function sm_extra(array $c): array {
    if ($c['EXTRA_LIST'] === '') return [];
    $l = @file($c['EXTRA_LIST'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($l === false) throw new Hold("your own ignore list {$c['EXTRA_LIST']} cannot be read");
    return array_map(fn($s) => rtrim($s, "\r"), $l);
}
/** The own list's lines that hold something, as Mover Tuning reads them: [line, share/path, is a pattern] */
function sm_own(array $extra, array $pools): array {
    $out = [];
    foreach ($extra as $l) {
        if (!preg_match('#^/mnt/([^/]+)/(.+)$#', $l, $m) || !in_array($m[1], ['user', ...$pools], true)) continue;
        if (str_contains(basename("x$m[2]x"), '*') && !str_ends_with($m[2], '/')) $out[] = [$l, str_replace(['\\', '['], ['\\\\', '\\['], $m[2]), true];
        elseif (($rel = rtrim($m[2], '/*')) !== '') $out[] = [$l, $rel, false];
    }
    return $out;
}
function sm_owned(string $rel, array $own): bool {
    foreach ($own as [, $p, $glob])
        if ($glob ? fnmatch($p, $rel) : ($rel === $p || str_starts_with($rel, "$p/"))) return true;
    return false;
}
function sm_hold_all(array $c): void {
    try { $extra = sm_extra($c); } catch (Hold $e) { $extra = []; }
    sm_write(SM_LIST, implode("\n", array_merge($extra, array_map(fn($s) => "/mnt/user/$s", sm_shares($c)))) . "\n");
}

function sm_clients(array $c): array {
    $make = [];
    if ($c['QB_URL'] !== '') $make['qBittorrent'] = fn() => new QBittorrent($c['QB_URL'], $c['QB_KEY'], $c['QB_USER'], $c['QB_PASS']);
    if ($c['TR_URL'] !== '') $make['Transmission'] = fn() => new Transmission($c['TR_URL'], $c['TR_USER'], $c['TR_PASS']);
    if ($c['DE_URL'] !== '') $make['Deluge'] = fn() => new Deluge($c['DE_URL'], $c['DE_PASS']);
    return $make;
}

function sm_finished(array $t, array $c): bool {
    if (!$t['done']) return false;
    $tests = [];
    if ((float)$c['RATIO'] > 0) $tests[] = $t['ratio'] + 1e-9 >= (float)$c['RATIO'];
    if ((float)$c['SEED_DAYS'] > 0) $tests[] = $t['seed_s'] >= (float)$c['SEED_DAYS'] * 86400;
    if (!$tests) return false;
    return $c['RULE'] === 'all' ? !in_array(false, $tests, true) : in_array(true, $tests, true);
}

/** PATH_MAP "/data=/mnt/user/data, /downloads=/mnt/user/dl": longest first */
function sm_map(array $c): array {
    $map = [];
    foreach (array_filter(array_map('trim', explode(',', $c['PATH_MAP']))) as $m) {
        $p = explode('=', $m, 2);
        if (count($p) !== 2 || trim($p[0]) === '' || !str_starts_with(trim($p[1]), '/mnt/')) throw new Hold("the path mapping \"$m\" is not CLIENT_PATH=/mnt/user/...");
        $map[rtrim(trim($p[0]), '/')] = rtrim(trim($p[1]), '/');
    }
    uksort($map, fn($a, $b) => strlen($b) <=> strlen($a));
    return $map;
}
/** A client's path as share/path; null when it is not on a share */
function sm_rel(string $path, array $map): ?string {
    $path = preg_replace('#/+#', '/', $path);
    foreach ($map as $from => $to)
        if ($path === $from || str_starts_with($path, "$from/")) { $path = $to . substr($path, strlen($from)); break; }
    return preg_match('#^/mnt/[^/]+/(.+)$#', $path, $m) ? $m[1] : null;
}

/** The mapping a client's path goes by, or the path's own start */
function sm_mapping(string $path, array $map): string {
    foreach ($map as $from => $_) if ($path === $from || str_starts_with($path, "$from/")) return $from;
    return implode('/', array_slice(explode('/', $path), 0, 4));
}

function sm_pools(): array {
    $p = array_map(fn($f) => basename($f, '.cfg'), glob(SM_POOLS . '/*.cfg') ?: []);
    return array_values(array_filter($p, fn($x) => is_dir(SM_MNT . "/$x")));
}
/** Where share/path is on a pool, or null */
function sm_on_pool(string $rel, array $pools): ?string {
    foreach ($pools as $p) if (file_exists(SM_MNT . "/$p/$rel")) return SM_MNT . "/$p/$rel";
    return null;
}

/** Every torrent with its verdict and files, and the decision for each file of the watched shares. Changes nothing. */
function sm_plan(array $c): array {
    $shares = sm_shares($c);
    if (!$shares) throw new Hold('no share is set');
    if ((float)$c['RATIO'] <= 0 && (float)$c['SEED_DAYS'] <= 0) throw new Hold('neither a ratio nor a seed time is set');
    $make = sm_clients($c);
    if (!$make) throw new Hold('no torrent client is set');
    $map = sm_map($c);
    $pools = sm_pools();
    if (!$pools) throw new Hold('no pool is mounted');

    $own = sm_own(sm_extra($c), $pools);
    $torrents = []; $clients = []; $holdRel = []; $holdIno = []; $freeIno = []; $freeRel = [];
    foreach ($make as $cname => $new) {
        try {
            $cl = $clients[$cname] = $new();
            $looked = []; $found = [];
            foreach ($cl->torrents() as $t) {
                $t['client'] = $cname;
                $t['finished'] = sm_finished($t, $c);
                $t['on_pool'] = []; $t['at'] = []; $t['own'] = false;
                foreach ($cl->files($t['id']) as $f) {
                    $rel = sm_rel($f, $map);
                    if ($rel === null) throw new Hold("$cname reports files at \"" . dirname($f) . '", which no path mapping turns into /mnt/user/... ' . ($map
                        ? 'The mapping set is ' . implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($map), $map))
                        : 'The Path mapping field is empty: enter the container path = the path on Unraid, such as /data=/mnt/user/data'));
                    // unfinished torrents count too: with those alone, a wrong mapping would go unnoticed
                    $looked[$by = sm_mapping($f, $map)] = 1;
                    if (file_exists(SM_MNT . "/user/$rel") || sm_on_pool($rel, $pools)) $found[$by] = 1;
                    if (!$t['finished']) $holdRel[$rel] = 1;
                    $at = sm_on_pool($rel, $pools);
                    if ($at === null || !($s = @stat($at))) continue;
                    $ino = "$s[dev]:$s[ino]";
                    $t['on_pool'][$at] = $ino;
                    $t['at'][$at] = $rel;
                    if ($t['finished'] && sm_owned($rel, $own)) { $holdIno[$ino] = 1; $t['own'] = true; }
                    elseif ($t['finished']) { $freeIno[$ino] = 1; $freeRel[$rel] = 1; } else $holdIno[$ino] = 1;
                }
                $torrents[] = $t;
            }
            // one wrong mapping would leave its torrents unprotected
            foreach (array_diff_key($looked, $found) as $by => $_) throw new Hold("none of the files $cname reports under \"$by\" exists: check the path mapping");
        } catch (ClientError $e) {
            throw new Hold("$cname: " . $e->getMessage());
        }
    }

    // each file on a pool: held or free, by name or by inode, so a hardlink goes the way of its torrent
    $tree = []; $n = ['held' => 0, 'free' => 0, 'held_b' => 0, 'free_b' => 0, 'other' => 0, 'other_b' => 0]; $seen = [];
    // the later of its two times: an unpacked file can carry a modification time from years ago, never such a change time
    $now = (int)(getenv('SM_NOW') ?: time()); $young = (float)$c['OTHER_DAYS'] * 86400;
    foreach ($shares as $share)
        foreach ($pools as $pool) {
            $root = SM_MNT . "/$pool";
            if (!is_dir("$root/$share")) continue;
            $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator("$root/$share", FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME),
                fn($cur, $key, $i) => $i->getFilename() !== '.zfs'));
            foreach ($it as $path) {
                if (!($s = @lstat($path))) continue;
                $rel = substr($path, strlen($root) + 1);
                $ino = "$s[dev]:$s[ino]";
                $loose = false;
                if (sm_owned($rel, $own) || isset($holdRel[$rel]) || isset($holdIno[$ino])) $hold = true;
                elseif (isset($freeRel[$rel]) || isset($freeIno[$ino])) $hold = false;
                else { $hold = $young > 0 && $now - max($s['mtime'], $s['ctime']) < $young; $loose = !$hold; }
                $k = $hold ? 'held' : 'free';
                if (!isset($seen[$ino])) { $seen[$ino] = 1; $n[$k]++; $n[$k . '_b'] += $s['size']; if ($loose) { $n['other']++; $n['other_b'] += $s['size']; } }
                $node = &$tree;
                $parts = explode('/', $rel);
                $last = array_pop($parts);
                foreach ($parts as $p) { if (!isset($node[$p])) $node[$p] = []; $node = &$node[$p]; }
                $node[$last] = $hold || !empty($node[$last]);
                unset($node);
            }
        }

    // the torrents to stop: those with a file free to move that is still on a pool
    foreach ($torrents as &$t) {
        $free = $t['finished'] ? array_filter($t['on_pool'], fn($i) => !isset($holdIno[$i])) : [];
        $t['moves'] = (bool)$free;
        $t['from'] = array_unique(array_map(fn($at) => explode('/', $t['at'][$at])[0], array_keys($free))); // shares
    }
    unset($t);
    return [$torrents, $clients, sm_compact($tree, ''), $n];
}

/** The held files, a folder held whole as one line: Mover Tuning hands every line to find's command line */
function sm_compact(array $node, string $at): array {
    $lines = []; $whole = true;
    foreach ($node as $name => $v) {
        $path = $at === '' ? (string)$name : "$at/$name";
        if (is_array($v)) {
            $sub = sm_compact($v, $path);
            if ($sub !== [$path]) $whole = false;
            array_push($lines, ...$sub);
        } elseif ($v) $lines[] = $path; else $whole = false;
    }
    return $at !== '' && $whole ? [$at] : $lines;
}

function sm_size(float $b): string { foreach (['B', 'KiB', 'MiB', 'GiB', 'TiB'] as $u) { if ($b < 1024) break; $b /= 1024; } return round($b, 1) . " $u"; }

/** How full a pool is in percent, measured as Mover Tuning does; null when that fails */
function sm_used(string $pool): ?int {
    $sh = fn($cmd) => trim((string)shell_exec('PATH="$PATH:/usr/sbin:/sbin" ' . $cmd . ' 2>/dev/null'));
    $at = escapeshellarg(SM_MNT . "/$pool");
    if (str_ends_with($sh("findmnt -no fstype $at"), 'zfs'))
        return preg_match('/^(\d+)\s+(\d+)$/', $sh('zfs list -Hpo available,used ' . escapeshellarg($pool)), $m) && $m[1] + $m[2] > 0 ? (int)($m[2] / ($m[1] + $m[2]) * 100) : null;
    return preg_match('/(\d+)%$/', $sh("df --output=pcent $at"), $m) ? (int)$m[1] : null;
}
/** The watched shares Mover Tuning leaves alone now, as their pool is below its moving threshold: share => [pool, used, threshold] */
function sm_below(array $c): array {
    $mt = sm_read_cfg(SM_MT . '/ca.mover.tuning.cfg');
    if (!$mt) return [];
    $pct = fn($v) => preg_match('/^\d+$/', $v ?? '') && (int)$v <= 100 ? (int)$v : null;
    $out = [];
    foreach (sm_shares($c) as $s) {
        $sc = sm_read_cfg(SM_SHARES . "/$s.cfg");
        $pool = $sc['shareCachePool'] ?? '';
        if (($sc['shareUseCache'] ?? '') !== 'yes' || $pool === '' || ($used = sm_used($pool)) === null) continue;
        $o = sm_read_cfg(SM_MT . "/shareOverrideConfig/$s.cfg");
        if (($o['moverOverride'] ?? '') !== 'yes') $o = [];
        $limit = $pct($o['movingThreshold'] ?? null) ?? $pct($mt['movingThreshold'] ?? null) ?? 85; // 85: Mover Tuning's own fallback
        $get = fn($k) => ($o[$k] ?? '') !== '' ? $o[$k] : ($mt[$k] ?? '');
        $all = $get('omovercfg') === 'yes' ? $pct($get('omoverthresh')) : null; // "Move ALL files" has its own threshold
        if ($used < $limit && !($all !== null && $used > $all)) $out[$s] = [$pool, $used, $limit];
    }
    return $out;
}
function sm_below_text(array $below): array {
    return array_map(fn($s, $b) => "Share \"$s\": pool $b[0] is $b[1]% full, below Mover Tuning's moving threshold of $b[2]%, so nothing moves and no torrent is stopped.", array_keys($below), $below);
}

/** What Mover Tuning's own settings still need for this to work */
function sm_setup(array $c): array {
    $mt = sm_read_cfg(SM_MT . '/ca.mover.tuning.cfg');
    if (!$mt) return ['Mover Tuning is not installed, or its settings were never saved.'];
    $out = [];
    foreach (['beforeScript' => 'before.sh', 'afterScript' => 'after.sh'] as $k => $f)
        if (basename($mt[$k] ?? '') !== $f || !str_contains($mt[$k], SM)) $out[] = "Mover Tuning: set the script to run " . substr($k, 0, -6) . ' mover to /usr/local/emhttp/plugins/' . SM . "/$f";
    if (($mt['omovercfg'] ?? '') === 'yes') $out[] = 'Mover Tuning: "Move ALL files" above a pool percentage is on. Above it, the ignore list is skipped and torrents move early.';
    if (($mt['force'] ?? '') === 'yes') $out[] = 'Mover Tuning: "Force move of all files on a schedule" is on. That move skips the ignore list.';
    if (($mt['movenow'] ?? 'yes') !== 'yes') $out[] = 'Mover Tuning: the Move Now button does not follow the filters, so it moves every torrent.';
    $sys = sm_read_cfg(dirname(SM_SHARES) . '/share.cfg');
    $ver = preg_match('/"([\d.]+)/', (string)@file_get_contents(getenv('SM_VERSION') ?: '/etc/unraid-version'), $m) ? $m[1] : '0';
    if (version_compare($ver, '7.2.1', '>=') && ($sys['shareMoverSchedule'] ?? '') !== '')
        $out[] = 'Unraid\'s own mover has a schedule. It does not read the ignore list, so it moves every torrent: set Mover schedule to Disabled in Mover Settings. Its Move button on the Main page does the same, so use Move Now in Mover Tuning instead.';
    try { $own = sm_own(sm_extra($c), sm_pools()); } catch (Hold $e) { $own = []; }
    foreach (sm_shares($c) as $s) {
        foreach ($own as [$l, $p, $glob])
            if ($glob ? fnmatch($p, "$s/x/x") && fnmatch($p, "$s/y") : $p === $s) $out[] = "Your own ignore list holds all of share \"$s\" with the line $l. Take that line out, or nothing in it ever moves. Seed Mover adds its own lines by itself.";
        $sc = sm_read_cfg(SM_SHARES . "/$s.cfg");
        if (!$sc) { $out[] = "Share \"$s\" does not exist."; continue; }
        if (($sc['shareUseCache'] ?? '') !== 'yes') $out[] = "Share \"$s\" does not move from a pool to other storage (its mover action must be Primary to Secondary).";
        $o = sm_read_cfg(SM_MT . "/shareOverrideConfig/$s.cfg");
        if (($o['moverOverride'] ?? '') !== 'yes') $o = [];
        $get = fn($k) => ($o[$k] ?? '') !== '' ? $o[$k] : ($mt[$k] ?? '');
        if ($get('filelistf') !== 'yes' || trim($get('filelistv')) !== SM_LIST) $out[] = "Share \"$s\": set Mover Tuning's ignore list (Skip files listed in text file) to " . SM_LIST . '. Until then torrents are not protected.';
        if ($get('age') === 'yes' && (int)$get('daysold') > 0) $out[] = "Share \"$s\": turn off Mover Tuning's age filter. While it is on ({$get('daysold')} days), a finished torrent still waits that long.";
    }
    return $out;
}

/** Whether every file a torrent had on a pool ([path there => share/path]) has left it. A file that is nowhere, as with a pool not mounted, has not moved. */
function sm_moved(array $at): bool {
    foreach ($at as $path => $rel) if (file_exists($path) || !file_exists(SM_MNT . "/user/$rel")) return false;
    return (bool)$at;
}

function sm_resume(array $c): void {
    $was = json_decode((string)@file_get_contents(SM_STOPPED), true);
    if (!is_array($was)) return;
    foreach (sm_clients($c) as $name => $new) {
        if (empty($was[$name]['ids'])) { unset($was[$name]); continue; }
        $ids = $c['AFTER_MOVE'] === 'stop' ? array_values(array_filter($was[$name]['ids'], fn($id) => !sm_moved($was[$name]['at'][$id] ?? []))) : $was[$name]['ids'];
        try {
            if ($ids) {
                $new()->start($ids, array_values(array_intersect($was[$name]['forced'], $ids)));
                sm_log("$name: started " . count($ids) . ' torrents again');
            }
            if ($stay = count($was[$name]['ids']) - count($ids)) sm_log("$name: $stay torrents stay stopped, as all their files have moved");
            unset($was[$name]);
        } catch (ClientError $e) {
            sm_log("$name: could not start torrents again: " . $e->getMessage() . '. The next run tries again.');
            sm_notify("$name: " . count($ids) . ' torrents are still stopped: ' . $e->getMessage());
        }
    }
    if ($was) sm_write(SM_STOPPED, json_encode($was)); else @unlink(SM_STOPPED);
}

function sm_before(array $c): int {
    sm_hold_all($c);
    sm_resume($c); // left by a run that was killed
    try {
        $extra = sm_extra($c);
        [$torrents, $clients, $lines, $n] = sm_plan($c);
    } catch (Throwable $e) {
        sm_log('Nothing moves from ' . (implode(', ', sm_shares($c)) ?: 'any share') . ' this run: ' . $e->getMessage());
        sm_notify('Nothing moves this run: ' . $e->getMessage());
        return 1;
    }
    // held whole, so that nothing moves from under a running torrent should the pool pass the threshold just now
    $below = sm_below($c);
    if ($below) $lines = array_merge(array_filter($lines, fn($l) => !isset($below[explode('/', $l)[0]])), array_keys($below));
    $test = (sm_read_cfg(SM_MT . '/ca.mover.tuning.cfg')['testmode'] ?? '') === 'yes';
    if ($c['PAUSE'] === 'yes' && !$test) {
        $stop = [];
        foreach ($torrents as $t)
            if ($t['active'] && array_diff($t['from'], array_keys($below))) { $stop[$t['client']]['ids'][] = $t['id']; $stop[$t['client']]['at'][$t['id']] = $t['at']; $stop[$t['client']]['forced'] ??= []; if ($t['forced']) $stop[$t['client']]['forced'][] = $t['id']; }
        if ($stop) {
            sm_write(SM_STOPPED, json_encode($stop)); // first: a crash from here on still starts them again
            foreach ($stop as $name => $s)
                try {
                    $clients[$name]->stop($s['ids']);
                    $until = time() + 30;
                    do { sleep(1); $left = array_filter($clients[$name]->torrents(), fn($t) => $t['active'] && in_array($t['id'], $s['ids'])); } while ($left && time() < $until);
                    sm_log("$name: stopped " . count($s['ids']) . ' finished torrents while their files move');
                } catch (ClientError $e) {
                    sm_log("$name: could not stop torrents: " . $e->getMessage() . '. Mover Tuning leaves files in use where they are.');
                }
            sleep(2); // the client closes its files
        }
    }
    sm_write(SM_LIST, implode("\n", array_merge($extra, array_map(fn($l) => "/mnt/user/$l", $lines))) . "\n");
    sm_log("Free to move: $n[free] files (" . sm_size($n['free_b']) . "). Held: $n[held] files (" . sm_size($n['held_b']) . ').');
    foreach (sm_below_text($below) as $s) sm_log($s);
    return 0;
}

function sm_preview(array $c): int {
    echo 'Seed Mover ' . SM_CODE . "\n";
    // a file saved as "seed.mover2 (1).plg" is a second plugin to Unraid: the first stays registered beside it
    $plgs = [];
    foreach (glob((getenv('SM_PLGS') ?: '/boot/config/plugins') . '/seed[.-]mover*.plg') ?: [] as $f)
        $plgs[] = basename($f) . ' (' . (preg_match('/<PLUGIN [^>]*version="([^"]+)"/', (string)file_get_contents($f), $m) ? $m[1] : 'unreadable') . ')';
    if ($plgs && $plgs !== ['seed.mover2.plg (' . SM_CODE . ')'])
        echo 'SET UP: Unraid has ' . implode(' and ', $plgs) . ' installed, and the code that runs is ' . SM_CODE . '. Remove every one of them, then install one file named exactly seed.mover2.plg. Your settings stay.' . "\n";
    foreach (sm_setup($c) as $s) echo "SET UP: $s\n";
    if ($c['EXTRA_LIST'] === '') echo "Your own ignore list: none set, so only torrents and recent files are held.\n";
    else try {
        echo "Your own ignore list, $c[EXTRA_LIST]:\n";
        $pools = sm_pools(); $used = [];
        foreach (sm_own(sm_extra($c), $pools) as [$l, $p, $glob]) $used[$l] = $glob ? 'pattern' : (sm_on_pool($p, $pools) ? 'in use' : 'nothing there on a pool now');
        foreach (sm_extra($c) as $l) echo "  $l  (" . ($used[$l] ?? 'IGNORED: not a path under /mnt/user or a pool') . ")\n";
    } catch (Hold $e) {}
    try { sm_extra($c); [$torrents, , $lines, $n] = sm_plan($c); }
    catch (Throwable $e) { echo "\nNothing would move: " . $e->getMessage() . "\n"; return 1; }
    printf("\n%-9s %7s %10s  %s\n", 'VERDICT', 'RATIO', 'SEEDED', 'TORRENT (only those with files on a pool)');
    foreach ($torrents as $t)
        if ($t['on_pool'])
            printf("%-9s %7s %8.1f d  %s\n", $t['own'] ? 'own list' : ($t['moves'] ? 'move' : ($t['finished'] ? 'shared' : 'hold')), is_infinite($t['ratio']) ? 'inf' : number_format($t['ratio'], 2), $t['seed_s'] / 86400, preg_replace('/[[:cntrl:]]/', '?', $t['name']));
    echo "\nFree to move: $n[free] files (" . sm_size($n['free_b']) . "), of which $n[other] (" . sm_size($n['other_b']) . ") belong to no torrent and are older than your days to keep. Held: $n[held] files (" . sm_size($n['held_b']) . ").\n";
    if (in_array(true, array_column($torrents, 'own'), true)) echo "\"own list\": finished, but a line in your own ignore list keeps files of it on the pool.\n";
    echo "\"shared\": finished, but another torrent that still has to seed uses the same files.\nMover Tuning's thresholds still decide whether a run moves anything.\n";
    foreach (sm_below_text(sm_below($c)) as $s) echo "Now: $s\n";
    echo $c['PAUSE'] !== 'yes' ? "Torrents are not stopped for a run, so they go on seeding after it.\n" : ($c['AFTER_MOVE'] === 'stop'
        ? "After a run, a torrent whose files have all moved stays stopped. One with files still on the pool starts again.\n"
        : "After a run, every torrent that was stopped for it starts again.\n");
    if (count($lines) > 5000) echo 'Note: the ignore list has ' . count($lines) . " lines; a very long one can keep Mover Tuning from moving anything.\n";
    return 0;
}

if (PHP_SAPI === 'cli' && realpath($argv[0]) === __FILE__) {
    ini_set('memory_limit', '1G');
    set_error_handler(function ($no, $msg, $file, $line) { if (error_reporting() & $no) throw new ErrorException("$msg ($file:$line)"); return true; });
    $c = sm_cfg();
    try {
        switch ($argv[1] ?? '') {
            case 'before': exit(sm_before($c));
            case 'after': sm_hold_all($c); sm_resume($c); exit(0);
            case 'idle': sm_hold_all($c); exit(0);
            case 'preview': exit(sm_preview($c));
        }
    } catch (Throwable $e) { sm_log('Error: ' . $e->getMessage()); sm_notify($e->getMessage()); exit(1); }
    fwrite(STDERR, "usage: engine.php before|after|preview|idle\n");
    exit(2);
}

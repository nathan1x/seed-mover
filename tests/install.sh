#!/bin/bash
# Installs the .plg the way Unraid's plugin script does (existing files are skipped), over older code, in a private namespace.
if [ "$1" != in ]; then exec unshare -mpf --mount-proc bash "$0" in "${PLG:-$(cd "$(dirname "$0")/.." && pwd)/seed.mover.plg}"; fi
cp "$2" /tmp/sm.plg; mkdir -p /boot /usr/local/emhttp; mount -t tmpfs b /boot; mount -t tmpfs e /usr/local/emhttp
D=/usr/local/emhttp/plugins/seed.mover; C=/boot/config/plugins/seed.mover; mkdir -p $D $C; F=0
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=1; fi; }
echo '<?php echo "old";' | tee $D/engine.php >$D/clients.php; printf 'SHARES="data"\nQB_PASS="p"\n' >$C/seed.mover.cfg; sed 's/version="2[^"]*"/version="2026.12.27d"/' /tmp/sm.plg >/boot/config/plugins/seed.mover2.plg
cat >/tmp/inst.php <<'P'
<?php $x = simplexml_load_file($argv[1], null, LIBXML_NOCDATA);
foreach ($x->FILE as $f) { $a = $f->attributes(); if ((string)($a->Method ?: 'install') !== $argv[2]) continue; $n = (string)$a->Name;
  if ($n) { if (!file_exists(dirname($n))) mkdir(dirname($n), 0770, true); if (!file_exists($n)) file_put_contents($n, trim($f->INLINE) . PHP_EOL); chmod($n, octdec($a->Mode)); }
  elseif ($a->Run) { file_put_contents('/tmp/i.sh', $f->INLINE); passthru("$a->Run /tmp/i.sh", $rc); if ($rc) { echo "run failed $rc\n"; exit(1); } } }
P
v=$(sed -n 's/^<PLUGIN.*version="\([^"]*\)".*/\1/p' /tmp/sm.plg)
for i in "over old code" "over itself"; do php /tmp/inst.php /tmp/sm.plg install; ok "$i: installs, the code that runs is $v" "[ \"\$(php $D/engine.php preview | head -1)\" = 'Seed Mover $v' ]"; done
ok "the old name's file is taken away" "[ ! -e /boot/config/plugins/seed.mover2.plg ] && [ -e /boot/config/plugins-removed/seed.mover2.plg ]"; cp /tmp/sm.plg /boot/config/plugins/seed.mover.plg
ok "no mismatch reported" "! php $D/engine.php preview | grep -q 'Unraid has'"
cp /tmp/sm.plg "/boot/config/plugins/seed.mover (1).plg"
ok "a second copy under another name is reported" "php $D/engine.php preview | grep -qF 'seed.mover (1).plg ($v)'"
ok "settings kept, list holds the share" "grep -q 'QB_PASS=\"p\"' $C/seed.mover.cfg && grep -qx /mnt/user/data $C/hold.txt && [ -x $D/before.sh ]"
php /tmp/inst.php /tmp/sm.plg remove >/dev/null; ok "removal leaves settings and the list" "[ ! -e $D ] && grep -qx /mnt/user/data $C/hold.txt"
[ $F = 0 ] && echo "ALL OK"; exit $F

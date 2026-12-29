#!/bin/bash
# End to end: a real torrent client, real transfers, and Mover Tuning's real age_mover, unchanged, in a private mount namespace.
# usage: e2e.sh qb|tr|de MOVER_TUNING_SOURCE_DIR   (root; needs rsync gawk mergerfs transmission-daemon and the client under test)
if [ "$3" != in ]; then
    here=$(cd "$(dirname "$0")" && pwd)
    W=$(mktemp -d /tmp/sm-e2e.XXXXXX); cp -r "$here/../src" "$W/src"; cp -r "$2" "$W/mt"; chmod -R u+rwX,+x "$W/mt" "$W/src"
    W=$W timeout 150 unshare -mpf --mount-proc --kill-child bash "$0" "$1" "$2" in; rc=$?
    [ -n "$KEEP" ] && echo "kept $W" || rm -rf "$W"; exit $rc
fi
kind=$1; F=0
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=$((F + 1)); fi; }
mount -t tmpfs t /mnt; mkdir -p /mnt/cache /mnt/user0 /mnt/user
mount -t tmpfs c /mnt/cache; mount -t tmpfs a /mnt/user0
mkdir -p /boot /usr/local/emhttp; mount -t tmpfs b /boot; mount -t tmpfs e /usr/local/emhttp; mount -t tmpfs r /var/run 2>/dev/null
mkdir -p /mnt/{cache,user0}/{data,media} /boot/config/{pools,shares} /boot/config/plugins/{ca.mover.tuning,seed.mover} /usr/local/emhttp/{plugins,state,webGui/scripts}
mergerfs -o category.create=ff,cache.files=full,use_ino /mnt/cache:/mnt/user0 /mnt/user || exit 3
cp -r $W/mt /usr/local/emhttp/plugins/ca.mover.tuning; cp -r $W/src /usr/local/emhttp/plugins/seed.mover
P=/usr/local/emhttp/plugins/seed.mover; AM=/usr/local/emhttp/plugins/ca.mover.tuning/age_mover
printf '#!/bin/bash\necho "$*" >>%s/notices\n' $W >/usr/local/emhttp/webGui/scripts/notify; chmod +x /usr/local/emhttp/webGui/scripts/notify
touch /boot/config/pools/cache.cfg; echo 'timeZone="UTC"' >/boot/config/ident.cfg; echo 'version="7.2.0"' >/etc/unraid-version 2>/dev/null
echo 'shareCacheEnabled="yes"' >/boot/config/share.cfg
for s in data media; do printf 'shareUseCache="yes"\nshareCachePool="cache"\nshareCachePool2=""\n' >/boot/config/shares/$s.cfg; done
sed -e 's|^beforeScript=.*|beforeScript="'$P'/before.sh"|; s|^afterScript=.*|afterScript="'$P'/after.sh"|; s|^filelistf=.*|filelistf="yes"|; s|^filelistv=.*|filelistv="/boot/config/plugins/seed.mover/hold.txt"|; s|^movingThreshold=.*|movingThreshold="0"|; s|^freeingThreshold=.*|freeingThreshold="0"|' \
    /usr/local/emhttp/plugins/ca.mover.tuning/default.cfg >/boot/config/plugins/ca.mover.tuning/ca.mover.tuning.cfg
# the data: two torrents, one with awkward names; each hardlinked into the media share; and files of no torrent
D=/mnt/user/data; C=/mnt/cache
mkdir -p "$C/data/tor/Done [1080p] It's" $C/media/tv
head -c 3000000 /dev/urandom >"$C/data/tor/Done [1080p] It's/ep 1.mkv"; head -c 200000 /dev/urandom >"$C/data/tor/Done [1080p] It's/ep 2 & [x].mkv"
head -c 3000000 /dev/urandom >"$C/data/tor/Young {2}.mkv"
ln "$C/data/tor/Done [1080p] It's/ep 1.mkv" $C/media/tv/done.mkv; ln "$C/data/tor/Young {2}.mkv" $C/media/tv/young.mkv
echo n >$C/data/new.txt; echo o >$C/data/old.txt
O="$C/media/Kill ’Em All (1983)/Hell's Kitchen (US)"; mkdir -p "$O"; echo o >"$O/old [WEBDL-1080p][h264].mkv"
mkdir -p $C/data/incomplete/{tv,movies/job}; echo i >$C/data/incomplete/movies/part; echo /mnt/user/data/incomplete/ >/boot/own.txt # what usenet has in hand
# symbolic links, which Mover Tuning moves since 2026.12.29: one of no torrent to a file that stays, one in the held folder
L="$C/data/links"; mkdir -p $L; ln -s "../tor/Young {2}.mkv" "$L/old [link] It's"; ln -s /nowhere $C/data/incomplete/movies/link
chmod -R a+rwX $C /mnt/user0
transmission-create -o $W/done.torrent "$D/tor/Done [1080p] It's" >/dev/null; transmission-create -o $W/young.torrent "$D/tor/Young {2}.mkv" >/dev/null
ln -s /mnt/user/data /data 2>/dev/null; trap 'rm -f /data' EXIT # what a container calls it
cat >/boot/config/plugins/seed.mover/seed.mover.cfg <<X
SHARES="data, media"
PATH_MAP="/data=/mnt/user/data"
OTHER_DAYS="0.0001"
EXTRA_LIST="/boot/own.txt"
X
conf() { echo "$1" >>/boot/config/plugins/seed.mover/seed.mover.cfg; }
wait_for() { for _ in {1..40}; do eval "$1" >/dev/null 2>&1 && return; sleep 0.5; done; echo "timeout: $1"; tail -5 $W/*.log; api torrents/info | jq -c ".[]|[.name,.state,.ratio,.progress,.uploaded]"; transmission-remote 9191 -l; transmission-remote 9191 -t1 -ip; exit 4; }
leech() { mkdir -p $W/leech $W/dl; transmission-daemon -g $W/leech -w $W/dl -p 9191 -P 51999 --no-dht --no-lpd -M; wait_for 'transmission-remote 9191 -l'; transmission-remote 9191 -a $W/done.torrent >/dev/null; }
case $kind in
qb) export HOME=$W; mkdir -p $W/qb
    qbittorrent-nox --profile=$W/qb --webui-port=8181 --torrenting-port=51000 >$W/qb.log 2>&1 </dev/null & # asks for the legal notice once
    sleep 1; pkill -x qbittorrent-nox; mkdir -p $W/qb/qBittorrent/config
    printf '[LegalNotice]\nAccepted=true\n[BitTorrent]\nSession\\DHTEnabled=false\nSession\\LSDEnabled=false\n' >$W/qb/qBittorrent/config/qBittorrent.conf
    stdbuf -oL qbittorrent-nox --profile=$W/qb --webui-port=8181 --torrenting-port=51000 >$W/qb.log 2>&1 </dev/null &
    wait_for "grep -q 'temporary password' $W/qb.log"; pw=$(sed -n 's/.*session: //p' $W/qb.log | tail -1)
    conf 'QB_URL="http://127.0.0.1:8181/"'; conf 'QB_KEY="wrong"'; conf 'QB_USER="admin"'; conf "QB_PASS=\"$pw\""
    api() { local p=$1; shift; curl -sf -b $W/ck -c $W/ck "http://127.0.0.1:8181/api/v2/$p" "$@"; }
    api auth/login --data-urlencode username=admin --data-urlencode "password=$pw" >/dev/null
    for t in done young; do api torrents/add -F "torrents=@$W/$t.torrent" -F savepath=/data/tor -F skip_checking=true >/dev/null; done
    wait_for '[ $(api torrents/info | jq "map(select(.progress==1))|length") = 2 ]'
    leech; transmission-remote 9191 -t all --peers 1 >/dev/null
    h=$(api torrents/info | jq -r '.[]|select(.name|startswith("Done")).hash')
    # the leecher finds the client by the client calling it
    api torrents/addPeers -d "hashes=$h&peers=$(hostname -I | cut -d" " -f1):51999" >/dev/null
    ratio() { api torrents/info | jq -e '.[]|select(.name|startswith("Done"))|.ratio>=1 or .ratio<0'; }
    state() { api torrents/info | jq -r '.[]|.name[0:4]+"="+.state+":"+(.progress|tostring)' | sort | xargs; }
    recheck() { api torrents/recheck -d "hashes=$h" >/dev/null; sleep 4; } ;;
esac
wait_for ratio || true
echo "before: $(state)"
php $P/engine.php preview | tee $W/preview
ok "preview: Done moves, Young stays" "grep -q '^move.*Done' $W/preview && grep -q '^hold.*Young' $W/preview"
ok "preview: nothing left to set up" "! grep -q 'SET UP' $W/preview"
php $P/engine.php idle
export SM_QUIET=1
sleep 9; for n in "A - (B) Don't ’Em é [WEBDL-1080p Proper][h265].mkv" 'back\slash ? $x & 1.flac'; do echo n >"$O/$n"; touch -d 2014-01-27 "$O/$n"; done; date >$C/data/new.txt # old.txt is past the 8.6 seconds of OTHER_DAYS, new.txt is not
# below the moving threshold: the before script runs, nothing moves, nothing stops
MC=/boot/config/plugins/ca.mover.tuning/ca.mover.tuning.cfg; sed -i 's|^movingThreshold=.*|movingThreshold="99"|' $MC
( while [ ! -e $W/low_done ]; do s=$(state 2>/dev/null); [[ $s != *Done=*[Pp]aused* && $s != *Done=stopped* ]] || touch $W/low_stopped; sleep 0.1; done ) &
(cd /tmp; MOVER_RUN_METHOD=cron $AM start >$W/run0.log 2>&1); touch $W/low_done
ok "below the threshold: nothing moved, the torrent never stopped" "[ -f \"$C/data/tor/Done [1080p] It's/ep 1.mkv\" ] && [ -z \"\$(find /mnt/user0 -type f)\" ] && [ ! -e $W/low_stopped ] && grep -q 'no torrent is stopped' $W/run0.log && grep -q 'below moving threshold' $W/run0.log"
sed -i 's|^movingThreshold=.*|movingThreshold="0"|' $MC; ln -s ../new.txt "$L/new [link] & x"; ln -s /nowhere $L/new-dangling; date >$C/data/new.txt; touch "$O"/A* "$O"/back*; touch -d 2014-01-27 "$O"/A* "$O"/back*
# a watcher sees the torrent stopped while files move
( for _ in {1..400}; do s=$(state 2>/dev/null); [[ $s != *Done=*[Pp]aused* && $s != *Done=stopped* ]] || { touch $W/was_stopped; break; }; sleep 0.1; done ) &
cd /tmp; MOVER_RUN_METHOD=cron $AM start >$W/run.log 2>&1; echo "age_mover exit $?"
grep -aE 'Before script|After script|stay where|Free to move|stopped|started' $W/run.log
ok "finished torrent moved" "[ -f \"/mnt/user0/data/tor/Done [1080p] It's/ep 1.mkv\" ] && [ -f \"/mnt/user0/data/tor/Done [1080p] It's/ep 2 & [x].mkv\" ] && [ ! -e \"$C/data/tor/Done [1080p] It's/ep 1.mkv\" ]"
ok "its hardlink moved with it, still one file" "[ /mnt/user0/media/tv/done.mkv -ef \"/mnt/user0/data/tor/Done [1080p] It's/ep 1.mkv\" ]"
ok "unfinished torrent and its hardlink stayed" "[ \"$C/data/tor/Young {2}.mkv\" -ef $C/media/tv/young.mkv ] && [ ! -e /mnt/user0/media/tv/young.mkv ]"
ok "new loose file stayed, old one moved" "[ -f $C/data/new.txt ] && [ -f /mnt/user0/data/old.txt ]"
ok "fresh files with a 2014 date and awkward names stayed, their old neighbour moved" "[ \$(ls \"$O\" | wc -l) = 2 ] && [ \"\$(ls \"/mnt/user0/${O#$C/}\")\" = 'old [WEBDL-1080p][h264].mkv' ]"
ok "own list: the incomplete folder stays, its empty folders too" "[ -d $C/data/incomplete/tv ] && [ -d $C/data/incomplete/movies/job ] && [ -f $C/data/incomplete/movies/part ] && [ ! -e /mnt/user0/data/incomplete ]"
ok "symbolic links: new ones and those in the held folder stayed" "[ -L \"$L/new [link] & x\" ] && [ -L $L/new-dangling ] && [ -L $C/data/incomplete/movies/link ]"
if grep -q ignoreSymlinks /usr/local/emhttp/plugins/ca.mover.tuning/default.cfg; then
    ok "an old link moved as a link, and still leads to the file that stayed" "[ -L \"/mnt/user0/data/links/old [link] It's\" ] && [ ! -L \"$L/old [link] It's\" ] && [ \"$D/links/old [link] It's\" -ef \"$D/tor/Young {2}.mkv\" ]"
fi
ok "torrent was stopped during the run" "[ -e $W/was_stopped ]"
ok "list back to hold everything" "[ \"\$(xargs </boot/config/plugins/seed.mover/hold.txt)\" = '/mnt/user/data/incomplete/ /mnt/user/data /mnt/user/media' ]"
echo "after the run: $(state)"
ok "moved torrent stays stopped, the other still runs" "[[ \"\$(state)\" =~ ^Done=(paused|stopped)UP:1\ Youn= && \"\$(state)\" != *Youn=[ps][at][uo][sp]* ]]"
api torrents/resume -d "hashes=$h" >/dev/null
sleep 2; recheck; echo "after a full recheck: $(state)"
ok "both torrents complete and running after a recheck" "[[ \"\$(state)\" =~ ^Done=[a-zA-Z0-9]*UP:1\ Youn=[a-zA-Z0-9]*UP:1\$ && \"\$(state)\" != *aused* ]]"
# client gone: nothing may move
pkill -x qbittorrent-nox; pkill -x transmission-da; pkill -f deluged; sleep 1
touch -d '20 days ago' $C/data/new.txt; touch -h -d '20 days ago' $L/new*
MOVER_RUN_METHOD=cron $AM start >$W/run2.log 2>&1
ok "client down: nothing moved, one notice" "[ -f $C/data/new.txt ] && [ -L $L/new-dangling ] && [ -f $C/media/tv/young.mkv ] && [ \$(grep -c 'Nothing moves this run' $W/notices) = 1 ]"
[ $F = 0 ] && echo "ALL OK" || { echo "$F failed"; tail -50 $W/run.log; cat $W/notices; }
exit $F

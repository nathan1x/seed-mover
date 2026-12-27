#!/bin/bash
# The rules, the list, the failures and the three clients' calls, against mock.php. Touches only its own temp folder.
S=$(cd "$(dirname "$0")/../src" && pwd); H=$(cd "$(dirname "$0")" && pwd); W=$(mktemp -d); F=0; PORT=18977
trap 'kill $srv 2>/dev/null; rm -rf "$W"' EXIT
export SM_QUIET=1 SM_CONF=$W/c SM_RUN=$W/c SM_MNT=$W/mnt SM_POOLS=$W/pools SM_SHARES=$W/shares SM_MT=$W/mt MOCK=$W
mkdir -p $W/{c,mnt/{cache,user}/data,pools,shares,mt/shareOverrideConfig}; touch $W/pools/cache.cfg
php -S 127.0.0.1:$PORT "$H/mock.php" >/dev/null 2>&1 & srv=$!; sleep 1
ok() { if eval "$2"; then echo "ok   $1"; else echo "FAIL $1"; F=$((F + 1)); [ -z "$OUT" ] || echo "$OUT"; cat $W/c/hold.txt; fi; }
cfg() { printf '%s\n' 'SHARES="data"' 'PATH_MAP="/data=/mnt/user/data"' "QB_URL=\"http://127.0.0.1:$PORT/qb\"" 'QB_KEY="k3y"' "$@" >$W/c/seed.mover.cfg; }
f() { local p; for p; do mkdir -p "$W/mnt/cache/data/$(dirname "$p")"; echo x >"$W/mnt/cache/data/$p"; done; }
run() { OUT=$(php $S/engine.php "$1" 2>&1); RC=$?; }
held() { grep -qxF "/mnt/user/data/$1" $W/c/hold.txt; }
t() { # hash ratio seed_days progress state forced file...
    local h=$1 r=$2 d=$3 p=$4 s=$5 fs=$6; shift 6
    jq -nc --arg h $h --argjson r $r --argjson d $d --argjson p $p --arg s $s --argjson fs $fs '{hash:$h,name:$h,ratio:$r,seeding_time:($d*86400|floor),progress:$p,amount_left:(if $p<1 then 5 else 0 end),state:$s,force_start:$fs,save_path:"/data/t",download_path:"",files:[$ARGS.positional[]|{name:.,progress:$p}]}' --args "$@"
}
qb() { jq -sc . >$W/qb.json; : >$W/calls; }
f t/A/1 t/A/2 t/B/1 t/B/2 t/time t/inf t/x.mkv 't/we[i]rd *\/1' t/dl.mkv.'!qB' t/shared loose t/check
{ t A 1.0 1 1 uploading true A/1 A/2; t B 0.999 13.9 1 stalledUP false B/1 B/2; t time 0 14 1 stalledUP false time; t inf -1 0 1 stoppedUP false inf
  t S1 5 0 1 stalledUP false shared x.mkv; t S2 0 0 1 stalledUP false shared; t dl 3 20 0.5 downloading false dl.mkv; t check 3 20 1 checkingUP false check; } | qb
cfg; run before
ok 'ratio, time and infinite ratio release' '[ $RC = 0 ] && ! held t/A && ! held t/A/1 && ! held t/time && ! held t/inf && ! held t/x.mkv'
ok 'short of both holds, its folder as one line' 'held t/B && ! held t/B/1'
ok 'a file another torrent still seeds holds' 'held t/shared'
ok 'unfinished download and torrent being checked hold' 'held "t/dl.mkv.!qB" && held t/check'
ok 'new loose files hold' 'held loose && ! held t && ! grep -qx /mnt/user/data $W/c/hold.txt'
ok 'stops what moves and runs, no more' 'grep -qx "qb stop A|time|S1" $W/calls'
run after
ok 'after: starts them, forced ones forced, the list holds all' 'grep -qx "qb start A|time|S1" $W/calls && grep -qx "qb setForceStart A" $W/calls && ! grep -q "start.*inf" $W/calls && [ "$(cat $W/c/hold.txt)" = /mnt/user/data ] && [ ! -e $W/c/stopped.json ]'
cfg 'RULE="all"'; { t A 1.0 1 1 uploading false A/1 A/2; t B 2 15 1 stalledUP false B/1 B/2; } | qb; run before
ok 'rule all needs both' 'held t/A && ! held t/B'
run before; ok 'a run killed before its after script: the next one starts them first' 'grep -q "start B" $W/calls'; run after
echo mine >$W/own; echo '/mnt/user/data/keep' >$W/own; cfg "EXTRA_LIST=\"$W/own\"" 'OTHER_DAYS="0"'; run before
ok 'own list kept, OTHER_DAYS 0 frees loose files' 'held keep && ! held loose'
run after; printf 'testmode="yes"\n' >$W/mt/ca.mover.tuning.cfg; : >$W/calls; run before; ok 'Mover Tuning test mode stops no torrent' '[ ! -s $W/calls ]'; rm $W/mt/ca.mover.tuning.cfg
rm -f $W/mnt/cache/data/t/{M,N}*; f t/M/1 t/M/2 t/N/1 t/N/2 t/O
mv_() { local p; for p; do mkdir -p "$W/mnt/user/data/$(dirname $p)"; mv $W/mnt/cache/data/$p $W/mnt/user/data/$p; done; }
two() { { t M 2 1 1 uploading true M/1 M/2; t N 2 1 1 uploading true N/1 N/2; t O 2 1 1 stoppedUP false O; } | qb; }
two; cfg; run before; mv_ t/M/1 t/M/2 t/N/1; run after
ok 'all files moved: stays stopped; one left on the pool: starts, still forced' 'grep -qx "qb start N" $W/calls && grep -qx "qb setForceStart N" $W/calls && [ $(grep -c "qb start" $W/calls) = 1 ] && [ ! -e $W/c/stopped.json ] && [[ $OUT == *"1 torrents stay stopped"* ]]'
two; run before; mv_ t/N/2; : >$W/calls; run before
ok 'a run cut short after the move: the next one leaves it stopped, and starts nothing' '! grep -q "qb start" $W/calls && [ ! -e $W/c/stopped.json ]'; run after
f t/M/1 t/M/2; two; run before; mv $W/mnt/cache $W/mnt/away; rm -r $W/mnt/user/data/t/M; run after; mv $W/mnt/away $W/mnt/cache
ok 'files gone with their pool have not moved: starts' 'grep -qx "qb start M" $W/calls'
two; run before; mv_ t/M/1 t/M/2; : >$W/calls; cfg 'QB_URL="http://127.0.0.1:1"'; run after
ok 'all moved: stays stopped with the client down too' '[ ! -e $W/c/stopped.json ]'
rm -r $W/mnt/user/data/t/M; f t/M/1 t/M/2; two; cfg 'AFTER_MOVE="start"'; run before; mv_ t/M/1 t/M/2; run after
ok 'set to start again: starts although moved' 'grep -qx "qb start M" $W/calls'
f t/M/1 t/M/2; two; cfg; run before; jq -c 'map_values(del(.at))' $W/c/stopped.json >$W/s; cp $W/s $W/c/stopped.json; run after
ok 'a record from an older version starts all' 'grep -qx "qb start M" $W/calls'
f t/M/1 t/M/2; mkdir -p $W/bin; printf 'shareUseCache="yes"\nshareCachePool="cache"\n' >$W/shares/data.cfg
mt() { printf '%s\n' "$@" >$W/mt/ca.mover.tuning.cfg; }
stopped() { grep -q "qb stop" $W/calls; }
two; cfg; mt 'movingThreshold="100"'; run before
ok 'below the moving threshold: no torrent stopped, the share held whole' '! stopped && [ "$(cat $W/c/hold.txt)" = /mnt/user/data ] && [[ $OUT == *"below Mover Tuning"* ]]'
run after; ok 'and none started' '! grep -q "qb start" $W/calls'
run preview; ok 'preview says so' '[[ $OUT == *"Now: Share \"data\": pool cache is"*"threshold of 100%"* ]]'
mt 'movingThreshold="0"'; run before; ok 'at the threshold: stopped' 'stopped && ! held t/M'; run after
printf '#!/bin/sh\necho zfs\n' >$W/bin/findmnt; printf '#!/bin/sh\n[ "$4" = cache ] && printf "40000\\t60000\\n"\n' >$W/bin/zfs; chmod +x $W/bin/*; P0=$PATH; PATH=$W/bin:$PATH
two; mt 'movingThreshold="60"'; run before; ok 'zfs at exactly 60 of 60: stopped' stopped; run after
two; mt 'movingThreshold="61"'; run before; ok 'zfs at 60 of 61: not stopped' '! stopped && [[ $OUT == *"is 60% full"* ]]'; run after
mt 'movingThreshold="61"' 'omovercfg="yes"' 'omoverthresh="50"'; run before; ok 'Move ALL above 50: stopped' stopped; run after
two; mt 'movingThreshold="60"'; printf 'moverOverride="yes"\nmovingThreshold="70"\n' >$W/mt/shareOverrideConfig/data.cfg; run before; ok "the share's own threshold counts" '! stopped'; run after
printf '#!/bin/sh\nexit 1\n' >$W/bin/zfs; run before; ok 'usage unknown: stopped as before' stopped; run after
PATH=$P0; rm -r $W/bin $W/shares/data.cfg $W/mt/shareOverrideConfig/data.cfg $W/mt/ca.mover.tuning.cfg
rm -rf $W/mnt/user/data/t $W/mnt/cache/data/t/{M,N,O}
all() { ok "holds everything: $1" "[ \$RC = 1 ] && grep -qx /mnt/user/data $W/c/hold.txt"; }
f 't/U/a' 't/U/.unwanted/b.!qB'; t U 0 20 0.5 stalledDL false U/a | jq -c '.files+=[{name:"U/b",progress:0.1,priority:0}]' | qb
cfg 'OTHER_DAYS="0"'; run before; ok 'a deselected file of an unfinished torrent holds' 'held t/U'; run after
cfg 'QB_KEY="bad"'; run before; all 'wrong key'; ok 'and says the key is not one' '[[ $OUT == *"starts with qbt_"* ]]'
cfg 'QB_KEY="qbt_••••••••••••••••••••••abcdef"'; run before; all 'the hidden key'; ok 'and says so' '[[ $OUT == *"copy button"* ]]'
cfg 'QB_KEY=""'; run before; all 'no login'; ok 'and says so' '[[ $OUT == *"none is set"* ]]'
cfg 'QB_KEY=""' 'QB_USER="u"' 'QB_PASS="x"'; run before; all 'wrong password'; ok 'and says so' '[[ $OUT == *"did not accept the user name"* ]]'
cfg 'QB_KEY="bad"' 'QB_USER="u"' 'QB_PASS="p"'; run before; ok 'a wrong key falls back to a right login' '[ $RC = 0 ]'; run after
ok 'nothing outside php tags' '! grep -L "^<?php" $S/*.php | grep . && [ -z "$(php -r "require \"$S/engine.php\";")" ]'
cfg 'QB_URL="http://127.0.0.1:1"'; run before; all 'client down'
cfg 'PATH_MAP=""'; run before; all 'path no mapping covers'; ok 'and says it is empty' '[[ $OUT == *"field is empty"* ]]'
cfg 'PATH_MAP="/data=/mnt/user/wrong"'; run before; all 'mapping to where nothing is'
{ t A 2 1 1 uploading false A/1; jq -c '.save_path="/dl"|.hash="Z"' <<<"$(t Z 0 1 1 uploading false z)"; } | qb; cfg 'PATH_MAP="/data=/mnt/user/data, /dl=/mnt/user/oops"'; run before; all 'one of two mappings wrong'
cfg 'PATH_MAP="nonsense"'; run before; all 'mapping that makes no sense'
cfg 'RATIO="0"' 'SEED_DAYS="0"'; run before; all 'no rule'
cfg "EXTRA_LIST=\"$W/none\""; run before; all 'own list missing'
echo '[{"hash":"A"}]' >$W/qb.json; cfg; run before; all 'answer without the fields'
rm -rf $W/mnt/cache/data; f tr1 tr2 tr3 de1 de2 de3; echo '[]' >$W/qb.json; : >$W/calls
tr() { jq -nc --arg h $1 --argjson r $2 '{hashString:$h,name:$h,uploadRatio:$r,secondsSeeding:0,percentDone:1,leftUntilDone:0,metadataPercentComplete:1,status:6,downloadDir:"/data",files:[{name:$h,length:2,bytesCompleted:2}]}'; }
{ tr tr1 1.5; tr tr2 -1; tr tr3 -2; } | jq -sc . >$W/tr.json
jq -nc '[["de1",1.2],["de2",0.4],["de3",-1]]|map({key:.[0],value:{name:.[0],ratio:.[1],seeding_time:0,is_finished:true,progress:100,state:"Seeding",save_path:"/data",download_location:"/data",files:[{path:.[0]}]}})|from_entries' >$W/de.json
cfg "TR_URL=\"http://127.0.0.1:$PORT/tr/rpc\"" "DE_URL=\"http://127.0.0.1:$PORT/de\"" 'DE_PASS="pw"'; run before
ok 'Transmission and Deluge: ratios read, unfinished held' '! held tr1 && held tr2 && ! held tr3 && ! held de1 && held de2 && held de3'
run after
ok 'both stopped and started' '[ "$(sort $W/calls | xargs)" = "de core.pause_torrents de1 de core.resume_torrents de1 tr torrent-start tr1|tr3 tr torrent-stop tr1|tr3" ]'
cfg "DE_URL=\"http://127.0.0.1:$PORT/de\"" 'DE_PASS="no"'; run before; all 'one client of two fails'
cfg; echo 'x="y"' >$W/mt/ca.mover.tuning.cfg; echo 'shareMoverSchedule="40 3 * * *"' >$W/share.cfg; echo 'version="7.2.1"' >$W/v; export SM_VERSION=$W/v
run preview; ok "Unraid's own schedule is flagged" '[[ $OUT == *"own mover has a schedule"* ]]'
echo 'version="7.1.4"' >$W/v; run preview; ok 'not before 7.2.1' '[[ $OUT != *"own mover has a schedule"* ]]'
echo 'version="7.2.1"' >$W/v; echo 'shareMoverSchedule=""' >$W/share.cfg; run preview; ok 'nor when it is disabled' '[[ $OUT != *"own mover has a schedule"* ]]'
SOON=$(($(date +%s) + 20 * 86400)); touch -d '20 days ago' $W/mnt/cache/data/tr1; t A 0 1 1 uploading false de1 | jq -c '.save_path="/data"' | qb; run preview; ok 'an old date on a fresh file does not free it' '[[ $OUT == *"of which 0 ("* ]]'; export SM_NOW=$SOON; run preview; ok 'old loose files counted apart' '[[ $OUT == *"of which 5 ("* ]]'
rm -rf $W/mnt/cache/data; f dl/A/1 dl/A/2 dl/C 'inc/w [1]/z.tmp' keep/k; touch -d '20 days ago' $W/mnt/cache/data/{keep/k,inc/*/z.tmp}
{ t A 2 1 1 uploading false A/1 A/2; t C 2 1 1 uploading false C; } | jq -c '.save_path="/data/dl"' | qb
printf '%s\r\n' /mnt/cache/data/dl/A/ '/mnt/user/data/inc/w [1]/*.tmp' /mnt/other/data/keep >$W/own; cfg "EXTRA_LIST=\"$W/own\""; run preview
ok 'own list: its torrent marked, the other moves, pattern and foreign pool read as Mover Tuning does' '[[ $OUT == *"own list "*" A"* && $OUT == *"move "*" C"* && $OUT == *"Free to move: 2 files"* && $OUT != *"holds all of"* ]]'
ok 'its lines are listed with their use' '[[ $OUT == *"dl/A/  (in use)"* && $OUT == *"*.tmp  (pattern)"* && $OUT == *"/mnt/other/data/keep  (IGNORED"* ]]'
run before; ok 'a torrent the own list keeps is not stopped' 'grep -qx "qb stop C" $W/calls'; run after
for l in /mnt/user/data/ /mnt/cache/data '/mnt/user/data/*'; do echo "$l" >$W/own; run preview; ok "own list holds the share: $l" '[[ $OUT == *"holds all of share"* && $OUT == *"Free to move: 0 files"* ]]'; done
echo; [ $F = 0 ] && echo "ALL OK" || echo "$F failed"; exit $F

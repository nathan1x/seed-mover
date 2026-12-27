#!/bin/bash
# usage: build.sh VERSION [FILE]. Writes seed.mover2.plg, or FILE, which holds every file itself. It has had other names: Unraid goes by the file name,
# so installing it takes older entries away. The plugin's folders keep the name seed.mover, which Mover Tuning's settings point to
cd "$(dirname "$0")" || exit 1
V=${1:-$(date +%Y.%m.%d)}; OUT=${2:-seed.mover2.plg}; D=/usr/local/emhttp/plugins/seed.mover
{
cat <<X
<?xml version='1.0' standalone='yes'?>
<PLUGIN name="seed.mover" author="nathan1x" version="$V" launch="Settings/Scheduler" icon="leaf" pluginURL="https://raw.githubusercontent.com/nathan1x/seed-mover/main/seed.mover2.plg" min="6.12.0">
<CHANGES>
###$V
- Updates now come from GitHub.
- The plugin's file is now seed.mover2.plg. Installing it takes the place of older versions under any name, and Unraid can find updates by itself.
- Below Mover Tuning's moving threshold, torrents are no longer stopped for a run that moves nothing.
- New setting: a torrent stays stopped once all its files have moved, or starts again. Staying stopped is the default.
- Preview names every Seed Mover file Unraid has installed.
- Updates now replace the plugin's code: those before this one did not.
- Preview shows the version that runs, and your own ignore list.
</CHANGES>
X
# Unraid's installer never overwrites a file that exists, so an update has to take the old ones away first
cat <<X
<FILE Run="/bin/bash">
<INLINE><![CDATA[
rm -rf $D
]]></INLINE>
</FILE>
X
for f in default.cfg clients.php engine.php save.php preview.php SeedMover.page before.sh after.sh; do
    m=0644; [[ $f != *.sh && $f != engine.php ]] || m=0755
    grep -q ']]>' "src/$f" && { echo "$f holds ]]>" >&2; exit 1; }
    printf '<FILE Name="%s/%s" Mode="%s">\n<INLINE><![CDATA[' "$D" "$f" "$m"; sed "s/@VERSION@/$V/" "src/$f"; printf ']]></INLINE>\n</FILE>\n'
done
cat <<X
<FILE Run="/bin/bash">
<INLINE><![CDATA[
mkdir -p /boot/config/plugins/seed.mover
chmod 755 $D/before.sh $D/after.sh $D/engine.php
SM_QUIET=1 /usr/bin/php $D/engine.php idle
# An entry of an older version under any name would bring its code back at a reboot. Not with Unraid's own remove: that step
# would delete the code just installed. The file being installed has this version, so it is never taken for an older one.
for f in /boot/config/plugins/seed[.-]mover*.plg; do
    v=\$(sed -n 's/^<PLUGIN.* version="\([^"]*\)".*/\1/p' "\$f" 2>/dev/null)
    [[ -n \$v && \$v < "$V" ]] || continue
    mkdir -p /boot/config/plugins-removed
    mv -f "\$f" /boot/config/plugins-removed/ || continue
    # Unraid's installer takes this one's link away itself
    [ "\${f##*/}" = seed.mover2.plg ] || rm -f "/var/log/plugins/\${f##*/}"
    echo "Replaced \${f##*/} (\$v)."
done
echo "Seed Mover is installed. Set it up in Settings, Scheduler, Seed Mover."
]]></INLINE>
</FILE>
<FILE Run="/bin/bash" Method="remove">
<INLINE><![CDATA[
SM_QUIET=1 /usr/bin/php $D/engine.php after
rm -rf $D
echo "Seed Mover is removed. /boot/config/plugins/seed.mover/hold.txt stays and still holds the watched shares:"
echo "in Mover Tuning, take out the before and after scripts and the ignore list, and turn its age filter back on."
]]></INLINE>
</FILE>
</PLUGIN>
X
} > "$OUT"

#!/usr/bin/env bash
# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the shell SNAPSMACK EOF marker.
#
# Build one native Linux desktop app as a single AppImage file.
#   build-appimage.sh APP OUTPUT_DIR   (APP is a name from the table below)
# Needs: PYTHON (an interpreter holding that app's pinned requirements plus
# linux/requirements.txt), APPIMAGETOOL and APPIMAGE_RUNTIME.
# SYSTEM_LIBS (optional): folders holding an older system's X/GTK libraries, so a
# build on a new machine still runs on an old one. GLIBC_MAX is enforced below.
set -euo pipefail
slot=${1:?app}; out=$(realpath -m "${2:?output folder}")
here=$(cd "$(dirname "$0")" && pwd); tools=$(cd "$here/../.." && pwd)
: "${PYTHON:?}" "${APPIMAGETOOL:?}" "${APPIMAGE_RUNTIME:?}"
# slot        source folder          recipe                   file HQ launches        title                  icon
apps="
hub          |hub                   |hub.spec                 |SNAP HQ              |SNAP HQ               |snap-hq
snap_slapper |hub                   |snap_slapper.spec        |SNAP SLAPPER         |SNAP SLAPPER          |snap-slapper-simple
coldsnap     |coldsnap              |coldsnap-qt.spec         |coldsnap             |COLD SNAP             |coldsnap-simple
sybu         |sybu                  |sybu.spec                |sybu                 |SMACK YOUR BATCH UP   |sybu-simple
gyss         |gyss                  |gyss.spec                |GET YOUR SHIT SORTED |GET YOUR SHIT SORTED  |gyss-simple
shots-fired  |shots-fired           |shots-fired.spec         |shots-fired          |SHOTS FIRED           |shotsfired-simple
smack-your-mouth|smack-your-mouth   |smackmouth.spec          |smackmouth           |SMACK YOUR MOUTH      |smackmouth-simple
suyb         |smack-up-your-backup  |smackupyourbackup.spec   |suyb                 |SMACK UP YOUR BACKUP  |suyb-simple
cronometer   |cronometer            |cronometer.spec          |cronometer           |CRONOMETER            |cronometer-simple
instantreplay|instantreplay         |instantreplay-qt.spec    |instantreplay        |INSTANT REPLAY        |instantreplay-simple
keysplease   |keysplease            |keysplease-qt.spec       |keysplease           |KEYS PLEASE           |keysplease-simple
driveby      |driveby               |driveby-qt.spec          |driveby              |DRIVE BY              |driveby-simple
traffic-cop  |log-flogger           |traffic-cop.spec         |traffic-cop          |TRAFFIC COP           |traffic-cop-simple
smackpress   |smackpress            |SmackPress.spec          |SmackPress           |SMACKPRESS            |smackpress-simple
blogger-flogger|blogger-flogger     |blogger-flogger.spec     |blogger-flogger      |BLOGGER FLOGGER       |blogger-flogger-simple
ghosted      |ghosted               |ghosted.spec             |ghosted              |GHOSTED               |ghosted-simple
unzucker     |unzucker              |../_build/linux/unzucker.spec|unzucker         |UNZUCKER              |unzucker-simple
flkr-fckr    |flkr-fckr             |flkrfckr.spec            |flkr-fckr            |FLKR FCKR             |flkr-fckr-simple
fed-up       |fed-up                |fed-up.spec              |fed-up               |FED UP                |fed-up
"
row=$(echo "$apps" | sed 's/ *| */|/g; s/ *$//' | grep "^$slot|") || { echo "Unknown app: $slot" >&2; exit 2; }
IFS='|' read -r _ dir spec name title icon <<<"$row"
work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
# Tcl/Tk ships in the interpreter's own lib folder, which is not on the loader path.
export LD_LIBRARY_PATH="$("$PYTHON" -c "import sys; print(sys.base_prefix)")/lib${SYSTEM_LIBS:+:$SYSTEM_LIBS}"
cd "$tools/$dir"
"$PYTHON" "$here/run_spec.py" --distpath "$work/dist" --workpath "$work/build" "$spec"
app="$work/AppDir"; mkdir -p "$app/usr" "$out/$slot"
built=$(find "$work/dist" -mindepth 1 -maxdepth 1 -type d); [ "$(echo "$built" | wc -l)" = 1 ]
program=$(find "$built" -maxdepth 1 -type f -perm -u+x ! -name "*.so*" -printf "%f\n" | head -1)
mv "$built" "$app/usr/app"; [ "$program" = "$name" ] || mv "$app/usr/app/$program" "$app/usr/app/$name"
version=$(cat "$app/usr/app/version.txt")
unset LD_LIBRARY_PATH
# Qt will not open a window without this one, and many desktops do not have it.
[ -z "$(find "$app/usr/app" -name libqxcb.so)" ] || find "$app/usr/app" -name "libxcb-cursor.so.0" | grep -q . || { echo "libxcb-cursor.so.0 was not bundled (install libxcb-cursor0 on the build machine)" >&2; exit 1; }
# Always the machine's own copy, never ours (the AppImage project's exclude list).
# A bundled libstdc++ older than the one the graphics driver was built with stops
# the driver loading, and COLD SNAP then dies with "Could not initialize GLX".
for lib in libstdc++.so.6 libgcc_s.so.1 libgbm.so.1 libdrm.so.2 libGL.so.1 libEGL.so.1 \
  libGLX.so.0 libGLdispatch.so.0 libOpenGL.so.0 libX11.so.6 libX11-xcb.so.1 libxcb.so.1 \
  libxcb-dri2.so.0 libxcb-dri3.so.0 libasound.so.2 libfontconfig.so.1 libfreetype.so.6 \
  libharfbuzz.so.0 libfribidi.so.0 libexpat.so.1 libz.so.1 libcom_err.so.2 libICE.so.6 \
  libSM.so.6 libp11-kit.so.0 libgpg-error.so.0 libwayland-client.so.0; do
  find "$app/usr/app" -maxdepth 2 -name "$lib" -delete
done
newest=$(find "$app/usr/app" -type f \( -name "*.so*" -o -perm -u+x \) -exec objdump -T {} + 2>/dev/null | grep -oE "GLIBC_[0-9]+\.[0-9.]+" | sort -uV | tail -1 | cut -d_ -f2 || true)
max=${GLIBC_MAX:-2.35}
if [ "$(printf '%s\n%s\n' "$newest" "$max" | sort -V | tail -1)" != "$max" ]; then
  echo "Bundle needs glibc $newest; the limit is $max. Offenders:" >&2
  find "$app/usr/app" -type f -name "*.so*" | while read -r f; do objdump -T "$f" 2>/dev/null | grep -q "GLIBC_$newest" && echo "  ${f##*/}" >&2; done || true
  exit 1
fi
# SECAUDIT 057: SNAP SLAPPER ships without Qt's SVG parser. Its recipe removes the
# Windows file names; these are the Linux ones.
[ "$slot" != snap_slapper ] || find "$app/usr/app" \( -iname "libqt6svg*" -o -iname "libqsvg*" \) -delete
id=$(echo "$title" | tr 'A-Z ' 'a-z-')
cp "$tools/hub/icons/$icon.png" "$app/$id.png"
cat > "$app/$id.desktop" <<D
[Desktop Entry]
Type=Application
Name=$title
Exec=$id
Icon=$id
Categories=Graphics;
Terminal=false
D
cat > "$app/AppRun" <<R
#!/bin/sh
exec "\$APPDIR/usr/app/$name" "\$@"
R
chmod +x "$app/AppRun"
ARCH=x86_64 VERSION="$version" "$APPIMAGETOOL" --no-appstream --runtime-file "$APPIMAGE_RUNTIME" "$app" "$out/$slot/$name" >"$work/tool.log" 2>&1 || { cat "$work/tool.log"; exit 1; }
chmod +x "$out/$slot/$name"; cp "$app/usr/app/version.txt" "$out/$slot/version.txt"
(cd "$out/$slot" && sha256sum "$name" > SHA256SUM)
echo "$title $version: $(stat -c %s "$out/$slot/$name") bytes, needs glibc $newest or newer"
# ===== SNAPSMACK EOF =====

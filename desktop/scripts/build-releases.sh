#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
REL="$ROOT/release"
DIST="$ROOT/neutralino-src/dist/gis-torgi"
APP="$ROOT/app"

rm -rf "$REL"
mkdir -p "$REL"

stage_app() {
    local dest="$1"
    mkdir -p "$dest/storage/app/documents" \
        "$dest/storage/app/private" \
        "$dest/storage/app/public" \
        "$dest/storage/framework/cache/data" \
        "$dest/storage/framework/sessions" \
        "$dest/storage/framework/views" \
        "$dest/storage/framework/testing" \
        "$dest/storage/logs"
    rsync -a --exclude node_modules --exclude .git --exclude 'storage/app/documents/*' \
        --exclude 'storage/logs/*' --exclude 'storage/framework/views/*' \
        --exclude 'storage/framework/cache/*' --exclude 'storage/framework/sessions/*' \
        --exclude '.env.desktop-src' --exclude '.freebuff' --exclude '.agents' \
        "$APP/" "$dest/"
    rm -rf "$dest/desktop" "$dest/.env.desktop-src"
}

# --- Linux x64 ---
LIN="$REL/gis-torgi-linux-x64"
mkdir -p "$LIN/php"
cp "$DIST/gis-torgi-linux_x64" "$LIN/gis-torgi"
cp "$DIST/resources.neu" "$LIN/resources.neu"
cp "$ROOT/runtime/linux/php" "$LIN/php/php"
cp "$ROOT/runtime/linux-README.txt" "$LIN/php/README.txt" 2>/dev/null || true
stage_app "$LIN/app"
chmod +x "$LIN/gis-torgi" "$LIN/php/php"
cat > "$LIN/launch.sh" <<'EOF'
#!/usr/bin/env bash
cd "$(dirname "$(readlink -f "$0")")"
exec ./gis-torgi "$@"
EOF
chmod +x "$LIN/launch.sh"

# --- Windows x64 ---
WIN="$REL/gis-torgi-windows-x64"
mkdir -p "$WIN/php/ext"
cp "$DIST/gis-torgi-win_x64.exe" "$WIN/gis-torgi.exe"
cp "$DIST/resources.neu" "$WIN/resources.neu"
cp "$ROOT/runtime/windows/"*.dll "$WIN/php/"
cp "$ROOT/runtime/windows/php.exe" "$WIN/php/php.exe"
cp "$ROOT/runtime/windows/ext/"*.dll "$WIN/php/ext/"
stage_app "$WIN/app"

# --- Archives ---
cd "$REL"
tar -czf gis-torgi-linux-x64.tar.gz gis-torgi-linux-x64
zip -qr gis-torgi-windows-x64.zip gis-torgi-windows-x64


# --- Linux .deb ---
DEBROOT="$REL/_deb"
rm -rf "$DEBROOT"
mkdir -p "$DEBROOT/DEBIAN" "$DEBROOT/opt/gis-torgi" "$DEBROOT/usr/bin" \
    "$DEBROOT/usr/share/applications" "$DEBROOT/usr/share/icons/hicolor/256x256/apps"
cp -a "$LIN/." "$DEBROOT/opt/gis-torgi/"
rm -f "$DEBROOT/opt/gis-torgi/launch.sh"
cat > "$DEBROOT/usr/bin/gis-torgi" <<'EOF'
#!/bin/sh
cd /opt/gis-torgi || exit 1
exec ./gis-torgi "$@"
EOF
chmod +x "$DEBROOT/usr/bin/gis-torgi"
cp "$ROOT/neutralino-src/resources/icons/appIcon.png" "$DEBROOT/usr/share/icons/hicolor/256x256/apps/gis-torgi.png"
cat > "$DEBROOT/usr/share/applications/gis-torgi.desktop" <<'EOF'
[Desktop Entry]
Type=Application
Name=GIS Торги
Name[en]=GIS Torgi
Comment=Поиск земельных участков с torgi.gov.ru
Exec=/usr/bin/gis-torgi %U
Icon=gis-torgi
Terminal=false
Categories=Office;Utility;
StartupWMClass=gis-torgi
EOF
INSTALLED_SIZE=$(du -sk "$DEBROOT/opt/gis-torgi" | cut -f1)
cat > "$DEBROOT/DEBIAN/control" <<EOF
Package: gis-torgi
Version: 1.0.0
Section: utility
Priority: optional
Architecture: amd64
Installed-Size: $INSTALLED_SIZE
Depends: libgtk-3-0 | libgtk-3-0t64, libwebkit2gtk-4.1-0, libglib2.0-0 | libglib2.0-0t64
Maintainer: GIS Torgi <support@localhost>
Description: GIS Торги — поиск земельных участков с torgi.gov.ru
 Desktop-приложение (Laravel + PHP + Neutralinojs) для подбора и обработки
 земельных участков с портала torgi.gov.ru.
EOF
dpkg-deb --build --root-owner-group "$DEBROOT" "$REL/gis-torgi_1.0.0_amd64.deb" >/dev/null
rm -rf "$DEBROOT"

# --- Windows installer (NSIS) ---
if command -v makensis >/dev/null 2>&1; then
    makensis "$ROOT/scripts/installer.nsi" >/dev/null
fi

echo "Build complete: $REL"

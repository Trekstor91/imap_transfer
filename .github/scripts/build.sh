#!/usr/bin/env bash
# Baut das Auslieferungspaket: build/ (für FTP) und dist/mail-transfer-<version>.zip
set -euo pipefail
V="${1:-}"
rm -rf build dist
mkdir -p build dist
# Nur Anwendungsdateien übernehmen
tar --exclude='./.git' --exclude='./.github' --exclude='./docs' --exclude='./.release' \
    --exclude='./build' --exclude='./dist' --exclude='./config/config.php' \
    --exclude='./storage/cron.lock' --exclude='./.gitignore' -cf - . | tar -xf - -C build
if [ -n "$V" ]; then
  sed -i "s/define('APP_VERSION', '[^']*');/define('APP_VERSION', '$V');/" build/src/bootstrap.php
  grep -q "APP_VERSION', '$V'" build/src/bootstrap.php
fi
if [ -n "$V" ]; then
  (cd build && zip -qr "../dist/mail-transfer-$V.zip" . )
fi
echo "Paket gebaut (Version: ${V:-unverändert}):"
find build -type f | wc -l

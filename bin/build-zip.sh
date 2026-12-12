#!/usr/bin/env bash
# Build dist/ironeye-booking.zip (the installable plugin) from the repository.
set -euo pipefail
cd "$(dirname "$0")/.."
VERSION=$(sed -n 's/^ \* Version: *//p' ironeye-booking.php | tr -d '[:space:]')
rm -rf dist && mkdir -p dist/ironeye-booking
cp -R ironeye-booking.php uninstall.php readme.txt includes assets dist/ironeye-booking/
( cd dist && zip -qr ironeye-booking.zip ironeye-booking && rm -rf ironeye-booking )
echo "Built dist/ironeye-booking.zip (version $VERSION)"

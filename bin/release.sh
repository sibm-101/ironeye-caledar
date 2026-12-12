#!/usr/bin/env bash
# Release a new version:  bin/release.sh 1.0.1 "What changed"
# Bumps the version everywhere, commits, tags vX.Y.Z and pushes.
# The GitHub Action then builds the ZIP and publishes the release;
# WordPress sites see the update in Dashboard > Updates.
set -euo pipefail
cd "$(dirname "$0")/.."
NEW="${1:?Usage: bin/release.sh X.Y.Z \"notes\"}"
NOTES="${2:-Release $NEW}"
[[ "$NEW" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version must look like 1.2.3"; exit 1; }
git diff --quiet && git diff --cached --quiet || { echo "Commit or stash your changes first."; exit 1; }
sed -i.bak -E "s/^( \* Version: +).*/\1$NEW/" ironeye-booking.php
sed -i.bak -E "s/define\( 'IEB_VERSION', '[^']+' \)/define( 'IEB_VERSION', '$NEW' )/" ironeye-booking.php
sed -i.bak -E "s/^Stable tag: .*/Stable tag: $NEW/" readme.txt
sed -i.bak -E "s/^== Changelog ==$/== Changelog ==\n\n= $NEW =\n* ${NOTES//\//\\/}/" readme.txt
rm -f ironeye-booking.php.bak readme.txt.bak
git add ironeye-booking.php readme.txt
git commit -m "Release $NEW" -m "$NOTES"
git tag -a "v$NEW" -m "$NOTES"
git push origin HEAD "v$NEW"
echo "Pushed v$NEW - GitHub Actions will publish the release."

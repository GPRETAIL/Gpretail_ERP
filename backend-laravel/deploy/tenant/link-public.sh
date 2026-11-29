#!/usr/bin/env bash
# Links everything in the application's public/ folder into a company's web folder (its own index.php stays).
# Run for every company on each release, so a new file in public/ is served for them too.
#   bash link-public.sh <application folder> <the company's public_html folder>
set -euo pipefail
APP_DIR=${1:?application folder}
WEB_DIR=${2:?company web folder}
for f in "$APP_DIR"/public/* "$APP_DIR"/public/.htaccess; do
  name=$(basename "$f")
  case "$name" in index.php|migrate.php|unzip.php|cleanup_stray_app.php) continue ;; esac
  ln -sfn "$f" "$WEB_DIR/$name"
done

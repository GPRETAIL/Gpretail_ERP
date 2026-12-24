#!/usr/bin/env bash
# Replaces the app key of the main site (dev) while it stays open. See docs/deployment.md, "Replacing the app key".
#
#   bash deploy/replace-app-key.sh check     looks only, changes nothing
#   bash deploy/replace-app-key.sh replace   makes the change
#
# Run it on the server, from the application folder. No key or password is printed. If it stops halfway, run "replace"
# again: it carries on where it stopped, and until the last step the site reads values made with either key.
set -euo pipefail

cd "$(dirname "$0")/.."
PHP=${PHP:-/opt/alt/php84/usr/bin/php}
ARTISAN=${ARTISAN:-artisan}
WAIT=${WAIT:-70} # seconds until every web process has read the rebuilt settings
test -f "$ARTISAN" || { echo "Run this from the application folder"; exit 1; }
run() { "$PHP" "$ARTISAN" "$@"; }

case "${1:-}" in
  check) run security:replace-app-key check; exit ;;
  replace) ;;
  *) echo "Use: bash deploy/replace-app-key.sh check   or   replace"; exit 1 ;;
esac

run security:replace-app-key check
run security:replace-app-key start
run config:cache
run queue:restart
echo "Waiting $WAIT seconds until the whole site uses the new key."
sleep "$WAIT"
run security:replace-app-key convert
run security:replace-app-key finish
run config:cache
run queue:restart
run security:replace-app-key check
echo "Done."

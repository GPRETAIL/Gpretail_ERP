#!/usr/bin/env bash
# Sets up another company on this application's files. See docs/deployment.md, "Another company on the same files".
#
#   echo -n '<database password>' | bash deploy/tenant/new-tenant.sh <site> <database name> <database user>
#   e.g.  bash deploy/tenant/new-tenant.sh vbbs.gpsoftware.in u597975289_vbbs u597975289_vbbs
#
# Run it on the server, from the application folder. The site's folder must already exist (create the subdomain in
# hPanel first) and its database must be empty. The password is read from standard input so it never appears in a
# command line or the shell history. Nothing in the main application's folder, .env or database is changed.
set -euo pipefail

SITE=${1:?site, for example vbbs.gpsoftware.in}
DB_NAME=${2:?database name}
DB_USER=${3:?database user}
[[ "$SITE" =~ ^[a-z0-9][a-z0-9.-]*$ ]] || { echo "Invalid site name"; exit 1; }
[[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$DB_USER" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Invalid database name or user"; exit 1; }
IFS= read -r DB_PASSWORD
[ -n "$DB_PASSWORD" ] || { echo "The database password must be given on standard input"; exit 1; }
[[ "$DB_PASSWORD" != *'"'* && "$DB_PASSWORD" != *'\'* && "$DB_PASSWORD" != *'$'* && "$DB_PASSWORD" != *'`'* ]] || { echo 'The password may not contain " \ $ or a backtick (the .env file could not hold it safely)'; exit 1; }

APP_DIR=$(cd "$(dirname "$0")/../.." && pwd)
PHP=${PHP:-/opt/alt/php84/usr/bin/php}
SITE_DIR="$HOME/domains/$SITE"
TENANT_DIR="$SITE_DIR/tenant"
TEMPLATES="$APP_DIR/deploy/tenant"
test -f "$APP_DIR/artisan" && test -f "$APP_DIR/.env" && test -d "$SITE_DIR/public_html" || { echo "Run this from the application folder, and create the subdomain first"; exit 1; }
[ ! -e "$TENANT_DIR/.env" ] || { echo "$TENANT_DIR/.env already exists: this site is already set up"; exit 1; }
[ "$(readlink -f "$SITE_DIR")" != "$(readlink -f "$(dirname "$APP_DIR")")" ] || { echo "That is the main application's own site"; exit 1; }

umask 077
mkdir -p "$TENANT_DIR"/storage/app/private "$TENANT_DIR"/storage/app/public "$TENANT_DIR"/storage/framework/cache/data \
  "$TENANT_DIR"/storage/framework/sessions "$TENANT_DIR"/storage/framework/views "$TENANT_DIR"/storage/framework/testing "$TENANT_DIR"/storage/logs
chmod 700 "$TENANT_DIR"

get() { grep -E "^$1=" "$APP_DIR/.env" | head -1 | cut -d= -f2-; }
APP_KEY="base64:$("$PHP" -r 'echo base64_encode(random_bytes(32));')"
BACKUP_SECRET=$("$PHP" -r 'echo bin2hex(random_bytes(24));')
cat > "$TENANT_DIR/.env" <<ENV
APP_NAME=GPRETAIL
APP_ENV=production
APP_KEY=$APP_KEY
APP_DEBUG=false
APP_TIMEZONE=Asia/Kolkata
APP_URL=https://$SITE
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=$DB_NAME
DB_USERNAME=$DB_USER
DB_PASSWORD="$DB_PASSWORD"
DB_SOCKET=$(get DB_SOCKET)
SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
CACHE_STORE=file
QUEUE_CONNECTION=database
SANCTUM_STATEFUL_DOMAINS=$SITE
BACKUP_CRON_SECRET=$BACKUP_SECRET
SYNC_NODE_ROLE=cloud
PLATFORM_BASE_URL=$(get PLATFORM_BASE_URL)
PLATFORM_PORTAL_URL=$(get PLATFORM_PORTAL_URL)
PLATFORM_LICENCE_PUBLIC_KEY=$(get PLATFORM_LICENCE_PUBLIC_KEY)
APP_GOOGLE_CLIENT_ID=$(get APP_GOOGLE_CLIENT_ID)
BROADCAST_CONNECTION=log
ENV
chmod 600 "$TENANT_DIR/.env"

umask 022
cp "$TEMPLATES/bootstrap.php" "$TENANT_DIR/bootstrap.php"
cp "$TEMPLATES/artisan" "$TENANT_DIR/artisan"
chmod 755 "$TENANT_DIR/artisan"
cp "$TEMPLATES/index.php" "$SITE_DIR/public_html/index.php"
bash "$TEMPLATES/link-public.sh" "$APP_DIR" "$SITE_DIR/public_html"

# The login must work and the database must be empty before anything is created in it.
TABLES=$(DB_NAME="$DB_NAME" DB_USER="$DB_USER" DB_PASSWORD="$DB_PASSWORD" "$PHP" -r '
  $p = new PDO("mysql:host=127.0.0.1;port=3306;dbname=".getenv("DB_NAME"), getenv("DB_USER"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  echo (int) $p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();' 2>&1) || { echo "Database login failed: $TABLES"; exit 1; }
[ "$TABLES" = "0" ] || { echo "The database already has $TABLES tables. Not migrating."; exit 1; }

"$PHP" "$TENANT_DIR/artisan" migrate --force --no-interaction
"$PHP" "$TENANT_DIR/artisan" db:show | grep -E "Database|Tables"
echo "Done. Now: set this site's PHP version to 8.4 in hPanel, add the cron job, then activate the company."
echo "Cron command: $PHP $TENANT_DIR/artisan schedule:run"

#!/usr/bin/env bash
set -euo pipefail
: "${SSH_HOST:?SSH host is required}"
: "${SSH_USER:?SSH username is required}"
: "${SSH_PORT:?SSH port is required}"
: "${APP_DIR:?ERP application directory is required}"
: "${HOST_KEY_FINGERPRINT:?Verified host fingerprint is required}"
[[ "$SSH_HOST" =~ ^[a-zA-Z0-9.-]+$ ]] || { echo '::error::Invalid SSH host'; exit 1; }
[[ "$SSH_USER" =~ ^[a-zA-Z0-9_-]+$ ]] || { echo '::error::Invalid SSH username'; exit 1; }
[[ "$SSH_PORT" =~ ^[0-9]+$ ]] || { echo '::error::Invalid SSH port'; exit 1; }
umask 077
SSH_DIR=$(mktemp -d)
trap 'rm -f -- "$SSH_DIR/known_hosts" "$SSH_DIR/deploy_key"; rmdir -- "$SSH_DIR"' EXIT
# Only trust the ED25519 key whose fingerprint the operator configured.
# The host sometimes does not answer SSH for a while. Nothing on the server has been touched yet, so asking again is safe.
for attempt in 1 2 3 4 5; do
  ssh-keyscan -T 15 -p "$SSH_PORT" -t ed25519 "$SSH_HOST" > "$SSH_DIR/known_hosts" || true
  [[ -s "$SSH_DIR/known_hosts" ]] && break
  echo "The server did not answer on its SSH port (try $attempt of 5)"
  [[ "$attempt" = 5 ]] || sleep $((attempt * ${SSH_RETRY_SECONDS:-15}))
done
if [[ ! -s "$SSH_DIR/known_hosts" ]]; then
  echo '::error::The server did not answer on its SSH port after 5 tries. Nothing was changed on the server. Check SSH access in Hostinger, then re-run this job'
  exit 1
fi
ACTUAL_FINGERPRINT=$(ssh-keygen -lf "$SSH_DIR/known_hosts" -E sha256 | awk '{print $2}')
EXPECTED_FINGERPRINT=$(printf '%s' "$HOST_KEY_FINGERPRINT" | tr -d '\r\n')
if [[ "$ACTUAL_FINGERPRINT" != "$EXPECTED_FINGERPRINT" ]]; then
  echo '::error::SSH ED25519 host key does not match HOSTINGER_SSH_FINGERPRINT'
  exit 1
fi
SSH_OPTIONS=(-o "UserKnownHostsFile=$SSH_DIR/known_hosts" -o GlobalKnownHostsFile=/dev/null -o StrictHostKeyChecking=yes -o HostKeyAlgorithms=ssh-ed25519 -o ConnectTimeout=20 -o ServerAliveInterval=15 -o ServerAliveCountMax=4)
[[ "$APP_DIR" =~ ^/[a-zA-Z0-9/_.-]+$ ]] || { echo '::error::Invalid ERP application directory'; exit 1; }
: "${SSH_KEY:?ERP SSH private key is required}"
printf '%s\n' "$SSH_KEY" > "$SSH_DIR/deploy_key"
SSH_OPTIONS+=(-i "$SSH_DIR/deploy_key" -o IdentitiesOnly=yes -o BatchMode=yes)
ssh "${SSH_OPTIONS[@]}" -p "$SSH_PORT" "$SSH_USER@$SSH_HOST" 'umask 077; mkdir -p "$HOME/.gp-erp-recovery"; chmod 700 "$HOME/.gp-erp-recovery"'
scp -O "${SSH_OPTIONS[@]}" -P "$SSH_PORT" deploy.tar.gz .github/scripts/backup-erp.php "$SSH_USER@$SSH_HOST:.gp-erp-recovery/"
ssh "${SSH_OPTIONS[@]}" -p "$SSH_PORT" "$SSH_USER@$SSH_HOST" "bash -se -- '$APP_DIR'" <<'REMOTE_DEPLOY'
set -euo pipefail
APP_DIR=$(realpath "$1")
case "$APP_DIR" in
  "$HOME"/domains/*) ;;
  *) echo 'ERP directory must be inside this hosting account domains directory'; exit 1 ;;
esac
PHP=/opt/alt/php84/usr/bin/php
RECOVERY_DIR="$HOME/.gp-erp-recovery"
ARCHIVE="$RECOVERY_DIR/deploy.tar.gz"
test -x "$PHP" && test -s "$ARCHIVE"
cd "$APP_DIR"
test -f artisan && test -f .env && test -f composer.json
umask 077
export ERP_DEPLOY_APP_DIR="$APP_DIR"
# Backups run at the lowest CPU and disk priority, so the live site is not starved while they run on shared hosting.
LOWPRI=()
command -v nice >/dev/null 2>&1 && LOWPRI+=(nice -n 19)
command -v ionice >/dev/null 2>&1 && LOWPRI+=(ionice -c3)
${LOWPRI[@]+"${LOWPRI[@]}"} "$PHP" "$RECOVERY_DIR/backup-erp.php"
# The other companies on these files have their own databases, and each one is migrated further down. All are saved here,
# before anything is changed: when one cannot be saved the deploy stops now and every site keeps running as it was.
for TENANT_ARTISAN in "$HOME"/domains/*/tenant/artisan; do
  [ -f "$TENANT_ARTISAN" ] || continue
  TENANT_DIR=$(dirname "$TENANT_ARTISAN")
  if ! ERP_DEPLOY_TENANT_DIR="$TENANT_DIR" ${LOWPRI[@]+"${LOWPRI[@]}"} "$PHP" "$RECOVERY_DIR/backup-erp.php"; then
    echo "::error::The database of $(basename "$(dirname "$TENANT_DIR")") could not be saved, so nothing was deployed"
    exit 1
  fi
done
# Every database must answer before a site is closed. Asked again further down, right before each migration.
for SITE_ARTISAN in "$APP_DIR/artisan" "$HOME"/domains/*/tenant/artisan; do
  [ -f "$SITE_ARTISAN" ] || continue
  ANSWERED=0
  for attempt in 1 2 3 4; do
    if "$PHP" "$SITE_ARTISAN" migrate:status >/dev/null 2>&1; then ANSWERED=1; break; fi
    sleep $((attempt * 5))
  done
  [ "$ANSWERED" = "1" ] || { echo "::error::A database did not answer ($SITE_ARTISAN), so nothing was deployed"; exit 1; }
done
CODE_BACKUP="$RECOVERY_DIR/code-$(date -u +%Y%m%dT%H%M%SZ)-$$.tar.gz"
${LOWPRI[@]+"${LOWPRI[@]}"} tar -czf "$CODE_BACKUP" --exclude='./.env' --exclude='./.env.*' --exclude='./storage' --exclude='./bootstrap/cache/*.php' --exclude='./vendor' --exclude='./.git' --exclude='./node_modules' --exclude='./deploy.zip' --exclude='./deploy.tar.gz' -C "$APP_DIR" .
test -s "$CODE_BACKUP"
"$PHP" artisan down --retry=60
# The new code is already unpacked after this. Until the trust check has passed and EVERY database (this one and each
# company's) is up to date with that code, a failure keeps the sites closed: new code on an old database fails on real
# bills. After that a failed step (a cache) reopens them and still fails the job, so the failure is seen.
KEEP_DOWN=1
on_fail() {
  status=$?
  trap - ERR
  if [ "$KEEP_DOWN" = "1" ]; then
    echo '::error::The site stays in maintenance mode until the failed step (trust check or migration) is checked'
  else
    "$PHP" artisan up || true
    echo '::error::Deploy step failed; the site was brought back up on the new code'
  fi
  exit "$status"
}
trap on_fail ERR
(umask 022; tar -xzf "$ARCHIVE")
"$PHP" artisan config:clear
"$PHP" artisan platform:verify-trust
# The database is sometimes unreachable for a moment on shared hosting ([2002]). Retry the connection, never a migration
# that has started: only a run that could not connect at all is repeated.
REACHED=0
for attempt in 1 2 3 4; do
  if "$PHP" artisan migrate:status >/dev/null 2>&1; then
    REACHED=1
    break
  fi
  sleep $((attempt * 5))
done
if [ "$REACHED" != "1" ]; then
  echo '::error::The database could not be reached after 4 tries (nothing was migrated)'
  false
fi
"$PHP" artisan migrate --force --no-interaction
# Other companies run on these same files, each with its own database (docs/deployment.md, "Another company on the
# same files"). They are in maintenance mode too while this runs (their index.php follows this site's maintenance
# file), so each one is brought up to date here, before the site is opened. A failure keeps everything in maintenance
# mode, like a failed migration above, because a database that is half migrated needs a person to look at it.
for TENANT_ARTISAN in "$HOME"/domains/*/tenant/artisan; do
  [ -f "$TENANT_ARTISAN" ] || continue
  TENANT_DIR=$(dirname "$TENANT_ARTISAN")
  TENANT_SITE=$(basename "$(dirname "$TENANT_DIR")")
  echo "Company site $TENANT_SITE: updating"
  cp "$APP_DIR/deploy/tenant/bootstrap.php" "$TENANT_DIR/bootstrap.php"
  cp "$APP_DIR/deploy/tenant/artisan" "$TENANT_ARTISAN"
  chmod 755 "$TENANT_ARTISAN"
  cp "$APP_DIR/deploy/tenant/index.php" "$TENANT_DIR/../public_html/index.php"
  bash "$APP_DIR/deploy/tenant/link-public.sh" "$APP_DIR" "$TENANT_DIR/../public_html"
  TENANT_REACHED=0
  for attempt in 1 2 3 4; do
    if "$PHP" "$TENANT_ARTISAN" migrate:status >/dev/null 2>&1; then
      TENANT_REACHED=1
      break
    fi
    sleep $((attempt * 5))
  done
  [ "$TENANT_REACHED" = "1" ] || { echo "::error::The database of $TENANT_SITE could not be reached after 4 tries (nothing was migrated)"; false; }
  "$PHP" "$TENANT_ARTISAN" migrate --force --no-interaction
  # A company that has made its own config cache keeps it current. One that has not reads its .env on each request.
  if [ -f "$TENANT_DIR/storage/config-cache.php" ]; then "$PHP" "$TENANT_ARTISAN" config:cache; fi
done
KEEP_DOWN=0
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan view:cache
"$PHP" artisan queue:restart
"$PHP" artisan up
# /api/health answers 200 when the app and its database are live, and 503 in maintenance mode or when the database is
# away (/up serves the web page either way). One slow answer must not take a healthy site down again (run #459: the host
# stalled for a few minutes right after the deploy), so it is asked up to 4 times.
site_is_live() { # $1 = site; leaves its last answer in ANSWER
  for attempt in 1 2 3 4; do
    ANSWER=$(curl --silent --show-error --max-time 20 "https://$1/api/health" || true)
    case "$ANSWER" in *'"status":"UP"'*) return 0 ;; esac
    sleep 15
  done
  return 1
}
trap - ERR
if ! site_is_live dev.gpsoftware.in; then
  case "$ANSWER" in
    # Closing the site does not bring a database back, and it would then stay closed after the host has recovered.
    *'"database":"DOWN"'*) echo '::error::The new version is live, but its database does not answer. The site was left open' ;;
    *) "$PHP" artisan down --retry=60
       echo '::error::The site did not answer /api/health after 4 tries; it was put back into maintenance mode' ;;
  esac
  exit 1
fi
# The company sites run on the same code, so a fault in one is its own (settings, database): the others stay open.
FAILED_SITES=''
for TENANT_ARTISAN in "$HOME"/domains/*/tenant/artisan; do
  [ -f "$TENANT_ARTISAN" ] || continue
  TENANT_SITE=$(basename "$(dirname "$(dirname "$TENANT_ARTISAN")")")
  if site_is_live "$TENANT_SITE"; then echo "Company site $TENANT_SITE: live"; else FAILED_SITES="$FAILED_SITES $TENANT_SITE"; fi
done
if [ -n "$FAILED_SITES" ]; then
  echo "::error::The new version is live, but these company sites do not answer /api/health:$FAILED_SITES"
  exit 1
fi
rm -- "$ARCHIVE" "$RECOVERY_DIR/backup-erp.php"
REMOTE_DEPLOY

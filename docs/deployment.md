# Deployment

Production runs on Hostinger shared hosting (LiteSpeed, PHP 8.4, MySQL), deployed by GitHub Actions.

## Pipeline (`.github/workflows/deploy.yml`)

Runs on every push and pull request to `main`. Only a push to `main` deploys.

1. **Frontend:** `npm ci`, dependency audit (fails on high severity), lint, tests, `npm run build`.
2. **Backend:** `composer validate --strict`, install, `composer audit`, `php artisan test`, route-list check.
3. **Deploy** (push to `main` only):
   - `composer install --no-dev --optimize-autoloader`.
   - The frontend build is copied into `backend/public/` and everything is packed into
     `deploy.tar.gz`. `.env`, `storage/` and `tests/` are left out.
   - `.github/scripts/deploy-hostinger.sh` connects over SSH. The host key is pinned by its ED25519
     fingerprint.

## What the deploy script does on the server

1. Backs up the database (`backup-erp.php`), the database of every other company on the same files, and the current
   code. Before anything is closed it also asks every database for its migration status, up to 4 times. If one cannot be
   saved or does not answer, the deploy stops here: nothing was changed and every site keeps running.
2. Puts the site in maintenance mode, then unpacks the release over the app folder.
3. Runs `platform:verify-trust`. If it fails, the site stays in maintenance mode on purpose.
4. Asks the database for its migration status again, up to 4 times (5, 10, 15 and 20 seconds apart), then runs
   `migrate --force`.
5. Does the same for every other company on the same files. If a database does not answer or a migration fails in step 4
   or 5, all sites stay in maintenance mode: the new code is already in place, and it must not run on an old database.
6. Rebuilds the config, route and view caches and restarts the queue. A failure here brings the sites back up, because
   every database matches the code by then.
7. Brings the sites up, then asks `/api/health` of the main site and of each company site up to 4 times, 15 seconds apart.
   It answers 200 when the app and its database are live, and 503 in maintenance mode or when the database is away (`/up`
   serves the web page either way). If the main site does not answer, it goes back into maintenance mode, unless the answer
   says that only the database is away. A company site that does not answer fails the job, and the others stay open.

Any failure after step 2 fails the job, so a red run means the release needs a look even when the site came
back up. See "Rollback" below.

The release is unpacked over the existing folder, so files that a release moved or deleted stay on the
server as harmless leftovers. The optimised autoloader only points at the new locations.

## Required GitHub secrets

`HOSTINGER_SSH_HOST`, `HOSTINGER_SSH_USER`, `HOSTINGER_SSH_PORT`, `HOSTINGER_SSH_KEY`,
`HOSTINGER_SSH_FINGERPRINT` (SHA256:...), `HOSTINGER_APP_DIR` (absolute path containing `artisan`).

## Server setup

- **`.env`.** Lives only on the server; it is never committed or deployed. Production uses
  `APP_ENV=production` and `APP_DEBUG=false`, plus the MySQL credentials, Pusher keys, platform URL
  and keys, and `BUSINESS_TIMEZONE` if not Asia/Kolkata.
- **Cron.** One hPanel cron job (Advanced > Cron Jobs > Custom, every field "Every ... (*)"), added
  2026-11-01. The app lives in `~/domains/dev.gpsoftware.in/public_html`:

  ```
  /opt/alt/php84/usr/bin/php /home/<account>/domains/dev.gpsoftware.in/public_html/artisan schedule:run
  ```

  hPanel silently refuses commands containing `&&`, `;`, quotes or `>`. Keep it to a single command, or point
  it at a script, as the admin does. It runs every scheduled command listed in `docs/architecture.md`:
  platform sync, notification sync, nightly purchase-order drafts, accounting posting, HRMS day closing and
  the Backup Center's scheduled backups (`backups:run-scheduled`, checked every 15 minutes) and the nightly copy
  of the whole database (`backups:nightly-copy`). Laravel's
  `withoutOverlapping` on each task stops runs piling up. The ERP queues nothing (realtime events are sent at
  the end of each request), so no queue worker is needed. The admin has its own cron
  (`Gpretail_Admin/deploy/hostinger/run.sh`).
- **On-premises (Windows) server.** The same scheduler has to run there: one Task Scheduler task, every
  minute, "Run whether user is logged on or not", running
  `D:\xampp\php\php.exe D:\xampp\htdocs\Next\backend\artisan schedule:run`. Nothing else is needed for
  backups. The old `POST /api/backups/scheduled-run` URL (header `X-Backup-Cron-Token: <BACKUP_CRON_SECRET>`)
  still works for installs that trigger backups from an outside timer.
- **On-prem server with cloud failover.** On the store PC:
  1. Backend `.env`: `SYNC_NODE_ROLE=local` and `SYNC_CLOUD_API_BASE_URL=https://<the company's cloud>/api`
     (default dev.gpsoftware.in). The counters reach it through the Vite server on the same PC.
  2. Frontend `.env` (or the environment of the Vite process): `VITE_API_PROXY_TARGET` (the backend, e.g.
     `http://127.0.0.1:8000`), `VITE_FAILOVER_CLOUD_API_URL=https://dev.gpsoftware.in/api` and
     `VITE_ALLOWED_HOSTS=mainserver` (the name the billing PCs use). Serve the production build, not the dev
     server: `npm run build`, then `npm run preview -- --host --port 5173` (same proxy and hosts as `vite`;
     run it from Task Scheduler at start-up). Rebuild after each update; counters pick up the new build.
  3. The Task Scheduler entry above (`schedule:run` every minute) runs the 15-second `sync:cycle`.
  4. Open the counter address. A fresh server shows **Connect to cloud**: sign in with an administrator of the
     cloud ERP (choose the store if they have several). The cloud hands over the company activation and the
     store's licence, then the staff accounts and data; staff sign in with their cloud accounts. Do not activate
     an on-prem server through Vynerix admin: it allows one installation per company, which is the cloud.
     Later, admins use Configure Local Server for Sync now, Re-copy from cloud, Pause sync and Reconnect.
  5. **Each counter** (so billing opens even when the main server PC is off): Configure Local Server >
     **Download counter installer** on the main server, copy the zip to the counter, unzip it to a permanent
     folder (e.g. `C:\Vynerix`) and run `install_autostart.bat` (needs Node.js, like the print connector). It
     starts with Windows, adds the desktop shortcut **Vynerix Billing** (`http://localhost:5050`) and keeps its
     copy of the app current from the main server. Staff sign in once on that shortcut.

  The cloud address must be public (https://dev.gpsoftware.in): Chrome refuses calls from a page it considers
  public to a private LAN address, and a PC name can resolve to a public IPv6 address.

  The cloud allows the counters' address by itself when it is a machine name without dots (`http://mainserver:5173`);
  add a dotted intranet address to `CORS_EXTRA_ORIGINS` in the cloud's `.env`.
- **Health check.** `GET /up`. `GET /api/health` also reports `background.scheduler` as `running`, `stale`
  or `never`; `never` or `stale` means the cron above is missing or failing.

## Another company on the same files

A company can have its own site and its own database on this same code, with no second copy of the application. The
first one is `vbbs.gpsoftware.in` (Venkateshwara Big Bazar, Sirsi). The older POS sites (`mjtex`, `smsh`) work the
same way.

What is shared: the code in `~/domains/dev.gpsoftware.in/public_html` (the main application folder, called "dev" here),
including `vendor/` and the built web app. What belongs to the company, in `~/domains/<site>/`:

| Path | What it is |
|---|---|
| `tenant/.env` | The company's own settings: database login, app key, `APP_URL`. Mode 600. The main folder's `.env` is never read. |
| `tenant/storage/` | Its own logs, sessions, cache and uploads. |
| `tenant/bootstrap.php` | Points Laravel at the company's `.env` and storage, and gives it its own config cache path. Stops with a plain 503 if `tenant/.env` is missing, so the site can never fall back to another company's database. |
| `tenant/artisan` | Use this instead of the main `artisan` for anything run for the company. Jobs that `schedule:run` starts come back through this file, so they stay on the company's database. |
| `public_html/index.php` | The company's entry point. It also waits when a release puts the main application into maintenance mode. |
| `public_html/*` (links) | Links to everything in the main `public/` folder, so the built web app is shared. |

The templates are in `backend/deploy/tenant/`. Why not just point a second domain at the main folder: the
deploy builds `bootstrap/cache/config.php` from the main `.env`, and a cached config means `.env` is not read at all.
A second domain would silently use the first company's database.

**Add a company.** Create the subdomain in hPanel and an empty MySQL database and user. Then, over SSH from `~/domains/dev.gpsoftware.in/public_html`:

```
echo -n '<database password>' | bash deploy/tenant/new-tenant.sh <site> <database name> <database user>
```

It writes the company's files, checks the database login and that the database is empty, and runs the migrations. Then:

1. In hPanel, open the site's PHP Configuration and set the PHP version to **8.4** (a new subdomain starts on an older one and
   shows a "requires PHP >= 8.4.1" error).
2. hPanel > Advanced > Cron Jobs: add one job, every minute, with the command the script prints:
   `/opt/alt/php84/usr/bin/php /home/<account>/domains/<site>/tenant/artisan schedule:run`
3. Create the company and its store in Vynerix Admin, then activate it on the new site with the setup licence key.
4. Realtime (Pusher) is off for a new company (`BROADCAST_CONNECTION=log`). Create a Pusher app for it and put its keys in
   `tenant/.env` to turn realtime on.
5. Google sign-in: in Google Cloud Console > APIs & Services > Credentials, open the shared OAuth client
   (`738273407491-…`) and add `https://<site>` to **Authorized JavaScript origins**. Nothing goes in `tenant/.env`.
   See [Google sign-in](#google-sign-in).

**Each release** (see `deploy-hostinger.sh`): after the main database is migrated and before the site is opened, every
`~/domains/*/tenant/artisan` is found, its bootstrap, entry point and links are refreshed from the release, its database
is migrated, and its config cache is rebuilt if it has one. If a company's database cannot be reached or a migration
fails, every site stays in maintenance mode until a person has checked it, as for the main database.

**Check a company.** `php tenant/artisan db:show` must name the company's own database. `curl
https://<site>/api/health` answers 200 once PHP 8.4 is set and the cron has run.

**The company's own config cache.** Off by default (the `.env` is read on each request). To turn it on, run
`php tenant/artisan config:cache`; each release then rebuilds it. Never run the main `artisan config:cache` for a company.

**Backups and restore.** Each deploy saves the company's database before anything is changed, to
`~/.gp-erp-recovery/database-<site>-<timestamp>-<id>.sql.gz` (the last 10 are kept). The company also has its own nightly
copy in `tenant/storage/app/private/nightly/` ([The nightly copy](#the-nightly-copy)) and the Backup Center on its own
site. Keep a copy of `tenant/.env` somewhere safe: it holds the app key that decrypts the company's stored secrets.

## The nightly copy

Every night at 1:10 am (business time) each production site copies its whole database, every store and every table, to
`storage/app/private/nightly/vynerix-<site>-<date>.zip` with `database.sql` in it. The last 7 are kept. A failed copy goes
to the server log, so the admins get the error alert, and the Backup Center page says it.

By itself this copy is on the same server as the database. To have it outside too, set these in the site's `.env` (a
company: `tenant/.env`). On the main site, run `php artisan config:cache` afterwards. A company needs no command, unless
`tenant/storage/config-cache.php` exists: then run `php tenant/artisan config:cache`.

| Setting | What it is |
|---|---|
| `BACKUP_NIGHTLY_PASSWORD` | Protects the zip (AES-256). Needed before anything is sent outside. **Write it down somewhere else too**: without it the copy cannot be opened, and if the server is lost, its `.env` is lost with it. |
| `BACKUP_OFFSITE_ENDPOINT` | The `https://` S3 address of the storage. Oracle Cloud: `https://<namespace>.compat.objectstorage.<region>.oraclecloud.com` |
| `BACKUP_OFFSITE_REGION`, `BACKUP_OFFSITE_BUCKET` | Its region, and a private bucket made for this. |
| `BACKUP_OFFSITE_KEY`, `BACKUP_OFFSITE_SECRET` | An access key that can use only that bucket. |
| `BACKUP_NIGHTLY_KEEP`, `BACKUP_OFFSITE_KEEP` | How many copies stay here (7) and outside (30). |
| `BACKUP_NIGHTLY` | `false` switches the copy off. Without it, it runs where `APP_ENV=production`. |
| `BACKUP_DUMP_PROGRAM` | The full path of `mariadb-dump` when it is not in the usual place. |

Try it with `php artisan backups:nightly-copy` (a company: `php tenant/artisan backups:nightly-copy`).

**Bring a database back from it.** This replaces everything in the database, for every store. Use an empty database first
when you can, and compare. On a PC, 7-Zip opens the zip with the password. On the server:

```
php -r '$z=new ZipArchive; $z->open($argv[1]); $z->setPassword(rtrim(fgets(STDIN))); var_dump($z->extractTo($argv[2],"database.sql"));' <copy.zip> <private folder>
mariadb -u <user> -p <database> < <private folder>/database.sql
```

The first command waits for the password to be typed. Delete `database.sql` afterwards.

## Google sign-in

Every company uses one shared Google OAuth client, so the Google screen says Vynerix and no company needs its own
Google Cloud setup. The shared client ID is built into `config/services.php`, so `APP_GOOGLE_CLIENT_ID` can stay empty.

| `APP_GOOGLE_CLIENT_ID` | Result |
|---|---|
| empty or not set | The shared Vynerix client ID. This is the normal setting. |
| a client ID | That client ID, for a company that wants its own Google client (its name on the Google screen, or sign-in limited to its Google Workspace). |
| `off` | No Google button. |

Only the client ID is used: Google signs a token in the browser and the server checks it was issued for this ID. Never
put a client secret in `.env`.

For each new site, add its `https://` address (no path) to the client's Authorized JavaScript origins, or the button
fails with an origin error. The OAuth consent screen must stay **In production**: in Testing mode only listed test
users can sign in.

Google sign-in only signs in a user whose email already exists on that site. It does not create accounts.

## Alerts

- **Error alerts:** errors reach admins' notification bell by themselves (`ops:error-alerts` runs from
  the cron). To get them by email too, set `OPS_ALERT_EMAIL` and the `MAIL_*` settings in the server's `.env`.
- **Downtime:** set up an external uptime monitor (any free one that checks every 5 minutes or faster), because a
  site that is down can't send its own alert. Watch these addresses, and alert when a check fails twice in
  a row (one slow answer is common on shared hosting):

  | Address | Healthy answer | A failure means |
  |---|---|---|
  | `https://dev.gpsoftware.in/api/health` | 200 and the text `"scheduler":"running"` | Down, in maintenance mode (503), its database does not answer (503 and `"database":"DOWN"`), or the cron stopped |
  | `https://vbbs.gpsoftware.in/api/health`, and the same for each company site | 200 and the text `"scheduler":"running"` | The same, for that company only |
  | `https://admin.gpsoftware.in/api/health` | 200 and the texts `"scheduler":"running"` and `"queue":"running"` | Vynerix Admin is down or its cron or queue stopped |
  | `https://remote.gpsoftware.in/` | 200 and the text `Vynerix Remote Tool` | The remote support tool is down, or its DNS points somewhere else |

  Send the alert to an email address that is not on the same Hostinger account.

## Replacing the app key

The app key (`APP_KEY` in `.env`) locks the passwords that Vynerix saves: e-invoice password, GST access key, SMS, WhatsApp
and email keys, the AI key and the password for scheduled backups. If the key was seen by someone else, replace it with this
script. **Never use `php artisan key:generate` on a site with data:** it changes the key without saving those passwords again.

For the main site, over SSH, in `~/domains/dev.gpsoftware.in/public_html`:

```
bash deploy/replace-app-key.sh check      # looks only: how many saved values there are, and any it cannot read
bash deploy/replace-app-key.sh replace    # makes the change, about 2 minutes
```

- **Run it soon after a deploy**, and not while one is running. Each deploy saves the database to `~/.gp-erp-recovery` first.
- **The site stays open** and nobody is signed out. Links to private files (10 minutes) and loyalty codes (5 minutes) that are
  open at the end stop working: open the file again or send a new code. Devices keep getting notifications.
- **If it stops halfway**, run `replace` again. Until its last step the site reads values made with either key.
- **"A scheduled backup is running":** wait until it ends, then run `replace` again.
- **Other companies are not touched.** Each has its own `.env` and key. A site under "Another company on the same files" runs
  the same steps through `tenant/artisan`: `security:replace-app-key start`, `config:cache`, wait a minute,
  `security:replace-app-key convert`, `security:replace-app-key finish`, `config:cache`. Leave out both `config:cache` steps if
  `tenant/storage/config-cache.php` does not exist: once it does, an edit of `tenant/.env` counts only after `config:cache`.
- **A new key does not protect a password that was already copied.** If a database copy or a backup file left the server while the
  key was known, also change the GST, SMS, WhatsApp, email and AI passwords with their providers.
- **After restoring an older database copy** the saved passwords in it need the old key. Enter them again on their settings pages.

## Rollback

Work from the least to the most drastic step, and stop as soon as the site is healthy. The app folder is
`~/domains/dev.gpsoftware.in/public_html`; run the commands over SSH (hPanel > Advanced > SSH Access) with
`PHP=/opt/alt/php84/usr/bin/php`.

**1. The site shows the maintenance page after a failed deploy.** Read the red step in the GitHub Actions run.
- "nothing was deployed" in the message: the sites are open on the old version. Re-run the failed jobs once the database
  answers.
- A cache step failed: the script has already brought the sites back up. Re-run the failed jobs.
- A database stopped answering after the sites were closed: they are held in maintenance. Re-run the failed jobs.
- `platform:verify-trust` or `migrate` failed: the site is held in maintenance on purpose. Fix the cause, then
  re-run the jobs, or bring the site up by hand with `$PHP artisan up` only when you are sure the database
  matches the code that is on the server.

**2. A release is live but wrong.** Redeploy the last good commit. This is the safest way, because it rebuilds
the full package (code, `vendor/` and the frontend) in one go:
- GitHub > Actions > the last green run > **Re-run all jobs** (its check for known weak packages can stop an old release:
  then use step 3), or
- `git revert <bad commit>` and push.

**3. GitHub is not available, or a deploy is needed in minutes.** Roll the code back from the archive the last
deploy kept in `~/.gp-erp-recovery/`:

```
cd ~/domains/dev.gpsoftware.in/public_html
ls -lt ~/.gp-erp-recovery/code-*.tar.gz | head -3        # newest first; pick the one from before the bad release
$PHP artisan down --retry=60
tar -xzf ~/.gp-erp-recovery/code-<timestamp>-<id>.tar.gz -C .
$PHP artisan config:clear
$PHP artisan config:cache && $PHP artisan route:cache && $PHP artisan view:cache
$PHP artisan queue:restart
$PHP artisan up
curl -s https://dev.gpsoftware.in/api/health               # expect "status":"UP" and "scheduler":"running"
```

What the code archive holds: the app folder without `.env`, `storage/`, `vendor/` and the compiled caches.
So it brings back the code and the built frontend (`public/`), not the Composer packages. If the bad release
changed `composer.lock`, use step 2 instead. Files that the bad release added stay on the server as harmless
leftovers.

**4. A migration damaged data.** Restoring a database backup undoes everything saved after it was taken,
including bills made since the deploy, so prefer a corrective migration. If a restore is the only way:
- Backups are `~/.gp-erp-recovery/database-<timestamp>-<id>.sql.gz` (main site) and
  `database-<site>-<timestamp>-<id>.sql.gz` (another company), taken just before each deploy.
- Put the site in maintenance mode first (`$PHP artisan down --retry=60`), then restore into the database named
  in the server's `.env`: `gunzip -c <backup file> | mysql -u <DB_USERNAME> -p <DB_DATABASE>`.
- Roll the code back to the same point (step 2 or 3) before bringing the site up, so the code and the schema
  match.

The deploy keeps the last 10 database copies of each other company. It never deletes the main site's copies or the code
archives, so remove old ones now and then (Hostinger's disk is limited). After any
rollback, check `/api/health` and sign in once.

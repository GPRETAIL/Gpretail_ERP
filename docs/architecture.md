# Architecture

GPRETAIL is a multi-store retail ERP: one Laravel API serves the desktop ERP screens, the POS tills
and the `/app` mobile workspace. Each store's data is kept apart from every other store's.

```
React SPA (frontend/)  ──HTTPS──▶  Laravel API (backend/)  ──▶  MariaDB / MySQL
   │  desktop ERP, POS, /app mobile         │
   │                                        ├─▶ Pusher (realtime dashboards and notifications)
   └─ local print connector (ws://:5001)    └─▶ platform server (activation, licences, sync, push)
```

## A request, end to end

1. **Sign-in.** `AuthController@login` issues a Sanctum token. Failed attempts are counted per account
   and IP (`Services/Security/FailedAttempts`). Signed-in routes sit behind `auth:sanctum`. An unknown
   username still costs one password-hash check, so response time doesn't reveal which accounts exist.
   The app pages carry `SecurityHeaders::APP_POLICY` (CSP: scripts only from the app and Google sign-in), served
   by `WebAppController`; `public/.htaccess` sends `/`, `index.html` and `robots.txt` there. An address whose first part
   is not in its `PAGES` list answers 404 and still shows the app, so add new top-level routes to that list. Print popups are printed by the
   opener, because the popup inherits the policy and inline scripts are blocked. The backup and sync cron
   endpoints take their token only from a header (`X-Backup-Cron-Token`, `X-Sync-Cron-Token`) or a POST body.
   Installing the app: a computer gets the website (`manifest-desktop.webmanifest`, opens `/`), a phone or tablet the
   mobile app (`manifest.webmanifest`, opens `/app/`), and `/hr` its own (`manifest-staff.webmanifest`). `index.html`
   names the phone's file and `shared/utils/installTarget.js` switches it on a computer. Keep the first two files'
   `id` the same, or an app installed earlier is added a second time instead of updated.
2. **Store context.** Every request names the selected store (`X-Store-Id`, or `store_id` in the body).
   `ResolveStoreContext` checks it against the user's stores and records it on the request.
3. **Permission.** `AuthorizeBusinessAction` maps the controller class and action to an ability
   (`Services/Tenancy/BusinessPermissions`) and checks it against the user's role and page grants.
4. **Data isolation.** Store-owned models use `StoreModelScope`: reads only see the selected store's rows,
   and writes are stamped with the selected store. Raw queries go through `StoreQuery`. A tenant admin
   can see every store; everyone else sees only their own.
5. **Validation.** Form Requests in `app/Http/Requests`, or inline in older actions (see
   `docs/folder-structure.md`).
6. **Sync capture.** `CaptureSyncOutbox` records changes for the platform; `AuthenticateSyncReplay` lets
   the platform replay them.

## Main flows

| Flow | Where | Notes |
|---|---|---|
| POS billing | `Sales/PosSaleController`, `Services/Pos` | Checkout is idempotent (`checkoutKey`); stock is taken FIFO from batches (`Services/Inventory/StockService`) |
| Offline billing | `Sales/PosOfflineController`, `frontend/src/features/sales/pos/offline` | Tills bill under an offline series `F{counter}`; bills sync later and conflicts are flagged for manager review |
| On-prem failover | `Services/Platform/LocalNodeRegistration`, `FailoverIdentity`, `SyncCycleService`, `frontend/src/shared/api/runtimeRouting.js` | See "On-prem server and cloud failover" below |
| Discount and refund approvals | `Services/Approvals/ApprovalService` | Per-role limits; supervisor PIN with lockout |
| Returns | `Sales/PosReturnController` | Refund is prorated from the bill line (discount and tax included) |
| Gift vouchers, credit notes, coupons | `Services/Sales/GiftCreditService`, `Models/GiftCredit`, `Sales/GiftCreditController`, `frontend/src/features/sales/pos/components/GiftCreditPanel.jsx` | One engine (`gift_credits`, `gift_credit_redemptions`): a numbered amount with a balance and an expiry that a bill pays with (`vouchers[]` on checkout, in parts; a coupon is used whole). A return refunded as `CREDIT_NOTE` issues a note. Expiry is read from `expires_on`, not stored. Cancelling a bill gives the amount back. Tenders post to `return_credit`, `gift_voucher` and `coupon_discount`. A gift voucher is sold from CRM > Gift Voucher (`Sales/GiftVoucherController`, `frontend/src/features/crm/GiftVoucher.jsx`): the sale posts as a `gift_voucher_sale` voucher (till or clearing debit, Gift Vouchers Outstanding credit), cash counts in that counter's drawer, and a supervisor can cancel one nobody has used. Coupons: the store's `couponRule` (Sales Customisation) earns one when a bill is paid in full (`GiftCreditService::issueForSale`, inside the bill's transaction, not for credit or offline bills); it is on the receipt (`coupons_issued`), used whole on a later bill, cancelled with its bill if unused, and a supervisor can give one by hand from CRM > Gift Coupon (`Sales/GiftCouponController`). Gift items: a POS line marked Gift (`pos_sale_items.is_gift`, price 0, normal price kept as MRP) takes stock but adds nothing to the bill; a gift needs the same approval as a 100% discount, and the Gift Issue report reads those lines |
| Cash register | `Sales/CashRegisterController`, `Services/Sales/CashRegisterService` | One drawer per counter: Cash Opening counts the float, Cash Closing (also POS Old's Close) counts the drawer against opening + cash taken (less change, split bills included) − cash refunds − counter expenses |
| Purchasing | `Warehouse/*` | Purchase invoices, inventory entries, direct purchases, barcodes, LR/transport |
| Store transfers | `Store/StockOutwardController` | Dispatched → in transit → received or cancelled (`Enums/TransferStatus`) |
| Deleting masters and logins | `Services/Masters/SafeDelete`, `Services/Masters/IdOrCode`, `frontend/src/shared/utils/deleteRecords.js` | A record that bills, stock or other records use is switched off (`is_active`), not deleted. A new table that points at a master has to be listed in `USED_IN` or `GOES_WITH`; `SafeDeleteTest` fails until it is |
| Cancels and returns | `destroy()` of the sales, purchase and stock controllers, `Services/Pos/PosReturnWriter` | The document is locked and read again as the first step inside the transaction, then checked, then stock and accounts change. A check before the lock can be out of date (`DocumentLockTest`) |
| Purchase orders | `Store/PurchaseOrderController`, `Services/Inventory/ReorderService` | A nightly reorder run drafts orders per supplier (`Enums/PurchaseOrderStatus`) |
| Accounting | `Services/Accounting` | Documents post double-entry vouchers automatically when saved; reports: trial balance, P&L, balance sheet, daybook, outstanding |
| Reports, exports and pickers that need every row | `Support/WholeList`, `Services/Reports/ReportBills`, `frontend/src/shared/api/fetchAllRows.js` | One `?all=true` reply stops at the newest 2,000 rows and says `capped`. `fetchAllRows` adds `batch=1` and follows `next_before_id` until it has them all, 1,000 records or 3,000 item lines at a time. Never add up a single `all=true` reply |
| Printing | `frontend/src/features/printing` | Receipts, invoices and barcode labels; silent printing through the local print connector |

## Background work

Shared hosting runs no queue workers, so background work is done by scheduled commands through cron
(`routes/console.php`):

| Command | When | What |
|---|---|---|
| `ops:heartbeat` (closure) | every minute | Lets `/api/health` report whether the cron is running |
| `platform:notifications-sync` | every minute | Imports company notifications from Vynerix admin (not on a server that took its identity from the cloud) |
| `sync:cycle` | every 15 seconds | On-prem server only: pushes pending writes to the cloud, pulls the cloud's pending writes for the store, then sends a heartbeat |
| `platform:sync` | every 5 minutes | Pulls this deployment's status, limits and licence from Vynerix admin (same condition as notifications) |
| `reports:run-scheduled` | every 5 minutes | Emails the scheduled reports that are due (Settings > Scheduler) |
| `backups:run-scheduled` | every 15 minutes | Runs each store's scheduled backup that is due |
| `ops:error-alerts` | every 10 minutes | Alerts admins to new server errors and screen crashes (see "Error alerts" below) |
| `hr:apply-movements` | 00:10 daily* | Applies the employee promotions, transfers and salary revisions that are due |
| `hr:relieve-employees` | 00:15 daily* | Relieves employees whose last working day has passed (marked inactive, login switched off) |
| `hr:close-attendance` | 00:20 daily* | Closes yesterday's attendance (absent, holiday, weekly off) |
| `hr:lock-tax-declarations` | 00:20 daily* | Closes income tax declarations whose proof deadline has passed |
| `hr:allocate-leave` | 00:40 on 1 January* | Allocates the year's leave to every active employee |
| `backups:nightly-copy` | 01:10 daily* | Production only: copies the whole database to one file, and to storage outside the server when that is set up (see "Backups" below) |
| `loyalty:expire` | 01:30 daily* | Expires loyalty points past their date and reminds customers whose points expire within a week |
| `purchase-orders:generate` | 02:30 daily | Drafts purchase orders for items at or below their reorder level |
| `accounting:post` | 02:45 daily | Catch-up for any bill or payment whose voucher did not post when it was saved |
| `security:purge-plaintext-snapshots --encrypt` | 03:15 daily | Protects legacy private snapshots and removes temporary backup files older than 24 hours |

\* In the business time zone (`app.business_timezone`). The others use the server time.

Realtime updates use hosted Pusher, configured in `.env`.

## When the frontend crashes

`shared/components/ErrorBoundary.jsx` contains a crash to the part it happened in: the page area
(reset when the path changes), each dashboard widget, each HRMS app tab and `/app` screen, and the print
preview. The menu, header and tabs stay usable, and the user sees an honest message with a reference such
as `E-7F3K2`. After a deploy, a missing code file reloads the page once instead (guarded so it never loops).
Every other crash, plus errors outside React (`window` error and unhandled promise rejections), is sent by
`shared/utils/clientErrors.js` to `POST /api/client-errors`, which writes it with the user, store and page
to `storage/logs/client-errors-*.log` (kept 14 days). Search that log for the reference a user quotes.
Cancelled requests and 4xx API errors are not reported, and the same error is sent at most once a minute.

## Error alerts and rate limits

- **Error alerts:** `ops:error-alerts` reads only what was added to the logs since its last run: server
  errors (`laravel*.log`, ERROR and worse) and screen crashes (`client-errors-*.log`). When there are new
  ones, every active admin gets one notification in the bell (`SYSTEM_ERRORS`, shown in red) with the
  count and the most frequent messages. It also sends an email when `OPS_ALERT_EMAIL` is set and mail is
  configured. At most one alert goes out per `OPS_ALERT_COOLDOWN_MINUTES` (60); errors in between wait
  and go out together.
- **Downtime:** the app can't report itself down. Point an external uptime monitor at `/api/health`; it
  also says whether the scheduler is running.
- **Rate limits:** login, PIN, activation and sync routes have their own throttles. Every signed-in
  route also allows `API_SIGNED_IN_PER_MINUTE` requests per user per minute (600; 0 turns it off), then
  answers 429 with `Retry-After`. Platform sync replays are exempt, and offline bills retry a 429 later.
- **Print HTML:** text going into a print window's HTML goes through `shared/utils/escapeHtml.js`.
- **Performance log** (`storage/logs/performance-*.log`, 14 days; warnings only, so no alerts):
  - slow queries (`LOG_SLOW_QUERY_MS`, 1000): the SQL only, never the values
  - slow requests (`LOG_SLOW_REQUEST_MS`, 3000)
  - requests running many queries (`LOG_REQUEST_QUERY_LIMIT`, 150)
  - N+1 loads: a relation loaded row by row on a list of models. Tests fail on these
    (`Model::preventLazyLoading`), so eager-load with `with()`. Elsewhere the relation still loads and is
    logged once per model and relation.

## Backups

- **Backup Center** (`Services/Backup/BackupService.php`): one store's records as JSON in a zip, by hand or on the store's
  schedule. Every table is in `MODULE_MAP`, or in `NOT_BACKED_UP` with the reason. `BackupCoverageTest` fails for a new
  table that is in neither, and it backs up, empties and restores every table once. All tables are read in one
  transaction.
- **Restore** adds and overwrites, and leaves records made after the backup. Document numbers never go down. A document
  edited since gets its old lines back in place of the new ones (`SAVED_AS_A_SET`), but only from a backup that has every
  line, not from an incremental one. When something was saved after the backup, the API answers 409 `NEWER_RECORDS` with
  what was saved and what goes back, and restores only when the request comes again with `confirmNewer`.
- **Nightly copy** (`NightlyCopy.php`): the whole database, for a lost server or database. Setup and restore:
  `docs/deployment.md`.
- **Alerts:** a store without a schedule after its first week, a backup older than 7 days, a failed backup. A failed
  nightly copy comes through the error alert.
- **On-prem copy:** `catchUpTableManifest()` sends the same tables, without HRMS, logins and `NOT_IN_CATCH_UP`.

## Change Log

Settings > Change Log (`Services/Settings/ChangeLog.php`, table `audit_logs`) keeps who deleted, cancelled or changed what.
- **Documents** (`DOCUMENTS`): a full copy with the lines and the names of what they point at. A delete or cancel is
  noticed by itself. Code that edits a document runs the edit through `ChangeLog::edit()`. Code that deletes the lines
  before the document calls `ChangeLog::keep()` first.
- **Masters** (`MASTERS`): the old and new value of the followed fields. They are noticed when the record is saved through
  its model. `DB::table()` and query updates are not noticed, so use the model for a followed field, or call `write()`.
- **Secrets:** for a password or PIN only the fact that it changed is kept.
- **Read only:** the model refuses updates and deletes, and there is no route for them. A restored backup adds missing
  entries and overwrites none. Each server keeps its own log. A write that came from the other server is marked so.
- A new document type or followed field goes in those lists, with a test in `ChangeLogTest`.

## Lists: Group By and pinned rows

Every list uses `shared/components/FilterableDataTable.jsx`, and every list offers Group By on its columns.
A table that holds all its rows (client pagination, or no paging) groups them in the browser. A
server-paged table groups in the database through `shared/utils/serverGrouping.js`
(`createGroupFetchers`):
- **Summary:** comes from the list endpoint itself with `group_summary=1` (`inline: true`), or from an older
  resource's own `/grouped` endpoint. `PaginationService` answers the summary from the list's own query, so
  store scope and search apply. A resource only needs `groupable_columns` in `config/pagination.php`.
- **Group rows:** an expanded group asks the same list for that group's rows (`column_filters`), and
  `PaginationService` applies the filter. Pass the page's row mapper as `mapRow` so group rows look like
  the list.
- **Labels:** joined labels (supplier name for `supplier_id`) are looked up per page of groups, not joined
  into the list query.
- **Coverage guard:** `GroupByCoverage.contract.test.js` fails when a server-paged page has no group fetchers.

Rows can be pinned to the top or bottom from the row right-click menu (No pin / Pin to top / Pin to
bottom), or several at once: tick them, then use Pin rows in the column header menu, which also has
Unpin all rows. Pins keep the row, so they stay in view across pages, sorting, filters and Group By.
They last for the session.

## Screen sizes

The desktop pages are drawn for a laptop window of about 1520 x 740. On a larger window everything grows together, up to
1.75 times: `useScreenScale` in `shared/theme/uiScale.js` sets `--vy-scale` on `<html>`, and every px or rem size in `sx`,
`styled` and the shared `.css` files is multiplied by it when the styles are built. Smaller windows, the sign-in page, the
phone app and the staff app keep their own sizes, and so does everything that prints.

- Write sizes as usual in `sx`. In a `style` attribute use `screenPx(28)`: the scaling cannot see a plain number there.
- A position or width calculated from the screen (`getBoundingClientRect`) is already in real pixels: put it in `style`,
  not `sx`, and multiply only the design sizes you add to it, with `uiScale()`.
- A preview of paper sets `NO_SCREEN_SCALE`.
- A page taller than the window scrolls inside `.erp-workspace`. Use `minHeight: "100%"` for a page, not `100vh`: that is
  taller than the space under the top bar.

## Report summary layouts

Every Sales and Warehouse report tab has a **Summary layouts** panel: pick a breakdown and a period, and the server
groups and totals the report (`ReportSummaryService` running a whitelisted dataset from
`app/Services/Reports/SummaryDatasets.php`, limited to the request's stores).
- **Per-tab lists:** a tab's `summary` in `SalesReports.jsx` / `WarehouseReports.jsx` is
  `{ dataset, layouts: [...] }`. It lists that report's own breakdowns in order, and the panel opens on the first.
  `tabSummaryFor()` in `shared/utils/reportSummary.jsx` resolves it.
- **Margin and tax:** `sale_margin` and `sale_tax` give Margin and CGST/SGST/IGST on the same bill lines.
  Margin cost falls back from the line's cost to the variant's, then the product's.
- **Layout scope:** a layout can carry its own `where`, for example Discount bills.
- **Adding one:** a new breakdown goes in the dataset, then into the tab's `layouts` list.

## Conventions worth knowing

- Lookups repeated within one request are read once through `App\Support\RequestMemo`: the licence
  record (`PlatformActivation::current()`), a user's stores and licensed stores (`StoreContext`), and
  the company theme (`TenantThemes::company`). The memo is emptied after each request and whenever a
  store, user or activation record is saved or deleted. Code that writes these tables with `DB::table`,
  or syncs a user's stores, calls `RequestMemo::flush()`.
- Business dates (for example voucher dates) use `config('app.business_timezone')`
  (Asia/Kolkata by default). `app.timezone` is UTC.
- Controller class names are permission keys; see `docs/folder-structure.md`.
- Every signed-in route is registered twice: under `/api/...` and `/api/v1/...`.

## On-prem server and cloud failover

A store can run the ERP on a PC in the shop ("on-prem", `SYNC_NODE_ROLE=local`). Billing PCs open its counter
address, e.g. `http://mainserver:5173` (Vite, forwarding `/api` to the on-prem backend). The cloud
(dev.gpsoftware.in) is the master for staff accounts and the fallback when the on-prem server is down.

- **Setting up.** Vynerix admin allows one ERP installation per company and signs each store licence for that
  installation, so an on-prem server takes its identity from its cloud. A fresh on-prem server shows Connect to
  cloud (`OnPremSetup.jsx`, `POST /local-server-config/bootstrap`): a cloud admin signs in once (checked by the
  cloud, not stored). The cloud (`POST /sync/register-node`) creates the store's node and hands over the company
  activation and the store with its signed licence, never its own Vynerix admin token. The on-prem server saves
  them (`platform_activations.managed_by_cloud`), then copies staff accounts and the store's data. It never calls
  Vynerix admin; licence renewals arrive in every heartbeat reply. Configure Local Server > Reconnect to cloud
  is for a server that is already set up.
- **Staying in step.** `sync:cycle` runs every 15 seconds on-prem (from `schedule:run`): it pushes on-prem
  writes at once. The cloud's own changes and the heartbeat are fetched once a minute when nothing is happening,
  and every cycle for 5 minutes after any activity. Users are copied from the cloud (same username, password and
  permissions; users removed on the cloud are switched off) only when the heartbeat's `users_version` changed.
  Pause sync (Configure Local Server, `store_local_nodes.sync_paused`) stops the automatic sync; writes wait in
  the queue, the footer says "Sync paused", and Sync now still works. Replayed writes
  are saved under the person who made them (`X-Sync-Actor`), not the sync user. One sync runs at a time. A write
  the cloud could not take because it was unreachable stays queued; one it rejects is marked failed for Retry.
  Admins can run Sync now or Re-copy from cloud on the on-prem page, and the footer shows "Syncing… N left".
- **Two sign-ins per counter.** After signing in on-prem, the counter asks for a cloud sign-in for the same
  person (`POST /auth/failover-session`, store-locked, 24 h, kept when the person signs in elsewhere). A counter
  that signed in on the cloud during an outage swaps it for an on-prem one on return
  (`POST /auth/failover-session/exchange`; the cloud confirms whose sign-in it is).
- **Failing over.** Counters check `/api/connector/web-config` every 5 seconds. Two misses in a row, or a bill the
  Vite proxy could not deliver (`X-Proxy-Error`), move them to the cloud at the same address, labelled "Cloud
  (on-prem server down)". The cloud numbers its bills in a separate C series, so they never clash with on-prem
  numbers it has not received yet. The cloud address comes from `VITE_FAILOVER_CLOUD_API_URL`, or from what
  the on-prem server said earlier.
- **Coming back.** The on-prem server reports `ready`, `catching_up` or `cloud_unreachable`. Counters on the cloud
  return only when nothing is left to pull or push ("Cloud (on-prem server catching up)" until then).
- **Same record numbers on both sides** (`Services/Platform/SyncIds`). A write is copied by replaying its
  request, so two things keep its rows the same records everywhere:
  - *Series.* Each server generates ids 1000 apart in its own series (the cloud ...001, on-prem slot s ...s+1;
    `store_local_nodes.id_slot`, assigned by the cloud). It is a per-session MariaDB setting applied before the
    first statement of a request, and the cloud turns it on once it has an on-prem server. A new on-prem server
    starts its counters above the cloud's (`id_floors` in the catch-up export).
  - *Tape.* The source records the first id of every plain INSERT (`_syncIds` in the queued payload, next to
    `_syncDocumentNumbers`). The replay, only when it proved node trust, reuses them with `SET INSERT_ID`.
    Upserts and each server's own bookkeeping tables are left alone. When the two sides don't insert the same
    rows, the replay answers `X-Sync-Id-Drift`, and the node counts it (`id_drift_count`, shown on the page).
  An on-prem server set up before this must be set up again from the cloud.
- **Same codes and numbers on both sides.** A code the server makes up comes from the record number
  (`Models/Concerns/NumbersCodeFromId`: CUST<id>, SUP<id>, PRD<id>, TRP<id>, ...; new variants VAR-<product>-<id>),
  and document numbers come from `DocumentNumberService`, never `rand()`/`uniqid()`. A request that mints several
  numbers of one prefix (an import) queues them as a list, used in order by the replay, so imports (`/bulk`,
  `/import`) sync too. Writes that belong to one server are never replayed: sign-ins and Login Sessions, AI
  service keys and invoice reading, sync and backups.
- **Nightly jobs.** Draft purchase orders are made once per store: the cloud skips stores with an on-prem server,
  and the on-prem server runs the reorder as an API request (`purchase-orders:generate` → `POST
  purchase-orders/generate`), so it is queued and replayed with the same drafts and PO numbers. Accounting
  vouchers are derived from the synced documents on each side.
- **Counter client** (`resources/printer-connector/counter.js`, with the print connector). Installed on each
  counter from Configure Local Server > Download counter installer. It serves the web app at
  `http://localhost:5050` and forwards `/api` and `/files` to the main server (`counter.json`: `upstream`,
  `cloud_api`); when the main server cannot be reached it answers 502 with `X-Proxy-Error`, like the main
  server's own proxy, so the app fails over to the cloud as above. So billing opens even when the main server PC is
  off. It copies newer builds from the main server (`/api/connector/app-version`, `/api/connector/app-bundle`).
  Without it, a counter whose main server PC is off cannot load the page (a plain-http intranet page can't work
  offline); open tabs keep billing.
- **Desktop app** (`desktop/`, Tauri 2; not built yet). A Windows window on the shop's own address, or on the counter
  client's `http://localhost:5050`. It ships no screens, runs the print connector itself, and names itself
  `VynerixDesktop/<version>` in the user agent (`frontend/src/shared/utils/desktopApp.js`). See `desktop-app.md`.


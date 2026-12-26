# Vynerix desktop app for Windows

Vynerix opens in three ways: in a browser, as an installed web app, and in the Windows desktop app. All three show the
same screens and use the same server. Each shop picks what suits each PC.

**State on 26 December 2026: built, not yet used on a counter.** GitHub built version 0.1.0. It was installed on one PC, where
signing in and staying signed in work. Do not promise a shop a date before [a pilot counter](#test-a-pilot-counter).

## Which one for which PC

| Need | Browser | Web app (installed from the browser) | Desktop app |
|---|---|---|---|
| Best for | Office work, any PC, a quick look | Phones, tablets, office PCs used every day | Billing counters on Windows |
| Installing | Nothing | One click in Chrome or Edge | One setup file per PC |
| New screens | Arrive with each deploy | Arrive with each deploy | Arrive with each deploy |
| Printing without a print window | Needs the print connector and Node.js on the PC | Needs the print connector and Node.js on the PC | Included, no Node.js to install |
| Billing without internet | Yes, once the counter is set up for it | Yes, once the counter is set up for it | Yes, once the counter is set up for it |
| Start with Windows, open in full screen | No setting in Vynerix | No setting in Vynerix | Yes, two options in its settings |
| Google sign-in | Yes | Yes | No, username and password only. Google blocks its sign-in inside apps |
| Notifications while Vynerix is closed | Yes | Yes | No. The inbox inside Vynerix works |
| Works on | Any system | Any system | Windows only |

A PC can have more than one of them. Each keeps its own sign-in and its own unsent bills (next section).

## Before a counter changes to the desktop app

1. **Send the unsent bills first.** Bills made without internet wait inside the browser that made them. The desktop app has
   its own storage and cannot see them. Open POS in the old browser while online, open the offline billing status, and
   check that nothing is waiting to sync.
2. **Know the password.** Passwords saved in Chrome or Edge are not in the desktop app, and Google sign-in does not work there.
3. **Choose the printers again.** To Vynerix the desktop app is a new device: Settings, Printing Configuration.
4. **Set the counter up for offline billing again**, while online, and check that the catalog has been downloaded.
5. **An on-premises counter** (a shop with its own main server PC) still needs the counter installer, which uses Node.js.
   Enter `localhost:5050` as the address in the desktop app. The print connector from that installer is used as it is.

The same warning holds later: a different shop address means a different storage. And when Windows removes the app, its
uninstaller can offer to delete the app's data. **That deletes unsent bills too.**

## Decisions the owner must make

| Decision | Recommendation | Why |
|---|---|---|
| Install for one Windows user or for the whole PC | One user (set now) | No administrator password for installing or updating. A PC with several Windows users needs it installed for each |
| Buy a code-signing certificate | Yes, before giving the setup file to customers | Without one, Windows can warn that the publisher is unknown. It is not needed for the pilot |
| Where the update key is kept | Two offline copies held by the owner, plus one secret in the build system | If it is lost, installed copies can never be updated again. See [Updates](#updates) |
| Where updates are downloaded from | An https address of Vynerix that never changes | Installed copies look only at the address they were built with |
| The app's permanent name, `in.gpsoftware.vynerix` | Confirm before the first pilot | Windows keeps the sign-in and unsent bills in a folder with this name. Changing it later starts every counter empty |
| Who follows Node.js security releases | Name one person | The app brings its own Node.js, so its updates become ours to ship |

## What is done and what is not

| Step | State |
|---|---|
| Start page: asks for the address, checks it, says when the shop cannot be reached, tries again | Written. The page was tested in Edge with a stand-in for the Windows program |
| Shop window, links, permissions, icon beside the clock, one copy at a time | Built. Opening the shop was tried on one PC, the rest is not tried |
| Loading screen while the shop opens (from 0.1.1) | The page was tested in Edge. Not tried in the app |
| Print connector inside the app | Connector changes tested. The part that starts it is built, not tried |
| Web app knows it runs in the desktop app | Done and tested |
| Start with Windows, full screen | Built, not tried |
| A pilot on one counter | To do |
| Updates by the app itself | Planned below, not built |
| Full screen locked with a PIN | Planned below, not built |
| Opening the cash drawer | Planned below, not built |

---

The rest of this page is for developers.

## How it works

```
desktop/
  ui/                       the app's own page: shop address, "cannot be reached", options (plain HTML, CSS, JS)
  scripts/prepare-runtime.mjs   copies the pinned Node.js into the build folder
  src-tauri/                the Windows program (Tauri 2, Rust)
    tauri.conf.json         name, permanent identifier, installer
    capabilities/           which window may call the program: only "start"
    src/main.rs             start-up, icon beside the clock, one copy at a time
    src/address.rs          the address rules and where a link may open
    src/server.rs           "is this a Vynerix server?" (GET /api/health)
    src/shop.rs             the two windows
    src/connector.rs        starts, watches and stops the print connector
    src/commands.rs         the five things the app's own page can ask for
    src/settings.rs         settings.json: the address and the full-screen option
```

- **No screens are shipped.** The `shop` window opens the shop's own address (`https://shop.example.com`,
  `http://localhost:5050`, `http://mainserver:5173`), so screens change with a normal deploy.
- **Address rules** (`address.rs`): https, except for localhost, private addresses and PC names without dots, the same rule
  as `backend/config/cors.php`. A server with a dotted name inside the shop (`http://erp.store.local`, allowed on the server by
  `CORS_EXTRA_ORIGINS`) must be entered by its computer name or IP address. Only scheme, name and port are kept.
- **The check** (`server.rs`): `GET /api/health` must answer `{"status":"UP","background":{"scheduler":...}}`. Redirects are not
  followed; the person is told the other address. A 502 with `X-Proxy-Error` counts as reachable: the counter client or
  the main server's web part is up and the pages fail over to the cloud.
- **Security.** The shop's pages get no commands at all: `capabilities/start-page.json` names only the `start` window and has no
  `remote` entry, and `build.rs` lists the commands so that each one needs a permission. There is no shell or file plugin.
  The `shop` window stays on the shop's address. Other http, https, mailto and tel links go to Windows; every other
  kind (`file:`, app links) is refused. `address::place` decides, with tests.
- **How the web app knows** (`frontend/src/shared/utils/desktopApp.js`): the browser name ends in `VynerixDesktop/<version>`. It is a
  hint for hiding buttons, never a permission check: any browser can send that text.
- **Data on the PC**: `%LOCALAPPDATA%\in.gpsoftware.vynerix` holds the web storage (sign-in, unsent bills), `settings.json` and
  `print-connector\` (printer choices, trusted address, log).

## Printing

The app ships `backend/resources/printer-connector/server.js`, unchanged, and an official `node.exe` renamed
`vynerix-print-runtime.exe`. The connector has no npm packages.

Two ways were compared:

| | One packed exe (Node's single executable) | `node.exe` and the script (chosen) |
|---|---|---|
| Size | The whole `node.exe` is inside, so the same | 88.3 MB on disk, about 22 MB in the setup file (measured with v24.18.1 and LZMA) |
| Signature | Packing breaks the signature of `node.exe` | Keeps the OpenJS Foundation signature |
| Build | Needs an extra packing tool | A copy, checked by SHA-256 |
| Changing the script | Pack again | Replace one file |

- The app asks `http://127.0.0.1:5001/health` first. If a Vynerix connector answers, the app uses it and starts none. If another
  program answers, Settings says so. If nothing answers, the app starts its own, and looks again every 15 seconds.
- The shop's address is written to `trusted_sites.json` in the app's data folder. An older connector that does not trust the
  address keeps its port; Settings then tells the person to run its `uninstall_autostart.bat`.
- `server.js` got two optional settings, used only by the app. Without them it behaves as before:

| Setting | What it does |
|---|---|
| `VYNERIX_CONNECTOR_DATA_DIR` | Folder for `printer_config.json`, `trusted_sites.json` and the log. Default: the script's own folder |
| `VYNERIX_CONNECTOR_STOP_WITH_PARENT=1` | Stops when its standard input closes, so it never outlives the app, and stops when the port is taken |

## Browser features the screens use

"Same" means WebView2 (the Edge engine inside the app) should do what Edge does. Nothing in this table has been tried in the app yet.

| Feature | Where (`frontend/src/...`) | In the desktop app |
|---|---|---|
| New window with the shop's own file | `features/hr/Employee.jsx`, `hr/money/StaffMoney.jsx`, `hr/tax/Tax.jsx`, `warehouse/transport/TransportEntry.jsx`, `staff/tabs/ApprovalsTab.jsx` | Allowed (`about:blank`, the shop's address, `blob:`). Some open an empty window and send it to the file's address later; the link rule does not follow a window after it opened |
| New window that the page fills and prints | `features/warehouse/barcodes/BarcodeGeneration.jsx` | Allowed as `about:blank` |
| Links to other sites: WhatsApp, Vynerix portal, GitHub | `sales/bill-reprint/utils/sharePdf.js`, `mobile/hooks/useShareDocument.js`, `licence/components/*`, `shared/layout/MainLayout.jsx`, `settings/RemoteSupport.jsx` | Open in the normal browser, where the person may have to sign in |
| `tel:`, `mailto:` | `mobile/`, `staff/` | Windows opens its phone or mail app |
| `window.print` | `finance` reports, `posSaleReceiptPrinter.js`, `settlementReceiptHtml.js`, `posSalesUtils.js`, `cashClosingUtils.js`, `mobile/screens/BarcodesScreen.jsx` | Same print window. Counters should use the connector |
| Downloads: Excel, PDF, zip | `gstr1Excel.js`, `EmployeeDocuments.jsx`, `BackupCenter.jsx`, `Scheduler.jsx`, `ExportBottomSheet.jsx` and others | Same download list and Downloads folder. The app sets no download handler on purpose: with one, that list is hidden |
| Camera barcode scanning | `sales/pos/LegacyPos.jsx`, `mobile/screens/CreateInvoiceScreen.jsx` | Allowed without asking. As in a browser, needs https or localhost |
| USB barcode scanner | POS | Same: it types like a keyboard |
| Clipboard | `RemoteSupport.jsx` (reads), `PinDialog.jsx`, `StaffAppSetup.jsx` | Allowed |
| Location | `AttendanceSettingsDialog.jsx`, `MyAttendanceCard.jsx` | Asks, as Edge does |
| Full screen button | `shared/hooks/useErpFullscreen.js` | Same. The app's own option makes the whole window full screen |
| Files dropped on a page, dragged columns and tabs | `PurchaseInvoiceImport.jsx`, `FilterableDataTable.jsx`, `TabBar.jsx` | Tauri's own drop handling is off, so the page gets them |
| Push notifications | `features/notifications/utils/webPush.js` | WebView2 has none. The screen says so and the button cannot be clicked |
| Google sign-in | `auth/components/GoogleSignInButton.jsx` | Replaced by a hint to use the password |
| "Install the web app" | `PwaInstallPrompt.jsx`, `Navbar.jsx`, `mobile/`, `staff/useInstallPrompt.js` | Hidden |
| Service worker, offline bills (IndexedDB) | `public/sw.js`, `sales/pos/offline/` | Same rules as a browser (https or localhost), in the app's own storage |
| Fingerprint or face unlock | `mobile/security/useBiometrics.js` | Not known until tried |
| `ws://127.0.0.1:5001` from an https page | `features/printing` | Works in WebView2 today without a question. Microsoft plans to add the "local network" question that browsers have; the app then lets Windows ask |
| "Unsaved changes" question on closing | `settings/Themes.jsx` only | The window closes without asking |
| Remote Support | `settings/RemoteSupport.jsx` | A normal download. No Vynerix screen uses app links |

## Build it

### On GitHub, nothing to install

GitHub, Actions, **Build the Windows desktop app**, Run workflow. The workflow must be on `main` first. It tests the connector and the
Windows program, builds the setup file, installs it on the build machine and checks that every part is there. Download
**vynerix-desktop-setup** from the finished run: it holds the setup file and `Cargo.lock`. It is kept for 14 days. Commit that
`Cargo.lock` to `desktop/src-tauri/`, so that later builds use the same packages.

The workflow publishes nothing and touches no server. The setup file has no code-signing certificate, so Windows shows a warning when
it is opened. Anyone signed in to GitHub can download it while the repository is public; it holds no shop data and no key.

### On your own PC

On one Windows PC (x64). Take each program only from its official page:

1. **Microsoft C++ Build Tools**, <https://visualstudio.microsoft.com/visual-cpp-build-tools/>. Choose "Desktop development with C++".
2. **Rust**, <https://rustup.rs/>, then `rustup default stable-msvc`. Tauri 2.13.1 needs Rust 1.92 or newer.
3. **The Tauri command**: `cargo install tauri-cli --version "=2.13.1" --locked`
4. **Node.js as a zip**, <https://nodejs.org/dist/v24.24.0/node-v24.24.0-win-x64.zip>. Unzip it anywhere outside the repository.

Neither Microsoft's nor Rust's page used here states a size for steps 1 and 2. Check the size the installers show before starting.
Windows 11 and current Windows 10 already have WebView2.

```powershell
node desktop\scripts\prepare-runtime.mjs C:\path\to\node-v24.24.0-win-x64
cd desktop\src-tauri
cargo test
cargo tauri build
```

The setup file is written to `desktop\src-tauri\target\release\bundle\nsis\`. `cargo tauri dev` runs the app without installing it.
`prepare-runtime.mjs` must run first: Tauri stops when a file named in `tauri.conf.json` is missing. After the first build, commit
`Cargo.lock`, so that later builds use the same packages.

The connector was tested here with Node v24.18.1. Run `node --test test/*.test.js` in `backend/resources/printer-connector` with
v24.24.0 before the pilot.

**What only a build can tell:** whether the Rust compiles as written, the size of the setup file, whether the program lands
beside `vynerix-print-runtime.exe` as `main.rs` expects, and whether `RunEvent::Exit` comes in every way of closing. If it does not, the
connector still stops, because its input closes with the app.

## Test a pilot counter

Use one counter, on a quiet day, with the old browser left in place.

- [ ] First start asks for the address. A wrong address, another website and an http address on the internet are each refused with a clear text.
- [ ] Sign in with the password, close the app, open it: still signed in.
- [ ] Settings, Printing Configuration shows the connector online. Task Manager shows one `vynerix-print-runtime.exe`, and none after closing.
- [ ] The same on a PC that already has the older connector: no second one starts, and printing works.
- [ ] Receipt, barcode label and A4 invoice, each through the connector, and once through the normal print window.
- [ ] Barcode labels and an employee document open in a new window and print.
- [ ] Excel, PDF and zip downloads arrive in Downloads. A WhatsApp link opens in the normal browser.
- [ ] USB scanner: 20 fast scans in a row, none lost. Camera scanning, if used.
- [ ] Unplug the network: bill, print, close the app, open it with "Open without the server", bill again. Plug in: both bills reach the server once.
- [ ] Shop with a main server: switch it off, bill through `localhost:5050`, switch it on.
- [ ] Start with Windows, full screen, and leaving full screen with the icon beside the clock.
- [ ] Open the app twice: the first window comes forward.
- [ ] Install a newer version over it **while the app is open and has an unsent bill**. The bill must still be there, and Windows must not report that `vynerix-print-runtime.exe` is in use.
- [ ] A full day of billing. Compare the totals with the cash drawer as usual.

## Updates

Screens and server update with a normal deploy. Only the Windows program and the connector inside it need this. Until it is
built, a new version is installed by running the new setup file.

**Plan: Tauri's signed updater** (`tauri-plugin-updater`).

1. The owner creates the key pair once with `cargo tauri signer generate`, on their own PC, with a password. The **public** key goes into
   `tauri.conf.json`. The **private** key and its password never go into this repository, which is public.
2. Keep the private key in two places that do not depend on each other: a password manager, and an offline copy such as a USB
   stick in a safe. Give the build system a copy as a secret (`TAURI_SIGNING_PRIVATE_KEY`).
3. **Losing the private key means no more updates to installed copies.** Every counter would need a new setup file by hand. If it is
   stolen, someone else could sign a program that installed copies accept.
4. Each release puts the signed setup file and a small `latest.json` at a fixed https address.
5. The app checks at start. It offers the update beside the clock and installs only when the person agrees, because the updater
   closes the app to install. Never during billing.
6. Try each release on the pilot counter for a day before it goes in `latest.json` for all.

The update key and the code-signing certificate are different things. The key tells an installed app that an update is ours. The
certificate tells Windows who made a setup file.

**Installer choices, set in `tauri.conf.json`:** NSIS, for the current user (`%LOCALAPPDATA%`, no administrator). For WebView2,
`embedBootstrapper` adds about 1.8 MB and downloads WebView2 only where it is missing. A counter with no internet at all and no WebView2
would need `offlineInstaller`, about 127 MB more.

## Later steps

- **Full screen locked with a PIN.** The program would refuse to close or leave full screen until the PIN is entered, with the PIN stored
  as a hash in the app's data folder. This stops staff from wandering off, not a person who knows Windows: Ctrl+Alt+Del cannot
  be blocked. A shop that needs a real lock should use the kiosk mode of Windows with a separate Windows user.
- **Cash drawer.** Most receipt printers open the drawer on a short print command (ESC/POS). It belongs in the connector as a new action, so
  browsers can use it too, with a server permission for opening it without a bill.
- **On-premises counter client inside the app**, so those counters need no Node.js either.
- **An app name in `/api/health`**, so that the address check does not depend on the shape of the answer.

## Risks

- **The code has never been compiled.** Expect small corrections at the first build. Versions and most calls were checked against the
  published documentation for Tauri 2.13.1.
- **We ship Node.js.** When Node.js 24 gets a security release, change the version and SHA-256 in `prepare-runtime.mjs` and make a new version of the app.
- **WebView2 updates itself** with Edge. A change there reaches counters without us, as Chrome updates do today.
- **One address per Windows user.** A person who works for two shops on one PC should use a browser for the second.

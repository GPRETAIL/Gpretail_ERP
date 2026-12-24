// The app's own page: asks for the shop address on the first start, says so when the shop cannot be reached, and holds
// this PC's options. Only this page can call the app (src-tauri/capabilities/start-page.json).
const { invoke } = window.__TAURI__.core;
const RETRY_MS = 15000;

// The keys are connector::State in src-tauri/src/connector.rs.
const PRINTING = {
  own: "The print connector is running. Choose the printers in Vynerix: Settings, Printing Configuration.",
  existing: "This PC already had a print connector, and Vynerix is using it. Its printer choices still apply.",
  refuses: "An older print connector on this PC does not accept this shop address, so silent printing is off. Run uninstall_autostart.bat in that connector's folder. This app then starts its own within 15 seconds.",
  portTaken: "Another program on this PC uses port 5001, so the print connector cannot start. Close that program or ask your support contact.",
  stopped: "The print connector is not running. The app tries to start it every 15 seconds. If this message stays, install Vynerix again.",
};

const byId = (id) => document.getElementById(id);
const words = (error) => (typeof error === "string" ? error : error?.message || "Something went wrong. Try again.");
let status = null;
let timer = null;

function show(view) {
  for (const id of ["opening", "down", "settings"]) byId(id).hidden = id !== view;
}

function showSettings() {
  clearTimeout(timer);
  show("settings");
  byId("address-title").textContent = status.address ? "Shop address" : "Enter your shop's address";
  byId("connect").textContent = status.address ? "Save and open" : "Open Vynerix";
  byId("change-note").hidden = !status.address;
  byId("options").hidden = !status.address;
  byId("address").value = status.address || "";
  if (status.address) readPrinting();
  else byId("address").focus();
}

/** Opens the shop's website; the app then closes this page. */
async function openShop(anyway) {
  clearTimeout(timer);
  byId("retry").disabled = true;
  try {
    await invoke("open", { anyway });
  } catch (error) {
    if (!byId("settings").hidden) return; // the person went to Settings while this was trying
    byId("down-reason").textContent = words(error);
    show("down");
    timer = setTimeout(() => openShop(false), RETRY_MS);
  } finally {
    byId("retry").disabled = false;
  }
}

async function connect(event) {
  event.preventDefault();
  const button = byId("connect");
  const label = button.textContent;
  byId("address-error").textContent = "";
  button.disabled = true;
  button.textContent = "Checking...";
  try {
    await invoke("connect", { address: byId("address").value });
  } catch (error) {
    byId("address-error").textContent = words(error);
    byId("address").focus();
  } finally {
    button.disabled = false;
    button.textContent = label;
  }
}

async function saveOptions(event) {
  const box = event.target;
  byId("options-error").textContent = "";
  try {
    await invoke("options", { startWithWindows: byId("start-with-windows").checked, fullScreen: byId("full-screen").checked });
  } catch (error) {
    box.checked = !box.checked;
    byId("options-error").textContent = words(error);
  }
}

async function readStatus() {
  status = await invoke("status");
  byId("version").textContent = `Vynerix desktop app ${status.version}`;
  byId("start-with-windows").checked = status.startWithWindows;
  byId("full-screen").checked = status.fullScreen;
}

async function readPrinting() {
  byId("printing").textContent = PRINTING[await invoke("printing")];
  setTimeout(readPrinting, RETRY_MS);
}

byId("address-form").addEventListener("submit", connect);
byId("retry").addEventListener("click", () => openShop(false));
byId("anyway").addEventListener("click", () => openShop(true));
byId("to-settings").addEventListener("click", showSettings);
for (const id of ["start-with-windows", "full-screen"]) byId(id).addEventListener("change", saveOptions);

readStatus()
  .then(() => {
    // Opened from the icon beside the clock while the shop is open, or on the first start: show the settings.
    if (status.shopOpen || !status.address) showSettings();
    else openShop(false);
  })
  .catch((error) => {
    byId("opening").textContent = words(error);
  });

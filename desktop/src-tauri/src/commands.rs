//! What the app's own page may ask for. The shop's pages cannot call any of this.

use crate::{address, connector, server, shop, Desktop};
use serde::Serialize;
use tauri::{AppHandle, Manager, State};
use tauri_plugin_autostart::ManagerExt;
use url::Url;

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Status {
    version: &'static str,
    address: Option<String>,
    shop_open: bool,
    full_screen: bool,
    start_with_windows: bool,
}

#[tauri::command]
pub async fn status(app: AppHandle, desktop: State<'_, Desktop>) -> Result<Status, String> {
    let settings = desktop.settings();
    Ok(Status {
        version: env!("CARGO_PKG_VERSION"),
        address: settings.address,
        shop_open: app.get_webview_window(shop::SHOP).is_some(),
        full_screen: settings.full_screen,
        start_with_windows: app.autolaunch().is_enabled().unwrap_or(false),
    })
}

/// Kept apart from `status`: Windows takes two seconds to say that nothing answers on a port.
#[tauri::command]
pub async fn printing(desktop: State<'_, Desktop>) -> Result<connector::State, String> {
    Ok(desktop.connector.state(&desktop.clients.local, desktop.shop().as_ref()).await)
}

/// Checks a typed address, remembers it and opens it.
#[tauri::command]
pub async fn connect(app: AppHandle, desktop: State<'_, Desktop>, address: String) -> Result<(), String> {
    let shop = address::parse(&address)?;
    server::check(&desktop.clients, &shop).await?;
    show(&app, &desktop, &shop)
}

/// Opens the remembered address. `anyway` skips the check: a counter with offline billing can go on without the server.
#[tauri::command]
pub async fn open(app: AppHandle, desktop: State<'_, Desktop>, anyway: bool) -> Result<(), String> {
    let opened = check_and_show(&app, &desktop, anyway).await;
    if opened.is_err() {
        let _ = shop::end_loading(&app);
    }
    opened
}

async fn check_and_show(app: &AppHandle, desktop: &Desktop, anyway: bool) -> Result<(), String> {
    let shop = desktop.shop().ok_or("Enter the address your shop uses for Vynerix.")?;
    if !anyway {
        server::check(&desktop.clients, &shop).await?;
    }
    show(app, desktop, &shop)
}

#[tauri::command]
pub async fn options(app: AppHandle, desktop: State<'_, Desktop>, start_with_windows: bool, full_screen: bool) -> Result<(), String> {
    let startup = app.autolaunch();
    if startup.is_enabled().unwrap_or(false) != start_with_windows {
        let changed = if start_with_windows { startup.enable() } else { startup.disable() };
        changed.map_err(|error| format!("Windows did not save the start-up setting: {error}"))?;
    }
    if desktop.settings().full_screen != full_screen {
        desktop.change(|settings| settings.full_screen = full_screen)?;
        if let Some(window) = app.get_webview_window(shop::SHOP) {
            window.set_fullscreen(full_screen).map_err(|error| error.to_string())?;
        }
    }
    Ok(())
}

fn show(app: &AppHandle, desktop: &Desktop, shop: &Url) -> Result<(), String> {
    desktop.change(|settings| settings.address = Some(address::text(shop)))?;
    desktop.connector.trust(shop).map_err(|error| format!("The print settings could not be saved: {error}"))?;
    shop::open(app, shop, desktop.settings().full_screen).map_err(|error| format!("The window did not open: {error}"))
}

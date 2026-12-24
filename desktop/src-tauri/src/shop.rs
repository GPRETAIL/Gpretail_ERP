//! The app's two windows: "start" (its own page: address and settings) and "shop" (the shop's website).

use crate::{
    address::{self, Place},
    Desktop,
};
use std::thread;
use tauri::{
    webview::{NewWindowResponse, PermissionKind, PermissionResponse, WebviewWindowBuilder},
    AppHandle, Manager, WebviewUrl, WebviewWindow,
};
use url::Url;

pub const START: &str = "start";
pub const SHOP: &str = "shop";

/// The app's own page. It is the only page that can call the app (capabilities/start-page.json).
pub fn open_start(app: &AppHandle) -> tauri::Result<()> {
    if let Some(window) = app.get_webview_window(START) {
        return bring_forward(&window);
    }
    WebviewWindowBuilder::new(app, START, WebviewUrl::App("index.html".into()))
        .title("Vynerix")
        .inner_size(560.0, 680.0)
        .center()
        .build()?;
    Ok(())
}

/// Opens the shop's website. A window that is already open keeps its page, unless the address changed.
pub fn open(app: &AppHandle, shop: &Url, full_screen: bool) -> tauri::Result<()> {
    if let Some(window) = app.get_webview_window(SHOP) {
        if window.url()?.origin() != shop.origin() {
            window.navigate(shop.clone())?;
        }
        return bring_forward(&window);
    }

    let (links, popups) = (app.clone(), app.clone());
    WebviewWindowBuilder::new(app, SHOP, WebviewUrl::External(shop.clone()))
        .title("Vynerix")
        .inner_size(1280.0, 800.0)
        .maximized(true)
        .fullscreen(full_screen)
        .user_agent(&user_agent(&tauri::webview_version().unwrap_or_default(), env!("CARGO_PKG_VERSION")))
        // Ctrl + and Ctrl - as in a browser, and files dropped on a page reach the page (AI Purchase Invoice).
        .zoom_hotkeys_enabled(true)
        .disable_drag_drop_handler()
        .on_navigation(move |url| allow(&links, url))
        // Windows' own popup window opens bills, documents and label sheets. The page that opened it can fill and print it.
        .on_new_window(move |url, _| if allow(&popups, &url) { NewWindowResponse::Allow } else { NewWindowResponse::Deny })
        .on_permission_request(|_, kind| permission(kind))
        // No on_download: with one, Windows' own download list no longer shows.
        .build()?;
    Ok(())
}

pub fn bring_forward(window: &WebviewWindow) -> tauri::Result<()> {
    window.unminimize()?;
    window.show()?;
    window.set_focus()
}

/// Whether an address may open inside the app. Other websites go to the normal browser.
fn allow(app: &AppHandle, url: &Url) -> bool {
    let Some(shop) = app.state::<Desktop>().shop() else { return false };
    match address::place(url, &shop) {
        Place::Here => true,
        Place::Browser => {
            let url = url.to_string();
            thread::spawn(move || {
                if let Err(error) = tauri_plugin_opener::open_url(url, None::<&str>) {
                    eprintln!("The link did not open: {error}");
                }
            });
            false
        }
        Place::Nowhere => false,
    }
}

/// The window only ever shows the shop's own site, so what its screens use is allowed without asking each time.
fn permission(kind: PermissionKind) -> PermissionResponse {
    match kind {
        // Barcode scanning, "Paste" in Remote Support, and exports that save several files.
        PermissionKind::Camera | PermissionKind::ClipboardRead | PermissionKind::AutomaticDownloads => PermissionResponse::Allow,
        // No screen uses these.
        PermissionKind::Microphone | PermissionKind::DisplayCapture => PermissionResponse::Deny,
        // Windows asks the person: location for attendance settings, for example.
        _ => PermissionResponse::Default,
    }
}

/// The name Edge sends, plus "VynerixDesktop/<version>", which the web app looks for (frontend/src/shared/utils/desktopApp.js).
fn user_agent(web_view: &str, app: &str) -> String {
    let major = web_view.split('.').next().unwrap_or_default();
    format!("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{major}.0.0.0 Safari/537.36 Edg/{major}.0.0.0 VynerixDesktop/{app}")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn names_itself_after_the_installed_web_view() {
        let name = user_agent("159.0.4402.78", "0.1.0");
        assert!(name.contains(" Chrome/159.0.0.0 ") && name.ends_with(" Edg/159.0.0.0 VynerixDesktop/0.1.0"), "{name}");
    }
}

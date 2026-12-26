//! The app's two windows: "start" (its own page: address and settings) and "shop" (the shop's website).

use crate::{
    address::{self, Place},
    Desktop,
};
use std::{
    sync::{
        atomic::{AtomicBool, Ordering},
        Arc,
    },
    thread,
    time::Duration,
};
use tauri::{
    webview::{NewWindowResponse, PageLoadEvent, PermissionKind, PermissionResponse, WebviewWindowBuilder},
    window::Color,
    AppHandle, LogicalSize, Manager, WebviewUrl, WebviewWindow,
};
use url::Url;

pub const START: &str = "start";
pub const SHOP: &str = "shop";

/// How long the loading screen waits for the shop's page before the shop window shows anyway.
const LONGEST_WAIT: Duration = Duration::from_secs(20);

/// The app's own page. It is the only page that can call the app (capabilities/start-page.json).
pub fn open_start(app: &AppHandle) -> tauri::Result<()> {
    if let Some(window) = app.get_webview_window(START) {
        return bring_forward(&window);
    }
    // With an address the page starts as a small loading screen without a title bar (ui/start.css, body.loading).
    let loading = app.state::<Desktop>().shop().is_some() && app.get_webview_window(SHOP).is_none();
    let (width, height) = if loading { (480.0, 300.0) } else { (560.0, 680.0) };
    WebviewWindowBuilder::new(app, START, WebviewUrl::App("index.html".into()))
        .title("Vynerix")
        .inner_size(width, height)
        .decorations(!loading)
        .resizable(!loading)
        // Shown until the page has drawn, so the loading screen does not start with a white flash.
        .background_color(if loading { Color(30, 27, 75, 255) } else { Color(248, 250, 252, 255) })
        .center()
        .build()?;
    Ok(())
}

/// Turns the loading screen into a normal window, for "cannot be reached" and the settings.
pub fn end_loading(app: &AppHandle) -> tauri::Result<()> {
    let Some(window) = app.get_webview_window(START) else { return Ok(()) };
    if window.is_decorated()? {
        return Ok(());
    }
    window.set_decorations(true)?;
    window.set_resizable(true)?;
    window.set_size(LogicalSize::new(560.0, 680.0))?;
    window.center()
}

/// Opens the shop's website. A window that is already open keeps its page, unless the address changed.
pub fn open(app: &AppHandle, shop: &Url, full_screen: bool) -> tauri::Result<()> {
    if let Some(window) = app.get_webview_window(SHOP) {
        if window.url()?.origin() != shop.origin() {
            window.navigate(shop.clone())?;
        }
        bring_forward(&window)?;
        return close_start(app);
    }

    let (links, popups) = (app.clone(), app.clone());
    let shown = Arc::new(AtomicBool::new(false));
    let loaded = shown.clone();
    WebviewWindowBuilder::new(app, SHOP, WebviewUrl::External(shop.clone()))
        .title("Vynerix")
        .inner_size(1280.0, 800.0)
        // Hidden until its first page has loaded, so nobody looks at an empty window. Maximizing here would show it.
        .visible(false)
        .center()
        .on_page_load(move |window, page| {
            if matches!(page.event(), PageLoadEvent::Finished) {
                report(reveal(&window, full_screen, &loaded));
            }
        })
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

    let app = app.clone();
    thread::spawn(move || {
        thread::sleep(LONGEST_WAIT);
        if let Some(window) = app.get_webview_window(SHOP) {
            report(reveal(&window, full_screen, &shown));
        }
    });
    Ok(())
}

/// Shows the shop window and closes the loading screen, once.
fn reveal(window: &WebviewWindow, full_screen: bool, shown: &AtomicBool) -> tauri::Result<()> {
    if shown.swap(true, Ordering::SeqCst) {
        return Ok(());
    }
    window.maximize()?;
    if full_screen {
        window.set_fullscreen(true)?;
    }
    window.show()?;
    window.set_focus()?;
    close_start(window.app_handle())
}

fn close_start(app: &AppHandle) -> tauri::Result<()> {
    match app.get_webview_window(START) {
        Some(start) => start.close(),
        None => Ok(()),
    }
}

fn report(result: tauri::Result<()>) {
    if let Err(error) = result {
        eprintln!("Vynerix: {error}");
    }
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

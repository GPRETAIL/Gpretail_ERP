//! The Vynerix desktop app for Windows. It opens the shop's own website in a window, runs the print connector, and keeps
//! this PC's options. The screens come from the shop's server, so they update with every deploy. See docs/desktop-app.md.
#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

mod address;
mod commands;
mod connector;
mod server;
mod settings;
mod shop;

use connector::Connector;
use server::Clients;
use settings::Settings;
use std::{error::Error, fs, path::PathBuf, sync::Mutex, thread, time::Duration};
use tauri::{
    menu::{Menu, MenuItem},
    path::BaseDirectory,
    tray::TrayIconBuilder,
    App, AppHandle, Manager, RunEvent,
};
use url::Url;

/// Everything the app keeps while it runs.
pub struct Desktop {
    settings: Mutex<Settings>,
    file: PathBuf,
    connector: Connector,
    clients: Clients,
}

impl Desktop {
    fn load(app: &App) -> Result<Self, Box<dyn Error>> {
        let data = app.path().app_local_data_dir()?;
        fs::create_dir_all(&data)?;
        let file = data.join("settings.json");
        // The installer puts the runtime beside the app and the script among its resources (tauri.conf.json).
        let runtime = std::env::current_exe()?.with_file_name("vynerix-print-runtime.exe");
        let script = app.path().resolve("connector/server.js", BaseDirectory::Resource)?;
        Ok(Self {
            settings: Mutex::new(Settings::load(&file)),
            file,
            connector: Connector::new(runtime, script, data.join("print-connector")),
            clients: Clients::new()?,
        })
    }

    fn settings(&self) -> Settings {
        self.settings.lock().unwrap().clone()
    }

    fn shop(&self) -> Option<Url> {
        self.settings().address.and_then(|address| address::parse(&address).ok())
    }

    fn change(&self, edit: impl FnOnce(&mut Settings)) -> Result<(), String> {
        let mut settings = self.settings.lock().unwrap();
        edit(&mut settings);
        settings.save(&self.file).map_err(|error| format!("The settings could not be saved: {error}"))
    }
}

fn main() {
    let app = tauri::Builder::default()
        // First, as its documentation asks: a second start only brings this app forward.
        .plugin(tauri_plugin_single_instance::init(|app, _, _| later(app, come_forward)))
        .plugin(tauri_plugin_autostart::Builder::new().app_name("Vynerix").build())
        .invoke_handler(tauri::generate_handler![commands::status, commands::connect, commands::open, commands::options, commands::printing])
        .setup(|app| {
            let desktop = Desktop::load(app)?;
            app.manage(desktop);
            add_tray(app)?;
            keep_printing(app.handle().clone());
            shop::open_start(app.handle())?;
            Ok(())
        })
        .build(tauri::generate_context!())
        .expect("Vynerix could not start");

    app.run(|app, event| {
        if let RunEvent::Exit = event {
            app.state::<Desktop>().connector.stop();
        }
    });
}

/// The icon beside the Windows clock. It is the way to Settings, because the shop's pages cannot open them.
fn add_tray(app: &App) -> tauri::Result<()> {
    let show = MenuItem::with_id(app, "show", "Show Vynerix", true, None::<&str>)?;
    let settings = MenuItem::with_id(app, "settings", "Settings", true, None::<&str>)?;
    let screen = MenuItem::with_id(app, "screen", "Full screen on or off", true, None::<&str>)?;
    let close = MenuItem::with_id(app, "close", "Close Vynerix", true, None::<&str>)?;
    let menu = Menu::with_items(app, &[&show, &settings, &screen, &close])?;
    let mut tray = TrayIconBuilder::new().tooltip("Vynerix").menu(&menu).show_menu_on_left_click(true).on_menu_event(|app, event| {
        match event.id.as_ref() {
            "show" => later(app, come_forward),
            "settings" => later(app, shop::open_start),
            "screen" => later(app, toggle_full_screen),
            "close" => app.exit(0),
            _ => {}
        }
    });
    if let Some(icon) = app.default_window_icon() {
        tray = tray.icon(icon.clone());
    }
    tray.build(app)?;
    Ok(())
}

/// Window work asked for by a menu or by a second start runs on its own thread: on Windows, making a window inside an
/// event handler can lock up (the note on WebviewWindowBuilder::new).
fn later(app: &AppHandle, work: fn(&AppHandle) -> tauri::Result<()>) {
    let app = app.clone();
    thread::spawn(move || {
        if let Err(error) = work(&app) {
            eprintln!("Vynerix: {error}");
        }
    });
}

fn come_forward(app: &AppHandle) -> tauri::Result<()> {
    match app.get_webview_window(shop::SHOP) {
        Some(window) => shop::bring_forward(&window),
        None => shop::open_start(app),
    }
}

fn toggle_full_screen(app: &AppHandle) -> tauri::Result<()> {
    match app.get_webview_window(shop::SHOP) {
        Some(window) => window.set_fullscreen(!window.is_fullscreen()?),
        None => Ok(()),
    }
}

/// Starts the print connector and starts it again if it stops, for as long as the app is open.
fn keep_printing(app: AppHandle) {
    thread::spawn(move || {
        let desktop = app.state::<Desktop>();
        loop {
            tauri::async_runtime::block_on(desktop.connector.ensure_running(&desktop.clients.local));
            thread::sleep(Duration::from_secs(15));
        }
    });
}

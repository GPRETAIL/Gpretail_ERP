fn main() {
    // Naming the commands makes each one need a permission, which only capabilities/start-page.json gives.
    let commands = tauri_build::AppManifest::new().commands(&["status", "connect", "open", "options", "printing"]);
    tauri_build::try_build(tauri_build::Attributes::new().app_manifest(commands)).expect("the Tauri build step failed");
}

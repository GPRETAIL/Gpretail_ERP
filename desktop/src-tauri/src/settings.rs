//! What this PC remembers: settings.json in the app's own data folder.

use serde::{Deserialize, Serialize};
use std::{fs, io, path::Path};

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct Settings {
    /// The shop's address, for example "https://shop.example.com".
    pub address: Option<String>,
    pub full_screen: bool,
}

impl Settings {
    /// A missing or damaged file starts fresh: the app then asks for the address again.
    pub fn load(file: &Path) -> Self {
        fs::read(file).ok().and_then(|bytes| serde_json::from_slice(&bytes).ok()).unwrap_or_default()
    }

    /// Writes a new file and swaps it in, so a power cut never leaves half a file.
    pub fn save(&self, file: &Path) -> io::Result<()> {
        let fresh = file.with_extension("new");
        fs::write(&fresh, serde_json::to_vec_pretty(self)?)?;
        fs::rename(fresh, file)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keeps_what_was_saved_and_survives_a_damaged_file() {
        let file = std::env::temp_dir().join(format!("vynerix-settings-{}.json", std::process::id()));
        let settings = Settings { address: Some("https://shop.example.com".into()), full_screen: true };
        settings.save(&file).unwrap();
        assert_eq!(Settings::load(&file), settings);
        fs::write(&file, "{ half").unwrap();
        assert_eq!(Settings::load(&file), Settings::default());
        fs::remove_file(&file).unwrap();
    }
}

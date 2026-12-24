//! Runs the print connector (backend/resources/printer-connector/server.js) with the Node.js that comes with the app.
//! The shop's pages talk to it on ws://127.0.0.1:5001, exactly as they do in a browser.

use crate::address;
use reqwest::Client;
use serde::Serialize;
use serde_json::{json, Value};
use std::{
    fs, io,
    path::PathBuf,
    process::{Child, Command, Stdio},
    sync::{
        atomic::{AtomicBool, Ordering},
        Mutex,
    },
    thread,
    time::Duration,
};
use url::Url;

const HEALTH: &str = "http://127.0.0.1:5001/health";

/// What the settings page tells about printing (the texts are in desktop/ui/start.js).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub enum State {
    /// This app's own connector is running.
    Own,
    /// A connector installed earlier on this PC is running and accepts the shop's address.
    Existing,
    /// A connector installed earlier is running, but it does not accept the shop's address.
    Refuses,
    /// Another program uses port 5001.
    PortTaken,
    Stopped,
}

enum Answer {
    Accepts,
    Refuses,
    NotOurs,
    Nothing,
}

pub struct Connector {
    runtime: PathBuf,
    script: PathBuf,
    data_dir: PathBuf,
    child: Mutex<Option<Child>>,
    closing: AtomicBool,
}

impl Connector {
    pub fn new(runtime: PathBuf, script: PathBuf, data_dir: PathBuf) -> Self {
        Self { runtime: plain(runtime), script: plain(script), data_dir: plain(data_dir), child: Mutex::new(None), closing: AtomicBool::new(false) }
    }

    /// Lets the shop's pages use the connector, beside the addresses server.js always accepts (this PC, private networks,
    /// our own sites). It reads this file again for every connection.
    pub fn trust(&self, shop: &Url) -> io::Result<()> {
        fs::create_dir_all(&self.data_dir)?;
        fs::write(self.data_dir.join("trusted_sites.json"), json!({ "origins": [address::text(shop)] }).to_string())
    }

    /// Starts the connector when nothing answers on its port. One that is already there is left alone and used.
    pub async fn ensure_running(&self, client: &Client) {
        if self.closing.load(Ordering::SeqCst) || self.is_running() {
            return;
        }
        if matches!(ask(client, None).await, Answer::Nothing) {
            if let Err(error) = self.start() {
                eprintln!("The print connector did not start: {error}");
            }
        }
    }

    pub async fn state(&self, client: &Client, shop: Option<&Url>) -> State {
        match ask(client, shop).await {
            Answer::Accepts if self.is_running() => State::Own,
            Answer::Accepts => State::Existing,
            Answer::Refuses => State::Refuses,
            Answer::NotOurs => State::PortTaken,
            Answer::Nothing => State::Stopped,
        }
    }

    /// Closing its input tells the connector to stop. It is ended if it has not stopped after a second.
    pub fn stop(&self) {
        self.closing.store(true, Ordering::SeqCst);
        let Some(mut child) = self.child.lock().unwrap().take() else { return };
        drop(child.stdin.take());
        for _ in 0..20 {
            if !matches!(child.try_wait(), Ok(None)) {
                return;
            }
            thread::sleep(Duration::from_millis(50));
        }
        let _ = child.kill();
        let _ = child.wait();
    }

    fn is_running(&self) -> bool {
        matches!(self.child.lock().unwrap().as_mut().map(Child::try_wait), Some(Ok(None)))
    }

    fn start(&self) -> io::Result<()> {
        fs::create_dir_all(&self.data_dir)?;
        let mut command = Command::new(&self.runtime);
        command
            .arg(&self.script)
            .current_dir(&self.data_dir)
            .env("PORT", "5001")
            .env("VYNERIX_CONNECTOR_DATA_DIR", &self.data_dir)
            // It stops when the input opened below closes, so it never outlives the app, even after a crash.
            .env("VYNERIX_CONNECTOR_STOP_WITH_PARENT", "1")
            .env_remove("NODE_OPTIONS")
            .stdin(Stdio::piped())
            .stdout(Stdio::null())
            .stderr(Stdio::null());
        #[cfg(windows)]
        {
            use std::os::windows::process::CommandExt;
            const CREATE_NO_WINDOW: u32 = 0x0800_0000;
            command.creation_flags(CREATE_NO_WINDOW);
        }
        let child = command.spawn()?;
        *self.child.lock().unwrap() = Some(child);
        Ok(())
    }
}

/// Who answers on the connector's port, asked as the shop's pages would ask.
async fn ask(client: &Client, shop: Option<&Url>) -> Answer {
    let mut request = client.get(HEALTH).timeout(Duration::from_secs(6));
    if let Some(shop) = shop {
        request = request.header("Origin", address::text(shop));
    }
    match request.send().await {
        Ok(answer) => match answer.json::<Value>().await {
            Ok(body) => read(&body),
            Err(_) => Answer::NotOurs,
        },
        Err(error) if error.is_connect() => Answer::Nothing,
        Err(_) => Answer::NotOurs,
    }
}

fn read(body: &Value) -> Answer {
    if body["service"].as_str().is_some_and(|name| name.ends_with("Silent Printer Connector")) {
        Answer::Accepts
    } else if body["error"] == "Origin not allowed" {
        Answer::Refuses
    } else {
        Answer::NotOurs
    }
}

/// Node.js cannot run a script by a path that starts with \\?\, the form Windows programs often get for their own folder.
fn plain(path: PathBuf) -> PathBuf {
    let text = path.to_string_lossy().into_owned();
    match text.strip_prefix(r"\\?\") {
        Some(rest) if !rest.starts_with("UNC") => PathBuf::from(rest),
        _ => path,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn tells_our_connector_from_other_programs() {
        assert!(matches!(read(&json!({"status": "ONLINE", "service": "Vynerix Silent Printer Connector"})), Answer::Accepts));
        assert!(matches!(read(&json!({"error": "Origin not allowed"})), Answer::Refuses));
        assert!(matches!(read(&json!({"error": "Not found"})), Answer::NotOurs));
    }

    #[test]
    fn gives_node_a_path_it_can_run() {
        assert_eq!(plain(PathBuf::from(r"\\?\C:\Vynerix\server.js")), PathBuf::from(r"C:\Vynerix\server.js"));
        assert_eq!(plain(PathBuf::from(r"C:\Vynerix\server.js")), PathBuf::from(r"C:\Vynerix\server.js"));
    }
}

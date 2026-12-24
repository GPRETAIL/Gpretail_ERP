//! Checks that an address really is a Vynerix server before the app opens it.

use crate::address;
use reqwest::{redirect::Policy, Client, StatusCode};
use serde_json::Value;
use std::time::Duration;
use url::Url;

pub struct Clients {
    /// For addresses on the internet: follows Windows' proxy settings.
    web: Client,
    /// For this PC and the shop's own network: never through a proxy.
    pub local: Client,
}

impl Clients {
    pub fn new() -> reqwest::Result<Self> {
        let builder = || {
            Client::builder()
                .user_agent(concat!("VynerixDesktop/", env!("CARGO_PKG_VERSION")))
                .tls_backend_native()
                .timeout(Duration::from_secs(8))
                .redirect(Policy::none())
        };
        Ok(Self { web: builder().build()?, local: builder().no_proxy().build()? })
    }
}

/// Ok when a Vynerix server answers there; otherwise what to tell the person.
pub async fn check(clients: &Clients, shop: &Url) -> Result<(), String> {
    let name = address::text(shop);
    let client = if address::is_local(shop) { &clients.local } else { &clients.web };
    let health = shop.join("api/health").map_err(|error| error.to_string())?;
    let Ok(answer) = client.get(health).send().await else {
        return Err(format!("{name} did not answer. Check the address and this PC's network. If the shop has a main server PC, check that it is on."));
    };
    let status = answer.status();
    // The counter program or the main server's web part is up, only the server behind it is off. The app's pages still
    // open there and bill through the cloud (backend/resources/printer-connector/counter.js).
    if answer.headers().contains_key("x-proxy-error") {
        return Ok(());
    }
    if status.is_redirection() {
        let other = answer.headers().get("location").and_then(|to| to.to_str().ok()).and_then(|to| shop.join(to).ok());
        return Err(match other {
            Some(url) if url.origin() != shop.origin() => format!("{name} sends its visitors to {}. Enter that address instead.", address::text(&url)),
            _ => not_vynerix(&name),
        });
    }
    if status.is_server_error() || status == StatusCode::TOO_MANY_REQUESTS {
        return Err(format!("{name} is busy or being updated (error {}). Try again in a minute.", status.as_u16()));
    }
    match answer.json::<Value>().await {
        Ok(body) if status.is_success() && is_vynerix(&body) => Ok(()),
        _ => Err(not_vynerix(&name)),
    }
}

fn not_vynerix(name: &str) -> String {
    format!("{name} answered, but it is not a Vynerix server. Check the address.")
}

/// GET /api/health answers {"status":"UP","background":{"scheduler":"running"}} (backend/routes/api.php).
fn is_vynerix(body: &Value) -> bool {
    body["status"] == "UP" && matches!(body["background"]["scheduler"].as_str(), Some("running" | "stale" | "never"))
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn knows_a_vynerix_server_by_its_health_answer() {
        assert!(is_vynerix(&json!({"status": "UP", "background": {"scheduler": "stale"}})));
        for other in [json!({"status": "UP"}), json!({"status": "ok"}), json!("UP"), json!(null), json!({"status": "UP", "background": {"scheduler": 1}})] {
            assert!(!is_vynerix(&other), "{other}");
        }
    }
}

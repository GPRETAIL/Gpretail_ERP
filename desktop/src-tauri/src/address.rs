//! The shop address a person types, and which addresses may open inside the app's window.

use std::net::Ipv4Addr;
use url::{Host, Url};

const NOT_AN_ADDRESS: &str = "This is not a web address. Example: https://shop.example.com";

/// Tidies a typed address to scheme, name and port. http is only for a server inside the shop.
pub fn parse(typed: &str) -> Result<Url, String> {
    let typed = typed.trim();
    if typed.is_empty() {
        return Err("Enter the address your shop uses for Vynerix.".into());
    }
    let has_scheme = typed.contains("://");
    let full = if has_scheme { typed.to_string() } else { format!("https://{typed}") };
    let mut url = Url::parse(&full).map_err(|_| NOT_AN_ADDRESS)?;
    if !has_scheme && is_local(&url) {
        url = Url::parse(&format!("http://{typed}")).map_err(|_| NOT_AN_ADDRESS)?;
    }
    match url.scheme() {
        "https" => {}
        "http" if is_local(&url) => {}
        "http" => return Err("Use the address that starts with https://. If this is the shop's own server, enter its computer name or IP address.".into()),
        _ => return Err(NOT_AN_ADDRESS.into()),
    }
    if !url.username().is_empty() || url.password().is_some() {
        return Err("Enter the address without a username or password.".into());
    }
    Url::parse(&url.origin().ascii_serialization()).map_err(|_| NOT_AN_ADDRESS.into())
}

/// This PC, a private network address or a PC name without dots: the rule of backend/config/cors.php.
pub fn is_local(url: &Url) -> bool {
    match url.host() {
        Some(Host::Ipv4(ip)) => ip.is_private() || ip == Ipv4Addr::LOCALHOST,
        Some(Host::Domain(name)) => is_pc_name(name),
        _ => false,
    }
}

fn is_pc_name(name: &str) -> bool {
    (1..=63).contains(&name.len())
        && name.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-')
        && !name.starts_with('-')
        && !name.ends_with('-')
}

/// "https://shop.example.com", without the slash a Url adds.
pub fn text(url: &Url) -> String {
    url.origin().ascii_serialization()
}

#[derive(Debug, PartialEq, Eq)]
pub enum Place {
    /// The shop's own pages and files, and the empty window a page opens before it fills it.
    Here,
    /// Another website, an email address or a phone number: Windows opens it.
    Browser,
    /// Anything else, such as a file on this PC.
    Nowhere,
}

pub fn place(url: &Url, shop: &Url) -> Place {
    // The origin of a blob: address (a generated PDF, for example) is the page that made it.
    if url.as_str() == "about:blank" || url.origin() == shop.origin() {
        return Place::Here;
    }
    match url.scheme() {
        "http" | "https" | "mailto" | "tel" => Place::Browser,
        _ => Place::Nowhere,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn tidy(typed: &str) -> Option<String> {
        parse(typed).ok().map(|url| text(&url))
    }

    #[test]
    fn a_public_address_needs_https() {
        assert_eq!(tidy(" shop.example.com ").as_deref(), Some("https://shop.example.com"));
        assert_eq!(tidy("https://Shop.Example.com/login?next=1").as_deref(), Some("https://shop.example.com"));
        for refused in ["http://shop.example.com", "http://8.8.8.8", "http://172.32.0.1", "http://[::1]"] {
            assert_eq!(tidy(refused), None, "{refused}");
        }
    }

    #[test]
    fn a_server_inside_the_shop_may_use_http() {
        for (typed, expected) in [
            ("localhost:5050", "http://localhost:5050"),
            ("mainserver:5173", "http://mainserver:5173"),
            ("http://127.0.0.1:8000/", "http://127.0.0.1:8000"),
            ("192.168.1.20:5173", "http://192.168.1.20:5173"),
            ("10.0.0.5", "http://10.0.0.5"),
            ("172.16.0.9", "http://172.16.0.9"),
            ("https://mainserver", "https://mainserver"),
        ] {
            assert_eq!(tidy(typed).as_deref(), Some(expected), "{typed}");
        }
    }

    #[test]
    fn other_text_is_refused() {
        for refused in ["", "  ", "my shop", "file:///C:/Windows", "ftp://shop.example.com", "https://me:secret@shop.example.com"] {
            assert_eq!(tidy(refused), None, "{refused}");
        }
    }

    #[test]
    fn only_the_shop_opens_inside_the_app() {
        let shop = parse("https://shop.example.com").unwrap();
        let place = |url: &str| place(&Url::parse(url).unwrap(), &shop);
        for here in ["https://shop.example.com/pos", "about:blank", "blob:https://shop.example.com/7d2c"] {
            assert_eq!(place(here), Place::Here, "{here}");
        }
        for browser in [
            "https://wa.me/910000000000",
            "http://shop.example.com/",
            "https://shop.example.com.other.example/",
            "https://shop.example.com:8443/",
            "tel:0000000000",
            "mailto:someone@example.com",
        ] {
            assert_eq!(place(browser), Place::Browser, "{browser}");
        }
        for nowhere in ["file:///C:/Windows/System32/calc.exe", "ms-settings:about", "data:text/html,x", "blob:https://other.example/7d2c"] {
            assert_eq!(place(nowhere), Place::Nowhere, "{nowhere}");
        }
    }
}

// SNAPSMACK_EOF_HEADER: last non-empty line is the canonical Rust EOF marker.
use sha2::{Digest, Sha256};

/// The desktop storage identity used by both native credential readers.
/// Root installs keep their original hostname key. Folders and nondefault
/// ports get a separate, bounded filename and credential namespace.
pub fn site_key(site: &str) -> Result<String, String> {
    let raw = site.trim();
    if let Some((prefix, digest)) = raw.rsplit_once("--") {
        if !prefix.is_empty()
            && prefix.bytes().all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || b".-".contains(&c))
            && digest.len() == 64
            && digest.bytes().all(|c| c.is_ascii_digit() || (b'a'..=b'f').contains(&c))
        {
            return Ok(raw.to_owned());
        }
    }
    let address = site_address(raw)?;
    let authority = address.split('/').next().unwrap_or_default();
    let (host, port) = authority_parts(authority)?;
    let mut clean = String::new();
    for ch in host.chars() {
        let safe = if ch.is_ascii_alphanumeric() || matches!(ch, '.' | '-') { ch } else { '-' };
        if safe != '-' || !clean.ends_with('-') {
            clean.push(safe);
        }
    }
    let clean = clean.trim_matches(['.', '-']);
    if clean.is_empty() {
        return Err("Site URL has no usable host".into());
    }
    if address.ends_with('/') && port.is_empty() {
        return Ok(clean.to_owned());
    }
    let identity = address.strip_suffix('/').unwrap_or(&address);
    Ok(format!("{}--{:x}", &clean[..clean.len().min(120)], Sha256::digest(identity.as_bytes())))
}

fn authority_parts(authority: &str) -> Result<(&str, &str), String> {
    if let Some(ipv6) = authority.strip_prefix('[') {
        let (address, remainder) = ipv6.split_once(']').ok_or("Invalid site IPv6 address")?;
        let port = if remainder.is_empty() {
            ""
        } else {
            remainder.strip_prefix(':').ok_or("Invalid site address")?
        };
        Ok((address, port))
    } else {
        Ok(authority.rsplit_once(':').unwrap_or((authority, "")))
    }
}

/// The exact address sent by the native desktop API client.
pub fn site_address(site: &str) -> Result<String, String> {
    let raw = site.trim();
    let (scheme, tail) = raw.split_once("://").unwrap_or(("https", raw));
    let authority_end = tail.find(['/', '?', '#']).unwrap_or(tail.len());
    let (authority, suffix) = tail.split_at(authority_end);
    let authority = authority.rsplit('@').next().unwrap_or_default();
    let (host, port_text) = authority_parts(authority)?;
    let host = host.trim_end_matches('.').to_lowercase();
    if host.is_empty() {
        return Err("Site URL has no usable host".into());
    }
    let default_port = if scheme.eq_ignore_ascii_case("http") { 80 } else { 443 };
    let port = if port_text.is_empty() {
        None
    } else {
        let port = port_text.parse::<u16>().map_err(|_| "Invalid site port")?;
        (port != default_port).then_some(port)
    };
    let mut path = canonical_path(suffix.split(['?', '#']).next().unwrap_or_default());
    path.truncate(path.trim_end_matches('/').len());
    if path.rsplit('/').next().unwrap_or_default().to_ascii_lowercase().ends_with(".php") {
        path.truncate(path.rfind('/').unwrap_or(0));
    }
    let mut identity = if host.contains(':') { format!("[{host}]") } else { host };
    if let Some(port) = port {
        identity.push_str(&format!(":{port}"));
    }
    identity.push_str(if path.is_empty() { "/" } else { &path });
    Ok(identity)
}

fn canonical_path(path: &str) -> String {
    let mut output = String::new();
    use std::fmt::Write;
    let mut bytes = path.bytes().peekable();
    while let Some(byte) = bytes.next() {
        if byte == b'%' {
            let mut look = bytes.clone();
            if let (Some(first), Some(second)) = (look.next(), look.next()) {
                if first.is_ascii_hexdigit() && second.is_ascii_hexdigit() {
                    let decoded = ((first as char).to_digit(16).unwrap() * 16
                        + (second as char).to_digit(16).unwrap()) as u8;
                    if decoded.is_ascii_alphanumeric() || b"._~-".contains(&decoded) {
                        output.push(decoded as char);
                    } else {
                        write!(output, "%{decoded:02X}").expect("writing to a String cannot fail");
                    }
                    bytes = look;
                    continue;
                }
            }
        }
        if byte.is_ascii_alphanumeric() || b"/%:@!$&'()*+,;=-._~".contains(&byte) {
            output.push(byte as char);
        } else {
            write!(output, "%{byte:02X}").expect("writing to a String cannot fail");
        }
    }
    output
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn shared_address_vectors() {
        let fixture: serde_json::Value =
            serde_json::from_str(include_str!("tests/fixtures/site-addresses.json")).unwrap();
        for record in fixture.as_array().unwrap() {
            let address = record["address"].as_str().unwrap();
            let expected = record["site_key"].as_str().unwrap();
            assert_eq!(site_address(address).unwrap(), record["site_address"].as_str().unwrap(), "{address}");
            assert_eq!(site_key(address).unwrap(), expected, "{address}");
        }
    }
}

// ===== SNAPSMACK EOF =====

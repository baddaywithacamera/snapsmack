// GET YOUR SHIT SORTED — Tauri backend
//
// The Rust layer is intentionally thin. All application logic lives in the
// JS frontend. Rust handles: file system access (profile/session/library
// load/save), the shared SQLite catalog, and native file dialogs.
//
// SHARED FOUNDATION. GYSS now lives on the same on-disk contract as the Python
// tools (COLD SNAP, SYBU): one root — env SNAPSMACK_HOME, else C:\snapsmack —
// under which shared_library/<site_key>/ holds the per-site store (index/meta/
// thumbs + db/catalog.sqlite) and config_files/gyss/ holds GYSS's own profiles
// and sessions. See tools/_shared/snap_home.py for the authoritative layout.
//
// Authenticated calls to gyss-api.php use one narrowly scoped native command.
// Browser fetch is not reliable here because WebView2 applies CORS before the
// request reaches SnapSmack.

use std::path::{Path, PathBuf};
use tauri::Manager;
use rusqlite::OptionalExtension;
mod shared_credentials;

// snap_library.py's _SCHEMA, VERBATIM — the shared catalog both the Python tools
// and this Rust tool open. Keep byte-for-byte in step with snap_library.py.
const CATALOG_SCHEMA: &str = "
CREATE TABLE IF NOT EXISTS meta       (key TEXT PRIMARY KEY, val TEXT);
CREATE TABLE IF NOT EXISTS categories (name TEXT PRIMARY KEY, description TEXT DEFAULT '');
CREATE TABLE IF NOT EXISTS albums     (name TEXT PRIMARY KEY, description TEXT DEFAULT '');
CREATE TABLE IF NOT EXISTS tags       (tag  TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS titles     (title TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS enrichment_cache (
  cache_key TEXT PRIMARY KEY, image_sha256 TEXT NOT NULL, domain TEXT NOT NULL,
  model TEXT NOT NULL, prompt_sha256 TEXT NOT NULL, prompt_version TEXT NOT NULL DEFAULT '1',
  bundle_json TEXT NOT NULL, raw_response TEXT NOT NULL DEFAULT '', accepted_json TEXT NOT NULL DEFAULT '{}',
  revision INTEGER NOT NULL DEFAULT 1, base_revision INTEGER NOT NULL DEFAULT 0,
  generated_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, modified_at INTEGER NOT NULL,
  source TEXT NOT NULL DEFAULT 'desktop', dirty INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS idx_enrichment_lookup
  ON enrichment_cache(image_sha256, domain, model, prompt_sha256, expires_at);
";

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    #[cfg(windows)]
    if !std::path::Path::new(r"C:\snapsmack\hub\SNAP HQ.exe").is_file()
        && !std::path::Path::new(r"C:\snapsmack\hub\hub.exe").is_file()
        && std::env::var("SNAPSMACK_DEV_BYPASS_HQ").ok().as_deref() != Some("1")
    {
        eprintln!("SNAP HQ is required. Install SNAP HQ, then launch GYSS from it.");
        return;
    }
    tauri::Builder::default()
        .plugin(tauri_plugin_single_instance::init(|app, _args, _cwd| {
            // A second launch activates the existing window instead of creating
            // another process/window. This covers SNAP HQ, Start, desktop, and
            // taskbar launches equally.
            if let Some(window) = app.get_webview_window("main") {
                let _ = window.unminimize();
                let _ = window.show();
                let _ = window.set_focus();
            }
        }))
        .plugin(tauri_plugin_fs::init())
        .plugin(tauri_plugin_dialog::init())
        .plugin(tauri_plugin_shell::init())
        .setup(|app| {
            // First-run migration off the old %APPDATA%\GetYourShitSorted store into
            // the shared root. Best-effort: never fatal, never clobbers new data.
            let handle = app.handle().clone();
            migrate_legacy(&handle);

            #[cfg(debug_assertions)]
            {
                let window = app.get_webview_window("main").unwrap();
                window.open_devtools();
            }
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![
            shared_home,
            site_storage_key,
            read_file,
            write_file,
            list_dir,
            download_to,
            delete_file,
            catalog_sync,
            catalog_read,
            enrichment_cache_merge,
            api_request,
            provision_gyss_key,
            shared_site_credential,
            gyss_preserve_legacy_site_keys,
            gyss_vault_get,
            gyss_vault_set,
        ])
        .run(tauri::generate_context!())
        .expect("error while running GET YOUR SHIT SORTED");
}

/// The SnapSmack root. SNAPSMACK_HOME overrides the C:\snapsmack default (matches
/// snap_home.home()). This is the base of the file-command jail below.
fn shared_root() -> PathBuf {
    let root = std::env::var("SNAPSMACK_HOME")
        .ok()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .unwrap_or_else(|| r"C:\snapsmack".to_string());
    PathBuf::from(root)
}

/// SECURITY (SECAUDIT 039): confine every file command to the shared SnapSmack
/// root.
///
/// These commands are registered on `invoke_handler`, and app-defined commands
/// are NOT gated by the capability system — so anything running in the webview
/// can call them. Before the SECAUDIT-039 guard they took an arbitrary absolute
/// path, which made `write_file` an arbitrary-file-write primitive (it even
/// created parent dirs): any script injected into the webview could drop a
/// payload into, say, the user's Startup folder. The webview renders data fetched
/// from a user-supplied site URL, so that is a reachable path, not a theoretical
/// one.
///
/// The root widened from app_data_dir() to the shared SnapSmack root when GYSS
/// joined the shared foundation, but the guard is unchanged: reject any `..`
/// component, then require the path to sit inside the root. `Path::starts_with`
/// compares whole components, so a sibling directory sharing a name prefix cannot
/// slip through.
/// Residual risk: a symlink planted INSIDE the root could still point out. That
/// needs local filesystem access to arrange, which is already past the boundary
/// this guard defends.
fn resolve_in_root(path: &str) -> Result<PathBuf, String> {
    let base = shared_root();
    let p = PathBuf::from(path);
    if p.components().any(|c| matches!(c, std::path::Component::ParentDir)) {
        return Err("Refused: path traversal ('..') is not allowed.".into());
    }
    if !p.starts_with(&base) {
        return Err("Refused: path is outside the SnapSmack root.".into());
    }
    Ok(p)
}

/// SECAUDIT 054 (the write_file→roster-exe→Hub-launch chain): the jail keeps
/// writes INSIDE the shared root — but the tool executables live inside that
/// root too, and SNAP HQ launches them. Refuse any write, download or delete
/// whose target has an executable extension, so a compromised webview can
/// never swap a roster exe (or drop a script) for the Hub to run. GYSS's own
/// legitimate writes are JSON, JPEG/PNG thumbnails and SQLite — never these.
const FORBIDDEN_EXE_EXTS: [&str; 12] = [
    "exe", "dll", "bat", "cmd", "ps1", "msi", "scr", "com", "vbs", "lnk", "hta", "jar",
];

fn refuse_executable(p: &std::path::Path) -> Result<(), String> {
    if let Some(ext) = p.extension().and_then(|e| e.to_str()) {
        let low = ext.to_ascii_lowercase();
        if FORBIDDEN_EXE_EXTS.contains(&low.as_str()) {
            return Err(format!(
                "Refused: '.{low}' is an executable target — GYSS never writes or deletes those."
            ));
        }
    }
    Ok(())
}

/// Return the resolved shared root as a string so JS can build paths under it
/// (replaces the old appDataDir() base). Matches snap_home.home().
#[tauri::command]
fn shared_home() -> String {
    shared_root().to_string_lossy().to_string()
}

#[tauri::command]
fn site_storage_key(site_url: String) -> Result<String, String> {
    shared_credentials::site_key(&site_url)
}

#[tauri::command]
fn shared_site_credential(site_url: String, key_type: String) -> Result<String, String> {
    if key_type != "gyss" { return Err("Refused unsupported credential scope".into()); }
    shared_credentials::read(&shared_root(), &site_url, &key_type)
}

#[cfg(windows)]
#[tauri::command]
fn gyss_preserve_legacy_site_keys(
    site_url: String, primary: Option<String>, local: Option<String>,
) -> Result<(), String> {
    let site = shared_credentials::site_key(&site_url)?;
    for (scope, value) in [("primary", primary), ("local", local)] {
        let Some(secret) = value.filter(|value| !value.is_empty()) else { continue };
        let target = format!("SnapSmack.Shared:{site}:{scope}");
        let entry = keyring::Entry::new_with_target(&target, "SnapSmack.Shared", &site)
            .map_err(|err| err.to_string())?;
        match entry.get_secret() {
            Ok(existing) if existing == secret.as_bytes() => continue,
            Ok(_) => return Err("A different site credential is already saved. The legacy profile was left intact.".into()),
            Err(keyring::Error::NoEntry) => (),
            Err(err) => return Err(err.to_string()),
        }
        entry.set_secret(secret.as_bytes()).map_err(|err| err.to_string())?;
        if entry.get_secret().map_err(|err| err.to_string())? != secret.as_bytes() {
            return Err("Could not verify the saved site credential.".into());
        }
    }
    Ok(())
}

#[cfg(not(windows))]
#[tauri::command]
fn gyss_preserve_legacy_site_keys(
    site_url: String, primary: Option<String>, local: Option<String>,
) -> Result<(), String> {
    let _ = (site_url, primary, local);
    Err("No protected credential service is available".into())
}

#[cfg(windows)]
#[tauri::command]
fn gyss_vault_get(account: String) -> Result<Option<String>, String> {
    let entry = keyring::Entry::new("ca.snapsmack.gyss", &account).map_err(|e| e.to_string())?;
    match entry.get_password() {
        Ok(value) => Ok(Some(value)),
        Err(keyring::Error::NoEntry) => Ok(None),
        Err(e) => Err(e.to_string()),
    }
}

#[cfg(windows)]
#[tauri::command]
fn gyss_vault_set(account: String, secret: String) -> Result<(), String> {
    keyring::Entry::new("ca.snapsmack.gyss", &account).map_err(|e| e.to_string())?
        .set_password(&secret).map_err(|e| e.to_string())
}

#[cfg(not(windows))]
#[tauri::command]
fn gyss_vault_get(_account: String) -> Result<Option<String>, String> { Ok(None) }

#[cfg(not(windows))]
#[tauri::command]
fn gyss_vault_set(_account: String, _secret: String) -> Result<(), String> {
    Err("No protected credential service is available".into())
}

/// Is this a site's api.php? A site can be in a folder of a shared domain.
fn is_site_api(url: &reqwest::Url) -> bool {
    url.path().ends_with("/api.php")
}

/// The api.php of the site at this address, folder included.
fn site_api_path(site: &reqwest::Url) -> String {
    let path = site.path().trim_end_matches('/');
    let folder = match path.rsplit_once('/') {
        Some((before, last)) if last.to_ascii_lowercase().ends_with(".php") => before,
        _ => path,
    };
    format!("{}/api.php", folder.trim_end_matches('/'))
}

/// Perform only authenticated GET/POST calls to SnapSmack's GYSS API route.
/// This is intentionally not a generic HTTP proxy: HTTPS is mandatory except
/// for loopback development, redirects are refused so credentials cannot cross
/// hosts, the path/route are fixed, and replies are size-capped.
#[tauri::command]
async fn api_request(
    method: String,
    url: String,
    api_key: String,
    body: Option<String>,
) -> Result<serde_json::Value, String> {
    const MAX_BYTES: usize = 16 * 1024 * 1024;
    let parsed = reqwest::Url::parse(&url).map_err(|_| "Invalid site URL".to_string())?;
    let host = parsed.host_str().unwrap_or_default();
    let loopback = host.eq_ignore_ascii_case("localhost")
        || host == "127.0.0.1"
        || host == "::1";
    if parsed.scheme() != "https" && !(parsed.scheme() == "http" && loopback) {
        return Err("Refused: GYSS credentials require HTTPS".into());
    }
    if parsed.username() != "" || parsed.password().is_some() || parsed.fragment().is_some() {
        return Err("Refused: malformed site URL".into());
    }
    if !is_site_api(&parsed) {
        return Err("Refused: only the SnapSmack API endpoint is allowed".into());
    }
    let route_ok = parsed
        .query_pairs()
        .any(|(key, value)| key == "route" && value.starts_with("gyss/"));
    if !route_ok {
        return Err("Refused: only GYSS API routes are allowed".into());
    }
    if api_key.trim().is_empty() {
        return Err("No GYSS API key supplied".into());
    }

    let verb = method.to_ascii_uppercase();
    if verb != "GET" && verb != "POST" {
        return Err("Refused: only GET and POST are allowed".into());
    }
    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .timeout(std::time::Duration::from_secs(45))
        .build()
        .map_err(|e| e.to_string())?;
    // Mutual-auth A1 (SECAUDIT 054): name the site this request is meant for.
    // The same address rule also selects the profile's saved credential.
    let site_name = shared_credentials::site_address::site_address(parsed.as_str())?;
    let mut request = if verb == "GET" { client.get(parsed) } else { client.post(parsed) };
    request = request
        .bearer_auth(api_key.trim())
        .header("X-Snap-Site", site_name)
        .header(reqwest::header::ACCEPT, "application/json")
        .header(reqwest::header::CONTENT_TYPE, "application/json");
    if let Some(payload) = body {
        request = request.body(payload);
    }
    let response = request.send().await.map_err(|e| e.to_string())?;
    let status = response.status();
    if status.is_redirection() {
        return Err(format!("Refused server redirect (HTTP {status})"));
    }
    if let Some(length) = response.content_length() {
        if length as usize > MAX_BYTES {
            return Err("Refused: API response is too large".into());
        }
    }
    let bytes = response.bytes().await.map_err(|e| e.to_string())?;
    if bytes.len() > MAX_BYTES {
        return Err("Refused: API response is too large".into());
    }
    serde_json::from_slice(&bytes)
        .map_err(|_| format!("Server returned non-JSON response (HTTP {status})"))
}

/// Mint a least-privilege GYSS key using the full hub-to-spoke credential that
/// fleet discovery already stores locally. The URL and request body are fixed so
/// this cannot become a general authenticated HTTP proxy.
#[tauri::command]
async fn provision_gyss_key(site_url: String, api_key_local: String) -> Result<String, String> {
    const MAX_BYTES: usize = 64 * 1024;
    let mut parsed = reqwest::Url::parse(site_url.trim()).map_err(|_| "Invalid site URL".to_string())?;
    let host = parsed.host_str().unwrap_or_default();
    let loopback = host.eq_ignore_ascii_case("localhost") || host == "127.0.0.1" || host == "::1";
    if parsed.scheme() != "https" && !(parsed.scheme() == "http" && loopback) {
        return Err("Refused: key provisioning requires HTTPS".into());
    }
    if parsed.username() != "" || parsed.password().is_some() || parsed.fragment().is_some() {
        return Err("Refused: malformed site URL".into());
    }
    if api_key_local.trim().is_empty() {
        return Err("No fleet provisioning key is available for this site".into());
    }
    let api_path = site_api_path(&parsed);
    parsed.set_path(&api_path);
    parsed.set_query(Some("route=multisite/provision-key"));
    parsed.set_fragment(None);

    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .timeout(std::time::Duration::from_secs(45))
        .build()
        .map_err(|e| e.to_string())?;
    let response = client.post(parsed)
        .bearer_auth(api_key_local.trim())
        .header(reqwest::header::ACCEPT, "application/json")
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(r#"{"key_type":"gyss"}"#)
        .send().await.map_err(|e| e.to_string())?;
    let status = response.status();
    if status.is_redirection() {
        return Err(format!("Refused server redirect (HTTP {status})"));
    }
    if let Some(length) = response.content_length() {
        if length as usize > MAX_BYTES { return Err("Refused: provisioning response is too large".into()); }
    }
    let bytes = response.bytes().await.map_err(|e| e.to_string())?;
    if bytes.len() > MAX_BYTES { return Err("Refused: provisioning response is too large".into()); }
    let data: serde_json::Value = serde_json::from_slice(&bytes)
        .map_err(|_| format!("Server returned non-JSON response (HTTP {status})"))?;
    if !data.get("ok").and_then(|v| v.as_bool()).unwrap_or(false) {
        return Err(data.get("error").and_then(|v| v.as_str())
            .unwrap_or("The site refused GYSS key provisioning").to_string());
    }
    data.get("api_key").and_then(|v| v.as_str()).filter(|v| !v.is_empty())
        .map(str::to_string).ok_or_else(|| "The site did not return the new GYSS key".to_string())
}

/// Read a UTF-8 file from disk. Used for profile and session JSON.
#[tauri::command]
fn read_file(path: String) -> Result<String, String> {
    let p = resolve_in_root(&path)?;
    std::fs::read_to_string(&p).map_err(|e| e.to_string())
}

/// Write a UTF-8 string to disk (creates parent dirs if needed).
#[tauri::command]
fn write_file(path: String, content: String) -> Result<(), String> {
    let p = resolve_in_root(&path)?;
    refuse_executable(&p)?;
    if let Some(parent) = p.parent() {
        std::fs::create_dir_all(parent).map_err(|e| e.to_string())?;
    }
    std::fs::write(&p, content).map_err(|e| e.to_string())
}

/// List JSON files in a directory (for profile/session pickers).
#[tauri::command]
fn list_dir(path: String) -> Result<Vec<String>, String> {
    let dir = resolve_in_root(&path)?;
    if !dir.exists() {
        return Ok(vec![]);
    }
    let entries = std::fs::read_dir(&dir).map_err(|e| e.to_string())?;
    let mut files = vec![];
    for entry in entries.flatten() {
        let p = entry.path();
        if p.extension().map(|e| e == "json").unwrap_or(false) {
            if let Some(s) = p.to_str() {
                files.push(s.to_string());
            }
        }
    }
    files.sort();
    Ok(files)
}

/// Download a URL's bytes and write them to a jailed path inside the shared root.
/// `write_file` is UTF-8-only; this is the binary-safe primitive the offline
/// library needs to store thumbnail files.
///
/// SECURITY: the destination goes through `resolve_in_root` (same jail as the
/// other fs commands), and only http/https URLs are accepted (no file://, data://
/// etc.). Native fetch is deliberate — it is NOT bound by the webview's CORS, so
/// it can pull static /uploads/ thumbnails that a JS fetch() would be blocked on.
/// A response is capped to guard against a hostile/oversized body.
///
/// SECAUDIT 054 item 3: the URL comes from the site's API payload, so a
/// tampered or hostile site could point this native (CORS-free) fetch at the
/// LAN, at a metadata service, or at anything else on the operator's network.
/// The fetch is therefore PINNED to the connected site: `site_url` is the
/// profile's site, the download host must match it exactly, literal private /
/// loopback / link-local addresses are refused, and redirects are not followed
/// (a redirect is how a same-host URL turns into a different-host fetch).
#[tauri::command]
async fn download_to(url: String, path: String, site_url: String) -> Result<(), String> {
    const MAX_BYTES: usize = 64 * 1024 * 1024; // 64 MiB — a thumb is tens of KB; this is a sanity bound.

    let target = reqwest::Url::parse(url.trim()).map_err(|_| "Refused: malformed download URL.".to_string())?;
    if target.scheme() != "http" && target.scheme() != "https" {
        return Err("Refused: only http(s) URLs may be downloaded.".into());
    }
    if target.username() != "" || target.password().is_some() {
        return Err("Refused: download URL carries credentials.".into());
    }
    let site = reqwest::Url::parse(site_url.trim()).map_err(|_| "Refused: no connected site to pin the download to.".to_string())?;
    let (Some(thost), Some(shost)) = (target.host_str(), site.host_str()) else {
        return Err("Refused: download URL has no host.".into());
    };
    if !thost.eq_ignore_ascii_case(shost) {
        return Err(format!("Refused: download host {thost} is not the connected site {shost}."));
    }
    if let Ok(ip) = thost.trim_matches(|c| c == '[' || c == ']').parse::<std::net::IpAddr>() {
        let private = match ip {
            std::net::IpAddr::V4(v4) => v4.is_private() || v4.is_loopback() || v4.is_link_local() || v4.is_unspecified() || v4.is_broadcast(),
            std::net::IpAddr::V6(v6) => v6.is_loopback() || v6.is_unspecified() || (v6.segments()[0] & 0xfe00) == 0xfc00 || (v6.segments()[0] & 0xffc0) == 0xfe80,
        };
        if private {
            return Err("Refused: download URL points at a private or local address.".into());
        }
    }
    // Resolve + jail the destination BEFORE spending a network round-trip.
    let dest = resolve_in_root(&path)?;
    refuse_executable(&dest)?;

    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .timeout(std::time::Duration::from_secs(60))
        .build()
        .map_err(|e| e.to_string())?;
    let resp = client.get(target).send().await.map_err(|e| e.to_string())?;
    if resp.status().is_redirection() {
        return Err("Refused: download redirected away from the connected site.".into());
    }
    if !resp.status().is_success() {
        return Err(format!("Download failed: HTTP {}", resp.status()));
    }
    if let Some(len) = resp.content_length() {
        if len as usize > MAX_BYTES {
            return Err(format!("Refused: response too large ({len} bytes)."));
        }
    }
    let bytes = resp.bytes().await.map_err(|e| e.to_string())?;
    if bytes.len() > MAX_BYTES {
        return Err(format!("Refused: response too large ({} bytes).", bytes.len()));
    }

    if let Some(parent) = dest.parent() {
        std::fs::create_dir_all(parent).map_err(|e| e.to_string())?;
    }
    std::fs::write(&dest, &bytes[..]).map_err(|e| e.to_string())
}

/// Delete a file inside the jailed shared root — e.g. an orphaned thumbnail whose
/// image was pruned from the library. A missing file is a no-op, not an error
/// (idempotent prune).
#[tauri::command]
fn delete_file(path: String) -> Result<(), String> {
    let p = resolve_in_root(&path)?;
    refuse_executable(&p)?;
    match std::fs::remove_file(&p) {
        Ok(()) => Ok(()),
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(()),
        Err(e) => Err(e.to_string()),
    }
}

// ── Shared SQLite catalog ────────────────────────────────────────────────────
// The same …/shared_library/<site_key>/db/catalog.sqlite that COLD SNAP / SYBU
// read via snap_library.py. `catalog_sync` mirrors GYSS's freshly-pulled vocab
// (categories/albums/tags/titles/site_mode) into it; `catalog_read` reads it
// back. Both go through the same jail.

/// Pull [{name, description?}, …] rows out of a payload array, dropping empties.
/// Mirrors snap_library.sync_from_sybu_data's `if c.get("name")` filter.
fn named_rows(payload: &serde_json::Value, key: &str) -> Vec<(String, String)> {
    let mut out = vec![];
    if let Some(arr) = payload.get(key).and_then(|v| v.as_array()) {
        for it in arr {
            let name = it.get("name").and_then(|v| v.as_str()).unwrap_or_default().to_string();
            if name.is_empty() {
                continue;
            }
            let desc = it
                .get("description")
                .and_then(|v| v.as_str())
                .unwrap_or_default()
                .to_string();
            out.push((name, desc));
        }
    }
    out
}

/// Pull scalar string rows out of a payload array, dropping blanks (matches the
/// `if str(t).strip()` filter for tags/titles).
fn scalar_rows(payload: &serde_json::Value, key: &str) -> Vec<String> {
    let mut out = vec![];
    if let Some(arr) = payload.get(key).and_then(|v| v.as_array()) {
        for it in arr {
            let s = it.as_str().unwrap_or_default().trim().to_string();
            if !s.is_empty() {
                out.push(s);
            }
        }
    }
    out
}

/// Wholesale-replace this site's cached catalog inside ONE transaction — exactly
/// like snap_library.sync_from_sybu_data. `path` is the absolute catalog.sqlite
/// path (jailed). `payload` carries site_url / site_mode / categories / albums /
/// tags / titles.
#[tauri::command]
fn catalog_sync(path: String, payload: serde_json::Value) -> Result<serde_json::Value, String> {
    let p = resolve_in_root(&path)?;
    if let Some(parent) = p.parent() {
        std::fs::create_dir_all(parent).map_err(|e| e.to_string())?;
    }
    let mut conn = rusqlite::Connection::open(&p).map_err(|e| e.to_string())?;
    conn.execute_batch(CATALOG_SCHEMA).map_err(|e| e.to_string())?;

    let site_url = payload.get("site_url").and_then(|v| v.as_str()).unwrap_or_default().to_string();
    let site_mode = payload
        .get("site_mode")
        .and_then(|v| v.as_str())
        .unwrap_or_default()
        .trim()
        .to_lowercase();
    let cats = named_rows(&payload, "categories");
    let albums = named_rows(&payload, "albums");
    let tags = scalar_rows(&payload, "tags");
    let titles = scalar_rows(&payload, "titles");

    let tx = conn.transaction().map_err(|e| e.to_string())?;
    {
        tx.execute("DELETE FROM categories", []).map_err(|e| e.to_string())?;
        tx.execute("DELETE FROM albums", []).map_err(|e| e.to_string())?;
        tx.execute("DELETE FROM tags", []).map_err(|e| e.to_string())?;
        tx.execute("DELETE FROM titles", []).map_err(|e| e.to_string())?;
        {
            let mut st = tx
                .prepare("INSERT OR REPLACE INTO categories(name, description) VALUES (?1, ?2)")
                .map_err(|e| e.to_string())?;
            for (n, d) in &cats {
                st.execute(rusqlite::params![n, d]).map_err(|e| e.to_string())?;
            }
        }
        {
            let mut st = tx
                .prepare("INSERT OR REPLACE INTO albums(name, description) VALUES (?1, ?2)")
                .map_err(|e| e.to_string())?;
            for (n, d) in &albums {
                st.execute(rusqlite::params![n, d]).map_err(|e| e.to_string())?;
            }
        }
        {
            let mut st = tx
                .prepare("INSERT OR REPLACE INTO tags(tag) VALUES (?1)")
                .map_err(|e| e.to_string())?;
            for t in &tags {
                st.execute(rusqlite::params![t]).map_err(|e| e.to_string())?;
            }
        }
        {
            let mut st = tx
                .prepare("INSERT OR REPLACE INTO titles(title) VALUES (?1)")
                .map_err(|e| e.to_string())?;
            for t in &titles {
                st.execute(rusqlite::params![t]).map_err(|e| e.to_string())?;
            }
        }
        tx.execute(
            "INSERT OR REPLACE INTO meta(key, val) VALUES ('site_url', ?1)",
            rusqlite::params![site_url],
        )
        .map_err(|e| e.to_string())?;
        if !site_mode.is_empty() {
            tx.execute(
                "INSERT OR REPLACE INTO meta(key, val) VALUES ('site_mode', ?1)",
                rusqlite::params![site_mode],
            )
            .map_err(|e| e.to_string())?;
        }
        // Local-time "%Y-%m-%d %H:%M:%S" — matches snap_library's time.strftime.
        tx.execute(
            "INSERT OR REPLACE INTO meta(key, val) VALUES ('synced_at', strftime('%Y-%m-%d %H:%M:%S','now','localtime'))",
            [],
        )
        .map_err(|e| e.to_string())?;
    }
    tx.commit().map_err(|e| e.to_string())?;

    Ok(serde_json::json!({
        "categories": cats.len(),
        "albums": albums.len(),
        "tags": tags.len(),
        "titles": titles.len(),
        "site_mode": site_mode,
    }))
}

fn read_col(conn: &rusqlite::Connection, sql: &str) -> Result<Vec<String>, String> {
    let mut st = conn.prepare(sql).map_err(|e| e.to_string())?;
    let rows = st
        .query_map([], |r| r.get::<_, String>(0))
        .map_err(|e| e.to_string())?;
    let mut out = vec![];
    for r in rows {
        out.push(r.map_err(|e| e.to_string())?);
    }
    Ok(out)
}

fn read_meta(conn: &rusqlite::Connection, key: &str) -> Result<String, String> {
    match conn.query_row(
        "SELECT val FROM meta WHERE key = ?1",
        rusqlite::params![key],
        |r| r.get::<_, String>(0),
    ) {
        Ok(v) => Ok(v),
        Err(rusqlite::Error::QueryReturnedNoRows) => Ok(String::new()),
        Err(e) => Err(e.to_string()),
    }
}

/// Read the shared catalog for a site: {categories, albums, tags, titles,
/// site_mode, synced_at}. Empty lists when no catalog exists yet.
#[tauri::command]
fn catalog_read(path: String) -> Result<serde_json::Value, String> {
    let p = resolve_in_root(&path)?;
    if !p.is_file() {
        return Ok(serde_json::json!({
            "categories": [], "albums": [], "tags": [], "titles": [],
            "site_mode": "", "synced_at": ""
        }));
    }
    let conn = rusqlite::Connection::open(&p).map_err(|e| e.to_string())?;
    conn.execute_batch(CATALOG_SCHEMA).map_err(|e| e.to_string())?;
    let categories = read_col(&conn, "SELECT name FROM categories ORDER BY name COLLATE NOCASE")?;
    let albums = read_col(&conn, "SELECT name FROM albums ORDER BY name COLLATE NOCASE")?;
    let tags = read_col(&conn, "SELECT tag FROM tags ORDER BY tag COLLATE NOCASE")?;
    let titles = read_col(&conn, "SELECT title FROM titles ORDER BY title COLLATE NOCASE")?;
    let site_mode = read_meta(&conn, "site_mode")?;
    let synced_at = read_meta(&conn, "synced_at")?;
    Ok(serde_json::json!({
        "categories": categories,
        "albums": albums,
        "tags": tags,
        "titles": titles,
        "site_mode": site_mode,
        "synced_at": synced_at,
    }))
}

/// Merge authoritative CMS enrichment rows into the shared SQLite mirror.
/// A locally dirty row whose base revision is older is returned as a collision.
#[tauri::command]
fn enrichment_cache_merge(path: String, records: Vec<serde_json::Value>) -> Result<serde_json::Value, String> {
    let p = resolve_in_root(&path)?;
    if let Some(parent) = p.parent() { std::fs::create_dir_all(parent).map_err(|e| e.to_string())?; }
    let mut conn = rusqlite::Connection::open(&p).map_err(|e| e.to_string())?;
    conn.execute_batch(CATALOG_SCHEMA).map_err(|e| e.to_string())?;
    let tx = conn.transaction().map_err(|e| e.to_string())?;
    let mut updated = 0usize;
    let mut collisions: Vec<serde_json::Value> = vec![];
    for record in records {
        let key = record.get("cache_key").and_then(|v| v.as_str()).unwrap_or_default();
        if key.len() != 64 { continue; }
        let local: Option<(i64,i64)> = tx.query_row(
            "SELECT dirty,base_revision FROM enrichment_cache WHERE cache_key=?1",
            rusqlite::params![key], |row| Ok((row.get(0)?, row.get(1)?)))
            .optional().map_err(|e| e.to_string())?;
        let remote_revision = record.get("revision").and_then(|v| v.as_i64()).unwrap_or(1);
        if let Some((dirty, base)) = local {
            if dirty != 0 && remote_revision > base {
                collisions.push(serde_json::json!({"cache_key":key,"remote":record}));
                continue;
            }
        }
        tx.execute("INSERT OR REPLACE INTO enrichment_cache
          (cache_key,image_sha256,domain,model,prompt_sha256,prompt_version,bundle_json,raw_response,
           accepted_json,revision,base_revision,generated_at,expires_at,modified_at,source,dirty)
          VALUES (?1,?2,?3,?4,?5,?6,?7,?8,?9,?10,?10,?11,?12,?13,'cms',0)",
          rusqlite::params![key,
            record.get("image_sha256").and_then(|v| v.as_str()).unwrap_or_default(),
            record.get("domain").and_then(|v| v.as_str()).unwrap_or_default(),
            record.get("model").and_then(|v| v.as_str()).unwrap_or_default(),
            record.get("prompt_sha256").and_then(|v| v.as_str()).unwrap_or_default(),
            record.get("prompt_version").and_then(|v| v.as_str()).unwrap_or("1"),
            serde_json::to_string(record.get("bundle").unwrap_or(&serde_json::json!({}))).map_err(|e| e.to_string())?,
            record.get("raw_response").and_then(|v| v.as_str()).unwrap_or_default(),
            serde_json::to_string(record.get("accepted").unwrap_or(&serde_json::json!({}))).map_err(|e| e.to_string())?,
            remote_revision,
            record.get("generated_at").and_then(|v| v.as_i64()).unwrap_or(0),
            record.get("expires_at").and_then(|v| v.as_i64()).unwrap_or(0),
            record.get("modified_at").and_then(|v| v.as_i64()).unwrap_or(0),
          ]).map_err(|e| e.to_string())?;
        updated += 1;
    }
    tx.commit().map_err(|e| e.to_string())?;
    Ok(serde_json::json!({"updated":updated,"collisions":collisions}))
}

// ── First-run migration (off %APPDATA%\GetYourShitSorted) ─────────────────────

/// snap_home.site_key() for an already-hostname-ish folder name: lowercase;
/// [^a-z0-9.-] -> '-'; strip leading/trailing '.-'; collapse repeated '-'.
fn site_key_from_host(name: &str) -> Option<String> {
    let sanitized: String = name
        .trim()
        .to_lowercase()
        .chars()
        .map(|c| {
            if c.is_ascii_lowercase() || c.is_ascii_digit() || c == '.' || c == '-' {
                c
            } else {
                '-'
            }
        })
        .collect();
    let stripped = sanitized.trim_matches(|c| c == '.' || c == '-');
    let mut out = String::new();
    let mut prev_dash = false;
    for c in stripped.chars() {
        if c == '-' {
            if !prev_dash {
                out.push(c);
            }
            prev_dash = true;
        } else {
            out.push(c);
            prev_dash = false;
        }
    }
    if out.is_empty() {
        None
    } else {
        Some(out)
    }
}

fn dir_has_entries(p: &Path) -> bool {
    std::fs::read_dir(p).map(|mut it| it.next().is_some()).unwrap_or(false)
}

fn copy_dir_all(src: &Path, dst: &Path) -> std::io::Result<()> {
    std::fs::create_dir_all(dst)?;
    for entry in std::fs::read_dir(src)? {
        let entry = entry?;
        let ft = entry.file_type()?;
        let from = entry.path();
        let to = dst.join(entry.file_name());
        if ft.is_dir() {
            copy_dir_all(&from, &to)?;
        } else if ft.is_file() {
            std::fs::copy(&from, &to)?;
        }
    }
    Ok(())
}

/// Copy old -> new only when new is absent/empty (never clobber). Best-effort.
fn adopt_tree(old: &Path, new: &Path) {
    if !old.is_dir() || !dir_has_entries(old) {
        return;
    }
    if new.is_dir() && dir_has_entries(new) {
        return;
    }
    let _ = copy_dir_all(old, new);
}

/// Adopt the legacy %APPDATA%\GetYourShitSorted store into the shared root on
/// first run. Copies (does not delete) so a downgrade still finds the originals.
/// Never fatal.
fn migrate_legacy(app: &tauri::AppHandle) {
    let old_base = match app.path().app_data_dir() {
        Ok(d) => d.join("GetYourShitSorted"),
        Err(_) => return,
    };
    if !old_base.is_dir() {
        return;
    }
    let root = shared_root();

    // library/<host> -> shared_library/<site_key> (per folder; no clobber).
    let old_lib = old_base.join("library");
    if old_lib.is_dir() {
        let new_lib = root.join("shared_library");
        if let Ok(entries) = std::fs::read_dir(&old_lib) {
            for e in entries.flatten() {
                if !e.file_type().map(|t| t.is_dir()).unwrap_or(false) {
                    continue;
                }
                let name = e.file_name().to_string_lossy().to_string();
                let key = match site_key_from_host(&name) {
                    Some(k) => k,
                    None => continue,
                };
                let dst = new_lib.join(&key);
                if dst.is_dir() && dir_has_entries(&dst) {
                    continue; // already populated — don't clobber
                }
                let _ = copy_dir_all(&e.path(), &dst);
            }
        }
    }

    // profiles + sessions -> config_files/gyss/{profiles,sessions}.
    let cfg = root.join("config_files").join("gyss");
    adopt_tree(&old_base.join("profiles"), &cfg.join("profiles"));
    adopt_tree(&old_base.join("sessions"), &cfg.join("sessions"));
}

#[cfg(test)]
mod site_folder_tests {
    use super::{is_site_api, site_api_path};

    fn url(address: &str) -> reqwest::Url { reqwest::Url::parse(address).unwrap() }

    #[test]
    fn a_site_in_a_folder_keeps_its_folder() {
        for (site, path) in [
            ("https://shared.example", "/api.php"),
            ("https://shared.example/", "/api.php"),
            ("https://shared.example/alice", "/alice/api.php"),
            ("https://shared.example/alice/", "/alice/api.php"),
            ("https://shared.example/Alice/blog/index.php", "/Alice/blog/api.php"),
            ("https://shared.example/index.php", "/api.php"),
        ] {
            assert_eq!(site_api_path(&url(site)), path, "{site}");
        }
    }

    #[test]
    fn only_a_sites_api_is_reached() {
        for good in ["https://a.example/api.php?route=gyss/ping", "https://a.example/alice/api.php?route=gyss/ping"] {
            assert!(is_site_api(&url(good)), "{good}");
        }
        for bad in ["https://a.example/", "https://a.example/other.php", "https://a.example/alice/xapi.php",
                    "https://a.example/api.php/more", "https://a.example/api.php/../other.php", "https://a.example/x?y=/api.php"] {
            assert!(!is_site_api(&url(bad)), "{bad}");
        }
    }
}

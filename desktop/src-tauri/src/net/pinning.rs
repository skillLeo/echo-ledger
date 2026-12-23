//! TLS for the EchoLedger server: normal WebPKI chain + hostname validation, then an SPKI SHA-256 pin check
//! against the pin set handed out at pairing (current + backup). docs/research/desktop-tauri.md §8.3.
//! Third-party STT WebSockets use plain WebPKI (no pin).

use std::sync::Arc;

use base64::Engine;
use rustls::client::WebPkiServerVerifier;
use rustls::client::danger::{HandshakeSignatureValid, ServerCertVerified, ServerCertVerifier};
use rustls::pki_types::{CertificateDer, ServerName, UnixTime};
use rustls::{CertificateError, DigitallySignedStruct, Error as TlsError, RootCertStore, SignatureScheme};

/// The pins to keep once the server answered (`pins` in its config or its sign-in answer, read over the pinned
/// connection) (pure): an empty list ends pinning (the server stopped pinning, as before a move behind a CDN), a list
/// with a readable pin replaces `current` (a rotation), and a list with no readable pin keeps `current`, as does an
/// answer with no list at all (absent or null). The same rule as the phone's (`Pins.fromServer`).
pub fn follow_server(current: &[String], server: Option<&[String]>) -> Vec<String> {
    match server {
        Some(server) if server.is_empty() || !parse_pins(server).is_empty() => server.to_vec(),
        _ => current.to_vec(),
    }
}

/// Parses pins of the form `sha256/<base64>` (or bare base64) into 32-byte digests; invalid entries are skipped.
pub fn parse_pins(pins: &[String]) -> Vec<[u8; 32]> {
    pins.iter()
        .filter_map(|p| {
            let b64 = p.trim().strip_prefix("sha256/").unwrap_or(p.trim());
            let bytes = base64::engine::general_purpose::STANDARD.decode(b64).ok()?;
            bytes.try_into().ok()
        })
        .collect()
}

pub fn spki_sha256(der: &CertificateDer<'_>) -> Option<[u8; 32]> {
    let cert = webpki::EndEntityCert::try_from(der).ok()?;
    ring::digest::digest(&ring::digest::SHA256, cert.subject_public_key_info().as_ref()).as_ref().try_into().ok()
}

#[derive(Debug)]
pub struct SpkiPinVerifier {
    inner: Arc<WebPkiServerVerifier>,
    pins: Vec<[u8; 32]>,
}

impl ServerCertVerifier for SpkiPinVerifier {
    fn verify_server_cert(
        &self,
        end_entity: &CertificateDer<'_>,
        intermediates: &[CertificateDer<'_>],
        server_name: &ServerName<'_>,
        ocsp: &[u8],
        now: UnixTime,
    ) -> Result<ServerCertVerified, TlsError> {
        // Chain, hostname and expiry first; the pin is an additional constraint, never a replacement.
        self.inner.verify_server_cert(end_entity, intermediates, server_name, ocsp, now)?;
        let pinned = std::iter::once(end_entity).chain(intermediates.iter()).filter_map(spki_sha256).any(|h| self.pins.contains(&h));
        if pinned { Ok(ServerCertVerified::assertion()) } else { Err(TlsError::InvalidCertificate(CertificateError::ApplicationVerificationFailure)) }
    }

    fn verify_tls12_signature(&self, m: &[u8], c: &CertificateDer<'_>, d: &DigitallySignedStruct) -> Result<HandshakeSignatureValid, TlsError> {
        self.inner.verify_tls12_signature(m, c, d)
    }

    fn verify_tls13_signature(&self, m: &[u8], c: &CertificateDer<'_>, d: &DigitallySignedStruct) -> Result<HandshakeSignatureValid, TlsError> {
        self.inner.verify_tls13_signature(m, c, d)
    }

    fn supported_verify_schemes(&self) -> Vec<SignatureScheme> {
        self.inner.supported_verify_schemes()
    }
}

fn roots() -> Arc<RootCertStore> {
    Arc::new(RootCertStore { roots: webpki_roots::TLS_SERVER_ROOTS.to_vec() })
}

/// Shown when a pin set is configured but none of its entries is a usable SHA-256 digest.
pub const INVALID_PINS: &str = "The certificate pins from the server are invalid. Sign in on this computer again.";

/// rustls config for the EchoLedger server. With no pins configured it falls back to WebPKI only; a configured
/// pin set that yields no usable pin is refused (fail closed, A6.DR3) instead of silently turning pinning off.
pub fn server_tls_config(pins: &[String]) -> Result<rustls::ClientConfig, String> {
    let parsed = parse_pins(pins);
    if parsed.is_empty() && !pins.is_empty() {
        return Err(INVALID_PINS.to_string());
    }
    let mut config = if parsed.is_empty() {
        rustls::ClientConfig::builder().with_root_certificates(roots()).with_no_client_auth()
    } else {
        let inner = WebPkiServerVerifier::builder(roots()).build().map_err(|e| e.to_string())?;
        rustls::ClientConfig::builder()
            .dangerous()
            .with_custom_certificate_verifier(Arc::new(SpkiPinVerifier { inner, pins: parsed }))
            .with_no_client_auth()
    };
    config.alpn_protocols = vec![b"h2".to_vec(), b"http/1.1".to_vec()];
    Ok(config)
}

/// Shown when the Live Assist relay cannot be reached with its pinned key (none known, unusable, or not matching),
/// through `words::named` (`assist::session::end_sentence`).
pub const RELAY_INSECURE: &str = "Call Assistant could not make a secure connection.";

/// rustls config for the Live Assist relay (docs/API_ASSIST.md "Connecting"): WebPKI chain and hostname, then its
/// public key must be one of the pins of the device security list (the relay's key and a backup), like the server's.
/// Unlike the server's, no pins means no connection: the relay is never reached without them. HTTP/1.1 only, for the
/// WebSocket upgrade.
pub fn relay_tls_config(pins: &[String]) -> Result<rustls::ClientConfig, String> {
    relay_tls_config_with_roots(pins, roots())
}

fn relay_tls_config_with_roots(pins: &[String], roots: Arc<RootCertStore>) -> Result<rustls::ClientConfig, String> {
    let verifier = relay_verifier(pins, roots)?;
    let mut config = rustls::ClientConfig::builder().dangerous().with_custom_certificate_verifier(Arc::new(verifier)).with_no_client_auth();
    config.alpn_protocols = vec![b"http/1.1".to_vec()];
    Ok(config)
}

/// The relay's verifier: a pin set with at least one usable pin, or no connection.
pub(crate) fn relay_verifier(pins: &[String], roots: Arc<RootCertStore>) -> Result<SpkiPinVerifier, String> {
    let parsed = parse_pins(pins);
    if parsed.is_empty() {
        return Err(RELAY_INSECURE.to_string());
    }
    let inner = WebPkiServerVerifier::builder(roots).build().map_err(|_| RELAY_INSECURE.to_string())?;
    Ok(SpkiPinVerifier { inner, pins: parsed })
}

/// WebPKI-only config for third-party WebSockets (AssemblyAI / ElevenLabs).
pub fn public_tls_config() -> Arc<rustls::ClientConfig> {
    Arc::new(rustls::ClientConfig::builder().with_root_certificates(roots()).with_no_client_auth())
}

/// True for plain-HTTP local development servers, where TLS/pinning cannot apply. The URL is parsed (WHATWG rules,
/// `url` crate via `reqwest::Url`) and only the exact loopback hosts `localhost`, `127.0.0.1` and `[::1]` qualify,
/// on any port and without userinfo: `http://localhost.attacker.example` or `http://localhost@attacker.example`
/// are remote hosts (A6.DR2).
pub fn is_local_dev(base_url: &str) -> bool {
    let Ok(url) = reqwest::Url::parse(base_url.trim()) else { return false };
    url.scheme() == "http"
        && url.username().is_empty()
        && url.password().is_none()
        && matches!(url.host_str(), Some("localhost" | "127.0.0.1" | "[::1]"))
}

/// The header every request carries: this app's version, which the server keeps as the device's app version.
pub const APP_VERSION_HEADER: &str = "X-App-Version";

/// The headers on every request to the server (pure): `X-App-Version` with this build's version.
pub fn app_headers() -> reqwest::header::HeaderMap {
    let mut headers = reqwest::header::HeaderMap::new();
    headers.insert(APP_VERSION_HEADER, reqwest::header::HeaderValue::from_static(env!("CARGO_PKG_VERSION")));
    headers
}

pub fn build_http_client(base_url: &str, pins: &[String]) -> Result<reqwest::Client, String> {
    let builder = reqwest::Client::builder()
        .default_headers(app_headers())
        .connect_timeout(std::time::Duration::from_secs(10))
        .timeout(std::time::Duration::from_secs(120))
        .user_agent(concat!("EchoLedger-Desktop/", env!("CARGO_PKG_VERSION")));
    finish_http_client(builder, base_url, pins)
}

/// How long a Live Assist stream may be silent (the server sends keep-alives while it holds a question).
pub const LIVE_IDLE: std::time::Duration = std::time::Duration::from_secs(45);

/// The client for Live Assist's HTTP-mode streams (contract 1.9.0-q): the same pinning, but no total timeout (a
/// stream lasts up to 60 s and ends on its own; only silence for [`LIVE_IDLE`] cuts it) and no redirects, so what a
/// meeting said is never re-sent to an address the server did not name.
pub fn build_live_client(base_url: &str, pins: &[String]) -> Result<reqwest::Client, String> {
    let builder = reqwest::Client::builder()
        .connect_timeout(std::time::Duration::from_secs(10))
        .read_timeout(LIVE_IDLE)
        .redirect(reqwest::redirect::Policy::none())
        .default_headers(app_headers())
        .user_agent(concat!("EchoLedger-Desktop/", env!("CARGO_PKG_VERSION")));
    finish_http_client(builder, base_url, pins)
}

fn finish_http_client(builder: reqwest::ClientBuilder, base_url: &str, pins: &[String]) -> Result<reqwest::Client, String> {
    let builder = if is_local_dev(base_url) {
        builder
    } else {
        builder.https_only(true).tls_backend_preconfigured(server_tls_config(pins)?)
    };
    builder.build().map_err(|e| e.to_string())
}

#[cfg(test)]
mod tests;

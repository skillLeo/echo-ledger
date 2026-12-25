//! The way to a vendor: one fixed HTTPS host, the key in one header, no redirects, no proxy, and a limit on how much of
//! an answer is read. Drivers build a request with [`Http::post`], [`Http::post_json`], [`Http::get`] or
//! [`Http::delete`] (the key is on it already) and hand it to [`Http::json`] or [`Http::send`].

use std::fmt;
use std::time::Duration;

use reqwest::header::{CONTENT_TYPE, HeaderMap, HeaderValue, RETRY_AFTER};
use reqwest::multipart::Part;
use reqwest::{Method, RequestBuilder, StatusCode};
use serde::de::DeserializeOwned;

use crate::error::{EngineError, SetupError};
use crate::key::Key;

/// The words of a 20-second clip with times are a few kilobytes. Nothing real comes near this.
pub const MAX_ANSWER_BYTES: usize = 2 * 1024 * 1024;

const CONNECT_TIMEOUT: Duration = Duration::from_secs(3);

/// Which header a vendor wants its key in.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Auth {
    /// Small letters.
    pub header: &'static str,
    /// What stands before the key (`"Bearer "`).
    pub prefix: &'static str,
}

/// Where the requests go. The vendor's own host always; another only in tests, and then only this machine.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Host {
    Vendor(&'static str),
    #[cfg(feature = "testing")]
    ThisMachine(u16),
}

/// One vendor's address, client and key.
#[derive(Clone)]
pub struct Http {
    client: reqwest::Client,
    base: String,
    header: &'static str,
    key: Option<HeaderValue>,
}

impl fmt::Debug for Http {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Http").field("base", &self.base).field("key", &"***").finish()
    }
}

/// A successful answer: its status (a vendor may say "still working" with 202) and its body.
pub struct Reply {
    pub status: u16,
    pub body: Vec<u8>,
}

impl fmt::Debug for Reply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Reply({}, {} bytes)", self.status, self.body.len())
    }
}

impl Reply {
    /// The body as JSON of the shape `T`; anything else is [`EngineError::BadAnswer`].
    pub fn json<T: DeserializeOwned>(&self) -> Result<T, EngineError> {
        serde_json::from_slice(&self.body).map_err(|_| EngineError::BadAnswer)
    }
}

impl Http {
    pub(crate) fn new(host: Host, auth: Auth, key: &Key) -> Result<Self, SetupError> {
        let _ = rustls::crypto::ring::default_provider().install_default();
        let (base, https_only) = match host {
            Host::Vendor(base) => (base.to_owned(), true),
            #[cfg(feature = "testing")]
            Host::ThisMachine(port) => (format!("http://127.0.0.1:{port}"), false),
        };
        let client = reqwest::Client::builder()
            .https_only(https_only)
            .redirect(reqwest::redirect::Policy::none())
            .no_proxy()
            .connect_timeout(CONNECT_TIMEOUT)
            .pool_idle_timeout(Duration::from_secs(90))
            .tcp_nodelay(true)
            .build()
            .map_err(|_| SetupError::Client)?;
        Ok(Http { client, base, header: auth.header, key: key.header(auth.prefix) })
    }

    pub(crate) fn has_key(&self) -> bool {
        self.key.is_some()
    }

    pub fn post(&self, path: &str) -> RequestBuilder {
        self.request(Method::POST, path)
    }

    /// A request with a JSON body.
    pub fn post_json(&self, path: &str, body: &serde_json::Value) -> RequestBuilder {
        self.post(path).header(CONTENT_TYPE, "application/json").body(body.to_string())
    }

    pub fn get(&self, path: &str) -> RequestBuilder {
        self.request(Method::GET, path)
    }

    pub fn delete(&self, path: &str) -> RequestBuilder {
        self.request(Method::DELETE, path)
    }

    fn request(&self, method: Method, path: &str) -> RequestBuilder {
        let request = self.client.request(method, format!("{}{path}", self.base));
        match &self.key {
            Some(key) => request.header(self.header, key.clone()),
            None => request,
        }
    }

    /// Sends a request and reads the answer, up to [`MAX_ANSWER_BYTES`]. A status that is no success is an error; its
    /// body is never read, since a vendor may repeat the request in it.
    pub async fn send(&self, request: RequestBuilder) -> Result<Reply, EngineError> {
        let mut response = request.send().await.map_err(|e| network_error(&e))?;
        let status = response.status();
        if !status.is_success() {
            return Err(status_error(status, response.headers()));
        }
        if response.content_length().is_some_and(|length| length > MAX_ANSWER_BYTES as u64) {
            return Err(EngineError::TooLarge);
        }
        let mut body = Vec::new();
        while let Some(bytes) = response.chunk().await.map_err(|e| network_error(&e))? {
            if body.len() + bytes.len() > MAX_ANSWER_BYTES {
                return Err(EngineError::TooLarge);
            }
            body.extend_from_slice(&bytes);
        }
        Ok(Reply { status: status.as_u16(), body })
    }

    /// [`Http::send`], and the answer as JSON of the shape `T`.
    pub async fn json<T: DeserializeOwned>(&self, request: RequestBuilder) -> Result<T, EngineError> {
        self.send(request).await?.json()
    }

    /// For the deletes ([`crate::copies`]): only the status counts.
    pub(crate) async fn status(&self, request: reqwest::Request) -> Option<StatusCode> {
        self.client.execute(request).await.ok().map(|response| response.status())
    }
}

fn network_error(error: &reqwest::Error) -> EngineError {
    if error.is_timeout() { EngineError::Timeout } else { EngineError::Network }
}

fn status_error(status: StatusCode, headers: &HeaderMap) -> EngineError {
    match status.as_u16() {
        401 | 403 => EngineError::Auth,
        413 => EngineError::TooLarge,
        429 => EngineError::RateLimited { retry_after: retry_after(headers) },
        other => EngineError::Refused(other),
    }
}

/// `Retry-After` in seconds. The form with a date is not read: the caller then waits as it likes.
fn retry_after(headers: &HeaderMap) -> Option<Duration> {
    let seconds: f64 = headers.get(RETRY_AFTER)?.to_str().ok()?.trim().parse().ok()?;
    Duration::try_from_secs_f64(seconds).ok()
}

/// The sound as a file in a multipart request: `file_part(clip.wav(), "audio/wav", "clip.wav")`.
pub fn file_part(sound: Vec<u8>, mime: &str, name: &'static str) -> Result<Part, EngineError> {
    Ok(typed(sound, mime)?.file_name(name))
}

/// JSON as a part of a multipart request.
pub fn json_part(json: &serde_json::Value) -> Result<Part, EngineError> {
    typed(json.to_string().into_bytes(), "application/json")
}

fn typed(bytes: Vec<u8>, mime: &str) -> Result<Part, EngineError> {
    // Only a content type that is none can fail here: a mistake in a driver, found by its first test.
    Part::bytes(bytes).mime_str(mime).map_err(|_| EngineError::Network)
}

/// An id a vendor gave us, before it goes into a path: letters, digits, `-` and `_` only.
pub fn path_id(id: &str) -> Result<&str, EngineError> {
    let safe = !id.is_empty() && id.len() <= 128 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_');
    if safe { Ok(id) } else { Err(EngineError::BadAnswer) }
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    #[test]
    fn the_wait_a_vendor_asks_for_is_read_in_seconds_only() {
        let wait = |value: &str| {
            let mut headers = HeaderMap::new();
            headers.insert(RETRY_AFTER, value.parse().unwrap());
            retry_after(&headers)
        };
        assert_eq!(wait("7"), Some(Duration::from_secs(7)));
        assert_eq!(wait(" 0.5 "), Some(Duration::from_millis(500)));
        for nonsense in ["Fri, 25 Dec 2026 10:00:00 GMT", "-1", "1e300", "NaN", "inf", ""] {
            assert_eq!(wait(nonsense), None, "{nonsense}");
        }
        assert_eq!(retry_after(&HeaderMap::new()), None);
    }

    #[test]
    fn an_id_from_a_vendor_cannot_change_the_path() {
        assert_eq!(path_id("84c32fc6-4fb5-4e7a_b656"), Ok("84c32fc6-4fb5-4e7a_b656"));
        for bad in ["", "../files", "a/b", "a?b", "a#b", "a%2fb", "ا", " a", &"a".repeat(129)] {
            assert_eq!(path_id(bad), Err(EngineError::BadAnswer), "{bad}");
        }
    }

    #[test]
    fn requests_go_to_the_fixed_host_with_the_key_in_its_header() {
        let auth = Auth { header: "authorization", prefix: "Bearer " };
        let http = Http::new(Host::Vendor("https://vendor.example"), auth, &Key::new("test-key-aaaa")).unwrap();
        let request = http.post("/v1/x").build().unwrap();
        assert_eq!(request.url().as_str(), "https://vendor.example/v1/x");
        assert_eq!(request.headers()["authorization"], "Bearer test-key-aaaa");
        let with_body = http.post_json("/v1/y", &serde_json::json!({"a": 1})).build().unwrap();
        assert_eq!(with_body.headers()["content-type"], "application/json");
        assert_eq!(with_body.body().and_then(|body| body.as_bytes()), Some(&br#"{"a":1}"#[..]));
        let shown = format!("{http:?} {request:?}");
        assert!(!shown.contains("aaaa"), "{shown}");
        assert!(!Http::new(Host::Vendor("https://vendor.example"), auth, &Key::new("")).unwrap().has_key());
    }

    #[tokio::test]
    async fn a_vendor_is_never_called_without_tls() {
        let auth = Auth { header: "authorization", prefix: "" };
        let http = Http::new(Host::Vendor("http://127.0.0.1:9"), auth, &Key::new("k")).unwrap();
        assert_eq!(http.send(http.get("/")).await.unwrap_err(), EngineError::Network);
    }
}

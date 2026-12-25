//! The way to a vendor: one fixed HTTPS host, the key in one header, no redirects, no proxy, and a limit on how much of
//! an answer is read. Drivers build a request with [`Http::post`], [`Http::post_json`], [`Http::get`] or
//! [`Http::delete`] (the key is on it already) and hand it to [`Http::json`] or [`Http::send`].

use std::fmt;
use std::time::{Duration, SystemTime};

use reqwest::header::{CONTENT_TYPE, DATE, HeaderMap, HeaderName, HeaderValue, RETRY_AFTER};
use reqwest::multipart::Part;
use reqwest::{Method, RequestBuilder, StatusCode};
use serde::de::DeserializeOwned;

use crate::copies;
use crate::error::{EngineError, SetupError};
use crate::key::Key;

/// The words of a 20-second clip with times are a few kilobytes. Nothing real comes near this.
pub const MAX_ANSWER_BYTES: usize = 2 * 1024 * 1024;

/// How much of a larger answer is looked through for the id of a copy, and how much of it is kept at a time.
const MAX_READ_FOR_AN_ID: usize = 16 * 1024 * 1024;
const WINDOW: usize = 64 * 1024;

const CONNECT_TIMEOUT: Duration = Duration::from_secs(3);
/// How long the body of an answer may take once it has begun. The answer is ready by then.
const BODY_TIMEOUT: Duration = Duration::from_secs(20);
/// The longest wait that is believed when a vendor names one.
pub(crate) const LONGEST_WAIT: Duration = Duration::from_secs(5 * 60);
/// Refused before the sound was looked at: a bad key, no money, too large, too many. The vendor has nothing to keep.
const NOT_TAKEN: [u16; 5] = [401, 402, 403, 413, 429];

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
    /// What was read of it. It may have broken off: [`Reply::json`] says so, and only [`Reply::id`] reads it anyway.
    pub body: Vec<u8>,
    /// The end of an answer that was too large to keep.
    end: Vec<u8>,
    broken: Option<EngineError>,
}

impl fmt::Debug for Reply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Reply({}, {} bytes)", self.status, self.body.len())
    }
}

impl Reply {
    /// The body as JSON of the shape `T`; anything else is [`EngineError::BadAnswer`]. An answer that broke off or is
    /// over [`MAX_ANSWER_BYTES`] is the error of that, also when what was read of it looks whole.
    pub fn json<T: DeserializeOwned>(&self) -> Result<T, EngineError> {
        match self.broken {
            Some(error) => Err(error),
            None => serde_json::from_slice(&self.body).map_err(|_| EngineError::BadAnswer),
        }
    }

    /// The id a vendor gives in the field `name`, wherever it stands, to delete its copy ([`crate::copies`]). Ask for it
    /// before [`Reply::json`]: it is looked for in the plain body, so an answer that broke off or cannot be read still
    /// gives its copy up. A heard text cannot pass for it: the quotes in one are written `\"`.
    pub fn id(&self, name: &str) -> Option<String> {
        let name = format!("\"{name}\"");
        let id_in = |part: &Vec<u8>| {
            let id = String::from_utf8_lossy(part).split(&name).skip(1).find_map(|rest| {
                let value = rest.trim_start().strip_prefix(':')?.trim_start().strip_prefix('"')?;
                Some(value.split_once('"')?.0.to_owned())
            });
            id.filter(|id| !id.is_empty())
        };
        [&self.body, &self.end].into_iter().find_map(id_in)
    }
}

/// What came of a request of which only the status counts.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub(crate) enum Outcome {
    Status(u16),
    NotSent,
    /// It went out, and the vendor may have done it.
    AnswerLost,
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
        // Without its slash a path would go on with the host's name: `@other.example/x`. An empty address is refused when
        // the request is built.
        let address = if path.starts_with('/') { format!("{}{path}", self.base) } else { String::new() };
        let request = self.client.request(method, address);
        match &self.key {
            Some(key) => request.header(self.header, key.clone()),
            None => request,
        }
    }

    /// Sends a request and reads the answer, up to [`MAX_ANSWER_BYTES`]. A status that is no success is an error; its
    /// body is never read, since a vendor may repeat the request in it. An answer that began well and then broke off is
    /// no error yet: the id in it is worth having ([`Reply::id`]), and [`Reply::json`] tells the error.
    pub async fn send(&self, request: RequestBuilder) -> Result<Reply, EngineError> {
        let request = request.build().map_err(|e| network_error(&e))?;
        let carries = request.method() == Method::POST;
        if carries {
            copies::may_be_taken();
        }
        let response = self.client.execute(request).await;
        let not_taken = match &response {
            Ok(response) => NOT_TAKEN.contains(&response.status().as_u16()),
            Err(error) => error.is_connect(),
        };
        if carries && not_taken {
            copies::was_not_taken();
        }
        let mut response = response.map_err(|e| network_error(&e))?;
        let status = response.status();
        if !status.is_success() {
            return Err(status_error(status, response.headers()));
        }
        let (mut body, mut end) = (Vec::new(), Vec::new());
        let broken = tokio::time::timeout(BODY_TIMEOUT, read(&mut response, &mut body, &mut end)).await;
        let broken = match broken.unwrap_or(Err(EngineError::Timeout)) {
            // Also when it broke off later: asked again, it would be as large, and leave one more copy.
            _ if !end.is_empty() => Some(EngineError::TooLarge),
            read => read.err(),
        };
        Ok(Reply { status: status.as_u16(), body, end, broken })
    }

    /// [`Http::send`], and the answer as JSON of the shape `T`.
    pub async fn json<T: DeserializeOwned>(&self, request: RequestBuilder) -> Result<T, EngineError> {
        self.send(request).await?.json()
    }

    /// For the deletes ([`crate::copies`]): only the status counts.
    pub(crate) async fn status(&self, request: reqwest::Request) -> Outcome {
        match self.client.execute(request).await {
            Ok(response) => Outcome::Status(response.status().as_u16()),
            Err(error) if error.is_connect() => Outcome::NotSent,
            Err(_) => Outcome::AnswerLost,
        }
    }
}

/// Reads the body until its end or the limit. What was read is in `body` either way. When the vendor keeps a copy, the end
/// of an answer that is too large is still looked at, because its id may stand there: `end` is a small window over it.
async fn read(response: &mut reqwest::Response, body: &mut Vec<u8>, end: &mut Vec<u8>) -> Result<(), EngineError> {
    let most = if copies::is_counting() { MAX_READ_FOR_AN_ID } else { MAX_ANSWER_BYTES };
    let mut read = 0;
    while let Some(bytes) = response.chunk().await.map_err(|e| network_error(&e))? {
        read += bytes.len();
        if read > most {
            break;
        } else if read <= MAX_ANSWER_BYTES {
            body.extend_from_slice(&bytes);
        } else {
            if end.is_empty() {
                // The id may stand across the limit.
                end.extend_from_slice(&body[body.len().saturating_sub(WINDOW)..]);
            }
            end.extend_from_slice(&bytes);
            end.drain(..end.len().saturating_sub(WINDOW));
        }
    }
    if read > MAX_ANSWER_BYTES { Err(EngineError::TooLarge) } else { Ok(()) }
}

fn network_error(error: &reqwest::Error) -> EngineError {
    if error.is_timeout() { EngineError::Timeout } else { EngineError::Network }
}

fn status_error(status: StatusCode, headers: &HeaderMap) -> EngineError {
    match status.as_u16() {
        401 | 403 => EngineError::Auth,
        413 => EngineError::TooLarge,
        429 => EngineError::RateLimited { retry_after: retry_after(headers) },
        // Too much to do, says the vendor, and when to come again.
        503 if retry_after(headers).is_some() => EngineError::RateLimited { retry_after: retry_after(headers) },
        other => EngineError::Refused(other),
    }
}

/// `Retry-After` in seconds or as a date, at most [`LONGEST_WAIT`]. A date counts from the vendor's own clock when the answer
/// names its time. One that is over is no wait: the caller then waits as it likes.
fn retry_after(headers: &HeaderMap) -> Option<Duration> {
    let text = |name: HeaderName| headers.get(name)?.to_str().ok().map(str::trim);
    let date = |text: &str| httpdate::parse_http_date(text).ok();
    let value = text(RETRY_AFTER)?;
    let wait = match value.parse() {
        Ok(seconds) => Duration::try_from_secs_f64(seconds).ok()?,
        Err(_) => date(value)?.duration_since(text(DATE).and_then(date).unwrap_or_else(SystemTime::now)).ok()?,
    };
    Some(wait.min(LONGEST_WAIT))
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
    fn the_wait_a_vendor_asks_for_is_read_in_seconds() {
        let wait = |value: &str| {
            let mut headers = HeaderMap::new();
            headers.insert(RETRY_AFTER, value.parse().unwrap());
            retry_after(&headers)
        };
        assert_eq!(wait("7"), Some(Duration::from_secs(7)));
        assert_eq!(wait(" 0.5 "), Some(Duration::from_millis(500)));
        for long in ["300", "3600", "1e18"] {
            assert_eq!(wait(long), Some(Duration::from_secs(300)), "{long}: a clock cannot even count to the last one");
        }
        for nonsense in ["Fri, 25 Dec", "soon", "-1", "1e300", "NaN", "inf", ""] {
            assert_eq!(wait(nonsense), None, "{nonsense}");
        }
        assert_eq!(retry_after(&HeaderMap::new()), None);
    }

    #[test]
    fn and_as_a_date_by_the_vendors_own_clock() {
        let wait = |until: &str, now: Option<&str>| {
            let mut headers = HeaderMap::new();
            headers.insert(RETRY_AFTER, until.parse().unwrap());
            if let Some(now) = now {
                headers.insert(DATE, now.parse().unwrap());
            }
            retry_after(&headers)
        };
        // A clock that is years behind ours.
        let now = Some("Mon, 01 Jan 2024 10:00:00 GMT");
        assert_eq!(wait("Mon, 01 Jan 2024 10:00:40 GMT", now), Some(Duration::from_secs(40)));
        assert_eq!(wait("Mon, 01 Jan 2024 11:00:00 GMT", now), Some(LONGEST_WAIT));
        assert_eq!(wait("Mon, 01 Jan 2024 09:59:59 GMT", now), None, "over");
        assert_eq!(wait("Mon, 01 Jan 2024 10:00:40 GMT", None), None, "over by our clock");
        assert!(wait(&httpdate::fmt_http_date(SystemTime::now() + Duration::from_secs(60)), None).is_some_and(|wait| wait > Duration::from_secs(50)));
    }

    #[test]
    fn too_much_to_do_with_a_wait_is_a_busy_vendor() {
        let mut headers = HeaderMap::new();
        assert_eq!(status_error(StatusCode::SERVICE_UNAVAILABLE, &headers), EngineError::Refused(503));
        headers.insert(RETRY_AFTER, HeaderValue::from_static("7"));
        assert_eq!(status_error(StatusCode::SERVICE_UNAVAILABLE, &headers), EngineError::RateLimited { retry_after: Some(Duration::from_secs(7)) });
        assert_eq!(status_error(StatusCode::BAD_GATEWAY, &headers), EngineError::Refused(502));
    }

    #[test]
    fn an_id_from_a_vendor_cannot_change_the_path() {
        assert_eq!(path_id("84c32fc6-4fb5-4e7a_b656"), Ok("84c32fc6-4fb5-4e7a_b656"));
        for bad in ["", "../files", "a/b", "a?b", "a#b", "a%2fb", "ا", " a", &"a".repeat(129)] {
            assert_eq!(path_id(bad), Err(EngineError::BadAnswer), "{bad}");
        }
    }

    #[test]
    fn the_id_of_a_copy_is_found_in_whatever_was_read() {
        let id = |body: &str| Reply { status: 200, body: body.into(), end: vec![], broken: Some(EngineError::Network) }.id("jobId");
        assert_eq!(id(r#"{"data": {"jobId" : "66e3f2a1", "text": "سبع"#), Some("66e3f2a1".into()), "it broke off after the id");
        assert_eq!(id(r#"{"jobId": null, "job": {"jobId":"7"}}"#), Some("7".into()));
        for none in [
            r#"{"jobId": "66e3f2"#, // broke off inside the id: another one's, or nobody's
            r#"{"jobId": null}"#,
            r#"{"jobId": ""}"#,
            r#"{"jobId": 66}"#,
            r#"{"text": "the field \"jobId\": \"66\"", "words": ["jobId", "66"]}"#,
            r#"{"parentJobId": "66"}"#,
            "",
        ] {
            assert_eq!(id(none), None, "{none}");
        }
        let reply = Reply { status: 200, body: b"{}".into(), end: br#"ds": [], "jobId": "9"}"#.into(), broken: Some(EngineError::Network) };
        assert_eq!((reply.id("jobId"), reply.json::<serde_json::Value>()), (Some("9".into()), Err(EngineError::Network)));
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
    async fn a_path_cannot_change_the_host() {
        let auth = Auth { header: "authorization", prefix: "" };
        let http = Http::new(Host::Vendor("https://vendor.example"), auth, &Key::new("k")).unwrap();
        for path in ["@other.example/x", ".other.example/x", ":8443/x", "x", ""] {
            assert!(http.get(path).build().is_err() && http.delete(path).build().is_err(), "{path}");
            assert_eq!(http.send(http.post(path)).await.unwrap_err(), EngineError::Network, "{path}");
        }
        for path in ["/@other.example/x", "//other.example/x"] {
            assert_eq!(http.get(path).build().unwrap().url().host_str(), Some("vendor.example"), "{path}");
        }
    }

    #[tokio::test]
    async fn a_vendor_is_never_called_without_tls() {
        let auth = Auth { header: "authorization", prefix: "" };
        let http = Http::new(Host::Vendor("http://127.0.0.1:9"), auth, &Key::new("k")).unwrap();
        assert_eq!(http.send(http.get("/")).await.unwrap_err(), EngineError::Network);
    }
}

//! The one door to the web. It opens one address, written down here, and follows no redirect: no address of a question
//! or of a page is ever opened.

use std::fmt;
use std::future::Future;
use std::time::Duration;

use reqwest::header::{CONTENT_TYPE, HeaderValue};

const ADDRESS: &str = "https://api.anthropic.com/v1/messages";
const VERSION: &str = "2026-10-21";
/// The pages a search finds come back with the answer. More than this is no answer.
const MOST_BYTES: usize = 4 * 1024 * 1024;

/// What the company answered, whatever it is.
#[derive(Clone, PartialEq, Eq)]
pub struct Reply {
    pub status: u16,
    pub body: Vec<u8>,
}

/// Without the body: it holds words of pages.
impl fmt::Debug for Reply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Reply").field("status", &self.status).field("bytes", &self.body.len()).finish()
    }
}

/// No connection, or it broke. It says no more than that: an error text can hold what was sent.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct NoConnection;

/// Sends one request and gives back the answer. The real one is [`Company`]; the tests have their own.
pub trait Door: Send + Sync {
    fn ask(&self, body: String) -> impl Future<Output = Result<Reply, NoConnection>> + Send;
}

/// Anthropic's Messages API with Madad's own key.
pub struct Company {
    http: reqwest::Client,
    key: HeaderValue,
    address: String,
}

impl fmt::Debug for Company {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("Company")
    }
}

impl Company {
    /// None when the key cannot be a header, or this computer has no secure connection to offer.
    pub fn new(key: &str) -> Option<Company> {
        Self::at(key, ADDRESS.to_owned(), true)
    }

    /// The same at another address: only for the tests of whoever uses it.
    #[doc(hidden)]
    pub fn at(key: &str, address: String, https_only: bool) -> Option<Company> {
        let mut key = HeaderValue::from_str(key.trim()).ok().filter(|k| !k.is_empty())?;
        key.set_sensitive(true);
        // Fails when the program has chosen one before: then that one is used.
        let _ = rustls::crypto::ring::default_provider().install_default();
        let http = reqwest::Client::builder()
            .https_only(https_only)
            .redirect(reqwest::redirect::Policy::none())
            .no_proxy()
            .connect_timeout(Duration::from_secs(3))
            .timeout(crate::LIMIT)
            .pool_idle_timeout(Duration::from_secs(90))
            .tcp_nodelay(true)
            .build()
            .ok()?;
        Some(Company { http, key, address })
    }
}

impl Door for Company {
    async fn ask(&self, body: String) -> Result<Reply, NoConnection> {
        let request = self
            .http
            .post(&self.address)
            .header("x-api-key", self.key.clone())
            .header("anthropic-version", VERSION)
            .header(CONTENT_TYPE, "application/json")
            .body(body);
        let mut response = request.send().await.map_err(|_| NoConnection)?;
        let status = response.status().as_u16();
        let mut body = Vec::new();
        while let Some(part) = response.chunk().await.map_err(|_| NoConnection)? {
            if body.len() + part.len() > MOST_BYTES {
                return Err(NoConnection);
            }
            body.extend_from_slice(&part);
        }
        Ok(Reply { status, body })
    }
}

#[cfg(test)]
#[path = "../tests/support/company_tests.rs"]
mod tests;

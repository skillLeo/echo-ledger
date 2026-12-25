//! A vendor's key. It goes into one header, marked as sensitive, and nowhere else: there is no way to read it back.

use std::fmt;
use std::sync::Arc;

use reqwest::header::HeaderValue;

/// A vendor's API key, in memory only.
#[derive(Clone)]
pub struct Key(Arc<str>);

impl Key {
    /// Spaces and a line end around the key (a pasted key often has them) are left out.
    pub fn new(key: &str) -> Self {
        Key(key.trim().into())
    }

    /// `prefix` and the key as a header value; `None` for an empty key or one that cannot stand in a header.
    pub(crate) fn header(&self, prefix: &str) -> Option<HeaderValue> {
        if self.0.is_empty() {
            return None;
        }
        let mut value = HeaderValue::from_str(&format!("{prefix}{}", self.0)).ok()?;
        value.set_sensitive(true);
        Some(value)
    }
}

impl fmt::Debug for Key {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("***")
    }
}

#[cfg(test)]
#[allow(clippy::unwrap_used)]
mod tests {
    use super::*;

    #[test]
    fn a_key_shows_only_in_its_header() {
        let key = Key::new(" test-key-aaaa\n");
        assert_eq!(format!("{key:?}"), "***");
        let header = key.header("Bearer ").unwrap();
        assert_eq!(header.to_str().unwrap(), "Bearer test-key-aaaa");
        assert!(!format!("{header:?}").contains("aaaa"), "the HTTP client's own texts leave it out too");
        assert!(Key::new(" ").header("").is_none());
        assert!(Key::new("two\nlines").header("").is_none());
    }
}

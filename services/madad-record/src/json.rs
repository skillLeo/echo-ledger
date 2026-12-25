//! JSON the way the contract wants it (section 3): letters stand as letters, a whole number has no decimal point and no
//! number has an exponent.

use std::io;

use serde::Serialize;
use serde_json::ser::{Formatter, Serializer};

struct Plain;

impl Formatter for Plain {
    /// `7000`, not `7000.0`; `0.0000001`, not `1e-7`.
    fn write_f64<W: ?Sized + io::Write>(&mut self, writer: &mut W, value: f64) -> io::Result<()> {
        write!(writer, "{value}")
    }
}

/// The value as one row of JSON. The shapes of this crate can always be written.
pub fn write<T: Serialize + ?Sized>(value: &T) -> String {
    let mut bytes = Vec::with_capacity(512);
    match value.serialize(&mut Serializer::with_formatter(&mut bytes, Plain)) {
        Ok(()) => String::from_utf8(bytes).unwrap_or_default(),
        Err(_) => String::from("null"),
    }
}

/// Whether the value can be written at all: a word that is `Unknown` cannot.
pub fn is_known<T: Serialize + ?Sized>(value: &T) -> bool {
    value.serialize(&mut Serializer::new(io::sink())).is_ok()
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    #[test]
    fn numbers_and_letters_are_plain() {
        let value = json!({"a": 7000.0, "b": 0.0000001, "c": 0.97, "d": 1.5e15, "e": "تسعة 😀", "f": 3, "g": -2.0});
        assert_eq!(super::write(&value), r#"{"a":7000,"b":0.0000001,"c":0.97,"d":1500000000000000,"e":"تسعة 😀","f":3,"g":-2}"#);
    }
}

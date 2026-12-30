//! Signs EchoLedger's update files on the computer that has the key.
//!
//! The big files never come here. An updater signature signs the BLAKE2b-512 sum of a file, so the list that stands behind
//! the program (names, sizes, sums, the version) is enough. Everything here is the same on every system and is tested there;
//! the windows are in `main.rs` and `windows.rs`.

pub mod key;
pub mod list;
pub mod search;
pub mod sign;
pub mod words;

fn hex(bytes: &[u8]) -> String {
    bytes.iter().map(|byte| format!("{byte:02x}")).collect()
}

fn unhex<const N: usize>(text: &str) -> Option<[u8; N]> {
    if text.len() != 2 * N || !text.bytes().all(|c| matches!(c, b'0'..=b'9' | b'a'..=b'f')) {
        return None;
    }
    let mut bytes = [0; N];
    for (byte, pair) in bytes.iter_mut().zip(text.as_bytes().chunks(2)) {
        *byte = u8::from_str_radix(std::str::from_utf8(pair).ok()?, 16).ok()?;
    }
    Some(bytes)
}

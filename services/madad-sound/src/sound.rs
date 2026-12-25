//! Bytes that are sound of a call.

use zeroize::Zeroize;

/// Bytes that are sound: one packet, or the packets of a message. They are overwritten with zeros when it is dropped.
/// Read them with `as_ref()`. There is no way to print, clone, serialize or save them, and no plain vector to take out,
/// because a vector would stay in memory after it is freed.
///
/// It must not get `Debug`: one debug line would put pieces of a call into a log. The first block compiles, the second
/// must not:
///
/// ```
/// fn print<T: std::fmt::Debug>(_: T) {}
/// print(String::new());
/// ```
/// ```compile_fail,E0277
/// fn print<T: std::fmt::Debug>(_: T) {}
/// print(madad_sound::Sound::from(&[0u8][..]));
/// ```
///
/// It must not get `Serialize`: it would travel in a job, a report or a database row.
///
/// ```
/// fn save<T: serde::Serialize>(_: T) {}
/// save(String::new());
/// ```
/// ```compile_fail,E0277
/// fn save<T: serde::Serialize>(_: T) {}
/// save(madad_sound::Sound::from(&[0u8][..]));
/// ```
pub struct Sound(Box<[u8]>);

impl Sound {
    /// `len` bytes that `fill` writes, in one block of exactly their length: a block that grows would leave copies of its
    /// first part behind.
    pub(crate) fn of(len: usize, fill: impl FnOnce(&mut [u8])) -> Self {
        let mut bytes = vec![0; len].into_boxed_slice();
        fill(&mut bytes);
        Self(bytes)
    }

    /// The parts one after the other.
    pub(crate) fn join(parts: &[&[u8]]) -> Self {
        Self::of(parts.iter().map(|part| part.len()).sum(), |mut bytes| {
            for part in parts {
                let (here, rest) = bytes.split_at_mut(part.len());
                here.copy_from_slice(part);
                bytes = rest;
            }
        })
    }
}

impl From<&[u8]> for Sound {
    fn from(bytes: &[u8]) -> Self {
        Self(bytes.into())
    }
}

impl AsRef<[u8]> for Sound {
    fn as_ref(&self) -> &[u8] {
        &self.0
    }
}

impl Drop for Sound {
    fn drop(&mut self) {
        self.0.zeroize();
    }
}

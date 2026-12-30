//! The list behind the program. `prepare` puts it there, so one single file is enough, also when it is started from inside
//! the zip:
//!
//! ```text
//! <the program>
//! echoledger-sign-list 1
//! version 9.9.9
//! key <the apps' public key, as it stands in tauri.conf.json>
//! file windows <name> <size> <BLAKE2b-512>
//! file mac-arm <name> <size> <BLAKE2b-512>
//! file mac-intel <name> <size> <BLAKE2b-512>
//! place <where the key file should be>
//! end <length of the lines above, 10 digits> <their SHA-256>
//! ```

use std::io::{Read, Seek, SeekFrom};
use std::path::PathBuf;

use sha2::{Digest, Sha256};

use crate::key::Public;
use crate::{hex, unhex};

/// "end ", 10 digits, a space, 64 letters and the line feed.
const LAST_LINE: usize = 80;
const LONGEST: u64 = 16 * 1024;
/// Letters and digits that nobody takes for another one: no 0 O, 1 I L, 2 Z, 5 S, 8 B.
const LETTERS: &[u8; 25] = b"34679ACDEFGHJKMNPQRTUVWXY";

/// The three files of a version, always in this order.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Slot {
    Windows,
    MacArm,
    MacIntel,
}

impl Slot {
    pub const ALL: [Slot; 3] = [Slot::Windows, Slot::MacArm, Slot::MacIntel];

    fn in_list(self) -> &'static str {
        ["windows", "mac-arm", "mac-intel"][self as usize]
    }

    /// The word that stands over its signature.
    pub fn in_text(self) -> &'static str {
        ["WINDOWS", "APPLE", "INTEL"][self as usize]
    }

    pub fn for_people(self) -> &'static str {
        ["Windows", "Mac, Apple chip", "Mac, Intel"][self as usize]
    }
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Item {
    pub slot: Slot,
    pub name: String,
    pub size: u64,
    pub sum: [u8; 64],
}

#[derive(Clone, Debug)]
pub struct List {
    pub version: String,
    pub public: Public,
    pub items: [Item; 3],
    /// Six letters made from the whole list: the same list has the same code, on the Mac and here.
    pub code: String,
}

/// What `prepare` put behind the program.
#[derive(Clone, Debug)]
pub struct Behind {
    pub list: List,
    pub place: PathBuf,
}

/// Reads it. `None`: there is no list, or a part of it is missing or was changed.
pub fn behind(program: &mut (impl Read + Seek)) -> Option<Behind> {
    let end = program.seek(SeekFrom::End(0)).ok()?;
    let mut last = [0; LAST_LINE];
    program.seek(SeekFrom::Start(end.checked_sub(LAST_LINE as u64)?)).ok()?;
    program.read_exact(&mut last).ok()?;
    let last = std::str::from_utf8(&last).ok()?.strip_prefix("end ")?.strip_suffix('\n')?;
    let (length, sum) = last.split_once(' ')?;
    if length.len() != 10 || !length.bytes().all(|c| c.is_ascii_digit()) {
        return None;
    }
    let length: u64 = length.parse().ok().filter(|length| *length <= LONGEST)?;
    let mut lines = vec![0; length as usize];
    program.seek(SeekFrom::Start(end.checked_sub(LAST_LINE as u64 + length)?)).ok()?;
    program.read_exact(&mut lines).ok()?;
    if unhex::<32>(sum)? != *Sha256::digest(&lines) {
        return None;
    }
    let lines = String::from_utf8(lines).ok()?;
    let at = lines.rfind("\nplace ")? + 1;
    let place = lines[at..].strip_prefix("place ")?.strip_suffix('\n')?;
    if place.is_empty() || place.contains(char::is_control) {
        return None;
    }
    Some(Behind { list: List::parse(&lines[..at])?, place: place.into() })
}

impl List {
    pub fn parse(text: &str) -> Option<List> {
        let mut lines = text.strip_suffix('\n')?.split('\n');
        if lines.next()? != "echoledger-sign-list 1" {
            return None;
        }
        let version = lines.next()?.strip_prefix("version ").filter(|version| plain(version))?.to_string();
        let public = Public::parse(lines.next()?.strip_prefix("key ")?)?;
        let mut item = |slot: Slot| {
            let mut words = lines.next()?.strip_prefix("file ")?.split(' ');
            if words.next()? != slot.in_list() {
                return None;
            }
            let name = words.next().filter(|name| plain(name))?.to_string();
            let size = words.next()?.parse().ok().filter(|size| *size > 0)?;
            let sum = unhex(words.next()?)?;
            words.next().is_none().then_some(Item { slot, name, size, sum })
        };
        let items = [item(Slot::Windows)?, item(Slot::MacArm)?, item(Slot::MacIntel)?];
        if lines.next().is_some() {
            return None;
        }
        Some(List { version, public, items, code: code(text) })
    }

    /// The code as people read it: two groups of three.
    pub fn code_for_people(&self) -> String {
        format!("{} {}", &self.code[..3], &self.code[3..])
    }
}

/// The six letters of a list.
pub fn code(list: &str) -> String {
    let sum = Sha256::digest(list);
    sum.chunks(2).take(6).map(|two| LETTERS[(usize::from(two[0]) * 256 + usize::from(two[1])) % LETTERS.len()] as char).collect()
}

/// The first eight letters of a text's SHA-256: shows that a signature came through whole.
pub fn short_sum(text: &str) -> String {
    hex(&Sha256::digest(text)[..4])
}

/// A version or a file name goes into the signed comment, where a tab or a line feed would begin something new.
fn plain(word: &str) -> bool {
    !word.is_empty() && word.bytes().all(|c| c.is_ascii_alphanumeric() || b"._+-".contains(&c))
}

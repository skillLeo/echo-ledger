//! Throw-away keys in the files that `tauri signer generate` writes, and a list for them. Every run makes new ones.
#![allow(dead_code)]

use std::io::Cursor;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicUsize, Ordering};

use blake2::Blake2b512;
use ct_codecs::{Base64, Encoder};
use minisign::KeyPair;
use sha2::{Digest, Sha256};
use sign_laptop::list::{Behind, List, behind};

pub const VERSION: &str = "9.9.9";
pub const NAMES: [&str; 3] = ["EchoLedger_9.9.9_x64-setup.exe", "EchoLedger.app.tar.gz", "EchoLedger.app.tar.gz"];

pub struct Key {
    /// The content of the key file.
    pub secret: String,
    /// The content of the .pub file, which is also what stands in the apps.
    pub public: String,
}

impl Key {
    pub fn new(password: &str) -> Key {
        let pair = KeyPair::generate_encrypted_keypair(Some(password.into())).unwrap();
        let base64 = |text: String| Base64::encode_to_string(text).unwrap();
        Key { secret: base64(pair.sk.to_box(None).unwrap().to_string()), public: base64(pair.pk.to_box().unwrap().to_string()) }
    }

    /// A list for this key, with three files that exist only as sums.
    pub fn list(&self) -> String {
        let file = |slot: &str, name: &str| format!("file {slot} {name} {} {}\n", 1000 + slot.len(), sum(slot.as_bytes()));
        format!(
            "echoledger-sign-list 1\nversion {VERSION}\nkey {}\n{}{}{}",
            self.public,
            file("windows", NAMES[0]),
            file("mac-arm", NAMES[1]),
            file("mac-intel", NAMES[2])
        )
    }

    pub fn behind(&self, place: &Path) -> Behind {
        behind(&mut Cursor::new(program(&self.list(), place.to_str().unwrap()))).expect("a good list")
    }

    pub fn parsed(&self) -> List {
        List::parse(&self.list()).expect("a good list")
    }
}

fn sum(of: &[u8]) -> String {
    Blake2b512::digest(of).iter().map(|byte| format!("{byte:02x}")).collect()
}

/// Something that stands for the program, with a list behind it, as `prepare` makes it.
pub fn program(list: &str, place: &str) -> Vec<u8> {
    let lines = format!("{list}place {place}\n");
    let sum: String = Sha256::digest(&lines).iter().map(|byte| format!("{byte:02x}")).collect();
    [b"MZ the program itself".as_slice(), lines.as_bytes(), format!("end {:010} {sum}\n", lines.len()).as_bytes()].concat()
}

/// An empty folder with a space and Urdu letters in its name. It goes when the test ends.
pub struct Folder(pub PathBuf);

impl Folder {
    pub fn new() -> Folder {
        static NEXT: AtomicUsize = AtomicUsize::new(0);
        let name = format!("sign laptop کلید {} {}", std::process::id(), NEXT.fetch_add(1, Ordering::Relaxed));
        let folder = std::env::temp_dir().join(name);
        std::fs::create_dir_all(&folder).unwrap();
        Folder(folder)
    }

    /// A place in this folder, written as the system writes it.
    pub fn path(&self, name: &str) -> PathBuf {
        name.split('/').fold(self.0.clone(), |path, part| path.join(part))
    }

    pub fn write(&self, name: &str, content: impl AsRef<[u8]>) -> PathBuf {
        let file = self.path(name);
        std::fs::create_dir_all(file.parent().unwrap()).unwrap();
        std::fs::write(&file, content).unwrap();
        file
    }
}

impl Drop for Folder {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}

//! What a file holds: a key, a half of one, or none. The key is only read. Nothing here writes, shows or prints it: `Secret`
//! has no way to be printed, and what the other modules get is a kind, never a text with a part of the file in it.

use ct_codecs::{Base64, Base64NoPadding, Decoder, Encoder};
use ed25519_dalek::{Signature, Signer, SigningKey, VerifyingKey};
use minisign::{SecretKey, SecretKeyBox};
use zeroize::Zeroizing;

/// How every file of this family begins, and the same in base64: Tauri writes the whole file in base64.
const BEGIN: &[u8] = b"untrusted comment:";
const BEGIN_BASE64: &[u8] = b"dW50cnVzdGVkIGNvbW1lbnQ6";
/// "Ed", the key's number (8 bytes) and the public key (32).
const PUBLIC: usize = 42;
/// "Ed", two more names, the password's part (48 bytes), the number, the key (64) and its own sum (32).
const SECRET: usize = 158;
/// "ED", the number and the signature: a .sig file.
const SIGNATURE: usize = 74;

/// The half that everybody may know: it checks signatures.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Public {
    pub number: [u8; 8],
    key: VerifyingKey,
}

impl Public {
    /// Reads the text of `plugins.updater.pubkey`, which is also what a `.pub` file holds.
    pub fn parse(text: &str) -> Option<Public> {
        let (_, inside) = open(text.as_bytes())?;
        if inside.len() != PUBLIC || !inside.starts_with(b"Ed") {
            return None;
        }
        Some(Public { number: inside[2..10].try_into().ok()?, key: VerifyingKey::from_bytes(inside[10..].try_into().ok()?).ok()? })
    }

    pub fn fits(&self, message: &[u8], signature: &[u8; 64]) -> bool {
        self.key.verify_strict(message, &Signature::from_bytes(signature)).is_ok()
    }
}

/// The half that signs. It is wiped from memory when it is no longer used.
pub struct Secret {
    pub number: [u8; 8],
    key: SigningKey,
}

impl Secret {
    /// In a box, so that handing it on does not leave copies behind.
    fn new(key: &SecretKey) -> Option<Box<Secret>> {
        let bytes = Zeroizing::new(key.to_bytes());
        // Refuses a key whose two halves do not belong together.
        let pair = SigningKey::from_keypair_bytes(bytes.get(62..126)?.try_into().ok()?).ok()?;
        Some(Box::new(Secret { number: bytes[54..62].try_into().ok()?, key: pair }))
    }

    /// Is this the key whose public half the apps have? Its number counts too: the apps look at that first.
    pub fn belongs_to(&self, public: &Public) -> bool {
        self.number == public.number && self.key.verifying_key() == public.key
    }

    pub fn sign(&self, message: &[u8]) -> [u8; 64] {
        self.key.sign(message).to_bytes()
    }
}

/// A key file with a password.
pub struct Locked(Zeroizing<String>);

impl Locked {
    /// `None`: the password is not right, or the file is damaged. The two look the same from outside.
    pub fn open(&self, password: &str) -> Option<Box<Secret>> {
        Secret::new(&SecretKey::from_box(SecretKeyBox::from(self.0.to_string()), Some(password.to_string())).ok()?)
    }
}

pub enum Kind {
    /// Nothing of this family.
    NoKey,
    /// The public half, which cannot sign.
    PublicHalf,
    /// A key with a part that is missing or was changed.
    Damaged,
    /// A key that opens by itself. "No password" is, for Tauri, an empty one.
    Open(Box<Secret>),
    /// A key that asks for a password.
    Locked(Locked),
}

/// Looks at the content only, so the file may have any name. A text editor may have saved it anew: other line ends, broken
/// lines, two bytes for each letter or quotes around it do no harm.
pub fn look(file: &[u8]) -> Kind {
    let Some((comment, inside)) = open(file) else { return Kind::NoKey };
    match (inside.len(), inside.get(..2)) {
        (PUBLIC, Some(b"Ed")) => return Kind::PublicHalf,
        (SIGNATURE, Some(b"Ed" | b"ED")) => return Kind::NoKey,
        (SECRET, Some(b"Ed")) => {}
        _ if comment.contains("signature") => return Kind::NoKey,
        _ if comment.contains("public key") => return Kind::PublicHalf,
        _ if comment.contains("secret key") => return Kind::Damaged,
        _ => return Kind::NoKey,
    }
    let Ok(raw) = SecretKey::from_bytes(&inside) else { return Kind::Damaged };
    let Ok(base64) = Base64::encode_to_string(&*inside).map(Zeroizing::new) else { return Kind::Damaged };
    let whole = Zeroizing::new(format!("untrusted comment: key\n{}\n", *base64));
    let opened = match &inside[2..4] {
        // Written without a password: its own sum must fit.
        [0, 0] => SecretKey::from_unencrypted_box(SecretKeyBox::from(whole.to_string())).ok(),
        // Some old tools wrote "with a password" and left the key open. Then the sum already fits.
        b"Sc" if !raw.is_encrypted() => Some(raw),
        b"Sc" => {
            let locked = Locked(whole);
            return match locked.open("") {
                Some(secret) => Kind::Open(secret),
                None => Kind::Locked(locked),
            };
        }
        _ => None,
    };
    opened.as_ref().and_then(Secret::new).map_or(Kind::Damaged, Kind::Open)
}

/// Takes a file of the family apart: its comment and what its second line holds.
fn open(file: &[u8]) -> Option<(String, Zeroizing<Vec<u8>>)> {
    // Without the zeros, two bytes for each letter are one again.
    let text: Zeroizing<Vec<u8>> = Zeroizing::new(file.iter().copied().filter(|c| *c != 0).collect());
    if let Some(at) = find(&text, BEGIN) {
        return lines(&text[at..]);
    }
    let text: Zeroizing<Vec<u8>> = Zeroizing::new(text.iter().copied().filter(|c| !c.is_ascii_whitespace()).collect());
    lines(&base64(&text[find(&text, BEGIN_BASE64)?..])?)
}

fn lines(text: &[u8]) -> Option<(String, Zeroizing<Vec<u8>>)> {
    let end = text.iter().position(|c| matches!(c, b'\r' | b'\n'))?;
    let rest: Zeroizing<Vec<u8>> = Zeroizing::new(text[end..].iter().copied().filter(|c| !c.is_ascii_whitespace()).collect());
    let comment = String::from_utf8_lossy(&text[..end.min(200)]).into_owned();
    Some((comment, base64(&rest).unwrap_or_default()))
}

/// The base64 at the beginning of a text, also when its end is missing.
fn base64(text: &[u8]) -> Option<Zeroizing<Vec<u8>>> {
    let length = text.iter().position(|c| !c.is_ascii_alphanumeric() && !b"+/".contains(c)).unwrap_or(text.len());
    [length, length / 4 * 4].iter().find_map(|end| Base64NoPadding::decode_to_vec(&text[..*end], None).ok()).map(Zeroizing::new)
}

fn find(text: &[u8], what: &[u8]) -> Option<usize> {
    text.windows(what.len()).position(|part| part == what)
}

//! Makes the signatures in the form that `tauri signer sign --app-version` writes, checks them, and puts them into one text.
//!
//! A `.sig` file is base64 of four lines: a comment, "ED" with the key's number and the signature of the file's BLAKE2b-512
//! sum, the signed comment (time, file name, version), and a second signature over the first one and that comment.

use ct_codecs::{Base64, Decoder, Encoder};

use crate::key::{Public, Secret};
use crate::list::{Item, List, short_sum};

const COMMENT: &str = "untrusted comment: signature from tauri secret key";
const TRUSTED: &str = "trusted comment: ";

/// Signs the three files and makes the text for the chat. `time`: seconds since 1970. `None`: a signature did not pass its own
/// check, so there is no text.
pub fn sign(list: &List, secret: &Secret, time: u64) -> Option<String> {
    let signatures = list.items.each_ref().map(|item| signature(secret, item, &list.version, time));
    let good = list.items.iter().zip(&signatures).all(|(item, signature)| holds(signature, &list.public, item, &list.version));
    good.then(|| text(list, &signatures))
}

/// The content of one `.sig` file.
pub fn signature(secret: &Secret, item: &Item, version: &str, time: u64) -> String {
    let about = format!("timestamp:{time}\tfile:{}\tversion:{version}", item.name);
    let first = secret.sign(&item.sum);
    let second = secret.sign(&[&first[..], about.as_bytes()].concat());
    let first = base64(&[&b"ED"[..], &secret.number, &first].concat());
    base64(format!("{COMMENT}\n{first}\n{TRUSTED}{about}\n{}\n", base64(&second)).as_bytes())
}

/// Reads a finished signature again and checks it as the apps do: the key's number, both signatures, the file and the version.
pub fn holds(signature: &str, public: &Public, item: &Item, version: &str) -> bool {
    let check = || {
        let text = String::from_utf8(Base64::decode_to_vec(signature, None).ok()?).ok()?;
        let [comment, first, about, second, ""] = text.split('\n').collect::<Vec<_>>()[..] else { return None };
        let first: [u8; 74] = Base64::decode_to_vec(first, None).ok()?.try_into().ok()?;
        let second: [u8; 64] = Base64::decode_to_vec(second, None).ok()?.try_into().ok()?;
        let about = about.strip_prefix(TRUSTED)?;
        let time = about.strip_prefix("timestamp:")?.strip_suffix(&format!("\tfile:{}\tversion:{version}", item.name))?;
        let good = comment == COMMENT
            && !time.is_empty()
            && time.bytes().all(|c| c.is_ascii_digit())
            && first[..2] == *b"ED"
            && first[2..10] == public.number
            && public.fits(&item.sum, first[10..].try_into().ok()?)
            && public.fits(&[&first[10..], about.as_bytes()].concat(), &second);
        Some(good)
    };
    check().unwrap_or(false)
}

/// The text that goes back to the chat. It must live through WhatsApp and e-mail: nothing in it is a sign for bold letters,
/// a list, a quote or a link, and each signature brings the first letters of its own sum along.
pub fn text(list: &List, signatures: &[String; 3]) -> String {
    let mut lines = vec![
        "Send this text to yourself and paste it into the chat. It is no secret.".to_string(),
        String::new(),
        format!("ECHOLEDGER SIGNATURES {}", list.version),
        format!("CODE {}", list.code),
    ];
    for (item, signature) in list.items.iter().zip(signatures) {
        lines.push(String::new());
        lines.push(format!("{} {}:", item.slot.in_text(), short_sum(signature)));
        lines.extend(signature.as_bytes().chunks(64).map(|line| String::from_utf8_lossy(line).into_owned()));
    }
    lines.extend([String::new(), "END OF SIGNATURES".to_string(), String::new()]);
    lines.join("\r\n")
}

fn base64(bytes: &[u8]) -> String {
    Base64::encode_to_string(bytes).expect("there is room for a short text")
}

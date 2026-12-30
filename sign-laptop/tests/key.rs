mod common;

use common::Key;
use ct_codecs::{Base64, Decoder, Encoder};
use sign_laptop::key::{Kind, Public, look};

fn name(kind: &Kind) -> &'static str {
    match kind {
        Kind::NoKey => "no key",
        Kind::PublicHalf => "public half",
        Kind::Damaged => "damaged",
        Kind::Open(_) => "open",
        Kind::Locked(_) => "locked",
    }
}

fn plain(base64: &str) -> String {
    String::from_utf8(Base64::decode_to_vec(base64, None).unwrap()).unwrap()
}

fn utf16(text: &str, begin: &[u8]) -> Vec<u8> {
    [begin, &text.encode_utf16().flat_map(u16::to_le_bytes).collect::<Vec<_>>()].concat()
}

#[test]
fn a_key_opens_in_every_form_a_person_may_have_saved_it() {
    let key = Key::new("");
    let secret = &key.secret;
    assert_eq!(secret.len(), 348, "the length of the file that Tauri's tool writes");
    let broken = secret.as_bytes().chunks(76).map(|line| String::from_utf8_lossy(line) + "\r\n").collect::<String>();
    for (how, file) in [
        ("as the tool writes it", secret.clone().into_bytes()),
        ("with a line feed", format!("{secret}\n").into()),
        ("with spaces and empty lines around it", format!("\r\n  {secret}  \r\n\r\n").into()),
        ("in broken lines", broken.into()),
        ("in quotes", format!("\"{secret}\"").into()),
        ("behind a name", format!("TAURI_SIGNING_PRIVATE_KEY={secret}\r\n").into()),
        ("saved by a Windows editor", format!("\u{feff}{secret}\r\n").into()),
        ("two bytes for each letter", utf16(secret, b"\xff\xfe")),
        ("two bytes, no mark", utf16(secret, b"")),
        ("without its outer base64", plain(secret).into()),
        ("the same with Windows line ends", plain(secret).replace('\n', "\r\n").into()),
    ] {
        match look(&file) {
            Kind::Open(opened) => assert!(opened.belongs_to(&Public::parse(&key.public).unwrap()), "{how}"),
            other => panic!("{how}: {}", name(&other)),
        }
    }
}

#[test]
fn a_password_is_asked_for_and_must_be_right() {
    let key = Key::new("کلید 7 & more");
    let public = Public::parse(&key.public).unwrap();
    let Kind::Locked(locked) = look(key.secret.as_bytes()) else { panic!("this key has a password") };
    assert!(locked.open("").is_none());
    assert!(locked.open("کلید 7 & More").is_none());
    assert!(locked.open("کلید 7 & more").unwrap().belongs_to(&public));
}

#[test]
fn another_key_does_not_belong() {
    let (key, other) = (Key::new(""), Key::new(""));
    let Kind::Open(opened) = look(key.secret.as_bytes()) else { panic!("this key is open") };
    assert!(opened.belongs_to(&Public::parse(&key.public).unwrap()));
    assert!(!opened.belongs_to(&Public::parse(&other.public).unwrap()));
    // The same key under another number: the apps would refuse it.
    let mut number = Base64::decode_to_vec(plain(&key.public).lines().nth(1).unwrap(), None).unwrap();
    number[5] ^= 1;
    let renamed = format!("untrusted comment: x\n{}\n", Base64::encode_to_string(&number).unwrap());
    assert!(!opened.belongs_to(&Public::parse(&renamed).unwrap()));
}

#[test]
fn a_damaged_key_is_called_damaged() {
    let key = Key::new("");
    let secret = &key.secret;
    let lines = plain(secret);
    let (first, second) = lines.trim_end().split_once('\n').unwrap();
    for (how, file) in [
        ("its end is missing", secret[..300].to_string()),
        ("only its first line", format!("{first}\n")),
        ("its last letter is missing", format!("{first}\n{}\n", second.trim_end_matches('=').split_at(210).0)),
        ("a letter too many", format!("{first}\nA{second}\n")),
    ] {
        assert_eq!(name(&look(file.as_bytes())), "damaged", "{how}");
    }
    // One changed letter inside the closed part cannot be told from a password: the program asks, and says both in the end.
    let mut changed = second.to_string().into_bytes();
    changed[150] = if changed[150] == b'A' { b'B' } else { b'A' };
    let changed = format!("{first}\n{}\n", String::from_utf8(changed).unwrap());
    assert_eq!(name(&look(changed.as_bytes())), "locked");
}

#[test]
fn other_files_are_no_keys() {
    let key = Key::new("");
    assert_eq!(name(&look(key.public.as_bytes())), "public half");
    assert_eq!(name(&look(plain(&key.public).as_bytes())), "public half");
    let signature = "untrusted comment: signature from tauri secret key\nRUQ=\ntrusted comment: x\nAAAA\n";
    for file in [&b""[..], b"hello", &[0; 400], signature.as_bytes(), Base64::encode_to_string(signature).unwrap().as_bytes()] {
        assert_eq!(name(&look(file)), "no key", "{:?}", String::from_utf8_lossy(file));
    }
}

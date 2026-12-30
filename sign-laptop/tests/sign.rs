mod common;

use blake2::{Blake2b512, Digest};
use common::{Key, VERSION};
use ct_codecs::{Base64, Decoder, Encoder};
use sign_laptop::key::{Kind, Public, Secret, look};
use sign_laptop::list::{Item, List, Slot, short_sum};
use sign_laptop::sign::{holds, sign, signature, text};

const TIME: u64 = 1_798_600_000;

fn open(key: &Key) -> Box<Secret> {
    let Kind::Open(secret) = look(key.secret.as_bytes()) else { panic!("this key is open") };
    secret
}

fn plain(signature: &str) -> String {
    String::from_utf8(Base64::decode_to_vec(signature, None).unwrap()).unwrap()
}

/// The two halves of what the installed apps do: `minisign-verify` in the version that stands in their lock file.
#[test]
fn the_apps_accept_it() {
    let key = Key::new("");
    let content = b"what the apps download".repeat(5000);
    let sum = Blake2b512::digest(&content).into();
    let item = Item { slot: Slot::Windows, name: "EchoLedger_9.9.9_x64-setup.exe".into(), size: content.len() as u64, sum };
    let signature = signature(&open(&key), &item, VERSION, TIME);
    let public = minisign_verify::PublicKey::decode(&plain(&key.public)).unwrap();
    let signed = minisign_verify::Signature::decode(&plain(&signature)).unwrap();
    assert!(public.verify(&content, &signed, false).is_ok());
    assert!(public.verify(&content[1..], &signed, false).is_err());
    assert_eq!(signed.trusted_comment(), "timestamp:1798600000\tfile:EchoLedger_9.9.9_x64-setup.exe\tversion:9.9.9");
    assert!(holds(&signature, &Public::parse(&key.public).unwrap(), &item, VERSION));
}

#[test]
fn its_own_check_sees_every_change() {
    let (key, other) = (Key::new(""), Key::new(""));
    let list = key.parsed();
    let public = &list.public;
    let good = list.items.each_ref().map(|item| signature(&open(&key), item, VERSION, TIME));
    for (item, signature) in list.items.iter().zip(&good) {
        assert!(holds(signature, public, item, VERSION));
        assert!(!holds(signature, public, item, "9.9.8"), "another version");
        assert!(!holds(signature, &other.parsed().public, item, VERSION), "another key");
    }
    assert!(!holds(&good[1], public, &list.items[2], VERSION), "the two Mac files have the same name, but not the same sum");
    let lines = plain(&good[0]);
    for at in 0..lines.len() {
        let mut changed = lines.clone().into_bytes();
        changed[at] ^= 1;
        assert!(!holds(&Base64::encode_to_string(&changed).unwrap(), public, &list.items[0], VERSION), "the letter at {at}");
    }
    assert!(!holds("", public, &list.items[0], VERSION));
}

#[test]
fn the_text_for_the_chat() {
    let key = Key::new("");
    let list: List = key.parsed();
    let signatures = list.items.each_ref().map(|item| signature(&open(&key), item, VERSION, TIME));
    let text = text(&list, &signatures);
    assert_eq!(sign(&list, &open(&key), TIME).unwrap(), text);
    assert!(sign(&list, &open(&Key::new("")), TIME).is_none(), "signatures of another key never leave the program");
    assert!(text.is_ascii() && text.split("\r\n").all(|line| line.len() <= 80 && !line.contains(['\r', '\n'])));
    // Chat programs make bold, slanted or crossed-out letters, lists, quotes and links from these.
    assert!(!text.contains(['*', '_', '~', '`', '>', '<', '#', '@']) && !text.contains("://"));
    let lines: Vec<_> = text.lines().collect();
    assert_eq!(lines[2], "ECHOLEDGER SIGNATURES 9.9.9");
    assert_eq!(lines[3], format!("CODE {}", list.code));
    assert_eq!(lines.last(), Some(&"END OF SIGNATURES"));
    for (word, signature) in ["WINDOWS", "APPLE", "INTEL"].iter().zip(&signatures) {
        let at = lines.iter().position(|line| *line == format!("{word} {}:", short_sum(signature))).unwrap();
        let back: String = lines[at + 1..].iter().take_while(|line| !line.is_empty()).copied().collect();
        assert_eq!(&back, signature);
    }
    assert!(!text.contains(&key.secret[60..100]), "no part of the key");
}

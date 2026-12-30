//! Compares with keys and a signature that Tauri's own tool made a moment ago. `OFFICIAL` names their folder:
//!
//! ```text
//! tauri signer generate --ci -p "" -w open.key
//! tauri signer generate --ci -p "کلید 7" -w locked.key
//! tauri signer sign -f open.key -p "" --app-version 9.9.9 "EchoLedger.app.tar.gz"
//! ```

use blake2::{Blake2b512, Digest};
use ct_codecs::{Base64, Decoder, Encoder};
use sign_laptop::key::{Kind, Public, look};
use sign_laptop::list::{Item, Slot};
use sign_laptop::sign::{holds, signature};

#[test]
fn the_same_form_as_the_official_tool() {
    let Ok(folder) = std::env::var("OFFICIAL") else { return eprintln!("OFFICIAL is not set: nothing to compare with") };
    let read = |name: &str| std::fs::read(format!("{folder}/{name}")).unwrap();
    let text = |name: &str| String::from_utf8(read(name)).unwrap();

    let Kind::Open(secret) = look(&read("open.key")) else { panic!("open.key has no password") };
    let public = Public::parse(&text("open.key.pub")).unwrap();
    assert!(secret.belongs_to(&public));
    let Kind::Locked(locked) = look(&read("locked.key")) else { panic!("locked.key has a password") };
    assert!(locked.open("کلید 6").is_none());
    assert!(locked.open("کلید 7").unwrap().belongs_to(&Public::parse(&text("locked.key.pub")).unwrap()));

    let content = read("EchoLedger.app.tar.gz");
    let item = Item { slot: Slot::MacArm, name: "EchoLedger.app.tar.gz".into(), size: content.len() as u64, sum: Blake2b512::digest(&content).into() };
    let theirs = text("EchoLedger.app.tar.gz.sig");
    assert!(holds(&theirs, &public, &item, "9.9.9"), "the check here accepts the official signature");
    let plain = |signature: &str| String::from_utf8(Base64::decode_to_vec(signature, None).unwrap()).unwrap();
    let time = plain(&theirs).split("timestamp:").nth(1).unwrap().split('\t').next().unwrap().parse().unwrap();
    let ours = signature(&secret, &item, "9.9.9", time);
    assert!(holds(&ours, &public, &item, "9.9.9"));

    // The official tool mixes random bytes into each signature, so these 64 differ from call to call. All else must be the same.
    let without = |signature: &str| {
        let lines: Vec<_> = plain(signature).split('\n').map(String::from).collect();
        let [comment, first, about, second, end] = &lines[..] else { panic!("four lines and a last line feed") };
        let (mut first, second) = (Base64::decode_to_vec(first, None).unwrap(), Base64::decode_to_vec(second, None).unwrap());
        assert_eq!((first.len(), second.len()), (74, 64));
        first[10..].fill(0);
        let blank = [first, vec![0; 64]].map(|bytes| Base64::encode_to_string(bytes).unwrap());
        Base64::encode_to_string([comment.as_str(), &blank[0], about, &blank[1], end].join("\n")).unwrap()
    };
    assert_eq!(ours.len(), theirs.len());
    assert_eq!(without(&ours), without(&theirs));
    println!("compared with the official tool: {} letters", ours.len());
}

//! The card of an agreement on its way to WhatsApp (`madad/share_card.rs`): what goes into the picture's file and its name
//! (security D-28), a link that is never cut, what is said after a press (D-15), and the server's answers. Invented people.

use std::io::Cursor;

use base64::Engine as _;
use desktop_lib::madad::share_card::{
    MOST_BYTES, Page, Saved, Went, card_root, file_name, is_id, keep, only_pixels, went, whole,
};
use desktop_lib::share_sheet::{Native, clear_other_shares, share_root};
use serde_json::json;

const NAME: &str = "Khalid Invented 5,000 SAR";

/// One part of a PNG. Its check sum is not looked at: a part that stays was made by the picture's own maker.
fn part(name: &[u8; 4], content: &[u8]) -> Vec<u8> {
    let mut part = u32::try_from(content.len()).unwrap().to_be_bytes().to_vec();
    part.extend_from_slice(name);
    part.extend_from_slice(content);
    part.extend_from_slice(&[0; 4]);
    part
}

/// A real picture of 3 to 2 pixels.
fn picture() -> Vec<u8> {
    let mut png = Cursor::new(Vec::new());
    let pixels = image::RgbaImage::from_fn(3, 2, |x, y| {
        image::Rgba([x as u8 * 80, y as u8 * 90, 7, 255])
    });
    pixels.write_to(&mut png, image::ImageFormat::Png).unwrap();
    png.into_inner()
}

/// The picture with `parts` behind its first one, where a program writes what it likes to add.
fn with(parts: &[Vec<u8>]) -> Vec<u8> {
    let png = picture();
    let head = 8 + 12 + 13;
    [&png[..head], &parts.concat(), &png[head..]].concat()
}

fn base64(bytes: &[u8]) -> String {
    base64::engine::general_purpose::STANDARD.encode(bytes)
}

fn holds(file: &[u8], words: &str) -> bool {
    file.windows(words.len()).any(|at| at == words.as_bytes())
}

#[test]
fn a_picture_leaves_with_its_pixels_and_nothing_else() {
    let noted = with(&[
        part(b"tEXt", format!("Author\0{NAME}").as_bytes()),
        part(b"tIME", &[7; 7]),
        part(b"eXIf", NAME.as_bytes()),
        part(b"iTXt", NAME.as_bytes()),
    ]);
    assert!(holds(&noted, NAME));
    let clean = only_pixels(&noted).unwrap();
    assert_eq!(clean, only_pixels(&picture()).unwrap());
    for left in [NAME, "tEXt", "tIME", "eXIf", "iTXt", "Author"] {
        assert!(!holds(&clean, left), "{left}");
    }
    assert_eq!(
        image::load_from_memory(&clean).unwrap().to_rgba8(),
        image::load_from_memory(&picture()).unwrap().to_rgba8()
    );
    // What somebody hung on behind the picture's end stays here too.
    let more = [picture(), NAME.as_bytes().to_vec()].concat();
    assert_eq!(only_pixels(&more).unwrap(), clean);
}

#[test]
fn what_is_no_whole_picture_is_none() {
    let png = picture();
    for end in 0..png.len() {
        assert_eq!(only_pixels(&png[..end]), None, "cut at {end}");
    }
    let sized = |wide: u32, high: u32| {
        let mut png = picture();
        png[16..20].copy_from_slice(&wide.to_be_bytes());
        png[20..24].copy_from_slice(&high.to_be_bytes());
        png
    };
    assert!(only_pixels(&sized(8_000, 8_000)).is_some());
    for wrong in [
        sized(0, 2),
        sized(3, 0),
        sized(8_001, 2),
        sized(3, u32::MAX),
    ] {
        assert_eq!(only_pixels(&wrong), None);
    }
    let mut long = picture();
    long[8..12].copy_from_slice(&u32::MAX.to_be_bytes());
    let unnamed = [
        b"\x89PNG\r\n\x1a\n".to_vec(),
        part(b"IDAT", &[1]),
        part(b"IEND", &[]),
    ]
    .concat();
    let twice = with(&[part(b"IHDR", &[0, 0, 0, 1, 0, 0, 0, 1, 8, 6, 0, 0, 0])]);
    let empty = [&picture()[..33], &part(b"IEND", &[])[..]].concat();
    let heavy = with(&[part(b"tEXt", &vec![b'a'; MOST_BYTES])]);
    for wrong in [
        long,
        unnamed,
        twice,
        empty,
        heavy,
        b"GIF89a".to_vec(),
        Vec::new(),
    ] {
        assert_eq!(only_pixels(&wrong), None);
    }
}

#[test]
fn the_file_s_name_holds_a_day_and_never_a_name() {
    assert_eq!(file_name(Some("2027-01-05")), "agreement-2027-01-05.png");
    for wrong in [
        "",
        "Khalid",
        "2027-1-5",
        "2027-01-05T",
        "../../a-bc",
        "2027/01/05",
        "٢٠٢٧-٠١-٠٥",
        "2027-01-0x",
    ] {
        assert_eq!(file_name(Some(wrong)), "agreement.png", "{wrong:?}");
    }
    assert_eq!(file_name(None), "agreement.png");
}

#[test]
fn nothing_of_the_card_is_ever_written_into_a_log() {
    let code = include_str!("../src/madad/share_card.rs");
    for writes in ["print!", "println!", "log::", "tracing::", "dbg!"] {
        assert!(!code.contains(writes), "{writes}");
    }
}

#[test]
fn no_card_takes_the_place_of_another_and_a_broken_one_leaves_the_text_alone() {
    let root = tempfile::tempdir().unwrap();
    let (_, first) = keep(
        root.path(),
        Some(&base64(&with(&[part(b"tEXt", NAME.as_bytes())]))),
        Some("2027-01-05"),
    )
    .unwrap();
    assert_eq!(first.file_name().unwrap(), "agreement-2027-01-05.png");
    assert!(!holds(&std::fs::read(&first).unwrap(), NAME));
    let before = std::fs::read(&first).unwrap();
    // The same day, another person: a share that is still open reads the file that it was given.
    let (key, second) = keep(root.path(), Some(&base64(&picture())), Some("2027-01-05")).unwrap();
    assert_eq!(second.file_name(), first.file_name());
    assert_ne!(second, first);
    assert_eq!(std::fs::read(&first).unwrap(), before);
    assert_eq!(second.parent().unwrap(), root.path().join(&key));
    for none in [
        None,
        Some("no base64 at all"),
        Some(""),
        Some(base64(b"GIF89a").as_str()),
    ] {
        assert_eq!(keep(root.path(), none, None), None);
    }
}

#[test]
fn a_message_goes_whole_or_not_at_all() {
    let link = "https://echoledger.app/m/a/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA";
    let urdu = format!(
        "السلام علیکم خالد۔ 5 جنوری کو ہماری یہ بات طے ہوئی۔ براہ کرم اسے کھولیں اور «ہاں، یہ درست ہے» دبائیں۔\n{link}"
    );
    assert_eq!(whole(&format!("  {urdu}\n")).unwrap(), urdu);
    assert!(
        whole(&format!("{}\n{link}", "ہ".repeat(400))).is_err(),
        "a link that would be cut off opens nothing"
    );
    for empty in ["", " \n "] {
        assert!(whole(empty).is_err());
    }
}

#[test]
fn only_what_the_system_says_was_shared_is_called_shared() {
    assert_eq!(
        went(&Native::Shared { to_whatsapp: true }),
        Some(Went::Shared)
    );
    assert_eq!(went(&Native::Opened), Some(Went::Open));
    assert_eq!(went(&Native::Cancelled), Some(Went::Cancelled));
    assert_eq!(went(&Native::Unavailable("no WhatsApp".into())), None);
    let said = |went: Went| serde_json::to_value(went).unwrap();
    assert_eq!(
        said(Went::Paste {
            keys: "⌘V".into()
        }),
        json!({ "kind": "paste", "keys": "⌘V" })
    );
    assert_eq!(
        [Went::Shared, Went::Open, Went::Text, Went::Cancelled].map(said),
        ["shared", "open", "text", "cancelled"].map(|kind| json!({ "kind": kind }))
    );
}

#[test]
fn the_server_s_answers_are_read_as_its_page_says() {
    let saved: Saved = serde_json::from_value(json!({ "agreement": "01J00000000000000000000000", "version": 2, "langs": ["en", "ar"], "agreed_at": "2027-01-05T08:19:50.000000Z", "taken_back": false })).unwrap();
    assert!(is_id(&saved.agreement) && saved.version == 2 && !saved.taken_back);
    let page: Page = serde_json::from_value(json!({
        "state": "open", "open": 1, "ends_at": "2027-03-25T10:00:00+00:00", "sent": { "version": 2, "at": "2026-12-25T10:00:00+00:00" },
        "first_yes": { "version": 2, "at": "2026-12-25T10:20:00+00:00" },
        "answers": [{ "version": 2, "answer": "different", "line": 1, "words": "We said 40%.", "at": "2026-12-25T13:20:00+00:00" }, { "version": 2, "answer": "yes", "line": null, "words": null, "at": "2026-12-25T10:20:00+00:00" }],
    }))
    .unwrap();
    assert_eq!(
        (
            page.state.as_deref(),
            page.answers.len(),
            page.answers[0].words.as_deref()
        ),
        (Some("open"), 2, Some("We said 40%."))
    );
    let none: Page = serde_json::from_value(json!({ "state": null, "open": 0, "ends_at": null, "sent": null, "first_yes": null, "answers": [] })).unwrap();
    assert_eq!(none, Page::default());
    for wrong in [
        "",
        "01J",
        "../agreements/01J000000000000",
        "01J0000000000000000000000/",
        "01J000000000000000000000000",
        "٠١٢٣٤٥٦٧٨٩٠١٢",
    ] {
        assert!(!is_id(wrong), "{wrong:?}");
    }
}

#[test]
fn a_card_and_a_voice_that_are_shared_at_the_same_time_keep_their_files() {
    let folder = tempfile::tempdir().unwrap();
    let cache = || Some(folder.path().to_path_buf());
    let (cards, voices) = (
        card_root(cache(), folder.path()),
        share_root(cache(), folder.path()),
    );
    assert!(!cards.starts_with(&voices) && !voices.starts_with(&cards));
    let base64 = base64::engine::general_purpose::STANDARD.encode(picture());
    let (card, file) = keep(&cards, Some(&base64), Some("2026-12-25")).unwrap();
    let voice = voices.join("a-voice").join("voice.m4a");
    std::fs::create_dir_all(voice.parent().unwrap()).unwrap();
    std::fs::write(&voice, "sound").unwrap();
    clear_other_shares(&voices, "a-voice");
    clear_other_shares(&cards, &card);
    assert!(file.exists() && voice.exists());
    // Both are this sign-in's, and go with it.
    let commands = include_str!("../src/commands.rs");
    let forgets = &commands[commands.find("fn forget_whatsapp_shares(").unwrap()..];
    let forgets = &forgets[..forgets.find("\n}\n").unwrap()];
    assert!(forgets.contains("::share_root(") && forgets.contains("::card_root("));
}

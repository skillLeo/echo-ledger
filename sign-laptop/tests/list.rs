mod common;

use std::io::Cursor;
use std::path::Path;

use common::{Key, NAMES, VERSION, program};
use sign_laptop::list::{List, Slot, behind, code, short_sum};

const PLACE: &str = "C:\\my keys\\کلید\\a.key";

#[test]
fn reads_what_prepare_wrote() {
    let key = Key::new("");
    let read = behind(&mut Cursor::new(program(&key.list(), PLACE))).unwrap();
    assert_eq!(read.place, Path::new(PLACE));
    assert_eq!(read.list.version, VERSION);
    assert_eq!(read.list.items.each_ref().map(|item| item.name.as_str()), NAMES);
    assert_eq!(read.list.items.each_ref().map(|item| item.slot), Slot::ALL);
    assert_eq!(read.list.code, code(&key.list()));
    assert_eq!(read.list.code_for_people().replace(' ', ""), read.list.code);
}

/// The place is not a part of the code: it says nothing about what is signed, and it never leaves the computer.
#[test]
fn the_code_is_about_the_files_only() {
    let key = Key::new("");
    let codes = ["C:\\a.key", "D:\\b.key"].map(|place| behind(&mut Cursor::new(program(&key.list(), place))).unwrap().list.code);
    assert_eq!(codes[0], codes[1]);
    assert_ne!(code(&key.list()), code(&key.list().replace("9.9.9", "9.9.8")));
}

/// `prepare` and `attach` make the code in JavaScript. The same line stands in their test.
#[test]
fn the_code_of_a_known_text() {
    assert_eq!(code("echoledger-sign-list 1\nversion 1.2.3\n"), "A4GDFF");
    assert_eq!(short_sum("abc"), "ba7816bf");
}

#[test]
fn no_changed_letter_goes_through() {
    let good = program(&Key::new("").list(), PLACE);
    let begin = b"MZ the program itself".len();
    assert!(behind(&mut Cursor::new(&good)).is_some());
    for at in begin..good.len() {
        let mut changed = good.clone();
        changed[at] ^= 1;
        assert!(behind(&mut Cursor::new(changed)).is_none(), "the letter at {at}");
    }
}

#[test]
fn no_missing_part_goes_through() {
    let good = program(&Key::new("").list(), PLACE);
    for length in [0, 1, 79, 80, 81, good.len() - 1, good.len() / 2] {
        assert!(behind(&mut Cursor::new(&good[..length])).is_none(), "only {length} bytes");
    }
    assert!(behind(&mut Cursor::new([&good[..], b"\n"].concat())).is_none(), "one byte more");
    assert!(behind(&mut Cursor::new(b"MZ a program without a list")).is_none());
}

/// These have a right sum of their own, so only the reading of the list can refuse them.
#[test]
fn a_list_must_have_its_form() {
    let key = Key::new("");
    let good = key.list();
    assert!(List::parse(&good).is_some());
    let line = |start: &str| good.lines().find(|line| line.starts_with(start)).unwrap().to_string() + "\n";
    for (what, bad) in [
        ("another kind of list", good.replace("list 1", "list 2")),
        ("no version", good.replace(&line("version"), "")),
        ("an empty version", good.replace("version 9.9.9", "version ")),
        ("a version with a tab", good.replace("version 9.9.9", "version 9.9.9\tfile:x")),
        ("no key", good.replace(&line("key"), "")),
        ("a key that is none", good.replace(&line("key"), "key abc\n")),
        ("a private key in the place of the public one", good.replace(&key.public, &key.secret)),
        ("two files", good.replace(&line("file mac-intel"), "")),
        ("four files", good.clone() + &line("file windows")),
        ("files in another order", good.replace("file windows", "file x").replace("file mac-arm", "file windows").replace("file x", "file mac-arm")),
        ("a name with a slash", good.replace(NAMES[0], "../setup.exe")),
        ("a size of nothing", good.replace(" 1007 ", " 0 ")),
        ("a short sum", good.trim_end()[..good.len() - 3].to_string() + "\n"),
        ("a word too many", good.trim_end().to_string() + " more\n"),
        ("no last line feed", good.trim_end().to_string()),
        ("Windows line ends", good.replace('\n', "\r\n")),
    ] {
        assert_ne!(bad, good, "{what}: the test changes nothing");
        assert!(List::parse(&bad).is_none(), "{what}");
        assert!(behind(&mut Cursor::new(program(&bad, PLACE))).is_none(), "{what}, behind the program");
    }
    assert!(behind(&mut Cursor::new(program(&good, ""))).is_none(), "no place");
}

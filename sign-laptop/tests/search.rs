mod common;

use std::path::{Path, PathBuf};

use common::{Folder, Key};
use sign_laptop::key::Public;
use sign_laptop::search::{Found, chosen, find, unlock};
use sign_laptop::words::{self, Words};
use zeroize::Zeroizing;

fn right(found: Found) -> PathBuf {
    match found {
        Found::Right(file, _) => file,
        Found::Locked(file, _) => panic!("asks for a password: {}", file.display()),
        Found::Nothing(words) => panic!("{words:?}"),
    }
}

fn nothing(found: Found) -> Words {
    match found {
        Found::Nothing(words) => words,
        Found::Right(file, _) | Found::Locked(file, _) => panic!("found {}", file.display()),
    }
}

fn public(key: &Key) -> Public {
    Public::parse(&key.public).unwrap()
}

/// Looks in the usual place and its folder; a search beyond that ends the test.
fn near(key: &Key, place: &Path) -> Found {
    find(&key.behind(place), |_| panic!("no need to look on"))
}

/// Looks in the usual place, then in the whole of `elsewhere`.
fn far(key: &Key, place: &Path, elsewhere: &Path) -> Found {
    find(&key.behind(place), |search| search.trees(&[elsewhere.into()], &|| false))
}

#[test]
fn the_key_in_its_usual_place() {
    let (folder, key) = (Folder::new(), Key::new(""));
    let place = folder.write("usual/my.key", &key.secret);
    folder.write("usual/my.key.pub", &key.public);
    assert_eq!(right(near(&key, &place)), place);
}

#[test]
fn the_key_under_another_name_in_the_same_folder() {
    let (folder, key) = (Folder::new(), Key::new(""));
    folder.write("usual/a.txt", "x".repeat(348));
    folder.write("usual/old.key", &Key::new("").secret);
    let there = folder.write("usual/نئی کلید.txt", &key.secret);
    assert_eq!(right(near(&key, &folder.path("usual/my.key"))), there);
}

#[test]
fn the_key_in_another_folder() {
    let (folder, key) = (Folder::new(), Key::new(""));
    folder.write("home/pictures/big.jpg", "x".repeat(5000));
    folder.write("home/another.key", &Key::new("").secret);
    let there = folder.write("home/old things/laptop/keys/my.key", &key.secret);
    assert_eq!(right(far(&key, &folder.path("usual/my.key"), &folder.0)), there);
    // Another key in the usual place does not hide it either.
    let wrong = folder.write("usual/my.key", &Key::new("").secret);
    assert_eq!(right(far(&key, &wrong, &folder.path("home"))), there);
}

#[test]
fn folders_of_programs_are_left_out() {
    let (folder, key) = (Folder::new(), Key::new(""));
    let place = folder.path("usual/my.key");
    for skipped in ["Windows", "Program Files", "AppData", "node_modules"] {
        folder.write(&format!("home/{skipped}/my.key"), &key.secret);
    }
    assert_eq!(nothing(far(&key, &place, &folder.path("home"))), words::no_key(&place));
}

#[test]
fn stop_ends_the_search() {
    let (folder, key) = (Folder::new(), Key::new(""));
    folder.write("home/my.key", &key.secret);
    let place = folder.path("usual/my.key");
    let found = find(&key.behind(&place), |search| search.trees(std::slice::from_ref(&folder.0), &|| true));
    assert_eq!(nothing(found), words::no_key(&place));
}

/// The time ends before the whole of a large place was looked at. The upper folders of the other places must have had their turn.
#[test]
fn a_large_place_does_not_hide_the_others() {
    let (folder, key) = (Folder::new(), Key::new(""));
    for number in 0..30 {
        folder.write(&format!("large/{number}/a/b/c/letter.txt"), "x");
    }
    let there = folder.write("stick/old things/my.key", &key.secret);
    let looks = std::cell::Cell::new(0);
    let stop = || looks.replace(looks.get() + 1) == 40;
    let found = find(&key.behind(&folder.path("usual/my.key")), |search| search.trees(&["large", "stick"].map(|place| folder.path(place)), &stop));
    assert_eq!(right(found), there);
}

#[test]
fn each_reason_has_its_sentence() {
    let (folder, key) = (Folder::new(), Key::new(""));
    let nowhere = folder.path("nowhere/my.key");
    let empty = folder.path("empty");
    assert_eq!(nothing(far(&key, &nowhere, &empty)), words::no_key(&nowhere));

    let another = folder.write("a/my.key", &Key::new("").secret);
    assert_eq!(nothing(far(&key, &another, &empty)), words::another_key(&another));

    let damaged = folder.write("b/my.key", &key.secret[..340]);
    assert_eq!(nothing(far(&key, &damaged, &empty)), words::damaged_key(&damaged));

    folder.write("c/my.key.pub", &key.public);
    let gone = folder.path("c/my.key");
    assert_eq!(nothing(far(&key, &gone, &empty)), words::no_key(&gone), "only its public half is left");
    let public = folder.write("d/my.key", &key.public);
    assert_eq!(nothing(far(&key, &public, &empty)), words::public_half(&public));

    // What lies in the usual folder is told first, although a key elsewhere would come before it.
    assert_eq!(nothing(far(&key, &damaged, &folder.path("a"))), words::damaged_key(&damaged));
    // Nothing there: then the best that was found elsewhere.
    assert_eq!(nothing(far(&key, &nowhere, &folder.0)), words::another_key(&another));
}

#[cfg(unix)]
#[test]
fn a_file_of_another_account() {
    use std::os::unix::fs::PermissionsExt;
    let (folder, key) = (Folder::new(), Key::new(""));
    let place = folder.write("usual/my.key", &key.secret);
    std::fs::set_permissions(&place, std::fs::Permissions::from_mode(0o000)).unwrap();
    assert_eq!(nothing(near(&key, &place)), words::refused(&place));
    assert_eq!(nothing(chosen(&place, &public(&key))), words::refused(&place));
}

#[test]
fn a_file_that_a_person_chose() {
    let (folder, key) = (Folder::new(), Key::new(""));
    let file = |name: &str, content: &str| folder.write(name, content);
    let good = file("good.key", &key.secret);
    assert_eq!(right(chosen(&good, &public(&key))), good);
    let letter = file("letter.txt", "Dear all");
    assert_eq!(nothing(chosen(&letter, &public(&key))), words::not_a_key(&letter));
    let large = file("large.key", &("x".repeat(70_000) + &key.secret));
    assert_eq!(nothing(chosen(&large, &public(&key))), words::not_a_key(&large));
    let another = file("another.key", &Key::new("").secret);
    assert_eq!(nothing(chosen(&another, &public(&key))), words::another_key(&another));
    let half = file("half.pub", &key.public);
    assert_eq!(nothing(chosen(&half, &public(&key))), words::public_half(&half));
}

#[test]
fn a_key_with_a_password() {
    let (folder, key) = (Folder::new(), Key::new("right"));
    let place = folder.write("usual/my.key", &key.secret);
    let Found::Locked(file, locked) = near(&key, &place) else { panic!("this key has a password") };
    assert_eq!(file, place);

    let run = |answers: &[Option<&str>]| {
        let (mut asked, mut answers) = (Vec::new(), answers.iter());
        let end = unlock(&locked, |sentence| {
            asked.push(sentence.to_string());
            answers.next().expect("one question too many").map(|typed| Zeroizing::new(typed.to_string()))
        });
        assert!(answers.next().is_none(), "one question too few");
        (end.map(|secret| secret.belongs_to(&public(&key))), asked)
    };
    const FIRST: &str = words::PASSWORD;
    const EMPTY: &str = words::PASSWORD_EMPTY;
    const WRONG: &str = words::PASSWORD_WRONG;
    assert_eq!(run(&[Some("right")]), (Ok(true), vec![FIRST.into()]));
    assert_eq!(run(&[Some(""), Some("Right"), Some(""), Some("right")]), (Ok(true), [FIRST, EMPTY, WRONG, EMPTY].map(String::from).to_vec()));
    assert_eq!(run(&[Some("a"), Some("b"), Some("c")]), (Err(words::password_wrong_three_times()), [FIRST, WRONG, WRONG].map(String::from).to_vec()));
    assert_eq!(run(&[None]), (Err(words::password_missing()), vec![FIRST.into()]));
}

/// The public half beside a key with a password tells which key it is, before anybody types something.
#[test]
fn no_question_about_the_password_of_another_key() {
    let (folder, key, other) = (Folder::new(), Key::new("one"), Key::new("two"));
    let wrong = folder.write("usual/my.key", &other.secret);
    folder.write("usual/my.key.pub", &other.public);
    assert_eq!(nothing(far(&key, &wrong, &folder.path("empty"))), words::another_key(&wrong));

    let there = folder.write("home/z.key", &key.secret);
    folder.write("home/z.key.pub", &key.public);
    folder.write("home/a.key", &Key::new("three").secret);
    let Found::Locked(file, _) = far(&key, &wrong, &folder.path("home")) else { panic!("this key has a password") };
    assert_eq!(file, there);
}

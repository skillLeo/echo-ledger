//! Everything the program says, in one place. One plain sentence first, then what to do. No message can hold a part of a key:
//! the only things from outside that go into one are the list's own words and the place of a file.

use std::path::Path;

use crate::list::List;

pub const PHOTO: &str = "If you are not sure, send a photo of this window into the chat.";
pub const KEY_STAYS: &str = "Your key stays on this computer. The program only reads it.";
pub const PASSWORD: &str = "The key file has a password. Please type it.";
pub const PASSWORD_EMPTY: &str = "Please type the password of the key file first.";
pub const PASSWORD_WRONG: &str = "This password is not right. Please try again.";

/// The large line of a window, and what stands under it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Words {
    pub main: String,
    pub text: String,
}

fn words(main: &str, text: String) -> Words {
    Words { main: main.into(), text }
}

pub fn start(list: &List) -> Words {
    let mut text = format!("Is this the same code as in the chat?\n\nVersion {}, three files:", list.version);
    for item in &list.items {
        text += &format!("\n{} ({})", item.name, item.slot.for_people());
    }
    words(&format!("Code: {}", list.code_for_people()), text)
}

pub fn stopped() -> Words {
    words("Nothing was signed.", "If the code was not the same, please write that into the chat.".into())
}

pub fn broken_list() -> Words {
    words("This program file is not complete.", "Please download the zip again and start the program from there.".into())
}

pub fn already_open() -> Words {
    words("The program is already open.", "Please look for its other window.".into())
}

pub fn looking() -> Words {
    words("I am looking for the key file.", "It is not in its usual place. This can take a minute.".into())
}

pub fn password_wrong_three_times() -> Words {
    words(
        "The password was not right three times.",
        "Nothing was signed. If you are sure about the password, the key file is damaged.".into(),
    )
}

pub fn password_missing() -> Words {
    words("Nothing was signed.", "The key file needs its password. Start the program again when you know it.".into())
}

pub fn no_key(place: &Path) -> Words {
    let text = format!("It should be here:\n{}\n\nIf you know where it is, please choose it yourself.", place.display());
    words("I did not find the key file.", text)
}

pub fn refused(file: &Path) -> Words {
    let text = format!("Please sign in to Windows with the account that made the key, and start the program again.\n\n{}", file.display());
    words("Windows does not let me open the key file.", text)
}

pub fn unreadable(file: &Path, error: &std::io::Error) -> Words {
    words("I could not read the key file.", format!("Nothing was signed. Windows says: {error}\n\n{}", file.display()))
}

pub fn another_key(file: &Path) -> Words {
    let text = format!("The apps would refuse its signatures, so nothing was signed.\n\n{}", file.display());
    words("This is a key, but not the key of the EchoLedger apps.", text)
}

pub fn damaged_key(file: &Path) -> Words {
    let text = format!("A part of it is missing or was changed, so nothing was signed.\n\n{}", file.display());
    words("The key file is damaged.", text)
}

pub fn public_half(file: &Path) -> Words {
    let text = format!("I need the other file. It has the same name, but without .pub at the end.\n\n{}", file.display());
    words("This file is only the public half of the key.", text)
}

pub fn not_a_key(file: &Path) -> Words {
    words("This file is not a key file.", format!("Nothing was signed.\n\n{}", file.display()))
}

pub fn own_check_failed() -> Words {
    words("My own check of the signatures failed.", "So I give you no text. Please send a photo of this window into the chat.".into())
}

pub fn unexpected(place: &str) -> Words {
    words("The program stopped because of an error.", format!("Please send a photo of this window into the chat.\n\nPlace: {place}"))
}

/// `copied`: the text is on the clipboard. `file`: the text's name on the desktop, if Windows let the program write it there.
/// `key`: where the key was, if that was not its usual place.
pub fn done(copied: bool, file: Option<&str>, key: Option<&Path>) -> Words {
    let mut text = String::from(if copied {
        "The text is copied. Send it to yourself, then paste it into the chat. It is no secret."
    } else {
        "Please copy the text from the window that opened, send it to yourself, then paste it into the chat. It is no secret."
    });
    match file {
        Some(file) => text += &format!("\n\nIt is also on your desktop:\n{file}"),
        None => text += "\n\nWindows did not let me write it to your desktop.",
    }
    if let Some(key) = key {
        text += &format!("\n\nThe key was in another place:\n{}", key.display());
    }
    words("Done. The three files are signed.", text)
}

//! Work that may break without taking the app with it. A panic is caught where it is, and only the place in the code is
//! told: its text can hold what the work was busy with, and here that is what people said.
//!
//! What can't be caught (no memory, a full stack, a fault in code that is not Rust) ends the app. Kotlin notices that at
//! the next start (`LibraryMark`).

use std::cell::Cell;
use std::panic::{self, AssertUnwindSafe, Location};
use std::sync::Once;

thread_local! {
    static PLACE: Cell<Option<String>> = const { Cell::new(None) };
}

/// From now on a panic prints nothing: Rust would write its text to the phone's log before anybody can catch it. The
/// hook belongs to this library alone.
pub fn listen() {
    static ONCE: Once = Once::new();
    ONCE.call_once(|| panic::set_hook(Box::new(|info| PLACE.set(Some(place(info.location()))))));
}

/// What `work` gives, or where it broke.
pub fn guarded<T>(work: impl FnOnce() -> T) -> Result<T, String> {
    listen();
    panic::catch_unwind(AssertUnwindSafe(work)).map_err(|_text| PLACE.take().unwrap_or_else(|| place(None)))
}

/// `keeper/line.rs:120`: the file and its folder. What stands before them can hold the name of whoever built the library.
fn place(at: Option<&Location<'_>>) -> String {
    let Some(at) = at else { return "an unknown place".to_string() };
    let folder = at.file().rmatch_indices(['/', '\\']).nth(1).map_or(0, |(end, _)| end + 1);
    format!("{}:{}", &at.file()[folder..], at.line())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_the_place_is_told() {
        let broke = guarded(|| -> u8 { panic!("fifty percent on Sunday") }).unwrap_err();
        assert!(broke.starts_with("src/fault.rs:"), "{broke}");
        assert_eq!(guarded(|| 7), Ok(7), "and the thread goes on");
        assert_eq!(place(None), "an unknown place");
    }
}

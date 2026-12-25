//! One call's record (docs/MADAD_CONTRACT.md). The app that records gives this crate what was heard and what the
//! relay found; it gets back the numbered messages for every reader and the work to hand out. Only this part sets
//! `seq`, `at_ms` and `rev`, and only it holds the whole lines. README.md shows what goes in and what comes out.
//!
//! `record` stands alone: the shapes of the contract, for every part that reads or makes them. `way` stands between the
//! record and the relay: what is said to it beside the sound, and what of its answers reaches the record.
//!
//! No clock, no thread, no network, no logging: the app says what time it is. So the same inputs always give the same
//! messages, and the phone's twin passes the same test files.
//!
//! None of the types that hold words has `Debug`: the words of a call never reach a log or a panic message by accident.

mod edges;
pub mod facts;
pub mod input;
pub mod json;
pub mod keeper;
pub mod output;
pub mod record;
pub mod way;

/// The version of docs/MADAD_CONTRACT.md that this crate writes. An app says it in `call.state`.
pub const CONTRACT: &str = "1.7.0";

pub use input::Input;
pub use keeper::{Keeper, Now, Settings};
pub use output::{Job, Message, Out};

#[cfg(test)]
mod tests {
    #[test]
    fn it_says_the_version_that_the_contract_has() {
        let contract = std::fs::read_to_string("../../docs/MADAD_CONTRACT.md").expect("the contract");
        let title = contract.lines().next().unwrap_or_default();
        assert!(title.ends_with(&format!(" version {}", super::CONTRACT)), "`{title}`, and CONTRACT is {}", super::CONTRACT);
    }
}

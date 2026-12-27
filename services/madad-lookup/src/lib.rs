//! A question about a public fact during a call ("What is the VAT in Saudi Arabia?"), answered from the web.
//!
//! 1. [`Search::from_question`]: recognises one of 15 public subjects and writes the search from a table. No word of the
//!    call leaves, and a question with a word nobody knows here starts no search.
//! 2. [`look_up`]: one request to one address, at most two tries, 6 seconds in all.
//! 3. The answer is a value read by our own number reader from the sentence a page is quoted with, or a [`Why`]: "I am
//!    not sure". Nothing the model wrote is ever shown.
//!
//! No logging: the caller logs [`NoSearch::word`] or [`Why::word`], which are closed lists.

mod answer;
mod company;
mod data;
mod lookup;
mod phrases;
mod question;
mod request;

pub use answer::{Bound, Found, Rule, SearchError, Value, Why, quoted};
pub use company::{Company, Door, NoConnection, Reply};
pub use data::{Kind, Names};
pub use lookup::{LIMIT, Outcome, Spent, look_once, look_up};
pub use question::{Date, NoSearch, Search};
pub use request::{Settings, Sites};

//! Two things that were only measured with a pretend model, once with the real one: "What did I miss?" (`real/minutes.rs`) and the
//! questions to the web (`real/public.rs`). The answers are kept and paid as in `real_answers.rs` (`real/mod.rs`).
//!
//! The tests here are free. The real runs are started by `tools/madad-real-answers/more.sh`.

#[path = "real/call.rs"]
mod call;
mod checks;
mod common;
#[path = "real/company.rs"]
mod company;
mod hearing;
#[path = "real/minutes.rs"]
mod minutes;
mod phone;
#[path = "real/public.rs"]
mod public;
mod real;

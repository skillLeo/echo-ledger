//! A panic of our own code ends the whole app in a release build, once the hooks before it have written it down or sent
//! their report. The compiler could do that by itself (`panic = "abort"`), but then nothing in the app can catch what the
//! system throws either: on a Mac the web view library catches the exception it gets for an answer to a page that is gone
//! already, and in such a build that catch does nothing. A page that was loaded again at the wrong moment ended the app,
//! and a recording with it. So panics unwind (`panic = "unwind"`, Cargo.toml), and the last hook ends the app here.
//!
//! Work that may break without the app ([`crate::madad::apart`]) keeps its panics from this hook.

/// The last hook: what was there before hears of the panic first, then the app ends. Called first of all in
/// [`crate::run`], so every hook set later stands in front of this one.
pub fn end_the_app() {
    let before = std::panic::take_hook();
    std::panic::set_hook(Box::new(move |info| {
        before(info);
        std::process::abort();
    }));
}

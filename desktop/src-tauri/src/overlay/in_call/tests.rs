use super::*;
use crate::overlay::{ASSIST, DICTATION, OVERLAY, PILL};

fn code(path: &str) -> String {
    std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join(path)).unwrap_or_else(|e| panic!("{path}: {e}"))
}

fn body<'a>(text: &'a str, head: &str) -> &'a str {
    let from = &text[text.find(head).unwrap_or_else(|| panic!("{head} not found"))..];
    &from[..from.find("\n}\n").unwrap_or(from.len())]
}

#[test]
fn in_a_call_one_pop_up_waits_while_the_other_shows_and_the_rest_always_show() {
    assert!(must_wait(MIC_PROMPT, true, &[REVIEW]), "the prompt waits for the after-call window");
    assert!(must_wait(REVIEW, true, &[MIC_PROMPT, PILL, OVERLAY]), "and the other way round");
    assert!(!must_wait(REVIEW, true, &[REVIEW]), "the same window asked for again never waits for itself");
    assert!(!must_wait(MIC_PROMPT, true, &[PILL, OVERLAY, ASSIST, DICTATION]), "the pill, the captions, the card and dictation never hold a pop-up back");
    assert!(!must_wait(MIC_PROMPT, false, &[REVIEW]), "outside a call (or with the flag off) both show");
    for always in [OVERLAY, ASSIST, PILL, DICTATION] {
        assert!(!must_wait(always, true, &[REVIEW, MIC_PROMPT]), "{always} never waits");
    }
    assert_eq!(PANELS, [REVIEW, MIC_PROMPT]);
}

#[test]
fn the_waiting_pop_ups_keep_their_turn_and_their_newest_content() {
    let mut queue = VecDeque::new();
    queued(&mut queue, MIC_PROMPT, "ask", 1);
    queued(&mut queue, REVIEW, "after_call", 2);
    queued(&mut queue, MIC_PROMPT, "ask", 3);
    let order: Vec<_> = queue.iter().map(|(l, r, v)| (*l, *r, *v)).collect();
    assert_eq!(order, [(MIC_PROMPT, "ask", 3), (REVIEW, "after_call", 2)], "first come first served, the newest content kept");
}

#[test]
fn after_the_call_the_newest_three_notifications_show_in_the_order_they_came() {
    assert_eq!(shown_after(vec![1, 2, 3, 4, 5]), [3, 4, 5]);
    assert_eq!(shown_after(vec![1, 2]), [1, 2]);
    assert_eq!(shown_after(Vec::<u8>::new()), Vec::<u8>::new());
    assert_eq!(SHOWN_AFTER, 3);
}

#[test]
fn the_pop_ups_and_the_notifications_go_through_here() {
    let overlay = code("src/overlay/mod.rs");
    let after = body(&overlay, "pub fn show_after_call(");
    assert!(after.contains("in_call::forget(REVIEW, \"after_call\");"), "{after}");
    let waits = after.find("if in_call::waits(app, REVIEW, \"after_call\", move || show_after_call(&later, &newest)) {").expect("waits");
    assert!(waits < after.find("let asked = AFTER_CALL_SHOWN").unwrap(), "nothing counted while it waits");
    let prompt = body(&overlay, "pub fn show_prompt<");
    assert!(prompt.find("if in_call::waits(app, MIC_PROMPT, \"ask\", move || show_prompt(&later, kept)) {").unwrap() < prompt.find("lifecycle::show(app, MIC_PROMPT, \"ask\");").unwrap());
    let ask = body(&overlay, "pub fn show_ask<");
    assert!(ask.find("if in_call::waits(app, REVIEW, \"ask\", move || show_ask(&later, payload)) {").unwrap() < ask.find("lifecycle::show(app, REVIEW, \"ask\");").unwrap());
    // Each window let go makes room for the next, and a show no longer wanted stops waiting.
    let lifecycle = code("src/lifecycle.rs");
    assert!(body(&lifecycle, "pub fn hide(app: &AppHandle,").contains("overlay::in_call::hidden(app, label, reason);"));
    // A notification waits for the call's end after a whole-screen share's hold, before the system is asked.
    let notifications = code("src/notifications.rs");
    let show = body(&notifications, "pub fn show(");
    let (share, call, system) = (
        show.find("crate::privacy::notifications_held(app)").unwrap(),
        show.find("if crate::overlay::in_call::holds(app, move || {").unwrap(),
        show.find("app.notification().builder()").unwrap(),
    );
    assert!(share < call && call < system, "{show}");
}

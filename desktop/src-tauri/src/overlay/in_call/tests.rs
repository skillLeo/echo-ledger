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
    // Both on the screen since before the call: what one of them shows changes in place, it does not wait for the other.
    assert!(!must_wait(MIC_PROMPT, true, &[REVIEW, MIC_PROMPT]), "a prompt in the place of the one that shows");
    assert!(!must_wait(REVIEW, true, &[REVIEW, MIC_PROMPT]), "the after-call card's next state");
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
    let prompt = body(&overlay, "pub fn put_prompt(");
    assert!(prompt.find("if in_call::waits(app, MIC_PROMPT, \"ask\", move || put_prompt(&later, kept)) {").unwrap() < prompt.find("lifecycle::show(app, MIC_PROMPT, \"ask\");").unwrap());
    let ask = body(&overlay, "fn put_ask(");
    assert!(ask.find("if in_call::waits(app, REVIEW, \"ask\", move || put_ask(&later, kept)) {").unwrap() < ask.find("lifecycle::show(app, REVIEW, \"ask\");").unwrap());
    // One that waited its turn shows only if its window is still its own: over by then, or another asked for since, never.
    for show in [prompt, ask] {
        assert!(show.find("if !window.is(&payload.id) {\n        return;\n    }").expect("whose window it is") < show.find("in_call::waits(").unwrap(), "{show}");
    }
    // Each window let go makes room for the next, and a show no longer wanted stops waiting.
    let lifecycle = code("src/lifecycle.rs");
    assert!(body(&lifecycle, "pub fn hide(app: &AppHandle,").contains("overlay::in_call::hidden(app, label, reason);"));
    // A notification waits for the call's end before the system is asked; once let go it never waits for the call
    // again, only for a whole-screen share.
    let notifications = code("src/notifications.rs");
    let show = body(&notifications, "pub fn show(");
    let call = show.find("if waits_for_call(category) && crate::overlay::in_call::on(app) {").unwrap();
    assert!(call < show.find("show_now(app, settings, category, title, body)").unwrap(), "{show}");
    assert!(show.contains("crate::overlay::in_call::holds(app, move || held.release())"), "{show}");
    let now = body(&notifications, "fn show_now(");
    assert!(!now.contains("in_call"), "{now}");
    assert!(now.find("crate::privacy::notifications_held(app)").unwrap() < now.find("app.notification().builder()").unwrap(), "{now}");
    assert!(body(&notifications, "    fn release(self) {").contains("show_now(&self.app,"));
    let in_call = code("src/overlay/in_call.rs");
    let holds = body(&in_call, "pub fn holds(");
    assert!(holds.contains("held.0 = shown_after(std::mem::take(&mut held.0));"), "only the newest are kept while held: {holds}");
}

#[test]
fn the_test_button_s_notification_shows_at_once_in_a_call_and_waits_only_for_a_whole_screen_share() {
    use crate::notifications::{Category, waits_for_call};
    // Settings tests the Other kind, which waits for a call's end like most: the button has its own way past that.
    assert!(waits_for_call(Category::Other));
    let commands = code("src/commands.rs");
    let button = body(&commands, "pub fn notification_test(");
    assert!(button.contains("crate::notifications::show_test(&app, &settings, category)"), "{button}");
    assert!(!button.contains("notifications::show("), "never through the call's hold: {button}");
    let notifications = code("src/notifications.rs");
    let test = body(&notifications, "pub fn show_test(");
    assert!(test.contains("show_now(app, settings, category, &title, &body)"), "the share's hold stays: {test}");
    assert!(!test.contains("in_call") && !test.contains("waits_for_call"), "{test}");
    // Nothing else skips the hold: only the button calls it.
    let callers = |path: &str| code(path).matches("notifications::show_test(").count();
    assert_eq!((callers("src/commands.rs"), callers("src/actions.rs"), callers("src/activity.rs")), (1, 0, 0));
}

#[test]
fn call_capture_and_account_notices_never_wait_and_a_held_one_follows_the_account_and_the_lock() {
    use crate::notifications::{Category, Release, released, waits_for_call};
    for category in Category::ALL {
        assert_eq!(waits_for_call(category), !matches!(category, Category::CallCapture | Category::Account), "{category:?}");
    }
    let one = crate::owner::Owner { server: "https://a.test".into(), email: Some("a@a.test".into()) };
    let other = crate::owner::Owner { email: Some("b@a.test".into()), ..one.clone() };
    assert_eq!(released(Some(&one), Some(&one), false), Release::AsItWas);
    assert_eq!(released(Some(&one), Some(&one), true), Release::Locked, "locked meanwhile: the lock's words");
    assert_eq!(released(Some(&one), None, false), Release::Drop, "signed out meanwhile");
    assert_eq!(released(Some(&one), Some(&other), false), Release::Drop, "another account signed in meanwhile");
    assert_eq!(released(None, None, false), Release::AsItWas, "not signed in either time (the Test button)");
    assert_eq!(crate::activity::LOCKED_TEXT.1, "New activity. Unlock EchoLedger to see it.");
    // Signed in means a token: a sign-out keeps account.json for the uploads it left.
    let notifications = code("src/notifications.rs");
    assert!(body(&notifications, "pub fn signed_in(").contains("state.is_paired().then(|| state.owner()).flatten()"));
    assert!(!notifications.contains("state.owner().as_ref()") && !notifications.contains("|state| state.owner()"), "only signed_in reads the account");
}

#[test]
fn a_sign_in_notice_read_with_others_in_a_call_still_shows_at_once_and_only_to_its_account() {
    use crate::notifications::{Category, waits_for_call};
    let item = |id: &str, kind: &str| -> crate::activity::ActivityItem { serde_json::from_value(serde_json::json!({ "id": id, "kind": kind })).unwrap() };
    let groups = crate::activity::account_apart(vec![item("a1", "transcript_ready"), item("a2", "sign_in"), item("a3", "views_ready"), item("a4", "security")]);
    let ids: Vec<Vec<&str>> = groups.iter().map(|g| g.iter().map(|i| i.id.as_str()).collect()).collect();
    assert_eq!(ids, [vec!["a2", "a4"], vec!["a1", "a3"]], "the account items apart, first");
    let categories: Vec<Category> = groups.iter().map(|g| crate::activity::category_of(g)).collect();
    assert_eq!(categories, [Category::Account, Category::Other]);
    assert!(!waits_for_call(categories[0]) && waits_for_call(categories[1]));
    assert_eq!(crate::activity::account_apart(vec![item("a1", "transcript_ready")]).len(), 1, "no empty group");
    assert!(crate::activity::account_apart(Vec::new()).is_empty());
    // The poll shows nothing once the account it read for is not the one signed in, and each group on its own.
    let actions = code("src/actions.rs");
    let poll = &actions[actions.find("let asked_for = state.owner();").unwrap()..];
    let check = poll.find("if crate::notifications::signed_in(&state) != asked_for {").expect("the account check");
    let groups = poll.find("for group in crate::activity::account_apart(shown) {").expect("the groups");
    assert!(check < groups && groups < poll.find("crate::notifications::show(app, &settings, category, &title, &body);").unwrap());
}

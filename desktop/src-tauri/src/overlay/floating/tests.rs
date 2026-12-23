use super::*;
use crate::overlay::compact::{
    ASSIST_BOX, BoxSize, CAPTIONS_BOX, EDGE_MARGIN, FloatPlaces, FloatSpot, STACK_GAP, TAB_HEIGHT, body_on, display_key, float_box, frame_on,
    let_go, local_work, opening, remember, window_size,
};
use FloatKind::{Assist, Captions};
use FloatSize::{L, M, S};

/// A 1440 x 900 Mac display under a 25 pt menu bar (points: one unit per CSS px).
const MAC: WorkArea = WorkArea { x: 0, y: 25, w: 1440, h: 875 };
/// A Windows display at 150 % to the right of a 1920 px one, its taskbar 72 px high: physical px.
const WIN: WorkArea = WorkArea { x: 1920, y: 0, w: 2880, h: 1728 };
const TAB: f64 = TAB_HEIGHT + TAB_GAP;

fn r(x: f64, y: f64, width: f64, height: f64) -> Rect {
    Rect { x, y, width, height }
}

fn code(path: &str) -> String {
    std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join(path)).unwrap_or_else(|e| panic!("{path}: {e}"))
}

/// The text of the function that starts with `head` in `text`, up to its closing brace at the start of a line.
fn body<'a>(text: &'a str, head: &str) -> &'a str {
    let from = &text[text.find(head).unwrap_or_else(|| panic!("{head} not found"))..];
    &from[..from.find("\n}\n").unwrap_or(from.len())]
}

#[test]
fn a_body_and_its_frame_go_both_ways_on_a_mac_and_on_a_scaled_windows_display() {
    let body = r(996.0, 56.0, 420.0, 76.0);
    // A Mac: points, the tab strip above the body, shadow room each side and below.
    let (at, size) = frame_on(body, MAC, 1.0);
    assert_eq!(at, (996 - 24, 25 + 56 - 32));
    assert_eq!(size, (468.0, 32.0 + 76.0 + 40.0));
    assert_eq!(body_on(at, (468, 148), MAC, 1.0), body);
    // Windows at 150 %: physical px from the display's own top-left, the size in CSS px.
    let (at, size) = frame_on(body, WIN, 1.5);
    assert_eq!(at, (1920 + 1458, 36));
    assert_eq!(size, (468.0, 148.0));
    assert_eq!(body_on(at, (702, 222), WIN, 1.5), body);
    assert_eq!(local_work(WIN, 1.5), r(0.0, 0.0, 1920.0, 1152.0));
    assert_eq!(local_work(MAC, 1.0), r(0.0, 0.0, 1440.0, 875.0));
}

#[test]
fn a_window_opens_at_s_top_right_the_first_time_and_the_card_under_the_captions() {
    let work = local_work(MAC, 1.0);
    let display = display_key(MAC);
    let none = FloatPlaces::default();
    let captions = opening(Captions, &none, display, work, (false, false));
    assert_eq!(captions.size, Some(S));
    assert_eq!(captions.body, r(1440.0 - EDGE_MARGIN - 420.0, EDGE_MARGIN + TAB, 420.0, 76.0));
    let card = opening(Assist, &none, display, work, (false, false));
    assert_eq!(card.size, Some(S));
    assert_eq!(card.body, r(1440.0 - EDGE_MARGIN - 320.0, captions.body.y + 76.0 + STACK_GAP + TAB, 320.0, 120.0));
    // Urdu captions are taller at S, and the card goes under them.
    let urdu = opening(Captions, &none, display, work, (true, false));
    assert_eq!(urdu.body.size(), BoxSize { width: 420.0, height: 92.0 });
    assert_eq!(opening(Assist, &none, display, work, (true, false)).body.y, urdu.body.y + 92.0 + STACK_GAP + TAB);
}

#[test]
fn each_display_opens_the_window_where_it_was_left_there_at_its_size() {
    let work = local_work(MAC, 1.0);
    let display = display_key(MAC);
    let other = display_key(WIN);
    let mut places = FloatPlaces::default();
    places.captions = remember(&places.captions, display, r(40.0, 500.0, 520.0, 120.0), Some(M));
    places.captions = remember(&places.captions, other, r(100.0, 100.0, 640.0, 260.0), Some(L));
    let here = opening(Captions, &places, display, work, (false, false));
    assert_eq!((here.body, here.size), (r(40.0, 500.0, 520.0, 120.0), Some(M)));
    // The card has no place on this display: its default, under where the captions open by default, at their size here.
    let card = opening(Assist, &places, display, work, (false, false));
    assert_eq!(card.body.y, EDGE_MARGIN + TAB + 120.0 + STACK_GAP + TAB);
    // An M kept in English opens in Urdu at Urdu M, grown from its nearest corner (bottom left: upwards).
    let urdu = opening(Captions, &places, display, work, (true, false));
    assert_eq!(urdu.body, r(40.0, 500.0 + 120.0 - 128.0, 520.0, 128.0));
    // A display it was never on: the default place at S.
    let new = opening(Captions, &places, [0, 0, 1280, 800], work, (false, false));
    assert_eq!(new.size, Some(S));
    // A dragged size is kept, within the limits of a display that got smaller.
    places.assist = remember(&places.assist, display, r(24.0, 400.0, 900.0, 600.0), None);
    let small = r(0.0, 0.0, 800.0, 600.0);
    let card = opening(Assist, &places, display, small, (false, false));
    assert_eq!(card.size, None);
    assert_eq!(card.body.size(), BoxSize { width: 800.0 - 2.0 * EDGE_MARGIN, height: 600.0 - 2.0 * EDGE_MARGIN - TAB });
    assert!(card.body.x >= 0.0 && card.body.x + card.body.width <= 800.0 && card.body.y >= TAB && card.body.y + card.body.height <= 600.0, "{card:?}");
}

#[test]
fn a_corner_let_go_stays_between_s_and_the_display_and_names_the_size_it_matches() {
    let work = local_work(MAC, 1.0);
    // Pulled smaller than S: S, which is named.
    assert_eq!(let_go(Assist, r(600.0, 300.0, 100.0, 50.0), work, false), (r(600.0, 300.0, 320.0, 120.0), Some(S)));
    // Urdu captions: never shorter than Urdu S.
    assert_eq!(let_go(Captions, r(600.0, 300.0, 300.0, 40.0), work, true).0.size(), BoxSize { width: 420.0, height: 92.0 });
    // A size of its own.
    assert_eq!(let_go(Captions, r(600.0, 300.0, 500.4, 199.6), work, false), (r(600.0, 300.0, 500.0, 200.0), None));
    // Exactly M by hand is M.
    assert_eq!(let_go(Assist, r(300.0, 300.0, ASSIST_BOX[1].width, ASSIST_BOX[1].height), work, false).1, Some(M));
    // Larger than the display less its margins: as large as that, kept on it.
    let (body, size) = let_go(Captions, r(-100.0, 0.0, 3000.0, 2000.0), work, false);
    assert_eq!(body.size(), BoxSize { width: 1440.0 - 48.0, height: 875.0 - 48.0 - TAB });
    assert_eq!(size, None);
    assert!(body.x >= 0.0 && body.y >= TAB, "{body:?}");
}

#[test]
fn the_tab_counts_with_the_gap_under_it_and_a_tab_without_a_size_is_none() {
    assert_eq!(tab_rect(300.0, 0.0, 120.0, 26.0), Some(r(300.0, 0.0, 120.0, 26.0)));
    assert_eq!(tab_band(r(300.0, 0.0, 120.0, 26.0)), RectPx { x: 300.0, y: 0.0, w: 120.0, h: 32.0, edge: None });
    for (w, h) in [(0.0, 26.0), (120.0, 0.0), (-1.0, 26.0), (f64::NAN, 26.0), (f64::INFINITY, 26.0)] {
        assert_eq!(tab_rect(0.0, 0.0, w, h), None, "{w} x {h}");
    }
    assert_eq!(tab_rect(f64::NAN, 0.0, 120.0, 26.0), None);
}

#[test]
fn a_drop_glides_as_the_pill_does_and_jumps_under_reduce_motion() {
    let steps = glide_steps((0, 0), (100, 40), false);
    assert_eq!(steps.len(), 9);
    assert_eq!(steps.last(), Some(&(100, 40)));
    assert_eq!(glide_steps((0, 0), (100, 40), true), vec![(100, 40)]);
    assert_eq!(glide_steps((5, 5), (5, 5), false), vec![(5, 5)]);
}

#[test]
fn a_window_is_small_by_default_only_when_built_so_and_keeps_its_language() {
    // The two windows' state is shared: one test changes it and puts it back.
    let before = *LIVES.lock().unwrap();
    with(Captions, |l| *l = Life { on: true, urdu: true, ..Life::NEW });
    with(Assist, |l| *l = Life::NEW);
    assert!(on(crate::overlay::OVERLAY));
    assert!(!on(crate::overlay::ASSIST), "built with the flag off");
    assert!(!on(crate::overlay::PILL) && !on(crate::overlay::REVIEW) && !on(crate::overlay::DICTATION));
    // Built at Urdu S with its tab and shadow room; the card has one size of its own then.
    let s = window_size(float_box(Captions, S, true));
    assert_eq!(build_size(crate::overlay::OVERLAY), Some((s.width, s.height)));
    assert_eq!(least(crate::overlay::OVERLAY), Some((468.0, 32.0 + 92.0 + 40.0)));
    assert_eq!(build_size(crate::overlay::ASSIST), None);
    assert_eq!(languages(), (true, false));
    // The tab's band only for a window small by default whose page sent it.
    assert_eq!(tab_region(crate::overlay::OVERLAY), None);
    with(Captions, |l| l.tab = Some(r(300.0, 0.0, 120.0, 26.0)));
    with(Assist, |l| l.tab = Some(r(1.0, 1.0, 1.0, 1.0)));
    assert_eq!(tab_region(crate::overlay::OVERLAY).map(|b| b.h), Some(32.0));
    assert_eq!(tab_region(crate::overlay::ASSIST), None);
    *LIVES.lock().unwrap() = before;
}

#[test]
fn the_sizes_are_the_ones_part_one_checks_against_the_page() {
    // compact.rs's numbers are compared with compactFloating.ts by tests/compact_floating.rs; these use them, never their own.
    assert_eq!(float_box(Captions, S, false), CAPTIONS_BOX[0]);
    assert_eq!(float_box(Assist, L, false), ASSIST_BOX[2]);
    let text = code("src/overlay/floating.rs");
    let own = text[..text.find("#[cfg(test)]").unwrap()].to_string();
    for number in ["420.0", "320.0", "76.0", "120.0", "24.0", "16.0", "18.0"] {
        assert!(!own.contains(number), "floating.rs types {number} itself");
    }
}

#[test]
fn a_window_built_under_the_flag_takes_its_frame_and_place_from_here_and_stays_out_of_the_stack() {
    let overlay = code("src/overlay/mod.rs");
    let create = body(&overlay, "pub fn create_overlay<");
    let latch = create.find("let compact = floating::latch(app, label);").expect("the flag read as the window is built");
    assert!(latch < create.find("let kept = match label {").unwrap(), "{create}");
    assert!(create.contains("OVERLAY if !compact => setup.caption_place,") && create.contains("ASSIST if !compact => setup.assist_card_place,"), "{create}");
    assert!(create.contains("(OVERLAY | ASSIST, _) if compact => floating::build_size(label).unwrap_or(ASSIST_SIZE),"), "{create}");
    let open = create.find("OVERLAY | ASSIST if floating::open(&window) => {}").expect("opened by floating");
    assert!(open < create.find("OVERLAY | ASSIST if place::restore(&window, kept) => {}").unwrap(), "{create}");
    // Never in the pill's stack, always kept clear of.
    let restack = body(&overlay, "fn restack<");
    assert!(restack.contains("let own_place = |label: &str| OWN_PLACE.contains(&label) || floating::on(label);"), "{restack}");
    assert!(restack.contains(".filter(|l| own_place(l) || placed_by_person(l))") && restack.contains(".filter(|l| !own_place(l))"), "{restack}");
    assert!(restack.contains("(own_place(l), *frame)"), "{restack}");
    // The caption settings no longer size them, the card's content no longer sets its height.
    assert!(body(&overlay, "pub fn resize_captions<").contains("if floating::on(OVERLAY) {\n        return;\n    }"));
    let privacy = code("src/privacy/mod.rs");
    assert!(body(&privacy, "fn resize_open_captions<").contains("if crate::overlay::floating::on(crate::overlay::OVERLAY) {\n        return;\n    }"));
    assert!(code("src/overlay/follow.rs").contains("if super::drag::holds(ASSIST) || super::floating::on(ASSIST) || view.is_nan() || view <= 0.0 {"));
    // Moved to the other display: where it was left there.
    assert!(body(&overlay, "pub fn move_to_other_display<").contains("if floating::open_on_display(&window, area, scale) {\n            continue;\n        }"));
    // The poll tells the page the pointer over the body or the tab.
    let poll = body(&overlay, "pub fn spawn_clickthrough_poll<");
    assert!(poll.contains("floating::pointer(&app, label, (regions.contains_key(label) && !want_ignore) || over_tab);"), "{poll}");
}

#[test]
fn a_drop_a_corner_and_reset_go_through_here_for_a_window_small_by_default() {
    let place = code("src/overlay/place.rs");
    let dropped = body(&place, "pub fn dropped<");
    assert!(dropped.contains("if super::floating::dropped(app, label, from) {\n        return;\n    }"), "{dropped}");
    let resize = body(&place, "pub fn start_resize<");
    assert!(resize.contains("let least = super::floating::least(label).unwrap_or_else(|| min_size(label));"), "{resize}");
    assert!(resize.contains("if last != start && !super::floating::let_go(&app, label) {"), "{resize}");
    let reset = body(&place, "pub fn reset<");
    assert!(reset.contains("s.floating_places.captions.clear();") && reset.contains("s.floating_places.assist.clear();"), "{reset}");
    let reopen = reset.find("if super::floating::reopen(&window) {").expect("reset reopens");
    assert!(reset.find("let _ = app.emit(\"settings:changed\", &settings);").unwrap() < reopen, "the places are forgotten first");
}

#[test]
fn the_page_reaches_it_through_three_commands_and_gets_the_material() {
    let lib = code("src/lib.rs");
    for command in ["commands::floating_size,", "commands::floating_state,", "commands::floating_tab_rect,"] {
        assert!(lib.contains(command), "{command}");
    }
    let hud = code("src/overlay/hud.rs");
    assert!(body(&hud, "pub fn takes_material(").contains("label == super::PILL || super::floating::on(label)"));
    assert!(body(&hud, "pub async fn apply(").contains("if !takes_material(window.label()) {"));
    assert!(hud.contains("for label in [PILL, OVERLAY, ASSIST] {\n                if super::takes_material(label) {"), "Reduce transparency reaches them too");
    // Hidden, their material goes at once, as the pill's does (the card hides from several places, all through here).
    let lifecycle = code("src/lifecycle.rs");
    assert!(body(&lifecycle, "pub fn hide(app: &AppHandle,").contains("if overlay::floating::on(label) {\n            overlay::hud::clear_window(app, label);"));
    let clear = body(&hud, "pub fn clear_window(");
    assert!(clear.find("mac::forget(&label);").unwrap() < clear.find("emit_to(label.as_str(), CHANGED, ())").unwrap(), "{clear}");
    // On Windows 11 too (the pill's backdrop, PILL-07): the shapes go as they hide, and Transparency effects reaches them.
    assert!(clear.find("win::clear(&label);").unwrap() < clear.find("emit_to(label.as_str(), CHANGED, ())").unwrap(), "{clear}");
    let win = &hud[hud.find("mod win {").unwrap()..];
    assert!(win.contains("for label in [PILL, OVERLAY, ASSIST] {\n                    if super::takes_material(label) {"), "Transparency effects reaches them too");
}

#[test]
fn the_places_are_kept_in_settings_and_an_older_file_has_none() {
    let settings = crate::settings::Settings::default();
    assert_eq!(settings.floating_places, FloatPlaces::default());
    let mut json = serde_json::to_value(&settings).unwrap();
    assert_eq!(json["floatingPlaces"], serde_json::json!({"captions": [], "assist": []}));
    json.as_object_mut().unwrap().remove("floatingPlaces");
    let old: crate::settings::Settings = serde_json::from_value(json.clone()).unwrap();
    assert_eq!(old.floating_places, FloatPlaces::default());
    json["floatingPlaces"] = serde_json::json!({"captions": [{"display": [0, 25, 1440, 875], "body": {"x": 40.0, "y": 500.0, "width": 520.0, "height": 120.0}, "size": "M"}]});
    let read: crate::settings::Settings = serde_json::from_value(json).unwrap();
    assert_eq!(read.floating_places.captions, vec![FloatSpot { display: [0, 25, 1440, 875], body: r(40.0, 500.0, 520.0, 120.0), size: Some(M) }]);
    assert!(read.floating_places.assist.is_empty());
}

#[test]
fn the_pill_built_under_the_flag_is_as_wide_as_the_open_pill_and_keeps_its_heights() {
    use crate::overlay::{PILL_OPEN_SIZE, PILL_SIZE, PILL_WARNING_SIZE};
    let wide = compact::pill_window();
    assert_eq!((wide.width, wide.height), (288.0, 84.0));
    assert_eq!(pill_frame_for(true, PILL_SIZE), (288.0, PILL_SIZE.1));
    assert_eq!(pill_frame_for(true, PILL_OPEN_SIZE), (288.0, PILL_OPEN_SIZE.1), "the menu keeps today's extra height");
    assert_eq!(pill_frame_for(true, PILL_WARNING_SIZE), (288.0, PILL_WARNING_SIZE.1));
    for base in [PILL_SIZE, PILL_OPEN_SIZE, PILL_WARNING_SIZE] {
        assert_eq!(pill_frame_for(false, base), base, "flag off: as before");
    }
    let overlay = code("src/overlay/mod.rs");
    let create = body(&overlay, "pub fn create_overlay<");
    assert!(create.find("floating::latch_pill(app);").unwrap() < create.find("let size = match (label, kept) {").unwrap(), "{create}");
    assert!(body(&overlay, "fn base_now(").contains("PILL => Some(floating::pill_frame(pill_base(PILL_OPEN.load(SeqCst), PILL_WARNING.load(SeqCst)))),"));
    assert!(body(&overlay, "pub fn place_beside_pill<").contains("let logical = scaled_size(floating::pill_frame(PILL_SIZE), text_scale());"));
}

#[test]
fn a_size_key_sizes_the_window_last_pointed_at_else_the_captions_else_the_card() {
    assert_eq!(key_size(Action::SmallWindow), Some(S));
    assert_eq!(key_size(Action::MediumWindow), Some(M));
    assert_eq!(key_size(Action::LargeWindow), Some(L));
    assert_eq!(key_size(Action::HelpNow), None);
    assert_eq!(key_target(Some(Assist), true, true), Some(Assist), "the one the pointer was last over");
    assert_eq!(key_target(Some(Captions), true, true), Some(Captions));
    assert_eq!(key_target(None, true, true), Some(Captions), "neither pointed at: the captions");
    assert_eq!(key_target(None, false, true), Some(Assist), "no captions: the card");
    assert_eq!(key_target(Some(Assist), true, false), Some(Captions), "the card pointed at has gone: the captions");
    assert_eq!(key_target(Some(Captions), false, false), None, "neither shows: nothing");
}

#[test]
fn the_keys_are_held_while_one_shows_held_again_when_settings_change_them_and_let_go_after() {
    assert_eq!(keys_news(true, false, false), Some(true));
    assert_eq!(keys_news(true, true, false), None, "already held");
    assert_eq!(keys_news(true, true, true), Some(true), "new keys from Settings");
    assert_eq!(keys_news(false, true, false), Some(false));
    assert_eq!(keys_news(false, true, true), Some(false));
    assert_eq!(keys_news(false, false, true), None, "nothing shows: nothing held");
    // Followed as either window is built, shown or hidden, and as Settings change their keys.
    let overlay = code("src/overlay/mod.rs");
    assert!(body(&overlay, "pub fn create_overlay<").contains("floating::follow_keys(app, label);"));
    let lifecycle = code("src/lifecycle.rs");
    assert!(body(&lifecycle, "pub fn show(app: &AppHandle,").contains("overlay::floating::follow_keys(app, label);"));
    assert!(body(&lifecycle, "pub fn hide(app: &AppHandle,").contains("overlay::floating::follow_keys(app, label);"));
    let commands = code("src/commands.rs");
    assert!(body(&commands, "pub fn set_shortcut(").contains("if Action::WINDOW_SIZES.contains(&action) {\n        crate::overlay::floating::keys_changed(&app);"));
    assert!(body(&commands, "pub fn reset_shortcuts(").contains("crate::overlay::floating::keys_changed(&app);"));
    let actions = code("src/actions.rs");
    assert!(actions.contains("(Action::SmallWindow | Action::MediumWindow | Action::LargeWindow, true) => {"));
    assert!(actions.contains("crate::overlay::floating::size_key(&app, action)"));
    // The window the pointer comes over is the one a key sizes.
    let floating = code("src/overlay/floating.rs");
    assert!(body(&floating, "pub fn pointer<").contains("*LAST_OVER.lock().unwrap_or_else(|p| p.into_inner()) = Some(kind);"));
}

#[test]
fn the_size_keys_are_chosen_in_settings_held_only_with_a_window_and_clash_with_nothing() {
    use crate::shortcuts::{ADDED_LATER, default_map, duplicates};
    assert_eq!(Action::WINDOW_SIZES, [Action::SmallWindow, Action::MediumWindow, Action::LargeWindow]);
    let keys: Vec<_> = Action::WINDOW_SIZES.iter().map(|a| (a.title(), a.default_accelerator())).collect();
    assert_eq!(
        keys,
        [
            ("Small window", Some("CommandOrControl+Alt+Shift+1")),
            ("Medium window", Some("CommandOrControl+Alt+Shift+2")),
            ("Large window", Some("CommandOrControl+Alt+Shift+3"))
        ]
    );
    let map = default_map();
    for action in Action::WINDOW_SIZES {
        assert!(action.live_only() && !Action::ALL.contains(&action) && !Action::DURING_CALLS.contains(&action), "{action:?}");
        assert!(map.contains_key(&action) && ADDED_LATER.contains(&action), "{action:?}");
    }
    assert!(duplicates(&map).is_empty(), "{:?}", duplicates(&map));
    assert_eq!(serde_json::to_value(Action::SmallWindow).unwrap(), serde_json::json!("small_window"));
}

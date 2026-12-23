//! The in-call windows small by default (RD-1): the core's sizes, frames, places and per-display memory. The numbers
//! are the page's (desktop/src/v2/floating/compactFloating.ts): the first test reads that file and fails on any number
//! that differs, and the rules are checked with the same cases as its own tests.

use regex::Regex;

use desktop_lib::overlay::compact::*;
use desktop_lib::overlay::geometry::{DISPLAYS_REMEMBERED, WorkArea};
use desktop_lib::overlay::{ASSIST, OVERLAY, PILL};

use FloatKind::{Assist, Captions};
use FloatSize::{L, M, S};

/// A 1440 x 900 display whose work area starts under a 25 px menu bar.
const WORK: Rect = Rect { x: 0.0, y: 25.0, width: 1440.0, height: 875.0 };
const TAB: f64 = TAB_HEIGHT + TAB_GAP;

fn b(width: f64, height: f64) -> BoxSize {
    BoxSize { width, height }
}

fn r(x: f64, y: f64, width: f64, height: f64) -> Rect {
    Rect { x, y, width, height }
}

fn number(ts: &str, pattern: &str) -> Vec<f64> {
    let found = Regex::new(pattern).unwrap().captures(ts).unwrap_or_else(|| panic!("compactFloating.ts no longer has {pattern}"));
    found.iter().skip(1).map(|m| m.unwrap().as_str().parse().unwrap()).collect()
}

#[test]
fn every_number_is_the_pages() {
    let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/v2/floating/compactFloating.ts");
    let ts = std::fs::read_to_string(&path).unwrap_or_else(|e| panic!("{}: {e}", path.display()));
    let boxes = r"\{ S: \{ width: (\d+), height: (\d+) \}, M: \{ width: (\d+), height: (\d+) \}, L: \{ width: (\d+), height: (\d+) \} \}";
    for (kind, name) in [(Captions, "captions"), (Assist, "assist")] {
        let page = number(&ts, &format!(r"\b{name}: {boxes}"));
        let core: Vec<f64> = FLOAT_SIZES.iter().flat_map(|s| [float_box(kind, *s, false).width, float_box(kind, *s, false).height]).collect();
        assert_eq!(core, page, "FLOAT_BOX.{name}");
    }
    assert_eq!(number(&ts, r"URDU_CAPTIONS_HEIGHT[^=]*= \{ S: (\d+), M: (\d+) \}"), URDU_CAPTIONS_HEIGHT);
    for (name, core) in [
        ("TAB_HEIGHT", TAB_HEIGHT),
        ("TAB_GAP", TAB_GAP),
        ("EDGE_MARGIN", EDGE_MARGIN),
        ("SNAP_DISTANCE", SNAP_DISTANCE),
        ("STACK_GAP", STACK_GAP),
        ("PILL_OPEN_WIDTH", PILL_OPEN_WIDTH),
    ] {
        assert_eq!(number(&ts, &format!(r"export const {name} = (\d+);")), [core], "{name}");
    }
    assert_eq!(number(&ts, r"PILL_REST: Box = \{ width: (\d+), height: (\d+) \}"), [PILL_REST.width, PILL_REST.height]);
}

#[test]
fn each_window_has_its_three_bodies_and_urdu_captions_whole_lines() {
    assert_eq!(FLOAT_SIZES.map(|s| float_box(Captions, s, false)), [b(420.0, 76.0), b(520.0, 120.0), b(640.0, 260.0)]);
    assert_eq!(FLOAT_SIZES.map(|s| float_box(Assist, s, false)), [b(320.0, 120.0), b(380.0, 260.0), b(440.0, 440.0)]);
    assert_eq!(float_box(Captions, S, true), b(420.0, 92.0));
    assert_eq!(float_box(Captions, M, true), b(520.0, 128.0));
    assert_eq!(float_box(Captions, L, true), float_box(Captions, L, false));
    assert_eq!(float_box(Assist, S, true), float_box(Assist, S, false), "the card's text is not Nastaliq-sized");
}

#[test]
fn sizes_are_named_toggled_and_picked_by_key_as_the_page_does() {
    assert_eq!(size_of(Captions, b(520.0, 120.0), false), Some(M));
    assert_eq!(size_of(Captions, b(420.0, 92.0), true), Some(S));
    assert_eq!(size_of(Captions, b(420.0, 92.0), false), None);
    assert_eq!(size_of(Assist, b(500.0, 300.0), false), None);
    assert_eq!(size_of(Assist, b(379.6, 260.4), false), Some(M), "rounded as Math.round does");
    assert_eq!([Some(S), Some(M), Some(L), None].map(toggled_size), [M, S, S, S]);
    assert_eq!(["1", "2", "3", "4", "0"].map(size_for_key), [Some(S), Some(M), Some(L), None, None]);
    assert_eq!(FloatKind::of_window(OVERLAY), Some(Captions));
    assert_eq!(FloatKind::of_window(ASSIST), Some(Assist));
    assert_eq!(FloatKind::of_window(PILL), None);
    assert_eq!(serde_json::to_value(Some(M)).unwrap(), serde_json::json!("M"));
    assert_eq!(serde_json::to_value(Captions).unwrap(), serde_json::json!("captions"));
}

#[test]
fn the_windows_hold_the_tab_above_and_room_for_the_shadow_and_the_pill_never_resizes_on_hover() {
    let body = r(996.0, 81.0, 420.0, 76.0);
    let window = window_at(body);
    assert_eq!(window, r(972.0, 49.0, 468.0, 148.0), "(420 + 48) x (32 + 76 + 40), the body at (24, 32) inside");
    assert_eq!(body_in(window), body);
    for kind in [Captions, Assist] {
        for size in FLOAT_SIZES {
            let body = float_box(kind, size, false);
            assert_eq!(window_size(body), b(body.width + 48.0, 32.0 + body.height + 40.0));
        }
    }
    assert_eq!(pill_window(), b(288.0, 84.0));
}

#[test]
fn the_windows_start_at_the_top_right_and_the_card_goes_beside_when_there_is_no_room_under() {
    let places = default_places(WORK, float_box(Captions, S, false), float_box(Assist, S, false));
    assert_eq!(places.captions, r(1440.0 - 24.0 - 420.0, 25.0 + 24.0 + TAB, 420.0, 76.0));
    assert_eq!(places.assist.x + places.assist.width, 1440.0 - EDGE_MARGIN);
    assert_eq!(places.assist.y, places.captions.y + places.captions.height + STACK_GAP + TAB);
    let short = r(0.0, 25.0, 1366.0, 700.0);
    let places = default_places(short, float_box(Captions, L, false), float_box(Assist, L, false));
    assert_eq!(places.assist.y, places.captions.y);
    assert_eq!(places.assist.x + places.assist.width, places.captions.x - STACK_GAP);
    assert!(places.assist.y + places.assist.height <= short.y + short.height);
}

#[test]
fn a_drop_snaps_near_the_margin_stays_in_the_open_and_comes_back_onto_the_display() {
    let near = snapped(r(1440.0 - 420.0 - 24.0 - 12.0, 25.0 + TAB + 24.0 + 10.0, 420.0, 76.0), WORK);
    assert_eq!((near.x, near.y), (1440.0 - 24.0 - 420.0, 25.0 + TAB + 24.0));
    assert_eq!(snapped(r(3.0, 900.0 - 76.0 - 30.0, 420.0, 76.0), WORK), r(24.0, 900.0 - 24.0 - 76.0, 420.0, 76.0));
    let open = r(600.0, 400.0, 420.0, 76.0);
    assert_eq!(snapped(open, WORK), open);
    assert_eq!(snapped(r(1400.0, -50.0, 420.0, 76.0), WORK), r(1440.0 - 24.0 - 420.0, 25.0 + TAB + 24.0, 420.0, 76.0));
}

#[test]
fn a_new_size_grows_from_the_nearest_corner_and_a_dragged_corner_stays_between_s_and_the_display() {
    let top_right = r(1440.0 - 24.0 - 420.0, 25.0 + TAB + 24.0, 420.0, 76.0);
    let l = resized(top_right, float_box(Captions, L, false), WORK);
    assert_eq!((l.x + l.width, l.y), (top_right.x + top_right.width, top_right.y));
    let bottom_left = r(24.0, 900.0 - 24.0 - 120.0, 380.0, 120.0);
    let m = resized(bottom_left, float_box(Assist, M, false), WORK);
    assert_eq!((m.x, m.y + m.height), (24.0, 900.0 - 24.0));
    assert_eq!(dragged_box(Assist, b(100.0, 40.0), WORK, false), float_box(Assist, S, false));
    assert_eq!(dragged_box(Captions, b(300.0, 50.0), WORK, true), b(420.0, 92.0));
    assert_eq!(dragged_box(Captions, b(5000.0, 5000.0), WORK, false), b(1440.0 - 2.0 * EDGE_MARGIN, 875.0 - 2.0 * EDGE_MARGIN - TAB));
    assert_eq!(dragged_box(Assist, b(500.4, 300.6), WORK, false), b(500.0, 301.0));
    assert_eq!(dragged_box(Assist, b(500.5, 300.5), WORK, false), b(501.0, 301.0), "halves up, as Math.round");
}

#[test]
fn each_display_keeps_its_own_place_and_size_up_to_eight_displays() {
    let laptop = WorkArea { x: 0, y: 25, w: 1440, h: 875 };
    let monitor = WorkArea { x: 1440, y: 0, w: 2560, h: 1415 };
    let monitor_work = r(1440.0, 0.0, 2560.0, 1415.0);
    let mut list = remember(&[], display_key(laptop), r(600.0, 400.0, 420.0, 76.0), Some(S));
    list = remember(&list, display_key(monitor), r(3000.0, 200.0, 500.0, 300.0), None);
    assert_eq!(spot_on(&list, display_key(laptop), WORK).map(|s| (s.body, s.size)), Some((r(600.0, 400.0, 420.0, 76.0), Some(S))));
    assert_eq!(spot_on(&list, display_key(monitor), monitor_work).map(|s| s.size), Some(None), "a dragged size is kept as none");
    // A new place on a display replaces its old one; the newest comes first.
    list = remember(&list, display_key(laptop), r(24.0, 81.0, 520.0, 120.0), Some(M));
    assert_eq!(list.len(), 2);
    assert_eq!(list[0].display, display_key(laptop));
    // A saved place outside a work area that shrank is brought back onto it.
    let smaller = r(0.0, 25.0, 1280.0, 775.0);
    let kept = spot_on(&list, display_key(monitor), smaller).unwrap().body;
    assert!(kept.x + kept.width <= 1280.0 && kept.y + kept.height <= 800.0 && kept.y >= 25.0 + TAB, "{kept:?}");
    assert_eq!(spot_on(&list, [9, 9, 9, 9], WORK), None, "nothing saved there: the default places");
    for i in 0..20 {
        list = remember(&list, [i, 0, 100, 100], r(0.0, 0.0, 420.0, 76.0), Some(S));
    }
    assert_eq!(list.len(), DISPLAYS_REMEMBERED);
    // It survives a restart: settings.json holds it as JSON.
    let json = serde_json::to_string(&list).unwrap();
    assert_eq!(serde_json::from_str::<Vec<FloatSpot>>(&json).unwrap(), list);
}

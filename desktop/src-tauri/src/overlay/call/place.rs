//! Where the call window stands: one place and size for each display, always completely on the screen when it opens. A
//! display that is gone (a cable pulled, a lid closed) sends it to the nearest one; a window the person themselves
//! pushed partly over an edge is left there.
//!
//! Pure, in a display's own CSS px from its usable area's top-left corner (`compact::local_work`), as the other windows'
//! places are.

use crate::overlay::compact::{self, BoxSize, FloatSpot, Rect};
use crate::overlay::geometry::{WorkArea, area_for};

/// The smallest the window gets (its top bar, strip and bottom bar with one line of captions). On a display with less
/// room than that it is as large as the display.
pub const LEAST: BoxSize = BoxSize { width: 860.0, height: 620.0 };
/// Its size the first time it opens on a display.
pub const FIRST: BoxSize = BoxSize { width: 1440.0, height: 900.0 };
/// Room left around it the first time, so the meeting under it stays in sight.
pub const FIRST_MARGIN: f64 = 24.0;

/// The side view: a narrow column as high as the display, beside the meeting.
pub const SIDE_WIDTH: f64 = 418.0;
/// Narrower than this it is the side view; the page draws by the same number (desktop/src/madad/frame/).
pub const SIDE_BELOW: f64 = 480.0;
/// The smallest the side view gets.
pub const SIDE_LEAST: BoxSize = BoxSize { width: 360.0, height: 420.0 };

/// The small bar's window: the notice and the room for its shadow. Its text may be a third longer in Urdu.
pub const BAR: BoxSize = BoxSize { width: 520.0, height: 84.0 };
/// The bar's distance from the bottom of the display: above the row where a meeting has its mute and leave buttons.
pub const BAR_FROM_BOTTOM: f64 = 96.0;

/// One side: as asked, within `least` and the room there is; the room wins.
fn side(want: f64, least: f64, room: f64) -> f64 {
    let want = if want.is_finite() { want } else { least };
    want.max(least).min(room.max(0.0)).round()
}

/// `size` as it may be on a display with the usable area `work`.
pub fn sized(size: BoxSize, work: Rect) -> BoxSize {
    BoxSize { width: side(size.width, LEAST.width, work.width), height: side(size.height, LEAST.height, work.height) }
}

/// The smallest the system may let the person make it on a display with the usable area `work`: the large window's or the
/// column's, and never more than there is room, or the system itself would push its bottom bar off the screen.
pub fn least(side: bool, work: Rect) -> BoxSize {
    let least = if side { SIDE_LEAST } else { LEAST };
    BoxSize { width: least.width.min(work.width.max(0.0)).round(), height: least.height.min(work.height.max(0.0)).round() }
}

/// The page's part of a window of `size`: without what the system draws around it (`edges`: a Mac's title strip).
pub fn page_of(size: (f64, f64), edges: (f64, f64)) -> (f64, f64) {
    ((size.0 - edges.0).max(1.0), (size.1 - edges.1).max(1.0))
}

/// One start: as asked, moved the least so that all of `long` is on the screen.
fn start(want: f64, long: f64, room: f64) -> f64 {
    let want = if want.is_finite() { want } else { 0.0 };
    want.min(room - long).max(0.0).round()
}

/// `body` completely on the display: its size as it may be, then moved the least.
pub fn inside(body: Rect, work: Rect) -> Rect {
    let size = sized(body.size(), work);
    Rect::at(start(body.x, size.width, work.width), start(body.y, size.height, work.height), size)
}

/// Its place on a display it never was on: in the middle.
pub fn first(work: Rect) -> Rect {
    let most = |full: f64, room: f64| full.min(room - 2.0 * FIRST_MARGIN);
    let size = sized(BoxSize { width: most(FIRST.width, work.width), height: most(FIRST.height, work.height) }, work);
    inside(Rect::at((work.width - size.width) / 2.0, (work.height - size.height) / 2.0, size), work)
}

/// Where it opens on `display`: where it was left there, else [`first`].
pub fn opens(places: &[FloatSpot], display: [i64; 4], work: Rect) -> Rect {
    places.iter().find(|spot| spot.display == display).map_or_else(|| first(work), |spot| inside(spot.body, work))
}

/// The display it opens on: the one it was used on last (`places` has the newest first) that is there now. None: it was
/// on none of them yet.
pub fn last_used(places: &[FloatSpot], areas: &[WorkArea]) -> Option<usize> {
    places.iter().find_map(|spot| areas.iter().position(|area| compact::display_key(*area) == spot.display))
}

/// The green button (a Mac), the square (Windows): as large as the screen allows, never full screen, and back to what it
/// was. `before`: its place before it was made large. Gives the new place and what to remember.
pub fn enlarged(body: Rect, before: Option<Rect>, work: Rect) -> (Rect, Option<Rect>) {
    match before {
        Some(before) if same(body, whole(work)) => (inside(before, work), None),
        _ if same(body, whole(work)) => (first(work), None),
        _ => (whole(work), Some(body)),
    }
}

/// The same button in the side view: as large as the screen allows, and back to the large window's place (`was`) rather
/// than to the column. If that one filled the screen already, `before` stays what it goes back to.
pub fn enlarged_from_side(was: Rect, before: Option<Rect>, work: Rect) -> (Rect, Option<Rect>) {
    (whole(work), if same(was, whole(work)) { before } else { Some(was) })
}

/// All of a display.
fn whole(work: Rect) -> Rect {
    Rect { x: 0.0, y: 0.0, width: work.width.round(), height: work.height.round() }
}

/// The same place, read back from the system: whole pixels at 125 or 150 percent may move an edge by one.
pub fn same(a: Rect, b: Rect) -> bool {
    [(a.x, b.x), (a.y, b.y), (a.width, b.width), (a.height, b.height)].iter().all(|(a, b)| (a - b).abs() <= 1.0)
}

/// How much wider the side view has to be for the page's zoom, given in percent. Smaller text needs no narrower one.
pub fn zoomed(percent: Option<u16>) -> f64 {
    f64::from(percent.unwrap_or(100).clamp(100, 500)) / 100.0
}

/// The side view of a window at `body`: at the edge of the display it is nearer to, as high as there is room. With larger
/// text (`zoom`) it is as much wider, up to half of the display.
pub fn beside(body: Rect, work: Rect, zoom: f64) -> Rect {
    let width = (SIDE_WIDTH * zoom).min((work.width / 2.0).max(SIDE_WIDTH)).min(work.width).round();
    let left = body.x + body.width / 2.0 < work.width / 2.0;
    Rect { x: if left { 0.0 } else { (work.width - width).round() }, y: 0.0, width, height: work.height.round() }
}

/// The small bar: in the middle, near the bottom. Where it would cover the captions it stands right above them, or below
/// them where there is no room above.
pub fn bar(work: Rect, captions: Option<Rect>) -> Rect {
    let size = BoxSize { width: BAR.width.min(work.width), height: BAR.height.min(work.height) };
    let own = Rect::at(((work.width - size.width) / 2.0).round(), (work.height - size.height - BAR_FROM_BOTTOM).max(0.0).round(), size);
    let Some(captions) = captions.filter(|captions| cover(own, *captions)) else { return own };
    let (above, below) = ((captions.y - size.height).round(), (captions.y + captions.height).round());
    let y = if above >= 0.0 {
        above
    } else if below + size.height <= work.height {
        below
    } else {
        own.y
    };
    Rect::at(own.x, y, size)
}

/// Whether the two stand on each other anywhere.
fn cover(a: Rect, b: Rect) -> bool {
    a.x < b.x + b.width && b.x < a.x + a.width && a.y < b.y + b.height && b.y < a.y + a.height
}

/// The display the window goes to because the one it was on (`was`) is gone or changed its size: the one that holds its
/// middle, else the nearest. None: its display is still there, or there is none at all.
pub fn new_home(areas: &[WorkArea], was: [i64; 4], middle: (i32, i32)) -> Option<usize> {
    if areas.iter().any(|area| compact::display_key(*area) == was) {
        return None;
    }
    area_for(areas, middle)
}

#[cfg(test)]
mod tests {
    use super::*;

    const fn work(width: f64, height: f64) -> Rect {
        Rect { x: 0.0, y: 0.0, width, height }
    }

    const fn rect(x: f64, y: f64, width: f64, height: f64) -> Rect {
        Rect { x, y, width, height }
    }

    fn completely_on(body: Rect, work: Rect) -> bool {
        body.x >= 0.0 && body.y >= 0.0 && body.x + body.width <= work.width && body.y + body.height <= work.height
    }

    /// A large display, a MacBook's, 1366 x 768 with a taskbar, 1024 x 768, and one smaller than the smallest window.
    const DISPLAYS: [Rect; 5] = [work(2560.0, 1415.0), work(1512.0, 944.0), work(1366.0, 728.0), work(1024.0, 728.0), work(800.0, 560.0)];
    /// 1366 x 768 at 125 percent and 1920 x 1080 at 175 percent, each with a taskbar.
    const LOW: [Rect; 2] = [work(1093.0, 582.0), work(1097.0, 594.0)];

    #[test]
    fn where_there_is_less_room_than_the_smallest_window_the_system_asks_for_no_more_than_the_room() {
        assert_eq!(LOW.map(|work| least(false, work)), [BoxSize { width: 860.0, height: 582.0 }, BoxSize { width: 860.0, height: 594.0 }]);
        assert_eq!(least(true, LOW[0]), SIDE_LEAST);
        assert_eq!((least(false, DISPLAYS[1]), least(true, DISPLAYS[1])), (LEAST, SIDE_LEAST));
        for work in DISPLAYS.into_iter().chain(LOW) {
            for (side, body) in [(false, first(work)), (true, beside(first(work), work, 1.0))] {
                let least = least(side, work);
                assert!(least.width <= body.width && least.height <= body.height, "{work:?}: the system would make it larger than it opens");
                assert!(completely_on(Rect::at(body.x, body.y, least), work), "{work:?}");
            }
        }
        assert_eq!(least(false, work(0.0, -5.0)), BoxSize { width: 0.0, height: 0.0 });
    }

    #[test]
    fn a_mac_s_title_strip_is_part_of_the_window_s_size_and_never_added_to_it() {
        assert_eq!(page_of((900.0, 700.0), (0.0, 32.0)), (900.0, 668.0));
        assert_eq!(page_of((900.0, 700.0), (0.0, 0.0)), (900.0, 700.0), "Windows: the page draws the frame");
        assert_eq!(page_of((900.0, 20.0), (0.0, 32.0)), (900.0, 1.0));
    }

    #[test]
    fn it_opens_on_the_display_it_was_used_on_last_if_that_one_is_there() {
        let laptop = WorkArea { x: 0, y: 25, w: 1512, h: 919 };
        let desk = WorkArea { x: 1512, y: 0, w: 2560, h: 1415 };
        let at = |area: WorkArea, places: &[FloatSpot]| compact::remember(places, compact::display_key(area), rect(10.0, 20.0, 900.0, 700.0), None);
        let places = at(desk, &at(laptop, &[]));
        assert_eq!(last_used(&places, &[laptop, desk]), Some(1));
        assert_eq!(last_used(&places, &[laptop]), Some(0), "the other one is not plugged in");
        assert_eq!(last_used(&at(laptop, &places), &[laptop, desk]), Some(0), "used again");
        assert_eq!(last_used(&places, &[WorkArea { w: 1920, ..desk }]), None);
        assert_eq!(last_used(&[], &[laptop, desk]), None);
    }

    #[test]
    fn the_first_time_it_opens_in_the_middle_and_all_of_it_shows_on_every_display() {
        assert_eq!(first(DISPLAYS[0]), rect(560.0, 258.0, 1440.0, 900.0));
        assert_eq!(first(DISPLAYS[1]), rect(36.0, 24.0, 1440.0, 896.0));
        assert_eq!(first(DISPLAYS[2]), rect(24.0, 24.0, 1318.0, 680.0));
        for work in DISPLAYS {
            assert!(completely_on(first(work), work), "{work:?}");
            assert!(completely_on(bar(work, None), work), "{work:?}");
        }
        assert_eq!(first(DISPLAYS[4]), rect(0.0, 0.0, 800.0, 560.0), "less room than the smallest window: the whole display");
    }

    #[test]
    fn the_small_bar_never_stands_on_the_captions_and_leaves_the_meeting_s_buttons_free() {
        for work in DISPLAYS.into_iter().chain(LOW) {
            let own = bar(work, None);
            assert!(own.y + own.height <= work.height - 72.0, "{work:?}: over the meeting's buttons");
            // The captions in the middle near the bottom, as high as one line and as five.
            for height in [64.0, 146.0, 300.0] {
                let captions = rect(((work.width - 570.0) / 2.0).round(), work.height - height - 18.0, 570.0, height);
                let bar = bar(work, Some(captions));
                assert!(completely_on(bar, work) && !cover(bar, captions), "{work:?}, {height}: {bar:?}");
                assert_eq!((bar.x, bar.width, bar.height), (own.x, own.width, own.height));
                assert!(bar.y == own.y || bar.y + bar.height == captions.y, "right above them");
            }
        }
        let screen = DISPLAYS[1];
        // Captions somewhere else do not move it.
        for elsewhere in [rect(16.0, 16.0, 460.0, 146.0), rect(1030.0, 780.0, 460.0, 146.0), rect(500.0, 100.0, 500.0, 200.0)] {
            assert_eq!(bar(screen, Some(elsewhere)), bar(screen, None), "{elsewhere:?}");
        }
        // No room above them: below; no room at all, or a frame that makes no sense: its own place.
        assert_eq!(bar(screen, Some(rect(400.0, 40.0, 700.0, 800.0))).y, 840.0);
        assert_eq!(bar(screen, Some(rect(0.0, 0.0, 1512.0, 944.0))), bar(screen, None));
        assert_eq!(bar(screen, Some(rect(f64::NAN, 0.0, 100.0, 100.0))), bar(screen, None));
    }

    #[test]
    fn the_side_view_is_a_narrow_column_at_the_nearer_edge_as_high_as_the_display() {
        for work in DISPLAYS {
            let left = beside(rect(0.0, 100.0, work.width / 3.0, 300.0), work, 1.0);
            let right = beside(rect(work.width / 2.0, 100.0, work.width / 2.0, 300.0), work, 1.0);
            assert_eq!(left, rect(0.0, 0.0, SIDE_WIDTH, work.height));
            assert_eq!(right, rect(work.width - SIDE_WIDTH, 0.0, SIDE_WIDTH, work.height));
            assert!(completely_on(left, work) && completely_on(right, work));
            assert_eq!(beside(right, work, 1.0), right, "asked for again, it stays where it is");
        }
        // Larger text: as much wider, never more than half of the display, and never narrower than without it.
        let at = |width: f64, zoom| beside(rect(0.0, 0.0, 100.0, 100.0), rect(0.0, 0.0, width, 700.0), zoom).width;
        assert_eq!([at(1024.0, 2.0), at(1920.0, 2.0), at(1920.0, 1.25), at(700.0, 2.0)], [512.0, 836.0, 523.0, SIDE_WIDTH]);
        assert_eq!([zoomed(None), zoomed(Some(150)), zoomed(Some(67)), zoomed(Some(9_000))], [1.0, 1.5, 1.0, 5.0]);
        const { assert!(SIDE_LEAST.width <= SIDE_WIDTH && SIDE_WIDTH < SIDE_BELOW && SIDE_BELOW < LEAST.width) };
    }

    #[test]
    fn it_opens_where_it_was_left_on_each_display() {
        let (left, right) = ([0, 25, 1512, 944], [1512, 0, 2560, 1415]);
        let places = compact::remember(&[], left, rect(10.0, 20.0, 900.0, 700.0), None);
        let places = compact::remember(&places, right, rect(1000.0, 300.0, 1200.0, 800.0), None);
        assert_eq!(opens(&places, left, DISPLAYS[1]), rect(10.0, 20.0, 900.0, 700.0));
        assert_eq!(opens(&places, right, DISPLAYS[0]), rect(1000.0, 300.0, 1200.0, 800.0));
        assert_eq!(opens(&places, [9, 9, 1366, 728], DISPLAYS[2]), first(DISPLAYS[2]), "a display it never was on");
    }

    #[test]
    fn a_place_that_no_longer_fits_is_moved_the_least_and_a_broken_one_still_shows() {
        let screen = DISPLAYS[1];
        assert_eq!(inside(rect(1000.0, 600.0, 900.0, 700.0), screen), rect(612.0, 244.0, 900.0, 700.0));
        assert_eq!(inside(rect(-300.0, -50.0, 900.0, 700.0), screen), rect(0.0, 0.0, 900.0, 700.0));
        assert_eq!(inside(rect(5.0, 5.0, 100.0, 100.0), screen), rect(5.0, 5.0, LEAST.width, LEAST.height), "never smaller than the smallest");
        assert_eq!(inside(rect(0.0, 0.0, 9000.0, 9000.0), screen), rect(0.0, 0.0, 1512.0, 944.0));
        for bad in [f64::NAN, f64::INFINITY, f64::NEG_INFINITY] {
            for work in DISPLAYS {
                assert!(completely_on(inside(rect(bad, bad, bad, bad), work), work), "{bad} on {work:?}");
            }
        }
    }

    #[test]
    fn the_green_button_fills_the_screen_and_gives_the_old_place_back() {
        let screen = DISPLAYS[1];
        let own = rect(100.0, 50.0, 900.0, 700.0);
        let (large, before) = enlarged(own, None, screen);
        assert_eq!((large, before), (rect(0.0, 0.0, 1512.0, 944.0), Some(own)));
        assert_eq!(enlarged(large, before, screen), (own, None));
        // Large already with nothing remembered (it was left so): its first place.
        assert_eq!(enlarged(large, None, screen), (first(screen), None));
        // Moved by hand after it was made large: that is its place now, and it is made large from there.
        let moved = rect(30.0, 30.0, 1000.0, 700.0);
        assert_eq!(enlarged(moved, before, screen), (large, Some(moved)));
        // Read back one pixel off (150 percent): still the large one.
        assert_eq!(enlarged(rect(0.0, 0.0, 1511.0, 944.0), before, screen), (own, None));
        assert!(same(own, own) && !same(own, rect(102.0, 50.0, 900.0, 700.0)));
        assert!(!same(own, rect(f64::NAN, 50.0, 900.0, 700.0)));
    }

    #[test]
    fn from_the_side_view_the_square_fills_the_screen_and_goes_back_to_the_large_window() {
        let screen = DISPLAYS[1];
        let own = rect(100.0, 50.0, 900.0, 700.0);
        let (large, before) = enlarged_from_side(own, None, screen);
        assert_eq!((large, before), (rect(0.0, 0.0, 1512.0, 944.0), Some(own)));
        assert_eq!(enlarged(large, before, screen), (own, None), "not to the narrow column");
        // Large, then beside the meeting, then large again: the place from before both.
        assert_eq!(enlarged_from_side(large, before, screen), (large, Some(own)));
    }

    #[test]
    fn only_a_display_that_is_gone_moves_the_window() {
        let laptop = WorkArea { x: 0, y: 25, w: 1512, h: 919 };
        let desk = WorkArea { x: 1512, y: 0, w: 2560, h: 1415 };
        let third = WorkArea { x: -1920, y: 0, w: 1920, h: 1040 };
        let on_desk = compact::display_key(desk);
        assert_eq!(new_home(&[laptop, desk], on_desk, (2700, 700)), None);
        assert_eq!(new_home(&[laptop, desk], on_desk, (1500, 1500)), None, "pushed over the edge by the person: left there");
        assert_eq!(new_home(&[laptop, third], on_desk, (2700, 700)), Some(0), "the nearest");
        assert_eq!(new_home(&[third, laptop], on_desk, (2700, 700)), Some(1), "whatever order they come in");
        // The same display with another resolution counts as a new one.
        let smaller = WorkArea { w: 1920, h: 1055, ..desk };
        assert_eq!(new_home(&[laptop, smaller], on_desk, (2700, 700)), Some(1));
        assert_eq!(new_home(&[], on_desk, (0, 0)), None);
    }
}

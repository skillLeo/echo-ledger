//! The recording pill opens calmly and towards the middle of the screen: where its menu goes and which way it grows, the
//! window's new frame (size and position together), and what the core tells the page about the pointer.

use desktop_lib::overlay::geometry::{PillAnchor, PillSide, WorkArea, grown_origin, pill_anchor};
use desktop_lib::overlay::pointer_news;

/// A Mac's display in points (25 pt of menu bar, the Dock under it).
const MAC: WorkArea = WorkArea { x: 0, y: 25, w: 1440, h: 830 };

#[test]
fn a_pill_low_on_its_display_opens_its_menu_upwards() {
    // The pill itself (x, y, w, h): its centre against the display's.
    assert!(!pill_anchor(MAC, (555, 37, 330, 36)).up, "at the top: the menu under it");
    assert!(pill_anchor(MAC, (555, 800, 330, 36)).up, "at the bottom: over it");
    assert!(!pill_anchor(MAC, (555, 400, 330, 36)).up, "just above the middle: under it");
    assert!(pill_anchor(MAC, (555, 430, 330, 36)).up, "just under the middle: over it");
}

#[test]
fn a_pill_near_a_side_grows_towards_the_middle() {
    assert_eq!(pill_anchor(MAC, (1098, 37, 330, 36)).side, PillSide::Right, "at the right edge it grows to the left");
    assert_eq!(pill_anchor(MAC, (12, 37, 330, 36)).side, PillSide::Left);
    assert_eq!(pill_anchor(MAC, (555, 37, 330, 36)).side, PillSide::Centre, "top centre, where it opens: both ways");
    // Another display to the left of the primary (negative x).
    let left = WorkArea { x: -1920, y: 0, w: 1920, h: 1080 };
    assert_eq!(pill_anchor(left, (-342, 12, 330, 36)).side, PillSide::Right);
    assert_eq!(pill_anchor(left, (-342, 12, 330, 36)), PillAnchor { up: false, side: PillSide::Right });
}

#[test]
fn a_window_growing_upwards_keeps_its_pill_where_it_is() {
    // Growing from 84 to 156 tall: down, the top stays; up, the bottom stays.
    assert_eq!(grown_origin((500, 300), 84, 156, false), (500, 300));
    assert_eq!(grown_origin((500, 300), 84, 156, true), (500, 228));
    // Shrinking back the same way puts it where it was.
    assert_eq!(grown_origin((500, 228), 156, 84, true), (500, 300));
    assert_eq!(grown_origin((500, 300), 156, 84, false), (500, 300));
}

#[test]
fn the_page_hears_when_the_pointer_comes_and_goes_and_of_a_press_outside() {
    // (was over the pill, is over it now, the button was held, is held now, the pill shows) -> (pointer news, a press outside)
    assert_eq!(pointer_news(false, true, false, false, true), (Some(true), false), "it came onto the pill");
    assert_eq!(pointer_news(true, false, false, false, true), (Some(false), false), "it left");
    assert_eq!(pointer_news(true, true, false, false, true), (None, false), "nothing new");
    assert_eq!(pointer_news(false, false, false, true, true), (None, true), "a press began outside the pill");
    assert_eq!(pointer_news(false, false, true, true, true), (None, false), "the same press, held: said once");
    assert_eq!(pointer_news(true, true, false, true, true), (None, false), "a press on the pill is the pill's own");
    assert_eq!(pointer_news(false, false, false, true, false), (None, false), "no pill on screen: nothing to tell");
}

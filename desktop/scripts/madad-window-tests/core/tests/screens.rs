//! The screen the call window is on goes away: a table of desks, each before and after. Whatever is left, the window has to
//! stand completely on one screen, no smaller than it can be used, and stay there.

use window_places::overlay::call::place::{self, LEAST};
use window_places::overlay::compact::{self, BoxSize, FloatSpot, Rect};
use window_places::overlay::geometry::WorkArea;

/// A screen's usable part, and how many screen units one px of the page has there: always 1 on a Mac.
type Screen = (WorkArea, f64);

const fn screen(x: i32, y: i32, w: u32, h: u32, unit: f64) -> Screen {
    (WorkArea { x, y, w, h }, unit)
}

struct Desk {
    name: &'static str,
    before: &'static [Screen],
    /// Where the window is: the number of its screen, and its place on it in px of the page.
    on: usize,
    at: (f64, f64, f64, f64),
    after: &'static [Screen],
    /// The number of the screen it has to go to, or none when it has to stay.
    to: Option<usize>,
}

const MAC: Screen = screen(0, 25, 1512, 919, 1.0);
const LAPTOP: Screen = screen(0, 0, 1920, 1032, 1.0);

const DESKS: &[Desk] = &[
    Desk { name: "a Mac, the screen on the right goes", before: &[MAC, screen(1512, 0, 2560, 1415, 1.0)], on: 1, at: (600.0, 200.0, 1440.0, 900.0), after: &[MAC], to: Some(0) },
    Desk { name: "a Mac, the screen on the left goes", before: &[MAC, screen(-1920, 0, 1920, 1055, 1.0)], on: 1, at: (0.0, 100.0, 1440.0, 900.0), after: &[MAC], to: Some(0) },
    Desk { name: "a Mac, the screen above goes", before: &[MAC, screen(-200, -1440, 2560, 1415, 1.0)], on: 1, at: (1100.0, 500.0, 1440.0, 900.0), after: &[MAC], to: Some(0) },
    Desk { name: "a Mac's lid is closed, the desk's screen stays", before: &[MAC, screen(1512, 0, 2560, 1415, 1.0)], on: 0, at: (36.0, 10.0, 1440.0, 900.0), after: &[screen(1512, 0, 2560, 1415, 1.0)], to: Some(0) },
    Desk { name: "a Mac's lid is closed and the other screen becomes the first", before: &[MAC, screen(1512, 0, 2560, 1415, 1.0)], on: 1, at: (1100.0, 500.0, 1440.0, 900.0), after: &[screen(0, 25, 2560, 1390, 1.0)], to: Some(0) },
    Desk { name: "a window larger than the Mac that is left", before: &[MAC, screen(1512, 0, 3840, 2135, 1.0)], on: 1, at: (0.0, 0.0, 3840.0, 2135.0), after: &[MAC], to: Some(0) },
    Desk { name: "Windows, the same size of text on both", before: &[LAPTOP, screen(1920, 0, 2560, 1392, 1.0)], on: 1, at: (1100.0, 480.0, 1440.0, 900.0), after: &[LAPTOP], to: Some(0) },
    Desk { name: "Windows, from 100% to a laptop at 125%", before: &[screen(0, 0, 1920, 1020, 1.25), screen(1920, 0, 2560, 1392, 1.0)], on: 1, at: (900.0, 400.0, 1440.0, 900.0), after: &[screen(0, 0, 1920, 1020, 1.25)], to: Some(0) },
    Desk { name: "Windows, from 150% to a laptop at 100%", before: &[LAPTOP, screen(1920, -300, 3840, 2088, 1.5)], on: 1, at: (1000.0, 400.0, 1440.0, 900.0), after: &[LAPTOP], to: Some(0) },
    Desk { name: "Windows, from 100% to a laptop at 200%", before: &[screen(0, 0, 2880, 1704, 2.0), screen(-1920, 0, 1920, 1032, 1.0)], on: 1, at: (400.0, 100.0, 1440.0, 900.0), after: &[screen(0, 0, 2880, 1704, 2.0)], to: Some(0) },
    Desk { name: "only a small screen is left, with less room than the window needs", before: &[screen(0, 0, 1366, 728, 1.5), screen(1366, 0, 1920, 1032, 1.0)], on: 1, at: (200.0, 60.0, 1440.0, 900.0), after: &[screen(0, 0, 1366, 728, 1.5)], to: Some(0) },
    Desk { name: "of two that are left the nearer one", before: &[LAPTOP, screen(1920, 0, 1920, 1032, 1.0), screen(3840, 0, 1920, 1032, 1.0)], on: 2, at: (100.0, 60.0, 1440.0, 900.0), after: &[LAPTOP, screen(1920, 0, 1920, 1032, 1.0)], to: Some(1) },
    Desk { name: "all screens are other ones: a laptop leaves its desk", before: &[screen(0, 0, 2560, 1392, 1.0), screen(2560, 0, 2560, 1392, 1.0)], on: 1, at: (900.0, 400.0, 1440.0, 900.0), after: &[screen(0, 0, 1536, 824, 1.25)], to: Some(0) },
    Desk { name: "the same screen, with fewer points", before: &[screen(0, 0, 3840, 2088, 1.0)], on: 0, at: (2300.0, 1100.0, 1440.0, 900.0), after: &[screen(0, 0, 1920, 1032, 1.0)], to: Some(0) },
    Desk { name: "another screen goes: the window stays", before: &[LAPTOP, screen(1920, 0, 2560, 1392, 1.0)], on: 0, at: (200.0, 60.0, 1440.0, 900.0), after: &[LAPTOP], to: None },
    Desk { name: "one more screen comes: the window stays", before: &[LAPTOP], on: 0, at: (200.0, 60.0, 1440.0, 900.0), after: &[LAPTOP, screen(1920, 0, 2560, 1392, 1.0)], to: None },
    Desk { name: "for a moment there is no screen at all", before: &[LAPTOP], on: 0, at: (200.0, 60.0, 1440.0, 900.0), after: &[], to: None },
];

/// A place on a screen as the system has it: the top left corner and the size, in screen units (as overlay/call/mod.rs
/// `frame_on` and the system's own size do it).
fn frame(body: Rect, (area, unit): Screen) -> (i32, i32, i32, i32) {
    let units = |v: f64| (v * unit).round() as i32;
    (area.x + units(body.x), area.y + units(body.y), units(body.width), units(body.height))
}

/// The other way round (overlay/call/mod.rs `body_on`).
fn body((x, y, w, h): (i32, i32, i32, i32), (area, unit): Screen) -> Rect {
    let px = |v: i32| (f64::from(v) / unit).round();
    Rect { x: px(x - area.x), y: px(y - area.y), width: px(w), height: px(h) }
}

/// What is wrong with a window at `body` on this screen.
fn wrong(body: Rect, on: Screen) -> Option<String> {
    let (area, unit) = on;
    let (x, y, w, h) = frame(body, on);
    let (right, bottom) = (area.x + area.w as i32, area.y + area.h as i32);
    // Half a px of the page may be lost at 125% and 150%.
    if x < area.x || y < area.y || x + w > right + 1 || y + h > bottom + 1 {
        return Some(format!("{w} x {h} at {x}, {y} is not completely on the screen {area:?}"));
    }
    let room = |units: u32, least: f64| (f64::from(units) / unit).min(least).floor();
    if body.width < room(area.w, LEAST.width) || body.height < room(area.h, LEAST.height) {
        return Some(format!("{} x {} is too small to be used", body.width, body.height));
    }
    None
}

#[test]
fn whatever_screen_goes_the_window_stands_completely_on_one_that_is_left() {
    let mut problems = Vec::new();
    for desk in DESKS {
        let (x, y, width, height) = desk.at;
        let own = desk.before[desk.on];
        let stood = frame(Rect::at(x, y, BoxSize { width, height }), own);
        let was = compact::display_key(own.0);
        let left: Vec<WorkArea> = desk.after.iter().map(|(area, _)| *area).collect();
        let middle = (stood.0 + stood.2 / 2, stood.1 + stood.3 / 2);
        let home = place::new_home(&left, was, middle);
        if home != desk.to {
            problems.push(format!("{}: it goes to {home:?}, not to {:?}", desk.name, desk.to));
            continue;
        }
        let Some(home) = home else { continue };
        let screen = desk.after[home];
        let (key, work) = (compact::display_key(screen.0), compact::local_work(screen.0, screen.1));

        // Never there before: as it was, moved and made smaller only as far as it must.
        let now = place::inside(body(stood, screen), work);
        problems.extend(wrong(now, screen).map(|what| format!("{}: {what}", desk.name)));
        // There before, in a place that is not good any more.
        let kept = [FloatSpot { display: key, body: Rect::at(work.width - 100.0, -40.0, BoxSize { width: 2000.0, height: 1300.0 }), size: None }];
        problems.extend(wrong(place::opens(&kept, key, work), screen).map(|what| format!("{}, where it was left: {what}", desk.name)));
        // The small bar goes with it.
        let bar = place::bar(work, None);
        let (_, _, w, h) = frame(bar, screen);
        if bar.x < 0.0 || bar.y < 0.0 || w > screen.0.w as i32 + 1 || h > screen.0.h as i32 + 1 || bar.x + bar.width > work.width + 1.0 || bar.y + bar.height > work.height + 1.0 {
            problems.push(format!("{}: the small bar is not on the screen", desk.name));
        }
        // It is at home there: the next look, a few seconds later, moves nothing.
        let (x, y, w, h) = frame(now, screen);
        if place::new_home(&left, key, (x + w / 2, y + h / 2)).is_some() {
            problems.push(format!("{}: it moves again", desk.name));
        }
    }
    println!("number: {} desks", DESKS.len());
    assert!(problems.is_empty(), "\nproblem: {}", problems.join("\nproblem: "));
}

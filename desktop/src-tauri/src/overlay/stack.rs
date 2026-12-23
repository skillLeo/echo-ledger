//! The floating windows stay in order (PILL-06): the recording pill is the hub. While it is on the screen, the dictation
//! box, the captions and the Live Assist card attach to it in one stack, in that order (the one open the shortest time
//! nearest), towards the middle of the display, the way the pill opens: under it when it is high, over it when it is low.
//! None ever covers the pill, another one of them, the after-call card (placed beside the pill by its own rule,
//! `after_call_card::card_spot`) or the Record? prompt (at the top right of the main display, `overlay::prompt_spot`).
//! A window the person dragged keeps its place relative to the pill (`offset`) as long as that place is free;
//! otherwise it goes where the stack has room. One the person placed and sized (a saved place) stays where they left
//! it while that place covers neither the pill nor a window kept before it ([`keeps_place`]); else it gives way too. With no room under or over the pill (a small display, a tall window), a
//! window goes beside the pill: on the side reading ends first (right, or left in a right-to-left language), then the
//! other. Pure and tested here; overlay/mod.rs (`restack`) reads the windows and puts them.
//!
//! Units are the display's own, as everywhere in `geometry`: points on a Mac, physical pixels on Windows.

use std::sync::atomic::{AtomicBool, AtomicU64};
use std::sync::atomic::Ordering::SeqCst;

use super::geometry::{PillSide, WorkArea};

/// A window's frame: its top-left corner and its size.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Frame {
    pub x: i32,
    pub y: i32,
    pub w: u32,
    pub h: u32,
}

impl Frame {
    pub fn new(at: (i32, i32), size: (u32, u32)) -> Self {
        Self { x: at.0, y: at.1, w: size.0, h: size.1 }
    }

    pub fn right(&self) -> i32 {
        self.x + self.w as i32
    }

    pub fn bottom(&self) -> i32 {
        self.y + self.h as i32
    }

    /// Whether the two frames share any area (frames that only touch do not).
    pub fn overlaps(&self, other: &Frame) -> bool {
        self.x < other.right() && other.x < self.right() && self.y < other.bottom() && other.y < self.bottom()
    }

    fn within(&self, area: WorkArea) -> bool {
        self.x >= area.x && self.y >= area.y && self.right() <= area.x + area.w as i32 && self.bottom() <= area.y + area.h as i32
    }

    fn at(self, x: i32, y: i32) -> Self {
        Self { x, y, ..self }
    }
}

/// A window to attach: its size, and where the person left it relative to the pill (`offset`), if they moved it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Item {
    pub size: (u32, u32),
    pub offset: Option<(i32, i32)>,
}

/// Where a window was put, and whether that place is free (it covers nothing). Only a display too small for all of
/// them leaves one that is not.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Placed {
    pub at: (i32, i32),
    pub free: bool,
}

/// The pill as the stack sees it: its window when closed (`pill`, [`closed_pill`]), which side of it the pill is drawn
/// against (`side`), and whether it opens upwards (`up`: it is low on its display).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Hub {
    pub pill: Frame,
    pub side: PillSide,
    pub up: bool,
}

/// The pill as the stack sees it in its `window` now (pure): its closed frame, `closed` tall, at the top of the window,
/// or at its bottom when it opens upwards. The menu opens over the stack: grown for it, the window is taller, and the
/// stack never moves for that, so the captions do not jump while someone reads them (PILL-06).
pub fn closed_pill(window: Frame, closed: u32, up: bool) -> Frame {
    let closed = closed.min(window.h);
    let y = if up { window.y + (window.h - closed) as i32 } else { window.y };
    Frame::new((window.x, y), (window.w, closed))
}

/// Where a window the person moved is, relative to the pill (pure): the offset kept for it.
pub fn offset_of(pill: Frame, at: (i32, i32)) -> (i32, i32) {
    (at.0 - pill.x, at.1 - pill.y)
}

/// Which of the windows placed by their own rule or by the person keep where they are now (pure), in order. A window
/// placed by its own rule (`own`: the after-call card, the Record? prompt) always does; one the person placed does
/// unless it covers the pill or a window kept before it. One that would gives way and joins the stack for now; the
/// place the person gave it stays saved for the next time it opens (BA-06: a card saved over where the pill now is).
pub fn keeps_place(pill: Frame, windows: &[(bool, Frame)]) -> Vec<bool> {
    let mut kept = vec![pill];
    windows
        .iter()
        .map(|&(own, frame)| {
            let keeps = own || !kept.iter().any(|k| frame.overlaps(k));
            if keeps {
                kept.push(frame);
            }
            keeps
        })
        .collect()
}

/// Places each of `items`, nearest the pill first (pure). `others` are windows already placed by their own rule (the
/// after-call card) that the stack keeps clear of; `gap` is the room between two windows; `rtl`: the window's language
/// reads right to left.
pub fn stack(area: WorkArea, hub: Hub, others: &[Frame], items: &[Item], gap: i32, rtl: bool) -> Vec<Placed> {
    let mut taken: Vec<Frame> = vec![hub.pill];
    taken.extend_from_slice(others);
    let mut placed = Vec::with_capacity(items.len());
    for item in items {
        let window = Frame::new((0, 0), item.size);
        let found = item
            .offset
            .and_then(|(dx, dy)| {
                // Where the person left it, kept clear of the others, along the way the stack goes.
                let left = clamp(area, window.at(hub.pill.x + dx, hub.pill.y + dy));
                slide(area, &taken, left, !hub.up, gap).or_else(|| slide(area, &taken, left, hub.up, gap))
            })
            .or_else(|| along(area, hub, &taken, window, !hub.up, gap))
            .or_else(|| along(area, hub, &taken, window, hub.up, gap))
            .or_else(|| beside(area, hub, &taken, window, !rtl, gap))
            .or_else(|| beside(area, hub, &taken, window, rtl, gap));
        let (frame, free) = match found {
            Some(frame) => (frame, true),
            // No free place on this display: under (or over) the pill, kept on the display.
            None => {
                let lined = lined_up(hub, window);
                (clamp(area, lined.at(lined.x, start(hub, window, !hub.up, gap))), false)
            }
        };
        taken.push(frame);
        placed.push(Placed { at: (frame.x, frame.y), free });
    }
    placed
}

/// `window` lined up with the pill: against the same side of the pill's window the pill is drawn against, or centred.
fn lined_up(hub: Hub, window: Frame) -> Frame {
    let x = match hub.side {
        PillSide::Left => hub.pill.x,
        PillSide::Right => hub.pill.right() - window.w as i32,
        PillSide::Centre => hub.pill.x + (hub.pill.w as i32 - window.w as i32) / 2,
    };
    window.at(x, hub.pill.y)
}

/// Where the stack starts on one side of the pill: just past it, under it (`down`) or over it.
fn start(hub: Hub, window: Frame, down: bool, gap: i32) -> i32 {
    if down { hub.pill.bottom() + gap } else { hub.pill.y - gap - window.h as i32 }
}

/// Under (`down`) or over the pill, lined up with it, past anything already there; none when it runs off the display.
fn along(area: WorkArea, hub: Hub, taken: &[Frame], window: Frame, down: bool, gap: i32) -> Option<Frame> {
    let lined = lined_up(hub, window);
    let first = clamp_x(area, lined.at(lined.x, start(hub, window, down, gap)));
    slide(area, taken, first, down, gap)
}

/// Beside the pill and everything already around it, on the right (`right`) or the left, its top level with the pill's.
fn beside(area: WorkArea, hub: Hub, taken: &[Frame], window: Frame, right: bool, gap: i32) -> Option<Frame> {
    let x = if right { taken.iter().map(Frame::right).max().unwrap_or(hub.pill.right()) + gap } else { taken.iter().map(|f| f.x).min().unwrap_or(hub.pill.x) - gap - window.w as i32 };
    let first = window.at(x, hub.pill.y);
    if first.x < area.x || first.right() > area.x + area.w as i32 {
        return None;
    }
    let first = clamp_y(area, first);
    slide(area, taken, first, !hub.up, gap).or_else(|| slide(area, taken, first, hub.up, gap))
}

/// Moves `frame` down (or up) past every window it covers, until it covers none (pure); none once it leaves the display.
fn slide(area: WorkArea, taken: &[Frame], mut frame: Frame, down: bool, gap: i32) -> Option<Frame> {
    // Each round passes at least one window, so this many rounds always end it.
    for _ in 0..=taken.len() {
        if !frame.within(area) {
            return None;
        }
        let Some(hit) = taken.iter().filter(|t| t.overlaps(&frame)).copied().reduce(|a, b| if down { if b.bottom() > a.bottom() { b } else { a } } else if b.y < a.y { b } else { a }) else {
            return Some(frame);
        };
        frame.y = if down { hit.bottom() + gap } else { hit.y - gap - frame.h as i32 };
    }
    None
}

fn clamp_x(area: WorkArea, frame: Frame) -> Frame {
    let max = area.x + area.w as i32 - frame.w as i32;
    frame.at(frame.x.min(max).max(area.x), frame.y)
}

fn clamp_y(area: WorkArea, frame: Frame) -> Frame {
    let max = area.y + area.h as i32 - frame.h as i32;
    frame.at(frame.x, frame.y.min(max).max(area.y))
}

fn clamp(area: WorkArea, frame: Frame) -> Frame {
    clamp_y(area, clamp_x(area, frame))
}

/// Whether any two of `frames` share any area (pure): the smoke test's check of the windows on the screen.
pub fn any_overlap(frames: &[(&str, Frame)]) -> Option<(String, String)> {
    frames.iter().enumerate().find_map(|(i, (a, fa))| frames[i + 1..].iter().find(|(_, fb)| fa.overlaps(fb)).map(|(b, _)| (a.to_string(), b.to_string())))
}

/// The asks to put the stack in order (`overlay::restack_later`): one runner at a time, and the last ask always done
/// after every earlier one. A restack reads every window's frame, then moves the windows, each a trip to the main
/// thread. On a busy start (six windows built at once on a slow Intel Mac, run 50427600186) one took long enough for the
/// next to run beside it: the older one had read the after-call window before it was placed, moved the captions last,
/// and left them over it. Here no lock is held while a restack waits for the main thread: whoever finds no runner
/// becomes it and goes on until no ask is left; a caller that finds one running leaves its ask to it.
pub struct Restacks {
    asked: AtomicU64,
    done: AtomicU64,
    running: AtomicBool,
}

impl Restacks {
    pub const fn new() -> Self {
        Self { asked: AtomicU64::new(0), done: AtomicU64::new(0), running: AtomicBool::new(false) }
    }

    /// Asks for one: its number.
    pub fn ask(&self) -> u64 {
        self.asked.fetch_add(1, SeqCst) + 1
    }

    /// Whether `ask` is still the last one asked for.
    pub fn latest(&self, ask: u64) -> bool {
        self.asked.load(SeqCst) == ask
    }

    /// Does every ask not done yet, one `restack` after another, each starting after the one before ended and covering
    /// every ask made before it started. Returns at once, false, while another caller is the runner (it sees this ask
    /// when its restack ends). Where a panic unwinds (debug and test builds), a restack that panics is said and counted
    /// as done, and the stack stays usable; a release build aborts on a panic (`panic = "abort"`, Cargo.toml), so there
    /// the catch never runs. Blocks: call it off the async workers.
    pub fn drain(&self, mut restack: impl FnMut()) -> bool {
        let mut ran = false;
        while self.running.compare_exchange(false, true, SeqCst, SeqCst).is_ok() {
            loop {
                let noted = self.asked.load(SeqCst);
                if self.done.load(SeqCst) >= noted {
                    break;
                }
                // Only where panics unwind (debug and test builds); a release build has aborted before this.
                if let Err(panic) = std::panic::catch_unwind(std::panic::AssertUnwindSafe(&mut restack)) {
                    let why = panic.downcast_ref::<&str>().map(|s| s.to_string()).or_else(|| panic.downcast_ref::<String>().cloned()).unwrap_or_default();
                    eprintln!("[echoledger] putting the floating windows in order failed: {why}");
                }
                ran = true;
                self.done.fetch_max(noted, SeqCst);
            }
            self.running.store(false, SeqCst);
            // An ask made after the last one was noted, while the runner was stopping: its caller found the runner and
            // left; it is done here (the loop takes the runner again), never lost.
            if self.settled() {
                break;
            }
        }
        ran
    }

    /// Every restack asked for has run: the windows stand where the last one put them.
    pub fn settled(&self) -> bool {
        self.done.load(SeqCst) >= self.asked.load(SeqCst)
    }
}

impl Default for Restacks {
    fn default() -> Self {
        Self::new()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A 1440×900 display less a 25 pt menu bar, as a Mac lays it out.
    const AREA: WorkArea = WorkArea { x: 0, y: 25, w: 1440, h: 875 };
    const GAP: i32 = 8;
    /// The pill's window closed (352×84), the captions (640×150), the Live Assist card (560×440), the dictation capsule
    /// ([`crate::overlay::DICTATION_SIZE`]) and the small after-call card's window (320×72), as overlay/mod.rs builds them at 100 %.
    const PILL: (u32, u32) = (352, 84);
    const CAPTIONS: (u32, u32) = (640, 150);
    const ASSIST: (u32, u32) = (560, 440);
    const DICTATION: (u32, u32) = (crate::overlay::DICTATION_SIZE.0 as u32, crate::overlay::DICTATION_SIZE.1 as u32);
    const CARD: (u32, u32) = (320, 72);

    fn hub(at: (i32, i32), side: PillSide, up: bool) -> Hub {
        let pill = Frame::new(at, PILL);
        Hub { pill, side, up }
    }

    fn item(size: (u32, u32)) -> Item {
        Item { size, offset: None }
    }

    fn frames(placed: &[Placed], items: &[Item]) -> Vec<Frame> {
        placed.iter().zip(items).map(|(p, i)| Frame::new(p.at, i.size)).collect()
    }

    /// Nothing covers anything: the pill, the others, and every placed window, each within the display.
    fn in_order(area: WorkArea, hub: Hub, others: &[Frame], placed: &[Placed], items: &[Item]) {
        let mut all = vec![("pill", hub.pill)];
        all.extend(others.iter().map(|o| ("other", *o)));
        let mine = frames(placed, items);
        for (i, f) in mine.iter().enumerate() {
            assert!(placed[i].free, "window {i} found a free place: {placed:?}");
            assert!(f.within(area), "window {i} on the display: {f:?}");
            for (name, o) in &all {
                assert!(!f.overlaps(o), "window {i} {f:?} covers the {name} {o:?}");
            }
            for (j, g) in mine.iter().enumerate().skip(i + 1) {
                assert!(!f.overlaps(g), "window {i} {f:?} covers window {j} {g:?}");
            }
        }
    }

    #[test]
    fn the_captions_attach_under_a_pill_high_on_the_display_and_over_one_low_on_it() {
        // Pill + captions: top-centre, the captions right under it, centred on it.
        let top = hub((544, 37), PillSide::Centre, false);
        let items = [item(CAPTIONS)];
        let placed = stack(AREA, top, &[], &items, GAP, false);
        assert_eq!(placed[0].at, (544 + (352 - 640) / 2, 37 + 84 + GAP));
        in_order(AREA, top, &[], &placed, &items);
        // Low on the display (it opens upwards): over it.
        let low = hub((544, 800), PillSide::Centre, true);
        let placed = stack(AREA, low, &[], &items, GAP, false);
        assert_eq!(placed[0].at.1, 800 - GAP - 150);
        in_order(AREA, low, &[], &placed, &items);
    }

    #[test]
    fn the_live_assist_card_attaches_to_the_pill_instead_of_opening_on_top_of_it() {
        // Pill + Live Assist card: both used to open top-centre, the card over the pill.
        let top = hub((544, 37), PillSide::Centre, false);
        let items = [item(ASSIST)];
        let placed = stack(AREA, top, &[], &items, GAP, false);
        assert_eq!(placed[0].at.1, 37 + 84 + GAP, "under the pill");
        in_order(AREA, top, &[], &placed, &items);
    }

    #[test]
    fn the_dictation_box_goes_nearest_the_pill_and_the_captions_after_it() {
        // Pill + dictation, with the captions on too: dictation first (it is open the shortest time), then the captions.
        let top = hub((544, 37), PillSide::Centre, false);
        let items = [item(DICTATION), item(CAPTIONS), item(ASSIST)];
        let placed = stack(AREA, top, &[], &items, GAP, false);
        assert_eq!(placed[0].at.1, 37 + 84 + GAP);
        assert_eq!(placed[1].at.1, 37 + 84 + GAP + DICTATION.1 as i32 + GAP, "the captions under the dictation capsule");
        in_order(AREA, top, &[], &placed, &items);
    }

    #[test]
    fn the_captions_keep_clear_of_the_after_call_card_beside_the_pill() {
        // Card + captions: the after-call card sits beside the pill (its own rule) and reaches below it; the captions,
        // wider than the pill, go under both.
        let pill_at = (200, 37);
        let left = hub(pill_at, PillSide::Left, false);
        let card = Frame::new((200 + 352 + GAP, 60), (320, 160));
        let items = [item(CAPTIONS)];
        let placed = stack(AREA, left, &[card], &items, GAP, false);
        assert!(placed[0].at.1 >= 60 + 160, "past the card's bottom: {placed:?}");
        in_order(AREA, left, &[card], &placed, &items);
        // The small card, level with the pill and no taller: the captions go right under the pill.
        let small = Frame::new((200 + 352 + GAP, 37), CARD);
        let placed = stack(AREA, left, &[small], &items, GAP, false);
        assert_eq!(placed[0].at, (200, 37 + 84 + GAP), "lined up with a pill drawn against its window's left");
        in_order(AREA, left, &[small], &placed, &items);
    }

    #[test]
    fn near_an_edge_the_stack_stays_on_the_display_lined_up_with_the_pill() {
        // The pill against the right edge, drawn at its window's right: the captions line up with its right side.
        let right = hub((1440 - 352, 37), PillSide::Right, false);
        let items = [item(CAPTIONS), item(ASSIST)];
        let placed = stack(AREA, right, &[], &items, GAP, false);
        assert_eq!(placed[0].at.0, 1440 - 640, "right edges in line, and on the display");
        in_order(AREA, right, &[], &placed, &items);
        // In the bottom-left corner: everything goes up, and stays on the display.
        let corner = hub((0, 900 - 84), PillSide::Left, true);
        let items = [item(DICTATION), item(CAPTIONS), item(ASSIST)];
        let placed = stack(AREA, corner, &[], &items, GAP, false);
        assert!(placed.iter().all(|p| p.at.1 < 900 - 84), "over the pill: {placed:?}");
        in_order(AREA, corner, &[], &placed, &items);
    }

    #[test]
    fn with_no_room_under_or_over_the_pill_a_window_goes_beside_it_on_the_side_reading_ends() {
        // A wide, short display (1920×560): the pill in the middle, the captions under it; the Live Assist card has no room
        // under or over them, so it goes beside the pill and the captions.
        let short = WorkArea { x: 0, y: 0, w: 1920, h: 560 };
        let mid = hub((784, 200), PillSide::Centre, false);
        let items = [item(CAPTIONS), item(ASSIST)];
        let ltr = stack(short, mid, &[], &items, GAP, false);
        assert!(ltr[1].at.0 >= 784 + (352 + 640) / 2, "on the right of both, where English reads to: {ltr:?}");
        in_order(short, mid, &[], &ltr, &items);
        // Urdu reads to the left: the same window goes on their left.
        let rtl = stack(short, mid, &[], &items, GAP, true);
        assert!(rtl[1].at.0 + 560 <= 784 - (640 - 352) / 2, "on the left in a right-to-left language: {rtl:?}");
        in_order(short, mid, &[], &rtl, &items);
        // Nothing else changes with the language: what fits under the pill is where it was.
        assert_eq!(ltr[0], rtl[0]);
    }

    #[test]
    fn a_right_to_left_language_mirrors_the_stack() {
        // The same pill mirrored across the display, in Urdu: every window mirrored.
        let short = WorkArea { x: 0, y: 0, w: 1920, h: 560 };
        let items = [item(CAPTIONS), item(ASSIST)];
        let ltr = stack(short, hub((100, 200), PillSide::Left, false), &[], &items, GAP, false);
        let rtl = stack(short, hub((1920 - 100 - 352, 200), PillSide::Right, false), &[], &items, GAP, true);
        assert!(ltr.iter().chain(&rtl).all(|p| p.free), "{ltr:?} {rtl:?}");
        for ((l, r), i) in ltr.iter().zip(&rtl).zip(&items) {
            assert_eq!(r.at.0, 1920 - l.at.0 - i.size.0 as i32, "mirrored: {ltr:?} {rtl:?}");
            assert_eq!(r.at.1, l.at.1);
        }
    }

    #[test]
    fn a_window_the_person_moved_keeps_its_place_relative_to_the_pill_while_it_is_free() {
        // The captions dragged 40 to the right of the pill's own spot: they stay there wherever the pill goes.
        let top = hub((300, 37), PillSide::Centre, false);
        let offset = offset_of(top.pill, (300 + 40, 37 + 84 + 60));
        let items = [Item { size: CAPTIONS, offset: Some(offset) }];
        let placed = stack(AREA, top, &[], &items, GAP, false);
        assert_eq!(placed[0].at, (340, 37 + 84 + 60));
        let moved = hub((500, 100), PillSide::Centre, false);
        assert_eq!(stack(AREA, moved, &[], &items, GAP, false)[0].at, (540, 100 + 84 + 60), "it follows the pill");
        // Dragged onto the pill: kept clear of it, along the way the stack goes.
        let onto = [Item { size: CAPTIONS, offset: Some((0, 10)) }];
        let placed = stack(AREA, top, &[], &onto, GAP, false);
        in_order(AREA, top, &[], &placed, &onto);
        assert_eq!(placed[0].at.0, 300, "its own side-to-side place");
    }

    #[test]
    fn a_saved_place_that_covers_the_pill_or_a_window_kept_before_it_gives_way() {
        // BA-06, as a 1147×745 Mac had it: the card saved at 579,37 480×538, the pill at 787,85, the captions at
        // 663,178 484×180. The card covered the pill and the captions.
        let area = WorkArea { x: 0, y: 26, w: 1147, h: 719 };
        let top = hub((787, 85), PillSide::Centre, false);
        let captions = Frame::new((663, 178), (484, 180));
        let card = Frame::new((579, 37), (480, 538));
        assert_eq!(keeps_place(top.pill, &[(false, captions), (false, card)]), [true, false], "the card gives way");
        // It goes where the stack has room, clear of the pill and the captions, wholly on the display.
        let items = [Item { size: (card.w, card.h), offset: None }];
        let placed = stack(area, top, &[captions], &items, GAP, false);
        in_order(area, top, &[captions], &placed, &items);
        // The after-call card and the Record? prompt are placed by their own rule and always keep theirs; a placed window
        // over one of them gives way, and the first placed of two that cover each other keeps its place.
        let prompt = Frame::new((700, 300), (300, 120));
        assert_eq!(keeps_place(top.pill, &[(true, prompt), (false, Frame::new((650, 320), (200, 60)))]), [true, false]);
        assert_eq!(keeps_place(top.pill, &[(true, Frame::new((800, 90), (320, 72)))]), [true], "own place, even by the pill");
        let apart = Frame::new((40, 400), (300, 100));
        assert_eq!(keeps_place(top.pill, &[(false, captions), (false, apart), (false, Frame::new((100, 450), (200, 60)))]), [true, true, false]);
        // Where nothing is covered every placed window stays where the person left it.
        assert_eq!(keeps_place(top.pill, &[(false, captions), (false, apart)]), [true, true]);
    }

    #[test]
    fn the_pill_s_menu_opens_over_the_stack_which_never_moves_for_it() {
        // While the menu shows, the pill's window is 300 tall: under the pill, or over a pill low on its display. The
        // stack sees the pill closed either way, so the captions stay where they are under it.
        let closed = Frame::new((544, 37), PILL);
        assert_eq!(closed_pill(Frame::new((544, 37), (352, 300)), PILL.1, false), closed);
        assert_eq!(closed_pill(closed, PILL.1, false), closed, "closed, the same");
        assert_eq!(closed_pill(Frame::new((544, 500), (352, 300)), PILL.1, true), Frame::new((544, 716), PILL), "its bottom");
        let items = [item(CAPTIONS)];
        let open = Hub { pill: closed_pill(Frame::new((544, 37), (352, 300)), PILL.1, false), side: PillSide::Centre, up: false };
        let placed = stack(AREA, open, &[], &items, GAP, false);
        assert_eq!(placed[0].at.1, 37 + 84 + GAP, "right under the closed pill, menu or not");
        in_order(AREA, open, &[], &placed, &items);
    }

    #[test]
    fn a_display_too_small_for_all_of_them_says_which_window_found_no_free_place() {
        let tiny = WorkArea { x: 0, y: 0, w: 800, h: 300 };
        let items = [item(ASSIST)];
        let placed = stack(tiny, hub((224, 0), PillSide::Centre, false), &[], &items, GAP, false);
        assert!(!placed[0].free);
        let at = Frame::new(placed[0].at, ASSIST);
        assert!(at.x >= 0 && at.y >= 0, "still on the display where it can be: {at:?}");
    }

    #[test]
    fn the_card_keeps_clear_of_the_record_prompt_on_a_1920_by_1080_and_a_1440_by_900_display() {
        // The Record? prompt's window where its own rule puts it (top right, overlay::prompt_spot), and the dictation
        // capsule, the captions (three lines) and the card as overlay/mod.rs builds them at 100 %.
        let size = |s: (f64, f64)| (s.0 as u32, s.1 as u32);
        let (prompt_size, card) = (size(super::super::MIC_PROMPT_SIZE), size(super::super::ASSIST_SIZE));
        let items = [item(DICTATION), item(size(super::super::geometry::caption_overlay_size(3))), item(card)];
        let prompt = |area: WorkArea| Frame::new(super::super::prompt_spot(area, prompt_size, 1.0), prompt_size);

        // 1920×1080 less a 31 pt menu bar (smoke run 50908488755, macOS 26 Intel): the pill top-centre and the after-call
        // window at its tallest under it, so the card has no room under or over the pill and goes beside it, on the
        // right, where the prompt is.
        let wide = WorkArea { x: 0, y: 31, w: 1920, h: 1049 };
        let top = hub(((1920 - 352) / 2, 43), PillSide::Centre, false);
        let after = Frame::new((top.pill.x - 4, top.pill.bottom() + GAP), (360, super::super::REVIEW_MAX_HEIGHT as u32));
        // Not counted, the prompt was covered: the smoke run's very frames.
        let blind = stack(wide, top, &[after], &items, GAP, false);
        assert_eq!(frames(&blind, &items)[2], Frame::new((1198, 43), card));
        assert_eq!(prompt(wide), Frame::new((1554, 37), prompt_size));
        assert!(frames(&blind, &items)[2].overlaps(&prompt(wide)));
        // Counted, the card goes beside the stack on its other side, level with the pill (from the stack to the display's
        // right edge the prompt is in the way), and nothing covers anything.
        let placed = stack(wide, top, &[after, prompt(wide)], &items, GAP, false);
        assert_eq!(placed[2].at, (730 - GAP - 560, 43), "{placed:?}");
        in_order(wide, top, &[after, prompt(wide)], &placed, &items);
        // With the after-call window small, everything goes under the pill, as before, and the prompt isn't in the way.
        let small = Frame::new((top.pill.x - 4, top.pill.bottom() + GAP), CARD);
        let placed = stack(wide, top, &[small, prompt(wide)], &items, GAP, false);
        assert!(placed.iter().all(|p| p.at.1 > top.pill.y), "{placed:?}");
        in_order(wide, top, &[small, prompt(wide)], &placed, &items);

        // 1440×900 less a 25 pt menu bar: the person moved the pill to the right edge, below the prompt. The card has no
        // room under it (the dictation capsule and the captions are there) and went over it, into the prompt; now it
        // goes beside the stack, on the left.
        let right = hub((1440 - 352 - 12, 400), PillSide::Right, false);
        assert!(!right.pill.overlaps(&prompt(AREA)), "the pill is clear of the prompt");
        let blind = stack(AREA, right, &[], &items, GAP, false);
        assert!(frames(&blind, &items)[2].overlaps(&prompt(AREA)), "{blind:?}");
        let placed = stack(AREA, right, &[prompt(AREA)], &items, GAP, false);
        assert_eq!(placed[2].at, (400, 400), "{placed:?}");
        in_order(AREA, right, &[prompt(AREA)], &placed, &items);
        // The pill top-centre on the same display: the whole stack under it, clear of the prompt.
        let top = hub(((1440 - 352) / 2, 37), PillSide::Centre, false);
        let placed = stack(AREA, top, &[prompt(AREA)], &items, GAP, false);
        assert!(placed.iter().all(|p| p.at.1 > top.pill.y), "{placed:?}");
        in_order(AREA, top, &[prompt(AREA)], &placed, &items);
    }

    #[test]
    fn with_the_record_prompt_on_nothing_covers_it_wherever_the_stack_fits_at_1920_and_1440() {
        // A 1920×1080 and a 1440×900 display, each with and without the Dock at the bottom; the pill high or low in the
        // middle; the after-call window by the pill (small or at its tallest) or not; the card alone, or the dictation
        // capsule, the captions and the card; in English and in Urdu. Wherever every window found a free place (the smoke
        // test checks the order only then), none covers the prompt, the pill, the after-call window or another.
        let size = |s: (f64, f64)| (s.0 as u32, s.1 as u32);
        let (prompt_size, card) = (size(super::super::MIC_PROMPT_SIZE), size(super::super::ASSIST_SIZE));
        let captions = size(super::super::geometry::caption_overlay_size(3));
        let displays = [
            ("1920×1080", WorkArea { x: 0, y: 31, w: 1920, h: 1049 }),
            ("1920×1080 with the Dock", WorkArea { x: 0, y: 31, w: 1920, h: 960 }),
            ("1440×900", WorkArea { x: 0, y: 25, w: 1440, h: 875 }),
            ("1440×900 with the Dock", WorkArea { x: 0, y: 25, w: 1440, h: 805 }),
        ];
        let mut checked = Vec::new();
        for (name, area) in displays {
            let prompt = Frame::new(super::super::prompt_spot(area, prompt_size, 1.0), prompt_size);
            let middle = area.x + (area.w as i32 - PILL.0 as i32) / 2;
            for up in [false, true] {
                let top = hub((middle, if up { area.y + area.h as i32 - 12 - PILL.1 as i32 } else { area.y + 12 }), PillSide::Centre, up);
                let after = |h: u32| Frame::new((top.pill.x - 4, if up { top.pill.y - GAP - h as i32 } else { top.pill.bottom() + GAP }), (360, h));
                for others in [vec![prompt], vec![after(CARD.1), prompt], vec![after(super::super::REVIEW_MAX_HEIGHT as u32), prompt]] {
                    for items in [vec![item(card)], vec![item(DICTATION), item(captions), item(card)]] {
                        for rtl in [false, true] {
                            let placed = stack(area, top, &others, &items, GAP, rtl);
                            if placed.iter().all(|p| p.free) {
                                in_order(area, top, &others, &placed, &items);
                                checked.push(name);
                            }
                        }
                    }
                }
            }
        }
        for (name, _) in displays {
            assert!(checked.contains(&name), "{name}: the stack fitted in some cases, so they were checked");
        }
    }

    #[test]
    fn the_smoke_test_finds_two_windows_that_cover_each_other() {
        let a = Frame::new((0, 0), (100, 100));
        let touching = Frame::new((100, 0), (100, 100));
        assert_eq!(any_overlap(&[("pill", a), ("overlay", touching)]), None, "touching is fine");
        let over = Frame::new((50, 50), (100, 100));
        assert_eq!(any_overlap(&[("pill", a), ("overlay", touching), ("assist", over)]), Some(("pill".into(), "assist".into())));
    }

    /// The picture set: each case drawn to scale as an SVG (`EL_STACK_PICTURES=<folder> cargo test --lib
    /// stack_pictures -- --ignored`), the display, the pill, the card and each window with its name.
    #[test]
    #[ignore = "writes the picture set when asked"]
    fn stack_pictures() {
        let Ok(dir) = std::env::var("EL_STACK_PICTURES") else { return };
        let dir = std::path::PathBuf::from(dir);
        std::fs::create_dir_all(&dir).unwrap();
        let short = WorkArea { x: 0, y: 0, w: 1920, h: 560 };
        let card = Frame::new((200 + 352 + GAP, 37), CARD);
        /// A picture: its name, the display, the pill, the windows placed by their own rule, the stack's, right to left.
        type Case = (&'static str, WorkArea, Hub, Vec<(&'static str, Frame)>, Vec<(&'static str, (u32, u32))>, bool);
        let cases: Vec<Case> = vec![
            ("pill-captions", AREA, hub((544, 37), PillSide::Centre, false), vec![], vec![("captions", CAPTIONS)], false),
            ("pill-assist", AREA, hub((544, 37), PillSide::Centre, false), vec![], vec![("Live Assist", ASSIST)], false),
            ("pill-dictation", AREA, hub((544, 37), PillSide::Centre, false), vec![], vec![("dictation", DICTATION), ("captions", CAPTIONS)], false),
            ("card-captions", AREA, hub((200, 37), PillSide::Left, false), vec![("after-call card", card)], vec![("captions", CAPTIONS)], false),
            ("low-corner", AREA, hub((0, 900 - 84), PillSide::Left, true), vec![], vec![("dictation", DICTATION), ("captions", CAPTIONS), ("Live Assist", ASSIST)], false),
            ("right-edge", AREA, hub((1440 - 352, 37), PillSide::Right, false), vec![], vec![("captions", CAPTIONS), ("Live Assist", ASSIST)], false),
            ("short-ltr", short, hub((784, 200), PillSide::Centre, false), vec![], vec![("captions", CAPTIONS), ("Live Assist", ASSIST)], false),
            ("short-rtl", short, hub((784, 200), PillSide::Centre, false), vec![], vec![("captions", CAPTIONS), ("Live Assist", ASSIST)], true),
        ];
        for (name, area, hub, others, windows, rtl) in cases {
            let items: Vec<Item> = windows.iter().map(|(_, size)| item(*size)).collect();
            let placed = stack(area, hub, &others.iter().map(|(_, f)| *f).collect::<Vec<_>>(), &items, GAP, rtl);
            let mut svg = format!(
                "<svg xmlns='http://www.w3.org/2000/svg' width='{w}' height='{h}' viewBox='{x} {y} {w} {h}' font-family='-apple-system,Segoe UI,sans-serif' font-size='16'>\
                 <rect x='{x}' y='{y}' width='{w}' height='{h}' fill='#f4f4f6' stroke='#888'/>",
                x = area.x,
                y = area.y,
                w = area.w,
                h = area.h
            );
            let mut draw = |label: &str, f: Frame, fill: &str| {
                svg.push_str(&format!(
                    "<rect x='{}' y='{}' width='{}' height='{}' rx='10' fill='{fill}' fill-opacity='0.85' stroke='#333'/><text x='{}' y='{}'>{label}</text>",
                    f.x,
                    f.y,
                    f.w,
                    f.h,
                    f.x + 10,
                    f.y + 24
                ));
            };
            draw("pill", hub.pill, "#e5484d");
            for (label, frame) in &others {
                draw(label, *frame, "#8e8c99");
            }
            for ((label, size), p) in windows.iter().zip(&placed) {
                draw(label, Frame::new(p.at, *size), if p.free { "#3e63dd" } else { "#f76b15" });
            }
            svg.push_str(&format!("<text x='{}' y='{}' fill='#555'>{name}{}</text></svg>", area.x + 10, area.y + area.h as i32 - 12, if rtl { " (right to left)" } else { "" }));
            std::fs::write(dir.join(format!("{name}.svg")), svg).unwrap();
        }
    }

    #[test]
    fn captions_put_in_order_from_the_after_call_windows_old_frame_cover_it_where_it_went() {
        // Intel CI run 50427600186: the after-call window moved 13 pt down while a restack that had read it was still
        // running; that one moved the captions last, to (730, 462), over the window at (780, 299).
        let area = WorkArea { x: 0, y: 25, w: 1920, h: 1055 };
        let top = hub((784, 37), PillSide::Centre, false);
        let captions = (460, 146);
        let items = [item(DICTATION), item(captions), item((560, 360))];
        let (read, now) = (Frame::new((780, 286), (360, 168)), Frame::new((780, 299), (360, 168)));
        let stale = stack(area, top, &[read], &items, GAP, false);
        assert_eq!(stale[1].at, (730, 462), "the failed run's captions");
        assert!(Frame::new(stale[1].at, captions).overlaps(&now), "over the window where it went");
        // Read after it moved (the restacks one at a time, the last one starting after the others): in order.
        let fresh = stack(area, top, &[now], &items, GAP, false);
        in_order(area, top, &[now], &fresh, &items);
    }

    #[test]
    fn every_ask_is_done_by_one_runner_and_settles_the_stack() {
        let restacks = Restacks::new();
        assert!(restacks.settled(), "nothing asked for");
        let mut runs = 0;
        assert!(!restacks.drain(|| runs += 1), "nothing to do");
        let (first, second) = (restacks.ask(), restacks.ask());
        assert!(!restacks.settled() && !restacks.latest(first) && restacks.latest(second));
        assert!(restacks.drain(|| runs += 1));
        assert_eq!(runs, 1, "one restack covers both asks made before it started");
        assert!(restacks.settled());
        assert!(!restacks.drain(|| runs += 1), "done: nothing runs again");
        restacks.ask();
        assert!(!restacks.settled(), "asked again");
    }

    #[test]
    fn a_restack_asked_for_while_one_runs_starts_after_it_is_done() {
        use std::sync::mpsc::channel;
        use std::sync::{Arc, Mutex};
        let restacks = Arc::new(Restacks::new());
        let log = Arc::new(Mutex::new(Vec::new()));
        let (tell, started) = channel();
        let (release, held) = channel::<()>();
        restacks.ask();
        let (r, l) = (restacks.clone(), log.clone());
        let runner = std::thread::spawn(move || {
            let mut nth = 0;
            r.drain(|| {
                nth += 1;
                l.lock().unwrap().push(format!("{nth} reads"));
                if nth == 1 {
                    tell.send(()).unwrap();
                    // Still moving windows (a busy main thread) when the next one is asked for.
                    held.recv().unwrap();
                }
                l.lock().unwrap().push(format!("{nth} moves"));
            })
        });
        started.recv().unwrap();
        restacks.ask();
        // Another caller finds the runner and leaves its ask to it, without waiting.
        assert!(!restacks.drain(|| log.lock().unwrap().push("beside".into())));
        assert!(!restacks.settled());
        release.send(()).unwrap();
        assert!(runner.join().unwrap());
        assert_eq!(*log.lock().unwrap(), ["1 reads", "1 moves", "2 reads", "2 moves"], "the last to move read what the first left");
        assert!(restacks.settled());
    }

    #[test]
    fn a_restack_that_panics_is_counted_done_and_the_next_one_runs() {
        let restacks = Restacks::new();
        restacks.ask();
        assert!(restacks.drain(|| panic!("a window went away")));
        assert!(restacks.settled(), "never left waiting");
        restacks.ask();
        let mut ran = false;
        assert!(restacks.drain(|| ran = true) && ran, "the runner was let go");
    }
}

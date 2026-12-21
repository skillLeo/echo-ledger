//! Screen help's fakes for the integration tests: a made-up editor window and a screen system that captures only it.

#![allow(dead_code)]

use desktop_lib::assist::screen_help::{Kind, Picked};
use desktop_lib::screens::platform::{Frame, Grab, ScreenSystem, Target, Wanted};
use desktop_lib::screens::privacy::HoldReason;

/// A made-up editor window: dark lines of "code" on a light page, the same every time.
pub fn editor(width: u32, height: u32) -> Frame {
    let mut bgra = Vec::with_capacity((width * height * 4) as usize);
    for y in 0..height {
        for x in 0..width {
            let gutter = x < width / 12;
            // A few short lines of "code" near the top: the picture stays small in the committed file.
            let line = y < 240 && (y / 20) % 2 == 0 && (x / 40) % 3 != 0 && x > width / 10 && x < width / 2;
            let [r, g, b] = if gutter { [40, 44, 52] } else if line { [33, 90, 170] } else { [250, 250, 248] };
            bgra.extend_from_slice(&[b, g, r, 255]);
        }
    }
    Frame { width, height, stride: width as usize * 4, bgra }
}

pub struct Window;
impl Grab for Window {
    fn target(&self) -> Target {
        Target::Window(1)
    }
    fn grab(&mut self) -> Result<Option<Frame>, String> {
        Ok(Some(editor(1600, 1000)))
    }
}
pub struct System;
impl ScreenSystem for System {
    fn supported(&self) -> bool {
        true
    }
    fn borderless(&self) -> bool {
        true
    }
    fn permission(&self) -> bool {
        true
    }
    fn request_permission(&self) -> bool {
        true
    }
    fn find_target(&self, _: &Wanted<'_>) -> Result<Target, HoldReason> {
        Ok(Target::Window(1))
    }
    fn open(&self, _: Target) -> Result<Box<dyn Grab>, String> {
        Ok(Box::new(Window))
    }
}

pub fn window() -> Picked {
    Picked { kind: Kind::Window, id: 1, title: "UserController.php - shop-admin - Visual Studio Code".into(), app: "Code".into() }
}

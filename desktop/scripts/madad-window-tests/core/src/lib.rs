//! The files that decide where the call window stands, taken as they are from desktop/src-tauri/src/overlay/. Only what
//! those files name from the rest of the app is written here again, and none of it has to do with a place.
#![allow(dead_code)]

pub mod overlay;

pub mod settings {
    pub enum CaptionSize {
        Small,
        Medium,
        Large,
    }
    pub enum CaptionWidth {
        Narrow,
        Normal,
        Wide,
    }
}

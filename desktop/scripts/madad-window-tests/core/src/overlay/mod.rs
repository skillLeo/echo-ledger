#[path = "../../../../../src-tauri/src/overlay/compact.rs"]
pub mod compact;
#[path = "../../../../../src-tauri/src/overlay/geometry.rs"]
pub mod geometry;
pub mod call;

pub const OVERLAY: &str = "overlay";
pub const ASSIST: &str = "assist";

/// What a hit region says of an edge (overlay/place.rs). Nothing in the tests has one.
pub mod place {
    use serde::{Deserialize, Serialize};

    #[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
    pub enum Edge {
        N,
    }

    impl Edge {
        pub fn sides(self) -> (i8, i8) {
            (0, -1)
        }
    }

    pub struct Grip {
        pub edge: Edge,
        pub rows: bool,
    }
}

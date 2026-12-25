//! The second hearing of a call: while a call is recorded, the sound of both sides also goes to the relay, where other
//! engines can listen again to a line whose numbers or names are in doubt. It is never needed for the recording or the
//! captions, and neither ever waits for it.
//!
//! - The recorder hands over each piece right after it is in the file (`audio::recorder::Piece`).
//! - [`line`] cuts one side into the messages of `madad-sound`, each with its place on the recording clock. The rules of it
//!   stand in that crate, for the phone too.
//! - [`sender`] brings them to the relay over one connection, keeps 5 seconds while the relay is away, and comes back.
//! - [`app`] is what it needs of this app: the server's ticket, the recorder and the two languages.
//!
//! `madad::call` starts and ends it with a call.

pub mod app;
pub mod line;
pub mod sender;

/// What is said when the relay can't take the sound: once for each time it is away.
pub const PAUSED: &str = "Checks are paused. Captions continue.";

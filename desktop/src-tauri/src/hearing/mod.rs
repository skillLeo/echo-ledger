//! The second hearing of a call: while a call is recorded, the sound of both sides also goes to the relay, where other
//! engines can listen again to a line whose numbers or names are in doubt. It is never needed for the recording or the
//! captions, and neither ever waits for it.
//!
//! - The recorder hands over each piece right after it is in the file (`audio::recorder::Piece`).
//! - [`line`] cuts one side into the messages of `madad-sound`, each with its place on the recording clock.
//! - [`sender`] brings them to the relay over one connection, keeps 5 seconds while the relay is away, and comes back.
//!
//! Nothing in the app starts it yet.

pub mod line;
pub mod sender;

use std::sync::Arc;

use crate::assist::client::{Refresh, RelayGrant};
use crate::audio::types::Channel;
use crate::audio::CaptureController;
use sender::{Counts, Policy, Sender, SoundEvent};

/// What is said when the relay can't take the sound: once for each time it is away.
pub const PAUSED: &str = "Checks are paused. Captions continue.";

/// The sound of the running call on its way to the relay. Dropping it ends it.
pub struct Hearing {
    sender: Sender,
}

impl Hearing {
    /// From now on both sides of the call `capture` records go to the relay. A note's sound never does
    /// ([`CaptureController::set_check_sink`]). Within the async runtime.
    pub fn start(capture: &CaptureController, grant: RelayGrant, refresh: Refresh, policy: Policy, on_event: impl Fn(SoundEvent) + Send + Sync + 'static) -> Self {
        let hearing = Self { sender: sender::spawn(grant, refresh, policy, Arc::new(on_event)) };
        for side in [Channel::Mic, Channel::System] {
            hearing.mute(capture, side, false);
        }
        hearing
    }

    /// A muted side is not even handed over: none of its sound leaves the computer until it is unmuted. Its time stays a
    /// gap.
    pub fn mute(&self, capture: &CaptureController, side: Channel, muted: bool) {
        capture.set_check_sink(side, (!muted).then(|| self.sender.sink()));
    }

    pub fn counts(&self) -> Counts {
        self.sender.counts()
    }

    /// The call ended, or the checks were switched off: what is still here goes out, then the connection closes.
    pub fn stop(&self, capture: &CaptureController) {
        for side in [Channel::Mic, Channel::System] {
            self.mute(capture, side, true);
        }
        self.sender.stop();
    }
}

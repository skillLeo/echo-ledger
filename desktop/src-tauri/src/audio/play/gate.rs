//! Whether a proof may be heard at all (pure). Everything it is told must speak for it; what is not known speaks
//! against it, and the proof opens as text.

use serde::Serialize;

use super::answers::Answers;
use crate::audio::devices::headphones_in_use;
use crate::audio::platform::{OutputDevice, OutputForm};

/// What is known of the output and of the running recording.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Facts {
    /// The device the system plays on now.
    pub output: Option<OutputDevice>,
    /// The output hands its sound on to other devices (a Mac's multi-output or virtual device): its name doesn't say
    /// where the sound comes out.
    pub combined: bool,
    /// A recording here takes everything this computer plays: Windows below build 20348, or one that fell back to it.
    pub whole_system: bool,
    /// The running recording's tap leaves our own sound out (`platform::macos::own_sound_left_out`); true where nothing
    /// records, and on Windows, where [`Facts::whole_system`] answers.
    pub left_out: bool,
}

/// Why a proof opens as text only.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Why {
    /// The app doesn't play proofs yet ([`super::ON`]).
    Off,
    NoOutput,
    /// Everyone in the room would hear it, and the microphone too.
    Speakers,
    /// It cannot be told where the sound comes out: a device that hands it on, or one output for speakers and headphones.
    NotCertain,
    /// It may be headphones or a speaker, only the person can say, and they have not said it for this device yet.
    Ask,
    /// The recording takes all sound of this computer, the proof with it.
    WholeSystem,
    /// The running recording could not leave our own sound out.
    InRecording,
    /// The headset was pulled out, or the sound moved to another output, while the proof played.
    Changed,
    /// The output could not be opened, or took no sound.
    NoSound,
}

/// Who answers for the headphones.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Headphones {
    /// The system where it is certain ([`certain`]), else the person's own answer for this device.
    Certain(Answers),
    /// The person who runs the measuring test, on purpose (tests/private_sound.rs). The app never asks this way.
    Vouched,
}

/// Names only a device worn on the ears has. Never "hands-free": a car has that too.
const WORN_NAMES: [&str; 6] = ["headset", "headphone", "earphone", "earbud", "airpods", "buds"];

/// Whether the name is a speaker's, by the list the headphones hint uses, whatever the device is connected with: only such
/// a name stops a Bluetooth device from passing there.
fn says_speaker(name: &str) -> bool {
    !headphones_in_use(Some(&OutputDevice { name: name.to_owned(), bluetooth: true, form: OutputForm::Unknown }))
}

/// Whether the output is headphones beyond doubt: the system says so, or its own name does. `devices::headphones_in_use`
/// also takes any Bluetooth device it doesn't know, which is right for a hint and wrong here. With a plug the system only
/// knows the socket: desk speakers in the headphone jack are "headphones" to it. A speaker's name counts more than the
/// form: Windows calls the call side of a Bluetooth speaker a headset, and one output for both ("Speakers/Headphones")
/// plays on into the room when the plug is pulled, without another output to notice.
pub fn certain(output: &OutputDevice) -> bool {
    match output.form {
        OutputForm::Speakers => false,
        OutputForm::Headphones => output.bluetooth && !says_speaker(&output.name),
        OutputForm::Unknown => {
            let name = output.name.to_lowercase();
            WORN_NAMES.iter().any(|word| name.contains(word)) && !says_speaker(&output.name)
        }
    }
}

/// `Ok` when a proof may play now, else why it opens as text only.
pub fn gate(facts: &Facts, headphones: &Headphones) -> Result<(), Why> {
    if facts.whole_system {
        return Err(Why::WholeSystem);
    }
    let output = facts.output.as_ref().ok_or(Why::NoOutput)?;
    if let Headphones::Certain(answers) = headphones {
        let answer = answers.of(&output.name);
        if output.form == OutputForm::Speakers || answer == Some(false) {
            return Err(Why::Speakers);
        }
        if facts.combined || says_speaker(&output.name) {
            return Err(Why::NotCertain);
        }
        // Nobody is asked for a proof that could not play anyway.
        if facts.left_out && answer.is_none() && !certain(output) {
            return Err(Why::Ask);
        }
    }
    if facts.left_out { Ok(()) } else { Err(Why::InRecording) }
}

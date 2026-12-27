//! "Is this a headset?": what the person answered, once for each output the system cannot tell from a speaker. A headphone
//! jack is one of them: desk speakers go into it too. Kept on this computer only, by the name the system gives the device.

use std::collections::BTreeMap;
use std::io;
use std::path::Path;
use std::sync::Mutex;

use serde::{Deserialize, Serialize};

/// The file in the app's data folder.
pub const FILE: &str = "headsets.json";

/// By the device's name: whether it is worn on the ears.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Answers(BTreeMap<String, bool>);

impl Answers {
    /// A file that is not there or cannot be read holds no answer: the person is asked again, and nothing plays before.
    pub fn read(dir: &Path) -> Self {
        std::fs::read(dir.join(FILE)).ok().and_then(|bytes| serde_json::from_slice(&bytes).ok()).unwrap_or_default()
    }

    pub fn of(&self, device: &str) -> Option<bool> {
        self.0.get(device).copied()
    }

    pub fn all(&self) -> impl Iterator<Item = (&str, bool)> {
        self.0.iter().map(|(device, headset)| (device.as_str(), *headset))
    }

    #[must_use]
    pub fn with(mut self, device: &str, headset: bool) -> Self {
        self.0.insert(device.to_owned(), headset);
        self
    }
}

/// Keeps one answer beside the others. Written beside the file first, so a crash meanwhile never leaves half of it.
pub fn keep(dir: &Path, device: &str, headset: bool) -> io::Result<()> {
    static ONE: Mutex<()> = Mutex::new(());
    let _one = ONE.lock().unwrap_or_else(|p| p.into_inner());
    let answers = Answers::read(dir).with(device, headset);
    let (file, tmp) = (dir.join(FILE), dir.join(format!("{FILE}.tmp")));
    std::fs::write(&tmp, serde_json::to_vec(&answers)?)?;
    std::fs::rename(tmp, file)
}

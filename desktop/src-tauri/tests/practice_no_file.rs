//! Practice's microphone (V23-08) writes no file: its own test binary, because it points the working folder, the temp
//! folder and the app's data folder (where recordings go) at a folder of its own while the microphone runs. Nothing else
//! runs in this process meanwhile.

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::{Arc, mpsc};
use std::thread;

use desktop_lib::audio::types::{AudioChunk, Channel};

/// The app's bundle identifier (tauri.conf.json): its data folder's name.
const IDENTIFIER: &str = "com.echoledger.desktop";

/// The variables that place the home, temp and data folders on each platform.
const PLACES: [&str; 8] = ["HOME", "USERPROFILE", "APPDATA", "LOCALAPPDATA", "XDG_DATA_HOME", "TMPDIR", "TMP", "TEMP"];

/// The app's data folder under `home` as Tauri's `app_data_dir` finds it on this platform (its variables pointed there).
fn data_dir(home: &Path) -> PathBuf {
    if cfg!(target_os = "macos") {
        home.join("Library/Application Support").join(IDENTIFIER)
    } else {
        // Windows: %APPDATA%; Linux: $XDG_DATA_HOME (both pointed at `home`).
        home.join(IDENTIFIER)
    }
}

/// Every file and folder under `root`, as paths relative to it.
fn everything(root: &Path) -> Vec<PathBuf> {
    let mut found = Vec::new();
    let mut folders = vec![root.to_path_buf()];
    while let Some(folder) = folders.pop() {
        for entry in std::fs::read_dir(&folder).unwrap().flatten() {
            let path = entry.path();
            found.push(path.strip_prefix(root).unwrap().to_path_buf());
            if path.is_dir() {
                folders.push(path);
            }
        }
    }
    found.sort();
    found
}

#[test]
fn practice_s_microphone_goes_to_its_socket_alone_and_writes_no_file() {
    // The run's microphone (audio::mic_only, dictation's too): each chunk becomes 16-bit PCM for the speech engine's
    // socket, and nothing lands in the working folder, the temp folder or the recordings folder.
    let folder = tempfile::tempdir().unwrap();
    let root = folder.path().canonicalize().unwrap();
    let recordings = desktop_lib::net::sync::paths::recordings(&data_dir(&root));
    std::fs::create_dir_all(&recordings).unwrap();
    std::fs::create_dir_all(root.join("work")).unwrap();
    let before = (std::env::current_dir().unwrap(), PLACES.map(|name| (name, std::env::var_os(name))));
    std::env::set_current_dir(root.join("work")).unwrap();
    for name in PLACES {
        // SAFETY: this binary's only test; nothing else reads the environment meanwhile.
        unsafe { std::env::set_var(name, &root) };
    }
    assert_eq!(std::env::temp_dir().canonicalize().unwrap(), root);
    let present = everything(&root);
    let (chunks, from_mic) = mpsc::channel();
    let (sink, mut socket) = tokio::sync::mpsc::unbounded_channel();
    let level = Arc::new(AtomicU32::new(0));
    let mic = {
        let level = level.clone();
        thread::spawn(move || desktop_lib::audio::mic_only::forward(from_mic, sink, level))
    };
    for _ in 0..3 {
        chunks.send(AudioChunk { channel: Channel::Mic, samples: vec![0.5; 160], ts_ns: None, discontinuity: false }).unwrap();
    }
    drop(chunks);
    mic.join().unwrap();
    let after = everything(&root);
    std::env::set_current_dir(&before.0).unwrap();
    for (name, value) in before.1 {
        // SAFETY: as above.
        unsafe {
            match value {
                Some(value) => std::env::set_var(name, value),
                None => std::env::remove_var(name),
            }
        }
    }
    let mut pcm = Vec::new();
    while let Ok(bytes) = socket.try_recv() {
        pcm.extend(bytes);
    }
    assert_eq!(pcm.len(), 3 * 160 * 2, "every sample reaches the socket");
    assert_eq!(i16::from_le_bytes([pcm[0], pcm[1]]), desktop_lib::audio::dsp::f32_to_i16(0.5));
    assert!(f32::from_bits(level.load(Ordering::Relaxed)) > 0.0, "the level is kept");
    assert_eq!(after, present, "no file anywhere: the working folder, the temp folder or {}", recordings.display());
    assert!(std::fs::read_dir(&recordings).unwrap().next().is_none(), "the recordings folder stays empty");
    // What the practice's path runs names no writer: no recorder, no file, no recording start.
    let source = [include_str!("../src/audio/mic_only.rs"), practice_run_source()].concat();
    for writer in ["Recorder", "MonoWav", "File::create", "fs::write", "create_dir", "start_recording", "capture.start", "storage::", "paths::recordings"] {
        assert!(!source.contains(writer), "{writer}");
    }
}

/// `stt/shared.rs`' practice run, as written.
fn practice_run_source() -> &'static str {
    let shared = include_str!("../src/stt/shared.rs");
    let at = shared.find("async fn open_practice_run(").expect("the practice's run");
    let body = &shared[at..];
    &body[..body.find("\n}\n").expect("its end")]
}

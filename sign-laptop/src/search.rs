//! Looks for the key file. Nobody has touched it for a while, so it may have another folder or another name: the content
//! counts, and only the key whose public half is in the apps.

use std::collections::{HashSet, VecDeque};
use std::fs::{self, DirEntry, File};
use std::io::{ErrorKind, Read};
use std::path::{Path, PathBuf};

use zeroize::Zeroizing;

use crate::key::{Kind, Locked, Public, Secret, look};
use crate::list::Behind;
use crate::words::{self, Words};

/// A key file has 348 letters. An editor may have doubled them; the oldest form has 260. The public half has fewer: it lies
/// beside every key, so it counts only where the key itself should be.
const SIZES: std::ops::RangeInclusive<u64> = 200..=1100;
/// More than that is no key file, also when somebody points at it.
const LARGEST: u64 = 64 * 1024;
/// Folders of Windows and of programs: nobody puts a key there, and they hold most of a computer's files.
const NOT_THERE: [&str; 12] = [
    "windows", "windows.old", "program files", "program files (x86)", "programdata", "appdata", "$recycle.bin",
    "system volume information", "recovery", "msocache", "node_modules", ".git",
];

/// How a search ends.
pub enum Found {
    /// The right key, and it is open.
    Right(PathBuf, Box<Secret>),
    /// A key that asks for its password.
    Locked(PathBuf, Locked),
    /// No key that fits, and why not.
    Nothing(Words),
}

/// The usual place, then the other files of its folder, then `elsewhere`, which may take a while.
pub fn find(behind: &Behind, elsewhere: impl FnOnce(&mut Search)) -> Found {
    let mut search = Search::new(&behind.list.public);
    if !search.file(&behind.place) {
        behind.place.parent().map(|folder| search.folder(folder));
    }
    // What lies in the usual folder says more than what lies elsewhere.
    let here = search.problem().cloned();
    // A key with a password lies there, or one that only another Windows account may open: that is the one, no need to look on.
    if search.right.is_none() && search.locked.is_empty() && here.as_ref().is_none_or(|(why, _)| *why != Why::Refused) {
        elsewhere(&mut search);
    }
    let words = here.or_else(|| search.problem().cloned()).map_or_else(|| words::no_key(&behind.place), |(_, words)| words);
    search.end(words)
}

/// One file that a person has chosen.
pub fn chosen(file: &Path, public: &Public) -> Found {
    let mut search = Search::new(public);
    search.file(file);
    let words = search.problem().cloned().map_or_else(|| words::not_a_key(file), |(_, words)| words);
    search.end(words)
}

/// Asks for the password, three times at most. `ask` gets the sentence to show; `None`: the person does not want to go on.
pub fn unlock(locked: &Locked, mut ask: impl FnMut(&str) -> Option<Zeroizing<String>>) -> Result<Box<Secret>, Words> {
    let mut sentence = words::PASSWORD;
    let mut attempts = 0;
    while attempts < 3 {
        let password = ask(sentence).ok_or_else(words::password_missing)?;
        // An empty one was tried already, and it is no attempt.
        if password.is_empty() {
            sentence = words::PASSWORD_EMPTY;
            continue;
        }
        if let Some(secret) = locked.open(&password) {
            return Ok(secret);
        }
        attempts += 1;
        sentence = words::PASSWORD_WRONG;
    }
    Err(words::password_wrong_three_times())
}

/// Why a file is of no use. The first of these says the most.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
enum Why {
    /// Windows does not let this account open it.
    Refused,
    /// Another program holds it, or its disk does not answer.
    Unreadable,
    Another,
    Damaged,
    PublicHalf,
}

pub struct Search<'a> {
    public: &'a Public,
    been: HashSet<PathBuf>,
    right: Option<(PathBuf, Box<Secret>)>,
    locked: VecDeque<(PathBuf, Locked)>,
    problems: Vec<(Why, Words)>,
}

impl<'a> Search<'a> {
    fn new(public: &'a Public) -> Self {
        Search { public, been: HashSet::new(), right: None, locked: VecDeque::new(), problems: Vec::new() }
    }

    fn end(self, otherwise: Words) -> Found {
        match (self.right, self.locked.into_iter().next()) {
            (Some((file, secret)), _) => Found::Right(file, secret),
            (None, Some((file, locked))) => Found::Locked(file, locked),
            (None, None) => Found::Nothing(otherwise),
        }
    }

    fn problem(&self) -> Option<&(Why, Words)> {
        self.problems.iter().min_by_key(|(why, _)| *why)
    }

    /// Looks at one file. `true`: it is the right key, and it is open.
    fn file(&mut self, file: &Path) -> bool {
        if self.right.is_some() || !self.been.insert(file.to_path_buf()) {
            return self.right.is_some();
        }
        match read(file).map(|content| look(&content)) {
            Ok(Kind::NoKey) => {}
            Ok(Kind::PublicHalf) => self.problems.push((Why::PublicHalf, words::public_half(file))),
            Ok(Kind::Damaged) => self.problems.push((Why::Damaged, words::damaged_key(file))),
            Ok(Kind::Open(secret)) if secret.belongs_to(self.public) => self.right = Some((file.into(), secret)),
            Ok(Kind::Open(_)) => self.problems.push((Why::Another, words::another_key(file))),
            // Its number stands under the password. The public half beside it tells whether to ask for the password at all.
            Ok(Kind::Locked(locked)) => match neighbour(file) {
                Some(public) if public != *self.public => self.problems.push((Why::Another, words::another_key(file))),
                Some(_) => self.locked.push_front((file.into(), locked)),
                None => self.locked.push_back((file.into(), locked)),
            },
            Err(error) if error.kind() == ErrorKind::NotFound => {}
            Err(error) if error.kind() == ErrorKind::PermissionDenied => self.problems.push((Why::Refused, words::refused(file))),
            Err(error) => self.problems.push((Why::Unreadable, words::unreadable(file, &error))),
        }
        self.right.is_some()
    }

    /// Looks at the small files of one folder, and not deeper.
    fn folder(&mut self, folder: &Path) -> bool {
        self.files(folder, &mut |_| {})
    }

    /// Looks through whole trees, the nearest folders first, until the key is there or `stop` says so.
    pub fn trees(&mut self, roots: &[PathBuf], stop: &dyn Fn() -> bool) {
        'all: for root in roots {
            let mut folders = VecDeque::from([root.clone()]);
            while let Some(folder) = folders.pop_front() {
                if stop() {
                    break 'all;
                }
                if self.been.insert(folder.clone()) && self.files(&folder, &mut |deeper| folders.push_back(deeper)) {
                    break 'all;
                }
            }
        }
        // A computer has many files that do not open. Out there this says nothing about the key.
        self.problems.retain(|(why, _)| *why >= Why::Another);
    }

    fn files(&mut self, folder: &Path, deeper: &mut dyn FnMut(PathBuf)) -> bool {
        let Ok(entries) = fs::read_dir(folder) else { return false };
        for entry in entries.flatten() {
            let Ok(kind) = entry.file_type() else { continue };
            // A link leads to a place that is looked at anyway, or in a circle.
            if kind.is_symlink() {
                continue;
            }
            if kind.is_dir() {
                let name = entry.file_name().to_string_lossy().to_lowercase();
                if !NOT_THERE.contains(&name.as_str()) {
                    deeper(entry.path());
                }
            } else if worth_a_look(&entry) && self.file(&entry.path()) {
                return true;
            }
        }
        false
    }
}

fn worth_a_look(entry: &DirEntry) -> bool {
    entry.metadata().is_ok_and(|about| SIZES.contains(&about.len()) && !only_in_the_cloud(&about))
}

/// OneDrive shows files that are not on the computer. To open one means to download it, so they are left alone.
#[cfg(windows)]
fn only_in_the_cloud(about: &fs::Metadata) -> bool {
    use std::os::windows::fs::MetadataExt;
    const OFFLINE: u32 = 0x1000;
    const RECALL_ON_OPEN: u32 = 0x4_0000;
    const RECALL_ON_DATA_ACCESS: u32 = 0x40_0000;
    about.file_attributes() & (OFFLINE | RECALL_ON_OPEN | RECALL_ON_DATA_ACCESS) != 0
}

#[cfg(not(windows))]
fn only_in_the_cloud(_: &fs::Metadata) -> bool {
    false
}

/// The key file is opened for reading only, here and nowhere else.
fn read(file: &Path) -> std::io::Result<Zeroizing<Vec<u8>>> {
    // All the room at once: a buffer that grows leaves copies behind.
    let mut content = Zeroizing::new(Vec::with_capacity(LARGEST as usize + 1));
    File::open(file)?.take(LARGEST).read_to_end(&mut content)?;
    Ok(content)
}

/// The public half that Tauri writes beside a key: the same name with ".pub" at the end.
fn neighbour(file: &Path) -> Option<Public> {
    let mut name = file.as_os_str().to_owned();
    name.push(".pub");
    Public::parse(std::str::from_utf8(&read(Path::new(&name)).ok()?).ok()?)
}

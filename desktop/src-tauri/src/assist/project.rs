//! Screen help's "Connect project folder": read-only access to one folder the person picked, so answers about their
//! own or a client's codebase use the right files. The folder is listed once ([`Folder::index`]: a file tree without
//! dependency, build and version-control folders, binaries or secrets) and searched by path and by content
//! ([`Folder::search`]). Each look takes the few files that matter, whole ([`Folder::files_for`]: the pinned ones, then
//! the ones the window and the question name, 8 files and 48 KB at most), as the relay's `screen_help.project`.
//!
//! Nothing is written here except by [`Folder::apply`], which only the person's Apply calls, after the panel showed
//! the change as a diff ([`Folder::preview`]): every edit is checked first (inside the folder, no link out of it, the
//! text to replace found exactly once), each file it replaces is copied to `.echoledger/undo/<time>-<id>/` inside the
//! folder, then all of them are written, or none. [`Folder::undo`] puts that copy back.
//!
//! Secrets never leave the computer: `.env` files, keys and certificates are never listed, searched or sent.

use std::collections::HashSet;
use std::fs;
use std::path::{Component, Path, PathBuf};

use serde::Serialize;

use super::protocol::{Edit, ScreenFile};

/// What one question takes from the folder: its name, its paths (the chosen files first) and the chosen files' text.
#[derive(Clone)]
pub struct ProjectContext {
    pub name: String,
    pub tree: Vec<String>,
    pub files: Vec<ProjectFile>,
}

#[derive(Clone)]
pub struct ProjectFile {
    pub path: String,
    pub text: String,
    pub truncated: bool,
}

/// At most this many files are listed (a monorepo stops there; the list says it was cut).
pub const MAX_FILES: usize = 20_000;
/// A file larger than this is never read (generated bundles, data dumps).
pub const MAX_FILE_BYTES: u64 = 512 * 1024;
/// At most this many paths go with a question (the tree), files the question chose first.
pub const TREE_PATHS: usize = 400;
/// At most this many files go with a question.
pub const FILES_PER_QUESTION: usize = 8;
/// And at most this many characters together.
pub const CHARS_PER_QUESTION: usize = 300_000;
/// One file is cut here.
pub const CHARS_PER_FILE: usize = 80_000;
/// At most this many bytes of file text go with one look (the relay's `project_too_large` is above it).
pub const BYTES_PER_LOOK: usize = 48 * 1024;
/// A path that goes with a look is at most this long (the relay's limit).
pub const PATH_CHARS: usize = 300;
/// A search or a question reads at most this many bytes of files.
const SCAN_BYTES: u64 = 64 * 1024 * 1024;

/// Folders that hold dependencies, builds, caches or version control: never listed.
const LEFT_OUT_DIRS: [&str; 23] = [
    UNDO_ROOT, ".git", ".hg", ".svn", "node_modules", "vendor", "target", "dist", "build", "out", ".next", ".nuxt", ".venv", "venv", "__pycache__", ".idea",
    ".gradle", "Pods", "DerivedData", "coverage", ".cache", ".turbo", "bower_components",
];

/// Where Apply keeps what it replaced, inside the project folder (never listed, never sent, ignored by git).
pub const UNDO_ROOT: &str = ".echoledger";

/// File endings that are never text worth reading (pictures, media, archives, fonts, binaries, databases).
const BINARY: [&str; 44] = [
    "png", "jpg", "jpeg", "gif", "webp", "bmp", "ico", "icns", "tiff", "psd", "mp3", "mp4", "mov", "wav", "ogg", "opus", "flac", "avi", "mkv", "zip",
    "gz", "tgz", "bz2", "xz", "7z", "rar", "jar", "war", "woff", "woff2", "ttf", "otf", "eot", "exe", "dll", "so", "dylib", "bin", "class", "o", "a",
    "sqlite", "db", "pdf",
];

/// Whether a file's name says it holds a secret: `.env` files (`.env.example` is a template and stays), keys and
/// certificates, credentials files.
pub fn is_secret(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    if lower == ".env" || (lower.starts_with(".env.") && !matches!(lower.as_str(), ".env.example" | ".env.sample" | ".env.dist")) {
        return true;
    }
    let ext = lower.rsplit_once('.').map(|(_, e)| e).unwrap_or("");
    matches!(ext, "pem" | "key" | "p12" | "pfx" | "jks" | "keystore" | "crt" | "cer" | "der" | "kdbx" | "ppk")
        || matches!(lower.as_str(), "id_rsa" | "id_dsa" | "id_ecdsa" | "id_ed25519" | "credentials.json" | "service-account.json" | ".npmrc" | ".pypirc" | ".netrc" | "auth.json")
}

fn is_binary(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    lower.rsplit_once('.').is_some_and(|(_, ext)| BINARY.contains(&ext)) || lower.ends_with(".min.js") || lower.ends_with(".lock") || lower == "package-lock.json"
}

/// A path part as Windows reads it, for comparing: lower case, without the trailing dots and spaces Windows drops.
fn comparable(part: &str) -> String {
    part.trim_end_matches(['.', ' ']).to_lowercase()
}

fn left_out_dir(name: &str) -> bool {
    let name = comparable(name);
    LEFT_OUT_DIRS.iter().any(|d| d.to_lowercase() == name)
}

/// Folders tools run code from (git hooks, editor tasks, CI, commit hooks, package binaries): never written by Apply.
const RUN_CODE_DIRS: [&str; 6] = [".git", ".vscode", ".github", ".husky", ".idea", ".bin"];

/// Windows' reserved device names, with or without an ending (`CON`, `nul.txt`, `COM1.log`).
fn is_device_name(part: &str) -> bool {
    let stem = part.split('.').next().unwrap_or(part).trim_end_matches(' ').to_ascii_uppercase();
    matches!(stem.as_str(), "CON" | "PRN" | "AUX" | "NUL")
        || ((stem.starts_with("COM") || stem.starts_with("LPT")) && stem.len() == 4 && stem.as_bytes()[3].is_ascii_digit() && stem.as_bytes()[3] != b'0')
}

/// A path the relay named, made safe to join to the folder (pure): relative, `/` or `\` between parts; no root, drive,
/// UNC path, stream (`:`), home folder (`~`) or control character; no `..`; no part Windows would read differently (ending in a dot or a
/// space, a device name like `CON.txt`); no part in a left-out folder, whatever its case; and no secret's name.
/// `None` otherwise.
pub fn safe_relative(path: &str) -> Option<PathBuf> {
    if path.is_empty() || path.starts_with(['/', '\\', '~']) || path.contains(':') || path.chars().any(char::is_control) {
        return None;
    }
    let parts: Vec<&str> = path.split(['/', '\\']).filter(|p| !p.is_empty() && *p != ".").collect();
    if parts.is_empty() {
        return None;
    }
    for part in &parts {
        if part.ends_with(['.', ' ']) || comparable(part).is_empty() || is_device_name(part) || left_out_dir(part) {
            return None;
        }
    }
    if parts.last().is_some_and(|name| is_secret(name)) {
        return None;
    }
    let out: PathBuf = parts.iter().collect();
    out.components().all(|c| matches!(c, Component::Normal(_))).then_some(out)
}

/// [`safe_relative`] for a file Apply writes: never in a folder tools run code from (`.git`, `.vscode`, `.github`,
/// `.husky`, `.idea`, `node_modules/.bin`), whatever its case.
pub fn writable_relative(path: &str) -> Option<PathBuf> {
    let rel = safe_relative(path)?;
    let runs_code = rel.components().any(|c| {
        let part = comparable(&c.as_os_str().to_string_lossy());
        RUN_CODE_DIRS.contains(&part.as_str())
    });
    (!runs_code).then_some(rel)
}

/// The only file endings Apply writes without asking twice: plain source and documents.
const PLAIN_ENDINGS: [&str; 34] = [
    "php", "js", "mjs", "ts", "jsx", "tsx", "vue", "svelte", "py", "rb", "go", "rs", "java", "kt", "swift", "cs", "c", "h", "cpp", "hpp", "sql", "html",
    "htm", "css", "scss", "sass", "less", "md", "txt", "json", "yaml", "yml", "xml", "csv",
];
/// Files tools run or read as instructions, matched exactly (lower case).
const TOOL_FILES: [&str; 25] = [
    "makefile", "gnumakefile", "rakefile", "gemfile", "package.json", "composer.json", "pyproject.toml", "setup.py", "setup.cfg", "conftest.py",
    "pom.xml", "cargo.toml", "build.rs", "cmakelists.txt", "jenkinsfile", "procfile", "vagrantfile", "justfile", "taskfile.yml", "gulpfile.js",
    "gruntfile.js", "lefthook.yml", "noxfile.py", "tasks.py", "fabfile.py",
];

/// Tools that read a file by its stem, whatever its ending (`lefthook-local.yml`, `Taskfile.dist.yml`, `gulpfile.babel.js`).
const TOOL_STEMS: [&str; 9] = ["lefthook", "taskfile", "gulpfile", "gruntfile", "sitecustomize", "usercustomize", "cloudbuild", "deno", "noxfile"];

/// Whether writing `path` needs the person's second click (pure). It is written without asking only when every part
/// is plain (none starts with a dot, none is a tool's folder), the name is no tool's file (exact names, `*.config.*`,
/// `*rc`, `*rc.*`, `Dockerfile*`, `docker-compose*`, `build.gradle*`, scripts `.sh` `.ps1` `.bat` `.cmd`) and its
/// ending is plain source or a document ([`PLAIN_ENDINGS`]). Everything else asks.
pub fn needs_confirm(path: &str) -> bool {
    if path.split(['/', '\\']).any(|p| p.ends_with(['.', ' '])) {
        return true;
    }
    let parts: Vec<String> = path.split(['/', '\\']).filter(|p| !p.is_empty() && *p != ".").map(comparable).collect();
    let Some(name) = parts.last() else { return true };
    let tool_dir = |p: &String| p.starts_with('.') || left_out_dir(p) || RUN_CODE_DIRS.contains(&p.as_str()) || p == "bin";
    if parts.iter().any(tool_dir) {
        return true;
    }
    let segments: Vec<&str> = name.split('.').collect();
    let first = segments.first().copied().unwrap_or("");
    let tool_file = TOOL_FILES.contains(&name.as_str())
        || TOOL_STEMS.iter().any(|t| first == *t || first.starts_with(&format!("{t}-")) || first.starts_with(&format!("{t}_")))
        || first.ends_with("-pipelines")
        || segments.iter().skip(1).any(|s| *s == "config")
        || segments.first().is_some_and(|first| first.ends_with("rc"))
        || name.starts_with("dockerfile")
        || name.starts_with("docker-compose")
        || name.starts_with("build.gradle");
    let ending = segments.last().copied().filter(|_| segments.len() > 1).unwrap_or("");
    tool_file || !PLAIN_ENDINGS.contains(&ending)
}

/// Whether any of the edits needs the second click.
pub fn edits_need_confirm(edits: &[Edit]) -> bool {
    edits.iter().any(|e| needs_confirm(&e.path))
}

/// The folders from `root` to `dir`, which must all exist, checked as [`ensure_dir`] checks them, creating none.
fn existing_dir(root: &Path, dir: &Path) -> Result<(), String> {
    walk_dir(root, dir, false)
}

/// `dir` inside `root` made to exist one folder at a time, each one checked: a real folder, never a link, and its
/// real place still inside the canonical `root` and outside every left-out folder.
fn ensure_dir(root: &Path, dir: &Path) -> Result<(), String> {
    walk_dir(root, dir, true)
}

fn walk_dir(root: &Path, dir: &Path, create: bool) -> Result<(), String> {
    let cant = || "The project folder can't be written.".to_string();
    let rel = dir.strip_prefix(root).map_err(|_| cant())?;
    let mut at = root.to_path_buf();
    for part in rel.components() {
        let Component::Normal(name) = part else { return Err(cant()) };
        at.push(name);
        match fs::symlink_metadata(&at) {
            Ok(meta) if meta.file_type().is_symlink() => return Err("A file is a link out of the project folder, so nothing was written.".to_string()),
            Ok(meta) if meta.is_dir() => {}
            Ok(_) => return Err(cant()),
            Err(e) if create && e.kind() == std::io::ErrorKind::NotFound => fs::create_dir(&at).map_err(|_| cant())?,
            Err(_) => return Err(cant()),
        }
    }
    let real = fs::canonicalize(dir).map_err(|_| cant())?;
    if !real.starts_with(root) {
        return Err("A file is outside the project folder, so nothing was written.".to_string());
    }
    Ok(())
}

/// Writes `text` to `full` (inside `root`): its folders made and checked ([`ensure_dir`]), a new temporary file
/// beside it under a random name opened with `create_new` (never an existing file or a link), then renamed over the
/// target only after the target was checked again not to be a link or a folder.
fn write_safely(root: &Path, full: &Path, text: &str) -> Result<(), String> {
    use std::io::Write;
    let cant = || "The project folder can't be written.".to_string();
    let parent = full.parent().ok_or_else(cant)?;
    ensure_dir(root, parent)?;
    // Replacing a file: it must be there, a plain file (a new one goes through `create_safely`, never a rename).
    if !fs::symlink_metadata(full).is_ok_and(|m| m.is_file() && !m.file_type().is_symlink()) {
        return Err("A file has changed since, so nothing was written.".to_string());
    }
    let temp = parent.join(format!(".echoledger-{}.tmp", uuid::Uuid::new_v4().simple()));
    let mut options = fs::OpenOptions::new();
    options.write(true).create_new(true);
    #[cfg(target_os = "macos")]
    {
        use std::os::unix::fs::OpenOptionsExt;
        // O_NOFOLLOW (macOS): create_new already refuses an existing name, a link included; this says so twice.
        options.custom_flags(0x0100);
    }
    let written = options.open(&temp).and_then(|mut file| file.write_all(text.as_bytes()).and_then(|_| file.sync_all()));
    if written.is_err() {
        let _ = fs::remove_file(&temp);
        return Err(cant());
    }
    let target_ok = fs::symlink_metadata(full).is_ok_and(|meta| meta.is_file() && !meta.file_type().is_symlink());
    if !target_ok || fs::rename(&temp, full).is_err() {
        let _ = fs::remove_file(&temp);
        return Err(if target_ok { cant() } else { "A file is a link out of the project folder, so nothing was written.".to_string() });
    }
    Ok(())
}

/// Creates a new file `full` (inside `root`) with `text`: its folders made and checked, then the file created on its
/// own name relative to a checked handle ([`open_new_checked`]): never an existing file or a link, never outside.
fn create_safely(root: &Path, full: &Path, text: &str) -> Result<(), String> {
    use std::io::Write;
    let cant = || "The project folder can't be written.".to_string();
    ensure_dir(root, full.parent().ok_or_else(cant)?)?;
    let mut file = open_new_checked(root, full)?;
    if file.write_all(text.as_bytes()).and_then(|_| file.sync_all()).is_err() {
        drop(file);
        let _ = remove_safely(root, full);
        return Err(cant());
    }
    Ok(())
}

/// The folder `parent` (inside `root`) opened, never through a link, and its real place read from the open handle and
/// checked to be inside `root` (macOS `F_GETPATH`).
#[cfg(target_os = "macos")]
fn checked_dir(root: &Path, parent: &Path) -> Result<fs::File, String> {
    use std::os::fd::AsRawFd;
    use std::os::unix::ffi::OsStrExt;
    use std::os::unix::fs::OpenOptionsExt;
    let outside = || "A file is outside the project folder, so nothing was written.".to_string();
    let dir = fs::OpenOptions::new().read(true).custom_flags(libc::O_DIRECTORY | libc::O_NOFOLLOW).open(parent).map_err(|_| outside())?;
    let mut buf = vec![0u8; libc::PATH_MAX as usize];
    // SAFETY: F_GETPATH writes at most PATH_MAX bytes, NUL-terminated, into `buf`.
    if unsafe { libc::fcntl(dir.as_raw_fd(), libc::F_GETPATH, buf.as_mut_ptr()) } == -1 {
        return Err(outside());
    }
    let end = buf.iter().position(|b| *b == 0).unwrap_or(buf.len());
    if !PathBuf::from(std::ffi::OsStr::from_bytes(&buf[..end])).starts_with(root) {
        return Err(outside());
    }
    Ok(dir)
}

/// The real place of an open file (Windows: `GetFinalPathNameByHandleW`, the `\\?\` form `canonicalize` gives too).
#[cfg(windows)]
fn final_path(file: &fs::File) -> Option<PathBuf> {
    use std::os::windows::io::AsRawHandle;
    use windows::Win32::Foundation::HANDLE;
    use windows::Win32::Storage::FileSystem::{FILE_NAME_NORMALIZED, GetFinalPathNameByHandleW};
    let mut buf = vec![0u16; 32_768];
    // SAFETY: the handle is the open file's; the call writes at most `buf.len()` units.
    let n = unsafe { GetFinalPathNameByHandleW(HANDLE(file.as_raw_handle()), &mut buf, FILE_NAME_NORMALIZED) } as usize;
    (n > 0 && n < buf.len()).then(|| PathBuf::from(String::from_utf16_lossy(&buf[..n])))
}

/// Removes the file an open handle (opened with DELETE access) names (Windows), whatever its name has become.
#[cfg(windows)]
fn delete_by_handle(file: &fs::File) -> bool {
    use std::os::windows::io::AsRawHandle;
    use windows::Win32::Foundation::HANDLE;
    use windows::Win32::Storage::FileSystem::{FILE_DISPOSITION_INFO, FileDispositionInfo, SetFileInformationByHandle};
    let info = FILE_DISPOSITION_INFO { DeleteFile: true };
    // SAFETY: `info` lives for the call; the handle is the open file's.
    unsafe { SetFileInformationByHandle(HANDLE(file.as_raw_handle()), FileDispositionInfo, (&info as *const FILE_DISPOSITION_INFO).cast(), std::mem::size_of::<FILE_DISPOSITION_INFO>() as u32) }.is_ok()
}

#[cfg(windows)]
const GENERIC_WRITE: u32 = 0x4000_0000;
#[cfg(windows)]
const DELETE_ACCESS: u32 = 0x0001_0000;
#[cfg(windows)]
const OPEN_REPARSE_POINT: u32 = 0x0020_0000;

/// Opens the new file `full` (inside `root`) for writing: created on its own name (an existing name, a link included,
/// refuses), relative to a checked folder handle on macOS (`openat` with `O_EXCL | O_NOFOLLOW`), and on Windows checked
/// through its own handle after creating it (removed again by that handle when it isn't inside `root`).
fn open_new_checked(root: &Path, full: &Path) -> Result<fs::File, String> {
    let exists = || "A new file already exists, so nothing was written.".to_string();
    let cant = || "The project folder can't be written.".to_string();
    #[cfg(target_os = "macos")]
    {
        use std::os::fd::{AsRawFd, FromRawFd};
        use std::os::unix::ffi::OsStrExt;
        let dir = checked_dir(root, full.parent().ok_or_else(cant)?)?;
        let name = std::ffi::CString::new(full.file_name().ok_or_else(cant)?.as_bytes()).map_err(|_| cant())?;
        // SAFETY: a new file named `name` inside the open folder, never following a link; the fd is owned by the File.
        let fd = unsafe { libc::openat(dir.as_raw_fd(), name.as_ptr(), libc::O_WRONLY | libc::O_CREAT | libc::O_EXCL | libc::O_NOFOLLOW | libc::O_CLOEXEC, 0o644 as libc::c_uint) };
        if fd < 0 {
            return Err(if std::io::Error::last_os_error().raw_os_error() == Some(libc::EEXIST) { exists() } else { cant() });
        }
        Ok(unsafe { fs::File::from_raw_fd(fd) })
    }
    #[cfg(windows)]
    {
        use std::os::windows::fs::OpenOptionsExt;
        let file = match fs::OpenOptions::new().create_new(true).write(true).access_mode(GENERIC_WRITE | DELETE_ACCESS).custom_flags(OPEN_REPARSE_POINT).open(full) {
            Ok(file) => file,
            Err(e) if e.kind() == std::io::ErrorKind::AlreadyExists => return Err(exists()),
            Err(_) => return Err(cant()),
        };
        if !final_path(&file).is_some_and(|real| real.starts_with(root)) {
            delete_by_handle(&file);
            return Err("A file is outside the project folder, so nothing was written.".to_string());
        }
        Ok(file)
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        let _ = root;
        fs::OpenOptions::new().write(true).create_new(true).open(full).map_err(|e| if e.kind() == std::io::ErrorKind::AlreadyExists { exists() } else { cant() })
    }
}

/// Removes the plain file `full` (inside `root`), never through a link or a folder swapped meanwhile: on macOS by name
/// relative to a checked folder handle (`unlinkat`), on Windows through the file's own handle once its real place was
/// checked.
fn remove_safely(root: &Path, full: &Path) -> Result<(), String> {
    let cant = || "The project folder can't be written.".to_string();
    let changed = || "A file has changed since, so nothing was undone.".to_string();
    let parent = full.parent().ok_or_else(cant)?;
    existing_dir(root, parent)?;
    #[cfg(target_os = "macos")]
    {
        use std::os::fd::AsRawFd;
        use std::os::unix::ffi::OsStrExt;
        let dir = checked_dir(root, parent).map_err(|_| changed())?;
        let name = std::ffi::CString::new(full.file_name().ok_or_else(cant)?.as_bytes()).map_err(|_| cant())?;
        // SAFETY: a plain stat of `name` inside the open folder, not following a link.
        let mut stat: libc::stat = unsafe { std::mem::zeroed() };
        if unsafe { libc::fstatat(dir.as_raw_fd(), name.as_ptr(), &mut stat, libc::AT_SYMLINK_NOFOLLOW) } != 0 || stat.st_mode & libc::S_IFMT != libc::S_IFREG {
            return Err(changed());
        }
        // SAFETY: removes `name` inside the open folder.
        if unsafe { libc::unlinkat(dir.as_raw_fd(), name.as_ptr(), 0) } != 0 {
            return Err(cant());
        }
        Ok(())
    }
    #[cfg(windows)]
    {
        use std::os::windows::fs::OpenOptionsExt;
        let file = fs::OpenOptions::new().access_mode(DELETE_ACCESS).custom_flags(OPEN_REPARSE_POINT).open(full).map_err(|_| changed())?;
        let plain = file.metadata().is_ok_and(|m| m.is_file() && !m.file_type().is_symlink());
        if !plain || !final_path(&file).is_some_and(|real| real.starts_with(root)) {
            return Err(changed());
        }
        if delete_by_handle(&file) { Ok(()) } else { Err(cant()) }
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        if !fs::symlink_metadata(full).is_ok_and(|m| m.is_file() && !m.file_type().is_symlink()) {
            return Err(changed());
        }
        fs::remove_file(full).map_err(|_| cant())
    }
}

/// One search result: the file, and the first line that matched its content (none for a match on the path).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Hit {
    pub path: String,
    pub line: Option<u32>,
    pub text: Option<String>,
}

/// The connected folder, as listed when it was connected.
#[derive(Clone, Debug)]
pub struct Folder {
    root: PathBuf,
    name: String,
    files: Vec<String>,
    /// More than [`MAX_FILES`] files: the list stops there.
    pub capped: bool,
}

/// The words of a question or a window's title that can name a file or code (pure): letters, digits, `_ . - /`, at
/// least 3 long, lower case, without common words.
fn words(text: &str) -> Vec<String> {
    const COMMON: [&str; 40] = [
        "the", "and", "for", "this", "that", "what", "does", "how", "can", "you", "are", "with", "from", "have", "here", "there", "code", "file", "page",
        "screen", "repo", "please", "explain", "show", "about", "write", "make", "add", "change", "kya", "hai", "yeh", "mein", "kaise", "karo", "kar",
        "your", "our", "its", "into",
    ];
    let mut seen = HashSet::new();
    text.split(|c: char| !(c.is_alphanumeric() || matches!(c, '_' | '.' | '-' | '/')))
        .map(|w| w.trim_matches(|c: char| matches!(c, '.' | '-' | '/')).to_lowercase())
        .filter(|w| w.chars().count() >= 3 && !COMMON.contains(&w.as_str()))
        .filter(|w| seen.insert(w.clone()))
        .collect()
}

/// Words worth looking for inside files: they look like code (an underscore, a digit, a capital inside, a dot) or are
/// long.
fn code_words(text: &str) -> Vec<String> {
    let mut seen = HashSet::new();
    text.split(|c: char| !(c.is_alphanumeric() || c == '_'))
        .filter(|w| {
            let inner_capital = w.chars().skip(1).any(char::is_uppercase);
            w.len() >= 4 && (w.contains('_') || w.chars().any(|c| c.is_ascii_digit()) || inner_capital || w.len() >= 8)
        })
        .map(str::to_string)
        .filter(|w| seen.insert(w.to_lowercase()))
        .take(6)
        .collect()
}

fn base_name(path: &str) -> &str {
    path.rsplit('/').next().unwrap_or(path)
}

fn stem(path: &str) -> &str {
    let name = base_name(path);
    name.split_once('.').map_or(name, |(s, _)| if s.is_empty() { name } else { s })
}

/// `text` cut at `max` characters (on a character boundary), and whether it was cut.
fn cut(text: String, max: usize) -> (String, bool) {
    match text.char_indices().nth(max) {
        Some((at, _)) => (text[..at].to_string(), true),
        None => (text, false),
    }
}

impl Folder {
    /// Lists the folder `root` (not following links, so nothing outside it is ever reached). Refused for a folder that
    /// can't be read, or a whole disk or home folder (too much to be a project).
    pub fn index(root: &Path) -> Result<Folder, String> {
        let root = fs::canonicalize(root).map_err(|_| "That folder can't be opened.".to_string())?;
        if !root.is_dir() {
            return Err("That isn't a folder.".into());
        }
        if root.parent().is_none() || dirs_home().is_some_and(|home| home == root) {
            return Err("Pick your project's own folder, not a whole disk or your home folder.".into());
        }
        let name = root.file_name().map(|n| n.to_string_lossy().to_string()).unwrap_or_else(|| "project".into());
        let mut files = Vec::new();
        let mut capped = false;
        let mut stack = vec![PathBuf::new()];
        'walk: while let Some(dir) = stack.pop() {
            let Ok(entries) = fs::read_dir(root.join(&dir)) else { continue };
            let mut entries: Vec<_> = entries.flatten().collect();
            entries.sort_by_key(|e| e.file_name());
            let mut subdirs = Vec::new();
            for entry in entries {
                let Ok(kind) = entry.file_type() else { continue };
                let name = entry.file_name().to_string_lossy().to_string();
                if kind.is_symlink() {
                    continue;
                }
                let rel = dir.join(&name);
                if kind.is_dir() {
                    if !left_out_dir(&name) {
                        subdirs.push(rel);
                    }
                } else if kind.is_file() && !is_secret(&name) && !is_binary(&name) && name != ".DS_Store" {
                    if files.len() >= MAX_FILES {
                        capped = true;
                        break 'walk;
                    }
                    files.push(rel.components().map(|c| c.as_os_str().to_string_lossy()).collect::<Vec<_>>().join("/"));
                }
            }
            stack.extend(subdirs.into_iter().rev());
        }
        files.sort();
        Ok(Folder { root, name, files, capped })
    }

    pub fn name(&self) -> &str {
        &self.name
    }

    pub fn root(&self) -> &Path {
        &self.root
    }

    pub fn files(&self) -> &[String] {
        &self.files
    }

    /// A listed file's text, when it is small enough and text.
    fn read(&self, path: &str) -> Option<String> {
        let full = self.root.join(safe_relative(path)?);
        let meta = fs::symlink_metadata(&full).ok()?;
        if !meta.is_file() || meta.len() > MAX_FILE_BYTES {
            return None;
        }
        String::from_utf8(fs::read(full).ok()?).ok()
    }

    /// Files whose path holds every word of `query` first (by name, then path), then files whose text holds the query
    /// (with the first line that does), `limit` at most.
    pub fn search(&self, query: &str, limit: usize) -> Vec<Hit> {
        let query = query.trim().to_lowercase();
        if query.is_empty() || limit == 0 {
            return Vec::new();
        }
        let terms: Vec<&str> = query.split_whitespace().collect();
        let mut by_path: Vec<&String> = self.files.iter().filter(|f| terms.iter().all(|t| f.to_lowercase().contains(t))).collect();
        by_path.sort_by_key(|f| (!terms.iter().all(|t| base_name(f).to_lowercase().contains(t)), f.len()));
        let mut hits: Vec<Hit> = by_path.into_iter().take(limit).map(|f| Hit { path: f.clone(), line: None, text: None }).collect();
        let mut read = 0u64;
        for file in &self.files {
            if hits.len() >= limit || read > SCAN_BYTES {
                break;
            }
            if hits.iter().any(|h| &h.path == file) {
                continue;
            }
            let Some(text) = self.read(file) else { continue };
            read += text.len() as u64;
            if let Some((n, line)) = text.lines().enumerate().find(|(_, l)| l.to_lowercase().contains(&query)) {
                let (shown, _) = cut(line.trim().to_string(), 160);
                hits.push(Hit { path: file.clone(), line: Some(n as u32 + 1), text: Some(shown) });
            }
        }
        hits
    }

    /// What goes with one question (pure but for reading the files): the files the person pinned, then the ones the
    /// window's title or the question names (by file name, then by name without its ending), then the ones whose text
    /// holds the question's code words; [`FILES_PER_QUESTION`] and [`CHARS_PER_QUESTION`] at most. The tree lists the
    /// chosen files first, then the rest, [`TREE_PATHS`] at most.
    pub fn context(&self, question: &str, window_title: &str, pinned: &[String]) -> ProjectContext {
        let mut chosen = self.named(question, window_title, pinned);
        let looked_for = code_words(question);
        if chosen.len() < FILES_PER_QUESTION && !looked_for.is_empty() {
            let mut read = 0u64;
            for file in &self.files {
                if chosen.len() >= FILES_PER_QUESTION || read > SCAN_BYTES {
                    break;
                }
                if chosen.contains(file) {
                    continue;
                }
                let Some(text) = self.read(file) else { continue };
                read += text.len() as u64;
                if looked_for.iter().any(|w| text.contains(w.as_str())) {
                    chosen.push(file.clone());
                }
            }
        }
        let mut files = Vec::new();
        let mut total = 0usize;
        for path in chosen.iter().take(FILES_PER_QUESTION) {
            let Some(text) = self.read(path) else { continue };
            let room = CHARS_PER_QUESTION.saturating_sub(total).min(CHARS_PER_FILE);
            if room == 0 {
                break;
            }
            let (text, truncated) = cut(text, room);
            total += text.chars().count();
            files.push(ProjectFile { path: path.clone(), text, truncated });
        }
        let sent: Vec<String> = files.iter().map(|f| f.path.clone()).collect();
        let tree = sent.iter().cloned().chain(self.files.iter().filter(|f| !sent.contains(f)).cloned()).take(TREE_PATHS).collect();
        ProjectContext { name: self.name.clone(), tree, files }
    }

    /// Every edit checked against the files as they are now, applied in memory in order: each file touched with its
    /// text now (none for a new file) and after, or the first reason none can be written.
    pub(crate) fn planned(&self, edits: &[Edit]) -> Result<Vec<Planned>, String> {
        if edits.is_empty() {
            return Err("There's nothing to apply.".into());
        }
        let mut out: Vec<Planned> = Vec::new();
        for edit in edits {
            let rel = writable_relative(&edit.path).ok_or_else(|| "A file is outside the project folder, so nothing was written.".to_string())?;
            // No link anywhere on the way: an edit never leaves the folder.
            let mut at = self.root.clone();
            for part in rel.components() {
                at.push(part);
                if fs::symlink_metadata(&at).is_ok_and(|m| m.file_type().is_symlink()) {
                    return Err("A file is a link out of the project folder, so nothing was written.".to_string());
                }
            }
            let full = self.root.join(&rel);
            let index = match out.iter().position(|p| p.full == full) {
                Some(i) => i,
                None => {
                    // New only when nothing has that name; anything there that can't be read refuses the edit.
                    let unreadable = || "A file can't be read, so nothing was written.".to_string();
                    let current = match fs::symlink_metadata(&full) {
                        Err(e) if e.kind() == std::io::ErrorKind::NotFound => None,
                        Err(_) => return Err(unreadable()),
                        Ok(meta) if meta.file_type().is_symlink() => return Err("A file is a link out of the project folder, so nothing was written.".to_string()),
                        Ok(meta) if !meta.is_file() => return Err(unreadable()),
                        Ok(_) => {
                            let bytes = fs::read(&full).map_err(|_| unreadable())?;
                            Some(String::from_utf8(bytes).map_err(|_| "A file isn't a text file, so nothing was written.".to_string())?)
                        }
                    };
                    let path = self.relative(&full);
                    out.push(Planned { full: full.clone(), path, after: current.clone().unwrap_or_default(), before: current });
                    out.len() - 1
                }
            };
            let planned = &mut out[index];
            if edit.find.is_empty() {
                if planned.before.is_some() || !planned.after.is_empty() {
                    return Err("A new file already exists, so nothing was written.".to_string());
                }
                planned.after.clone_from(&edit.replace);
                continue;
            }
            if planned.before.is_none() {
                return Err("A file isn't in the project folder, so nothing was written.".to_string());
            }
            let text = &mut planned.after;
            // The file's own line endings: an edit written with \n still finds its text in a \r\n file.
            let (find, replace) = if text.contains("\r\n") && !edit.find.contains('\r') {
                (edit.find.replace('\n', "\r\n"), edit.replace.replace('\n', "\r\n"))
            } else {
                (edit.find.clone(), edit.replace.clone())
            };
            match text.matches(find.as_str()).count() {
                0 => return Err(CHANGED_SINCE.to_string()),
                1 => *text = text.replacen(find.as_str(), &replace, 1),
                _ => return Err("The text to change is in a file more than once, so nothing was written.".to_string()),
            }
        }
        Ok(out)
    }

    /// Whether the edits can be applied as they are now; the reason when not.
    pub fn check(&self, edits: &[Edit]) -> Result<(), String> {
        self.planned(edits).map(|_| ())
    }

    /// What Apply would write, as the panel shows it before Apply: each file touched, new or changed, as a diff of its
    /// text now and after ([`FileChange`]), and the hash [`Folder::apply_shown`] must name; or the reason it can't be
    /// applied as the files are now. Nothing is written.
    pub fn preview(&self, edits: &[Edit]) -> Result<Shown, String> {
        let planned = self.planned(edits)?;
        let hash = shown_hash(edits, &planned);
        Ok(Shown { hash, files: planned.into_iter().map(|p| FileChange::of(p.path, p.before.as_deref(), &p.after)).collect() })
    }

    /// The person's Apply of the change the panel showed: only while every file it touches is still as it was then
    /// (`shown`, the preview's [`Shown::hash`]); a file saved since, even one the edits still fit, is never written
    /// over. Then as [`Folder::apply`].
    pub fn apply_shown(&self, edits: &[Edit], id: &str, shown: &str) -> Result<Applied, String> {
        let planned = self.planned(edits)?;
        if shown_hash(edits, &planned) != shown {
            return Err(CHANGED_SINCE.to_string());
        }
        self.write_planned(planned, id)
    }

    /// Writes the edits, all or none: first a copy of every file it replaces into `.echoledger/undo/<time>-<id>/`
    /// (with a `.gitignore` so it is never committed), then each file through a temporary file beside it, renamed over
    /// it. What was written and what it replaced come back for [`Folder::undo`]. Nothing is ever written outside the
    /// folder.
    pub fn apply(&self, edits: &[Edit], id: &str) -> Result<Applied, String> {
        let planned = self.planned(edits)?;
        self.write_planned(planned, id)
    }

    /// The writing half of [`Folder::apply`]: the undo copies, then each file (a new one with `create_new`, a changed
    /// one through a temporary file, only while it still holds the text the edits were checked against); when one can't
    /// be written, the ones written before it are put back.
    pub(crate) fn write_planned(&self, planned: Vec<Planned>, id: &str) -> Result<Applied, String> {
        if id.is_empty() || id.len() > 64 || !id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_') {
            return Err("There's nothing to apply.".into());
        }
        let cant = |_| "The project folder can't be written.".to_string();
        // The undo copy, named by the time and the answer: every folder on its way checked (never a link), an earlier
        // copy of the same name removed.
        let snapshot = format!("{}-{id}", chrono::Utc::now().format("%Y%m%d-%H%M%S"));
        let undo_dir = self.root.join(UNDO_ROOT).join("undo").join(&snapshot);
        ensure_dir(&self.root, &self.root.join(UNDO_ROOT).join("undo"))?;
        if fs::symlink_metadata(&undo_dir).is_ok() {
            fs::remove_dir_all(&undo_dir).map_err(cant)?;
        }
        ensure_dir(&self.root, &undo_dir)?;
        let ignore = self.root.join(UNDO_ROOT).join(".gitignore");
        match fs::symlink_metadata(&ignore) {
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => create_safely(&self.root, &ignore, "*\n")?,
            Ok(meta) if meta.is_file() && !meta.file_type().is_symlink() => write_safely(&self.root, &ignore, "*\n")?,
            _ => return Err("A file is a link out of the project folder, so nothing was written.".to_string()),
        }
        let mut files = Vec::new();
        for planned in planned {
            if let Some(before) = &planned.before {
                // Changed by someone else since it was checked: the edits were made for the text it had.
                let copied = if fs::read_to_string(&planned.full).ok().as_deref() != Some(before.as_str()) {
                    Err(CHANGED_SINCE.to_string())
                } else {
                    let rel = safe_relative(&planned.path).ok_or_else(|| "The project folder can't be written.".to_string());
                    rel.and_then(|rel| create_safely(&self.root, &undo_dir.join(rel), before))
                };
                if let Err(why) = copied {
                    let _ = fs::remove_dir_all(&undo_dir);
                    return Err(why);
                }
            }
            files.push(AppliedFile { path: planned.path, before: planned.before, after: planned.after });
        }
        for (i, file) in files.iter().enumerate() {
            let full = self.root.join(writable_relative(&file.path).ok_or("The project folder can't be written.")?);
            let written = match &file.before {
                Some(_) => write_safely(&self.root, &full, &file.after),
                None => create_safely(&self.root, &full, &file.after),
            };
            if let Err(why) = written {
                // All or none: what was written before this one goes back as it was.
                for done in &files[..i] {
                    let done_full = self.root.join(&done.path);
                    let _ = match &done.before {
                        Some(before) => write_safely(&self.root, &done_full, before),
                        None => remove_safely(&self.root, &done_full),
                    };
                }
                let _ = fs::remove_dir_all(&undo_dir);
                return Err(why);
            }
        }
        Ok(Applied { id: id.to_string(), snapshot, files })
    }

    /// Puts the files back as they were before `applied` (its undo copy; new files removed), unless one changed since
    /// or became a link: then nothing is touched. The undo copy is removed after.
    pub fn undo(&self, applied: &Applied) -> Result<(), String> {
        for file in &applied.files {
            let full = self.root.join(writable_relative(&file.path).ok_or("The project folder can't be written.")?);
            let is_link = fs::symlink_metadata(&full).is_ok_and(|m| m.file_type().is_symlink());
            let parent_ok = full.parent().is_some_and(|p| existing_dir(&self.root, p).is_ok());
            if is_link || !parent_ok || fs::read_to_string(&full).ok().as_deref() != Some(file.after.as_str()) {
                return Err("A file has changed since, so nothing was undone.".to_string());
            }
        }
        for file in &applied.files {
            let full = self.root.join(writable_relative(&file.path).ok_or("The project folder can't be written.")?);
            match &file.before {
                Some(before) => write_safely(&self.root, &full, before)?,
                None => remove_safely(&self.root, &full)?,
            }
        }
        let undo_dir = self.root.join(UNDO_ROOT).join("undo").join(&applied.snapshot);
        if fs::symlink_metadata(&undo_dir).is_ok_and(|m| m.is_dir() && !m.file_type().is_symlink()) {
            let _ = fs::remove_dir_all(undo_dir);
        }
        Ok(())
    }

    /// The listed files a question names (pure but for the list): the pinned ones, then the ones the window's title or
    /// the question names, by file name, then by name without its ending, then by a path written in it.
    fn named(&self, question: &str, window_title: &str, pinned: &[String]) -> Vec<String> {
        let asked = words(&format!("{question} {window_title}"));
        let mut chosen: Vec<String> = Vec::new();
        for p in pinned {
            if self.files.contains(p) && !chosen.contains(p) {
                chosen.push(p.clone());
            }
        }
        let mut scored: Vec<(i32, &String)> = self
            .files
            .iter()
            .filter(|f| !chosen.contains(f))
            .filter_map(|f| {
                let (name, stem) = (base_name(f).to_lowercase(), stem(f).to_lowercase());
                let mut score = 0;
                if asked.iter().any(|w| *w == name || w.ends_with(&format!("/{name}"))) {
                    score += 100;
                }
                if stem.len() >= 4 && asked.contains(&stem) {
                    score += 50;
                }
                let lower = f.to_lowercase();
                score += asked.iter().filter(|w| w.contains('/') && lower.contains(w.as_str())).count() as i32 * 40;
                (score > 0).then_some((score, f))
            })
            .collect();
        scored.sort_by(|a, b| b.0.cmp(&a.0).then(a.1.len().cmp(&b.1.len())));
        chosen.extend(scored.into_iter().map(|(_, f)| f.clone()));
        chosen
    }

    /// The files that go with one look (`screen_help.project.files`): the pinned ones, then the ones the window's
    /// title or the question names ([`Folder::named`]), each whole, [`FILES_PER_QUESTION`] and [`BYTES_PER_LOOK`] at
    /// most. A file that doesn't fit what is left is passed over (a smaller one after it may still go). Never a secret's
    /// file (`.env`, keys, certificates), whatever the list or the pins say. None: the look goes without the folder.
    pub fn files_for(&self, question: &str, window_title: &str, pinned: &[String]) -> Vec<ScreenFile> {
        let mut out = Vec::new();
        let mut bytes = 0;
        for path in self.named(question, window_title, pinned) {
            if out.len() >= FILES_PER_QUESTION {
                break;
            }
            let secret = path.split('/').any(is_secret);
            if secret || path.chars().count() > PATH_CHARS {
                continue;
            }
            let Some(text) = self.read(&path) else { continue };
            if text.is_empty() || bytes + text.len() > BYTES_PER_LOOK {
                continue;
            }
            bytes += text.len();
            out.push(ScreenFile { path, text });
        }
        out
    }

    fn relative(&self, full: &Path) -> String {
        full.strip_prefix(&self.root).map(|p| p.components().map(|c| c.as_os_str().to_string_lossy()).collect::<Vec<_>>().join("/")).unwrap_or_default()
    }
}

/// Apply's line when a file is no longer as it was checked or shown.
pub const CHANGED_SINCE: &str = "A file has changed since, so nothing was written.";

/// A change as the panel shows it before Apply ([`Folder::preview`]): each file's diff, and the hash Apply names.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Shown {
    pub hash: String,
    pub files: Vec<FileChange>,
}

/// The hash of a change as shown (pure): every edit, and every file it touches with its text then (none for a new
/// file), SHA-256. The same edits on a file saved since give another hash.
fn shown_hash(edits: &[Edit], planned: &[Planned]) -> String {
    let mut ctx = ring::digest::Context::new(&ring::digest::SHA256);
    let mut part = |text: &str| {
        ctx.update(&(text.len() as u64).to_le_bytes());
        ctx.update(text.as_bytes());
    };
    for e in edits {
        part(&e.path);
        part(&e.find);
        part(&e.replace);
    }
    for p in planned {
        part(&p.path);
        match &p.before {
            Some(before) => {
                part("file");
                part(before);
            }
            None => part("new"),
        }
    }
    ctx.finish().as_ref().iter().take(16).map(|b| format!("{b:02x}")).collect()
}

/// What one Apply wrote, and what it replaced (none for a new file); `snapshot` names its undo copy's folder in
/// `.echoledger/undo/`.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Applied {
    pub id: String,
    pub snapshot: String,
    pub files: Vec<AppliedFile>,
}

/// One file an Apply would touch: where (`full`, and `path` as the folder names it), its text now (none for a new file)
/// and after every edit.
pub(crate) struct Planned {
    full: PathBuf,
    path: String,
    before: Option<String>,
    after: String,
}

#[derive(Clone, PartialEq, Eq)]
pub struct AppliedFile {
    pub path: String,
    pub before: Option<String>,
    pub after: String,
}

/// The path only: never the code.
impl std::fmt::Debug for AppliedFile {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "AppliedFile({}, new: {})", self.path, self.before.is_none())
    }
}

impl Applied {
    pub fn written(&self) -> Vec<String> {
        self.files.iter().map(|f| f.path.clone()).collect()
    }
}

/// Unchanged lines shown around each change.
pub const DIFF_CONTEXT: usize = 3;
/// At most this many lines of one file's change are shown (a long new file: its first lines, then how many more).
pub const DIFF_LINES: usize = 400;
/// The changed middle of a file is compared line by line up to this many line pairs; a larger one shows as its old
/// lines removed and its new lines added.
const DIFF_CELLS: usize = 1_000_000;

/// One line of a change as the panel shows it: kept, added or removed, with its line number (in the file after the
/// change; before it for a removed line), or unchanged lines left out between changes (`gap`).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum DiffLine {
    Same { line: u32, text: String },
    Added { line: u32, text: String },
    Removed { line: u32, text: String },
    Gap { lines: u32 },
}

/// What Apply would do to one file: new or changed, how many lines it adds and removes, and the change as lines.
#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct FileChange {
    pub path: String,
    pub new: bool,
    pub added: u32,
    pub removed: u32,
    pub lines: Vec<DiffLine>,
}

/// The path and the counts only: never the code.
impl std::fmt::Debug for FileChange {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "FileChange({}, new: {}, +{} -{})", self.path, self.new, self.added, self.removed)
    }
}

impl FileChange {
    /// The change from `before` (none: a new file) to `after` (pure).
    pub fn of(path: String, before: Option<&str>, after: &str) -> FileChange {
        let old: Vec<&str> = before.unwrap_or("").lines().collect();
        let new: Vec<&str> = after.lines().collect();
        let ops = diff_ops(&old, &new);
        let added = ops.iter().filter(|o| matches!(o, Op::Added(_))).count() as u32;
        let removed = ops.iter().filter(|o| matches!(o, Op::Removed(_))).count() as u32;
        FileChange { path, new: before.is_none(), added, removed, lines: shown(&ops, &old, &new) }
    }
}

/// One step from the old lines to the new ones: kept (old index, new index), added (new index), removed (old index).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Op {
    Same(usize, usize),
    Added(usize),
    Removed(usize),
}

/// The steps from `old` to `new` (pure): the common start and end kept, the middle compared line by line (the longest
/// common lines kept; a removed line before the added one that takes its place), or, when the middle is larger than
/// [`DIFF_CELLS`], all of it removed then added.
fn diff_ops(old: &[&str], new: &[&str]) -> Vec<Op> {
    let start = old.iter().zip(new).take_while(|(a, b)| a == b).count();
    let room = old.len().min(new.len()) - start;
    let end = old.iter().rev().zip(new.iter().rev()).take(room).take_while(|(a, b)| a == b).count();
    let (a, b) = (&old[start..old.len() - end], &new[start..new.len() - end]);
    let mut out: Vec<Op> = (0..start).map(|i| Op::Same(i, i)).collect();
    if a.len().saturating_mul(b.len()) <= DIFF_CELLS {
        // The longest common lines from each pair of places to the end, then one walk from the start.
        let (n, m) = (a.len(), b.len());
        let at = |i: usize, j: usize| i * (m + 1) + j;
        let mut longest = vec![0u32; (n + 1) * (m + 1)];
        for i in (0..n).rev() {
            for j in (0..m).rev() {
                longest[at(i, j)] = if a[i] == b[j] { longest[at(i + 1, j + 1)] + 1 } else { longest[at(i + 1, j)].max(longest[at(i, j + 1)]) };
            }
        }
        let (mut i, mut j) = (0, 0);
        while i < n || j < m {
            if i < n && j < m && a[i] == b[j] {
                out.push(Op::Same(start + i, start + j));
                i += 1;
                j += 1;
            } else if i < n && (j == m || longest[at(i + 1, j)] >= longest[at(i, j + 1)]) {
                out.push(Op::Removed(start + i));
                i += 1;
            } else {
                out.push(Op::Added(start + j));
                j += 1;
            }
        }
    } else {
        out.extend((0..a.len()).map(|i| Op::Removed(start + i)));
        out.extend((0..b.len()).map(|j| Op::Added(start + j)));
    }
    out.extend((0..end).map(|k| Op::Same(old.len() - end + k, new.len() - end + k)));
    out
}

/// The steps as the panel shows them (pure): every added and removed line with [`DIFF_CONTEXT`] kept lines around it,
/// the kept lines between changes as one gap, [`DIFF_LINES`] lines at most (then one gap for the rest).
fn shown(ops: &[Op], old: &[&str], new: &[&str]) -> Vec<DiffLine> {
    let changed: Vec<usize> = ops.iter().enumerate().filter(|(_, o)| !matches!(o, Op::Same(..))).map(|(k, _)| k).collect();
    let near = |k: usize| changed.iter().any(|c| c.abs_diff(k) <= DIFF_CONTEXT);
    let mut out = Vec::new();
    let mut gap = 0u32;
    for (k, op) in ops.iter().enumerate() {
        let line = match *op {
            Op::Same(_, j) if near(k) => DiffLine::Same { line: j as u32 + 1, text: new[j].to_string() },
            Op::Same(..) => {
                gap += 1;
                continue;
            }
            Op::Added(j) => DiffLine::Added { line: j as u32 + 1, text: new[j].to_string() },
            Op::Removed(i) => DiffLine::Removed { line: i as u32 + 1, text: old[i].to_string() },
        };
        if gap > 0 {
            out.push(DiffLine::Gap { lines: gap });
            gap = 0;
        }
        out.push(line);
    }
    if gap > 0 && !out.is_empty() {
        out.push(DiffLine::Gap { lines: gap });
    }
    if out.len() > DIFF_LINES {
        let rest: u32 = out[DIFF_LINES..].iter().map(|l| if let DiffLine::Gap { lines } = l { *lines } else { 1 }).sum();
        out.truncate(DIFF_LINES);
        out.push(DiffLine::Gap { lines: rest });
    }
    out
}

/// The person's home folder, which is never a project by itself.
fn dirs_home() -> Option<PathBuf> {
    std::env::var_os(if cfg!(windows) { "USERPROFILE" } else { "HOME" }).map(PathBuf::from).and_then(|h| fs::canonicalize(h).ok())
}

#[cfg(test)]
mod tests {
    use super::*;

    fn project() -> (tempfile::TempDir, Folder) {
        let dir = tempfile::tempdir().unwrap();
        let root = dir.path().join("acme-api");
        let write = |rel: &str, text: &str| {
            let path = root.join(rel);
            fs::create_dir_all(path.parent().unwrap()).unwrap();
            fs::write(path, text).unwrap();
        };
        write("app/Http/Controllers/UserController.php", "<?php\nclass UserController {\n    public function index() {\n        return view('dashboard');\n    }\n}\n");
        write("routes/web.php", "<?php\nRoute::get('/dashboard', [UserController::class, 'index']);\n");
        write("README.md", "# Acme API\n");
        write(".env", "DB_PASSWORD=SECRET");
        write(".env.example", "DB_PASSWORD=");
        write("storage/keys/oauth-private.key", "SECRET");
        write("node_modules/left-pad/index.js", "module.exports = 1;");
        write("vendor/laravel/framework/src/Foo.php", "<?php");
        write(".git/config", "[core]");
        write("public/logo.png", "PNG");
        let folder = Folder::index(&root).unwrap();
        (dir, folder)
    }

    #[test]
    fn the_folder_lists_its_own_files_without_dependencies_builds_binaries_or_secrets() {
        let (_dir, folder) = project();
        assert_eq!(folder.name(), "acme-api");
        assert_eq!(folder.files(), &[".env.example", "README.md", "app/Http/Controllers/UserController.php", "routes/web.php"]);
        assert!(!folder.capped);
    }

    /// Every file under `dir` with its bytes, the folder `skip` left out.
    fn everything_under(dir: &Path, skip: &Path) -> Vec<(PathBuf, Vec<u8>)> {
        let mut out = Vec::new();
        let mut stack = vec![dir.to_path_buf()];
        while let Some(at) = stack.pop() {
            for entry in fs::read_dir(&at).unwrap().flatten() {
                let path = entry.path();
                if path.starts_with(skip) {
                    continue;
                }
                if entry.file_type().unwrap().is_dir() {
                    stack.push(path);
                } else {
                    out.push((path.clone(), fs::read(&path).unwrap_or_default()));
                }
            }
        }
        out.sort();
        out
    }

    #[test]
    fn nothing_is_ever_written_outside_the_project_folder() {
        let (dir, folder) = project();
        fs::write(dir.path().join("neighbour.txt"), "untouched").unwrap();
        let root = fs::canonicalize(dir.path().join("acme-api")).unwrap();
        let before = everything_under(&fs::canonicalize(dir.path()).unwrap(), &root);
        let hostile = [
            "../neighbour.txt", "../../neighbour.txt", "/tmp/echoledger-outside.txt", "..\\neighbour.txt", "app/../../neighbour.txt", "C:\\x.txt", ".echoledger/undo/x",
            "\\\\server\\share\\x.txt", ".. /neighbour.txt", "... /neighbour.txt", "CON", "Node_Modules/x.js",
        ];
        for path in hostile {
            for find in ["", "untouched"] {
                let edit = Edit { path: path.into(), find: find.into(), replace: "WRITTEN".into() };
                assert!(folder.apply(&[edit], "sh-9").is_err(), "{path}");
            }
        }
        // A good Apply and its Undo stay inside too.
        let good = Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() };
        let applied = folder.apply(&[good], "sh-10").unwrap();
        folder.undo(&applied).unwrap();
        assert_eq!(everything_under(&fs::canonicalize(dir.path()).unwrap(), &root), before);
        assert!(!Path::new("/tmp/echoledger-outside.txt").exists());
    }

    #[test]
    fn undo_puts_every_file_back_and_removes_new_ones_unless_one_changed_since() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let routes_before = fs::read_to_string(root.join("routes/web.php")).unwrap();
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() },
            Edit { path: "app/Chat/ChatController.php".into(), find: String::new(), replace: "<?php\n".into() },
        ];
        let applied = folder.apply(&edits, "sh-4").unwrap();
        let (time, id) = applied.snapshot.split_at(15);
        assert!(time.len() == 15 && time.as_bytes()[8] == b'-' && time.chars().filter(char::is_ascii_digit).count() == 14 && id == "-sh-4", "{}", applied.snapshot);
        let snapshot = root.join(".echoledger/undo").join(&applied.snapshot);
        assert_eq!(fs::read_to_string(snapshot.join("routes/web.php")).unwrap(), routes_before, "the copy before the change");
        assert!(!snapshot.join("app/Chat/ChatController.php").exists(), "a new file has nothing to copy");
        assert_eq!(fs::read_to_string(root.join(".echoledger/.gitignore")).unwrap(), "*\n", "never committed");
        assert!(!Folder::index(&root).unwrap().files().iter().any(|f| f.starts_with(".echoledger")), "never listed or sent");
        folder.undo(&applied).unwrap();
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), routes_before);
        assert!(!root.join("app/Chat/ChatController.php").exists());
        assert!(!snapshot.exists(), "the undo copy goes with the Undo");
        // Changed by the person after Apply: Undo touches nothing.
        let applied = folder.apply(&edits[..1], "sh-5").unwrap();
        fs::write(root.join("routes/web.php"), "edited by hand").unwrap();
        assert!(folder.undo(&applied).unwrap_err().contains("changed since"));
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), "edited by hand");
        assert!(folder.apply(&edits[..1], "../x").is_err(), "an id is never a path");
    }

    #[test]
    fn names_windows_reads_differently_are_refused_whatever_their_case_or_trailing_dots() {
        for bad in [
            "Node_Modules/left-pad/index.js", "NODE_MODULES/x.js", ".GIT/config", "src. /a.php", "src./a.php", "src /a.php", "a.php.", "a.php ",
            "CON.txt", "con", "Aux.json", "nul.tar.gz", "COM1", "lpt9.log", "app/PRN/x.php", "..\\x", "..", "...", "\\\\server\\share\\x.php",
            "//server/share/x.php", "C:x.php", "c:/x.php", "a.php:secret", "app/.ECHOLEDGER/undo/x", "a\u{0}b.php",
        ] {
            assert_eq!(safe_relative(bad), None, "{bad:?}");
        }
        assert!(safe_relative("app/console.php").is_some(), "a name that only starts like a device is fine");
        assert!(safe_relative("src/com10.ts").is_some());
    }

    #[test]
    fn folders_tools_run_code_from_are_never_written() {
        for blocked in [".git/hooks/pre-commit", ".vscode/tasks.json", ".github/workflows/x.yml", ".husky/pre-push", ".idea/x.xml", "node_modules/.bin/x", "web/.VSCode/settings.json"] {
            assert_eq!(writable_relative(blocked), None, "{blocked}");
        }
        assert!(writable_relative("app/Http/Kernel.php").is_some());
        let (dir, folder) = project();
        let edit = Edit { path: ".github/workflows/deploy.yml".into(), find: String::new(), replace: "x".into() };
        assert!(folder.apply(&[edit], "sh-1").is_err());
        assert!(!dir.path().join("acme-api/.github").exists());
    }

    #[test]
    fn dot_files_and_files_tools_run_on_their_own_need_a_second_click() {
        for warn in [
            ".envrc", ".babelrc", ".babelrc.js", ".gitignore", ".editorconfig", ".prettierrc", "app/.htaccess", ".devcontainer/devcontainer.json", ".circleci/config.yml",
            ".gitlab-ci.yml", ".cargo/config.toml", ".gitattributes", "package.json", "web/package.json", "Makefile", "GNUmakefile", "composer.json",
            "eslint.config.js", "prettier.config.cjs", "vite.config.ts", "conftest.py", "build.rs", "Dockerfile", "Dockerfile.dev", "docker-compose.yml",
            "build.gradle.kts", "deploy.sh", "run.ps1", "setup.bat", "x.cmd", "Cargo.toml", "pom.xml", "CMakeLists.txt", "Jenkinsfile", "app/bin/x.php",
            "README", "notes.exe", "src/x.toml", "node_modules/x.js", "Vendor/x.php", "app/x.php.",
        ] {
            assert!(needs_confirm(warn), "{warn}");
        }
        for plain in ["src/app.php", "app/Http/Kernel.php", "resources/views/orders/_filter.blade.php", "src/App.tsx", "db/schema.sql", "README.md", "data/x.json", "config/app.php"] {
            assert!(!needs_confirm(plain), "{plain}");
        }
        let edits = [Edit { path: ".envrc".into(), find: String::new(), replace: "x".into() }, Edit { path: "a.php".into(), find: String::new(), replace: "x".into() }];
        assert!(edits_need_confirm(&edits) && !edits_need_confirm(&edits[1..]));
    }

    #[cfg(unix)]
    #[test]
    fn an_existing_file_that_can_t_be_read_is_never_taken_for_a_new_one() {
        use std::os::unix::fs::PermissionsExt;
        let (dir, folder) = project();
        let routes = dir.path().join("acme-api/routes/web.php");
        fs::set_permissions(&routes, fs::Permissions::from_mode(0o000)).unwrap();
        let as_new = Edit { path: "routes/web.php".into(), find: String::new(), replace: "WRITTEN".into() };
        let changed = Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "WRITTEN".into() };
        let new_err = folder.apply(&[as_new], "sh-1").unwrap_err();
        let change_err = folder.apply(&[changed], "sh-2").unwrap_err();
        fs::set_permissions(&routes, fs::Permissions::from_mode(0o644)).unwrap();
        assert!(new_err.contains("can't be read") || new_err.contains("already exists"), "{new_err}");
        assert!(change_err.contains("can't be read"), "{change_err}");
        assert!(fs::read_to_string(&routes).unwrap().contains("Route::get"));
    }

    #[test]
    fn a_new_file_made_meanwhile_by_someone_else_is_never_written_over() {
        let (dir, folder) = project();
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() },
            Edit { path: "app/Chat/ChatController.php".into(), find: String::new(), replace: "<?php // ours\n".into() },
        ];
        let planned = folder.planned(&edits).unwrap();
        // Between the check and the write, the person's editor makes the same file.
        let racing = dir.path().join("acme-api/app/Chat/ChatController.php");
        fs::create_dir_all(racing.parent().unwrap()).unwrap();
        fs::write(&racing, "<?php // theirs\n").unwrap();
        assert!(folder.write_planned(planned, "sh-3").unwrap_err().contains("already exists"));
        assert_eq!(fs::read_to_string(&racing).unwrap(), "<?php // theirs\n", "never written over");
        assert!(fs::read_to_string(dir.path().join("acme-api/routes/web.php")).unwrap().contains("Route::get"), "all or none: the other file is back");
    }

    #[test]
    fn a_look_takes_the_pinned_files_then_the_named_ones_whole_and_never_a_secret() {
        let (dir, folder) = project();
        let paths = |files: Vec<ScreenFile>| files.into_iter().map(|f| f.path).collect::<Vec<_>>();
        let files = folder.files_for("What does index return?", "UserController.php — acme-api", &["routes/web.php".into()]);
        assert_eq!(files.iter().map(|f| f.path.as_str()).collect::<Vec<_>>(), ["routes/web.php", "app/Http/Controllers/UserController.php"]);
        assert!(files[1].text.ends_with("}\n}\n"), "whole");
        assert!(folder.files_for("Route::get", "", &[]).is_empty(), "nothing named: the look goes without the folder");
        let secrets = [".env", "storage/keys/oauth-private.key", ".env.example/../.env", "missing.php"].map(String::from);
        assert!(paths(folder.files_for("Fix .env and oauth-private.key", ".env — acme-api", &secrets)).iter().all(|p| p == ".env.example"), "never a secret");
        // 8 files and 48 KB at most: a file that doesn't fit is passed over for a smaller one after it.
        let root = dir.path().join("acme-api");
        for (name, size) in [("big.php", 40 * 1024), ("huge.php", 20 * 1024), ("small.php", 4 * 1024)] {
            fs::write(root.join(name), "x".repeat(size)).unwrap();
        }
        for n in 0..10 {
            fs::write(root.join(format!("f{n}.php")), "<?php\n").unwrap();
        }
        let folder = Folder::index(&root).unwrap();
        let big = paths(folder.files_for("", "", &["big.php".into(), "huge.php".into(), "small.php".into()]));
        assert_eq!(big, ["big.php", "small.php"]);
        let many: Vec<String> = (0..10).map(|n| format!("f{n}.php")).collect();
        assert_eq!(folder.files_for("", "", &many).len(), FILES_PER_QUESTION);
        let total: usize = folder.files_for("", "", &[many.clone(), vec!["big.php".into()]].concat()).iter().map(|f| f.text.len()).sum();
        assert!(total <= BYTES_PER_LOOK);
    }

    #[test]
    fn the_preview_shows_each_file_as_apply_would_write_it_and_writes_nothing() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let before = everything_under(&root, &root.join(".none"));
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get('/dashboard'".into(), replace: "Route::get('/home'".into() },
            Edit { path: "app/Policies/TeamPolicy.php".into(), find: String::new(), replace: "<?php\nclass TeamPolicy {}\n".into() },
        ];
        let shown = folder.preview(&edits).unwrap();
        let preview = &shown.files;
        assert_eq!(preview[0].path, "routes/web.php");
        assert_eq!((preview[0].new, preview[0].added, preview[0].removed), (false, 1, 1));
        assert_eq!(
            preview[0].lines,
            [
                DiffLine::Same { line: 1, text: "<?php".into() },
                DiffLine::Removed { line: 2, text: "Route::get('/dashboard', [UserController::class, 'index']);".into() },
                DiffLine::Added { line: 2, text: "Route::get('/home', [UserController::class, 'index']);".into() },
            ]
        );
        assert_eq!((preview[1].new, preview[1].added, preview[1].removed, preview[1].lines.len()), (true, 2, 0, 2));
        assert_eq!(everything_under(&root, &root.join(".none")), before, "a preview writes nothing");
        assert_eq!(folder.preview(&edits).unwrap().hash, shown.hash, "the same files, the same hash");
        // Saved since it was shown (the edit still fits): another hash, and Apply as shown is refused.
        fs::write(root.join("routes/web.php"), format!("{}// mine\n", fs::read_to_string(root.join("routes/web.php")).unwrap())).unwrap();
        assert_ne!(folder.preview(&edits).unwrap().hash, shown.hash);
        assert_eq!(folder.apply_shown(&edits, "sh-1", &shown.hash).unwrap_err(), CHANGED_SINCE);
        let stale = Edit { path: "routes/web.php".into(), find: "Route::post".into(), replace: "x".into() };
        assert_eq!(folder.preview(&[stale]).unwrap_err(), "A file has changed since, so nothing was written.");
    }

    #[test]
    fn a_file_changed_after_the_check_is_never_written_over() {
        let (dir, folder) = project();
        let routes = dir.path().join("acme-api/routes/web.php");
        let edit = Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() };
        let planned = folder.planned(std::slice::from_ref(&edit)).unwrap();
        // The person saves the file between the check and the write.
        let theirs = "<?php\nRoute::get('/dashboard', [UserController::class, 'index']);\n// mine\n";
        fs::write(&routes, theirs).unwrap();
        assert!(folder.write_planned(planned, "sh-1").unwrap_err().contains("changed since"));
        assert_eq!(fs::read_to_string(&routes).unwrap(), theirs);
        assert_eq!(fs::read_dir(dir.path().join("acme-api/.echoledger/undo")).unwrap().count(), 0, "no undo copy left for nothing");
    }

    #[test]
    fn a_change_shows_its_lines_with_three_kept_lines_around_and_the_rest_as_gaps() {
        let old: String = (1..=40).map(|n| format!("line {n}\n")).collect();
        let new = old.replace("line 10\n", "line ten\n").replace("line 30\n", "line 30\nline 30b\n");
        let change = FileChange::of("a.txt".into(), Some(&old), &new);
        assert_eq!((change.added, change.removed), (2, 1));
        let kinds: Vec<String> = change
            .lines
            .iter()
            .map(|l| match l {
                DiffLine::Same { line, .. } => format!("={line}"),
                DiffLine::Added { line, .. } => format!("+{line}"),
                DiffLine::Removed { line, .. } => format!("-{line}"),
                DiffLine::Gap { lines } => format!("…{lines}"),
            })
            .collect();
        assert_eq!(kinds, ["…6", "=7", "=8", "=9", "-10", "+10", "=11", "=12", "=13", "…14", "=28", "=29", "=30", "+31", "=32", "=33", "=34", "…7"]);
        // Windows line endings read as lines; no change shows nothing.
        let crlf = FileChange::of("b.txt".into(), Some("a\r\nb\r\n"), "a\r\nc\r\n");
        assert_eq!(crlf.lines, [DiffLine::Same { line: 1, text: "a".into() }, DiffLine::Removed { line: 2, text: "b".into() }, DiffLine::Added { line: 2, text: "c".into() }]);
        assert!(FileChange::of("c.txt".into(), Some("same\n"), "same\n").lines.is_empty());
    }

    #[test]
    fn a_long_new_file_shows_its_first_lines_and_a_huge_change_still_shows() {
        let long: String = (1..=1000).map(|n| format!("{n}\n")).collect();
        let new = FileChange::of("big.sql".into(), None, &long);
        assert_eq!((new.new, new.added, new.lines.len()), (true, 1000, DIFF_LINES + 1));
        assert_eq!(new.lines.last(), Some(&DiffLine::Gap { lines: 1000 - DIFF_LINES as u32 }));
        // Past the line-by-line limit: the middle removed, then added.
        let a: String = (0..1500).map(|n| format!("a{n}\n")).collect();
        let b: String = (0..1500).map(|n| format!("b{n}\n")).collect();
        let huge = FileChange::of("x.txt".into(), Some(&a), &b);
        assert_eq!((huge.added, huge.removed), (1500, 1500));
        assert!(matches!(huge.lines[0], DiffLine::Removed { line: 1, .. }));
    }

    #[cfg(unix)]
    #[test]
    fn undo_never_deletes_through_a_parent_swapped_for_a_link() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let edit = Edit { path: "app/Chat/ChatController.php".into(), find: String::new(), replace: "<?php\n".into() };
        let applied = folder.apply(&[edit], "sh-7").unwrap();
        // The folder is swapped for a link to one outside that holds the same file.
        let outside = dir.path().join("outside");
        fs::create_dir_all(&outside).unwrap();
        fs::write(outside.join("ChatController.php"), "<?php\n").unwrap();
        fs::remove_dir_all(root.join("app/Chat")).unwrap();
        std::os::unix::fs::symlink(&outside, root.join("app/Chat")).unwrap();
        assert!(folder.undo(&applied).is_err());
        assert_eq!(fs::read_to_string(outside.join("ChatController.php")).unwrap(), "<?php\n", "nothing outside removed");
    }

    #[cfg(unix)]
    #[test]
    fn a_linked_echoledger_folder_or_undo_folder_never_takes_a_write_outside() {
        for linked in [".echoledger", ".echoledger/undo"] {
            let (dir, folder) = project();
            let outside = dir.path().join("outside");
            fs::create_dir_all(&outside).unwrap();
            let link = dir.path().join("acme-api").join(linked);
            fs::create_dir_all(link.parent().unwrap()).unwrap();
            std::os::unix::fs::symlink(&outside, &link).unwrap();
            let edit = Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() };
            assert!(folder.apply(&[edit], "sh-1").is_err(), "{linked}");
            assert_eq!(fs::read_dir(&outside).unwrap().count(), 0, "{linked}: nothing written outside");
            assert!(fs::read_to_string(dir.path().join("acme-api/routes/web.php")).unwrap().contains("Route::get"), "{linked}: nothing written inside either");
        }
    }

    #[cfg(unix)]
    #[test]
    fn a_linked_parent_or_a_linked_target_is_refused() {
        let (dir, folder) = project();
        let outside = dir.path().join("outside");
        fs::create_dir_all(&outside).unwrap();
        fs::write(outside.join("web.php"), "Route::get").unwrap();
        // A folder inside the project that is a link out of it: no new file through it.
        std::os::unix::fs::symlink(&outside, dir.path().join("acme-api/app/Linked")).unwrap();
        let through = Edit { path: "app/Linked/New.php".into(), find: String::new(), replace: "x".into() };
        assert!(folder.apply(&[through], "sh-1").is_err());
        // A file inside the project that is a link out of it: never written over.
        std::os::unix::fs::symlink(outside.join("web.php"), dir.path().join("acme-api/routes/linked.php")).unwrap();
        let target = Edit { path: "routes/linked.php".into(), find: "Route::get".into(), replace: "WRITTEN".into() };
        assert!(folder.apply(&[target], "sh-2").is_err());
        assert_eq!(fs::read_to_string(outside.join("web.php")).unwrap(), "Route::get");
        assert!(!outside.join("New.php").exists());
    }

    #[test]
    fn a_link_out_of_the_folder_is_never_followed() {
        #[cfg(unix)]
        {
            let (dir, _) = project();
            let outside = dir.path().join("outside");
            fs::create_dir_all(&outside).unwrap();
            fs::write(outside.join("private.txt"), "SECRET").unwrap();
            std::os::unix::fs::symlink(&outside, dir.path().join("acme-api/linked")).unwrap();
            let folder = Folder::index(&dir.path().join("acme-api")).unwrap();
            assert!(!folder.files().iter().any(|f| f.starts_with("linked")));
            let edit = Edit { path: "linked/private.txt".into(), find: "SECRET".into(), replace: "x".into() };
            assert!(folder.apply(&[edit], "sh-1").unwrap_err().contains("link out of the project folder"));
            assert_eq!(fs::read_to_string(outside.join("private.txt")).unwrap(), "SECRET");
        }
    }

    #[test]
    fn a_home_folder_or_a_whole_disk_is_not_a_project() {
        assert!(Folder::index(Path::new("/")).is_err());
        assert!(Folder::index(Path::new("/no/such/folder/anywhere")).is_err());
    }

    #[test]
    fn paths_from_the_relay_stay_inside_the_folder() {
        for bad in ["/etc/passwd", "..\\..\\x", "app/../../x", "C:\\Windows\\x", "", ".env", "config/.env.production", "node_modules/x.js", "keys/server.pem", "~/.ssh/config", "~"] {
            assert_eq!(safe_relative(bad), None, "{bad}");
        }
        assert_eq!(safe_relative("app\\Http/./Kernel.php"), Some(["app", "Http", "Kernel.php"].iter().collect()));
    }

    #[test]
    fn search_finds_files_by_name_then_by_what_they_hold() {
        let (_dir, folder) = project();
        let hits = folder.search("controller", 10);
        assert_eq!(hits[0], Hit { path: "app/Http/Controllers/UserController.php".into(), line: None, text: None });
        let by_text = folder.search("Route::get", 10);
        assert_eq!(by_text, vec![Hit { path: "routes/web.php".into(), line: Some(2), text: Some("Route::get('/dashboard', [UserController::class, 'index']);".into()) }]);
        assert!(folder.search("DB_PASSWORD=SECRET", 10).is_empty(), "a secret is never searched");
        assert!(folder.search("   ", 10).is_empty());
    }

    #[test]
    fn a_question_takes_the_pinned_files_then_the_ones_the_window_and_the_question_name() {
        let (_dir, folder) = project();
        let context = folder.context("What does index return?", "UserController.php — acme-api — Visual Studio Code", &[]);
        assert_eq!(context.files[0].path, "app/Http/Controllers/UserController.php");
        assert!(context.files[0].text.contains("return view('dashboard');"));
        assert_eq!(context.tree[0], "app/Http/Controllers/UserController.php", "the chosen files lead the tree");
        let pinned = folder.context("", "", &["routes/web.php".into(), ".env".into()]);
        assert_eq!(pinned.files.iter().map(|f| f.path.as_str()).collect::<Vec<_>>(), ["routes/web.php"], "a secret is never sent, even pinned");
        let by_code = folder.context("Where is UserController::class used?", "", &[]);
        assert!(by_code.files.iter().any(|f| f.path == "routes/web.php"), "a code word found inside a file");
        assert!(by_code.files.iter().all(|f| !f.text.contains("SECRET")));
    }

    #[test]
    fn a_long_file_is_cut_and_says_so() {
        let (dir, _) = project();
        fs::write(dir.path().join("acme-api/big.sql"), "x".repeat(CHARS_PER_FILE + 10)).unwrap();
        let folder = Folder::index(&dir.path().join("acme-api")).unwrap();
        let context = folder.context("", "", &["big.sql".into()]);
        assert_eq!((context.files[0].text.chars().count(), context.files[0].truncated), (CHARS_PER_FILE, true));
    }

    #[test]
    fn apply_writes_every_edit_or_none() {
        let (dir, folder) = project();
        let controller = dir.path().join("acme-api/app/Http/Controllers/UserController.php");
        let good = Edit { path: "app/Http/Controllers/UserController.php".into(), find: "return view('dashboard');".into(), replace: "return view('dashboard', ['team' => 1]);".into() };
        let stale = Edit { path: "routes/web.php".into(), find: "Route::post".into(), replace: "x".into() };
        assert_eq!(folder.apply(&[good.clone(), stale], "sh-1").unwrap_err(), "A file has changed since, so nothing was written.");
        assert!(fs::read_to_string(&controller).unwrap().contains("return view('dashboard');"), "nothing written when one edit can't be");
        let new_file = Edit { path: "app/Policies/TeamPolicy.php".into(), find: String::new(), replace: "<?php\n".into() };
        let applied = folder.apply(&[good, new_file], "sh-2").unwrap();
        assert_eq!(applied.written(), ["app/Http/Controllers/UserController.php", "app/Policies/TeamPolicy.php"]);
        assert!(fs::read_to_string(&controller).unwrap().contains("['team' => 1]"));
        assert_eq!(fs::read_to_string(dir.path().join("acme-api/app/Policies/TeamPolicy.php")).unwrap(), "<?php\n");
        let again = Edit { path: "app/Policies/TeamPolicy.php".into(), find: String::new(), replace: "x".into() };
        assert!(folder.apply(&[again], "sh-3").unwrap_err().contains("already exists"));
        assert!(fs::read_dir(controller.parent().unwrap()).unwrap().flatten().all(|e| !e.file_name().to_string_lossy().starts_with(".echoledger-")), "no temporary file left");
    }

    #[test]
    fn apply_refuses_text_found_twice_secrets_and_paths_outside() {
        let (dir, folder) = project();
        fs::write(dir.path().join("acme-api/README.md"), "a\na\n").unwrap();
        let twice = Edit { path: "README.md".into(), find: "a".into(), replace: "b".into() };
        assert!(folder.apply(&[twice], "sh-1").unwrap_err().contains("more than once"));
        for path in [".env", "../outside.txt", "/etc/hosts"] {
            let edit = Edit { path: path.into(), find: String::new(), replace: "x".into() };
            assert!(folder.apply(&[edit], "sh-1").unwrap_err().contains("outside the project folder"), "{path}");
        }
        assert_eq!(fs::read_to_string(dir.path().join("acme-api/.env")).unwrap(), "DB_PASSWORD=SECRET");
        assert!(folder.apply(&[], "sh-1").is_err());
    }

    #[test]
    fn an_edit_written_with_newlines_fits_a_file_with_windows_line_endings() {
        let (dir, folder) = project();
        let routes = dir.path().join("acme-api/routes/web.php");
        fs::write(&routes, "<?php\r\nRoute::get('/a');\r\nRoute::get('/b');\r\n").unwrap();
        let edit = Edit { path: "routes/web.php".into(), find: "Route::get('/a');\nRoute::get('/b');".into(), replace: "Route::get('/a');\nRoute::get('/c');".into() };
        folder.check(std::slice::from_ref(&edit)).unwrap();
        folder.apply(&[edit], "sh-1").unwrap();
        assert_eq!(fs::read_to_string(routes).unwrap(), "<?php\r\nRoute::get('/a');\r\nRoute::get('/c');\r\n");
    }
}

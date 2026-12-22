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
/// certificates (`.p8` signing keys, `.asc` and `.gpg` keys included), credentials and password files, and secrets
/// files (`secrets.yml`, `secrets.json`), whatever their case or alias ([`comparable`]).
pub fn is_secret(name: &str) -> bool {
    let lower = comparable(name);
    if lower == ".env" || (lower.starts_with(".env.") && !matches!(lower.as_str(), ".env.example" | ".env.sample" | ".env.dist")) {
        return true;
    }
    let ext = lower.rsplit_once('.').map(|(_, e)| e).unwrap_or("");
    matches!(ext, "pem" | "key" | "p12" | "p8" | "pfx" | "jks" | "keystore" | "crt" | "cer" | "der" | "kdbx" | "ppk" | "asc" | "gpg")
        || matches!(
            lower.as_str(),
            "id_rsa" | "id_dsa" | "id_ecdsa" | "id_ed25519" | "credentials" | "credentials.json" | "service-account.json" | ".npmrc" | ".pypirc" | ".netrc"
                | "auth.json" | ".htpasswd" | ".git-credentials" | "secrets.yml" | "secrets.yaml" | "secrets.json"
        )
}

fn is_binary(name: &str) -> bool {
    let lower = name.to_ascii_lowercase();
    lower.rsplit_once('.').is_some_and(|(_, ext)| BINARY.contains(&ext)) || lower.ends_with(".min.js") || lower.ends_with(".lock") || lower == "package-lock.json"
}

/// A path part as a case-blind disk reads it, for comparing: without the trailing dots and spaces Windows drops, and
/// case-folded the way APFS and NTFS match names, so an alias reads as the name it reaches (`NODE_MODULES`, and
/// `node_moduleſ` with the long s, are `node_modules`; the Kelvin sign is `k`).
fn comparable(part: &str) -> String {
    part.trim_end_matches(['.', ' ']).to_uppercase().to_lowercase()
}

fn left_out_dir(name: &str) -> bool {
    let name = comparable(name);
    LEFT_OUT_DIRS.iter().any(|d| d.to_lowercase() == name)
}

/// Folders tools run code from (git hooks, editor tasks, CI, commit hooks, package binaries): never written by Apply.
const RUN_CODE_DIRS: [&str; 6] = [".git", ".vscode", ".github", ".husky", ".idea", ".bin"];

/// Windows' reserved device names, with or without an ending (`CON`, `nul.txt`, `COM1.log`, `CONIN$`, `CONOUT$`, `COM0`
/// to `LPT9`, which Microsoft lists as reserved too, and `COM¹` to `LPT³` with the superscript digits Windows reads as
/// ports).
fn is_device_name(part: &str) -> bool {
    let stem = part.split('.').next().unwrap_or(part).trim_end_matches(' ').to_uppercase();
    if matches!(stem.as_str(), "CON" | "PRN" | "AUX" | "NUL" | "CONIN$" | "CONOUT$") {
        return true;
    }
    let mut chars = stem.chars();
    let head: String = chars.by_ref().take(3).collect();
    let rest: Vec<char> = chars.collect();
    (head == "COM" || head == "LPT") && matches!(rest.as_slice(), ['0'..='9' | '¹' | '²' | '³'])
}

/// Characters that change how text reads without being seen: bidi embeddings, overrides, isolates and marks, zero-width
/// and joiner characters, the byte order mark, soft hyphen, Arabic and other format signs, and tag characters (Unicode
/// format, `Cf`). A path with one is refused: it could show as another name than it writes.
pub fn is_format_char(c: char) -> bool {
    matches!(
        c,
        '\u{00AD}' | '\u{0600}'..='\u{0605}' | '\u{061C}' | '\u{06DD}' | '\u{070F}' | '\u{08E2}' | '\u{180E}' | '\u{200B}'..='\u{200F}' | '\u{202A}'..='\u{202E}'
            | '\u{2060}'..='\u{2064}' | '\u{2066}'..='\u{206F}' | '\u{FEFF}' | '\u{FFF9}'..='\u{FFFB}' | '\u{110BD}' | '\u{110CD}' | '\u{1BCA0}'..='\u{1BCA3}'
            | '\u{1D173}'..='\u{1D17A}' | '\u{E0001}' | '\u{E0020}'..='\u{E007F}'
    )
}

/// A path the relay named, made safe to join to the folder (pure): relative, `/` or `\` between parts; no root, drive,
/// UNC path, stream (`:`), `~` anywhere (a home folder, or a Windows short name such as `VSCODE~1` for `.vscode`),
/// control or format character (bidi, zero-width); no `..`; no part Windows would read differently (ending in a dot
/// or a space, a device name like `CON.txt`); no part in a left-out folder, whatever its case or alias; and no
/// secret's name. `None` otherwise. The disk's own names are checked again when writing ([`Folder::apply`]).
pub fn safe_relative(path: &str) -> Option<PathBuf> {
    if path.is_empty() || path.starts_with(['/', '\\']) || path.contains([':', '~']) || path.chars().any(|c| c.is_control() || is_format_char(c)) {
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

/// The walk itself: from the folder's own handle, each folder opened (made first when `create` and it is missing)
/// inside the one before it, never by a path and never through a link, so a folder swapped for a link (a junction on
/// Windows) meanwhile can't make anything, an empty folder included, outside the project folder. Then the last one's
/// real place, read from its handle, is checked to be inside `root`.
#[cfg(any(target_os = "macos", windows))]
fn walk_dir(root: &Path, dir: &Path, create: bool) -> Result<(), String> {
    let cant = || "The project folder can't be written.".to_string();
    let rel = dir.strip_prefix(root).map_err(|_| cant())?;
    let mut at = checked_dir(root, root)?;
    for part in rel.components() {
        let Component::Normal(name) = part else { return Err(cant()) };
        at = match dir_in(&at, name, create) {
            Ok(next) => next,
            Err(DirStep::Link) => return Err("A file is a link out of the project folder, so nothing was written.".to_string()),
            Err(DirStep::Refused) => return Err(cant()),
        };
    }
    if !real_place(&at).is_some_and(|real| real.starts_with(root)) {
        return Err("A file is outside the project folder, so nothing was written.".to_string());
    }
    Ok(())
}

#[cfg(not(any(target_os = "macos", windows)))]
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

/// Why a folder of the walk was not opened: it is a link (or a junction), or anything else (a file in its place, a
/// name Windows can't take, missing and not to be made, no access).
#[cfg(any(target_os = "macos", windows))]
#[derive(Debug, PartialEq, Eq)]
enum DirStep {
    Link,
    Refused,
}

/// Opens the folder `name` inside the folder `dir` is open on, making it first when `create` and it is missing: macOS
/// `fstatat` (never following a link), `mkdirat` and `openat` with `O_DIRECTORY | O_NOFOLLOW`, all relative to `dir`.
#[cfg(target_os = "macos")]
fn dir_in(dir: &fs::File, name: &std::ffi::OsStr, create: bool) -> Result<fs::File, DirStep> {
    use std::os::fd::{AsRawFd, FromRawFd};
    use std::os::unix::ffi::OsStrExt;
    let name = std::ffi::CString::new(name.as_bytes()).map_err(|_| DirStep::Refused)?;
    // SAFETY: a zeroed stat is a valid value for fstatat to fill.
    let mut stat: libc::stat = unsafe { std::mem::zeroed() };
    // SAFETY: a stat of `name` inside the open folder, never following a link.
    if unsafe { libc::fstatat(dir.as_raw_fd(), name.as_ptr(), &mut stat, libc::AT_SYMLINK_NOFOLLOW) } == 0 {
        match stat.st_mode & libc::S_IFMT {
            libc::S_IFLNK => return Err(DirStep::Link),
            libc::S_IFDIR => {}
            _ => return Err(DirStep::Refused),
        }
    } else {
        let missing = std::io::Error::last_os_error().raw_os_error() == Some(libc::ENOENT);
        // SAFETY: a new folder named `name` inside the open folder (a name that came meanwhile is opened as below).
        if !missing || !create || (unsafe { libc::mkdirat(dir.as_raw_fd(), name.as_ptr(), 0o777) } != 0 && std::io::Error::last_os_error().raw_os_error() != Some(libc::EEXIST)) {
            return Err(DirStep::Refused);
        }
    }
    // SAFETY: the folder named `name` inside the open folder, never through a link; the fd is owned by the File.
    let fd = unsafe { libc::openat(dir.as_raw_fd(), name.as_ptr(), libc::O_RDONLY | libc::O_DIRECTORY | libc::O_NOFOLLOW | libc::O_CLOEXEC) };
    if fd < 0 {
        return Err(if std::io::Error::last_os_error().raw_os_error() == Some(libc::ELOOP) { DirStep::Link } else { DirStep::Refused });
    }
    // SAFETY: the fd openat just opened.
    Ok(unsafe { fs::File::from_raw_fd(fd) })
}

/// Opens the folder `name` inside the folder `dir` is open on, making it first when `create` and it is missing
/// (Windows `NtCreateFile` with `RootDirectory`, `FILE_OPEN_IF` or `FILE_OPEN`, `FILE_DIRECTORY_FILE` and
/// `FILE_OPEN_REPARSE_POINT`): a link or a junction is opened itself, never followed, and refused.
#[cfg(windows)]
fn dir_in(dir: &fs::File, name: &std::ffi::OsStr, create: bool) -> Result<fs::File, DirStep> {
    use windows::Wdk::Storage::FileSystem::{FILE_DIRECTORY_FILE, FILE_OPEN, FILE_OPEN_IF};
    use windows::Win32::Storage::FileSystem::{FILE_LIST_DIRECTORY, FILE_READ_ATTRIBUTES, FILE_TRAVERSE, SYNCHRONIZE};
    let access = FILE_LIST_DIRECTORY | FILE_TRAVERSE | FILE_READ_ATTRIBUTES | SYNCHRONIZE;
    let opened = nt_create_in(dir, name, access.0, if create { FILE_OPEN_IF } else { FILE_OPEN }, FILE_DIRECTORY_FILE.0).map_err(|_| DirStep::Refused)?;
    if names_another_place(&opened) {
        return Err(DirStep::Link);
    }
    Ok(opened)
}

/// The real place of an open folder (macOS `F_GETPATH`, Windows `GetFinalPathNameByHandleW`).
#[cfg(target_os = "macos")]
fn real_place(dir: &fs::File) -> Option<PathBuf> {
    use std::os::fd::AsRawFd;
    use std::os::unix::ffi::OsStrExt;
    let mut buf = vec![0u8; libc::PATH_MAX as usize];
    // SAFETY: F_GETPATH writes at most PATH_MAX bytes, NUL-terminated, into `buf`.
    if unsafe { libc::fcntl(dir.as_raw_fd(), libc::F_GETPATH, buf.as_mut_ptr()) } == -1 {
        return None;
    }
    let end = buf.iter().position(|b| *b == 0).unwrap_or(buf.len());
    Some(PathBuf::from(std::ffi::OsStr::from_bytes(&buf[..end])))
}

#[cfg(windows)]
fn real_place(dir: &fs::File) -> Option<PathBuf> {
    final_path(dir)
}

/// Whether `name` is a plain name for a file or a folder on Windows (pure): never empty, a stream (`:`), `.` or `..`, a
/// name ending in a dot or a space (Windows drops them, so it would name another file), a device name
/// ([`is_device_name`]: with any ending too, whatever the case), or a character Windows doesn't take in a name
/// (`< > " / \ | ? *`, a control character).
pub fn windows_plain_name(name: &str) -> bool {
    if name.is_empty() || name == "." || name == ".." || name.ends_with('.') || name.ends_with(' ') {
        return false;
    }
    if name.chars().any(|c| (c as u32) < 32 || matches!(c, '<' | '>' | ':' | '"' | '/' | '\\' | '|' | '?' | '*')) {
        return false;
    }
    !is_device_name(name)
}

/// The file's permission bits (Unix), to keep on a file written in its place and on its undo copy (`artisan`,
/// `gradlew` and scripts stay runnable).
fn mode_of(meta: &fs::Metadata) -> Option<u32> {
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        Some(meta.permissions().mode() & 0o7777)
    }
    #[cfg(not(unix))]
    {
        let _ = meta;
        None
    }
}

/// Writes `text` over the plain file `full` (inside `root`), which must be writable ([`READ_ONLY`] else): a new
/// temporary file beside it under a random name, made on its own name relative to a checked folder handle (macOS
/// `openat` with `O_EXCL | O_NOFOLLOW`; Windows created, then its real place read from its own handle), with the
/// target's permissions (or `mode`), then renamed over the target right after the target was read again: still a plain
/// file and, when `expected` is given, still holding exactly that text. The rename never goes by path: macOS `renameat`
/// on the checked folder handle, Windows through the temporary file's own handle into the checked folder's handle
/// ([`rename_by_handle`]). Anything else: the temporary file goes and nothing changes.
fn write_safely(root: &Path, full: &Path, text: &str, expected: Option<&str>, mode: Option<u32>) -> Result<(), String> {
    use std::io::{Read, Write};
    let cant = || "The project folder can't be written.".to_string();
    let link = || "A file is a link out of the project folder, so nothing was written.".to_string();
    let parent = full.parent().ok_or_else(cant)?;
    ensure_dir(root, parent)?;
    let temp_name = format!(".echoledger-{}.tmp", uuid::Uuid::new_v4().simple());
    #[cfg(target_os = "macos")]
    {
        use std::os::fd::{AsRawFd, FromRawFd};
        use std::os::unix::ffi::OsStrExt;
        let dir = checked_dir(root, parent)?;
        let name = std::ffi::CString::new(full.file_name().ok_or_else(cant)?.as_bytes()).map_err(|_| cant())?;
        let temp = std::ffi::CString::new(temp_name).map_err(|_| cant())?;
        let plain = |stat: &mut libc::stat| {
            // SAFETY: a stat of `name` inside the open folder, never following a link.
            unsafe { libc::fstatat(dir.as_raw_fd(), name.as_ptr(), stat, libc::AT_SYMLINK_NOFOLLOW) == 0 && stat.st_mode & libc::S_IFMT == libc::S_IFREG }
        };
        // SAFETY: a zeroed stat is a valid value for fstatat to fill.
        let mut stat: libc::stat = unsafe { std::mem::zeroed() };
        if !plain(&mut stat) {
            return Err(link());
        }
        // SAFETY: an access check of `name` inside the open folder: the plain file checked just above.
        if unsafe { libc::faccessat(dir.as_raw_fd(), name.as_ptr(), libc::W_OK, 0) } != 0 {
            let read_only = matches!(std::io::Error::last_os_error().raw_os_error(), Some(libc::EACCES | libc::EPERM | libc::EROFS));
            return Err(if read_only { READ_ONLY.to_string() } else { cant() });
        }
        let mode = mode.unwrap_or(u32::from(stat.st_mode) & 0o7777);
        // SAFETY: a new file named `temp` inside the open folder, never following a link; the fd is owned by the File.
        let fd = unsafe { libc::openat(dir.as_raw_fd(), temp.as_ptr(), libc::O_WRONLY | libc::O_CREAT | libc::O_EXCL | libc::O_NOFOLLOW | libc::O_CLOEXEC, 0o600 as libc::c_uint) };
        if fd < 0 {
            return Err(cant());
        }
        let mut file = unsafe { fs::File::from_raw_fd(fd) };
        // SAFETY: removes the temporary file by its name inside the open folder.
        let drop_temp = || unsafe { libc::unlinkat(dir.as_raw_fd(), temp.as_ptr(), 0) };
        // SAFETY: fchmod on the File's own fd.
        let chmod = || if unsafe { libc::fchmod(file.as_raw_fd(), mode as libc::mode_t) } == 0 { Ok(()) } else { Err(std::io::Error::last_os_error()) };
        if chmod().and_then(|_| file.write_all(text.as_bytes())).and_then(|_| file.sync_all()).is_err() {
            drop(file);
            drop_temp();
            return Err(cant());
        }
        drop(file);
        if let Some(expected) = expected {
            // SAFETY: opens `name` inside the open folder for reading, never following a link, never waiting.
            let fd = unsafe { libc::openat(dir.as_raw_fd(), name.as_ptr(), libc::O_RDONLY | libc::O_NOFOLLOW | libc::O_NONBLOCK | libc::O_CLOEXEC) };
            let mut now = String::new();
            let read = fd >= 0 && unsafe { fs::File::from_raw_fd(fd) }.read_to_string(&mut now).is_ok();
            if !read || now != expected {
                drop_temp();
                return Err(CHANGED_SINCE.to_string());
            }
        }
        let mut again: libc::stat = unsafe { std::mem::zeroed() };
        // SAFETY: renames inside the one open folder.
        if !plain(&mut again) || unsafe { libc::renameat(dir.as_raw_fd(), temp.as_ptr(), dir.as_raw_fd(), name.as_ptr()) } != 0 {
            drop_temp();
            return Err(cant());
        }
        Ok(())
    }
    #[cfg(windows)]
    {
        use std::os::windows::fs::OpenOptionsExt;
        let _ = mode;
        let outside = || "A file is outside the project folder, so nothing was written.".to_string();
        // The target: a plain file whose real place is inside the folder, never through a link, and writable: neither
        // marked read-only nor refused for writing to this person.
        let target_ok = |want: Option<&str>| -> Result<(), String> {
            let mut file = fs::OpenOptions::new().read(true).custom_flags(OPEN_REPARSE_POINT).open(full).map_err(|_| link())?;
            let meta = file.metadata().ok().filter(|m| m.is_file() && !m.file_type().is_symlink()).ok_or_else(link)?;
            if names_another_place(&file) || !final_path(&file).is_some_and(|real| real.starts_with(root)) {
                return Err(link());
            }
            let refused = || fs::OpenOptions::new().write(true).custom_flags(OPEN_REPARSE_POINT).open(full).is_err_and(|e| e.kind() == std::io::ErrorKind::PermissionDenied);
            if meta.permissions().readonly() || refused() {
                return Err(READ_ONLY.to_string());
            }
            if let Some(want) = want {
                let mut now = String::new();
                if file.read_to_string(&mut now).is_err() || now != want {
                    return Err(CHANGED_SINCE.to_string());
                }
            }
            Ok(())
        };
        target_ok(None)?;
        // The folder the file is in, opened itself (never through a link) and its real place checked: the temporary
        // file is made inside this handle and renamed into it, never by a path, so none of it appears anywhere else.
        let name = full.file_name().ok_or_else(cant)?;
        let dir = checked_dir(root, parent)?;
        let mut file = create_in_dir(&dir, std::ffi::OsStr::new(&temp_name)).map_err(|_| cant())?;
        if !final_path(&file).is_some_and(|real| real.starts_with(root)) {
            delete_by_handle(&file);
            return Err(outside());
        }
        if file.write_all(text.as_bytes()).and_then(|_| file.sync_all()).is_err() {
            delete_by_handle(&file);
            return Err(cant());
        }
        if let Err(why) = target_ok(expected) {
            delete_by_handle(&file);
            return Err(why);
        }
        if !rename_by_handle(&file, &dir, name) {
            delete_by_handle(&file);
            return Err(cant());
        }
        Ok(())
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        let target = |want: Option<&str>| -> Result<fs::Metadata, String> {
            let meta = fs::symlink_metadata(full).ok().filter(|m| m.is_file() && !m.file_type().is_symlink()).ok_or_else(link)?;
            if let Some(want) = want {
                let mut now = String::new();
                if fs::File::open(full).and_then(|mut f| f.read_to_string(&mut now)).is_err() || now != want {
                    return Err(CHANGED_SINCE.to_string());
                }
            }
            Ok(meta)
        };
        let meta = target(None)?;
        if meta.permissions().readonly() {
            return Err(READ_ONLY.to_string());
        }
        let temp = parent.join(&temp_name);
        let written = fs::OpenOptions::new().write(true).create_new(true).open(&temp).and_then(|mut file| {
            if let Some(mode) = mode.or_else(|| mode_of(&meta)) {
                use std::os::unix::fs::PermissionsExt;
                file.set_permissions(fs::Permissions::from_mode(mode))?;
            }
            file.write_all(text.as_bytes()).and_then(|_| file.sync_all())
        });
        if written.is_err() {
            let _ = fs::remove_file(&temp);
            return Err(cant());
        }
        if let Err(why) = target(expected) {
            let _ = fs::remove_file(&temp);
            return Err(why);
        }
        if fs::rename(&temp, full).is_err() {
            let _ = fs::remove_file(&temp);
            return Err(cant());
        }
        Ok(())
    }
}

/// Creates a new file `full` (inside `root`) with `text`: its folders made and checked, then the file created on its
/// own name relative to a checked handle ([`open_new_checked`]): never an existing file or a link, never outside. With
/// `mode` (an undo copy: the original's permissions), those permissions.
fn create_safely(root: &Path, full: &Path, text: &str, mode: Option<u32>) -> Result<(), String> {
    use std::io::Write;
    let cant = || "The project folder can't be written.".to_string();
    ensure_dir(root, full.parent().ok_or_else(cant)?)?;
    let mut file = open_new_checked(root, full)?;
    #[cfg(unix)]
    let moded = match mode {
        Some(mode) => {
            use std::os::unix::fs::PermissionsExt;
            file.set_permissions(fs::Permissions::from_mode(mode))
        }
        None => Ok(()),
    };
    #[cfg(not(unix))]
    let moded: std::io::Result<()> = {
        let _ = mode;
        Ok(())
    };
    if moded.and_then(|_| file.write_all(text.as_bytes())).and_then(|_| file.sync_all()).is_err() {
        drop(file);
        let _ = remove_safely(root, full);
        return Err(cant());
    }
    Ok(())
}

/// The real place of `path` as the disk names it, never through a link at its end: macOS reads it back from an open
/// handle (`F_GETPATH`, which gives each part its own name on the disk: `NODE_MODULES` and `node_moduleſ` come back as
/// `node_modules`), Windows from the handle's final path (long names: `VSCODE~1` comes back as `.vscode`).
fn real_path(path: &Path) -> Option<PathBuf> {
    #[cfg(target_os = "macos")]
    {
        use std::os::fd::AsRawFd;
        use std::os::unix::ffi::OsStrExt;
        use std::os::unix::fs::OpenOptionsExt;
        // O_NONBLOCK: a pipe's name never waits for a writer. A folder opens for reading too.
        let file = fs::OpenOptions::new().read(true).custom_flags(libc::O_NOFOLLOW | libc::O_NONBLOCK).open(path).ok()?;
        let mut buf = vec![0u8; libc::PATH_MAX as usize];
        // SAFETY: F_GETPATH writes at most PATH_MAX bytes, NUL-terminated, into `buf`.
        if unsafe { libc::fcntl(file.as_raw_fd(), libc::F_GETPATH, buf.as_mut_ptr()) } == -1 {
            return None;
        }
        let end = buf.iter().position(|b| *b == 0).unwrap_or(buf.len());
        Some(PathBuf::from(std::ffi::OsStr::from_bytes(&buf[..end])))
    }
    #[cfg(windows)]
    {
        use std::os::windows::fs::OpenOptionsExt;
        // Attributes only; a folder opens with backup semantics; a link at the end is opened itself, never followed,
        // and has no real place here (as O_NOFOLLOW on macOS): a symbolic link or a junction is refused.
        let file = fs::OpenOptions::new().access_mode(READ_ATTRIBUTES).custom_flags(BACKUP_SEMANTICS | OPEN_REPARSE_POINT).open(path).ok()?;
        if names_another_place(&file) {
            return None;
        }
        final_path(&file)
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        fs::canonicalize(path).ok()
    }
}

/// The folder `parent` (inside `root`) opened, never through a link, and its real place read from the open handle and
/// checked to be inside `root` (macOS `F_GETPATH`).
#[cfg(target_os = "macos")]
fn checked_dir(root: &Path, parent: &Path) -> Result<fs::File, String> {
    use std::os::unix::fs::OpenOptionsExt;
    let outside = || "A file is outside the project folder, so nothing was written.".to_string();
    let dir = fs::OpenOptions::new().read(true).custom_flags(libc::O_DIRECTORY | libc::O_NOFOLLOW).open(parent).map_err(|_| outside())?;
    if !real_place(&dir).is_some_and(|real| real.starts_with(root)) {
        return Err(outside());
    }
    Ok(dir)
}

/// The folder `parent` (inside `root`) opened, never through a link, and its real place read from the open handle and
/// checked to be inside `root` (Windows `GetFinalPathNameByHandleW`).
#[cfg(windows)]
fn checked_dir(root: &Path, parent: &Path) -> Result<fs::File, String> {
    use std::os::windows::fs::OpenOptionsExt;
    let dir = fs::OpenOptions::new().read(true).custom_flags(BACKUP_SEMANTICS | OPEN_REPARSE_POINT).open(parent).map_err(|_| "The project folder can't be written.".to_string())?;
    if !dir.metadata().is_ok_and(|m| m.is_dir()) || names_another_place(&dir) || !final_path(&dir).is_some_and(|real| real.starts_with(root)) {
        return Err("A file is outside the project folder, so nothing was written.".to_string());
    }
    Ok(dir)
}

/// Makes the new file `name` inside the folder `dir` is open on and opens it for writing and DELETE (Windows
/// `NtCreateFile` with `RootDirectory`, `FILE_CREATE` and `FILE_OPEN_REPARSE_POINT`): never by a path, so it can't
/// appear anywhere else, even for a moment, when the folder's path is swapped for a link meanwhile. A name that exists
/// (a link included) is `Err(true)`; a name that isn't plain ([`windows_plain_name`]) and any other failure `Err(false)`.
#[cfg(windows)]
fn create_in_dir(dir: &fs::File, name: &std::ffi::OsStr) -> Result<fs::File, bool> {
    use windows::Wdk::Storage::FileSystem::{FILE_CREATE, FILE_NON_DIRECTORY_FILE};
    use windows::Win32::Storage::FileSystem::{DELETE, FILE_GENERIC_WRITE, FILE_READ_ATTRIBUTES, SYNCHRONIZE};
    // STATUS_OBJECT_NAME_COLLISION.
    const EXISTS: i32 = 0xC000_0035_u32 as i32;
    let access = FILE_GENERIC_WRITE | DELETE | FILE_READ_ATTRIBUTES | SYNCHRONIZE;
    nt_create_in(dir, name, access.0, FILE_CREATE, FILE_NON_DIRECTORY_FILE.0).map_err(|status| status == Some(EXISTS))
}

/// `NtCreateFile` of `name` inside the folder `dir` is open on (`RootDirectory`), with `access`, `disposition` and
/// `options` (always synchronous, and a link at the end opened itself, never followed). `Err(Some(status))` when the
/// system refused, `Err(None)` for a name that isn't plain ([`windows_plain_name`]): never asked of the system.
#[cfg(windows)]
fn nt_create_in(dir: &fs::File, name: &std::ffi::OsStr, access: u32, disposition: windows::Wdk::Storage::FileSystem::NTCREATEFILE_CREATE_DISPOSITION, options: u32) -> Result<fs::File, Option<i32>> {
    use std::os::windows::ffi::OsStrExt;
    use std::os::windows::io::{AsRawHandle, FromRawHandle};
    use windows::Wdk::Foundation::OBJECT_ATTRIBUTES;
    use windows::Wdk::Storage::FileSystem::{FILE_OPEN_REPARSE_POINT, FILE_SYNCHRONOUS_IO_NONALERT, NTCREATEFILE_CREATE_OPTIONS, NtCreateFile};
    use windows::Win32::Foundation::{HANDLE, OBJ_CASE_INSENSITIVE, UNICODE_STRING};
    use windows::Win32::Storage::FileSystem::{FILE_ACCESS_RIGHTS, FILE_ATTRIBUTE_NORMAL, FILE_SHARE_DELETE, FILE_SHARE_READ, FILE_SHARE_WRITE};
    use windows::Win32::System::IO::IO_STATUS_BLOCK;
    if !name.to_str().is_some_and(windows_plain_name) {
        return Err(None);
    }
    let mut wide: Vec<u16> = name.encode_wide().collect();
    let bytes = u16::try_from(wide.len() * std::mem::size_of::<u16>()).map_err(|_| None)?;
    let object = UNICODE_STRING { Length: bytes, MaximumLength: bytes, Buffer: windows::core::PWSTR(wide.as_mut_ptr()) };
    let attributes = OBJECT_ATTRIBUTES {
        Length: std::mem::size_of::<OBJECT_ATTRIBUTES>() as u32,
        RootDirectory: HANDLE(dir.as_raw_handle()),
        ObjectName: &raw const object,
        Attributes: OBJ_CASE_INSENSITIVE,
        ..Default::default()
    };
    let mut handle = HANDLE::default();
    let mut status = IO_STATUS_BLOCK::default();
    // SAFETY: every pointer is to a local that lives for the call (`object` points into `wide`); `dir` is the open
    // folder's handle.
    let made = unsafe {
        NtCreateFile(
            &mut handle,
            FILE_ACCESS_RIGHTS(access),
            &attributes,
            &mut status,
            None,
            FILE_ATTRIBUTE_NORMAL,
            FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE,
            disposition,
            NTCREATEFILE_CREATE_OPTIONS(options) | FILE_SYNCHRONOUS_IO_NONALERT | FILE_OPEN_REPARSE_POINT,
            None,
            0,
        )
    };
    if made.0 < 0 {
        return Err(Some(made.0));
    }
    // SAFETY: the handle NtCreateFile just opened; the File owns it from here.
    Ok(unsafe { fs::File::from_raw_handle(handle.0) })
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

/// The open file is a link to another place (Windows): a reparse point whose tag is a name surrogate (a symbolic link,
/// a junction). A cloud file's or a deduplicated file's reparse point is the file itself. Unreadable: taken as a link.
#[cfg(windows)]
fn names_another_place(file: &fs::File) -> bool {
    use std::os::windows::io::AsRawHandle;
    use windows::Win32::Foundation::HANDLE;
    use windows::Win32::Storage::FileSystem::{FILE_ATTRIBUTE_TAG_INFO, FileAttributeTagInfo, GetFileInformationByHandleEx};
    const REPARSE_POINT: u32 = 0x0400;
    const NAME_SURROGATE: u32 = 0x2000_0000;
    let mut info = FILE_ATTRIBUTE_TAG_INFO::default();
    // SAFETY: `info` lives for the call and is the size given; the handle is the open file's.
    let read = unsafe { GetFileInformationByHandleEx(HANDLE(file.as_raw_handle()), FileAttributeTagInfo, (&raw mut info).cast(), std::mem::size_of::<FILE_ATTRIBUTE_TAG_INFO>() as u32) };
    read.is_err() || (info.FileAttributes & REPARSE_POINT != 0 && info.ReparseTag & NAME_SURROGATE != 0)
}

/// Renames the file an open handle (opened with DELETE access) names to `name` inside the folder `dir` is open on,
/// replacing a file of that name (`NtSetInformationFile` with `FILE_RENAME_INFORMATION`, `ReplaceIfExists` and
/// `RootDirectory`): neither side by a path, so a folder swapped for a link meanwhile is never followed. A name that
/// isn't plain ([`windows_plain_name`]) is refused before the system is asked. Never through
/// `SetFileInformationByHandle`, whose `FileRenameInfo` turns the name into a full path (of the current folder, for a
/// bare name), so a name inside `RootDirectory` can't be given that way.
#[cfg(windows)]
fn rename_by_handle(file: &fs::File, dir: &fs::File, name: &std::ffi::OsStr) -> bool {
    use std::os::windows::ffi::OsStrExt;
    use std::os::windows::io::AsRawHandle;
    use windows::Wdk::Storage::FileSystem::{FILE_RENAME_INFORMATION, FileRenameInformation, NtSetInformationFile};
    use windows::Win32::Foundation::HANDLE;
    use windows::Win32::System::IO::IO_STATUS_BLOCK;
    // Only a plain name ([`windows_plain_name`]): never a stream, a device, `.` or `..`, or a name Windows trims.
    if !name.to_str().is_some_and(windows_plain_name) {
        return false;
    }
    let name: Vec<u16> = name.encode_wide().collect();
    let head = std::mem::offset_of!(FILE_RENAME_INFORMATION, FileName);
    let size = head + (name.len() + 1) * std::mem::size_of::<u16>();
    // Whole u64 words: aligned for the struct (it holds a handle), zeroed (the name ends with a NUL).
    let mut buf = vec![0u64; size.div_ceil(std::mem::size_of::<u64>())];
    let info = buf.as_mut_ptr().cast::<FILE_RENAME_INFORMATION>();
    let mut status = IO_STATUS_BLOCK::default();
    // SAFETY: `buf` is at least `size` bytes, aligned for FILE_RENAME_INFORMATION, and lives for the call; the name goes
    // in after the header, inside `buf`; `status` lives for the call; both handles are the open files'.
    unsafe {
        // The one byte ReplaceIfExists is (the rest of `buf` stays zero).
        std::ptr::addr_of_mut!((*info).Anonymous.ReplaceIfExists).write(true);
        (*info).RootDirectory = HANDLE(dir.as_raw_handle());
        (*info).FileNameLength = (name.len() * std::mem::size_of::<u16>()) as u32;
        std::ptr::copy_nonoverlapping(name.as_ptr(), info.cast::<u8>().add(head).cast::<u16>(), name.len());
        NtSetInformationFile(HANDLE(file.as_raw_handle()), &mut status, info.cast_const().cast(), size as u32, FileRenameInformation).0 >= 0
    }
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
const DELETE_ACCESS: u32 = 0x0001_0000;
#[cfg(windows)]
const OPEN_REPARSE_POINT: u32 = 0x0020_0000;
#[cfg(windows)]
const BACKUP_SEMANTICS: u32 = 0x0200_0000;
#[cfg(windows)]
const READ_ATTRIBUTES: u32 = 0x0080;

/// Opens the new file `full` (inside `root`) for writing: created on its own name (an existing name, a link included,
/// refuses), relative to a checked folder handle (macOS `openat` with `O_EXCL | O_NOFOLLOW`, Windows `NtCreateFile` with
/// `FILE_CREATE` inside the handle), and checked again through its own handle (removed by it when not inside `root`).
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
        // Made inside the checked folder's handle (never by a path), so nothing of it appears outside even for a moment.
        let dir = checked_dir(root, full.parent().ok_or_else(cant)?)?;
        let file = match create_in_dir(&dir, full.file_name().ok_or_else(cant)?) {
            Ok(file) => file,
            Err(true) => return Err(exists()),
            Err(false) => return Err(cant()),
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
        // The folder as the disk names it (its own case), so every real place read later compares with it.
        let root = real_path(&root).unwrap_or(root);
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
            // The path as the disk names it: an alias of a left-out folder, of a folder tools run code from, or of a
            // secret's file (another case, a long s, a short name) is refused like the name it reaches.
            self.resolved(&full, true)?;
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
                        Ok(meta) if meta.len() > MAX_FILE_BYTES => return Err(TOO_LARGE.to_string()),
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
        if out.iter().any(|p| p.after.len() as u64 > MAX_FILE_BYTES) {
            return Err(TOO_LARGE.to_string());
        }
        Ok(out)
    }

    /// `full` (inside the folder) as the disk names it, relative to the folder with `/` between parts: the deepest part
    /// that exists read back from the disk ([`real_path`]), the rest as written (Apply makes them with those names).
    /// Refused when its real place is outside the folder or behind a link, or any part is a left-out folder, a secret's
    /// name, or (`writing`) a folder tools run code from, whatever case or alias named it.
    fn resolved(&self, full: &Path, writing: bool) -> Result<String, String> {
        let outside = || "A file is outside the project folder, so nothing was written.".to_string();
        let mut existing = full.to_path_buf();
        let mut tail: Vec<String> = Vec::new();
        while fs::symlink_metadata(&existing).is_err() {
            tail.push(existing.file_name().ok_or_else(outside)?.to_string_lossy().to_string());
            if !existing.pop() || !existing.starts_with(&self.root) {
                return Err(outside());
            }
        }
        let real = real_path(&existing).ok_or_else(|| "A file can't be read, so nothing was written.".to_string())?;
        let inside = real.strip_prefix(&self.root).map_err(|_| outside())?;
        let parts: Vec<String> = inside.components().map(|c| c.as_os_str().to_string_lossy().to_string()).chain(tail.into_iter().rev()).collect();
        if parts.is_empty() {
            return Err(outside());
        }
        let refused = |part: &String| left_out_dir(part) || is_secret(part) || (writing && RUN_CODE_DIRS.contains(&comparable(part).as_str()));
        if parts.iter().any(refused) {
            return Err(NOT_WRITTEN_THERE.to_string());
        }
        Ok(parts.join("/"))
    }

    /// Whether any of the edits needs the person's second click ([`needs_confirm`]), by the path as written and by the
    /// path as the disk names it (a short name or another case never passes for a plain file).
    pub fn edits_need_confirm(&self, edits: &[Edit]) -> bool {
        edits.iter().any(|e| {
            needs_confirm(&e.path)
                || writable_relative(&e.path).map(|rel| self.root.join(rel)).is_none_or(|full| self.resolved(&full, true).is_ok_and(|real| needs_confirm(&real)))
        })
    }

    /// Undo copies older than `days` days, removed when the folder is connected: only real folders (never a link)
    /// named as Apply names them (`<time>-…`) inside the folder's own `.echoledger/undo`.
    pub fn prune_undo(&self, days: i64) -> usize {
        let undo = self.root.join(UNDO_ROOT).join("undo");
        if existing_dir(&self.root, &undo).is_err() {
            return 0;
        }
        let Ok(entries) = fs::read_dir(&undo) else { return 0 };
        let cutoff = chrono::Utc::now() - chrono::Duration::days(days);
        let mut removed = 0;
        for entry in entries.flatten() {
            let name = entry.file_name().to_string_lossy().to_string();
            let Some(at) = name.get(..15).and_then(|t| chrono::NaiveDateTime::parse_from_str(t, SNAPSHOT_TIME).ok()) else { continue };
            if at.and_utc() < cutoff && entry.file_type().is_ok_and(|t| t.is_dir() && !t.is_symlink()) && fs::remove_dir_all(entry.path()).is_ok() {
                removed += 1;
            }
        }
        removed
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
    pub fn apply_shown(&self, edits: &[Edit], id: &str, shown: &str) -> Result<Applied, NotApplied> {
        let planned = self.planned(edits)?;
        if shown_hash(edits, &planned) != shown {
            return Err(CHANGED_SINCE.to_string().into());
        }
        self.write_planned(planned, id)
    }

    /// Writes the edits, all or none: first a copy of every file it replaces into `.echoledger/undo/<time>-<id>/`
    /// (with a `.gitignore` so it is never committed), then each file through a temporary file beside it, renamed over
    /// it. What was written and what it replaced come back for [`Folder::undo`]. Nothing is ever written outside the
    /// folder.
    pub fn apply(&self, edits: &[Edit], id: &str) -> Result<Applied, NotApplied> {
        let planned = self.planned(edits)?;
        self.write_planned(planned, id)
    }

    /// The writing half of [`Folder::apply`]: the undo copies (each with its original's permissions), then each file
    /// (a new one with `create_new`, a changed one through a temporary file with the file's permissions, only while it
    /// still holds the text the edits were checked against, read again just before it is replaced). When one can't be
    /// written, the ones written before it are put back; the undo copy goes only when every one of them is back. Else
    /// it stays, the person is told which files are still changed (where their copies are, and which new files to
    /// remove), and those files come back as [`NotApplied::left`]: their Undo can be pressed again.
    pub(crate) fn write_planned(&self, planned: Vec<Planned>, id: &str) -> Result<Applied, NotApplied> {
        self.write_planned_with(planned, id, |file| self.put_back(file))
    }

    /// [`Folder::write_planned`], each file written before one that couldn't be put back by `put_back`.
    fn write_planned_with(&self, planned: Vec<Planned>, id: &str, put_back: impl Fn(&AppliedFile) -> Result<(), String>) -> Result<Applied, NotApplied> {
        if id.is_empty() || id.len() > 64 || !id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_') {
            return Err("There's nothing to apply.".to_string().into());
        }
        let cant = || "The project folder can't be written.".to_string();
        // The undo copy, named by the time, a random part and the answer, so two Applies never share one: every folder
        // on its way checked (never a link); one that is there already refuses (never removed).
        let random = uuid::Uuid::new_v4().simple().to_string();
        let snapshot = format!("{}-{}-{id}", chrono::Utc::now().format(SNAPSHOT_TIME), &random[..8]);
        let undo_dir = self.root.join(UNDO_ROOT).join("undo").join(&snapshot);
        ensure_dir(&self.root, &self.root.join(UNDO_ROOT).join("undo"))?;
        if fs::symlink_metadata(&undo_dir).is_ok() {
            return Err(cant().into());
        }
        ensure_dir(&self.root, &undo_dir)?;
        let ignore = self.root.join(UNDO_ROOT).join(".gitignore");
        match fs::symlink_metadata(&ignore) {
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => create_safely(&self.root, &ignore, "*\n", None)?,
            Ok(meta) if meta.is_file() && !meta.file_type().is_symlink() => write_safely(&self.root, &ignore, "*\n", None, None)?,
            _ => return Err("A file is a link out of the project folder, so nothing was written.".to_string().into()),
        }
        let mut files = Vec::new();
        for planned in planned {
            if let Some(before) = &planned.before {
                // Changed by someone else since it was checked: the edits were made for the text it had.
                let meta = fs::symlink_metadata(&planned.full).ok().filter(|m| m.is_file() && !m.file_type().is_symlink());
                let copied = if meta.is_none() || fs::read_to_string(&planned.full).ok().as_deref() != Some(before.as_str()) {
                    Err(CHANGED_SINCE.to_string())
                } else {
                    let mode = meta.as_ref().and_then(mode_of);
                    let rel = safe_relative(&planned.path).ok_or_else(cant);
                    rel.and_then(|rel| create_safely(&self.root, &undo_dir.join(rel), before, mode))
                };
                if let Err(why) = copied {
                    let _ = fs::remove_dir_all(&undo_dir);
                    return Err(why.into());
                }
            }
            files.push(AppliedFile { path: planned.path, before: planned.before, after: planned.after });
        }
        for (i, file) in files.iter().enumerate() {
            let full = self.root.join(writable_relative(&file.path).ok_or_else(cant)?);
            // Checked again just before it is written: its real place, whatever names it now.
            let written = self.resolved(&full, true).and_then(|_| match &file.before {
                Some(before) => write_safely(&self.root, &full, &file.after, Some(before), None),
                None => create_safely(&self.root, &full, &file.after, None),
            });
            if let Err(why) = written {
                // All or none: what was written before this one goes back as it was.
                let not_back: Vec<AppliedFile> = files[..i].iter().filter(|done| put_back(done).is_err()).cloned().collect();
                if not_back.is_empty() {
                    let _ = fs::remove_dir_all(&undo_dir);
                    return Err(why.into());
                }
                // Still changed: named (with their copies, or as new files to remove), and their Undo stays.
                let why = not_put_back(&not_back.iter().collect::<Vec<_>>(), &snapshot);
                return Err(NotApplied { why, left: Some(Applied { id: id.to_string(), snapshot, files: not_back }) });
            }
        }
        Ok(Applied { id: id.to_string(), snapshot, files })
    }

    /// One file put back as it was before an Apply, only while it holds exactly what the Apply wrote: its text before
    /// (with its permissions), or a new file removed.
    fn put_back(&self, file: &AppliedFile) -> Result<(), String> {
        let full = self.root.join(writable_relative(&file.path).ok_or("The project folder can't be written.")?);
        match &file.before {
            Some(before) => write_safely(&self.root, &full, before, Some(&file.after), None),
            None => {
                if fs::read_to_string(&full).ok().as_deref() != Some(file.after.as_str()) {
                    return Err(UNDO_CHANGED.to_string());
                }
                remove_safely(&self.root, &full)
            }
        }
    }

    /// Puts the files back as they were before `applied` (its undo copy; new files removed). A file that changed
    /// since (neither as Apply wrote it nor as it was), or became a link: nothing is touched. A file already back is
    /// left as it is, so an Undo that stopped part-way can be pressed again. One that can't be written is skipped and
    /// the rest go on; then the undo copy stays and the person is told which files and where the copies are. Else the
    /// undo copy is removed.
    pub fn undo(&self, applied: &Applied) -> Result<(), String> {
        let mut pending = Vec::new();
        for file in &applied.files {
            let full = self.root.join(writable_relative(&file.path).ok_or("The project folder can't be written.")?);
            let is_link = fs::symlink_metadata(&full).is_ok_and(|m| m.file_type().is_symlink());
            let parent_ok = full.parent().is_some_and(|p| existing_dir(&self.root, p).is_ok());
            if is_link || !parent_ok || self.resolved(&full, true).is_err() {
                return Err(UNDO_CHANGED.to_string());
            }
            let now = fs::read_to_string(&full).ok();
            if now.as_deref() == Some(file.after.as_str()) {
                pending.push(file);
            } else if now.as_deref() != file.before.as_deref() {
                return Err(UNDO_CHANGED.to_string());
            }
        }
        let failed: Vec<&AppliedFile> = pending.into_iter().filter(|file| self.put_back(file).is_err()).collect();
        if !failed.is_empty() {
            return Err(not_put_back(&failed, &applied.snapshot));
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
/// Undo's line when a file is neither as Apply wrote it nor as it was.
pub const UNDO_CHANGED: &str = "A file has changed since, so nothing was undone.";
/// A file marked read-only, or one this person may not write: never replaced.
pub const READ_ONLY: &str = "A file is read-only, so nothing was written.";
/// A file larger than [`MAX_FILE_BYTES`], now or after the change.
pub const TOO_LARGE: &str = "A file is too large to change here, so nothing was written.";
/// A path whose real place is a left-out folder, a folder tools run code from, or a secret's file.
pub const NOT_WRITTEN_THERE: &str = "A file is in a folder Apply never writes to, so nothing was written.";
/// Files an Apply or an Undo couldn't put back: their copies stay in the undo folder.
pub const NOT_PUT_BACK: &str = "Some files couldn't be put back: :files. Their copies are in :folder.";
/// New files an Apply or an Undo couldn't remove: they have no copy, so the person removes them.
pub const NOT_REMOVED: &str = "Some new files couldn't be removed: :files. Remove these if you don't want them.";
/// How an undo copy's folder name starts (UTC).
const SNAPSHOT_TIME: &str = "%Y%m%d-%H%M%S";

/// What is said about files an Apply or an Undo couldn't put back, in the window's language: [`NOT_PUT_BACK`] for the
/// ones that had a copy (in that undo copy), [`NOT_REMOVED`] for the new ones, which have none.
fn not_put_back(files: &[&AppliedFile], snapshot: &str) -> String {
    let folder = format!("{UNDO_ROOT}/undo/{snapshot}");
    let named = |new: bool| files.iter().filter(|f| f.before.is_none() == new).map(|f| f.path.as_str()).collect::<Vec<_>>().join(", ");
    let (copied, new) = (named(false), named(true));
    let mut said = Vec::new();
    if !copied.is_empty() {
        said.push(crate::words::tr_with(NOT_PUT_BACK, &[("files", &copied), ("folder", &folder)]));
    }
    if !new.is_empty() {
        said.push(crate::words::tr_with(NOT_REMOVED, &[("files", &new)]));
    }
    said.join(" ")
}

/// Why an Apply wrote nothing; or, when it stopped part-way and some files it wrote couldn't be put back, those files
/// (`left`, with the undo copy that holds what they replaced): their Undo can be pressed again.
#[derive(Debug, PartialEq, Eq)]
pub struct NotApplied {
    pub why: String,
    pub left: Option<Applied>,
}

impl From<String> for NotApplied {
    fn from(why: String) -> Self {
        NotApplied { why, left: None }
    }
}

/// What is said: the reason (the paths of what it left are in it, never the code).
impl std::fmt::Display for NotApplied {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.why)
    }
}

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
/// and the kept lines between changes as one gap. Never cut: Apply writes every line, so every line is there to show
/// (the panel shows a long one's first rows, then how many more, with Show all, and Apply waits for it).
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
        // Named by the time, a random part and the answer: two Applies never share one.
        let (time, rest) = applied.snapshot.split_at(15);
        let random = &rest[1..9];
        assert!(time.as_bytes()[8] == b'-' && time.chars().filter(char::is_ascii_digit).count() == 14, "{}", applied.snapshot);
        assert!(random.chars().all(|c| c.is_ascii_hexdigit()) && &rest[9..] == "-sh-4", "{}", applied.snapshot);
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
            // Windows' console devices, ports 0 (reserved too) and the ports it reads in superscript digits.
            "CONIN$", "conout$.txt", "COM0.php", "app/lpt0/x.js", "COM\u{b9}", "lpt\u{b3}.log", "com\u{b2}/x.js",
        ] {
            assert_eq!(safe_relative(bad), None, "{bad:?}");
        }
        assert!(safe_relative("app/console.php").is_some(), "a name that only starts like a device is fine");
        assert!(safe_relative("src/com10.ts").is_some());
    }

    #[test]
    fn aliases_of_left_out_folders_folders_tools_run_and_secrets_are_refused_like_the_names_they_reach() {
        // ~ anywhere (a home folder, or a Windows short name), the long s and other case-fold aliases, and format
        // characters that would show a path as another one.
        for bad in [
            "~/x.php", "app/~/x.php", "VSCODE~1/tasks.json", "GITHUB~1/workflows/ci.yml", "GIT~1/hooks/pre-commit", "NODE_M~1/x.js", "x~.php",
            "node_module\u{17f}/left-pad/index.js", "vendor/../x.php", "app/\u{202e}php.x", "app/a\u{200b}.php", "\u{2066}routes/web.php", "a\u{feff}.php",
        ] {
            assert_eq!(writable_relative(bad), None, "{bad:?}");
        }
        assert!(left_out_dir("node_module\u{17f}") && left_out_dir("NODE_MODULES") && left_out_dir("Pods"));
        assert!(RUN_CODE_DIRS.contains(&comparable(".VSCODE").as_str()) && RUN_CODE_DIRS.contains(&comparable(".Git. ").as_str()));
        // Secrets, whatever their case: the new ones too.
        for secret in [
            ".ENV", "AuthKey_AB12.p8", "release.ASC", "backup.gpg", ".htpasswd", ".git-credentials", "credentials", "config/secrets.yml", "secrets.JSON",
            "secrets.yaml",
        ] {
            assert!(safe_relative(secret).is_none(), "{secret}");
            assert!(is_secret(secret.rsplit('/').next().unwrap()), "{secret}");
        }
        assert!(!is_secret("secrets_test.php") && !is_secret("credentials_controller.rb") && !is_secret("README.asciidoc"));
    }

    #[test]
    fn the_disk_s_own_names_are_checked_for_new_and_existing_files_and_for_the_second_click() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        fs::create_dir_all(root.join("Tools/Bin")).unwrap();
        fs::write(root.join("Tools/Bin/deploy.php"), "<?php\n").unwrap();
        // A folder named like a secret, anywhere on the way: never written, new file or existing.
        fs::create_dir_all(root.join("credentials")).unwrap();
        fs::write(root.join("credentials/notes.md"), "x\n").unwrap();
        let new_there = Edit { path: "credentials/more.md".into(), find: String::new(), replace: "y".into() };
        let change_there = Edit { path: "credentials/notes.md".into(), find: "x".into(), replace: "z".into() };
        assert_eq!(folder.preview(&[new_there]).unwrap_err(), NOT_WRITTEN_THERE);
        assert_eq!(folder.preview(&[change_there]).unwrap_err(), NOT_WRITTEN_THERE);
        assert_eq!(fs::read_to_string(root.join("credentials/notes.md")).unwrap(), "x\n");
        // A case-blind disk reads a name in another case as the one it holds: the real name comes back, and the second
        // click is asked by it (`Bin` is a tool's folder whatever its case).
        let case_blind = fs::symlink_metadata(root.join("TOOLS")).is_ok();
        if case_blind {
            let real = folder.root().to_path_buf();
            assert_eq!(folder.resolved(&real.join("tools/bin/deploy.php"), true).unwrap(), "Tools/Bin/deploy.php");
            assert_eq!(folder.resolved(&real.join("tools/bin/new/x.php"), true).unwrap(), "Tools/Bin/new/x.php", "the rest as written");
            assert!(folder.resolved(&real.join("NODE_MODULES/left-pad/index.js"), false).is_err(), "node_modules on the disk");
        }
        let edit = Edit { path: "tools/bin/deploy.php".into(), find: "<?php".into(), replace: "<?php // x".into() };
        assert!(folder.edits_need_confirm(std::slice::from_ref(&edit)));
        let plain = Edit { path: "app/Http/Controllers/UserController.php".into(), find: "index".into(), replace: "list".into() };
        assert!(!folder.edits_need_confirm(&[plain]));
    }

    #[cfg(unix)]
    #[test]
    fn apply_and_undo_keep_each_file_s_permissions() {
        use std::os::unix::fs::PermissionsExt;
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let mode = |p: &Path| fs::metadata(p).unwrap().permissions().mode() & 0o7777;
        fs::write(root.join("artisan"), "#!/usr/bin/env php\n<?php\nrequire 'vendor/autoload.php';\n").unwrap();
        fs::set_permissions(root.join("artisan"), fs::Permissions::from_mode(0o755)).unwrap();
        fs::create_dir_all(root.join("scripts")).unwrap();
        fs::write(root.join("scripts/deploy.sh"), "#!/bin/sh\necho deploy\n").unwrap();
        fs::set_permissions(root.join("scripts/deploy.sh"), fs::Permissions::from_mode(0o750)).unwrap();
        fs::set_permissions(root.join("README.md"), fs::Permissions::from_mode(0o600)).unwrap();
        let edits = [
            Edit { path: "artisan".into(), find: "require".into(), replace: "require_once".into() },
            Edit { path: "scripts/deploy.sh".into(), find: "echo deploy".into(), replace: "echo deploying".into() },
            Edit { path: "README.md".into(), find: "# Acme API".into(), replace: "# Acme".into() },
        ];
        let applied = folder.apply(&edits, "sh-m").unwrap();
        assert_eq!((mode(&root.join("artisan")), mode(&root.join("scripts/deploy.sh")), mode(&root.join("README.md"))), (0o755, 0o750, 0o600));
        let copy = root.join(".echoledger/undo").join(&applied.snapshot);
        assert_eq!((mode(&copy.join("artisan")), mode(&copy.join("scripts/deploy.sh"))), (0o755, 0o750), "the undo copies keep them too");
        folder.undo(&applied).unwrap();
        assert!(fs::read_to_string(root.join("artisan")).unwrap().contains("require 'vendor"));
        assert_eq!((mode(&root.join("artisan")), mode(&root.join("scripts/deploy.sh")), mode(&root.join("README.md"))), (0o755, 0o750, 0o600));
    }

    #[cfg(unix)]
    #[test]
    fn an_undo_that_stops_part_way_keeps_its_copy_says_which_files_and_can_be_pressed_again() {
        use std::os::unix::fs::PermissionsExt;
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() },
            Edit { path: "app/Http/Controllers/UserController.php".into(), find: "dashboard".into(), replace: "home".into() },
            Edit { path: "app/Http/Controllers/HomeController.php".into(), find: String::new(), replace: "<?php\n".into() },
        ];
        let before = fs::read_to_string(root.join("app/Http/Controllers/UserController.php")).unwrap();
        let applied = folder.apply(&edits, "sh-u").unwrap();
        // The controllers' folder can't be written now: routes goes back, the controller can't, and the copy stays.
        let locked = root.join("app/Http/Controllers");
        fs::set_permissions(&locked, fs::Permissions::from_mode(0o555)).unwrap();
        let said = folder.undo(&applied).unwrap_err();
        fs::set_permissions(&locked, fs::Permissions::from_mode(0o755)).unwrap();
        // The changed file with its copy, the new one to remove (it has no copy).
        let copy = format!(".echoledger/undo/{}", applied.snapshot);
        assert_eq!(
            said,
            format!("Some files couldn't be put back: app/Http/Controllers/UserController.php. Their copies are in {copy}. Some new files couldn't be removed: app/Http/Controllers/HomeController.php. Remove these if you don't want them.")
        );
        assert!(root.join(&copy).join("app/Http/Controllers/UserController.php").exists(), "the copy stays");
        assert!(fs::read_to_string(root.join("routes/web.php")).unwrap().contains("Route::get"), "the rest went on");
        // Pressed again: the file already back is left, the other goes back, and the copy goes.
        folder.undo(&applied).unwrap();
        assert_eq!(fs::read_to_string(root.join("app/Http/Controllers/UserController.php")).unwrap(), before);
        assert!(!root.join("app/Http/Controllers/HomeController.php").exists());
        assert!(!root.join(&copy).exists());
    }

    #[cfg(unix)]
    #[test]
    fn an_apply_that_can_t_write_one_file_puts_the_others_back_and_drops_its_copy() {
        use std::os::unix::fs::PermissionsExt;
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let routes = fs::read_to_string(root.join("routes/web.php")).unwrap();
        fs::create_dir_all(root.join("app/Locked")).unwrap();
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() },
            Edit { path: "app/Locked/New.php".into(), find: String::new(), replace: "<?php\n".into() },
        ];
        let planned = folder.planned(&edits).unwrap();
        fs::set_permissions(root.join("app/Locked"), fs::Permissions::from_mode(0o555)).unwrap();
        let written = folder.write_planned(planned, "sh-r");
        fs::set_permissions(root.join("app/Locked"), fs::Permissions::from_mode(0o755)).unwrap();
        assert!(written.is_err());
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), routes, "put back");
        let undo = root.join(".echoledger/undo");
        assert_eq!(fs::read_dir(&undo).map(|d| d.count()).unwrap_or(0), 0, "every file back: no copy left");
    }

    #[test]
    fn an_apply_whose_put_back_fails_keeps_what_it_left_for_undo_and_names_new_files_to_remove() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let routes = fs::read_to_string(root.join("routes/web.php")).unwrap();
        let edits = [
            Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() },
            Edit { path: "app/Fresh.php".into(), find: String::new(), replace: "<?php\n".into() },
            Edit { path: "app/Taken.php".into(), find: String::new(), replace: "<?php\n".into() },
        ];
        let planned = folder.planned(&edits).unwrap();
        // Someone else makes the third file meanwhile, so it can't be written; and neither of the first two goes back.
        fs::write(root.join("app/Taken.php"), "theirs").unwrap();
        let refused = folder.write_planned_with(planned, "sh-p", |_| Err("The project folder can't be written.".to_string())).unwrap_err();
        let left = refused.left.clone().expect("what it left comes back, for its Undo");
        assert_eq!((left.id.as_str(), left.written()), ("sh-p", vec!["routes/web.php".to_string(), "app/Fresh.php".to_string()]));
        // The changed file with its copy; the new one named to remove, never promised a copy.
        let copy = format!("{UNDO_ROOT}/undo/{}", left.snapshot);
        assert_eq!(
            refused.why,
            format!("Some files couldn't be put back: routes/web.php. Their copies are in {copy}. Some new files couldn't be removed: app/Fresh.php. Remove these if you don't want them.")
        );
        assert!(root.join(&copy).join("routes/web.php").exists(), "the copy stays");
        assert!(!root.join(&copy).join("app/Fresh.php").exists(), "a new file has no copy");
        // Its Undo, pressed: both back, the copy gone, the other person's file untouched.
        folder.undo(&left).unwrap();
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), routes);
        assert!(!root.join("app/Fresh.php").exists());
        assert!(!root.join(&copy).exists());
        assert_eq!(fs::read_to_string(root.join("app/Taken.php")).unwrap(), "theirs");
        // Every file put back: nothing left, and the copy goes.
        let late = Edit { path: "app/Late.php".into(), find: String::new(), replace: "<?php\n".into() };
        let planned = folder.planned(&[edits[0].clone(), late]).unwrap();
        fs::write(root.join("app/Late.php"), "theirs").unwrap();
        let refused = folder.write_planned(planned, "sh-q").unwrap_err();
        assert_eq!(refused.left, None);
        assert!(refused.why.contains("already exists"), "{}", refused.why);
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), routes);
        assert_eq!(fs::read_dir(root.join(".echoledger/undo")).unwrap().count(), 0);
    }

    #[test]
    fn a_read_only_file_is_never_replaced() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let routes = root.join("routes/web.php");
        let before = fs::read_to_string(&routes).unwrap();
        let writable = fs::metadata(&routes).unwrap().permissions();
        let mut read_only = writable.clone();
        read_only.set_readonly(true);
        fs::set_permissions(&routes, read_only).unwrap();
        let edit = Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "Route::post".into() };
        let refused = folder.apply(std::slice::from_ref(&edit), "sh-ro");
        let shown = folder.preview(std::slice::from_ref(&edit)).map(|s| s.hash).unwrap();
        let refused_shown = folder.apply_shown(std::slice::from_ref(&edit), "sh-ro2", &shown);
        fs::set_permissions(&routes, writable).unwrap();
        assert_eq!(refused.unwrap_err().why, READ_ONLY);
        assert_eq!(refused_shown.unwrap_err().why, READ_ONLY);
        assert_eq!(fs::read_to_string(&routes).unwrap(), before);
        let undo = root.join(".echoledger/undo");
        assert_eq!(fs::read_dir(&undo).map(|d| d.count()).unwrap_or(0), 0, "no copy left");
        // Writable again: applied.
        folder.apply(&[edit], "sh-rw").unwrap();
        assert!(fs::read_to_string(&routes).unwrap().contains("Route::post"));
    }

    /// The short name the disk gives `path`'s last part (Windows `GetShortPathNameW`), when it has one.
    #[cfg(windows)]
    fn short_name(path: &Path) -> Option<String> {
        use std::os::windows::ffi::OsStrExt;
        use windows::Win32::Storage::FileSystem::GetShortPathNameW;
        use windows::core::PCWSTR;
        let long: Vec<u16> = path.as_os_str().encode_wide().chain(Some(0)).collect();
        let mut buf = vec![0u16; 32_768];
        // SAFETY: `long` is NUL-terminated and lives for the call; the call writes at most `buf.len()` units.
        let n = unsafe { GetShortPathNameW(PCWSTR(long.as_ptr()), Some(&mut buf)) } as usize;
        if n == 0 || n >= buf.len() {
            return None;
        }
        let short = PathBuf::from(String::from_utf16_lossy(&buf[..n]));
        let name = short.file_name()?.to_string_lossy().to_string();
        (Some(name.as_str()) != path.file_name().and_then(|n| n.to_str())).then_some(name)
    }

    /// A junction at `link` to the folder `target` (Windows `mklink /J`).
    #[cfg(windows)]
    fn junction(link: &Path, target: &Path) {
        let made = std::process::Command::new("cmd").args(["/C", "mklink", "/J"]).arg(link).arg(target).output().unwrap();
        assert!(made.status.success(), "{}", String::from_utf8_lossy(&made.stderr));
    }

    #[cfg(windows)]
    #[test]
    fn a_short_name_for_a_folder_tools_run_code_from_is_refused() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        fs::create_dir_all(root.join(".vscode")).unwrap();
        fs::write(root.join(".vscode/settings.json"), "{}\n").unwrap();
        // A short name set by hand has no ~ in it: only the disk's own name for it says it is .vscode. Where the disk
        // can't set one, the one it made is checked.
        let _ = std::process::Command::new("fsutil").args(["file", "setshortname"]).arg(root.join(".vscode")).arg("VSC").output();
        let Some(short) = short_name(&root.join(".vscode")) else {
            eprintln!("this disk keeps no short names: nothing to check");
            return;
        };
        let change = Edit { path: format!("{short}/settings.json"), find: "{}".into(), replace: "{\"x\": 1}".into() };
        let new = Edit { path: format!("{short}/tasks.json"), find: String::new(), replace: "{}".into() };
        for (edit, name) in [(change, "settings.json"), (new, "tasks.json")] {
            assert!(folder.preview(std::slice::from_ref(&edit)).is_err(), "{}", edit.path);
            assert!(folder.apply(std::slice::from_ref(&edit), "sh-s").is_err(), "{}", edit.path);
            // Below the path's own check: the disk's name for it is .vscode.
            assert_eq!(folder.resolved(&folder.root.join(&short).join(name), true), Err(NOT_WRITTEN_THERE.to_string()), "{}", edit.path);
        }
        assert_eq!(fs::read_to_string(root.join(".vscode/settings.json")).unwrap(), "{}\n");
        assert!(!root.join(".vscode/tasks.json").exists());
    }

    #[cfg(windows)]
    #[test]
    fn a_file_is_made_inside_the_folder_s_handle_never_where_its_path_points_now() {
        let dir = tempfile::tempdir().unwrap();
        let root = fs::canonicalize(dir.path()).unwrap();
        let folder = root.join("routes");
        fs::create_dir(&folder).unwrap();
        let handle = checked_dir(&root, &folder).unwrap();
        // The folder's path names another folder now: the file goes into the one the handle opened.
        fs::rename(&folder, root.join("moved")).unwrap();
        fs::create_dir(&folder).unwrap();
        drop(create_in_dir(&handle, std::ffi::OsStr::new("web.php")).unwrap());
        assert!(root.join("moved/web.php").is_file());
        assert!(!folder.join("web.php").exists(), "never by the path");
        // A name that exists is refused as one, never opened; a name with a folder in it is refused.
        assert_eq!(create_in_dir(&handle, std::ffi::OsStr::new("web.php")).err(), Some(true));
        assert_eq!(create_in_dir(&handle, std::ffi::OsStr::new("WEB.PHP")).err(), Some(true), "names match whatever their case");
        assert_eq!(create_in_dir(&handle, std::ffi::OsStr::new("..\\web.php")).err(), Some(false));
        assert_eq!(create_in_dir(&handle, std::ffi::OsStr::new("")).err(), Some(false));
        // A stream, `.` or `..`, a name Windows trims or a device: refused, never asked of the system; nothing is made.
        let before: Vec<_> = fs::read_dir(root.join("moved")).unwrap().flatten().map(|e| e.file_name()).collect();
        for bad in ["web.php:hidden", "web.php::$DATA", ".", "..", "web.php.", "web.php ", "NUL", "nul.txt", "CON", "aux .log", "COM1", "lpt9.txt", "COM\u{b9}", "CONIN$"] {
            assert_eq!(create_in_dir(&handle, std::ffi::OsStr::new(bad)).err(), Some(false), "{bad}");
        }
        assert_eq!(fs::read_dir(root.join("moved")).unwrap().flatten().map(|e| e.file_name()).collect::<Vec<_>>(), before);
        // Renaming into the handle: the same names refused, the file left where and as it was.
        let temp = create_in_dir(&handle, std::ffi::OsStr::new(".echoledger-t.tmp")).unwrap();
        for bad in ["web.php:hidden", ".", "..", "web.php.", "web.php ", "NUL", "con.php", "LPT1"] {
            assert!(!rename_by_handle(&temp, &handle, std::ffi::OsStr::new(bad)), "{bad}");
        }
        assert!(root.join("moved/.echoledger-t.tmp").is_file());
        assert!(rename_by_handle(&temp, &handle, std::ffi::OsStr::new("api.php")));
        assert!(root.join("moved/api.php").is_file() && !root.join("moved/.echoledger-t.tmp").exists());
    }

    #[test]
    fn a_plain_windows_name_is_never_a_stream_a_device_a_trimmed_name_or_dots() {
        for good in ["web.php", ".echoledger-1f3a.tmp", ".vscode", "Console.php", "nullable.ts", "COM10", "lpt.txt", "con-fig.json", "a b.txt", "اردو.md"] {
            assert!(windows_plain_name(good), "{good}");
        }
        for bad in [
            "", ".", "..", "web.php.", "web.php ", "web.php:x", "web.php::$DATA", "a<b", "a>b", "a\"b", "a|b", "a?b", "a*b", "a/b", "a\\b", "a\u{1}b",
            "CON", "con", "PRN", "AUX", "NUL", "nul.txt", "NUL.tar.gz", "nul .txt", "COM1", "com9.log", "LPT1", "lpt9", "COM0.php", "lpt0", "COM\u{b9}", "LPT\u{b3}.x", "CONIN$", "conout$.txt",
        ] {
            assert!(!windows_plain_name(bad), "{bad:?}");
        }
    }

    #[test]
    fn folders_are_made_and_opened_inside_the_one_before_never_by_a_path() {
        let code = include_str!("project.rs");
        let walk = &code[code.find("#[cfg(any(target_os = \"macos\", windows))]\nfn walk_dir(").unwrap()..];
        let walk = &walk[..walk.find("\n}\n").unwrap()];
        assert!(walk.contains("let mut at = checked_dir(root, root)?;") && walk.contains("dir_in(&at, name, create)"), "{walk}");
        assert!(!walk.contains("create_dir(") && !walk.contains("symlink_metadata(") && !walk.contains("canonicalize("), "never by a path: {walk}");
        let mac = &code[code.find("#[cfg(target_os = \"macos\")]\nfn dir_in(").unwrap()..];
        let mac = &mac[..mac.find("\n}\n").unwrap()];
        assert!(mac.contains("libc::mkdirat(dir.as_raw_fd()") && mac.contains("libc::O_DIRECTORY | libc::O_NOFOLLOW"), "{mac}");
        let win = &code[code.find("#[cfg(windows)]\nfn dir_in(").unwrap()..];
        let win = &win[..win.find("\n}\n").unwrap()];
        assert!(win.contains("nt_create_in(dir, name") && win.contains("FILE_OPEN_IF") && win.contains("FILE_DIRECTORY_FILE") && win.contains("names_another_place(&opened)"), "{win}");
        let nt = &code[code.find("fn nt_create_in(").unwrap()..];
        assert!(nt[..nt.find("\n}\n").unwrap()].contains("FILE_OPEN_REPARSE_POINT"), "a link at the end is opened itself");
    }

    #[cfg(any(target_os = "macos", windows))]
    #[test]
    fn a_folder_is_made_inside_the_handle_of_the_one_before_and_a_link_on_the_way_makes_nothing_outside() {
        let dir = tempfile::tempdir().unwrap();
        let root = fs::canonicalize(dir.path()).unwrap().join("acme-api");
        let outside = fs::canonicalize(dir.path()).unwrap().join("outside");
        fs::create_dir_all(root.join("app")).unwrap();
        fs::create_dir_all(&outside).unwrap();
        fs::write(root.join("app/web.php"), "Route::get").unwrap();
        // Made one folder at a time, each inside the one before.
        ensure_dir(&root, &root.join("app/Http/Controllers/Admin")).unwrap();
        assert!(root.join("app/Http/Controllers/Admin").is_dir());
        existing_dir(&root, &root.join("app/Http/Controllers")).unwrap();
        assert!(existing_dir(&root, &root.join("app/Missing")).is_err() && !root.join("app/Missing").exists(), "never made when only checked");
        // A file in a folder's place: refused, nothing made under it.
        assert_eq!(ensure_dir(&root, &root.join("app/web.php/deeper")), Err("The project folder can't be written.".to_string()));
        // A link (a junction on Windows) on the way: refused, and nothing, an empty folder included, made outside.
        #[cfg(unix)]
        std::os::unix::fs::symlink(&outside, root.join("app/Linked")).unwrap();
        #[cfg(windows)]
        junction(&root.join("app").join("Linked"), &outside);
        assert_eq!(ensure_dir(&root, &root.join("app/Linked/New/Deeper")), Err("A file is a link out of the project folder, so nothing was written.".to_string()));
        assert_eq!(existing_dir(&root, &root.join("app/Linked")), Err("A file is a link out of the project folder, so nothing was written.".to_string()));
        assert_eq!(fs::read_dir(&outside).unwrap().count(), 0, "nothing made outside");
        // A folder opened inside one opened before stays the one it was when its path is swapped meanwhile.
        let app = checked_dir(&root, &root.join("app")).unwrap();
        fs::rename(root.join("app"), root.join("moved")).unwrap();
        fs::create_dir(root.join("app")).unwrap();
        let made = dir_in(&app, std::ffi::OsStr::new("Kept"), true).unwrap();
        assert!(real_place(&made).unwrap().ends_with("moved/Kept") || real_place(&made).unwrap().ends_with("moved\\Kept"));
        assert!(root.join("moved/Kept").is_dir() && !root.join("app/Kept").exists(), "never by the path");
    }

    #[test]
    fn on_windows_temporary_and_new_files_are_made_inside_the_checked_folder_s_handle() {
        let code = include_str!("project.rs");
        let write = &code[code.find("fn write_safely(").unwrap()..code.find("fn create_safely(").unwrap()];
        let windows = &write[write.find("#[cfg(windows)]").unwrap()..write.find("#[cfg(not(any(").unwrap()];
        assert!(windows.contains("let dir = checked_dir(root, parent)?;"));
        assert!(windows.contains("create_in_dir(&dir, std::ffi::OsStr::new(&temp_name))"));
        assert!(!windows.contains("parent.join(&temp_name)") && !windows.contains("create_new(true)"), "never by a path");
        let new = &code[code.find("fn open_new_checked(").unwrap()..];
        let new = &new[new.find("#[cfg(windows)]").unwrap()..];
        let new = &new[..new.find("\n    }\n").unwrap()];
        assert!(new.contains("create_in_dir(&dir, full.file_name()") && !new.contains("create_new(true)"), "{new}");
    }

    #[cfg(windows)]
    #[test]
    fn writing_through_a_junction_as_the_parent_is_refused_and_nothing_is_written_outside() {
        let (dir, folder) = project();
        let outside = dir.path().join("outside");
        fs::create_dir_all(&outside).unwrap();
        fs::write(outside.join("web.php"), "Route::get").unwrap();
        junction(&dir.path().join("acme-api").join("linked"), &outside);
        let before = everything_under(&outside, Path::new("|"));
        let linked = folder.root.join("linked");
        assert!(write_safely(&folder.root, &linked.join("web.php"), "WRITTEN", Some("Route::get"), None).is_err());
        assert!(write_safely(&folder.root, &linked.join("web.php"), "WRITTEN", None, None).is_err());
        assert!(create_safely(&folder.root, &linked.join("New.php"), "WRITTEN", None).is_err());
        assert!(create_safely(&folder.root, &linked.join("deeper").join("New.php"), "WRITTEN", None).is_err());
        // And through Apply.
        let edits = [
            Edit { path: "linked/web.php".into(), find: "Route::get".into(), replace: "WRITTEN".into() },
            Edit { path: "linked/New.php".into(), find: String::new(), replace: "WRITTEN".into() },
        ];
        for edit in edits {
            assert!(folder.apply(&[edit], "sh-j").is_err());
        }
        assert_eq!(everything_under(&outside, Path::new("|")), before, "nothing written outside");
        assert!(fs::read_dir(&outside).unwrap().flatten().all(|e| !e.file_name().to_string_lossy().starts_with(".echoledger-")), "no temporary file left");
    }

    #[test]
    fn a_file_too_large_is_never_changed() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let big = "x".repeat(MAX_FILE_BYTES as usize + 1);
        fs::write(root.join("big.sql"), &big).unwrap();
        let edit = Edit { path: "big.sql".into(), find: "xxxx".into(), replace: "y".into() };
        assert_eq!(folder.preview(&[edit]).unwrap_err(), TOO_LARGE);
        // Or made too large by the change.
        let grow = Edit { path: "README.md".into(), find: "# Acme API".into(), replace: "z".repeat(MAX_FILE_BYTES as usize + 1) };
        assert_eq!(folder.preview(&[grow]).unwrap_err(), TOO_LARGE);
        assert_eq!(fs::read_to_string(root.join("big.sql")).unwrap().len(), big.len());
    }

    #[test]
    fn undo_copies_a_month_old_go_when_the_folder_is_connected() {
        let (dir, folder) = project();
        let root = dir.path().join("acme-api");
        let undo = root.join(".echoledger/undo");
        let old = (chrono::Utc::now() - chrono::Duration::days(31)).format(SNAPSHOT_TIME).to_string();
        let recent = (chrono::Utc::now() - chrono::Duration::days(29)).format(SNAPSHOT_TIME).to_string();
        for name in [format!("{old}-0a1b2c3d-sh-1"), format!("{recent}-0a1b2c3d-sh-2"), "notes".to_string()] {
            fs::create_dir_all(undo.join(name).join("routes")).unwrap();
        }
        fs::write(undo.join(format!("{old}-file")), "a file, not a copy").unwrap();
        assert_eq!(folder.prune_undo(30), 1);
        let left: HashSet<String> = fs::read_dir(&undo).unwrap().map(|e| e.unwrap().file_name().to_string_lossy().to_string()).collect();
        assert_eq!(left, HashSet::from([format!("{recent}-0a1b2c3d-sh-2"), "notes".to_string(), format!("{old}-file")]));
        #[cfg(unix)]
        {
            // A link named like an old copy is never followed.
            let outside = dir.path().join("outside");
            fs::create_dir_all(&outside).unwrap();
            fs::write(outside.join("keep.txt"), "keep").unwrap();
            std::os::unix::fs::symlink(&outside, undo.join(format!("{old}-0a1b2c3d-sh-3"))).unwrap();
            folder.prune_undo(30);
            assert!(outside.join("keep.txt").exists());
        }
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
        let new_err = folder.apply(&[as_new], "sh-1").unwrap_err().why;
        let change_err = folder.apply(&[changed], "sh-2").unwrap_err().why;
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
        assert!(folder.write_planned(planned, "sh-3").unwrap_err().why.contains("already exists"));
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
        assert_eq!(folder.apply_shown(&edits, "sh-1", &shown.hash).unwrap_err().why, CHANGED_SINCE);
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
        assert!(folder.write_planned(planned, "sh-1").unwrap_err().why.contains("changed since"));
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
    fn a_long_change_comes_whole_never_counted_as_unchanged_and_a_huge_change_still_shows() {
        // Apply writes every line, so every line comes to the panel: none of a new file's lines is ever a gap.
        let long: String = (1..=1000).map(|n| format!("{n}\n")).collect();
        let new = FileChange::of("big.sql".into(), None, &long);
        assert_eq!((new.new, new.added, new.lines.len()), (true, 1000, 1000));
        assert!(new.lines.iter().all(|l| matches!(l, DiffLine::Added { .. })));
        assert_eq!(new.lines.last(), Some(&DiffLine::Added { line: 1000, text: "1000".into() }));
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
            assert!(folder.apply(&[edit], "sh-1").unwrap_err().why.contains("link out of the project folder"));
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
        assert_eq!(folder.apply(&[good.clone(), stale], "sh-1").unwrap_err().why, "A file has changed since, so nothing was written.");
        assert!(fs::read_to_string(&controller).unwrap().contains("return view('dashboard');"), "nothing written when one edit can't be");
        let new_file = Edit { path: "app/Policies/TeamPolicy.php".into(), find: String::new(), replace: "<?php\n".into() };
        let applied = folder.apply(&[good, new_file], "sh-2").unwrap();
        assert_eq!(applied.written(), ["app/Http/Controllers/UserController.php", "app/Policies/TeamPolicy.php"]);
        assert!(fs::read_to_string(&controller).unwrap().contains("['team' => 1]"));
        assert_eq!(fs::read_to_string(dir.path().join("acme-api/app/Policies/TeamPolicy.php")).unwrap(), "<?php\n");
        let again = Edit { path: "app/Policies/TeamPolicy.php".into(), find: String::new(), replace: "x".into() };
        assert!(folder.apply(&[again], "sh-3").unwrap_err().why.contains("already exists"));
        assert!(fs::read_dir(controller.parent().unwrap()).unwrap().flatten().all(|e| !e.file_name().to_string_lossy().starts_with(".echoledger-")), "no temporary file left");
    }

    #[test]
    fn apply_refuses_text_found_twice_secrets_and_paths_outside() {
        let (dir, folder) = project();
        fs::write(dir.path().join("acme-api/README.md"), "a\na\n").unwrap();
        let twice = Edit { path: "README.md".into(), find: "a".into(), replace: "b".into() };
        assert!(folder.apply(&[twice], "sh-1").unwrap_err().why.contains("more than once"));
        for path in [".env", "../outside.txt", "/etc/hosts"] {
            let edit = Edit { path: path.into(), find: String::new(), replace: "x".into() };
            assert!(folder.apply(&[edit], "sh-1").unwrap_err().why.contains("outside the project folder"), "{path}");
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

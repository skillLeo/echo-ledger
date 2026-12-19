//! Screen help's "Connect project folder": read-only access to one folder the person picked, so answers about their
//! own or a client's codebase use the right files. The folder is listed once ([`Folder::index`]: a file tree without
//! dependency, build and version-control folders, binaries or secrets), searched by path and by content
//! ([`Folder::search`]), and each question takes the few files that matter ([`Folder::context`]). Nothing is written
//! here except by [`Folder::apply`], which only the person's Apply calls: every edit is checked first (inside the
//! folder, no link out of it, the text to replace found exactly once), then all of them are written, or none.
//!
//! Secrets never leave the computer: `.env` files, keys and certificates are never listed, searched or sent.

use std::collections::HashSet;
use std::fs;
use std::path::{Component, Path, PathBuf};

use serde::Serialize;

use super::protocol::Edit;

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

fn left_out_dir(name: &str) -> bool {
    LEFT_OUT_DIRS.contains(&name)
}

/// A path the relay named, made safe to join to the folder (pure): relative, `/` or `\` between parts, no `..`, no
/// drive or root, nothing empty, no part in a left-out folder and no secret's name. `None` otherwise.
pub fn safe_relative(path: &str) -> Option<PathBuf> {
    let parts: Vec<&str> = path.split(['/', '\\']).filter(|p| !p.is_empty() && *p != ".").collect();
    if parts.is_empty() || path.starts_with('/') || path.starts_with('\\') || path.contains(':') {
        return None;
    }
    if parts.iter().any(|p| *p == ".." || left_out_dir(p)) || parts.last().is_some_and(|name| is_secret(name)) {
        return None;
    }
    let out: PathBuf = parts.iter().collect();
    out.components().all(|c| matches!(c, Component::Normal(_))).then_some(out)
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
        let asked = words(&format!("{question} {window_title}"));
        let mut chosen: Vec<String> = pinned.iter().filter(|p| self.files.contains(p)).cloned().collect();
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

    /// Every edit checked against the files as they are now, applied in memory in order: the new text of each file
    /// touched, or the first reason none can be written.
    fn planned(&self, edits: &[Edit]) -> Result<Vec<(PathBuf, String, bool)>, String> {
        if edits.is_empty() {
            return Err("There's nothing to apply.".into());
        }
        let mut out: Vec<(PathBuf, String, bool)> = Vec::new();
        for edit in edits {
            let rel = safe_relative(&edit.path).ok_or_else(|| "A file is outside the project folder, so nothing was written.".to_string())?;
            // No link anywhere on the way: an edit never leaves the folder.
            let mut at = self.root.clone();
            for part in rel.components() {
                at.push(part);
                if fs::symlink_metadata(&at).is_ok_and(|m| m.file_type().is_symlink()) {
                    return Err("A file is a link out of the project folder, so nothing was written.".to_string());
                }
            }
            let full = self.root.join(&rel);
            let index = match out.iter().position(|(p, _, _)| *p == full) {
                Some(i) => i,
                None => {
                    let current = match fs::read(&full) {
                        Ok(bytes) => Some(String::from_utf8(bytes).map_err(|_| "A file isn't a text file, so nothing was written.".to_string())?),
                        Err(_) => None,
                    };
                    let exists = current.is_some();
                    out.push((full.clone(), current.unwrap_or_default(), exists));
                    out.len() - 1
                }
            };
            let (_, text, exists) = &mut out[index];
            if edit.find.is_empty() {
                if *exists || !text.is_empty() {
                    return Err("A new file already exists, so nothing was written.".to_string());
                }
                text.clone_from(&edit.replace);
                continue;
            }
            if !*exists {
                return Err("A file isn't in the project folder, so nothing was written.".to_string());
            }
            // The file's own line endings: an edit written with \n still finds its text in a \r\n file.
            let (find, replace) = if text.contains("\r\n") && !edit.find.contains('\r') {
                (edit.find.replace('\n', "\r\n"), edit.replace.replace('\n', "\r\n"))
            } else {
                (edit.find.clone(), edit.replace.clone())
            };
            match text.matches(find.as_str()).count() {
                0 => return Err("A file has changed since, so nothing was written.".to_string()),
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

    /// Writes the edits, all or none: first a copy of every file it replaces into `.echoledger/undo/<id>/` (with a
    /// `.gitignore` so it is never committed), then each file through a temporary file beside it, renamed over it.
    /// What was written and what it replaced come back for [`Folder::undo`]. Nothing is ever written outside the folder.
    pub fn apply(&self, edits: &[Edit], id: &str) -> Result<Applied, String> {
        if id.is_empty() || !id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_') {
            return Err("There's nothing to apply.".into());
        }
        let planned = self.planned(edits)?;
        let cant = |_| "The project folder can't be written.".to_string();
        let undo_dir = self.root.join(UNDO_ROOT).join("undo").join(id);
        fs::create_dir_all(&undo_dir).map_err(cant)?;
        fs::write(self.root.join(UNDO_ROOT).join(".gitignore"), "*\n").map_err(cant)?;
        let mut files = Vec::new();
        for (full, after, existed) in planned {
            let rel = self.relative(&full);
            let before = if existed { Some(fs::read_to_string(&full).map_err(cant)?) } else { None };
            if let Some(before) = &before {
                let copy = undo_dir.join(safe_relative(&rel).ok_or("The project folder can't be written.")?);
                fs::create_dir_all(copy.parent().unwrap_or(&undo_dir)).map_err(cant)?;
                fs::write(copy, before).map_err(cant)?;
            }
            files.push(AppliedFile { path: rel, before, after });
        }
        for file in &files {
            write_through_temp(&self.root.join(safe_relative(&file.path).ok_or("The project folder can't be written.")?), &file.after)?;
        }
        Ok(Applied { id: id.to_string(), files })
    }

    /// Puts the files back as they were before `applied` (new files removed), unless one changed since: then nothing
    /// is touched. The undo copy is removed after.
    pub fn undo(&self, applied: &Applied) -> Result<(), String> {
        for file in &applied.files {
            let full = self.root.join(safe_relative(&file.path).ok_or("The project folder can't be written.")?);
            if fs::read_to_string(&full).ok().as_deref() != Some(file.after.as_str()) {
                return Err("A file has changed since, so nothing was undone.".to_string());
            }
        }
        for file in &applied.files {
            let full = self.root.join(safe_relative(&file.path).ok_or("The project folder can't be written.")?);
            match &file.before {
                Some(before) => write_through_temp(&full, before)?,
                None => fs::remove_file(&full).map_err(|_| "The project folder can't be written.".to_string())?,
            }
        }
        let _ = fs::remove_dir_all(self.root.join(UNDO_ROOT).join("undo").join(&applied.id));
        Ok(())
    }

    fn relative(&self, full: &Path) -> String {
        full.strip_prefix(&self.root).map(|p| p.components().map(|c| c.as_os_str().to_string_lossy()).collect::<Vec<_>>().join("/")).unwrap_or_default()
    }
}

/// What one Apply wrote, and what it replaced (none for a new file).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Applied {
    pub id: String,
    pub files: Vec<AppliedFile>,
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

/// Writes `text` to `full` through a temporary file beside it, renamed over it (creating its folders).
fn write_through_temp(full: &Path, text: &str) -> Result<(), String> {
    let parent = full.parent().ok_or("The project folder can't be written.")?;
    fs::create_dir_all(parent).map_err(|_| "The project folder can't be written.".to_string())?;
    let temp = parent.join(format!(".{}.echoledger-new", full.file_name().map(|n| n.to_string_lossy()).unwrap_or_default()));
    fs::write(&temp, text).and_then(|_| fs::rename(&temp, full)).map_err(|_| {
        let _ = fs::remove_file(&temp);
        "The project folder can't be written.".to_string()
    })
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
        assert_eq!(fs::read_to_string(root.join(".echoledger/undo/sh-4/routes/web.php")).unwrap(), routes_before, "the copy before the change");
        assert_eq!(fs::read_to_string(root.join(".echoledger/.gitignore")).unwrap(), "*\n", "never committed");
        assert!(!Folder::index(&root).unwrap().files().iter().any(|f| f.starts_with(".echoledger")), "never listed or sent");
        folder.undo(&applied).unwrap();
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), routes_before);
        assert!(!root.join("app/Chat/ChatController.php").exists());
        assert!(!root.join(".echoledger/undo/sh-4").exists());
        // Changed by the person after Apply: Undo touches nothing.
        let applied = folder.apply(&edits[..1], "sh-5").unwrap();
        fs::write(root.join("routes/web.php"), "edited by hand").unwrap();
        assert!(folder.undo(&applied).unwrap_err().contains("changed since"));
        assert_eq!(fs::read_to_string(root.join("routes/web.php")).unwrap(), "edited by hand");
        assert!(folder.apply(&edits[..1], "../x").is_err(), "an id is never a path");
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
        for bad in ["/etc/passwd", "..\\..\\x", "app/../../x", "C:\\Windows\\x", "", ".env", "config/.env.production", "node_modules/x.js", "keys/server.pem"] {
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
        assert!(fs::read_dir(controller.parent().unwrap()).unwrap().flatten().all(|e| !e.file_name().to_string_lossy().ends_with("echoledger-new")), "no temporary file left");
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

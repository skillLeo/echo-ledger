//! Get ready (V23-22, docs/API_ASSIST.md "Get ready"): the composer's bubbles in a prep's boxes (typed text, files,
//! photos, voice notes and the saved CV), Get ready itself, its corrections and the person's own answers, and the saved
//! CVs. Every limit is the server's: it comes with the prep (`limits`) and in the entitlements, and a refusal comes back
//! as its code with the server's numbers (`net::api::prep_refusal`); nothing here holds a number of its own but a guard
//! for this computer's memory.

use std::path::{Path, PathBuf};

use base64::Engine;
use tauri::{AppHandle, Manager};

use crate::error::{AppError, AppResult};
use crate::net::models::{LibraryFile, Prep, PrepItem};

/// The composer's boxes (`section`): an interview's job, CV and anything else; a client or boss call's asked, my work
/// and notes.
pub const SECTIONS: [&str; 6] = ["job", "cv", "extra", "client_asked", "my_work", "notes"];

/// The files a box takes: PDF, Word, text, Markdown, and photos (PNG, JPEG).
pub const FILE_EXTENSIONS: [&str; 7] = ["pdf", "docx", "txt", "md", "png", "jpg", "jpeg"];

/// The largest file this computer reads into memory to send, whatever the plan: the server's own limit (`file_mb`,
/// `photo_mb`) is far below it and is checked by the window first; this only keeps a wrong pick from filling memory.
pub const READ_GUARD_BYTES: u64 = 200 * 1024 * 1024;

/// The type a file is sent as, from its name (pure); none for a type a box doesn't take.
pub fn file_mime(name: &str) -> Option<&'static str> {
    let ext = Path::new(name).extension()?.to_str()?.to_ascii_lowercase();
    Some(match ext.as_str() {
        "pdf" => "application/pdf",
        "docx" => "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
        "txt" => "text/plain",
        "md" => "text/markdown",
        "png" => "image/png",
        "jpg" | "jpeg" => "image/jpeg",
        _ => return None,
    })
}

/// Whether `section` is one of the composer's boxes (pure).
pub fn section_ok(section: &str) -> bool {
    SECTIONS.contains(&section)
}

fn id(id: &str) -> AppResult<&str> {
    if super::live::valid_id(id) { Ok(id) } else { Err(AppError::msg("That Live Assist item can't be found.")) }
}

fn section(section: &str) -> AppResult<&str> {
    if section_ok(section) { Ok(section) } else { Err(AppError::msg("That box can't be found.")) }
}

/// The plan's largest file and photo in MB (`file_mb`, `photo_mb` from the prep's limits), as the window has them;
/// none when the server sent none.
#[derive(Debug, Clone, Copy, Default, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Sizes {
    pub file_mb: Option<u64>,
    pub photo_mb: Option<u64>,
}

impl Sizes {
    /// The plan's number for a file of this type (pure): a photo's own, else a file's.
    pub fn for_mime(self, mime: &str) -> Option<u64> {
        if mime.starts_with("image/") { self.photo_mb } else { self.file_mb }
    }
}

/// A file refused here before it is read: a type no box takes (`file_type_not_supported`), or larger than the plan's
/// number for its type (`file_too_large` with that number) or the memory guard.
pub fn check_file(name: &str, size: u64, sizes: Sizes) -> AppResult<&'static str> {
    let Some(mime) = file_mime(name) else {
        return Err(AppError::coded("file_type_not_supported", serde_json::json!({"text": "Add a PDF, a Word file, a photo or text."})));
    };
    let max_mb = sizes.for_mime(mime);
    let over_plan = max_mb.is_some_and(|mb| size > mb.saturating_mul(1024 * 1024));
    if over_plan || size > READ_GUARD_BYTES {
        let mut detail = serde_json::json!({"text": "This file is too large to send."});
        if let Some(mb) = max_mb {
            detail["value"] = mb.into();
        }
        return Err(AppError::coded("file_too_large", detail));
    }
    Ok(mime)
}

fn api(app: &AppHandle) -> AppResult<crate::net::api::ApiClient> {
    app.state::<crate::AppState>().api()
}

/// The prep as it is now, its bubbles' words and Get ready's result with it.
pub async fn get(app: &AppHandle, prep_id: &str) -> AppResult<Prep> {
    api(app)?.assist_prep(id(prep_id)?).await
}

/// A typed or pasted bubble.
pub async fn add_text(app: &AppHandle, prep_id: &str, box_: &str, text: &str) -> AppResult<PrepItem> {
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("Type something first."));
    }
    api(app)?.assist_prep_item_text(id(prep_id)?, section(box_)?, text).await
}

/// A file picked or dropped on a box, read from its path.
pub async fn add_file(app: &AppHandle, prep_id: &str, box_: &str, path: &Path, sizes: Sizes) -> AppResult<PrepItem> {
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_else(|| "File".into());
    let size = tokio::fs::metadata(path).await?.len();
    let mime = check_file(&name, size, sizes)?;
    let bytes = tokio::fs::read(path).await?;
    api(app)?.assist_prep_item_file(id(prep_id)?, section(box_)?, &name, mime, bytes).await
}

/// A pasted picture (or a file the window holds), as base64.
pub async fn add_data(app: &AppHandle, prep_id: &str, box_: &str, name: &str, data: &str, sizes: Sizes) -> AppResult<PrepItem> {
    let bytes = base64::engine::general_purpose::STANDARD.decode(data.trim()).map_err(|_| AppError::msg("This picture couldn't be read."))?;
    let mime = check_file(name, bytes.len() as u64, sizes)?;
    api(app)?.assist_prep_item_file(id(prep_id)?, section(box_)?, name, mime, bytes).await
}

/// The saved CV in a box (a copy of its words).
pub async fn add_saved(app: &AppHandle, prep_id: &str, box_: &str, library_file_id: &str) -> AppResult<PrepItem> {
    api(app)?.assist_prep_item_saved(id(prep_id)?, section(box_)?, id(library_file_id)?).await
}

/// What a bubble's ⋯ changes (pure): its words (`text`, a fixed transcript), its box (`section`) or its place
/// (`position`); nothing else goes to the server.
pub fn item_change(text: Option<&str>, box_: Option<&str>, position: Option<i64>) -> AppResult<serde_json::Value> {
    let mut fields = serde_json::Map::new();
    if let Some(text) = text {
        let text = text.trim();
        if text.is_empty() {
            return Err(AppError::msg("Type something first."));
        }
        fields.insert("text".into(), text.into());
    }
    if let Some(box_) = box_ {
        fields.insert("section".into(), section(box_)?.into());
    }
    if let Some(position) = position {
        fields.insert("position".into(), position.max(0).into());
    }
    if fields.is_empty() {
        return Err(AppError::msg("Nothing to change."));
    }
    Ok(serde_json::Value::Object(fields))
}

pub async fn change_item(app: &AppHandle, prep_id: &str, item: &str, fields: &serde_json::Value) -> AppResult<PrepItem> {
    api(app)?.assist_prep_item_patch(id(prep_id)?, id(item)?, fields).await
}

pub async fn delete_item(app: &AppHandle, prep_id: &str, item: &str) -> AppResult<()> {
    api(app)?.assist_prep_item_delete(id(prep_id)?, id(item)?).await
}

/// The tier Get ready is asked for (pure): one of the plan's (`light`, `standard`, `best`), else the server's default.
pub fn tier_asked(tier: Option<&str>) -> Option<&str> {
    tier.filter(|t| crate::net::models::TIERS.contains(t))
}

/// Get ready, at the tier the person chose within the plan.
pub async fn prepare(app: &AppHandle, prep_id: &str, tier: Option<&str>) -> AppResult<Prep> {
    api(app)?.assist_prep_prepare(id(prep_id)?, tier_asked(tier)).await
}

/// "Something wrong? Tell me", and the answers to its quick questions.
pub async fn correct(app: &AppHandle, prep_id: &str, text: &str) -> AppResult<Prep> {
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("Type something first."));
    }
    api(app)?.assist_prep_correct(id(prep_id)?, text).await
}

/// A prepared answer in the person's own words.
pub async fn own_answer(app: &AppHandle, prep_id: &str, n: u32, text: &str) -> AppResult<Prep> {
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("Type something first."));
    }
    api(app)?.assist_prep_answer(id(prep_id)?, n, text).await
}

/// The fields of Get ready a prep keeps (pure): how Me introduces themself, whether a client call reads its project,
/// and Keep; nothing else.
pub fn prep_fields(my_name: Option<&str>, use_project: Option<bool>, keep: Option<bool>) -> serde_json::Value {
    let mut fields = serde_json::Map::new();
    if let Some(name) = my_name {
        fields.insert("my_name".into(), name.trim().chars().take(100).collect::<String>().into());
    }
    if let Some(on) = use_project {
        fields.insert("use_project".into(), on.into());
    }
    if let Some(on) = keep {
        fields.insert("keep".into(), on.into());
    }
    serde_json::Value::Object(fields)
}

pub async fn set_fields(app: &AppHandle, prep_id: &str, fields: &serde_json::Value) -> AppResult<Prep> {
    api(app)?.assist_prep_fields(id(prep_id)?, fields).await
}

/// The saved CVs.
pub async fn library(app: &AppHandle) -> AppResult<Vec<LibraryFile>> {
    api(app)?.assist_library().await
}

/// A CV saved for next time, from its path.
pub async fn save_cv(app: &AppHandle, path: &Path, sizes: Sizes) -> AppResult<LibraryFile> {
    let name = path.file_name().map(|n| n.to_string_lossy().into_owned()).unwrap_or_else(|| "CV".into());
    let size = tokio::fs::metadata(path).await?.len();
    let mime = check_file(&name, size, sizes)?;
    let bytes = tokio::fs::read(path).await?;
    api(app)?.assist_library_add(&name, mime, bytes).await
}

pub async fn delete_saved(app: &AppHandle, library_file_id: &str) -> AppResult<()> {
    api(app)?.assist_library_delete(id(library_file_id)?).await
}

/// The composer's 📎: several files at once of the types a box takes. Empty when cancelled.
pub async fn pick(app: &AppHandle) -> Vec<PathBuf> {
    crate::files::pick_prep_files(app).await
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_box_takes_pdf_word_text_markdown_and_photos_only() {
        assert_eq!(file_mime("Job post.PDF"), Some("application/pdf"));
        assert_eq!(file_mime("cv.docx"), Some("application/vnd.openxmlformats-officedocument.wordprocessingml.document"));
        assert_eq!(file_mime("notes.md"), Some("text/markdown"));
        assert_eq!(file_mime("Screenshot.png"), Some("image/png"));
        assert_eq!(file_mime("photo.JPEG"), Some("image/jpeg"));
        for name in ["sheet.xlsx", "deck.pptx", "old.doc", "noext", "clip.mp4"] {
            assert_eq!(file_mime(name), None, "{name}");
        }
        assert!(FILE_EXTENSIONS.iter().all(|e| file_mime(&format!("a.{e}")).is_some()));
    }

    #[test]
    fn a_file_over_the_plan_s_size_is_refused_with_the_plan_s_number_before_it_is_read() {
        let mb = 1024 * 1024;
        let plan = Sizes { file_mb: Some(20), photo_mb: Some(10) };
        assert_eq!(check_file("cv.pdf", 3 * mb, plan).unwrap(), "application/pdf");
        let refused = check_file("cv.pdf", 21 * mb, plan).unwrap_err();
        assert_eq!(refused.code(), Some("file_too_large"));
        assert_eq!(serde_json::to_value(&refused).unwrap()["value"], 20, "the server's number");
        // A photo has its own number.
        let photo = check_file("shot.png", 12 * mb, plan).unwrap_err();
        assert_eq!(serde_json::to_value(&photo).unwrap()["value"], 10);
        // Another plan's numbers: the same check, its own numbers.
        let bigger = Sizes { file_mb: Some(50), photo_mb: Some(25) };
        assert!(check_file("cv.pdf", 21 * mb, bigger).is_ok() && check_file("shot.png", 12 * mb, bigger).is_ok());
        // No number known: only the memory guard, and no number said.
        assert!(check_file("cv.pdf", 150 * mb, Sizes::default()).is_ok());
        let guarded = check_file("cv.pdf", READ_GUARD_BYTES + 1, Sizes::default()).unwrap_err();
        assert_eq!(guarded.code(), Some("file_too_large"));
        assert!(serde_json::to_value(&guarded).unwrap().get("value").is_none());
        assert_eq!(check_file("deck.pptx", 1, plan).unwrap_err().code(), Some("file_type_not_supported"));
    }

    #[test]
    fn only_the_composer_s_boxes_and_a_bubble_s_own_fields_go_to_the_server() {
        for s in SECTIONS {
            assert!(section_ok(s));
        }
        assert!(!section_ok("goals") && !section_ok(""));
        assert_eq!(item_change(Some(" Notice period one month "), None, None).unwrap(), serde_json::json!({"text": "Notice period one month"}));
        assert_eq!(item_change(None, Some("extra"), Some(-3)).unwrap(), serde_json::json!({"section": "extra", "position": 0}));
        assert!(item_change(None, Some("brief"), None).is_err());
        assert!(item_change(Some("  "), None, None).is_err());
        assert!(item_change(None, None, None).is_err());
        assert_eq!(prep_fields(Some(" Ayesha "), Some(false), None), serde_json::json!({"my_name": "Ayesha", "use_project": false}));
        assert_eq!(tier_asked(Some("best")), Some("best"));
        assert_eq!(tier_asked(Some("max")), None, "never a tier the contract has not");
        assert_eq!(tier_asked(None), None);
    }
}

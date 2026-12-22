//! The Live Assist pack, the same files as the server's `resources/prompts/assist` (manifest.json, system.md and one
//! template per meeting type). A template's `{{name}}` placeholders are the context blocks in cache order, what never
//! changes first and the settings and task (`now`) last; `{{sid}}`, the session's random id in the material tags, is
//! not a block. The relay fills them as the server's renderer does (an empty block is `(none)`) and cuts the result
//! into cacheable segments at the blocks. A pack of another shape (a 1.x pack, with other blocks) is refused at load.
//!
//! The relay carries a copy of pack 2.2.0 (`pack/`), so it runs without the server; `RELAY_PACK_DIR` names another
//! folder of the same shape, and the server's own copy replaces it once the internal endpoint for it exists.

use std::collections::{BTreeMap, HashMap};
use std::path::Path;

use serde::Deserialize;

use crate::config::ConfigError;
use crate::domain::{HintLevel, LanguageHelp, MeetingType};

/// The version of the pack built into the relay (`pack/manifest.json`), named when a pack folder is refused.
pub const BUILT_IN_VERSION: &str = "2.2.0";

/// The blocks the relay fills, in the order every template must name them.
/// The blocks, in cache order (pack 2.0): what never changes first; the closed transcript blocks before the facts and
/// the summary, which change during the call; the question and a rewrite's previous answer, then the settings and
/// task (`now`) last.
pub const PLACEHOLDERS: [&str; 12] = [
    "system_rules",
    "brief",
    "prep",
    "documents",
    "project_memory",
    "transcript_blocks",
    "facts_ledger",
    "running_summary",
    "last_turns",
    "question",
    "previous_answer",
    "now",
];

/// The session's random id in a template's material tags (`<brief id="{{sid}}">`): not a block, so it stays in the
/// pieces and the builder writes the id in its place, the same everywhere in a session.
pub const SID: &str = "{{sid}}";

/// What an empty block says (the server's `PromptPack::NONE`).
pub const NONE: &str = "(none)";

const MEETINGS: [MeetingType; 5] =
    [MeetingType::Interview, MeetingType::Boss, MeetingType::ExistingClient, MeetingType::NewClient, MeetingType::General];

const BUILT_IN: [(&str, &str); 7] = [
    ("manifest.json", include_str!("../pack/manifest.json")),
    ("system.md", include_str!("../pack/system.md")),
    ("interview.md", include_str!("../pack/interview.md")),
    ("boss.md", include_str!("../pack/boss.md")),
    ("existing_client.md", include_str!("../pack/existing_client.md")),
    ("new_client.md", include_str!("../pack/new_client.md")),
    ("general.md", include_str!("../pack/general.md")),
];

#[derive(Deserialize)]
struct Manifest {
    version: String,
    #[serde(default)]
    contract: String,
    system: String,
    placeholders: Vec<String>,
    language_line_prefixes: BTreeMap<String, String>,
    skip: String,
    consent_line: String,
    templates: BTreeMap<String, TemplateEntry>,
}

#[derive(Deserialize)]
struct TemplateEntry {
    file: String,
    default_hint_level: HintLevel,
    #[serde(default)]
    reminder: Option<String>,
    #[serde(default)]
    reminder_kind: Option<String>,
}

/// One meeting type's template, cut at its placeholders: `pieces[i]` is the text before placeholder `i`, and the last
/// piece the text after the question.
#[derive(Debug, Clone)]
pub struct Template {
    pub pieces: Vec<String>,
    pub default_hint_level: HintLevel,
    /// The responsible-use line the app shows once (the consent line, or the interview reminder).
    pub reminder: String,
}

#[derive(Debug, Clone)]
pub struct Pack {
    pub version: String,
    pub contract: String,
    pub consent_line: String,
    system_rules: String,
    language_prefixes: BTreeMap<String, String>,
    templates: HashMap<MeetingType, Template>,
}

impl Pack {
    /// The copy built into the relay (pack 2.2.0, `BUILT_IN_VERSION`). Checked by the tests, so it cannot fail in a
    /// release.
    pub fn built_in() -> Self {
        let files: HashMap<&str, &str> = BUILT_IN.into_iter().collect();
        Self::from_files(|name| files.get(name).map(|text| (*text).to_owned()).ok_or_else(|| missing(name)))
            .unwrap_or_else(|error| panic!("the built-in pack is broken: {error}"))
    }

    /// A pack folder of the same shape (`RELAY_PACK_DIR`). A refusal names the folder, what is wrong and the way back
    /// to the built-in pack.
    pub fn load_dir(dir: &Path) -> Result<Self, ConfigError> {
        let refused = |reason: String| ConfigError::Pack { dir: dir.display().to_string(), reason, built_in: BUILT_IN_VERSION };
        if !dir.is_dir() {
            return Err(refused("there is no such folder".to_owned()));
        }
        if !dir.join("manifest.json").is_file() {
            return Err(refused("the folder holds no instruction pack (no manifest.json)".to_owned()));
        }
        Self::from_files(|name| {
            if name.is_empty() || name.contains(['/', '\\']) || name.starts_with('.') {
                return Err(ConfigError::Invalid(format!("the pack names a file it cannot have: {name}")));
            }
            std::fs::read_to_string(dir.join(name)).map_err(|_| missing(name))
        })
        .map_err(|error| refused(error.detail()))
    }

    pub fn from_files(read: impl Fn(&str) -> Result<String, ConfigError>) -> Result<Self, ConfigError> {
        let manifest: Manifest = serde_json::from_str(&read("manifest.json")?)
            .map_err(|error| ConfigError::Parse(format!("pack manifest: {error}")))?;
        if manifest.placeholders != PLACEHOLDERS {
            return Err(ConfigError::Invalid(format!(
                "pack {} names the blocks {:?}; this relay fills {:?}",
                manifest.version, manifest.placeholders, PLACEHOLDERS
            )));
        }
        if manifest.skip != "SKIP" {
            return Err(ConfigError::Invalid("the pack's skip word must be SKIP".to_owned()));
        }
        let system_rules = read(&manifest.system)?;
        // The rules are one cache entry for every session: no blocks, and no session id.
        if !placeholders_in(&system_rules).is_empty() || system_rules.contains(SID) {
            return Err(ConfigError::Invalid("the pack's system rules hold placeholders".to_owned()));
        }
        let mut templates = HashMap::new();
        for meeting in MEETINGS {
            let entry = manifest
                .templates
                .get(meeting.as_str())
                .ok_or_else(|| ConfigError::Invalid(format!("the pack has no {} template", meeting.as_str())))?;
            let text = read(&entry.file)?;
            let (pieces, names) = split(&text);
            if names != PLACEHOLDERS {
                return Err(ConfigError::Invalid(format!(
                    "{}: placeholders {names:?} instead of {PLACEHOLDERS:?}",
                    meeting.as_str()
                )));
            }
            let reminder = if entry.reminder_kind.as_deref() == Some("consent") {
                manifest.consent_line.clone()
            } else {
                entry.reminder.clone().unwrap_or_default()
            };
            templates.insert(meeting, Template { pieces, default_hint_level: entry.default_hint_level, reminder });
        }
        Ok(Pack {
            version: manifest.version,
            contract: manifest.contract,
            consent_line: manifest.consent_line,
            system_rules,
            language_prefixes: manifest.language_line_prefixes,
            templates,
        })
    }

    pub fn system_rules(&self) -> &str {
        &self.system_rules
    }

    pub fn template(&self, meeting: MeetingType) -> &Template {
        // Every meeting type was checked at load.
        &self.templates[&meeting]
    }

    /// The prefix of the language-help line ("Urdu:", "Roman Urdu:", "Arabic:").
    pub fn language_prefix(&self, language: LanguageHelp) -> Option<&str> {
        let key = match language {
            LanguageHelp::Off => return None,
            LanguageHelp::Urdu => "urdu",
            LanguageHelp::RomanUrdu => "roman_urdu",
            LanguageHelp::Arabic => "arabic",
        };
        self.language_prefixes.get(key).map(String::as_str)
    }
}

fn missing(name: &str) -> ConfigError {
    ConfigError::Read(format!("the pack has no {name}"))
}

/// Splits `text` at its `{{ name }}` placeholders: the pieces around them, and the names in order.
fn split(text: &str) -> (Vec<String>, Vec<String>) {
    let mut pieces = Vec::new();
    let mut names = Vec::new();
    let mut rest = text;
    let mut piece = String::new();
    while let Some(open) = rest.find("{{") {
        let after = &rest[open + 2..];
        let name_end = after.find("}}");
        let name = name_end.map(|end| after[..end].trim());
        match (name, name_end) {
            (Some(name), Some(end)) if name != "sid" && !name.is_empty() && name.bytes().all(|b| b.is_ascii_lowercase() || b == b'_') => {
                piece.push_str(&rest[..open]);
                pieces.push(std::mem::take(&mut piece));
                names.push(name.to_owned());
                rest = &after[end + 2..];
            }
            _ => {
                piece.push_str(&rest[..open + 2]);
                rest = after;
            }
        }
    }
    piece.push_str(rest);
    pieces.push(piece);
    (pieces, names)
}

fn placeholders_in(text: &str) -> Vec<String> {
    split(text).1
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_built_in_pack_is_2_2_0_for_contract_1_9_0_u() {
        let pack = Pack::built_in();
        assert_eq!(pack.version, "2.2.0");
        assert_eq!(pack.version, BUILT_IN_VERSION);
        assert_eq!(pack.contract, "1.9.0-u");
        assert_eq!(
            pack.consent_line,
            "Just so you know: I record this call and use an AI assistant that takes notes and suggests points to me. Is that okay with you?"
        );
        assert_eq!(pack.language_prefix(LanguageHelp::Urdu), Some("Urdu:"));
        assert_eq!(pack.language_prefix(LanguageHelp::RomanUrdu), Some("Roman Urdu:"));
        assert_eq!(pack.language_prefix(LanguageHelp::Arabic), Some("Arabic:"));
        for meeting in MEETINGS {
            assert_eq!(pack.template(meeting).default_hint_level, HintLevel::Natural, "{meeting:?}: the natural style is every meeting's default");
        }
        assert_eq!(pack.template(MeetingType::Interview).reminder, "Some interviews don't allow AI help. Check the rules.");
        assert_eq!(pack.template(MeetingType::General).reminder, pack.consent_line);
        // The interview reminder and its kind stay in the manifest as they were (the apps show it; the web copy is the
        // same file).
        let manifest: serde_json::Value = serde_json::from_str(BUILT_IN[0].1).unwrap();
        assert_eq!(manifest["templates"]["interview"]["reminder"], "Some interviews don't allow AI help. Check the rules.");
        assert_eq!(manifest["templates"]["interview"]["reminder_kind"], "interview");
        // The app shows the interview reminder; the prompt never repeats it.
        let interview = pack.template(MeetingType::Interview).pieces.concat();
        assert!(!interview.contains("Some interviews don't allow") && interview.contains("Do not add any reminder about AI help."));
        // Since 2.1: Me's preparation, between the brief and the documents, with the interview's and the client's rules.
        assert!(interview.contains("use Me's prepared answer") && interview.contains("That's a bit outside this role"));
        let client = pack.template(MeetingType::ExistingClient).pieces.concat();
        assert!(client.contains("Do not suggest it again unless Them asks for an update") && client.contains("use Me's preparation exactly"));
        for rule in ["<live_assist_rules version=\"2.0\">", "at most 45 words", "⟦", "Say next:", "exactly SKIP", "Never invent", "<material>"] {
            assert!(pack.system_rules().contains(rule), "{rule}");
        }
        // Plain text with XML tags: a prompt's markdown leaks into the answers.
        for leak in ["**", "\n#", "\n- ", "Hmm, yeah"] {
            assert!(!pack.system_rules().contains(leak), "{leak:?}");
        }
        for meeting in MEETINGS {
            let template = pack.template(meeting);
            let text = template.pieces.concat();
            assert!(!text.contains("**") && !text.contains("\n#"), "{meeting:?} has markdown");
            // Every material tag closes with the same id it opens with.
            for tag in ["brief", "prep", "documents", "memory", "transcript", "facts", "summary", "last_turns", "question", "previous_answer"] {
                assert!(text.contains(&format!("<{tag} id=\"{SID}\">")) && text.contains(&format!("</{tag} id=\"{SID}\">")), "{meeting:?} {tag}");
            }
        }
    }

    #[test]
    fn every_template_is_cut_into_thirteen_pieces() {
        let pack = Pack::built_in();
        for meeting in MEETINGS {
            let template = pack.template(meeting);
            assert_eq!(template.pieces.len(), PLACEHOLDERS.len() + 1);
            assert_eq!(template.pieces[0], "", "{meeting:?} starts with the system rules");
        }
    }

    #[test]
    fn placeholders_are_found_with_spaces_and_odd_braces_stay_text() {
        let (pieces, names) = split("a{{ brief }}b{{x y}}c{{}}d{{sid}}e{{question}}");
        assert_eq!(names, vec!["brief", "question"]);
        assert_eq!(pieces, vec!["a", "b{{x y}}c{{}}d{{sid}}e", ""], "the session id stays in the text");
    }

    #[test]
    fn a_pack_folder_loads_the_same_pack_and_a_missing_or_empty_one_is_refused_with_the_way_back() {
        let shipped = Path::new(env!("CARGO_MANIFEST_DIR")).join("pack");
        assert_eq!(Pack::load_dir(&shipped).unwrap().version, "2.2.0");

        let empty = std::env::temp_dir().join(format!("assist-relay-empty-pack-{}", std::process::id()));
        std::fs::create_dir_all(&empty).unwrap();
        let refused = Pack::load_dir(&empty).unwrap_err().to_string();
        assert_eq!(
            refused,
            format!(
                "RELAY_PACK_DIR {}: the folder holds no instruction pack (no manifest.json). Leave RELAY_PACK_DIR out to use the pack built into the relay (2.2.0).",
                empty.display()
            )
        );
        std::fs::write(empty.join("manifest.json"), std::fs::read_to_string(shipped.join("manifest.json")).unwrap()).unwrap();
        let incomplete = Pack::load_dir(&empty).unwrap_err().to_string();
        assert!(incomplete.contains(": the pack has no system.md. Leave RELAY_PACK_DIR out"), "{incomplete}");
        std::fs::remove_dir_all(&empty).unwrap();

        let gone = Pack::load_dir(&empty).unwrap_err().to_string();
        assert!(gone.contains(": there is no such folder. Leave RELAY_PACK_DIR out to use the pack built into the relay (2.2.0)."), "{gone}");
    }

    #[test]
    fn a_pack_with_blocks_out_of_order_is_refused() {
        let files: HashMap<&str, String> = BUILT_IN
            .iter()
            .map(|(name, text)| (*name, if *name == "boss.md" { text.replace("{{documents}}", "{{tmp}}").replace("{{brief}}", "{{documents}}").replace("{{tmp}}", "{{brief}}") } else { (*text).to_owned() }))
            .collect();
        let error = Pack::from_files(|name| files.get(name).cloned().ok_or_else(|| missing(name))).unwrap_err();
        assert!(error.to_string().contains("boss"), "{error}");
    }
}

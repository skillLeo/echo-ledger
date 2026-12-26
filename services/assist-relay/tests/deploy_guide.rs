//! The deploy guide and the files it names agree: the systemd unit has one copy, deploy/relay/assist-relay.service,
//! which DEPLOY.md and RELEASE.md point to instead of holding their own, and the nginx site keeps nginx's version out
//! of its headers and error pages.

use std::path::{Path, PathBuf};

fn read(path: PathBuf) -> String {
    std::fs::read_to_string(&path).unwrap_or_else(|error| panic!("{}: {error}", path.display()))
}

/// A `## ` section of a Markdown file, up to the next one.
fn section<'a>(text: &'a str, title: &str) -> &'a str {
    let start = text.find(title).unwrap_or_else(|| panic!("no section {title}")) + title.len();
    let rest = &text[start..];
    &rest[..rest.find("\n## ").unwrap_or(rest.len())]
}

#[test]
fn the_guide_points_at_the_one_unit_file_and_nginx_keeps_its_version_to_itself() {
    let relay = Path::new(env!("CARGO_MANIFEST_DIR"));
    let unit = read(relay.join("../../deploy/relay/assist-relay.service"));
    assert!(unit.contains("[Service]") && unit.contains("ExecStart=/opt/assist-relay/current/assist-relay"), "the unit file");

    let guide = read(relay.join("DEPLOY.md"));
    assert!(!guide.contains("[Service]"), "DEPLOY.md holds a second copy of the unit");
    assert!(section(&guide, "## 5. The systemd unit").contains("deploy/relay/assist-relay.service"));
    let release = read(relay.join("RELEASE.md"));
    assert!(release.contains("deploy/relay/assist-relay.service"), "RELEASE.md installs the unit file");

    // The unit's own header and the hardening notes speak of it as the only copy, never as "the unit in DEPLOY.md".
    assert!(unit.lines().take(5).any(|line| line.contains("It is the only copy of the unit")), "the unit's header");
    let hardening = read(relay.join("../../deploy/relay/HARDENING.md"));
    let installing = section(&hardening, "## 3. The systemd unit");
    assert!(installing.contains("it is the only copy of the unit"), "HARDENING.md section 3");
    assert!(!hardening.contains("unit from DEPLOY.md") && !hardening.contains("DEPLOY.md already has"), "HARDENING.md points at a second unit");

    let nginx = section(&guide, "## 6. nginx and TLS");
    assert!(nginx.lines().any(|line| line.trim_start().starts_with("server_tokens off;")), "nginx names its version");
}

/// The VPS gets the programs screen help's sandbox runs (src/vision/sandbox.rs): without `sqlite3` its SQL check is
/// skipped there, as it was on the first VPS.
#[test]
fn the_vps_gets_python3_and_sqlite3_for_screen_help_s_checks() {
    let relay = Path::new(env!("CARGO_MANIFEST_DIR"));
    let sandbox = read(relay.join("src/vision/sandbox.rs"));
    let guide = read(relay.join("DEPLOY.md"));
    let prepare = section(&guide, "## 1. Prepare the VPS (once)");
    let install = prepare.lines().find(|line| line.starts_with("sudo apt update && sudo apt install -y ")).expect("the install line");
    for program in ["python3", "sqlite3"] {
        assert!(sandbox.contains(&format!("\"{program}\", &[")), "the sandbox runs {program}");
        assert!(install.split_whitespace().any(|word| word == program), "{program} is installed: {install}");
    }
    assert!(prepare.contains("sqlite3 --version"), "how to see it is there");
}

/// `cargo deny check` runs every check, licences included: deny.toml allows only permissive licences, so a crate under a
/// copyleft one fails it until someone looks at it.
#[test]
fn cargo_deny_checks_licences_and_allows_no_copyleft_one() {
    let relay = Path::new(env!("CARGO_MANIFEST_DIR"));
    let deny = read(relay.join("deny.toml"));
    let allow = &deny[deny.find("allow = [").expect("an allow list")..];
    let allow = &allow[..allow.find(']').unwrap()];
    for licence in ["MIT", "Apache-2.0", "ISC"] {
        assert!(allow.contains(&format!("\"{licence}\"")), "{licence}");
    }
    for copyleft in ["GPL", "LGPL", "AGPL", "MPL", "EUPL", "CDDL"] {
        assert!(!allow.contains(copyleft), "{copyleft} allowed");
    }
    assert!(deny.contains("unknown-registry = \"deny\"") && deny.contains("unknown-git = \"deny\""));
    let hardening = read(relay.join("../../deploy/relay/HARDENING.md"));
    assert!(hardening.lines().any(|line| line.trim() == "cargo deny check"), "HARDENING.md runs every check");
}

/// The app and the relay are written by others: what the relay leaves out of a list of names has to stand in its protocol.
#[test]
fn the_protocol_tells_the_limits_of_the_names() {
    let relay = Path::new(env!("CARGO_MANIFEST_DIR"));
    let code = read(relay.join("src/hearing/lines.rs"));
    let limit = |name: &str| {
        let (_, value) = code.split_once(&format!("const {name}: usize = ")).unwrap_or_else(|| panic!("no {name} in lines.rs"));
        value.split(';').next().unwrap_or_default().to_owned()
    };
    let protocol = read(relay.join("PROTOCOL.md")).split_whitespace().collect::<Vec<_>>().join(" ");
    let (_, names) = protocol.split_once("- `names` `{\"names\":").expect("the names");
    let names = names.split(" - `").next().unwrap_or_default();
    for says in [format!("at most {}.", limit("MAX_NAMES")), format!("more than {} characters", limit("MAX_FORM_CHARS")), format!("the first {} spellings", limit("MAX_FORMS"))] {
        assert!(names.contains(&says), "PROTOCOL.md does not say \"{says}\": {names}");
    }
}

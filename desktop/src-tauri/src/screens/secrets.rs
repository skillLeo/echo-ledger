//! Screen help's secrets check (plan V23-17): before a picture of a window goes to the relay, the text read on it (and
//! the typed question and any pinned files) is checked for the strong shapes of a secret: a private key block, a cloud
//! or API key, a `password=` line. A match makes the card ask "This screen seems to show a password or key. Send it
//! anyway?" first. Only strong patterns: a word like "password" alone never asks. Nothing found here is kept or logged.

use std::sync::LazyLock;

use regex::Regex;

static PATTERNS: LazyLock<Vec<Regex>> = LazyLock::new(|| {
    [
        // A private key block (PEM, OpenSSH, PGP).
        r"-----BEGIN (?:[A-Z]+ )*PRIVATE KEY(?: BLOCK)?-----",
        // AWS access key ids.
        r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b",
        // GitHub tokens.
        r"\bgh[pousr]_[A-Za-z0-9]{36,}\b",
        r"\bgithub_pat_[A-Za-z0-9_]{22,}\b",
        // Slack tokens.
        r"\bxox[abprs]-[A-Za-z0-9-]{10,}",
        // Stripe secret and restricted keys.
        r"\b(?:sk|rk)_(?:live|test)_[A-Za-z0-9]{16,}\b",
        // AI provider keys (sk-…, sk-ant-…).
        r"\bsk-(?:ant-|proj-)?[A-Za-z0-9_-]{20,}",
        // Google API keys.
        r"\bAIza[0-9A-Za-z_-]{35}\b",
    ]
    .iter()
    .filter_map(|p| Regex::new(p).ok())
    .collect()
});

/// A password given its value on the line (`password=…`, `"password": "…"`, `DB_PASSWORD=…`): the value quoted, or
/// written out as it is. Groups: the word, then the quoted value (double or single), or the value written out.
static PASSWORD: LazyLock<Option<Regex>> = LazyLock::new(|| {
    Regex::new(r#"(?i)(password|passwd|pwd)["']?\s*[:=]\s*(?:"([^"\s*•]{4,})"|'([^'\s*•]{4,})'|([^\s"'*•,;]{4,}))"#).ok()
});

/// What comes before `NAME_PASSWORD=` on an environment file's line: nothing, or `export`, then the name's capitals.
static ENV_LINE: LazyLock<Option<Regex>> = LazyLock::new(|| Regex::new(r"^\s*(?:export\s+)?[A-Z0-9_]*$").ok());

/// Whether an unquoted value after `password =` is code (pure): a call, a field or a variable (`$request->input(…)`,
/// `req.body.password`, `$pass`), a word such as `null`, or a bare name with an optional `)` (`password: string`,
/// `login(password=password)`, `def f(password: str)`).
fn reads_a_value(value: &str) -> bool {
    let name = value.strip_suffix(')').unwrap_or(value);
    let bare_name = name.starts_with(|c: char| c.is_ascii_alphabetic() || c == '_') && name.chars().all(|c| c.is_ascii_alphanumeric() || c == '_');
    bare_name
        || value.contains(['(', '.', '['])
        || value.contains("->")
        || value.starts_with(['$', '@', '&', '{', '<'])
        || ["null", "none", "true", "false", "undefined", "nil"].contains(&value.to_lowercase().as_str())
}

/// Whether `value` is set on an environment file's line (`DB_PASSWORD=…`, `export MYSQL_PWD=…`: the name in capitals,
/// `=` with no space around it), where a value is never code unless it starts with `$` (pure).
fn set_on_env_line(text: &str, word: &regex::Match, value: &regex::Match) -> bool {
    let line_start = text[..word.start()].rfind('\n').map_or(0, |n| n + 1);
    word.as_str().chars().all(|c| c.is_ascii_uppercase())
        && text[word.end()..value.start()] == *"="
        && !value.as_str().starts_with('$')
        && ENV_LINE.as_ref().is_some_and(|re| re.is_match(&text[line_start..word.start()]))
}

fn shows_password(text: &str) -> bool {
    PASSWORD.as_ref().is_some_and(|re| {
        re.captures_iter(text).any(|c| {
            let Some(word) = c.get(1) else { return false };
            c.get(2).or_else(|| c.get(3)).is_some() || c.get(4).is_some_and(|v| set_on_env_line(text, &word, &v) || !reads_a_value(v.as_str()))
        })
    })
}

/// Whether `text` shows something with a secret's strong shape.
pub fn looks_secret(text: &str) -> bool {
    !text.is_empty() && (PATTERNS.iter().any(|p| p.is_match(text)) || shows_password(text))
}

#[cfg(test)]
mod tests {
    use super::looks_secret;

    /// Made-up secrets, put together at run time so no file holds a vendor-shaped key (secret scanners flag those).
    fn made_up() -> Vec<String> {
        let body = "0123456789abcdefghijABCDEFGHIJ012345";
        let dashes = "-".repeat(5);
        vec![
            format!("{dashes}BEGIN RSA {}{dashes}\nMIIEow", ["PRIVATE", "KEY"].join(" ")),
            format!("{dashes}BEGIN OPENSSH {}{dashes}", ["PRIVATE", "KEY"].join(" ")),
            format!("aws_access_key_id = {}{}", ["AK", "IA"].concat(), "IOSFODNN7EXAMPLE"),
            format!("token: {}_{body}", ["gh", "p"].concat()),
            format!("{}-1234567890-abcdefghij", ["xo", "xb"].concat()),
            format!("STRIPE_SECRET={}_{}_{}", "sk", "live", &body[..24]),
            format!("OPENAI_API_KEY={}-{}-{body}", "sk", "proj"),
            format!("key={}{}", ["AI", "za"].concat(), &format!("Sy{body}x")[..35]),
            "DB_PASSWORD=hunter2!".to_string(),
            "\"password\": \"s3cret-value\"".to_string(),
            "$password = 'hunter2!';".to_string(),
            "DB_PASSWORD=\"pa.ss(word)\"".to_string(),
            // An environment file's line holds a value, never code, even one that reads like a word.
            "DB_PASSWORD=supersecret".to_string(),
            "export MYSQL_PWD=supersecret".to_string(),
        ]
    }

    #[test]
    fn strong_shapes_of_secrets_are_found() {
        for text in made_up() {
            assert!(looks_secret(&text), "{text}");
        }
    }

    #[test]
    fn plain_code_and_the_word_password_alone_never_ask() {
        for text in [
            "",
            "Forgot your password?",
            "$request->validate(['password' => 'required|min:8']);",
            "password: ********",
            "public function index() { return view('orders'); }",
            "sk-short",
            "Route::get('/login', [AuthController::class, 'show']);",
            // A password variable read from the request or another value: code, not a secret.
            "$password = $request->input('password');",
            "const password = req.body.password;",
            "password = getenv(\"DB_PASSWORD\")",
            "$user->password = $password;",
            "password: null",
            // A type, a parameter or a variable named after it: code.
            "password: string",
            "password: String",
            "login(password=password)",
            "def f(password: str)",
            "fn check(password: Secret)",
            // Code that names a constant after it, or an environment line that reads another value.
            "PASSWORD = os.environ[\"DB_PASSWORD\"]",
            "PASSWORD = config_value",
            "export PGPASSWORD=$(cat ~/.pgpass)",
        ] {
            assert!(!looks_secret(text), "{text}");
        }
    }
}

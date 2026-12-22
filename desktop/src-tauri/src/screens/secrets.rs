//! Screen help's secrets check (plan V23-17): before a picture of a window goes to the relay, the text read on it (and
//! the typed question and any pinned files) is checked for the strong shapes of a secret: a private key block, a cloud
//! or API key, a `password=` line, an address with its password (`postgres://app:…@db`), an environment file's secret
//! or token line. A match makes the card ask "This screen seems to show a password or key. Send it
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

/// A password given its value on the line (`password=…`, `"password": "…"`, `DB_PASSWORD=…`, `Pwd=…;`): the value
/// quoted, or written out as it is. Groups: the word, the separator, then the quoted value (double or single), or the
/// value written out (judged by [`unquoted_is_secret`]).
static PASSWORD: LazyLock<Option<Regex>> = LazyLock::new(|| {
    Regex::new(r#"(?i)(password|passwd|pwd)["']?\s*([:=])\s*(?:"([^"\s*•]{4,})"|'([^'\s*•]{4,})'|([^\s"'*•,;&]+))"#).ok()
});

/// A database or service address with its password in it (`postgres://app:…@db:5432/shop`, `mongodb+srv://…`,
/// `redis://:…@cache`, `amqp://…`): group 1 is the password.
static URL_PASSWORD: LazyLock<Option<Regex>> = LazyLock::new(|| Regex::new(r"(?i)\b[a-z][a-z0-9+.-]*://[^\s:/@]*:([^\s@/]+)@[^\s@/]").ok());

/// An environment file's line (an editor's line number, spaces and `export` may come first): group 1 the name, group 2
/// the `=` with any spaces around it, group 3 the value.
static ENV_ASSIGNMENT: LazyLock<Option<Regex>> =
    LazyLock::new(|| Regex::new(r"(?m)^[ \t]*(?:\d+[ \t]+)?(?:export[ \t]+)?([A-Z][A-Z0-9_]*)([ \t]*=[ \t]*)(\S+)").ok());

/// The names of an environment file's secrets: these, or any name ending in `_` and one of them (`JWT_SECRET`,
/// `GITHUB_TOKEN`, `AWS_SECRET_ACCESS_KEY`); and Laravel's `APP_KEY`.
const SECRET_NAMES: [&str; 6] = ["SECRET", "TOKEN", "SECRET_KEY", "API_KEY", "PRIVATE_KEY", "ACCESS_KEY"];

/// What comes before the key on an environment file's line, as a screenshot shows it: spaces, an editor's line number,
/// `export`.
static ENV_LINE: LazyLock<Option<Regex>> = LazyLock::new(|| Regex::new(r"^\s*(?:\d+\s+)?(?:export\s+)?$").ok());

/// A field read (`req.body.password`, `$this->password` aside): names joined by dots.
static FIELD: LazyLock<Option<Regex>> = LazyLock::new(|| Regex::new(r"^\$?[A-Za-z_]\w*(?:\.[A-Za-z_]\w*)+$").ok());

/// Types a password is declared with (`password: string`, `def f(password: str)`).
const TYPES: [&str; 7] = ["str", "&str", "string", "String", "Secret", "SecretString", "CharSequence"];

/// Words that are no value at all.
const NO_VALUE: [&str; 6] = ["null", "none", "true", "false", "undefined", "nil"];

fn is_name(text: &str) -> bool {
    text.starts_with(|c: char| c.is_ascii_alphabetic() || c == '_') && text.chars().all(|c| c.is_ascii_alphanumeric() || c == '_')
}

/// A value that only stands for one kept elsewhere (pure): `${SECRET}`, `$DB_PASS`, `{{ secrets.TOKEN }}`, a format
/// string's `{password}`, `%s`, `<password>`, or one masked (`***`, `••••`).
fn placeholder(value: &str) -> bool {
    let v = value.trim_matches(['"', '\'']);
    v.is_empty()
        || v.starts_with("${")
        || v.starts_with("{{")
        || v.strip_prefix('{').and_then(|v| v.strip_suffix('}')).is_some_and(is_name)
        || v.starts_with('%')
        || (v.starts_with('$') && is_name(&v[1..]))
        || (v.starts_with('<') && v.ends_with('>'))
        || v.chars().all(|c| matches!(c, '*' | '•'))
}

/// A variable named after the password (`hashedPassword`, `new_password`, `passwordHash`): letters and underscores
/// only, the key word in it, joined to more as names are (a lower-case letter then an upper-case one, or an underscore
/// between letters). `rootpassword` or `secretpassword` has no joint: a value. A password with digits or symbols is
/// never one.
fn named_after(value: &str, word: &str) -> bool {
    let chars: Vec<char> = value.chars().collect();
    let joint = chars.windows(2).any(|w| w[0].is_ascii_lowercase() && w[1].is_ascii_uppercase())
        || chars.windows(3).any(|w| w[0].is_ascii_alphabetic() && w[1] == '_' && w[2].is_ascii_alphabetic());
    value.len() > word.len() && joint && value.chars().all(|c| c.is_ascii_alphabetic() || c == '_') && value.to_lowercase().contains(&word.to_lowercase())
}

/// Whether the unquoted value after a password key is one (pure). Only clear code shapes are not:
/// - the key word itself (`password=password`, `login(password=password)`);
/// - a type after `:` (`password: string`, `password: Option<String>`);
/// - a name closing a parameter list (`check(password=pw)`);
/// - a call, an index, a method or a field (`getenv(…)`, `os.environ[…]`, `$request->input(…)`, `req.body.password`),
///   a variable (`$password`, `${SECRET}`) or a word such as `null`;
/// - a variable named after it ([`named_after`]: `password: hashedPassword`, `user.password = newPassword;`), only for
///   a key with a lower-case letter: an all-caps key (`MYSQL_ROOT_PASSWORD: …`, `- POSTGRES_PASSWORD=…`) always holds
///   a value, whatever comes before it or separates it.
///
/// A connection string's password (`Server=x;Pwd=abc;`, `?user=a&password=b`) and anything on an environment file's
/// line that isn't a call, an index or a variable are always values, as is every other word, with digits or symbols
/// or without; but never one standing for a value kept elsewhere ([`placeholder`]: `Pwd={password};`,
/// `password={password}`).
fn unquoted_is_secret(text: &str, word: &regex::Match, separator: &str, value: &regex::Match) -> bool {
    let v = value.as_str();
    let line_start = text[..word.start()].rfind('\n').map_or(0, |n| n + 1);
    // The whole key the word ends (`db_password`, `MYSQL_PWD`, `PGPASSWORD`).
    let key_start = text[line_start..word.start()]
        .char_indices()
        .rev()
        .find(|(_, c)| !(c.is_ascii_alphanumeric() || *c == '_'))
        .map_or(line_start, |(n, c)| line_start + n + c.len_utf8());
    let before_key = text[line_start..key_start].chars().next_back();
    let after = text[value.end()..].chars().next();
    let tight = text[word.end()..value.start()].trim_start_matches(['"', '\'']) == "=";
    let connection = separator == "=" && (matches!(before_key, Some(';' | '&' | '?')) || (tight && matches!(after, Some(';' | '&'))));
    if connection {
        return v.chars().count() >= 3 && !v.starts_with('$') && !placeholder(v);
    }
    if v.chars().count() < 4 {
        return false;
    }
    let bare = v.strip_suffix(')').unwrap_or(v);
    if NO_VALUE.contains(&bare.to_lowercase().as_str()) || bare.eq_ignore_ascii_case(word.as_str()) {
        return false;
    }
    if separator == ":" && (TYPES.contains(&bare) || bare.starts_with("Option<")) {
        return false;
    }
    let in_parameters = text[line_start..word.start()].matches('(').count() > text[line_start..word.start()].matches(')').count();
    if v.ends_with(')') && in_parameters && is_name(bare) {
        return false;
    }
    if v.contains(['(', '[']) || v.contains("->") || v.starts_with("${") || (v.starts_with('$') && is_name(&v[1..])) {
        return false;
    }
    // A variable named after it is code, but never for an all-caps key (`DB_PASSWORD=MyPasswordValue`).
    let lower_key = text[key_start..word.end()].chars().any(|c| c.is_ascii_lowercase());
    if lower_key && named_after(bare.trim_end_matches(';'), word.as_str()) {
        return false;
    }
    let env_line = separator == "=" && ENV_LINE.as_ref().is_some_and(|re| re.is_match(&text[line_start..key_start]));
    !placeholder(v) && (env_line || !FIELD.as_ref().is_some_and(|re| re.is_match(v)))
}

/// An address that carries its password (`scheme://user:password@host`), never one standing for it elsewhere.
fn shows_url_password(text: &str) -> bool {
    URL_PASSWORD.as_ref().is_some_and(|re| re.captures_iter(text).any(|c| c.get(1).is_some_and(|p| !placeholder(p.as_str()))))
}

/// An environment file's secret or token line with its value (`JWT_SECRET=…`, `GITHUB_TOKEN=…`, `APP_KEY=base64:…`):
/// never an empty one, one standing for a value kept elsewhere, or code reading it (a call, an index, or a field after
/// a spaced `=`, as code writes it; an environment file's `KEY=a.b.c` is a value).
fn shows_env_secret(text: &str) -> bool {
    ENV_ASSIGNMENT.as_ref().is_some_and(|re| {
        re.captures_iter(text).any(|c| {
            let (Some(name), Some(equals), Some(value)) = (c.get(1).map(|m| m.as_str()), c.get(2).map(|m| m.as_str()), c.get(3).map(|m| m.as_str())) else { return false };
            let named = name == "APP_KEY" || SECRET_NAMES.iter().any(|s| name == *s || name.strip_suffix(s).is_some_and(|rest| rest.ends_with('_')));
            let quoted = value.starts_with(['"', '\'']);
            let v = value.trim_end_matches(';').trim_matches(['"', '\'']);
            let field = equals != "=" && !quoted && FIELD.as_ref().is_some_and(|re| re.is_match(v));
            named && v.chars().count() >= 4 && !placeholder(v) && !NO_VALUE.contains(&v.to_lowercase().as_str()) && !v.contains(['(', '[']) && !v.contains("->") && !field
        })
    })
}

fn shows_password(text: &str) -> bool {
    PASSWORD.as_ref().is_some_and(|re| {
        re.captures_iter(text).any(|c| {
            let (Some(word), Some(separator)) = (c.get(1), c.get(2)) else { return false };
            c.get(3).or_else(|| c.get(4)).is_some() || c.get(5).is_some_and(|v| unquoted_is_secret(text, &word, separator.as_str(), &v))
        })
    })
}

/// Whether `text` shows something with a secret's strong shape.
pub fn looks_secret(text: &str) -> bool {
    !text.is_empty() && (PATTERNS.iter().any(|p| p.is_match(text)) || shows_password(text) || shows_url_password(text) || shows_env_secret(text))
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
            // An environment file's line holds a value, never code, even one that reads like a word or a field; in a
            // screenshot its editor's line number and spaces may come first.
            "DB_PASSWORD=supersecret".to_string(),
            "export MYSQL_PWD=supersecret".to_string(),
            "  12  db_password = s3cret".to_string(),
            "7 DB_PASSWORD=pass.word".to_string(),
            // A bare word or one with digits or symbols is a value.
            "password=hunter".to_string(),
            "Password=Summer2024".to_string(),
            "password: hunter".to_string(),
            // A connection string's password, however short or plain.
            "Server=x;Pwd=abc;".to_string(),
            "Data Source=db;User Id=sa;Password=Summer;".to_string(),
            "postgres://db?user=app&password=letmein&sslmode=require".to_string(),
            // An address with its password in it, for any database or service.
            "DATABASE_URL=postgres://app:s3cretpw@db.internal:5432/shop".to_string(),
            "mysql://root:hunter2@127.0.0.1/orders".to_string(),
            format!("const uri = \"{}://admin:Pa55word@cluster0.mongodb.net/test\";", ["mongodb", "srv"].join("+")),
            "REDIS_URL=redis://:cachepass@cache:6379/0".to_string(),
            "amqp://guest:rabbitpw@queue:5672/".to_string(),
            "postgresql://app:pa$$word@db/shop".to_string(),
            // An environment file's secret and token lines, Laravel's key too.
            format!("APP_KEY=base64:{}", "c2VjcmV0LWtleS1mb3ItdGVzdGluZy1vbmx5LTEyMzQ1Ng=="),
            "JWT_SECRET=zq81-made-up-value".to_string(),
            "  4  STRIPE_WEBHOOK_SECRET=\"made-up-signing-value\"".to_string(),
            "export GITHUB_TOKEN=made-up-token-value".to_string(),
            "SLACK_BOT_TOKEN=made.up.value".to_string(),
            "AWS_SECRET_ACCESS_KEY=madeUpValue/WithSlash+Plus".to_string(),
            "SECRET_KEY = 'django-made-up-value'".to_string(),
            // A password that is a word with digits is a value, even beside the key word; an environment file's key
            // holds a value whatever it reads like.
            "password = MyPassword1".to_string(),
            "DB_PASSWORD=MyPasswordValue".to_string(),
            // A word with the key word in it but no name's joint is a value, whatever the file: YAML, a compose list,
            // Java properties, an ini file, an environment file, a connection string.
            "MYSQL_ROOT_PASSWORD: rootpassword".to_string(),
            "      - POSTGRES_PASSWORD=mypassword".to_string(),
            "spring.datasource.password=adminpassword".to_string(),
            "password=secretpassword".to_string(),
            "DB_PASSWORD=secretpassword".to_string(),
            "MYSQL_PWD=adminpassword".to_string(),
            "Server=x;Pwd=mypassword;".to_string(),
            // Braces only around part of it, or a symbol only at its end: a value, not a template.
            "Server=x;Pwd=pa{ss}word;".to_string(),
            "password=hunter}".to_string(),
            // An all-caps key holds a value even when it reads like a name.
            "MYSQL_ROOT_PASSWORD: rootPassword".to_string(),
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
            // Code that reads it from elsewhere, also on an environment line.
            "PASSWORD = os.environ[\"DB_PASSWORD\"]",
            "export PGPASSWORD=$(cat ~/.pgpass)",
            "DB_PASSWORD=${SECRET}",
            "password: Option<String>",
            "password: SecretString,",
            "password = password",
            // Text in other scripts before the key never trips the reading of it.
            "پاس ورڈ password: string",
            // A variable named after it: code.
            "password: hashedPassword",
            "user.password = newPassword;",
            "$user->password = $new_password;",
            "password = passwordHash",
            // An address whose password stands for one kept elsewhere, or with none.
            "DATABASE_URL=postgres://app:${DB_PASSWORD}@db:5432/shop",
            "postgres://app:$DB_PASSWORD@db/shop",
            "mongodb://admin:***@cluster0/test",
            "redis://cache:6379/0",
            "https://example.com:8080/login",
            "postgres://%s:%s@%s/%s",
            "amqp://guest:<password>@queue:5672/",
            "url = f\"postgresql://{user}:{password}@{host}/{db}\"",
            // A connection string or a password line that is a template: the value is filled in elsewhere.
            "Server={host};Pwd={password};",
            "conn = f\"Server={host};Database=shop;User Id=sa;Password={db_password};\"",
            "password={password}",
            "  3  DB_PASSWORD={password}",
            "postgres://db?user=app&password={password}&sslmode=require",
            "password=<password>",
            // Secret and token lines with no value, a placeholder, or code reading it.
            "JWT_SECRET=",
            "GITHUB_TOKEN=${{ secrets.GITHUB_TOKEN }}",
            "API_TOKEN=$TOKEN",
            "CLIENT_SECRET=***",
            "SECRET_KEY = os.environ[\"SECRET_KEY\"]",
            "API_KEY = os.getenv(\"API_KEY\")",
            "ACCESS_TOKEN = settings.ACCESS_TOKEN",
            "APP_KEY=",
            "MAX_TOKENS=4096",
            "PUSHER_APP_KEY=null",
        ] {
            assert!(!looks_secret(text), "{text}");
        }
    }
}

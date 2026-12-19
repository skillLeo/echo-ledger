//! What can't be said, turned into what can (pack 2.0, research 6.2), after the plain filter (src/plain.rs) and as the
//! words stream. It never changes words, numbers, names or facts: it only removes marks and turns symbols into words.
//!
//! At the start of the answer: a label ("Answer:", "You could say:"), quotation marks around the whole answer, a
//! thinking sound ("Hmm,", "Um…") and a first sentence that only praises the question ("Great question!") go. In the
//! answer: dashes used as punctuation become commas, "3-4 weeks" becomes "3 to 4 weeks", a semicolon a full stop,
//! brackets commas, `&` "and", `30%` "30 percent", `~2` "about 2", `5+ years` "5 or more years", `→` "to", "e.g."
//! "for example", "i.e." "that is", "etc." "and so on", "vs." "versus", a markdown link its text, an emoji or a stage
//! direction ("(laughs)") nothing, and an ellipsis a comma (a full stop at the end). The language line stays as it is.
//! In an Urdu or Arabic answer the symbols become Urdu or Arabic words (`30%` "30 فیصد", "3-4 ہفتے" "3 سے 4 ہفتے") and
//! the English abbreviations stay. A range is one only before a unit ("3-4 weeks"); a score or a date stays.
//!
//! The start is held only while it could still be one of those openings, and the rest word by word, so the first words
//! reach the card at once. The server's copy (web `PlainText`) does the same, step for step, and both pass
//! `tests/fixtures/plain_cases.json` whole and in every split.

/// The words symbols become, in the answer's script (an Urdu or Arabic answer gets its own words; the English
/// abbreviations are left alone there).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub enum Script {
    #[default]
    Latin,
    Urdu,
    Arabic,
}

impl Script {
    pub fn of(language: crate::domain::AnswerLanguage) -> Script {
        match language {
            crate::domain::AnswerLanguage::Urdu => Script::Urdu,
            crate::domain::AnswerLanguage::Arabic => Script::Arabic,
            crate::domain::AnswerLanguage::English | crate::domain::AnswerLanguage::RomanUrdu => Script::Latin,
        }
    }

    /// `and`, ` percent`, `about `, ` or more`, ` to ` (between two numbers), `to` (for an arrow).
    fn words(self) -> [&'static str; 6] {
        match self {
            Script::Latin => ["and", " percent", "about ", " or more", " to ", "to"],
            Script::Urdu => ["اور", " فیصد", "تقریباً ", " یا زیادہ", " سے ", "سے"],
            Script::Arabic => ["و", " بالمئة", "حوالي ", " أو أكثر", " إلى ", "إلى"],
        }
    }
}

/// The words that make "3-4" a range ("3-4 weeks"): a unit after it. Anything else (a score, a date) stays.
const UNITS: [&str; 62] = [
    "minute", "minutes", "hour", "hours", "day", "days", "week", "weeks", "month", "months", "year", "years", "sprint",
    "sprints", "working", "business", "people", "person", "developers", "engineers", "screens", "pages", "times", "percent",
    "lakh", "crore", "thousand", "million", "dollars", "rupees", "usd", "pkr", "orders", "hafte", "haftay", "din",
    "mahine", "saal", "ghante", "minat", "log", "منٹ", "گھنٹے", "گھنٹوں", "دن", "دنوں", "ہفتے", "ہفتوں", "مہینے", "مہینوں",
    "سال", "لوگ", "لاکھ", "ہزار", "فیصد", "دقائق", "ساعات", "أيام", "أسابيع", "أشهر", "سنوات", "بالمئة",
];

/// Labels a model puts before the answer (with their colon).
const LABELS: [&str; 7] = ["answer:", "suggested answer:", "suggestion:", "response:", "reply:", "you could say:", "me:"];

/// Scripted fillers taken off after a thinking sound (with what follows them up to the next word).
const FILLERS: [&str; 10] = ["yeah, so,", "yeah, so ", "yeah so ", "right, so ", "right so ", "okay, so ", "okay so ", "ok, so ", "ok so ", "so yeah, "];

/// First sentences that only praise the question or the speaker.
const PRAISE: [&str; 18] = [
    "that's a great question",
    "that's a good question",
    "that's an excellent question",
    "that's an interesting question",
    "that's a great point",
    "that's a good point",
    "great question",
    "good question",
    "excellent question",
    "interesting question",
    "what a great question",
    "what a good question",
    "great point",
    "good point",
    "thanks for asking",
    "thanks for the question",
    "thank you for asking",
    "thank you for the question",
];

/// Stage directions that are dropped whole, in brackets.
const STAGE: [&str; 9] = ["laughs", "laughing", "smiles", "smiling", "pause", "pauses", "sighs", "chuckles", "laughter"];

/// The longest bracket that becomes commas; a longer one stays as it is.
const BRACKET_MAX: usize = 200;

#[derive(Debug)]
pub struct Spoken {
    /// The start of the answer, held while it could still be a label, a quote, a thinking sound or praise.
    start: Option<String>,
    /// The answer's words not yet sent: from the last place a word may be cut.
    pending: String,
    /// The language line began: the rest goes as it is.
    language: bool,
    /// The answer opened with a quotation mark that was taken off.
    quoted: bool,
    /// Quotation marks sent since.
    quotes: usize,
    /// Words were sent (the answer's first ones start without spaces).
    sent: bool,
    /// The last character sent as the model wrote it, and the part of the current word already sent: the rules read
    /// across what was sent and what follows.
    prev: Option<char>,
    head: String,
    /// The answer's script, for the words symbols become.
    script: Script,
    /// The answer opened with a quotation mark: everything is held until it is known whether a closing one ends the
    /// whole answer (then both go) or more follows it (then both stay).
    quote_hold: bool,
    changed: bool,
}

impl Default for Spoken {
    fn default() -> Self {
        Spoken {
            start: Some(String::new()),
            pending: String::new(),
            language: false,
            quoted: false,
            quotes: 0,
            sent: false,
            prev: None,
            head: String::new(),
            script: Script::Latin,
            quote_hold: false,
            changed: false,
        }
    }
}

impl Spoken {
    pub fn new(script: Script) -> Self {
        Spoken { script, ..Spoken::default() }
    }

    pub fn changed(&self) -> bool {
        self.changed
    }

    pub fn feed(&mut self, chunk: &str) -> String {
        let mut out = String::new();
        for c in chunk.chars() {
            self.push(c, &mut out);
        }
        out
    }

    pub fn finish(&mut self) -> String {
        let mut out = String::new();
        self.end_body(&mut out);
        out
    }

    fn push(&mut self, c: char, out: &mut String) {
        if self.language {
            out.push(c);
            return;
        }
        if c == '\n' {
            // Only the language line follows a line break here (the plain filter joined the rest).
            self.end_body(out);
            out.push('\n');
            self.language = true;
            return;
        }
        if self.quote_hold {
            self.pending.push(c);
            // A closing quotation mark with more after it: the quotes are part of the answer, not around it.
            let chars: Vec<char> = self.pending.chars().collect();
            if let Some(close) = chars.iter().skip(1).position(|c| matches!(c, '"' | '”')).map(|p| p + 1)
                && chars[close + 1..].iter().any(|c| !c.is_whitespace())
            {
                self.quote_hold = false;
                self.quoted = false;
                self.emit(out);
            }
            return;
        }
        if let Some(start) = self.start.as_mut() {
            start.push(c);
            if let Some(rest) = self.settle_start(false) {
                self.start = None;
                self.pending.push_str(&rest);
                if !self.quote_hold {
                    self.emit(out);
                }
            }
            return;
        }
        self.pending.push(c);
        self.emit(out);
    }

    /// The start with its openings taken off, once it is known; `None` while it could still be one.
    fn settle_start(&mut self, end: bool) -> Option<String> {
        let start = self.start.clone().unwrap_or_default();
        let mut rest: &str = &start;
        let mut taken = false;
        // A quotation mark at the start: kept for now (it goes only when a closing one ends the whole answer).
        let quote = rest.chars().next().filter(|c| matches!(c, '"' | '“'));
        if let Some(q) = quote {
            rest = &rest[q.len_utf8()..];
        }
        // A label.
        match prefix_of(rest, &LABELS, end) {
            Match::Undecided => return None,
            Match::Whole(len) => {
                rest = rest[len..].trim_start();
                taken = true;
            }
            Match::No => {}
        }
        // A thinking sound.
        match thinking(rest, end) {
            Match::Undecided => return None,
            Match::Whole(len) => {
                rest = &rest[len..];
                taken = true;
                // A scripted filler right after it ("Hmm, yeah, so…").
                match prefix_of(rest, &FILLERS, end) {
                    Match::Undecided => return None,
                    Match::Whole(len) => rest = rest[len..].trim_start(),
                    Match::No => {}
                }
            }
            Match::No => {}
        }
        // A first sentence that only praises.
        match praise(rest, end) {
            Match::Undecided => return None,
            Match::Whole(len) => {
                rest = rest[len..].trim_start();
                taken = true;
            }
            Match::No => {}
        }
        if let Some(q) = quote {
            self.quoted = true;
            self.quote_hold = true;
            let rest = if taken { capitalized(rest) } else { rest.to_owned() };
            if taken {
                self.changed = true;
            }
            return Some(format!("{q}{rest}"));
        }
        if !taken {
            return Some(start);
        }
        self.changed = true;
        Some(capitalized(rest))
    }

    /// Sends what may be sent: the answer up to the last place a word may be cut, made speakable.
    fn emit(&mut self, out: &mut String) {
        let Some(cut) = last_cut(&self.pending, &self.head) else { return };
        let segment: String = self.pending.drain(..cut).collect();
        let text = self.made_speakable(&segment, false);
        // The part of the current word sent so far.
        match segment.rfind(char::is_whitespace) {
            Some(i) => self.head = segment[i..].trim_start().to_owned(),
            None => self.head.push_str(&segment),
        }
        self.prev = segment.chars().last().or(self.prev);
        self.send(&text, &segment, out);
    }

    /// `segment` made speakable, read after the last character sent (a rule may look one character back).
    fn made_speakable(&self, segment: &str, last: bool) -> String {
        if let Some(prev) = self.prev.filter(|_| self.sent) {
            let text = transform(&format!("{prev}{segment}"), last, true, self.script);
            if let Some(rest) = text.strip_prefix(prev) {
                return rest.to_owned();
            }
        }
        transform(segment, last, self.sent, self.script)
    }

    /// The end of the answer's words (the language line, if any, follows as it is).
    fn end_body(&mut self, out: &mut String) {
        if self.start.is_some() {
            let rest = self.settle_start(true).unwrap_or_default();
            self.start = None;
            self.pending.push_str(&rest);
        }
        let mut segment = std::mem::take(&mut self.pending);
        // Quotation marks around the whole answer, and no other: both go.
        if self.quote_hold {
            self.quote_hold = false;
            let trimmed = segment.trim_end();
            let inner = trimmed.chars().skip(1).collect::<String>();
            if trimmed.chars().count() > 1 && inner.ends_with(['"', '”']) && inner.chars().filter(|c| is_quote(*c)).count() == 1 {
                let mut inner = inner;
                inner.pop();
                segment = capitalized(inner.trim());
                self.changed = true;
            }
        }
        let text = self.made_speakable(&segment, true);
        self.send(&text, &segment, out);
    }

    fn send(&mut self, text: &str, segment: &str, out: &mut String) {
        let text = if self.sent { text } else { text.trim_start() };
        if text != segment {
            self.changed = true;
        }
        self.sent |= !text.is_empty();
        self.quotes += text.chars().filter(|c| is_quote(*c)).count();
        out.push_str(text);
    }
}

#[derive(Debug, PartialEq, Eq)]
enum Match {
    /// Not one: everything goes on as it is.
    No,
    /// Could still be one: hold.
    Undecided,
    /// One, this many bytes long (with what follows it that goes too).
    Whole(usize),
}

/// `text` against phrases that end with their own colon (the labels), case aside.
fn prefix_of(text: &str, phrases: &[&str], end: bool) -> Match {
    let lower = text.to_lowercase();
    if lower.len() != text.len() {
        return Match::No;
    }
    for phrase in phrases {
        if lower.starts_with(phrase) {
            return Match::Whole(phrase.len());
        }
    }
    if !end && !lower.is_empty() && phrases.iter().any(|p| p.starts_with(&lower)) {
        return Match::Undecided;
    }
    if !end && lower.is_empty() {
        return Match::Undecided;
    }
    Match::No
}

/// A thinking sound at the start ("Hmm", "Um", "Uh", "Erm", letters repeated), with the comma, ellipsis, full stop and
/// spaces after it.
fn thinking(text: &str, end: bool) -> Match {
    let letters: String = text.chars().take_while(|c| c.is_ascii_alphabetic()).collect();
    if letters.is_empty() {
        return if !end && text.is_empty() { Match::Undecided } else { Match::No };
    }
    let lower = letters.to_ascii_lowercase();
    let sound = |first: &[char], second: &[char]| {
        let mut chars = lower.chars().peekable();
        let mut a = 0;
        while chars.peek().is_some_and(|c| first.contains(c)) {
            chars.next();
            a += 1;
        }
        let mut b = 0;
        while chars.peek().is_some_and(|c| second.contains(c)) {
            chars.next();
            b += 1;
        }
        (a > 0, b > 0, chars.next().is_none())
    };
    let shapes = [sound(&['h'], &['m']), sound(&['u'], &['m']), sound(&['u'], &['h']), sound(&['e'], &['r', 'm'])];
    let full = shapes.iter().any(|(a, b, whole)| *a && *b && *whole) && (lower != "er");
    let partial = shapes.iter().any(|(a, _, whole)| *a && *whole);
    let after = &text[letters.len()..];
    if after.is_empty() {
        return if end { if full { Match::Whole(text.len()) } else { Match::No } } else if full || partial { Match::Undecided } else { Match::No };
    }
    if !full {
        return Match::No;
    }
    // What follows the sound: a comma, an ellipsis, a full stop or a space, then spaces.
    let mut len = letters.len();
    let mut rest = after;
    let mut marked = false;
    loop {
        if let Some(next) = rest.strip_prefix(',').or_else(|| rest.strip_prefix('…')).or_else(|| rest.strip_prefix('.')) {
            len += rest.len() - next.len();
            rest = next;
            marked = true;
            continue;
        }
        if let Some(c) = rest.chars().next()
            && c.is_whitespace()
        {
            len += c.len_utf8();
            rest = &rest[c.len_utf8()..];
            marked = true;
            continue;
        }
        break;
    }
    if !marked {
        return Match::No;
    }
    if rest.is_empty() && !end {
        return Match::Undecided;
    }
    Match::Whole(len)
}

/// A first sentence that only praises, with its full stop or exclamation mark.
fn praise(text: &str, end: bool) -> Match {
    let lower = text.to_lowercase();
    if lower.len() != text.len() {
        return Match::No;
    }
    for phrase in PRAISE {
        if let Some(after) = lower.strip_prefix(phrase) {
            return match after.chars().next() {
                Some('.' | '!') => Match::Whole(phrase.len() + 1),
                None if !end => Match::Undecided,
                _ => Match::No,
            };
        }
    }
    if !end && (lower.is_empty() || PRAISE.iter().any(|p| p.starts_with(&lower))) {
        return Match::Undecided;
    }
    Match::No
}

/// `text` with a capital at its start, when its first word is all lower case.
fn capitalized(text: &str) -> String {
    let word: String = text.chars().take_while(|c| c.is_alphanumeric() || *c == '\'' || *c == '’').collect();
    let mut chars = text.chars();
    match chars.next() {
        Some(first) if first.is_lowercase() && !word.chars().any(char::is_uppercase) => first.to_uppercase().chain(chars).collect(),
        _ => text.to_owned(),
    }
}

fn is_quote(c: char) -> bool {
    matches!(c, '"' | '“' | '”')
}

/// Whether a word may change once more follows it: a digit at its end ("3" before "-4 weeks"), a mark a rule reads
/// (dash, `&`, `%`, `+`, `~`, `;`, a bracket, a quotation mark, an ellipsis, an arrow), or the start of "e.g.",
/// "i.e.", "etc." or "vs.". A word that ends with a letter, a comma or one full stop is settled.
fn unsettled(word: &str) -> bool {
    let lower = word.to_lowercase();
    let marks = ['-', '—', '–', '&', '%', '+', '~', '≈', ';', '(', ')', '[', ']', '"', '“', '”', '…', '→', '>'];
    lower.ends_with(|c: char| c.is_ascii_digit())
        || lower.contains(marks)
        || lower.ends_with("..")
        // An emoji goes, and the space before it with it at the end.
        || lower.chars().any(is_emoji)
        // As written, in lower case (so "I" is settled at once).
        || ["e.g.", "i.e.", "etc.", "vs."].iter().any(|a| a.starts_with(word))
}

/// Where the pending words may be cut: before the trailing spaces (a mark after them may still take them), and before
/// any word at the end that is not settled, or a bracket that is still open.
fn last_cut(pending: &str, head: &str) -> Option<usize> {
    let mut cut = pending.len();
    loop {
        // An open bracket holds everything from it (up to the longest bracket that becomes commas).
        if let Some(open) = open_bracket(&pending[..cut]) {
            cut = open;
        }
        let trimmed = pending[..cut].trim_end_matches(char::is_whitespace).len();
        if trimmed == 0 {
            return None;
        }
        let start = pending[..trimmed].rfind(char::is_whitespace).map_or(0, |i| i + pending[i..].chars().next().map_or(1, char::len_utf8));
        // A word that began in what was sent is read whole.
        let word = if start == 0 { format!("{head}{}", &pending[..trimmed]) } else { pending[start..trimmed].to_owned() };
        if unsettled(&word) {
            cut = start;
            continue;
        }
        // A range ("3-4") or "5+" waits for the whole word after it: a unit makes the range one, and Urdu and Arabic put
        // "or more" after it.
        let before = pending[..start].trim_end_matches(char::is_whitespace);
        let previous_start = before.rfind(char::is_whitespace).map_or(0, |i| i + before[i..].chars().next().map_or(1, char::len_utf8));
        let previous = &before[previous_start..];
        let plus = previous.strip_suffix('+').is_some_and(|d| !d.is_empty() && d.bytes().all(|b| b.is_ascii_digit()));
        if start > 0 && (is_range(previous) || plus) {
            cut = previous_start;
            continue;
        }
        return Some(trimmed);
    }
}

/// "3-4": one to three digits, a hyphen, one to three digits.
fn is_range(word: &str) -> bool {
    let mut parts = word.splitn(2, '-');
    let digits = |p: Option<&str>| p.is_some_and(|p| (1..=3).contains(&p.len()) && p.bytes().all(|b| b.is_ascii_digit()));
    digits(parts.next()) && digits(parts.next())
}

/// Where a bracket that is still open starts in `text`.
fn open_bracket(text: &str) -> Option<usize> {
    let mut open: Option<usize> = None;
    for (i, c) in text.char_indices() {
        match c {
            '(' | '[' => open = Some(i),
            ')' | ']' => open = None,
            _ => {}
        }
        if open.is_some_and(|o| text[o..i].chars().count() > BRACKET_MAX + 1) {
            open = None;
        }
    }
    open
}

/// The speakable form of a piece of the answer (`last`: the end of the answer's words).
pub fn transform(text: &str, last: bool, continued: bool, script: Script) -> String {
    let mut s: Vec<char> = text.chars().collect();
    s = links(&s);
    s = brackets(&s, continued);
    s = dashes(&s, continued);
    s = ranges(&s, script);
    s = symbols(&s, last, script);
    s = semicolons(&s);
    s = ellipses(&s, last);
    s.retain(|c| !is_emoji(*c));
    let mut out = tidy(&s);
    if last {
        out = out.trim_end().to_owned();
    }
    out
}

fn starts_at(s: &[char], i: usize, word: &str) -> bool {
    let w: Vec<char> = word.chars().collect();
    i + w.len() <= s.len() && s[i..i + w.len()].iter().zip(&w).all(|(a, b)| a.to_lowercase().eq(b.to_lowercase()))
}

/// `[text](http…)` → text.
fn links(s: &[char]) -> Vec<char> {
    let mut out = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        if s[i] == '['
            && let Some(close) = s[i + 1..].iter().position(|c| *c == ']').map(|p| i + 1 + p)
            && close > i + 1
            && s.get(close + 1) == Some(&'(')
            && (starts_at(s, close + 2, "http://") || starts_at(s, close + 2, "https://"))
            && let Some(end) = s[close + 2..].iter().position(|c| *c == ')' || c.is_whitespace()).map(|p| close + 2 + p)
            && s[end] == ')'
        {
            out.extend_from_slice(&s[i + 1..close]);
            i = end + 1;
            continue;
        }
        out.push(s[i]);
        i += 1;
    }
    out
}

/// A stage direction in brackets goes; other round brackets become commas (the language line is not here).
fn brackets(s: &[char], continued: bool) -> Vec<char> {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        let (open, close_char) = match s[i] {
            '(' => ('(', ')'),
            '[' => ('[', ']'),
            _ => {
                out.push(s[i]);
                i += 1;
                continue;
            }
        };
        let close = s[i + 1..].iter().take(BRACKET_MAX + 1).position(|c| *c == close_char || *c == open).map(|p| i + 1 + p);
        let Some(close) = close.filter(|c| s[*c] == close_char && *c > i + 1) else {
            out.push(s[i]);
            i += 1;
            continue;
        };
        let inner: String = s[i + 1..close].iter().collect();
        if STAGE.contains(&inner.trim().to_lowercase().as_str()) {
            while out.last().is_some_and(|c| *c == ' ') {
                out.pop();
            }
            i = close + 1;
            continue;
        }
        if open == '[' {
            out.push(s[i]);
            i += 1;
            continue;
        }
        while out.last().is_some_and(|c| *c == ' ') {
            out.pop();
        }
        if continued || !out.is_empty() {
            out.push(',');
            out.push(' ');
        }
        out.extend(inner.trim().chars());
        out.push(',');
        i = close + 1;
    }
    out
}

/// " — ", " – " and a spaced " - " become ", "; "—" between letters too.
fn dashes(s: &[char], continued: bool) -> Vec<char> {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        let c = s[i];
        if matches!(c, '—' | '–' | '-') && i > 0 && s[i - 1] == ' ' && s.get(i + 1) == Some(&' ') && (continued || out.len() > 1) {
            while out.last() == Some(&' ') {
                out.pop();
            }
            out.push(',');
            out.push(' ');
            i += 2;
            continue;
        }
        if c == '—' && i > 0 && s[i - 1].is_alphabetic() && s.get(i + 1).is_some_and(|n| n.is_alphabetic()) {
            out.push(',');
            out.push(' ');
            i += 1;
            continue;
        }
        out.push(c);
        i += 1;
    }
    out
}

/// "3-4 weeks" → "3 to 4 weeks": one to three digits on each side, a space or a letter after; dates and phone numbers
/// (longer runs, or more hyphens) stay.
fn ranges(s: &[char], script: Script) -> Vec<char> {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        if s[i].is_ascii_digit() && (i == 0 || !(s[i - 1].is_alphanumeric() || matches!(s[i - 1], '-' | '.' | '/' | ':'))) {
            let a = s[i..].iter().take_while(|c| c.is_ascii_digit()).count();
            let dash = i + a;
            if (1..=3).contains(&a) && s.get(dash) == Some(&'-') {
                let b = s[dash + 1..].iter().take_while(|c| c.is_ascii_digit()).count();
                let after = s.get(dash + 1 + b);
                // A unit after it ("3-4 weeks", "10-20%"): a score or a date stays as it is.
                let unit = match after {
                    Some('%') => true,
                    Some(' ') => {
                        let word: String = s[dash + 2 + b..].iter().take_while(|c| c.is_alphabetic()).collect::<String>().to_lowercase();
                        UNITS.contains(&word.as_str())
                    }
                    _ => false,
                };
                if (1..=3).contains(&b) && unit {
                    out.extend_from_slice(&s[i..dash]);
                    out.extend(script.words()[4].chars());
                    out.extend_from_slice(&s[dash + 1..dash + 1 + b]);
                    i = dash + 1 + b;
                    continue;
                }
            }
            out.extend_from_slice(&s[i..i + a]);
            i += a;
            continue;
        }
        out.push(s[i]);
        i += 1;
    }
    out
}

/// & → and, N% → N percent, ~N or ≈N → about N, N+ years → N or more years, → or -> → to, e.g. → for example,
/// i.e. → that is, etc. → and so on, vs. → versus.
fn symbols(s: &[char], last: bool, script: Script) -> Vec<char> {
    let [and, percent, about, or_more, _, arrow] = script.words();
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let boundary = |i: usize| i == 0 || !s[i - 1].is_alphanumeric();
    let mut i = 0;
    while i < s.len() {
        let c = s[i];
        if c == '&' && i > 0 && s[i - 1] == ' ' && s.get(i + 1) == Some(&' ') {
            out.extend(and.chars());
            // Arabic writes و joined to the next word.
            i += if script == Script::Arabic { 2 } else { 1 };
            continue;
        }
        if c == '%' && i > 0 && (s[i - 1].is_ascii_digit() || s[i - 1] == ' ' && i > 1 && s[i - 2].is_ascii_digit()) {
            if out.last() == Some(&' ') {
                out.pop();
            }
            out.extend(percent.chars());
            i += 1;
            continue;
        }
        if matches!(c, '~' | '≈') && boundary(i) {
            let digit = if s.get(i + 1) == Some(&' ') { i + 2 } else { i + 1 };
            if s.get(digit).is_some_and(char::is_ascii_digit) {
                out.extend(about.chars());
                i = digit;
                continue;
            }
        }
        if c.is_ascii_digit() && boundary(i) {
            let n = s[i..].iter().take_while(|c| c.is_ascii_digit()).count();
            if s.get(i + n) == Some(&'+') && s.get(i + n + 1) == Some(&' ') {
                out.extend_from_slice(&s[i..i + n]);
                // Urdu and Arabic say the unit first: "5 سال یا زیادہ", "5 سنوات أو أكثر".
                let word = s[i + n + 2..].iter().take_while(|c| c.is_alphabetic()).count();
                if script != Script::Latin && word > 0 {
                    out.push(' ');
                    out.extend_from_slice(&s[i + n + 2..i + n + 2 + word]);
                    out.extend(or_more.chars());
                    i += n + 2 + word;
                    continue;
                }
                out.extend(or_more.chars());
                i += n + 1;
                continue;
            }
            out.extend_from_slice(&s[i..i + n]);
            i += n;
            continue;
        }
        if i > 0 && s[i - 1] == ' ' {
            if c == '→' && s.get(i + 1) == Some(&' ') {
                out.extend(arrow.chars());
                i += 1;
                continue;
            }
            if c == '-' && s.get(i + 1) == Some(&'>') && s.get(i + 2) == Some(&' ') {
                out.extend(arrow.chars());
                i += 2;
                continue;
            }
        }
        if boundary(i) && script == Script::Latin {
            let words: [(&str, &str); 4] = [("e.g.", "for example"), ("i.e.", "that is"), ("vs.", "versus"), ("etc.", "and so on")];
            if let Some((from, to)) = words.iter().find(|(from, _)| s[i..].starts_with(&from.chars().collect::<Vec<_>>())) {
                out.extend(to.chars());
                let len = from.chars().count();
                if *from == "etc." {
                    // It ends the sentence when a capital or the end of the answer follows: the full stop stays.
                    let next = s[i + len..].iter().find(|c| !c.is_whitespace());
                    if next.is_some_and(|c| c.is_uppercase()) || next.is_none() && last {
                        out.push('.');
                    }
                }
                i += len;
                continue;
            }
        }
        out.push(c);
        i += 1;
    }
    out
}

/// A semicolon becomes a full stop, and the next word gets a capital when it is all lower case.
fn semicolons(s: &[char]) -> Vec<char> {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let mut capital = false;
    let mut i = 0;
    while i < s.len() {
        let c = s[i];
        if c == ';' {
            out.push('.');
            capital = true;
            i += 1;
            continue;
        }
        if capital && c.is_alphanumeric() {
            capital = false;
            let word: String = s[i..].iter().take_while(|c| c.is_alphanumeric() || **c == '\'' || **c == '’').collect();
            if c.is_lowercase() && !word.chars().any(char::is_uppercase) {
                out.extend(c.to_uppercase());
                i += 1;
                continue;
            }
        } else if capital && !c.is_whitespace() {
            capital = false;
        }
        out.push(c);
        i += 1;
    }
    out
}

/// An ellipsis becomes a comma inside the answer, and a full stop at its end.
fn ellipses(s: &[char], last: bool) -> Vec<char> {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    let mut i = 0;
    while i < s.len() {
        let len = if s[i] == '…' {
            1
        } else if s[i] == '.' && s.get(i + 1) == Some(&'.') && s.get(i + 2) == Some(&'.') {
            3
        } else {
            0
        };
        if len > 0 && i > 0 && !s[i - 1].is_whitespace() {
            let rest = &s[i + len..];
            if rest.iter().all(|c| c.is_whitespace()) {
                if last {
                    out.push('.');
                    i += len;
                    continue;
                }
            } else if rest.first().is_some_and(|c| c.is_whitespace()) {
                out.push(',');
                i += len;
                continue;
            }
        }
        out.push(s[i]);
        i += 1;
    }
    out
}

fn is_emoji(c: char) -> bool {
    matches!(c as u32, 0x1F300..=0x1FAFF | 0x1F000..=0x1F2FF | 0x2600..=0x26FF | 0x2700..=0x27BF | 0xFE0F | 0x200D)
}

/// One space between words, none before a comma, full stop, question mark or exclamation mark, and no comma right
/// before a full stop.
fn tidy(s: &[char]) -> String {
    let mut out: Vec<char> = Vec::with_capacity(s.len());
    for &c in s {
        if c == ' ' && out.last() == Some(&' ') {
            continue;
        }
        if matches!(c, ',' | '.' | '!' | '?') {
            while out.last() == Some(&' ') {
                out.pop();
            }
            if c != ',' && out.last() == Some(&',') {
                out.pop();
            }
            if c == ',' && out.last() == Some(&',') {
                continue;
            }
        }
        out.push(c);
    }
    out.into_iter().collect()
}

#[cfg(test)]
mod tests {
    use super::Spoken;

    fn spoken(text: &str) -> String {
        let mut s = Spoken::default();
        let mut out = s.feed(text);
        out.push_str(&s.finish());
        out
    }

    #[test]
    fn the_research_cases() {
        for (from, to) in [
            ("Answer: One month.", "One month."),
            ("\"Three weeks, I'd say.\"", "Three weeks, I'd say."),
            ("That's a great question. I'd start with the slow queries.", "I'd start with the slow queries."),
            ("Great question! Five years, mostly Laravel.", "Five years, mostly Laravel."),
            ("It's fast — and it's cheap.", "It's fast, and it's cheap."),
            ("It took 3-4 weeks.", "It took 3 to 4 weeks."),
            ("It's quick; it's cheap.", "It's quick. It's cheap."),
            ("I worked at Tamarind (a delivery app) for four years.", "I worked at Tamarind, a delivery app, for four years."),
            ("We cut costs by 30% & time by half.", "We cut costs by 30 percent and time by half."),
            ("It took ~2 weeks, e.g. for the cart.", "It took about 2 weeks, for example for the cart."),
            ("I have 5+ years of React.", "I have 5 or more years of React."),
            ("We shipped it on time 🎉", "We shipped it on time"),
            ("(laughs) Yes, that was a hard week.", "Yes, that was a hard week."),
            ("Check [the docs](https://example.com) first.", "Check the docs first."),
            ("Hmm, four years, mostly Laravel.", "Four years, mostly Laravel."),
            ("Um… I'd say about a month.", "I'd say about a month."),
        ] {
            assert_eq!(spoken(from), to, "{from}");
        }
        for same in [
            "It's a follow-up, not a new project.",
            "The score went from 54 to 88.",
            "Absolutely, I'm happy to travel.",
            "Good morning, thanks for having me.",
            "Umbrella insurance is not my area.",
            "From 2023-2025 I was at Bazaar.",
        ] {
            assert_eq!(spoken(same), same);
        }
    }
}

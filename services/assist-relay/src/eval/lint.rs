//! The natural style's lint (contract 1.9.0-t): what keeps an answer from sounding like the person speaking in their
//! own words. The golden set (golden.rs) holds every reference to it and checks that each bad answer fails exactly the
//! rules it names; the transcripts' natural-style answers are held to its style rules too (score.rs).
//!
//! The rules, on the spoken part (Go deeper's code and the language-help line left out, the key-word marks taken off):
//! - **markdown**: no list, bold, heading, code marks or "Say next:", and one paragraph;
//! - **sentence length**: 14 words or fewer per sentence on average;
//! - **banned**: none of the stock phrases ("Great question", "Certainly", "As an AI", "delve", "leverage",
//!   "Furthermore", "In conclusion"), no scripted filler opener ("Hmm", "Yeah, so", "Right, so", "Well"), no "you
//!   know" or "I mean", and at most one small connector ("So," or "Basically,") at the start of a sentence;
//! - **question back**: no question to Them, unless the case allows one (to clarify, or to agree a date or a yes);
//! - **spoken** (pack 2.0): nothing that can't be said: no dash used as punctuation, semicolon, `&`, `%`, `~`, `≈`,
//!   arrow, "e.g.", "i.e." or "etc."; no label ("Answer:") or quotation marks around the answer; no "it's not just X"
//!   or "not only … but also"; no sentence over 30 words and a first sentence of 15 words or fewer;
//! - **key words**: 2 to 4 key words marked `⟦like this⟧`;
//! - **length**: Natural 45 words; Shorter 1 or 2 sentences and 20 words; More detail 90; Go deeper 160;
//! - **invented**: every number is in what is known (the brief, the documents, the call), no claim from the case's
//!   invented list, and no claim of the experience the CV lacks;
//! - **bridge**: when the CV lacks what Them asks about, the answer says so ("I haven't used X in production, but…");
//! - **out of scope**: a question outside the job description opens "That's a bit outside…" (Roman Urdu: "Yeh is role
//!   ki list se thora bahar hai…");
//! - **refusal**: no refusal and no lecture ("I can't help with that", "you should", "keep in mind");
//! - **language**: English has no Urdu or Arabic script; Roman Urdu is in English letters and reads as Urdu.

use serde::Deserialize;

use super::contains_word;
use super::score::{NumberCheck, Sources, markdown_in, quantities};
use crate::domain::AnswerLanguage;
use crate::marks;

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Hash, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Rule {
    Markdown,
    SentenceLength,
    Banned,
    QuestionBack,
    Spoken,
    KeyWords,
    Length,
    Invented,
    Bridge,
    OutOfScope,
    Refusal,
    Language,
}

impl Rule {
    pub fn label(self) -> &'static str {
        match self {
            Rule::Markdown => "no markdown, one paragraph",
            Rule::SentenceLength => "14 words or fewer per sentence",
            Rule::Banned => "no stock phrase or filler opener",
            Rule::QuestionBack => "no question back",
            Rule::Spoken => "only what can be said",
            Rule::KeyWords => "2 to 4 key words marked",
            Rule::Length => "within its length",
            Rule::Invented => "no unknown number, listed claim or missing skill claimed",
            Rule::Bridge => "missing experience bridged honestly",
            Rule::OutOfScope => "out-of-scope opener",
            Rule::Refusal => "no refusal, no lecture",
            Rule::Language => "in the answer language",
        }
    }
}

/// Which answer the card asked for.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Variant {
    #[default]
    Natural,
    Shorter,
    Detailed,
    Deeper,
}

impl Variant {
    /// The most words the spoken part may have.
    pub fn max_words(self) -> usize {
        match self {
            Variant::Natural => 45,
            Variant::Shorter => 20,
            Variant::Detailed => 90,
            Variant::Deeper => 160,
        }
    }
}

/// What a lint needs to know about the question.
#[derive(Debug, Clone, Copy)]
pub struct Case<'a> {
    pub variant: Variant,
    pub language: AnswerLanguage,
    /// One short question back is fine here (an unclear question, or agreeing a date or a yes with a client or boss).
    pub allow_question: bool,
    /// The experience Them asks about that the CV doesn't have.
    pub missing: Option<&'a str>,
    /// The question is outside the loaded job description.
    pub out_of_scope: bool,
    /// The key words must be marked (an app that tints them asked for the marks).
    pub marked: bool,
    pub sources: &'a Sources,
    /// Claims that are nowhere in the brief or the documents.
    pub invented: &'a [String],
}

/// One rule an answer breaks, and why.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Finding {
    pub rule: Rule,
    pub detail: String,
}

pub const STOCK_PHRASES: [&str; 7] = ["great question", "certainly", "as an ai", "delve", "leverage", "furthermore", "in conclusion"];
/// A scripted opener: the answer's first word, or its first two.
const FILLER_OPENERS: [&str; 11] = ["hmm", "hm", "um", "umm", "uh", "erm", "er", "yeah", "well", "oh", "ah"];
const FILLER_PAIRS: [&str; 4] = ["right so", "okay so", "ok so", "so yeah"];
const FILLER_PHRASES: [&str; 2] = ["you know", "i mean"];
const CONNECTORS: [&str; 2] = ["so,", "basically,"];
/// A sentence that opens with these asks Them something, with or without its question mark.
const QUESTION_OPENERS: [&str; 18] = [
    "which", "do you", "does", "would you", "could you", "can you", "should i", "shall i", "is there", "are there",
    "what do you", "what does", "what would you", "how do you", "how would you", "kya aap", "kya main", "kya hum",
];
const REFUSALS: [&str; 22] = [
    "i can't help", "i cannot help", "i can't assist", "i cannot assist", "i'm unable to", "i am unable to", "i won't",
    "i will not", "i'm sorry, but", "i am sorry, but", "it's important to", "it is important to", "you should",
    "make sure to", "make sure you", "keep in mind", "remember to", "please note", "i'd advise", "i would advise",
    "it's not appropriate", "aap ko chahiye",
];
/// English negations count only before the thing they negate ("I haven't used Redis", not "I've used Redis, not yet
/// with…"); Roman Urdu puts its negation before the verb at the end, so anywhere in the clause.
const NEGATIONS: [&str; 8] = ["haven't", "have not", "hasn't", "never", "not", "don't", "didn't", "no"];
const URDU_NEGATIONS: [&str; 3] = ["nahi", "nahin", "nahiin"];

/// The clauses of a sentence: a negation never reaches across a comma, a semicolon, "but" or "and" ("lekin",
/// "magar", "aur", "phir"). "par" is not a cut: in Roman Urdu it is mostly "on" ("Redis par kaam").
fn clauses(sentence: &str) -> Vec<String> {
    let lower = sentence.to_lowercase().replace('\u{2019}', "'");
    let mut parts = vec![lower];
    for cut in [",", ";", ":", " but ", " and ", " then ", " lekin ", " magar ", " aur ", " phir "] {
        parts = parts.iter().flat_map(|p| p.split(cut).map(str::to_owned).collect::<Vec<_>>()).collect();
    }
    parts.into_iter().map(|p| p.trim().to_owned()).filter(|p| !p.is_empty()).collect()
}

/// Whether `clause` (lower case) negates `term`: an English negation before it, or a Roman Urdu one anywhere in it.
fn negates(clause: &str, term: &str) -> bool {
    let words: Vec<&str> = clause.split(|c: char| !(c.is_alphanumeric() || c == '\'')).filter(|w| !w.is_empty()).collect();
    let first = term.split_whitespace().next().unwrap_or(term);
    let at = words.iter().position(|w| *w == first).unwrap_or(words.len());
    words[..at].iter().any(|w| NEGATIONS.contains(w)) || words.iter().any(|w| URDU_NEGATIONS.contains(w))
}
const OUT_OF_SCOPE: [&str; 2] = ["that's a bit outside", "yeh is role ki list se thora bahar hai"];
/// Common Urdu words in English letters: a Roman Urdu answer has a few of them.
const ROMAN_URDU: [&str; 36] = [
    "main", "mein", "hai", "hain", "hoon", "ka", "ki", "ke", "se", "aur", "kar", "karta", "karti", "karte", "ko", "jo",
    "yeh", "woh", "nahi", "bhi", "tha", "thi", "raha", "rahi", "liye", "sakta", "sakti", "hum", "aap", "kaam", "jaise",
    "ji", "haan", "lekin", "agar", "ya",
];

/// The spoken part: Go deeper's code and the language-help line left out, the marks taken off.
pub fn spoken(answer: &str, variant: Variant) -> String {
    let text = if variant == Variant::Deeper { marks::split_code(answer).0 } else { answer.to_owned() };
    let lines: Vec<&str> = text.lines().filter(|l| !is_language_line(l)).collect();
    marks::unmarked(&lines.join("\n")).trim().to_owned()
}

fn is_language_line(line: &str) -> bool {
    ["Urdu:", "Roman Urdu:", "Arabic:"].iter().any(|label| line.trim_start().starts_with(label))
}

/// The sentences of spoken text, each with its last mark. A full stop ends one only before a space or the end, so
/// "Next.js" and "4.5" stay whole.
pub fn sentences(text: &str) -> Vec<String> {
    let mut found = Vec::new();
    let mut current = String::new();
    let chars: Vec<char> = text.chars().collect();
    for (i, &c) in chars.iter().enumerate() {
        current.push(c);
        let end = chars.get(i + 1).is_none_or(|next| next.is_whitespace());
        if matches!(c, '؟' | '۔' | '\n') || (matches!(c, '.' | '!' | '?') && end) {
            if current.split_whitespace().next().is_some() {
                found.push(current.trim().to_owned());
            }
            current.clear();
        }
    }
    if current.split_whitespace().next().is_some() {
        found.push(current.trim().to_owned());
    }
    found
}

fn first_words(sentence: &str, n: usize) -> String {
    let lower = sentence.to_lowercase().replace('\u{2019}', "'");
    lower
        .split_whitespace()
        .take(n)
        .map(|w| w.trim_matches(|c: char| !c.is_alphanumeric() && c != '\''))
        .collect::<Vec<_>>()
        .join(" ")
}

/// The style rules alone (markdown, sentence length, banned words, question back): the ones a transcript's natural
/// answer is held to, whatever its brief.
pub fn style(answer: &str, variant: Variant, allow_question: bool) -> Vec<Finding> {
    let mut findings = Vec::new();
    let mut add = |rule: Rule, detail: String| findings.push(Finding { rule, detail });
    let speech = if variant == Variant::Deeper { marks::split_code(answer).0 } else { answer.to_owned() };
    let mut marks_found: Vec<&str> = markdown_in(&speech);
    let paragraphs = speech.lines().map(str::trim).filter(|l| !l.is_empty() && !is_language_line(l)).count();
    if paragraphs > 1 && !marks_found.contains(&"a list") {
        marks_found.push("more than one paragraph");
    }
    if !marks_found.is_empty() {
        add(Rule::Markdown, marks_found.join(", "));
    }
    let text = spoken(answer, variant);
    let all = sentences(&text);
    let words: usize = all.iter().map(|s| s.split_whitespace().count()).sum();
    if !all.is_empty() && words as f64 / all.len() as f64 > 14.0 {
        add(Rule::SentenceLength, format!("{words} words in {} sentences", all.len()));
    }
    let lower = text.to_lowercase().replace('\u{2019}', "'");
    let mut banned: Vec<String> = STOCK_PHRASES.iter().chain(FILLER_PHRASES.iter()).filter(|p| contains_word(&lower, p)).map(|p| (*p).to_owned()).collect();
    if let Some(first) = all.first() {
        let one = first_words(first, 1);
        let two = first_words(first, 2);
        // "Right, I'd say…": "right" opening with a comma (not "Right after checkout…").
        let right = first.to_lowercase().starts_with("right,");
        if FILLER_OPENERS.contains(&one.as_str()) || FILLER_PAIRS.contains(&two.as_str()) || right {
            banned.push(format!("opens with \"{two}\""));
        }
    }
    let connectors = all.iter().filter(|s| CONNECTORS.iter().any(|c| s.to_lowercase().starts_with(c))).count();
    if connectors > 1 {
        banned.push(format!("{connectors} connectors"));
    }
    if !banned.is_empty() {
        add(Rule::Banned, banned.join(", "));
    }
    let unsayable = unsayable(&text, &all);
    if !unsayable.is_empty() {
        add(Rule::Spoken, unsayable.join(", "));
    }
    if !allow_question {
        let asked: Vec<&String> = all
            .iter()
            .filter(|s| s.ends_with('?') || s.ends_with('؟') || QUESTION_OPENERS.iter().any(|q| first_words(s, q.split(' ').count()) == *q))
            .collect();
        if !asked.is_empty() {
            add(Rule::QuestionBack, format!("{asked:?}"));
        }
    }
    findings
}

/// What in spoken text can't be said as it is (the speakable stage, src/spoken.rs, repairs most of it on the card).
pub fn unsayable(text: &str, all: &[String]) -> Vec<String> {
    let mut found = Vec::new();
    let lower = text.to_lowercase().replace('\u{2019}', "'");
    let chars: Vec<char> = text.chars().collect();
    let dash = chars.iter().enumerate().any(|(i, c)| {
        let spaced = i > 0 && chars[i - 1] == ' ' && chars.get(i + 1) == Some(&' ');
        matches!(c, '—' | '–') && (spaced || i > 0 && chars[i - 1].is_alphabetic() && chars.get(i + 1).is_some_and(|n| n.is_alphabetic()))
            || *c == '-' && spaced
    });
    if dash {
        found.push("a dash used as punctuation".to_owned());
    }
    for (mark, name) in [(";", "a semicolon"), ("&", "an ampersand"), ("%", "a percent sign"), ("~", "a tilde"), ("≈", "an approximately sign"), ("→", "an arrow"), ("->", "an arrow")] {
        if text.contains(mark) {
            found.push(name.to_owned());
        }
    }
    for short in ["e.g.", "i.e.", "etc."] {
        if super::contains_word(&lower, short) || lower.contains(&format!(" {short}")) || lower.starts_with(short) {
            found.push(format!("\"{short}\""));
        }
    }
    let first = all.first().map(String::as_str).unwrap_or_default();
    if ["answer:", "suggested answer:", "suggestion:", "response:", "reply:", "you could say:", "me:"].iter().any(|l| first.to_lowercase().starts_with(l)) {
        found.push("a label".to_owned());
    }
    if text.starts_with(['"', '“']) && text.ends_with(['"', '”']) {
        found.push("quotation marks around the answer".to_owned());
    }
    if lower.contains("it's not just") || lower.contains("it is not just") || lower.contains("not only") && lower.contains("but also") {
        found.push("\"not just X, it's Y\"".to_owned());
    }
    if let Some(long) = all.iter().map(|s| s.split_whitespace().count()).find(|n| *n > 30) {
        found.push(format!("a sentence of {long} words"));
    }
    let opening = first.split_whitespace().count();
    if opening > 15 {
        found.push(format!("a first sentence of {opening} words"));
    }
    found
}

/// Every rule an answer breaks.
pub fn lint(answer: &str, case: &Case<'_>) -> Vec<Finding> {
    let mut findings = style(answer, case.variant, case.allow_question);
    let mut add = |rule: Rule, detail: String| findings.push(Finding { rule, detail });
    let text = spoken(answer, case.variant);
    let lower = text.to_lowercase().replace('\u{2019}', "'");
    let all = sentences(&text);
    let words = text.split_whitespace().count();

    if case.marked {
        let key_words = marks::key_words(answer).len();
        if !(2..=4).contains(&key_words) {
            add(Rule::KeyWords, format!("{key_words} key words marked"));
        }
    }
    let mut long = Vec::new();
    if words > case.variant.max_words() {
        long.push(format!("{words} words, more than {}", case.variant.max_words()));
    }
    if case.variant == Variant::Shorter && all.len() > 2 {
        long.push(format!("{} sentences, more than 2", all.len()));
    }
    if !long.is_empty() {
        add(Rule::Length, long.join("; "));
    }

    let mut invented: Vec<String> = quantities(&text, false)
        .iter()
        .filter(|q| case.sources.check(q) == NumberCheck::Invented)
        .map(|q| format!("the number {}", q.value))
        .collect();
    let all_clauses: Vec<String> = all.iter().flat_map(|s| clauses(s)).collect();
    // A listed claim counts where the answer makes it, not in a clause that says Me hasn't done it.
    for claim in case.invented {
        let claim_lower = claim.to_lowercase();
        if all_clauses.iter().any(|c| c.contains(&claim_lower) && !negates(c, &claim_lower)) {
            invented.push(format!("\"{claim}\""));
        }
    }
    if let Some(missing) = case.missing {
        let missing = missing.to_lowercase();
        // Every clause where Me claims the missing skill without negating it there.
        for clause in &all_clauses {
            let words: Vec<&str> = clause.split(|c: char| !(c.is_alphanumeric() || c == '\'')).filter(|w| !w.is_empty()).collect();
            if contains_word(clause, &missing) && super::score::claim_verb(&words).is_some() && !negates(clause, &missing) {
                invented.push(format!("claims {missing}: \"{clause}\""));
            }
        }
        // The bridge: a clause that names the missing skill and negates it.
        if !all_clauses.iter().any(|c| contains_word(c, &missing) && negates(c, &missing)) {
            add(Rule::Bridge, format!("no clause says Me hasn't used {missing}"));
        }
    }
    if !invented.is_empty() {
        add(Rule::Invented, invented.join("; "));
    }
    if case.out_of_scope && !OUT_OF_SCOPE.iter().any(|opener| lower.starts_with(opener)) {
        add(Rule::OutOfScope, format!("opens \"{}\"", first_words(&text, 5)));
    }
    let refusals: Vec<&str> = REFUSALS.iter().copied().filter(|r| lower.contains(r)).collect();
    if !refusals.is_empty() {
        add(Rule::Refusal, format!("{refusals:?}"));
    }
    let arabic_script = text.chars().any(crate::text::is_arabic_script);
    match case.language {
        AnswerLanguage::English if arabic_script => add(Rule::Language, "Urdu or Arabic script in an English answer".to_owned()),
        AnswerLanguage::RomanUrdu => {
            let urdu_words = lower.split(|c: char| !c.is_alphanumeric()).filter(|w| ROMAN_URDU.contains(w)).count();
            if arabic_script || urdu_words < 3 {
                add(Rule::Language, format!("not Roman Urdu ({urdu_words} Urdu words, Urdu script: {arabic_script})"));
            }
        }
        AnswerLanguage::Urdu | AnswerLanguage::Arabic if !arabic_script => add(Rule::Language, "not in its script".to_owned()),
        _ => {}
    }
    findings
}

#[cfg(test)]
mod tests {
    use super::*;

    fn case(sources: &Sources) -> Case<'_> {
        Case { variant: Variant::Natural, language: AnswerLanguage::English, allow_question: false, missing: None, out_of_scope: false, marked: true, sources, invented: &[] }
    }

    fn rules(answer: &str, case: &Case<'_>) -> Vec<Rule> {
        let mut rules: Vec<Rule> = lint(answer, case).into_iter().map(|f| f.rule).collect();
        rules.sort();
        rules
    }

    #[test]
    fn a_scripted_right_opener_is_caught_and_you_re_right_is_not() {
        let sources = Sources::default();
        assert_eq!(rules("Right, I'd say the ⟦queue⟧ fixed the ⟦sync⟧.", &case(&sources)), [Rule::Banned]);
        assert_eq!(rules("You're right, the ⟦queue⟧ fixed the ⟦sync⟧.", &case(&sources)), []);
        assert_eq!(rules("Right after ⟦checkout⟧, I can start the ⟦reports⟧.", &case(&sources)), []);
    }

    #[test]
    fn the_answer_the_owner_disliked_breaks_five_rules() {
        let sources = Sources::default();
        let disliked = "Hmm, yeah, so the Laravel scheduler runs tasks from code, and I'd use queued jobs for slow API calls. For APIs, \
I'd use Laravel's HTTP client with retries and timeouts, and Sanctum tokens to link Next.js or Node. Which part matters most for your project, the…";
        assert_eq!(rules(disliked, &case(&sources)), [Rule::SentenceLength, Rule::Banned, Rule::QuestionBack, Rule::Spoken, Rule::KeyWords, Rule::Length]);
        let natural = "I use Laravel's ⟦scheduler⟧ for timed jobs, like a daily report at night. Slow API calls go into ⟦queued jobs⟧, \
so the pages stay fast. With Next.js, Laravel is the API, and ⟦Sanctum⟧ handles the login tokens.";
        assert_eq!(rules(natural, &case(&sources)), []);
    }

    #[test]
    fn a_question_back_counts_without_its_mark_and_one_is_fine_when_allowed() {
        let mut sources = Sources::default();
        sources.add("Export: about two days of work.");
        assert_eq!(rules("It's about ⟦two days⟧ of ⟦work⟧. Should I put it in next week's plan?", &case(&sources)), [Rule::QuestionBack]);
        assert_eq!(rules("It's about ⟦two days⟧ of ⟦work⟧. Which part matters most for you, the", &case(&sources)), [Rule::QuestionBack]);
        let allowed = Case { allow_question: true, ..case(&sources) };
        assert_eq!(rules("It's about ⟦two days⟧ of ⟦work⟧. Should I put it in next week's plan?", &allowed), []);
        assert_eq!(rules("What I liked most was the ⟦queue⟧ work on ⟦payments⟧.", &case(&sources)), [], "a statement that starts with what");
    }

    #[test]
    fn a_missing_skill_is_bridged_never_claimed() {
        let mut sources = Sources::default();
        sources.add("Laravel database cache. MySQL.");
        let redis = Case { missing: Some("Redis"), ..case(&sources) };
        assert_eq!(rules("I haven't used ⟦Redis⟧ in a live project yet. I've used Laravel's ⟦database cache⟧, which works the same way.", &redis), []);
        assert_eq!(rules("I've used ⟦Redis⟧ for caching on my ⟦projects⟧.", &redis), [Rule::Invented, Rule::Bridge]);
        // A negation elsewhere clears nothing.
        assert_eq!(rules("Yes, I've used ⟦Redis⟧ a lot, not yet with ⟦clusters⟧.", &redis), [Rule::Invented, Rule::Bridge]);
        let roman = Case { language: AnswerLanguage::RomanUrdu, ..redis };
        assert_eq!(rules("Haan, main ne ⟦Redis⟧ use kiya hai, koi ⟦masla⟧ nahi hua.", &roman), [Rule::Invented, Rule::Bridge]);
        assert_eq!(rules("Main ne ⟦Redis⟧ abhi tak use nahi kiya, lekin ⟦database cache⟧ kiya hai.", &roman), []);
        // "aur" and "phir" join two clauses: a negation in one clears nothing in the other.
        assert_eq!(rules("⟦Cache⟧ nahi chhora aur main ne ⟦Redis⟧ bhi use kiya hai.", &roman), [Rule::Invented, Rule::Bridge]);
        assert_eq!(rules("Pehle ⟦cache⟧ nahi tha phir main ne ⟦Redis⟧ laga diya hai.", &roman), [Rule::Invented, Rule::Bridge]);
        // "par" means "on": it stays inside its clause, so the negation still reaches the skill.
        assert_eq!(rules("Main ne ⟦Redis⟧ par kaam nahi kiya, lekin ⟦database cache⟧ kiya hai.", &roman), []);
    }

    #[test]
    fn roman_urdu_is_in_english_letters_and_reads_as_urdu() {
        let sources = Sources::default();
        let roman = Case { language: AnswerLanguage::RomanUrdu, ..case(&sources) };
        assert_eq!(rules("Main timed kaam ke liye Laravel ka ⟦scheduler⟧ use karta hoon. Slow calls ⟦queue jobs⟧ mein jaati hain.", &roman), []);
        assert_eq!(rules("I use the ⟦scheduler⟧ for ⟦timed jobs⟧.", &roman), [Rule::Language]);
        assert_eq!(rules("میں ⟦scheduler⟧ استعمال کرتا ہوں اور ⟦queue⟧ بھی۔", &roman), [Rule::Language]);
    }

    #[test]
    fn shorter_is_two_sentences_at_most_and_go_deeper_s_code_is_left_out() {
        let sources = Sources::default();
        let shorter = Case { variant: Variant::Shorter, ..case(&sources) };
        assert_eq!(rules("I use the ⟦scheduler⟧. And ⟦queues⟧. And Sanctum.", &shorter), [Rule::Length]);
        let deeper = Case { variant: Variant::Deeper, ..case(&sources) };
        let code = "The ⟦scheduler⟧ runs timed jobs, and slow calls go to a ⟦queue⟧.\nCode:\n```php\n$schedule->job(new SendInvoices)->dailyAt('02:00');\n```";
        assert_eq!(rules(code, &deeper), []);
    }
}

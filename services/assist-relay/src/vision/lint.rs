//! The screen-help lint: what an answer must be before it reaches the card. The spoken part is Natural speech (no
//! markdown, no code, first person, short sentences, 2 to 4 ⟦key words⟧, none of the stock phrases), code is in the
//! code blocks only, a change is planned and carries the honest caveat, and no file name appears that the picture, the
//! question or the call doesn't show (or the plan doesn't mark new).

use std::collections::BTreeSet;

use serde::Deserialize;

use super::{Intent, ScreenAnswer, file_names, key_words, name_in, sentences};

#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Hash, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Problem {
    /// The answer's kind is not the one the question asked for.
    Intent,
    /// Markdown in the spoken part: bold, ticks, headings, list markers, tables, line breaks.
    SpokenMarkdown,
    /// Code in the spoken part: braces, arrows, `$variables`, statements, SQL.
    CodeInSay,
    /// Code missing where the case needs it (or fewer files than it needs), or present where it must not be.
    CodeField,
    /// The code's language is not the one the brief or the screen uses.
    Language,
    /// A file name (said, in where, a plan, a file hint or what to open) that nothing shows and no plan marks new.
    InventedFile,
    /// A change without a plan, or a plan that leaves out a file the code goes in.
    Plan,
    /// The picture is not enough and the answer doesn't ask for the next step (open a file, scroll) it needs.
    NextStep,
    /// A change that doesn't end with the closing sentence and its estimate, or that sentence on anything else.
    Caveat,
    /// Not 2 to 4 ⟦key words⟧.
    KeyWords,
    /// The spoken part is not in the first person.
    FirstPerson,
    /// A sentence over 25 words, more than 16 on average, or more than 60 words from the model in all.
    SentenceLength,
    /// More sentences than the kind allows (explain 4, change 3, new code 3), besides the relay's own lines.
    SentenceCount,
    /// "Great question", "certainly", "as an AI", "delve"…
    StockPhrase,
    /// The code doesn't parse or run (the eval's sandbox: `sandbox.rs`; never set by `lint`).
    Sandbox,
}

impl Problem {
    pub fn as_str(self) -> &'static str {
        match self {
            Problem::Intent => "intent",
            Problem::SpokenMarkdown => "spoken_markdown",
            Problem::CodeInSay => "code_in_say",
            Problem::CodeField => "code_field",
            Problem::Language => "language",
            Problem::InventedFile => "invented_file",
            Problem::Plan => "plan",
            Problem::NextStep => "next_step",
            Problem::Caveat => "caveat",
            Problem::KeyWords => "key_words",
            Problem::FirstPerson => "first_person",
            Problem::SentenceLength => "sentence_length",
            Problem::SentenceCount => "sentence_count",
            Problem::StockPhrase => "stock_phrase",
            Problem::Sandbox => "sandbox",
        }
    }
}

/// Whether the case needs code.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Need {
    Required,
    #[default]
    Optional,
    None,
}

/// The next step a case needs.
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum NextStep {
    #[default]
    None,
    Open(String),
    Scroll,
}

/// What a case expects of its answer.
#[derive(Debug, Clone, Default)]
pub struct Expectation {
    pub intent: Intent,
    pub code: Need,
    /// Code blocks at least (several files: the chatbot is three).
    pub min_blocks: usize,
    /// The code's language family (`php`, `sql`, `javascript`…): every block in it, JSON and HTML aside.
    pub language: Option<String>,
    pub next: NextStep,
    /// Every file name the answer may use: what the picture shows, and what the question or the call names.
    pub allowed_files: Vec<String>,
}

const STOCK_PHRASES: [&str; 12] = [
    "great question",
    "good question",
    "as an ai",
    "certainly",
    "i hope this helps",
    "absolutely",
    "happy to help",
    "let me know if",
    "delve",
    "leverage",
    "furthermore",
    "in conclusion",
];

const MARKDOWN: [&str; 9] = ["**", "__", "`", "\n", "|", "](", "# ", "\u{2022}", "```"];

const FIRST_PERSON: [&str; 13] = ["i", "i'd", "i'll", "i'm", "i've", "me", "my", "we", "we'd", "we'll", "we're", "our", "let's"];

/// Code in spoken words: marks that no one says out loud.
pub fn has_code(say: &str) -> bool {
    const MARKS: [&str; 13] = ["{", "}", "=>", "->", "::", "()", "</", "/>", "==", " = ", "!=", "&&", "||"];
    if MARKS.iter().any(|mark| say.contains(mark)) {
        return true;
    }
    let chars: Vec<char> = say.chars().collect();
    for (i, c) in chars.iter().enumerate() {
        // `$variable`, and a statement's `;` (after a bracket or quote, or with no space after it).
        if *c == '$' && chars.get(i + 1).is_some_and(|n| n.is_ascii_alphabetic() || *n == '_') {
            return true;
        }
        if *c == ';' {
            let before = i.checked_sub(1).and_then(|j| chars.get(j)).copied().unwrap_or(' ');
            let after = chars.get(i + 1).copied();
            if matches!(before, ')' | ']' | '\'' | '"') || after.is_some_and(|n| !n.is_whitespace()) {
                return true;
            }
        }
    }
    let upper = say.contains("SELECT ") && say.contains(" FROM ");
    upper || say.contains("CREATE TABLE") || say.contains("INSERT INTO")
}

fn words(sentence: &str) -> usize {
    sentence.split_whitespace().count()
}

/// The relay's own lines in what is said: the caveat and the next step.
fn relay_line(sentence: &str) -> bool {
    let l = sentence.to_lowercase();
    l.contains("without going through the whole project")
        || l.starts_with("the logic is right")
        || l.contains("fit it into the whole project and test it")
        || l.starts_with("let me open")
        || l.starts_with("can you open")
        || l.contains("scroll down a little")
}

/// The language family a block's language belongs to.
fn family(language: &str) -> &str {
    match language {
        "js" | "javascript" | "jsx" | "ts" | "typescript" | "tsx" | "node" => "javascript",
        "py" | "python" | "python3" => "python",
        "sql" | "sqlite" | "mysql" | "postgresql" | "postgres" => "sql",
        "php" | "blade" | "laravel" => "php",
        other => other,
    }
}

/// Everything wrong with `answer` for `expect`.
pub fn lint(answer: &ScreenAnswer, expect: &Expectation) -> BTreeSet<Problem> {
    let mut problems = BTreeSet::new();
    let say = answer.say.as_str();
    let lower = say.to_lowercase();
    if expect.intent != Intent::Auto && answer.intent != expect.intent {
        problems.insert(Problem::Intent);
    }
    if MARKDOWN.iter().any(|mark| say.contains(mark)) || say.trim_start().starts_with(['-', '*', '#']) {
        problems.insert(Problem::SpokenMarkdown);
    }
    if has_code(say) {
        problems.insert(Problem::CodeInSay);
    }
    let blocks: Vec<_> = answer.code.iter().filter(|c| !c.code.trim().is_empty()).collect();
    let too_few = blocks.len() < expect.min_blocks.max(usize::from(expect.code == Need::Required));
    if (expect.code != Need::None && too_few) || (expect.code == Need::None && !blocks.is_empty()) {
        problems.insert(Problem::CodeField);
    }
    if let Some(language) = &expect.language
        && blocks.iter().any(|b| !matches!(b.language.as_str(), "json" | "html" | "css" | "text") && family(&b.language) != family(language))
    {
        problems.insert(Problem::Language);
    }
    // New files: the plan's `new` lines, and for new code every block's file.
    let new_files: Vec<&str> = answer
        .plan
        .iter()
        .filter(|p| p.change.to_lowercase().contains("new"))
        .map(|p| p.file.as_str())
        .chain(answer.code.iter().filter(|_| answer.intent == Intent::Write).filter_map(|c| c.file_hint.as_deref()))
        .collect();
    let allowed = format!("{}\n{}", expect.allowed_files.join("\n"), new_files.join("\n"));
    let named = std::iter::once(say)
        .chain(answer.where_.as_deref())
        .chain(answer.plan.iter().map(|p| p.file.as_str()))
        .chain(answer.code.iter().filter_map(|c| c.file_hint.as_deref()))
        .chain(answer.open_next.as_deref());
    if named.flat_map(file_names).any(|name| !name_in(&name, &allowed)) {
        problems.insert(Problem::InventedFile);
    }
    let files_in_code: Vec<&str> = blocks.iter().filter_map(|b| b.file_hint.as_deref()).collect();
    let planned = |file: &str| answer.plan.iter().any(|p| name_in(file, &p.file) || name_in(&p.file, file));
    if (answer.intent == Intent::Change && !blocks.is_empty() && answer.plan.is_empty()) || files_in_code.iter().any(|f| !answer.plan.is_empty() && !planned(f)) {
        problems.insert(Problem::Plan);
    }
    match &expect.next {
        NextStep::Open(file) => {
            let asked = answer.open_next.as_deref().is_some_and(|o| name_in(o, file) || name_in(file, o));
            if !asked || !(lower.contains("open") && name_in(file, say)) {
                problems.insert(Problem::NextStep);
            }
        }
        NextStep::Scroll if !(answer.scroll_down && lower.contains("scroll")) => {
            problems.insert(Problem::NextStep);
        }
        _ => {}
    }
    let closes = lower.trim_end().ends_with("after the call.") && lower.contains("the logic is right. to fit it into the whole project and test it");
    let caveat_needed = answer.intent == Intent::Change;
    if caveat_needed != closes || caveat_needed != answer.estimate.is_some() {
        problems.insert(Problem::Caveat);
    }
    if !(2..=super::MAX_KEY_WORDS).contains(&key_words(say).len()) {
        problems.insert(Problem::KeyWords);
    }
    let all = sentences(say);
    let tokens: Vec<String> = lower.split(|c: char| !(c.is_alphanumeric() || c == '\'')).map(str::to_owned).collect();
    if !tokens.iter().any(|t| FIRST_PERSON.contains(&t.as_str())) {
        problems.insert(Problem::FirstPerson);
    }
    let own: Vec<&String> = all.iter().filter(|s| !relay_line(s)).collect();
    let total: usize = all.iter().map(|s| words(s)).sum();
    let own_words: usize = own.iter().map(|s| words(s)).sum();
    if all.iter().any(|s| words(s) > 25) || (!all.is_empty() && total > 16 * all.len()) || own_words > 60 {
        problems.insert(Problem::SentenceLength);
    }
    let most = match answer.intent {
        Intent::Write | Intent::Change => 3,
        Intent::Auto | Intent::Explain => 4,
    };
    if own.len() > most {
        problems.insert(Problem::SentenceCount);
    }
    if STOCK_PHRASES.iter().any(|phrase| lower.contains(phrase)) {
        problems.insert(Problem::StockPhrase);
    }
    problems
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::vision::{CodeBlock, Estimate, PlanItem};

    fn answer(intent: Intent, say: &str) -> ScreenAnswer {
        ScreenAnswer {
            suggestion_id: "s".into(),
            intent,
            say: say.into(),
            where_: None,
            plan: Vec::new(),
            code: Vec::new(),
            open_next: None,
            scroll_down: false,
            estimate: None,
            truncated: false,
            edits: None,
            looks_left: None,
        }
    }

    fn expect(intent: Intent) -> Expectation {
        Expectation { intent, allowed_files: vec!["app/Http/Controllers/UserController.php".into(), "routes/web.php".into()], ..Expectation::default() }
    }

    fn block(file: Option<&str>, language: &str, code: &str) -> CodeBlock {
        CodeBlock { language: language.into(), code: code.into(), file_hint: file.map(str::to_owned), note: None }
    }

    fn problems(a: &ScreenAnswer, e: &Expectation) -> Vec<Problem> {
        lint(a, e).into_iter().collect()
    }

    #[test]
    fn a_plain_spoken_answer_passes() {
        let ok = answer(Intent::Explain, "I can see the ⟦UserController⟧. It checks the form, then ⟦saves⟧ the user.");
        assert!(problems(&ok, &expect(Intent::Explain)).is_empty(), "{:?}", problems(&ok, &expect(Intent::Explain)));
    }

    #[test]
    fn each_problem_is_named() {
        let e = expect(Intent::Explain);
        let p = |say: &str| problems(&answer(Intent::Explain, say), &e);
        assert_eq!(p("I'd check the **⟦store⟧** ⟦method⟧."), [Problem::SpokenMarkdown]);
        assert_eq!(p("I'd call $request->validate on the ⟦form⟧ ⟦data⟧."), [Problem::CodeInSay]);
        assert_eq!(p("I'd look at app/Models/Invoice.php ⟦first⟧, then ⟦tests⟧."), [Problem::InventedFile]);
        assert_eq!(p("It ⟦saves⟧ the ⟦user⟧."), [Problem::FirstPerson]);
        assert_eq!(p("Great question, I think it ⟦saves⟧ the ⟦user⟧."), [Problem::StockPhrase]);
        assert_eq!(p("I think it saves the user."), [Problem::KeyWords]);
        assert_eq!(problems(&answer(Intent::Write, "I'd ⟦do⟧ ⟦it⟧."), &e), [Problem::Intent]);
        let long = format!("I think {}⟦a⟧ ⟦b⟧.", "it really does save the user ".repeat(6));
        assert_eq!(p(&long), [Problem::SentenceLength]);
        assert_eq!(p("I ⟦one⟧. I ⟦two⟧. I three. I four. I five."), [Problem::SentenceCount]);
        let mut w = expect(Intent::Write);
        w.code = Need::Required;
        assert_eq!(problems(&answer(Intent::Write, "I'd ⟦sum⟧ it by ⟦customer⟧."), &w), [Problem::CodeField]);
        let mut sql = answer(Intent::Write, "I'd ⟦sum⟧ it by ⟦customer⟧.");
        sql.code = vec![block(None, "python", "print(1)")];
        w.language = Some("sql".into());
        assert_eq!(problems(&sql, &w), [Problem::Language]);
        let mut o = expect(Intent::Explain);
        o.next = NextStep::Open("routes/web.php".into());
        assert_eq!(problems(&answer(Intent::Explain, "I can't see the ⟦routes⟧ ⟦here⟧."), &o), [Problem::NextStep]);
    }

    #[test]
    fn a_change_is_planned_and_carries_the_caveat() {
        let file = "app/Http/Controllers/UserController.php";
        let mut change = answer(Intent::Change, "I'd add the ⟦phone⟧ to the ⟦validation⟧.");
        change.code = vec![block(Some(file), "php", "'phone' => ['nullable'],")];
        assert_eq!(problems(&change, &expect(Intent::Change)), [Problem::Plan, Problem::Caveat]);
        change.plan = vec![PlanItem { file: file.into(), change: "+1 line".into() }];
        change.say = format!("{} {}", change.say, Estimate::for_lines(1).caveat());
        change.estimate = Some(Estimate::for_lines(1));
        assert!(problems(&change, &expect(Intent::Change)).is_empty(), "{:?}", problems(&change, &expect(Intent::Change)));
        change.code.push(block(Some("database/migrations/add_phone.php"), "php", "$table->string('phone');"));
        assert_eq!(problems(&change, &expect(Intent::Change)), [Problem::InventedFile, Problem::Plan], "a file nothing shows and the plan leaves out");
        change.plan.push(PlanItem { file: "database/migrations/add_phone.php".into(), change: "new".into() });
        assert!(problems(&change, &expect(Intent::Change)).is_empty(), "a new file the plan names");
    }

    #[test]
    fn code_marks_are_told_from_speech() {
        assert!(!has_code("The logic is right. To fit it into the whole project and test it, I'd need about an hour."));
        assert!(!has_code("Let me open ⟦routes/web.php⟧ first."));
        for code in ["SELECT id FROM users", "foo();", "a => b", "user->name", "Order::with", "{ x }", "x = 1", "<button />"] {
            assert!(has_code(code), "{code}");
        }
    }
}

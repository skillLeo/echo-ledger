//! An Arabic number that an engine wrote in parts, as it is spoken: "5 و70,000" (five and seventy thousand) is 75,000 and
//! "2,000 و800" is 2,800. Only what a caption shows is joined; what the engine wrote stays in the record.
//!
//! Nobody listens again, so the rule is careful: the whole row of parts has to make one number, and nothing around it may
//! say that there are two of them ("between 5 and 70", "clauses 5 and 70"), a time, a date or a list. What can be a time or
//! two amounts ("5 و30", "2,000 و800") is joined only where the words behind it say that it is one ([`surely_one`]). Else
//! the line stays as it was heard, which is never wrong. The table with every case: `data/number_parts.json`; the phone has the same rule
//! (`NumberParts.kt`) and runs the same table.

use std::collections::HashSet;
use std::sync::OnceLock;

use serde_json::Value as J;

/// How many words before a number may say that there are two of them.
const NEAR: usize = 3;
/// How many words on each side of a number may say what one of its parts is for.
const AROUND: usize = 6;

/// `line` with its numbers in one piece, as a caption shows it; None when nothing is joined. `closed`: nothing more comes
/// behind it. Of a line that goes on, a number at its end stays in parts: "5 و70" may still become "5 و70,000".
pub fn joined(line: &str, closed: bool) -> Option<String> {
    // Most lines have none.
    if !line.contains(" و") && !line.contains(". 000") {
        return None;
    }
    let mut words: Vec<String> = line.split(' ').map(str::to_string).collect();
    let mut changed = whole_thousands(&mut words, closed);
    let mut out: Vec<String> = Vec::with_capacity(words.len());
    // Up to here a word behind says "one after the other": looked for once, and only in a line that has a number in parts.
    let mut in_order_to = None;
    let mut at = 0;
    while at < words.len() {
        let run = run_of(&words[at..]);
        let listed = run.len() > 1 && {
            let to = *in_order_to.get_or_insert_with(|| words.iter().rposition(|word| is_in(&bare(word), &known().in_order)).unwrap_or(0));
            to >= at + run.len()
        };
        match (run.len() > 1 && !listed).then(|| one_number(&words, at, &run, closed)).flatten() {
            Some(number) => {
                out.push(number);
                changed = true;
            }
            None => out.extend_from_slice(&words[at..at + run.len().max(1)]),
        }
        at += run.len().max(1);
    }
    changed.then(|| out.join(" "))
}

/// "48. 000" is one number that was cut by a full stop: 48,000.
fn whole_thousands(words: &mut Vec<String>, closed: bool) -> bool {
    let mut changed = false;
    let mut at = 0;
    while at + 1 < words.len() {
        let rest = words[at + 1].strip_prefix("000").filter(|rest| !rest.chars().any(char::is_numeric) && !percent(rest));
        let first = words[at].strip_suffix('.').and_then(Part::of).filter(|part| !part.thousand && part.behind.is_empty() && part.opens());
        if let (Some(rest), Some(_)) = (rest, first)
            && (closed || at + 2 < words.len())
        {
            words[at] = format!("{},000{rest}", words[at].trim_end_matches('.'));
            words.remove(at + 1);
            changed = true;
        }
        at += 1;
    }
    changed
}

/// One word with a number in it: "بـ5", "و70,000".
struct Part {
    before: String,
    /// 1 to 999.
    value: u32,
    thousand: bool,
    behind: String,
}

impl Part {
    fn of(word: &str) -> Option<Self> {
        let from = word.find(|c: char| c.is_ascii_digit())?;
        let (before, rest) = word.split_at(from);
        let bytes = rest.as_bytes();
        let mut to = 0;
        while to < bytes.len() && (bytes[to].is_ascii_digit() || bytes[to] == b',' && bytes.get(to + 1).is_some_and(u8::is_ascii_digit)) {
            to += 1;
        }
        let (number, behind) = rest.split_at(to);
        let (small, thousand) = number.strip_suffix(",000").map_or((number, false), |small| (small, true));
        let plain = (1..=3).contains(&small.len()) && !small.starts_with('0') && small.bytes().all(|b| b.is_ascii_digit());
        if !plain || percent(behind) || before.chars().chain(behind.chars()).any(char::is_numeric) {
            return None;
        }
        Some(Self { before: before.into(), value: small.parse().ok()?, thousand, behind: behind.into() })
    }

    /// It may begin a number: only letters (بـ, و) or a bracket stand before it.
    fn opens(&self) -> bool {
        self.before.chars().all(|c| ('\u{621}'..='\u{64a}').contains(&c) || "(«“\"'[".contains(c))
    }
}

fn percent(text: &str) -> bool {
    text.contains(['%', '٪'])
}

/// The parts that stand in a row from the first of `words` on, each behind the first with its "and". Empty: no number there.
fn run_of(words: &[String]) -> Vec<Part> {
    let mut run: Vec<Part> = Vec::new();
    for word in words {
        let next = match run.last() {
            None => Part::of(word).filter(Part::opens),
            Some(last) if last.behind.is_empty() => Part::of(word).filter(|part| part.before == "و").or_else(|| half(word, last)),
            Some(_) => None,
        };
        let Some(next) = next else { break };
        run.push(next);
    }
    run
}

/// "14,000 ونص": and a half (thousand).
fn half(word: &str, last: &Part) -> Option<Part> {
    let behind = word.strip_prefix("ونص")?;
    (last.thousand && !behind.chars().any(char::is_alphanumeric)).then(|| Part { before: "ونص".into(), value: 500, thousand: false, behind: behind.into() })
}

/// The word that stands for the parts `run` at `at`; None when they stay.
fn one_number(words: &[String], at: usize, run: &[Part], closed: bool) -> Option<String> {
    let (before, behind) = (&words[..at], &words[at + run.len()..]);
    let last = run.last()?;
    if !closed && behind.is_empty() || two_before(before, priced(run, behind)) || two_behind(run, behind) || !surely_one(before, run, behind, closed) {
        return None;
    }
    let sum = sum_of(run)?;
    let number = if sum >= 1_000 { format!("{},{:03}", sum / 1_000, sum % 1_000) } else { sum.to_string() };
    Some(format!("{}{number}{}", run[0].before, last.behind))
}

/// The one number that all parts make together, in the order in which Arabic says it: the thousands (hundreds, ones, tens),
/// then the rest the same way.
fn sum_of(run: &[Part]) -> Option<u32> {
    let thousands = run.iter().position(|part| part.thousand).map_or(0, |last| last + 1);
    let (big, small) = run.split_at(thousands);
    if small.iter().any(|part| part.thousand) {
        return None;
    }
    let rest = match small {
        [] => 0,
        // "2,000 and 5" stays: too short to be sure.
        [one] if thousands > 0 => (one.value >= 10).then_some(one.value)?,
        more => below_thousand(more)?,
    };
    let big = match big {
        [] => 0,
        [one] => one.value,
        more => below_thousand(more)?,
    };
    Some(big * 1_000 + rest)
}

/// "300 و5 و70", "300 و75", "5 و70": 375, 375, 75.
fn below_thousand(parts: &[Part]) -> Option<u32> {
    let ones = |n: u32| (1..=9).contains(&n);
    let tens = |n: u32| (20..=90).contains(&n) && n.is_multiple_of(10);
    let hundreds = |n: u32| n >= 100 && n.is_multiple_of(100);
    let values: Vec<u32> = parts.iter().map(|part| part.value).collect();
    let one = match values[..] {
        [a, b] => ones(a) && tens(b) || hundreds(a) && b < 100,
        [a, b, c] => hundreds(a) && ones(b) && tens(c),
        _ => false,
    };
    one.then(|| values.iter().sum())
}

struct Words {
    near: HashSet<String>,
    owns: HashSet<String>,
    priced: HashSet<String>,
    money: HashSet<String>,
    /// What there can be two of, each with a number.
    twice: HashSet<String>,
    several: HashSet<String>,
    in_order: HashSet<String>,
    scales: HashSet<String>,
    percent: HashSet<String>,
    counted: HashSet<String>,
    ordinals: HashSet<String>,
    /// What an amount beside another one is for, or how often it is paid.
    apart: HashSet<String>,
}

fn known() -> &'static Words {
    static WORDS: OnceLock<Words> = OnceLock::new();
    WORDS.get_or_init(|| {
        let table: J = serde_json::from_str(include_str!("../data/number_parts.json")).expect("data/number_parts.json is valid JSON");
        let folded = |list: &J| crate::data::strings(list).iter().map(|word| plain(word)).collect::<HashSet<_>>();
        let of = |name: &str| folded(&table["words"][name]);
        let mut owns = folded(&crate::data::number_words()["numbers"]["ar"]["own_number"]);
        owns.extend(of("owns_its_number"));
        let twice = owns.union(&of("two_of")).cloned().collect();
        Words {
            near: of("near"),
            owns,
            priced: of("priced"),
            money: of("money"),
            twice,
            several: of("several"),
            in_order: of("in_order"),
            scales: of("scales"),
            percent: of("percent"),
            counted: of("counted"),
            ordinals: of("ordinals"),
            apart: of("apart"),
        }
    })
}

/// A word without its marks and signs, its letters in one form.
fn plain(word: &str) -> String {
    word.chars()
        .filter(|c| c.is_alphabetic() && *c != '\u{640}')
        .map(|c| match c {
            'أ' | 'إ' | 'آ' | 'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
            c => c,
        })
        .collect()
}

/// The word, and what is left of it without "and", "with", "to" and "the" in front.
fn bare(word: &str) -> Vec<String> {
    let mut forms = vec![plain(word)];
    for fronts in [&["و", "ف"][..], &["ب", "ك", "ل"], &["ال", "ل"]] {
        for at in 0..forms.len() {
            forms.extend(fronts.iter().filter_map(|front| forms[at].strip_prefix(front)).filter(|left| left.chars().count() > 1).map(str::to_string).collect::<Vec<_>>());
        }
    }
    forms
}

fn is_in(forms: &[String], list: &HashSet<String>) -> bool {
    forms.iter().any(|form| list.contains(form))
}

/// Two of a thing that has a number: بندين, المادتان, رقمي (the two clauses, articles, numbers …).
fn two_of(forms: &[String], list: &HashSet<String>) -> bool {
    forms.iter().any(|form| {
        ["ين", "ان", "ي", "ا"].iter().filter_map(|end| form.strip_suffix(end)).any(|one| list.contains(one) || one.strip_suffix('ت').is_some_and(|one| list.contains(&format!("{one}ه"))))
    })
}

/// Whether a number is a price for sure: it begins with a hundred or more, and money stands behind it.
fn priced(run: &[Part], behind: &[String]) -> bool {
    (run[0].thousand || run[0].value >= 100) && run.last().is_some_and(|last| last.behind.is_empty()) && behind.first().is_some_and(|next| is_in(&bare(next), &known().money))
}

/// Whether the words before a number say that its parts are two numbers, or that its first part belongs to one of them.
/// `priced`: the number is a price ([`priced`]).
fn two_before(before: &[String], priced: bool) -> bool {
    let words = known();
    let Some(last) = before.last() else { return false };
    if last.chars().any(char::is_numeric) {
        return true;
    }
    if !ends(last) {
        let forms = bare(last);
        let each_of = forms[0] == "من" && before.iter().rev().nth(1).is_some_and(|word| bare(word).iter().any(|form| form == "كل" || form == "كلا"));
        if each_of || is_in(&forms, &words.owns) && !(priced && is_in(&forms, &words.priced)) {
            return true;
        }
    }
    before.iter().rev().take(NEAR).take_while(|word| !ends(word)).any(|word| {
        let forms = bare(word);
        let two = forms[0].ends_with("تين") && forms[0].chars().count() >= 5 || two_of(&forms, &words.twice);
        two || is_in(&forms, &words.near) || is_in(&forms, &words.several)
    })
}

/// Whether the words behind a number say so.
fn two_behind(run: &[Part], behind: &[String]) -> bool {
    let words = known();
    let Some(next) = behind.first() else { return false };
    let last = run.last().expect("a run has parts");
    let forms = bare(next);
    let paused = last.behind.chars().any(|c| !c.is_alphabetic());
    // "5 و70 و12.5", "5 و70، 90": a list.
    if next.trim_start_matches('و').starts_with(char::is_numeric) && (next.starts_with('و') || paused) {
        return true;
    }
    !paused && is_in(&forms, &words.scales) && run.iter().any(|part| part.thousand)
}

/// Whether the parts can be nothing but one number. "5 و30" is also half past five: behind it has to stand what is counted.
/// "2,000 و800" is also two amounts: behind it has to stand money, and nothing in this part of the sentence may say what one
/// of them is for ("2,000 first, then 800 a month").
fn surely_one(before: &[String], run: &[Part], behind: &[String], closed: bool) -> bool {
    let words = known();
    let last = run.last().expect("a run has parts");
    let next = |at: usize, list: &HashSet<String>| last.behind.is_empty() && behind.get(at).is_some_and(|word| is_in(&bare(word), list));
    // The rest of this part of the sentence, and whether it is all there.
    let to = if ends(&last.behind) { 0 } else { behind.iter().take(AROUND).position(|word| ends(word)).map_or(AROUND, |end| end + 1) };
    let whole = closed || behind.len() >= to;
    let around = |list: &HashSet<String>| before.iter().rev().take(AROUND).take_while(|word| !ends(word)).chain(behind.iter().take(to)).any(|word| is_in(&bare(word), list));
    if around(&words.ordinals) {
        return false;
    }
    // Ones before tens: "5 و70", "5 و70,000". The 5 is no amount by itself.
    if let [ones, tens] = run
        && !ones.thousand
        && ones.value < 10
    {
        let hour = !tens.thousand && tens.value < 60;
        return !hour || [&words.money, &words.percent, &words.counted, &words.scales].iter().any(|list| next(0, list));
    }
    let money = next(0, &words.money) || next(0, &words.scales) && !ends(&behind[0]) && next(1, &words.money);
    money && whole && !around(&words.apart)
}

/// A part of the sentence ends with this word.
fn ends(word: &str) -> bool {
    word.ends_with(['.', '،', '؛', '؟', '!', '?', ';'])
}

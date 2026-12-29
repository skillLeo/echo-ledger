//! From values back to words: what a button shows, "15% or 50%?", and the short question a person can ask.

use std::collections::HashMap;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::key_facts::{Fact as Core, maybe_coin};
use madad_core::text::digit_value;
use madad_core::value::{is_int, num_str};
use serde_json::Value;

use super::read::{Piece, Span};
use super::text::{Text, language};
use super::value::{self, counts};
use super::words::lists;
use crate::record::{Question, Reading};

type Pair<'a> = (&'a Reading, &'a Reading);

// ---------------------------------------------------------------- one value on a button

/// 9,000 · 1.5 · 2027 (a year has no comma)
pub(super) fn digits(v: f64, plain: bool) -> String {
    let all = num_str(v.abs());
    let (whole, part) = all.split_once('.').map_or((all.as_str(), None), |(w, p)| (w, Some(p)));
    let year = plain && part.is_none() && (1900.0..=2100.0).contains(&v);
    let mut out = String::from(if v < 0.0 { "-" } else { "" });
    for (k, digit) in whole.chars().enumerate() {
        if k > 0 && (whole.len() - k).is_multiple_of(3) && !year && whole.bytes().all(|b| b.is_ascii_digit()) {
            out.push(',');
        }
        out.push(digit);
    }
    if let Some(part) = part {
        out.push('.');
        out.push_str(part);
    }
    out
}

/// Money has two places behind the point, or none: 1,250.50
fn money(v: f64) -> String {
    let words = digits(v, false);
    match words.split_once('.') {
        Some((_, part)) if part.len() == 1 => words + "0",
        _ => words,
    }
}

/// Every digit of the text in the form 0 to 9.
fn latin_digits(text: &str) -> String {
    text.chars().map(|c| digit_value(c).and_then(|d| char::from_digit(d, 10)).unwrap_or(c)).collect()
}

/// What a button shows for fact `k`: a number in digits with its sign or its unit as it was said, everything else as heard.
pub(super) fn button(text: &Text, pieces: &[Piece], k: usize) -> String {
    let piece = &pieces[k];
    let at = piece.core.as_ref().filter(|core| is_said_as_one(core, text.lang)).map_or(piece.at, |_| last_piece(text, piece.at));
    let heard = || text.written(at);
    let Some(v) = piece.number() else { return heard() };
    if at == piece.at && piece.core.as_ref().is_some_and(Core::is_as_written) {
        return heard(); // "9 to 7,000 rupees" is not 7,000
    }
    match piece.kind.as_str() {
        "percent" => format!("{}%", digits(v, false)),
        "number" => digits(v, true),
        _ => {
            // "4 to 5 thousand riyals": the unit is said once, at the other end
            let partner = piece.range.and_then(|(other, _)| pieces.get(other));
            let unit = unit_words(text, at).or_else(|| unit_words(text, partner?.at));
            match unit {
                Some((before, after)) if piece.kind == "amount" => format!("{before}{}{after}", money(v)),
                Some((before, after)) => format!("{before}{}{after}", digits(v, false)),
                None => heard(),
            }
        }
    }
}

/// "8 و40,000 ريال" is how an engine writes 48,000 riyals: Arabic says the small number first. Whoever reads these words on a button reads 48,000,
/// and the button would store 40,000. So it says its own number, "40,000 ريال", and nobody has to guess.
pub(super) fn is_said_as_one(core: &Core, lang: &str) -> bool {
    let (Some(whole), Some(last)) = (core.pieces.as_ref().map(|pieces| pieces.value), core.value.num()) else { return false };
    language(lang) == "ar" && whole > last && whole - last < last
}

/// The words of the larger one of the two, "40,000 ريال": behind the "and" that begins a word.
fn last_piece(text: &Text, at: Span) -> Span {
    let words: Vec<char> = text.slice(at).chars().collect();
    let and = (1..words.len()).find(|k| words[*k] == 'و' && !words[k - 1].is_alphabetic());
    let from = and.map_or(0, |k| k + 1 + words[k + 1..].iter().take_while(|c| c.is_whitespace()).count());
    (at.0 + from, at.1)
}

/// The words of a unit before and behind the number, with the space between them. `None`: no unit stands there by itself
/// ("ريالين"), or the number goes on behind it ("ساعة ونص").
fn unit_words(text: &Text, at: Span) -> Option<(String, String)> {
    let units = &lists().of(text.lang).units;
    let (first, last) = text.words_at(at);
    let mut number: Option<(usize, usize)> = None;
    let mut found = false;
    let mut k = first;
    while k < last {
        match units.at(&text.words, k) {
            Some((_, n)) if k + n <= last => {
                found = true;
                k += n;
            }
            _ => {
                number = Some((number.map_or(k, |(from, _)| from), k + 1));
                k += 1;
            }
        }
    }
    let (from, to) = number.filter(|_| found).and_then(|n| text.span_of(n))?;
    let sign = |c: &char| c.is_whitespace() || c.is_alphabetic() || matches!(c, '$' | '£' | '€' | '₨' | '.' | '-' | '\'' | '’');
    let (before, after) = (text.written((at.0.min(from), from)), text.written((to, at.1.max(to))));
    if !before.is_empty() && (!after.is_empty() || before.chars().any(|c| madad_core::text::arabic_letters(&c.to_string()))) {
        return None;
    }
    (before.chars().all(|c| sign(&c)) && !after.contains(|c: char| c.is_numeric())).then_some((before, after))
}

// ---------------------------------------------------------------- the tables

/// `data/questions.json`: how a language writes values and asks.
struct Speech {
    or: String,
    mark: String,
    table: Value,
    /// 0 to 99 in words.
    words: HashMap<u32, String>,
    /// From the largest: thousand, hundred. Without a word: the language can leave it out of the question.
    scales: Vec<(f64, String)>,
}

fn speech(lang: &str) -> Option<&'static Speech> {
    static ALL: OnceLock<HashMap<&'static str, Speech>> = OnceLock::new();
    ALL.get_or_init(|| {
        let own: Value = serde_json::from_str(include_str!("../../data/questions.json")).expect("data/questions.json is JSON");
        madad_core::key_facts::LANGS.into_iter().map(|lang| (lang, learn(own[lang].clone(), lang))).collect()
    })
    .get(language(lang))
}

fn learn(table: Value, lang: &str) -> Speech {
    let word = |name: &str| table[name].as_str().unwrap_or_default().to_string();
    let mut words = HashMap::new();
    let (ones, tens) = (strings(&table["ones"]), strings(&table["tens"]));
    for v in 0..100_usize {
        let ten = tens.get(v / 10).filter(|t| !t.is_empty());
        let word = match (ones.get(v), ten) {
            (Some(one), _) => one.clone(),
            (None, Some(ten)) if v % 10 == 0 => ten.clone(),
            (None, Some(ten)) if lang == "ar" => format!("{} و{ten}", ones[v % 10]),
            (None, Some(ten)) => format!("{ten}-{}", ones[v % 10]),
            _ => continue,
        };
        words.insert(v as u32, word);
    }
    let mut scales: Vec<(f64, String)> = Vec::new();
    for (scale, name) in table["scales"].as_object().into_iter().flatten() {
        scales.extend(scale.parse().ok().map(|s: f64| (s, name.as_str().unwrap_or_default().to_string())));
    }
    scales.sort_by(|a, b| b.0.total_cmp(&a.0));
    Speech { or: word("or"), mark: word("mark"), words, scales, table }
}

impl Speech {
    fn word(&self, of: &str, name: &str) -> Option<String> {
        self.table[of][name].as_str().map(str::to_string)
    }

    fn fill(&self, pattern: &Value, with: &str) -> Option<String> {
        pattern.as_str().map(|p| p.replacen("{}", with, 1))
    }

    fn either(&self, a: &str, b: &str) -> String {
        format!("{a} {} {b}{}", self.or, self.mark)
    }
}

// ---------------------------------------------------------------- "15% or 50%?"

/// The two readings to choose from: the first one, and of the others the one that most ears heard. Two whole dates go before a day without its month:
/// "15 or 16 January?", when somebody else has only heard "the 15th". And two dates with their years go before one without: that one says nothing about
/// which year it is.
pub(super) fn choice<'a>(kind: &str, readings: &'a [Reading]) -> Option<Pair<'a>> {
    let with = |part: &str| -> Vec<&'a Reading> { readings.iter().filter(|r| r.value.as_ref().is_some_and(|value| value.get(part).is_some())).collect() };
    let two_of = |readings: Vec<&'a Reading>| first_and_most(kind, &readings);
    two_of(with("year")).or_else(|| two_of(with("month"))).or_else(|| two_of(readings.iter().collect()))
}

fn first_and_most<'a>(kind: &str, readings: &[&'a Reading]) -> Option<Pair<'a>> {
    let (&first, others) = readings.split_first()?;
    let mut best: Option<&Reading> = None;
    for other in others.iter().copied().filter(|r| !value::same_reading(kind, first, r)) {
        if best.is_none_or(|b| other.ears > b.ears) {
            best = Some(other);
        }
    }
    Some((first, best?))
}

/// Whether these words can be words of this language: their letters say no more than that.
fn fits(words: &str, lang: &str) -> bool {
    let only_urdu = |c: char| matches!(c, 'ٹ' | 'ڈ' | 'ڑ' | 'ں' | 'ے' | 'ھ' | 'ہ' | 'گ' | 'چ' | 'پ' | 'ژ' | 'ی' | 'ک');
    let only_arabic = |c: char| matches!(c, 'ي' | 'ك' | 'ة' | 'ى' | 'إ' | 'أ' | 'ه');
    let mut letters = words.chars().filter(|c| c.is_alphabetic()).peekable();
    if letters.peek().is_none() {
        return true;
    }
    match language(lang) {
        "ar" => letters.all(|c| madad_core::text::arabic_letters(&c.to_string()) && !only_urdu(c)),
        "ur" => letters.all(|c| madad_core::text::arabic_letters(&c.to_string()) && !only_arabic(c)),
        "en" => letters.all(|c| c.is_ascii()) && madad_core::key_facts::guess_lang(words) == "en" && !is_roman_urdu(words),
        "ur-Latn" => letters.all(|c| c.is_ascii()) && !is_english(words),
        _ => false,
    }
}

fn has_word_of(words: &str, lang: &str, not_in: &str) -> bool {
    let book = |lang: &str| madad_core::key_facts::read(words, Some(lang)).iter().filter(|f| f.kind != "code").count();
    let digit = words.chars().any(char::is_numeric);
    !digit && book(lang) > 0 && book(not_in) == 0
}

fn is_roman_urdu(words: &str) -> bool {
    has_word_of(words, "ur-Latn", "en")
}

fn is_english(words: &str) -> bool {
    has_word_of(words, "en", "ur-Latn") && madad_core::key_facts::guess_lang(words) == "en"
}

/// A value in words, in three parts, so that what two values share is written once.
#[derive(PartialEq)]
struct Said {
    before: String,
    value: String,
    after: String,
}

impl Said {
    fn only(value: String) -> Self {
        Said { before: String::new(), value, after: String::new() }
    }

    fn all(&self) -> String {
        format!("{}{}{}", self.before, self.value, self.after)
    }
}

/// The words of a number's own reading around its digits: "SAR 9,000" and "9,000 ريال".
fn around_digits(v: f64, text: &str) -> Option<(String, String)> {
    let text = latin_digits(text);
    let from = text.find(|c: char| c.is_ascii_digit())?;
    let to = from + text[from..].rfind(|c: char| c.is_ascii_digit())? + 1;
    (text[from..to].replace(',', "").parse::<f64>().ok()? == v).then(|| (text[..from].to_string(), text[to..].to_string()))
}

fn written(kind: &str, reading: &Reading, lang: &str, speech: &Speech) -> Option<Said> {
    let kind = reading.kind.as_deref().unwrap_or(kind);
    let value = reading.value.as_ref()?;
    if let Some(said) = as_written(kind, reading, lang, speech) {
        return Some(said);
    }
    if counts(kind) {
        return number(kind, value.as_f64()?, reading, lang, speech);
    }
    // Its own words are better than any table, when they are of this language and say all of it. Of "from 9 to 12 August" the 9 has its month from the
    // other end, and "9 or 9?" asks nothing.
    if fits(&reading.text, lang) && !reading.text.trim().is_empty() && (!value::has_month(reading) || says_date(&reading.text, value, lang)) {
        return Some(Said::only(latin_digits(reading.text.trim())));
    }
    let name = value.as_str();
    Some(Said::only(match kind {
        "time" => time(value, speech)?,
        "date" => date(value, lang, speech)?,
        "month" => month(value, speech)?,
        "weekday" | "day" | "yesno" | "per" => speech.word(kind, name?)?,
        "prayer" | "event" => {
            let name = speech.word(kind, name?)?;
            match reading.unit.as_deref() {
                Some(when @ ("before" | "after")) => speech.fill(&speech.table[when], &name)?,
                _ => name,
            }
        }
        "name" | "code" => name.filter(|n| fits(n, lang))?.to_string(),
        _ => return None,
    }))
}

/// Whether these words say the whole date by themselves.
fn says_date(words: &str, date: &Value, lang: &str) -> bool {
    madad_core::key_facts::read(words, Some(lang)).iter().any(|own| own.kind == "date" && value::of_core(own).as_ref() == Some(date))
}

/// The two pieces of a number as an ear wrote them, "9 to 7,000 rupees": never only its last piece. In another language both numbers.
fn as_written(kind: &str, reading: &Reading, lang: &str, speech: &Speech) -> Option<Said> {
    let (v, own) = (reading.value.as_ref()?.as_f64().filter(|_| counts(kind))?, latin_digits(reading.text.trim()));
    let found = numbers_of(&own);
    let [first, .., last] = found.as_slice() else { return None };
    if fits(&own, lang) {
        return Some(Said::only(own));
    }
    let last_one = in_words(kind, v, reading, lang, speech)?;
    let between = match (&last.range, language(lang)) {
        (Some(_), _) => " - ",
        (None, "ar" | "ur") => "، ",
        _ => ", ",
    };
    Some(Said::only(format!("{}{between}{}", digits(first.value.num()?, false), last_one.all())))
}

/// See [`super::in_pieces`].
pub(super) fn in_pieces(kind: &str, reading: &Reading) -> bool {
    counts(kind) && (numbers_of(&latin_digits(&reading.text)).len() > 1 || is_dinar_or_thousandth(&reading.text))
}

/// "750.000 دينار": who writes these digits once more has not said the country.
fn is_dinar_or_thousandth(words: &str) -> bool {
    let words = latin_digits(words);
    let found = madad_core::key_facts::read(&words, Some(madad_core::key_facts::guess_lang(&words)));
    found.iter().any(|f| madad_core::key_facts::or_a_thousandth(f).is_some())
}

fn numbers_of(words: &str) -> Vec<Core> {
    let all = madad_core::key_facts::read(words, Some(madad_core::key_facts::guess_lang(words)));
    all.into_iter().filter(|f| counts(&f.kind) && f.value.num().is_some()).collect()
}

fn number(kind: &str, v: f64, reading: &Reading, lang: &str, speech: &Speech) -> Option<Said> {
    let own = around_digits(v, &reading.text).filter(|(before, after)| kind != "percent" && fits(before, lang) && fits(after, lang));
    match own {
        Some((before, after)) => Some(Said { before, value: figure(kind, v), after }),
        None => in_words(kind, v, reading, lang, speech),
    }
}

fn figure(kind: &str, v: f64) -> String {
    if kind == "amount" { money(v) } else { digits(v, kind == "number") }
}

/// A number with its unit in words of this language. Where nobody heard the coin the word stays as it was heard: "1,200 reels" are
/// 1,200 riyals only for the ear that heard riyals.
fn in_words(kind: &str, v: f64, reading: &Reading, lang: &str, speech: &Speech) -> Option<Said> {
    if kind == "percent" {
        return Some(Said::only(format!("{}%", digits(v, false))));
    }
    let written = figure(kind, v);
    let Some(unit) = reading.unit.as_deref() else { return Some(Said::only(written)) };
    if let Some(word) = maybe_coin(&reading.text, unit) {
        return Some(Said { before: String::new(), value: written, after: format!(" {word}") });
    }
    let table = if kind == "amount" { "money" } else { "duration" };
    let after = match speech.table[table][unit].as_array() {
        // 1 week, 3 weeks; Arabic has a third form from 11 on
        Some(forms) => format!(" {}", forms.get(form(v, lang))?.as_str()?),
        None if kind == "amount" => return Some(Said { before: format!("{unit} "), value: written, after: String::new() }),
        None => return None,
    };
    Some(Said { before: String::new(), value: written, after })
}

fn form(v: f64, lang: &str) -> usize {
    match plural(v, lang) {
        0 => 0,
        1 => 1,
        _ => 2,
    }
}

fn time(value: &Value, speech: &Speech) -> Option<String> {
    let min = value.get("min")?.as_u64()?;
    let clock = format!("{}:{:02}", if min / 60 == 0 { 12 } else { min / 60 }, min % 60);
    match value.get("half").and_then(Value::as_str) {
        Some(half @ ("am" | "pm")) => speech.fill(&speech.table[half], &clock),
        _ => Some(clock),
    }
}

fn month(value: &Value, speech: &Speech) -> Option<String> {
    match value.as_str() {
        Some("ramadan") => speech.table["ramadan"].as_str().map(str::to_string),
        _ => speech.table["month"].get(usize::try_from(value.as_u64()?).ok()?.checked_sub(1)?)?.as_str().map(str::to_string),
    }
}

fn date(value: &Value, lang: &str, speech: &Speech) -> Option<String> {
    let day = value.get("day")?.as_u64()?;
    let Some(name) = value.get("month") else {
        let day = if language(lang) == "en" { ordinal(day) } else { day.to_string() };
        return speech.fill(&speech.table["day_of_month"], &day);
    };
    let words = format!("{day} {}", month(name, speech)?);
    Some(match value.get("year").and_then(Value::as_u64) {
        Some(year) => format!("{words} {year}"),
        None => words,
    })
}

fn ordinal(day: u64) -> String {
    let end = match (day % 10, day % 100) {
        (_, 11..=13) => "th",
        (1, _) => "st",
        (2, _) => "nd",
        (3, _) => "rd",
        _ => "th",
    };
    format!("{day}{end}")
}

/// One reading in words of this language.
pub(super) fn alone(kind: &str, reading: &Reading, lang: &str) -> Option<String> {
    Some(written(kind, reading, lang, speech(lang)?)?.all())
}

/// Which form of the counted word goes with this number: 1 day, 3 days; 3 أيام, 15 يوم.
pub(super) fn plural(v: f64, lang: &str) -> u8 {
    match (language(lang), v) {
        (_, 1.0) => 0,
        ("ar", v) if (3.0..=10.0).contains(&(v % 100.0)) && is_int(v) => 1,
        ("ar", 2.0) => 3,
        _ => 2,
    }
}

/// See [`super::both`].
pub(super) fn both(kind: &str, readings: &[Reading], lang: &str) -> Option<String> {
    let (a, b) = choice(kind, readings)?;
    let heard = |r: &Reading| latin_digits(r.text.trim());
    let own = || speech(lang).map_or_else(|| format!("{} / {}?", heard(a), heard(b)), |speech| speech.either(&heard(a), &heard(b)));
    Some(either(kind, readings, lang).unwrap_or_else(own))
}

/// See [`super::either`].
pub(super) fn either(kind: &str, readings: &[Reading], lang: &str) -> Option<String> {
    let (a, b) = choice(kind, readings)?;
    let Some(speech) = speech(lang) else {
        // No words of this language are known here. A number with its sign needs none.
        let bare = |r: &Reading| r.value.as_ref().is_some_and(Value::is_number) && !r.text.chars().any(char::is_alphabetic);
        return (bare(a) && bare(b)).then(|| format!("{} / {}?", latin_digits(&a.text), latin_digits(&b.text)));
    };
    let never_said = |r: &Reading| r.value.as_ref().is_some_and(Value::is_null);
    if matches!(kind, "not" | "word") || [a, b].into_iter().any(|r| never_said(r) || r.value.is_none()) {
        let own = |r: &Reading| (!r.text.trim().is_empty() && fits(&r.text, lang)).then(|| latin_digits(r.text.trim()));
        return Some(speech.either(&own(a)?, &own(b)?));
    }
    let (mut x, mut y) = (written(kind, a, lang, speech)?, written(kind, b, lang, speech)?);
    if x.before == y.before && x.before.ends_with(' ') {
        y.before.clear(); // SAR 7,000 or 9,000?
    } else if x.after == y.after && x.after.starts_with(' ') && y.before.is_empty() && x.before.is_empty() {
        x.after.clear(); // 7,000 or 9,000 riyals?
    }
    Some(speech.either(&x.all(), &y.all()))
}

// ---------------------------------------------------------------- the question

/// See [`super::question`].
pub(super) fn question(kind: &str, readings: &[Reading], lang: &str, mine: &str) -> Option<Question> {
    if kind == "word" {
        return None;
    }
    let pair = choice(kind, readings)?;
    let text = ask(kind, pair, lang)?;
    let meaning = (language(lang) != language(mine))
        .then(|| ask(kind, pair, mine))
        .flatten()
        .map(|text| crate::record::Text { lang: mine.to_string(), text });
    Some(Question { lang: lang.to_string(), text, meaning })
}

fn ask(kind: &str, (a, b): Pair, lang: &str) -> Option<String> {
    let Some(speech) = speech(lang) else {
        return either(kind, &[a.clone(), b.clone()], lang).or_else(|| Some(format!("{} / {}?", a.text, b.text)));
    };
    let one = |r: &Reading| r.kind.as_deref().unwrap_or(kind).to_string();
    let same_kind = one(a) == one(b);
    let in_pieces = [a, b].iter().any(|r| in_pieces(&one(r), r));
    let own = match (&a.value, &b.value) {
        _ if kind == "not" => None,
        (Some(Value::Null), _) => did_you_say(kind, b, lang, speech),
        (_, Some(Value::Null)) => did_you_say(kind, a, lang, speech),
        (Some(x), Some(y)) if same_kind && counts(&one(a)) && !in_pieces => two_numbers((a, x), (b, y), speech),
        (Some(x), Some(y)) if same_kind && one(a) == "time" => two_times(x, y, speech),
        // The date itself is sure, and nobody else has heard its year.
        _ if same_kind && value::is_year_in_one(kind, a, b) => did_you_say(kind, if value::has_year(a) { a } else { b }, lang, speech),
        (Some(x), Some(y)) if same_kind && one(a) == "date" => two_dates(x, y, speech),
        (Some(x), Some(y)) if same_kind && one(a) == "yesno" && [x, y].iter().all(|v| matches!(v.as_str(), Some("yes" | "no"))) => {
            speech.table["yes_or_no"].as_str().map(str::to_string)
        }
        _ => None,
    };
    let own = own.or_else(|| either(kind, &[a.clone(), b.clone()], lang));
    let own = own.or_else(|| match kind {
        "not" => speech.table["yes_or_no"].as_str().map(str::to_string),
        _ => Some(speech.either(&a.text, &b.text)),
    });
    own.map(|text| capital(&text))
}

fn capital(text: &str) -> String {
    let mut chars = text.chars();
    match chars.next() {
        Some(first) if first.is_ascii_lowercase() => first.to_ascii_uppercase().to_string() + chars.as_str(),
        _ => text.to_string(),
    }
}

/// Only one ear heard it.
fn did_you_say(kind: &str, said: &Reading, lang: &str, speech: &Speech) -> Option<String> {
    let kind = said.kind.as_deref().unwrap_or(kind);
    let words = match said.value.as_ref().and_then(Value::as_f64) {
        Some(v) if counts(kind) => {
            let spelled = speech.spelled(v).filter(|_| twin(v).is_some());
            spelled.or_else(|| written(kind, said, lang, speech).map(|s| s.all()))
        }
        _ => written(kind, said, lang, speech).map(|s| s.all()),
    };
    speech.fill(&speech.table["did_you_say"], &words.unwrap_or_else(|| said.text.clone()))
}

/// The number that sounds the same in English: 15 and 50.
fn twin(v: f64) -> Option<f64> {
    if (13.0..=19.0).contains(&v) {
        Some((v - 10.0) * 10.0)
    } else if (30.0..=90.0).contains(&v) && v % 10.0 == 0.0 {
        Some(v / 10.0 + 10.0)
    } else {
        None
    }
}

impl Speech {
    /// "one-five": only English needs it, its "fifteen" and "fifty" sound the same.
    fn spelled(&self, v: f64) -> Option<String> {
        if self.table["digit_by_digit"] != true || !(is_int(v) && (10.0..100.0).contains(&v)) {
            return None;
        }
        let digit = |d: u32| self.words.get(&d).cloned();
        Some(format!("{}-{}", digit(v as u32 / 10)?, digit(v as u32 % 10)?))
    }

    /// Two numbers so that nobody can mix them up again: "One-five or five-zero?", "Seven or nine thousand?".
    fn numbers(&self, x: f64, y: f64) -> Option<String> {
        let small = |v: f64| is_int(v) && (0.0..100.0).contains(&v);
        let none = String::new();
        let whole = std::iter::once((1.0, &none)).filter(|_| small(x) && small(y));
        let scaled = self.scales.iter().map(|(s, name)| (*s, name)).filter(|(s, _)| x >= *s && y >= *s && small(x / s) && small(y / s));
        let (scale, name) = whole.chain(scaled).next()?;
        let (x, y) = (x / scale, y / scale);
        if let Some(ready) = self.word("ready", &format!("{}|{}", num_str(x), num_str(y))).filter(|_| name.is_empty()) {
            return Some(ready);
        }
        let spell = twin(x) == Some(y);
        let word = |v: f64| if spell { self.spelled(v) } else { None }.or_else(|| self.words.get(&(v as u32)).cloned());
        let behind = if name.is_empty() { String::new() } else { format!(" {name}") };
        Some(self.either(&word(x)?, &format!("{}{behind}", word(y)?)))
    }
}

fn two_numbers((a, x): (&Reading, &Value), (b, y): (&Reading, &Value), speech: &Speech) -> Option<String> {
    let (x, y) = (x.as_f64()?, y.as_f64()?);
    if x == y {
        let table = |unit: &str| ["money", "duration"].iter().find_map(|t| speech.table[t][unit].get(2)?.as_str().map(str::to_string));
        let word = |r: &Reading| r.unit.as_deref().and_then(|unit| maybe_coin(&r.text, unit).or_else(|| table(unit)));
        return Some(speech.either(&word(a)?, &word(b)?)); // Riyals or dollars?
    }
    if a.unit.is_some() && b.unit.is_some() && a.unit != b.unit { None } else { speech.numbers(x, y) }
}

fn two_times(x: &Value, y: &Value, speech: &Speech) -> Option<String> {
    let min = |v: &Value| v.get("min").and_then(Value::as_u64);
    let hour = |m: u64| if m / 60 == 0 { 12.0 } else { (m / 60) as f64 };
    let (a, b) = (min(x)?, min(y)?);
    if a == b {
        return speech.table["morning_or_evening"].as_str().map(str::to_string);
    }
    if a / 60 == b / 60 && !a.is_multiple_of(60) && !b.is_multiple_of(60) {
        return speech.numbers((a % 60) as f64, (b % 60) as f64);
    }
    (a.is_multiple_of(60) && b.is_multiple_of(60)).then(|| speech.numbers(hour(a), hour(b))).flatten()
}

/// Only what differs, "Fifteen or sixteen?" or "August or September?". `None` when that would leave something out: with two years both dates are said whole.
fn two_dates(x: &Value, y: &Value, speech: &Speech) -> Option<String> {
    let year = |v: &Value| v.get("year").and_then(Value::as_u64);
    if year(x).zip(year(y)).is_some_and(|(x, y)| x != y) {
        return None;
    }
    let day = |v: &Value| v.get("day").and_then(Value::as_f64);
    let (a, b) = (day(x)?, day(y)?);
    if a != b {
        let one_month = x.get("month").is_none() || y.get("month").is_none() || x.get("month") == y.get("month");
        return if one_month { speech.numbers(a, b) } else { None };
    }
    let (a, b) = (month(x.get("month")?, speech)?, month(y.get("month")?, speech)?);
    (a != b).then(|| speech.either(&a, &b))
}

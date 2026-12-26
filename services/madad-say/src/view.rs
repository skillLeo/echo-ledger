//! A sentence as the check sees it: its words in one simple form, the values in it, and what stands beside what.

use std::collections::HashMap;

use madad_core::key_facts::{Fact, arabic_prefixes, read};
use madad_core::text::{is_alpha, is_decimal, is_mark, tokens};

use crate::allowed::{Allowed, Name, Role};
use crate::date::WEEKDAYS;
use crate::input::Lang;
use crate::table::{Phrases, bare, plain, words};
use crate::value::{Kind, What};

#[derive(Clone)]
pub(crate) struct Word {
    /// As written. A short form is opened: can't is two words, "can" and "not".
    pub raw: String,
    /// The simple form, and for Arabic also what is left without the letters that grow onto a word: والتطبيق, التطبيق, تطبيق, and سعر
    /// for سعرًا.
    pub forms: Vec<String>,
    /// The form the number words have in this language.
    pub own: String,
    /// What stands between the word before and this one.
    pub gap: String,
    /// Characters in the text.
    pub from: usize,
    pub to: usize,
    pub latin: bool,
    /// Part of a name that was allowed.
    pub named: Option<Role>,
}

impl Word {
    /// `open`: any ending may follow.
    pub fn is(&self, word: &str, open: bool) -> bool {
        self.forms.iter().any(|f| if open { f.starts_with(word) } else { f == word })
    }

    pub fn plain(&self) -> &str {
        &self.forms[0]
    }

    /// Without the Arabic "and" that grows onto it: ولا is لا.
    fn after_and(&self) -> Option<&str> {
        self.plain().strip_prefix(['و', 'ف']).filter(|w| w.chars().count() >= 2)
    }

    fn breaks(&self, marks: &[char]) -> bool {
        self.gap.contains(marks)
    }

    pub fn after_pause(&self) -> bool {
        self.breaks(&PAUSES)
    }
}

/// Words `from..to`.
#[derive(Clone, Copy)]
pub(crate) struct Span {
    pub from: usize,
    pub to: usize,
}

impl Span {
    pub fn has(&self, word: usize) -> bool {
        (self.from..self.to).contains(&word)
    }

    fn meets(&self, other: Span) -> bool {
        self.from < other.to && other.from < self.to
    }

    fn away(&self, other: Span) -> usize {
        if self.from >= other.to { self.from - other.to } else { other.from.saturating_sub(self.to) }
    }
}

pub(crate) struct Line {
    pub at: Span,
    pub question: bool,
}

/// One value of the sentence.
pub(crate) struct Value {
    pub at: Span,
    pub what: What,
    pub per: Option<String>,
    /// It can be read in two ways: "nine fifty", "4.500".
    pub unsure: bool,
}

pub(crate) struct Mention {
    pub at: Span,
    pub topic: usize,
}

/// Why a "not" stands in the sentence.
#[derive(Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Debug)]
pub(crate) enum Not {
    /// "The app is not included."
    Apart,
    /// "It is not a working day."
    Off,
    /// "I am not sure", "I did not hear it", "it is not clear".
    Heard,
    /// Everything else: it turns the point around.
    Turned,
}

pub(crate) struct View<'a> {
    pub lang: Lang,
    pub text: &'a str,
    pub words: Vec<Word>,
    pub lines: Vec<Line>,
    /// A line cut where one value ends and the next begins: "5,000 for the website" and "2,000 for the app".
    pub clauses: Vec<Span>,
    pub values: Vec<Value>,
    pub pers: Vec<Per>,
    pub mentions: Vec<Mention>,
    pub nots: Vec<(usize, Not)>,
    /// A digit or a number word that no value explains.
    pub left_over: bool,
}

const STOPS: [char; 6] = ['.', '?', '!', '؟', '۔', '\n'];
const PAUSES: [char; 5] = [',', '،', ':', ';', '؛'];

impl<'a> View<'a> {
    pub fn new(text: &'a str, lang: Lang, allowed: &Allowed) -> View<'a> {
        let mut words = words_of(text, lang);
        let mentions = names_in(&mut words, &allowed.names, lang);
        let lines = lines_of(text, &words, lang);
        let found = values_of(text, &words, lang, &lines);
        // "On 12 payments" speaks of no "second payment".
        let in_value = |m: &Mention| found.values.iter().any(|v| v.at.from <= m.at.from && m.at.to <= v.at.to);
        let mentions: Vec<Mention> = mentions.into_iter().filter(|m| !in_value(m)).collect();
        let clauses = clauses_of(&words, &lines, &found.values, &mentions, lang);
        let nots = nots_of(&words, &lines, &clauses, &found.nots, lang);
        View { lang, text, words, lines, clauses, values: found.values, pers: found.pers, mentions, nots, left_over: found.left_over }
    }

    pub fn line(&self, word: usize) -> &Line {
        let last = self.lines.len() - 1;
        &self.lines[self.lines.iter().position(|l| l.at.has(word)).unwrap_or(last)]
    }

    pub fn clause(&self, word: usize) -> Span {
        self.clauses.iter().copied().find(|c| c.has(word)).unwrap_or(self.line(word).at)
    }

    /// The first word behind the last comma before this one.
    pub fn piece_start(&self, word: usize) -> usize {
        let from = self.line(word).at.from;
        (from..=word).rev().find(|i| self.words[*i].breaks(&PAUSES)).unwrap_or(from)
    }
}

// ---------------------------------------------------------------- words and sentences

/// The short form with its sign when it was typed without one: "dont" is don't, "im" is I'm. Not "its", "were" and "well": they are
/// words of their own.
fn with_sign(word: &str) -> Option<String> {
    const NOT: [&str; 15] = ["ca", "wo", "do", "does", "did", "is", "are", "was", "were", "could", "would", "should", "has", "have", "had"];
    if let Some(verb) = word.strip_suffix("nt").filter(|verb| NOT.contains(verb)) {
        return Some(format!("{verb}n't"));
    }
    let at = match word {
        "im" | "ive" => 1,
        "weve" => 2,
        "lets" | "youre" | "youve" | "youll" => 3,
        "thats" | "whats" | "theyre" | "theyve" | "theyll" => 4,
        "theres" => 5,
        _ => return None,
    };
    Some(format!("{}'{}", &word[..at], &word[at..]))
}

/// People type a rule like this. A sentence on the screen is written right.
pub(crate) fn typed_short(raw: &str) -> bool {
    with_sign(&raw.to_lowercase()).is_some()
}

/// can't is "can not", I'll is "i will", the client's is "the client".
fn open_short(word: &str) -> Vec<String> {
    let typed = with_sign(word);
    let word = typed.as_deref().unwrap_or(word);
    let two = |a: &str, b: &str| vec![a.to_string(), b.to_string()];
    match word {
        "can't" | "cannot" => return two("can", "not"),
        "won't" => return two("will", "not"),
        "let's" => return two("let", "us"),
        _ => {}
    }
    for (end, full) in [("n't", "not"), ("'ll", "will"), ("'re", "are"), ("'ve", "have"), ("'m", "am"), ("'d", "would")] {
        if let Some(first) = word.strip_suffix(end) {
            return two(first, full);
        }
    }
    match word.strip_suffix("'s") {
        Some(w) if ["it", "that", "this", "there", "here", "what", "who", "where", "when", "how", "he", "she"].contains(&w) => two(w, "is"),
        Some(w) => vec![w.to_string()],
        None => vec![word.to_string()],
    }
}

pub(crate) fn words_of(text: &str, lang: Lang) -> Vec<Word> {
    let mut out = Vec::new();
    for t in tokens(text, lang.code()) {
        let low = plain(&t.text);
        let parts = if t.latin { open_short(&low) } else { vec![low.clone()] };
        let whole = parts.len() == 1;
        for (n, part) in parts.into_iter().enumerate() {
            let mut forms = vec![part.clone()];
            if lang == Lang::Ar && !t.latin {
                forms.extend(arabic_prefixes(&part).into_iter().map(|(_, rest)| rest));
                let ended: Vec<String> = forms.iter().filter(|f| f.chars().count() > 3).filter_map(|f| f.strip_suffix('ا')).map(str::to_string).collect();
                forms.extend(ended);
            }
            let own = if whole && part == low { t.word.clone() } else { part };
            let gap = if n == 0 { t.gap.clone() } else { String::new() };
            let raw = if n == 0 { t.text.clone() } else { forms[0].clone() };
            out.push(Word { raw, forms, own, gap, from: t.start, to: t.end, latin: t.latin, named: None });
        }
    }
    out
}

fn lines_of(text: &str, words: &[Word], lang: Lang) -> Vec<Line> {
    let tail: String = text.chars().skip(words.last().map_or(0, |w| w.to)).collect();
    let mut out = Vec::new();
    let mut from = 0;
    for i in 1..=words.len() {
        let gap = words.get(i).map_or(tail.as_str(), |w| w.gap.as_str());
        let last = &words[i - 1];
        // "Mr. James" goes on, "at 3 p.m. Is that good?" does not.
        let title = ["mr", "mrs", "ms", "dr"].contains(&last.plain());
        let after_short = last.raw.ends_with('.') && words.get(i).is_some_and(|w| w.raw.starts_with(char::is_uppercase));
        if i == words.len() || (gap.contains(STOPS) && !title) || after_short {
            let question = gap.contains(['?', '؟']);
            // "We take it, okay?" says it and asks only at the end.
            let tag = |k: &usize| words[*k].breaks(&PAUSES) && crate::table::words().tag.at(lang, words, *k, i) == Some(i);
            if let Some(k) = (from + 1..i).find(tag).filter(|_| question) {
                out.push(Line { at: Span { from, to: k }, question: false });
                from = k;
            }
            out.push(Line { at: Span { from, to: i }, question });
            from = i;
        }
    }
    out
}

// ---------------------------------------------------------------- names

/// What an Urdu word has in common with its other forms: مرحل in مرحلہ and مرحلے, and میز in میزیں and میزوں. Both are looked at: قانون
/// ends like a plural and is none, and قانونی is the same word.
fn stems(word: &str) -> [&str; 2] {
    let without = |ends: &[&str]| ends.iter().find_map(|end| word.strip_suffix(end).filter(|s| s.chars().count() >= 3)).unwrap_or(word);
    [without(&["ه", "ي", "ا"]), without(&["يان", "يون", "ين", "ون", "ه", "ي", "ا"])]
}

/// The same word, also as "logos" for "logo", مرحلے for مرحلہ, ہونے for ہونا, میزوں for میزیں and دفتر کے for دفتر کا.
fn same_word(word: &Word, name: &str, lang: Lang) -> bool {
    let of = |w: &str| w == "كا" || w == "كي";
    word.forms.iter().map(|f| bare(f)).any(|f| {
        f == name
            || (lang == Lang::Ur && of(f) && of(name))
            || (word.latin && (f.strip_suffix('s') == Some(name) || name.strip_suffix('s') == Some(f)))
            || (lang == Lang::Ur && !word.latin && stems(f).iter().any(|one| stems(name).contains(one)))
    })
}

/// What the same word has in common in two texts: "logo" in "logos", تطبيق in والتطبيق, and [`stems`] in Urdu.
fn roots(w: &Word, lang: Lang) -> impl Iterator<Item = &str> {
    w.forms.iter().map(|f| bare(f)).flat_map(move |f| match lang {
        _ if w.latin => [f.strip_suffix('s').filter(|s| s.chars().count() >= 3).unwrap_or(f); 2],
        Lang::Ur => stems(f),
        _ => [f; 2],
    })
}

/// Where every word of a sentence stands, to look for the words of many rules in it.
pub(crate) struct Places<'a> {
    words: &'a [Word],
    lang: Lang,
    at: HashMap<&'a str, Vec<usize>>,
}

impl<'a> Places<'a> {
    pub fn new(words: &'a [Word], lang: Lang) -> Places<'a> {
        let mut at: HashMap<&str, Vec<usize>> = HashMap::new();
        for (i, w) in words.iter().enumerate() {
            roots(w, lang).for_each(|r| at.entry(r).or_default().push(i));
        }
        Places { words, lang, at }
    }

    /// Where these words stand in a row.
    pub fn of(&self, row: &[Word]) -> Vec<&'a [Word]> {
        let is = |w: &Word, i: usize| roots(w, self.lang).any(|r| self.at.get(r).is_some_and(|at| at.contains(&i)));
        let Some((first, rest)) = row.split_first() else { return Vec::new() };
        let starts = roots(first, self.lang).filter_map(|r| self.at.get(r)).flatten();
        starts.filter(|i| rest.iter().enumerate().all(|(k, w)| is(w, *i + 1 + k))).map(|i| &self.words[*i..i + row.len()]).collect()
    }
}

/// Marks every word of an allowed name and finds the topics that are spoken of: by the whole name, or by its main word ("the app"
/// for "Mobile app") when no other topic has the same one.
fn names_in(words: &mut [Word], names: &[Name], lang: Lang) -> Vec<Mention> {
    let generic = &crate::table::words().generic;
    let mut heads: Vec<(usize, &str)> = Vec::new();
    for n in names {
        for (k, list) in n.words.iter().enumerate().filter(|(_, list)| list.len() > 1) {
            let main = if n.arabic == Some(k) { list.first() } else { list.last() };
            heads.extend(n.topic.zip(main.filter(|w| !generic.contains(*w)).map(String::as_str)));
        }
    }
    let alone = |topic: usize, h: &str| {
        heads.iter().all(|(t, other)| *t == topic || *other != h) && names.iter().filter(|n| n.topic.is_some_and(|t| t != topic)).all(|n| n.words.iter().all(|w| w.len() > 1 || w[0] != h))
    };
    // کارٹون is the name of a thing, and also کارٹ with an ending: when it is written like the name of another thing, it is that one.
    let is = |word: &Word, name: &str| word.forms.iter().any(|f| bare(f) == name);
    let of_another = |word: &Word, topic: Option<usize>| names.iter().any(|n| n.topic.is_some() && n.topic != topic && n.words.iter().any(|w| w.len() == 1 && is(word, &w[0])));
    let mut found: Vec<(Span, Role, Option<usize>)> = Vec::new();
    for i in 0..words.len() {
        for n in names {
            for list in &n.words {
                let is_its_own = |list: &[String]| list.len() > 1 || is(&words[i], &list[0]) || !of_another(&words[i], n.topic);
                if words.len() - i >= list.len() && list.iter().enumerate().all(|(k, w)| same_word(&words[i + k], w, lang)) && is_its_own(list) {
                    found.push((Span { from: i, to: i + list.len() }, n.role, n.topic));
                }
            }
        }
        for (topic, h) in &heads {
            if alone(*topic, h) && same_word(&words[i], h, lang) && (is(&words[i], h) || !of_another(&words[i], Some(*topic))) {
                found.push((Span { from: i, to: i + 1 }, Role::Name, Some(*topic)));
            }
        }
    }
    found.sort_by_key(|(at, _, _)| (at.from, std::cmp::Reverse(at.to)));
    let mut out: Vec<Mention> = Vec::new();
    let mut end = 0;
    for (at, role, topic) in found {
        // Free words stay free words, also when a name has the same ones.
        words[at.from..at.to].iter_mut().for_each(|w| w.named = if role == Role::Value { Some(role) } else { w.named.or(Some(role)) });
        if let Some(topic) = topic.filter(|_| at.from >= end) {
            end = at.to;
            out.push(Mention { at, topic });
        }
    }
    out
}

/// "Third payment", المرحلة الثالثة, تیسری قسط: which one it is, not how many.
fn in_order(w: &Word) -> bool {
    w.forms.iter().any(|f| words().in_order.contains(bare(f)))
}

/// A name can hold anything, also a price or an order. Only a short one made of letters gets into a sentence, without a number word and
/// without a day. The name of a holiday comes from our own calendar, and there a day is a part of it: Good Friday, اليوم الوطني.
pub(crate) fn is_name(name: &str, holiday: bool) -> bool {
    let count = name.split_whitespace().count();
    let letter = |c: char| is_alpha(c) || matches!(c, ' ' | '-' | '\'' | '’' | '\u{200C}') || (is_mark(c) && ('\u{0610}'..='\u{06ED}').contains(&c));
    if !(1..=5).contains(&count) || name.chars().count() > 40 || !name.chars().all(letter) || !name.chars().any(is_alpha) {
        return false;
    }
    Lang::ALL.iter().all(|l| {
        let words = words_of(name, *l);
        let number = words.iter().any(|w| number_word(w, *l) && !(words.len() == 2 && in_order(w)));
        let total = words.len() > 1 && words[0].is("كل", false) && ["رقم", "قیمت", "مبلغ", "لاگت", "خرچ", "ادائیگی", "شيء"].iter().any(|w| words[1].is(&plain(w), false));
        let fine = |kind: &str| matches!(kind, "per" | "not") || (total && kind == "day") || (holiday && matches!(kind, "event" | "day" | "weekday" | "month"));
        !number && read(name, Some(l.code())).iter().all(|f| fine(&f.kind))
    })
}

// ---------------------------------------------------------------- values

fn is_figure(w: &Word) -> bool {
    w.raw.chars().any(is_decimal)
}

/// "one", "first", "both" and other words that are said without a number in mind.
pub fn fine_number(w: &Word, lang: Lang) -> bool {
    let fine = &words().number_fine[&if w.latin { Lang::En } else { lang }];
    w.forms.iter().any(|f| fine.contains(f))
}

/// A word that counts something. Latin letters count in English, whatever the sentence is.
pub(crate) fn number_word(w: &Word, lang: Lang) -> bool {
    let t = words();
    let own = if w.latin { Lang::En } else { lang };
    let (known, more) = (t.number.get(own), t.number_more.get(own));
    // پندرہویں: fifteen with the ending of "fifteenth"
    let ended = own == Lang::Ur && ["وين", "وان"].iter().any(|end| w.own.strip_suffix(end).is_some_and(|w| known.contains(w)));
    let is = |f: &String| known.contains(f) || more.contains(f);
    let exact = own == Lang::Ur && t.number_exact.contains(&w.raw);
    !fine_number(w, lang) && (ended || exact || is(&w.own) || (own == Lang::Ar && w.forms.iter().any(is)))
}

/// The words between the characters `from..to`.
pub fn span(words: &[Word], from: usize, to: usize) -> Span {
    Span { from: words.partition_point(|w| w.to <= from), to: words.partition_point(|w| w.from < to) }
}

fn put(values: &mut Vec<Value>, at: Span, what: What) {
    values.retain(|v| !v.at.meets(at));
    values.push(Value { at, what, per: None, unsure: false });
}

fn month(w: Option<&Word>) -> Option<u32> {
    let w = w.filter(|w| !w.breaks(&STOPS))?;
    w.forms.iter().find_map(|f| words().month.get(f)).copied()
}

fn year(w: Option<&Word>) -> Option<i32> {
    w.filter(|w| w.own.len() == 4 && !w.breaks(&STOPS)).and_then(|w| w.own.parse().ok()).filter(|y| (1990..2100).contains(y))
}

struct Found {
    values: Vec<Value>,
    pers: Vec<Per>,
    /// Words that are a "not" for the shared reader.
    nots: Vec<usize>,
    left_over: bool,
}

/// "Can we choose a day?" is no length of one day, and "one minute, please" is none of one minute. "1 day" is one.
pub fn is_loose(f: &Fact, lang: Lang) -> bool {
    f.kind == "duration" && f.soft && !f.text.starts_with(char::is_numeric) && (f.unit.as_deref() == Some("minute") || (f.unit.as_deref() == Some("day") && lang == Lang::En))
}

fn values_of(text: &str, words: &[Word], lang: Lang, lines: &[Line]) -> Found {
    let chars: Vec<char> = text.chars().collect();
    let mut values: Vec<Value> = Vec::new();
    let mut pers: Vec<Per> = Vec::new();
    let mut nots: Vec<usize> = Vec::new();
    // Every piece between two marks is read alone: in "one point: a payment" the "one" does not belong to the payment.
    let mut from = 0;
    for i in 1..=words.len() {
        let whole = |w: &Word| !w.breaks(&STOPS) && (!w.breaks(&PAUSES) || (year(Some(w)).is_some() && month(words.get(i - 1)).is_some()));
        if words.get(i).is_some_and(whole) {
            continue;
        }
        let start = words[from].from;
        let piece: String = chars[start..words[i - 1].to].iter().collect();
        for f in read(&piece, Some(lang.code())) {
            let at = span(words, start + f.start.max(0) as usize, start + f.end.max(0) as usize);
            let all = |is: &dyn Fn(&Word) -> bool| at.from < at.to && words[at.from..at.to].iter().all(is);
            match f.kind.as_str() {
                "not" => nots.push(at.from),
                "name" | "word" => {}
                // Good Friday, اليوم الوطني: the day is a part of the name.
                _ if all(&|w| w.named == Some(Role::Off)) => {}
                _ if is_loose(&f, lang) => {}
                // کل قیمت: the total, not tomorrow.
                "day" if all(&|w| w.named.is_some() && w.is("كل", false)) => {}
                "per" => pers.push(Per { at, per: f.value.py_str(), after: f.text.starts_with("a ") || f.text.starts_with("an ") }),
                // "one" and "second" are mostly said without a number in mind.
                "number" if all(&|w| fine_number(w, lang)) => {}
                _ => {
                    let what = What::read(&f);
                    let unsure = !f.also.is_empty() || what.is_none();
                    // A number that nobody can read has its words as its value.
                    values.push(Value { at, what: what.unwrap_or_else(|| What::Code(String::new())), per: None, unsure });
                }
            }
        }
        from = i;
    }
    own_values(words, &mut values, &pers, lang);
    values.sort_by_key(|v| v.at.from);
    pers.extend(words_per_piece(words, lang));
    // "Monthly maintenance" and "price per page" are names.
    pers.retain(|p| !(p.at.from..p.at.to).all(|i| words[i].named.is_some()));
    for p in &pers {
        let same_line = |v: &&mut Value| lines.iter().any(|l| l.at.has(v.at.from) && l.at.has(p.at.from));
        // "5,000 for the website a month": "a month" can only belong to what stands before it. "A day" is mostly a day.
        let near = |v: &&mut Value| match &v.what {
            What::Count { kind, .. } if *kind == Kind::Length || p.per == "day" && p.after => v.at.to == p.at.from,
            What::Count { .. } => !p.after || v.at.to <= p.at.from,
            _ => false,
        };
        if let Some(v) = values.iter_mut().filter(same_line).filter(near).min_by_key(|v| v.at.away(p.at)) {
            v.per = Some(p.per.clone());
        }
    }
    let covered = |i: usize| values.iter().any(|v| v.at.has(i)) || pers.iter().any(|p| p.at.has(i));
    let left_over = words.iter().enumerate().any(|(i, w)| !covered(i) && (is_figure(w) || (number_word(w, lang) && !(w.named.is_some() && in_order(w)))));
    Found { values, pers, nots, left_over }
}

/// "a month", شهريًا, فی عدد
pub(crate) struct Per {
    pub at: Span,
    pub per: String,
    /// "a month": it belongs to what stands before it.
    pub after: bool,
}

fn words_per_piece(ws: &[Word], lang: Lang) -> impl Iterator<Item = Per> {
    words().per_piece.all(lang, ws, 0, ws.len()).into_iter().map(|(from, to)| Per { at: Span { from, to }, per: String::from("piece"), after: false })
}

/// What the shared reader leaves to the one who asks, or reads in another way than it is meant in a finished sentence.
fn own_values(ws: &[Word], values: &mut Vec<Value>, pers: &[Per], lang: Lang) {
    digit_by_digit(ws, values, lang);
    small_days(ws, values, lang);
    match lang {
        Lang::En => {
            // "In March", "on May": they are words too, so the shared reader wants a day beside them. In a finished sentence the capital
            // letter tells.
            for i in 1..ws.len() {
                if let Some(m) = month(ws.get(i)).filter(|_| ws[i].raw.starts_with(char::is_uppercase) && !values.iter().any(|v| v.at.has(i))) {
                    put(values, Span { from: i, to: i + 1 }, What::Month(m));
                }
            }
        }
        Lang::Ar => {
            one_of_a_kind(ws, values);
            one_of_a_length(ws, values, pers, lang);
            // هذا اليوم is "that day", not today.
            values.retain(|v| v.what != What::Rel(0) || v.at.from == 0 || !["هذا", "ذلك", "نفس"].iter().any(|w| ws[v.at.from - 1].is(&plain(w), false)));
        }
        Lang::Ur => {
            for i in 0..ws.len() {
                // یکم دسمبر
                if ws[i].is("يكم", false)
                    && let Some(m) = month(ws.get(i + 1))
                {
                    let y = year(ws.get(i + 2));
                    put(values, Span { from: i, to: i + 2 + usize::from(y.is_some()) }, What::Date { d: 1, m: Some(m), y, weekday: None });
                }
            }
            one_of_a_length(ws, values, pers, lang);
            // ہفتہ is a week and Saturday. Right before a date it is the day, and so it is alone: کیا ہفتہ ٹھیک ہے؟ Not in ہفتہ وار, and
            // ہفتے بعد is a week later.
            for i in (0..ws.len()).filter(|i| ws[*i].is("هفته", false) || ws[*i].is("هفتي", false)) {
                let date = values.iter().any(|v| v.at.from == i + 1 && matches!(v.what, What::Date { .. }));
                let of_two = values.iter().any(|v| v.at.has(i) && v.at.to - v.at.from > 1);
                let weekly = pers.iter().any(|p| p.at.has(i)) || ws.get(i + 1).is_some_and(|w| w.is("وار", false));
                let alone = !weekly && !values.iter().any(|v| v.at.has(i));
                let later = ws.get(i + 1).is_some_and(|w| !w.breaks(&STOPS)) && words().long_after.at(lang, ws, i + 1, ws.len()).is_some();
                if alone && later {
                    put(values, Span { from: i, to: i + 1 }, What::Count { kind: Kind::Length, n: 1.0, unit: "week".to_string() });
                } else if alone || (date && !of_two) {
                    put(values, Span { from: i, to: i + 1 }, What::Weekday(5));
                }
            }
        }
    }
    night(ws, values);
    weekday_of_date(ws, values);
}

/// "one five" is 15, "4 5 0 0" is 4500.
fn digit_by_digit(ws: &[Word], values: &mut Vec<Value>, lang: Lang) {
    let digit = |w: &Word| match w.own.parse::<u32>() {
        Ok(n) if w.own.len() == 1 => Some(n),
        _ => words().digit.get(if w.latin { Lang::En } else { lang }).get(&w.own).copied(),
    };
    let mut i = 0;
    while i < ws.len() {
        let mut j = i;
        let mut n = 0.0;
        while let Some(d) = ws.get(j).filter(|w| j == i || ["", "-", "–", ",", "،"].contains(&w.gap.trim())).and_then(digit) {
            n = n * 10.0 + f64::from(d);
            j += 1;
        }
        if j - i >= 2 {
            put(values, Span { from: i, to: j }, What::Count { kind: Kind::Number, n, unit: String::new() });
        }
        i = j.max(i + 1);
    }
}

/// "On the third", پہلی جنوری, چھٹی جنوری: the days that the shared reader leaves out, for their words mean something else too.
fn small_days(ws: &[Word], values: &mut Vec<Value>, lang: Lang) {
    let is = |i: Option<usize>, any: &[&str]| i.and_then(|i| ws.get(i)).is_some_and(|w| any.iter().any(|a| w.is(&plain(a), false)));
    for i in 0..ws.len() {
        let Some(d) = words().ordinal.get(lang).iter().position(|o| ws[i].is(&plain(o), false)) else { continue };
        let of = usize::from(is(Some(i + 1), &["of", "من"]));
        let behind = month(ws.get(i + 1 + of)).filter(|_| of == 1 || lang != Lang::En);
        let the = usize::from(is(i.checked_sub(1), &["the", "کی"]));
        // "You may first check": only a month with its capital letter.
        // And only in the same sentence: "It is in January. The first payment is 50%."
        let new = (i - the..=i).any(|k| ws[k].breaks(&STOPS));
        let before = i.checked_sub(1 + the).filter(|_| !new).map(|k| &ws[k]).filter(|w| lang != Lang::En || w.raw.starts_with(char::is_uppercase));
        let last = ws.get(i + 1).is_none_or(|w| w.breaks(&STOPS) || w.breaks(&PAUSES));
        let on = i.checked_sub(2).is_some_and(|k| the == 1 && is(Some(k), &["on", "by", "from", "until", "till", "before", "after"]));
        let (from, to, m) = match (behind, month(before)) {
            (Some(m), _) => (i, i + 2 + of, Some(m)),
            (_, Some(m)) => (i - 1 - the, i + 1, Some(m)),
            _ if on && last => (i, i + 1, None),
            _ => continue,
        };
        let y = year(ws.get(to)).filter(|_| m.is_some());
        put(values, Span { from, to: to + usize::from(y.is_some()) }, What::Date { d: d as u32 + 1, m, y, weekday: None });
    }
}

/// شهر واحد is one month: the number stands behind the word.
fn one_of_a_kind(ws: &[Word], values: &mut Vec<Value>) {
    for i in 1..ws.len() {
        if !(ws[i].is("واحد", false) || ws[i].is("واحده", false)) || !ws[i].gap.trim().is_empty() {
            continue;
        }
        let unit = ws[i - 1].forms.iter().find_map(|f| read(&format!("1 {f}"), Some("ar")).into_iter().find(|f| matches!(f.kind.as_str(), "duration" | "amount")));
        if let Some(what) = unit.as_ref().and_then(What::read) {
            put(values, Span { from: i - 1, to: i + 1 }, what);
        }
    }
}

/// A unit says "one" without the word: خلال أسبوع, مہینے بعد. The shared reader hears that only where it compares.
fn one_of_a_length(ws: &[Word], values: &mut Vec<Value>, pers: &[Per], lang: Lang) {
    let key = |list: &str, i: Option<usize>| {
        let word = i.and_then(|i| ws.get(i))?;
        word.forms.iter().find_map(|f| words().one_unit.get(list)?.get(f)).map(String::as_str)
    };
    for (i, word) in ws.iter().enumerate() {
        let before = i.checked_sub(1).filter(|_| !word.breaks(&STOPS));
        let alone = key(lang.code(), Some(i)).filter(|unit| *unit != "ask" && key(lang.code(), before) != Some("ask"));
        let behind = key("ar_after", Some(i)).filter(|unit| lang == Lang::Ar && *unit != "after" && key("ar_after", before) == Some("after"));
        // الساعة, "the hour", is none. Neither is what has its number, or the name of its month: شهر مارس, مارچ کا مہینہ.
        let the = word.forms.iter().any(|f| f.starts_with("ال"));
        let beside = |v: &Value| v.at.has(i) || v.at.from == i + 1 || (v.at.to + 1 == i && matches!(v.what, What::Month(_)));
        let taken = word.named.is_some() || pers.iter().any(|p| p.at.has(i)) || values.iter().any(beside);
        if let Some(unit) = alone.or(behind).filter(|_| !the && !taken) {
            put(values, Span { from: i, to: i + 1 }, What::Count { kind: Kind::Length, n: 1.0, unit: unit.to_string() });
        }
    }
}

/// "1 at night", رات 1 بجے: after midnight, not after noon.
fn night(ws: &[Word], values: &mut [Value]) {
    for v in values {
        let near = &ws[v.at.from.saturating_sub(1)..(v.at.to + 1).min(ws.len())];
        let dark = near.iter().any(|w| ["night", "رات", "ليل", "ليلا"].iter().any(|n| w.is(n, false)));
        if let What::Clock { min, pm } = &mut v.what
            && dark
            && *min < 240
        {
            *pm = Some(false);
        }
    }
}

/// "Friday, 15 January" is one day, not two.
fn weekday_of_date(ws: &[Word], values: &mut Vec<Value>) {
    values.sort_by_key(|v| v.at.from);
    let mut i = 0;
    while i + 1 < values.len() {
        let (a, b) = (&values[i], &values[i + 1]);
        let between = &ws[a.at.to..b.at.from.max(a.at.to)];
        let near = !ws[b.at.from].breaks(&STOPS) && between.iter().all(|w| ["the", "on", "يوم", "الموافق", "بتاريخ", "بروز", "كو"].iter().any(|f| w.is(f, false)));
        let (day, date) = match (&a.what, &b.what) {
            (What::Weekday(w), What::Date { .. }) => (*w, &b.what),
            (What::Date { .. }, What::Weekday(w)) => (*w, &a.what),
            _ => (WEEKDAYS.len(), &a.what),
        };
        if near
            && let What::Date { d, m, y, weekday: None } = date
            && day < WEEKDAYS.len()
        {
            let what = What::Date { d: *d, m: *m, y: *y, weekday: Some(day) };
            let one = Value { at: Span { from: a.at.from, to: b.at.to }, what, per: None, unsure: a.unsure || b.unsure };
            values[i] = one;
            values.remove(i + 1);
        }
        i += 1;
    }
}

// ---------------------------------------------------------------- what belongs together

fn clauses_of(ws: &[Word], lines: &[Line], values: &[Value], mentions: &[Mention], lang: Lang) -> Vec<Span> {
    let mut out = Vec::new();
    for l in lines {
        let mut from = l.at.from;
        let value_in = |a: usize, b: usize| values.iter().any(|v| v.at.from >= a && v.at.from < b);
        for i in l.at.from + 1..l.at.to {
            let grown = lang == Lang::Ar && ws[i].plain().starts_with('و') && ws[i].after_and().is_some();
            let cut = ws[i].breaks(&PAUSES) || grown || words().and.at(lang, ws, i, l.at.to).is_some();
            if cut && !listed(ws, mentions, i) && !values.iter().any(|v| v.at.has(i) && v.at.has(i - 1)) && value_in(from, i) && value_in(i, l.at.to) {
                out.push(Span { from, to: i });
                from = i;
            }
        }
        out.push(Span { from, to: l.at.to });
    }
    out
}

/// "The website, the logo and hosting" are three names, not three clauses. With a comma and nothing behind the next name, it is one:
/// "5,000 for the website, the first payment is 50%".
fn listed(ws: &[Word], mentions: &[Mention], i: usize) -> bool {
    let small = |w: &Word| ["and", "the", "our", "your", "اور"].iter().any(|s| w.is(&plain(s), false));
    let next = mentions.iter().find(|m| (i..=i + 2).contains(&m.at.from) && ws[i..m.at.from].iter().all(small));
    mentions.iter().any(|m| m.at.to == i) && next.is_some_and(|n| !ws[i].after_pause() || listed(ws, mentions, n.at.to))
}

/// `heard`: where the shared reader has a "not", also one that is written as one word: ماعندنا.
fn nots_of(ws: &[Word], lines: &[Line], clauses: &[Span], heard: &[usize], lang: Lang) -> Vec<(usize, Not)> {
    let t = words();
    let list = &t.not[&lang];
    let mut out = Vec::new();
    for l in lines {
        let covered = |table: &Phrases, i: usize| table.all(lang, ws, l.at.from, l.at.to).iter().any(|(a, b)| (*a..*b).contains(&i));
        for i in l.at.from..l.at.to {
            let not = heard.contains(&i) || list.contains(ws[i].plain()) || (lang == Lang::Ar && ws[i].after_and().is_some_and(|w| list.contains(w)));
            if !not || covered(&t.not_a_not, i) || (l.question && covered(&t.what, i)) {
                continue;
            }
            let c = clauses.iter().find(|c| c.has(i)).copied().unwrap_or(l.at);
            let one = Span { from: i, to: i + 1 };
            let include = t.include.all(lang, ws, c.from, c.to).iter().any(|(from, to)| Span { from: *from, to: *to }.away(one) <= 4);
            let why = if covered(&t.not_heard, i) || covered(&t.not_sure, i) || covered(&t.not_clear, i) {
                Not::Heard
            } else if covered(&t.off, i) {
                Not::Off
            } else if include || covered(&t.without, i) {
                Not::Apart
            } else {
                Not::Turned
            };
            out.push((i, why));
        }
    }
    out
}

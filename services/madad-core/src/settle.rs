//! The moment a line settles: grey words become white. This joins the other parts.
//!
//! - `shown`, `came_from`: the words the window shows now.
//! - `doubts`: facts and names that differ: a red line at once.
//! - `word`: one word that differs: an ordinary one that ear 1 was not sure of, one that can change the meaning and is no
//!   fact ("before" and "after"), one that nobody writes like this ("3hirtwo"), or a name of the list that the other ear wrote
//!   nearly (Junaid and "junate"); nobody sees anything until the loop has failed. The whole line without a second reading when ear 2 listened and heard nothing: an engine can invent a sentence.
//! - `quiet`: facts both ears agree on, but ear 1 was not sure, only one ear heard the unit or "a month", or they are written
//!   as nobody says them ("6-6,000 dollars"): one more listen, nobody sees it. One may lie inside `word`: then one listen is enough for both. A fact that only one ear has
//!   is never clear.
//! - `clear`: facts that Madad, the voice and the memory may use now.
//! - `facts`: all of them once more, each with both readings, its places in both texts and in the shown line, and ear 1's
//!   lowest score. A yes against a no is a doubt too, and a yes or no that one ear heard waits.
//!
//! A "not" that an engine wrote into a name (موكراتشي) is written apart in `shown`, and read as a "not"; what may be one
//! (مديفيد) is a doubt. All other places are those of the texts that came in.
//!
//! Which ear's words are shown is a setting, decided by the test bench: ear 1's for every language. With the real live
//! engine they were right more often than those of a strong ear 2, and a line keeps its words when it settles.
//! No language model is used here, and none may be: it would "improve" words that nobody said.
//!
//! With one ear only, every fact that sounds like another one waits, every "not", date and time, and two numbers that may
//! be one ("5000 and 600 dirhams"). When ear 2 answers after the line has settled, call [`settle`] again with `show_from`
//! "ear1": the words stay, a fact that differs still opens a doubt.
//!
//! Exactly like Python, with two differences: Python shows ear 2 for Arabic, and it raises for a language without its own
//! settings. Here such a language has no small words, so every differing word it was unsure of gets the extra listen.

use std::collections::{HashMap, HashSet};

use crate::compare::{self, Compared, Doubt, Places, TOO_DIFFERENT, nearly, sounds_like_another, two_ears_of};
use crate::data::number_words;
use crate::difflib::SequenceMatcher;
use crate::glued::{Parted, part};
use crate::key_facts::{Fact, answer_at, book, language, line, read, wrong_script};
use crate::names::{self, Change, NameList, Written};
use crate::text::{Token, fold, slice, tokens, tokens_of, usual_word};
use crate::value::Value;

/// Start value for ear 1's confidence. Every engine and language needs its own number.
pub const NOT_SURE: f64 = 0.80;

/// Whose words the screen shows when both ears agree and nobody says it. The bench has decided it for every language, with the
/// real engine: ear 1.
pub fn show_from_default(_lang: &str) -> &'static str {
    "ear1"
}

/// Words that never change the meaning enough for a red line. The list may grow.
fn small_words(lang: &str) -> &'static str {
    match language(lang) {
        "ar" => "و في من إلى على عن مع هذا هذي هذه ذا اللي يعني طيب أنا إحنا نحن هو هي هم كان إن أن ثم بس كمان والله يا ال ب ل",
        "ur" => "اور میں سے کو کا کی کے پر یہ وہ ہے ہیں تھا تھی تو بھی جی اچھا مطلب نے ہم آپ ہی کہ یا پھر بس",
        "ur-Latn" => "aur mein main se ko ka ki ke par ye yeh wo woh hai hain tha thi to bhi ji acha matlab ne hum aap hi keh ya phir bas",
        "en" => "a an the and or of to in on at is are was be it this that i we you he she they so well okay ok yeah um uh just also then",
        _ => "",
    }
}

/// How something in a settled line stands.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum State {
    /// Madad, the voice and the memory may use it.
    Clear,
    /// It waits for one more listen that nobody sees.
    Held,
    /// The ears do not agree: a red line, and the loop starts.
    Checking,
}

/// A fact, a name, a yes or no, or a word of a settled line: what each ear heard, and where it stands. Places count
/// characters; the second number is the first character behind it.
#[derive(Clone, Debug, PartialEq)]
pub struct Stood {
    pub state: State,
    /// None: this ear did not hear it.
    pub ear1: Option<Fact>,
    pub ear2: Option<Fact>,
    /// In ear 1's words. For something only ear 2 heard: the words that stand there instead, or the next word.
    pub in_ear1: Option<(usize, usize)>,
    pub in_ear2: Option<(usize, usize)>,
    /// In [`Settled::shown`], after the names are written.
    pub in_shown: Option<(usize, usize)>,
    /// Ear 1's lowest score for a word at this place.
    pub lowest: Option<f64>,
    /// Nobody can read this for sure ("8-1000 riyals", "3hirtwo", a "this one fifty" that both ears wrote): to hear the same
    /// words once more settles nothing.
    pub odd: bool,
}

/// What the window does with a settled line.
#[derive(Clone, Debug, PartialEq)]
pub struct Settled {
    pub shown: String,
    /// What the screen writes in another way than the ear of `came_from`: a name as the list has it, a coin, a "not" that stood
    /// in another word. `from` counts in that ear's words, `to` in `shown`. A space that was put in has an empty `from`.
    pub changes: Vec<Change>,
    /// The words of the ear that is not shown, in their usual form too: they stand on a button of a question. Names stay as that
    /// ear wrote them, and so do "1,200 reels": a button names no coin that nobody heard. Empty with one ear.
    pub other: Written,
    pub came_from: &'static str,
    pub doubts: Vec<Doubt>,
    pub word: Option<Doubt>,
    pub quiet: Vec<Fact>,
    pub clear: Vec<Fact>,
    pub note: &'static str,
    /// How many words both ears wrote the same, 0.0 to 1.0. 0.0 with one ear.
    pub alike: f64,
    /// Everything above once more, one entry each, in the order of the shown line: the clear and the quiet facts, the
    /// doubts, the word, and a yes or no. A quiet fact may lie inside the word.
    pub facts: Vec<Stood>,
    /// Every fact that each ear heard, as they were compared: a number that an ear wrote in two pieces is one here when the other
    /// ear wrote it in one ("200 and 50 dirhams" beside "250 dirhams"), and "reels" are riyals beside "riyals".
    pub first: Vec<Fact>,
    pub second: Vec<Fact>,
}

impl Settled {
    /// Every place counts in what the ears wrote, not in the line with its "nots" written apart.
    fn put_back(&mut self, one: &Parted, two: &Parted) {
        for d in self.doubts.iter_mut().chain(&mut self.word) {
            d.first.iter_mut().for_each(|f| one.put_back(f));
            d.second.iter_mut().for_each(|f| two.put_back(f));
            d.place = d.place.map(|(start, end)| (one.back(start.max(0) as usize) as i64, one.back(end.max(0) as usize) as i64));
        }
        let (shown, other) = if self.came_from == "ear2" { (two, one) } else { (one, two) };
        self.changes = shown.changes(&Written { text: String::new(), changes: std::mem::take(&mut self.changes) });
        if !self.other.text.is_empty() {
            self.other.changes = other.changes(&self.other);
        }
        self.quiet.iter_mut().chain(&mut self.clear).for_each(|f| shown.put_back(f));
        self.first.iter_mut().for_each(|f| one.put_back(f));
        self.second.iter_mut().for_each(|f| two.put_back(f));
        for row in &mut self.facts {
            row.ear1.iter_mut().for_each(|f| one.put_back(f));
            row.ear2.iter_mut().for_each(|f| two.put_back(f));
            row.in_ear1 = row.in_ear1.map(|(start, end)| (one.back(start), one.back(end)));
            row.in_ear2 = row.in_ear2.map(|(start, end)| (two.back(start), two.back(end)));
        }
    }
}

impl Stood {
    /// The other ear wrote the same words, although they are no fact there ("one thing", "1 thing").
    fn other_ear_too(&mut self) {
        let mut same = self.ear1.clone().or_else(|| self.ear2.clone());
        let (missing, place) = if self.ear1.is_none() { (&mut self.ear1, self.in_ear1) } else { (&mut self.ear2, self.in_ear2) };
        if let (Some(f), Some((start, end))) = (&mut same, place) {
            (f.start, f.end) = (start as i64, end as i64);
        }
        *missing = same;
    }
}

/// Ear 1's scores by word, and where its words stand.
struct Scores {
    toks: Vec<Token>,
    of: HashMap<String, f64>,
}

impl Scores {
    fn new(ear1: &str, lang: &str, confidence: &[(String, f64)], names: Option<&NameList>) -> Self {
        let mut of: HashMap<String, f64> = HashMap::new();
        for (words, score) in confidence {
            // an engine may give a word with its comma: "سبعة،"
            for t in tokens(&part(words, lang, names).text, lang) {
                let lowest = of.entry(t.word).or_insert(*score);
                *lowest = lowest.min(*score);
            }
        }
        Scores { toks: tokens(ear1, lang), of }
    }

    fn low(&self) -> HashSet<String> {
        self.of.iter().filter(|(_, score)| **score < NOT_SURE).map(|(w, _)| w.clone()).collect()
    }

    fn lowest(&self, place: (usize, usize)) -> Option<f64> {
        self.toks.iter().filter(|t| t.start < place.1 && t.end > place.0).filter_map(|t| self.of.get(&t.word).copied()).min_by(f64::total_cmp)
    }
}

/// Puts the entries of [`Settled::facts`] together.
struct Table<'t> {
    shown: Written,
    from_ear2: bool,
    places: Option<&'t Places>,
    scores: &'t Scores,
    rows: Vec<Stood>,
}

impl Table<'_> {
    /// `place`: where it stands in ear 1's words, when the readings do not say it.
    fn add(&mut self, state: State, ear1: Option<Fact>, ear2: Option<Fact>, place: Option<(i64, i64)>) {
        let of = |f: &Option<Fact>| f.as_ref().and_then(|f| Some((usize::try_from(f.start).ok()?, usize::try_from(f.end).ok()?)));
        let place = place.and_then(|(start, end)| Some((usize::try_from(start).ok()?, usize::try_from(end).ok()?)));
        let (own1, own2) = (of(&ear1).or(place), of(&ear2));
        let in_ear1 = own1.or_else(|| self.places?.in_first(own2?));
        let in_ear2 = own2.or_else(|| self.places?.in_second(own1?));
        let in_shown = if self.from_ear2 { in_ear2 } else { in_ear1 }.map(|(start, end)| self.shown.place(start, end));
        let one = |f: &Option<Fact>| f.as_ref().is_some_and(|f| f.with_one.is_some());
        let mut heard = ear1.iter().chain(&ear2);
        let guess = one(&ear1) && one(&ear2) || heard.clone().all(|f| f.late);
        let odd = heard.any(|f| f.odd || unread(f)) || state == State::Held && guess;
        self.rows.push(Stood { state, ear1, ear2, in_ear1, in_ear2, in_shown, lowest: in_ear1.and_then(|p| self.scores.lowest(p)), odd });
    }

    fn add_doubt(&mut self, state: State, d: &Doubt) {
        self.add(state, d.first.clone(), d.second.clone(), d.place);
    }

    fn done(self) -> (Written, Vec<Stood>) {
        let mut rows = self.rows;
        rows.sort_by_key(|r| r.in_shown);
        (self.shown, rows)
    }
}

/// Words that an engine wrote in its own way stand on the screen as everybody writes them: 76,000 ڈیرہمز is 76,000 درہم, and
/// "750 reals" is "750 riyals". Only what the rules have read as such a word, never a number; a coin only where it is a price
/// (رائلز are also the Royals), and an ordinary word ("1,200 reels") only when the other ear heard the coin with this number
/// there (`has_coin`): its "5,000 riyals" in the same line say nothing about the reels. And one number that an engine wrote in
/// two pieces stands there as one: "200 and 50 dirhams" is "250 dirhams". `other`: what the other ear heard.
fn usual_words(mut shown: Written, text: &str, lang: &str, facts: &[Fact], other: &[Fact], has_coin: &dyn Fn(&Fact) -> bool) -> Written {
    let (coins, book, toks) = (&number_words()["units"]["coin_on_screen"], book(lang), tokens(text, lang));
    let price = |t: &Token| facts.iter().find(|f| f.kind == "amount" && f.start <= t.start as i64 && f.end >= t.end as i64);
    let coin = |t: &Token| {
        let f = price(t)?;
        let heard = coins["heard"].as_array().into_iter().flatten().any(|x| x == &t.word) || (book.is_late_money(&t.word) && (!f.late || has_coin(f)));
        let written = &coins["written"][if t.latin { "en" } else { lang }][f.unit.as_deref()?];
        written[usize::from(f.value != Value::Num(1.0))].as_str().filter(|_| heard)
    };
    for (i, t) in toks.iter().enumerate().filter(|(_, t)| !book.is_other(&t.text)) {
        let folded = fold(&t.text, lang);
        let whole = |letter: &str| letter.is_empty() && !(lang == "ar" && folded.starts_with("ال"));
        let usual = usual_word(&folded, lang).filter(|(letter, usual)| usual.shown && whole(letter)).filter(|_| !book.is_coin_at(&toks, i) || price(t).is_some());
        if let Some(word) = usual.map(|(_, usual)| usual.word.as_str()).or_else(|| coin(t)) {
            shown.put((t.start, t.end), word);
        } else if let Some((at, name)) = names::usual(&t.text, lang).filter(|_| !t.latin) {
            shown.put((t.start + at, t.end), name); // ادنان is عدنان, also when the call has no list
        }
    }
    for f in facts {
        let sure = || !f.late || other.iter().any(|g| g.kind == f.kind && g.value == f.value && !g.late);
        // "4000 and 5 hundred reels": only the coin is not sure
        let one = f.pieces.as_ref().filter(|p| f.value.num() == Some(p.value) && (p.or.is_never_clear() || sure())).and_then(|p| Some((p.at, p.written.as_ref()?)));
        if let Some(((start, end), one)) = one {
            shown.put((start as usize, end as usize), one);
        }
    }
    shown
}

/// The yes or no of a line as a fact.
fn yes_or_no(text: &str, answer: Option<(&'static str, usize, usize)>) -> Option<Fact> {
    let (said, start, end) = answer?;
    let mut f = Fact::new("yesno", said, None);
    (f.text, f.start, f.end) = (text.chars().skip(start).take(end - start).collect(), start as i64, end as i64);
    Some(f)
}

/// Must ear 2 hear this line too? For our own user's side, where not every line is asked: a line with a fact, a number word
/// that stood alone, a "not", a yes or a no, a name of the list, a word ear 1 was not sure of, or the wrong letters.
pub fn wants_ear2(text: &str, lang: &str, confidence: &[(String, f64)], names: Option<&NameList>) -> bool {
    let lang = language(lang);
    let small: HashSet<String> = small_words(lang).split_whitespace().map(|w| fold(w, lang)).collect();
    // "one" is an ordinary word
    let says = |f: &Fact| !f.weak || f.value.num().is_none_or(|v| v >= 2.0);
    let parted = part(text, lang, names);
    let (text, read) = (parted.text.as_str(), line(&parted.text, lang));
    !parted.maybe.is_empty()
        || read.every.iter().any(says)
        || read.answer.is_some()
        || Scores::new(text, lang, confidence, names).low().iter().any(|w| !small.contains(w))
        || names.is_some_and(|n| !n.find(text, lang).is_empty())
        || wrong_script(text, lang)
}

/// 1.0 = the same words, 0.0 = nothing in common. Spelling forms and marks do not count.
pub fn alike(a: &str, b: &str, lang: &str) -> f64 {
    compare::lines_alike(a, b, lang)
}

/// The first ordinary word that both ears heard differently and that ear 1 was not sure of. One for each line.
pub fn word_doubt(ear1: &str, ear2: &str, lang: &str, low: &HashSet<String>, taken: &[(i64, i64)]) -> Option<Doubt> {
    let (c1, c2): (Vec<char>, Vec<char>) = (ear1.chars().collect(), ear2.chars().collect());
    let (a_toks, b_toks) = (tokens_of(&c1, lang), tokens_of(&c2, lang));
    let small: HashSet<String> = small_words(lang).split_whitespace().map(|w| fold(w, lang)).collect();
    let wa: Vec<&str> = a_toks.iter().map(|t| t.word.as_str()).collect();
    let wb: Vec<&str> = b_toks.iter().map(|t| t.word.as_str()).collect();
    for (tag, a, b, c, d) in SequenceMatcher::new(&wa, &wb).get_opcodes() {
        if tag != "replace" || (b - a).max(d - c) > 2 {
            continue;
        }
        let (one, two) = (&a_toks[a..b], &b_toks[c..d]);
        let overlaps = one.iter().any(|t| taken.iter().any(|&(s, e)| (t.start as i64) < e && (t.end as i64) > s));
        if overlaps || !one.iter().any(|t| low.contains(&t.word) && !small.contains(&t.word)) {
            continue;
        }
        let x = one.iter().map(|t| t.word.as_str()).collect::<Vec<_>>().join(" ");
        let y = two.iter().map(|t| t.word.as_str()).collect::<Vec<_>>().join(" ");
        if nearly(&x, &y) {
            continue; // the same word with another ending or spelling
        }
        let (s1, e1) = (one[0].start, one[one.len() - 1].end);
        let (s2, e2) = (two[0].start, two[two.len() - 1].end);
        let mut f1 = Fact::new("word", x.as_str(), None);
        (f1.text, f1.start, f1.end) = (slice(&c1, s1, e1), s1 as i64, e1 as i64);
        let mut f2 = Fact::new("word", y.as_str(), None);
        (f2.text, f2.start, f2.end) = (slice(&c2, s2, e2), s2 as i64, e2 as i64);
        return Some(Doubt::new("word", Some(f1), Some(f2)));
    }
    None
}

/// Ear 2 heard nothing at all and ear 1 this many words or more: ear 1 may have invented them. A short "yes" is often missed.
const INVENTED: usize = 3;

/// From here on two lines with other words have the same letters, and how many letters are looked at.
const SAME_LETTERS: f64 = 0.7;
const LETTERS: usize = 160;

/// The words at a place as something to hear again.
fn words_at(text: &str, lang: &str, (start, end): (usize, usize)) -> Fact {
    let words: String = text.chars().skip(start).take(end - start).collect();
    let mut f = Fact::new("word", tokens(&words, lang).iter().map(|t| t.word.as_str()).collect::<Vec<_>>().join(" "), None);
    (f.text, f.start, f.end) = (words, start as i64, end as i64);
    f
}

/// The "not" that a word may hold, مديفيد.
fn maybe_not(own: &Parted, (start, end): (usize, usize)) -> Fact {
    let mut not = Fact::new("not", "not", None);
    (not.text, not.start, not.end) = (own.text.chars().skip(start).take(end - start).collect(), start as i64, end as i64);
    not
}

/// One ear only: such a "not" waits like every other one.
fn with_maybe(mut facts: Vec<Fact>, own: &Parted) -> Vec<Fact> {
    facts.extend(own.maybe.iter().map(|place| maybe_not(own, *place)));
    facts.sort_by_key(|f| f.start);
    facts
}

/// مديفيد may be مو ديفيد: nobody wrote the "not", so the loop asks for it, unless it asks for a "not" there already.
fn doubts_of_maybe(doubts: &mut Vec<Doubt>, one: &Parted, two: &Parted, places: &Places) {
    // the name is the same one in مو حمدان and محمدان
    let inside = |own: &Parted, f: &Option<Fact>, name: &Option<Fact>| {
        let rest = f.as_ref().filter(|f| own.maybe.iter().any(|m| (m.0 as i64, m.1 as i64) == (f.start, f.end))).and_then(|f| f.text.strip_prefix('م'));
        rest.zip(name.as_ref()).is_some_and(|(rest, name)| fold(rest, "ar") == fold(&name.text, "ar"))
    };
    doubts.retain(|d| d.kind != "name" || !(inside(two, &d.second, &d.first) || inside(one, &d.first, &d.second)));
    let near = |f: &Option<Fact>, place: Option<(usize, usize)>| {
        f.as_ref().zip(place).is_some_and(|(f, (start, end))| f.start <= end as i64 + 1 && f.end + 1 >= start as i64)
    };
    let found = one.maybe.iter().map(|m| (Some(*m), places.in_second(*m))).chain(two.maybe.iter().map(|m| (places.in_first(*m), Some(*m))));
    for (in_one, in_two) in found {
        if doubts.iter().any(|d| d.kind == "not" && (near(&d.first, in_one) || near(&d.second, in_two))) {
            continue;
        }
        let not = in_two.map(|place| maybe_not(two, place)).or_else(|| in_one.map(|place| maybe_not(one, place)));
        let mut doubt = Doubt::new("not", None, not);
        doubt.place = in_one.map(|(start, end)| (start as i64, end as i64));
        doubts.push(doubt);
    }
}

/// `confidence`: ear 1's lowest score for a word, for example `[("سبعة", 0.61)]`. `ear2` is None when it was late or
/// failed, and a text without a word ("", "-") when it listened and heard nothing.
pub fn settle(
    ear1: &str,
    ear2: Option<&str>,
    lang: &str,
    confidence: &[(String, f64)],
    show_from: Option<&str>,
    names: Option<&NameList>,
) -> Settled {
    let lang = language(lang);
    // a "not" that is written into a name is a word of its own from here on; at the end every place is one of the ears' texts
    let (one, two) = (part(ear1, lang, names), ear2.map(|e| part(e, lang, names)));
    let mut out = settle_parted(&one, two.as_ref(), lang, confidence, show_from, names);
    if !one.is_same() || two.as_ref().is_some_and(|two| !two.is_same()) {
        out.put_back(&one, two.as_ref().unwrap_or(&one));
    }
    out
}

fn settle_parted(
    one: &Parted,
    two: Option<&Parted>,
    lang: &str,
    confidence: &[(String, f64)],
    show_from: Option<&str>,
    names: Option<&NameList>,
) -> Settled {
    let (ear1, ear2) = (one.text.as_str(), two.map(|two| two.text.as_str()));
    let keep = show_from == Some("ear1"); // the line has settled with these words
    let show_from = show_from.unwrap_or_else(|| show_from_default(lang));
    let scores = Scores::new(ear1, lang, confidence, names);
    let low = scores.low();
    let unsure = |f: &Fact| tokens(&f.text, lang).iter().any(|t| low.contains(&t.word));
    let write = |text: &str| match names {
        Some(n) => n.write_with_map(text, lang),
        None => Written { text: text.to_string(), changes: Vec::new() },
    };
    let bad1 = wrong_script(ear1, lang);
    let bad2 = ear2.is_some_and(|e| wrong_script(e, lang));
    let ear2 = match ear2 {
        Some(e) if !bad2 && !tokens(e, lang).is_empty() => e,
        _ => {
            let first = read(ear1, Some(lang));
            let facts = with_maybe(first.clone(), one);
            let nothing = ear2.is_some() && !bad2;
            let two_ears = |f: &Fact| matches!(f.kind.as_str(), "not" | "date" | "time");
            // "5000 and 600 dirhams" may be one price that the engine wrote in two pieces: only another ear knows
            let pieces: Vec<(i64, i64)> = facts.iter().filter_map(|f| f.pieces.as_ref().map(|p| (p.at.0, f.end))).collect();
            let in_two = |f: &Fact| pieces.iter().any(|(start, end)| *start <= f.start && f.end <= *end);
            let waits = |f: &Fact| nothing || unsure(f) || two_ears(f) || in_two(f) || f.bare || f.odd || f.late || f.with_one.is_some() || unread(f) || sounds_like_another(f, lang);
            let mut table = Table { shown: usual_words(write(ear1), ear1, lang, &facts, &[], &|_| false), from_ear2: false, places: None, scores: &scores, rows: Vec::new() };
            facts.iter().for_each(|f| table.add(if waits(f) { State::Held } else { State::Clear }, Some(f.clone()), None, None));
            if let Some(f) = yes_or_no(ear1, answer_at(ear1, Some(lang))) {
                table.add(State::Held, Some(f), None, None);
            }
            let line = &scores.toks;
            let word = (nothing && line.len() >= INVENTED).then(|| Doubt::new("word", Some(words_at(ear1, lang, (line[0].start, line[line.len() - 1].end))), None));
            word.iter().for_each(|d| table.add_doubt(State::Held, d));
            let (quiet, clear) = facts.into_iter().partition(waits);
            let (shown, facts) = table.done();
            let note = match (bad2, nothing) {
                (true, _) => "ear 2 wrote in the wrong letters",
                (_, true) => "ear 2 heard nothing",
                _ => "ear 2 did not answer",
            };
            return Settled { shown: shown.text, changes: shown.changes, other: Written::default(), came_from: "ear1", doubts: Vec::new(), word, quiet, clear, note, alike: 0.0, facts, first, second: Vec::new() };
        }
    };
    if bad1 {
        let second = read(ear2, Some(lang));
        let quiet = two.map_or_else(Vec::new, |two| with_maybe(second.clone(), two));
        let mut table = Table { shown: usual_words(write(ear2), ear2, lang, &quiet, &[], &|_| false), from_ear2: true, places: None, scores: &scores, rows: Vec::new() };
        quiet.iter().cloned().chain(yes_or_no(ear2, answer_at(ear2, Some(lang)))).for_each(|f| table.add(State::Held, None, Some(f), None));
        let (shown, facts) = table.done();
        return Settled { shown: shown.text, changes: shown.changes, other: Written::default(), came_from: "ear2", doubts: Vec::new(), word: None, quiet, clear: Vec::new(), note: "ear 1 wrote in the wrong letters", alike: 0.0, facts, first: Vec::new(), second };
    }
    let lines = [line(ear1, lang), line(ear2, lang)];
    let apart = lines.iter().flat_map(|l| &l.every).any(|f| f.hundreds.is_some()).then(|| lines.clone());
    let mut lined = two_ears_of(lines, lang, keep, true);
    // names are compared without a list too: two that everybody knows are two people
    let one_sentence = lined.alike >= TOO_DIFFERENT || lined.places.few_words() || same_letters(ear1, ear2, lang);
    let list = names.unwrap_or(NameList::none());
    let search = || (list.search(ear1, lang), list.search(ear2, lang));
    let named = one_sentence.then(search);
    let of_names: Vec<(Doubt, bool)> = named.iter().flat_map(|(one, two)| one.differences(two)).collect();
    let near_name = of_names.iter().filter(|(_, quiet)| *quiet).find_map(|(doubt, _)| Some(doubt.first.as_ref()?.uid));
    let all_doubts = |lined: &mut Compared| {
        let mut doubts = std::mem::take(&mut lined.doubts);
        doubts.extend(of_names.iter().map(|(doubt, _)| doubt.clone()));
        if let Some(two) = two.filter(|two| !one.maybe.is_empty() || !two.maybe.is_empty()) {
            doubts_of_maybe(&mut doubts, one, two, &lined.places);
        }
        doubts
    };
    let mut doubts = all_doubts(&mut lined);
    let takes_in = || {
        let all = if named.is_none() && lined.asks_as_one() { Some(search()) } else { None };
        lined.takes_in(&doubts, named.as_ref().or(all.as_ref()).map_or([&[], &[]], |(one, two)| [one.found(), two.found()]))
    };
    if let Some(lines) = apart.filter(|_| takes_in()) {
        // a day, a name or a "not" that only one ear heard needs the words of the joined question for its own one
        lined = two_ears_of(lines, lang, keep, false);
        doubts = all_doubts(&mut lined);
    }
    let (a, b, near) = (std::mem::take(&mut lined.first), std::mem::take(&mut lined.second), lined.alike);
    // one name that the other ear wrote nearly is the quiet check of the line, and no red line
    let near_name = near_name.and_then(|uid| doubts.iter().position(|d| d.first.as_ref().is_some_and(|f| f.uid == uid)));
    let mut near_name = near_name.map(|at| doubts.remove(at));
    // a yes against a no. When a "not" of the sentence is lost ("yes we can", "yes we can't"), that is the doubt
    let (said1, said2) = (yes_or_no(ear1, lined.answers[0]), yes_or_no(ear2, lined.answers[1]));
    let turned = said1.as_ref().zip(said2.as_ref()).filter(|(x, y)| x.value != y.value);
    let inside = |d: &Doubt| d.kind == "not" && d.first.iter().chain(&d.second).any(|f| !f.reply);
    if let Some((x, y)) = turned
        && !doubts.iter().any(inside)
    {
        doubts.retain(|d| d.kind != "not");
        doubts.push(Doubt::new("yesno", Some(x.clone()), Some(y.clone())));
    }
    let mut taken: Vec<(i64, i64)> = a.iter().map(|f| (f.start, f.end)).collect();
    taken.extend(doubts.iter().filter_map(|d| d.first.as_ref().map(|f| (f.start, f.end))));
    let ordinary = || if low.is_empty() || near < TOO_DIFFERENT { None } else { word_doubt(ear1, ear2, lang, &low, &taken) };
    // "3hirtwo": the other ear's words when it wrote a word there. When both did, its facts wait (`Fact::odd`)
    let [broken1, broken2] = lined.broken;
    let mended = || {
        let own = broken1.filter(|_| broken2.is_none() && near >= TOO_DIFFERENT)?;
        let free = !doubts.iter().filter_map(|d| d.place).any(|(start, end)| start < own.1 as i64 && end > own.0 as i64);
        let other = lined.places.in_second(own).filter(|_| free)?;
        Some(Doubt::new("word", Some(words_at(ear1, lang, own)), Some(words_at(ear2, lang, other))))
    };
    let ear2_first = show_from == "ear2" && near >= TOO_DIFFERENT && (broken2.is_none() || broken1.is_some());
    let mend = if ear2_first { None } else { mended() };
    // "سبع إلا" lies partly in a time that has its red line already: then the mark is free for another word
    let touches = |one: (i64, i64), two: (i64, i64)| one.0 < two.1 && two.0 < one.1;
    let marked = |place: (i64, i64)| doubts.iter().filter_map(|x| x.place).any(|x| touches(x, place));
    let check = mend.or_else(|| lined.checks.iter().find(|d| !d.place.is_some_and(marked)).cloned());
    if check.is_some() {
        doubts.extend(near_name.take()); // a line has one quiet check
    }
    let word = check.or(near_name).or_else(ordinary);
    let mut source = if ear2_first { "ear2" } else { "ear1" };
    if !doubts.is_empty() || word.is_some() {
        source = "ear1"; // keep ear 1's words on the screen until the loop has decided
    }
    let (shown_facts, other_facts) = if source == "ear2" { (&b, &a) } else { (&a, &b) };
    let other: HashSet<u64> = doubts.iter().flat_map(|d| [d.first.as_ref(), d.second.as_ref()]).flatten().map(|f| f.uid).collect();
    let fine: Vec<Fact> = shown_facts.iter().filter(|f| !other.contains(&f.uid)).cloned().collect();
    // what the other ear heard for a fact that is shown; the fact itself when it heard the same words
    let partner = |f: &Fact| {
        let uid = lined.pairs.iter().find_map(|(x, y)| if *x == f.uid { Some(*y) } else if *y == f.uid { Some(*x) } else { None })?;
        a.iter().chain(&b).find(|g| g.uid == uid)
    };
    let waits = |f: &Fact| {
        let g = partner(f);
        let ear1 = if source == "ear1" { Some(f) } else { g };
        // "this one fifty" in both: only a text with "this one 50" says that no 150 is meant. And "reels" in both: no coin
        let guess = g.is_some_and(|g| f.with_one.is_some() && g.with_one.is_some() || f.late && g.late);
        ear1.is_some_and(unsure) || unread(f) || f.odd || guess || g.map_or(!lined.alone.contains(&f.uid), |g| g.odd || g.unit.is_some() != f.unit.is_some())
    };
    let shown = match &named {
        Some((one, two)) => if source == "ear2" { two } else { one }.write(),
        None => write(if source == "ear2" { ear2 } else { ear1 }),
    };
    let (own, others) = if source == "ear2" { (ear2, ear1) } else { (ear1, ear2) };
    let has_coin = |f: &Fact| partner(f).is_some_and(|g| g.kind == "amount" && g.unit == f.unit && !g.late);
    let shown = usual_words(shown, own, lang, shown_facts, other_facts, &has_coin);
    // a button says what its own ear wrote
    let other_words = usual_words(Written { text: others.to_string(), changes: Vec::new() }, others, lang, other_facts, &[], &|_| false);
    let mut table = Table { shown, from_ear2: source == "ear2", places: Some(&lined.places), scores: &scores, rows: Vec::new() };
    for f in &fine {
        let state = if waits(f) { State::Held } else { State::Clear };
        let same_words = partner(f).is_some_and(|g| g.uid == f.uid);
        let g = partner(f).filter(|_| !same_words).cloned();
        let (one, two) = if source == "ear2" { (g, Some(f.clone())) } else { (Some(f.clone()), g) };
        table.add(state, one, two, None);
        if same_words && let Some(row) = table.rows.last_mut() {
            row.other_ear_too(); // "one thing", "1 thing": no fact there, but the same words
        }
    }
    doubts.iter().for_each(|d| table.add_doubt(State::Checking, d));
    word.iter().for_each(|d| table.add_doubt(State::Held, d));
    if turned.is_none() {
        let sure = |f: &Fact| !unsure(f);
        let state = if said1.as_ref().is_some_and(sure) && said2.is_some() { State::Clear } else { State::Held };
        if said1.is_some() || said2.is_some() {
            table.add(state, said1, said2, None);
        }
    }
    let quiet: Vec<Fact> = fine.iter().filter(|f| waits(f)).cloned().collect();
    let clear: Vec<Fact> = fine.iter().filter(|f| !quiet.contains(f)).cloned().collect();
    let (shown, facts) = table.done();
    Settled { shown: shown.text, changes: shown.changes, other: other_words, came_from: source, doubts, word, quiet, clear, note: if near < TOO_DIFFERENT { "ear 2 heard something else" } else { "" }, alike: near, facts, first: a, second: b }
}

/// Two lines that an engine only cut into other words (دزت كايت and دزتكايت): their letters are nearly the same.
fn same_letters(ear1: &str, ear2: &str, lang: &str) -> bool {
    let letters = |text: &str| fold(text, lang).chars().filter(|c| c.is_alphanumeric()).collect::<Vec<_>>();
    let (one, two) = (letters(ear1), letters(ear2));
    one.len().max(two.len()) <= LETTERS && SequenceMatcher::new(&one, &two).ratio() >= SAME_LETTERS
}

/// A number that was heard but that nobody can read ("سیوون تھاؤزنڈ"): never clear.
fn unread(f: &Fact) -> bool {
    matches!(f.kind.as_str(), "amount" | "number") && matches!(f.value, Value::Str(_))
}

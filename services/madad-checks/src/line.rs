//! A finished line as the checks see it: its words, its sentences, the words each fact stands on, and which numbers a "not"
//! takes away.

use std::hash::{DefaultHasher, Hash, Hasher};
use std::ops::Range;

use madad_core::key_facts::{LANGS, guess_lang, language};
use madad_core::text::{Token, tokens};
use madad_record::record::{Fact, Line, Proof, Side, State};
use serde_json::Value;

use crate::days::EXPLAINED_LATER;
use crate::look::{Act, Answer, Looked, OurYes, Stance, Use};
use crate::said::Said;
use crate::soft_yes::NoDay;
use crate::value::{self, is_day, is_number};
use crate::words::{self, List};

pub(crate) struct Seen {
    /// As it came, without its translation and readings: nobody here needs them.
    pub line: Line,
    /// `ar`, `ur`, `ur-Latn` or `en`.
    pub lang: &'static str,
    /// Without their `text`: it stands in the line already ([`Seen::written`]).
    pub words: Vec<Token>,
    pub sentences: Vec<Sentence>,
    /// The words of each fact, in the order of `line.facts`.
    pub places: Vec<Range<usize>>,
    /// Of its text and the values of its facts. A question to the first look belongs to these words, whatever the states are.
    pub hash: u64,
    /// The hash of what the first look is asked about it: its text, and the facts that it can point at. A name that is found later changes nothing of that.
    pub asks: u64,
    pub look: Looked,
    /// What they had asked for when the first look was asked about this line of ours, and what it said to that.
    pub yes: OurYes,
    /// The pack of its file came later, so the first look sees it once more.
    pub again: bool,
    /// The answer of the first look came when the line had gone the way without it already.
    pub is_late: bool,
    /// A card about these facts of it had left before that answer was there: our user closed it, or it had its answer.
    pub closed: Vec<String>,
    /// A card of it waits: behind it stands a number that could be the newer one, and the first look at that line is not over.
    pub waits: bool,
    /// The open cards have made way for its numbers, as far as they have to, and nothing about it has changed since.
    pub is_compared: bool,
    /// Its turn was there, and nothing it stands on has changed since.
    pub is_checked: bool,
    /// What was given out for it.
    pub said: Vec<Said>,
    /// The soft yes without a day that was given out for it.
    pub no_day: Option<NoDay>,
    /// The rules that kept something of it back.
    pub kept_quiet: Vec<&'static str>,
    /// The rules of section 8 that kept a card of it back, each once.
    pub held_back: Vec<&'static str>,
    /// How many cards it had, for their ids. The private ones are counted for themselves: the id of another card would tell of them.
    pub cards: u32,
    pub private_cards: u32,
    /// About the memory it takes, without `yes`: [`Seen::bytes`].
    pub bytes: usize,
}

pub(crate) struct Sentence {
    pub words: Range<usize>,
    /// The signs behind its last word.
    end: String,
}

impl Sentence {
    pub fn has_question_mark(&self) -> bool {
        self.end.contains(['?', '؟'])
    }

    /// The ear that wrote it writes signs, and it heard no question.
    pub fn has_full_stop(&self) -> bool {
        self.end.contains(['.', '۔', '!']) && !self.has_question_mark()
    }
}

/// Nobody speaks a longer line, minutes without a pause, or one with more facts. The checks compare the words, the numbers and the
/// names of a line with each other: without an end one line could hold up every call beside it.
const MOST_BYTES: usize = 6_000;
const MOST_FACTS: usize = 100;

const ENDS: [char; 8] = ['.', '!', '?', '؟', '۔', '…', '\n', '\r'];
const COMMAS: [char; 4] = [',', '،', ';', '؛'];

fn is_word(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "word" | "name")
}

fn is_pointable(fact: &Fact) -> bool {
    is_number(fact) || is_day(fact)
}

/// What the letters of a short word take beyond their number.
const LETTERS: usize = 16;
/// What one short line adds to the memory of its call, measured on the relay (tests/hearing_memory.rs: 2,400).
const LEAST: usize = 2_600;

/// Each value, each word and each fact takes room of its own, however short it is.
fn bytes(line: &Line, words: usize) -> usize {
    let mut line = line.clone();
    // A state that nobody knows cannot be written, and the line would weigh nothing.
    line.state = State::Clear;
    line.facts.iter_mut().for_each(|fact| fact.state = State::Clear);
    let json = serde_json::to_vec(&line).unwrap_or_default();
    let values = |json: &[u8]| json.iter().filter(|sign| matches!(sign, b',' | b'[' | b'{')).count();
    // The value of a fact may be any JSON, and there a small number takes as much room as the largest value.
    let any = line.facts.iter().flat_map(|fact| fact.value.iter().chain(fact.also.iter().map(|also| &also.value)));
    let any: usize = any.map(|value| values(&serde_json::to_vec(value).unwrap_or_default()) * size_of::<Value>()).sum();
    let all = size_of::<Seen>() + json.len() + 2 * line.shown.text.len() + 32 * values(&json) + any + (size_of::<Token>() + LETTERS) * words + line.facts.len() * size_of::<Fact>();
    all.max(LEAST)
}

impl Seen {
    pub fn new(line: &Line) -> Self {
        let mut line = line.clone();
        (line.translation, line.heard, line.ear2) = (None, None, None);
        line.facts.iter_mut().for_each(|fact| fact.readings.clear());
        // Such a line is not even cut into words. It keeps its place, empty and as if it was still moving: what an earlier version
        // of it brought is taken back.
        if line.shown.text.len() > MOST_BYTES || line.facts.len() > MOST_FACTS {
            (line.shown.text, line.facts, line.state) = (String::new(), Vec::new(), State::Moving);
        }
        let text = &line.shown.text;
        let lang = line.lang.as_deref().map_or_else(|| guess_lang(text), language);
        let lang = LANGS.into_iter().find(|known| *known == lang).unwrap_or("en");
        let mut words = tokens(text, lang);
        // Places count UTF-16 units, words count characters: how many units stand before each character, and before the end.
        let units: Vec<usize> = std::iter::once(0).chain(text.chars().scan(0, |units, c| {
            *units += c.len_utf16();
            Some(*units)
        })).collect();
        let place = |fact: &Fact| {
            let [from, to] = fact.in_shown;
            let first = words.iter().position(|word| units[word.end] > from).unwrap_or(words.len());
            first..words.iter().rposition(|word| units[word.start] < to).map_or(first, |last| (last + 1).max(first))
        };
        let places = line.facts.iter().map(place).collect();
        let mut sentences = sentences(text, &words);
        // A line stays as long as its call: no letter twice, and no room for what never comes.
        for word in &mut words {
            word.text = String::new();
            word.word.shrink_to_fit();
            word.gap.shrink_to_fit();
        }
        words.shrink_to_fit();
        sentences.shrink_to_fit();
        Seen {
            bytes: bytes(&line, words.len()),
            lang,
            sentences,
            places,
            hash: hash(&line, |_| true),
            asks: hash(&line, is_pointable),
            words,
            line,
            look: Looked::NotAsked,
            yes: OurYes::default(),
            again: false,
            is_late: false,
            closed: Vec::new(),
            waits: false,
            is_compared: false,
            is_checked: false,
            said: Vec::new(),
            no_day: None,
            kept_quiet: Vec::new(),
            held_back: Vec::new(),
            cards: 0,
            private_cards: 0,
        }
    }

    /// About the memory it takes.
    pub fn bytes(&self) -> usize {
        self.bytes + self.yes.bytes()
    }

    /// Its words at this place as they were written, with one space between them.
    pub fn written(&self, place: &Range<usize>) -> String {
        let letters = |word: &Token| self.line.shown.text.chars().skip(word.start).take(word.end - word.start).collect::<String>();
        self.words[place.clone()].iter().map(letters).collect::<Vec<_>>().join(" ")
    }

    /// Finished, from one of the two sides, and no loudspeaker.
    pub fn is_spoken(&self) -> bool {
        matches!(self.line.side, Side::Me | Side::Them) && !self.line.echo && !matches!(self.line.state, State::Moving | State::Unknown)
    }

    /// It may be used: every "not" and every "yes" in it is clear, and of its values at least one. Beside a value in doubt another
    /// one may still count: which one, says `said::counted`.
    pub fn counts(&self) -> bool {
        let is_clear = |fact: &&Fact| fact.state == State::Clear;
        let is_turn = |fact: &&Fact| matches!(fact.kind.as_str(), "not" | "yesno");
        let facts = || self.line.facts.iter().filter(|fact| !is_word(fact));
        let mut values = facts().filter(|fact| !is_turn(fact)).peekable();
        let is_settled = facts().next().is_some() || !matches!(self.line.state, State::Held | State::NotChecked);
        self.is_spoken() && is_settled && facts().filter(is_turn).all(|fact| is_clear(&fact)) && (values.peek().is_none() || values.any(|fact| is_clear(&fact)))
    }

    /// Beside fact `at`, a value of this kind, stands one in doubt that could be another value for the same topic: then nobody knows
    /// which of the two counts. An amount beside a percent in doubt is fine.
    pub fn has_a_rival(&self, at: usize, kind: &str) -> bool {
        let is_day = |kind: &str| matches!(kind, "date" | "month" | "weekday" | "day" | "event");
        let could_be = |fact: &Fact| matches!(fact.kind.as_str(), "number" | "time" | "per") || fact.kind == kind || (is_day(&fact.kind) && is_day(kind)) || !fact.two_meanings.is_empty();
        self.line.facts.iter().enumerate().any(|(i, fact)| i != at && fact.state != State::Clear && !is_word(fact) && could_be(fact))
    }

    /// The first look may be asked already: nothing in it is in doubt, although the second ear may not have answered yet.
    pub fn may_be_asked(&self) -> bool {
        self.is_spoken() && self.line.facts.iter().all(|fact| is_word(fact) || matches!(fact.state, State::Clear | State::Held))
    }

    /// A question about it is open: about the whole line, or only once more about its yes.
    pub fn is_asked_about(&self) -> bool {
        self.yes.is_asked_again || matches!(self.look, Looked::Waiting | Looked::Slow)
    }

    /// The second ear or the first look has not answered yet, but soon will. Only for a line that the first look has to see: no
    /// other one changes what a later line means.
    pub fn is_on_its_way(&self) -> bool {
        match self.look {
            Looked::Waiting => true,
            Looked::Fits(_) => !self.counts() && self.may_be_asked(),
            _ => false,
        }
    }

    pub fn end_ms(&self) -> u64 {
        self.line.end_ms.unwrap_or(self.line.start_ms)
    }

    /// The facts with a number, with their place in `line.facts`.
    pub fn numbers(&self) -> impl DoubleEndedIterator<Item = (usize, &Fact)> {
        self.line.facts.iter().enumerate().filter(|(_, fact)| is_number(fact))
    }

    /// What the first look can point at: its numbers and its days.
    pub fn pointable(&self) -> impl Iterator<Item = (usize, &Fact)> {
        self.line.facts.iter().enumerate().filter(|(_, fact)| is_pointable(fact))
    }

    /// What the first look says, when it was asked and its answer fits.
    pub fn answer(&self) -> Option<&Answer> {
        if let Looked::Answer(answer) = &self.look { Some(answer) } else { None }
    }

    /// What the first look says, as soon as somebody has read the line: its topics may still be without their ids.
    pub fn reading(&self) -> Option<&Answer> {
        match &self.look {
            Looked::Answer(answer) => Some(answer),
            Looked::Fits(fitting) => Some(&fitting.answer),
            _ => None,
        }
    }

    /// What the line does.
    pub fn act(&self) -> Option<(Act, Use)> {
        self.reading().map(|answer| (answer.act, answer.when))
    }

    /// `f1` for `them-5/f1`.
    pub fn short_id(fact: &Fact) -> &str {
        fact.id.rsplit('/').next().unwrap_or_default()
    }

    /// No word here belongs to a fact in doubt.
    pub fn is_sure(&self, words: &Range<usize>) -> bool {
        let overlaps = |place: &Range<usize>| place.start < words.end && words.start < place.end;
        !self.line.facts.iter().zip(&self.places).any(|(fact, place)| fact.state != State::Clear && overlaps(place))
    }

    pub fn holds(&self, list: List) -> bool {
        !words::find(list, &self.words, self.lang).is_empty()
    }

    pub fn sentence_of(&self, word: usize) -> Option<&Sentence> {
        self.sentences.iter().find(|sentence| sentence.words.contains(&word))
    }

    /// A sign stands before this word, or nothing does.
    pub fn begins_a_part(&self, word: usize) -> bool {
        word == 0 || self.has_sign_before(word, &COMMAS) || self.has_sign_before(word, &ENDS)
    }

    /// The signs between two words that follow each other: what stands before word `at`.
    fn has_sign_before(&self, at: usize, signs: &[char]) -> bool {
        self.words.get(at).is_some_and(|word| word.gap.contains(signs))
    }

    /// The words around these without a sign between them.
    pub fn clause(&self, at: &Range<usize>) -> Range<usize> {
        let breaks = |word: usize| self.words[word].gap.contains([',', '،', ';', '؛', '.', '!', '?', '؟', '۔', '…', '\n', ':']);
        let start = (1..=at.start).rev().find(|word| breaks(*word)).unwrap_or(0);
        let end = (at.end..self.words.len()).find(|word| breaks(*word)).unwrap_or(self.words.len());
        start..end
    }

    /// Every "not" and "no" of the line.
    pub fn every_not(&self) -> impl Iterator<Item = &Range<usize>> {
        let is_not = |fact: &Fact| fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().is_some_and(|value| value == "no"));
        self.line.facts.iter().zip(&self.places).filter(move |(fact, place)| is_not(fact) && !place.is_empty()).map(|(_, place)| place)
    }

    /// Its words without every "not" and "no", each with its place in the line: a "not" may stand in the middle of a phrase.
    pub fn without_its_nots(&self) -> (Vec<Token>, Vec<usize>) {
        let nots = words::marks(self.words.len(), self.every_not().cloned());
        self.words.iter().enumerate().filter(|(at, _)| !nots[*at]).map(|(at, word)| (word.clone(), at)).unzip()
    }

    /// The numbers that a "not" or a "no" takes away, as places in `line.facts`. The word itself says which side it looks at,
    /// because people mix languages:
    /// - "no", لا: the number before it. "No, four thousand" is a clear four thousand. But لا with a word behind it is a
    ///   "do not": then the number behind that does not count, unless a comma stands before it.
    /// - نہیں, "nahi": the number before it, when no comma stands between.
    /// - "not", مو, ليس and all others: the number behind it, when no other word stands between.
    ///
    /// In a question it takes nothing away: `asks_for_a_yes`.
    pub fn denied(&self) -> Vec<usize> {
        self.nots().into_iter().filter(|(not, number)| !self.asks_for_a_yes(not, *number)).map(|(_, number)| number).collect()
    }

    /// "Wasn't 4,000 the price?", "کیا آپ نے چار ہزار نہیں کہے تھے؟", "…, no?": who asks like this believes the number. Not when the
    /// question only hangs on ("it is not 4,000, right?"), and not between two numbers ("not 4,000 but 5,000?").
    fn asks_for_a_yes(&self, not: &Range<usize>, number: usize) -> bool {
        let place = &self.places[number];
        let Some(sentence) = self.sentence_of(place.start).filter(|sentence| sentence.words.contains(&not.start)) else { return false };
        // "One minute, wasn't it 4,000?": a time of another size, or a month, is no second number for the same thing.
        let size = |at: usize| self.line.facts[at].value.as_ref().and_then(Value::as_f64);
        let is_of_another_kind = |at: usize| {
            let [one, other] = [at, number].map(|at| self.line.facts[at].kind.as_str());
            let is_time = |kind: &str| matches!(kind, "duration" | "month" | "date" | "time");
            (one == "percent") != (other == "percent") || (is_time(one) != is_time(other) && !size(at).zip(size(number)).is_some_and(|(at, number)| value::is_near(at, number)))
        };
        let is_one_of_two = |(at, _): (usize, &Fact)| at != number && sentence.words.contains(&self.places[at].start) && !is_of_another_kind(at);
        let hangs_on = not.end == sentence.words.end && sentence.has_question_mark() && self.is_said_before(not, sentence);
        !self.numbers().any(is_one_of_two) && (hangs_on || self.is_asked(place, self.answer().is_some_and(|answer| answer.act == Act::Question)))
    }

    /// "آپ نے چار ہزار کہے تھے نہیں؟" ends with a "…, right?". "چار ہزار میں کیوں نہیں؟" and "چار ہزار کافی نہیں؟" end with the same word
    /// and only want the price. So a نہیں at the end needs a word of saying or agreeing before it, and none that judges.
    fn is_said_before(&self, not: &Range<usize>, sentence: &Sentence) -> bool {
        let holds = |lists: &[List]| words::places(lists, &self.words, self.lang).any(|at| sentence.words.contains(&at.start) && at.end <= not.start);
        let is_urdu = words::find(List::No, &self.words, self.lang).iter().any(|(at, writing)| at.start == not.start && writing.starts_with("ur"));
        !holds(&[List::Judges]) && (!is_urdu || holds(&[List::AsksWhatWasSaid, List::Agreed]))
    }

    /// A "not" right before this number asks for a yes: "wasn't 4,000 the price?"
    pub fn opens_with_a_not(&self, number: usize) -> bool {
        self.nots().iter().any(|(not, taken)| *taken == number && not.end <= self.places[number].start && self.asks_for_a_yes(not, number))
    }

    /// A "not" or a "no" belongs to this number.
    pub fn has_a_not(&self, number: usize) -> bool {
        self.nots().iter().any(|(_, taken)| *taken == number)
    }

    /// Every "not" and "no", with the number that it belongs to.
    fn nots(&self) -> Vec<(Range<usize>, usize)> {
        let no_words = words::find(List::No, &self.words, self.lang);
        let not_to_forget: Vec<usize> = words::places(&[List::DoNotForget], &self.words, self.lang).map(|at| at.start).collect();
        let mut nots = Vec::new();
        for (fact, place) in self.line.facts.iter().zip(&self.places) {
            let is_no = fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().and_then(|v| v.as_str()) == Some("no"));
            // "Don't forget the 4,000" says it.
            if !is_no || place.is_empty() || not_to_forget.contains(&place.start) {
                continue;
            }
            let before = self.numbers().rfind(|(i, _)| self.places[*i].end <= place.start);
            let after = self.numbers().find(|(i, _)| self.places[*i].start >= place.end);
            // A sign between two places: any gap from the word behind the first one to the first word of the second.
            let sign = |from: usize, to: usize, signs: &[&[char]]| (from..=to).any(|at| signs.iter().any(|signs| self.has_sign_before(at, signs)));
            let taken = match no_words.iter().find(|(at, _)| at.start < place.end && place.start < at.end).map(|(_, writing)| *writing) {
                Some("ur" | "ur-Latn") => before.filter(|(i, _)| !sign(self.places[*i].end, place.start, &[&COMMAS, &ENDS])),
                Some("ar") => {
                    let do_not = after.filter(|(i, _)| {
                        let number = self.places[*i].start;
                        number > place.end && !sign(place.end, number, &[&COMMAS, &ENDS])
                    });
                    // «خمسة أيام، فلا تعزمون أحد»: a new part begins, and the "not" belongs to its verb. «قبل لا نبدأ» is "before we begin".
                    let is_of_a_verb = |i: usize| place.end < self.words.len() && !self.begins_a_part(place.end) && sign(self.places[i].end, place.start, &[&COMMAS, &ENDS]);
                    let is_before = place.start > 0 && self.words[place.start - 1].word == "قبل";
                    // «بسبعة عشر ألف ولا تقول لأحد» is "and don't tell anybody", without a comma. Before a number «ولا» is an "or".
                    let is_and_not = matches!(self.words[place.start].word.as_str(), "ولا" | "فلا") && place.end < self.words.len() && !self.begins_a_part(place.end) && !self.places.iter().any(|at| at.start == place.end);
                    do_not.or(before.filter(|(i, _)| !is_of_a_verb(*i) && !is_before && !is_and_not))
                }
                Some(_) => before,
                None => after.filter(|(i, _)| self.places[*i].start == place.end),
            };
            nots.extend(taken.map(|(i, _)| (place.clone(), i)));
        }
        nots
    }

    /// Whether these words are asked: "can it be the fifteenth?". A question that only hangs on ("…, right?") asks nothing.
    /// `is_question`: what the first look says, for an engine that writes no question marks.
    pub fn is_asked(&self, words: &Range<usize>, is_question: bool) -> bool {
        let Some(sentence) = self.sentence_of(words.start) else { return false };
        let has_marks = self.sentences.iter().any(Sentence::has_question_mark);
        let asks = if has_marks { sentence.has_question_mark() } else { is_question };
        if !asks {
            return false;
        }
        // "…, کیوں نہیں؟" is a "why not?", although نہیں alone hangs on.
        let judges: Vec<usize> = words::places(&[List::Judges], &self.words, self.lang).map(|at| at.end).collect();
        let is_tag = |at: &Range<usize>| at.end == sentence.words.end && at.start > words.start && !judges.contains(&at.start);
        let tag = words::find(List::Tags, &self.words, self.lang).into_iter().find(|(at, _)| is_tag(at));
        !tag.is_some_and(|(at, _)| at.start >= words.end)
    }

    /// Whether this number is only asked for: by the signs and words of the line, or because the first look says that it is only a wish. People
    /// wish without a question mark: "the shop, make it 5,000 for me. And could Urdu come first?".
    pub fn is_wanted(&self, fact: usize, is_question: bool) -> bool {
        self.is_asked(&self.places[fact], is_question) || self.is_wished(fact)
    }

    /// The first look says that they only wish for this number. A line that it calls a statement asks for nothing, "I told my family to come, in
    /// eight days it is all painted", unless they wait for an answer.
    pub fn is_wished(&self, fact: usize) -> bool {
        self.stance(fact) == Some(Stance::Wish) && self.reading().is_some_and(|answer| answer.act != Act::Statement || answer.asks_me)
    }

    /// No answer comes any more. An explanation that waited for one has its turn.
    pub fn explains_now(&mut self) {
        if self.kept_quiet.contains(&EXPLAINED_LATER) {
            self.is_checked = false;
        }
    }

    /// What the speaker does with this number, by the first look.
    pub fn stance(&self, fact: usize) -> Option<Stance> {
        self.reading()?.facts.iter().find(|pointed| pointed.fact == fact)?.stance
    }

    /// One of its sentences is a question: three words at least, with a question mark behind them or a question word before them.
    /// "Right?" and "You know?" ask nothing.
    pub fn holds_a_question(&self) -> bool {
        self.questions().any(|sentence| sentence.words.len() >= 3)
    }

    /// Its sentences with a question mark behind them or a question word before them.
    pub fn questions(&self) -> impl Iterator<Item = &Sentence> {
        let mut begins = vec![false; self.words.len()];
        words::places(&[List::Asks, List::AsksFirst], &self.words, self.lang).for_each(|at| begins[at.start] = true);
        self.sentences.iter().filter(move |sentence| sentence.has_question_mark() || begins.get(sentence.words.start) == Some(&true))
    }

    /// The number is said, and only what stands behind it is asked: "4,500 riyals, when can you start?", "4,500 riyals, can you do that?".
    /// "Can you do 4,500, because …?" asks about the number itself. In doubt it is said.
    pub fn asks_behind(&self, number: &Range<usize>) -> bool {
        let Some(sentence) = self.sentence_of(number.start) else { return false };
        let own = self.clause(number);
        let places = |lists: &[List]| -> Vec<Range<usize>> { words::places(lists, &self.words, self.lang).collect() };
        let lead = words::marks(self.words.len(), places(&[List::Filler, List::TakesBack]));
        let first = own.clone().find(|at| !lead[*at]).unwrap_or(own.start);
        // "The website is 4,500": one word asks only where the part begins, "can you" anywhere before the number.
        let asks_first = |at: &Range<usize>| at.start == first || (at.len() > 1 && own.contains(&at.start) && at.end <= number.start);
        let when = places(&[List::When]);
        let is_asked = places(&[List::AsksFirst]).iter().any(asks_first) || places(&[List::Asks]).iter().any(|at| own.contains(&at.start) && !when.contains(at));
        // An engine that writes no comma: "okay 4,500 riyals when can you start?"
        let is_behind = |at: &Range<usize>| at.start >= number.end && at.start < own.end;
        !is_asked && (own.end < sentence.words.end || when.iter().any(is_behind) || places(&[List::AsksFirst]).iter().any(|at| at.len() > 1 && is_behind(at)))
    }

    /// "5,000 riyals, *50 percent now and the rest on Thursday*", "…, *half now and half later*", "…, *2,500 now and the rest later*": the
    /// words that only say how this number is paid, because they stand behind a share of it, or with one in another part of the line.
    /// "5,000 riyals now and the rest on Thursday" has none: there it is a part itself.
    pub fn shares_of(&self, number: usize) -> Vec<bool> {
        let (place, count) = (&self.places[number], self.words.len());
        let size = |fact: &Fact| fact.value.as_ref().and_then(serde_json::Value::as_f64);
        let whole = size(&self.line.facts[number]);
        let is_less = |fact: &Fact| matches!(fact.kind.as_str(), "amount" | "number") && whole.zip(size(fact)).is_some_and(|(whole, less)| less < whole && value::is_near(whole, less));
        let numbers = self.numbers().filter(|(at, fact)| *at != number && (fact.kind == "percent" || is_less(fact))).map(|(at, _)| self.places[at].clone());
        let shares = words::marks(count, numbers.chain(words::places(&[List::Fraction], &self.words, self.lang)));
        let behind = (place.end..count).find(|word| shares[*word]).unwrap_or(count);
        let mut marks = vec![false; count];
        marks[behind..].fill(true);
        let (own, mut from) = (self.clause(place), 0);
        while from < count {
            let part = self.clause(&(from..from + 1));
            from = part.end;
            if part != own && shares[part.clone()].contains(&true) {
                marks[part].fill(true);
            }
        }
        marks
    }

    /// Every word about a part of a price says how this number is paid, and there is one.
    pub fn is_paid_in_parts(&self, number: usize) -> bool {
        let mut parts = words::places(&[List::Part, List::Sends], &self.words, self.lang).peekable();
        parts.peek().is_some() && {
            let shares = self.shares_of(number);
            parts.all(|part| shares[part.start])
        }
    }

    /// Behind a comma or the end of a sentence they ask for a better price: "5,000 is too much, *can you do better?*", "…, *can you do
    /// 4,000 riyals?*". Not when anything else stands between: "…, but I will pay it, can you do the next one for less?"
    pub fn asks_for_a_better_price(&self, number: &Range<usize>) -> Option<usize> {
        let end = self.clause(number).end;
        let places = |lists: &[List]| -> Vec<Range<usize>> { words::places(lists, &self.words, self.lang).collect() };
        let filler = words::marks(self.words.len(), places(&[List::Filler]));
        let first = (end..self.words.len()).find(|at| !filler[*at])?;
        let begins = places(&[List::Asks, List::AsksFirst, List::AboutThePrice]).iter().any(|at| at.start == first);
        let is_a_question = self.sentences.last().is_some_and(Sentence::has_question_mark) || self.holds_a_question();
        let has_an_amount = || self.places.iter().zip(&self.line.facts).any(|(at, fact)| fact.kind == "amount" && at.start >= first);
        (begins && is_a_question && (has_an_amount() || places(&[List::AboutThePrice]).iter().any(|at| at.start >= first))).then_some(end)
    }

    /// The words behind the last comma of a sentence, when that stands behind word `from`: "you said that, *remember*?"
    pub fn tail(&self, sentence: &Sentence, from: usize) -> Option<Range<usize>> {
        let comma = (from..sentence.words.end).rev().find(|at| self.has_sign_before(*at, &COMMAS))?;
        Some(comma..sentence.words.end)
    }

    /// The sentence with these words, word for word, as a proof from this call. A line has times only for its facts, so the times
    /// reach from the fact before the sentence to the fact behind it: they play a little more at most, never less. When a fact is the
    /// first or the last word itself, its own time is exact.
    pub fn quote(&self, fact: Option<usize>) -> Option<Proof> {
        let line = &self.line;
        let end = line.end_ms.filter(|end| *end > line.start_ms)?;
        let words = match fact.and_then(|fact| self.places.get(fact)).filter(|place| !place.is_empty()) {
            Some(place) => self.sentence_of(place.start)?.words.start..self.sentence_of(place.end - 1)?.words.end,
            None => 0..self.words.len(),
        };
        let (first, last) = (self.words.get(words.start)?, self.words.get(words.end.checked_sub(1)?)?);
        // The signs behind the last word belong to the sentence, a space does not.
        let behind = self.words.get(words.end).map_or_else(|| line.shown.text.chars().count(), |next| next.start);
        let from = if words.start == 0 { 0 } else { first.start };
        let quote: String = line.shown.text.chars().skip(from).take(behind.max(last.end) - from).collect();
        let sounds = line.facts.iter().zip(&self.places).filter_map(|(fact, place)| Some((place, fact.sound?)));
        let (mut start_ms, mut end_ms) = (line.start_ms, end);
        for (place, [starts, ends]) in sounds {
            if place.end <= words.start {
                start_ms = start_ms.max(ends);
            } else if place.start >= words.end {
                end_ms = end_ms.min(starts);
            }
            if place.start == words.start && !place.is_empty() {
                start_ms = start_ms.max(starts);
            }
            if place.end == words.end && !place.is_empty() {
                end_ms = end_ms.min(ends);
            }
        }
        if start_ms >= end_ms || end_ms > end {
            (start_ms, end_ms) = (line.start_ms, end);
        }
        Some(Proof::ThisCall {
            line_id: line.id.clone(),
            fact_id: fact.and_then(|fact| line.facts.get(fact)).map(|fact| fact.id.clone()),
            start_ms,
            end_ms,
            said_by: line.side,
            quote: quote.trim().into(),
            quote_lang: line.lang.clone().unwrap_or_else(|| self.lang.into()),
        })
    }
}

fn hash(line: &Line, counts: fn(&Fact) -> bool) -> u64 {
    let mut hasher = DefaultHasher::new();
    line.shown.text.hash(&mut hasher);
    for fact in line.facts.iter().filter(|fact| counts(fact)) {
        let value = fact.value.as_ref().map(ToString::to_string);
        let range = fact.range.as_ref().map(|range| &range.with);
        (&fact.id, &fact.kind, value, &fact.unit, &fact.per, range, fact.soft, &fact.two_meanings, fact.also.len(), fact.in_shown).hash(&mut hasher);
    }
    hasher.finish()
}

/// A dot inside a number or a sign of money (5.000, د.إ) belongs to its word, so every dot between two words ends a sentence.
fn sentences(text: &str, words: &[Token]) -> Vec<Sentence> {
    let mut sentences = Vec::new();
    let mut start = 0;
    for at in 1..=words.len() {
        let gap = match words.get(at) {
            Some(word) => word.gap.clone(),
            None => text.chars().skip(words[at - 1].end).collect(),
        };
        if at == words.len() || gap.contains(ENDS) {
            sentences.push(Sentence { words: start..at, end: gap });
            start = at;
        }
    }
    sentences
}

//! What somebody did, and what is only wished, planned or asked for: "we want to sign" is no "we signed". For the first step
//! only. The words are the part `deeds` of data/words.json.

use std::collections::{HashMap, HashSet};
use std::hash::{DefaultHasher, Hash, Hasher};

use madad_core::key_facts::arabic_prefixes;
use madad_core::text::Token;
use serde_json::Value as J;

use crate::lang::{LANGS, Lang};
use crate::words::{Hit, Level, Table, Text, is_pause};

/// How a word speaks of a deed. One word can do it in more than one way.
const DONE: u8 = 1;
/// It is done, or somebody is told to do it: "وقعوا".
const ORDER: u8 = 2;
/// Who says it does it: "we agree".
const NOW: u8 = 4;
/// Enough in the line, and nothing in the answer: "gave" for "paid".
const LINE: u8 = 8;
/// The deed, not done yet: "to sign".
const YET: u8 = 16;
/// It is done when the one who did it stands in front of it: "البنك دفع" is "the bank paid", and "دفع" alone also "the paying"; "آپ نے بھیج
/// دیں" is "you sent them", and "بھیج دیں" is "send them".
const HE: u8 = 32;

/// Enough in the line for every deed, and the name of none: "done", "تم".
const ANY: u8 = 64;

/// How a phrase speaks of each deed, by the number of the deed.
type Of = [u8; 8];

/// The phrases of a language by the hash of their words: they are twenty thousand with all their endings, and as words they would hold 7 MB.
type Phrases = HashMap<u64, Of>;

pub(crate) struct Deeds {
    names: Vec<String>,
    phrases: [Phrases; 4],
    /// So many words has the longest phrase.
    longest: usize,
    /// Words that only say when it was done or for whom, by the first of them: they may stand in the middle of any phrase.
    between: [HashMap<String, Vec<Vec<String>>>; 4],
    /// `wish` is `Sure`, `will` is `Likely`, `if` is `Maybe`, `that` is `Weak`, `behind` is `Near`.
    waits: [Table; 4],
    /// "Karenge" is "will do" in one word.
    will_end: [Vec<String>; 4],
    /// "He" and "who": the one who did it. Then the words that begin another sentence, where somebody else can be the one.
    who: [[HashSet<String>; 2]; 4],
    /// Another sentence begins behind these, and nothing in front of them holds for it.
    but: [HashSet<String>; 4],
    /// The words of `if` that only say when: "after", "لما".
    when: [Vec<Vec<String>>; 4],
    /// Verbs that are no deed, and that a word of `when` belongs to: "كلمناهم" is "we talked to them".
    met: [HashSet<String>; 4],
}

/// A deed that a text speaks of.
struct Deed {
    at: usize,
    len: usize,
    of: Of,
    /// The one who did it stands in front of it.
    is_he: bool,
    /// An "and" is written together with it: "ودفعوا".
    is_and: bool,
}

/// A text with its deeds, and with all that says that something is not done yet.
struct Side<'a> {
    text: &'a Text,
    waits: Vec<Hit>,
    /// `true`: it stands behind a "want to", an "if" or a "not", so it is not done.
    deeds: Vec<(Deed, bool)>,
}

impl Deed {
    /// The deeds it speaks of in one of these ways.
    fn all(&self, ways: u8) -> impl Iterator<Item = usize> + '_ {
        let way = move |way: u8| if way & HE != 0 && self.is_he { DONE } else { way };
        self.of.iter().enumerate().filter(move |(_, one)| way(**one) & ways != 0).map(|(deed, _)| deed)
    }

    fn is(&self, ways: u8) -> bool {
        self.all(ways).next().is_some()
    }
}

/// Every form of an Arabic verb with what is written together with it: "وقعنا" and "وقعناه", "نرسل", "سنرسل" and "نرسله لكم".
fn arabic_forms(word: &str, is_done: bool) -> Vec<String> {
    const WHOM: [&str; 10] = ["ه", "ها", "هم", "كم", "ك", "لك", "لكم", "له", "لهم", "لنا"];
    const SOON: [&str; 3] = ["س", "ح", "ه"];
    // "وقعوا" and "وقعوه"
    let stem = word.strip_suffix("وا").map_or(word.to_string(), |stem| format!("{stem}و"));
    let mut all = vec![word.to_string()];
    // "دفعة" is a payment, and not "he paid it".
    if !is_done || word.ends_with("نا") || word.ends_with('ت') || word.ends_with("وا") {
        all.extend(WHOM.iter().map(|whom| format!("{stem}{whom}")));
    }
    if !is_done && word.starts_with(['ن', 'ي', 'ت', 'ا']) {
        all.extend(SOON.iter().flat_map(|soon| all.iter().map(move |word| format!("{soon}{word}"))).collect::<Vec<_>>());
    }
    all
}

impl Deeds {
    /// `keys`: the words of each phrase of a list as a text of this language has them. `table`: a table of the lists under these names.
    pub fn load(d: &J, keys: impl Fn(&J, Lang) -> Vec<Vec<String>>, table: impl Fn(&J, Lang) -> Table) -> Self {
        let words = d["words"].as_object().expect("deeds.words");
        let mut deeds = Self {
            names: words.keys().cloned().collect(),
            phrases: LANGS.map(|_| HashMap::new()),
            longest: 0,
            between: LANGS.map(|_| HashMap::new()),
            waits: LANGS.map(|lang| table(&d["waits"], lang)),
            will_end: LANGS.map(|lang| keys(&d["waits"][lang.tag()]["will_end"], lang).into_iter().flatten().collect()),
            who: LANGS.map(|lang| ["did", "new"].map(|name| keys(&d["who"][lang.tag()][name], lang).into_iter().flatten().collect())),
            but: LANGS.map(|lang| keys(&d["waits"][lang.tag()]["but"], lang).into_iter().flatten().collect()),
            when: LANGS.map(|lang| keys(&d["waits"][lang.tag()]["when"], lang)),
            met: LANGS.map(|lang| keys(&d["waits"][lang.tag()]["met"], lang).into_iter().flatten().collect()),
        };
        for lang in LANGS {
            // People mix English words into Arabic and Urdu, and Roman Urdu into Urdu.
            let more: &[Lang] = match lang {
                Lang::Ar => &[Lang::En],
                Lang::Ur => &[Lang::En, Lang::UrLatn],
                _ => &[],
            };
            let all = || std::iter::once(&lang).chain(more);
            for key in all().flat_map(|from| keys(&d["between"][from.tag()], lang)) {
                deeds.between[lang as usize].entry(key[0].clone()).or_default().push(key);
            }
            for from in all() {
                let list = |name: &str| keys(&d[name][from.tag()], lang);
                let (past, past_he) = (list("past"), list("past_he"));
                let verbs = [(list("past_verb"), DONE), (list("past_verb_he"), HE | YET)];
                for (deed, (_, lists)) in words.iter().enumerate() {
                    let of = |name: &str| keys(&lists[from.tag()][name], lang);
                    for (name, way) in [("done", DONE), ("order", ORDER), ("now", NOW), ("line", LINE), ("yet", YET), ("he", HE | LINE)] {
                        for key in of(name) {
                            match (key.as_slice(), from) {
                                ([word], Lang::Ar) if way & (LINE | NOW) == 0 || name == "he" => {
                                    arabic_forms(word, way != YET).into_iter().for_each(|word| deeds.add(lang, vec![word], deed, way));
                                }
                                // "He did pay"
                                ([_], Lang::En) if way == YET => deeds.add(lang, key, deed, YET | HE),
                                _ => deeds.add(lang, key, deed, way),
                            }
                        }
                    }
                    let mut put = |first: &[String], then: &[String], way: u8| deeds.add(lang, [first, then].concat(), deed, way);
                    for (name, alone) in [("noun", YET), ("thing", 0)] {
                        for noun in of(name) {
                            for past in &past {
                                if *from == Lang::Ar { put(past, &noun, DONE) } else { put(&noun, past, DONE) }
                            }
                            past_he.iter().for_each(|past| put(&noun, past, HE | alone));
                            if alone != 0 {
                                put(&noun, &[], alone);
                            }
                        }
                    }
                    for stem in of("stem") {
                        verbs.iter().for_each(|(all, way)| all.iter().for_each(|past| put(&stem, past, *way)));
                    }
                    of("other").iter().for_each(|other| put(other, &[], 0));
                }
                for key in list("any") {
                    (0..words.len()).for_each(|deed| deeds.add(lang, key.clone(), deed, ANY));
                }
            }
            deeds.phrases[lang as usize].shrink_to_fit();
        }
        deeds
    }

    fn add(&mut self, lang: Lang, key: Vec<String>, deed: usize, way: u8) {
        if key.is_empty() {
            return;
        }
        let (mut hash, mut len, mut k) = (DefaultHasher::new(), 0, 0);
        while k < key.len() {
            key[k].hash(&mut hash);
            len += 1;
            k = self.behind(lang, k + 1, |k| key.get(k).map(String::as_str));
        }
        self.phrases[lang as usize].entry(hash.finish()).or_default()[deed] |= way;
        self.longest = self.longest.max(len);
    }

    /// The next word of a phrase, behind all that only says when or for whom: "payment (kal) ho gayi", "تم (أمس) توقيع العقد".
    fn behind<'a>(&self, lang: Lang, mut k: usize, word: impl Fn(usize) -> Option<&'a str>) -> usize {
        // "Payment aap ko kal subah kar di". Nobody says more than that.
        for _ in 0..3 {
            let fits = |key: &&Vec<String>| key.iter().enumerate().all(|(n, one)| word(k + n) == Some(one.as_str()));
            let Some(all) = word(k).and_then(|first| self.between[lang as usize].get(first)) else { break };
            let Some(len) = all.iter().filter(fits).map(Vec::len).max() else { break };
            k += len;
        }
        k
    }

    /// The longest phrase that begins with this word. `word`: how it is written here.
    fn phrase(&self, toks: &[Token], i: usize, word: &str, lang: Lang) -> Option<(usize, Of)> {
        let next = |k: usize| toks.get(k).filter(|next| !is_pause(&next.gap, false)).map(|next| next.word.as_str());
        let (mut hash, mut found, mut k) = (DefaultHasher::new(), None, i);
        word.hash(&mut hash);
        for _ in 0..self.longest {
            found = self.phrases[lang as usize].get(&hash.finish()).map(|of| (k + 1 - i, *of)).or(found);
            k = self.behind(lang, k + 1, next);
            let Some(word) = next(k) else { break };
            word.hash(&mut hash);
        }
        found
    }

    /// Every deed that a text speaks of, from left to right.
    fn read(&self, text: &Text) -> Vec<Deed> {
        let (toks, mut out, mut i) = (&text.toks, Vec::new(), 0);
        while i < toks.len() {
            let joined = || {
                let and = arabic_prefixes(&toks[i].word).into_iter().filter(|_| text.lang == Lang::Ar);
                // "بنوقع" is "we will sign", and nobody writes "بوقعنا".
                and.filter_map(|(prefix, rest)| Some((prefix, self.phrase(toks, i, &rest, text.lang)?)))
                    .find(|(prefix, (_, of))| matches!(*prefix, "و" | "ف") || of.iter().all(|way| way & (DONE | ORDER) == 0))
                    .map(|(prefix, found)| (prefix == "و", found))
            };
            let Some((is_and, (len, of))) = self.phrase(toks, i, &toks[i].word, text.lang).map(|found| (false, found)).or_else(joined) else {
                i += 1;
                continue;
            };
            out.push(Deed { at: i, len, of, is_he: self.is_he(text, i, &of), is_and });
            i += len;
        }
        out
    }

    /// Whether the one who did it stands in front of a deed.
    fn is_he(&self, text: &Text, at: usize, of: &Of) -> bool {
        let (toks, [did, new]) = (&text.toks, &self.who[text.lang as usize]);
        let begins = |k: usize| k == 0 || is_pause(&toks[k].gap, false);
        match text.lang {
            // At the beginning "أرسل" is "send it" or "I send", and "أنهى" is only "he finished".
            Lang::Ar if begins(at) => of.iter().all(|way| way & (YET | ORDER) == 0),
            Lang::Ar => toks[at - 1].word.starts_with("ال") || did.contains(&toks[at - 1].word),
            Lang::En => at > 0 && did.contains(&toks[at - 1].word),
            // "ہم نے" stands far in front: "آپ نے ہمیں آج تصویریں بھیج دیں".
            _ => (0..at).rev().take_while(|k| !begins(k + 1) && !new.contains(&toks[*k].word)).any(|k| did.contains(&toks[k].word)),
        }
    }

    /// Whether an "after" or a "when" in front of a deed belongs to something else: "after we signed they paid", "after lunch we signed",
    /// "لما كلمناهم وافقوا".
    fn is_of_another(&self, text: &Text, deeds: &[Deed], deed: &Deed, when: &Hit) -> bool {
        // "When they signed and paid", "once it is signed the money is sent"
        const SAME: [&str; 7] = ["and", "or", "is", "are", "be", "و", "او"];
        let (toks, from, met) = (&text.toks, when.at + when.len, &self.met[text.lang as usize]);
        let is_en = text.lang == Lang::En;
        let is_same = |k: usize| deed.is_and || toks[k..deed.at].iter().any(|t| SAME.contains(&t.word.as_str()) || (!is_en && t.word.starts_with("وال")));
        // In "after we signed" the "we" behind the "after" is the one who signed.
        let other = if is_en { (from + 1..deed.at).rfind(|k| PEOPLE.contains(&toks[*k].word.as_str())) } else { (from..deed.at).rfind(|k| met.contains(&toks[*k].word)) };
        if other.is_some_and(|k| !is_same(k)) {
            return true;
        }
        // "After the payment is sent", "لما الدفعة وصلت"
        let is_thing = |one: &Deed| if is_en { !one.is(DONE | ORDER | NOW) } else { toks[one.at].word.trim_start_matches(['و', 'ف']).starts_with("ال") };
        let one = deeds.iter().rfind(|one| from <= one.at && one.at < deed.at && !is_thing(one));
        one.is_some_and(|one| !is_same(one.at + one.len) || self.is_of_another(text, deeds, one, when))
    }

    /// Whether these words only say when.
    fn is_when(&self, text: &Text, hit: &Hit) -> bool {
        let words = || text.toks[hit.at..hit.at + hit.len].iter();
        // "ولما" too
        let fits = |key: &String, word: &str| word == key || (text.lang == Lang::Ar && word.strip_prefix(['و', 'ف']) == Some(key.as_str()));
        self.when[text.lang as usize].iter().any(|key| key.len() == hit.len && key.iter().zip(words()).all(|(key, t)| fits(key, &t.word)))
    }

    /// Whether a deed only stands in a wish, a condition or a "not".
    fn is_open(&self, text: &Text, waits: &[Hit], nots: &[Hit], deeds: &[Deed], deed: &Deed) -> bool {
        let (at, end) = (deed.at, deed.at + deed.len);
        // "Agree" and not "agreed"
        let is_now = deed.of.iter().all(|way| way & (DONE | ORDER) == 0);
        let (toks, but) = (&text.toks, &self.but[text.lang as usize]);
        fn hit_at(hits: &[Hit], k: usize) -> Option<&Hit> {
            hits.iter().find(|hit| hit.at <= k && k < hit.at + hit.len)
        }
        let at_word = |hits: &[Hit], k: usize| hit_at(hits, k).map(|hit| hit.level);
        let is_urdu = matches!(text.lang, Lang::Ur | Lang::UrLatn);
        // "They signed" is a whole sentence, and no "want" in front of it changes that. An "if" does.
        let mut only_if = if text.lang == Lang::En { somebody_did(toks, at, |k| at_word(waits, k) >= Some(Level::Likely)) } else { !is_now };
        for k in (0..at).rev() {
            if is_pause(&toks[k + 1].gap, false) || but.contains(&toks[k].word) || (text.lang == Lang::En && begins(toks, k + 1)) {
                break;
            }
            let holds = |hit: &Hit| !self.is_when(text, hit) || !self.is_of_another(text, deeds, deed, hit);
            match at_word(waits, k) {
                Some(Level::Maybe) if hit_at(waits, k).is_some_and(holds) => return true,
                Some(Level::Sure | Level::Likely) if !only_if => return true,
                Some(Level::Weak) => only_if = true,
                _ => {}
            }
            if !is_urdu && at_word(nots, k) == Some(Level::Sure) {
                return true;
            }
        }
        if !is_urdu {
            return false;
        }
        // In Urdu the verb stands at the end: "کر دیے جائیں گے" (will be), "منظور کرنا چاہتے ہیں" (want to agree).
        let fluent = (end..toks.len()).take_while(|k| !is_pause(&toks[*k].gap, false) && !but.contains(&toks[*k].word) && at_word(waits, *k) != Some(Level::Weak));
        if is_now {
            return fluent.into_iter().any(|k| at_word(waits, k) > Some(Level::Weak) || at_word(nots, k) == Some(Level::Sure));
        }
        fluent.take(1).any(|k| at_word(waits, k) == Some(Level::Near))
    }

    /// The words of a text that say that something is not done yet.
    fn waits(&self, text: &Text) -> Vec<Hit> {
        let mut hits = self.waits[text.lang as usize].hits(&text.toks, text.lang);
        let ends = |word: &str| self.will_end[text.lang as usize].iter().any(|end| word.len() > end.len() + 1 && word.ends_with(end.as_str()));
        hits.extend(text.toks.iter().enumerate().filter(|(_, t)| ends(&t.word)).map(|(at, _)| Hit { at, len: 1, level: Level::Likely }));
        hits
    }

    /// Whether one of two texts says that something is done which the other one only wishes, plans, asks for or expects. `nots`: every
    /// "not" of the first text, beside the second one.
    pub fn differ(&self, said: &Text, shown: &Text, nots: impl Fn(&Text, &Text) -> Vec<Hit>) -> bool {
        let (line, answer) = (self.read(said), self.read(shown));
        let speaks = |text: &Text, deeds: &[Deed]| deeds.iter().any(|deed| is_told(text, deed));
        if !speaks(said, &line) && !speaks(shown, &answer) {
            return false;
        }
        let side = |text, other, deeds: Vec<_>| {
            let (waits, nots) = (self.waits(text), nots(text, other));
            let open: Vec<bool> = deeds.iter().map(|deed| self.is_open(text, &waits, &nots, &deeds, deed)).collect();
            Side { text, waits, deeds: deeds.into_iter().zip(open).collect() }
        };
        let (line, answer) = (side(said, shown, line), side(shown, said, answer));
        self.only_wished(&line, &answer) || self.only_wished(&answer, &line)
    }

    /// Whether `shown` says that something is done, and `said` only wishes it.
    fn only_wished(&self, said: &Side, shown: &Side) -> bool {
        let has = |level: Level| said.waits.iter().any(|hit| hit.level == level);
        let (is_wished, will_be, is_tied) = (has(Level::Sure), has(Level::Likely), has(Level::Maybe));
        let to_come: HashSet<usize> = said.deeds.iter().flat_map(|(deed, is_open)| deed.all(if *is_open { DONE | ORDER | NOW | YET } else { YET })).collect();
        let mut done: Vec<&Deed> = said.deeds.iter().filter(|(deed, is_open)| !is_open && deed.is(DONE | ORDER | NOW | LINE | ANY)).map(|(deed, _)| deed).collect();
        let finished = self.named("done");
        shown.deeds.iter().filter(|(deed, is_open)| !is_open && is_told(shown.text, deed)).any(|(deed, _)| {
            let is_to_come = deed.all(DONE | ORDER | NOW).any(|one| to_come.contains(&one));
            // "The payment is done" is what "we have paid" says too.
            let is_same = |one: &&Deed| one.all(DONE | ORDER | NOW | LINE | ANY).any(|a| deed.all(DONE | ORDER | NOW).any(|b| a == b || (b == finished && !is_to_come)));
            if let Some(k) = done.iter().position(is_same) {
                // "We paid half and will pay the rest" has one that is done, and one that is not.
                if is_to_come {
                    done.remove(k);
                }
                return false;
            }
            (deed.is(DONE) && (is_wished || will_be || is_tied || is_to_come)) || (deed.is(ORDER) && (is_wished || will_be)) || is_wished
        })
    }

    fn named(&self, name: &str) -> usize {
        self.names.iter().position(|one| one == name).expect("a deed of data/words.json")
    }

    /// Whether an answer speaks of this deed, and the line does not at all.
    pub fn adds(&self, name: &str, said: &Text, shown: &Text) -> bool {
        let deed = self.named(name);
        let speaks = |text: &Text, ways: u8| self.read(text).iter().any(|one| one.all(ways).any(|one| one == deed));
        speaks(shown, DONE | ORDER | NOW | YET) && !speaks(said, DONE | ORDER | NOW | YET | LINE)
    }
}

const PEOPLE: [&str; 14] = ["i", "you", "he", "she", "we", "they", "who", "it", "this", "that", "there", "everyone", "everybody", "nobody"];

/// Whether a text says that it is done, and does not ask.
fn is_told(text: &Text, deed: &Deed) -> bool {
    deed.is(DONE | ORDER | NOW) && !text.asks[deed.at]
}

/// "And we", "so they": another sentence begins here.
fn begins(toks: &[Token], at: usize) -> bool {
    const JOINS: [&str; 5] = ["and", "so", "then", "now", "or"];
    let person = toks[at].word.split(['\'', '’']).next().unwrap_or_default();
    at > 0 && JOINS.contains(&toks[at - 1].word.as_str()) && PEOPLE.contains(&person)
}

/// Whether an English "signed" is what somebody did ("they signed", "we have signed", "it was signed"), and not what somebody wants
/// ("want it signed", "will have signed", "to be signed"). `waits`: whether a word is a "want" or a "will".
fn somebody_did(toks: &[Token], at: usize, waits: impl Fn(usize) -> bool) -> bool {
    const HELP: [&str; 9] = ["have", "has", "had", "been", "is", "are", "was", "were", "got"];
    const HOW: [&str; 11] = ["already", "just", "finally", "all", "both", "also", "now", "never", "fully", "only", "not"];
    let (mut k, mut is_helped) = (at, false);
    while k > 0 && !is_pause(&toks[k].gap, false) {
        let word = toks[k - 1].word.as_str();
        if !HELP.contains(&word) && !HOW.contains(&word) {
            break;
        }
        is_helped |= HELP.contains(&word);
        k -= 1;
    }
    if k == 0 || is_pause(&toks[k].gap, false) {
        return is_helped;
    }
    let before = toks[k - 1].word.as_str();
    // "It" can be what is wanted: "want it signed".
    let is_person = before != "it" && PEOPLE.contains(&before);
    before != "to" && !waits(k - 1) && (is_helped || is_person || before.contains(['\'', '’']))
}

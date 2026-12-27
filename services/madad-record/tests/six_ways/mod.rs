//! Reads lines.txt: one line in three languages, its facts, and the planted mistake of each fact.

pub const LANGS: [&str; 3] = ["en", "ar", "ur"];
/// Every direction of a translation.
pub const WAYS: [(&str, &str); 6] = [("ar", "en"), ("ar", "ur"), ("ur", "en"), ("en", "ar"), ("en", "ur"), ("ur", "ar")];

pub struct Fact {
    pub kind: &'static str,
    /// Right and wrong, as digits. None: the fact has none, as a name or a "not".
    digits: Option<[&'static str; 2]>,
}

pub struct Said {
    pub id: &'static str,
    pub facts: Vec<Fact>,
    texts: [&'static str; 3],
}

/// The kinds that a caption also writes as digits.
const AS_DIGITS: [&str; 7] = ["amount", "number", "code", "percent", "duration", "date", "time"];

/// The sixty.
pub fn lines() -> Vec<Said> {
    read(include_str!("lines.txt"))
}

/// Twelve more: what belongs to what.
pub fn places() -> Vec<Said> {
    read(include_str!("places.txt"))
}

fn read(text: &'static str) -> Vec<Said> {
    let mut all: Vec<Said> = Vec::new();
    for row in text.lines().filter(|row| !row.is_empty() && !row.starts_with('#')) {
        if let Some((id, facts)) = row.strip_prefix('[').and_then(|row| row.split_once("] ")) {
            let fact = |text: &'static str| {
                let mut words = text.split_whitespace();
                let kind = words.next().expect("a kind");
                let digits = words.next().filter(|_| AS_DIGITS.contains(&kind)).map(|both| both.split_once('|').expect("right|wrong"));
                Fact { kind, digits: digits.map(|(right, wrong)| [right, wrong]) }
            };
            all.push(Said { id, facts: facts.split("; ").map(fact).collect(), texts: [""; 3] });
        } else {
            let (lang, text) = row.split_once(" = ").expect("a language and its line");
            let at = LANGS.iter().position(|one| *one == lang).expect("en, ar or ur");
            all.last_mut().expect("a line has its facts first").texts[at] = text;
        }
    }
    all
}

impl Said {
    /// The line in this language. `wrong`: the facts, from 0, that are planted wrong. `digits`: written as an ear writes numbers.
    pub fn text(&self, lang: &str, wrong: &[usize], digits: bool) -> String {
        let mut left = self.texts[LANGS.iter().position(|one| *one == lang).expect("a language")];
        let mut out = String::new();
        while let Some((before, rest)) = left.split_once('{') {
            let (fact, after) = rest.split_once('}').expect("a closed place");
            let (n, words) = fact.split_once(':').expect("the number of a fact");
            let n = n.parse::<usize>().expect("a number") - 1;
            let is_wrong = usize::from(wrong.contains(&n));
            let words = words.split_once('|').expect("right|wrong");
            out.push_str(before);
            out.push_str(match self.facts[n].digits {
                Some(both) if digits => both[is_wrong],
                _ => [words.0, words.1][is_wrong],
            });
            left = after;
        }
        out + left
    }

    /// The names of this line with their planted ones, each in every language.
    pub fn names(&self) -> Vec<Vec<String>> {
        let named = |n: usize, side: usize| {
            LANGS.map(|lang| {
                let text = self.texts[LANGS.iter().position(|one| *one == lang).expect("a language")];
                let place = text.split_once(&format!("{{{}:", n + 1)).and_then(|(_, rest)| rest.split_once('}')).expect("its place").0;
                place.split('|').nth(side).expect("right|wrong").to_string()
            }).to_vec()
        };
        (0..self.facts.len()).filter(|n| self.facts[*n].kind == "name").flat_map(|n| [named(n, 0), named(n, 1)]).collect()
    }

    /// What can be planted in it: each fact alone, and two of one kind together, so that two prices change places.
    pub fn planted(&self) -> Vec<(&'static str, Vec<usize>)> {
        let mut all: Vec<_> = self.facts.iter().enumerate().map(|(n, fact)| (fact.kind, vec![n])).collect();
        for (n, fact) in self.facts.iter().enumerate() {
            all.extend((n + 1..self.facts.len()).filter(|m| self.facts[*m].kind == fact.kind && fact.kind != "not").map(|m| (fact.kind, vec![n, m])));
        }
        all
    }
}

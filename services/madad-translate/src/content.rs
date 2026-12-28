//! data/content.json: how much of one translation is in another.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use serde_json::Value as J;

use madad_core::text::Token;

use crate::lang::{LANGS, Lang};
use crate::words::Text;

struct Forms {
    start: Vec<String>,
    end: Vec<String>,
    left: usize,
}

struct Content {
    stop: [HashSet<String>; 4],
    /// A word → what it says about a number beside it: "we", "from", "before".
    roles: [HashMap<String, String>; 4],
    cost: [HashSet<String>; 4],
    empty: [HashSet<String>; 4],
    forms: [Forms; 4],
    /// An English word → the rows of `same` it stands in.
    same: HashMap<String, Vec<usize>>,
}

static CONTENT: LazyLock<Content> = LazyLock::new(|| {
    let d: J = serde_json::from_str(include_str!("../data/content.json")).expect("data/content.json");
    let list = |v: &J| v.as_array().into_iter().flatten().filter_map(J::as_str).map(str::to_string).collect::<Vec<_>>();
    let forms = LANGS.map(|lang| {
        let f = &d["forms"][lang.tag()];
        Forms { start: list(&f["start"]), end: list(&f["end"]), left: f["left"].as_u64().unwrap_or(3) as usize }
    });
    let mut same: HashMap<String, Vec<usize>> = HashMap::new();
    for (row, words) in d["same"].as_array().into_iter().flatten().enumerate() {
        for word in list(words) {
            same.entry(root(&word, Lang::En, &forms[Lang::En as usize])).or_default().push(row);
        }
    }
    let folded = |words: &J, lang: Lang| list(words).iter().map(|w| madad_core::text::fold(w, lang.tag())).collect::<Vec<_>>();
    let all = |name: &str| LANGS.map(|lang| folded(&d[name][lang.tag()], lang).into_iter().collect());
    let roles = LANGS.map(|lang| {
        let rows = d["roles"][lang.tag()].as_object().into_iter().flatten();
        rows.flat_map(|(role, words)| folded(words, lang).into_iter().map(|w| (w, role.clone()))).collect()
    });
    Content { stop: all("stop"), roles, cost: all("cost"), empty: all("empty"), forms, same }
});

fn letters(word: &str) -> usize {
    word.chars().count()
}

/// A word without the letters that only say how it is used here.
fn root(word: &str, lang: Lang, forms: &Forms) -> String {
    let mut w = word;
    if lang == Lang::En {
        for short in ["'s", "'re", "'ve", "'ll", "'d", "'m", "’s", "’re", "’ve", "’ll", "’d", "’m"] {
            w = w.strip_suffix(short).unwrap_or(w);
        }
    }
    let shorter = |rest: &&str| letters(rest) >= forms.left;
    w = forms.start.iter().find_map(|p| w.strip_prefix(p.as_str()).filter(shorter)).unwrap_or(w);
    w = forms.end.iter().find_map(|e| w.strip_suffix(e.as_str()).filter(shorter)).unwrap_or(w);
    let count = letters(w);
    match lang {
        // delivere → deliver, stopp → stop
        Lang::En if count > 3 && w.ends_with(['e', 'i']) => w[..w.len() - 1].to_string(),
        Lang::En if count > 4 && w.is_ascii() && w.as_bytes()[w.len() - 1] == w.as_bytes()[w.len() - 2] => w[..w.len() - 1].to_string(),
        // يكتب, نكتب, تكتب → كتب
        Lang::Ar if count > 3 && w.starts_with(['ا', 'ي', 'ن', 'ت']) => w.chars().skip(1).collect(),
        _ => w.to_string(),
    }
}

impl Content {
    fn roots(&self, text: &Text) -> Vec<String> {
        let lang = text.lang as usize;
        text.toks
            .iter()
            .filter(|t| !self.stop[lang].contains(&t.word) && !t.word.contains(|c: char| c.is_ascii_digit()))
            .map(|t| root(&t.word, text.lang, &self.forms[lang]))
            .collect()
    }

    fn alike(&self, a: &str, b: &str) -> bool {
        let long = letters(a).min(letters(b)) >= 4;
        a == b
            || (long && (a.starts_with(b) || b.starts_with(a)))
            || self.same.get(a).is_some_and(|x| self.same.get(b).is_some_and(|y| x.iter().any(|row| y.contains(row))))
    }
}

/// What stands beside the numbers of a text, in its order.
enum Beside {
    Number,
    /// Who, from whom, before or after.
    Role(String),
    /// A content word, and for an Arabic one whose deed it is: "ندفع" is ours and "تدفع" yours, and both have one root.
    Word(String, Option<&'static str>),
}

/// Whose deed an Arabic word says, by its first letter or its end. A noun may look like one, and is the same in both texts then.
fn whose(word: &str) -> Option<&'static str> {
    if word.ends_with("نا") {
        return Some("we");
    }
    if word.ends_with("كم") || word.ends_with("تم") {
        return Some("you");
    }
    let long = |rest: &&str| letters(rest) >= 4;
    let word = word.strip_prefix(['و', 'ف']).filter(long).unwrap_or(word);
    if word.starts_with("ال") || word.starts_with("لل") {
        return None;
    }
    let is_deed = |rest: &&str| long(rest) && rest.starts_with(['ن', 'ت', 'ي', 'ا']);
    let word = word.strip_prefix(['س', 'ح', 'ب', 'ه']).filter(is_deed).unwrap_or(word);
    match word.chars().next().filter(|_| long(&word))? {
        'ن' => Some("we"),
        'ت' => Some("you"),
        'ي' => Some("he"),
        'ا' => Some("I"),
        _ => None,
    }
}

fn beside(text: &Text, numbers: &[usize]) -> Vec<Beside> {
    let lang = text.lang as usize;
    let one = |(k, t): (usize, &Token)| {
        if numbers.contains(&k) {
            return Some(Beside::Number);
        }
        let short = t.word.split(['\'', '’']).next().unwrap_or(&t.word);
        if let Some(role) = CONTENT.roles[lang].get(&t.word).or_else(|| CONTENT.roles[lang].get(short)) {
            return Some(Beside::Role(role.clone()));
        }
        let says_nothing = CONTENT.stop[lang].contains(&t.word) || CONTENT.cost[lang].contains(&t.word);
        let whose = if text.lang == Lang::Ar { whose(&t.word) } else { None };
        (!says_nothing).then(|| Beside::Word(root(&t.word, text.lang, &CONTENT.forms[lang]), whose))
    };
    text.toks.iter().enumerate().filter_map(one).collect()
}

/// Whether the words that both texts have stand in one order in both, small ones too, with the numbers between them: whatever changes places
/// moves at least one of them. One of the texts may have a word more often than the other.
fn share_one_order(one: (&Text, &[usize]), other: (&Text, &[usize])) -> bool {
    let [one, other] = [one, other].map(|(text, numbers)| {
        let word = |(k, t): (usize, &Token)| {
            if numbers.contains(&k) {
                return Some("#".to_string());
            }
            // "and" is one piece with the next word in Arabic.
            let word = if text.lang == Lang::Ar { t.word.strip_prefix('و').filter(|rest| letters(rest) >= 2).unwrap_or(&t.word) } else { &t.word };
            (!CONTENT.empty[text.lang as usize].contains(word)).then(|| word.to_string())
        };
        text.toks.iter().enumerate().filter_map(word).collect::<Vec<_>>()
    });
    let shared = |own: &[String], there: &[String]| own.iter().filter(|word| there.contains(word)).cloned().collect::<Vec<_>>();
    let (one, other) = (shared(&one, &other), shared(&other, &one));
    let (short, long) = if one.len() <= other.len() { (one, other) } else { (other, one) };
    let mut rest = long.iter();
    short.iter().all(|word| rest.any(|next| next == word))
}

/// Whether the same words stand beside the numbers of two texts, in the same order. One word may be another one: when all the others are in
/// their places it has nothing to change places with. It says no when it does not know.
pub(crate) fn are_beside_the_same(one: (&Text, &[usize]), other: (&Text, &[usize])) -> bool {
    if !share_one_order(one, other) {
        return false;
    }
    let [one, other] = [one, other].map(|(text, numbers)| beside(text, numbers));
    let mut others = 0;
    let mut is_same = |pair: (&Beside, &Beside)| match pair {
        (Beside::Number, Beside::Number) => true,
        (Beside::Role(a), Beside::Role(b)) => a == b,
        (Beside::Word(a, by), Beside::Word(b, by_other)) => {
            others += usize::from(!CONTENT.alike(a, b));
            by == by_other && others <= 1
        }
        _ => false,
    };
    one.len() == other.len() && one.iter().zip(&other).all(&mut is_same)
}

/// The first and last letters that [`about`] takes off, in the simple form of its words.
static FOLDED: LazyLock<[Forms; 4]> = LazyLock::new(|| {
    LANGS.map(|lang| {
        let own = &CONTENT.forms[lang as usize];
        let simple = |list: &[String]| list.iter().map(|w| madad_core::text::fold(w, "ar")).filter(|w| !w.is_empty()).collect();
        Forms { start: simple(&own.start), end: simple(&own.end), left: own.left.max(3) }
    })
});

/// What a word is about: "website" for "websites", موقع for للموقع. Two numbers with one such word may be for the same thing. `None`: it says
/// nothing about that in any of our languages, because a line may have words of two: "for", "we", "price".
pub fn about(word: &str) -> Option<String> {
    let says_nothing = |word: &str| {
        LANGS.into_iter().any(|lang| {
            let (k, word) = (lang as usize, madad_core::text::fold(word, lang.tag()));
            CONTENT.stop[k].contains(&word) || CONTENT.cost[k].contains(&word) || CONTENT.empty[k].contains(&word) || CONTENT.roles[k].contains_key(&word)
        })
    };
    // "And" is one piece with the next word in Arabic.
    if says_nothing(word) || word.strip_prefix(['و', 'ف']).is_some_and(says_nothing) {
        return None;
    }
    let lang = match word {
        _ if word.is_ascii() => Lang::En,
        _ if word.contains(['ٹ', 'ڈ', 'ڑ', 'ں', 'ھ', 'گ', 'چ', 'پ', 'ے', 'ہ', 'ک', 'ی']) => Lang::Ur,
        _ => Lang::Ar,
    };
    let root = root(&madad_core::text::fold(word, "ar"), lang, &FOLDED[lang as usize]);
    // What stays of ال beside a word in Latin letters, "الـ website", is no word.
    (letters(&root) > 1 && root != "ال").then_some(root)
}

/// How many content words `live` has, and how many of them are in `answer`.
pub(crate) fn kept(live: &Text, answer: &Text) -> (usize, usize) {
    let (live, answer) = (CONTENT.roots(live), CONTENT.roots(answer));
    (live.len(), live.iter().filter(|a| answer.iter().any(|b| CONTENT.alike(a, b))).count())
}

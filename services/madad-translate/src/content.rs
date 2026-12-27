//! data/content.json: how much of one translation is in another.

use std::collections::{HashMap, HashSet};
use std::sync::LazyLock;

use serde_json::Value as J;

use crate::lang::{LANGS, Lang};
use crate::words::Text;

struct Forms {
    start: Vec<String>,
    end: Vec<String>,
    left: usize,
}

struct Content {
    stop: [HashSet<String>; 4],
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
    let stop = LANGS.map(|lang| list(&d["stop"][lang.tag()]).iter().map(|w| madad_core::text::fold(w, lang.tag())).collect());
    Content { stop, forms, same }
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

/// How many content words `live` has, and how many of them are in `answer`.
pub(crate) fn kept(live: &Text, answer: &Text) -> (usize, usize) {
    let (live, answer) = (CONTENT.roots(live), CONTENT.roots(answer));
    (live.len(), live.iter().filter(|a| answer.iter().any(|b| CONTENT.alike(a, b))).count())
}

/// Whether a word says nothing by itself: "the", "of", "we". `false` in a language without a list.
pub fn is_small(word: &str, lang: &str) -> bool {
    let Some(lang) = LANGS.into_iter().find(|one| one.tag() == lang) else { return false };
    CONTENT.stop[lang as usize].contains(&madad_core::text::fold(word, lang.tag()))
}

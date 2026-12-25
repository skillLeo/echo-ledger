//! A short "not" that an engine wrote into the word beside it. In the Gulf مو is said fast, and مو كراتشي, "not Karachi",
//! comes back as موكراتشي, لاهور مو دبي as لهورمودبي. [`part`] puts the spaces back, so that the "not" is read and the names are
//! names again. Sometimes only the م is left, مديفيد for مو ديفيد: then nobody can tell, and more ears have to say it.

use std::ops::Range;

use crate::key_facts::{Fact, book, language};
use crate::names::{Change, NameList, Written, ends_in_m, ends_like_a_not, has_a_not_behind, is_common_name, is_long, is_name_before_ma, is_not_a_not, is_perhaps_a_not, takes_a_not, without_article};
use crate::text::{Token, fold, strip, tokens};

/// مو, مب and مش as the reader folds them.
const NOT: [&str; 3] = ["مو", "مب", "مش"];

/// A line with every such "not" as a word of its own. Places count characters.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Parted {
    pub text: String,
    /// The words that may hold one, مديفيد, in the new text.
    pub maybe: Vec<(usize, usize)>,
    /// The spaces that were put in, by their place in the new text.
    spaces: Vec<usize>,
    /// The letters that are another one now, by their place in the new text: مؤامنة is مو آمنة.
    letters: Vec<usize>,
}

impl Parted {
    /// Nothing was written apart: every place is the same in both texts.
    pub fn is_same(&self) -> bool {
        self.spaces.is_empty()
    }

    /// A place of the new text in the old one.
    pub fn back(&self, at: usize) -> usize {
        at - self.spaces.iter().filter(|space| **space < at).count()
    }

    /// The changes of the line that is shown, by their places in the old text. Those of `written` count in the new one.
    pub(crate) fn changes(&self, written: &Written) -> Vec<Change> {
        let own = self.spaces.iter().chain(&self.letters).map(|at| (*at, at + 1));
        let mut places: Vec<(usize, usize)> = own.chain(written.changes.iter().map(|c| c.from)).collect();
        places.sort_unstable();
        let mut whole: Vec<(usize, usize)> = Vec::new();
        for (start, end) in places {
            match whole.last_mut() {
                Some(last) if start <= last.1 => last.1 = last.1.max(end),
                _ => whole.push((start, end)),
            }
        }
        whole.into_iter().map(|(start, end)| Change { from: (self.back(start), self.back(end)), to: written.place(start, end) }).collect()
    }

    pub(crate) fn put_back(&self, f: &mut Fact) {
        if let (Ok(start), Ok(end)) = (usize::try_from(f.start), usize::try_from(f.end)) {
            (f.start, f.end) = (self.back(start) as i64, self.back(end) as i64);
        }
    }
}

/// `names`: the list of the call. Common first names and places are known without it (`common_names` in `data/names.json`).
pub fn part(text: &str, lang: &str, names: Option<&NameList>) -> Parted {
    let mut out = Parted { text: text.to_string(), ..Parted::default() };
    if language(lang) != "ar" || !text.contains('م') {
        return out;
    }
    let toks = tokens(text, "ar");
    let nots: Vec<(Range<usize>, Range<usize>, bool)> = toks
        .iter()
        .enumerate()
        .filter_map(|(n, t)| glued(t, n.checked_sub(1).map(|n| &toks[n]), toks.get(n + 1), names).map(|(not, sure)| (t.start..t.end, t.start + not.start..t.start + not.end, sure)))
        .collect();
    if nots.is_empty() {
        return out;
    }
    let chars: Vec<char> = text.chars().collect();
    let (mut new, mut from): (Vec<char>, usize) = (Vec::with_capacity(chars.len() + 2 * nots.len()), 0);
    for (word, not, sure) in nots {
        new.extend(&chars[from..not.start]);
        if sure && not.start > word.start {
            out.spaces.push(new.len());
            new.push(' ');
        }
        let at = new.len();
        new.extend(&chars[not.clone()]);
        for k in (at..new.len()).filter(|_| sure) {
            if new[k] == 'ؤ' {
                new[k] = 'و';
                out.letters.push(k);
            }
        }
        if !sure {
            let start = at - (not.start - word.start);
            out.maybe.push((start, start + word.len()));
        } else if not.end < word.end {
            out.spaces.push(new.len());
            new.push(' ');
        }
        from = not.end;
    }
    new.extend(&chars[from..]);
    out.text = new.into_iter().collect();
    out
}

/// The letters of the "not" in this word, and whether it surely is one.
fn glued(t: &Token, last: Option<&Token>, next: Option<&Token>, names: Option<&NameList>) -> Option<(Range<usize>, bool)> {
    let c: Vec<char> = t.text.chars().collect();
    let end = c.len();
    if t.latin || end < 4 || !c.contains(&'م') {
        return None;
    }
    let text = |r: Range<usize>| c[r].iter().collect::<String>();
    let of_call = |word: &str| names.is_some_and(|n| n.is_name(word));
    let is_name = |word: &str| word.chars().count() >= 3 && (is_common_name(word) || of_call(word));
    if is_name(&t.text) || is_not_a_not(&t.text) || ends_like_a_not(&t.text) {
        return None; // محمد is no مو حمد, and موعد is an appointment, whoever وعد is
    }
    let part = |word: &str| word.chars().count() >= 3 && (takes_a_not(word) || book("ar").is_fact_word(word));
    // سعرمو أكثر من
    let says_more = || next.is_some_and(|n| strip(&n.gap).is_empty() && (is_name(&n.text) || part(&n.text) || n.text.starts_with(|c: char| c.is_numeric())));
    let mut lone = None;
    for i in (0..end).filter(|i| c[*i] == 'م') {
        if is_not_a_not(&text(i..end)) || is_perhaps_a_not(&text(i..end)) {
            continue; // الموهبة, "the talent"
        }
        for j in i + 1..=end.min(i + 3) {
            if !NOT.contains(&fold(&text(i..j), "ar").as_str()) {
                continue;
            }
            let named = i > 0 && is_name(&text(0..i));
            let before = (i > 0).then(|| named || has_a_not_behind(&text(0..i)));
            let after = (j < end).then(|| text(j..end)).map(|w| is_name(&w) || part(&w));
            match (before, after) {
                // النظامو: the م may be the word's own
                (Some(true), None) if !named && ends_in_m(&text(0..i + 1)) => lone = lone.or(Some(i..j)),
                (None | Some(true), Some(true)) | (Some(true), None) => return Some((i..j, true)),
                // كلمو أكثر من عشرة is "they called more than ten"
                (Some(false), None) if is_long(&text(0..i)) && !ends_in_m(&text(0..i + 1)) && says_more() => lone = lone.or(Some(i..j)),
                (Some(false), Some(true)) => lone = lone.or(Some(i..j)), // مامتمومريم
                _ => {}
            }
        }
    }
    let rest = text(1..end);
    // منورة is an everyday word, unless نورة is somebody of this call or the word before is a name: اسأل آمنة منورة
    let swallowed = || {
        let perhaps = || if last.is_some_and(|l| is_name(&l.text)) { is_name(&rest) } else { rest.chars().count() >= 3 && of_call(&rest) };
        c[0] == 'م' && if is_perhaps_a_not(&t.text) { perhaps() } else { is_name(&rest) }
    };
    // كراتشيم والشارقة: the و of مو went to the next word
    let shared = || {
        let next = next.filter(|n| strip(&n.gap).is_empty())?.text.strip_prefix('و')?;
        (c[end - 1] == 'م' && is_name(&text(0..end - 1)) && is_name(next)).then_some(end - 1..end)
    };
    lone.or_else(|| swallowed().then_some(0..1)).or_else(shared).map(|r| (r, false)).or_else(|| behind_a_name(&c, next, &is_name))
}

/// خالدما بيدفع is خالد ما بيدفع, "Khalid does not pay". سارما بيدفع may be سارة ما or a word nobody knows. Only before a word that
/// can have the "not": a verb.
fn behind_a_name(c: &[char], next: Option<&Token>, is_name: &dyn Fn(&str) -> bool) -> Option<(Range<usize>, bool)> {
    let [before @ .., 'م', 'ا' | 'ى'] = c else { return None };
    next.filter(|n| strip(&n.gap).is_empty() && book("ar").takes_a_not(&n.word))?;
    let word: String = before.iter().collect();
    let name = without_article(&word);
    // جدهما is "the grandfather of both", not جدة ما
    let whole = is_name(name) && !name.ends_with(['ه', 'ك']);
    let cut = || name.chars().count() >= 2 && ['ا', 'ه', 'ى'].iter().map(|end| format!("{name}{end}")).any(|name| is_name(&name) || is_name_before_ma(&name));
    (whole || is_name(name) || cut()).then_some((before.len()..c.len(), whole))
}

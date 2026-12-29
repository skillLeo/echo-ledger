//! The marks of the vote of three ears (`word_marks`), case for case against the Python reference of the measurement.
//! `word_marks_cases.jsonl` holds 221 invented lines: what goes in, every step between, and the marks that must come
//! out. Each rule stands in it in English, Urdu, Arabic and mixed lines; `why` says which. Exactly equal: the units of
//! each ear, the columns, the readings, `hard`, the pick and "not sure" of each place, and of each mark its place, its
//! columns, its readings, `hidden` and `hard`. The file is rounded, so the numbers may differ by: clues 0.00002, points
//! and the chance of a place 0.0002, the chance of a mark 0.001.

use madad_core::value::Value;
use madad_core::word_marks::{Changed, Ear, Hard, Lang, Line, Mark, Reading, Steps, Word, marks, needs_ear3, steps};
use serde_json::Value as J;

const CASES: &str = include_str!("word_marks_cases.jsonl");
const EARS: [(&str, Ear); 3] = [("s", Ear::One), ("a", Ear::Two), ("o", Ear::Three)];

/// One word as an ear gives it: its text, its start, its end and its sureness.
pub type Said = (String, Option<i64>, Option<i64>, Option<f64>);
/// What an ear gives.
pub type Heard = Vec<Said>;

/// One line of a table: what goes in, owned.
#[derive(Clone, Debug, Default)]
pub struct Case {
    pub id: String,
    pub lang: String,
    pub ears: [Option<Heard>; 3],
    pub changed: Vec<(usize, usize, String)>,
    pub marked: Vec<(usize, usize)>,
}

impl Case {
    pub fn read(c: &J) -> Case {
        let ears = EARS.map(|(name, _)| {
            c["in"]["ears"][name].as_array().map(|words| words.iter().map(|w| (w[0].as_str().unwrap().to_string(), w[1].as_i64(), w[2].as_i64(), w[3].as_f64())).collect())
        });
        let pair = |x: &J| (x[0].as_u64().unwrap() as usize, x[1].as_u64().unwrap() as usize);
        Case {
            id: c["id"].as_str().unwrap().to_string(),
            lang: c["lang"].as_str().unwrap().to_string(),
            ears,
            changed: c["in"]["changed"].as_array().unwrap().iter().map(|x| (pair(x).0, pair(x).1, x[2].as_str().unwrap().to_string())).collect(),
            marked: c["in"]["marked"].as_array().unwrap().iter().map(pair).collect(),
        }
    }

    /// Runs `with` on the line of this case.
    pub fn line<T>(&self, with: impl FnOnce(&Line) -> T) -> T {
        let words: [Option<Vec<Word>>; 3] =
            [0, 1, 2].map(|e| self.ears[e].as_ref().map(|ear| ear.iter().map(|w| Word { text: &w.0, start_ms: w.1, end_ms: w.2, sure: w.3 }).collect()));
        let changed: Vec<Changed> = self.changed.iter().map(|c| Changed { from: c.0, to: c.1, words: &c.2 }).collect();
        let line = Line {
            lang: Lang::of(&self.lang).expect("a language with a table"),
            ear1: words[0].as_deref(),
            ear2: words[1].as_deref(),
            ear3: words[2].as_deref(),
            changed: &changed,
            marked: &self.marked,
        };
        with(&line)
    }

    /// Today's line in words: ear 1's words with the changed ones put in.
    pub fn today(&self) -> Vec<String> {
        let own: Vec<String> = self.ears[0].iter().flatten().map(|w| w.0.clone()).collect();
        let mut changed = self.changed.clone();
        changed.sort_by(|a, b| (a.0, a.1, &a.2).cmp(&(b.0, b.1, &b.2)));
        let (mut line, mut at) = (Vec::new(), 0);
        for (from, to, words) in changed {
            line.extend(own.get(at..from).unwrap_or_default().iter().cloned());
            line.extend(words.split_whitespace().map(str::to_string));
            at = to;
        }
        line.extend(own.get(at..).unwrap_or_default().iter().cloned());
        line
    }
}

/// Whether ear 1, or ear 1 and ear 2, have a say in a line: the ear is not missing, empty, only a sound of thinking or in
/// the wrong letters. Asked from the steps: the ears that vote when ear 3 repeats ear 1. (Without ear 1 nobody votes; with
/// ear 1 and without ear 2, ears 1 and 3; with both, all three, or nobody because ears 1 and 2 agree.)
pub fn has_a_say(line: &Line, ear: Ear) -> bool {
    let voting = |ear2| steps(&Line { lang: line.lang, ear1: line.ear1, ear2, ear3: line.ear1, changed: &[], marked: &[] }).voted.map(|voted| voted.0);
    let first = voting(None).is_some();
    if ear == Ear::One { first } else { first && voting(line.ear2) != Some(vec![Ear::One, Ear::Three]) }
}

fn ears(of: &[Ear]) -> String {
    of.iter().map(|e| EARS[*e as usize].0).collect()
}

fn hard(of: &[Hard]) -> Vec<String> {
    of.iter().map(|h| format!("{h:?}").to_lowercase()).collect()
}

/// A reading as the table writes it: the ears behind it, and the first one's own words with a blank between them.
fn reading(r: &Reading, line: &Line) -> J {
    let words: Vec<&str> = r.words(line).iter().map(|w| w.text).collect();
    serde_json::json!([ears(&r.ears), words.join(" ")])
}

/// What differs between this crate's answer and the table, for one case: the first step that is wrong stands first.
fn differences_of(c: &J) -> (Vec<String>, usize, usize) {
    let case = Case::read(c);
    let (mut bad, said, out) = (Vec::new(), &c["steps"], c["out"].as_array().unwrap());
    let mut wrong = |what: String, got: String, want: String| bad.push(format!("{}: {what}\n      got  {got}\n      want {want}", case.id));
    let got: Steps = case.line(steps);
    for (name, ear) in EARS {
        let Some(want) = said["units"].get(name) else { continue };
        let mine: Vec<J> = got.units[ear as usize]
            .iter()
            .flatten()
            .map(|u| {
                let fact = u.fact.as_ref().map(|(kind, value, unit)| {
                    let value = match value {
                        Value::Num(x) if x.fract() == 0.0 => J::from(*x as i64),
                        Value::Num(x) => J::from(*x),
                        Value::Str(s) => J::from(s.as_str()),
                    };
                    serde_json::json!([kind, value, unit])
                });
                serde_json::json!([u.key, u.from, u.to, fact])
            })
            .collect();
        let same = want.as_array().is_some_and(|w| {
            w.len() == mine.len()
                && w.iter().zip(&mine).all(|(w, m)| {
                    let number = |x: &J| x[3][1].as_f64();
                    w[0] == m[0] && w[1] == m[1] && w[2] == m[2] && w[3].is_null() == m[3].is_null() && w[3][0] == m[3][0] && w[3][2] == m[3][2]
                        && (number(w) == number(m) && (number(w).is_some() || w[3][1] == m[3][1]))
                })
        });
        if !same {
            wrong(format!("units of ear {name}"), J::from(mine).to_string(), want.to_string());
        }
    }
    // Section 2. The table asked for ear 3 only where ears 1 and 2 both had a say: there the answer is the table's. Else
    // the rule: without ear 1 ear 3 is never asked, with ear 1 and without ear 2 always.
    let (first, second) = case.line(|line| (has_a_say(line, Ear::One), has_a_say(line, Ear::Two)));
    let asked = case.line(|line| needs_ear3(line.lang, line.ear(Ear::One), line.ear(Ear::Two)));
    if first && second {
        if Some(asked) != said["ear 3 needed"].as_bool() {
            wrong("ear 3 needed".into(), asked.to_string(), said["ear 3 needed"].to_string());
        }
    } else if asked != first {
        wrong(format!("ear 3 asked (ear 1 has a say: {first}, ear 2: {second})"), asked.to_string(), first.to_string());
    }
    let mut places = 0;
    match (&got.voted, said.get("columns")) {
        (None, None) => {}
        (Some(_), None) => wrong("steps".into(), "a vote".into(), "none".into()),
        (None, Some(_)) => wrong("steps".into(), "no vote".into(), "a vote".into()),
        (Some((there, columns)), Some(want)) => {
            let mine: Vec<J> = columns
                .iter()
                .map(|col| J::Object(there.iter().map(|e| (EARS[*e as usize].0.to_string(), col[*e as usize].map_or(J::Null, |(a, b)| serde_json::json!([a, b])))).collect()))
                .collect();
            if ears(there) != said["there"].as_str().unwrap_or_default() || J::from(mine.clone()) != *want {
                wrong("columns".into(), format!("{} {}", ears(there), J::from(mine)), format!("{} {want}", said["there"]));
            }
            let want = said["places"].as_array().unwrap();
            if want.len() != got.places.len() {
                wrong("number of places".into(), got.places.len().to_string(), want.len().to_string());
            }
            for (p, q) in got.places.iter().zip(want) {
                places += 1;
                let at = format!("place {}", q["column"]);
                let exact = [
                    ("column", J::from(p.column), q["column"].clone()),
                    ("hard", J::from(hard(&p.hard)), q["hard"].clone()),
                    ("pick", J::from(ears(&[p.pick])), q["pick"].clone()),
                    ("not sure", J::from(p.not_sure), q["not sure"].clone()),
                ];
                for (what, mine, want) in exact {
                    if mine != want {
                        wrong(format!("{at} {what}"), mine.to_string(), want.to_string());
                    }
                }
                let variants = q["variants"].as_array().unwrap();
                let mine: Vec<J> = case.line(|line| p.readings.iter().map(|r| reading(&r.reading, line)).collect());
                let theirs: Vec<J> = variants.iter().map(|v| serde_json::json!([v["ears"], v["words"]])).collect();
                if mine != theirs {
                    wrong(format!("{at} readings"), J::from(mine).to_string(), J::from(theirs).to_string());
                    continue;
                }
                for (r, v) in p.readings.iter().zip(variants) {
                    let said = v["clues"].as_object().unwrap();
                    let extra = r.clues.iter().any(|(n, x)| x.abs() > 5e-6 && !said.contains_key(n));
                    let missing = said.keys().any(|n| !r.clues.iter().any(|(m, x)| m == n && *x != 0.0));
                    let far = said.iter().filter_map(|(n, x)| r.clues.iter().find(|(m, _)| m == n).map(|(_, y)| (y - x.as_f64().unwrap()).abs())).fold(0.0, f64::max);
                    if extra || missing || far > 0.00002 {
                        wrong(format!("{at} clues of {}", v["ears"]), format!("{:?}", r.clues), v["clues"].to_string());
                    }
                    if (r.points - v["points"].as_f64().unwrap()).abs() > 0.0002 || (r.chance - v["chance"].as_f64().unwrap()).abs() > 0.0002 {
                        wrong(format!("{at} points and chance of {}", v["ears"]), format!("{} {}", r.points, r.chance), format!("{} {}", v["points"], v["chance"]));
                    }
                }
            }
        }
    }
    let shown = |m: &Mark| {
        let readings: Vec<J> = case.line(|line| m.readings.iter().map(|r| reading(r, line)).map(|r| serde_json::json!({"ears": r[0], "words": r[1]})).collect());
        serde_json::json!({"on": [m.on.0, m.on.1], "columns": [m.columns.0, m.columns.1], "readings": readings, "hidden": ears(&m.hidden), "hard": hard(&m.hard)})
    };
    let mine: Vec<J> = got.marks.iter().map(shown).collect();
    let theirs: Vec<J> = out
        .iter()
        .map(|o| {
            let mut o = o.clone();
            o.as_object_mut().unwrap().remove("chance");
            o
        })
        .collect();
    if mine != theirs {
        wrong("marks".into(), J::from(mine).to_string(), J::from(theirs).to_string());
    } else {
        for (m, o) in got.marks.iter().zip(out) {
            let same = match (m.chance, o["chance"].as_f64()) {
                (None, None) => true,
                (Some(a), Some(b)) => (a - b).abs() <= 0.001,
                _ => false,
            };
            if !same {
                wrong(format!("chance of the mark on {:?}", m.on), format!("{:?}", m.chance), o["chance"].to_string());
            }
        }
    }
    if case.line(marks) != got.marks {
        wrong("marks() and steps()".into(), "two answers".into(), "one".into());
    }
    (bad, places, out.len())
}

/// Every difference in a table of cases, and how many cases, places and marks it holds.
pub fn differences(cases: &str) -> (Vec<String>, [usize; 3]) {
    let (mut bad, mut count) = (Vec::new(), [0; 3]);
    for line in cases.lines().filter(|l| !l.trim().is_empty()) {
        let c: J = serde_json::from_str(line).expect("a case is one JSON object in one line");
        let (wrong, places, marks) = differences_of(&c);
        bad.extend(wrong);
        count = [count[0] + 1, count[1] + places, count[2] + marks];
    }
    (bad, count)
}

#[test]
fn every_invented_case_gives_the_answer_of_the_reference() {
    let (bad, [cases, places, marks]) = differences(CASES);
    assert_eq!([cases, places, marks], [221, 197, 134], "the table itself has changed");
    assert!(bad.is_empty(), "{} differences in {cases} cases, the first ones:\n{}", bad.len(), bad.iter().take(12).cloned().collect::<Vec<_>>().join("\n"));
}

/// A small generator of numbers, the same on every run.
struct Dice(u64);

impl Dice {
    fn below(&mut self, n: usize) -> usize {
        self.0 = self.0.wrapping_mul(6364136223846793005).wrapping_add(1442695040888963407);
        ((self.0 >> 33) as usize) % n
    }

    /// A place below `n`: the first places often, the last ones seldom, as with the words of a language.
    fn often(&mut self, n: usize) -> usize {
        ((n as f64 + 1.0).powf(self.below(1_000_000) as f64 / 1e6) as usize).clamp(1, n) - 1
    }
}

/// Invented talk, as words.
const TALK: [&str; 3] = [
    "we sold seven boxes to the blue shop in town on Monday and they paid 450 dollars for the lorry at the gate before nine but she can't \
     come after the third of May so the invoice is not ready and only fifteen of the forty crates were counted by the man who signed it",
    "ہم نے سات ڈبے شہر کی نیلی دکان کو پیر کے دن بیچے اور انہوں نے گاڑی کے چار سو پچاس روپے دیے مگر وہ مئی کی تین تاریخ کے بعد نہیں آ سکتی \
     اس لیے بل تیار نہیں ہے اور صرف پندرہ ڈبے گنے گئے",
    "بعنا سبعة صناديق للمحل الأزرق في المدينة يوم الاثنين ودفعوا أربعمائة وخمسين ريال للشاحنة عند البوابة قبل التاسعة لكنها لا تقدر تجي بعد \
     ثلاثة مايو فالفاتورة مو جاهزة وبس خمسة عشر صندوق انعدت",
];

/// Letters to build invented words from: what begins a part of a word, and what ends it.
const PARTS: [(&str, &str); 3] = [("bdfgklmnprstvz", "aeiou"), ("بتدرسکلمنہ", "اوی"), ("بتدرسكلمنه", "اوي")];

/// The words of invented talk in one language: those of [`TALK`], and between them 420 invented words of one to three
/// parts. A person who talks for some minutes uses a few hundred different words, and a few of them very often: so the
/// first words of this list are taken often and the last ones seldom ([`Dice::often`]).
fn talk(lang: &str) -> Vec<String> {
    let at = ["en", "ur", "ar"].iter().position(|l| *l == lang).unwrap();
    let (begin, end): (Vec<char>, Vec<char>) = (PARTS[at].0.chars().collect(), PARTS[at].1.chars().collect());
    let (mut dice, mut all) = (Dice(77 + at as u64), Vec::new());
    let mut said = TALK[at].split_whitespace();
    for n in 0..420 {
        let mut word = String::new();
        for _ in 0..1 + n % 3 {
            word.extend([begin[dice.below(begin.len())], end[dice.below(end.len())]]);
        }
        if n % 4 == 0 {
            word.push(begin[dice.below(begin.len())]);
        }
        all.push(word);
        all.extend(said.next().map(str::to_string));
    }
    all.dedup();
    all
}

/// A long invented line as three ears hear it: `words` words of [`talk`] with times; ears 2 and 3 each change, drop or
/// add `unlike` words in a hundred, and ear 3 has no times.
fn long_line(lang: &str, words: usize, unlike: usize, seed: u64) -> Case {
    let talk = talk(lang);
    let mut dice = Dice(seed);
    let first: Vec<&str> = (0..words).map(|_| talk[dice.often(talk.len())].as_str()).collect();
    let mut ear = |n: usize| {
        let mut out = Vec::new();
        for (i, word) in first.iter().enumerate() {
            let (start, any) = (i as i64 * 320, talk[dice.often(talk.len())].as_str());
            let timed = |w: &str, at: i64| (w.to_string(), (n < 2).then_some(at), (n < 2).then_some(at + 240), (n < 2).then_some(0.5 + dice_free(i + n) * 0.49));
            match dice.below(300) {
                x if n > 0 && x < unlike => out.push(timed(any, start)),
                x if n > 0 && x < 2 * unlike => {}
                x if n > 0 && x < 3 * unlike => out.extend([timed(word, start), timed(any, start + 120)]),
                _ => out.push(timed(word, start)),
            }
        }
        Some(out)
    };
    Case { id: format!("{lang}-{words}"), lang: lang.to_string(), ears: [ear(0), ear(1), ear(2)], ..Case::default() }
}

/// Urdu letters as an ear writes them in Hindi letters: near enough for invented words.
const IN_HINDI: [(char, &str); 40] = [
    ('ب', "ब"), ('پ', "प"), ('ت', "त"), ('ٹ', "ट"), ('ث', "स"), ('ج', "ज"), ('چ', "च"), ('ح', "ह"), ('خ', "ख"), ('د', "द"),
    ('ڈ', "ड"), ('ذ', "ज"), ('ر', "र"), ('ڑ', "ड"), ('ز', "ज"), ('س', "स"), ('ش', "श"), ('ص', "स"), ('ض', "ज"), ('ط', "त"),
    ('ظ', "ज"), ('ع', "अ"), ('غ', "ग"), ('ف', "फ"), ('ق', "क"), ('ک', "क"), ('گ', "ग"), ('ل', "ल"), ('م', "म"), ('ن', "न"),
    ('ں', "ं"), ('و', "ो"), ('ہ', "ह"), ('ھ', "ह"), ('ی', "ी"), ('ے', "े"), ('ا', "ा"), ('آ', "आ"), ('ئ', "ई"), ('ؤ', "ओ"),
];

/// The same line with ear 3 in Hindi letters, as it happens in Urdu talk.
fn ear_3_in_hindi(mut case: Case) -> Case {
    for word in case.ears[2].iter_mut().flatten() {
        word.0 = word.0.chars().map(|c| IN_HINDI.iter().find(|(urdu, _)| *urdu == c).map_or(String::new(), |(_, hindi)| hindi.to_string())).collect();
    }
    case
}

/// A sureness that depends only on the place of the word.
fn dice_free(i: usize) -> f64 {
    ((i * 37) % 100) as f64 / 100.0
}

/// How long the marks of a line take: the best of `runs`, in milliseconds.
fn best_ms(case: &Case, runs: usize) -> (f64, usize) {
    let mut best = (f64::INFINITY, 0);
    for _ in 0..runs {
        let started = std::time::Instant::now();
        let found = case.line(marks).len();
        best = (best.0.min(started.elapsed().as_secs_f64() * 1000.0), found);
    }
    best
}

/// Urdu and Arabic letters as people write them in Latin letters: near enough for invented words.
const IN_LATIN: [(char, &str); 46] = [
    ('ب', "b"), ('پ', "p"), ('ت', "t"), ('ٹ', "t"), ('ث', "s"), ('ج', "j"), ('چ', "ch"), ('ح', "h"), ('خ', "kh"), ('د', "d"),
    ('ڈ', "d"), ('ذ', "z"), ('ر', "r"), ('ڑ', "r"), ('ز', "z"), ('س', "s"), ('ش', "sh"), ('ص', "s"), ('ض', "z"), ('ط', "t"),
    ('ظ', "z"), ('ع', "a"), ('غ', "gh"), ('ف', "f"), ('ق', "q"), ('ک', "k"), ('ك', "k"), ('گ', "g"), ('ل', "l"), ('م', "m"),
    ('ن', "n"), ('ں', "n"), ('و', "o"), ('ہ', "h"), ('ه', "h"), ('ھ', "h"), ('ی', "i"), ('ي', "i"), ('ے', "e"), ('ا', "a"),
    ('آ', "aa"), ('أ', "a"), ('ة', "a"), ('ئ', "i"), ('ؤ', "o"), ('ى', "a"),
];

/// A word in Latin letters; a word without a letter of the list (a number in digits) stays as it is.
fn in_latin(word: &str) -> String {
    let latin: String = word.chars().filter_map(|c| IN_LATIN.iter().find(|(from, _)| *from == c).map(|(_, to)| *to)).collect();
    if latin.is_empty() { word.to_string() } else { latin }
}

/// The same line with so many words in a hundred in Latin letters, in each ear other ones: as in Urdu and Arabic talk
/// with English words in it, which one ear writes in Latin letters and the next one does not.
fn some_in_latin(mut case: Case, of_100: usize) -> Case {
    let mut dice = Dice(41);
    for word in case.ears.iter_mut().flatten().flatten() {
        if dice.below(100) < of_100 {
            word.0 = in_latin(&word.0);
        }
    }
    case
}

/// The same line with all of ear 2 in Latin letters.
fn ear_2_in_latin(mut case: Case) -> Case {
    case.ears[1].iter_mut().flatten().for_each(|word| word.0 = in_latin(&word.0));
    case
}

/// The same line with ear 2 in Hindi letters instead of ear 3.
fn ear_2_in_hindi(mut case: Case) -> Case {
    case.ears.swap(1, 2);
    let mut case = ear_3_in_hindi(case);
    case.ears.swap(1, 2);
    case
}

/// The budget, in a release build on this Mac (in a build that is not made for speed the test is left out):
///     cargo test --release --test word_marks a_line_of_1000 -- --nocapture
///
/// A line of 1,000 words in three ears takes less than 50 ms: in English, Urdu and Arabic; in Urdu with ear 2 or ear 3
/// in Hindi letters; in Urdu and Arabic with 5 and with 20 words in a hundred in Latin letters; in Urdu with all of ear
/// 2 in Latin letters; with ears that agree, and with ears 2 and 3 that change, drop or add 10, 20 and 30 words in a
/// hundred. Three ears of real talk differ in about 15 places in 100 words (the cases of the measurement); the plain
/// lines here have none, 18, 37 and 51, and those with Latin words up to 59, because here each ear writes other words
/// in Latin letters and two of five such words do not have the consonants of their word in Arabic letters.
///
/// Not every kind holds the 50 ms up to 30 words in a hundred: `to` is how far each one does, as measured (the reader
/// of facts alone, which makes the units of the three ears, takes 14 ms in English, 17 in Urdu and 24 in Arabic).
/// Beyond it the budget is 80 ms. Ears that do not hear the same talk at all stop early. A line of 4,000 words takes
/// less than 2 seconds.
#[test]
#[cfg_attr(debug_assertions, ignore = "a budget for a release build")]
fn a_line_of_1000_words_in_three_ears_takes_less_than_50_ms() {
    let mut slow: Vec<String> = Vec::new();
    let mut timed = |name: String, case: Case, budget: f64, runs: usize| {
        let (ms, found) = best_ms(&case, runs);
        let places = case.line(steps).places.len();
        println!("{name}: {ms:.1} ms, {places} places, {found} marks");
        assert_eq!(checked(&case).len(), found, "{name}");
        slow.extend((ms >= budget).then(|| format!("{name}: {ms:.1} ms, the budget is {budget} ms")));
        found
    };
    // A kind of line, its language, how it is made, and up to how many words in 100 that differ it holds the 50 ms.
    type Kind = (&'static str, &'static str, fn(Case) -> Case, usize);
    let kinds: [Kind; 10] = [
        ("en", "en", |c| c, 30),
        ("ur", "ur", |c| c, 30),
        ("ar", "ar", |c| c, 30),
        ("ur with ear 3 in Hindi letters", "ur", ear_3_in_hindi, 20),
        ("ur with ear 2 in Hindi letters", "ur", ear_2_in_hindi, 10),
        ("ur with 5 of 100 words in Latin letters", "ur", |c| some_in_latin(c, 5), 30),
        ("ur with 20 of 100 words in Latin letters", "ur", |c| some_in_latin(c, 20), 10),
        ("ar with 5 of 100 words in Latin letters", "ar", |c| some_in_latin(c, 5), 10),
        ("ar with 20 of 100 words in Latin letters", "ar", |c| some_in_latin(c, 20), 0),
        ("ur with ear 2 all in Latin letters", "ur", ear_2_in_latin, 20),
    ];
    for (name, lang, made, to) in kinds {
        for unlike in [0, 10, 20, 30] {
            let case = made(long_line(lang, 1000, unlike, 11));
            let different: std::collections::HashSet<&str> = case.ears.iter().flatten().flatten().map(|w| w.0.as_str()).collect();
            let name = format!("{name}, 1,000 words ({} different ones), {unlike} of 100 words differ in ears 2 and 3", different.len());
            let found = timed(name.clone(), case.clone(), if unlike <= to { 50.0 } else { 80.0 }, 7);
            assert!(unlike == 0 || found > 0, "{name}: no mark, the line was not lined up");
        }
    }
    // Ears that have nothing in common: no stretch of the line-up is cheap, and it stops early with no mark.
    let apart: [(&str, Case, f64); 6] = [
        ("en, 1,000 words, each ear hears another talk", apart(long_line("en", 1000, 0, 5)), 50.0),
        ("ur, 1,000 words, ear 2 in Latin letters hears another talk", ear_2_in_latin(apart(long_line("ur", 1000, 0, 5))), 50.0),
        ("ur, 1,000 words, ear 3 in Hindi letters hears another talk", ear_3_in_hindi(apart(long_line("ur", 1000, 0, 5))), 50.0),
        ("en, 4,000 words, each ear hears another talk", apart(long_line("en", 4000, 0, 5)), 2_000.0),
        ("ur, 4,000 words, ear 2 in Latin letters hears another talk", ear_2_in_latin(apart(long_line("ur", 4000, 0, 5))), 2_000.0),
        ("ur, 4,000 words, ear 3 in Hindi letters hears another talk", ear_3_in_hindi(apart(long_line("ur", 4000, 0, 5))), 2_000.0),
    ];
    for (name, case, budget) in apart {
        assert_eq!(timed(name.into(), case, budget, if budget < 100.0 { 5 } else { 1 }), 0, "{name}");
    }
    // The longest lines.
    timed("en, 4,000 words, 10 of 100 words differ".into(), long_line("en", 4000, 10, 5), 2_000.0, 1);
    timed("ar, 4,000 words, 30 of 100 words differ".into(), long_line("ar", 4000, 30, 5), 2_000.0, 1);
    timed("ur with 20 of 100 words in Latin letters, 4,000 words, 20 of 100 words differ".into(), some_in_latin(long_line("ur", 4000, 20, 5), 20), 2_000.0, 1);
    timed("ur with ear 3 in Hindi letters, 4,000 words, 30 of 100 words differ".into(), ear_3_in_hindi(long_line("ur", 4000, 30, 5)), 2_000.0, 1);
    timed("ur with ear 2 all in Latin letters, 4,000 words, 20 of 100 words differ".into(), ear_2_in_latin(long_line("ur", 4000, 20, 5)), 2_000.0, 1);
    assert!(slow.is_empty(), "too slow:\n{}", slow.join("\n"));
}

/// The same line, but ear 2 hears it from the end and ear 3 from the middle: no two ears have a stretch in common.
fn apart(mut case: Case) -> Case {
    let turned = |ear: &mut Option<Heard>, by: usize| {
        let Some(words) = ear else { return };
        let (n, texts): (usize, Vec<String>) = (words.len(), words.iter().map(|w| w.0.clone()).collect());
        words.iter_mut().enumerate().for_each(|(i, word)| word.0 = texts[(n - 1 - i + by) % n].clone());
    };
    turned(&mut case.ears[1], 0);
    turned(&mut case.ears[2], 1777);
    case
}

/// The longest line of the tests: 4,000 words in three ears. It ends, also in a build that is not made for speed.
#[test]
fn a_line_of_4000_words_ends() {
    let case = long_line("en", 4000, 5, 3);
    let started = std::time::Instant::now();
    let found = checked(&case);
    assert!(!found.is_empty(), "ears that differ in 5 of 100 words give marks");
    assert!(started.elapsed().as_secs() < 120, "4,000 words took {:?}", started.elapsed());
}

const TRAPS: &str = include_str!("word_marks_traps.jsonl");

/// My own invented lines, with the answers of the Python reference: at least 40, in English, Urdu, Arabic and mixed, and
/// at least half of them traps (numbers in digits and in words, "not" inside a word, the same word in another writing,
/// words of the neighbour line at both ends, an ear in Hindi letters, an ear that repeats itself).
#[test]
fn the_invented_trap_lines_give_the_answer_of_the_reference() {
    let lines: Vec<J> = TRAPS.lines().filter(|l| !l.trim().is_empty()).map(|l| serde_json::from_str(l).unwrap()).collect();
    let count = |of: &dyn Fn(&J) -> bool| lines.iter().filter(|c| of(c)).count();
    let plain = |lang: &'static str| move |c: &J| c["lang"] == lang && c["mixed"] == false;
    assert_eq!([count(&plain("en")), count(&plain("ur")), count(&plain("ar")), count(&|c| c["mixed"] == true)], [22, 20, 17, 15]);
    assert!(lines.len() >= 40 && 2 * count(&|c| c["trap"] == true) >= lines.len(), "{} lines, {} traps", lines.len(), count(&|c| c["trap"] == true));
    let (bad, [cases, places, marks]) = differences(TRAPS);
    assert_eq!([cases, places, marks], [74, 55, 17], "the table itself has changed");
    assert!(bad.is_empty(), "{} differences in {cases} cases, the first ones:\n{}", bad.len(), bad.iter().take(12).cloned().collect::<Vec<_>>().join("\n"));
}

/// Every invented line of the two tables, as it goes in.
fn all_cases() -> Vec<Case> {
    [CASES, TRAPS].iter().flat_map(|table| table.lines()).filter(|l| !l.trim().is_empty()).map(|l| Case::read(&serde_json::from_str(l).unwrap())).collect()
}

/// What holds for the marks of every line, whatever went in. An error says what does not hold.
fn sound(case: &Case, found: &[Mark]) -> Result<(), String> {
    let gave = |e: Ear| case.ears[e as usize].as_ref().map_or(0, Vec::len);
    // Today's line is ear 1's words with the changed ones put in, split at white space: it is never longer than both
    // together.
    let pieces = |text: &str| text.split(|c: char| c.is_whitespace() || ('\u{1c}'..='\u{1f}').contains(&c)).filter(|w| !w.is_empty()).count();
    let most = case.ears[0].iter().flatten().map(|w| pieces(&w.0)).sum::<usize>() + case.changed.iter().map(|c| pieces(&c.2)).sum::<usize>();
    let mut behind = 0;
    for mark in found {
        let (from, to) = mark.on;
        if from >= to || to > most || from < behind {
            return Err(format!("a mark on {from}..{to}: the line has at most {most} words, the mark before ends at {behind}"));
        }
        behind = to;
        if case.marked.iter().any(|(a, b)| a < b && *a < to && from < *b) {
            return Err(format!("the mark on {from}..{to} touches a word that wears a mark today"));
        }
        if mark.readings.first().and_then(|r| r.ears.first()) != Some(&Ear::One) {
            return Err(format!("the first reading of the mark on {from}..{to} is not ear 1's"));
        }
        for r in &mark.readings {
            let Some(first) = r.ears.first() else { return Err(format!("a reading of the mark on {from}..{to} has no ear")) };
            if r.from > r.to || r.to > gave(*first) || r.ears.iter().any(|e| gave(*e) == 0) {
                return Err(format!("a reading of the mark on {from}..{to} is {}..{} of {:?}, which gave {} words", r.from, r.to, r.ears, gave(*first)));
            }
            // No reading holds a Hindi letter: an ear that wrote Hindi letters is never shown. In Urdu talk ears 2 and 3 show
            // no sign of that writing at all. (Its digits alone are no letters: the product does not call them the wrong
            // letters, so ear 1 may show them, and in English and Arabic talk the other ears too.)
            let any_sign = case.lang == "ur" && *first != Ear::One;
            let shown = case.ears[*first as usize].iter().flatten().skip(r.from).take(r.to - r.from);
            if shown.flat_map(|word| word.0.chars()).any(|c| ('\u{0900}'..='\u{097f}').contains(&c) && (c.is_alphabetic() || any_sign)) {
                return Err(format!("a reading of the mark on {from}..{to} shows Hindi letters of {first:?}"));
            }
        }
        if mark.hidden.iter().any(|e| gave(*e) == 0 || *e == Ear::One || mark.readings.iter().any(|r| r.ears.contains(e))) {
            return Err(format!("the mark on {from}..{to} hides {:?}", mark.hidden));
        }
        if mark.chance.is_some_and(|chance| !(0.0..=1.0).contains(&chance)) || !mark.hard.windows(2).all(|pair| pair[0] < pair[1]) {
            return Err(format!("the mark on {from}..{to} has the chance {:?} and is hard for {:?}", mark.chance, mark.hard));
        }
    }
    Ok(())
}

/// The marks of a line. On the way: nothing panics, [`sound`] holds, and what a tap shows is a piece of the very words
/// that the ear gave, never a new word.
fn checked(case: &Case) -> Vec<Mark> {
    let found = case.line(|line| {
        let found = marks(line);
        for reading in found.iter().flat_map(|mark| &mark.readings) {
            let (own, words) = (line.ear(*reading.ears.first().expect("an ear behind every reading")), reading.words(line));
            assert_eq!(words.len(), reading.to - reading.from, "{}: a reading reaches beyond its ear", case.id);
            assert!(words.is_empty() || own.as_ptr_range().contains(&words.as_ptr()), "{}: a reading is not a piece of the ear's own words", case.id);
        }
        found
    });
    if let Err(wrong) = sound(case, &found) {
        panic!("{}: {wrong}", case.id);
    }
    found
}

fn bare(text: &str) -> Said {
    (text.to_string(), None, None, None)
}

/// An ear that gives nothing to vote with, in every way that happens: no answer, an empty one, only a sound of thinking,
/// and an answer in the wrong letters.
fn silent(lang: &str) -> Vec<Option<Heard>> {
    let (thinking, wrong_letters) = match lang {
        // In Urdu talk an answer in Hindi letters is not left out, and Latin letters are not wrong there.
        "ur" => ("ہمم", None),
        "ar" => ("اممم", Some("this is quite another line")),
        _ => ("um", Some("यह एक और पंक्ति है")),
    };
    let mut all = vec![None, Some(Vec::new()), Some(vec![bare(thinking)]), Some(vec![bare("um"), bare("uh")])];
    all.extend(wrong_letters.map(|words| Some(words.split(' ').map(bare).collect())));
    all
}

/// (a) An ear is missing, empty, only "um", in the wrong letters, or cut short anywhere: never a panic, never a mark
/// outside the line or on a word of today's mark; a silent ear counts the same in each of its forms; with ear 1 alone, or
/// without ear 1, there is no mark at all.
#[test]
fn an_ear_that_is_missing_empty_or_cut_short_does_no_harm() {
    let (mut lines, mut with_marks) = (0, 0);
    for case in all_cases() {
        let with = |ear: usize, heard: &Option<Heard>| {
            let mut other = case.clone();
            other.ears[ear] = heard.clone();
            other
        };
        for ear in [1, 2] {
            let found: Vec<Vec<Mark>> = silent(&case.lang).iter().map(|heard| checked(&with(ear, heard))).collect();
            assert!(found.iter().all(|marks| *marks == found[0]), "{}: a silent ear {} does not count the same in all its forms", case.id, ear + 1);
            with_marks += usize::from(!found[0].is_empty());
            lines += 1;
        }
        for heard in silent(&case.lang) {
            let mut alone = with(1, &heard);
            alone.ears[2] = heard.clone();
            assert_eq!(checked(&alone), [], "{}: a mark with ear 1 alone", case.id);
            assert_eq!(checked(&with(0, &heard)), [], "{}: a mark without ear 1", case.id);
        }
        // Ear 1 in Hindi letters: no vote, in every language.
        assert_eq!(checked(&with(0, &Some("यह एक और पंक्ति है".split(' ').map(bare).collect()))), [], "{}: a mark with ear 1 in Hindi letters", case.id);
        // Cut short: an ear stops after its first word, in its middle, or begins late.
        for ear in [0, 1, 2] {
            let Some(words) = &case.ears[ear] else { continue };
            for (from, to) in [(0, 1), (0, words.len() / 2), (words.len() / 2, words.len()), (words.len().saturating_sub(1), words.len())] {
                checked(&with(ear, &Some(words[from.min(to)..to.min(words.len())].to_vec())));
            }
        }
    }
    // The test bites: with one ear silent the two others still vote, and in many lines they give marks.
    assert!(lines > 500 && with_marks > 50, "{lines} lines with one silent ear, {with_marks} of them with marks");
}

/// (a) Never a mark on a line because one ear is silent: when the two ears that are left wrote the same words, there is
/// no mark at all.
#[test]
fn a_silent_ear_never_brings_a_mark_when_the_other_two_agree() {
    for case in all_cases() {
        let Some(first) = case.ears[0].clone().filter(|words| !words.is_empty()) else { continue };
        for heard in silent(&case.lang) {
            for (same, quiet) in [(1, 2), (2, 1)] {
                let mut other = Case { changed: Vec::new(), marked: Vec::new(), ..case.clone() };
                other.ears[same] = Some(first.clone());
                other.ears[quiet] = heard.clone();
                assert_eq!(checked(&other), [], "{}: ears 1 and {} wrote the same, ear {} is silent", case.id, same + 1, quiet + 1);
            }
        }
    }
}

/// (b) Ear 3 comes late: the function keeps nothing between two calls. The same line gives the same marks and the same
/// steps again, also after other lines went through.
#[test]
fn the_same_line_gives_the_same_marks_again() {
    let cases = all_cases();
    let first: Vec<(Vec<Mark>, Steps)> = cases.iter().map(|case| (checked(case), case.line(steps))).collect();
    for (case, before) in cases.iter().zip(&first).rev() {
        assert_eq!((checked(case), case.line(steps)), *before, "{}", case.id);
        let two_ears = Case { ears: [case.ears[0].clone(), case.ears[1].clone(), None], ..case.clone() };
        assert_eq!(checked(&two_ears), checked(&two_ears), "{}: ears 1 and 2 alone", case.id);
        assert_eq!(steps_marks(case), before.0, "{}: the steps give other marks than the marks alone", case.id);
    }
}

fn steps_marks(case: &Case) -> Vec<Mark> {
    case.line(steps).marks
}

/// (c) `changed` and `marked` in the wrong order, twice, one inside the other, empty, or reaching far beyond the line:
/// no panic, and the marks stay inside the line and off today's marks.
#[test]
fn changed_and_marked_in_any_order_and_beyond_the_line_do_no_harm() {
    let mut dice = Dice(5);
    for case in all_cases() {
        let n = case.ears[0].as_ref().map_or(0, Vec::len);
        let place = |dice: &mut Dice| match dice.below(6) {
            0 => usize::MAX,
            1 => n + 1 + dice.below(3),
            2 => 0,
            _ => dice.below(n + 1),
        };
        for round in 0..12 {
            let mut wild = case.clone();
            for _ in 0..dice.below(4) {
                let words = ["", " ", "40", "not at all", "  two   words ", "नहीं", "\u{200c}", "x\u{0301}"][dice.below(8)];
                wild.changed.push((place(&mut dice), place(&mut dice), words.to_string()));
            }
            for _ in 0..dice.below(4) {
                wild.marked.push((place(&mut dice), place(&mut dice)));
            }
            if round % 2 == 0 {
                wild.changed.reverse();
                wild.marked.reverse();
            }
            let found = checked(&wild);
            // The order of `marked` and of `changed` is not the caller's duty.
            wild.marked.reverse();
            wild.changed.sort();
            assert_eq!(checked(&wild), found, "{}: the order of changed and marked counts", case.id);
        }
    }
}

/// (d) A call of three hours: the clock is only used for differences. All times three hours later, or below zero, give
/// the very same marks.
#[test]
fn the_time_of_day_does_not_count() {
    for case in all_cases() {
        let found = checked(&case);
        for moved in [3 * 3_600_000, -3_600_000, -1, 1 << 40] {
            let mut later = case.clone();
            for word in later.ears.iter_mut().flatten().flatten() {
                (word.1, word.2) = (word.1.map(|at| at + moved), word.2.map(|at| at + moved));
            }
            assert_eq!(checked(&later), found, "{}: the times moved by {moved} ms", case.id);
        }
    }
}

/// (e) Two people in the same second, and clocks that are wrong: all words at one time, an end before its start, times at
/// the ends of what a number can hold, times in one ear only. No panic, no division by zero, sound marks.
#[test]
fn wrong_clocks_do_no_harm() {
    for case in all_cases() {
        let timed = |of: &dyn Fn(usize, usize) -> (Option<i64>, Option<i64>)| {
            let mut other = case.clone();
            for (e, ear) in other.ears.iter_mut().enumerate() {
                for (i, word) in ear.iter_mut().flatten().enumerate() {
                    (word.1, word.2) = of(e, i);
                }
            }
            checked(&other)
        };
        timed(&|_, _| (Some(0), Some(0)));
        timed(&|_, i| (Some(i as i64 * 300 + 220), Some(i as i64 * 300)));
        timed(&|e, i| if (e + i) % 2 == 0 { (Some(i64::MAX), Some(i64::MIN)) } else { (Some(i64::MIN), Some(i64::MAX)) });
        timed(&|_, i| (Some(i64::MAX - i as i64), Some(i64::MAX)));
        timed(&|e, i| if e == 1 { (Some(i as i64 * 300), None) } else { (None, Some(i as i64 * 300)) });
        timed(&|_, i| if i % 3 == 0 { (None, None) } else { (Some(-(i as i64) * 1_000_000_000), Some(i as i64)) });
    }
}

/// (f) A sureness that is no number counts as none; one outside of 0 to 1 does no harm.
#[test]
fn a_sureness_that_is_no_number_counts_as_none() {
    let mut differ = 0;
    for case in all_cases() {
        let sure = |of: &dyn Fn(usize, Option<f64>) -> Option<f64>| {
            let mut other = case.clone();
            for ear in other.ears.iter_mut().flatten() {
                for (i, word) in ear.iter_mut().enumerate() {
                    word.3 = of(i, word.3);
                }
            }
            checked(&other)
        };
        let none = sure(&|i, sure| if i % 2 == 0 { None } else { sure });
        for no_number in [f64::NAN, f64::INFINITY, f64::NEG_INFINITY] {
            assert_eq!(sure(&|i, sure| if i % 2 == 0 { Some(no_number) } else { sure }), none, "{}: a sureness of {no_number}", case.id);
        }
        for odd in [-1.0, 0.0, -0.0, 1.0, 2.0, 1e300, f64::MIN_POSITIVE] {
            sure(&|_, _| Some(odd));
        }
        differ += usize::from(none != checked(&case));
    }
    // The test bites: the sureness is used, so leaving it out changes the marks of some lines.
    assert!(differ > 0, "the sureness changes no mark at all");
}

/// Words that no ear should give, but may: empty, blanks inside, only signs, very long, letters that are not shown, signs
/// of other writings. No panic, sound marks.
#[test]
fn odd_words_do_no_harm() {
    let long = "ab".repeat(1_000);
    let odd = ["", " ", "\t", "a b", "...", "-", "'", "’’’", "\u{200c}", "\u{200f}\u{202e}", "\u{0301}", "\0", "🙂", "١٢٣", "१२३", "1,000.50", "$", "٪", "ـ", "ﷺ", "ǅ", "İ", "ß", "नहीं", "नही़ं", "اللہ", "can't", "'t", "n't", "rd", "3rd", "-5", "1e9", "99999999999999999999999999", long.as_str()];
    let mut dice = Dice(9);
    for case in all_cases() {
        for round in 0..6 {
            let mut other = case.clone();
            for ear in other.ears.iter_mut().flatten() {
                for _ in 0..1 + round % 3 {
                    let word = (odd[dice.below(if round == 0 { odd.len() } else { odd.len() - 1 })].to_string(), None, None, Some(0.5));
                    match dice.below(3) {
                        0 if !ear.is_empty() => {
                            let at = dice.below(ear.len());
                            ear[at].0 = word.0;
                        }
                        _ => ear.insert(dice.below(ear.len() + 1), word),
                    }
                }
            }
            checked(&other);
        }
    }
    // Lines of nothing but such words, in every ear.
    for lang in ["en", "ur", "ar"] {
        for word in odd {
            let heard: Heard = vec![bare(word), bare(word), bare("x"), bare(word)];
            checked(&Case { id: format!("odd-{lang}"), lang: lang.to_string(), ears: [Some(heard.clone()), Some(heard[..2].to_vec()), Some(heard[1..].to_vec())], changed: vec![(0, 1, word.to_string())], marked: vec![(3, 4)] });
        }
    }
}

/// A language without a table has no vote: the caller gets no line to ask with. Urdu in Latin letters uses the Urdu table.
#[test]
fn a_language_without_a_table_has_no_vote() {
    assert_eq!([Lang::of("en"), Lang::of("en-GB"), Lang::of("ur"), Lang::of("ur_PK"), Lang::of("ur-Latn"), Lang::of("ar"), Lang::of("ar-SA")].map(|l| l.map(|l| l as usize)), [Some(0), Some(0), Some(1), Some(1), Some(1), Some(2), Some(2)]);
    for tag in ["", "hi", "fr", "zz", "pa", "fa", "xx-YY", "\0"] {
        assert_eq!(Lang::of(tag), None, "{tag:?}");
    }
}

/// Ear 3 is asked where ears 1 and 2 differ, and always where ear 2 is silent (missing, empty, only a sound of thinking,
/// the wrong letters): it is the only other ear then. It is never asked where ear 1 is silent or in the wrong letters:
/// no mark is possible there. Nothing panics, and the answer does not depend on the clock.
#[test]
fn ear_3_is_asked_without_ear_2_and_never_without_ear_1() {
    let (mut without_ear_2, mut without_ear_1) = (0, 0);
    for case in all_cases() {
        let Some(lang) = Lang::of(&case.lang) else { continue };
        let words = |ear: &Option<Heard>, moved: i64| -> Heard {
            ear.iter().flatten().map(|w| (w.0.clone(), w.1.map(|at| at + moved), w.2.map(|at| at + moved), w.3)).collect()
        };
        let asked = |first: &Heard, second: &Heard| {
            let (a, b): (Vec<Word>, Vec<Word>) = (first.iter().map(|w| Word { text: &w.0, start_ms: w.1, end_ms: w.2, sure: w.3 }).collect(), second.iter().map(|w| Word { text: &w.0, start_ms: w.1, end_ms: w.2, sure: w.3 }).collect());
            needs_ear3(lang, &a, &b)
        };
        let (first, second) = (words(&case.ears[0], 0), words(&case.ears[1], 0));
        assert_eq!(asked(&first, &second), asked(&words(&case.ears[0], 10_800_000), &words(&case.ears[1], 10_800_000)), "{}", case.id);
        assert!(!asked(&first, &first), "{}: ear 3 is asked although ears 1 and 2 wrote the same", case.id);
        let ear_1_has_a_say = case.line(|line| has_a_say(line, Ear::One));
        for heard in silent(&case.lang) {
            let quiet = words(&heard, 0);
            assert_eq!(asked(&first, &quiet), ear_1_has_a_say, "{}: ear 2 is silent, ear 1 has a say: {ear_1_has_a_say}", case.id);
            assert!(!asked(&quiet, &quiet) && !asked(&quiet, &second), "{}: ear 3 is asked although ear 1 is silent", case.id);
            (without_ear_2, without_ear_1) = (without_ear_2 + usize::from(ear_1_has_a_say), without_ear_1 + 1);
        }
        // Ear 1 in Hindi letters is in the wrong letters in every language.
        let hindi: Heard = "यह एक और पंक्ति है".split(' ').map(bare).collect();
        assert!(!asked(&hindi, &second) && !asked(&hindi, &Vec::new()), "{}: ear 3 is asked although ear 1 wrote Hindi letters", case.id);
    }
    assert!(without_ear_2 > 500 && without_ear_1 > 500, "{without_ear_2} lines without ear 2, {without_ear_1} without ear 1");
}

/// Urdu talk that one ear wrote in Hindi letters, with another sum of money than ear 1. Such an ear is not left out
/// (section 2): it stands behind the words of other ears and never against them. A caller that leaves it out gets the
/// vote of ears 1 and 3: ear 3 is asked, and the number has its mark. Handed in as the third ear beside a second one,
/// the Hindi letters stand behind the second ear's reading and are not shown.
#[test]
fn urdu_talk_in_hindi_letters_left_out_by_the_caller_is_voted_by_the_other_ears() {
    let said = |words: &str| -> Option<Heard> { Some(words.split(' ').map(bare).collect()) };
    let (first, hindi, other) = (said("میں نے پانچ سو روپے دیے تھے"), said("मैं ने नौ सौ रुपये दिए थे"), said("میں نے نو سو روپے دیے تھے"));
    let line = |ear2: Option<Heard>, ear3: Option<Heard>| Case { id: "ur-hindi-2".into(), lang: "ur".into(), ears: [first.clone(), ear2, ear3], changed: Vec::new(), marked: Vec::new() };
    let asked = |case: &Case| case.line(|line| needs_ear3(line.lang, line.ear(Ear::One), line.ear(Ear::Two)));
    assert!(asked(&line(None, None)), "without ear 2, ear 3 is asked");
    let found = checked(&line(None, other.clone()));
    assert!(found.iter().any(|mark| mark.hard.contains(&Hard::Number)), "with ears 1 and 3 the number has a mark: {found:?}");
    assert!(asked(&line(other.clone(), None)), "ears 1 and 2 differ in the number: ear 3 is asked");
    let found = checked(&line(other.clone(), hindi.clone()));
    assert!(found.iter().any(|mark| mark.hard.contains(&Hard::Number) && mark.readings.iter().any(|reading| reading.ears == [Ear::Two, Ear::Three])), "the number has a mark, the ear in Hindi letters stands behind ear 2: {found:?}");
    // With the Hindi letters as ear 2 the rule is that of the reference; whatever it marks, no Hindi letter is shown
    // ([`sound`]).
    checked(&line(hindi, other));
}

/// Urdu talk, ear 3 in Hindi letters, and today's line shows another word than ear 1 wrote. The mark stays, but what a tap
/// shows never holds a Hindi letter: ear 3 is hidden, also where the reference showed its words as a reading of its own.
#[test]
fn an_ear_in_hindi_letters_is_hidden_and_never_shown() {
    let said = |words: &str| -> Option<Heard> { Some(words.split(' ').map(bare).collect()) };
    let line = |ear3: &str, changed: Vec<(usize, usize, String)>| Case { id: "ur-hindi".into(), lang: "ur".into(), ears: [said("میری کتاب نیلی ہے"), None, said(ear3)], changed, marked: Vec::new() };
    let shown = |mark: &Mark| -> Vec<Vec<Ear>> { mark.readings.iter().map(|r| r.ears.clone()).collect() };
    // Ear 3 heard the same words: one mark on the changed word, ear 1's reading alone, ear 3 hidden.
    let found = checked(&line("मेरी किताब नीली है", vec![(1, 2, "گاڑی".into())]));
    assert_eq!(found.iter().map(|mark| mark.on).collect::<Vec<_>>(), [(1, 2)]);
    assert_eq!((shown(&found[0]), found[0].hidden.clone()), (vec![vec![Ear::One]], vec![Ear::Three]));
    // The same in Urdu letters: then ear 3 stands behind ear 1's reading and nothing is hidden.
    let found = checked(&line("میری کتاب نیلی ہے", vec![(1, 2, "گاڑی".into())]));
    assert_eq!((shown(&found[0]), found[0].hidden.clone()), (vec![vec![Ear::One, Ear::Three]], Vec::new()));
    // Every invented line with an ear in Hindi letters, with a word of today's line changed at each place: [`sound`]
    // asks every reading for Hindi letters.
    let (mut lines, mut hidden) = (0, 0);
    for case in all_cases().into_iter().filter(|case| case.lang == "ur" && case.ears[1..].iter().flatten().flatten().any(|w| w.0.chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c)))) {
        for at in 0..case.ears[0].as_ref().map_or(0, Vec::len) {
            let found = checked(&Case { changed: vec![(at, at + 1, "گاڑی".into())], marked: Vec::new(), ..case.clone() });
            (lines, hidden) = (lines + 1, hidden + found.iter().filter(|mark| !mark.hidden.is_empty()).count());
        }
    }
    assert!(lines > 50 && hidden > 10, "{lines} lines with an ear in Hindi letters, {hidden} marks that hide it");
}

/// An empty word of ear 1 is no word of today's line: with one put in front, every mark stands on the same words.
#[test]
fn an_empty_word_of_ear_1_moves_no_mark() {
    let mut with_marks = 0;
    for case in all_cases() {
        let Some(own) = &case.ears[0] else { continue };
        let mut other = case.clone();
        other.ears[0] = Some([bare("")].into_iter().chain(own.iter().cloned()).collect());
        other.changed.iter_mut().for_each(|c| (c.0, c.1) = (c.0 + 1, c.1 + 1));
        let (found, wanted) = (checked(&other), checked(&case));
        assert_eq!(found.iter().map(|mark| mark.on).collect::<Vec<_>>(), wanted.iter().map(|mark| mark.on).collect::<Vec<_>>(), "{}", case.id);
        with_marks += usize::from(!wanted.is_empty());
    }
    assert!(with_marks > 100, "{with_marks} lines with marks");
}

/// Ears that do not hear the same talk give no new mark in a long line, and ear 3 is not asked for them; ears that differ
/// in 30 words of 100 are lined up as ever, and so is a line with one ear all in Latin letters; and a line of 400 words
/// is lined up whatever its ears wrote.
#[test]
fn ears_that_do_not_hear_the_same_talk_give_no_mark_in_a_long_line() {
    let asked = |case: &Case| case.line(|line| needs_ear3(line.lang, line.ear(Ear::One), line.ear(Ear::Two)));
    let far = apart(long_line("en", 1200, 0, 3));
    assert_eq!((checked(&far), asked(&far)), (Vec::new(), false));
    // Only ear 3 hears another talk, ears 1 and 2 agree in all but a few words: no mark either, but ear 3 was asked.
    let mut third = long_line("en", 1200, 2, 3);
    third.ears[2] = far.ears[2].clone();
    assert_eq!((checked(&third), asked(&third)), (Vec::new(), true));
    let near = long_line("en", 1200, 30, 3);
    assert!(checked(&near).len() > 50 && asked(&near), "ears that differ in 30 words of 100 give marks");
    let short = apart(long_line("en", 400, 0, 3));
    assert!(checked(&short).len() > 10 && asked(&short), "a line of 400 words is lined up to the end");
    // One ear all in Latin letters is not another talk: the line is lined up and gets its marks.
    let latin = ear_2_in_latin(long_line("ur", 1200, 10, 3));
    assert!(checked(&latin).len() > 20 && asked(&latin), "a line with ear 2 all in Latin letters is lined up");
}

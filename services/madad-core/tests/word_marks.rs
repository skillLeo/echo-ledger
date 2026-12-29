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

/// One line of a table: what goes in, owned.
#[derive(Clone, Debug, Default)]
pub struct Case {
    pub id: String,
    pub lang: String,
    pub ears: [Option<Vec<(String, Option<i64>, Option<i64>, Option<f64>)>>; 3],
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

fn strings(v: &J) -> Vec<String> {
    v.as_array().into_iter().flatten().map(|x| x.as_str().unwrap().to_string()).collect()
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
    let both = case.ears[0].as_ref().is_some_and(|e| !e.is_empty()) && case.ears[1].as_ref().is_some_and(|e| !e.is_empty());
    let needed = both && case.line(|line| needs_ear3(line.lang, line.ear(Ear::One), line.ear(Ear::Two)));
    if Some(needed) != said["ear 3 needed"].as_bool() {
        wrong("ear 3 needed".into(), needed.to_string(), said["ear 3 needed"].to_string());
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
                    let extra: Vec<&str> = r.clues.iter().filter(|(n, x)| x.abs() > 5e-6 && !said.contains_key(*n)).map(|(n, _)| *n).collect();
                    let missing: Vec<&String> = said.keys().filter(|n| !r.clues.iter().any(|(m, x)| m == n && *x != 0.0)).collect();
                    let far = said.iter().filter_map(|(n, x)| r.clues.iter().find(|(m, _)| m == n).map(|(_, y)| (y - x.as_f64().unwrap()).abs())).fold(0.0, f64::max);
                    if !extra.is_empty() || !missing.is_empty() || far > 0.00002 {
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

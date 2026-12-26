//! Runs `data/settle.json`, case for case as the Python reference test does. A case with `facts` says what stands in the
//! line: `[state, kind, ear 1's value, ear 2's value, the words in the shown line]`, null for an ear that did not hear it.
//! A case with `other` says how a button writes the words of the ear that is not shown.

use madad_core::key_facts::Fact;
use madad_core::names::{NameIn, NameList};
use madad_core::settle::{Settled, Stood, settle, wants_ear2};
use madad_core::value::Value;
use serde_json::{Value as J, json};

fn data() -> J {
    serde_json::from_str(include_str!("../data/settle.json")).expect("settle.json parses")
}

fn names(d: &J) -> NameList {
    let list: Vec<NameIn> = d["names"]
        .as_array()
        .unwrap()
        .iter()
        .map(|n| NameIn {
            id: n["id"].as_str().unwrap().to_string(),
            kind: n.get("kind").and_then(J::as_str).map(str::to_string),
            forms: n["forms"].as_array().unwrap().iter().map(|f| f.as_str().unwrap().to_string()).collect(),
        })
        .collect();
    NameList::new(&list)
}

fn value(f: Option<&Fact>) -> J {
    match f.map(|f| &f.value) {
        None => J::Null,
        Some(Value::Num(x)) if x.fract() == 0.0 => J::from(*x as i64),
        Some(Value::Num(x)) => J::from(*x),
        Some(Value::Str(s)) => J::from(s.as_str()),
    }
}

fn stood(s: &Stood, shown: &str) -> J {
    let words: Option<String> = s.in_shown.map(|(start, end)| shown.chars().skip(start).take(end - start).collect());
    let kind = s.ear1.as_ref().or(s.ear2.as_ref()).map(|f| f.kind.as_str());
    let mut row = json!([format!("{:?}", s.state).to_lowercase(), kind, value(s.ear1.as_ref()), value(s.ear2.as_ref()), words]);
    if s.odd {
        row.as_array_mut().unwrap().push(J::from("odd"));
    }
    row
}

/// The line of the screen, put together from the ear's own words and `changes`.
fn rewritten(s: &Settled, own: &str) -> String {
    let [own, shown] = [own, &s.shown].map(|text| text.chars().collect::<Vec<char>>());
    let (mut out, mut at) = (String::new(), 0);
    for c in &s.changes {
        out.extend(own[at..c.from.0].iter().chain(&shown[c.to.0..c.to.1]));
        at = c.from.1;
    }
    out.extend(&own[at..]);
    out
}

/// Every place of an entry holds the words of its reading.
fn places_hold(s: &Stood, ear1: &str, ear2: Option<&str>) -> bool {
    // a "not" that was written into a name stands apart in the reading, not in the ear's own text
    let joined = |text: &str| text.replace('ؤ', "و").replace(' ', "");
    let holds = |text: &str, f: &Option<Fact>, place: Option<(usize, usize)>| {
        f.as_ref().is_none_or(|f| {
            place.is_some_and(|(start, end)| {
                f.text.is_empty() || joined(&text.chars().skip(start).take(end - start).collect::<String>()) == joined(&f.text) || f.start != start as i64
            })
        })
    };
    holds(ear1, &s.ear1, s.in_ear1) && ear2.is_none_or(|e| holds(e, &s.ear2, s.in_ear2))
}

#[test]
fn cases() {
    let d = data();
    let list = names(&d);
    let cases = d["cases"].as_array().unwrap();
    assert!(cases.len() >= 120, "the table lost cases: {}", cases.len());
    let (mut bad, mut changed) = (Vec::new(), 0);
    for c in cases {
        let confidence: Vec<(String, f64)> =
            c["confidence"].as_object().map(|m| m.iter().map(|(w, v)| (w.clone(), v.as_f64().unwrap())).collect()).unwrap_or_default();
        let (ear1, ear2) = (c["ear1"].as_str().unwrap(), c["ear2"].as_str());
        let s = settle(ear1, ear2, c["lang"].as_str().unwrap(), &confidence, c["show_from"].as_str(), Some(&list));
        let counts = (s.came_from, s.doubts.len() as u64, s.quiet.len() as u64, s.clear.len() as u64);
        let want = (c["came_from"].as_str().unwrap(), c["doubts"].as_u64().unwrap(), c["quiet"].as_u64().unwrap(), c["clear"].as_u64().unwrap());
        let word: J = match &s.word {
            Some(w) => json!([w.first.as_ref().unwrap().text, w.second.as_ref().map(|f| &f.text)]),
            None => J::Null,
        };
        if counts != want || s.shown != c["shown"].as_str().unwrap() || word != c["word"] {
            bad.push(format!("{} {}: got {counts:?} {:?} {word}, want {want:?} {} {}", c["id"], c["name"], s.shown, c["shown"], c["word"]));
        }
        let own = if s.came_from == "ear2" { ear2.unwrap() } else { ear1 };
        changed += usize::from(!s.changes.is_empty());
        if rewritten(&s, own) != s.shown {
            bad.push(format!("{} {}: {:?} do not make {:?} of {own:?}", c["id"], c["name"], s.changes, s.shown));
        }
        if c["other"].as_str().is_some_and(|other| other != s.other.text) {
            bad.push(format!("{} {}: the other ear says {:?}, want {}", c["id"], c["name"], s.other.text, c["other"]));
        }
        let facts: Vec<J> = s.facts.iter().map(|f| stood(f, &s.shown)).collect();
        if c["facts"].is_array() && c["facts"] != J::from(facts.clone()) {
            bad.push(format!("{} {}: facts\n   got  {}\n   want {}", c["id"], c["name"], J::from(facts), c["facts"]));
        }
        // each ear's facts stand in its own words
        let joined = |text: &str| text.replace('ؤ', "و").replace(' ', "");
        let there = |f: &Fact, own: &str| joined(&own.chars().skip(f.start as usize).take((f.end - f.start) as usize).collect::<String>()) == joined(&f.text);
        let heard = [(&s.first, ear1), (&s.second, ear2.unwrap_or(""))];
        for f in heard.iter().flat_map(|(facts, own)| facts.iter().filter(|f| !there(f, own))) {
            bad.push(format!("{} {}: no words of its ear: {f:?}", c["id"], c["name"]));
        }
        // nothing that is clear, quiet or in doubt is missing in `facts`, and every place is a place
        let entries = s.doubts.len() + s.quiet.len() + s.clear.len() + usize::from(s.word.is_some());
        let yes_or_no = s.facts.iter().filter(|f| f.ear1.iter().chain(&f.ear2).any(|f| f.kind == "yesno") && format!("{:?}", f.state) != "Checking").count();
        if s.facts.len() - yes_or_no != entries || s.facts.iter().any(|f| f.in_shown.is_none() || !places_hold(f, ear1, ear2)) {
            bad.push(format!("{} {}: {} entries for {entries}: {:?}", c["id"], c["name"], s.facts.len() - yes_or_no, s.facts));
        }
    }
    assert!(bad.is_empty(), "{} of {} settle cases differ:\n{}", bad.len(), cases.len(), bad.join("\n"));
    assert!(changed >= 25, "only {changed} cases write something in another way");
}

/// What each ear heard is told as it was compared: two pieces of one number are one fact when the other ear wrote the number. When both wrote
/// the pieces, one says the number and the other one what stands there. Everything else is what the reader reads.
#[test]
fn what_each_ear_heard() {
    let said = |facts: &[Fact]| facts.iter().map(|f| format!("{} {}{} «{}»{}", f.kind, value(Some(f)), f.unit.as_deref().unwrap_or(""), f.text, if f.late { " late" } else { "" })).collect::<Vec<_>>().join(" · ");
    let rows = [
        ("en", "It is 200 and 50 dirhams.", "It is 250 dirhams.", "amount 250dirham «200 and 50 dirhams»", "amount 250dirham «250 dirhams»"),
        ("en", "It is 250 dirhams.", "It is 200 and 50 dirhams.", "amount 250dirham «250 dirhams»", "amount 250dirham «200 and 50 dirhams»"),
        ("en", "Fitting is 100 and 50 dirhams.", "Fitting is 100 and 50 dirhams.", "amount 50dirham «100 and 50 dirhams»", "amount 150dirham «100 and 50 dirhams»"),
        ("en", "The rent is 9 to 7,000 rupees.", "The rent is 9-7 thousand rupees.", "amount 97000rupee «9 to 7,000 rupees»", "amount 7000rupee «9-7 thousand rupees»"),
        ("en", "The rent is 6 to 7,000 rupees.", "The rent is 67,000 rupees.", "amount 7000rupee «6 to 7,000 rupees»", "amount 67000rupee «67,000 rupees»"),
        ("en", "Take 200 and 50 dirhams.", "Take 200 and 15 dirhams.", "number 200 «200» · amount 50dirham «50 dirhams»", "number 200 «200» · amount 15dirham «15 dirhams»"),
        ("en", "We made 1,200 reels.", "We made 1,200 riyals.", "amount 1200riyal «1,200 reels» late", "amount 1200riyal «1,200 riyals»"),
        ("ar", "السعر 2000، و800 درهم والتسليم موكراتشي.", "السعر 2,800 درهم والتسليم مو كراتشي.", "amount 2800dirham «2000، و800 درهم» · not \"not\" «مو»", "amount 2800dirham «2,800 درهم» · not \"not\" «مو»"),
    ];
    for (lang, ear1, ear2, first, second) in rows {
        let s = settle(ear1, Some(ear2), lang, &[], None, None);
        assert_eq!((said(&s.first).as_str(), said(&s.second).as_str()), (first, second), "{ear1} | {ear2}");
        let alone = settle(ear1, None, lang, &[], None, None);
        assert!(!alone.first.is_empty() && alone.second.is_empty(), "one ear: {ear1}");
    }
}

#[test]
fn our_own_side_asks_ear_2_only_when_something_can_be_wrong() {
    let list = names(&data());
    let asks = |text: &str, lang: &str| wants_ear2(text, lang, &[], Some(&list));
    let yes = [("I can pay nine thousand", "en"), ("we don't need it", "en"), ("no", "en"), ("okay then", "en"), ("please tell Hamdan", "en"), ("نقدر يوم الأحد", "ar"), ("مو الحين", "ar"), ("دو دے دیں", "ur"), ("ہاں جی", "ur")];
    let no = [("we will look at the plan together", "en"), ("this one looks good to me", "en"), ("نشوف الموضوع مع بعض", "ar"), ("ہم مل کر دیکھتے ہیں", "ur")];
    for (text, lang) in yes {
        assert!(asks(text, lang), "{lang}: {text}");
    }
    for (text, lang) in no {
        assert!(!asks(text, lang), "{lang}: {text}");
    }
    let unsure = |word: &str| wants_ear2("we will look at the plan together", "en", &[(word.to_string(), 0.5)], None);
    assert!(unsure("plan") && !unsure("the"), "a word ear 1 was not sure of counts, a small one does not");
    assert!(asks("हम कल आएंगे", "ur"), "the wrong letters");
}

/// "We pay on 7 and 20 thousand" is no 27,000: the 7 may be a day or a count, whatever word stands in front of it. In both ears it stays
/// two numbers, and when one ear has one whole number it is a question.
#[test]
fn ones_in_front_of_the_thousands_are_never_added_in_silence() {
    let words: J = serde_json::from_str(include_str!("../data/number_words.json")).unwrap();
    let list = |key: &str| -> Vec<String> { words["units"]["late_money"][key].as_array().unwrap().iter().map(|w| w.as_str().unwrap().to_string()).collect() };
    let (before, between) = (list("price_before"), list("price_between"));
    assert!(before.len() > 60 && between.len() > 60);
    let more = ["في", "على", "من", "عند", "بعد", "قبل", "يوم", "كل", "حوالي", "لك", "on", "in", "from", "کو", "میں", "سے"].map(String::from);
    let fronts = between.iter().chain(&more).map(|word| format!("ندفع {word}")).chain(before).chain(["الاجتماع ب", "التسليم بـ"].map(String::from));
    for front in fronts {
        let [pieces, comma, whole] = ["7 و20", "7، و20", "27"].map(|number| format!("{front} {number} ألف درهم مقدم"));
        for (one, two) in [(&pieces, &pieces), (&pieces, &whole), (&whole, &pieces), (&pieces, &comma), (&comma, &pieces)] {
            let s = settle(one, Some(two), "ar", &[], None, None);
            assert!(!s.clear.iter().any(|f| f.value == Value::Num(27_000.0)), "{one} / {two}: {:?}", s.facts);
            if s.note == "ear 2 wrote in the wrong letters" {
                assert!(front.chars().any(|c| "ہےںھیکگپچٹڈڑ".contains(c)), "{one} / {two}: only an Urdu word leaves ear 2 out: {:?}", s.facts);
            } else if [one, two].contains(&&whole) {
                assert!(!s.clear.iter().any(|f| f.kind == "amount"), "{one} / {two}: a price in silence: {:?}", s.facts);
            } else {
                let said = |v: &str| s.facts.iter().any(|f| f.ear1.as_ref().is_some_and(|f| f.value.to_string() == v));
                assert!(said("7") && said("20000"), "{one} / {two}: both numbers stay: {:?}", s.facts);
            }
        }
    }
}

/// "4000 and 5 hundred riyals": hundreds that follow a number of thousands within three words are one price with it, or two, and no
/// text says which. In every order of number, coin, comma, full stop, "and" and number, with the ears turned round, in time and
/// late, neither of the two is ever clear. When both ears have the two, both stand there and are held, and when the ears differ there
/// is a question. With one ear only they wait. Without a list of forms: a new way to write it that is silent fails here.
#[test]
fn hundreds_behind_a_thousand_are_never_clear() {
    // before the price, thousands, hundreds, coin, "and", the whole number
    type Language<'a> = (&'a str, &'a str, &'a [&'a str], &'a [&'a str], &'a str, &'a [&'a str], &'a str);
    let languages: [Language; 4] = [
        ("en", "The price is ", &["4000", "4,000", "4 thousand", "4k", "four thousand"], &["5 hundred", "500", "five hundred"], "riyals", &["and ", "", "uh and ", "so and "], "4,500"),
        ("ar", "السعر ", &["4000", "4 آلاف", "٤٠٠٠", "أربعة آلاف"], &["5 مئة", "500", "خمسمية"], "ريال", &["و", "", "يعني و"], "4,500"),
        ("ur", "قیمت ", &["4000", "4 ہزار", "چار ہزار"], &["5 سو", "500", "پانچ سو"], "روپے", &["اور ", "", "جی اور "], "4,500"),
        ("ur-Latn", "qeemat ", &["4000", "4 hazar", "char hazar"], &["5 sau", "500", "paanch sau"], "rupay", &["aur ", "", "ji aur "], "4,500"),
    ];
    let half = |f: &Fact| [4000.0, 500.0].iter().any(|v| f.value == Value::Num(*v));
    let whole = |f: &Fact| f.value == Value::Num(4500.0);
    let (mut bad, mut pairs) = (Vec::new(), 0);
    for (lang, front, thousands, hundreds, coin, ands, number) in languages {
        let comma = if lang == "en" || lang == "ur-Latn" { "," } else { "،" };
        let mut ways = Vec::new();
        for x in thousands {
            for y in hundreds {
                for and in ands {
                    for mark in ["", comma, "."] {
                        for (x, y) in [(format!("{x} {coin}"), y.to_string()), (x.to_string(), format!("{y} {coin}")), (x.to_string(), y.to_string())] {
                            for behind in ["", if lang == "en" { " for delivery" } else { "" }] {
                                ways.push(format!("{front}{x}{mark} {and}{y}{behind}"));
                            }
                        }
                    }
                }
            }
        }
        ways.sort();
        ways.dedup();
        let is_one = |text: &str| madad_core::key_facts::read(text, Some(lang)).iter().any(whole);
        let pieces: Vec<&String> = ways.iter().filter(|text| !is_one(text)).collect();
        assert!(pieces.len() * 2 > ways.len(), "{lang}: the reader joins {} of {}", ways.len() - pieces.len(), ways.len());
        for (n, one) in pieces.iter().enumerate() {
            let others = [pieces[(n * 7 + 3) % pieces.len()].to_string(), format!("{front}4,000 {coin}"), format!("{front}500 {coin}"), format!("{front}9,000 {coin}"), format!("{front}{number} {coin}")];
            for other in [&one.to_string(), &others[n % others.len()]] {
                for (ear1, ear2) in [(one.as_str(), other.as_str()), (other.as_str(), one.as_str())] {
                    for late in [None, Some("ear1")] {
                        pairs += 1;
                        let s = settle(ear1, Some(ear2), lang, &[], late, None);
                        let asks = s.doubts.iter().any(|d| d.first.iter().chain(&d.second).any(|f| whole(f) || half(f)));
                        // the other ear wrote it in one: clear, or it waits because only one of them heard the coin
                        let is_whole = other.contains(number) && s.clear.iter().chain(&s.quiet).any(whole);
                        // both ears have the two: no question, and both are held, or the one number that the other ear's words are
                        let has = |v: f64| s.quiet.iter().any(|f| f.value == Value::Num(v));
                        let both_have_them = [ear1, ear2].iter().all(|text| ways.iter().any(|way| way == text)) && (has(4000.0) && has(500.0) || has(4500.0));
                        if s.clear.iter().any(half) || !(asks || is_whole || both_have_them) {
                            bad.push(format!("{lang} {late:?}: {ear1} | {ear2}: {:?}", s.facts.iter().map(|r| (r.state, r.ear1.as_ref().map(|f| f.value.to_string()), r.ear2.as_ref().map(|f| f.value.to_string()))).collect::<Vec<_>>()));
                        }
                    }
                }
            }
            let alone = settle(one, None, lang, &[], None, None);
            if alone.clear.iter().any(half) {
                bad.push(format!("{lang} one ear: {one}"));
            }
        }
    }
    assert!(pairs > 10_000, "only {pairs} pairs");
    assert!(bad.is_empty(), "{} of {pairs} pairs are silent:\n{}", bad.len(), bad.iter().take(40).cloned().collect::<Vec<_>>().join("\n"));
}

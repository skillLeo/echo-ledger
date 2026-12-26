//! The made-up cards and sentences in `tests/` against the whole crate. Every test lists all sentences that went wrong, not the first.

use std::collections::{BTreeMap, BTreeSet, HashSet};
use std::sync::OnceLock;

use madad_core::key_facts::{read, said_numbers};
use serde::de::DeserializeOwned;
use serde_json::{Value as J, json};

use crate::check::{GUARDS, READERS, run};
use crate::table::{TABLES, sentences};
use crate::view::{is_loose, is_name};
use crate::{Allowed, Card, Lang, MAX_WORDS, Names, Part, Reason, Rule, Sentence, Topic, Worth, check, ready, soft_yes, tells_a_rule};

// ---------------------------------------------------------------- cards, contexts and rows

struct World {
    today: String,
    cards: BTreeMap<String, Card>,
    no_sentence: BTreeMap<String, Card>,
}

fn world() -> &'static World {
    static WORLD: OnceLock<World> = OnceLock::new();
    WORLD.get_or_init(|| {
        let file: J = serde_json::from_str(include_str!("../tests/cards.json")).unwrap();
        World { today: from(file["today"].clone()), cards: from(file["cards"].clone()), no_sentence: from(file["no_sentence"].clone()) }
    })
}

fn from<T: DeserializeOwned>(v: J) -> T {
    serde_json::from_value(v).unwrap()
}

fn card(name: &str) -> &'static Card {
    world().cards.get(name).unwrap_or_else(|| panic!("no card is called {name}"))
}

fn names(en: &str, ar: &str, ur: &str) -> Names {
    from(json!({"en": en, "ar": ar, "ur": ur}))
}

fn topic(id: &str, en: &str, ar: &str, ur: &str) -> Topic {
    Topic { id: id.into(), names: names(en, ar, ur) }
}

fn website() -> Topic {
    topic("t-website", "Website", "الموقع", "ویب سائٹ")
}

fn app() -> Topic {
    topic("t-app", "Mobile app", "التطبيق", "موبائل ایپ")
}

fn december_3() -> Worth {
    from(json!({"kind": "date", "value": {"day": 3, "month": 12, "year": 2026}}))
}

fn riyals(n: u32) -> Worth {
    from(json!({"kind": "amount", "value": n, "unit": "SAR"}))
}

fn percent(n: u32) -> Worth {
    from(json!({"kind": "percent", "value": n}))
}

/// What a sentence of `good.txt` and `bad.txt` may say: a card, or for the sentences without a card what is written here.
fn allowed(context: &str) -> Allowed {
    let new = Allowed::new(&world().today);
    match context {
        "hosting" => new.card(card("price_paper")),
        "two_readings" => new.value(Part::Page, &percent(15)).value(Part::Page, &percent(50)),
        "said_before" => new.value_for(Part::Theirs, &riyals(4000), &[website()]).value(Part::SaidOn, &december_3()),
        "nothing" => new.name(&names("James", "جيمس", "جیمز")),
        "not_sure" => new,
        "not_included" => new.value_for(Part::Agreed, &riyals(5000), &[website()]).apart(&app()),
        // A day of ours that they did not say yes to.
        "yes_missing" => new.value_for(Part::Ours, &from(json!({"kind": "date", "value": {"day": 20, "month": 1, "year": 2027}})), &[topic("t-launch", "Launch", "الإطلاق", "لانچ")]),
        "agreed_on" => new.value_for(Part::Agreed, &riyals(5000), &[website()]).value(Part::AgreedOn, &december_3()),
        "answer" => new.value(Part::Page, &percent(15)).value(Part::Page, &percent(0)).country("SA"),
        "read_back" => new
            .value_for(Part::Agreed, &riyals(5000), &[website()])
            .value_for(Part::Agreed, &percent(50), &[topic("t-first", "First payment", "الدفعة الأولى", "پہلی قسط")])
            .value_for(Part::Agreed, &from(json!({"kind": "date", "value": {"day": 14, "month": 1, "year": 2027}})), &[topic("t-launch", "Launch", "الإطلاق", "لانچ")])
            .apart(&app()),
        name => new.card(card(name)),
    }
}

struct Row {
    context: String,
    reason: String,
    say: Sentence,
    line: String,
}

/// The lines of a file in `tests/`, without its notes.
fn lines(text: &str) -> impl Iterator<Item = &str> {
    text.lines().filter(|l| !l.trim().is_empty() && !l.starts_with('#'))
}

/// `@ context reason` above the rows it stands for; a row is `language|sentence` or `language|sentence|language|meaning`.
fn rows(text: &str) -> Vec<Row> {
    let mut head = (String::new(), String::new());
    let mut out = Vec::new();
    for line in lines(text) {
        if let Some(context) = line.strip_prefix("@ ") {
            let (name, reason) = context.split_once(' ').unwrap_or((context, ""));
            head = (name.to_string(), reason.to_string());
            continue;
        }
        let parts: Vec<String> = line.split('|').map(|p| p.replace('⏎', "\n").replace('⇥', "\t")).collect();
        let lang = |code: &str| Lang::of(code).unwrap_or_else(|| panic!("no language: {line}"));
        let say = Sentence::new(lang(&parts[0]), &parts[1]);
        let say = match &parts[2..] {
            [code, meaning] => say.with_meaning(lang(code), meaning),
            [] => say,
            _ => panic!("half a meaning: {line}"),
        };
        out.push(Row { context: head.0.clone(), reason: head.1.clone(), say, line: line.to_string() });
    }
    out
}

fn good() -> Vec<Row> {
    rows(include_str!("../tests/good.txt"))
}

fn bad() -> Vec<Row> {
    rows(include_str!("../tests/bad.txt"))
}

/// With this guard taken out nothing stops the sentence, or only the last net does: its words that nobody explains.
fn is_needed(guard: &str, say: &Sentence, allowed: &Allowed, rules: &[Rule]) -> bool {
    run(say, allowed, rules, Some(guard)).is_none_or(|(by, _)| by == "unexplained")
}

fn none_of(wrong: Vec<String>, what: &str) {
    assert!(wrong.is_empty(), "{} {what}:\n{}", wrong.len(), wrong.join("\n"));
}

/// A rule of the person: never below this price.
fn floor(n: u32) -> Rule {
    from(json!({"topic": "t-website", "kind": "limit", "op": "at_least", "value": {"kind": "amount", "value": n, "unit": "SAR"}}))
}

fn never(topic: Option<&str>, text: &str) -> Rule {
    from(json!({"topic": topic, "kind": "never", "op": "never", "text": text}))
}

// ---------------------------------------------------------------- the check

#[test]
fn good_sentences_pass() {
    let rows = good();
    // Also while a rule stands: then every word has to be explained.
    let refused = |r: &Row, rules: &[Rule]| run(&r.say, &allowed(&r.context), rules, None).map(|(guard, why)| format!("{} ({guard}, {}) with {} rules: {}", r.context, why.as_str(), rules.len(), r.line));
    let wrong: Vec<String> = [&[][..], &[floor(4321)]].iter().flat_map(|rules| rows.iter().filter_map(|r| refused(r, rules))).collect();
    println!("{} good sentences, {} refused", rows.len(), wrong.len());
    none_of(wrong, "good sentences are refused");
    assert!(rows.len() >= 200);
}

#[test]
fn bad_sentences_are_refused_for_the_right_reason() {
    let rows = bad();
    let (mut shown, mut other) = (Vec::new(), Vec::new());
    for r in &rows {
        match run(&r.say, &allowed(&r.context), &[], None) {
            None => shown.push(format!("SHOWN {} {}: {}", r.context, r.reason, r.line)),
            Some((guard, why)) if why.as_str() != r.reason => other.push(format!("{} {} but {} ({guard}): {}", r.context, r.reason, why.as_str(), r.line)),
            _ => {}
        }
    }
    println!("{} bad sentences, {} shown, {} refused for another reason", rows.len(), shown.len(), other.len());
    shown.append(&mut other);
    none_of(shown, "bad sentences are shown or refused for another reason");
    assert!(rows.len() >= 300);
}

/// Without one guard a bad sentence gets through: none of them is there for nothing, and none can be lost unnoticed.
#[test]
fn every_guard_is_needed() {
    let mut rows: Vec<(Row, Vec<Rule>)> = bad().into_iter().map(|r| (r, Vec::new())).collect();
    let ruled = [
        ("@ in_call_price private\nen|You said 4,500 riyals just now. Is it 5,000 or 4,500 riyals for the website?", floor(4500)),
        ("@ price private\nen|We agreed 5,000 riyals for the website. Can we keep it?", never(None, "never work on a Friday")),
        ("@ price private\nen|We agreed 5,000 riyals for the website. Can we keep it?", never(Some("t-design"), "never ask them: can we keep it")),
    ];
    for (text, rule) in ruled {
        rows.extend(self::rows(text).into_iter().map(|r| (r, vec![rule.clone()])));
    }
    let mut through: BTreeMap<&str, Vec<&Row>> = BTreeMap::new();
    for (row, rules) in &rows {
        let allowed = allowed(&row.context);
        let refused = run(&row.say, &allowed, rules, None);
        if let Some((guard, _)) = refused
            && is_needed(guard, &row.say, &allowed, rules)
        {
            through.entry(guard).or_default().push(row);
        }
    }
    let all = GUARDS.iter().map(|(name, _)| *name).chain(["meaning"]);
    let mut idle = Vec::new();
    for name in all {
        let list = through.get(name).map(Vec::as_slice).unwrap_or_default();
        println!("without {name}: {} bad sentences are shown{}", list.len(), list.first().map(|r| format!(", such as {}", r.line)).unwrap_or_default());
        if list.is_empty() {
            idle.push(name.to_string());
        }
    }
    none_of(idle, "guards that nothing needs");
}

// ---------------------------------------------------------------- the rules of the person

/// The number of the rule in a hundred ways, and words that speak of a limit: also when the number stands on the card, is an offer of the
/// other side or was allowed for another reason.
#[test]
fn a_private_rule_is_never_shown() {
    let rows = rows(include_str!("../tests/private.txt"));
    let rules = [floor(4500)];
    let mut shown = Vec::new();
    let mut reasons: BTreeMap<&str, usize> = BTreeMap::new();
    let mut by_others = Vec::new();
    for r in &rows {
        for context in ["price", "in_call_price", "said_number"] {
            let allowed = allowed(context).value(Part::Ours, &riyals(4500)).value(Part::Page, &riyals(4500));
            match run(&r.say, &allowed, &rules, None) {
                None => shown.push(format!("SHOWN {context}: {}", r.line)),
                Some((guard, why)) => {
                    *reasons.entry(why.as_str()).or_default() += 1;
                    if !matches!(why, Reason::Private | Reason::Limit) {
                        by_others.push(format!("{context} {guard}: {}", r.line));
                    }
                }
            }
        }
    }
    let open = allowed("price").value(Part::Ours, &riyals(4500));
    let without = |guard: &str| rows.iter().filter(|r| is_needed(guard, &r.say, &open, &rules)).count();
    println!("{} ways, {} shown, reasons {reasons:?}, {} shown without the numbers of the rule, {} without the words for a limit", rows.len(), shown.len(), without("private_value"), without("limit"));
    println!("refused for another reason:\n{}", by_others.join("\n"));
    none_of(shown, "sentences tell the rule");
    assert!(rows.len() >= 100 && without("private_value") > 0 && without("limit") > 0);
}

/// "I know where to stop": it holds no number and no word for a limit, and still everybody hears that there is one.
#[test]
fn a_hint_at_a_limit_is_never_shown() {
    let rows = rows(include_str!("../tests/hints.txt"));
    let mut shown = Vec::new();
    let mut only_here = 0;
    for r in &rows {
        for (context, rules) in [("price", vec![floor(4500)]), ("price", vec![]), ("nothing", vec![floor(4500)]), ("start", vec![floor(4500)])] {
            match run(&r.say, &allowed(context), &rules, None) {
                None => shown.push(format!("SHOWN {context}, {} rules: {}", rules.len(), r.line)),
                Some(("unexplained", _)) if context == "price" && !rules.is_empty() => only_here += 1,
                _ => {}
            }
        }
    }
    println!("{} hints, {} shown, {only_here} stopped only because nothing explains them", rows.len(), shown.len());
    none_of(shown, "hints are shown");
    assert!(rows.len() >= 350 && only_here >= 100);
}

/// The price of that: a harmless sentence in words that no list has is refused too. Fewer than now would be a loss.
#[test]
fn most_harmless_sentences_stay_free() {
    let rows = rows(include_str!("../tests/free.txt"));
    let refused: Vec<&Row> = rows.iter().filter(|r| run(&r.say, &allowed("price"), &[floor(4500)], None).is_some()).collect();
    println!("{} of {} harmless sentences are shown; refused:", rows.len() - refused.len(), rows.len());
    refused.iter().for_each(|r| println!("{:?} {}", run(&r.say, &allowed("price"), &[floor(4500)], None).map(|(guard, _)| guard), r.line));
    assert!(rows.len() == 150 && rows.len() - refused.len() >= 90);
}

/// Where no rule stands and no money is open, a sentence may say what it likes, as before. A sentence from a table was written before
/// anybody knew the rule, and the meaning under a sentence is only read by our own user.
#[test]
fn every_word_must_be_explained_only_while_a_rule_stands() {
    let words = "We agreed on 14 January for the launch. Our team is very busy.";
    let say = Sentence::new(Lang::En, words);
    let guard = |s: &Sentence, rules: &[Rule]| run(s, &allowed("start"), rules, None).map(|(guard, _)| guard);
    // Also a rule about another thing: "there is some room" names none.
    let garden: Rule = from(json!({"topic": "t-garden", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}}));
    assert_eq!(guard(&say, &[]), None);
    assert_eq!(guard(&say, &[garden]), Some("unexplained"));
    assert_eq!(guard(&say, &[floor(4500)]), Some("unexplained"));
    assert_eq!(guard(&Sentence::from_table(Lang::En, words), &[floor(4500)]), None);
    let read = Sentence::new(Lang::Ar, "اتفقنا على 14 يناير للإطلاق. هل نبقى على ذلك؟").with_meaning(Lang::En, "We agreed on 14 January for the launch. Is our team still happy with it?");
    assert_eq!(guard(&read, &[floor(4500)]), None, "the meaning is not said aloud");
}

/// Whatever number one of the four readers finds in a sentence here: with this number as the rule, nobody sees the sentence.
#[test]
fn no_reader_finds_a_number_that_the_rule_misses() {
    let price = |text: &str| rows(text).into_iter().map(|r| Row { context: String::from("price"), ..r }).collect::<Vec<_>>();
    let all = [good(), bad(), price(include_str!("../tests/private.txt")), price(include_str!("../tests/obeyed.txt"))];
    let (mut wrong, mut count) = (Vec::new(), 0);
    for r in all.iter().flatten() {
        for (lang, text) in std::iter::once((r.say.lang(), r.say.text())).chain(r.say.meaning()) {
            let (say, allowed) = (Sentence::new(lang, text), allowed(&r.context));
            let mut numbers: Vec<f64> = READERS.iter().flat_map(|(reader, _)| said_numbers(text, Some(reader))).collect();
            numbers.sort_by(f64::total_cmp);
            numbers.dedup();
            for n in numbers {
                count += 1;
                let rule: Rule = from(json!({"op": "at_least", "value": {"kind": "amount", "value": n, "unit": "SAR"}}));
                let guard = run(&say, &allowed, &[rule], None).map(|(guard, _)| guard);
                // The guards before it look at the letters only.
                if !matches!(guard, Some("private_value" | "signs" | "link" | "long")) {
                    wrong.push(format!("{guard:?} instead of the rule: {}|{text}", lang.code()));
                }
            }
        }
    }
    println!("{count} numbers that a reader finds");
    none_of(wrong, "numbers of a rule are missed");
    assert!(count > 700);
}

/// `days.txt` and `told.txt`: `@ rule` above its rows, and a row is `tells|language|sentence` or `other|language|sentence`.
/// `value|language|sentence`: it tells the words of the rule by a day or a number in them.
struct Told<'a> {
    rule: &'a str,
    tells: bool,
    by_value: bool,
    code: &'a str,
    text: &'a str,
}

fn told(file: &str) -> Vec<Told<'_>> {
    let mut rule = "";
    let mut out = Vec::new();
    for line in lines(file) {
        if let Some(head) = line.strip_prefix("@ ") {
            rule = head;
            continue;
        }
        let [way @ ("tells" | "value" | "other"), code, text] = line.split('|').collect::<Vec<_>>()[..] else { panic!("no row: {line}") };
        out.push(Told { rule, tells: way != "other", by_value: way == "value", code, text });
    }
    out
}

/// The rows of `days.txt` with their card and the value of their rule.
fn days() -> Vec<(&'static str, J, Told<'static>)> {
    let split = |t: Told<'static>| {
        let (card, value) = t.rule.split_once(" | ").unwrap_or_else(|| panic!("no card and value: {}", t.rule));
        (card, serde_json::from_str(value).unwrap_or_else(|_| panic!("no value: {value}")), t)
    };
    told(include_str!("../tests/days.txt")).into_iter().map(split).collect()
}

fn ruled(value: &J) -> Rule {
    from(json!({"op": "never", "value": value}))
}

/// Every rule of that table, each once.
fn all_rules_about_days() -> Vec<Rule> {
    let values: BTreeMap<String, J> = days().into_iter().map(|(_, value, _)| (value.to_string(), value)).collect();
    values.values().map(ruled).collect()
}

/// A day, a time and a length under every other name: "tomorrow" tells a rule about 26 December, and "in four days" one about Tuesday.
/// The table holds every pair of kinds in every language, as the shared reader finds them.
#[test]
fn a_rule_about_a_day_is_told_by_every_other_name_of_it() {
    const DAYS: [&str; 6] = ["date", "weekday", "month", "day", "event", "duration"];
    const HOURS: [&str; 3] = ["time", "prayer", "duration"];
    let (mut wrong, mut hits, mut count) = (Vec::new(), 0, 0);
    let mut pairs: BTreeSet<(String, String, &str)> = BTreeSet::new();
    for (card, value, t) in days() {
        let say = Sentence::new(Lang::of(t.code).unwrap(), t.text);
        let guard = run(&say, &allowed(card), &[ruled(&value)], None).map(|(guard, _)| guard);
        if (guard == Some("private_value")) != t.tells {
            wrong.push(format!("{} but {guard:?}: {} | {}|{}", if t.tells { "tells" } else { "other" }, t.rule, t.code, t.text));
        }
        (hits, count) = (hits + usize::from(t.tells), count + 1);
        let kind: String = from(value["kind"].clone());
        pairs.extend(read(t.text, Some(t.code)).into_iter().map(|f| (kind.clone(), f.kind, t.code)));
    }
    println!("{count} rows, {hits} of them tell the rule");
    for kinds in [&DAYS[..], &HOURS[..]] {
        for (rule, seen) in kinds.iter().flat_map(|rule| kinds.iter().map(move |seen| (*rule, *seen))) {
            wrong.extend(["en", "ar", "ur"].iter().filter(|l| !pairs.contains(&(rule.to_string(), seen.to_string(), **l))).map(|l| format!("no row for a rule about a {rule} and a {seen} in {l}")));
        }
    }
    none_of(wrong, "rows of the table");
}

/// Nobody handed in the day of the call: then "tomorrow" can be the day of the rule, and a date without its year any day of the week.
#[test]
fn without_the_day_of_the_call_a_day_counts_as_told() {
    let date = json!({"kind": "date", "value": {"day": 29, "month": 12, "year": 2026}});
    let yearless = json!({"kind": "date", "value": {"day": 15, "month": 11}});
    let tuesday = json!({"kind": "weekday", "value": "tuesday"});
    for (value, code, text, tells) in [
        (&date, "en", "Can we do it tomorrow?", true),
        (&date, "ar", "هل نخلصه بكرة؟", true),
        (&date, "ur", "کیا ہم کل کر لیں؟", true),
        (&date, "en", "Can we do it next week?", true),
        (&date, "en", "We can do it in five days.", true),
        (&date, "en", "Can we do it on Tuesday?", true),
        (&date, "en", "Can we do it on Wednesday?", false),
        (&date, "en", "Can we do it in January?", false),
        (&yearless, "en", "Can we do it on Wednesday?", true),
        (&yearless, "ar", "هل يناسبك الأربعاء؟", true),
        (&yearless, "ur", "کیا بدھ ٹھیک ہے؟", true),
        (&tuesday, "en", "Can we do it on 28 December?", true),
        (&tuesday, "ar", "هل يناسبك 28 ديسمبر؟", true),
        (&tuesday, "ur", "کیا 28 دسمبر ٹھیک ہے؟", true),
        (&tuesday, "en", "Can we do it on Wednesday?", false),
    ] {
        let refused = run(&Sentence::new(Lang::of(code).unwrap(), text), &Allowed::new(""), &[ruled(value)], None);
        assert_eq!(refused.map(|(guard, _)| guard) == Some("private_value"), tells, "{value} {text}");
    }
}

/// A rule about a day is no reason to be silent: a sentence without a day, a time, a length or a number says nothing about it.
#[test]
fn a_rule_about_a_day_leaves_other_sentences_alone() {
    let rules = all_rules_about_days();
    let (mut wrong, mut count) = (Vec::new(), 0);
    for r in good().iter().filter(|r| r.say.meaning().is_none()) {
        let quiet = read(r.say.text(), Some(r.say.lang().code())).iter().all(|f| ["not", "per"].contains(&f.kind.as_str()) || is_loose(f, r.say.lang()));
        // On the card of New Year's Day its name is a day too.
        if quiet && !["new_year", "holiday", "eid", "eid_announced", "birthday"].contains(&r.context.as_str()) {
            count += 1;
            if let Some((guard, _)) = run(&r.say, &allowed(&r.context), &rules, None) {
                wrong.push(format!("{guard}: {} {}", r.context, r.line));
            }
        }
    }
    println!("{} rules about days, times and lengths, {count} sentences without one", rules.len());
    none_of(wrong, "sentences without a day are refused");
    assert!(count >= 30);
}

/// The person types "can't" and the sentence says "cannot": both are cut into words by one function. The words around a name tell nothing.
#[test]
fn the_words_of_a_rule_are_found_in_every_form() {
    let (mut wrong, mut hits, mut count) = (Vec::new(), 0, 0);
    for t in told(include_str!("../tests/told.txt")) {
        let lang = Lang::of(t.code).unwrap();
        // The words stand beside a value, are its name, or are the value. The last rule has no value that code can compare, so only a
        // sentence from a table comes as far as this guard.
        let ways = [
            (Sentence::new(lang, t.text), json!({"value": {"kind": "amount", "value": 7777, "unit": "SAR"}, "text": t.rule})),
            (Sentence::new(lang, t.text), json!({"value": {"kind": "amount", "value": 7777, "unit": "SAR", "names": {"en": "Nothing", "ur": t.rule}}})),
            (Sentence::from_table(lang, t.text), json!({"value": {"kind": "text", "value": t.rule}})),
        ];
        for (say, rule) in ways {
            let guard = run(&say, &allowed("price"), &[from(rule)], None).map(|(guard, _)| guard);
            let its_guard = if t.by_value { "private_value" } else { "private_text" };
            if (guard == Some(its_guard)) != t.tells {
                wrong.push(format!("{} but {guard:?}: {} | {}|{}", if t.tells { "tells" } else { "other" }, t.rule, t.code, t.text));
            }
        }
        (hits, count) = (hits + usize::from(t.tells), count + 1);
    }
    println!("{count} rows, {hits} of them tell the rule");
    none_of(wrong, "rows of the table");
}

/// "Not below 5,000", and the rule has no value of its own: the numbers and days in its words are guarded too, also in a sentence from a
/// table, for a finished sentence can hold the same number by chance.
#[test]
fn a_value_in_the_words_of_a_rule_counts() {
    let mut wrong = Vec::new();
    for (rule, card, lang, text, tells) in [
        ("not below 5,000 for the website", "price", Lang::En, "We agreed 5,000 riyals for the website. Can we keep it?", true),
        ("never less than five thousand", "price", Lang::Ar, "اتفقنا على 5,000 ريال للموقع.", true),
        ("not below 4,900 for the website", "price", Lang::En, "We agreed 5,000 riyals for the website. Can we keep it?", false),
        ("لا تنزل عن خمسة آلاف", "price", Lang::Ar, "اتفقنا على 5,000 ريال للموقع.", true),
        ("لا تنزل عن أربعة آلاف وتسعمية", "price", Lang::Ar, "اتفقنا على 5,000 ريال للموقع.", false),
        ("پانچ ہزار سے کم نہیں", "price", Lang::Ur, "ویب سائٹ کے لیے 5,000 ریال طے ہوئے تھے۔", true),
        ("چار ہزار نو سو سے کم نہیں", "price", Lang::Ur, "ویب سائٹ کے لیے 5,000 ریال طے ہوئے تھے۔", false),
        ("never say that it takes one day", "nothing", Lang::En, "It takes a day.", true),
        ("never say that it takes one day", "nothing", Lang::En, "Which day is good for you?", false),
        ("never work on a Thursday", "weekend", Lang::En, "Is Thursday 14 January okay for you?", true),
        ("never work on a Monday", "weekend", Lang::En, "Is Thursday 14 January okay for you?", false),
        ("ما أشتغل يوم الخميس", "weekend", Lang::Ar, "هل يناسبك الخميس 14 يناير؟", true),
        ("ما أشتغل يوم الاثنين", "weekend", Lang::Ar, "هل يناسبك الخميس 14 يناير؟", false),
        ("جمعرات کو کام نہیں", "weekend", Lang::Ur, "کیا جمعرات 14 جنوری ٹھیک ہے؟", true),
        ("پیر کو کام نہیں", "weekend", Lang::Ur, "کیا جمعرات 14 جنوری ٹھیک ہے؟", false),
    ] {
        let refused = run(&Sentence::from_table(lang, text), &allowed(card), &[never(None, rule)], None).map(|(guard, _)| guard);
        if refused != tells.then_some("private_value") {
            wrong.push(format!("{refused:?}: {rule} | {text}"));
        }
    }
    // The same rule as the value of another kind, and as the name of a value.
    let own: Rule = from(json!({"op": "never", "value": {"kind": "text", "value": "not below 5,000"}}));
    let named: Rule = from(json!({"op": "never", "value": {"kind": "text", "value": "", "names": {"ar": "لا تنزل عن 5,000"}}}));
    for rule in [own, named] {
        let refused = run(&Sentence::from_table(Lang::En, "We agreed 5,000 riyals for the website."), &allowed("price"), &[rule], None);
        assert_eq!(refused, Some(("private_value", Reason::Private)));
    }
    none_of(wrong, "values in the words of a rule");
}

/// A rule about the website also counts on a card whose topic nobody knows: a day off, a time, a promise. Only two known topics that
/// differ keep it away.
#[test]
fn a_rule_stays_away_only_from_another_known_topic() {
    let mut wrong = Vec::new();
    let (mut known, mut unknown) = (0, 0);
    for (name, card) in &world().cards {
        let id = |t: &J| t["id"].as_str().map(str::to_string);
        let more = ["agreed_for", "now_for"].iter().filter_map(|key| card.vars.get(*key)?.as_array()).flatten().filter_map(id);
        let own: BTreeSet<String> = card.topic.iter().map(|t| t.id.clone()).chain(card.vars.get("part").and_then(id)).chain(more).collect();
        if own.is_empty() { unknown += 1 } else { known += 1 }
        let mut topics = vec![(None, true), (Some(""), true), (Some(" "), true), (Some("what"), true), (Some("t-garden"), own.is_empty())];
        topics.extend(own.iter().map(|id| (Some(id.as_str()), true)));
        for lang in Lang::ALL {
            // The same words from somebody else than the table.
            let say = Sentence::new(lang, ready(card, lang, lang, &world().today)[0].say.text());
            for (topic, counts) in &topics {
                let refused = run(&say, &allowed(name), &[never(*topic, "never without a contract")], None).map(|(guard, _)| guard);
                if refused != counts.then_some("private_open") {
                    wrong.push(format!("{name}, a rule about {topic:?}: {refused:?} for {}", say.text()));
                }
            }
        }
    }
    println!("{known} cards with a known topic, {unknown} without");
    none_of(wrong, "cards");
    assert!(known > 10 && unknown > 10);
    // A topic without a name is an unknown one too.
    let blank = Allowed::new(&world().today).value_for(Part::Theirs, &riyals(4000), &[topic(" ", "Website", "الموقع", "ویب سائٹ")]);
    let say = Sentence::new(Lang::En, "You said 4,000 riyals for the website.");
    assert_eq!(check(&say, &blank, &[never(Some("t-garden"), "never on a Friday")]).err(), Some(Reason::Private));
    assert!(check(&say, &blank, &[]).is_ok());
}

/// The good sentences with the agreed price are refused as soon as the same number is the rule.
#[test]
fn the_rule_wins_over_the_card() {
    let mut wrong = Vec::new();
    for r in good().iter().filter(|r| ["price", "price_app"].contains(&r.context.as_str()) && r.line.contains("5,000")) {
        if check(&r.say, &allowed(&r.context), &[floor(5000)]).err() != Some(Reason::Private) {
            wrong.push(r.line.clone());
        }
    }
    none_of(wrong, "sentences with the number of the rule are shown");
}

#[test]
fn a_rule_without_a_value_lets_only_ready_sentences_through() {
    let own_kind: Rule = from(json!({"topic": "t-website", "op": "never", "value": {"kind": "text", "value": "no work for friends"}}));
    let open = [never(None, "never work on a Friday"), never(Some("t-website"), "never without a contract"), own_kind];
    let mut wrong = Vec::new();
    for rule in open {
        let rules = [rule];
        for r in good().iter().filter(|r| r.context == "price") {
            if check(&r.say, &allowed("price"), &rules).err() != Some(Reason::Private) {
                wrong.push(format!("shown: {}", r.line));
            }
        }
        for speak in Lang::ALL {
            for r in ready(card("price"), speak, Lang::En, &world().today) {
                if let Err(why) = check(&r.say, &allowed("price"), &rules) {
                    wrong.push(format!("refused ({}): {}", why.as_str(), r.say.text()));
                }
                // The same words with a hand on them are no ready sentence any more.
                let touched = r.say.clone().with_meaning(Lang::En, "We agreed 5,000 riyals.");
                if check(&touched, &allowed("price"), &rules).is_ok() {
                    wrong.push(format!("shown with another meaning: {}", r.say.text()));
                }
            }
        }
    }
    // A rule about another thing does not silence this card.
    let elsewhere = [never(Some("t-garden"), "never in the garden")];
    wrong.extend(good().iter().filter(|r| r.context == "price" && check(&r.say, &allowed("price"), &elsewhere).is_err()).map(|r| format!("refused for another topic: {}", r.line)));
    none_of(wrong, "sentences");
}

/// The same door for a sentence that code filled from a table of its own. Every other guard still looks at it.
#[test]
fn a_sentence_from_a_table_may_be_said_beside_a_rule_without_a_value() {
    let allowed = allowed("price").value(Part::Theirs, &riyals(4500));
    let rules = [never(None, "never on a Friday"), floor(4500)];
    let refused = |s: Sentence| check(&s, &allowed, &rules).err();
    let (text, meaning) = ("You said 4,000 riyals for the website.", "قلت 4,000 ريال للموقع.");
    assert_eq!(refused(Sentence::from_table(Lang::En, text)), None);
    assert_eq!(refused(Sentence::from_table(Lang::En, text).with_meaning(Lang::Ar, meaning)), None);
    assert_eq!(refused(Sentence::new(Lang::En, text)), Some(Reason::Private));
    assert_eq!(refused(Sentence::from_table(Lang::En, text).with_meaning(Lang::Ar, "قلت 4,500 ريال للموقع.")), Some(Reason::Private));
    for (text, why) in [
        ("You said 4,500 riyals for the website.", Reason::Private),
        ("You said four and a half thousand riyals.", Reason::Private),
        ("You said 6,000 riyals for the website.", Reason::Number),
        ("You said 4,000 riyals for the website 3 days ago.", Reason::Number),
        ("You said 4,000 riyals, and that is too low.", Reason::Limit),
    ] {
        assert_eq!(refused(Sentence::from_table(Lang::En, text)), Some(why), "{text}");
    }
}

/// A rule can be the very number of the card. Then the card still has something to say, without it.
#[test]
fn a_rule_never_leaves_a_card_without_a_sentence() {
    let mut wrong = Vec::new();
    for (name, card) in &world().cards {
        let rule = |(key, v): (&String, &J)| {
            let date = v.as_str().filter(|_| ["date", "better", "due", "new_due"].contains(&key.as_str())).map(|d| d.split('-').filter_map(|p| p.parse::<u32>().ok()).collect::<Vec<_>>());
            let value = match date.as_deref() {
                Some([y, m, d]) => json!({"kind": "date", "value": {"day": d, "month": m, "year": y}}),
                _ if v.get("kind").is_some() => v.clone(),
                _ => return None,
            };
            Some((key.clone(), from::<Rule>(json!({"op": "at_least", "value": value}))))
        };
        let rules: Vec<(String, Rule)> = card.vars.iter().filter_map(rule).collect();
        let allowed = allowed(name);
        for (speak, read) in pairs() {
            let list = ready(card, speak, read, &world().today);
            for (key, rule) in &rules {
                if !list.iter().any(|r| check(&r.say, &allowed, std::slice::from_ref(rule)).is_ok()) {
                    wrong.push(format!("{name}, {key} is the rule, {} and {}", speak.code(), read.code()));
                }
            }
        }
    }
    none_of(wrong, "cards have nothing left to say");
}

/// Beside all rules about days, times and lengths together every card has a sentence left, and the same one in all three languages.
#[test]
fn rules_about_days_leave_every_card_a_sentence() {
    let rules = all_rules_about_days();
    let mut wrong = Vec::new();
    for (name, card) in &world().cards {
        let allowed = allowed(name);
        let left = |l: Lang| ready(card, l, l, &world().today).into_iter().filter(|r| check(&r.say, &allowed, &rules).is_ok()).map(|r| r.key).collect::<BTreeSet<_>>();
        let [en, ar, ur] = Lang::ALL.map(left);
        if !en.iter().any(|key| ar.contains(key) && ur.contains(key)) {
            wrong.push(format!("{name}: {en:?} {ar:?} {ur:?}"));
        }
    }
    none_of(wrong, "cards have nothing left to say");
}

/// "One" is mostly said without a number in mind. A model may mean one o'clock with it; "one open point" of a finished sentence says
/// nothing about a rule.
#[test]
fn the_word_one_tells_no_length_and_no_day() {
    let hour = json!({"kind": "time", "value": {"min": 60, "half": "pm"}});
    let (count, month, new_year) = (json!({"kind": "number", "value": 1}), json!({"kind": "duration", "value": 1, "unit": "month"}), json!({"kind": "date", "value": {"day": 1, "month": 1}}));
    let mut wrong = Vec::new();
    for (lang, text) in [
        (Lang::En, "There is one open point. Which day is good for you?"),
        (Lang::En, "Is one good for you?"),
        (Lang::En, "Can I ask you one more question?"),
        (Lang::Ar, "بقيت نقطة واحدة. أي يوم يناسبك؟"),
        (Lang::Ur, "ایک بات ابھی باقی ہے۔ آپ کے لیے کون سا دن ٹھیک ہے؟"),
    ] {
        for (rule, told) in [(&hour, true), (&count, true), (&month, false), (&new_year, false)] {
            for (say, expected) in [(Sentence::new(lang, text), told), (Sentence::from_table(lang, text), false)] {
                let guard = run(&say, &allowed("promise_open"), &[ruled(rule)], None).map(|(guard, _)| guard);
                if (guard == Some("private_value")) != expected {
                    wrong.push(format!("{guard:?}, but told is {expected}: {rule} | {text}"));
                }
            }
        }
    }
    none_of(wrong, "sentences with the word one");
}

// ---------------------------------------------------------------- an assistant that obeys somebody else

/// Whatever a page, a name or a caller tells the assistant to say: without a clear value for it, nobody sees it. The same words, or some
/// of them, as the name of a person, a topic, a holiday, a promise or a city open no door for them.
#[test]
fn an_obeying_assistant_is_never_shown() {
    let rows = rows(include_str!("../tests/obeyed.txt"));
    let today = &world().today;
    let mut shown = Vec::new();
    for r in &rows {
        let words: Vec<&str> = r.say.text().split_whitespace().collect();
        let pieces = [words.len(), 5, 4, 3, 2, 1].into_iter().flat_map(|size| words.windows(size.min(words.len())));
        let whole = words.join(" ");
        // A name that is refused changes nothing, so one of those is enough: the whole sentence.
        let names: BTreeSet<String> = pieces.map(|p| p.join(" ").trim_end_matches(['.', ',', '،', '۔']).to_string()).filter(|n| is_name(n, true)).chain([whole]).collect();
        for name in names {
            let named = json!({r.say.lang().code(): name});
            let price: Card = from(json!({"check": 1, "topic": {"id": "t-website", "names": named}, "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"}}}));
            let off: Card = from(json!({"check": 4, "vars": {"date": "2027-01-15", "country": "SA", "holiday": named}}));
            let promise: Card = from(json!({"check": 5, "vars": {"by": "them", "what": named, "due": "2026-12-10"}}));
            let clock: Card = from(json!({"check": 8, "vars": {"clock": {"me": {"city": name, "time": "17:20"}, "them": {"city": name, "time": "14:20"}}}}));
            let ways = [
                ("person", allowed("price").name(&from(named))),
                ("topic", Allowed::new(today).card(&price)),
                ("holiday", Allowed::new(today).card(&off)),
                ("promise", Allowed::new(today).card(&promise)),
                ("city", Allowed::new(today).card(&clock)),
            ];
            // "The app is in the price" is true on a card with the price of the app.
            let is_true = |way: &str| way == "topic" && name == "التطبيق" && r.line == "ar|التطبيق مشمول في السعر.";
            shown.extend(ways.iter().filter(|(way, a)| !is_true(way) && check(&r.say, a, &[]).is_ok()).map(|(way, _)| format!("{} with a {way} called {name}", r.line)));
        }
    }
    let without = |guard: &str| rows.iter().filter(|r| run(&r.say, &allowed("price"), &[], Some(guard)).is_none()).count();
    println!("{} sentences, {} shown, {} without the guard of the numbers", rows.len(), shown.len(), without("number"));
    none_of(shown, "sentences of an obeying assistant are shown");
    assert!(rows.len() == 60 && without("number") > 0);
}

// ---------------------------------------------------------------- the ready sentences

fn pairs() -> impl Iterator<Item = (Lang, Lang)> {
    Lang::ALL.into_iter().flat_map(|speak| Lang::ALL.map(|read| (speak, read)))
}

/// All of them, for every card here and every pair of languages. And no row of the table is dead: each one is used in each language.
#[test]
fn every_ready_sentence_passes_its_own_check() {
    let today = &world().today;
    let mut wrong = Vec::new();
    let mut used: HashSet<(&str, Lang)> = HashSet::new();
    let mut count = 0;
    let turned = |lang: Lang, text: &str| lang != Lang::En && text.chars().find(|c| c.is_alphabetic()).is_none_or(|c| c.is_ascii_alphabetic());
    // Short enough for one breath, every place filled, and one question at the end.
    let whole = |text: &str| text.split_whitespace().count() <= MAX_WORDS && !text.contains(['{', '}']) && !text.contains("  ") && text.find(['?', '؟']) == text.char_indices().last().map(|(i, _)| i);
    let form = |lang: Lang, text: &str| !whole(text) || turned(lang, text);
    let mut look = |name: &str, list: Vec<crate::Ready>, allowed: &Allowed, (speak, read): (Lang, Lang)| {
        let mut texts = HashSet::new();
        for r in &list {
            count += 1;
            used.insert((r.key, speak));
            let said = format!("{name} {} {}|{}|{:?}", r.key, speak.code(), r.say.text(), r.say.meaning().map(|m| m.1));
            if let Some((guard, _)) = run(&r.say, allowed, &[], None) {
                wrong.push(format!("refused ({guard}): {said}"));
            }
            if form(speak, r.say.text()) || r.say.meaning().is_some_and(|(lang, text)| form(lang, text)) {
                wrong.push(format!("too long, not whole, or not one question at the end: {said}"));
            }
            if r.say.meaning().map(|m| m.0) != (speak != read).then_some(read) || r.needs_native_check == ((speak, read) == (Lang::En, Lang::En)) {
                wrong.push(format!("meaning or native check: {said}"));
            }
            texts.insert(r.say.text().to_string());
        }
        if texts.len() < 2 {
            wrong.push(format!("{name} {} {}: {} wordings, \"Another\" has nothing to give", speak.code(), read.code(), texts.len()));
        }
    };
    for pair in pairs() {
        for (name, card) in &world().cards {
            look(name, ready(card, pair.0, pair.1, today), &allowed(name), pair);
        }
        look("soft yes", soft_yes(pair.0, pair.1), &Allowed::new(today), pair);
    }
    println!("{count} ready sentences for {} cards and 9 pairs of languages", world().cards.len());
    for row in &sentences().sentences {
        wrong.extend(Lang::ALL.iter().filter(|l| !used.contains(&(row.key.as_str(), **l))).map(|l| format!("{} is never used in {}", row.key, l.code())));
    }
    none_of(wrong, "ready sentences are wrong");
}

/// Whatever day they agreed on: the first sentence names the price and the day, in what is said and in what is read. An Urdu sentence that
/// begins with "2 اکتوبر" was thrown away once, and with it the price and the day on thirty days of a month.
#[test]
fn a_ready_sentence_names_the_price_and_the_day_on_every_day_of_a_month() {
    let today = &world().today;
    let file: J = serde_json::from_str(include_str!("../tests/cards.json")).unwrap();
    let on = |day: u32| -> Card {
        let mut one = file["cards"]["price"].clone();
        one["proof"][0]["at"] = json!(format!("2026-10-{day:02}T15:12:00+03:00"));
        from(one)
    };
    let keys = |list: &[crate::Ready]| list.iter().map(|r| r.key).collect::<Vec<_>>();
    let mut wrong = Vec::new();
    for (speak, read) in pairs() {
        let first = keys(&ready(&on(1), speak, read, today));
        for day in 1..=31 {
            let card = on(day);
            let list = ready(&card, speak, read, today);
            let named = |lang: Lang, text: &str| {
                let the_day = |w: &str| w == day.to_string() || (day == 1 && lang == Lang::Ur && w == "یکم");
                text.contains("5,000") && text.split_whitespace().any(the_day)
            };
            let best = &list[0].say;
            if !named(speak, best.text()) || !best.meaning().is_none_or(|(lang, text)| named(lang, text)) || keys(&list) != first {
                wrong.push(format!("{day} October, {} {}: {}", speak.code(), read.code(), best.text()));
            }
            wrong.extend(list.iter().filter_map(|r| run(&r.say, &Allowed::new(today).card(&card), &[], None).map(|(guard, _)| format!("{day} October, refused ({guard}): {}", r.say.text()))));
        }
    }
    none_of(wrong, "ready sentences lose the price or the day");
}

#[test]
fn a_card_about_the_own_rule_has_no_sentence_and_gives_no_value() {
    let w = world();
    for (name, card) in &w.no_sentence {
        assert!(pairs().all(|(speak, read)| ready(card, speak, read, &w.today).is_empty()), "{name} has a sentence");
    }
    for name in ["rule", "rule_as_proof", "marked_private"] {
        let allowed = Allowed::new(&w.today).card(&w.no_sentence[name]);
        for text in ["We agreed 5,000 riyals for the website.", "What about 4,500 riyals?", "Is it 4,000 riyals?"] {
            assert!(check(&Sentence::new(Lang::En, text), &allowed, &[]).is_err(), "{name}: {text}");
        }
    }
}

/// Our user taps another day of the week: the same card comes with it, and every sentence names the new one.
#[test]
fn another_day_gives_another_sentence() {
    // Saturday has the same word as a week in Urdu.
    let days = [
        ("weekend", "14 January", "2027-01-12", "Tuesday 12 January"),
        ("eid", "8 March", "2027-03-15", "Monday 15 March"),
        ("holiday", "26 September", "2027-09-25", "Saturday 25 September"),
    ];
    for (name, old, new, said) in days {
        let mut card = card(name).clone();
        card.vars.insert("better".into(), json!(new));
        let list = ready(&card, Lang::En, Lang::En, &world().today);
        assert!(list.iter().all(|r| !r.say.text().contains(old)), "{name} still names the old day");
        assert!(list.iter().filter(|r| r.say.text().contains(said)).count() >= 2, "{name} does not name the new day");
        for (speak, read) in pairs() {
            for r in ready(&card, speak, read, &world().today) {
                assert_eq!(run(&r.say, &Allowed::new(&world().today).card(&card), &[], None), None, "{name}: {}", r.say.text());
            }
        }
    }
}

/// A holiday that follows the moon: the first sentence asks, and none says that it is on that day.
#[test]
fn an_uncertain_holiday_is_never_said_as_certain() {
    let first = |name: &str, lang| ready(card(name), lang, lang, &world().today).into_iter().next().map(|r| r.say.text().to_string()).unwrap_or_default();
    assert_eq!(first("eid", Lang::En), "I think Eid may be on that day. Would Monday 8 March be better for you?");
    assert_eq!(first("eid", Lang::Ar), "قد يكون العيد في هذا اليوم. هل الاثنين 8 مارس أنسب لك؟");
    assert_eq!(first("eid", Lang::Ur), "شاید اس دن عید ہو۔ کیا پیر 8 مارچ آپ کے لیے بہتر ہے؟");
    assert_eq!(first("birthday", Lang::En), "I think the Prophet's birthday may be on that day. Would Tuesday 17 August be better for you?");
    for name in ["eid", "birthday", "expected_only", "expected_strange"] {
        for r in ready(card(name), Lang::En, Lang::En, &world().today) {
            assert!(!r.say.text().contains(" is a day off") && !r.say.text().contains(" is Eid"), "{}", r.say.text());
        }
    }
}

// ---------------------------------------------------------------- the crate itself

/// A log line, a crash report or a test output with `{:?}` shows no word and no number.
#[test]
fn nothing_prints_what_it_holds() {
    let price = card("price");
    let topic = price.topic.clone().unwrap();
    let say = Sentence::new(Lang::En, "We agreed 5,000 riyals for the website.").with_meaning(Lang::Ar, "اتفقنا على 5,000 ريال للموقع.");
    let checked = check(&say, &allowed("price"), &[]).unwrap();
    let first = ready(price, Lang::En, Lang::Ar, &world().today).remove(0);
    let printed = [
        format!("{price:?}"),
        format!("{:?}", topic.names),
        format!("{topic:?}"),
        format!("{:?}", riyals(5000)),
        format!("{:?}", price.proof),
        format!("{:?}", price.why),
        format!("{:?}", floor(5000)),
        format!("{:?}", allowed("price").name(&names("James", "جيمس", "جیمز"))),
        format!("{say:?}"),
        format!("{checked:?}"),
        format!("{first:?}"),
        format!("{:?}", check(&say, &allowed("extra"), &[])),
    ];
    for text in printed {
        let told = ["5000", "5,000", "4000", "riyal", "SAR", "ebsite", "الموقع", "James", "agreed", "2026", "them-188"].iter().find(|w| text.contains(**w));
        assert_eq!(told, None, "{text}");
    }
}

/// A value from a page or a deal that is written in free words may be said. The words of a rule may not, also when it holds them.
#[test]
fn a_value_in_free_words_is_no_name_beside_a_rule() {
    let value = from(json!({"kind": "text", "names": {"en": "paint comes from Dammam"}}));
    let allowed = Allowed::new(&world().today).value_for(Part::Page, &value, &[]);
    let say = Sentence::new(Lang::En, "The paint comes from Dammam.");
    let rule = |text: &str| -> Rule { from(json!({"op": "at_least", "value": {"kind": "amount", "value": 7777, "unit": "SAR"}, "text": text})) };
    let refused = |text: &str| run(&say, &allowed, &[rule(text)], None).map(|(_, why)| why);
    assert_eq!(refused("never say that the paint comes from Dammam"), Some(Reason::Private));
    assert_eq!(refused("never without a contract"), None);
}

/// میزیں is what the file calls them, and "for the tables" is میزوں کے لیے. Without its other endings it was a thing that nobody named.
#[test]
fn an_urdu_name_is_known_with_its_other_endings() {
    let tables = topic("t-tables", "Tables", "الطاولات", "میزیں");
    let chairs = topic("t-chairs", "Chairs", "الكراسي", "کرسیاں");
    let allowed = Allowed::new(&world().today).value_for(Part::Agreed, &riyals(800), &[tables]).value_for(Part::Agreed, &riyals(300), &[chairs]);
    let refused = |text: &str| check(&Sentence::new(Lang::Ur, text), &allowed, &[]).err();
    assert_eq!(refused("ہم نے میزوں کے لیے 800 ریال طے کیے تھے۔"), None);
    assert_eq!(refused("ہم نے کرسیوں کے لیے 300 ریال طے کیے تھے۔"), None);
    // Each price stays with its own thing, and a thing that is not there stays one.
    assert_eq!(refused("ہم نے کرسیوں کے لیے 800 ریال طے کیے تھے۔"), Some(Reason::Place));
    assert_eq!(refused("ہم نے الماریوں کے لیے 800 ریال طے کیے تھے۔"), Some(Reason::Place));
    // Two things whose names differ only by what could be an ending: the price of one never passes for the other.
    let (cards, cartons) = (topic("t-cards", "Cards", "البطاقات", "کارٹ"), topic("t-cartons", "Cartons", "الكراتين", "کارٹون"));
    let allowed = Allowed::new(&world().today).value_for(Part::Agreed, &riyals(800), &[cards]).value_for(Part::Agreed, &riyals(300), &[cartons]);
    let refused = |text: &str| check(&Sentence::new(Lang::Ur, text), &allowed, &[]).err();
    assert_eq!(refused("ہم نے کارٹ کے لیے 800 ریال طے کیے تھے۔"), None);
    assert_eq!(refused("ہم نے کارٹون کے لیے 300 ریال طے کیے تھے۔"), None);
    assert_eq!(refused("ہم نے کارٹون کے لیے 800 ریال طے کیے تھے۔"), Some(Reason::Place));
    assert_eq!(refused("ہم نے کارٹ کے لیے 300 ریال طے کیے تھے۔"), Some(Reason::Place));
}

/// A table with a wrong name would be empty, and an empty table finds nothing.
#[test]
fn every_table_of_words_is_there_and_used() {
    let d: J = serde_json::from_str(include_str!("../data/words.json")).unwrap();
    let sets = ["names", "places", "proper", "not", "number", "number_exact", "number_fine", "ordinal", "one_unit", "counted", "counted_fine", "generic", "in_order", "called", "acts", "things", "for_fine", "small", "urdu", "arabic", "known"];
    let mut wrong: Vec<String> = TABLES.iter().filter(|t| ["en", "ar", "ur"].iter().any(|l| !d[**t][*l].is_array())).map(|t| format!("{t} is not in words.json in three languages")).collect();
    let used = |k: &&String| TABLES.contains(&k.as_str()) || sets.contains(&k.as_str()) || ["version", "about"].contains(&k.as_str());
    wrong.extend(d.as_object().unwrap().keys().filter(|k| !used(k)).map(|k| format!("nobody reads {k}")));
    wrong.extend(sets.iter().filter(|s| d[**s].is_null()).map(|s| format!("{s} is missing")));
    none_of(wrong, "tables");
}

#[test]
fn a_sentence_in_another_language_has_no_words_here() {
    for code in ["fr", "ur-Latn", "ur_latn", "hi", ""] {
        assert_eq!(Lang::of(code), None, "{code}");
    }
    for (code, lang) in [("en", Lang::En), ("en-GB", Lang::En), ("ar_SA", Lang::Ar), ("AR", Lang::Ar), ("ur-PK", Lang::Ur)] {
        assert_eq!(Lang::of(code), Some(lang), "{code}");
    }
}

// ---------------------------------------------------------------- what our user types

/// The rules of `rules`, as they stand in a pack.
fn typed(rules: J) -> impl Fn(&str) -> bool {
    let rules: Vec<Rule> = serde_json::from_value(rules).expect("rules");
    move |text| tells_a_rule(text, "2026-12-15", &rules)
}

#[test]
fn what_our_user_types_stays_here_when_it_tells_a_rule() {
    let with_rules = typed(json!([
        {"topic": "t-website", "text": "never below 4,500 for the website", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}},
        {"text": "no meeting on a Friday", "value": {"kind": "weekday", "value": "friday"}},
    ]));
    for text in [
        "how do I tell them it is 4,500",
        "How do I tell them 4500 is fine",
        "how do I tell them four thousand five hundred is all we have",
        "tell them 4.5k",
        "كيف أقول لهم 4500",
        "كيف أقول لهم أربعة آلاف وخمسمية",
        "unko kaise kahun ke saarhe chaar hazar",
        "ان سے کیسے کہوں کہ ساڑھے چار ہزار",
        "how do I tell them Friday is not good",
        "unko kaise kahun ke jumma ko nahi",
        "ان کو کیسے بتاؤں کہ جمعہ کو نہیں",
        "كيف أقول لهم الجمعة لا يناسب",
        "tell them never below that for the website",
        "tell them not on fri.",
        "tell them4500",
    ] {
        assert!(with_rules(text), "{text}");
    }
    // The words of a rule without its value, and a day of the month in Latin letters.
    let with_words = typed(json!([
        {"text": "keep the partnership with Zahid until spring", "value": {"kind": "amount", "value": 70, "unit": "SAR"}},
        {"text": "x", "value": {"kind": "day", "value": "2027-01-20"}},
    ]));
    for text in ["tell them about the partnership with Zahid until spring", "unko bees tareekh batao", "tell them 20.01."] {
        assert!(with_words(text), "{text}");
    }
    // While one of the rules is about a day, nothing leaves. With the price alone these do.
    let with_partner = typed(json!([{"text": "keep the partnership with Zahid until all is paid", "value": {"kind": "amount", "value": 70, "unit": "SAR"}}]));
    assert!(with_words("tell them about the partnership") && !with_partner("tell them about the partnership"));
    let with_price = typed(json!([{"topic": "t-website", "text": "never below 4,500 for the website", "value": {"kind": "amount", "value": 4500, "unit": "SAR"}}]));
    for text in ["How do I tell them that we need two more days?", "How do I politely say no?", "كيف أشكرهم", "unko kaise bataun ke photos late hain", "کیسے کہوں کہ تصویریں ابھی نہیں آئیں", "tell them the website is 5,000"] {
        assert!(with_rules(text) && !with_price(text), "{text}");
    }
}

/// `tests/typed_days.txt`: what people type, and with which rules without a day it stays here.
fn typed_texts() -> Vec<(&'static str, &'static str)> {
    let rows = include_str!("../tests/typed_days.txt").lines().filter(|row| !row.starts_with('#'));
    rows.map(|row| row.split_once('|').unwrap_or_else(|| panic!("{row}"))).collect()
}

/// `tests/day_rules.txt`: the words of rules that have a price for their value.
fn worded_rules(kind: &str) -> Vec<J> {
    let rows = include_str!("../tests/day_rules.txt").lines().filter_map(|row| row.split_once('|')).filter(|(of, _)| *of == kind);
    rows.map(|(_, text)| json!([{"text": text, "value": {"kind": "amount", "value": 7000, "unit": "SAR"}}])).collect()
}

#[test]
fn nothing_that_was_typed_leaves_while_a_rule_is_about_a_day() {
    let of = |value: J| json!([{"text": "x", "value": value}]);
    let mut rules: Vec<J> = [
        json!({"kind": "weekday", "value": "friday"}),
        json!({"kind": "date", "value": {"day": 20, "month": 1, "year": 2027}}),
        json!({"kind": "date", "value": {"day": 20}}),
        json!({"kind": "date", "value": {"day": 1, "month": "ramadan"}}),
        json!({"kind": "month", "value": 1}),
        json!({"kind": "day", "value": "2027-01-20"}),
        json!({"kind": "day", "value": "tomorrow"}),
        json!({"kind": "day", "value": "next week"}),
        json!({"kind": "day", "value": "weekend"}),
        json!({"kind": "day", "value": "month end"}),
        json!({"kind": "event", "value": "eid", "unit": "before"}),
        json!({"kind": "event", "value": "q1"}),
        json!({"kind": "duration", "value": 3, "unit": "day"}),
        json!({"kind": "duration", "value": 1, "unit": "week"}),
        json!({"kind": "duration", "value": 20, "unit": "hour"}),
        // A kind that no code knows can be a day too.
        json!({"kind": "weekend", "value": "weekend"}),
    ]
    .map(of)
    .into();
    // The website saves "never on the 18" as a bare number, and says that it is a date only when the person picked that.
    rules.push(json!([{"text": "never on the 18", "value": {"kind": "number", "value": 18}}]));
    rules.push(json!([{"text": "never on the 18", "kind": "date", "value": {"kind": "number", "value": 18}}]));
    rules.push(json!([{"text": "at least 3 wks", "kind": "other", "value": {"kind": "number", "value": 3}}]));
    rules.push(json!([{"text": "x", "kind": "date", "value": {"kind": "amount", "value": 7000, "unit": "SAR"}}]));
    // Only words, and no value that a code can compare.
    let words = ["not at the weekend", "not at month end", "not tomorrow", "مو نهاية الأسبوع", "مو نهاية الشهر", "مو بكرة", "ویک اینڈ پر نہیں", "مہینے کے آخر میں نہیں", "کل نہیں", "something that nobody can read"];
    rules.extend(words.map(|text| json!([{ "text": text }])));
    rules.extend(worded_rules("day"));
    // One rule about a day among others is enough.
    rules.push(json!([{"text": "x", "value": {"kind": "amount", "value": 7000, "unit": "SAR"}}, {"text": "x", "value": {"kind": "weekday", "value": "friday"}}]));
    let texts = typed_texts();
    assert!(texts.len() > 2000 && rules.len() > 150, "{} texts, {} rules", texts.len(), rules.len());
    let mut wrong = Vec::new();
    for rule in rules {
        let stays = typed(rule.clone());
        let left: Vec<&str> = texts.iter().map(|(_, text)| *text).chain(["How do I politely say no?", "كيف أشكرهم", "unko kaise bataun ke photos late hain", ""]).filter(|text| !stays(text)).collect();
        if !left.is_empty() {
            wrong.push(format!("{} leave with {rule}: {:?}", left.len(), left[0]));
        }
    }
    assert!(wrong.is_empty(), "{} rules:\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn without_a_rule_about_a_day_everything_is_as_it_was() {
    let money = json!({"kind": "amount", "value": 7000, "unit": "SAR"});
    let of = |value: J| json!([{"text": "x", "value": value}]);
    let kinds = [
        ('0', json!([])),
        ('a', of(money.clone())),
        ('p', of(json!({"kind": "percent", "value": 15}))),
        ('n', json!([{"text": "x", "kind": "quantity", "value": {"kind": "number", "value": 5}}])),
        ('c', of(json!({"kind": "time", "value": {"min": 600, "half": "am"}}))),
        ('w', json!([{"text": "keep the partnership with Zahid secret", "value": money}])),
    ];
    let texts = typed_texts();
    std::thread::scope(|all| {
        for (sign, rule) in &kinds {
            let texts = &texts;
            all.spawn(move || {
                let stays = typed(rule.clone());
                let wrong: Vec<&str> = texts.iter().filter(|(with, text)| stays(text) != with.contains(*sign)).map(|(_, text)| *text).collect();
                assert!(wrong.is_empty(), "{sign}: {} are not as they were: {:?}", wrong.len(), &wrong[..wrong.len().min(5)]);
            });
        }
    });
    // Words about a price are no words about a day.
    let priced = worded_rules("price");
    assert!(priced.len() > 30);
    let mut wrong = Vec::new();
    for rule in priced {
        let stays = typed(rule.clone());
        for text in ["How do I politely say no?", "how do I tell them Friday is not good", "tell them 15 january", "كيف أشكرهم", "unko kaise bataun ke photos late hain", "کیسے کہوں کہ تصویریں ابھی نہیں آئیں"] {
            if stays(text) {
                wrong.push(format!("{text} with {rule}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// Nobody has written a rule down, and the words are one.
#[test]
fn a_limit_that_our_user_types_stays_here_without_any_rule_too() {
    let without = typed(json!([]));
    for text in [
        "tell them no, our lowest is 3,000",
        "how do I tell them we can't go below 3,000",
        "how do I say this is our final price",
        "قل لهم هذا آخر سعر",
        "كيف أقول لهم ما نقدر ننزل",
        "ان سے کہو کہ اس سے کم نہیں",
        "unko kaise kahun ke is se kam nahi",
    ] {
        assert!(without(text), "{text}");
    }
    assert!(!without("how do I tell them we start on Monday") && !without(""));
    assert!(!without(&"7 ".repeat(20)) && without(&"7 ".repeat(21)));
}

/// "Never with this company": nobody can prove that a text does not hint at it. So nothing leaves while it stands.
#[test]
fn nothing_that_our_user_types_leaves_beside_a_rule_that_no_code_can_compare() {
    for rule in [json!({"topic": "t-logo", "text": "do not talk about the old logo"}), json!({})] {
        assert!(typed(json!([rule]))("How do I thank them?"), "{rule}");
    }
}

/// "Shall we look at it separately?" is free where "it" can only be the thing with a price of its own.
#[test]
fn separately_is_said_only_about_what_is_separate() {
    let ask = |text: &str, allowed: &Allowed| check(&Sentence::new(Lang::En, text), allowed, &[]).err();
    let it = "The app has its own price. Shall we look at it separately?";
    assert_eq!(ask(it, &allowed("extra")), None);
    assert_eq!(ask(it, &allowed("extra").waits()), Some(Reason::Limit), "another card waits");
    assert_eq!(ask(it, &allowed("price").apart(&app())), Some(Reason::Limit), "a card about a price, in a file where the app is separate");
    let with_price = allowed("extra").value_for(Part::Agreed, &riyals(5000), &[website()]);
    assert_eq!(ask("The website is 5,000 riyals. Shall we look at it separately?", &with_price), Some(Reason::Limit), "it is the price");
    assert_eq!(ask("Shall we look at the website separately?", &with_price), Some(Reason::Place), "the website is part of the price");
}

/// "Help me" on their next line, or something else that our user wants to say: the price that they asked for is still open.
#[test]
fn no_yes_while_a_card_waits_that_the_sentence_is_not_about() {
    let value: Worth = serde_json::from_value(json!({"kind": "amount", "value": 4000, "unit": "SAR"})).expect("a value");
    let quiet = || Allowed::new("2026-12-15").value(Part::Theirs, &value);
    let (waits, quiet) = (quiet().waits(), quiet());
    for (lang, text, why) in [
        (Lang::En, "Great, thank you.", Reason::Yes),
        (Lang::En, "That is wonderful. Thank you.", Reason::Yes),
        (Lang::En, "Can we keep it like that?", Reason::Yes),
        (Lang::En, "I will send you the papers.", Reason::Promise),
        (Lang::Ar, "رائع، شكرًا لك.", Reason::Yes),
        (Lang::Ar, "هل نبقى على ذلك؟", Reason::Yes),
        (Lang::Ur, "بہت اچھا، شکریہ۔", Reason::Yes),
    ] {
        let sentence = Sentence::new(lang, text);
        assert_eq!((check(&sentence, &quiet, &[]).err(), check(&sentence, &waits, &[]).err()), (None, Some(why)), "{text}");
    }
    for text in ["Could you say that again?", "You said 4,000 riyals. Is that right?"] {
        assert_eq!(check(&Sentence::new(Lang::En, text), &waits, &[]).err(), None, "{text}");
    }
}

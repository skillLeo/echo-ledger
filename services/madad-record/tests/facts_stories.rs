//! Every fact of the three invented story calls against what this crate finds in the same words.

use madad_core::names::{NameIn, NameList};
use madad_record::facts::{Ear2Words, HeardLine, finished, with_ear2};
use madad_record::output::SecondEar;
use madad_record::record::{Fact, Side};
use serde_json::{Value, json};

fn stories() -> Value {
    serde_json::from_str(include_str!("../data/story_lines.json")).unwrap()
}

fn names(list: &Value) -> NameList {
    let one =
        |(k, forms): (usize, &Value)| NameIn { id: format!("n{k}"), kind: None, forms: serde_json::from_value(forms.clone()).unwrap() };
    NameList::new(&list.as_array().unwrap().iter().enumerate().map(one).collect::<Vec<_>>())
}

/// Where a story and this crate are not the same, and why.
const KNOWN: &[(&str, &str)] = &[
    // the shared reader has "the 15th" as a date, and of "the fifteenth" only "fifteenth"
    (r#"en them-7 final story ["date",{"day":15},null,[43,56],"held",1,[{"day":15}]]"#, "place"),
    (r#"en them-7 final here  ["date",{"day":15},null,[47,56],"held",1,[{"day":15}]]"#, "place"),
    (r#"en them-7 settled story ["date",{"day":15},null,[43,56],"clear",2,[{"day":15}]]"#, "place"),
    (r#"en them-7 settled here  ["date",{"day":15},null,[47,56],"clear",2,[{"day":15}]]"#, "place"),
    // "Sounds good." is a yes in the shared list
    (r#"en them-8 final here  ["yesno","yes",null,[0,11],"held",1,["yes"]]"#, "yes"),
    (r#"en them-8 settled here  ["yesno","yes",null,[0,11],"clear",2,["yes"]]"#, "yes"),
    // "At five" is a number for the shared reader: nothing in the words says that it is a time
    (r#"en them-12 final story ["time",{"min":300},null,[10,14],"held",1,[{"min":300}]]"#, "at five"),
    (r#"en them-12 final here  ["number",5,null,[10,14],"held",1,[5]]"#, "at five"),
    (r#"en them-12 settled story ["time",{"min":300},null,[10,14],"checking",1,[{"min":300},{"min":540}]]"#, "at five"),
    (r#"en them-12 settled here  ["number",5,null,[10,14],"checking",1,[5,9]]"#, "at five"),
    // the place of a time has its الساعة with it, as in every other line
    (r#"ar them-12 final story ["time",{"min":420},null,[16,23],"held",1,[{"min":420}]]"#, "place"),
    (r#"ar them-12 final here  ["time",{"min":420},null,[9,23],"held",1,[{"min":420}]]"#, "place"),
    (r#"ar them-12 settled story ["time",{"min":420},null,[16,23],"checking",1,[{"min":420},{"min":540}]]"#, "place"),
    (r#"ar them-12 settled here  ["time",{"min":420},null,[9,23],"checking",1,[{"min":420},{"min":540}]]"#, "place"),
    // The story shows what ear 2 wrote, with a sign over a letter that ear 1 did not write. The shared rules show ear 1 in every language.
    (r#"en me-9 settled story ["amount",5000,"riyal",[28,38],"clear",2,[5000]]"#, "ear 2"),
    (r#"en me-9 settled here  ["amount",5000,"riyal",[27,37],"clear",2,[5000]]"#, "ear 2"),
    (r#"en me-9 settled story ["percent",50,null,[40,43],"clear",2,[50]]"#, "ear 2"),
    (r#"en me-9 settled here  ["percent",50,null,[39,42],"clear",2,[50]]"#, "ear 2"),
    (r#"en me-9 settled story ["weekday","thursday",null,[61,67],"clear",2,["thursday"]]"#, "ear 2"),
    (r#"en me-9 settled here  ["weekday","thursday",null,[59,65],"clear",2,["thursday"]]"#, "ear 2"),
    (r#"en me-9 settled story ["date",{"day":14,"month":1},null,[68,76],"clear",2,[{"day":14,"month":1}]]"#, "ear 2"),
    (r#"en me-9 settled here  ["date",{"day":14,"month":1},null,[66,74],"clear",2,[{"day":14,"month":1}]]"#, "ear 2"),
    (r#"en me-10 settled story ["name","جيمس",null,[9,13],"clear",2,["جيمس"]]"#, "ear 2"),
    (r#"en me-10 settled here  ["name","جيمس",null,[8,12],"clear",2,["جيمس"]]"#, "ear 2"),
    // an unclear word is only found when ear 1 gives its confidence, and the stories do not have it
    (r#"en them-12 final story ["word","partner",null,[34,41],"held",1,["partner"]]"#, "word"),
    (r#"en them-12 settled story ["word","partner",null,[34,41],"held",1,["partner","partners"]]"#, "word"),
    (r#"ar them-12 final story ["word","شريكي",null,[35,40],"held",1,["شريكي"]]"#, "word"),
    (r#"ar them-12 settled story ["word","شريكي",null,[35,40],"held",1,["شريكي","شركائي"]]"#, "word"),
    (r#"ur them-12 final story ["word","ساتھی",null,[33,38],"held",1,["ساتھی"]]"#, "word"),
    (r#"ur them-12 settled story ["word","ساتھی",null,[33,38],"held",1,["ساتھی","ساتھیوں"]]"#, "word"),
];

/// What a story and this crate must have in common for one fact.
fn short(fact: &Value) -> String {
    let readings: Vec<&Value> = fact["readings"].as_array().into_iter().flatten().map(|r| &r["value"]).collect();
    json!([fact["kind"], fact["value"], fact["unit"], fact["in_shown"], fact["state"], fact["ears"], readings]).to_string()
}

fn differ(what: &str, line: &Value, wanted: &Value, got: &[Fact], out: &mut Vec<String>) {
    let wanted: Vec<String> = wanted.as_array().unwrap().iter().map(short).collect();
    let got: Vec<String> = got.iter().map(|f| short(&serde_json::to_value(f).unwrap())).collect();
    let id = format!("{} {} {what}", line["story"].as_str().unwrap(), line["id"].as_str().unwrap());
    out.extend(wanted.iter().filter(|w| !got.contains(w)).map(|w| format!("{id} story {w}")));
    out.extend(got.iter().filter(|g| !wanted.contains(g)).map(|g| format!("{id} here  {g}")));
}

#[test]
fn the_stories() {
    let all = stories();
    let names = names(&all["names"]);
    let mut out = Vec::new();
    for line in all["lines"].as_array().unwrap() {
        let (text, lang) = (line["heard"].as_str().unwrap(), line["lang"].as_str().unwrap());
        let (start_ms, end_ms) = (line["start_ms"].as_u64().unwrap(), line["end_ms"].as_u64().unwrap());
        let (_, facts) = finished(&HeardLine { text, lang, start_ms, end_ms, words: &[] }, &names);
        differ("final", line, &line["final"], &facts, &mut out);
        let job = SecondEar {
            line_id: line["id"].as_str().unwrap().into(),
            side: Side::Them,
            start_ms,
            end_ms,
            lang: Some(lang.into()),
            heard: text.into(),
            words: Vec::new(),
            facts: facts.into_iter().enumerate().map(|(k, f)| Fact { id: format!("x/f{}", k + 1), ..f }).collect(),
            ear1: None,
        };
        let ear2 = Ear2Words { text: line["ear2"].as_str().unwrap().into(), lang: None, words: Vec::new(), ms: 500 };
        differ("settled", line, &line["settled"], &with_ear2(&job, &ear2, &names).facts, &mut out);
    }
    let known: Vec<&str> = KNOWN.iter().map(|(line, _)| *line).collect();
    let new: Vec<&String> = out.iter().filter(|line| !known.contains(&line.as_str())).collect();
    assert!(new.is_empty(), "other than in the stories:\n{new:#?}");
    let gone: Vec<&&str> = known.iter().filter(|line| !out.iter().any(|o| o == *line)).collect();
    assert!(gone.is_empty(), "no difference any more, take it out of the list:\n{gone:#?}");
}

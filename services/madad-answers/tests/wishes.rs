//! "How do I tell them …" is a wish for a sentence, and "what did we tell them" is a question. The two never change places.

use madad_answers::is_wish;
use serde_json::Value as J;

fn lines(text: &'static str) -> impl Iterator<Item = &'static str> {
    text.lines().filter(|line| !line.is_empty() && !line.starts_with('#'))
}

#[test]
fn a_wish_for_a_sentence_is_heard_in_four_writings() {
    let missed: Vec<&str> = lines(include_str!("wishes.txt")).filter(|text| !is_wish(text)).collect();
    assert!(missed.is_empty(), "{missed:#?}");
    let loud = lines(include_str!("wishes.txt")).filter(|text| !is_wish(&text.to_uppercase()));
    assert_eq!(loud.collect::<Vec<_>>(), Vec::<&str>::new(), "in capitals");
}

#[test]
fn a_question_about_what_is_known_is_no_wish() {
    let wrong: Vec<&str> = lines(include_str!("no_wishes.txt")).filter(|text| is_wish(text)).collect();
    assert!(wrong.is_empty(), "{wrong:#?}");
    assert!(!is_wish("") && !is_wish("?") && !is_wish("5,000"));
}

/// Everything that the other tests of this crate ask.
#[test]
fn no_question_of_the_other_tests_is_a_wish() {
    fn questions<'j>(value: &'j J, out: &mut Vec<&'j str>) {
        match value {
            J::Array(all) => all.iter().for_each(|one| questions(one, out)),
            J::Object(all) => {
                out.extend(["q", "text", "question"].iter().filter_map(|key| all.get(*key)?.as_str()));
                all.values().for_each(|one| questions(one, out));
            }
            _ => {}
        }
    }
    let files = [
        include_str!("questions.json"),
        include_str!("aimed.json"),
        include_str!("aimed-2.json"),
        include_str!("blind.json"),
        include_str!("blind2.json"),
        include_str!("fresh.json"),
        include_str!("ways.json"),
        include_str!("probes.json"),
    ];
    let files: Vec<J> = files.iter().map(|file| serde_json::from_str(file).expect("JSON")).collect();
    let mut all = Vec::new();
    files.iter().for_each(|file| questions(file, &mut all));
    assert!(all.len() > 400, "{}", all.len());
    all.retain(|text| is_wish(text));
    assert!(all.is_empty(), "{all:#?}");
}

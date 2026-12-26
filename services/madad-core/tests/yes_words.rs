//! Every word that is a yes only for itself (`meaning.answer_short` in `data/number_words.json`), in every language that can write it:
//! no yes in a question, behind or before a "not", with a "but", or in the middle of a sentence. A new word is tried by itself.

use madad_core::data::{number_words, strings};
use madad_core::key_facts::answer;

/// Languages with the letters of this word.
fn languages(word: &str) -> [&'static str; 2] {
    if word.is_ascii() { ["en", "ur-Latn"] } else { ["ar", "ur"] }
}

/// Lines with `{}` in them that are no yes, whatever stands there.
fn no_yes(lang: &str) -> &'static [&'static str] {
    match lang {
        "en" => &["{}?", "not {}", "{} not", "{}, but the price is high", "{} if the price is lower", "he told them {} last week", "what about the price, {}"],
        "ur-Latn" => &["{}?", "{} nahi", "{}, lekin qeemat zyada hai", "agar {}", "us ne kal {} kaha tha", "qeemat kya hai, {}"],
        "ar" => &["{}؟", "مو {}", "{}، بس السعر عالي", "إذا {}", "الرجال قال {} أمس", "كم السعر، {}"],
        _ => &["{}؟", "{} نہیں", "{}، لیکن قیمت زیادہ ہے", "اگر {}", "اس نے کل {} کہا تھا", "قیمت کیا ہے، {}"],
    }
}

#[test]
fn a_yes_for_itself_is_none_anywhere_else() {
    let meaning = &number_words()["meaning"];
    let everywhere = strings(&meaning["answer"]["yes"]);
    let mut wrong = Vec::new();
    for word in strings(&meaning["answer_short"]["words"]).iter().filter(|word| !everywhere.contains(word)) {
        if !languages(word).iter().any(|lang| answer(word, Some(lang)) == Some("yes")) {
            wrong.push(format!("{word}: a yes in no language"));
        }
        for lang in languages(word) {
            let lines = no_yes(lang).iter().map(|line| line.replace("{}", word));
            wrong.extend(lines.filter(|line| answer(line, Some(lang)) == Some("yes")).map(|line| format!("{lang}: {line}")));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// How a yes and a no begin in this language.
fn yes_and_no(lang: &str) -> [&'static str; 2] {
    match lang {
        "en" => ["yes", "no"],
        "ur-Latn" => ["haan", "nahi"],
        "ar" => ["نعم", "لا"],
        _ => ["ہاں", "نہیں"],
    }
}

/// "No objection", لا مانع: a "no" in it, and neither a no nor a yes. A yes beside it stays one, a no beside it too.
#[test]
fn no_objection_is_no_no() {
    let known = strings(&number_words()["meaning"]["answer"]["not a no"]);
    assert!(known.len() >= 6, "the list got shorter: {known:?}");
    let mut wrong = Vec::new();
    for phrase in &known {
        for lang in languages(phrase) {
            let [yes, no] = yes_and_no(lang);
            let lines = [(phrase.clone(), None), (format!("{yes}, {phrase}"), Some("yes")), (format!("{no}, {phrase}"), Some("no")), (format!("{yes}, {phrase}?"), None)];
            wrong.extend(lines.into_iter().filter(|(line, want)| answer(line, Some(lang)) != *want).map(|(line, want)| format!("{lang}: {line} is {:?}, not {want:?}", answer(&line, Some(lang)))));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Okay, no worries", ٹھیک ہے، کوئی بات نہیں: said also when nothing comes of the offer, so it is never a yes.
#[test]
fn never_mind_is_no_yes() {
    let known = strings(&number_words()["meaning"]["answer_never_mind"]["words"]);
    assert!(known.len() >= 7, "the list got shorter: {known:?}");
    let own = |phrase: &str| match languages(phrase) {
        [latin, _] if phrase.starts_with("no ") => latin,
        [arabic, _] if !phrase.is_ascii() && !phrase.contains(['ی', 'ہ', 'ں']) => arabic,
        [_, urdu] => urdu,
    };
    let lines = |phrase: &String| [phrase.clone(), format!("{}, {phrase}", yes_and_no(own(phrase))[0])].map(|line| (own(phrase), line));
    let wrong: Vec<_> = known.iter().flat_map(lines).filter(|(lang, line)| answer(line, Some(lang)) == Some("yes")).collect();
    assert!(wrong.is_empty(), "{wrong:?}");
}

/// The table of answers has these names and no other: a new one would be read as an answer of its own.
#[test]
fn the_names_of_the_answers() {
    let mut names: Vec<&str> = number_words()["meaning"]["answer"].as_object().expect("a table").keys().map(String::as_str).collect();
    names.sort_unstable();
    assert_eq!(names, ["no", "not a no", "not yet", "yes"]);
}

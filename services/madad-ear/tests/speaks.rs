//! They go on in another language than the one we think: rows of finished lines, and what is said after which of them. A
//! line stands here as its language alone; its words are invented and count only by their number.

use madad_ear::speaks::{BADLY, CHANGES, Heard, Speaks};
use madad_record::input::End;
use madad_record::record::Side;
use serde_json::{Value, json};

/// `ar` a line in Arabic, `-` one without a language; behind it `.` one of two words, `!` one that is marked as an echo,
/// `?` one that was heard badly, `%` one of which the engine says not how sure it was, `=ur` one in the letters of Urdu.
fn line(side: Side, what: &str) -> End {
    let (what, letters) = what.split_once('=').unwrap_or((what, "en"));
    let (lang, mark) = what.split_at(what.find(['.', '!', '?', '%']).unwrap_or(what.len()));
    let text = match letters {
        "ar" => "كان السعر سبعة ريال",
        "ur" => "نمائش لاہور میں ہفتے کو ہے",
        // As good in one language as in the other.
        "both" => "سامان نماز تحت",
        _ => "one two three",
    };
    let conf = if mark.contains('%') { Value::Null } else { json!(if mark.contains('?') { BADLY - 0.01 } else { BADLY }) };
    serde_json::from_value(json!({
        "side": side, "ear_line": 1, "start_ms": 0, "end_ms": 1500, "text": if mark.contains('.') { "yes okay" } else { text },
        "conf": conf, "lang": if lang == "-" { Value::Null } else { json!(lang) }, "echo": mark.contains('!'),
    }))
    .expect("a line")
}

fn told(heard: Heard) -> &'static str {
    match heard {
        Heard::Speaks { lang, .. } => lang,
        Heard::Open => "open",
    }
}

/// What `lines` of one side say, each with the number of the line (from 1) after which it was said.
fn after(speaks: &mut Speaks, side: Side, lines: &str) -> String {
    let said = lines.split_whitespace().enumerate().filter_map(|(at, what)| Some(format!("{} {}", at + 1, told(speaks.line(&line(side, what))?))));
    said.collect::<Vec<_>>().join(", ")
}

/// (the language they are thought to speak, whether it was picked for this call, the lines, what they say)
const ROWS: [(Option<&str>, bool, &str, &str, &str); 51] = [
    // Three in a row.
    (Some("ur"), false, "ur ur ar ar ar ar", "5 ar", "three lines in another language, said once"),
    (Some("ur"), false, "ar ar", "", "two are too few"),
    (Some("ur"), false, "ar ar ur ar ar", "", "a line in the language we know starts the count again"),
    (Some("ur"), false, "ar ar ur ar ar ar", "6 ar", "and then three do it"),
    (Some("ar"), false, "ur ur ur", "3 ur", "the other way round"),
    (Some("en"), false, "ar ar ar", "3 ar", "from English"),
    (Some("en"), false, "ar ar en ar ar", "", "English is the language we know here"),
    (Some("en"), false, "ar ur ar ur ar", "", "two languages in turn are no change to either"),
    (Some("en"), false, "ar ur ur ur", "4 ur", "the last three count"),
    (Some("ur"), false, "ar ar ar ur ur ur", "3 ar, 6 ur", "and back again"),
    // Lines that say nothing about it.
    (Some("ur"), false, "ar ar. ar. ar", "", "lines of two words count for nothing"),
    (Some("ur"), false, "ar ar ur. ar", "4 ar", "nor do they start the count again"),
    (Some("ur"), false, "ar ar ar! ar", "4 ar", "an echo is the other side's"),
    (Some("ur"), false, "ar ar ur! ar", "4 ar", "also one in our language"),
    (Some("ur"), false, "ar - ar - ar", "5 ar", "a line without a language"),
    (Some("ur"), false, "fr fr fr fr", "", "none of ours"),
    (Some("ur"), false, "ar fr ar fa ar", "5 ar", "none of ours parts nothing"),
    // One language under several names.
    (Some("ur"), false, "hi hi hi hi", "", "Hindi is what the engine calls Urdu"),
    (Some("ar"), false, "hi ur hi", "3 ur", "so both count for one"),
    (Some("ur-Latn"), false, "ur ur ur ur", "", "Urdu in Latin letters is Urdu"),
    (Some("ar-SA"), false, "ar ar ar ar", "", "a country changes nothing"),
    (Some("en"), false, "ar-SA ar_EG AR", "3 ar", "nor how it is written"),
    // English is always heard, and people mix.
    (Some("ar"), false, "en en en en en en", "", "English in an Arabic call"),
    (Some("ur"), false, "ar en ar en ar", "5 ar", "English neither counts nor starts the count again"),
    // Nobody knows their language.
    (None, false, "ar ar ar", "3 ar", "Auto: three lines"),
    (None, false, "en en en en", "", "Auto: a call that begins in English"),
    (None, false, "en en en en en", "5 en", "Auto: English takes five"),
    (None, false, "en en en ar en ar ar", "7 ar", "Auto: English does not part the lines of another language"),
    (None, false, "en en en ar en en en", "", "Auto: but a line of another language starts English again"),
    (None, false, "en en en en en ar ar ar en", "5 en, 8 ar", "Auto: English first, then the real one"),
    // Picked for this call.
    (Some("ur"), true, "ur? ur? ur? ur?", "3 open", "three lines heard badly take the wall away"),
    (Some("ur"), true, "ur? ur? ur ur? ur?", "", "one that is heard well starts the count again"),
    (Some("ur"), true, "ur? ur?. ur?! ur%  ur? ur?", "6 open", "short ones, echoes, and those without a number are passed over"),
    // The engine is as sure of itself in the wrong language: its language and its letters tell.
    (Some("ar"), true, "ur ur ur ur", "3 open", "behind the wall another language of ours is a line heard badly"),
    (Some("ar"), true, "hi hi hi", "3 open", "so is Hindi, which is Urdu"),
    (Some("ur"), true, "ar ar ar ar", "3 open", "and Arabic in a side that is set to Urdu"),
    (Some("en"), true, "ar ur ar", "3 open", "in a side set to English it is any of the others"),
    (Some("ur"), true, "hi ur hi ur", "", "Hindi in a side set to Urdu is right"),
    (Some("ar"), true, "ar=ur ar=ur ar=ur", "3 open", "the letters of Urdu, though the engine calls it Arabic"),
    (Some("ur"), true, "ur=ar ur=ar ur=ar", "3 open", "the letters of Arabic, though the engine calls it Urdu"),
    (Some("en"), true, "en=ar en=ur en=both", "3 open", "no letter of English"),
    (Some("ar"), true, "-%=ur -%=ur -%=ur", "3 open", "the letters count also when the engine says nothing else"),
    (Some("ar"), true, "ar=both ar=ar ar=both ar=both ar=both", "", "Arabic in its own letters is right, and so are words that both write alike"),
    (Some("ur"), true, "ur=ur ur=both ur=both ur=both ur=ur", "", "Urdu too"),
    (Some("ar"), true, "ur ur ar=ar ur ur", "", "one line in the picked language starts the count again"),
    (Some("ar"), true, "en en en en en en", "", "English behind the wall is no other language, people mix"),
    (Some("ar"), true, "ur en ur en ur", "5 open", "it neither counts nor starts the count again"),
    (Some("ar"), true, "fr fr fr fr", "", "and one that is none of ours says nothing"),
    (Some("ar"), true, "ur ur ur ur ur ur", "3 open, 6 ur", "without the wall the real one is seen"),
    (Some("ur"), true, "ur? ur? ur? ar ar ar", "3 open, 6 ar", "then the real one is seen"),
    (None, true, "ar ar ar", "3 ar", "nobody picks nothing"),
];

#[test]
fn each_row_says_what_it_should_and_nothing_else() {
    let mut wrong = Vec::new();
    for (known, is_wall, lines, wanted, why) in ROWS {
        for side in [Side::Me, Side::Them] {
            let mut speaks = Speaks::default();
            speaks.asked(side, known, is_wall);
            let got = after(&mut speaks, side, lines);
            if got != wanted {
                wrong.push(format!("{why}: {known:?} {lines}: wanted \"{wanted}\", got \"{got}\""));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

#[test]
fn each_side_has_a_count_of_its_own() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Me, Some("ur"), false);
    speaks.asked(Side::Them, Some("ur"), false);
    assert_eq!(after(&mut speaks, Side::Me, "ar ar"), "");
    assert_eq!(after(&mut speaks, Side::Them, "ar ar"), "");
    assert_eq!(after(&mut speaks, Side::Me, "ar"), "1 ar");
    assert_eq!(after(&mut speaks, Side::Them, "ur ar ar"), "");
}

#[test]
fn a_microphone_that_hears_everybody_has_no_language_of_its_own() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Both, Some("ur"), false);
    assert_eq!(after(&mut speaks, Side::Both, "ar ar ar ar ar"), "");
}

#[test]
fn what_the_ear_is_asked_with_anew_starts_the_count_again() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("ur"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar ar"), "");
    // The person opened Languages himself, a moment earlier.
    speaks.asked(Side::Them, Some("en"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar ar"), "");
    // The same again is no change: a stream that is only renewed does not forget the lines before it.
    speaks.asked(Side::Them, Some("en"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar"), "1 ar");
    // It could not be changed: they are still asked with the old one, and three more lines try it again.
    speaks.asked(Side::Them, Some("en"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar ar ar"), "3 ar");
}

#[test]
fn the_wall_goes_once_for_each_language_that_is_picked() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("ur"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ur? ur? ur?"), "3 open");
    // The app did not get it through, or the person picked the same one again: it is theirs now.
    speaks.asked(Side::Them, Some("ur"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ur? ur? ur? ur?"), "");
    speaks.asked(Side::Them, Some("ar"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ar? ar? ar?"), "3 open");
}

/// "How it goes on" could not be opened: that was no change, and the six are for those that were.
#[test]
fn a_change_that_failed_gives_its_count_back() {
    let mut speaks = Speaks::default();
    let mut tried = 0;
    for _ in 0..usize::from(CHANGES) * 40 {
        speaks.asked(Side::Them, Some("ur"), false);
        if speaks.line(&line(Side::Them, "ar")).is_some() {
            tried += 1;
            speaks.failed(Side::Them);
            speaks.asked(Side::Them, Some("ur"), false);
        }
    }
    // Each refusal makes it more patient: a server that says no is not asked with every third line for three hours.
    assert!((usize::from(CHANGES) + 1..20).contains(&tried), "{tried}");
    // After all of that it still changes, six times, and once one is done three lines are enough again.
    let mut done = Vec::new();
    for (at, what) in (0..).zip(["ur"].into_iter().chain(["ar"; 30]).chain(["ur", "ur", "ur", "ar", "ar", "ar"].repeat(10))) {
        if let Some(Heard::Speaks { lang, .. }) = speaks.line(&line(Side::Them, what)) {
            done.push(at);
            speaks.asked(Side::Them, Some(lang), false);
        }
    }
    assert_eq!(done, [24, 33, 36, 39, 42, 45]);
    // The other side and a microphone for everybody have nothing to give back.
    speaks.failed(Side::Me);
    speaks.failed(Side::Both);
}

#[test]
fn the_first_refusal_costs_three_lines_and_no_more() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("en"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar ar ar"), "3 ar");
    speaks.failed(Side::Them);
    speaks.asked(Side::Them, Some("en"), false);
    assert_eq!(after(&mut speaks, Side::Them, "ar ar ar"), "3 ar");
}

#[test]
fn a_wall_that_could_not_be_taken_away_is_tried_again() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("ar"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ur ur ur"), "3 open");
    speaks.failed(Side::Them);
    speaks.asked(Side::Them, Some("ar"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ur ur ur"), "3 open");
    // It went this time, and the person picked it again: it is theirs now.
    speaks.asked(Side::Them, Some("ar"), true);
    assert_eq!(after(&mut speaks, Side::Them, "ur ur ur ur"), "");
}

#[test]
fn an_engine_that_cannot_tell_two_languages_apart_does_not_start_streams_for_ever() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("ur"), false);
    let said = after(&mut speaks, Side::Them, &"ar ar ar ur ur ur ".repeat(20));
    assert_eq!(said.split(", ").count(), usize::from(CHANGES), "{said}");
    // Three hours of the other one: more lines than a small count holds.
    assert_eq!(after(&mut speaks, Side::Them, &"ar ".repeat(600)), "");
}

#[test]
fn the_new_language_begins_with_its_first_line_not_with_the_one_that_proves_it() {
    let begins = |known: Option<&str>, lines: &str| {
        let mut speaks = Speaks::default();
        speaks.asked(Side::Them, known, false);
        let mut said = Vec::new();
        for (at, what) in (1..).zip(lines.split_whitespace()) {
            said.extend(speaks.line(&End { start_ms: at * 1000, ..line(Side::Them, what) }));
        }
        said
    };
    assert!(begins(Some("ur"), "ur ar ur ar en ar. ar").is_empty());
    assert_eq!(begins(Some("ur"), "ur ar ur ar en ar. ar ar"), [Heard::Speaks { lang: "ar", since_ms: 4000 }]);
    assert_eq!(begins(None, "ar en en en en en"), [Heard::Speaks { lang: "en", since_ms: 2000 }]);
    assert_eq!(begins(None, "en ar en ar ur ar ar ar"), [Heard::Speaks { lang: "ar", since_ms: 6000 }]);
}

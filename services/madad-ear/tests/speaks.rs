//! They go on in another language than the one we think: rows of finished lines, and what is said after which of them. A
//! line stands here as its language alone; its words are invented and count only by their number.

use madad_ear::speaks::{BADLY, CHANGES, Heard, Speaks};
use madad_record::input::End;
use madad_record::record::Side;
use serde_json::{Value, json};

/// `ar` a line in Arabic, `-` one without a language; behind it `.` one of two words, `!` one that is marked as an echo,
/// `?` one that was heard badly, `%` one of which the engine says not how sure it was.
fn line(side: Side, what: &str) -> End {
    let (lang, mark) = what.split_at(what.find(['.', '!', '?', '%']).unwrap_or(what.len()));
    let conf = if mark.contains('%') { Value::Null } else { json!(if mark.contains('?') { BADLY - 0.01 } else { BADLY }) };
    serde_json::from_value(json!({
        "side": side, "ear_line": 1, "start_ms": 0, "end_ms": 1500, "text": if mark.contains('.') { "yes okay" } else { "one two three" },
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
const ROWS: [(Option<&str>, bool, &str, &str, &str); 36] = [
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
    (Some("ur"), true, "ar ar ar ar", "", "behind the wall a language is no proof"),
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

#[test]
fn an_engine_that_cannot_tell_two_languages_apart_does_not_start_streams_for_ever() {
    let mut speaks = Speaks::default();
    speaks.asked(Side::Them, Some("ur"), false);
    let said = after(&mut speaks, Side::Them, &"ar ar ar ur ur ur ".repeat(20));
    assert_eq!(said.split(", ").count(), usize::from(CHANGES), "{said}");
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

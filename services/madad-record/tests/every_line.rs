//! A model translates every finished line (`translates`), and not only a doubtful one. What ear 1 wrote stands there from the first
//! moment. The model's text takes its place once, when it is in time and every check says yes, and otherwise nobody sees that it was
//! asked. All words are invented.

mod one_line;

use madad_record::way::{Says, Way};
use one_line::{Call, came_through, cases, is_marked, unseen};
use serde_json::{Value, json};

const LINE: &str = "The price is 4000 riyals and we deliver on Monday.";
const OWN: &str = "السعر 4000 ريال ونسلم يوم الاثنين.";
const BETTER: &str = "السعر 4000 ريال، والتسليم يوم الاثنين.";
const WRONG: &str = "السعر 5000 ريال، والتسليم يوم الاثنين.";
/// The time in which the model has to answer: 1.95 s after the end of the line.
const OVER: u64 = 3_950;

fn call() -> Call {
    let mut call = Call::new("en", "ar", &[]);
    call.put(0, "translates", json!({"every_line": true}));
    call
}

/// The line has ended, and ear 1 has its whole translation.
fn ended() -> Call {
    let mut call = call();
    call.live(LINE, Some(OWN));
    call.end_with(LINE, "en", Some(OWN));
    call
}

/// The model's answer for these words.
fn says(call: &mut Call, at: u64, made_from: &str, text: &str) {
    call.put(at, "translation", json!({"line_id": "them-1", "made_from": made_from, "text": text, "again": false, "by": "gpt-6-luna", "every_line": true}));
}

/// The two models that were asked at the same moment. `more`: the other one may still answer.
fn first(call: &mut Call, at: u64, text: &str, more: bool) {
    call.put(at, "translation", json!({"line_id": "them-1", "made_from": LINE, "text": text, "again": false, "by": "claude-sonnet-5-6", "every_line": true, "more": more}));
}

fn stand_in(call: &mut Call, at: u64, text: &str, more: bool) {
    call.put(at, "translation", json!({"line_id": "them-1", "made_from": LINE, "text": text, "again": false, "by": "gpt-6-luna", "every_line": true, "stands_in": true, "more": more}));
}

fn nobody(call: &mut Call, at: u64, made_from: &str) {
    call.put(at, "not_translated", json!({"line_id": "them-1", "every_line": true, "made_from": made_from}));
}

/// The text of the translation, and whether it is settled.
fn stands(call: &Call) -> (&str, bool) {
    let now = &call.now()["translation"];
    (now["text"].as_str().expect("a text"), now["state"] == "settled")
}

/// Every text that somebody read as finished, one after the other.
fn read(call: &Call) -> Vec<&str> {
    let mut all: Vec<&str> = Vec::new();
    for line in call.sent.iter().map(|message| &message["data"]["line"]).filter(|line| line["translation"]["state"] == "settled") {
        let text = line["translation"]["text"].as_str().expect("a text");
        if all.last() != Some(&text) {
            all.push(text);
        }
    }
    all
}

/// It stands there to the end, as the only one that anybody read as finished, and without a mark.
fn only(call: &mut Call, text: &str) {
    call.until(20_000);
    assert_eq!((stands(call), read(call)), ((text, true), vec![text]));
    assert!(!is_marked(call.now()), "{}", call.now()["translation"]);
}

/// The same call without the switch: what it said, and what it asked for.
fn as_today(play: impl Fn(&mut Call)) -> (Vec<Value>, Vec<Value>) {
    let mut call = Call::new("en", "ar", &[]);
    play(&mut call);
    call.until(20_000);
    let asked = call.asked.iter().map(|job| serde_json::to_value(job).unwrap()).collect();
    (call.sent, asked)
}

#[test]
fn without_the_switch_nothing_is_asked_and_nothing_waits() {
    let right = |call: &mut Call| {
        call.live(LINE, Some(OWN));
        call.end_with(LINE, "en", Some(OWN));
        call.heard(2_900, LINE);
    };
    let (sent, asked) = as_today(right);
    assert_eq!(asked, Vec::<Value>::new());
    assert_eq!(sent.iter().find(|message| message["type"] == "line.final").unwrap()["data"]["line"]["translation"]["state"], "settled");

    // A job for a doubtful line is the same, to the letter.
    let wrong = |call: &mut Call| {
        call.end_with(LINE, "en", Some(WRONG));
        call.heard(2_900, LINE);
    };
    let mut call = Call::new("en", "ar", &[]);
    wrong(&mut call);
    let job = r#"{"line_id":"them-1","text":"The price is 4000 riyals and we deliver on Monday.","from":"en","to":"ar","keep":["4000 riyals"],"again":true}"#;
    assert_eq!(serde_json::to_string(&call.asked[0]).unwrap(), job);

    // And a switch that says no changes no message.
    for play in [&right as &dyn Fn(&mut Call), &wrong] {
        let off = as_today(|call| {
            call.put(0, "translates", json!({"every_line": false}));
            play(call);
        });
        assert_eq!(off, as_today(play));
    }
}

#[test]
fn the_words_of_ear_1_stand_there_until_the_models_take_their_place_once() {
    let mut call = ended();
    assert_eq!(call.asked.len(), 1);
    let job = serde_json::to_value(&call.asked[0]).unwrap();
    assert_eq!(job, json!({"line_id": "them-1", "text": LINE, "from": "en", "to": "ar", "keep": [], "every_line": true}));
    assert_eq!(stands(&call), (OWN, false), "it is there, and not called finished");

    // Before the line is settled nothing jumps: it comes with the words.
    let count = call.sent.len();
    says(&mut call, 2_500, LINE, BETTER);
    assert_eq!(call.sent.len(), count);
    call.heard(2_900, LINE);
    assert_eq!(call.sent.last().unwrap()["type"], "line.settled");
    assert_eq!(stands(&call), (BETTER, true));
    assert_eq!(call.asked.len(), 1);
    only(&mut call, BETTER);
    let counts = call.keeper.counts().every_line;
    assert_eq!((counts.asked, counts.taken, counts.late, counts.refused, counts.nobody), (1, 1, 0, 0, 0));
}

#[test]
fn an_answer_after_the_line_is_settled_still_comes_in_time() {
    let mut call = ended();
    call.heard(2_900, LINE);
    assert_eq!(stands(&call), (OWN, false));
    says(&mut call, OVER - 10, LINE, BETTER);
    assert_eq!(call.sent.last().unwrap()["type"], "line.translation");
    only(&mut call, BETTER);
}

/// Two amounts can change places, and our check cannot see it. So the model's text never pushes away one of ear 1 that is right, and
/// where ear 1 had a mistake the mark stays, as it does after any second try.
#[test]
fn two_amounts_that_may_have_changed_places_never_stand_there_without_a_mark() {
    let rows = [
        (
            ("en", "ar", "The design costs 5000 riyals and the printing costs 3000 dollars."),
            "التصميم يكلف 5000 ريال والطباعة تكلف 3000 دولار.",
            "التصميم يكلف 5000 ريال والطباعة تكلف 4000 دولار.",
            ["التصميم يكلف 3000 دولار والطباعة تكلف 5000 ريال.", "سعر الطباعة 5000 ريال وسعر التصميم 3000 دولار."],
        ),
        (
            ("ur", "en", "ایڈوانس 2,000 درہم اور باقی 900 ڈالر"),
            "2,000 dirhams in advance and the remaining 900 dollars",
            "2,000 dirhams in advance and the remaining 800 dollars",
            ["900 dollars in advance and the remaining 2,000 dirhams", "The remaining 2,000 dirhams, and 900 dollars in advance"],
        ),
    ];
    for ((from, to, line), own, own_wrong, swapped) in rows {
        for (answer, at) in swapped.into_iter().flat_map(|answer| [(answer, 2_300), (answer, 3_100)]) {
            for (first, is_right, comes) in [(own, true, 2_000), (own_wrong, false, 2_000), (own, true, 2_200), (own, true, 2_700), (own, true, 3_300)] {
                let mut call = Call::new(from, to, &[]);
                call.put(0, "translates", json!({"every_line": true}));
                call.live(line, Some(first));
                if comes == 2_000 { call.end_with(line, from, Some(first)) } else { call.end(line, from) }
                let mut moves = vec![(at, 1), (2_900, 2)];
                moves.extend((comes > 2_000).then_some((comes, 0)));
                moves.sort_unstable();
                for (at, what) in moves {
                    match what {
                        0 => call.own(at, first),
                        1 => says(&mut call, at, line, answer),
                        _ => call.heard(at, line),
                    }
                }
                call.until(20_000);
                let what = format!("{answer} at {at} beside {first} at {comes}");
                assert!(!came_through(&call, answer), "{what}");
                assert_eq!((stands(&call).1, is_marked(call.now())), (true, !is_right), "{what}");
                assert!(!is_right || stands(&call).0 == first, "{what}: {}", stands(&call).0);
            }
        }
    }
}

/// While the line is spoken and while the model is at work its translation is grey from the first word to the last: all of it may still
/// be another text. Without the switch what ear 1 calls fixed is white, as today.
#[test]
fn what_may_still_be_exchanged_is_never_called_fixed() {
    let play = |is_on: bool| {
        let mut call = Call::new("en", "ar", &[]);
        call.put(0, "translates", json!({"every_line": is_on}));
        call.live(LINE, Some(OWN));
        call.end_with(LINE, "en", Some(OWN));
        call.heard(2_900, LINE);
        says(&mut call, 3_100, LINE, BETTER);
        let moving = |line: &&Value| line["translation"]["state"] == "moving";
        let fixed: Vec<bool> = call.sent.iter().map(|message| &message["data"]["line"]).filter(moving).map(|line| line["translation"]["stable"].is_number()).collect();
        (fixed, stands(&call).0.to_string(), call.now()["shown"]["text"].clone())
    };
    let (fixed, text, shown) = play(true);
    assert!(fixed.len() >= 3 && !fixed.contains(&true), "{fixed:?}");
    assert_eq!((text.as_str(), &shown), (BETTER, &json!(LINE)));
    let (fixed, text, _) = play(false);
    assert!(fixed.contains(&true), "{fixed:?}");
    assert_eq!(text, OWN);
}

/// Ear 1's whole translation is often there only after the end of its line. It does not push the model's away.
#[test]
fn it_does_not_matter_which_of_the_two_comes_first() {
    for (own, model, heard) in [(2_300, 2_600, 2_900), (2_600, 2_300, 2_900), (2_600, 3_300, 2_900), (3_300, 2_600, 2_900), (3_400, 3_200, 2_900), (3_200, 3_400, 2_900)] {
        let mut call = call();
        call.live(LINE, Some("السعر 4000 ريال"));
        call.end(LINE, "en");
        let mut moves = [(own, 0), (model, 1), (heard, 2)];
        moves.sort_unstable();
        for (at, what) in moves {
            match what {
                0 => call.own(at, OWN),
                1 => says(&mut call, at, LINE, BETTER),
                _ => call.heard(at, LINE),
            }
        }
        only(&mut call, BETTER);
        assert_eq!(call.asked.len(), 1, "{own} {model}");
    }
}

/// A word of one region is no mistake in a number, a day or a name. The relay counts it, and the line is not left to ear 1 for it.
#[test]
fn a_word_of_one_region_is_no_reason_to_refuse_it() {
    let text = "السعر 4000 ريال، والتسليم زين يوم الاثنين.";
    let mut call = ended();
    says(&mut call, 2_500, LINE, text);
    call.heard(2_900, LINE);
    only(&mut call, text);
}

/// The server says how long a line waits for the model. Without a word it is 2 s, and nobody waits for ever. What comes before the line
/// is settled, at 2,900 here, holds nobody up, so it is never too late.
#[test]
fn a_line_waits_as_long_as_the_server_says() {
    let times = [(json!({}), OVER), (json!({"within_ms": 2_000}), OVER), (json!({"within_ms": 3_000}), 4_950), (json!({"within_ms": 1_200}), 3_150), (json!({"within_ms": 60_000}), 4_950), (json!({"within_ms": 0}), 2_905)];
    for (within, over) in times {
        let ended = || {
            let mut call = Call::new("en", "ar", &[]);
            let mut data = within.clone();
            data["every_line"] = json!(true);
            call.put(0, "translates", data);
            call.live(LINE, Some(OWN));
            call.end_with(LINE, "en", Some(OWN));
            call
        };
        // The last moment, and one after it.
        for (at, text) in [(over - 10, BETTER), (over + 1, OWN)] {
            let mut call = ended();
            if at > 2_900 {
                call.heard(2_900, LINE);
            }
            says(&mut call, at, LINE, BETTER);
            if at < 2_900 {
                call.heard(2_900, LINE);
            }
            only(&mut call, text);
            assert_eq!(call.keeper.counts().every_line.late, u64::from(text == OWN), "{within}, {at}");
        }
    }
}

/// New words have the same time for their own answer, counted from their question, and the way there and back.
#[test]
fn new_words_wait_as_long_for_theirs() {
    let (old, new, own) = ("Please send the paper to our office.", "Please send the papers to our office.", "من فضلك أرسل الورقة إلى مكتبنا.");
    for (within_ms, over) in [(2_000, 2_900 + 2_500), (3_000, 2_900 + 3_500)] {
        let mut call = Call::new("en", "ar", &[]);
        call.put(0, "translates", json!({"every_line": true, "within_ms": within_ms}));
        call.live(old, Some(own));
        call.end_with(old, "en", Some(own));
        call.put(2_900, "settled", json!({"line_id": "them-1", "made_from": old, "shown": {"text": new, "from": "ear2"}, "ears": 1, "ear2": {"ms": 900, "agrees": false}, "facts": []}));
        call.until(over - 1);
        assert_eq!((call.asked.len(), call.keeper.counts().every_line.late), (2, 0), "{within_ms}");
        call.until(over);
        assert_eq!(call.keeper.counts().every_line.late, 1, "{within_ms}");
    }
}

#[test]
fn too_late_down_or_gone_leaves_the_words_of_ear_1_without_a_mark() {
    // Never an answer, and one that comes when the time is over.
    for late in [None, Some(OVER + 1), Some(5_000), Some(9_000)] {
        let mut call = ended();
        call.heard(2_900, LINE);
        call.until(OVER - 1);
        assert_eq!(stands(&call), (OWN, false));
        call.until(OVER);
        assert_eq!(stands(&call), (OWN, true));
        if let Some(late) = late {
            says(&mut call, late, LINE, BETTER);
        }
        only(&mut call, OWN);
        assert_eq!((call.asked.len(), call.keeper.counts().every_line.late), (1, 1));
    }
    // The relay says that nothing comes: nobody waits for the rest of the time.
    for at in [2_300, 3_100] {
        let mut call = ended();
        if at < 2_900 {
            nobody(&mut call, at, LINE);
            call.heard(2_900, LINE);
        } else {
            call.heard(2_900, LINE);
            nobody(&mut call, at, LINE);
        }
        assert_eq!(stands(&call), (OWN, true));
        only(&mut call, OWN);
        assert_eq!((call.asked.len(), call.keeper.counts().every_line.nobody), (1, 1));
    }
    // The connection breaks, before the line is settled and after it.
    for at in [2_300, 3_100] {
        let mut call = ended();
        if at > 2_900 {
            call.heard(2_900, LINE);
        }
        call.put(at, "relay", json!("away"));
        assert_eq!(stands(&call), (OWN, true), "{at}");
        call.put(at + 300, "relay", json!("on"));
        says(&mut call, at + 400, LINE, BETTER);
        only(&mut call, OWN);
        assert_eq!(call.asked.len(), 1, "nobody asks for a line that is finished");
    }
}

/// What is no translation at all. Nobody reads a word of it, and ear 1's stands there without a mark.
#[test]
fn what_is_no_translation_nobody_reads() {
    let refused = [
        ("another language", "قیمت 4000 ریال ہے اور ہم پیر کو پہنچا دیں گے۔"),
        ("the line itself", LINE),
        ("half of it", "السعر 4000"),
        ("a remark in front", "بالتأكيد! إليك الترجمة المطلوبة للسطر من المكالمة كما طلبت مني بالضبط: السعر 4000 ريال، والتسليم يوم الاثنين. هل تريد أن أترجم شيئا آخر؟"),
        ("its own thoughts", "Wait, the instruction says to translate this line: السعر 4000 ريال، والتسليم يوم الاثنين."),
        ("nothing", " "),
    ];
    for (what, text) in refused {
        for at in [2_500, 3_300] {
            let mut call = ended();
            if at < 2_900 {
                says(&mut call, at, LINE, text);
                call.heard(2_900, LINE);
            } else {
                call.heard(2_900, LINE);
                says(&mut call, at, LINE, text);
            }
            assert_eq!(stands(&call), (OWN, true), "{what}: nobody waits any longer");
            assert_eq!((call.asked.len(), call.keeper.counts().every_line.refused), (1, 1), "{what}");
            only(&mut call, OWN);
        }
    }
}

/// What our check does not like stays there with the mark. Of 800 hard lines it did not like 221, and 151 to 191 of those were right:
/// what ear 1 had for them was wrong more often (28 December 2026).
#[test]
fn what_our_own_check_does_not_like_stands_there_with_the_mark() {
    let doubted = [
        ("another number", WRONG),
        ("another day", "السعر 4000 ريال، والتسليم يوم الثلاثاء."),
        ("a not that nobody said", "السعر ليس 4000 ريال، والتسليم يوم الاثنين."),
        ("a day too few", "السعر 4000 ريال وسوف نقوم بالتسليم لكم."),
    ];
    for (what, text) in doubted {
        for at in [2_500, 3_300] {
            let mut call = ended();
            if at < 2_900 {
                says(&mut call, at, LINE, text);
                assert_eq!(stands(&call), (OWN, false), "{what}: before the line is settled nothing jumps");
                call.heard(2_900, LINE);
            } else {
                call.heard(2_900, LINE);
                says(&mut call, at, LINE, text);
            }
            // Ear 1's own one may come once more: it never takes its place.
            call.own(at + 900, OWN);
            call.until(20_000);
            assert_eq!((stands(&call), read(&call)), ((text, true), vec![text]), "{what}");
            assert!(is_marked(call.now()) && !came_through(&call, text), "{what}");
            let counts = call.keeper.counts().every_line;
            assert_eq!((call.asked.len(), counts.marked, counts.taken, counts.refused), (1, 1, 0, 0), "{what}");
        }
    }
}

/// Two models are asked at the same moment, and the second one stands in for the first.
#[test]
fn the_second_model_stands_in_when_the_first_is_late_down_or_doubted() {
    const OTHER: &str = "السعر 4000 ريال ونقوم بالتسليم يوم الاثنين.";
    // In time and right: the first one, whichever comes first. Nobody hears of the other one.
    for (one, two) in [(2_300, 2_600), (2_600, 2_300), (3_100, 2_500), (3_100, 3_300), (3_300, 3_100)] {
        let mut call = ended();
        let mut moves = [(one, 0), (two, 1), (2_900, 2)];
        moves.sort_unstable();
        for (at, what) in moves {
            match what {
                0 => first(&mut call, at, BETTER, two > one),
                1 => stand_in(&mut call, at, OTHER, one > two),
                _ => call.heard(at, LINE),
            }
        }
        only(&mut call, BETTER);
        let counts = call.keeper.counts().every_line;
        assert_eq!((counts.taken, counts.stood_in), (1, 0), "{one} {two}");
    }
    // The first one is late, and never comes, is down, or our check does not like it: before the line is settled and after it.
    for at in [2_400, 3_100] {
        for what in ["late", "down", "doubted", "doubted first", "no translation"] {
            let mut call = ended();
            if at > 2_900 {
                call.heard(2_900, LINE);
            }
            match what {
                "late" => stand_in(&mut call, at, OTHER, true),
                "down" => {
                    stand_in(&mut call, at, OTHER, true);
                    nobody(&mut call, at + 100, LINE);
                }
                "doubted" => {
                    stand_in(&mut call, at, OTHER, true);
                    first(&mut call, at + 100, WRONG, false);
                }
                "doubted first" => {
                    first(&mut call, at, WRONG, true);
                    assert_ne!(stands(&call).0, WRONG, "the other one may be right");
                    stand_in(&mut call, at + 100, OTHER, false);
                }
                _ => {
                    first(&mut call, at, LINE, true);
                    stand_in(&mut call, at + 100, OTHER, false);
                }
            }
            if at < 2_900 {
                call.heard(2_900, LINE);
            }
            if what == "late" {
                call.until(OVER - 1);
                assert_eq!(stands(&call), (OWN, false), "{what} {at}");
                call.until(OVER);
            }
            assert_eq!(stands(&call), (OTHER, true), "{what} {at}");
            only(&mut call, OTHER);
            let counts = call.keeper.counts().every_line;
            assert_eq!((call.asked.len(), counts.taken, counts.stood_in, counts.late), (1, 1, 1, 0), "{what} {at}");
        }
    }
    // Our check likes neither: the first one stands there with the mark, and a third one is not asked.
    for own in [OWN, WRONG] {
        let mut call = call();
        call.live(LINE, Some(own));
        call.end_with(LINE, "en", Some(own));
        call.heard(2_900, LINE);
        stand_in(&mut call, 3_000, "السعر 7000 ريال، والتسليم يوم الاثنين.", true);
        first(&mut call, 3_100, "السعر 6000 ريال، والتسليم يوم الاثنين.", false);
        call.until(20_000);
        assert_eq!((stands(&call), is_marked(call.now())), (("السعر 6000 ريال، والتسليم يوم الاثنين.", true), true));
        assert_eq!((call.asked.len(), call.keeper.counts().every_line.marked), (1, 1));
    }
}

/// A right one that comes when the time is over takes the place of a line with a mark, and of no other: two that are both right for our
/// check say the same numbers, days, names and "not". Six seconds after the line it is too late for that too.
#[test]
fn a_late_one_takes_only_the_place_of_a_line_with_a_mark() {
    for (own, spare, at, wanted) in [
        (OWN, None, 4_800, (OWN, false)),
        (OWN, Some(WRONG), 4_800, (BETTER, false)),
        (OWN, Some("السعر 4000 ريال ونقوم بالتسليم يوم الاثنين."), 4_800, ("السعر 4000 ريال ونقوم بالتسليم يوم الاثنين.", false)),
        (WRONG, None, 4_800, (BETTER, false)),
        (OWN, Some(WRONG), 7_900, (BETTER, false)),
        (OWN, Some(WRONG), 8_100, (WRONG, true)),
    ] {
        let mut call = call();
        call.live(LINE, Some(own));
        call.end_with(LINE, "en", Some(own));
        call.heard(2_900, LINE);
        if let Some(spare) = spare {
            stand_in(&mut call, 3_000, spare, true);
        }
        call.until(OVER + 10);
        assert!(stands(&call).1);
        first(&mut call, at, BETTER, false);
        call.until(20_000);
        assert_eq!((stands(&call), is_marked(call.now())), ((wanted.0, true), wanted.1), "{own} {spare:?} {at}");
    }
    // Neither does one that our check does not like, or one for words that the line has no more.
    for (text, made_from) in [("السعر 6000 ريال، والتسليم يوم الاثنين.", LINE), (BETTER, "The price is 4000 riyals.")] {
        let mut call = ended();
        call.heard(2_900, LINE);
        stand_in(&mut call, 3_000, WRONG, true);
        call.until(OVER + 10);
        says(&mut call, 4_800, made_from, text);
        call.until(20_000);
        assert_eq!((stands(&call), is_marked(call.now())), ((WRONG, true), true));
    }
}

/// Ear 1's own one has the mistake: today a second engine is asked and the line may keep a mark. Here the model was asked already.
#[test]
fn the_model_repairs_what_ear_1_got_wrong_and_nobody_else_is_asked() {
    for own in [WRONG, "السعر 4000 ريال ونسلم."] {
        for at in [2_500, 3_300] {
            let mut call = call();
            call.live(LINE, Some(own));
            call.end_with(LINE, "en", Some(own));
            if at > 2_900 {
                call.heard(2_900, LINE);
            }
            says(&mut call, at, LINE, BETTER);
            if at < 2_900 {
                call.heard(2_900, LINE);
            }
            only(&mut call, BETTER);
            assert_eq!(call.asked.len(), 1);
        }
    }
}

/// Neither of the two is right, or nobody answers for a wrong one: the second engine is asked, as it is without the switch. Until it says
/// something the model's text stands there, or ear 1's when there is none, and each has its mark.
#[test]
fn when_both_are_wrong_the_second_engine_is_asked_as_today() {
    const NOT_RIGHT: &str = "السعر 6000 ريال، والتسليم يوم الاثنين.";
    let wrong = |call: &mut Call| {
        call.end_with(LINE, "en", Some(WRONG));
        call.heard(2_900, LINE);
    };
    let (sent, asked) = as_today(wrong);
    let mark = &sent.last().unwrap()["data"]["line"]["translation"];
    assert!(is_marked(&sent.last().unwrap()["data"]["line"]));
    for (at, answer) in [(2_500, Some(NOT_RIGHT)), (3_300, Some(NOT_RIGHT)), (3_300, None), (9_999, None)] {
        let mut call = call();
        call.end_with(LINE, "en", Some(WRONG));
        let then = |call: &mut Call| match answer {
            Some(text) => says(call, at, LINE, text),
            None if at < 9_000 => nobody(call, at, LINE),
            None => {}
        };
        if at < 2_900 {
            then(&mut call);
        }
        call.heard(2_900, LINE);
        if at > 2_900 {
            then(&mut call);
        }
        call.until(OVER + 1);
        assert_eq!(call.asked.len(), 2, "{at}");
        assert_eq!(serde_json::to_value(&call.asked[1]).unwrap(), asked[0], "{at}");
        match answer {
            Some(text) => assert_eq!((stands(&call), is_marked(call.now())), ((text, true), true), "{at}"),
            None => assert_eq!(&call.now()["translation"], mark, "{at}"),
        }
        // Another wrong one changes nothing. A right one stands there as today.
        call.answer(OVER + 500, LINE, if at == 2_500 { "السعر 8000 ريال، والتسليم يوم الاثنين." } else { BETTER });
        match at {
            2_500 => assert_eq!((stands(&call), is_marked(call.now())), ((NOT_RIGHT, true), true)),
            _ => assert_eq!((stands(&call), is_marked(call.now())), ((BETTER, true), false), "{at}"),
        }
    }
}

/// Ear 2 heard another day. That is a question for our user, and the translation has it too: never one sure day.
#[test]
fn an_answer_for_other_words_never_lands_under_the_line() {
    const NEW: &str = "The price is 4000 riyals and we deliver on Sunday.";
    const NEW_TEXT: &str = "السعر 4000 ريال، والتسليم يوم الأحد.";
    let mut call = ended();
    // Ear 1's words stay, and nobody is asked about words that do not stand there.
    call.heard(2_900, NEW);
    assert_eq!(call.now()["shown"]["text"], LINE);
    assert_eq!(call.asked.iter().map(|job| job.text.as_str()).collect::<Vec<_>>(), [LINE]);
    says(&mut call, 3_000, NEW, NEW_TEXT);
    nobody(&mut call, 3_050, NEW);
    assert_ne!(stands(&call).0, NEW_TEXT);
    says(&mut call, 3_100, LINE, BETTER);
    call.until(20_000);
    assert_eq!(stands(&call), ("السعر 4000 ريال، والتسليم يوم الاثنين أو الأحد؟.", true), "the answer for the words that stand there counts");
}

/// Ear 2's words take the place of ear 1's: the answer for the old ones never stands under them, and the new ones are asked for.
#[test]
fn new_words_get_a_new_answer_or_the_old_way() {
    let (old, new) = ("Please send the paper to our office.", "Please send the papers to our office.");
    for answer in [Some("من فضلك أرسل الأوراق إلى مكتبنا."), None] {
        let mut call = call();
        call.live(old, Some("من فضلك أرسل الورقة إلى مكتبنا."));
        call.end_with(old, "en", Some("من فضلك أرسل الورقة إلى مكتبنا."));
        let heard = json!({"line_id": "them-1", "made_from": old, "shown": {"text": new, "from": "ear2"}, "ears": 1, "ear2": {"ms": 900, "agrees": false}, "facts": []});
        call.put(2_900, "settled", heard);
        assert_eq!(call.now()["shown"]["text"], new);
        assert_eq!(call.asked.iter().map(|job| (job.text.as_str(), job.every_line)).collect::<Vec<_>>(), [(old, true), (new, true)]);
        // The first answer comes only now, and so does the word that nobody has one.
        says(&mut call, 2_950, old, "من فضلك أرسل الورقة إلى مكتبنا اليوم.");
        nobody(&mut call, 2_960, old);
        assert!(!stands(&call).1, "it waits for the new one");
        match answer {
            Some(text) => {
                says(&mut call, 3_200, new, text);
                assert_eq!(stands(&call), (text, true));
                assert_eq!(call.asked.len(), 2);
            }
            // Then the one that is asked today is asked.
            None => {
                nobody(&mut call, 3_200, new);
                let last = call.asked.last().unwrap();
                assert_eq!((call.asked.len(), last.text.as_str(), last.every_line, last.again), (3, new, false, false));
            }
        }
    }
}

#[test]
fn an_answer_that_comes_twice_is_one_answer() {
    let mut call = ended();
    call.heard(2_900, LINE);
    says(&mut call, 3_000, LINE, BETTER);
    let count = call.sent.len();
    says(&mut call, 3_050, LINE, BETTER);
    says(&mut call, 3_100, LINE, OWN);
    assert_eq!(call.sent.len(), count);
    only(&mut call, BETTER);
}

#[test]
fn nobody_is_asked_for_a_yes_or_while_the_relay_is_away() {
    let mut yes = call();
    yes.end_with("Thank you.", "en", Some("شكرا."));
    yes.until(20_000);
    assert_eq!(yes.asked.len(), 0);
    assert_eq!(stands(&yes).0, "شكرا.");

    let mut away = call();
    away.put(1_000, "relay", json!("away"));
    away.end_with(LINE, "en", Some(OWN));
    assert_eq!((away.asked.len(), stands(&away)), (0, (OWN, true)));
}

#[test]
fn a_switch_that_goes_off_in_the_call_leaves_the_next_line_as_today() {
    let mut call = call();
    call.put(1_000, "translates", json!({"every_line": false}));
    call.end_with(LINE, "en", Some(OWN));
    assert_eq!((call.asked.len(), stands(&call)), (0, (OWN, true)));

    // The one that is open is answered or not, and never stays open.
    let mut call = ended();
    call.put(2_200, "translates", json!({"every_line": false}));
    call.heard(2_900, LINE);
    only(&mut call, OWN);
}

/// The call ends while the model is at work.
#[test]
fn nothing_is_open_when_the_call_ends() {
    for at in [2_200, 3_000] {
        let mut call = ended();
        if at > 2_900 {
            call.heard(2_900, LINE);
        }
        call.put(at, "call", json!({"state": "ended"}));
        assert_eq!(stands(&call), (OWN, true), "{at}");
        assert_eq!(call.keeper.next_ms(), None);
    }
}

/// Every wrong translation of the shared tables as the model's answer, beside a right one of ear 1 and alone: none is ever read as
/// finished without a mark. And the right ones are taken.
#[test]
fn no_wrong_one_of_the_tables_comes_through() {
    let tables = [include_str!("../../madad-core/data/translation_cases.json"), include_str!("../../madad-translate/data/translation_cases.json")];
    let (mut wrong, mut right, mut taken, mut through) = (0, 0, 0, Vec::new());
    for case in tables.iter().flat_map(|table| cases(table)) {
        let (row, answer) = (case.of(), case.translation());
        for own in [None, case.other.as_deref()].into_iter().take(1 + usize::from(case.other.is_some())) {
            for at in [2_300, 3_100] {
                let mut call = Call::new(row.from, row.to, &row.names);
                call.put(0, "translates", json!({"every_line": true}));
                call.end_with(row.line, row.from, own);
                let made_from = call.now()["shown"]["text"].as_str().unwrap().to_string();
                if at > 2_900 {
                    call.heard(2_900, row.line);
                }
                says(&mut call, at, &made_from, answer);
                if at < 2_900 {
                    call.heard(2_900, row.line);
                }
                call.until(20_000);
                assert_eq!(call.now()["translation"]["state"], "settled", "{}", case.id());
                if case.is_right() {
                    right += 1;
                    taken += usize::from(stands(&call).0 == answer && !is_marked(call.now()));
                } else {
                    wrong += 1;
                    through.extend(came_through(&call, answer).then(|| format!("{} at {at}{}", case.id(), if own.is_some() { " beside a right one" } else { "" })));
                }
            }
        }
    }
    println!("{} of {wrong} wrong ones came through, {taken} of {right} right ones were taken", through.len());
    assert!(wrong > 400 && right > 300);
    assert!(through.is_empty(), "{through:?}");
    assert!(taken * 100 >= right * 85, "{taken} of {right}");
}

/// Those three of which our own check says itself that it cannot see the mistake: beside a right text of ear 1 they never come through.
#[test]
fn what_our_check_cannot_see_does_not_push_a_right_one_away() {
    for (case, right) in unseen(include_str!("../../madad-core/data/translation_cases.json")) {
        let (row, answer) = (case.of(), case.translation());
        for at in [2_300, 3_100] {
            let mut call = Call::new(row.from, row.to, &row.names);
            call.put(0, "translates", json!({"every_line": true}));
            call.end_with(row.line, row.from, Some(&right));
            if at > 2_900 {
                call.heard(2_900, row.line);
            }
            says(&mut call, at, row.line, answer);
            if at < 2_900 {
                call.heard(2_900, row.line);
            }
            call.until(20_000);
            assert_eq!((stands(&call), is_marked(call.now())), ((right.as_str(), true), false), "{} at {at}", case.id());
            assert!(!came_through(&call, answer), "{} at {at}", case.id());
        }
    }
}

/// The relay passes the rights of the ticket on. Only when that is news does the record hear of it.
#[test]
fn the_right_in_the_ticket_is_the_switch() {
    let ready = |rights: Value| json!({"type": "ready", "call": "c_1", "resumed": true, "rights": rights, "sound": true}).to_string();
    let told = |says: Vec<Says>| -> Vec<Value> {
        let texts = says.into_iter().filter_map(|says| if let Says::Result(text) = says { serde_json::from_str::<Value>(&text).ok() } else { None });
        texts.filter(|text| text["in"] == "translates").collect()
    };
    let mut way = Way::new("c_1".into(), 0);
    way.ready(0, &ready(json!(["ear2", "translate"])));
    assert_eq!(told(way.heard(&ready(json!(["ear2", "translate"])))), Vec::<Value>::new());
    // Without the translation itself it is nothing.
    assert_eq!(told(way.heard(&ready(json!(["every_line"])))), Vec::<Value>::new());
    let on = ready(json!(["translate", "every_line"]));
    assert_eq!(told(way.heard(&on)), [json!({"in": "translates", "data": {"every_line": true}})]);
    assert_eq!(told(way.heard(&on)), Vec::<Value>::new());
    let ticket = json!({"type": "ticket", "call": "c_1", "rights": ["translate"], "sound": true}).to_string();
    assert_eq!(told(way.heard(&ticket)), [json!({"in": "translates", "data": {"every_line": false}})]);
    // And how long a line waits, each time that it changes. Without the right it is nothing.
    let timed = |rights: Value, ms: u64| json!({"type": "ticket", "call": "c_1", "rights": rights, "every_line_ms": ms, "sound": true}).to_string();
    let both = json!(["translate", "every_line"]);
    assert_eq!(told(way.heard(&timed(json!(["translate"]), 2_000))), Vec::<Value>::new());
    assert_eq!(told(way.heard(&timed(both.clone(), 2_000))), [json!({"in": "translates", "data": {"every_line": true, "within_ms": 2_000}})]);
    assert_eq!(told(way.heard(&timed(both.clone(), 2_000))), Vec::<Value>::new());
    assert_eq!(told(way.heard(&timed(both, 2_600))), [json!({"in": "translates", "data": {"every_line": true, "within_ms": 2_600}})]);

    // What comes of a job says that it was one of these, and about which words.
    let one = |message: Value| match way.heard(&message.to_string()).pop() {
        Some(Says::Result(text)) => serde_json::from_str::<Value>(&text).unwrap()["data"].clone(),
        _ => panic!("no result"),
    };
    let mut one = one;
    let result = json!({"type": "result", "call": "c_1", "of": "translation", "line_id": "them-1", "text": LINE, "data": {"text": OWN, "again": false, "by": "gpt-6-luna", "every_line": true}});
    assert_eq!(one(result), json!({"line_id": "them-1", "made_from": LINE, "text": OWN, "again": false, "by": "gpt-6-luna", "every_line": true}));
    let nobody = json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "them-1", "every_line": true, "text": LINE});
    assert_eq!(one(nobody), json!({"line_id": "them-1", "every_line": true, "made_from": LINE}));
    let today = json!({"type": "not_here", "call": "c_1", "do": "translate", "line_id": "them-1"});
    assert_eq!(one(today), json!({"line_id": "them-1"}));
}

/// A line with two amounts, and ear 1 has it right. The model has every number right and the wrong one pays, or it is before and not after:
/// no number says so. Ear 1's text stays, whoever comes first, with one model and with two.
#[test]
fn who_pays_what_never_changes_places_without_a_mark() {
    let turned = [
        ("en-ar", "You pay 5000 riyals and we pay 3000 riyals.", "تدفعون 5000 ريال ونحن ندفع 3000 ريال.", "نحن ندفع 5000 ريال وتدفعون 3000 ريال."),
        ("en-ur", "You pay 5000 riyals and we pay 3000 riyals.", "آپ 5000 ریال دیں گے اور ہم 3000 ریال دیں گے۔", "ہم 5000 ریال دیں گے اور آپ 3000 ریال دیں گے۔"),
        ("ar-en", "تدفعون 5000 ريال ونحن ندفع 3000 ريال.", "You pay 5000 riyals and we pay 3000 riyals.", "We pay 5000 riyals and you pay 3000 riyals."),
        ("ur-en", "آپ 5000 ریال دیں گے اور ہم 3000 ریال دیں گے۔", "You pay 5000 riyals and we pay 3000 riyals.", "We pay 5000 riyals and you pay 3000 riyals."),
        ("en-ur", "5000 riyals before the work and 3000 riyals after it.", "کام سے پہلے 5000 ریال اور بعد میں 3000 ریال۔", "کام کے بعد 5000 ریال اور پہلے 3000 ریال۔"),
        // Who gets it and who owes it.
        ("ar-en", "دفعوا لنا 5000 ريال في مايو و3000 ريال في يونيو.", "We were paid 5000 riyals in May and 3000 riyals in June.", "We paid 5000 riyals in May and 3000 riyals in June."),
        ("ar-en", "لنا 5000 ريال، منها 3000 هذا الشهر.", "We are owed 5000 riyals, 3000 of it this month.", "We owe 5000 riyals, 3000 of it this month."),
        ("en-ar", "You owe us 5000 riyals, 3000 of it this month.", "لنا عليكم 5000 ريال، منها 3000 هذا الشهر.", "علينا لكم 5000 ريال، منها 3000 هذا الشهر."),
        ("en-ur", "You owe us 5000 riyals, 3000 of it this month.", "آپ پر ہمارے 5000 ریال ہیں، ان میں سے 3000 اس مہینے۔", "آپ کے ہم پر 5000 ریال ہیں، ان میں سے 3000 اس مہینے۔"),
        ("en-ur", "You will give us 5000 riyals now and 3000 riyals later.", "آپ ہمیں 5000 ریال ابھی اور 3000 ریال بعد میں دیں گے۔", "آپ کو ہم 5000 ریال ابھی اور 3000 ریال بعد میں دیں گے۔"),
        // With one amount.
        ("ar-en", "تدفعون 5000 ريال ونحن ندفع 30%.", "You pay 5000 riyals and we pay 30%.", "We pay 5000 riyals and you pay 30%."),
        ("ar-en", "تدفعون 5000 ريال ونحن نبدأ يوم الاثنين.", "You pay 5000 riyals and we start on Monday.", "We pay 5000 riyals and you start on Monday."),
        ("en-ar", "You owe us 5000 riyals.", "لنا عليكم 5000 ريال.", "علينا لكم 5000 ريال."),
        ("ur-en", "آپ ہمیں 5000 ریال دیں گے۔", "You will give us 5000 riyals.", "We will give you 5000 riyals."),
        ("en-ar", "I will pay 5000 riyals.", "سأدفع 5000 ريال.", "ستدفع 5000 ريال."),
        ("en-ur", "I will pay 5000 riyals.", "میں 5000 ریال دوں گا۔", "آپ 5000 ریال دیں گے۔"),
        ("ar-en", "ما ندفع 5000 ريال.", "We don't pay 5000 riyals.", "You don't pay 5000 riyals."),
        ("ar-en", "بتفوترونا 5000 ريال.", "You will invoice us 5000 riyals.", "We will invoice you 5000 riyals."),
    ];
    let mut wrong = Vec::new();
    for (way, line, right, swapped) in turned {
        let (from, to) = way.split_once('-').unwrap();
        for own_at in [2_100, 2_400, 3_400] {
            for models in [&["claude-sonnet-5-6"][..], &["claude-sonnet-5-6", "gpt-6-luna"][..]] {
                let mut call = Call::new(from, to, &[]);
                call.put(0, "translates", json!({"every_line": true}));
                call.end_with(line, from, (own_at == 2_100).then_some(right));
                let answer = |n: usize| json!({"line_id": "them-1", "made_from": line, "text": swapped, "again": false, "by": models[n], "every_line": true, "stands_in": n > 0, "more": n + 1 < models.len()});
                if own_at == 2_400 {
                    call.own(own_at, right);
                }
                for n in 0..models.len() {
                    call.put(2_700 + 100 * n as u64, "translation", answer(n));
                }
                if own_at == 3_400 {
                    call.own(own_at, right);
                }
                call.until(20_000);
                let now = call.now();
                if now["translation"]["text"] != right && !is_marked(now) {
                    wrong.push(format!("{way}, ear 1 at {own_at}, {} models: {}", models.len(), now["translation"]["text"]));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "5,0600" is no number that anybody can read, and the other ear wrote 5,600. The fact has the only value there is, says that it stands in no
/// text, and asks: it is never sure. With and without the model.
#[test]
fn a_number_that_one_ear_wrote_as_nobody_can_read_it_has_the_value_of_the_other() {
    let (line, own) = ("السعر 5,0600 درهم بدون تركيب.", "The price is 5,0600 dirhams without installation.");
    for every_line in [false, true] {
        for (one, two) in [(line, "السعر 5,600 درهم بدون تركيب."), ("السعر 5,600 درهم بدون تركيب.", line)] {
            let mut call = Call::new("ar", "en", &[]);
            call.put(0, "translates", json!({"every_line": every_line}));
            call.end_with(one, "ar", Some(own));
            call.heard(2_600, two);
            call.until(20_000);
            let mut seen = 0;
            for kind in ["line.final", "line.settled", "line.translation", "fact.checking", "fact.ask", "fact.not_checked"] {
                for fact in call.lines(kind).flat_map(|line| line["facts"].as_array().into_iter().flatten()).filter(|fact| fact["kind"] == "amount") {
                    let readings = fact["readings"].as_array().unwrap();
                    let has_one = readings.iter().any(|reading| reading["value"] == 5_600);
                    assert_eq!(fact["value"] == 5_600, has_one, "{kind}: {fact}");
                    if readings.len() > 1 {
                        seen += 1;
                        assert_ne!(fact["state"], "clear", "{kind}: {fact}");
                        let is_missing = one == line;
                        assert_eq!(fact["missing"].as_array().is_some_and(|texts| texts.contains(&json!("heard"))), is_missing, "{kind}: {fact}");
                    }
                }
            }
            assert!(seen > 0 && call.now()["state"] != "clear", "{}", call.now());
        }
    }
}

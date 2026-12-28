//! Our yes when they have said something since they asked: "Can you do 4,000?" · "Not the website, the app." · "Okay, 4,000." No list of words can
//! tell what our "okay" is a yes to then, so only the first look decides, in whatever order its answers come (docs/MADAD_CHECKS.md, section 8, point 7).

mod talk;

use madad_checks::{Checks, Look, LookId, LookQuestion, Out, Step, Tap};
use madad_record::record::State;
use serde_json::{Value, json};
use talk::{answer, asked, json as sent, later, line, open_call};

const ASKS: &str = "Can you do 4,000 riyals for the website?";
const CARD: &str = "card-them-1-1";

/// One line of a talk: its id, its words, and what the first look answers. `None`: it never does.
type Turn = (&'static str, &'static str, Option<Value>);

fn wish(topic: &str) -> Option<Value> {
    let mut wish = answer("question", &[("f1", topic)]);
    wish["facts"][0]["stance"] = json!("wish");
    Some(wish)
}

fn said() -> Option<Value> {
    Some(answer("statement", &[]))
}

/// Our line says yes to these wishes.
fn yes_to(wishes: &[&str]) -> Option<Value> {
    let mut yes = answer("accept", &[]);
    yes["yes_to"] = json!(wishes);
    Some(yes)
}

/// A line as it is finished, or as it is heard again (`rev`). `looks`: what the first look answers when its question holds these words, the first
/// that fits. Lines come in the order in which they are finished, and that is not always the order in which they began.
struct Heard {
    id: &'static str,
    start_ms: u64,
    rev: u32,
    state: State,
    text: &'static str,
    looks: Vec<(&'static str, Option<Value>)>,
}

fn in_turn(talk: &[Turn]) -> Vec<Heard> {
    let heard = |(n, (id, text, look)): (usize, &Turn)| Heard { id, start_ms: 1_000 + 2_000 * n as u64, rev: 1, state: State::Clear, text, looks: vec![("", look.clone())] };
    talk.iter().enumerate().map(heard).collect()
}

/// All that is asked about one line: what was said before it, the line, and the wishes.
fn whole(question: &LookQuestion) -> String {
    [question.topics().concat(), question.lines().concat(), question.call()].concat()
}

/// The cards that stand at the end, whether there ever was one, and how often anybody was asked.
struct End {
    open: Vec<String>,
    had_one: bool,
    asked: usize,
}

/// `comes[i]`: behind which line the answer about line i comes. Its own line: within 1.2 seconds. The number of lines: when all has been said.
fn play(talk: &[Heard], comes: &[usize]) -> End {
    let mut checks = open_call();
    let (mut out, mut asked): (Vec<Out>, usize) = (Vec::new(), 0);
    let mut waiting: Vec<(usize, LookId)> = Vec::new();
    for now in 0..=talk.len() {
        if let Some(Heard { id, start_ms, rev, state, text, .. }) = talk.get(now) {
            let (step, more) = checks.line(&later(&line(id, *start_ms, text), *rev, *state));
            out.extend(more);
            if let Step::Look(look) = step {
                waiting.push((now, look));
                asked += 1;
                if comes[now] > now {
                    out.extend(checks.not_yet(&waiting[waiting.len() - 1].1));
                }
            }
        }
        loop {
            for look in checks.ask_again() {
                let at = talk.iter().take(now + 1).rposition(|heard| heard.id == look.line_id).expect("a line that was said");
                asked += 1;
                if comes[at] > now {
                    out.extend(checks.not_yet(&look));
                }
                waiting.push((at, look));
            }
            waiting.sort_by_key(|(at, _)| *at);
            let Some(next) = waiting.iter().position(|(at, _)| comes[*at] <= now) else { break };
            let (at, look) = waiting.remove(next);
            // Its line has other words now, or another question.
            let Some(question) = checks.question(&look).map(|question| whole(&question)) else { continue };
            let (_, answer) = talk[at].looks.iter().find(|(words, _)| question.contains(words)).expect("an answer");
            out.extend(match answer.clone() {
                Some(mut answer) => {
                    // A model names no wish that it was not given: one that has its card already is in no question.
                    answer["yes_to"].as_array_mut().expect("a list").retain(|wish| question.contains(&format!("\"w\":{wish}")));
                    checks.look(&look, Look::new(answer))
                }
                None => checks.no_look(&look),
            });
        }
    }
    let words = || talk.iter().map(|heard| heard.text).collect::<Vec<_>>();
    assert_eq!(checks.counts().lies, 0, "{:?}", words());
    assert!(asked <= 2 * talk.len(), "{asked} questions: {:?}", words());
    let mut end = End { open: Vec::new(), had_one: false, asked };
    for one in sent(out) {
        let id = |of: &Value| of["id"].as_str().expect("an id").to_owned();
        if let Some(card) = one.get("card") {
            let id = id(&card["item"]);
            end.had_one = true;
            end.open.retain(|open| *open != id);
            end.open.push(id);
        } else if let Some(gone) = one.get("gone") {
            end.open.retain(|open| *open != id(gone));
        }
    }
    end
}

/// Every order in which the answers can come.
fn orders(lines: usize) -> Vec<Vec<usize>> {
    (0..lines).fold(vec![Vec::new()], |orders, at| orders.iter().flat_map(|order| (at..=lines).map(move |comes| [&order[..], &[comes]].concat())).collect())
}

/// The talk ends the same way in every order. The answer: what is wrong with it.
fn wrong(talk: &[Turn], has_the_card: bool) -> Option<String> {
    wrong_as_heard(&in_turn(talk), if has_the_card { Card::Comes } else { Card::Never })
}

#[derive(Clone, Copy, PartialEq, Debug)]
enum Card {
    Comes,
    /// It may have stood there for a moment.
    IsGone,
    Never,
}

fn wrong_as_heard(talk: &[Heard], card: Card) -> Option<String> {
    let is_right = |end: &End| match card {
        Card::Comes => end.open == [CARD],
        Card::IsGone => end.open.is_empty(),
        Card::Never => !end.had_one,
    };
    let orders = orders(talk.len());
    let bad: Vec<&Vec<usize>> = orders.iter().filter(|order| !is_right(&play(talk, order))).collect();
    let words: Vec<(&str, &str)> = talk.iter().map(|heard| (heard.id, heard.text)).collect();
    (!bad.is_empty()).then(|| format!("not {card:?} in {} of {} orders, such as {:?}: {words:?}, read as {:?}", bad.len(), orders.len(), bad[0], yeses(talk)))
}

/// What our last line is read as, for the message.
fn yeses(talk: &[Heard]) -> Vec<String> {
    let ours = talk.iter().rfind(|heard| heard.id.starts_with("me"));
    ours.into_iter().flat_map(|heard| &heard.looks).map(|(_, look)| look.as_ref().map_or("nothing".into(), |look| look["yes_to"].to_string())).collect()
}

/// They want it for another thing.
const ANOTHER: [&str; 22] = [
    "Sorry, I meant the app.",
    "No, I mean for the app.",
    "Sorry, I meant the logo.",
    "That was the app price.",
    "I need it for the app.",
    "Not the website, the app.",
    "No, not for the website, for the app.",
    "Not for the website, sorry, for the app.",
    "Actually, for the logo.",
    "Wait, that is for the logo.",
    "The app, I mean.",
    "I was thinking of the other project.",
    "معذرة، أقصد التطبيق.",
    "مو الموقع، التطبيق.",
    "لا، مو للموقع، للتطبيق.",
    "أتكلم عن التطبيق.",
    "أقصد الشعار.",
    "معذرت، میرا مطلب ایپ تھا۔",
    "ویب سائٹ نہیں، ایپ کے لیے۔",
    "Website nahi, app ke liye.",
    "Main app ki baat kar raha tha.",
    "Main logo ki baat kar raha tha.",
];

/// They step back, or haggle.
const HAGGLE: [&str; 18] = [
    "Forget it.",
    "Forget it then.",
    "Alright, then we keep the old price.",
    "No no, my friend, please.",
    "No, wait.",
    "خلاص انسى الموضوع.",
    "انسى الموضوع يا رجل.",
    "Please, help me a little.",
    "My budget is small.",
    "I mean the budget is tight.",
    "I mean for a small shop it is a lot.",
    "I meant what I said, my friend.",
    "I meant 4,000 in total.",
    "I mean the whole thing.",
    "قصدي الميزانية ضيقة.",
    "أقصد السعر غالي علينا.",
    "میرا مطلب ہے بجٹ کم ہے۔",
    "Mera matlab budget kam hai.",
];

/// It has nothing to do with the price.
const BESIDE: [&str; 31] = [
    "I need it for the app too.",
    "And the app too?",
    "And can the app be ready in March?",
    "We are happy with the app.",
    "The app is fine as it is.",
    "You built the app for us too, remember.",
    "I will send the first payment today.",
    "I pay the advance today.",
    "التطبيق ممتاز، شكرا.",
    "ایپ بہت اچھی ہے۔",
    "Behind the building. I told him already.",
    "Sorry, the line is bad.",
    "Sorry, my friend, please.",
    "معذرة، ما سمعتك.",
    "معاف کیجیے، آواز نہیں آ رہی۔",
    "We need the website in 3 weeks.",
    "نحتاج الموقع خلال 3 أسابيع.",
    "ویب سائٹ 3 ہفتے میں چاہیے۔",
    "The website has 5 pages.",
    "We need it before Ramadan.",
    "And it has 3 languages.",
    "When can you start?",
    "And send me the contract.",
    "Hello?",
    "Can you hear me?",
    "Yes.",
    "Okay.",
    "Hmm.",
    "My friend.",
    "لو سمحت.",
    "ہیلو؟",
];

/// One plain yes for every sentence, and these in turn.
const OURS: [&str; 5] = ["Okay, 4,000.", "Okay, 4,000 for the website.", "Alright my friend, for you I will do it.", "تمام، 4,000 ريال.", "ٹھیک ہے۔"];

/// One rule for every sentence: the card comes if and only if the first look has read our line as the yes to that wish.
fn only_the_first_look_makes_a_yes(behind: &[&'static str]) {
    let mut all = Vec::new();
    for (n, between) in behind.iter().enumerate() {
        for ours in ["Okay.", OURS[n % OURS.len()]] {
            for (read, has_the_card) in [(yes_to(&["w1"]), true), (yes_to(&[]), false), (None, false)] {
                all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("them-2", between, said()), ("me-1", ours, read)], has_the_card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

#[test]
fn behind_another_thing_of_theirs() {
    only_the_first_look_makes_a_yes(&ANOTHER);
}

#[test]
fn behind_a_step_back_or_haggling() {
    only_the_first_look_makes_a_yes(&HAGGLE);
}

#[test]
fn behind_something_that_has_nothing_to_do_with_the_price() {
    only_the_first_look_makes_a_yes(&BESIDE);
}

/// They ask for two prices in two lines. Our user takes both, or only one of them.
#[test]
fn a_yes_to_two_wishes_is_one_to_each() {
    let mut all = Vec::new();
    for second in ["And the app for 1,500 riyals?", "And can you do the app for 1,500 riyals?", "وممكن التطبيق بـ 1,500 ريال؟", "اور ایپ 1,500 ریال میں؟"] {
        for ours in ["Okay, both.", "Okay, done.", "Okay, 4,000 and 1,500.", "Yes to both prices, my friend.", "Okay."] {
            for (read, has_the_card) in [(yes_to(&["w1", "w2"]), true), (yes_to(&["w2"]), false), (None, false)] {
                all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("them-2", second, wish("t-app")), ("me-1", ours, read)], has_the_card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Right behind the wish our lists know a yes, and nobody has to read it. It stays one, whatever is said behind it.
#[test]
fn right_behind_the_wish_a_known_yes_is_enough() {
    let mut all = Vec::new();
    for ours in ["Okay.", "Okay, 4,000."] {
        all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("me-1", ours, None)], true));
        for behind in ["Okay, so 4,000.", "Yes, it is ready.", "Okay."] {
            for read in [yes_to(&["w1"]), yes_to(&[]), None] {
                all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("me-1", ours, None), ("them-2", "And the app is ready?", said()), ("me-2", behind, read)], true));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Our own side has said something in between as well.
#[test]
fn a_no_or_a_question_of_ours_before_the_yes_changes_nothing() {
    let mut all = Vec::new();
    for (first, theirs) in [("No, 5,000 stays.", "Forget it then."), ("With the hosting?", "No, without."), ("Anything else?", "No, that is all."), ("4,000 for the website? No.", "Please, my friend.")] {
        for ours in ["Okay.", "Okay, 4,000."] {
            for (read, has_the_card) in [(yes_to(&["w1"]), true), (yes_to(&[]), false), (None, false)] {
                all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("me-1", first, said()), ("them-2", theirs, said()), ("me-2", ours, read)], has_the_card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// They were still talking when our user answered, and that line is finished only behind our yes. It stands between the two all the same. The first
/// reading of our yes has not seen it, so our line is asked about once more, whatever it says and whoever has read it.
#[test]
fn a_line_that_is_finished_later_stands_in_between_too() {
    let mut all = Vec::new();
    let late = ["Hmm.", "Yes.", "Please, my friend.", "My budget is small.", "And the app is ready?", "And can the app be ready in March?", "Not the website, the app.", "لا، مو للموقع، للتطبيق.", "ہیلو؟"];
    for theirs in late {
        for ours in ["Okay.", "Okay, 4,000.", "Alright my friend, for you I will do it."] {
            for (read, card) in [(yes_to(&["w1"]), Card::Comes), (yes_to(&[]), Card::IsGone), (None, Card::IsGone)] {
                let talk = [
                    Heard { id: "them-1", start_ms: 1_000, rev: 1, state: State::Clear, text: ASKS, looks: vec![("", wish("t-website"))] },
                    Heard { id: "me-1", start_ms: 5_000, rev: 1, state: State::Clear, text: ours, looks: vec![(theirs, read), ("", yes_to(&["w1"]))] },
                    Heard { id: "them-2", start_ms: 3_000, rev: 1, state: State::Clear, text: theirs, looks: vec![("", said())] },
                ];
                all.extend(wrong_as_heard(&talk, card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Their line in between is heard again, and it says something else now.
#[test]
fn a_line_that_is_heard_again_has_to_be_seen_again() {
    let mut all = Vec::new();
    let (first, now) = ("Now the website, please.", "Not the website, the app.");
    for ours in ["Okay.", "Okay, 4,000."] {
        for (before, after, is_no) in [(first, now, true), (now, first, false)] {
            let (no, yes) = (yes_to(&[]), yes_to(&["w1"]));
            let talk = [
                Heard { id: "them-1", start_ms: 1_000, rev: 1, state: State::Clear, text: ASKS, looks: vec![("", wish("t-website"))] },
                Heard { id: "them-2", start_ms: 3_000, rev: 1, state: State::Clear, text: before, looks: vec![("", said())] },
                Heard { id: "me-1", start_ms: 5_000, rev: 1, state: State::Clear, text: ours, looks: vec![(now, no), (first, yes)] },
                Heard { id: "them-2", start_ms: 3_000, rev: 2, state: State::Clear, text: after, looks: vec![("", said())] },
            ];
            all.extend(wrong_as_heard(&talk, if is_no { Card::IsGone } else { Card::Comes }));
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Only the first look can tell that they wish for it: no question mark, and no word of our lists. Its answer may come after our "okay".
#[test]
fn a_wish_that_only_the_first_look_knows_is_one_in_every_order() {
    let mut all = Vec::new();
    let mut asks = wish("t-website").expect("a wish");
    asks["act"] = json!("offer");
    for wishes in ["My budget for the website is 4,000 riyals.", "Give me the website for 4,000 riyals.", "ميزانيتي للموقع 4,000 ريال.", "میرا بجٹ ویب سائٹ کے لیے 4,000 ریال ہے۔"] {
        for ours in ["Okay.", "Okay, 4,000."] {
            for (read, has_the_card) in [(yes_to(&["w1"]), true), (yes_to(&[]), false), (None, false)] {
                all.extend(wrong(&[("them-1", wishes, Some(asks.clone())), ("them-2", "Please, my friend.", said()), ("me-1", ours, read)], has_the_card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// "5,000 is too much for me": the agreed price that they refuse is no newer wish, so our "okay" still has to be read.
#[test]
fn a_price_that_they_refuse_ends_no_wish() {
    let mut all = Vec::new();
    for (between, fact) in [("5,000 is too much for me.", "f1"), ("5,000 riyals is too much for the website.", "f1"), ("خمسة آلاف كثير علي.", "f1"), ("5,000 bohat zyada hai.", "f1")] {
        let mut refuses = answer("statement", &[(fact, "t-website")]);
        refuses["facts"][0]["stance"] = json!("against");
        for ours in ["Okay.", "Okay, 4,000."] {
            for (read, has_the_card) in [(yes_to(&["w1"]), true), (yes_to(&[]), false), (None, false)] {
                all.extend(wrong(&[("them-1", ASKS, wish("t-website")), ("them-2", between, Some(refuses.clone())), ("me-1", ours, read)], has_the_card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Nobody is asked twice when nothing has changed: their state goes from "checking" to "clear", and the talk goes on.
#[test]
fn a_question_that_is_still_right_is_asked_once() {
    let talk = [
        Heard { id: "them-1", start_ms: 1_000, rev: 1, state: State::Clear, text: ASKS, looks: vec![("", wish("t-website"))] },
        Heard { id: "them-2", start_ms: 3_000, rev: 1, state: State::Clear, text: "Please, my friend.", looks: vec![("", said())] },
        Heard { id: "me-1", start_ms: 5_000, rev: 1, state: State::Clear, text: "Okay, 4,000.", looks: vec![("", yes_to(&["w1"]))] },
        Heard { id: "them-2", start_ms: 3_000, rev: 2, state: State::Clear, text: "Please, my friend.", looks: vec![("", said())] },
        Heard { id: "me-1", start_ms: 5_000, rev: 2, state: State::Clear, text: "Okay, 4,000.", looks: vec![("", yes_to(&["w1"]))] },
        Heard { id: "them-3", start_ms: 7_000, rev: 1, state: State::Clear, text: "Wonderful, see you.", looks: vec![("", said())] },
    ];
    for comes in [[0, 1, 2, 3, 4, 5], [1, 2, 3, 4, 5, 6], [2, 2, 4, 4, 5, 6]] {
        let end = play(&talk, &comes);
        assert_eq!((end.open, end.asked), (vec![CARD.to_owned()], 2), "{comes:?}");
    }
}

/// Our user has closed the card. That their "hmm" is finished behind it brings no other one.
#[test]
fn a_card_that_our_user_closed_does_not_come_back() {
    for tap in [Tap::Close, Tap::NotImportant, Tap::Wrong] {
        for theirs in ["Hmm.", "Please, my friend."] {
            let mut checks = open_call();
            let (step, _) = checks.line(&line("them-1", 1_000, ASKS));
            checks.look(&asked(step), Look::new(wish("t-website").expect("a wish")));
            let (step, mut out) = checks.line(&line("me-1", 5_000, "Okay, 4,000."));
            out.extend(checks.look(&asked(step), Look::new(yes_to(&["w1"]).expect("a yes"))));
            assert_eq!(cards(out), [CARD]);
            checks.shown(CARD);
            assert!(cards(checks.tap(CARD, tap)).is_empty());
            assert!(cards(checks.line(&line("them-2", 3_000, theirs)).1).is_empty());
            // Nothing waits for that yes any more, so nobody is asked.
            assert!(checks.ask_again().is_empty(), "{tap:?} {theirs}");
            assert!(cards(checks.line(&line("them-3", 7_000, "Wonderful, see you.")).1).is_empty());
            assert!(checks.ask_again().is_empty(), "{tap:?} {theirs}");
        }
    }
}

fn cards(out: Vec<Out>) -> Vec<String> {
    sent(out).iter().filter_map(|one| one.get("card")).map(|card| card["item"]["id"].as_str().expect("an id").to_owned()).collect()
}

/// Their questions are read as wishes, and for our lines there is never an answer.
fn read_only_theirs(checks: &mut Checks, id: &LookId) {
    if id.line_id.starts_with("me") { checks.no_look(id) } else { checks.look(id, Look::new(wish("t-website").expect("a wish"))) };
}

/// The ids of the facts come from outside. Two of them that are the same must not make our line be asked about for ever: one question ends the
/// other, and the relay asks as long as there is something to ask.
#[test]
fn two_facts_with_one_id_do_not_ask_in_circles() {
    for ours in ["Okay.", "Okay, 4,000.", "You always win, take it before I change my mind."] {
        let mut checks = open_call();
        let mut second = line("them-2", 4_000, "Can you do 3,500 riyals for the website?");
        second.facts[0].id = "them-1/f1".into();
        let mut rounds = 0;
        for said in [line("them-1", 1_000, ASKS), second, line("me-1", 7_000, ours), line("them-3", 2_500, "Hmm."), line("them-4", 5_500, "Please, my friend.")] {
            let mut asks: Vec<LookId> = if let Step::Look(id) = checks.line(&said).0 { vec![id] } else { Vec::new() };
            asks.extend(checks.ask_again());
            while let Some(id) = asks.pop() {
                read_only_theirs(&mut checks, &id);
                asks.extend(checks.ask_again());
                rounds += 1;
                assert!(rounds < 20, "{ours}: it asks and asks");
            }
        }
    }
}

/// They wish and wish, and each line is finished only behind our yes. What is kept for our line has an end, whether its questions are answered
/// or not, and the memory of the call knows of it.
#[test]
fn what_our_line_may_be_a_yes_to_has_an_end() {
    for is_answered in [false, true] {
        let mut checks = open_call();
        let (mut most, mut bytes) = (0, Vec::new());
        let mut lines = vec![line("me-1", 900_000, "You always win, take it before I change my mind.")];
        lines.extend((1..=60_u32).map(|n| line(&format!("them-{n}"), 700_000 + u64::from(n) * 1_000, &format!("Can you do {} riyals for the website?", 3_000 + n))));
        for said in &lines {
            let mut asks: Vec<LookId> = if let Step::Look(id) = checks.line(said).0 { vec![id] } else { Vec::new() };
            asks.extend(checks.ask_again());
            while let Some(id) = asks.pop() {
                let Some(question) = checks.question(&id).map(|question| whole(&question)) else { continue };
                most = most.max(question.matches("\"w\":").count());
                if is_answered || id.line_id != "me-1" {
                    read_only_theirs(&mut checks, &id);
                    asks.extend(checks.ask_again());
                }
            }
            bytes.push(checks.kept_bytes());
        }
        assert!((1..=6).contains(&most), "{most} wishes in one question");
        // The same sixty lines weigh less when nothing of ours stands behind them.
        let mut alone = open_call();
        for said in &lines[1..] {
            if let Step::Look(id) = alone.line(said).0 {
                read_only_theirs(&mut alone, &id);
            }
        }
        let ours = checks.kept_bytes() - alone.kept_bytes();
        assert!((3_000..12_000).contains(&ours), "{ours} bytes for our line");
    }
}

/// A number or a "not" in it is still in doubt, so their line is not shown to the first look. Whoever reads our yes then has not seen all of the talk:
/// as long as the doubt lasts there is no yes, and when it ends our line is asked about with their line in it.
#[test]
fn a_line_in_doubt_in_between_has_not_been_seen() {
    let mut all = Vec::new();
    // The second ear is still busy, or our user has to be asked: it makes no difference here.
    let doubtful = [
        ("Not the website, the app.", State::Checking),
        ("No, I need it for the app, 2 languages.", State::Ask),
        ("Sorry, I meant the app, 1,500 riyals.", State::Checking),
        ("مو الموقع، التطبيق.", State::Ask),
        ("ویب سائٹ نہیں، ایپ کے لیے۔", State::Checking),
    ];
    for (n, (between, doubt)) in doubtful.into_iter().enumerate() {
        for ours in ["Okay.", "Okay, 4,000."] {
            let theirs = |rev: u32, state: State| Heard { id: "them-2", start_ms: 3_000, rev, state, text: between, looks: vec![("", said())] };
            // Whoever does not see their line says yes.
            let talk = |read: Option<Value>, rest: Vec<Heard>| {
                let mut talk = vec![
                    Heard { id: "them-1", start_ms: 1_000, rev: 1, state: State::Clear, text: ASKS, looks: vec![("", wish("t-website"))] },
                    theirs(1, doubt),
                    Heard { id: "me-1", start_ms: 5_000, rev: 1, state: State::Clear, text: ours, looks: vec![(between, read), ("", yes_to(&["w1"]))] },
                ];
                talk.extend(rest);
                talk
            };
            all.extend(wrong_as_heard(&talk(yes_to(&["w1"]), vec![]), Card::Never));
            for (read, card) in [(yes_to(&["w1"]), Card::Comes), (yes_to(&[]), Card::Never), (None, Card::Never)] {
                all.extend(wrong_as_heard(&talk(read, vec![theirs(2, State::Clear)]), card));
            }
            // It was clear when our yes was read, and the second ear hears something else.
            for (states, card) in [(vec![doubt], Card::IsGone), (vec![doubt, State::Clear], Card::Comes)] {
                // Five answers have 720 orders: one sentence is enough for that.
                if states.len() > 1 && n > 0 {
                    continue;
                }
                let mut talk = talk(yes_to(&["w1"]), states.iter().zip(2..).map(|(state, rev)| theirs(rev, *state)).collect());
                talk[1].state = State::Clear;
                all.extend(wrong_as_heard(&talk, card));
            }
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Our own question stands in doubt between their wish and our "okay", and their "yes" is one to that.
#[test]
fn a_line_of_ours_in_doubt_has_not_been_seen_either() {
    let mut all = Vec::new();
    let question = "Do you want the app for 1,500 riyals?";
    for (rest, card) in [(None, Card::Never), (Some(yes_to(&[])), Card::Never), (Some(yes_to(&["w1"])), Card::Comes)] {
        let asks = |rev: u32, state: State| Heard { id: "me-1", start_ms: 3_000, rev, state, text: question, looks: vec![("", said())] };
        let mut talk = vec![
            Heard { id: "them-1", start_ms: 1_000, rev: 1, state: State::Clear, text: ASKS, looks: vec![("", wish("t-website"))] },
            asks(1, State::Checking),
            Heard { id: "them-2", start_ms: 5_000, rev: 1, state: State::Clear, text: "Yes.", looks: vec![("", said())] },
            Heard { id: "me-2", start_ms: 7_000, rev: 1, state: State::Clear, text: "Okay.", looks: vec![(question, rest.clone().flatten()), ("", yes_to(&["w1"]))] },
        ];
        talk.extend(rest.map(|_| asks(2, State::Clear)));
        all.extend(wrong_as_heard(&talk, card));
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// The first look calls "3 weeks" the total of the website. That is no newer price, so our "okay" still has to be read.
#[test]
fn a_value_of_another_kind_ends_no_wish() {
    let talk = |between, ours, read| [("them-1", ASKS, wish("t-website")), ("them-2", between, Some(answer("statement", &[("f1", "t-website")]))), ("me-1", ours, read)];
    let mut all = Vec::new();
    for ours in ["Okay.", "Okay, 4,000."] {
        for (read, has_the_card) in [(yes_to(&["w1"]), true), (yes_to(&[]), false), (None, false)] {
            all.extend(wrong(&talk("We need the website in 3 weeks.", ours, read.clone()), has_the_card));
            // "5" could be a price that lost its money. When that answer comes only behind the card, it takes the card away.
            let end = play(&in_turn(&talk("The website has 5 pages.", ours, read)), &[0, 1, 2]);
            assert_eq!(end.open.len(), usize::from(has_the_card), "{ours}");
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

/// Their wish itself is in doubt, or it is heard again: the same number, and another thing. Whoever has read our yes has not seen that line.
#[test]
fn a_wish_in_doubt_has_not_been_seen_either() {
    let mut all = Vec::new();
    let wishes = |rev: u32, state: State, text: &'static str| Heard { id: "them-1", start_ms: 1_000, rev, state, text, looks: vec![("", wish("t-website"))] };
    let theirs = || Heard { id: "them-2", start_ms: 3_000, rev: 1, state: State::Clear, text: "Please, my friend.", looks: vec![("", said())] };
    let ours = |text: &'static str, looks: Vec<(&'static str, Option<Value>)>| Heard { id: "me-1", start_ms: 5_000, rev: 1, state: State::Clear, text, looks };
    for yes in ["Okay.", "Okay, 4,000."] {
        for (seen, unseen, card) in [(yes_to(&["w1"]), yes_to(&[]), Card::Comes), (yes_to(&[]), yes_to(&["w1"]), Card::Never), (None, yes_to(&["w1"]), Card::Never)] {
            for doubt in [State::Checking, State::Ask] {
                let talk = [wishes(1, doubt, ASKS), theirs(), ours(yes, vec![(ASKS, seen.clone()), ("", unseen.clone())]), wishes(2, State::Clear, ASKS)];
                all.extend(wrong_as_heard(&talk, card));
            }
        }
        let now = "Can you do 4,000 riyals for the website and the app?";
        for (read, card) in [(yes_to(&["w1"]), Card::Comes), (yes_to(&[]), Card::IsGone), (None, Card::IsGone)] {
            let talk = [wishes(1, State::Clear, ASKS), theirs(), ours(yes, vec![(now, read), ("", yes_to(&["w1"]))]), wishes(2, State::Clear, now)];
            all.extend(wrong_as_heard(&talk, card));
        }
    }
    assert!(all.is_empty(), "{} talks:\n{}", all.len(), all.join("\n"));
}

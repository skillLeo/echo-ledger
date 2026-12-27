//! Our yes when they have said something since they asked: "Can you do 4,000?" · "Not the website, the app." · "Okay, 4,000." No list of words can
//! tell what our "okay" is a yes to then, so only the first look decides, in whatever order its answers come (docs/MADAD_CHECKS.md, section 8, point 7).

mod talk;

use madad_checks::{Checks, Look, LookId, Out, Step};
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

/// The cards that stand at the end, and whether there ever was one.
struct End {
    open: Vec<String>,
    had_one: bool,
}

/// `comes[i]`: behind which line the answer about line i comes. Its own line: within 1.2 seconds. The number of lines: when all has been said.
fn play(talk: &[Turn], comes: &[usize]) -> End {
    let mut checks = open_call();
    let mut out: Vec<Out> = Vec::new();
    let mut waiting: Vec<Option<LookId>> = vec![None; talk.len()];
    for now in 0..=talk.len() {
        if let Some((id, text, _)) = talk.get(now) {
            let (step, more) = checks.line(&line(id, 1_000 + 2_000 * now as u64, text));
            out.extend(more);
            if let Step::Look(asked) = step {
                if comes[now] > now {
                    out.extend(checks.not_yet(&asked));
                }
                waiting[now] = Some(asked);
            }
        }
        for at in 0..talk.len() {
            let Some(asked) = waiting[at].take_if(|_| comes[at] == now) else { continue };
            // A model names no wish that it was not given: one that has its card already is in no question.
            let question = checks.question(&asked).expect("it waits for its answer").call();
            out.extend(match talk[at].2.clone() {
                Some(mut look) => {
                    look["yes_to"].as_array_mut().expect("a list").retain(|wish| question.contains(&format!("\"w\":{wish}")));
                    checks.look(&asked, Look::new(look))
                }
                None => checks.no_look(&asked),
            });
        }
    }
    assert_eq!(checks.counts().lies, 0, "{talk:?}");
    let mut end = End { open: Vec::new(), had_one: false };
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
    let is_right = |end: &End| if has_the_card { end.open == [CARD] } else { !end.had_one };
    let orders = orders(talk.len());
    let bad: Vec<&Vec<usize>> = orders.iter().filter(|order| !is_right(&play(talk, order))).collect();
    let words: Vec<&str> = talk.iter().map(|(_, text, _)| *text).collect();
    let read = talk.last().and_then(|(_, _, look)| look.as_ref()).map(|look| look["yes_to"].to_string());
    let missing = if has_the_card { "the card is missing" } else { "a wrong card" };
    (!bad.is_empty()).then(|| format!("{missing} in {} of {} orders, such as {:?}: {words:?}, read as {read:?}", bad.len(), orders.len(), bad[0]))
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

/// Their wish has been read, our user has answered, and only now a line is finished that they began before our answer.
fn they_were_still_talking(ours: &str, read: Option<Value>, theirs: &str) -> (Checks, Vec<Value>, Step) {
    let mut checks = open_call();
    let first = asked(checks.line(&line("them-1", 1_000, ASKS)).0);
    let mut out = checks.look(&first, Look::new(wish("t-website").expect("a wish")));
    let (step, more) = checks.line(&line("me-1", 5_000, ours));
    out.extend(more);
    if let Step::Look(asked) = step {
        out.extend(checks.look(&asked, Look::new(read.expect("an answer"))));
    }
    assert_eq!(sent(out).iter().filter(|one| one.get("card").is_some()).count(), 1, "right behind the wish it is a yes");
    let (step, out) = checks.line(&line("them-2", 3_000, theirs));
    (checks, sent(out), step)
}

fn ids(out: &[Value], what: &str) -> Vec<String> {
    let id = |one: &Value| one.get(what).map(|one| one.get("item").unwrap_or(one)["id"].as_str().expect("an id").to_owned());
    out.iter().filter_map(id).collect()
}

/// Then something stands between the two after all: the card goes, and our plain "okay", which nobody has read, is asked about now.
#[test]
fn a_line_that_is_finished_later_stands_in_between_too() {
    for (read, comes, theirs, is_read_itself) in [(yes_to(&["w1"]), 1, "Please, my budget is small.", false), (yes_to(&[]), 0, "Not the website, the app.", true)] {
        let (mut checks, out, mut step) = they_were_still_talking("Okay.", None, theirs);
        assert_eq!(ids(&out, "gone"), [CARD]);
        if is_read_itself {
            // One line, one question: ours has its turn when their line has its next state.
            assert!(checks.look(&asked(step), Look::new(said().expect("an answer"))).is_empty());
            step = checks.line(&later(&line("them-2", 3_000, theirs), 2, State::Clear)).0;
        }
        let ours = asked(step);
        assert_eq!(ours.line_id, "me-1");
        assert!(checks.question(&ours).expect("a question").call().contains(theirs), "it sees their line");
        let out = sent(checks.look(&ours, Look::new(read.expect("an answer"))));
        assert_eq!(ids(&out, "card").len(), comes);
        // Its state changes: nobody asks a second time.
        assert_eq!(checks.line(&later(&line("me-1", 5_000, "Okay."), 2, State::Clear)).0, Step::Quiet);
    }
}

/// An answer that has not seen that line makes no yes behind it.
#[test]
fn a_yes_read_without_their_last_line_counts_no_more() {
    let (_, out, _) = they_were_still_talking("Okay, 4,000.", yes_to(&["w1"]), "Not the website, the app.");
    assert_eq!(ids(&out, "gone"), [CARD]);
}

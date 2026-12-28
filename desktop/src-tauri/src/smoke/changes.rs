//! `--smoke-test --call-window --changes`: what changes in the middle of a call, in the real window and on this computer.
//! The call goes on with another person: nothing of the first one stays in the window, and what still comes for them is
//! not shown. A second call says something during the first: not a word of it stands in this one. The process that draws
//! the page is ended: every line is back within the window's limit, once, and still nothing of the first person.
//!
//! Every name, deal and sentence of a person is a made-up word with that person's [`MARK`], so one look into the whole
//! page (its attributes too) finds what is left of them. Each step first sees that what must go was really there.

use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use madad_record::input::{Away, Command, End, Input, Reason};
use madad_record::output::Message;
use madad_record::record::Side;
use serde_json::{Value, json};

use super::{stands, words};
use crate::madad::door::{Order, Reader, Told};
use crate::overlay::call;

pub const CHANGES_ARG: &str = "--changes";

/// The first person, the second one, and whoever is on the other call.
const MARK: [&str; 3] = ["Qaafone", "Qaaftwo", "Qaafother"];
/// So many lines stand there before anything changes.
const LINES: u32 = 12;
/// A card may wait 20 s for its turn (`keeper/cards.rs`): one of the first person that was only waiting would come by then.
const WAITS: Duration = Duration::from_secs(22);
/// What is said is on the screen within this. How fast exactly is measured elsewhere ([`words`]).
const SHOWS_WITHIN: Duration = Duration::from_secs(5);
/// A line that nobody can hear a second time is settled within this.
const SETTLES_WITHIN: Duration = Duration::from_secs(20);
const LOOK_EVERY: Duration = Duration::from_millis(50);

/// Finished line `n` of the call: its number is its only word, in both scripts in turn.
fn line(n: u32, start_ms: u64) -> Input {
    let side = if n.is_multiple_of(2) { Side::Them } else { Side::Me };
    let script = (n / 2 % 2) as usize;
    end(side, u64::from(n) + 1, start_ms, words::word(n, script), ["en", "ar"][script])
}

fn end(side: Side, ear_line: u64, start_ms: u64, text: String, lang: &str) -> Input {
    Input::End(End {
        side,
        ear_line,
        start_ms,
        end_ms: start_ms + 200,
        text,
        words: Vec::new(),
        conf: None,
        lang: Some(lang.into()),
        dialect: None,
        speaker: None,
        echo: false,
        cut: false,
        sound: None,
        translation: None,
        ear1: None,
    })
}

/// A point of the deal and a sentence to say, both made for `person` and about `about`: a line and its words (pure).
fn help(person: usize, round: u32, about: &(String, String)) -> [Input; 2] {
    let (mark, file) = (MARK[person], file(person));
    let made_from = json!([{ "line_id": about.0, "text": about.1 }]);
    let topic = json!({ "id": format!("t-{mark}"), "names": { "en": format!("{mark} deal"), "ar": format!("{mark} deal"), "ur": format!("{mark} deal") } });
    let deal = json!({ "in": "agreed", "data": { "made_from": made_from, "item": { "state": "draft", "file_id": file, "items": [{ "id": format!("ag-{mark}"), "version": 0, "topic": topic }] } } });
    let say = json!({ "in": "say", "data": { "made_from": made_from, "item": {
        "id": format!("say-{mark}-{round}"), "purpose": "reply", "lang": "en", "text": format!("{mark} sentence"), "file_id": file, "why": { "line_id": about.0 },
    } } });
    [deal, say].map(|one| serde_json::from_value(one).expect("the record's own shape"))
}

fn file(person: usize) -> String {
    format!("smoke-{person}")
}

/// What the record says, as a window hears it.
#[derive(Default)]
struct Heard {
    call: String,
    /// The newest line of the other side that is settled, and its words: what somebody made of it is taken.
    settled: Option<(String, String)>,
}

struct Listens(Arc<Mutex<Heard>>);

fn lock(of: &Mutex<Heard>) -> std::sync::MutexGuard<'_, Heard> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

impl Reader for Listens {
    fn is_there(&self) -> bool {
        true
    }

    fn give(&self, message: &Message) -> bool {
        let Ok(said) = serde_json::from_str::<Value>(&message.json) else { return true };
        let text = |at: &str| said.pointer(at).and_then(Value::as_str).unwrap_or_default().to_owned();
        let mut heard = lock(&self.0);
        heard.call = text("/call");
        if message.kind == "line.settled" && text("/data/line/side") == "them" {
            heard.settled = Some((text("/data/line/id"), text("/data/line/shown/text")));
        }
        true
    }
}

/// What a person has in the window: the name, the deal and the sentence.
const THINGS: [&str; 3] = ["Test", "deal", "sentence"];

/// How often each mark stands anywhere in the page, its attributes too, how many of the things of each can be read in it, and
/// the words of each line. The deal stands in the side panel, behind its second tab, and in a window of ordinary width the panel
/// is closed: a look presses what opens it, as a person does, and has it at the latest the next time (changes.test.tsx).
const PAGE: &str = r#"JSON.stringify((() => {
  const tab = document.querySelectorAll(".mdf-tab")[1];
  if (!tab) document.querySelector('.mdf-icon-button[aria-label="Side panel"][aria-expanded="false"]')?.click();
  else if (tab.getAttribute("aria-pressed") !== "true") tab.click();
  const [page, text] = [document.documentElement.outerHTML, document.body.innerText];
  return {
    marks: MARKS.map((mark) => page.split(mark).length - 1),
    reads: MARKS.map((mark) => THINGS.filter((thing) => text.includes(mark + " " + thing))),
    lines: [...document.querySelectorAll(".mdw-line")].map((line) => line.textContent)
  };
})())"#;

/// One look at the page.
#[derive(Debug, PartialEq, Eq)]
struct Look {
    marks: [u64; 3],
    /// Which of the [`THINGS`] of each can be read.
    reads: [Vec<String>; 3],
    /// The numbers of the lines in it, one for each time that a line stands there.
    lines: Vec<u32>,
}

impl Look {
    /// What the page answered (pure). `None`: it does not answer, or this is no answer.
    fn of(answer: &Value) -> Option<Self> {
        let marks = answer["marks"].as_array()?.iter().filter_map(Value::as_u64).collect::<Vec<_>>().try_into().ok()?;
        let reads = serde_json::from_value(answer["reads"].clone()).ok()?;
        let mut lines: Vec<u32> = answer["lines"].as_array()?.iter().filter_map(Value::as_str).flat_map(words::numbers).collect();
        lines.sort_unstable();
        Some(Self { marks, reads, lines })
    }

    /// Whether everything of `person` can be read, and nothing of the others stands there (pure).
    fn is_with(&self, person: usize) -> bool {
        self.reads[person] == THINGS && self.marks.iter().enumerate().all(|(k, times)| k == person || *times == 0)
    }

    /// Whether lines 0 to `count` stand there, each once and nothing else (pure).
    fn has_each_once(&self, count: u32) -> bool {
        self.lines.iter().copied().eq(0..count)
    }
}

fn look(app: &tauri::AppHandle) -> Option<Look> {
    Look::of(&stands::page_answers(app, &PAGE.replace("MARKS", &json!(MARK).to_string()).replace("THINGS", &json!(THINGS).to_string())))
}

/// The steps, and what they share.
struct Test<'a> {
    app: &'a tauri::AppHandle,
    slow: u32,
    tell: &'a dyn Fn(bool),
    heard: Arc<Mutex<Heard>>,
    said: u32,
}

impl Test<'_> {
    /// Waits until a look is as it should be, and says how long that took. The recording tells of itself meanwhile, as it does.
    fn wait(&self, what: &str, within: Duration, is_so: impl Fn(&Look) -> bool) -> Result<Duration, String> {
        self.wait_since(Instant::now(), what, within, is_so)
    }

    /// The same for something that began at `from`.
    fn wait_since(&self, from: Instant, what: &str, within: Duration, is_so: impl Fn(&Look) -> bool) -> Result<Duration, String> {
        let (within, mut told, mut last, mut late) = (within * self.slow, Instant::now(), None, None);
        loop {
            let look = look(self.app);
            let is_done = look.as_ref().is_some_and(&is_so);
            last = look.or(last);
            if let Some(result) = super::looked(what, within, from.elapsed(), is_done, &mut late, || format!("the page has {last:?}")) {
                return result;
            }
            if told.elapsed() >= Duration::from_secs(1) {
                (self.tell)(true);
                told = Instant::now();
            }
            std::thread::sleep(LOOK_EVERY);
        }
    }

    /// The person says the next line.
    fn speak(&mut self) {
        stands::put(line(self.said, stands::elapsed_ms()));
        self.said += 1;
    }

    /// The call is with `person` from now on: the command a page sends, and the name the app gives.
    fn with(&self, person: usize) {
        let data = serde_json::Map::from_iter([("file_id".to_owned(), file(person).into())]);
        let call = lock(&self.heard).call.clone();
        crate::madad::made_up_order(Order::Command(Command { command: "file.pick".into(), command_id: format!("smoke-{person}"), call, data }));
        stands::with_now(format!("{} Test", MARK[person]));
        (self.tell)(true);
    }

    fn help(&self, person: usize, round: u32, about: &(String, String)) {
        help(person, round, about).into_iter().for_each(stands::put);
    }
}

/// Runs the steps. `tell` is the recorder's news, as in the test itself.
pub fn measure(app: &tauri::AppHandle, slow: u32, tell: &dyn Fn(bool)) -> Result<(), String> {
    let mut test = Test { app, slow, tell, heard: Arc::default(), said: 0 };
    crate::madad::made_up_reader("smoke-changes", Box::new(Listens(test.heard.clone())));
    for _ in 0..LINES {
        test.speak();
        std::thread::sleep(Duration::from_millis(100));
    }
    test.wait("the lines of the call", SHOWS_WITHIN, |look| look.has_each_once(LINES))?;
    let from = Instant::now();
    let about = loop {
        if let Some(line) = lock(&test.heard).settled.clone() {
            break line;
        }
        if from.elapsed() > SETTLES_WITHIN * slow {
            return Err("no line of the call was ever settled, so nobody could help with one".into());
        }
        tell(true);
        std::thread::sleep(LOOK_EVERY * 4);
    };

    test.with(0);
    test.help(0, 1, &about);
    test.wait("the first person's name, deal and sentence", SHOWS_WITHIN, |look| look.is_with(0))?;
    test.with(1);
    let gone = test.wait("another person", call_back(), |look| look.marks[0] == 0 && look.marks[1] > 0)?;
    // What the checks had on its way for the first person comes only now, and one of them was made anew.
    test.help(0, 1, &about);
    test.help(0, 2, &about);
    stands::put(Input::SayGone(Away { id: format!("say-{}-1", MARK[0]), reason: Reason::Expired }));
    test.help(1, 1, &about);
    test.wait("the second person's name, deal and sentence", SHOWS_WITHIN, |look| look.is_with(1))?;
    let from = Instant::now();
    while from.elapsed() < WAITS {
        test.speak();
        let said = test.said;
        test.wait("the next line of the call", SHOWS_WITHIN, |look| look.lines.contains(&(said - 1)))?;
        let now = look(app).ok_or("the page does not answer")?;
        if now.marks[0] > 0 {
            return Err(format!("the call is with another person for {} ms, and the first one is in the window: {now:?}", from.elapsed().as_millis()));
        }
        std::thread::sleep(Duration::from_secs(1));
    }
    super::say(&format!("ok: another person in the call: nothing of the first one after {} ms, nor for {} s of late news of them", gone.as_millis(), WAITS.as_secs()));

    // Somebody else calls. The recording that runs is the first call's, and so is the window.
    for n in 0..4 {
        let words = format!("{} {}", MARK[2], words::word(90_000 + n, 0));
        crate::madad::made_up_words(Told { recording: "smoke-second-call".into(), input: end(Side::Them, 500 + u64::from(n), stands::elapsed_ms(), words, "en") });
        test.speak();
    }
    let said = test.said;
    test.wait("the lines of the first call during a second one", SHOWS_WITHIN, |look| look.has_each_once(said) && look.marks[2] == 0)?;
    super::say("ok: a second call during the first: this one goes on, and nothing of the other stands in it");

    let pages = call::standing().pages;
    if !call::kill_page(app) {
        return Err("the page's process could not be found".into());
    }
    // The old page is gone, so what answers now is the new one. One limit from the end of the process to the last line.
    let from = Instant::now();
    test.wait_since(from, "every line after the page's process was ended", call_back(), |look| {
        call::standing().pages > pages && look.has_each_once(said) && look.is_with(1)
    })?;
    super::say(&format!("ok: page process ended with {said} lines: every line was back once after {} ms, and the second person's deal and sentence with them", from.elapsed().as_millis()));
    Ok(())
}

fn call_back() -> Duration {
    super::CALL_WINDOW_BACK
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_line_is_its_number_and_each_person_has_words_of_their_own() {
        for n in 0..8 {
            let Input::End(end) = line(n, 7) else { panic!("a finished line") };
            assert_eq!((words::numbers(&end.text), end.ear_line), (vec![n], u64::from(n) + 1));
        }
        let about = ("them-1".to_owned(), "zbbbbb".to_owned());
        for (k, mark) in MARK.iter().enumerate() {
            assert!(MARK.iter().enumerate().all(|(other, one)| other == k || !one.contains(mark)), "{mark} is in no other");
            let [Input::Agreed(deal), Input::Say(say)] = help(k, 1, &about) else { panic!("a deal and a sentence") };
            assert_eq!((deal.item.file_id, say.item.file_id), (Some(file(k)), Some(file(k))));
            assert!(deal.item.items[0].topic.names.ur.contains(mark) && say.item.text.unwrap().contains(mark));
        }
    }

    /// The record itself takes the help this test makes up, and drops all of it with its person: else the test in the window
    /// would wait for something that never comes, or find nothing because nothing was ever there.
    #[test]
    fn the_record_shows_the_help_of_the_person_the_call_is_with_and_of_nobody_else() {
        use madad_record::{Keeper, Now, Out, Settings};
        let at = |ms: u64| Now { steady_ms: 1_000_000 + ms, rec_ms: ms };
        let texts = |out: Vec<Out>| out.into_iter().filter_map(|one| if let Out::Send(message) = one { Some(message.json.to_string()) } else { None }).collect::<Vec<_>>().join("\n");
        let state = crate::madad::recorded::Recorded {
            recording: "smoke".into(),
            paused: false,
            elapsed_ms: 0,
            captions: madad_record::record::Captions::On,
            app: None,
            reads: "en".into(),
            speaks: None,
            with: None,
            keeps_nothing: false,
        };
        let (mut keeper, _) = Keeper::new("c_1", at(0), state.state("2026-12-27T04:00:00.000+05:00".into()), Settings { hear_all_of_me: false });
        keeper.take(at(10), Input::Relay(madad_record::input::Relay::Away));
        let settled = texts(keeper.take(at(1_300), line(0, 1_000)));
        assert!(settled.contains("line.settled"), "nobody hears it a second time, so it is settled at once: {settled}");
        let about = ("them-1".to_owned(), words::word(0, 0));
        let with = |person: usize| {
            let data = serde_json::Map::from_iter([("file_id".to_owned(), file(person).into())]);
            Input::Command(Command { command: "file.pick".into(), command_id: format!("k-{person}"), call: "c_1".into(), data })
        };
        let mut ms = 1_300;
        let mut take = |inputs: Vec<Input>| {
            inputs.into_iter().map(|one| { ms += 100; texts(keeper.take(at(ms), one)) }).collect::<String>()
        };
        take(vec![with(0)]);
        let first = take(help(0, 1, &about).into());
        assert!(first.contains(&format!("{} deal", MARK[0])) && first.contains(&format!("{} sentence", MARK[0])), "{first}");
        let changed = take(vec![with(1)]);
        // The sentence is taken back by its id, which has the mark in it. Its words are gone, and the deal is empty.
        assert!(changed.contains(&format!(r#""data":{{"id":"say-{}-1","reason":"file_changed"}}"#, MARK[0])), "{changed}");
        assert!(changed.contains(r#""data":{"state":"none","items":[]}"#) && !changed.contains(&format!("{} ", MARK[0])), "{changed}");
        let late = take(help(0, 1, &about).into_iter().chain(help(0, 2, &about)).collect());
        assert!(!late.contains(MARK[0]), "{late}");
        let second = take(help(1, 1, &about).into());
        assert!(second.contains(&format!("{} deal", MARK[1])) && second.contains(&format!("{} sentence", MARK[1])), "{second}");
    }

    #[test]
    fn a_line_that_is_missing_or_stands_there_twice_is_seen() {
        let look = |lines: &[u32]| {
            let lines: Vec<String> = lines.iter().map(|n| format!("You {}", words::word(*n, (*n % 2) as usize))).collect();
            Look::of(&json!({ "marks": [0, 5, 0], "reads": [[], THINGS, []], "lines": lines })).unwrap()
        };
        assert!(look(&[1, 0, 2]).has_each_once(3));
        for wrong in [&[0, 1][..], &[0, 1, 2, 2], &[0, 1, 3], &[]] {
            assert!(!look(wrong).has_each_once(3), "{wrong:?}");
        }
        assert!(look(&[]).is_with(1) && !look(&[]).is_with(0));
        let half = Look::of(&json!({ "marks": [0, 5, 0], "reads": [[], ["Test", "sentence"], []], "lines": [] })).unwrap();
        assert!(!half.is_with(1), "the deal is not there");
        let left = Look::of(&json!({ "marks": [1, 5, 0], "reads": [[], THINGS, []], "lines": [] })).unwrap();
        assert!(!left.is_with(1), "a name that stands in an attribute only is left of the first person too");
        for no in [json!(null), json!({ "marks": [1, 2], "reads": [[], [], []], "lines": [] }), json!({ "marks": [0, 0, 0], "reads": [[], []], "lines": [] }), json!({ "marks": [0, 0, 0], "reads": [[], [], []] })] {
            assert_eq!(Look::of(&no), None, "{no}: this is no answer, and never a good one");
        }
    }
}

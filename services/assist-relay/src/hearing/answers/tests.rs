//! Questions of our user in a call with an invented client: what is told, from where, and what never leaves.

#![allow(
    clippy::unwrap_used,
    clippy::expect_used,
    clippy::panic,
    reason = "tests"
)]

use std::sync::Mutex;
use std::sync::atomic::{AtomicUsize, Ordering};

use madad_checks::Said;
use madad_lookup::{Spent, Why};

use super::*;

const PRICE: &str = "How much is the website?";
const VAT: &str = "What is the VAT in Saudi Arabia?";

/// What the web would say, what was asked of it, and how many searches were stopped on their way.
#[derive(Default)]
struct Page {
    says: Mutex<Option<Result<Found, Why>>>,
    asked: Mutex<Vec<String>>,
    stopped: AtomicUsize,
}

struct OnItsWay(Arc<Page>, bool);

impl Drop for OnItsWay {
    fn drop(&mut self) {
        if !self.1 {
            self.0.stopped.fetch_add(1, Ordering::SeqCst);
        }
    }
}

struct Talk {
    answers: CallAnswers,
    page: Arc<Page>,
    ms: u64,
    commands: u32,
}

impl Talk {
    fn new() -> Self {
        Self::holding(1_000_000)
    }

    /// With room for so many bytes.
    fn holding(most: usize) -> Self {
        let page = Arc::new(Page::default());
        let web = page.clone();
        let web: Web = Arc::new(move |search: Search, _| {
            web.asked.lock().unwrap().push(search.text());
            let way = OnItsWay(web.clone(), false);
            let web = web.clone();
            Box::pin(async move {
                let mut way = way;
                let answer = loop {
                    if let Some(says) = web.says.lock().unwrap().clone() {
                        break says;
                    }
                    tokio::task::yield_now().await;
                };
                way.1 = true;
                Ok(Outcome {
                    answer,
                    spent: Spent::default(),
                })
            })
        });
        let mut talk = Talk {
            answers: CallAnswers::new("c-1".into(), Some(web), Meter::for_all(most)),
            page,
            ms: 0,
            commands: 0,
        };
        talk.answers.allow(true, true);
        talk.answers.file(Some("p_james"));
        let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T10:00:00+03:00",
            "level": "needed", "file_id": "p_james",
            "sides": {"me": {"lang": "en", "name": "Omar", "country": "SA"}, "them": {"lang": "en", "name": "James"}}});
        talk.send("call.state", &state);
        talk.hears_a_line("me-1", Side::Me, "Hello, James.");
        talk
    }

    /// A line that says nothing for a topic.
    fn hears_a_line(&mut self, line_id: &str, side: Side, text: &str) {
        self.ms += 3_000;
        let line = json!({"id": line_id, "side": side, "n": 1, "rev": 1, "state": "clear", "start_ms": self.ms - 2_000, "end_ms": self.ms,
            "lang": "en", "ears": 2, "shown": {"text": text, "from": "ear1"}, "facts": []});
        self.send("line.settled", &json!({"line": line}));
    }

    fn send(&mut self, kind: &str, data: &Value) {
        let message = json!({"type": kind, "call": "c_1", "at_ms": self.ms, "data": data});
        self.answers
            .message(message.to_string().as_bytes(), self.ms);
    }

    fn asks(&mut self, text: &str) {
        self.commands += 1;
        let data = json!({"command": "say.ask", "command_id": format!("k-{}", self.commands), "call": "c_1", "data": {"text": text}});
        let message =
            json!({"type": "job", "do": "command", "call": "c_1", "at_ms": self.ms, "data": data});
        self.answers
            .message(message.to_string().as_bytes(), self.ms);
    }

    /// The other side names a price for the website.
    fn offers(&mut self, line_id: &str, text: &str, amount: u32) {
        self.names_a_price(line_id, text, amount, "offer");
    }

    /// `act`: what the first look says the line does.
    fn names_a_price(&mut self, line_id: &str, text: &str, amount: u32, act: &str) {
        self.hears_a_line(line_id, Side::Them, text);
        self.learns_a_price(line_id, amount, act);
    }

    /// What the checks found in that line, which can be later than the line.
    fn learns_a_price(&mut self, line_id: &str, amount: u32, act: &str) {
        let said = json!({"line_id": line_id, "fact_id": format!("{line_id}/f1"), "side": "them",
            "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
            "value": {"kind": "amount", "value": amount, "unit": "SAR"}, "act": act});
        let said: Said = serde_json::from_value(said).unwrap();
        self.answers.news(&[News::Said(said)]);
    }

    /// The other side says that the app is in the price.
    fn puts_the_app_inside(&mut self, line_id: &str) {
        self.hears_a_line(line_id, Side::Them, "The app is included.");
        let said = json!({"line_id": line_id, "side": "them", "topic": {"id": "t-app", "names": {"en": "App", "ar": "التطبيق", "ur": "ایپ"}},
            "value": {"kind": "text", "names": {"en": "Included", "ar": "ضمن السعر", "ur": "قیمت میں شامل"}}});
        let said: Said = serde_json::from_value(said).unwrap();
        self.answers.news(&[News::Said(said)]);
    }

    /// Everything that is there for the app now.
    fn hears(&mut self) -> Vec<(&'static str, Value)> {
        std::iter::from_fn(|| self.answers.next_word()).collect()
    }

    /// The one answer that is there now.
    fn answer(&mut self) -> Value {
        let mut all = self.hears();
        assert_eq!(all.len(), 1, "{all:#?}");
        let (of, say) = all.remove(0);
        assert_eq!(of, "say");
        assert_eq!(say["item"]["purpose"], "answer");
        assert_eq!(say["item"]["command_id"], format!("k-{}", self.commands));
        assert_eq!(say["item"].get("text"), None, "nobody reads it aloud");
        say
    }

    async fn web_says(&mut self, says: Result<Found, Why>) {
        *self.page.says.lock().unwrap() = Some(says);
        let looked = self.answers.next().await;
        self.answers.looked(looked);
    }
}

fn vat() -> Found {
    static VAT: madad_lookup::Names = madad_lookup::Names {
        en: String::new(),
        ar: String::new(),
        ur: String::new(),
    };
    Found {
        subject: &VAT,
        subject_id: "vat",
        country: "SA",
        value: OnPage::Percent(15.0),
        bound: Bound::Exact,
        quote: "The standard VAT rate is 15%.".into(),
        quote_lang: "en",
        site: "zatca.gov.sa".into(),
        title: "Value Added Tax".into(),
        url: "https://zatca.gov.sa/en/vat".into(),
        official: true,
        day: Date::new(2026, 12, 25).unwrap(),
    }
}

fn note(say: &Value) -> &str {
    say["item"]["note"]["text"].as_str().unwrap()
}

#[test]
fn a_price_of_this_call_is_told_with_its_line_and_goes_with_it() {
    let mut talk = Talk::new();
    talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
    talk.asks(PRICE);
    let say = talk.answer();
    assert!(note(&say).contains("5,000"), "{}", note(&say));
    let why = json!({"line_id": "them-1", "fact_id": "them-1/f1"});
    assert_eq!(say["item"]["why"], why);
    assert_eq!(say["item"].get("sources"), None, "`why` names the line");
    assert_eq!(say["made_from"][0]["text"], "The website is 5,000 riyals.");
    assert_eq!(say["item"].get("file_id"), None);

    talk.send("line.gone", &json!({"line_id": "them-1", "reason": "echo"}));
    let gone = talk.hears();
    assert_eq!(
        gone,
        [(
            "say_gone",
            json!({"id": say["item"]["id"], "reason": "line_gone"})
        )]
    );
    talk.asks(PRICE);
    assert!(!note(&talk.answer()).contains("5,000"));
}

/// The first look at a line can take longer than the one at the next line. What counts is who spoke last.
#[test]
fn a_look_that_comes_late_does_not_make_an_old_price_the_newest() {
    let mut talk = Talk::new();
    talk.hears_a_line("them-1", Side::Them, "The website is 5,000 riyals.");
    talk.hears_a_line("them-2", Side::Them, "The website is 6,000 riyals.");
    talk.learns_a_price("them-2", 6_000, "offer");
    talk.learns_a_price("them-1", 5_000, "offer");
    talk.asks(PRICE);
    let say = talk.answer();
    assert!(note(&say).contains("6,000") && !note(&say).contains("5,000"), "{}", note(&say));
    assert_eq!(say["item"]["why"]["line_id"], "them-2");
    // And each keeps its own proof: when the newest line goes, the one before it counts again.
    talk.send("line.gone", &json!({"line_id": "them-2", "reason": "echo"}));
    talk.hears();
    talk.asks(PRICE);
    let say = talk.answer();
    assert!(note(&say).contains("5,000"), "{}", note(&say));
    assert_eq!(say["made_from"][0]["text"], "The website is 5,000 riyals.");
}

/// "Four thousand is too little for us" holds a price too. They never offered it.
#[test]
fn a_price_they_refused_is_not_told_as_their_offer() {
    let mut talk = Talk::new();
    talk.names_a_price("them-1", "4,000 is too little for us.", 4_000, "refuse");
    for text in [PRICE, "What did they say for the website?"] {
        talk.asks(text);
        let say = talk.answer();
        assert!(!say.to_string().contains("They said"), "{text}: {say:#}");
        assert!(!note(&say).contains("4,000"), "{text}: {say:#}");
    }
}

/// The file says that the app has a price of its own. After a line of this call put it inside, that is old.
#[test]
fn what_a_line_put_inside_the_price_is_not_called_apart() {
    let paper = json!({"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": "Mobile app: separate price.",
        "quote_lang": "en"});
    let topic = |id: &str, en: &str, apart: Value| json!({"id": id, "kind": "price", "names": {"en": en, "ar": en, "ur": en}, "words": {"en": [en.to_lowercase()]}, "apart": apart});
    let topics = [
        topic("t-website", "Website", Value::Null),
        topic(
            "t-app",
            "App",
            json!({"how": "own_price", "proof": [paper]}),
        ),
    ];
    let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "kind": "client", "topics": topics, "names": [], "private": {"rules": []}});
    let is_from_the_paper =
        |say: &Value| say["item"]["sources"][0]["name"] == json!("Quotation-v2.pdf");
    let question = "Is the app included in the price of the website?";
    let mut talk = Talk::new();
    talk.answers.pack(&pack.to_string());
    talk.asks(question);
    assert!(is_from_the_paper(&talk.answer()));

    talk.puts_the_app_inside("them-1");
    talk.asks(question);
    let say = talk.answer();
    assert!(!is_from_the_paper(&say), "{say:#}");
    // The line is gone, so the paper stands again.
    talk.answers.news(&[News::Unsaid("them-1".into())]);
    talk.hears();
    talk.asks(question);
    assert!(is_from_the_paper(&talk.answer()));
}

/// A recording of the file, a call or a voice note, comes with the answer: the window plays it.
#[test]
fn what_was_recorded_before_comes_with_the_answer() {
    for kind in ["call", "voice_note"] {
        let said = json!({"kind": kind, "recording_id": "r_7", "start_ms": 1_000, "end_ms": 4_000, "said_by": "them", "quote": "5,000 for the website is fine.",
            "quote_lang": "en", "at": "2026-12-20T15:12:00+03:00", "playable": true});
        let deal = json!({"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "at": "2026-12-20T15:12:00+03:00", "proof": [said]});
        let topic = json!({"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}, "words": {"en": ["website"]}, "deal": deal});
        let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "kind": "client", "topics": [topic], "names": [], "private": {"rules": []}});
        let mut talk = Talk::new();
        talk.answers.pack(&pack.to_string());
        talk.asks("What did we agree for the website?");
        let say = talk.answer();
        assert!(note(&say).contains("5,000"), "{say:#}");
        assert_eq!(say["item"]["sources"], json!([said]), "{kind}");
    }
}

/// The file has a price that both agreed on. Our own word since ends it, and a word that nobody knows the side of may be ours;
/// what only the other side names leaves it as it is.
#[test]
fn a_word_of_our_own_side_ends_the_price_of_the_file() {
    let paper = json!({"kind": "document", "file_id": "f_q2", "name": "Contract.pdf", "page": 1, "quote": "Website: 5,000 SAR.", "quote_lang": "en"});
    let deal = json!({"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "at": "2026-12-20T15:12:00+03:00", "proof": [paper]});
    let topic =
        json!({"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}});
    let mut in_file = topic.clone();
    in_file["kind"] = json!("price");
    in_file["words"] = json!({"en": ["website"]});
    in_file["deal"] = deal;
    let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "kind": "client", "topics": [in_file], "names": [], "private": {"rules": []}});
    let value = json!({"kind": "amount", "value": 5_500, "unit": "SAR"});
    for (side, is_still_told) in [("them", true), ("me", false), ("both", false)] {
        for is_in_the_deal in [false, true] {
            let mut talk = Talk::new();
            talk.answers.pack(&pack.to_string());
            talk.asks("What did we agree for the website?");
            assert!(note(&talk.answer()).contains("5,000"));

            let heard = serde_json::from_value(json!(side)).unwrap();
            talk.hears_a_line("x-1", heard, "The website is 5,500 riyals.");
            if is_in_the_deal {
                let proof = json!({"kind": "this_call", "line_id": "x-1", "start_ms": talk.ms - 2_000, "end_ms": talk.ms, "said_by": side,
                    "quote": "The website is 5,500 riyals.", "quote_lang": "en"});
                let offer =
                    json!({"value": value, "by": side, "state": "proposed", "proof": [proof]});
                let item = json!({"id": "ag-1", "version": 1, "topic": topic, "offer": offer});
                let now = json!({"state": "draft", "file_id": "p_james", "items": [item]});
                talk.answers.deal(&serde_json::from_value(now).unwrap());
            } else {
                let said = json!({"line_id": "x-1", "side": side, "topic": topic, "value": value, "act": "offer"});
                let said: Said = serde_json::from_value(said).unwrap();
                talk.answers.news(&[News::Said(said)]);
            }
            talk.hears();
            talk.asks("What did we agree for the website?");
            let say = talk.answer();
            assert_eq!(
                note(&say).contains("5,000"),
                is_still_told,
                "{side}, in the deal: {is_in_the_deal}: {}",
                note(&say)
            );
        }
    }
}

/// The hosting stands in a paper of the file, the website was agreed in this call. The app holds an answer against its line and
/// value only when `why` names both, and here it goes as well when the line says something else.
#[test]
fn a_paper_and_a_price_of_this_call_in_one_answer_go_with_the_price() {
    let paper = json!({"kind": "document", "file_id": "f_cost", "name": "Offer.pdf", "page": 1, "quote": "Hosting: 300 SAR.", "quote_lang": "en"});
    let deal = json!({"value": {"kind": "amount", "value": 300, "unit": "SAR"}, "at": "2026-12-20T15:12:00+03:00", "proof": [paper]});
    let topic = |id: &str, en: &str, ar: &str, ur: &str, deal: &Value| json!({"id": id, "kind": "price", "names": {"en": en, "ar": ar, "ur": ur}, "words": {"en": [en.to_lowercase()]}, "deal": deal});
    let topics = [
        topic("t-website", "Website", "الموقع", "ویب سائٹ", &Value::Null),
        topic("t-hosting", "Hosting", "الاستضافة", "ہوسٹنگ", &deal),
    ];
    let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "kind": "client", "topics": topics, "names": [], "private": {"rules": []}});
    let mut talk = Talk::new();
    talk.answers.pack(&pack.to_string());
    let text = "The website is 5,000 riyals, agreed.";
    talk.hears_a_line("them-1", Side::Them, text);
    let line = json!({"kind": "this_call", "line_id": "them-1", "fact_id": "them-1/f1", "start_ms": talk.ms - 2_000, "end_ms": talk.ms,
        "said_by": "them", "quote": text, "quote_lang": "en"});
    let website =
        json!({"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}});
    let deal = json!({"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "proof": [line]});
    let item = json!({"id": "ag-1", "version": 1, "topic": website, "deal": deal});
    let now = json!({"state": "agreed", "file_id": "p_james", "items": [item]});
    talk.answers.deal(&serde_json::from_value(now).unwrap());
    talk.asks("How much is the website and the hosting?");
    let say = talk.answer();
    let note = note(&say);
    assert!(note.contains("5,000") && note.contains("300"), "{note}");
    let why = json!({"line_id": "them-1", "fact_id": "them-1/f1"});
    assert_eq!(say["item"]["why"], why);
    assert_eq!(say["item"]["sources"], json!([paper]));
    assert_eq!(
        say["made_from"],
        json!([{"line_id": "them-1", "text": text}])
    );

    talk.hears_a_line("them-1", Side::Them, "The website is 4,000 riyals.");
    let gone = json!({"id": say["item"]["id"], "reason": "fact_changed"});
    assert_eq!(talk.hears(), [("say_gone", gone)]);
}

/// What an app sends is held only as far as it is counted.
#[test]
fn an_id_that_is_too_long_is_held_nowhere() {
    let mut talk = Talk::new();
    let before = talk.answers.held.held();
    let id = "x".repeat(MAX_ID_BYTES + 1);
    talk.hears_a_line(&id, Side::Them, "The website is 5,000 riyals.");
    let data =
        json!({"command": "say.ask", "command_id": id, "call": "c_1", "data": {"text": PRICE}});
    let command =
        json!({"type": "job", "do": "command", "call": "c_1", "at_ms": talk.ms, "data": data});
    talk.answers
        .message(command.to_string().as_bytes(), talk.ms);
    assert_eq!((talk.answers.held.held(), talk.hears().len()), (before, 0));

    talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
    let after = talk.answers.held.held();
    assert!(after > before + 2 * LINE_COST, "the line and what it says");
    talk.answers.begin();
    assert_eq!(talk.answers.held.held(), 0, "all of it is given back");
}

/// The app takes no answer without a line that it has settled, and none that names a line with an open yes or "not".
#[test]
fn an_answer_names_a_line_that_the_app_takes() {
    let mut talk = Talk::new();
    talk.answers.begin();
    talk.answers.file(Some("p_james"));
    talk.asks(PRICE);
    assert_eq!(talk.hears(), [], "nobody has spoken yet");

    talk.hears_a_line("me-1", Side::Me, "Hello, James.");
    let not = json!({"id": "them-1/f1", "kind": "not", "value": true, "state": "checking", "ears": 1, "in_shown": [6, 9]});
    let line = json!({"id": "them-1", "side": "them", "n": 1, "rev": 1, "state": "checking", "start_ms": talk.ms + 100, "end_ms": talk.ms + 900,
        "lang": "en", "ears": 1, "shown": {"text": "I can not.", "from": "ear1"}, "facts": [not]});
    talk.send("line.settled", &json!({"line": line}));
    let line = json!({"id": "me-2", "side": "me", "n": 2, "rev": 1, "state": "held", "start_ms": talk.ms + 1_000, "end_ms": talk.ms + 1_900,
        "lang": "en", "ears": 1, "shown": {"text": "Let me see.", "from": "ear1"}, "facts": []});
    talk.send("line.final", &json!({"line": line}));
    talk.asks(PRICE);
    let say = talk.answer();
    assert_eq!(say["item"]["why"], json!({"line_id": "me-1"}));
    // Without the words of that line the app cannot see whether they are others now, and does not show the answer.
    let line = json!([{"line_id": "me-1", "text": "Hello, James."}]);
    assert_eq!(say["made_from"], line);
}

/// After half an hour the words of old lines go, but not those that an answer can stand on.
#[test]
fn a_price_from_the_beginning_of_a_long_call_is_still_known() {
    let mut talk = Talk::new();
    talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
    for n in 0..3 * MOST_LINES {
        talk.hears_a_line(&format!("me-{n}"), Side::Me, "And how are the children?");
        assert!(talk.answers.lines.len() <= MOST_LINES + 1, "{n}");
    }
    talk.asks(PRICE);
    let say = talk.answer();
    assert!(note(&say).contains("5,000"), "{say:#}");
    let line = json!([{"line_id": "them-1", "text": "The website is 5,000 riyals."}]);
    assert_eq!(say["made_from"], line);
}

/// The relay is nearly full: the talk goes, and the price stays with its proof.
#[test]
fn what_no_answer_needs_makes_room_for_the_others() {
    let mut talk = Talk::new();
    talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
    for n in 2..=100 {
        talk.hears_a_line(&format!("them-{n}"), Side::Them, "How are you today?");
    }
    let before = talk.answers.kept_bytes();
    assert_eq!(before, talk.answers.held.held(), "all that is counted");
    talk.answers.make_room();
    let after = talk.answers.kept_bytes();
    assert_eq!(after, talk.answers.held.held(), "it is given back");
    assert!(after < before / 2, "{before} and then {after}");
    let newest = u64::try_from(talk.answers.lines.len()).unwrap();
    assert!(
        newest * 3_000 >= KEPT_MS,
        "the last two minutes stay: {newest}"
    );
    talk.asks(PRICE);
    let say = talk.answer();
    assert!(note(&say).contains("5,000"), "{say}");
    assert_eq!(say["item"]["why"]["line_id"], "them-1");
}

/// The call goes on without memory for it. An answer then says that it does not know, never half of it.
#[test]
fn without_memory_an_answer_knows_nothing_of_the_call() {
    for (most, knows) in [(0, false), (LINE_COST, false), (20 * LINE_COST, true)] {
        let mut talk = Talk::holding(most);
        talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
        talk.asks(PRICE);
        let say = talk.answer();
        assert_eq!(
            note(&say).contains("5,000"),
            knows,
            "{most}: {}",
            note(&say)
        );
        let line = json!([{"line_id": "them-1", "text": "The website is 5,000 riyals."}]);
        assert_eq!(say["made_from"], line, "{most}: the app takes it");
    }
}

#[tokio::test]
async fn a_public_fact_comes_from_the_web_with_its_page() {
    let mut talk = Talk::new();
    talk.offers("them-1", "The website is 5,000 riyals.", 5_000);
    talk.asks(VAT);
    assert_eq!(talk.hears(), [], "nothing before the web has answered");
    talk.web_says(Ok(vat())).await;
    let say = talk.answer();
    assert!(note(&say).ends_with("(SA): 15%"), "{}", note(&say));
    let source = &say["item"]["sources"][0];
    assert_eq!(
        (&source["kind"], &source["place"]),
        (&json!("web"), &json!("zatca.gov.sa"))
    );
    let checked_at = source["checked_at"].as_str().unwrap();
    assert!(checked_at.ends_with("+03:00"), "{checked_at}");
    assert_eq!(say["item"]["why"], json!({"line_id": "them-1"}));
    // The search is written from a table: not a word of the question or the call.
    let asked = talk.page.asked.lock().unwrap().join(" ");
    assert!(
        asked.contains("Saudi Arabia") && !asked.contains("5,000") && !asked.contains("website"),
        "{asked}"
    );
}

#[tokio::test]
async fn whatever_goes_wrong_in_the_web_is_not_sure() {
    for why in [Why::Nothing, Why::TooSlow, Why::Busy, Why::Refused] {
        let mut talk = Talk::new();
        talk.asks(VAT);
        talk.web_says(Err(why)).await;
        let say = talk.answer();
        assert!(note(&say).starts_with("I am not sure"), "{}", note(&say));
        assert_eq!(say["item"].get("sources"), None);
    }
}

#[test]
fn without_the_right_and_for_a_person_nothing_is_looked_up() {
    let mut talk = Talk::new();
    talk.asks("What did Ali pay last time?");
    assert!(note(&talk.answer()).starts_with("I am not sure"));
    talk.answers.allow(true, false);
    talk.asks(VAT);
    assert!(note(&talk.answer()).starts_with("I am not sure"));
    assert!(talk.page.asked.lock().unwrap().is_empty());
}

#[test]
fn a_new_question_another_file_and_the_end_stop_a_search() {
    let mut talk = Talk::new();
    let stopped = |talk: &Talk| talk.page.stopped.load(Ordering::SeqCst);
    talk.asks(VAT);
    talk.asks("What is the VAT in Qatar?");
    assert_eq!(stopped(&talk), 1);
    talk.answers.file(Some("p_sara"));
    assert_eq!(stopped(&talk), 2);
    talk.asks(VAT);
    talk.answers.over();
    assert_eq!(stopped(&talk), 3);
    assert_eq!(talk.hears(), [], "none of them has an answer");
}

/// The window waits for an answer: it comes at once, and not when the search would have ended.
#[test]
fn a_search_that_loses_its_right_says_so_at_once() {
    let mut talk = Talk::new();
    talk.asks(VAT);
    talk.answers.allow(true, false);
    assert!(note(&talk.answer()).starts_with("I am not sure"));
    assert_eq!(talk.page.stopped.load(Ordering::SeqCst), 1);
    talk.answers.allow(true, false);
    assert_eq!(talk.hears(), [], "once");

    // Without the checks nothing is said about anything any more.
    talk.answers.allow(true, true);
    talk.asks(VAT);
    talk.answers.allow(false, false);
    assert_eq!(talk.page.stopped.load(Ordering::SeqCst), 2);
    assert!(talk.hears().iter().all(|(kind, _)| *kind == "say_gone"));
}

/// The same words with a rule and without one: nobody can find out by asking.
#[test]
fn a_question_about_a_limit_tells_nothing() {
    let pack = |rules: Value| {
        let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "kind": "client", "topics": [], "names": [], "private": {"rules": rules}});
        pack.to_string()
    };
    let rule = json!([{"id": "r-1", "text": "Never below 4,300 for the website.", "kind": "min", "value": {"kind": "amount", "value": 4_300, "unit": "SAR"}}]);
    let told = [json!([]), rule].map(|rules| {
        let mut talk = Talk::new();
        talk.answers.pack(&pack(rules));
        talk.asks("What is my lowest price for the website?");
        note(&talk.answer()).to_owned()
    });
    assert_eq!(told[0], told[1]);
    assert!(!told[0].contains("4,300"));
}

#[test]
fn a_command_that_comes_twice_and_an_empty_one_are_no_new_question() {
    let mut talk = Talk::new();
    talk.asks("");
    assert_eq!(talk.hears(), []);
    talk.asks("Who is that?");
    talk.answer();
    talk.commands -= 1;
    talk.asks("Who is that?");
    assert_eq!(talk.hears(), []);
}

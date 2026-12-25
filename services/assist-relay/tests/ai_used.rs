//! The money and the time of every question to a model: what it may cost is set aside before it leaves, every one that left has
//! one line however it ended, and when the money is gone only the models stop. Nobody is really asked here, and the clock is
//! the test's own.

use std::sync::{Arc, Mutex};
use std::time::Duration;

use assist_relay::budget::cost_micros;
use assist_relay::checks::used::{Asker, Asks, Books, COMPANY, CostLine, Costs, Door, Kind, Kinds, Leave, NO_MORE_ANSWERS, Question, WhyNot};
use assist_relay::config::{RelayConfig, Shared};
use assist_relay::hearing::money::Money;
use assist_relay::hearing::room::{Rooms, Share};
use assist_relay::provider::Usage;
use serde_json::json;
use tokio::time::{Instant, advance};

const MODEL: &str = "claude-haiku-5-5";
const ALL: [Kind; 6] = [Kind::FirstLook, Kind::KeepWarm, Kind::Sentence, Kind::ShortReply, Kind::Answer, Kind::Missed];
const IN_TIME: Duration = Duration::from_millis(1_200);
/// A file of 8,000 words is written into the cache, and the answer is as long as it may be.
const MOST: Usage = Usage { input_tokens: 0, cached_input_tokens: 0, cache_write_tokens: 12_000, output_tokens: 300 };
const GUESS: Usage = Usage { input_tokens: 400, cached_input_tokens: 0, cache_write_tokens: 9_000, output_tokens: 300 };
/// What the company says about a question whose file it still had.
const USED: Usage = Usage { input_tokens: 350, cached_input_tokens: 8_700, cache_write_tokens: 0, output_tokens: 90 };

#[derive(Debug, Default)]
struct Purse(Mutex<Vec<CostLine>>);

impl Costs for Purse {
    fn wrote(&self, line: &CostLine) {
        self.0.lock().unwrap().push(line.clone());
    }
}

struct Call {
    asker: Asker,
    money: Money,
    purse: Arc<Purse>,
}

impl Call {
    /// `kind_cents`: the limit of every kind in this call.
    fn new(cents: u64, kind_cents: u64) -> Call {
        let row = json!({"models": [MODEL, "nobody-knows-it"], "timeout_ms": 1_200, "most_asks": 5_000, "most_cents": kind_cents});
        let asks: Asks = ALL.iter().map(|kind| (kind.name().to_owned(), serde_json::from_value(row.clone()).unwrap())).collect();
        let rooms = Arc::new(Rooms::default());
        rooms.told(COMPANY, Share::default());
        let (money, purse) = (Money::of(cents), Arc::new(Purse::default()));
        let door = Door::new(Arc::new(Shared::new(asks)), rooms, money.clone(), Kinds::default());
        let books = Books::new(Arc::new(Shared::new(RelayConfig::built_in())), purse.clone());
        Call { asker: Asker::new(door, books, "c_1", Instant::now()), money, purse }
    }

    fn open(&self, kind: Kind) -> Result<Leave, WhyNot> {
        self.asker.open(question(kind))
    }

    fn lines(&self) -> Vec<CostLine> {
        self.purse.0.lock().unwrap().clone()
    }

    fn door(&self) -> &Door {
        self.asker.door()
    }
}

fn question(kind: Kind) -> Question {
    Question { kind, model: MODEL, language: "ur", most: MOST, guess: GUESS, until: Instant::now() + IN_TIME }
}

fn price(usage: &Usage) -> u64 {
    cost_micros(RelayConfig::built_in().model(MODEL).unwrap(), usage)
}

#[tokio::test(start_paused = true)]
async fn the_highest_price_is_set_aside_before_it_leaves_and_the_rest_comes_back() {
    let call = Call::new(50, 50);
    let leave = call.open(Kind::FirstLook).expect("there is money");
    assert_eq!((call.money.used(), call.lines().len()), (price(&MOST), 0), "before the first byte goes");
    let sent = leave.sent();
    assert_eq!(call.money.used(), price(&MOST));
    sent.answered(Some(USED));
    assert_eq!(call.money.used(), price(&USED));
    assert!(price(&USED) < price(&GUESS) && price(&GUESS) < price(&MOST));
}

#[tokio::test(start_paused = true)]
async fn every_question_that_left_has_one_line_and_the_call_pays_what_stands_in_it() {
    let nothing = Usage::default();
    let call = Call::new(50, 50);
    advance(Duration::from_secs(60)).await;
    // How it ended, what is on the line, and whether somebody counted it.
    let ends = [
        (None, Some(USED), "measured", USED),
        (None, None, "estimated", GUESS),
        (Some(WhyNot::Refused), Some(USED), "measured", USED),
        (Some(WhyNot::Unreadable), None, "estimated", GUESS),
        (Some(WhyNot::NoKey), Some(nothing), "measured", nothing),
        (Some(WhyNot::Down), None, "estimated", GUESS),
        (Some(WhyNot::Late), None, "estimated", GUESS),
        // Last: after this the company is left alone for a while.
        (Some(WhyNot::Busy), Some(nothing), "measured", nothing),
    ];
    let mut paid = 0;
    for (n, (why, used, how, on_the_line)) in ends.into_iter().enumerate() {
        let kind = ALL[n % ALL.len()];
        let mut sent = call.open(kind).expect("there is money and room").sent();
        advance(Duration::from_millis(300)).await;
        sent.first();
        advance(Duration::from_millis(500)).await;
        sent.first();
        match why {
            None => sent.answered(used),
            Some(why) => sent.failed(why, used),
        }
        paid += price(&on_the_line);
        let lines = call.lines();
        assert_eq!((lines.len(), call.money.used()), (n + 1, paid), "{why:?}");
        let line = CostLine {
            call: "c_1".to_owned(),
            kind: kind.name(),
            model: MODEL,
            at_ms: 60_000 + 800 * n as u64,
            input: on_the_line.input_tokens,
            cached: on_the_line.cached_input_tokens,
            written: on_the_line.cache_write_tokens,
            output: on_the_line.output_tokens,
            searches: 0,
            first_ms: Some(300),
            total_ms: 800,
            micro_usd: price(&on_the_line),
            how,
        };
        assert_eq!(lines[n], line);
    }
    assert_eq!(call.open(Kind::Answer).err(), Some(WhyNot::Busy));
    assert_eq!((call.lines().len(), call.money.used()), (8, paid), "what did not leave has no line");
}

#[tokio::test(start_paused = true)]
async fn a_question_that_was_dropped_is_paid_only_when_it_had_left() {
    let call = Call::new(50, 50);
    drop(call.open(Kind::Sentence).expect("there is money"));
    assert_eq!((call.money.used(), call.lines().len()), (0, 0), "it never left");
    drop(call.open(Kind::Sentence).expect("there is money").sent());
    let lines = call.lines();
    assert_eq!((lines.len(), lines[0].how, lines[0].first_ms), (1, "estimated", None), "nobody saw its end");
    assert_eq!((call.money.used(), lines[0].micro_usd), (price(&GUESS), price(&GUESS)));
}

#[tokio::test(start_paused = true)]
async fn however_much_is_asked_at_once_the_call_never_pays_more_than_it_has() {
    let call = Call::new(1, 50);
    let fit = usize::try_from(10_000 / price(&MOST)).unwrap();
    let on_their_way: Vec<_> = (0..100).filter_map(|n| call.open(ALL[n % ALL.len()]).ok()).map(Leave::sent).collect();
    assert_eq!(on_their_way.len(), fit);
    assert!(call.money.used() <= 10_000);
    assert!(!call.door().tells_no_money(), "most of it comes back");
    for sent in on_their_way {
        sent.answered(Some(USED));
    }
    assert_eq!(call.money.used(), fit as u64 * price(&USED));
    assert!(call.open(Kind::FirstLook).is_ok());
}

#[tokio::test(start_paused = true)]
async fn when_the_money_is_gone_nothing_leaves_and_our_user_hears_it_once() {
    let call = Call::new(1, 50);
    let mut asked = 0;
    while let Ok(leave) = call.open(Kind::Sentence) {
        assert!(!call.door().tells_no_money(), "there is some");
        leave.sent().answered(Some(MOST));
        asked += 1;
    }
    assert!(asked > 0 && call.money.used() <= 10_000);
    assert_eq!(call.door().closed(Kind::Sentence, MODEL), Some(WhyNot::NoMoney));
    assert!(call.door().tells_no_money());
    // A new connection of the same call has a copy of the door.
    let again = call.door().clone();
    for kind in ALL {
        assert_eq!(call.open(kind).err(), Some(WhyNot::NoMoney));
        assert!(!again.tells_no_money() && !call.door().tells_no_money(), "once in a call");
    }
    assert_eq!(call.lines().len(), asked, "nothing left");
    assert!(NO_MORE_ANSWERS.ends_with("Captions and checks continue."));
}

#[tokio::test(start_paused = true)]
async fn the_money_of_one_kind_is_not_that_of_another() {
    let call = Call::new(50, 1);
    for kind in [Kind::KeepWarm, Kind::Missed] {
        while let Ok(leave) = call.open(kind) {
            leave.sent().answered(Some(MOST));
        }
        assert_eq!(call.door().closed(kind, MODEL), Some(WhyNot::NoMoney));
        assert!(!call.door().tells_no_money(), "nobody waits for the one, and the other is told where it is asked");
    }
    assert_eq!(call.door().closed(Kind::Sentence, MODEL), None);
    assert!(call.open(Kind::Sentence).is_ok());
}

#[tokio::test(start_paused = true)]
async fn a_model_without_a_price_is_never_asked() {
    let call = Call::new(50, 50);
    let unknown = Question { model: "nobody-knows-it", ..question(Kind::Answer) };
    assert_eq!(call.asker.open(unknown).err(), Some(WhyNot::Off));
    assert_eq!((call.money.used(), call.lines().len()), (0, 0));
}

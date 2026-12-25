//! What the questions to a model may use in one call, asked before each of them leaves.
//!
//! Three things have to say yes, in this order:
//! 1. **The switch.** The server names every kind of question that may be asked, with its models, its time and its limits
//!    (`asks` in `GET /api/internal/madad/engines`, docs/MADAD_API.md). A kind that is not named is off, in a running call too.
//! 2. **The room** at the company ([`crate::hearing::room`]): the live answers and the work of the server run in the same
//!    account, and they come first.
//! 3. **The money**: that of the kind in this call, and that of the call ([`crate::hearing::money`]). The highest price the
//!    question can have is set aside; what it did not cost comes back with the answer.
//!
//! When one of them says no, nothing leaves, it is no fault of the company, and the line is checked without a model.

use std::collections::BTreeMap;
use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use serde::Deserialize;

use super::look::WhyNot;
use crate::config::Shared;
use crate::hearing::money::{Held, Money};
use crate::hearing::numbers::{Job, Row as CountsIn};
use crate::hearing::room::{Pass, Rooms};

/// The company of every model that reads the words of a call, by the server's name for it.
pub const COMPANY: &str = "anthropic";
/// A US cent in millionths of a dollar.
const CENT: u64 = 10_000;

/// The server's row for one kind of question.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct Row {
    /// Which models may be asked, the first one first.
    pub models: Vec<String>,
    /// The longest wait for the whole answer.
    pub timeout_ms: u64,
    /// For one call. A question that was sent counts, also without an answer.
    pub most_asks: u32,
    pub most_cents: u64,
}

/// By the name of the kind. One that is not there is off.
pub type Asks = BTreeMap<String, Row>;

/// What one call has used of each kind. A clone is the same count: it goes on when the call ends and comes back.
#[derive(Debug, Clone, Default)]
pub struct Kinds(Arc<Mutex<BTreeMap<&'static str, Used>>>);

#[derive(Debug, Clone, Copy, Default)]
struct Used {
    asks: u32,
    /// Spent or set aside, in millionths of a US dollar.
    micros: u64,
}

impl Kinds {
    fn all(&self) -> MutexGuard<'_, BTreeMap<&'static str, Used>> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// How many questions of this kind were sent, and what they cost or may still cost.
    pub fn used(&self, kind: &str) -> (u32, u64) {
        self.all().get(kind).map_or((0, 0), |used| (used.asks, used.micros))
    }
}

/// The way out for the questions of one call.
#[derive(Debug, Clone)]
pub struct Door {
    asks: Arc<Shared<Asks>>,
    rooms: Arc<Rooms>,
    money: Money,
    kinds: Kinds,
}

impl Door {
    pub fn new(asks: Arc<Shared<Asks>>, rooms: Arc<Rooms>, money: Money, kinds: Kinds) -> Self {
        Door { asks, rooms, money, kinds }
    }

    /// How long this model may take for this kind of question. `None`: it is not asked at all.
    pub fn time(&self, kind: &str, model: &str) -> Option<Duration> {
        let asks = self.asks.get();
        let row = asks.get(kind).filter(|row| row.models.iter().any(|name| name == model))?;
        Some(Duration::from_millis(row.timeout_ms))
    }

    /// Asks for one question that costs `price` at most, in millionths of a US dollar. It may leave with what comes back.
    pub fn open(&self, kind: &'static str, model: &'static str, price: u64) -> Result<Paid, WhyNot> {
        self.time(kind, model).ok_or(WhyNot::Off)?;
        let pass = self.rooms.one(COMPANY).map_err(|_| WhyNot::Busy)?;
        let (most_asks, most_micros) = self.asks.get().get(kind).map_or((0, 0), |row| (row.most_asks, row.most_cents.saturating_mul(CENT)));
        let mut all = self.kinds.all();
        let used = all.entry(kind).or_default();
        let fits = used.asks < most_asks && used.micros.saturating_add(price) <= most_micros;
        let Some(held) = fits.then(|| self.money.hold(CountsIn { language: "other", engine: model, job: Job::Checks }, price)).flatten() else {
            pass.unused();
            return Err(WhyNot::NoMoney);
        };
        used.asks += 1;
        used.micros += price;
        Ok(Paid { kinds: self.kinds.clone(), kind, price, held, pass })
    }
}

/// A question that may leave. Dropped without [`Paid::settle`], its highest price is spent.
#[derive(Debug)]
#[must_use = "what is not settled is spent"]
pub struct Paid {
    kinds: Kinds,
    kind: &'static str,
    price: u64,
    held: Held,
    pass: Pass,
}

impl Paid {
    /// The question is over, and this is its bill. `is_busy`: the company said "too many" (429), so all calls leave it alone
    /// for a while.
    pub fn settle(self, cost: u64, is_busy: bool) {
        if is_busy {
            self.held.failed("rate_limited", cost);
        } else {
            self.held.answered(cost);
        }
        if let Some(used) = self.kinds.all().get_mut(self.kind) {
            used.micros = used.micros.saturating_sub(self.price).saturating_add(cost);
        }
        self.pass.answered(is_busy);
    }
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::*;
    use crate::hearing::room::Share;

    const KIND: &str = "first_look";
    const MODEL: &str = "a-model";

    struct World {
        asks: Arc<Shared<Asks>>,
        rooms: Arc<Rooms>,
        money: Money,
        door: Door,
    }

    fn world(cents: u64, most_asks: u32, most_cents: u64) -> World {
        let row = json!({KIND: {"models": [MODEL], "timeout_ms": 1_200, "most_asks": most_asks, "most_cents": most_cents}});
        let asks = Arc::new(Shared::new(serde_json::from_value(row).expect("a row")));
        let (rooms, money) = (Arc::<Rooms>::default(), Money::of(cents));
        rooms.told(COMPANY, Share::default());
        let door = Door::new(asks.clone(), rooms.clone(), money.clone(), Kinds::default());
        World { asks, rooms, money, door }
    }

    #[test]
    fn what_a_question_did_not_cost_comes_back_and_what_nobody_settled_is_spent() {
        let World { money, door, .. } = world(1, 9, 1);
        let first = door.open(KIND, MODEL, 6_000).expect("money");
        assert_eq!(door.open(KIND, MODEL, 6_000).err(), Some(WhyNot::NoMoney), "both together would be more than there is");
        first.settle(500, false);
        assert_eq!((money.used(), door.kinds.used(KIND)), (500, (1, 500)));
        drop(door.open(KIND, MODEL, 6_000).expect("money"));
        assert_eq!((money.used(), door.kinds.used(KIND)), (6_500, (2, 6_500)));
    }

    #[test]
    fn the_limits_of_a_kind_hold_although_the_call_has_more_money() {
        let World { money, door, .. } = world(50, 2, 50);
        for _ in 0..2 {
            door.open(KIND, MODEL, 10).expect("one of two").settle(1, false);
        }
        assert_eq!(door.open(KIND, MODEL, 10).err(), Some(WhyNot::NoMoney), "a question that was sent counts");
        assert_eq!(money.used(), 2);
        let World { money, door, .. } = world(50, 9, 1);
        door.open(KIND, MODEL, 9_999).expect("a cent").settle(9_999, false);
        assert_eq!((door.open(KIND, MODEL, 2).err(), money.used()), (Some(WhyNot::NoMoney), 9_999));
    }

    #[test]
    fn a_kind_or_a_model_that_is_not_named_is_off_from_the_next_question_on() {
        let World { asks, money, door, .. } = world(50, 9, 9);
        assert_eq!(door.open("keep_warm", MODEL, 1).err(), Some(WhyNot::Off));
        assert_eq!(door.open(KIND, "another-model", 1).err(), Some(WhyNot::Off));
        let on_its_way = door.open(KIND, MODEL, 1).expect("it is on");
        asks.set(Asks::new());
        assert_eq!((door.open(KIND, MODEL, 1).err(), door.time(KIND, MODEL)), (Some(WhyNot::Off), None));
        on_its_way.settle(1, false);
        assert_eq!(money.used(), 1, "what was off has cost nothing");
    }

    #[tokio::test(start_paused = true)]
    async fn a_busy_company_is_left_alone_by_every_call_and_that_costs_nothing() {
        let World { asks, rooms, door, .. } = world(50, 9, 9);
        let other = Door::new(asks, rooms.clone(), Money::of(50), Kinds::default());
        door.open(KIND, MODEL, 5).expect("room").settle(0, true);
        assert_eq!(other.open(KIND, MODEL, 5).err(), Some(WhyNot::Busy));
        assert_eq!((other.money.used(), other.kinds.used(KIND)), (0, (0, 0)));
        tokio::time::advance(Duration::from_secs(31)).await;
        // Two a minute, and the one that found no money took no place.
        rooms.told(COMPANY, serde_json::from_value(json!({"a_minute": 2})).expect("a share"));
        assert_eq!(other.open(KIND, MODEL, 999_999_999).err(), Some(WhyNot::NoMoney));
        other.open(KIND, MODEL, 5).expect("the first").settle(5, false);
        other.open(KIND, MODEL, 5).expect("the second").settle(5, false);
        assert_eq!(other.open(KIND, MODEL, 5).err(), Some(WhyNot::Busy));
    }

    #[test]
    fn a_row_with_something_missing_is_no_row() {
        let whole = json!({"models": [MODEL], "timeout_ms": 1_200, "most_asks": 9, "most_cents": 9});
        assert!(serde_json::from_value::<Row>(whole.clone()).is_ok());
        for field in ["models", "timeout_ms", "most_asks", "most_cents"] {
            let mut row = whole.clone();
            row.as_object_mut().expect("a row").remove(field);
            assert!(serde_json::from_value::<Row>(row).is_err(), "without {field}");
        }
    }
}

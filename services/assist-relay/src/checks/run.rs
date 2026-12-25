//! The checks of one captioned call, from its lines to its cards.
//!
//! [`Kit`] is what all calls of a relay share: the way to the model with its key and switches, and the way to the packs.
//! [`CallChecks`] belongs to one call and lives in its task ([`crate::hearing`]). The call tells it everything: each message
//! of the app, whose file is open, what its ticket allows, the pack and the answers of the model. What our user should see
//! comes out of [`CallChecks::to_say`], one after the other.
//!
//! **Whose file.** `call.state` names the person our user picked. The checks get the file that is open instead: the one a
//! ticket allows too. When it becomes another one, they are told "no file" first and then the new one, before anything else
//! happens, and every card of the old one goes. A card is sent only while the file is open that it was made from.
//!
//! **A lost connection.** What the app got at the very end nobody knows. So a new connection is told every card that is open,
//! and the ends of those that went. The app takes a card it has as the same one.
//!
//! No word of the call, no name and no value is in a log line: rules, reasons and numbers only.

use std::borrow::Cow;
use std::collections::VecDeque;
use std::fmt;
use std::future::{Future, pending};
use std::mem;
use std::sync::{Arc, OnceLock};
use std::time::Duration;

use madad_checks::{Checks, Out, Step, Tap};
use madad_record::input::{Away, Command, Reason};
use madad_record::record::{self, CallState, Line};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::Value;
use serde_json::value::RawValue;
use tokio::time::Instant;

use super::look::{Answered, Costs, FirstLook, LogCosts, Looks};
use super::pack::{self, Brought, Whose};
use super::used::{Asks, COMPANY, Door, Kinds};
use crate::config::{RelayConfig, Secret, Shared};
use crate::hearing::money::Money;
use crate::hearing::room::{Rooms, Rows};
use crate::internal::InternalApi;
use crate::provider::anthropic;

/// The newest ends of cards that a new connection is told again.
const MOST_GONE: usize = 64;
/// The app says that the pack changed as often as it likes. The server is asked for it this seldom.
const PACK_EVERY: Duration = Duration::from_secs(2);

/// What the checks of all calls share.
#[derive(Debug)]
pub struct Kit {
    look: Arc<FirstLook>,
    /// Madad's own key, which the server gives for calls and for nothing else.
    key: Arc<Shared<Option<Secret>>>,
    asks: Arc<Shared<Asks>>,
    rooms: Arc<Rooms>,
    /// Where the packs come from.
    server: OnceLock<Arc<InternalApi>>,
}

impl Kit {
    /// Without a key, a switch and a server, which come later, the checks are quiet.
    pub fn new(config: Arc<Shared<RelayConfig>>) -> Self {
        Self::at(anthropic::BASE_URL, config, Arc::new(LogCosts))
    }

    /// The same with the model at another address.
    pub fn at(base: &str, config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Self {
        let key = Arc::new(Shared::new(None));
        Kit { look: FirstLook::new(base, key.clone(), config, costs), key, asks: Arc::new(Shared::new(Asks::new())), rooms: Arc::default(), server: OnceLock::new() }
    }

    /// The first one counts.
    pub fn packs_from(&self, server: Arc<InternalApi>) {
        let _ = self.server.set(server);
    }

    /// The key as the server has it now. `None`: it gives none.
    pub fn take_key(&self, key: Option<Secret>) {
        self.key.set(key);
    }

    /// The switches and the room as the server has them now. Without a word on the room at the company nobody knows what the
    /// checks may take from our customers, so nothing is asked.
    pub fn take_rows(&self, rows: &Rows) {
        let share = rows.share(COMPANY);
        if let Some(share) = share {
            self.rooms.told(COMPANY, share);
        }
        self.asks.set(if share.is_some() { rows.asks.clone() } else { Asks::new() });
    }
}

/// Something for our user.
pub(crate) enum Say<'a> {
    /// A new card, or the same one with something else on it.
    Card(&'a Value),
    Gone { id: String, reason: Reason },
}

struct OpenCard {
    id: String,
    /// Whose file it was made from.
    file_id: Option<String>,
    data: Value,
}

enum Word {
    Card(String),
    Gone(String, Reason),
}

impl Word {
    fn id(&self) -> &str {
        match self {
            Word::Card(id) | Word::Gone(id, _) => id,
        }
    }
}

/// The checks of one call.
pub(crate) struct CallChecks {
    kit: Arc<Kit>,
    whose: Whose,
    door: Door,
    /// The ticket allows them.
    allowed: bool,
    /// The newest `call.state`, and where the recording was.
    state: Option<(CallState, u64)>,
    /// Whose file is open.
    file_id: Option<String>,
    checks: Checks,
    /// They begin with the first message of a record.
    looks: Option<Looks>,
    pack: AskedPack,
    open: Vec<OpenCard>,
    gone: VecDeque<(String, Reason)>,
    say: VecDeque<Word>,
    /// Messages that hold a line or a state nobody could read.
    unread: u32,
}

/// The way of the pack of the open file.
#[derive(Default)]
struct AskedPack {
    wanted: bool,
    on_its_way: bool,
    /// When the server was asked last.
    asked: Option<Instant>,
}

/// Numbers only.
impl fmt::Debug for CallChecks {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CallChecks").field("counts", &self.checks.counts()).field("looks", &self.looks).field("open", &self.open.len()).finish_non_exhaustive()
    }
}

#[derive(Deserialize)]
struct Envelope<'m> {
    #[serde(rename = "type", borrow)]
    kind: Cow<'m, str>,
    #[serde(rename = "do", borrow, default)]
    job: Option<Cow<'m, str>>,
    #[serde(borrow, default)]
    data: Option<&'m RawValue>,
}

impl CallChecks {
    pub fn new(kit: Arc<Kit>, whose: Whose, money: Money, kinds: Kinds) -> Self {
        let door = Door::new(kit.asks.clone(), kit.rooms.clone(), money, kinds);
        CallChecks {
            kit,
            whose,
            door,
            allowed: false,
            state: None,
            file_id: None,
            checks: Checks::new(),
            looks: None,
            pack: AskedPack::default(),
            open: Vec::new(),
            gone: VecDeque::new(),
            say: VecDeque::new(),
            unread: 0,
        }
    }

    // ---- what the call says

    /// Another record begins, with nothing of the one before. What the questions have cost stays.
    pub fn begin(&mut self) {
        self.over();
        self.checks = Checks::new();
        self.looks = None;
        (self.state, self.file_id, self.pack) = (None, None, AskedPack::default());
        self.open.clear();
        self.gone.clear();
        self.say.clear();
    }

    /// Whether the newest ticket allows them. Without that they know nothing, and what they have shown goes.
    pub fn allow(&mut self, allowed: bool) {
        if mem::replace(&mut self.allowed, allowed) == allowed {
            return;
        }
        self.over();
        self.checks = Checks::new();
        self.looks = None;
        for card in mem::take(&mut self.open) {
            self.goes(card.id, Reason::Expired);
        }
        self.pack.wanted = self.file_id.is_some();
        self.tell_state();
    }

    /// Every step of [`crate::hearing::file::CallFile::steps`]: whose file is open now.
    pub fn file(&mut self, file_id: Option<&str>) {
        self.file_id = file_id.map(str::to_owned);
        // What was asked for the old one has been stopped.
        (self.pack.wanted, self.pack.on_its_way) = (file_id.is_some(), false);
        self.tell_state();
    }

    /// A message of the app, word for word, sent at `at_ms` of the recording.
    pub fn message(&mut self, message: &[u8], at_ms: u64, now: Instant) {
        let Ok(Envelope { kind, job, data: Some(data) }) = serde_json::from_slice(message) else { return };
        let data = data.get();
        if kind == "call.state" {
            return match serde_json::from_str::<CallState>(data) {
                Ok(state) => self.on_state(state, at_ms),
                Err(_) => self.unread += 1,
            };
        }
        if !self.allowed {
            return;
        }
        let read = match &*kind {
            // Words that still move: nobody checks them.
            "line.words" => Some(()),
            "line.gone" => text(data, "/line_id").map(|id| {
                let out = self.checks.line_gone(&id);
                self.take(out);
            }),
            // It came back in the stream: our user can see it.
            "check.card" => text(data, "/card/id").map(|id| self.checks.shown(&id)),
            // The app took it away itself. It is not told of it again.
            "check.gone" => text(data, "/card_id").map(|id| self.forget_card(&id)),
            "job" if job.as_deref() == Some("command") => read(data).map(|command| self.on_command(&command)),
            kind if kind.starts_with("line.") || kind.starts_with("fact.") => read(data).map(|WithLine { line }| self.on_line(&line, at_ms, now)),
            _ => Some(()),
        };
        self.unread += u32::from(read.is_none());
    }

    fn on_state(&mut self, state: CallState, at_ms: u64) {
        let is_on = state.checks == record::Checks::On;
        let before = self.state.replace((state, at_ms));
        // The app says that more of the file is read now.
        let pack = |state: &Option<(CallState, u64)>| state.as_ref().and_then(|(state, _)| state.pack.clone());
        if self.file_id.is_some() && pack(&before) != pack(&self.state) {
            self.pack.wanted = true;
        }
        self.tell_state();
        if !is_on {
            self.stop_asking();
        }
    }

    /// The newest `call.state`, with the file that is open in place of the one that was picked.
    fn tell_state(&mut self) {
        let Some((state, at_ms)) = self.state.as_mut().filter(|_| self.allowed) else { return };
        state.file_id.clone_from(&self.file_id);
        let out = self.checks.state(state, *at_ms);
        self.take(out);
    }

    fn on_line(&mut self, line: &Line, at_ms: u64, now: Instant) {
        let (step, out) = self.checks.line(line);
        self.take(out);
        if let Step::Look(id) = step {
            let looks = self.looks.get_or_insert_with(|| {
                let began = now.checked_sub(Duration::from_millis(at_ms)).unwrap_or(now);
                Looks::new(self.kit.look.clone(), self.door.clone(), &self.whose.call, began)
            });
            let out = looks.ask(&mut self.checks, &id);
            self.take(out);
        }
    }

    fn on_command(&mut self, command: &Command) {
        let word = |name: &str| command.data.get(name).and_then(Value::as_str);
        let Some(card) = word("card_id") else { return };
        let tap = match command.command.as_str() {
            "card.close" => Tap::Close,
            "card.not_important" => Tap::NotImportant,
            "card.wrong" => Tap::Wrong,
            "card.day" => {
                let out = word("date").map(|date| self.checks.day(card, date)).unwrap_or_default();
                return self.take(out);
            }
            _ => return,
        };
        let out = self.checks.tap(card, tap);
        // The app has taken it away already.
        self.forget_card(card);
        self.take(out);
    }

    /// The ticket is over: no question goes to the model before there is a new one. What is known stays for that.
    pub fn stop_asking(&mut self) {
        if let Some(looks) = &mut self.looks {
            let out = looks.stop(&mut self.checks);
            self.take(out);
        }
    }

    // ---- what comes back

    /// The pack of the open file, when it has to be asked for: for [`crate::hearing::file::CallFile::ask`].
    pub fn wants_pack(&mut self, now: Instant) -> Option<impl Future<Output = Brought> + Send + 'static> {
        let file_id = self.file_id.clone().filter(|_| self.allowed && self.pack.wanted && !self.pack.on_its_way)?;
        let server = self.kit.server.get()?.clone();
        // A file that was just opened does not wait.
        let after = self.pack.asked.map_or(Duration::ZERO, |asked| (asked + PACK_EVERY).saturating_duration_since(now));
        self.pack = AskedPack { wanted: false, on_its_way: true, asked: Some(now + after) };
        Some(pack::fetch(server, self.whose.clone(), file_id, after))
    }

    /// `false`: the server gives this file no more.
    pub fn brought(&mut self, brought: Brought) -> bool {
        self.pack.on_its_way = false;
        if let Brought::Pack(pack) = brought {
            let out = self.checks.pack(self.checks.pick(), *pack);
            self.take(out);
            return true;
        }
        !matches!(brought, Brought::Gone)
    }

    /// The next answer of the model. It may be dropped and called again at any time; without a question it waits for ever.
    pub async fn next(&mut self) -> Answered {
        match &mut self.looks {
            Some(looks) => looks.next().await,
            None => pending().await,
        }
    }

    pub fn answered(&mut self, answered: Answered) {
        let out = answered.tell(&mut self.checks);
        self.take(out);
    }

    // ---- what our user sees

    fn take(&mut self, out: Vec<Out>) {
        for out in out {
            match out {
                Out::Card(card) => {
                    let id = card.item.id.clone();
                    let Ok(data) = serde_json::to_value(&card) else { continue };
                    self.forget_card(&id);
                    self.gone.retain(|(gone, _)| *gone != id);
                    self.open.push(OpenCard { id: id.clone(), file_id: self.file_id.clone(), data });
                    self.say.push_back(Word::Card(id));
                }
                Out::Gone(Away { id, reason }) => self.goes(id, reason),
                // For the agreement of this call.
                Out::Said(_) | Out::Unsaid(_) => {}
            }
        }
        if let Some(looks) = &mut self.looks {
            looks.keep_needed(&self.checks);
        }
    }

    fn goes(&mut self, id: String, reason: Reason) {
        self.forget_card(&id);
        self.gone.push_back((id.clone(), reason));
        if self.gone.len() > MOST_GONE {
            self.gone.pop_front();
        }
        self.say.push_back(Word::Gone(id, reason));
    }

    fn forget_card(&mut self, id: &str) {
        self.open.retain(|open| open.id != id);
        self.say.retain(|word| word.id() != id);
    }

    /// An app is connected: it is told the newest ends, and every card that is open.
    pub fn say_again(&mut self) {
        let gone = self.gone.iter().map(|(id, reason)| Word::Gone(id.clone(), *reason));
        self.say = gone.chain(self.open.iter().map(|open| Word::Card(open.id.clone()))).collect();
    }

    /// The next thing to say. A card of another file than the open one is never said.
    pub fn to_say(&mut self) -> Option<Say<'_>> {
        loop {
            match self.say.pop_front()? {
                Word::Gone(id, reason) => return Some(Say::Gone { id, reason }),
                Word::Card(id) => {
                    if let Some(at) = self.open.iter().position(|open| open.id == id && open.file_id == self.file_id) {
                        return Some(Say::Card(&self.open[at].data));
                    }
                }
            }
        }
    }

    /// How it went: rules and numbers. When the record or the call is over.
    pub fn over(&mut self) {
        let counts = self.checks.counts();
        let unread = mem::take(&mut self.unread);
        if counts.lines == 0 && unread == 0 {
            return;
        }
        let looks = self.looks.as_ref().map(Looks::counts).unwrap_or_default();
        tracing::info!(
            target: "assist_relay::telemetry",
            event = "checks_ended",
            call = %self.whose.call,
            lines = counts.lines,
            cards = counts.cards,
            looks = counts.looks,
            answers = counts.answers,
            lies = counts.lies,
            quiet = ?counts.quiet,
            sent = ?looks,
            unread,
        );
    }
}

#[derive(Deserialize)]
struct WithLine {
    line: Line,
}

fn read<T: DeserializeOwned>(data: &str) -> Option<T> {
    serde_json::from_str(data).ok()
}

fn text(data: &str, at: &str) -> Option<String> {
    read::<Value>(data)?.pointer(at)?.as_str().map(str::to_owned)
}

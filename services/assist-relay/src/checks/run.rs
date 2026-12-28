//! The checks of one captioned call, from its lines to its cards.
//!
//! [`Kit`] is what all calls of a relay share: the way to the model with its key and switches, and the way to the packs.
//! [`CallChecks`] belongs to one call and lives in its task ([`crate::hearing`]). The call tells it everything: each message
//! of the app, whose file is open, what its ticket allows, the pack and the answers of the model. What our user should see
//! comes out of [`CallChecks::next_to_say`], one after the other.
//!
//! **What to say.** Each new card asks for its sentence ([`super::say`]), and so do our user's own taps. At the level "Every
//! line" a line of the other side without a card asks for a short reply, once the first look is done with it. After every
//! change of what is known, a sentence that is not right any more is taken back before anything new is said.
//!
//! **"What did I miss?"** The lines of the last minute are kept for that button ([`super::missed`]) as soon as the ticket allows
//! sentences, also without the right to checks. They stay when another file is opened, and go with the record.
//!
//! **Whose file.** `call.state` names the person our user picked. The checks get the file that is open instead: the one a
//! ticket allows too. When it becomes another one, they are told "no file" first and then the new one, before anything else
//! happens, and every card of the old one goes. A card is sent only while the file is open that it was made from.
//!
//! **A lost connection.** What the app got at the very end nobody knows. So a new connection is told every card that is open,
//! the sentences that can still be on its screen, and the ends of those that went. What it has already it takes as the same.
//!
//! No word of the call, no name and no value is in a log line: rules, reasons and numbers only.

use std::borrow::Cow;
use std::collections::VecDeque;
use std::fmt;
use std::future::{Future, pending};
use std::mem;
use std::sync::{Arc, OnceLock};
use std::time::Duration;

use madad_checks::{Checks, LookId, Out, Said, Step, Tap};
use madad_lookup::Search;
use madad_record::input::{Away, Command, Reason};
use madad_record::record::{self, Agreed, CallState, Level, Line, Purpose, State};
use serde::Deserialize;
use serde::de::DeserializeOwned;
use serde_json::Value;
use serde_json::value::RawValue;
use tokio::sync::Semaphore;
use tokio::time::Instant;

use super::look::{self, Answered, Costs, FirstLook, LogCosts, Looks};
use super::missed::Minute;
use super::pack::{self, Brought, Whose};
use super::say::{self, Answer, Facts, SayId, SayModel, Sayings};
use super::try_it::TRIES_AT_ONCE;
use super::used::{Asker, Asks, COMPANY, Door, Kind, Kinds, WRITERS, WhyNot};
use super::web::{Looks as OnTheWeb, Web};
use crate::config::{RelayConfig, Secret, Shared};
use crate::hearing::lines::MAX_ID_BYTES;
use crate::hearing::money::Money;
use crate::hearing::room::{Rooms, Rows};
use crate::internal::InternalApi;
use crate::provider::anthropic;

/// Whether an empty `say.ask`, the button "Help me answer", brings any good answer to their newest line. Of 15 real ones 1 reached the
/// screen (27 December 2026), and after the other presses nothing happened. `false`: nobody is asked and nothing is paid. The window has
/// the same switch (HELP_ME, desktop/src/madad/strip/actions.tsx). The sentences at cards and what our user asks in words do not go by
/// it. Everything behind it stays and is tested ([`Kit::with_help_me`]). Only a build with MADAD_ALL_ON has it: the owner's own trial.
const HELP_ME: bool = matches!(option_env!("MADAD_ALL_ON"), Some(on) if !on.is_empty());
/// The newest ends of cards and sentences that a new connection is told again.
const MOST_GONE: usize = 64;
/// A command that comes a second time counts once, while it is among the newest.
const MOST_COMMANDS: usize = 64;
/// The app makes the name of a command itself. One that is longer is no name, and what it names is not done.
const LONGEST_COMMAND_ID: usize = 100;
/// So often in a row the checks may name lines to ask about once more. When nobody can be asked, each round ends at once.
const ROUNDS_OF_ASKING: usize = 4;
/// The state of the file (contract, section 6.4) without one that can be compared with.
const NO_FILE: &str = "none";
/// The app says that the pack changed as often as it likes. The server is asked for it this seldom.
const PACK_EVERY: Duration = Duration::from_secs(2);
/// A file that was just opened does not wait for that, for so many of them in a row.
const PACKS_AT_ONCE: usize = 10;
const PACKS_AT_ONCE_EVERY: Duration = Duration::from_secs(20);
/// So long after its line the question for a day may still come, in milliseconds of the recording. A card waits as long for its turn.
const A_DAY_WAITS: u64 = 20_000;

/// What the checks of all calls share.
#[derive(Debug)]
pub struct Kit {
    look: Arc<FirstLook>,
    say: Arc<SayModel>,
    /// Madad's own key, which the server gives for calls and for nothing else.
    key: Arc<Shared<Option<Secret>>>,
    asks: Arc<Shared<Asks>>,
    rooms: Arc<Rooms>,
    /// The way of a question to the web.
    web: Web,
    /// Where the packs come from.
    server: OnceLock<Arc<InternalApi>>,
    /// The sentences that are tried at the same moment ([`super::try_it`]).
    pub(super) tries: Semaphore,
    /// Whether check 4 shows its cards here whatever the crate says.
    days_off: bool,
    /// Whether questions are answered from the web here: [`super::web::ANSWERS`], or what a test says.
    has_web: bool,
    /// Whether an empty press is answered here: [`HELP_ME`], or what a test says.
    helps: bool,
}

impl Kit {
    /// Without a key, a switch and a server, which come later, the checks are quiet.
    pub fn new(config: Arc<Shared<RelayConfig>>) -> Self {
        let key = Arc::new(Shared::new(None));
        Self::with(anthropic::BASE_URL, key.clone(), Web::new(key), config, Arc::new(LogCosts))
    }

    /// The same with the model at another address.
    pub fn at(base: &str, config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Self {
        // Otherwise the first line of the first call waits for the lists of words.
        madad_checks::ready();
        let key = Arc::new(Shared::new(None));
        let web = Web::at(base, key.clone());
        Self::with(base, key, web, config, costs)
    }

    fn with(base: &str, key: Arc<Shared<Option<Secret>>>, web: Web, config: Arc<Shared<RelayConfig>>, costs: Arc<dyn Costs>) -> Self {
        let look = FirstLook::new(base, key.clone(), config.clone(), costs.clone());
        let say = SayModel::on(base, key.clone(), config, costs, look.connections());
        Kit { look, say, key, asks: Arc::new(Shared::new(Asks::new())), rooms: Arc::default(), web, server: OnceLock::new(), tries: Semaphore::new(TRIES_AT_ONCE), days_off: false, has_web: super::web::ANSWERS, helps: HELP_ME }
    }

    /// The same with the cards of check 4, also while no call shows them: for their tests.
    pub fn with_days_off(self) -> Self {
        Kit { days_off: true, ..self }
    }

    /// The same with the answers from the web, or without them, whatever the product does: for their tests.
    pub fn with_web(self, has_web: bool) -> Self {
        Kit { has_web, ..self }
    }

    /// The same with an answer to an empty press, or without one, whatever the product does: for their tests.
    pub fn with_help_me(self, helps: bool) -> Self {
        Kit { helps, ..self }
    }

    fn checks(&self) -> Checks {
        if self.days_off { Checks::with_days_off() } else { Checks::new() }
    }

    /// Looks up a public fact on the web for a call, with its money and its counts.
    pub(crate) fn look_up(&self, call: &str, money: Money, kinds: Kinds, clock: Instant, search: Search) -> OnTheWeb {
        if !self.has_web {
            return Box::pin(std::future::ready(Err(WhyNot::Off)));
        }
        let books = self.look.books();
        let door = Door::new(self.asks.clone(), self.rooms.clone(), &books, money, kinds);
        self.web.ask(&Asker::new(door, books, call, clock), search)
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
            self.rooms.told(COMPANY, share.for_checks());
        }
        self.asks.set(if share.is_some() { rows.asks.clone() } else { Asks::new() });
    }
}

/// Something for our user.
pub(crate) enum Say<'a> {
    /// A new card, or the same one with something else on it.
    Card(&'a Value),
    Gone { id: String, reason: Reason },
    /// A sentence our user can say, whole and checked.
    Sentence(&'a Value),
    SentenceGone { id: String, reason: Reason },
}

/// For the agreement of this call: what the sides said for the topics of the open file, in the order it happened.
#[allow(clippy::large_enum_variant, reason = "only a few of them exist at a time")]
pub(crate) enum News {
    Said(Said),
    /// Nothing of the line with this id counts any more.
    Unsaid(String),
}

/// What the open file knows of a topic before anybody speaks.
pub(crate) struct Point {
    pub topic: record::Topic,
    /// What both sides said yes to.
    pub deal: Option<record::Deal>,
}

struct OpenCard {
    id: String,
    /// Whose file it was made from.
    file_id: Option<String>,
    data: Value,
}

/// A sentence that the app can still have on its screen, or among the earlier answers.
struct OpenSentence {
    id: String,
    file_id: Option<String>,
    card_id: Option<String>,
    is_reply: bool,
    /// The answer to "What did I miss?".
    is_missed: bool,
    data: Value,
}

/// A sentence that is on its way.
struct Asked {
    id: SayId,
    /// Our user asked for it, and waits.
    tapped: bool,
    /// It is the question for a day. No look at a line is waited for.
    at_once: bool,
}

/// What came back from a model.
pub(crate) enum Back {
    Look(Answered),
    Sentence(Box<Answer>),
    /// The points of "What did I miss?".
    Missed(Value),
}

/// "How do I tell them …", on its way to a sentence. Without an id nobody was asked.
struct Wished {
    id: Option<SayId>,
    command_id: String,
}

#[derive(Clone)]
enum Word {
    Card(String),
    Gone(String, Reason),
    Sentence(String),
    SentenceGone(String, Reason),
}

impl Word {
    fn id(&self) -> &str {
        match self {
            Word::Card(id) | Word::Gone(id, _) | Word::Sentence(id) | Word::SentenceGone(id, _) => id,
        }
    }
}

/// The checks of one call.
pub(crate) struct CallChecks {
    kit: Arc<Kit>,
    whose: Whose,
    door: Door,
    money: Money,
    /// The ticket allows them.
    allowed: bool,
    /// The checks that are switched off for this person.
    off: Vec<u8>,
    /// The last ticket is over, and there is no new one: nothing goes to the model.
    no_ticket: bool,
    /// The ticket allows sentences.
    may_write: bool,
    /// What the app believes: whether somebody can write a sentence.
    told_can_write: bool,
    told_can_look: bool,
    /// The same for the file: [`CallChecks::file_state`].
    told_file: FileState,
    /// The newest `call.state`, and where the recording was.
    state: Option<(CallState, u64)>,
    /// Where the recording is.
    at_ms: u64,
    /// Where it was when the last file was closed.
    left_ms: u64,
    /// Whose file is open.
    file_id: Option<String>,
    /// The file that the server gave no more. The app still shows it, so it hears whose file nobody has.
    lost: Option<String>,
    checks: Checks,
    /// They begin with the first message of a record.
    looks: Option<Looks>,
    /// What a sentence can stand on.
    facts: Facts,
    sayings: Option<Sayings>,
    /// Without an answer yet.
    asked: Vec<Asked>,
    /// The newest commands.
    commands: VecDeque<String>,
    /// The newest wish that has no answer yet.
    wished: Option<Wished>,
    /// At the level "Every line": their newest line, until the first look is done with it.
    reply_to: Option<String>,
    /// The last line that had its reply, and its words.
    replied: Option<(String, String)>,
    /// A reply that waits until the first look is done with the line.
    small_talk: Option<Box<Answer>>,
    /// The newest line with a kind yes and no day, until our user has the question for one.
    no_day: Option<String>,
    /// The moment when the clock of the recording stood at 0.
    began: Option<Instant>,
    pack: AskedPack,
    /// When the files that were opened last were asked for.
    opened: VecDeque<Instant>,
    open: Vec<OpenCard>,
    sentences: Vec<OpenSentence>,
    /// For "What did I miss?".
    minute: Minute,
    /// The last press of that button.
    missed_for: Option<String>,
    /// Only ends.
    gone: VecDeque<Word>,
    say: VecDeque<Word>,
    /// A card or a sentence was not said again, because our user has switched the checks off.
    untold: bool,
    news: Vec<News>,
    /// Of a pack that nobody asked for yet.
    points: Option<Vec<Point>>,
    /// Lines came or went since [`Self::kept_now`] was asked.
    is_counted: bool,
    /// [`Self::ask_again`] runs.
    is_asking_again: bool,
    /// Messages that hold a line or a state nobody could read.
    unread: u32,
}

/// What the checks have of the file that our user picked, and which one that is.
#[derive(Clone, PartialEq, Eq)]
pub struct FileState {
    pub file_id: Option<String>,
    /// `reading`, `ready` or `none`.
    pub state: &'static str,
}

/// Without whose file it is.
impl fmt::Debug for FileState {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("FileState").field("state", &self.state).finish_non_exhaustive()
    }
}

/// The way of the pack of the open file.
#[derive(Default)]
struct AskedPack {
    wanted: bool,
    on_its_way: bool,
    /// When the server was asked for it last.
    asked: Option<Instant>,
    /// So many tries in a row brought nothing, and the next one is then.
    failed: u32,
    again_at: Option<Instant>,
    /// The newest pack of this file that came.
    version: Option<u64>,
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
        let door = Door::new(kit.asks.clone(), kit.rooms.clone(), &kit.look.books(), money.clone(), kinds.clone());
        CallChecks {
            checks: kit.checks(),
            kit,
            whose,
            door,
            money,
            allowed: false,
            off: Vec::new(),
            no_ticket: false,
            may_write: false,
            told_can_write: true,
            told_can_look: true,
            told_file: FileState { file_id: None, state: NO_FILE },
            state: None,
            at_ms: 0,
            left_ms: 0,
            file_id: None,
            lost: None,
            looks: None,
            facts: Facts::new(),
            sayings: None,
            asked: Vec::new(),
            commands: VecDeque::new(),
            wished: None,
            reply_to: None,
            replied: None,
            small_talk: None,
            no_day: None,
            began: None,
            pack: AskedPack::default(),
            opened: VecDeque::new(),
            open: Vec::new(),
            sentences: Vec::new(),
            minute: Minute::default(),
            missed_for: None,
            gone: VecDeque::new(),
            say: VecDeque::new(),
            untold: false,
            news: Vec::new(),
            points: None,
            is_counted: true,
            is_asking_again: false,
            unread: 0,
        }
    }

    // ---- what the call says

    /// Another record begins, with nothing of the one before. What the questions have cost stays.
    pub fn begin(&mut self) {
        self.over();
        self.know_nothing();
        (self.state, self.file_id, self.pack, self.began, self.untold) = (None, None, AskedPack::default(), None, false);
        (self.at_ms, self.left_ms, self.lost) = (0, 0, None);
        // The numbers of the taps may begin anew too.
        self.commands.clear();
        self.open.clear();
        self.sentences.clear();
        self.minute.begin();
        self.gone.clear();
        self.say.clear();
        self.news.clear();
        (self.points, self.is_counted) = (None, false);
    }

    /// Whether the newest ticket allows them. Without that they know nothing, and what they have shown goes.
    pub fn allow(&mut self, allowed: bool) {
        self.no_ticket = false;
        if mem::replace(&mut self.allowed, allowed) == allowed {
            return;
        }
        self.over();
        self.know_nothing();
        self.news.clear();
        (self.points, self.pack.version, self.is_counted) = (None, None, false);
        for card in mem::take(&mut self.open) {
            self.goes(card.id, Reason::Expired);
        }
        for sentence in mem::take(&mut self.sentences) {
            self.sentence_goes(sentence.id, Reason::Expired);
        }
        self.pack.wanted = self.file_id.is_some();
        self.tell_state(Reason::FileChanged);
    }

    /// The checks that are switched off for this person, by the numbers of their cards, as the newest ticket names them. They show no
    /// card and no sentence for one, and what they have shown is taken back.
    pub fn switch_off(&mut self, off: Vec<u8>) {
        if self.off == off {
            return;
        }
        let out = self.checks.switch_off(&off);
        self.off = off;
        self.take(out);
    }

    /// What the newest ticket says: the server learned something for this file at that moment (`pack_v`), for example from
    /// papers that it read during the call. A pack from before it is asked for again, once for each ticket. The first pack is
    /// on its way anyway.
    pub fn file_has_changed(&mut self, at: Option<u64>) {
        if self.pack.version.is_some_and(|version| at.is_some_and(|at| version < at)) {
            self.pack.wanted = true;
        }
    }

    fn know_nothing(&mut self) {
        self.checks = self.kit.checks();
        // Nothing is shown yet, so nothing goes.
        self.checks.switch_off(&self.off);
        (self.looks, self.sayings, self.reply_to, self.replied, self.small_talk, self.no_day) = (None, None, None, None, None, None);
        self.facts = Facts::new();
        self.asked.clear();
    }

    /// Whether the newest ticket allows sentences.
    pub fn allow_sentences(&mut self, allowed: bool) {
        self.may_write = allowed;
        if !allowed {
            self.stop_writing();
        }
    }

    /// Every step of [`crate::hearing::file::CallFile::steps`]: whose file is open now.
    pub fn file(&mut self, file_id: Option<&str>) {
        if self.file_id.is_some() {
            self.left_ms = self.at_ms;
        }
        self.lost = self.lost.take().filter(|lost| file_id.is_none() && self.file_id.as_ref() == Some(lost));
        self.file_id = file_id.map(str::to_owned);
        self.news.clear();
        // What was asked for the old one has been stopped.
        self.pack = AskedPack { wanted: file_id.is_some(), ..AskedPack::default() };
        (self.points, self.reply_to, self.no_day) = (None, None, None);
        // The lines stay: they were said in this call, whoever is picked.
        self.minute.stop();
        self.tell_state(Reason::FileChanged);
        self.checks.left_the_old_file(self.left_ms);
    }

    /// A message of the app, word for word, sent at `at_ms` of the recording.
    pub fn message(&mut self, message: &[u8], at_ms: u64, now: Instant) {
        let Ok(Envelope { kind, job, data: Some(data) }) = serde_json::from_slice(message) else { return };
        let data = data.get();
        self.at_ms = self.at_ms.max(at_ms);
        if kind == "call.state" {
            return match serde_json::from_str::<CallState>(data) {
                Ok(state) => self.on_state(state, at_ms),
                Err(_) => self.unread += 1,
            };
        }
        if !self.allowed && !self.may_write {
            return;
        }
        self.began.get_or_insert_with(|| now.checked_sub(Duration::from_millis(at_ms)).unwrap_or(now));
        let has_line = !matches!(&*kind, "line.words" | "line.gone") && (kind.starts_with("line.") || kind.starts_with("fact."));
        let line = if has_line { read(data).map(|WithLine { line }| line).filter(has_short_ids) } else { None };
        // The last minute needs no checks, only the right to sentences.
        if let Some(line) = &line {
            self.minute.line(line, at_ms);
        } else if kind == "line.gone"
            && let Some(id) = text(data, "/line_id")
        {
            self.minute.gone(&id);
        }
        if kind == "job" && job.as_deref() == Some("command") {
            match read(data) {
                Some(command) => self.on_command(&command, at_ms),
                None => self.unread += 1,
            }
            return;
        }
        if !self.allowed {
            return;
        }
        let read = match &*kind {
            // Words that still move: nobody checks them.
            "line.words" => Some(()),
            "line.gone" => text(data, "/line_id").map(|id| {
                self.is_counted = false;
                let out = self.checks.line_gone(&id);
                self.facts.line_gone(&id);
                self.take_for(out, None, Reason::LineGone);
            }),
            // It came back in the stream: our user can see it.
            "check.card" => text(data, "/card/id").map(|id| self.checks.shown(&id)),
            // The app took it away itself: another card stands there now, or it was told to.
            "check.gone" => read(data).map(|CardGone { card_id, reason }| {
                let reason = serde_json::from_value(reason).unwrap_or(Reason::Replaced);
                self.has_left(&card_id, reason);
                self.keep_sentences(reason);
                self.ask_for_a_day();
            }),
            _ if has_line => line.map(|line| self.on_line(&line, kind != "line.final")),
            _ => Some(()),
        };
        self.unread += u32::from(read.is_none());
    }

    fn on_state(&mut self, state: CallState, at_ms: u64) {
        let is_on = state.checks == record::Checks::On;
        let before = self.state.replace((state, at_ms));
        // The app says that more of the file is read now. `none`, `reading` and `ready` are this relay's own word on its way back.
        let read = |state: &Option<(CallState, u64)>| state.as_ref().and_then(|(state, _)| state.pack.as_ref()).map_or((None, None), |pack| (pack.read, pack.of));
        if self.file_id.is_some() && read(&before) != read(&self.state) {
            self.pack.wanted = true;
        }
        self.tell_state(Reason::FactChanged);
        if !is_on {
            self.stop_asking();
        } else if mem::take(&mut self.untold) {
            self.say_again();
        }
    }

    /// The newest `call.state`, with the file that is open in place of the one that was picked.
    fn tell_state(&mut self, reason: Reason) {
        let Some((state, at_ms)) = self.state.as_mut().filter(|_| self.allowed) else { return };
        state.file_id.clone_from(&self.file_id);
        self.is_counted = false;
        self.facts.state(state);
        let out = self.checks.state(state, *at_ms);
        self.take_for(out, None, reason);
    }

    fn on_line(&mut self, line: &Line, is_settled: bool) {
        self.is_counted = false;
        let (step, out) = self.checks.line(line);
        self.facts.line(line, is_settled);
        self.take(out);
        self.facts.forget_before(self.checks.begins_ms());
        if let Step::Look(id) = step {
            self.look_at(&id);
        }
        // A line that does not count is not answered. When it counts again, it is a new one.
        let is_to_answer = self.facts.is_to_answer(&line.id);
        if !is_to_answer {
            self.replied.take_if(|(id, _)| *id == line.id);
        }
        let is_every_line = self.state.as_ref().is_some_and(|(state, _)| state.level == Level::EveryLine && state.state == record::Moment::Live);
        let is_new = || self.replied.as_ref().is_none_or(|(id, text)| *id != line.id || *text != line.shown.text);
        // A number can still bring a card, and then there is no small talk.
        let is_plain = is_settled || line.facts.is_empty();
        if is_every_line && is_to_answer && is_plain && line.state != State::Moving && is_new() {
            self.reply_to = Some(line.id.clone());
            self.replied = Some((line.id.clone(), line.shown.text.clone()));
        }
        self.reply();
    }

    /// About the memory of the lines they keep, with what the sentences keep of them, once after every change.
    pub fn kept_now(&mut self) -> Option<usize> {
        (!mem::replace(&mut self.is_counted, true)).then(|| self.kept())
    }

    fn kept(&self) -> usize {
        self.checks.kept_bytes() + self.facts.bytes()
    }

    /// There is less room for this call: its oldest lines go. The answer: about the memory of the others.
    pub fn keep_within(&mut self, room: usize) -> usize {
        // The sentences forget the same lines, so both have less in the same measure.
        let (lines, all) = (self.checks.kept_bytes() as u64, self.kept().max(1) as u64);
        let out = self.checks.keep_within((room as u64 * lines / all) as usize);
        self.take(out);
        self.facts.forget_before(self.checks.begins_ms());
        self.kept()
    }

    /// Asks for the first look at a line.
    fn look_at(&mut self, id: &LookId) {
        if self.no_ticket {
            let out = self.checks.no_look(id);
            return self.take(out);
        }
        let began = self.began.unwrap_or_else(Instant::now);
        let looks = self.looks.get_or_insert_with(|| Looks::new(self.kit.look.clone(), self.door.clone(), &self.whose.call, began));
        let out = looks.ask(&mut self.checks, id);
        self.take(out);
    }

    fn on_command(&mut self, command: &Command, at_ms: u64) {
        let word = |name: &str| command.data.get(name).and_then(Value::as_str);
        let command_id = command.command_id.clone();
        if command_id.len() > LONGEST_COMMAND_ID || self.commands.contains(&command_id) {
            return;
        }
        if self.commands.len() >= MOST_COMMANDS {
            self.commands.pop_front();
        }
        self.commands.push_back(command_id.clone());
        if command.command == "say.missed" {
            return self.ask_missed(command_id, at_ms);
        }
        if !self.allowed {
            return;
        }
        match (command.command.as_str(), word("id")) {
            ("say.ask", _) if word("text").is_none_or(|text| text.trim().is_empty()) => {
                if self.kit.helps {
                    self.ask_for(say::Reason::Ask { command_id });
                }
                return;
            }
            // Something in words has another way, and it takes the place of the wish before it. If it is one itself, [`CallChecks::wish`]
            // is called next.
            ("say.ask", _) => return self.forget_wish(),
            ("say.another", Some(id)) => {
                self.ask_for(say::Reason::Another { id: id.to_owned(), command_id });
                return;
            }
            ("say.close", Some(id)) => return self.forget_sentence(id),
            _ => {}
        }
        let Some(card) = word("card_id") else { return };
        let (tap, reason) = match command.command.as_str() {
            "card.close" => (Tap::Close, Reason::Closed),
            "card.not_important" => (Tap::NotImportant, Reason::NotImportant),
            "card.wrong" => (Tap::Wrong, Reason::Wrong),
            "card.day" => {
                let out = word("date").map(|date| self.checks.day(card, date)).unwrap_or_default();
                return self.take_for(out, Some(command_id), Reason::Replaced);
            }
            _ => return,
        };
        let out = self.checks.tap(card, tap);
        self.has_left(card, reason);
        self.take_for(out, None, reason);
    }

    /// The ticket is over: no question goes to the model before there is a new one, also when the file comes only now. What is known
    /// stays for that.
    pub fn ticket_is_over(&mut self) {
        self.no_ticket = true;
        self.stop_asking();
    }

    fn stop_asking(&mut self) {
        if let Some(looks) = &mut self.looks {
            let out = looks.stop(&mut self.checks);
            self.take(out);
        }
        self.stop_writing();
    }

    // ---- what comes back

    /// The pack of the open file, when it has to be asked for: for [`crate::hearing::file::CallFile::ask`].
    pub fn wants_pack(&mut self, now: Instant) -> Option<impl Future<Output = Brought> + Send + 'static> {
        let file_id = self.file_id.clone().filter(|_| self.allowed && self.pack.wanted && !self.pack.on_its_way)?;
        let server = self.kit.server.get()?.clone();
        let at = if let Some(at) = self.pack.again_at.or(self.pack.asked.map(|asked| asked + PACK_EVERY)) {
            now.max(at)
        } else {
            let first = if self.opened.len() < PACKS_AT_ONCE { None } else { self.opened.pop_front() };
            let at = first.map_or(now, |first| now.max(first + PACKS_AT_ONCE_EVERY));
            self.opened.push_back(at);
            at
        };
        (self.pack.wanted, self.pack.on_its_way, self.pack.asked, self.pack.again_at) = (false, true, Some(at), None);
        Some(pack::fetch(server, self.whose.clone(), file_id, at.saturating_duration_since(now), self.pack.failed))
    }

    /// `false`: the server gives this file no more.
    pub fn brought(&mut self, brought: Brought) -> bool {
        self.pack.on_its_way = false;
        let wait = match &brought {
            Brought::Failed => pack::wait(self.pack.failed + 1),
            Brought::Unreadable => pack::LONGEST_WAIT,
            Brought::Pack(..) | Brought::Gone => Duration::ZERO,
        };
        if wait > Duration::ZERO {
            self.pack.failed = self.pack.failed.saturating_add(1);
            (self.pack.wanted, self.pack.again_at) = (true, Some(Instant::now() + wait));
            return true;
        }
        if let Brought::Pack(pack, of_sentences, _) = brought {
            self.pack.failed = 0;
            if let Some(pack) = of_sentences {
                self.facts.pack(pack);
            }
            if self.pack.version.is_none_or(|version| version < pack.version()) {
                self.pack.version = Some(pack.version());
                self.points = Some(pack.points().map(|(topic, deal)| Point { topic, deal }).collect());
            }
            let (looks, out) = self.checks.pack(self.checks.pick(), *pack);
            self.take(out);
            // What was said while the file was on its way.
            for id in &looks {
                self.look_at(id);
            }
            return true;
        }
        self.lost.clone_from(&self.file_id);
        false
    }

    /// After [`CallChecks::brought`]: the model reads the open file before the first line needs it.
    pub fn warm(&mut self) {
        let Some((state, _)) = self.state.as_ref().filter(|(state, _)| self.allowed && !self.no_ticket && state.checks == record::Checks::On) else { return };
        // Before the first line the recording may be running for long already.
        let (now, so_far) = (Instant::now(), Duration::from_millis(self.at_ms));
        let began = self.began.unwrap_or_else(|| now.checked_sub(so_far).unwrap_or(now));
        let looks = self.looks.get_or_insert_with(|| Looks::new(self.kit.look.clone(), self.door.clone(), &self.whose.call, began));
        looks.warm(&self.checks, &state.sides.them.lang);
    }

    /// What the checks have of the file that our user picked: only with `ready` does a line without a card mean that it fits.
    /// `none` also when the server cannot give it now, and while no file is open here.
    fn file_state(&self) -> FileState {
        let state = if self.file_id.is_none() || !self.allowed || self.kit.server.get().is_none() {
            NO_FILE
        } else if self.pack.version.is_some() {
            "ready"
        } else if self.pack.failed > 0 {
            NO_FILE
        } else {
            "reading"
        };
        FileState { file_id: self.file_id.as_ref().or(self.lost.as_ref()).cloned(), state }
    }

    /// For the first message of a connection. `None`: there is no file here.
    pub fn file_now(&mut self) -> Option<FileState> {
        self.told_file = self.file_state();
        Some(self.told_file.clone()).filter(|now| now.state != NO_FILE)
    }

    /// The same, only when it is not what the app was told last. Another file is told also when the word stays the same.
    pub fn file_changed(&mut self) -> Option<FileState> {
        let now = self.file_state();
        (mem::replace(&mut self.told_file, now.clone()) != now).then_some(now)
    }

    /// The next answer of the model. It may be dropped and called again at any time; without a question it waits for ever.
    pub async fn next(&mut self) -> Back {
        let (looks, sayings, minute) = (&mut self.looks, &mut self.sayings, &mut self.minute);
        let look = async {
            match looks {
                Some(looks) => looks.next().await,
                None => pending().await,
            }
        };
        let sentence = async {
            match sayings {
                Some(sayings) => sayings.next().await,
                None => pending().await,
            }
        };
        tokio::select! {
            answered = look => Back::Look(answered),
            answer = sentence => Back::Sentence(Box::new(answer)),
            points = minute.next() => Back::Missed(points),
        }
    }

    pub fn answered(&mut self, back: Back) {
        match back {
            Back::Look(answered) => {
                let out = answered.tell(&mut self.checks);
                self.take(out);
                self.reply();
            }
            Back::Sentence(answer) => self.say_it(answer),
            Back::Missed(points) => self.say_missed(points),
        }
    }

    // ---- what to say

    /// Our user typed what they want to say. Its end is a sentence, or [`CallChecks::unanswered`].
    pub fn wish(&mut self, text: &str, command_id: String) {
        self.forget_wish();
        let id = self.ask_for(say::Reason::Question { text: text.into(), command_id: command_id.clone() });
        self.wished = Some(Wished { id, command_id });
    }

    fn forget_wish(&mut self) {
        let Some(Wished { id: Some(id), .. }) = self.wished.take() else { return };
        self.asked.retain(|asked| asked.id != id);
        if let Some(sayings) = &mut self.sayings {
            sayings.stop(&id);
        }
    }

    /// The command of a wish that ended without a sentence, however it ended: once, after every step of the call.
    pub fn unanswered(&mut self) -> Option<String> {
        let is_open = |id: &SayId| self.asked.iter().any(|asked| asked.id == *id);
        self.wished.take_if(|wished| !wished.id.as_ref().is_some_and(is_open)).map(|wished| wished.command_id)
    }

    /// Asks for a sentence, when the ticket allows one and the checks are on.
    fn ask_for(&mut self, reason: say::Reason) -> Option<SayId> {
        if self.no_ticket || !self.may_write || !self.state.as_ref().is_some_and(|(state, _)| state.checks == record::Checks::On) {
            return None;
        }
        let at_once = matches!(reason, say::Reason::NoDay { .. });
        let tapped = !at_once && !matches!(reason, say::Reason::EveryLine | say::Reason::Card { command_id: None, .. });
        let began = self.began.unwrap_or_else(Instant::now);
        let sayings = self.sayings.get_or_insert_with(|| Sayings::new(self.kit.say.clone(), self.door.clone(), &self.whose.call, began));
        let id = sayings.ask(reason, &self.facts);
        // A newer question may have taken the place of an older one, or be the same.
        self.asked.retain(|asked| asked.id != id && sayings.still_good(&asked.id, &self.facts));
        self.asked.push(Asked { id: id.clone(), tapped, at_once });
        Some(id)
    }

    /// The question for a day, once for its line. Another card that is open goes first: one thing at a time.
    fn ask_for_a_day(&mut self) {
        let Some(line_id) = &self.no_day else { return };
        let is_there = self.sayings.as_ref().is_some_and(|sayings| sayings.asks_for_a_day(line_id));
        let is_recent = self.facts.end_of(line_id).is_some_and(|end| end + A_DAY_WAITS >= self.at_ms);
        if is_there || !is_recent || !self.facts.has_no_day(line_id) {
            self.no_day = None;
            return;
        }
        let its_card = self.facts.card_of_the_word(line_id);
        if self.open.iter().all(|card| Some(card.id.as_str()) == its_card)
            && let Some(line_id) = self.no_day.take()
        {
            self.ask_for(say::Reason::NoDay { line_id });
        }
    }

    /// A short reply to their newest line: when no card is open and our user waits for nothing, and not before the first look
    /// is done with the line. It could still bring a card.
    fn reply(&mut self) {
        if self.is_waited_for(self.reply_to.as_deref()) {
            return;
        }
        if let Some(answer) = self.small_talk.take()
            && self.sayings.as_ref().is_some_and(|sayings| sayings.still_good(answer.id(), &self.facts))
        {
            self.say_it(answer);
        }
        let Some(line_id) = self.reply_to.take() else { return };
        if self.open.is_empty() && !self.facts.has_no_day(&line_id) && !self.asked.iter().any(|asked| asked.tapped) {
            self.ask_for(say::Reason::EveryLine);
        }
    }

    /// A sentence came, or word that there is none: then the screen stays as it is.
    fn say_it(&mut self, answer: Box<Answer>) {
        let asked = self.asked.iter().find(|asked| asked.id == *answer.id());
        let (is_tapped, at_once) = asked.map_or((false, false), |asked| (asked.tapped, asked.at_once));
        self.asked.retain(|asked| asked.id != *answer.id());
        let (Some(say), Some(data)) = (answer.say().map(|say| &say.item), answer.json()) else { return };
        self.wished.take_if(|wished| wished.id.as_ref() == Some(answer.id()));
        // It was written before its line had settled. With that a card can come, and then there is no small talk.
        if !is_tapped && say.card_id.is_none() {
            if self.is_waited_for(Some(&say.why.line_id)) && !at_once {
                self.small_talk = Some(answer);
                return;
            }
            if !self.open.is_empty() {
                return self.forget_sentence(answer.id().as_str());
            }
        }
        let (id, is_reply) = (say.id.clone(), say.purpose == Purpose::Reply);
        // It takes the place of the one before, which nobody can see any more. A sentence whose card still waits for its turn
        // stays, and the side panel keeps every answer.
        let is_off = |old: &OpenSentence| old.is_reply && (old.card_id == say.card_id || !self.open.iter().any(|card| Some(&card.id) == old.card_id.as_ref()));
        self.sentences.retain(|old| !is_off(old));
        self.sentences.push(OpenSentence { id: id.clone(), file_id: self.file_id.clone(), card_id: say.card_id.clone(), is_reply, is_missed: false, data });
        self.say.push_back(Word::Sentence(id));
    }

    /// "What did I miss?", pressed at `at_ms` of the recording.
    fn ask_missed(&mut self, command_id: String, at_ms: u64) {
        let Some((state, _)) = self.state.as_ref().filter(|(state, _)| self.may_write && !self.no_ticket && state.checks == record::Checks::On) else { return };
        let began = self.began.unwrap_or_else(Instant::now);
        let asker = Asker::new(self.door.clone(), self.kit.look.books(), &self.whose.call, began);
        self.minute.ask(Some(&asker), &self.kit.look, at_ms, &state.sides.me.lang);
        self.missed_for = Some(command_id);
    }

    /// They stand on lines of this call and on no card, so only the app takes them back, when one of the lines changes.
    fn say_missed(&mut self, mut data: Value) {
        let Some(id) = data["item"]["id"].as_str().map(str::to_owned) else { return };
        if let Some(command_id) = self.missed_for.take() {
            data["item"]["command_id"] = command_id.into();
        }
        self.sentences.retain(|old| !old.is_missed);
        self.sentences.push(OpenSentence { id: id.clone(), file_id: self.file_id.clone(), card_id: None, is_reply: false, is_missed: true, data });
        self.say.push_back(Word::Sentence(id));
    }

    /// After every change of what is known: a question that nobody needs any more ends, and a sentence that is not right any more
    /// is taken back.
    fn keep_sentences(&mut self, reason: Reason) {
        let Some(sayings) = &mut self.sayings else { return };
        let gone = sayings.keep_good(&self.facts);
        self.asked.retain(|asked| sayings.still_good(&asked.id, &self.facts));
        for id in gone {
            // One that has left the screen already goes without a word.
            if self.sentences.iter().any(|open| open.id == id.as_str()) {
                self.sentence_goes(id.as_str().to_owned(), reason);
            }
        }
    }

    fn sentence_goes(&mut self, id: String, reason: Reason) {
        self.forget_sentence(&id);
        self.ends(Word::SentenceGone(id, reason));
    }

    fn forget_sentence(&mut self, id: &str) {
        if let Some(sayings) = &mut self.sayings {
            sayings.stop(&id.into());
        }
        self.sentences.retain(|open| open.id != id);
        self.say.retain(|word| word.id() != id);
    }

    fn stop_writing(&mut self) {
        (self.reply_to, self.no_day) = (None, None);
        self.minute.stop();
        for asked in mem::take(&mut self.asked) {
            if let Some(sayings) = &mut self.sayings {
                sayings.stop(&asked.id);
            }
        }
    }

    /// Whether a question about a line has no answer yet.
    pub fn is_asking(&self) -> bool {
        self.looks.as_ref().is_some_and(|looks| looks.open() > 0)
    }

    /// Whether the first look may still bring a card for this line, or another line still waits for it. A slow answer about an older
    /// line holds nobody up.
    fn is_waited_for(&self, line_id: Option<&str>) -> bool {
        self.looks.as_ref().is_some_and(|looks| looks.is_waited_for(line_id))
    }

    /// Whether every line that needed the model had an answer that fits it. If not, the rules have decided alone, or the line
    /// stayed quiet.
    pub fn is_sure(&self) -> bool {
        let counts = self.checks.counts();
        counts.looks == counts.answers
    }

    // ---- the agreement of this call

    /// What the sides said since the last time, for whoever asks after every step of the call. After a change of the file there is nothing of the old one in it.
    pub fn news(&mut self) -> Vec<News> {
        mem::take(&mut self.news)
    }

    /// The points of the open file, once for each new pack of it.
    pub fn points(&mut self) -> Option<Vec<Point>> {
        self.points.take()
    }

    /// The deal of this call as it stands now, by both sides' yes in this relay and never by the app's word. From here on a number is compared with it. One of another file changes nothing.
    pub fn deal(&mut self, agreed: &Agreed) {
        self.facts.agreed(agreed);
        let out = self.checks.deal(agreed);
        self.take(out);
    }

    // ---- what our user sees

    fn take(&mut self, out: Vec<Out>) {
        self.take_for(out, None, Reason::FactChanged);
    }

    /// `command_id`: our user's tap that brought this. `reason`: why a sentence would have to leave now.
    fn take_for(&mut self, out: Vec<Out>, command_id: Option<String>, reason: Reason) {
        self.is_counted &= out.is_empty();
        for out in &out {
            self.facts.take(out);
        }
        // What is not right any more goes before anything new is said.
        self.keep_sentences(reason);
        let mut cards = Vec::new();
        for out in out {
            match out {
                Out::Card(card) => {
                    let id = card.item.id.clone();
                    let Ok(data) = serde_json::to_value(&card) else { continue };
                    self.forget_card(&id);
                    self.gone.retain(|gone| gone.id() != id);
                    cards.push(id.clone());
                    self.open.push(OpenCard { id: id.clone(), file_id: self.file_id.clone(), data });
                    self.say.push_back(Word::Card(id));
                }
                Out::Gone(Away { id, reason }) => self.goes(id, reason),
                Out::Said(said) => self.news.push(News::Said(said)),
                Out::Unsaid(line_id) => self.news.push(News::Unsaid(line_id)),
                Out::NoDay { line_id, .. } => self.no_day = Some(line_id),
                // The facts know it already.
                Out::NoDayGone(_) => {}
            }
        }
        if let Some(looks) = &mut self.looks {
            looks.keep_needed(&self.checks);
        }
        for card_id in cards {
            self.ask_for(say::Reason::Card { card_id, command_id: command_id.clone() });
        }
        self.ask_for_a_day();
        self.ask_again();
    }

    /// More is known now of what one of our lines may be a yes to. What comes of a question goes through [`Self::take_for`] too, and that asks for
    /// nothing while this runs: it is this loop that goes on, and it has an end. What is left then is asked about after the next message.
    fn ask_again(&mut self) {
        if mem::replace(&mut self.is_asking_again, true) {
            return;
        }
        for _ in 0..ROUNDS_OF_ASKING {
            let again = self.checks.ask_again();
            if again.is_empty() {
                break;
            }
            self.is_counted = false;
            again.iter().for_each(|id| self.look_at(id));
        }
        self.is_asking_again = false;
    }

    fn goes(&mut self, id: String, reason: Reason) {
        self.forget_card(&id);
        self.ends(Word::Gone(id, reason));
    }

    /// The app has taken this card away already, and is not told of it again. Its sentence may stay, but for a wrong one.
    fn has_left(&mut self, id: &str, reason: Reason) {
        self.forget_card(id);
        self.facts.take(&Out::Gone(Away { id: id.to_owned(), reason }));
    }

    fn ends(&mut self, word: Word) {
        self.gone.push_back(word.clone());
        if self.gone.len() > MOST_GONE {
            self.gone.pop_front();
        }
        self.say.push_back(word);
    }

    fn forget_card(&mut self, id: &str) {
        self.open.retain(|open| open.id != id);
        self.say.retain(|word| word.id() != id);
    }

    /// Whether a question for a sentence can have an answer now: the ticket allows it, the server gives the key and names a
    /// kind that writes, and there is money for it. A company that is busy for a moment does not count.
    fn can_write(&self) -> bool {
        if !self.may_write || self.kit.key.get().is_none() || self.money.is_used_up() {
            return false;
        }
        let asks = self.kit.asks.get();
        WRITERS.into_iter().any(|kind| {
            asks.get(kind.name()).is_some_and(|row| row.models.iter().any(|model| self.door.closed(kind, model).is_none()))
        })
    }

    /// The same for the first look at a line: with it every line with a number, a day or a question is understood. Without it only
    /// the plainest prices are compared, so a window that says "Nothing to fix" then says more than anybody knows.
    fn can_look(&self) -> bool {
        let is_away = self.looks.as_ref().is_some_and(Looks::is_away);
        self.allowed && !is_away && self.kit.key.get().is_some() && !self.money.is_used_up() && self.door.closed(Kind::FirstLook, look::MODEL).is_none()
    }

    /// For the first message of a connection: whether the lines are looked at.
    pub fn looks(&mut self) -> bool {
        self.told_can_look = self.can_look();
        self.told_can_look
    }

    /// The same, only when it is not what the app was told last.
    pub fn looks_changed(&mut self) -> Option<bool> {
        (self.can_look() != self.told_can_look).then(|| self.looks())
    }

    /// `true` once in a call: a question to a model found no money. The rules go on without one.
    pub fn tells_no_money(&self) -> bool {
        self.door.tells_no_money()
    }

    /// For the first message of a connection: whether somebody can write a sentence.
    pub fn sentences(&mut self) -> bool {
        self.told_can_write = self.can_write();
        self.told_can_write
    }

    /// The same, only when it is not what the app was told last.
    pub fn sentences_changed(&mut self) -> Option<bool> {
        (self.can_write() != self.told_can_write).then(|| self.sentences())
    }

    /// An app is connected: it is told the newest ends, every card that is open, and the sentences.
    pub fn say_again(&mut self) {
        if let Some(sayings) = &self.sayings {
            self.sentences.retain(|open| open.is_missed || sayings.still_good(&open.id.as_str().into(), &self.facts));
        }
        let cards = self.open.iter().map(|open| Word::Card(open.id.clone()));
        let sentences = self.sentences.iter().map(|open| Word::Sentence(open.id.clone()));
        self.say = self.gone.iter().cloned().chain(cards).chain(sentences).collect();
    }

    /// The next thing to say. A card or a sentence of another file than the open one is never said, and none while our user has the
    /// checks switched off.
    pub fn next_to_say(&mut self) -> Option<Say<'_>> {
        let is_off = self.state.as_ref().is_some_and(|(state, _)| state.checks == record::Checks::Off);
        loop {
            match self.say.pop_front()? {
                Word::Card(_) | Word::Sentence(_) if is_off => self.untold = true,
                Word::Gone(id, reason) => return Some(Say::Gone { id, reason }),
                Word::SentenceGone(id, reason) => return Some(Say::SentenceGone { id, reason }),
                Word::Card(id) => {
                    if let Some(at) = self.open.iter().position(|open| open.id == id && open.file_id == self.file_id) {
                        return Some(Say::Card(&self.open[at].data));
                    }
                }
                Word::Sentence(id) => {
                    if let Some(at) = self.sentences.iter().position(|open| open.id == id && open.file_id == self.file_id) {
                        return Some(Say::Sentence(&self.sentences[at].data));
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
        let sentences = self.sayings.as_ref().map(Sayings::counts).unwrap_or_default();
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
            sentences = ?sentences,
            unread,
        );
    }
}

#[derive(Deserialize)]
struct WithLine {
    line: Line,
}

#[derive(Deserialize)]
struct CardGone {
    card_id: String,
    #[serde(default)]
    reason: Value,
}

fn read<T: DeserializeOwned>(data: &str) -> Option<T> {
    serde_json::from_str(data).ok()
}

/// A line stays for the whole call, with its id. Whoever read the message before does not look into one of a kind it does not know.
fn has_short_ids(line: &Line) -> bool {
    line.id.len() <= MAX_ID_BYTES && line.facts.iter().all(|fact| fact.id.len() <= MAX_ID_BYTES)
}

fn text(data: &str, at: &str) -> Option<String> {
    read::<Value>(data)?.pointer(at)?.as_str().map(str::to_owned)
}

#[cfg(test)]
mod tests {
    use serde_json::json;

    use super::super::look::MODEL;
    use super::super::used::{Asker, Kind, Question};
    use super::*;
    use crate::provider::Usage;

    fn whose() -> Whose {
        Whose { call: "c-1".into(), person: "31".into(), workspace: "12".into() }
    }

    /// A call with the file of an invented person open, in which the website costs 5,000.
    fn with_james() -> CallChecks {
        let kit = Arc::new(Kit::new(Arc::new(Shared::new(RelayConfig::built_in()))));
        let mut checks = CallChecks::new(kit, whose(), Money::of(50), Kinds::default());
        checks.allow(true);
        let state = json!({"type": "call.state", "data": {"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on",
                           "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "sides": {"me": {"lang": "en"}, "them": {"lang": "en"}}}});
        checks.message(state.to_string().as_bytes(), 0, Instant::now());
        checks.file(Some("p_james"));
        let pack = json!({"pack": "1.0", "version": 1, "workspace_id": 12, "user_id": 31, "file_id": "p_james", "kind": "supplier", "money": {"bare": "SAR", "riyal": "SAR"},
                          "topics": [{"id": "t-website", "kind": "price", "names": {"en": "Website"}, "words": {"en": ["website"]},
                                      "deal": {"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "proof": [quote()]}}]});
        let text = pack.to_string();
        assert!(checks.brought(Brought::Pack(Box::new(madad_checks::Pack::read(&text).expect("a pack")), say::SayPack::read(&text), text.into())));
        checks
    }

    fn quote() -> Value {
        json!({"kind": "document", "file_id": "f_1", "name": "offer.pdf", "page": 2, "quote": "Website: 5,000 riyals", "quote_lang": "en"})
    }

    /// The other side names a price, and no model says what it is for.
    fn they_say(checks: &mut CallChecks, n: u32, riyals: u32) {
        let line = price(n, riyals);
        checks.message(json!({"type": "line.settled", "data": {"line": line}}).to_string().as_bytes(), u64::from(n) * 2_000 + 1_000, Instant::now());
    }

    /// The same, and the model says that it is the price of the website.
    fn they_offer(checks: &mut CallChecks, n: u32, riyals: u32) {
        let (step, out) = checks.checks.line(&serde_json::from_value(price(n, riyals)).expect("a line"));
        checks.take(out);
        let Step::Look(id) = step else { panic!("a price is asked about") };
        let look = json!({"act": "offer", "use": "now", "facts": [{"f": "f1", "topic": "t-website", "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": []}], "includes": [], "open": [], "yes_to": [],
                          "new_topics": [], "asks_me": false, "answer_from": "none"});
        let out = checks.checks.look(&id, madad_checks::Look::new(look));
        checks.take(out);
    }

    /// They were still talking when our user said yes, and that line is finished only behind it. Nobody has seen it when that yes was read, so our
    /// line is asked about once more.
    #[test]
    fn our_yes_is_asked_about_again_behind_a_line_that_is_finished_later() {
        let mut checks = with_james();
        let line = |id: &str, n: u32, start_ms: u32, text: &str| {
            let (side, facts) = (id.split_once('-').expect("a side").0, text.find("6,000 riyals"));
            let facts: Vec<Value> = facts.into_iter().map(|from| json!({"id": format!("{id}/f1"), "kind": "amount", "value": 6_000, "unit": "riyal", "state": "clear", "in_shown": [from, from + 12]})).collect();
            json!({"id": id, "side": side, "n": n, "rev": 1, "state": "clear", "start_ms": start_ms, "end_ms": start_ms + 1_000, "lang": "en", "ears": 2,
                   "heard": {"text": text}, "shown": {"text": text, "from": "ear1"}, "facts": facts})
        };
        let read = |checks: &mut CallChecks, line: Value, act: &str, stance: &str, yes_to: Value| {
            let (step, out) = checks.checks.line(&serde_json::from_value(line).expect("a line"));
            checks.take(out);
            let Step::Look(id) = step else { panic!("it is asked about") };
            let facts = json!([{"f": "f1", "topic": "t-website", "is": "total", "use": "now", "stance": stance, "better": "unknown", "covers": []}]);
            let look = json!({"act": act, "use": "now", "facts": facts, "includes": [], "open": [], "yes_to": yes_to, "new_topics": [], "asks_me": false, "answer_from": "none"});
            let out = checks.checks.look(&id, madad_checks::Look::new(look));
            checks.take(out);
        };
        let asked = |checks: &CallChecks| checks.looks.as_ref().map_or(0, |looks| looks.counts().no_key);
        read(&mut checks, line("them-1", 1, 1_000, "Can you do the website for 6,000 riyals?"), "question", "wish", json!([]));
        read(&mut checks, line("me-1", 1, 5_000, "Okay, 6,000 riyals."), "accept", "gives", json!(["w1"]));
        assert_eq!((checks.open.len(), asked(&checks)), (1, 0));
        let late = json!({"type": "line.settled", "data": {"line": line("them-2", 2, 3_000, "Hmm.")}});
        checks.message(late.to_string().as_bytes(), 7_000, Instant::now());
        assert_eq!((checks.open.len(), asked(&checks)), (0, 1), "nobody can be asked here, so there is no yes and no card");
    }

    fn price(n: u32, riyals: u32) -> Value {
        let (words, text) = (format!("{riyals} riyals"), format!("The website is {riyals} riyals."));
        let from = text.find(&words).expect("it stands there");
        json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": 1, "state": "clear", "start_ms": n * 2_000, "end_ms": n * 2_000 + 1_000, "lang": "en",
                          "ears": 2, "heard": {"text": text}, "shown": {"text": text, "from": "ear1"},
                          "facts": [{"id": format!("them-{n}/f1"), "kind": "amount", "value": riyals, "unit": "riyal", "state": "clear", "in_shown": [from, from + words.len()]}]})
    }

    fn said(checks: &mut CallChecks) -> Vec<(String, Option<Value>)> {
        let news = checks.news().into_iter();
        news.filter_map(|news| match news {
            News::Said(said) => Some((said.topic.id, said.value.value)),
            News::Unsaid(_) => None,
        })
        .collect()
    }

    #[test]
    fn what_a_side_says_for_a_topic_is_handed_on_once_and_nothing_of_another_file() {
        let mut checks = with_james();
        they_offer(&mut checks, 1, 7_000);
        assert_eq!(said(&mut checks), [("t-website".to_owned(), Some(json!(7_000)))]);
        assert_eq!(said(&mut checks), []);
        // The line is taken back.
        checks.message(json!({"type": "line.gone", "data": {"line_id": "them-1", "reason": "echo"}}).to_string().as_bytes(), 4_000, Instant::now());
        assert!(matches!(&checks.news()[..], [News::Unsaid(id)] if id == "them-1"));

        they_offer(&mut checks, 2, 7_200);
        checks.file(None);
        checks.file(Some("p_sara"));
        assert!(checks.news().is_empty(), "it was said for the topics of the other file");
    }

    /// The last look at whose card it is, whatever went wrong before.
    #[test]
    fn a_card_or_a_sentence_of_another_file_is_never_said() {
        let mut checks = with_james();
        let (of_james, of_sara) = (Some("p_james".to_owned()), Some("p_sara".to_owned()));
        for (id, file_id) in [("card-1", &of_sara), ("card-2", &of_james), ("card-3", &None)] {
            checks.open.push(OpenCard { id: id.into(), file_id: file_id.clone(), data: json!(id) });
        }
        for (id, file_id) in [("say-1", &of_sara), ("say-2", &of_james), ("say-3", &None)] {
            checks.sentences.push(OpenSentence { id: id.into(), file_id: file_id.clone(), card_id: None, is_reply: true, is_missed: true, data: json!(id) });
        }
        checks.say_again();
        let mut said = Vec::new();
        while let Some(say) = checks.next_to_say() {
            let (Say::Card(data) | Say::Sentence(data)) = say else { panic!("nothing has ended") };
            said.push(data.clone());
        }
        assert_eq!(said, ["card-2", "say-2"]);
    }

    /// An app of ours names a line `them-7`. A name of any length would stay for the whole call, and nobody counts it.
    #[test]
    fn a_line_with_a_name_that_no_line_has_is_kept_nowhere() {
        let mut checks = with_james();
        let long = format!("them-{}", "7".repeat(60_000));
        let (mut of_the_line, mut of_its_fact) = (price(1, 7_000), price(2, 7_000));
        of_the_line["id"] = json!(long);
        of_its_fact["facts"][0]["id"] = json!(format!("{long}/f1"));
        for (unread, line) in [(3, of_the_line), (6, of_its_fact)] {
            // Also in a message that only a later app knows: the first reader of a message lets it through.
            for kind in ["line.settled", "line.of_tomorrow", "fact.of_tomorrow"] {
                checks.message(json!({"type": kind, "data": {"line": line}}).to_string().as_bytes(), 9_000, Instant::now());
            }
            assert_eq!((checks.checks.kept_bytes(), checks.unread), (0, unread));
        }
        assert_eq!((checks.facts.end_of(&long), checks.facts.end_of("them-2")), (None, None));
        assert!(format!("{:?}", checks.minute).contains("lines: 0"), "{:?}", checks.minute);

        they_say(&mut checks, 3, 7_000);
        assert_eq!((checks.facts.end_of("them-3"), checks.unread), (Some(7_000), 6), "the next one counts");
    }

    #[test]
    fn the_points_of_the_open_file_are_handed_on_once_for_each_newer_pack() {
        let mut checks = with_james();
        let points = checks.points().expect("the pack came");
        assert_eq!(points.iter().map(|point| (point.topic.id.as_str(), point.deal.is_some())).collect::<Vec<_>>(), [("t-website", true)]);
        assert!(checks.points().is_none());
        let pack = |version: u32| {
            let pack = json!({"pack": "1.0", "version": version, "file_id": "p_james", "topics": []});
            let text = pack.to_string();
            Brought::Pack(Box::new(madad_checks::Pack::read(&text).expect("a pack")), say::SayPack::read(&text), text.into())
        };
        assert!(checks.brought(pack(1)));
        assert!(checks.points().is_none(), "not a newer one");
        assert!(checks.brought(pack(2)));
        assert_eq!(checks.points().map(|points| points.len()), Some(0));
        assert!(checks.brought(pack(3)));
        checks.file(None);
        assert!(checks.points().is_none(), "of the old file");
    }

    /// The server fails, or nobody can read what it gives. The app hears it once, and once when the file is there.
    #[test]
    fn a_file_that_does_not_come_is_told_and_asked_for_again() {
        let mut checks = with_james();
        checks.kit.packs_from(Arc::new(InternalApi::new("http://127.0.0.1:9", vec![Secret::new("made-up")]).expect("a server")));
        let of = |file_id: &str, state| Some(FileState { file_id: Some(file_id.into()), state });
        assert_eq!((checks.file_now(), checks.file_changed()), (of("p_james", "ready"), None));
        checks.file(None);
        checks.file(Some("p_sara"));
        assert_eq!((checks.file_changed(), checks.file_changed()), (of("p_sara", "reading"), None));
        for (brought, waits) in [(Brought::Failed, 1), (Brought::Failed, 2), (Brought::Unreadable, 30), (Brought::Failed, 8)] {
            let now = Instant::now();
            drop(checks.wants_pack(now).expect("the pack"));
            assert!(checks.wants_pack(now).is_none(), "one at a time");
            let is_first = checks.pack.failed == 0;
            assert!(checks.brought(brought));
            assert_eq!(checks.file_changed(), of("p_sara", "none").filter(|_| is_first));
            let until = checks.pack.again_at.expect("a next time").saturating_duration_since(now);
            assert!(until >= Duration::from_secs(waits) && until < Duration::from_secs(waits + 1), "{until:?} and not {waits} s");
        }
        drop(checks.wants_pack(Instant::now()));
        let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_sara", "topics": []});
        let pack = Brought::Pack(Box::new(madad_checks::Pack::read(&pack.to_string()).expect("a pack")), None, Box::from(""));
        assert!(checks.brought(pack));
        assert_eq!((checks.file_changed(), checks.pack.failed), (of("p_sara", "ready"), 0));

        // The next file is there before the app was told that this one is gone: the word is the same, and the file is not.
        checks.file(None);
        checks.file(Some("p_james"));
        let pack = json!({"pack": "1.0", "version": 1, "file_id": "p_james", "topics": []});
        assert!(checks.brought(Brought::Pack(Box::new(madad_checks::Pack::read(&pack.to_string()).expect("a pack")), None, Box::from(""))));
        assert_eq!((checks.file_changed(), checks.file_changed()), (of("p_james", "ready"), None));
        checks.file(None);
        assert_eq!((checks.file_changed(), checks.file_changed(), checks.file_now()), (Some(FileState { file_id: None, state: NO_FILE }), None, None));
    }

    /// A ticket names the moment at which the server learned something for the file. Only one that is newer than what is here asks for it,
    /// and only once. The server is asked seldom, so a call that lasts a moment would never show it.
    #[test]
    fn only_a_newer_version_in_the_ticket_asks_for_the_file() {
        let mut checks = with_james();
        checks.kit.packs_from(Arc::new(InternalApi::new("http://127.0.0.1:9", vec![Secret::new("made-up")]).expect("a server")));
        let pack = |version: u64| {
            let pack = json!({"pack": "1.0", "version": version, "file_id": "p_james", "topics": []});
            Brought::Pack(Box::new(madad_checks::Pack::read(&pack.to_string()).expect("a pack")), None, Box::from(""))
        };
        checks.file(Some("p_james"));
        for (version, no_news) in [(4, [None, Some(3), Some(4)]), (5, [None, Some(4), Some(5)])] {
            checks.file_has_changed(Some(5));
            drop(checks.wants_pack(Instant::now()).unwrap_or_else(|| panic!("version {version} is on its way")));
            assert!(checks.brought(pack(version)));
            for at in no_news {
                checks.file_has_changed(at);
                assert!(checks.wants_pack(Instant::now()).is_none(), "version {version} is here, and the ticket says {at:?}");
            }
        }
    }

    /// The app puts the word of this relay into its next `call.state`. That is no news, and the server is not asked again for it.
    #[test]
    fn the_word_of_this_relay_that_comes_back_asks_for_no_file() {
        let mut checks = with_james();
        checks.kit.packs_from(Arc::new(InternalApi::new("http://127.0.0.1:9", vec![Secret::new("made-up")]).expect("a server")));
        (checks.pack.wanted, checks.pack.on_its_way) = (false, false);
        let mut tell = |pack: Value| {
            let state = json!({"type": "call.state", "data": {"contract": "1.8.0", "state": "live", "captions": "on", "checks": "on", "pack": pack,
                               "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "sides": {"me": {"lang": "en"}, "them": {"lang": "en"}}}});
            checks.message(state.to_string().as_bytes(), 1_000, Instant::now());
            checks.wants_pack(Instant::now()).is_some()
        };
        for word in ["none", "reading", "ready"] {
            assert!(!tell(json!({"state": word})), "{word}");
        }
        // More of the papers was read: the file has more now.
        assert!(tell(json!({"state": "ready", "read": 3, "of": 7})));
    }

    #[test]
    fn a_file_that_was_just_opened_does_not_wait_for_its_pack_until_there_are_too_many() {
        let mut checks = with_james();
        checks.kit.packs_from(Arc::new(InternalApi::new("http://127.0.0.1:9", vec![Secret::new("made-up-secret-of-the-server")]).expect("an address")));
        let now = Instant::now();
        for n in 0..PACKS_AT_ONCE {
            checks.file(Some(&format!("p_{n}")));
            drop(checks.wants_pack(now).expect("the pack of a new file"));
            assert_eq!(checks.pack.asked, Some(now), "{n}");
        }
        // More was read of the one that is open: that has time.
        (checks.pack.wanted, checks.pack.on_its_way) = (true, false);
        drop(checks.wants_pack(now).expect("a newer pack"));
        assert_eq!(checks.pack.asked, Some(now + PACK_EVERY));
        checks.file(Some("p_james"));
        drop(checks.wants_pack(now).expect("the pack of one more file"));
        assert_eq!(checks.pack.asked, Some(now + PACKS_AT_ONCE_EVERY));
    }

    #[test]
    fn a_card_goes_when_both_sides_agree_on_its_number() {
        let deal = |file_id: &str| {
            let item = json!({"id": "a-1", "version": 1, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "Website", "ur": "Website"}},
                              "deal": {"value": {"kind": "amount", "value": 7_000, "unit": "SAR"}, "proof": [quote()]}});
            serde_json::from_value::<Agreed>(json!({"state": "agreed", "file_id": file_id, "items": [item]})).expect("a deal")
        };
        let mut checks = with_james();
        they_say(&mut checks, 1, 7_000);
        assert!(matches!(checks.next_to_say(), Some(Say::Card(_))));
        assert!(checks.next_to_say().is_none());
        checks.deal(&deal("p_sara"));
        assert!(checks.next_to_say().is_none(), "the deal of another file");
        checks.deal(&deal("p_james"));
        assert!(matches!(checks.next_to_say(), Some(Say::Gone { reason: Reason::Answered, .. })));
        // From now on 7,000 is right.
        they_say(&mut checks, 2, 7_000);
        assert!(checks.next_to_say().is_none());
    }

    #[test]
    fn the_translations_have_their_part_of_the_room_and_the_checks_the_rest() {
        let kit = Kit::new(Arc::new(Shared::new(RelayConfig::built_in())));
        let rows = json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": 8, "a_day": null, "wait_seconds": 0}}, "asks": {}});
        kit.take_rows(&serde_json::from_value(rows).expect("rows"));
        let asked = (0..8).filter(|_| kit.rooms.one(COMPANY).is_ok()).count();
        assert_eq!(asked, 6, "three quarters of eight");
    }

    /// The checks of a call whose sentences have these limits, a way to ask for one, and a sentence of about a cent.
    fn with_writer(most_asks: u32, most_cents: u64) -> (CallChecks, Asker, Question) {
        let kit = Arc::new(Kit::new(Arc::new(Shared::new(RelayConfig::built_in()))));
        kit.take_key(Some(Secret::new("made-up-key-of-the-checks")));
        let rows = json!({"engines": {}, "companies": {"anthropic": {"at_once": null, "a_minute": null, "a_day": null, "wait_seconds": 0}},
                          "asks": {"sentence": {"models": [MODEL], "timeout_ms": 1_500, "most_asks": most_asks, "most_cents": most_cents}}});
        kit.take_rows(&serde_json::from_value(rows).expect("rows"));
        let (books, now) = (kit.look.books(), Instant::now());
        let most = Usage { input_tokens: 10_000, ..Usage::default() };
        let mut checks = CallChecks::new(kit, whose(), Money::of(50), Kinds::default());
        assert_eq!(checks.sentences_changed(), Some(false), "no ticket allows it yet");
        checks.allow_sentences(true);
        assert_eq!(checks.sentences_changed(), Some(true));
        let asker = Asker::new(checks.door.clone(), books, "c-1", now);
        (checks, asker, Question { kind: Kind::Sentence, model: MODEL, language: "en", most, until: now + Duration::from_secs(9) })
    }

    #[tokio::test]
    async fn nobody_writes_once_the_kinds_that_write_have_used_what_one_call_may_use() {
        let (mut checks, asker, sentence) = with_writer(2, 10);
        asker.open(sentence).expect("the first").sent().answered(None);
        assert_eq!(checks.sentences_changed(), None);
        asker.open(sentence).expect("the second").sent().answered(None);
        assert_eq!(checks.sentences_changed(), Some(false), "both questions of this call were sent");
        assert_eq!(checks.sentences_changed(), None);

        // The next one may cost more than is left for sentences.
        let (mut checks, asker, sentence) = with_writer(99, 1);
        let dear = Question { most: Usage { input_tokens: 1_000_000, ..sentence.most }, ..sentence };
        assert!(asker.open(dear).is_err());
        assert_eq!((checks.sentences_changed(), checks.tells_no_money(), checks.tells_no_money()), (Some(false), true, false));
    }
}

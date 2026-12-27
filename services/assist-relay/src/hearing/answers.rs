//! The answer to a question that our user types in the call (`say.ask`, docs/MADAD_CONTRACT.md, 7).
//!
//! 1. **This call, then the file.** `madad-answers` finds it, by code alone: every value has a proof that opens.
//! 2. **The web**, and only for a public fact ("What is the VAT in Saudi Arabia?"). `madad-lookup` writes the search from a table:
//!    no word of the question, the call or the file leaves. It is asked only with the right `web`, and never for something that is
//!    known here but only our user may know.
//! 3. **"I am not sure"** in every other case, at once. It is a good answer.
//!
//! Only our user reads an answer to their own question: it is a note, never a sentence for the other side. "How do I tell them …" is no
//! question but a wish for such a sentence: [`CallAnswers::wish`] hands it on to whoever writes them, and when none comes the answer is
//! "I am not sure" too. It is never looked up.
//!
//! A new question takes the place of one that is still looked up, and so does another file. An answer from the web is shown with
//! its page and its day, and it never becomes a fact of the file or of this call: a tax rate goes out of date without anybody
//! seeing it.
//!
//! [`CallAnswers`] belongs to one call and lives in its task. No question, name, value or word of a page is in a log line.

#[cfg(test)]
mod tests;

use std::borrow::Cow;
use std::collections::{HashMap, HashSet, VecDeque};
use std::fmt;
use std::future::pending;
use std::mem;
use std::sync::Arc;
use std::time::{SystemTime, UNIX_EPOCH};

use madad_answers::{Answer, By, Call, Item, Known, Pack, Question, Reply};
use madad_lookup::{Bound, Date, Found, Outcome, Search, Value as OnPage};
use madad_record::input::Command;
use madad_record::record::{
    Agreed, AgreedItem, CallState, Fact, Line, Names, Proof, Side, State, Worth,
};
use madad_say::Lang;
use serde::Deserialize;
use serde_json::value::RawValue;
use serde_json::{Value, json};

use super::agreed::words;
use super::limits::{Hold, Meter};
use super::lines::MAX_ID_BYTES;
use crate::checks::run::News;
use crate::checks::used::WhyNot;
use crate::checks::web::Looks;
use crate::time::wall;

/// No question to a file or to the web needs more. A longer text is no question.
const LONGEST: usize = 400;
/// What the checks find in a line comes at the latest with the answer of a model to it. Then its words are needed only when an
/// answer can stand on them.
const KEPT_MS: u64 = 120_000;
/// Of a call of three hours these are the newest ones. An answer tells the newest word about a topic.
const MOST_SAID: usize = 500;
const MOST_LINES: usize = 500;
/// The words of the newest line are held also when there is no memory for them, up to this length: every answer names a line.
const MOST_WORDS: usize = 4_000;
/// What a line costs in memory for each byte of its words, and what it costs without any.
const BYTE_COST: usize = 3;
const LINE_COST: usize = 400;
/// `ar-SA`, and a longer one is no language.
const MOST_LANG: usize = 35;
/// A command may come twice.
const MOST_COMMANDS: usize = 64;
/// Answers that can still be taken back.
const MOST_GIVEN: usize = 200;

/// Sends a search to the web at this time of the recording, and pays for it with the money of this call.
pub(super) type Web = Arc<dyn Fn(Search, u64) -> Looks + Send + Sync>;

/// What the web said to the newest question.
pub(super) struct Looked(Result<Outcome, WhyNot>);

/// Something for the app.
enum Word {
    Say(Value),
    Gone(Value),
}

/// The question that is looked up now.
struct Asked {
    command_id: String,
    looks: Looks,
    /// "I am not sure", ready for when the web does not know it either.
    otherwise: Reply,
}

/// "How do I tell them …": somebody else writes the sentence.
struct Wished {
    command_id: String,
    /// Until it is handed on.
    text: Option<String>,
    otherwise: Reply,
}

/// A line, for as long as the checks may still find something in it: what a proof of it holds.
struct Heard {
    side: Side,
    start_ms: u64,
    end_ms: u64,
    text: String,
    lang: String,
    at_ms: u64,
    /// The app has settled it, and no yes, no or "not" of it is open: an answer may name it.
    is_ground: bool,
    held: Hold,
}

/// An answer that was given: when what it stands on goes, so does it.
struct Given {
    id: String,
    lines: Vec<String>,
    of_file: bool,
}

/// How it went, for the log.
#[derive(Debug, Default)]
struct Counts {
    questions: u32,
    from_call: u32,
    from_file: u32,
    from_web: u32,
    wishes: u32,
    not_sure: u32,
    searches: u32,
}

pub(super) struct CallAnswers {
    call: String,
    web: Option<Web>,
    /// The ticket allows the checks: the call and the file.
    allowed: bool,
    may_search: bool,
    state: Option<CallState>,
    file_id: Option<String>,
    pack: Option<Pack>,
    known: Call,
    /// The line of each entry of `known.said`, when it began, and the memory of its proof.
    said_in: Vec<(String, u64, Hold)>,
    held: Arc<Meter>,
    lines: HashMap<String, Heard>,
    /// The lines with what is agreed in this call.
    agreed_in: Vec<String>,
    /// The newest line that an answer may name, and its words, also when there was no memory for them.
    newest: Option<(String, String)>,
    ms: u64,
    asked: Option<Asked>,
    wished: Option<Wished>,
    given: Vec<Given>,
    count: u32,
    commands: VecDeque<String>,
    say: VecDeque<Word>,
    counts: Counts,
}

/// Numbers only.
impl fmt::Debug for CallAnswers {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CallAnswers")
            .field("counts", &self.counts)
            .finish_non_exhaustive()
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

#[derive(Deserialize)]
struct WithLine {
    line: Line,
}

#[derive(Deserialize)]
struct Gone {
    line_id: String,
}

impl CallAnswers {
    /// `web`: the way to it. Without one nothing is looked up.
    pub fn new(call: String, web: Option<Web>, held: Arc<Meter>) -> Self {
        CallAnswers {
            call,
            web,
            allowed: false,
            may_search: false,
            state: None,
            file_id: None,
            pack: None,
            known: Call::default(),
            said_in: Vec::new(),
            held,
            lines: HashMap::new(),
            agreed_in: Vec::new(),
            newest: None,
            ms: 0,
            asked: None,
            wished: None,
            given: Vec::new(),
            count: 0,
            commands: VecDeque::new(),
            say: VecDeque::new(),
            counts: Counts::default(),
        }
    }

    // ---- what the call says

    /// Another record begins, with nothing of the one before.
    pub fn begin(&mut self) {
        self.over();
        self.forget_call();
        (self.state, self.file_id, self.pack) = (None, None, None);
        self.ms = 0;
        self.given.clear();
        self.commands.clear();
        self.say.clear();
    }

    /// Whether the newest ticket allows what is known of the call and the file, and the web.
    pub fn allow(&mut self, allowed: bool, may_search: bool) {
        self.may_search = may_search;
        // Nothing comes from the web any more. The window waits for an answer, so it has one now.
        if !may_search && let Some(asked) = self.asked.take().filter(|_| allowed) {
            self.not_sure(&asked.command_id, &asked.otherwise);
        }
        if mem::replace(&mut self.allowed, allowed) && !allowed {
            self.stop_looking();
            self.forget_call();
            self.pack = None;
            self.take_back("expired", |_| true);
        }
    }

    /// Every step of [`super::file::CallFile::steps`]: whose file is open now. A question about the person before is not one
    /// about this person, and what the old file said goes.
    pub fn file(&mut self, file_id: Option<&str>) {
        if self.file_id.as_deref() == file_id {
            return;
        }
        self.file_id = file_id.map(str::to_owned);
        self.pack = None;
        // The topics are those of the file.
        self.forget_topics();
        self.stop_looking();
        self.take_back("file_changed", |given| given.of_file);
    }

    /// The pack of the open file.
    pub fn pack(&mut self, text: &str) {
        if self.allowed {
            self.pack = serde_json::from_str(text).ok().and_then(Pack::read);
        }
    }

    /// What the checks found out about the lines.
    pub fn news(&mut self, news: &[News]) {
        for one in news {
            match one {
                News::Unsaid(line_id) => self.unsaid(line_id),
                News::Said(said) => {
                    let Some(heard) = self.lines.get(&said.line_id).filter(|_| self.allowed) else {
                        continue;
                    };
                    // One microphone heard everybody: then nobody knows whose word it is, and it can be ours.
                    let by = match said.side {
                        Side::Me => Some(by_word(By::Me)),
                        Side::Them => Some(by_word(By::Them)),
                        _ => None,
                    };
                    let proof = Proof::ThisCall {
                        line_id: said.line_id.clone(),
                        fact_id: said.fact_id.clone(),
                        start_ms: heard.start_ms,
                        end_ms: heard.end_ms,
                        said_by: heard.side,
                        quote: heard.text.clone(),
                        quote_lang: heard.lang.clone(),
                    };
                    let one = json!({"line_id": said.line_id, "side": by, "topic": said.topic, "value": said.value, "asked": said.asked, "act": said.act, "proof": [proof]});
                    // Without room for it the call goes on, and an answer does not know it.
                    let Ok(held) = Hold::of(&self.held, cost(one.to_string().len())) else {
                        continue;
                    };
                    let Ok(one) = serde_json::from_value(one) else {
                        continue;
                    };
                    // The newest word counts, and a look at an older line can come after the one at the next line.
                    let start_ms = heard.start_ms;
                    if self.known.said.len() == MOST_SAID {
                        self.known.said.remove(0);
                        self.said_in.remove(0);
                    }
                    let at = self.said_in.partition_point(|(_, began, _)| *began <= start_ms);
                    self.known.said.insert(at, one);
                    self.said_in.insert(at, (said.line_id.clone(), start_ms, held));
                }
            }
        }
        self.see_inside();
    }

    /// The topics that a line of this call put inside a price: "included" is all that is said without a value. What the file
    /// says about them having a price of their own is not told any more.
    fn see_inside(&mut self) {
        let inside = self.known.said.iter();
        let inside = inside.filter(|said| said.value.kind == "text" && !said.asked);
        self.known.includes = inside.map(|said| said.topic.id.clone()).collect();
    }

    /// The deal of this call as it is now. Its points come as they stand, also with what the file has and with what a side offers
    /// now: that is never told from here, but it can end an older price.
    pub fn deal(&mut self, deal: &Agreed) {
        let deals = deal.items.iter().filter_map(|item| item.deal.as_ref());
        let lines = deals
            .flat_map(|deal| &deal.proof)
            .filter_map(|proof| match proof {
                Proof::ThisCall { line_id, .. } => Some(line_id.clone()),
                _ => None,
            });
        self.agreed_in = lines.collect();
        let read = |item: &AgreedItem| serde_json::from_value::<Item>(json!(item)).ok();
        self.known.agreed = deal.items.iter().filter_map(read).collect();
    }

    /// A message of the app, word for word, sent at `at_ms` of the recording.
    pub fn message(&mut self, message: &[u8], at_ms: u64) {
        let Ok(Envelope {
            kind,
            job,
            data: Some(data),
        }) = serde_json::from_slice(message)
        else {
            return;
        };
        self.ms = self.ms.max(at_ms);
        let data = data.get();
        match &*kind {
            "call.state" => {
                if let Ok(state) = serde_json::from_str(data) {
                    self.state = Some(state);
                }
            }
            _ if !self.allowed => {}
            "line.words" => {}
            "line.gone" => {
                if let Ok(Gone { line_id }) = serde_json::from_str(data) {
                    self.lines.remove(&line_id);
                    self.newest.take_if(|(newest, _)| *newest == line_id);
                    self.unsaid(&line_id);
                    self.take_back("line_gone", |given| given.lines.contains(&line_id));
                }
            }
            "job" if job.as_deref() == Some("command") => {
                if let Ok(command) = serde_json::from_str(data) {
                    self.command(command);
                }
            }
            kind if kind.starts_with("line.") || kind.starts_with("fact.") => {
                if let Ok(WithLine { line }) = serde_json::from_str(data) {
                    self.line(line, kind != "line.final");
                }
            }
            _ => {}
        }
    }

    // ---- what comes back

    /// What the web says. It may be dropped and called again at any time; without a search it waits for ever.
    pub async fn next(&mut self) -> Looked {
        match &mut self.asked {
            Some(asked) => Looked((&mut asked.looks).await),
            None => pending().await,
        }
    }

    pub fn looked(&mut self, Looked(outcome): Looked) {
        let Some(Asked {
            command_id,
            otherwise,
            ..
        }) = self.asked.take()
        else {
            return;
        };
        let found = match outcome {
            Ok(Outcome { answer, .. }) => answer.map_err(|why| why.word()),
            Err(why) => Err(match why {
                WhyNot::NoMoney => "no_money",
                WhyNot::Off => "off",
                WhyNot::NoKey => "no_key",
                _ => "not_asked",
            }),
        };
        let lang = self.langs().1;
        let now = self.now();
        let written = found.and_then(|found| from_web(&found, lang, &now).ok_or("not_writable"));
        match written {
            Ok((note, source)) => {
                self.counts.from_web += 1;
                let note = json!({"lang": lang.code(), "text": note});
                self.tell(&command_id, &note, None, vec![source], &[], false);
            }
            Err(why) => {
                tracing::info!(event = "web_knew_nothing", call = %self.call, why);
                self.not_sure(&command_id, &otherwise);
            }
        }
    }

    /// The newest wish for a sentence and its command, once.
    pub fn wish(&mut self) -> Option<(String, String)> {
        let wished = self.wished.as_mut()?;
        Some((wished.text.take()?, wished.command_id.clone()))
    }

    /// No sentence came for this command. Nothing is said when our user asks for something else by now, or another file is open.
    pub fn no_sentence(&mut self, command_id: &str) {
        if let Some(wished) = self
            .wished
            .take_if(|wished| wished.command_id == command_id)
        {
            self.not_sure(command_id, &wished.otherwise);
        }
    }

    /// The next thing for the app: `say` or `say_gone`, and what is in it.
    pub fn next_word(&mut self) -> Option<(&'static str, Value)> {
        Some(match self.say.pop_front()? {
            Word::Say(say) => ("say", say),
            Word::Gone(gone) => ("say_gone", gone),
        })
    }

    /// The call is over. What is still looked up is stopped.
    pub fn over(&mut self) {
        self.stop_looking();
        let counts = mem::take(&mut self.counts);
        if counts.questions == 0 {
            return;
        }
        tracing::info!(
            target: "assist_relay::telemetry",
            event = "answers_ended",
            call = %self.call,
            questions = counts.questions,
            from_call = counts.from_call,
            from_file = counts.from_file,
            from_web = counts.from_web,
            wishes = counts.wishes,
            not_sure = counts.not_sure,
            searches = counts.searches,
        );
    }

    // ---- one step

    fn command(&mut self, command: Command) {
        let is_question = command.command == "say.ask";
        let is_new = !self.commands.contains(&command.command_id);
        if !is_question || !is_new || command.command_id.len() > MAX_ID_BYTES {
            return;
        }
        let text = command.data.get("text").and_then(Value::as_str);
        // Without a text it asks for something to say to their newest line. That is no question of our user.
        let Some(text) = text.map(str::trim).filter(|text| !text.is_empty()) else {
            return;
        };
        self.commands.push_back(command.command_id.clone());
        if self.commands.len() > MOST_COMMANDS {
            self.commands.pop_front();
        }
        self.ask(command.command_id, text);
    }

    fn ask(&mut self, command_id: String, text: &str) {
        self.counts.questions += 1;
        // Only the newest question gets an answer: the window shows one at a time.
        self.stop_looking();
        let (speak, read) = self.langs();
        let today = self.today().to_owned();
        let known = Known {
            pack: self.pack.as_ref(),
            call: &self.known,
            today: &today,
        };
        let question = Question {
            by: By::Me,
            text,
            lang: "",
            look: None,
        };
        if text.chars().count() > LONGEST {
            let reply = madad_answers::not_sure(By::Me, (speak, read));
            return self.not_sure(&command_id, &reply);
        }
        match madad_answers::answer(&question, &known, speak, read) {
            Answer::Found(from, reply) => {
                *match from {
                    madad_answers::From::Call => &mut self.counts.from_call,
                    madad_answers::From::File => &mut self.counts.from_file,
                } += 1;
                self.reply(&command_id, &reply);
            }
            _ if madad_answers::is_wish(text) => {
                self.counts.wishes += 1;
                self.wished = Some(Wished {
                    command_id,
                    text: Some(text.to_owned()),
                    otherwise: madad_answers::not_sure(By::Me, (speak, read)),
                });
            }
            // It is known, but the other side may not hear it. Our user reads it, and nobody asks the web.
            Answer::NotSure(reply) if !reply.sources.is_empty() => {
                self.counts.from_file += 1;
                self.reply(&command_id, &reply);
            }
            // A question about a limit reads the same with a limit as without one, and it is never looked up.
            Answer::Nothing => {
                let reply = madad_answers::not_sure(By::Me, (speak, read));
                if is_public_limit(text, &today) {
                    self.look_up(command_id, text, reply);
                } else {
                    self.not_sure(&command_id, &reply);
                }
            }
            Answer::NotSure(otherwise) => self.look_up(command_id, text, otherwise),
        }
    }

    /// `otherwise`: the answer when the web does not know it either.
    fn look_up(&mut self, command_id: String, text: &str, otherwise: Reply) {
        let Some(looks) = self.search(text) else {
            return self.not_sure(&command_id, &otherwise);
        };
        self.counts.searches += 1;
        self.asked = Some(Asked {
            command_id,
            looks,
            otherwise,
        });
    }

    /// A search for a public fact, when the text is a question for one and the web may be asked.
    fn search(&self, text: &str) -> Option<Looks> {
        let web = self.web.as_ref().filter(|_| self.may_search)?;
        let me = &self.state.as_ref()?.sides.me;
        let day = date(self.today())?;
        let search = Search::from_question(text, None, me.country.as_deref()?, day);
        match search {
            Ok(search) => Some(web(search, self.ms)),
            Err(why) => {
                tracing::debug!(event = "no_search", call = %self.call, why = why.word());
                None
            }
        }
    }

    fn stop_looking(&mut self) {
        // Dropped, it is stopped, and what it may have cost is paid.
        self.asked = None;
        self.wished = None;
    }

    fn line(&mut self, line: Line, is_settled: bool) {
        let Some(end_ms) = line.end_ms else { return };
        if line.id.len() > MAX_ID_BYTES {
            return;
        }
        if self.lines.len() >= MOST_LINES {
            self.forget_old_lines();
        }
        let lang = line.lang.filter(|lang| lang.len() <= MOST_LANG);
        let lang = lang.unwrap_or_default();
        let bytes = line.id.len() + lang.len() + line.shown.text.len();
        let held = Hold::of(&self.held, cost(bytes));
        let is_other = self
            .lines
            .get(&line.id)
            .is_some_and(|heard| heard.text != line.shown.text);
        if is_other {
            // The checks say again what stands in it.
            self.take_back("fact_changed", |given| given.lines.contains(&line.id));
        }
        let turns = |fact: &Fact| matches!(fact.kind.as_str(), "not" | "yesno");
        let is_open = |fact: &Fact| turns(fact) && fact.state != State::Clear;
        let is_ground = is_settled && line.side != Side::Both && !line.facts.iter().any(is_open);
        if is_ground && line.shown.text.len() <= MOST_WORDS {
            self.newest = Some((line.id.clone(), line.shown.text.clone()));
        } else {
            self.newest.take_if(|(newest, _)| *newest == line.id);
        }
        let Ok(held) = held else {
            self.lines.remove(&line.id);
            return;
        };
        let heard = Heard {
            is_ground,
            side: line.side,
            start_ms: line.start_ms,
            end_ms,
            text: line.shown.text,
            lang,
            at_ms: self.ms,
            held,
        };
        self.lines.insert(line.id, heard);
    }

    /// The words of a line stay as long as an answer can stand on them: also those of a price from an hour ago.
    fn forget_old_lines(&mut self) {
        let said_in = self.said_in.iter().map(|(line, ..)| line.as_str());
        let agreed_in = self.agreed_in.iter().map(String::as_str);
        let is_needed: HashSet<&str> = said_in.chain(agreed_in).collect();
        let ms = self.ms;
        self.lines.retain(|id, heard| {
            heard.at_ms.saturating_add(KEPT_MS) > ms || is_needed.contains(id.as_str())
        });
        if self.lines.len() >= 3 * MOST_LINES {
            self.lines.clear();
        }
    }

    /// The relay is nearly full: the lines that no answer can stand on go now, and not first when there are many.
    pub fn make_room(&mut self) {
        self.forget_old_lines();
    }

    /// About the memory of the lines it keeps, and of what was said in them.
    pub fn kept_bytes(&self) -> usize {
        let lines = self.lines.values().map(|heard| heard.held.bytes());
        let said = self.said_in.iter().map(|(.., held)| held.bytes());
        lines.chain(said).sum()
    }

    /// Nothing of this line counts any more.
    fn unsaid(&mut self, line_id: &str) {
        let mut lines = self.said_in.iter();
        self.known
            .said
            .retain(|_| lines.next().is_none_or(|(line, ..)| line != line_id));
        self.said_in.retain(|(line, ..)| line != line_id);
        self.see_inside();
    }

    fn forget_topics(&mut self) {
        self.known = Call::default();
        self.said_in.clear();
        self.agreed_in.clear();
    }

    fn forget_call(&mut self) {
        self.forget_topics();
        self.lines.clear();
        self.newest = None;
    }

    // ---- what our user reads

    fn reply(&mut self, command_id: &str, reply: &Reply) {
        // What stands on a line of this call names it in `why`; `sources` are for what was before the call and for the web.
        let lines: Vec<String> = reply.sources.iter().filter_map(line_of).collect();
        let mut of_call = reply.sources.iter().filter(|source| {
            let id = source.get("line_id").and_then(Value::as_str);
            id.and_then(|id| self.lines.get(id))
                .is_some_and(|heard| heard.is_ground)
        });
        let first = of_call.clone().next();
        let why = of_call.find(|source| source.get("fact_id").is_some_and(Value::is_string));
        let why = why.or(first).map(|source| match source.get("fact_id") {
            Some(Value::String(fact)) => json!({"line_id": source["line_id"], "fact_id": fact}),
            _ => json!({"line_id": source["line_id"]}),
        });
        let sources: Vec<Value> = reply.sources.iter().filter(may_be_shown).cloned().collect();
        let has_proof = why.is_some() || (lines.is_empty() && !sources.is_empty());
        let Some(note) = reply.note.as_ref().filter(|_| has_proof) else {
            // Nothing that our user may read, or nothing to show for it: the same as not knowing it.
            let reply = madad_answers::not_sure(By::Me, self.langs());
            return self.not_sure(command_id, &reply);
        };
        let of_file = lines.len() < reply.sources.len();
        let note = json!({"lang": note.lang().code(), "text": note.text()});
        self.tell(command_id, &note, why, sources, &lines, of_file);
    }

    fn not_sure(&mut self, command_id: &str, reply: &Reply) {
        self.counts.not_sure += 1;
        if let Some(note) = &reply.note {
            let note = json!({"lang": note.lang().code(), "text": note.text()});
            self.tell(command_id, &note, None, Vec::new(), &[], false);
        }
    }

    /// `why`: the line of this call that it stands on. Without one it names the newest line, as the contract wants it.
    fn tell(
        &mut self,
        command_id: &str,
        note: &Value,
        why: Option<Value>,
        sources: Vec<Value>,
        lines: &[String],
        of_file: bool,
    ) {
        let newest = || {
            let lines = self.lines.iter().filter(|(_, heard)| heard.is_ground);
            let newest = lines.max_by_key(|(_, heard)| heard.start_ms);
            let newest = newest.map(|(id, _)| id);
            let newest = newest.or(self.newest.as_ref().map(|(id, _)| id));
            newest.map(|id| json!({"line_id": id}))
        };
        let Some(why) = why.or_else(newest) else {
            // Nobody has spoken yet. A window asks nothing before that, and the app would not take it.
            tracing::info!(event = "answer_without_a_line", call = %self.call);
            return;
        };
        self.count += 1;
        let id = format!("ans-{}", self.count);
        // The app shows it only while these lines still say so, and only when the line in its `why` is one of them.
        let named = why["line_id"].as_str().unwrap_or_default();
        let others = lines.iter().map(String::as_str).filter(|id| *id != named);
        let made_from: Vec<Value> = std::iter::once(named)
            .chain(others)
            .filter_map(|id| Some(json!({"line_id": id, "text": self.words_of(id)?})))
            .collect();
        let mut item = json!({"id": id, "purpose": "answer", "note": note, "command_id": command_id, "why": why});
        if !sources.is_empty() {
            item["sources"] = Value::Array(sources);
        }
        if let Some(file_id) = self.file_id.as_ref().filter(|_| of_file) {
            item["file_id"] = json!(file_id);
        }
        self.say
            .push_back(Word::Say(json!({"made_from": made_from, "item": item})));
        if self.given.len() == MOST_GIVEN {
            self.given.remove(0);
        }
        self.given.push(Given {
            id,
            lines: lines.to_vec(),
            of_file,
        });
    }

    fn words_of(&self, line_id: &str) -> Option<&str> {
        let held = self.lines.get(line_id).map(|heard| heard.text.as_str());
        let newest = || {
            let newest = self.newest.as_ref().filter(|(id, _)| id == line_id);
            newest.map(|(_, words)| words.as_str())
        };
        held.or_else(newest)
    }

    fn take_back(&mut self, reason: &str, goes: impl Fn(&Given) -> bool) {
        for given in self.given.extract_if(.., |given| goes(given)) {
            self.say.retain(|word| match word {
                Word::Say(say) => say["item"]["id"] != given.id.as_str(),
                Word::Gone(_) => true,
            });
            let gone = json!({"id": given.id, "reason": reason});
            self.say.push_back(Word::Gone(gone));
        }
    }

    /// The language the other side hears, and the one our user reads.
    fn langs(&self) -> (Lang, Lang) {
        let of = |lang: &str| Lang::of(lang).unwrap_or(Lang::En);
        let sides = self.state.as_ref().map(|state| &state.sides);
        sides.map_or((Lang::En, Lang::En), |sides| {
            (of(&sides.them.lang), of(&sides.me.lang))
        })
    }

    /// The time where our user is.
    fn now(&self) -> String {
        let now = SystemTime::now().duration_since(UNIX_EPOCH);
        let now = now.map_or(0, |now| i64::try_from(now.as_millis()).unwrap_or(0));
        let of_call = self.state.as_ref().map_or("", |state| state.wall.as_str());
        wall(now, of_call)
    }

    /// The day where our user is.
    fn today(&self) -> &str {
        let wall = self.state.as_ref().map_or("", |state| state.wall.as_str());
        wall.get(..10).unwrap_or("")
    }
}

/// What so many bytes of words, ids and names cost in memory.
fn cost(bytes: usize) -> usize {
    LINE_COST.saturating_add(bytes.saturating_mul(BYTE_COST))
}

fn by_word(by: By) -> &'static str {
    match by {
        By::Me => "me",
        By::Them => "them",
    }
}

/// The proofs that an answer may bring (docs/MADAD_CONTRACT.md, 6.2).
fn may_be_shown(source: &&Value) -> bool {
    let kind = source.get("kind").and_then(Value::as_str);
    matches!(kind, Some("web" | "document" | "call" | "voice_note"))
}

fn line_of(source: &Value) -> Option<String> {
    let is_here = source.get("kind").and_then(Value::as_str) == Some("this_call");
    let id = source.get("line_id").and_then(Value::as_str);
    id.filter(|_| is_here).map(str::to_owned)
}

/// "Minimum" is a word for our user's own limit, and it stands in the name of one public fact: the minimum wage. It is that one
/// only when the question names its country; then the home country changes nothing.
fn is_public_limit(text: &str, today: &str) -> bool {
    let Some(day) = date(today) else { return false };
    let country_for = |home| {
        let search = Search::from_question(text, None, home, day).ok()?;
        (search.subject_id() == "minimum_wage").then(|| search.country())
    };
    country_for("SA").is_some_and(|country| country_for("PK") == Some(country))
}

/// `2026-12-25`.
fn date(day: &str) -> Option<Date> {
    let mut parts = day.split('-');
    let year = parts.next()?.parse().ok()?;
    let month = parts.next()?.parse().ok()?;
    Date::new(year, month, parts.next()?.parse().ok()?)
}

/// "VAT (SA): 15%" in the language our user reads, and the page as its proof. `None`: the value cannot be written.
fn from_web(found: &Found, lang: Lang, now: &str) -> Option<(String, Value)> {
    let pick = |names: &Names| match lang {
        Lang::En => names.en.clone(),
        Lang::Ar => names.ar.clone(),
        Lang::Ur => names.ur.clone(),
    };
    let one = |kind: &str, value: Value, unit: Option<&str>| {
        let worth: Worth =
            serde_json::from_value(json!({"kind": kind, "value": value, "unit": unit})).ok()?;
        words::words(&worth).map(|names| pick(&names))
    };
    let value = match &found.value {
        OnPage::Percent(value) => one("percent", json!(value), None)?,
        OnPage::Amount { value, currency } => one("amount", json!(value), Some(currency))?,
        OnPage::Duration { value, unit } => one("duration", json!(value), Some(unit))?,
        OnPage::Date { year, month, day } => one(
            "date",
            json!({"day": day, "month": month, "year": year}),
            None,
        )?,
        OnPage::Weekdays(days) => {
            let days: Option<Vec<String>> = days
                .iter()
                .map(|day| one("weekday", json!(day), None))
                .collect();
            days.filter(|days| !days.is_empty())?.join(" + ")
        }
        OnPage::Hours { from, to } => {
            let [from, to] = [from, to].map(|min| one("time", json!({"min": min}), None));
            format!("{} – {}", from?, to?)
        }
    };
    let least = match (found.bound, lang) {
        (Bound::Exact, _) => "",
        (Bound::AtLeast, Lang::En) => "at least ",
        (Bound::AtLeast, Lang::Ar) => "على الأقل ",
        (Bound::AtLeast, Lang::Ur) => "کم از کم ",
        (Bound::AtMost, Lang::En) => "at most ",
        (Bound::AtMost, Lang::Ar) => "على الأكثر ",
        (Bound::AtMost, Lang::Ur) => "زیادہ سے زیادہ ",
    };
    let subject = match lang {
        Lang::En => &found.subject.en,
        Lang::Ar => &found.subject.ar,
        Lang::Ur => &found.subject.ur,
    };
    let source = json!({"kind": "web", "url": found.url, "title": found.title, "place": found.site, "quote": found.quote,
        "quote_lang": found.quote_lang, "checked_at": now});
    Some((
        format!("{subject} ({}): {least}{value}", found.country),
        source,
    ))
}

//! The answer: this call before the file, what was agreed before what one side said, and "I am not sure" before anything that is not
//! certain.

use std::fmt;
use std::sync::OnceLock;

use madad_say::write::{names as write_names, worth};
use madad_say::{Allowed, Checked, Day, Lang, MAX_WORDS, Part, Rule, Sentence, Topic, Worth, check};
use serde_json::{Value as J, json};

use crate::about::{About, Asked, Thing, about};
use crate::forms::{Meaning, Sort, Time, Want};
use crate::input::{By, Deal, Known, Last, Offer, PackTopic, Promise, Question, Said, another, opens, paper, same};
use crate::table::table;

/// Where an answer comes from.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum From {
    Call,
    File,
}

/// What a question gets.
#[derive(Clone)]
pub enum Answer {
    /// Show nothing: it was no question for these facts. An offer, small talk, or a question about a limit, which is the same whether
    /// there is one or not.
    Nothing,
    /// The answer, and from where: from the call when both have a part in it.
    Found(From, Reply),
    /// It is not known here. The web may be asked next; otherwise show this. With `sources` only our user may know what is known: `say`
    /// is the polite sentence, and `note` has the answer, or what the file has for a thing when the question about it was not
    /// understood (it begins with "Not sure"). Then show this and do not ask the web.
    NotSure(Reply),
}

/// One answer. What the other side asked has `say`, with its meaning; what our user typed has only `note`, in the language they read.
/// A `note` beside a `say` is for our user alone: the day in the answer has passed.
#[derive(Clone, Default)]
pub struct Reply {
    pub say: Option<Checked>,
    pub note: Option<Checked>,
    /// The proof, entry by entry as it stands in the pack and in the call. For our user alone, also beside a `say`: a paper's line can
    /// hold more than the answer does ("our cost 1,200, separate price").
    pub sources: Vec<J>,
    /// The rows of `data/answers.json` it was written with, for counting. Never a word or a value.
    pub keys: Vec<&'static str>,
    /// No native speaker has read one of these rows yet.
    pub needs_native_check: bool,
}

impl fmt::Debug for Reply {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Reply({}, {} sources)", self.keys.join("+"), self.sources.len())
    }
}

impl fmt::Debug for Answer {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Answer::Nothing => f.write_str("Nothing"),
            Answer::Found(from, reply) => write!(f, "Found({from:?}, {reply:?})"),
            Answer::NotSure(reply) => write!(f, "NotSure({reply:?})"),
        }
    }
}

/// Everything that is known about one topic, from the call and from the file.
struct Subject<'a> {
    topic: &'a Topic,
    call_deal: Option<&'a Deal>,
    offer: Option<&'a Offer>,
    /// Also what was only asked.
    said: Vec<&'a Said>,
    file: Option<&'a PackTopic>,
    promise: Option<&'a Promise>,
    /// A line of this call put it inside the price.
    inside: bool,
}

/// One thing that can be told, with the row that tells it.
#[derive(Clone)]
struct Told<'a> {
    key: &'static str,
    from: From,
    part: Part,
    value: Option<Worth>,
    on: Option<String>,
    topic: &'a Topic,
    sources: &'a [J],
    /// Its day is over: our user has to know that before they say it.
    passed: bool,
}

impl Told<'_> {
    /// A tax was named with the price: the number alone would be another price.
    fn has_tax(&self) -> bool {
        let price = self.value.as_ref().is_some_and(|v| matches!(v.kind.as_str(), "amount" | "percent"));
        let mut words = self.sources.iter().flat_map(|p| [p.get("quote"), p.get("text")]).flatten().filter_map(J::as_str);
        price && words.any(|w| table().says("tax", w))
    }

    /// The other side may never have seen or said it. `one_person`: everything in the file is about them.
    fn is_ours(&self, one_person: bool) -> bool {
        (self.value.is_some() && self.sources.iter().any(paper)) || (self.from == From::File && !one_person)
    }
}

/// What one subject has for a question.
enum Has<'a> {
    Told(Box<Told<'a>>),
    /// It is known, but it cannot be told or nobody knows what it means. Nothing older is told in its place.
    Unsure,
    /// It is known, but it is the answer to another question.
    Other,
    Nothing,
}

/// Answers `q` from what is known. `speak` is the language the other side hears, `read` the one our user reads.
pub fn answer(q: &Question, k: &Known, speak: Lang, read: Lang) -> Answer {
    let subjects = subjects(k);
    let ready = k.pack.map(|p| p.things.as_slice()).unwrap_or_default();
    let new: Vec<Thing> = subjects[ready.len()..].iter().map(|s| Thing::new(&s.topic.names, std::iter::empty())).collect();
    let things: Vec<&Thing> = ready.iter().map(|t| &t.1).chain(&new).collect();
    let rules: &[Rule] = k.pack.map(|p| p.private.rules.as_slice()).unwrap_or_default();
    let known = Facts { all: &subjects, things: &things, today: k.today };
    let found: Option<Vec<Told>> = match about(q, &things, k.pack.and_then(|p| p.contact.as_ref())) {
        About::Nothing => return Answer::Nothing,
        About::Unknown(named) => {
            let note = hint(&known, &named, rules, (speak, read));
            return Answer::NotSure(match (note, q.by) {
                (None, by) => not_sure(by, (speak, read)),
                (Some(note), By::Me) => note,
                (Some(note), By::Them) => for_us(note, (speak, read)),
            });
        }
        About::Asked(a) => a.named.iter().map(|same| only(same.iter().map(|i| known.tell(&subjects[*i], &a, true)))).collect(),
    };
    let written = found.and_then(|f| {
        // Too long for one breath: the days go first, they stand in the proof.
        let mut short = f.clone();
        short.iter_mut().for_each(|t| t.on = None);
        let one_person = k.pack.is_some_and(|p| p.one_person);
        let by = if f.iter().any(|t| t.is_ours(one_person)) { By::Me } else { q.by };
        let of = |f: &[Told]| reply(f, by, k.today, rules, (speak, read));
        Some((from(&f), by, of(&f).or_else(|| of(&short).filter(|_| f.len() > 1))?))
    });
    match written {
        Some((from, by, reply)) if by == q.by => Answer::Found(from, reply),
        Some((_, _, note)) => Answer::NotSure(for_us(note, (speak, read))),
        None => Answer::NotSure(not_sure(q.by, (speak, read))),
    }
}

/// Things with the same name: only when one of them alone answers the question, and none of them could be another answer to it.
fn only<'a>(all: impl Iterator<Item = Has<'a>>) -> Option<Told<'a>> {
    let mut one = None;
    for has in all {
        match has {
            Has::Told(t) if one.is_none() => one = Some(*t),
            Has::Told(_) | Has::Unsure => return None,
            Has::Other | Has::Nothing => {}
        }
    }
    one
}

fn from(told: &[Told]) -> From {
    if told.iter().any(|t| t.from == From::Call) { From::Call } else { From::File }
}

fn subjects<'a>(k: &Known<'a>) -> Vec<Subject<'a>> {
    let mut out: Vec<Subject<'a>> = Vec::new();
    let empty = |topic: &'a Topic| Subject { topic, call_deal: None, offer: None, said: Vec::new(), file: None, promise: None, inside: k.call.includes.contains(&topic.id) };
    if let Some(p) = k.pack {
        let (topics, promises) = p.things.split_at(p.topics.len());
        out.extend(topics.iter().zip(&p.topics).map(|(t, f)| Subject { file: Some(f), ..empty(&t.0) }));
        out.extend(promises.iter().zip(&p.promises).map(|(t, p)| Subject { promise: Some(p), ..empty(&t.0) }));
    }
    let at = |out: &mut Vec<Subject<'a>>, topic: &'a Topic| match out.iter().position(|s| s.topic.id == topic.id) {
        Some(i) => i,
        None => {
            out.push(empty(topic));
            out.len() - 1
        }
    };
    for item in &k.call.agreed {
        let i = at(&mut out, &item.topic);
        out[i].call_deal = item.deal.as_ref();
        out[i].offer = item.offer.as_ref();
    }
    for said in &k.call.said {
        let i = at(&mut out, &said.topic);
        out[i].said.push(said);
    }
    out
}

/// When something was said or agreed. Everything of this call comes after everything in the file.
#[derive(Clone, Copy)]
enum When<'a> {
    Call(Option<i64>),
    File(Option<&'a str>, &'a [J]),
}

fn starts(proof: &J) -> Option<i64> {
    proof.get("start_ms").and_then(J::as_i64)
}

impl<'a> When<'a> {
    fn line(proof: &[J]) -> When<'static> {
        When::Call(proof.first().and_then(starts))
    }

    /// A deal of this call stands from the yes on, the last of its lines.
    fn yes(deal: &Deal) -> When<'static> {
        When::Call(deal.proof.iter().filter_map(starts).max())
    }

    fn deal(d: &'a Deal) -> When<'a> {
        When::File(d.at.as_deref(), &d.proof)
    }

    fn last(l: &'a Last) -> When<'a> {
        When::File(l.at.as_deref(), &l.proof)
    }

    /// It came after `other`, or nobody knows that it did not.
    fn may_follow(self, other: When) -> bool {
        match (self, other) {
            (When::Call(a), When::Call(b)) => a.zip(b).is_none_or(|(a, b)| a >= b),
            (When::Call(_), When::File(..)) => true,
            (When::File(..), When::Call(_)) => false,
            (When::File(at, proof), When::File(other_at, other)) => {
                let (Some(day), Some(other_day)) = (at.and_then(parts), other_at.and_then(parts)) else { return true };
                // On one day the hour tells, when both have the same offset; in one recording the place.
                let hour = |at: Option<&'a str>| at.and_then(|at| at.get(10..)).filter(|h| !h.is_empty());
                let hours = hour(at).zip(other_at.and_then(|at| at.get(10..))).filter(|(a, b)| a != b && a.get(9..) == b.get(9..));
                let place = |p: &J| Some((p.get("recording_id")?.as_str()?.to_string(), starts(p)?));
                let in_one = || {
                    let (recording, start) = proof.first().and_then(place)?;
                    Some(start >= other.iter().filter_map(place).filter(|o| o.0 == recording).map(|o| o.1).max()?)
                };
                if day != other_day { day > other_day } else { hours.map(|(a, b)| a > b).or_else(in_one).unwrap_or(true) }
            }
        }
    }
}

/// The line that a value stands in.
#[derive(PartialEq)]
enum Line<'a> {
    Here(&'a str),
    Before(&'a str, i64, &'a str),
}

impl<'a> Line<'a> {
    fn of(proof: &'a [J]) -> Option<Line<'a>> {
        let p = proof.first()?;
        let text = |key: &str| p.get(key).and_then(J::as_str);
        text("line_id").map(Line::Here).or_else(|| Some(Line::Before(text("recording_id")?, starts(p)?, text("quote")?)))
    }
}

fn line_of(said: &Said) -> Option<Line<'_>> {
    Line::of(&said.proof).or(said.line_id.as_deref().map(Line::Here))
}

impl<'a> Subject<'a> {
    fn last(&self) -> Option<&'a Last> {
        self.file.and_then(|f| f.last.as_ref())
    }

    fn file_deal(&self) -> Option<&'a Deal> {
        self.file.and_then(|f| f.deal.as_ref())
    }

    /// The deal that both sides made in this call.
    fn new_deal(&self) -> Option<&'a Deal> {
        self.call_deal.filter(|d| d.of_this_call())
    }

    fn holds(&self, other: &Subject) -> bool {
        self.file.is_some_and(|f| f.holds.contains(&other.topic.id))
    }

    /// Our side has named another value since: offered, accepted, refused, asked or took back. What it did with it does not count, because
    /// "no, 4,500" refuses and offers in one breath. A speaker that nobody knows can be our side. Without a `value` every value is another.
    fn ours_since(&self, value: Option<&Worth>, since: When, in_call: bool) -> bool {
        let differs = |v: &Worth| value.is_none_or(|old| another(old, v));
        let said = || self.said.iter().any(|v| v.side != Some(By::Them) && differs(&v.value) && When::line(&v.proof).may_follow(since));
        let offer = || self.offer.is_some_and(|o| !o.is_theirs() && differs(&o.value) && When::line(&o.proof).may_follow(since));
        let last = self.last().filter(|l| When::last(l).may_follow(since)).is_some_and(|l| match l.status.as_str() {
            "said" | "offered" => l.by != Some(By::Them) && l.value.as_ref().is_none_or(differs),
            // Accepted by one side, closed but not sure, called off, or a state that is not known here.
            _ => true,
        });
        last || (in_call && (said() || offer()))
    }

    /// Both sides have agreed on something newer.
    fn deal_since(&self, since: When, in_call: bool) -> bool {
        self.new_deal().is_some_and(|d| in_call && When::yes(d).may_follow(since)) || self.file_deal().is_some_and(|d| When::deal(d).may_follow(since))
    }

    /// Every value with the line it stands in.
    fn values(&self) -> impl Iterator<Item = (Option<Line<'a>>, &'a Worth)> {
        let said = self.said.iter().map(|v| (line_of(v), &v.value));
        let deals = [self.call_deal, self.file_deal()].into_iter().flatten().map(|d| (Line::of(&d.proof), &d.value));
        said.chain(deals).chain(self.last().and_then(|l| Some((Line::of(&l.proof), l.value.as_ref()?))))
    }
}

/// Everything that is known when a question comes.
struct Facts<'a, 'b> {
    all: &'b [Subject<'a>],
    things: &'b [&'b Thing],
    today: &'b str,
}

impl<'a> Facts<'a, '_> {
    /// What this one is a part of, and its own parts: "everything" and the website.
    fn kin(&self, s: &Subject) -> Vec<&Subject<'a>> {
        let walk = |next: &dyn Fn(&Subject, &Subject) -> bool| {
            let mut out: Vec<&Subject<'a>> = self.all.iter().filter(|o| next(s, o)).collect();
            let mut n = 0;
            while let Some(from) = out.get(n).copied() {
                n += 1;
                let more = self.all.iter().filter(|o| next(from, o) && !out.iter().any(|known| known.topic.id == o.topic.id)).collect::<Vec<_>>();
                out.extend(more);
            }
            out
        };
        let mut all = walk(&|from, o| from.holds(o));
        all.extend(walk(&|from, o| o.holds(from)));
        all.retain(|o| o.topic.id != s.topic.id);
        all
    }

    /// Another thing that holds this one, or a part of it, has a newer deal.
    fn kin_deal_since(&self, s: &Subject, since: When, in_call: bool) -> bool {
        self.kin(s).iter().any(|o| o.deal_since(since, in_call))
    }

    /// Nobody knows if this deal still stands: our side has named something else since, or something it belongs to has a newer deal.
    /// What only the other side named changes nothing.
    fn is_shaken(&self, s: &Subject, value: &Worth, since: When, in_call: bool) -> bool {
        s.ours_since(Some(value), since, in_call) || self.ours_joint_since(s, since, in_call) || self.kin(s).iter().any(|o| o.deal_since(since, in_call) || o.ours_since(None, since, in_call))
    }

    /// The same number again, but now for several things: "five thousand for the website and the training" is no price of the website.
    fn ours_joint_since(&self, s: &Subject, since: When, in_call: bool) -> bool {
        let mut said = s.said.iter().filter(|v| in_call && v.side != Some(By::Them) && When::line(&v.proof).may_follow(since));
        let last = s.last().filter(|l| l.by != Some(By::Them) && When::last(l).may_follow(since));
        said.any(|v| self.is_joint(s, line_of(v), &v.value)) || last.is_some_and(|l| l.value.as_ref().is_some_and(|v| self.is_joint(s, Line::of(&l.proof), v)))
    }

    /// One value for several things ("four thousand for everything"): the checks give it to one of them, and "included" to the others of
    /// the line. Nobody said what one of them costs.
    fn is_joint(&self, s: &Subject, line: Option<Line>, value: &Worth) -> bool {
        let Some(line) = line else { return false };
        let others = self.all.iter().filter(|o| o.topic.id != s.topic.id);
        others.flat_map(|o| o.values()).any(|(at, v)| at.as_ref() == Some(&line) && (same(v, value) || (deal_row(v).is_none() && v.kind != "number")))
    }

    /// What one subject has for a question. The first thing that is known decides: when it cannot be told, nothing older is. Without
    /// `in_call`: what the file has, whatever was said since.
    fn tell(&self, s: &Subject<'a>, a: &Asked, in_call: bool) -> Has<'a> {
        let m = &a.meaning;
        let told = |key, from, part, value: &Worth, on, sources: &'a [J]| Told { key, from, part, value: Some(value.clone()), on, topic: s.topic, sources, passed: false };
        let payment = s.file.and_then(|f| f.kind.as_deref()) == Some("payment");
        // The last step for everything that has a value.
        let checked = |t: Told<'a>, tax: &J| match t.value.as_ref().map(|v| (fits(m, v, &t, payment, self.today), self.is_joint(s, Line::of(t.sources), v))) {
            _ if !opens(t.sources) || !tax.is_null() || t.has_tax() => Has::Unsure,
            Some((Fit::Other, _)) => Has::Other,
            Some((Fit::Yes { passed }, false)) => Has::Told(Box::new(Told { passed, ..t })),
            _ => Has::Unsure,
        };
        let agreed = |d: &'a Deal, from| match deal_row(&d.value) {
            Some(key) => checked(told(key, from, Part::Agreed, &d.value, d.at.clone(), &d.proof), &d.tax),
            None => no_row(&d.value),
        };
        let here = in_call && m.time != Some(Time::Last);
        let before = m.time != Some(Time::Call);
        let file_deal = s.file_deal();
        // Given away in this call, or "included" and other words without a value: whatever is older is not right any more, and which side
        // said it is not known.
        if s.inside || s.said.iter().any(|v| !v.asked && deal_row(&v.value).is_none() && v.value.kind != "number") {
            return Has::Unsure;
        }
        // The deal of this call also carries what the file has. The same one is told from the file, with its day and its tax. Another one:
        // nobody knows which of the two is right.
        let this_call = s.new_deal();
        if this_call.is_none() && s.call_deal.is_some_and(|d| file_deal.is_none_or(|f| !same(&f.value, &d.value))) {
            return Has::Unsure;
        }
        if m.want == Want::Included {
            // A price does not say what is inside it: only what the file calls apart does.
            let text = this_call.is_some_and(|d| deal_row(&d.value).is_none());
            return if text || a.by.is_some() || m.time.is_some() || !self.speaks_of(s, a) { Has::Unsure } else { apart(s) };
        }
        let of = |v: &Said, by: Option<By>| by.is_none() || v.side.is_none() || v.side == by;
        // Words of this call. What a line did with a value ("too little for us") is known only when it was an offer.
        let said = |by: Option<By>| {
            let mine = || s.said.iter().filter(|v| here && of(v, by));
            let Some(v) = mine().rfind(|v| !v.asked) else {
                // "Can you do 4,000?" is no offer. But what they said before that is not their last word any more.
                return by.and_then(|_| mine().next()).map(|_| Has::Unsure);
            };
            let asked_since = mine().rev().take_while(|n| n.asked).any(|n| another(&v.value, &n.value));
            let (key, part) = match v.side {
                Some(By::Them) => ("they.call", Part::Before),
                Some(By::Me) => ("we.call", Part::Ours),
                None => return Some(Has::Unsure),
            };
            let clear = v.act.as_deref() == Some("offer") && !asked_since && !self.kin_deal_since(s, When::line(&v.proof), true);
            Some(if clear { checked(told(key, From::Call, part, &v.value, None, &v.proof), &v.tax) } else { Has::Unsure })
        };
        let last = s.last().filter(|_| before);
        // The deals, as long as nothing newer can be another deal or its end.
        let new_deal = || {
            let d = this_call.filter(|_| here)?;
            Some(if self.is_shaken(s, &d.value, When::yes(d), true) { Has::Unsure } else { agreed(d, From::Call) })
        };
        let deal = || {
            let d = file_deal.filter(|_| before)?;
            // Only they named another price since: the deal is still the deal. But "last time" can be that day or the other.
            let two_days = m.time.is_some() && last.is_some_and(|l| When::last(l).may_follow(When::deal(d)));
            Some(if two_days || self.is_shaken(s, &d.value, When::deal(d), here) { Has::Unsure } else { agreed(d, From::File) })
        };
        let told_before = |by: Option<By>| {
            let l: &Last = last.filter(|l| by.is_none() || l.by.is_none() || l.by == by)?;
            let (key, part) = match l.by {
                Some(By::Them) => ("they.file", Part::Theirs),
                Some(By::Me) => ("we.file", Part::Ours),
                // Without a speaker it is a paper only when a paper is its proof. Otherwise nobody knows who said it.
                None if by.is_none() && l.proof.iter().all(paper) => ("paper.file", Part::Page),
                None => return Some(Has::Unsure),
            };
            // What was only said can be a price they refused, and what one side accepted was the price of the other. "About 800" is not
            // told: no sentence may say "about", and 800 alone is more than was said.
            let clear = !l.soft && l.at.as_deref().and_then(parts).is_some() && (l.status == "offered" || (l.status == "said" && l.by.is_none()));
            let Some(v) = l.value.as_ref().filter(|v| clear && deal_row(v).is_some()) else { return Some(Has::Unsure) };
            let asked_since = || here && s.said.iter().any(|n| of(n, l.by) && another(v, &n.value));
            let over = match by {
                None => asked_since() || self.is_shaken(s, v, When::last(l), here),
                Some(_) => self.kin_deal_since(s, When::last(l), here),
            };
            Some(if over { Has::Unsure } else { checked(told(key, From::File, part, v, l.at.clone(), &l.proof), &l.tax) })
        };
        let promised = || {
            let p = s.promise.filter(|p| before && a.by.is_none_or(|b| b == p.by))?;
            let (key, part) = match p.by {
                By::Them => ("they.file", Part::Theirs),
                By::Me => ("we.file", Part::Ours),
            };
            let due = day_of(&p.due).filter(|due| !here || !s.said.iter().any(|v| another(due, &v.value)));
            Some(due.map_or(Has::Unsure, |due| checked(told(key, From::File, part, &due, None, &p.proof), &J::Null)))
        };
        // "What did I say?" and "what is your price?" ask for the words of one side. A newer deal of both sides comes before them: it is
        // what that side said last.
        let after_deal = |by| this_call.is_none_or(|d| s.said.iter().any(|v| of(v, Some(by)) && !When::yes(d).may_follow(When::line(&v.proof))));
        let old_words = last.zip(file_deal).is_some_and(|(l, d)| !When::last(l).may_follow(When::deal(d)));
        let first = match a.by {
            Some(by) => {
                let words = if after_deal(by) { said(Some(by)) } else { None };
                words.or_else(new_deal).or_else(|| if old_words { None } else { told_before(Some(by)) }).or_else(deal)
            }
            None => new_deal().or_else(deal).or_else(|| said(None)).or_else(|| told_before(None)),
        };
        let alone = a.by.is_none() && m.time.is_none() && m.value.is_none() && m.per.is_none() && matches!(m.want, Want::Any | Want::Price);
        first.or_else(promised).unwrap_or_else(|| if alone { apart(s) } else { Has::Nothing })
    }

    /// "Is the hosting part of the maintenance?" is not answered by "the hosting is not in the price of the website". A price of its own
    /// is no part of any other.
    fn speaks_of(&self, s: &Subject, a: &Asked) -> bool {
        let (Some(whole), Some(apart)) = (&a.whole, s.file.and_then(|f| f.apart.as_ref())) else { return true };
        let mut quotes = apart.proof.iter().flat_map(|p| [p.get("quote"), p.get("text")]).flatten().filter_map(J::as_str);
        apart.how == "own_price" || quotes.any(|q| whole.iter().any(|w| self.things[*w].is_in(q)))
    }
}

/// That it is not part of another price.
fn apart<'a>(s: &Subject<'a>) -> Has<'a> {
    let Some(a) = s.file.and_then(|f| f.apart.as_ref()) else { return Has::Nothing };
    let key = match a.how.as_str() {
        "own_price" => "apart.own_price",
        "not_included" => "apart.not_included",
        _ => return Has::Unsure,
    };
    match opens(&a.proof) {
        true => Has::Told(Box::new(Told { key, from: From::File, part: Part::Page, value: None, on: None, topic: s.topic, sources: &a.proof, passed: false })),
        false => Has::Unsure,
    }
}

enum Fit {
    Yes { passed: bool },
    /// Another kind of value, or one for another time.
    Other,
    /// The right kind, but it cannot be told as it is.
    Unsure,
}

/// The value has to be just what was asked for: its kind, its "per" and its day.
fn fits(m: &Meaning, v: &Worth, t: &Told, payment: bool, today: &str) -> Fit {
    let (kind, dated) = (v.kind.as_str(), matches!(v.kind.as_str(), "date" | "weekday" | "month" | "time"));
    let money = matches!(kind, "amount" | "percent");
    let right = match m.want {
        Want::Any => true,
        // "Thirty" is no price, but it is how much the first payment is.
        Want::Price => kind == "amount" || (kind == "percent" && payment),
        Want::Length => kind == "duration",
        Want::Day => dated,
        // The day it was agreed on stands in the answer. Together with a day that was agreed nobody could tell the two apart.
        Want::Agreed => !dated && t.part == Part::Agreed && (t.from == From::Call || t.on.is_some()),
        Want::Included => false,
    };
    let same_sort = m.value.is_none_or(|s| if s == Sort::Money { money } else { dated });
    if !right || !same_sort || m.per.is_some_and(|p| v.per.as_deref() != Some(p)) {
        return Fit::Other;
    }
    if !dated {
        return Fit::Yes { passed: false };
    }
    // "On Thursday" and "in January" are clear in the call that said them, and in no other. So is a day without its year.
    let part = |key: &str| v.value.get(key).and_then(J::as_i64);
    let day = (part("year"), part("month"), part("day"));
    match (kind, day, parts(today)) {
        ("date", (Some(y), Some(month), Some(d)), Some(now)) => match (y, month, d) < (now.0.into(), now.1.into(), now.2.into()) {
            // "When is it?" asks for a day to come.
            true if !m.past => Fit::Unsure,
            passed => Fit::Yes { passed },
        },
        _ if t.from == From::Call => Fit::Yes { passed: false },
        _ => Fit::Unsure,
    }
}

/// A value without a sentence. A number has lost its thing ("3" of 3 sessions), so it answers nothing; words like "included" can change
/// whatever is older.
fn no_row<'a>(w: &Worth) -> Has<'a> {
    if w.kind == "number" { Has::Other } else { Has::Unsure }
}

/// Year, month and day of `2026-12-01T15:12:00+03:00`. None when there is no such day.
fn parts(at: &str) -> Option<(i32, u32, u32)> {
    Day::read(at)?;
    let mut p = at.get(..10)?.split('-');
    Some((p.next()?.parse().ok()?, p.next()?.parse().ok()?, p.next()?.parse().ok()?))
}

/// A day as a value of the pack.
fn day_of(at: &str) -> Option<Worth> {
    let (y, m, d) = parts(at)?;
    serde_json::from_value(json!({"kind": "date", "value": {"day": d, "month": m, "year": y}})).ok()
}

/// The row for what was agreed, by the kind of its value. None for a kind that has no sentence.
fn deal_row(w: &Worth) -> Option<&'static str> {
    Some(match w.kind.as_str() {
        "amount" | "percent" | "duration" => "deal.count",
        "date" => "deal.date",
        "weekday" => "deal.weekday",
        "month" => "deal.month",
        "time" => "deal.time",
        _ => return None,
    })
}

// ---------------------------------------------------------------- writing

fn reply(told: &[Told], by: By, today: &str, rules: &[Rule], (speak, read): (Lang, Lang)) -> Option<Reply> {
    let note = by == By::Me;
    let line = |lang: Lang| told.iter().map(|t| write(t, note, lang, today)).collect::<Option<Vec<_>>>().map(|l| l.join(" "));
    let allowed = told.iter().fold(Allowed::new(today), |a, t| allow(a, t, note));
    let passed = told.iter().any(|t| t.passed).then(|| table().passed.get(read));
    let mut first = line(if note { read } else { speak })?;
    if let Some(passed) = passed.filter(|_| note) {
        first = format!("{first} {passed}");
    }
    if first.split_whitespace().count() > MAX_WORDS {
        return None; // the check would say the same, after ten times the work
    }
    let sentence = if note { Sentence::from_table(read, first) } else { with_meaning(speak, first, read, line(read)?) };
    let checked = check(&sentence, &allowed, rules).ok()?;
    let mut out = Reply { sources: told.iter().flat_map(|t| t.sources).cloned().collect(), ..Reply::default() };
    out.finish(checked, note, told.iter().map(|t| t.key), (speak, read));
    if let Some(passed) = passed.filter(|_| !note) {
        out.note = Some(check(&Sentence::from_table(read, passed), &Allowed::new(today), &[]).ok()?);
    }
    Some(out)
}

/// One line of a hint. `short`: only its value, because the line before has said what it is for.
struct Hint<'a> {
    told: Told<'a>,
    short: bool,
}

/// What our user can read when a question names a thing and was not understood: what the file has for it, with its day, and what both
/// sides made of it in this call. Never a guess at what was asked.
fn hint(f: &Facts, named: &[Vec<usize>], rules: &[Rule], langs: (Lang, Lang)) -> Option<Reply> {
    // With two things as much as one line can hold. Of two things with the same name nobody knows which one was meant.
    let one = |n: &Vec<usize>| if let ([one], 1 | 2) = (n.as_slice(), named.len()) { hints(f, &f.all[*one]) } else { None };
    let known: Vec<Vec<Hint>> = named.iter().filter_map(one).collect();
    (1..=known.len()).rev().find_map(|n| write_hint(&known[..n], f.today, rules, langs))
}

fn hints<'a>(f: &Facts<'a, '_>, s: &Subject<'a>) -> Option<Vec<Hint<'a>>> {
    // The plainest question of all: what is there for it?
    let meaning = Meaning { want: Want::Any, past: true, who: None, time: None, per: None, value: None, things: [None; 2], whole: None };
    let plain = Asked { meaning, by: None, named: Vec::new(), whole: None };
    let now = || match f.tell(s, &plain, true) {
        Has::Told(t) => Some(*t),
        _ => None,
    };
    let old = match f.tell(s, &plain, false) {
        Has::Told(t) => Some(*t),
        Has::Nothing | Has::Other => None,
        // Something about it is not clear, and that would not be seen.
        Has::Unsure => return None,
    };
    let (first, second) = match old {
        Some(old) if s.new_deal().is_none() => (old, None),
        old => (now()?, old),
    };
    let differs = |t: &Told| t.value.as_ref().zip(first.value.as_ref()).is_some_and(|(a, b)| !same(a, b));
    let second = second.filter(differs).map(|told| Hint { told, short: true });
    Some(std::iter::once(Hint { told: first, short: false }).chain(second).collect())
}

fn write_hint(known: &[Vec<Hint>], today: &str, rules: &[Rule], (speak, read): (Lang, Lang)) -> Option<Reply> {
    let words = &table().known;
    let mut line = vec![words.lead.get(read).to_string()];
    let (mut allowed, mut before) = (Allowed::new(today), String::new());
    for Hint { told: t, short } in known.iter().flatten() {
        let a_day = t.value.as_ref().is_some_and(|v| matches!(v.kind.as_str(), "date" | "weekday" | "month" | "time"));
        // The day of a promise stands only in its proof.
        let day = t.on.clone().or_else(|| t.sources.iter().rev().find_map(|p| p.get("at")).and_then(J::as_str).map(str::to_string));
        let place = match (t.from, &t.value) {
            // The sentence says it itself, but for a day.
            (From::Call, _) => if a_day { words.call.get(read).to_string() } else { String::new() },
            (From::File, None) => words.bare.get(read).to_string(),
            (From::File, Some(_)) => words.file.get(read).replace("{date}", &past(day.as_deref()?, today, read)?),
        };
        if place != before {
            line.push(place.clone());
            before = place;
        }
        line.push(match &t.value {
            Some(v) if *short => format!("{}{}", short_text(v, today, read)?, if read == Lang::Ur { '۔' } else { '.' }),
            _ => write(&Told { on: None, ..t.clone() }, true, read, today)?,
        });
        if t.passed {
            line.push(table().passed.get(read).to_string());
        }
        allowed = allow(allowed, &Told { on: day, ..t.clone() }, true);
    }
    line.retain(|part| !part.is_empty());
    let note = check(&Sentence::from_table(read, line.join(" ")), &allowed, rules).ok()?;
    let all = || known.iter().flatten().map(|h| &h.told);
    let mut out = Reply { sources: all().flat_map(|t| t.sources).cloned().collect(), ..Reply::default() };
    out.finish(note, true, std::iter::once("not_sure").chain(all().map(|t| t.key)), (speak, read));
    Some(out)
}

/// "I am not sure" for one who asks, and for the two languages of the call.
struct Ready {
    by: By,
    langs: (Lang, Lang),
    reply: Reply,
}

/// The same few sentences for every question, without a value that a rule could forbid: they are checked once.
pub fn not_sure(by: By, langs: (Lang, Lang)) -> Reply {
    const ALL: [Lang; 3] = [Lang::En, Lang::Ar, Lang::Ur];
    static READY: OnceLock<Vec<Ready>> = OnceLock::new();
    let ready = READY.get_or_init(|| {
        let pairs = ALL.iter().flat_map(|speak| ALL.iter().map(move |read| (*speak, *read)));
        pairs.flat_map(|langs| [By::Me, By::Them].map(|by| Ready { by, langs, reply: write_not_sure(by, langs) })).collect()
    });
    ready.iter().find(|r| r.by == by && r.langs == langs).map(|r| r.reply.clone()).unwrap_or_default()
}

/// The other side hears that our user will check it first. Our user reads what is known, with its proof.
fn for_us(note: Reply, langs: (Lang, Lang)) -> Reply {
    let polite = not_sure(By::Them, langs);
    let mut keys = polite.keys;
    note.keys.iter().for_each(|k| if !keys.contains(k) { keys.push(k) });
    Reply { say: polite.say, keys, needs_native_check: polite.needs_native_check || note.needs_native_check, ..note }
}

fn write_not_sure(by: By, (speak, read): (Lang, Lang)) -> Reply {
    let mut out = Reply::default();
    let text = |lang, note| table().row("not_sure", note).text.get(lang).to_string();
    let passes = |s: Sentence| check(&s, &Allowed::new(""), &[]).ok();
    // Our user reads what to do, and gets the polite sentence for it when the other side waits.
    let note = passes(Sentence::from_table(read, text(read, true)));
    let say = (by == By::Them).then(|| passes(with_meaning(speak, text(speak, false), read, text(read, false)))).flatten();
    for (checked, is_note) in [(note, true), (say, false)] {
        if let Some(c) = checked {
            out.finish(c, is_note, std::iter::once("not_sure"), (speak, read));
        }
    }
    out
}

fn with_meaning(speak: Lang, text: String, read: Lang, meaning: String) -> Sentence {
    let s = Sentence::from_table(speak, text);
    if speak == read { s } else { s.with_meaning(read, meaning) }
}

impl Reply {
    fn finish(&mut self, checked: Checked, note: bool, keys: impl Iterator<Item = &'static str>, (speak, read): (Lang, Lang)) {
        for key in keys {
            let row = table().row(key, note);
            let unread = |l: Lang| row.needs_native_check.split_whitespace().any(|c| c == l.code());
            self.needs_native_check |= unread(read) || (!note && unread(speak));
            if !self.keys.contains(&key) {
                self.keys.push(key);
            }
        }
        *(if note { &mut self.note } else { &mut self.say }) = Some(checked);
    }
}

/// What the check has to know about this value: its part, and what it was said for.
fn allow(a: Allowed, t: &Told, note: bool) -> Allowed {
    let topic = std::slice::from_ref(t.topic);
    let Some(value) = &t.value else { return a.apart(t.topic) };
    // In a note "they said" speaks of the other side, and in a sentence "you said" speaks to it.
    let part = if note && matches!(t.part, Part::Theirs | Part::Before) { Part::Page } else { t.part };
    let a = a.value_for(part, value, topic);
    match t.on.as_deref().and_then(day_of) {
        Some(day) => a.value_for(if part == Part::Agreed { Part::AgreedOn } else { part }, &day, if part == Part::Agreed { &[] } else { topic }),
        None => a,
    }
}

/// One row with its values. None when something in it cannot be said well in this language.
fn write(t: &Told, note: bool, lang: Lang, today: &str) -> Option<String> {
    let tab = table();
    let now = Day::read(today);
    let name = write_names(&[&t.topic.names], lang)?;
    let mut slots: Vec<(&str, String)> = vec![("topic", name.text), ("for", name.on), ("has", tab.has.get(name.many).to_string())];
    if let Some(v) = &t.value {
        let v = worth(v, now, lang)?;
        slots.extend([("v", v.text), ("set", tab.set.get(v.many).to_string()), ("told", tab.told.get(v.many).to_string())]);
    }
    // Two days in one sentence are one too many.
    let a_day = t.value.as_ref().is_some_and(|v| matches!(v.kind.as_str(), "date" | "weekday" | "month"));
    let on = match (t.from, &t.on) {
        _ if a_day => None,
        (From::Call, _) => Some(tab.on.call.get(lang).to_string()),
        (From::File, Some(at)) if parts(at) == parts(today) => Some(tab.on.today.get(lang).to_string()),
        (From::File, Some(at)) => Some(tab.on.date.get(lang).replace("{date}", &past(at, today, lang)?)),
        _ => None,
    };
    slots.extend(on.map(|on| ("on", on)));
    fill(tab.row(t.key, note).text.get(lang), &slots, lang)
}

/// A value right behind the day it was agreed on. A day goes without its weekday: "1 December: Thursday 14 January" can be read as
/// "1 December, a Thursday".
fn short_text(w: &Worth, today: &str, lang: Lang) -> Option<String> {
    let part = |key: &str| w.value.get(key).and_then(J::as_i64);
    match (w.kind.as_str(), part("year"), part("month"), part("day")) {
        ("date", Some(y), Some(m), Some(d)) => past(&format!("{y:04}-{m:02}-{d:02}"), today, lang),
        _ => Some(worth(w, Day::read(today), lang)?.text),
    }
}

/// "1 December", and with its year when that would not be clear without it.
fn past(at: &str, today: &str, lang: Lang) -> Option<String> {
    let (y, m, d) = parts(at)?;
    let near = parts(today).is_none_or(|t| ((t.0 - y) * 12 + t.1 as i32 - m as i32).abs() < 10);
    let text = worth(&serde_json::from_value(json!({"kind": "date", "value": {"day": d, "month": m}})).ok()?, None, lang)?.text;
    Some(if near { text } else { format!("{text} {y}") })
}

fn fill(form: &str, slots: &[(&str, String)], lang: Lang) -> Option<String> {
    let mut out = String::new();
    let mut rest = form;
    while let Some((before, after)) = rest.split_once('{') {
        let (key, tail) = after.split_once('}')?;
        out.push_str(before);
        match slots.iter().find(|(k, _)| *k == key.trim_end_matches('?')) {
            Some((_, value)) => out.push_str(value),
            None if key.ends_with('?') => {}
            None => return None,
        }
        rest = tail;
    }
    out.push_str(rest);
    let mut text = out.split_whitespace().collect::<Vec<_>>().join(" ");
    for mark in ['.', ',', '?', '؟', '۔', '،'] {
        text = text.replace(&format!(" {mark}"), &mark.to_string());
    }
    // A screen that takes the direction from the first letter would turn such a line around.
    if lang != Lang::En && text.starts_with(|c: char| c.is_numeric() || c.is_ascii_alphabetic()) {
        return None;
    }
    let mut letters = text.chars();
    let first = letters.next()?;
    Some(if lang == Lang::En { first.to_ascii_uppercase().to_string() + letters.as_str() } else { text })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_missing_value_gives_no_sentence_and_a_missing_day_leaves_no_gap() {
        let slots = [("v", "5,000 riyals".to_string()), ("for", "for the website".to_string())];
        assert_eq!(fill("We agreed {v} {for} {on?}.", &slots, Lang::En).as_deref(), Some("We agreed 5,000 riyals for the website."));
        assert_eq!(fill("{topic} has it.", &slots, Lang::En), None);
        assert_eq!(fill("{v} طے", &slots, Lang::Ur), None);
    }

    #[test]
    fn the_year_stands_there_only_when_it_is_needed() {
        let of = |day: &str| past(day, "2026-12-25", Lang::En);
        assert_eq!(of("2026-12-01").as_deref(), Some("1 December"));
        assert_eq!(of("2025-12-01").as_deref(), Some("1 December 2025"));
    }

    #[test]
    fn not_sure_has_its_sentences_in_every_pair_of_languages() {
        for (speak, read) in [Lang::En, Lang::Ar, Lang::Ur].iter().flat_map(|s| [Lang::En, Lang::Ar, Lang::Ur].map(|r| (*s, r))) {
            let (me, them) = (not_sure(By::Me, (speak, read)), not_sure(By::Them, (speak, read)));
            assert!(me.note.is_some() && me.say.is_none() && them.note.is_some() && them.say.is_some());
        }
    }

    #[test]
    fn nothing_prints_a_word_or_a_value() {
        let r = Reply { keys: vec!["deal.count"], ..Reply::default() };
        assert_eq!(format!("{:?}", Answer::Found(From::File, r)), "Found(File, Reply(deal.count, 0 sources))");
    }
}

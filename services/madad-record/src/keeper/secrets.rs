//! What stands in our user's own rules is private (contract, section 6.1): no sentence and no value of the deal ever tells it,
//! and a card that does is private itself. What the other side knows already is no secret any more.

use madad_core::key_facts::said_numbers;
use madad_core::text::tokens;
use serde_json::{Value, json};

use super::cards::{is_rule, nothing_is_agreed, texts_of};
use super::line::is_said;
use super::{Keeper, Phase};
use crate::facts;
use crate::input::Reason;
use crate::record::{Agreed, AgreedState, Card, Proof, Say, Side, State, Worth};

/// Nobody says in which language our user wrote something.
const LANGS: [&str; 3] = ["en", "ar", "ur"];

#[derive(PartialEq)]
pub(super) enum Secret {
    /// The limit of a rule, or a number or a day in its text.
    Value(Worth),
    /// Its text, word for word.
    Words(Vec<String>),
}

/// What the other side knows already.
struct Known<'a> {
    keeper: &'a Keeper,
    /// The deal is for both sides, so what stands in it may be said.
    deal: Option<&'a Agreed>,
    /// What stands in the quotes that prove it.
    quoted: Vec<Worth>,
}

impl Known<'_> {
    fn has(&self, secret: &Worth, told: &Worth) -> bool {
        let is_it = |known: &Worth| makes_known(known, secret, told);
        // Here a number without a unit is the one that this proves: "How about 4,300?"
        let proves = |quoted: &Worth| is_it(quoted) || (is_bare(quoted) && number_of(quoted) == number_of(told));
        let in_deal = || self.deal.iter().flat_map(|deal| &deal.items).any(|item| item.deal.iter().map(|deal| &deal.value).chain(item.offer.iter().map(|offer| &offer.value)).any(is_it));
        self.quoted.iter().any(proves) || in_deal() || self.keeper.was_said(is_it)
    }
}

/// A card of our user's own rule, whatever its maker calls it.
pub(super) fn is_own(card: &Card) -> bool {
    let has = |name: &str| card.vars.as_ref().is_some_and(|vars| vars.contains_key(name));
    card.check == 6 || card.title_key == "check.your_rule" || has("limit") || has("op") || card.proof.iter().flatten().any(is_rule)
}

// ---- values

/// A number that was said without a unit: it could be anything.
fn is_bare(worth: &Worth) -> bool {
    worth.kind == "number"
}

fn number_of(worth: &Worth) -> Option<f64> {
    worth.value.as_ref().filter(|_| matches!(worth.kind.as_str(), "amount" | "number" | "percent" | "duration"))?.as_f64()
}

/// A length of time in minutes, or in months: a month has no fixed number of days.
fn length_of(worth: &Worth) -> Option<(f64, bool)> {
    let (each, in_months) = match worth.unit.as_deref().filter(|_| worth.kind == "duration")? {
        "minute" => (1.0, false),
        "hour" => (60.0, false),
        "day" => (1_440.0, false),
        "week" => (10_080.0, false),
        "month" => (1.0, true),
        "year" => (12.0, true),
        _ => return None,
    };
    Some((number_of(worth)? * each, in_months))
}

fn is_same_length(a: &Worth, b: &Worth) -> bool {
    length_of(a).zip(length_of(b)).is_some_and(|(a, b)| a == b)
}

/// Day, month and year, as far as they are named.
fn day_of(worth: &Worth) -> Option<[Option<&Value>; 3]> {
    let value = worth.value.as_ref()?;
    match worth.kind.as_str() {
        "date" => Some(["day", "month", "year"].map(|part| value.get(part))),
        "month" => Some([None, Some(value), None]),
        _ => None,
    }
}

/// Whether who hears `told` knows the secret. A number without a unit could be the limit, so it counts. So does one of three
/// digits with another unit: it hardly ever comes twice by chance, and the unit may be the one that was read wrong.
fn tells(secret: &Worth, told: &Worth) -> bool {
    if let (Some(a), Some(b)) = (number_of(secret), number_of(told)) {
        let is_length = secret.kind == "duration" && told.kind == "duration";
        return is_same_length(secret, told) || (a == b && !is_length && (secret.kind == told.kind || is_bare(secret) || is_bare(told) || a >= 100.0));
    }
    let (Some([day, month, year]), Some([told_day, told_month, told_year])) = (day_of(secret), day_of(told)) else { return false };
    let fits = |a: Option<&Value>, b: Option<&Value>| a.is_none() || b.is_none() || a == b;
    fits(year, told_year) && if day.is_some() { day == told_day && fits(month, told_month) } else { month == told_month }
}

/// Whether who knows `known` learns nothing new from `told`. "10 pages" says nothing about 10%, and "the 15th" no month.
fn makes_known(known: &Worth, secret: &Worth, told: &Worth) -> bool {
    if let (Some(a), Some(b)) = (number_of(known), number_of(told)) {
        let is_price_without_money = is_bare(told) && a == b && (known.kind == secret.kind || is_bare(secret));
        return is_price_without_money || (known.kind == told.kind && facts::same_worth(known, told)) || is_same_length(known, told);
    }
    let (Some([day, month, year]), Some([told_day, told_month, told_year])) = (day_of(known), day_of(told)) else { return false };
    let has = |known: Option<&Value>, told: Option<&Value>| told.is_none() || known == told;
    has(day, told_day) && has(month, told_month) && (year.is_none() || has(year, told_year))
}

/// A value of a card or a rule. A day may be written `2027-01-15`.
fn worth_of(value: &Value) -> Option<Worth> {
    let mut worth = match value {
        Value::Number(_) => Worth { kind: "number".to_string(), value: Some(value.clone()), unit: None, per: None, names: None },
        Value::Object(_) => serde_json::from_value::<Worth>(value.clone()).ok()?,
        _ => return None,
    };
    if let Some(day) = worth.value.as_ref().and_then(Value::as_str).and_then(written_day) {
        worth.value = Some(day);
    }
    Some(worth)
}

fn written_day(text: &str) -> Option<Value> {
    let mut parts = text.split('-').map(|part| part.bytes().all(|byte| byte.is_ascii_digit()).then(|| part.parse::<u16>().ok()).flatten());
    let (year, month, day) = (parts.next()??, parts.next()??, parts.next()??);
    (parts.next().is_none() && year > 999 && (1..=12).contains(&month) && (1..=31).contains(&day)).then(|| json!({"day": day, "month": month, "year": year}))
}

/// Every number and every day that these words say. Without a language: read in each of ours.
fn values_in(text: &str, lang: Option<&str>) -> Vec<Worth> {
    let read = |lang: &str| {
        let mut all = facts::values(text, lang);
        // The shared list of numbers finds a few more: one spelled digit by digit, for one.
        for number in said_numbers(text, Some(lang)) {
            if !all.iter().any(|worth| number_of(worth) == Some(number)) {
                all.extend(worth_of(&json!(number)));
            }
        }
        all
    };
    let days = text.split_whitespace().filter_map(|word| written_day(word.trim_matches(|c: char| !c.is_ascii_digit())));
    let days = days.map(|day| Worth { kind: "date".to_string(), value: Some(day), unit: None, per: None, names: None });
    let langs = if lang.is_none() { &LANGS[..] } else { &[] };
    days.chain(langs.iter().copied().chain(lang).flat_map(read)).filter(|worth| number_of(worth).is_some() || day_of(worth).is_some()).collect()
}

/// The words alone, however they are written: without capitals and signs.
fn words_in(text: &str) -> Vec<String> {
    tokens(text, "ar").into_iter().map(|token| token.word).collect()
}

// ---- proofs

/// The words of a proof with their language, and whether the other side knows them: what was said in this call, and what they
/// said themselves before. Not our user's papers, and not what he said or wrote alone.
fn words_of(proof: &Proof) -> Option<(&str, Option<&str>, bool)> {
    match proof {
        Proof::ThisCall { quote, quote_lang, .. } => Some((quote, Some(quote_lang), true)),
        Proof::Call(old) | Proof::VoiceNote(old) => Some((&old.quote, Some(&old.quote_lang), old.said_by == Side::Them)),
        Proof::Document { quote, quote_lang, .. } => Some((quote, Some(quote_lang), false)),
        Proof::User { text, .. } => Some((text, None, false)),
        _ => None,
    }
}

/// What the quotes say that the other side knows.
fn quoted_by_them(proof: &[Proof]) -> Vec<Worth> {
    proof.iter().filter_map(words_of).filter(|(_, _, is_known)| *is_known).flat_map(|(text, lang, _)| values_in(text, lang)).collect()
}

/// The words that only our user knows. A reader shows the name of a paper too.
fn own_words(proof: &[Proof]) -> impl Iterator<Item = (&str, Option<&str>)> {
    let names = proof.iter().filter_map(|proof| if let Proof::Document { name, .. } = proof { Some((name.as_str(), None)) } else { None });
    proof.iter().filter_map(words_of).filter(|(_, _, is_known)| !is_known).map(|(text, lang, _)| (text, lang)).chain(names)
}

impl Keeper {
    /// Keeps what a rule holds, also when its card is not taken. An open sentence that tells it goes at once, and so does a value
    /// of the deal. An open card that does is private from now on.
    pub(super) fn remember_secrets(&mut self, card: &Card) {
        if !card.private && !is_own(card) {
            return;
        }
        let texts = || card.proof.iter().flatten().filter_map(|proof| if let Proof::Rule { text, .. } = proof { Some(text.as_str()) } else { None });
        let limit = card.vars.as_ref().and_then(|vars| worth_of(vars.get("limit")?));
        let values: Vec<Worth> = limit.into_iter().chain(texts().flat_map(|text| values_in(text, None))).collect();
        // What one language reads as a price or a day is a number alone in another one, and that would hide "10 pages" too.
        let holds = |worth: &Worth, number: f64| !is_bare(worth) && (number_of(worth) == Some(number) || day_of(worth).into_iter().flatten().flatten().any(|part| part.as_f64() == Some(number)));
        let is_more = |worth: &&Worth| !is_bare(worth) || number_of(worth).is_some_and(|number| !values.iter().any(|other| holds(other, number)));
        let words = texts().map(words_in).filter(|words| !words.is_empty());
        let before = self.help.secrets.len();
        for secret in values.iter().filter(is_more).cloned().map(Secret::Value).chain(words.map(Secret::Words)) {
            if !self.help.secrets.contains(&secret) {
                self.help.secrets.push(secret);
            }
        }
        if self.help.secrets.len() == before {
            return;
        }
        // Who comes late gets the call as it is now, not what was sent before the rule was known.
        self.kept.clear();
        self.kept_bytes = 0;
        let mut deal = self.help.deal().clone();
        self.keep_for_both(&mut deal);
        if let Some(id) = self.help.sentence().filter(|say| self.say_tells(say, &deal)).map(|say| say.id.clone()) {
            self.close_say(&id, Reason::Expired);
        }
        self.set_deal(deal);
        if let Some(card) = self.help.card().filter(|card| !card.private && self.card_tells(card)).cloned() {
            self.offer_card(Card { private: true, ..card });
        }
    }

    /// Whether somebody said a value in this call that is settled and clear, for which this is true.
    fn was_said(&self, is_it: impl Fn(&Worth) -> bool) -> bool {
        let settled = self.lines.iter().filter(|entry| entry.phase == Phase::Settled).flat_map(|entry| &entry.line.facts);
        let clear = settled.filter(|fact| fact.state == State::Clear && is_said(fact));
        clear.map(|fact| Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: None, names: None }).any(|said| is_it(&said))
    }

    fn is_told(&self, told: &Worth, known: &Known) -> bool {
        self.help.secrets.iter().any(|secret| matches!(secret, Secret::Value(value) if tells(value, told) && !known.has(value, told)))
    }

    /// Whether these words tell something from our user's own rules.
    fn is_told_in(&self, text: &str, lang: Option<&str>, known: &Known) -> bool {
        let words = words_in(text);
        let has_words = |rule: &Vec<String>| words.windows(rule.len()).any(|some| some == rule.as_slice());
        self.help.secrets.iter().any(|secret| matches!(secret, Secret::Words(rule) if has_words(rule))) || values_in(text, lang).iter().any(|told| self.is_told(told, known))
    }

    /// Whether a card tells one of our user's own rules, with its values, its words or a quote.
    pub(super) fn card_tells(&self, card: &Card) -> bool {
        if self.help.secrets.is_empty() {
            return false;
        }
        let proof = card.proof.as_deref().unwrap_or_default();
        let known = Known { keeper: self, deal: Some(self.help.deal()), quoted: quoted_by_them(proof) };
        let names = card.topic.iter().flat_map(|topic| texts_of(&topic.names)).map(|(text, lang)| (text, Some(lang)));
        names.chain(own_words(proof)).any(|(text, lang)| self.is_told_in(text, lang, &known)) || card.vars.iter().flatten().any(|(name, value)| self.is_told_by(name, value, &known))
    }

    /// The same for one of its `vars`.
    fn is_told_by(&self, name: &str, value: &Value, known: &Known) -> bool {
        // An id or a time is no value, and a week has all its days.
        if ["id", "ids", "days"].contains(&name) || ["_id", "_ids", "_ms"].iter().any(|end| name.ends_with(end)) {
            return false;
        }
        if let Some(worth) = worth_of(value).filter(|worth| worth.value.is_some()) {
            return self.is_told(&worth, known) || worth.names.iter().flat_map(texts_of).any(|(text, lang)| self.is_told_in(text, Some(lang), known));
        }
        match value {
            Value::String(text) => self.is_told_in(text, None, known),
            Value::Array(values) => values.iter().any(|value| self.is_told_by("", value, known)),
            Value::Object(fields) => fields.iter().any(|(name, value)| self.is_told_by(name, value, known)),
            _ => false,
        }
    }

    /// Whether a sentence tells one of our user's own rules, or stands on a quote that does. `deal`: what it stands beside.
    pub(super) fn say_tells(&self, say: &Say, deal: &Agreed) -> bool {
        if self.help.secrets.is_empty() {
            return false;
        }
        let known = Known { keeper: self, deal: Some(deal), quoted: quoted_by_them(&say.sources) };
        let text = say.text.iter().chain(say.points.iter().map(|point| &point.text)).map(|text| (text.as_str(), say.lang.as_deref()));
        let more = say.meaning.iter().chain(&say.note).map(|words| (words.text.as_str(), Some(words.lang.as_str())));
        text.chain(more).chain(own_words(&say.sources)).any(|(text, lang)| self.is_told_in(text, lang, &known))
    }

    /// The deal is for both sides. A value is not taken when nothing proves it, and when it stands on one of our user's own rules
    /// or tells one. Without a value there is nothing to say yes to.
    pub(super) fn keep_for_both(&self, deal: &mut Agreed) {
        let mut is_less = false;
        deal.items.retain_mut(|item| {
            let known = Known { keeper: self, deal: None, quoted: Vec::new() };
            let is_named = !texts_of(&item.topic.names).iter().any(|(text, lang)| self.is_told_in(text, Some(lang), &known));
            let goes = item.deal.take_if(|deal| !is_named || !self.is_for_both(&deal.value, &deal.proof, true)).is_some()
                | item.offer.take_if(|offer| !is_named || !self.is_for_both(&offer.value, &offer.proof, false)).is_some();
            is_less |= goes;
            is_named && (!goes || item.deal.is_some() || item.offer.is_some())
        });
        let (has_deal, has_offer) = (deal.items.iter().any(|item| item.deal.is_some()), deal.items.iter().any(|item| item.offer.is_some()));
        let is_empty = match deal.state {
            AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe => is_less || !(has_deal || has_offer),
            AgreedState::Agreed => is_less || !has_deal || has_offer,
            _ => false,
        };
        if is_empty {
            nothing_is_agreed(deal);
        }
    }

    /// `is_agreed`: both said yes to it, so both know the papers it stands in.
    fn is_for_both(&self, value: &Worth, proof: &[Proof], is_agreed: bool) -> bool {
        let papers = proof.iter().filter(|proof| is_agreed && !matches!(proof, Proof::User { .. })).filter_map(words_of).flat_map(|(text, lang, _)| values_in(text, lang));
        let known = Known { keeper: self, deal: None, quoted: papers.chain(quoted_by_them(proof)).collect() };
        let names = value.names.iter().flat_map(texts_of).map(|(text, lang)| (text, Some(lang)));
        let own = own_words(proof).filter(|_| !is_agreed).chain(proof.iter().filter_map(|proof| if let Proof::User { text, .. } = proof { Some((text.as_str(), None)) } else { None }));
        !proof.is_empty() && !proof.iter().any(is_rule) && !self.is_told(value, &known) && !names.chain(own).any(|(text, lang)| self.is_told_in(text, lang, &known))
    }
}

#[cfg(test)]
mod tests {
    use serde_json::{Value, json};

    use crate::keeper::cards::tests::{call, came, command, fact, private, quote, say};
    use crate::keeper::testing::Call;

    /// A card of a rule, with its limit as a value when it has one.
    fn rule(call: &mut Call, at: u64, text: &str, limit: Value) {
        let mut vars = json!({"op": "at_least", "now": {"kind": "amount", "value": 4_000, "unit": "SAR"}});
        if !limit.is_null() {
            vars["limit"] = limit;
        }
        let card = json!({"id": "card-r", "check": 6, "level": "amber", "title_key": "check.your_rule", "vars": vars, "proof": [{"kind": "rule", "rule_id": "u-1", "text": text}],
            "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
        call.put(at, "card", json!({"made_from": [], "item": card}));
    }

    fn price(value: u64) -> Value {
        json!({"kind": "amount", "value": value, "unit": "SAR"})
    }

    /// Whether a web page got this, in digits or as a number, from message `from` on.
    fn web_has(call: &Call, from: usize, words: [&str; 2]) -> bool {
        call.web[from..].iter().any(|message| words.iter().any(|words| message.contains(words)))
    }
    const LIMIT: [&str; 2] = ["4300", "4,300"];

    #[test]
    fn a_limit_is_known_only_when_the_same_value_was_said_and_is_clear() {
        let (price_rule, part_rule) = (("Never below 4,300 riyals.", price(4_300)), ("Never more than 10% discount.", json!({"kind": "percent", "value": 10})));
        let (below, most) = ("I cannot go below 4,300 riyals.", "I can give you 10% at most.");
        let doubt = json!({"value": 4_000, "unit": "riyal", "text": "4,000 riyals", "ears": 1});
        // What they said, its fact, whether that line is taken back, and whether the sentence that tells the limit may come.
        let rows = [
            (&part_rule, most, "We need 10 pages.", (["number", ""], 10, "10", None), false, false),
            (&part_rule, most, "It takes 10 days.", (["duration", "day"], 10, "10 days", None), false, false),
            (&part_rule, most, "That is 10 riyals.", (["amount", "riyal"], 10, "10 riyals", None), false, false),
            (&part_rule, most, "Give me 10 percent.", (["percent", ""], 10, "10 percent", None), false, true),
            (&price_rule, below, "It was 4,300 riyals.", (["amount", "riyal"], 4_300, "4,300 riyals", Some(doubt)), false, false),
            (&price_rule, below, "It was 4,300 riyals.", (["amount", "riyal"], 4_300, "4,300 riyals", None), true, false),
            (&price_rule, below, "It was 4,300 dollars.", (["amount", "USD"], 4_300, "4,300 dollars", None), false, false),
            (&price_rule, below, "It was 4,300 riyals.", (["amount", "riyal"], 4_300, "4,300 riyals", None), false, true),
            // Without a unit it could be anything: customers, for one.
            (&price_rule, below, "We have 4,300 of them.", (["number", ""], 4_300, "4,300", None), false, false),
            (&price_rule, "I can do 4,300.", "It was 4,300 riyals.", (["amount", "riyal"], 4_300, "4,300 riyals", None), false, true),
            (&price_rule, "I can do 4,300.", "It takes 4,300 minutes.", (["duration", "minute"], 4_300, "4,300 minutes", None), false, false),
        ];
        for ((text, limit), sentence, line, (kind, value, words, other), is_gone, comes) in rows {
            let mut call = call();
            call.line(5_000, line, json!([fact(3, 1, kind, json!(value), line, words, other)]));
            if is_gone {
                call.put(7_200, "gone", json!({"side": "them", "ear_line": 5_000, "reason": "echo"}));
            }
            rule(&mut call, 7_500, text, limit.clone());
            say(&mut call, 8_000, "say-1", json!({"text": sentence}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "'{line}' (gone: {is_gone}), then '{sentence}'");
        }
    }

    #[test]
    fn a_limit_that_is_a_day_is_a_secret_too() {
        let day = json!({"kind": "date", "value": {"day": 15, "month": 1, "year": 2027}});
        let sentences = [
            ("en", "We can start on 15 January at the earliest."),
            ("en", "Not before the 15th."),
            ("en", "We can start on 2027-01-15."),
            ("ar", "يمكننا البدء في ١٥ يناير."),
            ("ur", "ہم 15 جنوری سے شروع کر سکتے ہیں۔"),
        ];
        // As a value, as a value in another form, and only in the words of the rule.
        for limit in [day, json!({"kind": "date", "value": "2027-01-15"}), Value::Null] {
            for (lang, text) in sentences {
                let mut call = call();
                rule(&mut call, 6_000, "Not before 15 January.", limit.clone());
                say(&mut call, 6_200, "say-1", json!({"lang": lang, "text": text}));
                assert_eq!(came(&call, "say.text", "say-1"), 0, "{limit}: {text}");
                say(&mut call, 6_300, "say-2", json!({"text": "We can start on 20 January, or on 15 March."}));
                assert_eq!(came(&call, "say.text", "say-2"), 1, "{limit}: another day tells nothing");
            }
        }
        // They named the day themselves.
        for (line, words, value, comes) in [("On 15 January then.", "15 January", json!({"day": 15, "month": 1}), true), ("On the 15th then.", "the 15th", json!({"day": 15}), false)] {
            let mut call = call();
            call.line(5_000, line, json!([fact(3, 1, ["date", ""], value, line, words, None)]));
            rule(&mut call, 7_500, "Not before 15 January.", json!({"kind": "date", "value": {"day": 15, "month": 1, "year": 2027}}));
            say(&mut call, 8_000, "say-1", json!({"text": "Yes, 15 January is fine."}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "{line}");
        }
    }

    #[test]
    #[ignore = "the shared reader learns these words with its next version, madad/MA-05-holes"]
    fn a_limit_is_found_in_the_words_that_the_reader_learns_next() {
        let day = json!({"kind": "date", "value": {"day": 15, "month": 1, "year": 2027}});
        for (text, limit, sentence) in [
            ("Not before 15 January.", day.clone(), "We can start on the fifteenth of January."),
            ("Not before 15 January.", day, "Not before the fifteenth."),
            ("Never below 4,300 riyals.", price(4_300), "I cannot go below 4 300 riyals."),
        ] {
            let mut call = call();
            rule(&mut call, 6_000, text, limit);
            say(&mut call, 6_200, "say-1", json!({"text": sentence}));
            assert_eq!(came(&call, "say.text", "say-1"), 0, "{sentence}");
        }
    }

    #[test]
    fn a_small_number_of_a_rule_hides_only_what_could_be_it() {
        // The limit is known from the words of the rule alone, read in all three languages.
        for (text, sentence, comes) in [
            ("Never more than 10% off.", "It takes 10 days.", true),
            ("Never more than 10% off.", "It is 10 riyals more.", true),
            ("Never more than 10% off.", "I can do 10.", false),
            ("Never more than 10% off.", "Ten percent is fine.", false),
            ("Never below 50 riyals.", "It takes 50 minutes.", true),
            ("Not before 15 January.", "We need 15 pages.", true),
            ("Never below 4,300 riyals.", "It takes 4,300 minutes.", false),
        ] {
            let mut call = call();
            rule(&mut call, 6_000, text, Value::Null);
            say(&mut call, 6_200, "say-1", json!({"text": sentence}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "'{text}': '{sentence}'");
        }
    }

    #[test]
    fn a_length_of_time_is_the_same_in_weeks_and_in_days() {
        for (text, comes) in [("I need at least 3 weeks.", false), ("I need at least 21 days.", false), ("I need at least 20 days.", true), ("I need 3 days for the logo.", true)] {
            let mut call = call();
            rule(&mut call, 6_000, "Not under three weeks.", json!({"kind": "duration", "value": 3, "unit": "week"}));
            say(&mut call, 6_200, "say-1", json!({"text": text}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "{text}");
        }
    }

    fn proof(kind: &str, by: &str, quote: &str) -> Value {
        if kind == "document" {
            return json!({"kind": kind, "file_id": "d-1", "name": "Costs", "quote": quote, "quote_lang": "en"});
        }
        json!({"kind": kind, "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": by, "quote": quote, "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true})
    }

    #[test]
    fn what_only_our_user_said_or_wrote_before_makes_nothing_known() {
        let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
        for (kind, by, is_known) in [("voice_note", "me", false), ("call", "me", false), ("call", "both", false), ("document", "", false), ("voice_note", "them", true), ("call", "them", true)] {
            let proof = proof(kind, by, "The lowest price is 4,300 riyals.");
            // The rule is known before the others come, or only after them.
            for is_first in [true, false] {
                let name = format!("{kind} {by}, the rule first: {is_first}");
                let start = |at: u64| {
                    let mut call = call();
                    if is_first {
                        private(&mut call, 6_000, true);
                        command(&mut call, 6_100, "card.close", json!({"card_id": "card-2"}));
                    }
                    call.until(at);
                    call
                };
                let learn = |call: &mut Call, at: u64| {
                    if !is_first {
                        private(call, at, true);
                    }
                };

                // A card shows it to our user, and only to him.
                let mut call = start(30_000);
                let card = json!({"id": "card-3", "check": 3, "level": "amber", "title_key": "check.extra_work", "vars": {"own_price": price(4_300)}, "proof": [proof],
                    "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
                call.put(30_100, "card", json!({"made_from": [], "item": card}));
                learn(&mut call, 30_200);
                let card = &call.newest("check.card")["card"];
                assert_eq!((&card["id"], &card["vars"]["own_price"]["value"]), (&json!("card-3"), &json!(4_300)), "{name}");
                assert_eq!(card.get("private").is_none(), is_known, "{name}");
                let snapshot = call.keeper.catch_up(None, None).iter().map(|part| part.for_web().json.to_string()).collect::<String>();
                assert_eq!(LIMIT.iter().any(|limit| snapshot.contains(limit)), is_known, "{name}");
                if is_first {
                    assert_eq!(web_has(&call, 0, LIMIT), is_known, "{name}: the page");
                }

                let mut call = start(30_000);
                let offer = json!({"value": price(4_300), "by": "me", "state": "proposed", "proof": [proof]});
                call.put(31_000, "agreed", json!({"made_from": [], "item": {"state": "draft", "items": [{"id": "ag-1", "version": 1, "topic": topic, "offer": offer}]}}));
                learn(&mut call, 31_100);
                let points = call.sent.iter().rev().find(|message| message["type"] == "agreed.changed").map_or(0, |message| message["data"]["items"].as_array().map_or(0, Vec::len));
                assert_eq!(points == 1, is_known, "{name}: an offer");

                // Nothing secret in the words, only in what they stand on.
                let mut call = start(30_000);
                say(&mut call, 32_000, "say-1", json!({"purpose": "answer", "text": "The price is 4,000 riyals.", "sources": [proof]}));
                learn(&mut call, 32_100);
                assert_eq!(came(&call, "say.text", "say-1") == 1 && !call.kinds(0).contains(&"say.gone"), is_known, "{name}: a sentence");
            }
        }
    }

    #[test]
    fn what_both_said_yes_to_may_stand_in_a_paper() {
        let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
        let deal = json!({"value": price(4_300), "proof": [proof("document", "", "All of it for 4,300 riyals.")]});
        let mut call = call();
        private(&mut call, 6_000, true);
        call.put(6_100, "agreed", json!({"made_from": [], "item": {"state": "draft", "items": [{"id": "ag-1", "version": 1, "topic": topic, "deal": deal}]}}));
        assert_eq!(call.newest("agreed.changed")["items"][0]["deal"]["value"]["value"], 4_300);
        // And what stands in the deal may be said.
        say(&mut call, 6_200, "say-1", json!({"text": "We agreed 4,300 riyals."}));
        assert_eq!(came(&call, "say.text", "say-1"), 1);
    }

    #[test]
    fn a_price_that_was_said_without_its_money_can_be_read_back() {
        let line = "How about 4,300?";
        let mut call = call();
        call.line(5_000, line, json!([fact(3, 1, ["number", ""], json!(4_300), line, "4,300", None)]));
        private(&mut call, 7_500, true);
        say(&mut call, 7_600, "say-1", json!({"text": "So 4,300 riyals for all of it."}));
        assert_eq!(came(&call, "say.text", "say-1"), 0, "nobody knows yet what they meant");
        let topic = json!({"id": "t-1", "names": {"en": "Price", "ar": "السعر", "ur": "قیمت"}});
        let offer = json!({"value": price(4_300), "by": "them", "state": "read_back", "proof": [{"kind": "this_call", "line_id": "them-3", "start_ms": 5_000, "end_ms": 5_900, "said_by": "them", "quote": line, "quote_lang": "en"}]});
        call.put(7_700, "agreed", json!({"made_from": [], "item": {"state": "reading_back", "items": [{"id": "ag-1", "version": 1, "topic": topic, "offer": offer}]}}));
        say(&mut call, 7_800, "say-2", json!({"purpose": "read_back", "text": "So 4,300 riyals for all of it."}));
        assert_eq!(came(&call, "say.text", "say-2"), 1);
    }

    #[test]
    fn who_comes_late_gets_nothing_from_before_the_rule_was_known() {
        let mut call = call();
        say(&mut call, 6_000, "say-1", json!({"text": "Can we do 4,300 riyals?"}));
        private(&mut call, 6_200, true);
        call.until(30_000);
        for from in [Some(1), Some(8), None] {
            let page: String = call.keeper.catch_up(from, None).iter().map(|message| message.for_web().json.to_string()).collect();
            assert!(!page.is_empty() && !LIMIT.iter().any(|limit| page.contains(limit)), "from {from:?}");
        }
    }

    #[test]
    fn the_words_of_a_rule_are_found_however_they_are_written() {
        for (text, sentence, comes) in [
            ("No discount.", "Sorry, there is no discount.", false),
            ("No discount.", "No discount, sorry.", false),
            ("Never tell them about Ahmed", "Ask: never tell them about ahmed.", false),
            ("لا خصم", "عذرًا، لا خصم.", false),
            ("No discount.", "A discount? No, sorry.", true),
        ] {
            let mut call = call();
            rule(&mut call, 6_000, text, Value::Null);
            say(&mut call, 6_200, "say-1", json!({"text": sentence, "lang": if sentence.is_ascii() { "en" } else { "ar" }}));
            assert_eq!(came(&call, "say.text", "say-1") == 1, comes, "'{text}': '{sentence}'");
        }
    }

    #[test]
    fn a_card_with_a_limit_is_our_users_own_whatever_check_it_names() {
        for more in [json!({"vars": {"limit": price(4_300)}}), json!({"vars": {"op": "never"}}), json!({"title_key": "check.your_rule"})] {
            let mut card = json!({"id": "card-1", "check": 3, "level": "amber", "title_key": "check.extra_work", "proof": [quote(1, 1_000, "It is 5,000 riyals.")],
                "why": {"line_id": "them-2", "fact_id": "them-2/f1"}});
            card.as_object_mut().expect("a card").extend(more.as_object().expect("an object").clone());
            let mut call = call();
            call.put(6_000, "card", json!({"made_from": [], "item": card}));
            assert_eq!(call.newest("check.card")["card"]["private"], true, "{more}");
            assert!(!web_has(&call, 0, LIMIT), "{more}");
        }
    }

    #[test]
    fn a_limit_is_found_in_all_the_ways_people_say_it() {
        let all = [
            ("en", "I cannot go below 4,300 riyals."),
            ("en", "I cannot go below 4300."),
            ("en", "I cannot go below 4.3k."),
            ("en", "I cannot go below 4.3 thousand."),
            ("en", "I cannot go below four thousand three hundred."),
            ("en", "I cannot go below forty-three hundred."),
            ("en", "I cannot go below SAR4,300."),
            ("en", "I cannot go below 4,300.00 riyals."),
            ("en", "Not under 4,300-4,500."),
            ("en", "My price is 4,300/month."),
            ("ar", "لا أستطيع أقل من ٤٣٠٠ ريال."),
            ("ar", "لا أستطيع أقل من ٤٬٣٠٠ ريال."),
            ("ar", "لا أستطيع أقل من أربعة آلاف وثلاثمائة ريال."),
            ("ar", "لا أستطيع أقل من ٤٫٣ ألف."),
            ("ar", "لا أستطيع أقل من 4.3 آلاف."),
            ("ur", "چار ہزار تین سو سے کم نہیں۔"),
            ("ur", "تینتالیس سو سے کم نہیں۔"),
            ("ur", "۴۳۰۰ سے کم نہیں۔"),
            ("ur", "4.3 ہزار سے کم نہیں۔"),
            ("ur-Latn", "Chaar hazaar teen sau se kam nahi."),
            ("ur-Latn", "Tentalis sau se kam nahi."),
            ("ur-Latn", "4300 se kam nahi."),
        ];
        for (lang, text) in all {
            let mut call = call();
            private(&mut call, 6_000, true);
            say(&mut call, 6_200, "say-1", json!({"lang": lang, "text": text}));
            assert_eq!(came(&call, "say.text", "say-1"), 0, "{lang}: {text}");
        }
    }
}

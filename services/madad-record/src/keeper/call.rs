//! The state of the call (contract, section 6.4), the relay that comes and goes, and the user's commands (section 7).

use serde_json::{Map, Value};

use super::{Keeper, Phase};
use crate::input::{By, CanLook, CanWrite, Command, HasPack, Reason, Relay, TranslatorIs, TranslatorState};
use crate::json;
use crate::output::Job;
use crate::record::{CallState, Captions, Checks, ChecksWhy, Level, Looks, Moment, Pack, PackState, Sentences, SentencesWhy};

impl Keeper {
    /// Something about the call changed: only the fields that are in `change`, and `null` takes one away.
    pub(super) fn change_call(&mut self, change: Map<String, Value>) {
        let has = |name: &str| change.contains_key(name);
        let (has_wall, has_checks, has_pack) = (has("wall"), has("checks"), has("pack"));
        let Ok(Value::Object(mut state)) = serde_json::to_value(&self.state) else { return };
        for (name, value) in change {
            if value.is_null() {
                state.remove(&name);
            } else {
                state.insert(name, value);
            }
        }
        let Some(mut next) = serde_json::from_value::<CallState>(Value::Object(state)).ok().filter(json::is_known) else {
            self.counts.unreadable += 1;
            return;
        };
        next.contract.clone_from(&self.state.contract);
        // Only the relay knows ([`Self::translator`]).
        next.translator_used_up_ms = self.state.translator_used_up_ms;
        if !may_follow(self.state.state, next.state) {
            next.state = self.state.state;
        }
        if has_checks {
            self.checks = next.checks;
        }
        if has_pack || next.file_id != self.state.file_id {
            // How much was read of the old file says nothing about the new one.
            self.pack = next.pack.take().filter(|_| has_pack);
        }
        self.go_on(next, has_wall);
    }

    /// The state that follows. `has_wall`: the app said what time it is.
    fn go_on(&mut self, mut next: CallState, has_wall: bool) {
        next.checks = self.checks_now();
        next.checks_why = self.checks_why.filter(|_| next.checks == Checks::Paused);
        if next.file_id != self.state.file_id {
            // The checks have the old file until the relay says otherwise. The new one is at most on its way.
            let is_open = next.file_id.is_some();
            self.relay_pack = self.relay_pack.map(|had| if is_open && had != PackState::None { PackState::Reading } else { PackState::None });
        }
        next.pack = self.pack_now();
        if self.state.sentences_why == Some(SentencesWhy::UsedUp) {
            // For the whole call: a relay that comes back, or a later word of it, gives nobody new ones.
            (next.sentences, next.sentences_why) = (self.state.sentences, self.state.sentences_why);
        }
        if !has_wall {
            next.wall = self.wall();
        }
        let before = self.state.clone();
        if !has_wall && (CallState { wall: before.wall.clone(), ..next.clone() }) == before {
            return;
        }
        if next.file_id != before.file_id {
            self.forget_file();
            self.forget_names_of_the_file();
        }
        if next.state == Moment::Ended {
            self.end_all();
        }
        if next.sides != before.sides {
            self.spoke.push((self.at_ms, before.sides));
        }
        self.state = next;
        self.wall_at = self.now.steady_ms;
        let state = self.state.clone();
        self.send("call.state", &state);
        if state.state == Moment::Ended {
            return;
        }
        if !self.is_heard() {
            self.all_broken(!self.comes_back());
        } else if before.captions == Captions::Reconnecting {
            self.back();
        }
        if state.state == Moment::After && before.state != Moment::After {
            self.forget_help(Reason::CallEnded, true);
        }
        if state.level == Level::Captions && before.level != Level::Captions {
            self.forget_help(Reason::Closed, false);
        }
    }

    /// Nothing may be open when the call has ended.
    fn end_all(&mut self) {
        // Nobody is asked for anything any more.
        self.relay = Relay::Away;
        self.all_broken(true);
        for side in 0..3 {
            self.end_speaking(side);
        }
        self.end_open(true);
        self.forget_help(Reason::CallEnded, true);
    }

    pub(super) fn checks_now(&self) -> Checks {
        match (self.checks, self.relay) {
            (Checks::Off, _) => Checks::Off,
            (_, Relay::Away) => Checks::Paused,
            (checks, _) => checks,
        }
    }

    /// The less of what the app and the relay say about the file: "nothing to fix" stands on it.
    fn pack_now(&self) -> Option<Pack> {
        let Some(there) = self.relay_pack else { return self.pack.clone() };
        let much = |state| match state {
            PackState::Ready => 2,
            PackState::Reading => 1,
            PackState::None | PackState::Unknown => 0,
        };
        match &self.pack {
            Some(own) if much(own.state) <= much(there) => Some(own.clone()),
            Some(own) => Some(Pack { state: there, ..own.clone() }),
            None => (there != PackState::None).then_some(Pack { state: there, read: None, of: None }),
        }
    }

    /// The time of day now.
    pub(super) fn wall(&self) -> String {
        later(&self.state.wall, self.now.steady_ms.saturating_sub(self.wall_at)).unwrap_or_else(|| self.state.wall.clone())
    }

    pub(super) fn change_relay(&mut self, relay: Relay) {
        let was_away = self.relay == Relay::Away;
        match relay {
            Relay::UsedUp => self.checks_why = Some(ChecksWhy::UsedUp),
            Relay::Language => self.checks_why = Some(ChecksWhy::Language),
            Relay::LanguageUnknown => self.checks_why = Some(ChecksWhy::LanguageUnknown),
            Relay::On | Relay::New => self.checks_why = None,
            // A connection that is lost brings none back.
            Relay::Away => {}
        }
        if relay == Relay::New {
            // It knows nothing of what was open, so nobody will answer it.
            self.relay = Relay::Away;
            self.end_open(false);
            self.drop_card();
            // Nor has it the file.
            self.relay_pack = self.relay_pack.map(|_| PackState::None);
        }
        self.relay = if relay.is_away() { Relay::Away } else { Relay::On };
        if relay.is_away() {
            for i in self.open.clone() {
                self.leave_every(i);
                if self.lines[i].phase == Phase::Final {
                    self.settle_alone(i);
                    self.leave_every(i);
                }
            }
        }
        self.go_on(self.state.clone(), false);
        if relay == Relay::New || (relay == Relay::On && was_away) {
            for i in self.open.clone() {
                if self.lines[i].work.as_ref().is_some_and(|work| work.ear2) {
                    self.ask_ear2(i);
                }
                self.ask_model_again(i);
            }
        }
    }

    /// Whether anybody can write a sentence now.
    pub(super) fn sentences(&mut self, said: CanWrite) {
        let is_off = said.state == Sentences::Off;
        // While they were never off, nobody has to be told that they are on.
        let sentences = if is_off { Some(Sentences::Off) } else { self.state.sentences.map(|_| Sentences::On) };
        self.go_on(CallState { sentences, sentences_why: said.why.filter(|_| is_off), ..self.state.clone() }, false);
    }

    /// Whether a model looks at the lines now. `checks` stays as it is: the second ear needs none, and goes on.
    pub(super) fn looks(&mut self, said: CanLook) {
        let looks = if said.state == Looks::Off { Some(Looks::Off) } else { self.state.looks.map(|_| Looks::On) };
        self.go_on(CallState { looks, ..self.state.clone() }, false);
    }

    /// The first translator has no money any more, and the one that stands in for it goes on alone: from where it was said first, because
    /// every connection says it again. Or the first one is there again, and the next end is another one.
    pub(super) fn translator(&mut self, said: TranslatorIs) {
        let translator_used_up_ms = match said.state {
            TranslatorState::UsedUp => self.state.translator_used_up_ms.or(Some(self.at_ms)),
            TranslatorState::On => None,
            TranslatorState::Unknown => return,
        };
        self.go_on(CallState { translator_used_up_ms, ..self.state.clone() }, false);
    }

    /// What the checks have of the person's file.
    pub(super) fn has_pack(&mut self, has: &HasPack) {
        if has.file_id.is_some() && has.file_id != self.state.file_id {
            return;
        }
        self.relay_pack = Some(has.state);
        self.go_on(self.state.clone(), false);
    }

    // ---- commands

    pub(super) fn command(&mut self, command: Command) {
        if command.call != self.call || !self.commands.insert(command.command_id.clone()) {
            return;
        }
        let text = |name: &str| command.data.get(name).and_then(Value::as_str).unwrap_or_default().to_string();
        let is_for_others = match command.command.as_str() {
            "fact.pick" => {
                let i = self.by_id.get(&text("line_id")).copied().filter(|i| self.lines[*i].phase == Phase::Settled);
                let reading = command.data.get("reading").and_then(Value::as_u64).and_then(|k| usize::try_from(k).ok());
                match i.zip(reading) {
                    Some((i, reading)) => self.pick(i, &text("fact_id"), reading, By::Tap),
                    None => self.counts.unreadable += 1,
                }
                false
            }
            "line.listen_again" => {
                let place = command.data.get("at").and_then(|at| serde_json::from_value(at.clone()).ok());
                self.listen_again(&text("line_id"), place, &command.command_id);
                false
            }
            "card.not_important" => self.answer_card(&text("card_id"), Reason::NotImportant),
            "card.wrong" => self.answer_card(&text("card_id"), Reason::Wrong),
            "card.close" => self.answer_card(&text("card_id"), Reason::Closed),
            "say.close" => self.close_say(&text("id"), Reason::Closed),
            "level.set" => match serde_json::from_value::<Level>(text("level").into()) {
                Ok(level) if level != Level::Unknown => {
                    self.go_on(CallState { level, ..self.state.clone() }, false);
                    true
                }
                _ => {
                    self.counts.unreadable += 1;
                    false
                }
            },
            "file.pick" => {
                let file_id = command.data.get("file_id").and_then(Value::as_str).filter(|id| !id.is_empty()).map(str::to_string);
                if file_id != self.state.file_id {
                    self.pack = None;
                    self.go_on(CallState { file_id, ..self.state.clone() }, false);
                }
                true
            }
            "card.day" => self.may_take_day(&text("card_id"), &text("date")),
            "agreed.they_said_yes" => self.they_said_yes(),
            "agreed.stop" => self.stop_reading_back(),
            "agreed.read_back" => {
                self.start_reading_back();
                true
            }
            // Nobody can answer, and the state of the call has said so already: nothing goes out that would be waited for.
            "say.another" | "say.ask" if self.state.sentences == Some(Sentences::Off) => false,
            "say.another" | "say.ask" | "say.missed" | "agreed.i_said_it" | "agreed.send_card" | "agreed.remove" => true,
            _ => {
                self.counts.unreadable += 1;
                false
            }
        };
        if is_for_others {
            self.hand_out(Job::Command(command));
        }
    }
}

/// Where the call may go from each state.
fn may_follow(from: Moment, to: Moment) -> bool {
    match from {
        Moment::Before => true,
        Moment::Live | Moment::Paused => to != Moment::Before,
        Moment::After => matches!(to, Moment::After | Moment::Ended),
        Moment::Ended | Moment::Unknown => false,
    }
}

/// The time of day so many milliseconds later, with the same offset: `2026-12-25T11:02:10+03:00`. `None`: not a time.
fn later(wall: &str, ms: u64) -> Option<String> {
    let (day, rest) = wall.split_once('T')?;
    let zone = rest.find(['Z', '+', '-'])?;
    let (time, zone) = rest.split_at(zone);
    let mut day = day.splitn(3, '-').map(|part| part.parse::<i64>().ok());
    let (year, month, date) = (day.next()??, day.next()??, day.next()??);
    let (time, part) = time.split_once('.').unwrap_or((time, ""));
    let mut time = time.splitn(3, ':').map(|part| part.parse::<i64>().ok());
    let (hour, minute, second) = (time.next()??, time.next()??, time.next()??);
    let part: i64 = format!("{part:0<3}").get(..3)?.parse().ok()?;

    let all = (((days_from(year, month, date) * 24 + hour) * 60 + minute) * 60 + second) * 1000 + part + i64::try_from(ms).ok()?;
    let (days, of_day) = (all.div_euclid(86_400_000), all.rem_euclid(86_400_000));
    let (year, month, date) = date_from(days);
    let (seconds, part) = (of_day / 1000, of_day % 1000);
    let part = if part > 0 { format!(".{part:03}") } else { String::new() };
    Some(format!("{year:04}-{month:02}-{date:02}T{:02}:{:02}:{:02}{part}{zone}", seconds / 3600, seconds / 60 % 60, seconds % 60))
}

/// Days since 1970-01-01 in our calendar, counted in years that begin in March, so the leap day is the last one.
fn days_from(year: i64, month: i64, date: i64) -> i64 {
    let year = if month <= 2 { year - 1 } else { year };
    let of_era = year.rem_euclid(400);
    let of_year = (153 * ((month + 9) % 12) + 2) / 5 + date - 1;
    year.div_euclid(400) * 146_097 + of_era * 365 + of_era / 4 - of_era / 100 + of_year - 719_468
}

fn date_from(days: i64) -> (i64, i64, i64) {
    let days = days + 719_468;
    let of_era = days.rem_euclid(146_097);
    let year = (of_era - of_era / 1460 + of_era / 36_524 - of_era / 146_096) / 365;
    let of_year = of_era - (365 * year + year / 4 - year / 100);
    let month = (5 * of_year + 2) / 153;
    let date = of_year - (153 * month + 2) / 5 + 1;
    let month = if month < 10 { month + 3 } else { month - 9 };
    (year + days.div_euclid(146_097) * 400 + i64::from(month <= 2), month, date)
}

#[cfg(test)]
mod tests {
    use super::later;

    #[test]
    fn the_time_of_day_goes_on() {
        let cases = [
            ("2026-12-25T11:02:10+03:00", 2_000, "2026-12-25T11:02:12+03:00"),
            ("2026-12-25T11:02:10+03:00", 1_250, "2026-12-25T11:02:11.250+03:00"),
            ("2026-12-31T23:59:59.900-05:30", 200, "2027-01-01T00:00:00.100-05:30"),
            ("2028-02-28T23:00:00Z", 3_600_000, "2028-02-29T00:00:00Z"),
            ("2027-02-28T23:00:00Z", 3_600_000, "2027-03-01T00:00:00Z"),
            ("2000-02-29T00:00:00Z", 366 * 86_400_000, "2001-03-01T00:00:00Z"),
        ];
        for (wall, ms, wanted) in cases {
            assert_eq!(later(wall, ms).as_deref(), Some(wanted));
        }
        for wrong in ["", "now", "2026-12-25", "2026-12-25T11:02+03:00", "T::Z"] {
            assert_eq!(later(wrong, 1), None);
        }
    }
}

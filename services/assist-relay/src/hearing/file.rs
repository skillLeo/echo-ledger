//! The person's file in one call: which one is open, and what is being asked for it.
//!
//! In the middle of a call our user can pick another person. From that moment nothing made for the old one may reach a
//! screen, however late it comes (docs/MADAD_CONTRACT.md, 6.4). [`madad_file::OpenFile`] says which file is open; here is
//! how the call uses it.
//!
//! What the call does:
//! 1. It tells [`CallFile`] every `call.state` ([`CallFile::picked`]), every ticket that counts ([`CallFile::ticket`]), a
//!    file that the server took away or gives no pack for ([`CallFile::gone`]), and every new record ([`CallFile::begin`]).
//! 2. When one of these is `true`, all that was asked for the old file has been stopped already. Then, before it does
//!    anything else, it tells each part that works with the file (the checks, the deals, the record of the call) every step
//!    of [`CallFile::steps`], and asks for the pack of the file that is open now. Those parts compare ids: without the step
//!    "no file" in between they do not see that the same person was picked again.
//! 3. The `call.state` it hands on to them carries [`CallFile::file_id`], not the id the app sent: the app may name a person
//!    whom no ticket allows yet. When a ticket opens the file later, they get the last `call.state` again.
//! 4. Every request that is made from the file goes through [`CallFile::ask`], in the same step in which the file is read
//!    for it. What it brings comes out of [`CallFile::next`], and only while that file is still open.
//! 5. A request is dropped when it is stopped. What it has cost all the same it has to count itself, in its own `Drop`.
//!
//! The second ear does not go through here: what was said stays, whoever's file is open. But names out of a file that help an
//! engine are read when the engine is asked, so those of the old file are never sent again.

use std::fmt;
use std::future::Future;
use std::pin::Pin;

use futures_util::StreamExt;
use futures_util::stream::FuturesUnordered;
use madad_file::{For, OpenFile};

use super::ticket::CallClaims;

type Asked<T> = Pin<Box<dyn Future<Output = For<T>> + Send>>;

/// The file of one call. `T`: what the requests bring.
pub struct CallFile<T> {
    open: OpenFile,
    asked: FuturesUnordered<Asked<T>>,
    stopped: u64,
}

/// Numbers only: an id leads to a person.
impl<T> fmt::Debug for CallFile<T> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CallFile")
            .field("open", &self.open)
            .field("asked", &self.asked.len())
            .field("stopped", &self.stopped)
            .finish()
    }
}

impl<T> Default for CallFile<T> {
    fn default() -> Self {
        CallFile {
            open: OpenFile::new(),
            asked: FuturesUnordered::new(),
            stopped: 0,
        }
    }
}

impl<T: Send + 'static> CallFile<T> {
    /// `file_id` of every `call.state`. One without it names nobody.
    #[must_use = "when it is true, the other parts of the call have to be told"]
    pub fn picked(&mut self, file_id: Option<&str>) -> bool {
        let is_another = self.open.picked(file_id);
        self.stop_if(is_another)
    }

    /// Every ticket that counts. `may_have_it`: the server has not taken the file from this ticket
    /// ([`super::Calls::may_have_file`]).
    #[must_use = "when it is true, the other parts of the call have to be told"]
    pub fn ticket(&mut self, claims: &CallClaims, may_have_it: bool) -> bool {
        let file = claims.file().filter(|_| may_have_it);
        let is_another = self.open.ticket(claims.n, file);
        self.stop_if(is_another)
    }

    /// The server took the file away, or gives no pack for it (`404`). It has to be about the file that is open now. A `404`
    /// is when it has just come out of [`CallFile::next`]. An order of the server can be older than the newest ticket, so the
    /// call asks [`super::Calls::may_have_file`] once more before.
    #[must_use = "when it is true, the other parts of the call have to be told"]
    pub fn gone(&mut self) -> bool {
        let is_another = self.open.taken_away(self.open.choice());
        self.stop_if(is_another)
    }

    /// Another record begins. The ids of its lines may be the same ones again, so what was asked for the old one goes, with a
    /// file and without. The app names the person anew.
    #[must_use = "when it is true, the other parts of the call have to be told"]
    pub fn begin(&mut self) -> bool {
        let is_another = self.open.picked(None);
        self.stop_if(true);
        is_another
    }

    fn stop_if(&mut self, stop: bool) -> bool {
        if stop {
            self.stopped += self.asked.len() as u64;
            self.asked.clear();
        }
        stop
    }

    /// The person whose file is open.
    pub fn file_id(&self) -> Option<&str> {
        self.open.file_id()
    }

    /// What the other parts of the call are told after a change, one after the other: that there is no file, and then whose
    /// file is open.
    pub fn steps(&self) -> impl Iterator<Item = Option<&str>> {
        std::iter::once(None).chain(self.file_id().map(Some))
    }

    /// Something is asked for the file that is open now, or without one.
    pub fn ask(&mut self, request: impl Future<Output = T> + Send + 'static) {
        let choice = self.open.choice();
        self.asked
            .push(Box::pin(async move { choice.with(request.await) }));
    }

    /// The next answer for the file that is open. `None`: nothing is on its way. Nothing is lost when the wait for it is given
    /// up and started again.
    pub async fn next(&mut self) -> Option<T> {
        while let Some(made) = self.asked.next().await {
            if let Some(what) = self.open.open(made) {
                return Some(what);
            }
        }
        None
    }

    /// For the log: how often the file became another one or none, and how many requests that stopped.
    pub fn counts(&self) -> (u64, u64) {
        (self.open.counts().changes, self.stopped)
    }
}

#[cfg(test)]
mod tests {
    use std::future::pending;
    use std::sync::Arc;
    use std::time::Duration;

    use tokio::time::sleep;

    use super::*;

    const ALI: &str = "01ALI";
    const SARA: &str = "01SARA";

    fn ticket(n: u64, file: Option<(&str, u64)>) -> CallClaims {
        CallClaims {
            iss: "echoledger".into(),
            aud: super::super::ticket::CALL_AUDIENCE.into(),
            sub: "user-1".into(),
            ws: "ws-1".into(),
            sid: "c-1".into(),
            dev: "device-1".into(),
            n,
            rights: None,
            cents: None,
            iat: 0,
            exp: 900,
            jti: format!("t-{n}"),
            role: None,
            file_id: file.map(|(id, _)| id.into()),
            file_v: file.map(|(_, version)| version),
            pack_v: None,
            translator: None,
            quiet: None,
            trial: None,
            langs: None,
        }
    }

    /// A call with this file open.
    fn call_with(id: &str) -> CallFile<u64> {
        let mut file = CallFile::default();
        assert!(!file.ticket(&ticket(1, Some((id, 1))), true));
        assert!(file.picked(Some(id)));
        file
    }

    /// What comes in this time, taken as the call takes it: together with other things that happen.
    async fn comes(file: &mut CallFile<u64>, long: Duration) -> Vec<u64> {
        let over = sleep(long);
        tokio::pin!(over);
        let mut seen = Vec::new();
        loop {
            tokio::select! {
                () = &mut over => return seen,
                Some(what) = file.next() => seen.push(what),
            }
        }
    }

    const MS: Duration = Duration::from_millis(1);

    #[test]
    fn a_file_is_open_when_the_app_and_a_ticket_that_may_have_it_name_it() {
        let with = ticket(1, Some((ALI, 1)));
        let half = |claims: CallClaims| {
            let mut file = CallFile::<u64>::default();
            let opened = file.ticket(&claims, true) | file.picked(Some(ALI));
            (opened, file.file_id().is_some())
        };
        assert_eq!(half(with.clone()), (true, true));
        assert_eq!(half(ticket(1, None)), (false, false));
        let (id_alone, version_alone) = (
            CallClaims {
                file_v: None,
                ..with.clone()
            },
            CallClaims {
                file_id: None,
                ..with.clone()
            },
        );
        assert_eq!(half(id_alone), (false, false));
        assert_eq!(half(version_alone), (false, false));

        let mut file = CallFile::<u64>::default();
        assert!(!file.picked(Some(ALI)) && !file.ticket(&with, false));
        assert_eq!(file.file_id(), None, "the server took it from this ticket");
        assert!(file.ticket(&ticket(2, Some((ALI, 2))), true));
        assert_eq!(file.file_id(), Some(ALI));
    }

    #[tokio::test(start_paused = true)]
    async fn a_change_stops_what_was_asked_for_the_old_file() {
        let mut file = call_with(ALI);
        let held = Arc::new(());
        for _ in 0..5 {
            let held = held.clone();
            file.ask(async move {
                pending::<()>().await;
                drop(held);
                1
            });
        }
        // This answer is there already when the change comes, and nobody has taken it yet.
        file.ask(async { 1 });
        assert_eq!(Arc::strong_count(&held), 6);
        assert!(file.picked(Some(SARA)));
        assert_eq!(
            Arc::strong_count(&held),
            1,
            "they are stopped, not waited for"
        );
        assert!(comes(&mut file, 5_000 * MS).await.is_empty());
        assert_eq!(file.counts(), (2, 6));

        assert!(file.ticket(&ticket(2, Some((SARA, 2))), true));
        file.ask(async { 2 });
        assert_eq!(comes(&mut file, MS).await, vec![2]);
    }

    /// The checks, the deals and the record of a call compare ids.
    #[test]
    fn the_other_parts_see_that_the_same_person_was_picked_again() {
        let mut file = call_with(ALI);
        let (mut open, mut changes) = (Some(ALI.to_owned()), 0);
        // Sara was open in between, while the app had no connection.
        assert!(file.ticket(&ticket(3, Some((ALI, 3))), true));
        assert_eq!(file.steps().collect::<Vec<_>>(), [None, Some(ALI)]);
        for step in file.steps() {
            changes += u32::from(open.as_deref() != step);
            open = step.map(str::to_owned);
        }
        assert_eq!((open.as_deref(), changes), (Some(ALI), 2));

        assert!(file.picked(None));
        assert_eq!(file.steps().collect::<Vec<_>>(), [None]);
    }

    #[tokio::test(start_paused = true)]
    async fn a_file_that_is_gone_stays_shut_until_a_newer_ticket() {
        let mut file = call_with(ALI);
        file.ask(async { 1 });
        assert!(file.gone());
        assert!(!file.gone(), "the server says it again and again");
        assert!(comes(&mut file, MS).await.is_empty());
        assert!(!file.ticket(&ticket(1, Some((ALI, 1))), true));
        assert!(!file.picked(Some(ALI)));
        // The call goes on without a file.
        file.ask(async { 2 });
        assert!(!file.gone());
        assert_eq!(comes(&mut file, MS).await, vec![2]);
        assert!(file.ticket(&ticket(2, Some((ALI, 2))), true));
    }

    #[tokio::test(start_paused = true)]
    async fn nothing_of_the_record_before_comes_into_a_new_one() {
        let mut without = CallFile::default();
        without.ask(async { 1 });
        assert!(!without.begin());
        assert!(comes(&mut without, MS).await.is_empty());

        let mut file = call_with(ALI);
        file.ask(async { 1 });
        assert!(file.begin());
        assert_eq!(file.file_id(), None, "the app has not named anybody yet");
        assert!(file.picked(Some(ALI)));
        assert!(comes(&mut file, MS).await.is_empty());
    }

    #[test]
    fn a_log_line_names_nobody() {
        let mut file = call_with(ALI);
        file.ask(pending());
        let line = format!("{file:?}");
        assert!(line.contains("asked: 1") && !line.contains("ALI"), "{line}");
    }

    /// Numbers that are the same in every run.
    struct Dice(u64);

    impl Dice {
        fn below(&mut self, n: u32) -> u32 {
            self.0 = self
                .0
                .wrapping_mul(6_364_136_223_846_793_005)
                .wrapping_add(1_442_695_040_888_963_407);
            (self.0 >> 33) as u32 % n
        }
    }

    /// Five requests are on their way at every change. Each answer says in which round it was asked for.
    #[tokio::test(start_paused = true)]
    async fn two_hundred_changes_with_five_requests_on_the_way() {
        let mut dice = Dice(20_261_225);
        let mut file = CallFile::default();
        let (mut shown, mut oldest) = (0, 1);
        for round in 1..=200 {
            let id = [Some(ALI), Some(SARA), None][dice.below(3) as usize];
            let claims = ticket(round, id.map(|id| (id, round)));
            let app_first = dice.below(2) == 0;
            let mut is_another = if app_first {
                file.picked(id)
            } else {
                file.ticket(&claims, true)
            };
            let between = comes(&mut file, dice.below(50) * MS).await;
            assert!(!is_another || between.is_empty(), "round {round}");
            is_another |= if app_first {
                file.ticket(&claims, true)
            } else {
                file.picked(id)
            };
            assert_eq!(file.file_id(), id, "round {round}");
            if is_another {
                oldest = round;
            }
            for i in 0..8 {
                let long = if i < 5 {
                    1_000 + dice.below(2_000)
                } else {
                    dice.below(300)
                };
                file.ask(async move {
                    sleep(long * MS).await;
                    round
                });
            }
            let seen = comes(&mut file, 400 * MS).await;
            assert!(
                seen.iter().all(|asked| *asked >= oldest),
                "round {round}: {seen:?}"
            );
            shown += seen.len();
        }
        let (changes, stopped) = file.counts();
        assert!(
            shown >= 600 && changes > 200 && stopped > 800,
            "the test did nothing: {shown}, {changes}, {stopped}"
        );
    }
}

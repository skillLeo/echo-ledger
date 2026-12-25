//! Calls that must stop before their ticket ends: the person was removed, the account is blocked, the device is signed
//! out, the plan or a switch has changed. The server knows; the relay asks it every 15 seconds, with the ids of all calls
//! that run and nothing else.
//!
//! The server never says why, and neither does the relay. A server that does not answer, or not in exactly this form, ends
//! no call: the relay asks again, and the end of the ticket stays the last stop.

use std::collections::HashMap;
use std::sync::Arc;
use std::time::Duration;

use futures_util::future::join_all;
use serde::{Deserialize, Serialize};
use tokio::time::{MissedTickBehavior, interval, timeout};

use super::calls::{Asked, Calls, Until};
use crate::internal::InternalApi;

/// Where the server is asked.
pub const MUST_STOP_PATH: &str = "/api/internal/madad/calls/must-stop";
/// How often it is asked, and how long an answer may take: together the most a call goes on that must stop.
const ASK_EVERY: Duration = Duration::from_secs(15);
const ANSWER_WAIT: Duration = Duration::from_secs(4);
/// Calls in one question. For more of them there are more questions, at the same time.
const MAX_ASKED: usize = 1_000;
/// What the server can take away beside the rights: all that a call knows from the person's file.
const FILE: &str = "file";

#[derive(Serialize)]
struct Question<'a> {
    calls: Vec<&'a str>,
}

/// The answer. Any other form is none.
#[derive(Debug, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
struct MustStop {
    /// These calls end now.
    stop: Vec<String>,
    /// These go on without something: one of their rights, or the person's `file`.
    without: Vec<Without>,
}

#[derive(Debug, PartialEq, Eq, Deserialize)]
#[serde(deny_unknown_fields)]
struct Without {
    call: String,
    right: String,
}

impl Calls {
    /// Asks the server for as long as the relay runs. While no call runs it asks nothing.
    pub fn ask_who_must_stop(self: &Arc<Self>, server: Arc<InternalApi>) {
        let calls = self.clone();
        tokio::spawn(async move {
            let mut every = interval(ASK_EVERY);
            every.set_missed_tick_behavior(MissedTickBehavior::Delay);
            loop {
                every.tick().await;
                let running = calls.running();
                let asked = running.chunks(MAX_ASKED);
                join_all(asked.map(|asked| calls.ask_about(&server, asked))).await;
            }
        });
    }

    /// `asked`: each call with what it has now.
    async fn ask_about(&self, server: &InternalApi, asked: &[(String, Asked)]) {
        let question = Question {
            calls: asked.iter().map(|(id, _)| id.as_str()).collect(),
        };
        let answer = async {
            let body = serde_json::to_vec(&question).map_err(|_| "no question".to_owned())?;
            let answer = server.ask(MUST_STOP_PATH, body).await;
            let answer = answer.map_err(|error| error.to_string())?;
            serde_json::from_slice::<MustStop>(&answer).map_err(|_| "not an answer".to_owned())
        };
        let answer = timeout(ANSWER_WAIT, answer).await;
        match answer.unwrap_or_else(|_| Err("no answer in time".to_owned())) {
            Ok(answer) => self.obey(&answer, asked),
            Err(reason) => {
                tracing::warn!(
                    event = "must_stop_not_answered",
                    reason,
                    calls = asked.len()
                );
            }
        }
    }

    /// Does what the server says, for the calls it was asked about and no others. It counts for every ticket signed before
    /// this answer, also for one that this relay has not seen yet; for a file it counts for the choice it was asked about.
    fn obey(&self, answer: &MustStop, asked: &[(String, Asked)]) {
        let asked: HashMap<&str, Asked> = asked
            .iter()
            .map(|(id, asked)| (id.as_str(), *asked))
            .collect();
        for Without { call, right } in &answer.without {
            match asked.get(call.as_str()) {
                Some(asked) if right == FILE => self.take_file(call, asked.file_v),
                Some(asked) => self.take_right(call, Until::now(asked.n), right),
                None => {}
            }
        }
        for call in &answer.stop {
            if let Some(asked) = asked.get(call.as_str()) {
                self.stop(call, Until::now(asked.n));
            }
        }
    }
}

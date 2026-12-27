//! A company that only pretends, for the free tests of `real_more.rs`: the same as in `real_answers.rs`.
#![allow(dead_code, reason = "each test uses its own part")]

use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use axum::http::HeaderMap;
use axum::response::{IntoResponse, Response};
use serde_json::{Value, json};
use tokio::time::sleep;

use crate::checks::listen;
use crate::real::{A_FIFTH, Gate};

pub struct Folder(PathBuf);

impl Folder {
    pub fn new(name: &str) -> Folder {
        let folder = std::env::temp_dir().join(format!("madad-real-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&folder);
        std::fs::create_dir_all(&folder).expect("a folder");
        Folder(folder)
    }

    pub fn answers(&self) -> PathBuf {
        self.0.join("answers.jsonl")
    }

    pub fn text(&self) -> String {
        std::fs::read_to_string(self.answers()).expect("the answers")
    }
}

impl Drop for Folder {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}

/// Not a real one.
const A_KEY: &str = "pretend-MARKKEY";

type Says = dyn Fn(usize, &Value) -> Response + Send + Sync;

/// It pretends to be the company.
pub struct Company {
    pub base: String,
    pub asked: Arc<Mutex<Vec<(HeaderMap, Value)>>>,
}

impl Company {
    /// `says`: the answer to the question with this number, from 0.
    pub async fn new(takes: Duration, says: impl Fn(usize, &Value) -> Response + Send + Sync + 'static) -> Company {
        Company::slow(move |_| takes, says).await
    }

    /// `takes`: how long the answer to a question takes.
    pub async fn slow(takes: impl Fn(&Value) -> Duration + Send + Sync + 'static, says: impl Fn(usize, &Value) -> Response + Send + Sync + 'static) -> Company {
        let asked: Arc<Mutex<Vec<(HeaderMap, Value)>>> = Arc::default();
        let (all, says, takes): (_, Arc<Says>, _) = (asked.clone(), Arc::new(says), Arc::new(takes));
        let answer = move |headers: HeaderMap, body: String| {
            let (all, says, takes) = (all.clone(), says.clone(), takes.clone());
            async move {
                let body: Value = serde_json::from_str(&body).expect("JSON");
                let n = {
                    let mut all = all.lock().unwrap();
                    all.push((headers, body.clone()));
                    all.len() - 1
                };
                sleep(takes(&body)).await;
                says(n, &body)
            }
        };
        Company { base: listen(axum::Router::new().route("/v1/messages", axum::routing::post(answer))).await, asked }
    }

    pub fn times(&self) -> usize {
        self.asked.lock().unwrap().len()
    }

    pub fn gate(&self, folder: &Folder, most: u64) -> Arc<Gate> {
        Gate::open(&self.base, A_KEY, &folder.answers(), most, A_FIFTH).expect("the gate")
    }
}

/// 1,000 tokens read and 100 written: 150 millionths of a dollar for Haiku.
pub fn says(text: &str) -> Response {
    json!({"type": "message", "content": [{"type": "text", "text": text}], "stop_reason": "end_turn", "usage": {"input_tokens": 1_000, "output_tokens": 100}}).to_string().into_response()
}

//! What the tests share: a pretend company that answers in the form the real one has, and a day. All pages, names and
//! numbers are invented.
#![allow(dead_code)]

use std::collections::VecDeque;
use std::sync::Mutex;
use std::time::Duration;

use madad_lookup::{Date, Door, NoConnection, Outcome, Reply, Search, Settings, look_up};
use serde_json::{Value as J, json};

pub fn today() -> Date {
    Date::new(2026, 12, 25).expect("a day")
}

pub fn search(question: &str, home: &str) -> Search {
    Search::from_question(question, None, home, today()).unwrap_or_else(|why| panic!("no search ({}) for: {question}", why.word()))
}

/// A page the search found and the model quotes.
#[derive(Clone, Copy)]
pub struct Page {
    pub url: &'static str,
    pub title: &'static str,
    pub cited: &'static str,
}

/// The company's answer: the search, what it found, and one sentence that quotes these pages.
pub fn answer(said: &str, pages: &[Page]) -> J {
    aged(said, pages, "December 25, 2026")
}

pub fn aged(said: &str, pages: &[Page], age: &str) -> J {
    let results: Vec<J> = pages
        .iter()
        .map(|p| json!({"type": "web_search_result", "url": p.url, "title": p.title, "page_age": age, "encrypted_content": "Eo8B…"}))
        .collect();
    let citations: Vec<J> = pages
        .iter()
        .map(|p| json!({"type": "web_search_result_location", "url": p.url, "title": p.title, "encrypted_index": "Eo8B…", "cited_text": p.cited}))
        .collect();
    whole(json!(results), json!([{"type": "text", "text": said, "citations": citations}]), "end_turn")
}

/// An answer around what the search tool gave and the text after it.
pub fn whole(found: J, text: J, stop: &str) -> J {
    let mut content = vec![
        json!({"type": "server_tool_use", "id": "srvtoolu_1", "name": "web_search", "input": {"query": "…"}}),
        json!({"type": "web_search_tool_result", "tool_use_id": "srvtoolu_1", "content": found}),
    ];
    content.extend(text.as_array().cloned().unwrap_or_default());
    json!({
        "id": "msg_1", "type": "message", "role": "assistant", "model": "claude-opus-5-5", "content": content,
        "stop_reason": stop, "stop_sequence": null,
        "usage": {"input_tokens": 6039, "cache_creation_input_tokens": 0, "cache_read_input_tokens": 0, "output_tokens": 93,
            "server_tool_use": {"web_search_requests": 1}}
    })
}

pub fn failed(word: &str) -> J {
    whole(json!({"type": "web_search_tool_result_error", "error_code": word}), json!([{"type": "text", "text": "I could not search."}]), "end_turn")
}

type Answer = (Duration, Result<Reply, NoConnection>);

/// Gives the prepared answers one after the other, each after its time, and keeps what it was asked.
#[derive(Default)]
pub struct Pretend {
    answers: Mutex<VecDeque<Answer>>,
    asked: Mutex<Vec<String>>,
}

impl Pretend {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn then(self, after_ms: u64, body: &J) -> Self {
        self.status(after_ms, 200, body.to_string().as_bytes())
    }

    pub fn status(self, after_ms: u64, status: u16, body: &[u8]) -> Self {
        self.answers.lock().unwrap().push_back((Duration::from_millis(after_ms), Ok(Reply { status, body: body.to_vec() })));
        self
    }

    pub fn broken(self, after_ms: u64) -> Self {
        self.answers.lock().unwrap().push_back((Duration::from_millis(after_ms), Err(NoConnection)));
        self
    }

    /// Every request, as it would go out.
    pub fn asked(&self) -> Vec<String> {
        self.asked.lock().unwrap().clone()
    }
}

impl Door for Pretend {
    async fn ask(&self, body: String) -> Result<Reply, NoConnection> {
        self.asked.lock().unwrap().push(body);
        // With no answer left it says "nothing found".
        let next = self.answers.lock().unwrap().pop_front();
        let (after, reply) = next.unwrap_or_else(|| {
            (Duration::ZERO, Ok(Reply { status: 200, body: whole(json!([]), json!([{"type": "text", "text": "NOT FOUND"}]), "end_turn").to_string().into_bytes() }))
        });
        tokio::time::sleep(after).await;
        reply
    }
}

/// Asks [question] of a company that gives this one answer to every try.
pub async fn ask(question: &str, home: &str, body: &J) -> Outcome {
    let door = Pretend::new().then(0, body).then(0, body);
    look_up(&door, &search(question, home), &Settings::default()).await
}

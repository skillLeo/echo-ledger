//! The company's answer in pieces, as it comes for a question that asks for a stream.
#![allow(dead_code, reason = "not every test needs all of it")]

use axum::response::{IntoResponse, Response};
use serde_json::{Value, json};

/// The events of one whole answer (`message`: the same answer as one JSON): what was read, that it thinks, its text in two pieces, and the counts.
pub fn events(message: &Value) -> Vec<Value> {
    let text: String = message["content"].as_array().into_iter().flatten().filter_map(|block| block["text"].as_str()).collect();
    let half = text.char_indices().nth(text.chars().count() / 2).map_or(0, |(at, _)| at);
    let mut start = message.clone();
    (start["content"], start["stop_reason"], start["usage"]["output_tokens"]) = (json!([]), Value::Null, json!(1));
    let mut events = vec![json!({"type": "message_start", "message": start}), json!({"type": "ping"})];
    events.push(json!({"type": "content_block_start", "index": 0, "content_block": {"type": "thinking", "thinking": "", "signature": ""}}));
    events.push(json!({"type": "content_block_delta", "index": 0, "delta": {"type": "thinking_delta", "thinking": "", "estimated_tokens": 30}}));
    events.push(json!({"type": "content_block_stop", "index": 0}));
    events.push(json!({"type": "content_block_start", "index": 1, "content_block": {"type": "text", "text": ""}}));
    events.extend([&text[..half], &text[half..]].map(|text| json!({"type": "content_block_delta", "index": 1, "delta": {"type": "text_delta", "text": text}})));
    events.push(json!({"type": "content_block_stop", "index": 1}));
    events.push(json!({"type": "message_delta", "delta": {"stop_reason": message["stop_reason"], "stop_sequence": null}, "usage": {"output_tokens": message["usage"]["output_tokens"]}}));
    events.push(json!({"type": "message_stop"}));
    events
}

/// As they stand on the wire.
pub fn written(events: &[Value]) -> String {
    events.iter().map(|event| format!("event: {}\ndata: {event}\n\n", event["type"].as_str().expect("its type"))).collect()
}

pub fn answer(message: &Value) -> Response {
    ([("content-type", "text/event-stream; charset=utf-8")], written(&events(message))).into_response()
}

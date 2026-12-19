//! The relay speed gate (plan V23-06, P0): on mocked models with a fixed latency (RELAY_PROVIDERS=mock), the relay's
//! own share of the wait (from the other side's final turn to the first word sent to the app, less the model's time to
//! its first word) stays at 40 ms or less for 95 of 100 answers, over 200 answers, in CI.

mod common;

use std::time::{Duration, Instant};

use assist_relay::config::{MockLatency, RelayConfig};
use common::*;

const RUNS: usize = 200;
const P95_LIMIT_MS: f64 = 40.0;

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_relay_s_own_overhead_stays_under_40_ms_at_p95() {
    let mut config = RelayConfig::built_in();
    for spec in config.models.values_mut() {
        spec.mock = MockLatency { first_token_ms: 20, token_ms: 1 };
    }
    // Only answers: no background calls or warm-ups beside them.
    config.background.facts_every_finals = u32::MAX;
    config.background.summary_every_secs = u64::MAX / 4;
    // Questions that differ by one word are not taken as the same question asked again.
    config.speculative.repeat_window_ms = 0;
    let h = harness(config);
    let mut s = h.connect(claims("s-speed-gate"));
    assert_eq!(s.next().await["type"], "ready");
    let mut overheads = Vec::with_capacity(RUNS);
    let mut walls = Vec::with_capacity(RUNS);
    for run in 0..RUNS {
        let question = format!("What would you do about item {run} on the list?");
        let sent = Instant::now();
        s.send(final_turn(&format!("o-{run}"), "other", &question)).await;
        let mut first_token = None;
        let end = loop {
            let message = s.next_within(Duration::from_secs(10)).await.expect("an answer");
            if message["type"] == "token" && first_token.is_none() {
                first_token = Some(sent.elapsed());
            }
            if message["type"] == "suggestion_end" || message["type"] == "error" {
                break message;
            }
        };
        assert_eq!(end["type"], "suggestion_end", "{end}");
        overheads.push(end["latency"]["relay_overhead_ms"].as_f64().expect("measured"));
        walls.push(first_token.expect("a first word").as_secs_f64() * 1000.0);
    }
    let p95 = |values: &mut Vec<f64>| {
        values.sort_by(f64::total_cmp);
        values[(values.len() * 95).div_ceil(100) - 1]
    };
    let relay_p95 = p95(&mut overheads);
    let wall_p95 = p95(&mut walls);
    println!("relay overhead p95 {relay_p95:.1} ms, first word on the card p95 {wall_p95:.1} ms (model first token 20 ms)");
    assert!(relay_p95 <= P95_LIMIT_MS, "relay overhead p95 {relay_p95:.1} ms over {RUNS} answers");
    // The same measured from outside the relay: the model's fixed 20 ms plus the relay's share.
    assert!(wall_p95 <= 20.0 + P95_LIMIT_MS + 20.0, "first word p95 {wall_p95:.1} ms");
}

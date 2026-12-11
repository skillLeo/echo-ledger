//! One live speech stream per recording: the pure plan that decides when the provider session opens, lingers, backs
//! off and ends. Captions and Live Assist subscribe to it; toggling never opens a new session.

use std::time::{Duration, Instant};

use desktop_lib::stt::one_stream::{
    BACKOFF, CONNECTING, Ended, Feature, LINGER, RECONNECTING, STARTS_PER_WINDOW, START_WINDOW, Shown, Step, StreamPlan, UNAVAILABLE, classify, message,
};

fn secs(s: u64) -> Duration {
    Duration::from_secs(s)
}

/// Runs the plan's timers up to `until`, one second at a time (the app's ticker), and returns every step taken.
fn run_until(plan: &mut StreamPlan, from: Instant, until: Instant) -> Vec<Step> {
    let mut steps = Vec::new();
    let mut now = from;
    while now <= until {
        steps.extend(plan.tick(now));
        now += secs(1);
    }
    steps
}

#[test]
fn thirty_caption_toggles_in_one_minute_open_at_most_one_session() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    let mut opens = 0;
    for i in 0..30u64 {
        let now = t0 + secs(2 * i);
        let steps = if i % 2 == 0 { plan.want(Feature::Captions, now) } else { plan.release(Feature::Captions, now) };
        opens += steps.iter().filter(|s| **s == Step::Open).count();
        if i == 0 {
            plan.started(now + Duration::from_millis(300));
        }
        opens += run_until(&mut plan, now, now + secs(1)).iter().filter(|s| **s == Step::Open).count();
    }
    assert_eq!(opens, 1, "every toggle after the first reuses the one session");
    assert_eq!(plan.opened_total(), 1);
}

#[test]
fn toggling_off_gates_the_audio_and_toggling_on_again_lets_it_through() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Captions, t0), vec![Step::Open]);
    plan.started(t0);
    assert_eq!(plan.release(Feature::Captions, t0 + secs(3)), vec![Step::Audio(false)]);
    assert_eq!(plan.want(Feature::Captions, t0 + secs(5)), vec![Step::Audio(true)]);
}

#[test]
fn with_no_feature_left_the_session_ends_after_the_linger_and_not_before() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    plan.release(Feature::Captions, t0 + secs(1));
    assert!(run_until(&mut plan, t0 + secs(1), t0 + secs(1) + LINGER - secs(1)).is_empty());
    assert_eq!(plan.tick(t0 + secs(1) + LINGER), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Off);
    // Wanted again later: a new session, the only way to get one.
    assert_eq!(plan.want(Feature::Captions, t0 + secs(2) + LINGER), vec![Step::Open]);
}

#[test]
fn live_assist_keeps_the_stream_when_captions_go_off() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    assert!(plan.want(Feature::Assist, t0 + secs(1)).is_empty(), "Live Assist joins the session that runs");
    assert!(plan.release(Feature::Captions, t0 + secs(2)).is_empty(), "the audio keeps going to Live Assist");
    assert!(run_until(&mut plan, t0 + secs(2), t0 + secs(5) + LINGER).is_empty(), "never ended while Live Assist needs it");
    assert_eq!(plan.shown(Feature::Captions), Shown::Off);
    assert_eq!(plan.shown(Feature::Assist), Shown::Live);
    assert_eq!(plan.release(Feature::Assist, t0 + secs(100)), vec![Step::Audio(false)]);
}

#[test]
fn the_end_of_the_recording_terminates_at_once_and_forgets_every_feature() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.want(Feature::Assist, t0);
    plan.started(t0);
    assert_eq!(plan.stop(), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Off);
    assert!(plan.tick(t0 + secs(5)).is_empty());
    // A lingering session ends with the recording too, not a minute later.
    let mut lingering = StreamPlan::default();
    lingering.want(Feature::Captions, t0);
    lingering.started(t0);
    lingering.release(Feature::Captions, t0);
    assert_eq!(lingering.stop(), vec![Step::Terminate]);
    // Nothing open: nothing to end.
    assert!(StreamPlan::default().stop().is_empty());
}

#[test]
fn too_many_sessions_backs_off_5_15_30_60_seconds_then_stops() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    let mut now = t0;
    let mut waits = Vec::new();
    for _ in 0..BACKOFF.len() {
        assert_eq!(plan.ended(Ended::TooManySessions, now), vec![Step::Terminate]);
        let failed_at = now;
        // Nothing opens before the wait is over.
        loop {
            now += secs(1);
            let steps = plan.tick(now);
            if steps.contains(&Step::Open) {
                break;
            }
            assert!(now - failed_at <= secs(61), "never reopened");
        }
        waits.push((now - failed_at).as_secs());
    }
    assert_eq!(waits, [5, 15, 30, 60]);
    assert_eq!(BACKOFF.map(|b| b.as_secs()), [5, 15, 30, 60]);
    // The fifth refusal: no more tries.
    assert_eq!(plan.ended(Ended::TooManySessions, now), vec![Step::Terminate]);
    assert!(run_until(&mut plan, now, now + secs(600)).is_empty());
    assert_eq!(plan.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(plan.opened_total(), 1 + BACKOFF.len() as u32);
}

#[test]
fn any_other_refusal_is_never_retried() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    assert_eq!(plan.ended(Ended::Refused, t0 + secs(1)), vec![Step::Terminate]);
    assert!(run_until(&mut plan, t0, t0 + secs(300)).is_empty());
    assert_eq!(plan.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(plan.opened_total(), 1);
}

#[test]
fn a_dropped_connection_says_reconnecting_then_comes_back() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    assert_eq!(plan.shown(Feature::Captions), Shown::Connecting);
    plan.started(t0 + secs(1));
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
    // 20 s offline: the first retry fails too.
    plan.ended(Ended::Dropped, t0 + secs(10));
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
    let steps = run_until(&mut plan, t0 + secs(10), t0 + secs(15));
    assert_eq!(steps, vec![Step::Open]);
    plan.ended(Ended::Dropped, t0 + secs(16));
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
    // Back online: the next retry opens and captions continue.
    let steps = run_until(&mut plan, t0 + secs(16), t0 + secs(31));
    assert_eq!(steps, vec![Step::Open]);
    plan.started(t0 + secs(32));
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
}

#[test]
fn after_three_failures_the_person_hears_captions_are_unavailable() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    let mut now = t0;
    for failures in 1..=3 {
        plan.ended(Ended::Dropped, now);
        let expected = if failures < 3 { Shown::Reconnecting } else { Shown::Unavailable };
        assert_eq!(plan.shown(Feature::Captions), expected, "after {failures} failures");
        while !plan.tick(now).contains(&Step::Open) {
            now += secs(1);
        }
    }
}

#[test]
fn hammering_retry_or_the_captions_button_never_storms_the_provider() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.ended(Ended::Refused, t0);
    let mut opens = 1;
    for i in 0..120u64 {
        let now = t0 + Duration::from_millis(500 * i);
        let steps = match i % 3 {
            0 => plan.retry(now),
            1 => plan.release(Feature::Captions, now),
            _ => plan.want(Feature::Captions, now),
        };
        opens += steps.iter().filter(|s| **s == Step::Open).count();
        opens += plan.tick(now).iter().filter(|s| **s == Step::Open).count();
        if steps.contains(&Step::Open) {
            plan.ended(Ended::Refused, now);
        }
    }
    assert!(opens <= STARTS_PER_WINDOW, "{opens} sessions opened in one minute");
    assert!(START_WINDOW >= secs(60));
}

#[test]
fn retry_after_giving_up_tries_once_more() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.ended(Ended::Refused, t0);
    assert_eq!(plan.retry(t0 + secs(90)), vec![Step::Open]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Connecting);
}

#[test]
fn a_queued_start_waits_without_counting_as_a_failure() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.queued(t0, secs(20));
    assert_eq!(plan.shown(Feature::Captions), Shown::Connecting);
    assert!(run_until(&mut plan, t0, t0 + secs(19)).is_empty());
    assert_eq!(plan.tick(t0 + secs(20)), vec![Step::Open]);
}

#[test]
fn sleep_or_a_network_change_ends_the_session_and_reopens_it_when_still_wanted() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    assert_eq!(plan.interrupt(t0 + secs(100)), vec![Step::Terminate]);
    assert_eq!(plan.tick(t0 + secs(101)), vec![Step::Open]);
    // Lingering with nobody wanting it: ended, not reopened.
    let mut idle = StreamPlan::default();
    idle.want(Feature::Captions, t0);
    idle.started(t0);
    idle.release(Feature::Captions, t0);
    assert_eq!(idle.interrupt(t0 + secs(2)), vec![Step::Terminate]);
    assert!(run_until(&mut idle, t0 + secs(2), t0 + secs(200)).is_empty());
}

#[test]
fn a_language_change_restarts_once_and_never_while_nobody_listens() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    assert_eq!(plan.restart(t0 + secs(30)), vec![Step::Terminate, Step::Open]);
    plan.started(t0 + secs(31));
    // A third start within the minute waits for the window.
    let steps = plan.restart(t0 + secs(40));
    assert_eq!(steps, vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Connecting);
    assert_eq!(run_until(&mut plan, t0 + secs(40), t0 + secs(60)), vec![Step::Open]);
    // Lingering: the next want opens in the new language.
    plan.started(t0 + secs(61));
    plan.release(Feature::Captions, t0 + secs(62));
    assert_eq!(plan.restart(t0 + secs(63)), vec![Step::Terminate]);
    assert!(plan.tick(t0 + secs(64)).is_empty());
}

#[test]
fn stale_ends_are_ignored() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert!(plan.ended(Ended::TooManySessions, t0).is_empty(), "nothing runs");
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    plan.stop();
    assert!(plan.ended(Ended::Dropped, t0 + secs(1)).is_empty(), "the session we ended");
    assert!(plan.tick(t0 + secs(30)).is_empty());
}

#[test]
fn provider_closes_are_classified_by_their_reason_not_only_their_code() {
    let too_many = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    assert_eq!(classify(too_many), Ended::TooManySessions);
    assert_eq!(classify("Unauthorized Connection: Too many concurrent sessions"), Ended::TooManySessions);
    for refused in [
        "provider closed the session (1008): Unauthorized Connection: Invalid API key",
        "provider closed the session (1008): Unauthorized Connection: Insufficient funds",
        "provider closed the session (1008): Unauthorized Connection: API key is disabled",
        "provider closed the session (1008): See Error message for details",
        "provider closed the session (3007): Input duration violation: 10 ms. Expected between 20 and 1000 ms",
        "provider closed the session (3006): Invalid Message Type",
        "connect: HTTP error: 401 Unauthorized",
        "connect: HTTP error: 403 Forbidden",
    ] {
        assert_eq!(classify(refused), Ended::Refused, "{refused}");
    }
    for dropped in [
        "provider closed the session (3006): Session terminated due to inactivity: No messages received for 120 seconds",
        "provider closed the session (3005): Session Cancelled: An error occurred",
        "provider closed the session (3008): Session Expired: Maximum session duration exceeded",
        "provider closed the session (1011): Error authenticating connection",
        "provider closed the session (1008): Unauthorized Connection: Signature has expired",
        "websocket: IO error: connection reset by peer",
        "connect: IO error: Network is unreachable",
        "the provider ended the session",
    ] {
        assert_eq!(classify(dropped), Ended::Dropped, "{dropped}");
    }
}

#[test]
fn the_person_reads_calm_words_never_the_providers() {
    assert_eq!(message(Shown::Connecting), Some(CONNECTING));
    assert_eq!(message(Shown::Reconnecting), Some(RECONNECTING));
    assert_eq!(message(Shown::Unavailable), Some(UNAVAILABLE));
    assert_eq!(message(Shown::Live), None);
    assert_eq!(message(Shown::Off), None);
    assert_eq!(CONNECTING, "Connecting…");
    assert_eq!(RECONNECTING, "Captions paused · reconnecting");
    assert_eq!(UNAVAILABLE, "Captions aren't available right now. Your recording is safe.");
    for words in [CONNECTING, RECONNECTING, UNAVAILABLE] {
        for provider in ["AssemblyAI", "Unauthorized", "session", "1008", "concurrent"] {
            assert!(!words.contains(provider), "{words}");
        }
    }
}

#[test]
fn a_failed_open_waits_in_the_servers_queue_backs_off_or_says_the_servers_words() {
    use desktop_lib::error::AppError;
    use desktop_lib::stt::shared::{OpenFailure, open_failure};
    let server = |status: u16, code: &str, retry_after_secs: Option<u64>| AppError::Server { status, message: "server words".into(), code: Some(code.into()), retry_after_secs };
    assert_eq!(open_failure(&server(429, "streaming_busy", Some(20))), OpenFailure::Queued(secs(20)));
    assert_eq!(open_failure(&server(429, "streaming_busy", None)), OpenFailure::Queued(secs(15)));
    // The server's limit on asking (its throttle): reconnecting, with a back-off of at least its Retry-After.
    assert_eq!(open_failure(&server(429, "rate_limited", Some(20))), OpenFailure::Throttled(secs(20)));
    assert_eq!(open_failure(&server(429, "rate_limited", Some(600))), OpenFailure::Throttled(secs(60)), "never held back past a minute");
    assert_eq!(open_failure(&AppError::Network("offline".into())), OpenFailure::Dropped);
    assert_eq!(open_failure(&server(502, "provider_error", None)), OpenFailure::Dropped);
    assert_eq!(open_failure(&AppError::msg(desktop_lib::stt::CAPTIONS_UNAVAILABLE)), OpenFailure::Dropped);
    assert_eq!(open_failure(&server(403, "budget_exceeded", None)), OpenFailure::Note(Some(desktop_lib::stt::BUDGET_REACHED.into())));
    assert_eq!(open_failure(&server(409, "session_not_recording", None)), OpenFailure::Note(Some(desktop_lib::stt::CAPTIONS_TOO_LONG.into())));
    assert_eq!(
        open_failure(&server(503, "provider_not_configured", None)),
        OpenFailure::Note(Some("server words".into())),
        "the server's plain sentence for an engine that is not set up, never retried"
    );
    assert_eq!(open_failure(&AppError::msg("Live captions are turned off in admin Settings.")), OpenFailure::Note(Some("Live captions are turned off in admin Settings.".into())));
    assert_eq!(open_failure(&AppError::NotPaired), OpenFailure::Note(None));
}

#[test]
fn the_servers_throttle_reads_as_reconnecting_with_a_back_off_of_at_least_its_retry_after() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    assert_eq!(plan.throttled(t0, secs(20)), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting, "never an error");
    assert!(run_until(&mut plan, t0, t0 + secs(19)).is_empty(), "not before Retry-After");
    assert_eq!(plan.tick(t0 + secs(20)), vec![Step::Open]);
    // A short Retry-After never brings the next try before the back-off.
    plan.throttled(t0 + secs(21), secs(1));
    assert!(run_until(&mut plan, t0 + secs(21), t0 + secs(21) + BACKOFF[1] - secs(1)).is_empty());
    assert_eq!(plan.tick(t0 + secs(21) + BACKOFF[1]), vec![Step::Open]);
}

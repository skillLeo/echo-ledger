//! One live speech stream per recording: the pure plan that decides when the provider session opens, lingers, backs
//! off and ends. Captions and Live Assist subscribe to it; toggling never opens a new session.

use std::time::{Duration, Instant};

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, mpsc};
use std::thread;

use desktop_lib::stt::one_stream::{
    BACKOFF, CAPACITY_WAITS, CONNECTING, FALLBACK_AFTER, FALLS_BACK_AFTER, FALLBACK_WITHIN, DICTATION_BUSY, DICTATION_DROPPED, DICTATION_UNAVAILABLE, Ended, Feature, LINGER, OPEN_TIMEOUT, RECONNECTING, STARTS_PER_WINDOW, START_WINDOW,
    Phase, RECONNECTS_PER_WINDOW, Reads, RECONNECT_WINDOW, STARTING, SetStarts, Shown, Step, StreamPlan, UNAVAILABLE, UNAVAILABLE_AFTER, classify, message, plain_end, refusal_kind,
};
use desktop_lib::stt::practice_mic::PracticeRelay;
use desktop_lib::stt::shared::{Carrier, PRACTICE_PARK_MAX, PRACTICE_URDU_LANGUAGE, PracticeHold, PracticeMic, Resume, SharedStream};

/// The provider of a run: AssemblyAI, the one whose refusals the server counts.
const AAI: Option<&str> = Some("assemblyai");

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
fn a_busy_provider_at_the_start_says_starting_and_never_gives_up() {
    // CA-A9: launch-day traffic meets the provider's limit on new sessions (1008, "Too many concurrent sessions"). That
    // is never a failure: until the stream has started once the windows say "Starting…" (never Reconnecting or Failed)
    // and it tries again, sooner at first, then every 15 s, for as long as it is wanted.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Assist, t0);
    plan.want(Feature::Captions, t0);
    let mut now = t0;
    let mut tries = vec![0];
    for _ in 0..40 {
        assert_eq!(plan.ended(Ended::TooManySessions, now), vec![Step::Terminate]);
        assert_ne!(plan.phase(), Phase::GaveUp, "never given up at {:?}", now - t0);
        for feature in [Feature::Captions, Feature::Assist] {
            assert_eq!(plan.shown(feature), Shown::Starting, "{:?} at {:?}", feature, now - t0);
        }
        loop {
            now += secs(1);
            if plan.tick(now).contains(&Step::Open) {
                break;
            }
            assert!(now - t0 <= secs(1_200), "never reopened");
        }
        assert_eq!(plan.shown(Feature::Captions), Shown::Starting, "while it opens again too");
        tries.push((now - t0).as_secs());
    }
    assert_eq!(tries[..8], [0, 2, 6, 14, 29, 44, 59, 74], "sooner at first, then every 15 s");
    assert_eq!(*tries.last().unwrap(), 14 + 15 * 37, "ten minutes on, still trying every 15 s");
    assert_eq!(CAPACITY_WAITS.map(|w| w.as_secs()), [2, 4, 8, 15]);
    assert_eq!(message(Shown::Starting), Some(STARTING));
    assert_eq!(STARTING, "Starting…");
    // It starts: live, and its next busy spell counts afresh.
    plan.started(now + secs(1));
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
    assert!(!plan.fallback(now + secs(2)));
}

#[test]
fn a_channel_always_let_in_beside_one_always_refused_as_busy_still_gets_to_soniox() {
    // Two channels, the microphone's stream let in every time and the other side's refused as busy every time: one
    // stream's start never clears the busy count, so the third refusal's retry asks for Soniox instead of both streams
    // being replaced every 5 s for ever.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Captions, t0), vec![Step::Open]);
    let mut now = t0;
    let mut asked = vec![plan.fallback(now)];
    for _ in 0..FALLBACK_AFTER {
        plan.started_some(now + secs(1));
        assert_eq!(plan.shown(Feature::Captions), Shown::Live, "one stream started is live");
        plan.ended(Ended::TooManySessions, now + secs(2));
        now = plan.due().expect("a wait");
        assert_eq!(plan.tick(now), vec![Step::Open]);
        asked.push(plan.fallback(now));
    }
    assert_eq!(asked, [false, false, false, true], "the start, two retries, then Soniox");
    // Its first stream on Soniox starts: still asking for it until the other one has started too.
    plan.started_some(now + secs(1));
    assert!(plan.fallback(now + secs(1)));
    plan.started(now + secs(2));
    assert!(!plan.fallback(now + secs(2)), "every stream of the set started: the count starts again");
    // A set that starts whole before each refusal: each start clears the count, as before.
    let mut whole = StreamPlan::default();
    whole.want(Feature::Captions, t0);
    let mut at = t0;
    for _ in 0..FALLBACK_AFTER + 1 {
        whole.started(at + secs(1));
        whole.ended(Ended::TooManySessions, at + secs(2));
        at = whole.due().expect("a wait");
        assert_eq!(whole.tick(at), vec![Step::Open]);
        assert!(!whole.fallback(at));
    }
}

#[test]
fn a_channel_always_let_in_beside_one_always_dropped_before_it_starts_ends_in_captions_aren_t_available() {
    // Two channels, the microphone's stream let in every time and the other side's dropped every time before it starts:
    // one stream's start never clears the failures in a row, so the waits grow and the window says captions aren't
    // available, instead of both streams being replaced every 5 s for ever.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    let mut now = t0;
    let (mut shown, mut waits) = (Vec::new(), Vec::new());
    loop {
        plan.started_some(now + secs(1));
        assert_eq!(plan.shown(Feature::Captions), Shown::Live, "one stream started is live");
        plan.ended(Ended::Dropped, now + secs(2));
        shown.push(plan.shown(Feature::Captions));
        let Some(until) = plan.due() else { break };
        waits.push(until.saturating_duration_since(now + secs(2)));
        now = until;
        assert_eq!(plan.tick(now), vec![Step::Open]);
    }
    assert_eq!(waits, BACKOFF, "the waits grow, never 5 s again and again");
    assert_eq!(shown, [Shown::Reconnecting, Shown::Reconnecting, Shown::Unavailable, Shown::Unavailable, Shown::Unavailable]);
    assert_eq!(UNAVAILABLE_AFTER, 3);
    assert_eq!(plan.phase(), Phase::GaveUp);
    // A set that starts whole before each drop: each start clears the failures, as before (reconnecting, never
    // unavailable); a fourth reconnect within RECONNECT_WINDOW waits for the window (5, 5, 5 s, then held back).
    let mut whole = StreamPlan::default();
    whole.want(Feature::Captions, t0);
    let mut at = t0;
    for i in 0..UNAVAILABLE_AFTER as usize + 2 {
        whole.started(at + secs(1));
        whole.ended(Ended::Dropped, at + secs(2));
        assert_eq!(whole.shown(Feature::Captions), Shown::Reconnecting);
        let until = whole.due().expect("a wait");
        let wait = until.saturating_duration_since(at + secs(2));
        if i < RECONNECTS_PER_WINDOW {
            assert_eq!(wait, BACKOFF[0]);
        } else if i == RECONNECTS_PER_WINDOW {
            assert!(wait > secs(250), "{wait:?}");
        }
        at = until;
        assert_eq!(whole.tick(at), vec![Step::Open]);
    }
    // Every stream of a set started after drops: the count starts again.
    let mut again = StreamPlan::default();
    again.want(Feature::Captions, t0);
    let mut at = t0;
    for _ in 0..2 {
        again.started_some(at + secs(1));
        again.ended(Ended::Dropped, at + secs(2));
        at = again.due().expect("a wait");
        again.tick(at);
    }
    again.started_some(at + secs(1));
    again.started(at + secs(2));
    again.ended(Ended::Dropped, at + secs(3));
    assert_eq!(again.due().map(|until| until.saturating_duration_since(at + secs(3))), Some(BACKOFF[0]), "a first failure again");
}

#[test]
fn a_set_of_streams_has_started_once_each_of_them_has() {
    let two = SetStarts::new(2);
    assert!(!two.one_started(), "the first of two");
    assert!(two.one_started(), "the second");
    assert!(SetStarts::new(1).one_started(), "a set of one");
}

#[test]
fn a_refusal_and_its_two_retries_then_ask_for_soniox_within_two_minutes_of_that_start() {
    // CA-A9: AssemblyAI refused a start as busy, then its two retries with their waits (each a new token): the next
    // start's token asks for Soniox (`fallback: "soniox"`), which the server honours within 2 minutes of that start.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Captions, t0), vec![Step::Open]);
    let mut now = t0;
    let mut asked = vec![plan.fallback(now)];
    let mut starts = Vec::new();
    for _ in 0..4 {
        starts.push(now);
        plan.ended(Ended::TooManySessions, now + secs(1));
        loop {
            now += secs(1);
            if plan.tick(now).contains(&Step::Open) {
                break;
            }
        }
        asked.push(plan.fallback(now));
    }
    assert_eq!(asked, [false, false, false, true, true], "the start, two retries, then Soniox");
    assert_eq!(FALLBACK_AFTER, 3);
    assert_eq!(FALLBACK_WITHIN, secs(120));
    // Only within 2 minutes of the start that was refused: a hint the server would ignore is never sent.
    let refused = starts[3];
    assert!(plan.fallback(refused + FALLBACK_WITHIN));
    assert!(!plan.fallback(refused + FALLBACK_WITHIN + secs(1)));
    // Live on Soniox: the count starts again.
    plan.started(now + secs(1));
    assert!(!plan.fallback(now + secs(2)));
    // The server's queue or its throttle holds a start back: never a refusal of the provider's, never toward Soniox.
    let mut held = StreamPlan::default();
    held.want(Feature::Captions, t0);
    for i in 0..5u64 {
        let at = t0 + secs(30 * i);
        held.queued(at, secs(5));
        assert_eq!(held.tick(at + secs(5)), vec![Step::Open]);
        assert!(!held.fallback(at + secs(5)));
    }
    // Every other end of a run (a dropped connection, a refusal for good) never asks for it either.
    let mut dropped = StreamPlan::default();
    dropped.want(Feature::Captions, t0);
    let mut at = t0;
    for _ in 0..FALLBACK_AFTER {
        dropped.ended(Ended::TooManySessions, at);
        at = dropped.due().expect("a wait");
        assert_eq!(dropped.tick(at), vec![Step::Open]);
    }
    assert!(dropped.fallback(at), "three busy refusals in a row ask for Soniox");
    dropped.ended(Ended::Dropped, at + secs(1));
    at = dropped.due().expect("a wait");
    assert_eq!(dropped.tick(at), vec![Step::Open]);
    assert!(!dropped.fallback(at), "a dropped connection in between starts the count again");
    let mut refused = StreamPlan::default();
    refused.want(Feature::Captions, t0);
    for _ in 0..FALLBACK_AFTER {
        refused.ended(Ended::TooManySessions, t0);
        let wait = refused.due().expect("a wait");
        refused.tick(wait);
    }
    refused.ended(Ended::Refused, t0 + secs(20));
    refused.retry(t0 + secs(30));
    assert!(!refused.fallback(t0 + secs(30)), "after a refusal for good, a Retry starts the count again");
}

#[test]
fn an_engine_that_refuses_is_left_at_once_when_the_server_has_another_one() {
    // The token was good, the engine refused the socket: no wait of 2, 4 and 8 s, the next token is asked for in the
    // same moment and names the engine that refused.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Captions, t0), vec![Step::Open]);
    plan.other_engine(Some(true));
    assert_eq!(plan.refused_by(), None);
    assert_eq!(plan.ended_on(Ended::TooManySessions, AAI, t0 + secs(1)), vec![Step::Terminate, Step::Open]);
    assert_eq!(plan.refused_by(), Some("assemblyai"));
    assert_eq!(plan.shown(Feature::Captions), Shown::Starting);
    // The next token came, from an engine nobody can take over from: it waits as always, and names nobody.
    plan.other_engine(None);
    assert_eq!(plan.refused_by(), None);
    assert_eq!(plan.ended_on(Ended::TooManySessions, Some("soniox"), t0 + secs(2)), vec![Step::Terminate]);
    assert!(matches!(plan.phase(), Phase::Waiting { until } if until > t0 + secs(2)));
    assert_eq!(plan.refused_by(), None);
}

#[test]
fn a_server_without_another_engine_right_now_hears_once_who_refused() {
    // It would send the app to the same full engine again and again, for it only counts what it knows of.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.other_engine(Some(false));
    assert_eq!(plan.ended_on(Ended::TooManySessions, Some("soniox"), t0 + secs(1)), vec![Step::Terminate], "nobody to go to at once");
    assert_eq!(plan.refused_by(), Some("soniox"));
    assert!(plan.waits_for_room());
    plan.tick(t0 + secs(30));
    // It was told: asked again and again, naming it each time would keep that engine out for ever.
    plan.no_room(t0 + secs(31), secs(5));
    assert_eq!(plan.refused_by(), None);
    assert!(plan.waits_for_room(), "still nobody has room");
    plan.tick(t0 + secs(40));
    plan.started(t0 + secs(41));
    assert!(!plan.waits_for_room());
}

#[test]
fn an_engine_that_refused_is_named_again_when_the_first_question_found_no_network() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.other_engine(Some(true));
    assert_eq!(plan.ended_on(Ended::TooManySessions, AAI, t0 + secs(1)), vec![Step::Terminate, Step::Open]);
    // Nobody answered the question that named it.
    assert_eq!(plan.ended(Ended::Dropped, t0 + secs(2)), vec![Step::Terminate]);
    assert_eq!(plan.refused_by(), Some("assemblyai"));
    // A token came: it was heard.
    plan.tick(t0 + secs(30));
    plan.other_engine(Some(true));
    assert_eq!(plan.refused_by(), None);
}

#[test]
fn a_dictation_s_box_hears_of_its_start_before_its_stream_runs_and_says_from_the_first_moment_that_it_waits() {
    // Its stream says by itself that no engine has room, or that one hears now: the start's own line, said after that,
    // took it away again, and the box said "Listening" while nobody heard.
    let stt = include_str!("../src/stt/mod.rs").replace("\r\n", "\n");
    let start = stt.split("    pub async fn start(\n").nth(1).unwrap().split("\n    }\n").next().unwrap();
    let at = |what: &str| start.find(what).unwrap_or_else(|| panic!("{what} is not in {start}"));
    assert!(at("let line = waits.then(|| one_stream::DICTATION_WAITS.to_string());") < at("CaptionEvent::Status { live: !waits,"));
    assert!(at("CaptionEvent::Status { live: !waits,") < at("spec.open_first(granted,"));
    assert_eq!(start.matches("CaptionEvent::").count(), 1, "nothing after it");
}

#[test]
fn captions_that_were_live_go_to_the_other_engine_at_once_too_and_say_reconnecting() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.other_engine(Some(true));
    plan.started(t0 + secs(1));
    // Its next stream (a longer call, a new language) is refused.
    assert_eq!(plan.ended_on(Ended::TooManySessions, AAI, t0 + secs(900)), vec![Step::Terminate, Step::Open]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
}

#[test]
fn two_engines_that_both_refuse_never_make_the_app_jump_between_them() {
    // A server that always promises another engine, and engines that always refuse: two changes a minute, no more.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    let (mut now, mut opens) = (t0, 0);
    while now < t0 + secs(60) {
        plan.other_engine(Some(true));
        let steps = if plan.running() { plan.ended_on(Ended::TooManySessions, AAI, now) } else { plan.tick(now) };
        opens += steps.iter().filter(|step| **step == Step::Open).count();
        now += Duration::from_millis(100);
    }
    assert!((3..=8).contains(&opens), "{opens} starts in a minute");
}

#[test]
fn a_lost_connection_or_a_refused_key_is_no_full_engine() {
    for how in [Ended::Dropped, Ended::Refused] {
        let t0 = Instant::now();
        let mut plan = StreamPlan::default();
        plan.want(Feature::Captions, t0);
        plan.other_engine(Some(true));
        assert_eq!(plan.ended_on(how, AAI, t0 + secs(1)), vec![Step::Terminate], "{how:?}");
        assert_eq!(plan.refused_by(), None);
    }
}

#[test]
fn with_no_engine_free_the_person_reads_that_captions_come_back_and_the_recording_goes_on() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    assert_eq!(plan.no_room(t0 + secs(1), secs(20)), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::NoRoom);
    assert_eq!(message(Shown::NoRoom), Some("Captions come back as soon as there is room. Your recording goes on and will have every word."));
    // It tries again by itself, without an end, and the sentence stays until words come.
    assert_eq!(plan.tick(t0 + secs(21)), vec![Step::Open]);
    assert_eq!(plan.shown(Feature::Captions), Shown::NoRoom);
    plan.started(t0 + secs(22));
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
    // The same in the middle of a call; a break of another kind later says what it always said.
    plan.ended_on(Ended::TooManySessions, AAI, t0 + secs(30));
    plan.tick(t0 + secs(90));
    plan.no_room(t0 + secs(91), secs(5));
    assert_eq!(plan.shown(Feature::Captions), Shown::NoRoom);
    plan.tick(t0 + secs(97));
    plan.started(t0 + secs(98));
    plan.ended_on(Ended::Dropped, AAI, t0 + secs(99));
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
}

#[test]
fn a_wait_for_room_that_loses_the_network_says_that_it_reconnects() {
    for lost in [|plan: &mut StreamPlan, now| plan.ended(Ended::Dropped, now), |plan: &mut StreamPlan, now| plan.throttled(now, secs(1))] {
        let t0 = Instant::now();
        let mut plan = StreamPlan::default();
        plan.want(Feature::Captions, t0);
        plan.started(t0 + secs(1));
        plan.ended_on(Ended::TooManySessions, AAI, t0 + secs(2));
        plan.tick(t0 + secs(70));
        plan.no_room(t0 + secs(71), secs(5));
        assert_eq!(plan.shown(Feature::Captions), Shown::NoRoom);
        // Asked again, and the question itself finds no server: that room will come is not known any more.
        assert_eq!(plan.tick(t0 + secs(77)), vec![Step::Open]);
        lost(&mut plan, t0 + secs(78));
        assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
        // The server answers again, and still has none.
        assert_eq!(plan.tick(t0 + secs(140)), vec![Step::Open]);
        plan.no_room(t0 + secs(141), secs(5));
        assert_eq!(plan.shown(Feature::Captions), Shown::NoRoom);
    }
}

#[test]
fn a_session_that_starts_after_busy_refusals_is_live_and_a_later_busy_spell_reconnects_and_never_gives_up() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.ended(Ended::TooManySessions, t0);
    assert_eq!(plan.tick(t0 + secs(2)), vec![Step::Open]);
    plan.started(t0 + secs(3));
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
    // It went live once: a refusal later is a reconnect, 5, 15, 30 and then every 60 s, said as reconnecting, for as
    // long as it is wanted.
    let mut now = t0 + secs(100);
    let mut waits = Vec::new();
    for _ in 0..8 {
        assert_eq!(plan.ended(Ended::TooManySessions, now), vec![Step::Terminate]);
        assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
        let failed_at = now;
        loop {
            now += secs(1);
            if plan.tick(now).contains(&Step::Open) {
                break;
            }
            assert!(now - failed_at <= secs(61), "never reopened");
        }
        waits.push((now - failed_at).as_secs());
    }
    assert_eq!(waits, [5, 15, 30, 60, 60, 60, 60, 60]);
    assert_ne!(plan.phase(), Phase::GaveUp);
    // A dropped connection before the first start is not the provider's limit: as before (reconnecting).
    let mut dropped = StreamPlan::default();
    dropped.want(Feature::Captions, t0);
    dropped.ended(Ended::Dropped, t0);
    assert_eq!(dropped.shown(Feature::Captions), Shown::Reconnecting);
    assert_eq!(dropped.due(), Some(t0 + BACKOFF[0]));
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
fn a_queued_start_says_starting_and_waits_without_counting_as_a_failure() {
    // CA-A9: the server's queue of new sessions (`429 streaming_busy`) holds the start for its Retry-After.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.queued(t0, secs(20));
    assert_eq!(plan.shown(Feature::Captions), Shown::Starting);
    assert!(run_until(&mut plan, t0, t0 + secs(19)).is_empty());
    assert_eq!(plan.tick(t0 + secs(20)), vec![Step::Open]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Starting, "while it opens again");
    // Queued for many minutes: still starting, never failed.
    let mut now = t0 + secs(20);
    for _ in 0..30 {
        plan.queued(now, secs(5));
        assert_eq!(plan.shown(Feature::Captions), Shown::Starting);
        now += secs(5);
        assert_eq!(plan.tick(now), vec![Step::Open]);
    }
    plan.started(now);
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
}

/// Opens of a stream that each start, then drop `live` later, from `from` to `until`, a second at a time: when each
/// opened.
fn flapping(plan: &mut StreamPlan, from: Instant, until: Instant, live: Duration, end: fn(&mut StreamPlan, Instant)) -> Vec<Instant> {
    let mut opens: Vec<Instant> = Vec::new();
    let mut started: Option<Instant> = None;
    let mut now = from;
    while now < until {
        now += secs(1);
        if opens.last() == Some(&(now - secs(1))) {
            plan.started(now);
            started = Some(now);
        }
        if started.is_some_and(|at| now - at >= live) {
            end(plan, now);
            started = None;
        }
        if plan.tick(now).contains(&Step::Open) {
            opens.push(now);
        }
        if started.is_none() && opens.last() != Some(&now) {
            let shown = plan.shown(Feature::Captions);
            assert!(matches!(shown, Shown::Reconnecting | Shown::Connecting), "{shown:?} at {:?}", now - from);
        }
    }
    opens
}

fn at_most_per_window(opens: &[Instant]) {
    for (i, at) in opens.iter().enumerate() {
        let within = opens[i..].iter().take_while(|later| later.duration_since(*at) < RECONNECT_WINDOW).count();
        assert!(within <= RECONNECTS_PER_WINDOW, "{within} reconnects within {RECONNECT_WINDOW:?} from open {i} of {}", opens.len());
    }
}

#[test]
fn a_link_that_drops_right_after_each_start_reconnects_at_most_three_times_in_five_minutes() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0 + secs(1));
    // Every session the provider starts drops two seconds later, for fifteen minutes: each start clears the failures,
    // so the back-off alone would reopen one every few seconds.
    plan.ended(Ended::Dropped, t0 + secs(3));
    let opens = flapping(&mut plan, t0 + secs(3), t0 + secs(903), secs(2), |plan, now| {
        plan.ended(Ended::Dropped, now);
    });
    at_most_per_window(&opens);
    assert_eq!(opens.len(), 9, "it keeps reconnecting, three every five minutes: {}", opens.len());
    assert_eq!(opens[0], t0 + secs(3) + BACKOFF[0], "the first reconnects wait only the back-off");
    assert_ne!(plan.phase(), Phase::GaveUp);
}

#[test]
fn sleep_or_network_changes_over_and_over_reconnect_at_most_three_times_in_five_minutes() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0 + secs(1));
    plan.interrupt(t0 + secs(2));
    let opens = flapping(&mut plan, t0 + secs(2), t0 + secs(602), secs(3), |plan, now| {
        plan.interrupt(now);
    });
    at_most_per_window(&opens);
    assert_eq!(opens.len(), 6, "{}", opens.len());
    assert_eq!(opens[0], t0 + secs(3), "the first reconnect is at once");
}

#[test]
fn a_long_call_whose_session_reaches_the_providers_time_limit_reconnects_each_time() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0 + secs(1));
    // Ten-minute sessions for an hour: one reconnect every ten minutes, never held back.
    plan.ended(Ended::Dropped, t0 + secs(601));
    let opens = flapping(&mut plan, t0 + secs(601), t0 + secs(3_600), secs(600), |plan, now| {
        plan.ended(Ended::Dropped, now);
    });
    assert_eq!(opens.len(), 5);
    let gaps: Vec<u64> = opens.windows(2).map(|w| (w[1] - w[0]).as_secs()).collect();
    assert!(gaps.iter().all(|gap| *gap == 600 + 1 + BACKOFF[0].as_secs()), "{gaps:?}");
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
    assert_eq!(open_failure(&server(429, "engines_full", Some(20))), OpenFailure::Full(secs(20)));
    // Only then does what was said since the ask wait for the next one.
    use desktop_lib::stt::shared::waits_with_its_sound;
    assert!(waits_with_its_sound(&server(429, "engines_full", None)));
    assert!(!waits_with_its_sound(&server(429, "streaming_busy", None)) && !waits_with_its_sound(&server(502, "provider_error", None)));
    // The server's limit on asking (its throttle): reconnecting, with a back-off of at least its Retry-After.
    assert_eq!(open_failure(&server(429, "rate_limited", Some(20))), OpenFailure::Throttled(secs(20)));
    assert_eq!(open_failure(&server(429, "rate_limited", Some(600))), OpenFailure::Throttled(secs(60)), "never held back past a minute");
    assert_eq!(open_failure(&AppError::Network(desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::Offline, detail: "offline".into() })), OpenFailure::Dropped);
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
    plan.started(t0);
    plan.ended(Ended::Dropped, t0 + secs(1));
    assert_eq!(plan.tick(t0 + secs(1) + BACKOFF[0]), vec![Step::Open]);
    let t1 = t0 + secs(10);
    assert_eq!(plan.throttled(t1, secs(20)), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting, "never an error");
    assert!(run_until(&mut plan, t1, t1 + secs(19)).is_empty(), "not before Retry-After");
    assert_eq!(plan.tick(t1 + secs(20)), vec![Step::Open]);
    // A short Retry-After never brings the next try before the back-off.
    plan.throttled(t1 + secs(21), secs(1));
    assert!(run_until(&mut plan, t1 + secs(21), t1 + secs(21) + BACKOFF[2] - secs(1)).is_empty());
    assert_eq!(plan.tick(t1 + secs(21) + BACKOFF[2]), vec![Step::Open]);
}

#[test]
fn the_servers_throttle_on_the_first_start_says_starting_never_reconnecting() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Assist, t0);
    assert_eq!(plan.throttled(t0, secs(20)), vec![Step::Terminate]);
    assert_eq!(plan.shown(Feature::Assist), Shown::Starting, "a first start held back (CA-A9)");
    assert!(run_until(&mut plan, t0, t0 + secs(19)).is_empty(), "never before its Retry-After");
    assert_eq!(plan.tick(t0 + secs(20)), vec![Step::Open]);
    // A short Retry-After keeps to the waits for a busy start.
    plan.throttled(t0 + secs(21), secs(1));
    assert_eq!(plan.shown(Feature::Assist), Shown::Starting);
    assert!(run_until(&mut plan, t0 + secs(21), t0 + secs(21) + CAPACITY_WAITS[1] - secs(1)).is_empty());
    assert_eq!(plan.tick(t0 + secs(21) + CAPACITY_WAITS[1]), vec![Step::Open]);
}

#[test]
fn a_long_retry_after_on_the_first_start_is_waited_out_still_starting() {
    // The server's throttle asks for two minutes: the start waits them out, "Starting…" all along, never the calm line.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Assist, t0);
    plan.throttled(t0, secs(120));
    assert_eq!(plan.shown(Feature::Assist), Shown::Starting);
    assert!(run_until(&mut plan, t0, t0 + secs(119)).is_empty());
    assert_eq!(plan.shown(Feature::Assist), Shown::Starting);
    assert_eq!(plan.tick(t0 + secs(120)), vec![Step::Open]);
    // Once the stream has been live, the throttle's Retry-After is kept in full (a reconnect).
    let mut live = StreamPlan::default();
    live.want(Feature::Assist, t0);
    live.started(t0 + secs(1));
    live.throttled(t0 + secs(2), secs(120));
    assert_eq!(live.shown(Feature::Assist), Shown::Reconnecting);
    assert!(run_until(&mut live, t0 + secs(2), t0 + secs(121)).is_empty());
    assert_eq!(live.tick(t0 + secs(122)), vec![Step::Open]);
}

#[test]
fn a_stream_that_was_live_and_ended_starts_its_next_first_start_afresh() {
    let busy_first_start = |plan: &mut StreamPlan, at: Instant| {
        plan.want(Feature::Captions, at);
        plan.ended(Ended::TooManySessions, at);
        plan.shown(Feature::Captions)
    };
    let t0 = Instant::now();
    // The linger ran out.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    plan.release(Feature::Captions, t0 + secs(1));
    assert_eq!(plan.tick(t0 + secs(1) + LINGER), vec![Step::Terminate]);
    assert_eq!(busy_first_start(&mut plan, t0 + secs(200)), Shown::Starting, "a new first start: busy, it starts");
    // Sleep or a network change while nothing wanted it.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    plan.release(Feature::Captions, t0 + secs(1));
    assert_eq!(plan.interrupt(t0 + secs(2)), vec![Step::Terminate]);
    assert_eq!(busy_first_start(&mut plan, t0 + secs(200)), Shown::Starting);
    // Queued, or a language change, while opening again with nothing wanted.
    for queued in [true, false] {
        let mut plan = StreamPlan::default();
        plan.want(Feature::Captions, t0);
        plan.started(t0);
        plan.ended(Ended::Dropped, t0 + secs(1));
        assert_eq!(plan.tick(t0 + secs(1) + BACKOFF[0]), vec![Step::Open]);
        plan.release(Feature::Captions, t0 + secs(7));
        let at = t0 + secs(8);
        assert_eq!(if queued { plan.queued(at, secs(5)) } else { plan.restart(at) }, vec![Step::Terminate]);
        assert_eq!(busy_first_start(&mut plan, t0 + secs(200)), Shown::Starting, "queued: {queued}");
    }
}

#[test]
fn an_open_with_no_begin_after_twenty_seconds_counts_as_dropped_and_is_tried_again() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Captions, t0), vec![Step::Open]);
    assert_eq!(plan.due(), Some(t0 + OPEN_TIMEOUT), "the ticker keeps going while it opens");
    assert!(run_until(&mut plan, t0, t0 + OPEN_TIMEOUT - secs(1)).is_empty());
    assert_eq!(plan.shown(Feature::Captions), Shown::Connecting);
    assert_eq!(plan.tick(t0 + OPEN_TIMEOUT), vec![Step::Terminate], "never \"Connecting…\" for ever");
    assert_eq!(plan.shown(Feature::Captions), Shown::Reconnecting);
    assert_eq!(plan.tick(t0 + OPEN_TIMEOUT + BACKOFF[0]), vec![Step::Open]);
    // A Begin in time keeps the session.
    plan.started(t0 + OPEN_TIMEOUT + BACKOFF[0] + secs(19));
    assert!(run_until(&mut plan, t0 + OPEN_TIMEOUT + BACKOFF[0], t0 + secs(120)).is_empty());
    assert_eq!(plan.shown(Feature::Captions), Shown::Live);
}

#[test]
fn refusals_are_reported_for_captions_live_assist_and_dictation_never_for_live_translate() {
    use desktop_lib::stt::{RefusalSource, refusal_source};
    assert_eq!(refusal_source("live_captions"), Some(RefusalSource::Captions));
    assert_eq!(refusal_source("dictation"), Some(RefusalSource::Dictation));
    assert_eq!(refusal_source("live_translate"), None);
    // Every source the server is told: Live Translate runs on Soniox and is never one of them.
    assert_eq!(RefusalSource::ALL.map(RefusalSource::as_str), ["captions", "assist", "dictation"]);
}

#[test]
fn refusals_are_counted_by_kind_and_dictation_says_plain_words() {
    let closed = |reason: &str| format!("provider closed the session (1008): {reason}");
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Too many concurrent sessions")), Some("too_many"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Insufficient account balance")), Some("no_credit"));
    assert_eq!(refusal_kind(&closed("Unauthorized: Insufficient funds")), Some("no_credit"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Invalid API key")), Some("bad_key"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: API key is disabled")), Some("bad_key"));
    // A bare 401 or authorization failure is most often the token's own trouble: no admin email about the key.
    assert_eq!(refusal_kind("connect: HTTP error: 401 Unauthorized"), Some("other"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Authorization failed")), Some("other"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: account temporarily disabled")), Some("other"));
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Invalid token")), Some("other"), "the token's own trouble is no bad key");
    assert_eq!(refusal_kind("websocket: IO error: connection reset by peer"), None, "a dropped connection is no refusal");
    assert_eq!(refusal_kind(&closed("Unauthorized Connection: Signature has expired")), None);

    assert_eq!(plain_end("dictation", &closed("Unauthorized Connection: Too many concurrent sessions")), DICTATION_BUSY);
    assert_eq!(plain_end("dictation", &closed("Unauthorized Connection: Invalid API key")), DICTATION_UNAVAILABLE);
    assert_eq!(plain_end("dictation", "websocket: IO error: connection reset by peer"), DICTATION_DROPPED);
    assert_eq!(plain_end("dictation", "Session expired"), DICTATION_DROPPED);
    for words in [DICTATION_BUSY, DICTATION_UNAVAILABLE, DICTATION_DROPPED] {
        for provider in ["AssemblyAI", "Unauthorized", "session", "1008", "concurrent", "provider"] {
            assert!(!words.contains(provider), "{words}");
        }
    }
}

/// The app's side of the stream, recorded: which runs opened and ended, what the window said, what was reported. A
/// `pause` holds the next Terminate (or Open) for a moment after saying it has begun, as a slow socket or thread would.
#[derive(Default)]
struct Recorder {
    recording: Mutex<Option<String>>,
    log: Mutex<Vec<String>>,
    shown: Mutex<Vec<Shown>>,
    refusals: Mutex<Vec<(&'static str, &'static str)>>,
    assist: Mutex<Vec<&'static str>>,
    /// Practices stopped for good (their speech token refused), each with the practice its token was asked for.
    stopped: Mutex<Vec<(desktop_lib::stt::shared::PracticeStop, Option<String>)>>,
    pause_terminate: Mutex<Option<mpsc::Sender<()>>>,
    /// The last run's audio gate.
    gate: Mutex<Option<Arc<AtomicBool>>>,
    /// What the recording was told about the sound between two runs: "keep", "room", "forget".
    sound: Mutex<Vec<&'static str>>,
}

impl Recorder {
    fn recording(name: &str) -> Self {
        Self { recording: Mutex::new(Some(name.into())), ..Self::default() }
    }

    fn log(&self) -> Vec<String> {
        self.log.lock().unwrap().clone()
    }

    fn last_open(&self) -> u64 {
        self.log().iter().rev().find_map(|l| l.strip_prefix("open ")?.split(' ').next()?.parse().ok()).expect("a run opened")
    }

    fn opens(&self) -> usize {
        self.log().iter().filter(|l| l.starts_with("open ")).count()
    }

    /// The next Terminate tells `begun` it has begun, then takes a while.
    /// Whether the last run's audio goes to the provider now.
    fn hearing(&self) -> bool {
        self.gate.lock().unwrap().as_ref().expect("a run opened").load(std::sync::atomic::Ordering::SeqCst)
    }

    fn pause_next_terminate(&self) -> mpsc::Receiver<()> {
        let (tx, rx) = mpsc::channel();
        *self.pause_terminate.lock().unwrap() = Some(tx);
        rx
    }
}

impl Carrier for Recorder {
    fn recording(&self) -> Option<String> {
        self.recording.lock().unwrap().clone()
    }

    fn terminate(&self, end: &dyn Fn() -> u64) {
        if let Some(begun) = self.pause_terminate.lock().unwrap().take() {
            begun.send(()).unwrap();
            thread::sleep(Duration::from_millis(150));
        }
        let ended = end();
        self.log.lock().unwrap().push(format!("terminate {ended}"));
    }

    fn terminate_and_keep(&self, end: &dyn Fn() -> u64) {
        self.sound.lock().unwrap().push("keep");
        self.terminate(end);
    }

    fn wait_for_room(&self) {
        self.sound.lock().unwrap().push("room");
    }

    fn forget_sound(&self) {
        self.sound.lock().unwrap().push("forget");
    }

    fn open(&self, generation: u64, gate: Arc<AtomicBool>, fallback: bool) {
        self.log.lock().unwrap().push(format!("open {generation}{}", if fallback { " soniox" } else { "" }));
        *self.gate.lock().unwrap() = Some(gate);
    }

    fn announce(&self, shown: Shown, _line: Option<String>) {
        self.shown.lock().unwrap().push(shown);
    }

    fn refused(&self, kind: &'static str, source: desktop_lib::stt::RefusalSource) {
        self.refusals.lock().unwrap().push((kind, source.as_str()));
    }

    fn assist_trouble(&self, code: &'static str) {
        self.assist.lock().unwrap().push(code);
    }

    fn assist_hearing(&self) {
        self.assist.lock().unwrap().push("hearing");
    }

    fn assist_starting(&self) {
        self.assist.lock().unwrap().push("starting");
    }

    fn practice_stopped(&self, stop: desktop_lib::stt::shared::PracticeStop, practice: Option<String>) {
        self.stopped.lock().unwrap().push((stop, practice));
    }

    fn start_ticking(&self) {}
}

const DROPPED: &str = "websocket: IO error: connection reset by peer";

/// A stream with captions on, live for `recording`.
fn live_captions(recording: &str) -> (Recorder, SharedStream) {
    let (app, stream) = (Recorder::recording(recording), SharedStream::default());
    stream.want(&app, Feature::Captions);
    stream.started(&app, app.last_open());
    (app, stream)
}

#[test]
fn a_run_that_goes_on_for_a_broken_one_gets_the_sound_since_the_last_line() {
    use desktop_lib::audio::types::Channel;
    let (app, stream) = live_captions("rec-1");
    stream.heard("rec-1", Channel::System, 4_000);
    stream.heard("rec-1", Channel::System, 3_000); // an earlier line that came late
    stream.heard("rec-1", Channel::Mic, 9_000);
    assert!(!stream.resumes());

    let start = Instant::now();
    stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
    assert!(stream.resumes());
    assert_eq!(*app.sound.lock().unwrap(), ["keep"]);
    // The first try does not even open: the sound still waits for the next one.
    stream.tick(&app, start + BACKOFF[0] + Duration::from_secs(1), false);
    let offline = desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::Offline, detail: "offline".into() };
    stream.open_failed(&app, app.last_open(), desktop_lib::error::AppError::Network(offline));
    assert!(stream.resumes());
    stream.tick(&app, start + Duration::from_secs(120), false);
    assert_eq!(app.opens(), 3);
    assert!(app.sound.lock().unwrap().iter().all(|told| *told == "keep"));
    assert_eq!([Channel::Mic, Channel::System].map(|side| stream.heard_until("rec-1", side)), [9_000, 4_000]);
    assert_eq!(stream.heard_until("rec-2", Channel::Mic), 0, "the lines of another recording say nothing here");

    // It has it: a run that ends as it should is followed by nothing.
    stream.started(&app, app.last_open());
    assert!(!stream.resumes());
    let told = app.sound.lock().unwrap().len();
    stream.release(&app, Feature::Captions);
    stream.tick(&app, start + Duration::from_secs(600), false);
    assert_eq!(app.sound.lock().unwrap().len(), told);
}

#[test]
fn a_run_that_ends_before_it_starts_leaves_the_sound_to_the_next() {
    let busy = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    let later = |s: u64| Instant::now() + Duration::from_secs(s);
    for ended in [Some(busy), Some(DROPPED), None] {
        let (app, stream) = live_captions("rec-1");
        stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
        stream.tick(&app, later(120), false);
        assert_eq!(app.opens(), 2);
        // Its sockets have the sound, and the engine never says that it started: it ends, or says nothing for too long.
        match ended {
            Some(why) => stream.session_ended(&app, app.last_open(), AAI, Err(why.into())),
            None => _ = stream.tick(&app, later(200), false),
        }
        assert!(stream.resumes(), "{ended:?}");
        assert_eq!(*app.sound.lock().unwrap(), ["keep", "keep"], "{ended:?}");
        // The next one starts, on one side first; from then on it is a run like every other.
        stream.tick(&app, later(400), false);
        assert_eq!(app.opens(), 3);
        stream.started_some(&app, app.last_open());
        assert!(!stream.resumes(), "{ended:?}");
        stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
        assert!(stream.resumes(), "the other side never started: {ended:?}");
    }
}

fn no_engine_has_room() -> desktop_lib::error::AppError {
    desktop_lib::error::AppError::Server { status: 429, message: "server words".into(), code: Some("engines_full".into()), retry_after_secs: Some(5) }
}

#[test]
fn the_first_start_keeps_what_is_said_while_no_engine_has_room() {
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    let start = Instant::now();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), no_engine_has_room());
    assert!(stream.resumes(), "the next run begins with the sound of the wait");
    assert_eq!(*app.sound.lock().unwrap(), ["keep", "room"]);
    assert_eq!(app.shown.lock().unwrap().last(), Some(&Shown::NoRoom));
    stream.tick(&app, start + Duration::from_secs(90), false);
    assert_eq!(app.opens(), 2);
    stream.started(&app, app.last_open());
    assert!(!stream.resumes());

    // Captions off while they wait: nobody needs the sound any more.
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), no_engine_has_room());
    stream.release(&app, Feature::Captions);
    assert_eq!(app.sound.lock().unwrap().last(), Some(&"forget"));
}

#[test]
fn a_first_start_its_engine_refuses_gives_its_sound_to_the_engine_that_takes_over() {
    let busy = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    stream.want(&app, Feature::Captions);
    stream.other_engine(Some(true));
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    assert_eq!(app.opens(), 2, "at once");
    assert!(stream.resumes());
    assert_eq!(*app.sound.lock().unwrap(), ["keep", "room"]);

    // A server that never changes engines: as it always was.
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    stream.want(&app, Feature::Captions);
    stream.other_engine(None);
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    assert_eq!(app.opens(), 1);
    assert!(!stream.resumes() && app.sound.lock().unwrap().is_empty());
}

/// Its credit is used up: a refusal for good.
const NO_CREDIT: &str = "soniox refused the stream (402): Organization balance exhausted.";

#[test]
fn a_first_start_that_is_lost_goes_to_the_engine_behind_it_at_once_with_its_sound() {
    // The line breaks, the engine refuses for good, or it says nothing at all.
    for lost in [Some(DROPPED), Some(NO_CREDIT), None] {
        let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
        let start = Instant::now();
        stream.want(&app, Feature::Captions);
        let run = app.last_open();
        stream.other_engine(Some(true));
        stream.falls_back(run, true);
        match lost {
            Some(why) => stream.session_ended(&app, run, SONIOX, Err(why.into())),
            None => {
                stream.tick(&app, start + FALLS_BACK_AFTER - secs(1), false);
                assert_eq!(app.opens(), 1, "it still has time");
                stream.tick(&app, Instant::now() + FALLS_BACK_AFTER, false);
            }
        }
        assert_eq!(app.opens(), 2, "at once: {lost:?}");
        assert_eq!(stream.refused_by(), None, "it is not full: {lost:?}");
        assert!(stream.resumes(), "{lost:?}");
        assert_eq!(*app.sound.lock().unwrap(), ["keep", "room"], "{lost:?}");

        // Nothing stands behind the engine that took over: it has its usual time, and its refusal is the end.
        stream.other_engine(Some(true));
        stream.falls_back(app.last_open(), false);
        stream.tick(&app, Instant::now() + FALLS_BACK_AFTER + secs(2), false);
        assert_eq!(app.opens(), 2, "{lost:?}");
        stream.session_ended(&app, app.last_open(), AAI, Err("http error: 401 Unauthorized".into()));
        assert_eq!(app.shown.lock().unwrap().last(), Some(&Shown::Unavailable), "{lost:?}");
        assert_eq!(app.sound.lock().unwrap().last(), Some(&"forget"), "{lost:?}");
    }
}

#[test]
fn an_engine_that_refuses_for_good_in_the_middle_of_a_call_gives_way_to_the_one_behind_it() {
    let (app, stream) = live_captions("rec-1");
    stream.falls_back(app.last_open(), true);
    stream.session_ended(&app, app.last_open(), SONIOX, Err(NO_CREDIT.into()));
    assert_eq!(app.shown.lock().unwrap().last(), Some(&Shown::Reconnecting), "never \"not available\"");
    assert!(stream.resumes());
    stream.tick(&app, Instant::now() + BACKOFF[0], false);
    assert_eq!(app.opens(), 2);

    // The late news of the run before says nothing about this one.
    let before = app.last_open() - 1;
    stream.falls_back(before, true);
    stream.session_ended(&app, app.last_open(), SONIOX, Err(NO_CREDIT.into()));
    assert_eq!(app.shown.lock().unwrap().last(), Some(&Shown::Unavailable));
}

#[test]
fn a_line_that_is_gone_for_good_never_goes_round_and_round() {
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    stream.want(&app, Feature::Captions);
    for _ in 0..6 {
        stream.other_engine(Some(true));
        stream.falls_back(app.last_open(), true);
        stream.session_ended(&app, app.last_open(), SONIOX, Err(DROPPED.into()));
    }
    // Two changes a minute; then it waits as for any lost line.
    assert_eq!(app.opens(), 3);
    assert!(stream.resumes());
}

#[test]
fn nothing_is_kept_once_nobody_waits_for_the_next_run() {
    // Captions off while it waits to open again: what is said from now on is for no caption, also when they come back.
    let (app, stream) = live_captions("rec-1");
    stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
    stream.release(&app, Feature::Captions);
    assert_eq!(*app.sound.lock().unwrap(), ["keep", "forget"]);
    stream.want(&app, Feature::Captions);
    assert!(!stream.resumes());

    // Off while the next run opens.
    let (app, stream) = live_captions("rec-1");
    let start = Instant::now();
    stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
    stream.tick(&app, start + BACKOFF[0] + Duration::from_secs(1), false);
    assert_eq!(app.opens(), 2);
    stream.release(&app, Feature::Captions);
    assert_eq!(*app.sound.lock().unwrap(), ["keep", "forget"]);
    assert!(!stream.resumes());

    // Refused for good: given up.
    let (app, stream) = live_captions("rec-1");
    stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
    stream.tick(&app, Instant::now() + BACKOFF[0] + Duration::from_secs(1), false);
    stream.session_ended(&app, app.last_open(), AAI, Err("provider closed the session (1008): Unauthorized Connection: Invalid API key".into()));
    assert_eq!(app.sound.lock().unwrap().last(), Some(&"forget"));
    assert!(!stream.resumes());

    // A run that never heard anything has nothing to go on from.
    let (app, stream) = (Recorder::recording("rec-1"), SharedStream::default());
    stream.want(&app, Feature::Captions);
    stream.session_ended(&app, app.last_open(), AAI, Err(DROPPED.into()));
    assert!(!stream.resumes() && app.sound.lock().unwrap().is_empty());
}

#[test]
fn captions_on_while_the_linger_ends_never_leave_connecting_for_ever() {
    let app = Arc::new(Recorder::recording("rec-1"));
    let stream = Arc::new(SharedStream::default());
    stream.want(&*app, Feature::Captions);
    stream.started(&*app, app.last_open());
    stream.release(&*app, Feature::Captions);
    // The linger ends on the ticker's thread; its Terminate is slow, and captions are turned on meanwhile.
    let begun = app.pause_next_terminate();
    let ticker = {
        let (app, stream) = (app.clone(), stream.clone());
        thread::spawn(move || stream.tick(&*app, Instant::now() + LINGER + secs(1), false))
    };
    begun.recv().unwrap();
    stream.want(&*app, Feature::Captions);
    ticker.join().unwrap();
    let log = app.log();
    assert_eq!(log.iter().filter(|l| l.starts_with("terminate")).count(), 1, "{log:?}");
    assert!(log.last().unwrap().starts_with("open "), "the Terminate decided first is carried out first: {log:?}");
    let run = app.last_open();
    assert!(stream.is_current(run), "the new run is the stream's: {log:?}");
    stream.started(&*app, run);
    assert_eq!(stream.shown(Feature::Captions), Shown::Live, "its Begin is heard, not ignored as an older run's");
}

#[test]
fn a_start_racing_the_recordings_end_opens_nothing_after_it() {
    let app = Arc::new(Recorder::recording("rec-1"));
    let stream = Arc::new(SharedStream::default());
    stream.want(&*app, Feature::Captions);
    stream.started(&*app, app.last_open());
    // The recording ends (its Terminate is slow) while captions are turned on again from another thread.
    let begun = app.pause_next_terminate();
    let ending = {
        let (app, stream) = (app.clone(), stream.clone());
        thread::spawn(move || stream.end(&*app))
    };
    begun.recv().unwrap();
    stream.want(&*app, Feature::Captions);
    stream.want(&*app, Feature::Assist);
    assert!(ending.join().unwrap(), "a session was open");
    assert_eq!(app.opens(), 1, "no session opens after the end: {:?}", app.log());
    assert_eq!(stream.shown(Feature::Captions), Shown::Off);
    assert!(!stream.is_current(1), "the run that was open has ended");
    // The next recording opens as usual.
    *app.recording.lock().unwrap() = Some("rec-2".into());
    stream.want(&*app, Feature::Captions);
    assert_eq!(app.opens(), 2);
    assert!(stream.is_current(app.last_open()));
}

#[test]
fn a_late_end_or_failure_of_an_older_run_changes_nothing() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let first = app.last_open();
    stream.session_ended(&app, first, AAI, Err("websocket: IO error: connection reset by peer".into()));
    stream.tick(&app, Instant::now() + BACKOFF[0] + secs(1), false);
    let second = app.last_open();
    assert_ne!(first, second);
    stream.started(&app, second);
    stream.session_ended(&app, first, AAI, Err("provider closed the session (1008): Unauthorized Connection: Invalid API key".into()));
    stream.open_failed(&app, first, desktop_lib::error::AppError::Network(desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::Offline, detail: "offline".into() }));
    assert_eq!(stream.shown(Feature::Captions), Shown::Live);
    assert!(app.refusals.lock().unwrap().is_empty(), "an older run's refusal is not this one's");
}

#[test]
fn a_provider_refusal_is_reported_once_by_kind_and_feature() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let run = app.last_open();
    let refusal = "provider closed the session (1008): Unauthorized Connection: Insufficient account balance";
    // Both channels' sockets are refused; the run ends once.
    stream.session_ended(&app, run, AAI, Err(refusal.into()));
    stream.session_ended(&app, run, AAI, Err(refusal.into()));
    assert_eq!(*app.refusals.lock().unwrap(), vec![("no_credit", "captions")]);
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);

    // Live Assist alone: reported for the assist.
    let app = Recorder::recording("rec-2");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err("provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions".into()));
    assert_eq!(*app.refusals.lock().unwrap(), vec![("too_many", "assist")]);
    // A dropped connection is no refusal.
    stream.tick(&app, Instant::now() + BACKOFF[0] + secs(1), false);
    stream.session_ended(&app, app.last_open(), AAI, Err("websocket: IO error: connection reset by peer".into()));
    assert_eq!(app.refusals.lock().unwrap().len(), 1);
}

#[test]
fn a_run_whose_one_socket_starts_and_the_other_is_refused_as_busy_gets_to_soniox() {
    // The run's microphone socket starts (live) and the other side's is refused as busy, on every try: the busy count
    // still reaches 3, so the fourth token asks for Soniox.
    let busy = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let mut at = Instant::now();
    for wait in &BACKOFF[..3] {
        stream.started_some(&app, app.last_open());
        stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
        at += *wait + secs(1);
        stream.tick(&app, at, false);
    }
    let asked: Vec<String> = app.log().into_iter().filter(|l| l.starts_with("open ")).collect();
    assert_eq!(asked.len(), 4, "tried again each time: {asked:?}");
    assert_eq!(asked[3], format!("open {} soniox", app.last_open()), "after the refusal and its two retries, Soniox: {asked:?}");
    assert!(asked[..3].iter().all(|l| !l.ends_with(" soniox")), "{asked:?}");
    // The app's runs: the last of a run's sockets to start (each said once) starts the run, one before it is only one
    // of its streams.
    let runs = include_str!("../src/stt/mod.rs");
    let chain = include_str!("../src/stt/handover.rs");
    assert!(chain.contains("let starts = SetStarts::new(sockets.len());") && chain.contains("let all = self.starts.one_started();"));
    assert!(chain.contains("(0, true) => StartNews::All,") && chain.contains("(0, false) => StartNews::Some,"), "the chain's first run's starts");
    assert!(runs.contains("&& !said_started.swap(true, Ordering::SeqCst)"));
    let news = runs.find("let news = run.socket_started();").expect("the run's starts");
    let (whole, some) = (runs[news..].find("handover::StartNews::All => stream.started(&app, hooks.generation),"), runs[news..].find("handover::StartNews::Some => stream.started_some(&app, hooks.generation),"));
    assert!(whole.is_some_and(|w| some.is_some_and(|s| w < s)), "the run's start when every socket has, else one of its streams");
}

#[test]
fn each_kind_of_refusal_is_reported_once_a_recording_and_only_for_assemblyai() {
    let busy = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    let balance = "provider closed the session (1008): Unauthorized Connection: Insufficient account balance";
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    // A busy minute on every try of the recording: told once.
    let mut at = Instant::now();
    for wait in &BACKOFF[..3] {
        stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
        at += *wait + secs(1);
        stream.tick(&app, at, false);
    }
    assert_eq!(app.opens(), 4, "tried again each time: {:?}", app.log());
    let asked: Vec<String> = app.log().into_iter().filter(|l| l.starts_with("open ")).collect();
    assert_eq!(asked[3], format!("open {} soniox", app.last_open()), "after the refusal and its two retries, Soniox (CA-A9): {asked:?}");
    assert!(asked[..3].iter().all(|l| !l.ends_with(" soniox")), "{asked:?}");
    assert_eq!(*app.refusals.lock().unwrap(), vec![("too_many", "captions")]);
    // Another kind in the same recording is told too.
    stream.session_ended(&app, app.last_open(), AAI, Err(balance.into()));
    assert_eq!(*app.refusals.lock().unwrap(), vec![("too_many", "captions"), ("no_credit", "captions")]);

    // The next recording tells it again.
    stream.end(&app);
    *app.recording.lock().unwrap() = Some("rec-2".into());
    stream.want(&app, Feature::Captions);
    stream.tick(&app, at + secs(61), false);
    assert_eq!(app.opens(), 5, "{:?}", app.log());
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    assert_eq!(app.refusals.lock().unwrap().len(), 3);

    // Another engine's ends read differently: never counted as AssemblyAI's, still said in the window.
    for provider in [Some("elevenlabs"), None] {
        let app = Recorder::recording("rec-3");
        let stream = SharedStream::default();
        stream.want(&app, Feature::Captions);
        stream.session_ended(&app, app.last_open(), provider, Err(balance.into()));
        assert!(app.refusals.lock().unwrap().is_empty(), "{provider:?}");
        assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    }
}

#[test]
fn a_run_that_finds_its_recording_gone_ends_the_stream() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), desktop_lib::error::AppError::msg(desktop_lib::stt::shared::STALE_RUN));
    assert_eq!(stream.shown(Feature::Captions), Shown::Off);
    assert!(!stream.tick(&app, Instant::now() + secs(120), false), "nothing left to tick for");
    assert_eq!(app.opens(), 1);
}

#[test]
fn nothing_opens_without_a_recording() {
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    assert_eq!(app.opens(), 0);
    assert_eq!(stream.shown(Feature::Captions), Shown::Off);
}

#[test]
fn live_assist_hears_when_the_server_refuses_the_streams_token() {
    use desktop_lib::error::AppError;
    let server = |status: u16, code: &str| AppError::Server { status, message: "server words".into(), code: Some(code.into()), retry_after_secs: None };
    for (refusal, code) in [
        (server(403, "budget_exceeded"), "captions_budget"),
        (AppError::msg(desktop_lib::stt::CAPTIONS_OFF_IN_ADMIN), "captions_off"),
        (server(503, "provider_not_configured"), "captions_off"),
        (AppError::NotPaired, "captions_unavailable"),
    ] {
        let app = Recorder::recording("rec-1");
        let stream = SharedStream::default();
        stream.want(&app, Feature::Assist);
        stream.open_failed(&app, app.last_open(), refusal);
        assert_eq!(*app.assist.lock().unwrap(), vec![code], "the card is told, never left with no words");
        // Told once, however often the windows are told where the stream stands.
        stream.release(&app, Feature::Captions);
        assert_eq!(app.assist.lock().unwrap().len(), 1);
    }
    // A provider's refusal, and tries that run out, say it too.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err("provider closed the session (1008): Unauthorized Connection: Invalid API key".into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable"]);
    // The stream comes back: the card is told it hears the call again, once.
    stream.retry(&app);
    stream.started(&app, app.last_open());
    stream.release(&app, Feature::Captions);
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable", "hearing"]);
    // CA-A9: the provider's busy minute at the start: the card says it is starting (once), then hears the call.
    let busy = "provider closed the session (1008): Unauthorized Connection: Too many concurrent sessions";
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    stream.tick(&app, Instant::now() + secs(3), false);
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting"], "never captions_unavailable while it keeps trying");
    stream.tick(&app, Instant::now() + secs(9), false);
    stream.started(&app, app.last_open());
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting", "hearing"]);
    // Given up after it said it was starting: a Retry that meets the busy minute again says so again.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    stream.tick(&app, Instant::now() + secs(3), false);
    stream.open_failed(&app, app.last_open(), AppError::NotPaired);
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting", "captions_unavailable"]);
    stream.retry(&app);
    // Held to the starts a minute allows, it opens at a later second.
    stream.tick(&app, Instant::now() + START_WINDOW, false);
    let opens = app.opens();
    assert!(opens >= 3, "the Retry opened: {opens}");
    stream.session_ended(&app, app.last_open(), AAI, Err(busy.into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting", "captions_unavailable", "starting"]);
    // Captions alone: the card has nothing to hear.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), server(403, "budget_exceeded"));
    assert!(app.assist.lock().unwrap().is_empty());
}

const KEY_REFUSED: &str = "provider closed the session (1008): Unauthorized Connection: Invalid API key";

/// `403 feature_not_in_plan` for the captions' token (API 2.0.0-ch), as the client reads it: the plan has no live
/// captions outside the person's own Call Assistant session, and Pro has them.
fn not_in_plan() -> desktop_lib::error::AppError {
    desktop_lib::net::api::stt_token_refusal(&serde_json::json!({"code": "feature_not_in_plan", "feature": "live_captions", "lowest_plan": "pro"}))
}

/// The plan the caption window offers beside the refusal (See plans), by its key.
fn offered(stream: &SharedStream) -> Option<String> {
    stream.plan_offer().map(|offer| offer.plan)
}

#[test]
fn captions_refused_for_the_plan_while_call_assistant_starts_wait_and_are_asked_again_once_its_session_started() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    // The start turns the recording's captions on before its session exists, so their token is refused.
    stream.assist_starting();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Starting, "never \"not available\" while the start is on its way");
    assert_eq!(offered(&stream), None, "and no See plans while the second ask may still come");
    assert_eq!(app.opens(), 1);
    // Its session started: asked again once, and the card's own want opens nothing more.
    stream.assist_started(&app);
    stream.want(&app, Feature::Assist);
    assert_eq!(app.opens(), 2);
    assert_eq!(offered(&stream), None);
    stream.started(&app, app.last_open());
    assert_eq!(stream.shown(Feature::Captions), Shown::Live);
    assert_eq!(offered(&stream), None);
    assert!(app.assist.lock().unwrap().iter().all(|code| *code != "captions_unavailable"));
}

#[test]
fn a_second_refusal_for_the_plan_is_final_and_never_loops() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.assist_starting();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    stream.assist_started(&app);
    stream.want(&app, Feature::Assist);
    assert_eq!(offered(&stream), None);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(offered(&stream).as_deref(), Some("pro"), "the final refusal offers the plan that has captions");
    // The card is told once that it can't hear the call, and nothing asks again however long the recording runs.
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable"]);
    stream.tick(&app, Instant::now() + secs(600), false);
    assert_eq!(app.opens(), 2, "asked twice in all");
}

#[test]
fn a_run_asked_before_the_session_started_and_refused_after_it_is_asked_again_once() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.assist_starting();
    stream.want(&app, Feature::Captions);
    let first = app.last_open();
    thread::sleep(Duration::from_millis(2));
    // The session started while the first token was on its way: its refusal comes after.
    stream.assist_started(&app);
    stream.want(&app, Feature::Assist);
    assert_eq!(app.opens(), 1, "the run on its way is not asked twice");
    stream.open_failed(&app, first, not_in_plan());
    assert_eq!(app.opens(), 2);
    assert_ne!(stream.shown(Feature::Captions), Shown::Unavailable);
    // Asked after the session started: final.
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    stream.tick(&app, Instant::now() + secs(600), false);
    assert_eq!(app.opens(), 2);
}

#[test]
fn a_refusal_for_the_plan_stands_once_call_assistant_s_start_fails() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.assist_starting();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Starting);
    assert_eq!(offered(&stream), None);
    stream.assist_failed(&app);
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(offered(&stream).as_deref(), Some("pro"), "the held refusal stands, with its plan");
    stream.tick(&app, Instant::now() + secs(600), false);
    assert_eq!(app.opens(), 1, "nothing asks again");
    // A failure with nothing held back changes nothing.
    stream.assist_failed(&app);
    assert_eq!(app.opens(), 1);
}

#[test]
fn captions_refused_for_the_plan_before_call_assistant_are_asked_again_once_when_its_session_starts() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    // No start on its way: final at once.
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    // Call Assistant starts later, captions still on: asked again once.
    stream.assist_starting();
    stream.assist_started(&app);
    stream.want(&app, Feature::Assist);
    assert_eq!(app.opens(), 2);
    stream.open_failed(&app, app.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(app.opens(), 2);
}

#[test]
fn other_refusals_and_other_recordings_never_wait_for_call_assistant() {
    use desktop_lib::error::AppError;
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.assist_starting();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), AppError::Server { status: 403, message: "budget".into(), code: Some("budget_exceeded".into()), retry_after_secs: None });
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable, "only the plan's refusal waits");
    assert_eq!(offered(&stream), None, "and only it offers a plan");
    // The recording's end forgets the start: the next recording's refusal is final at once.
    stream.end(&app);
    let next = Recorder::recording("rec-2");
    stream.want(&next, Feature::Captions);
    stream.open_failed(&next, next.last_open(), not_in_plan());
    assert_eq!(stream.shown(Feature::Captions), Shown::Unavailable);
    assert_eq!(offered(&stream).as_deref(), Some("pro"));
    // Its end forgets the offer with the refusal.
    stream.end(&next);
    assert_eq!(offered(&stream), None);
}

#[test]
fn a_token_refused_for_the_plan_names_the_plan_that_has_it_and_nothing_else_offers_one() {
    use desktop_lib::error::AppError;
    use desktop_lib::net::api::stt_token_refusal;
    use desktop_lib::stt::captions::PlanOffer;
    use desktop_lib::stt::shared::{OpenFailure, open_failure};
    use serde_json::json;
    let refused = stt_token_refusal(&json!({"code": "feature_not_in_plan", "feature": "live_captions", "lowest_plan": "pro", "message": "x"}));
    assert_eq!(refused.code(), Some("feature_not_in_plan"));
    let said = "Live captions are in the Pro plan. Open Settings → Account → Plan & usage to ask for it.";
    assert_eq!(refused.to_string(), said);
    assert_eq!(open_failure(&refused), OpenFailure::Note(Some(said.into())));
    assert_eq!(PlanOffer::of(&refused), Some(PlanOffer { plan: "pro".into(), name: "Pro".into() }));
    let dictation = stt_token_refusal(&json!({"code": "feature_not_in_plan", "feature": "dictation", "lowest_plan": "business"}));
    assert!(dictation.to_string().starts_with("Dictation is in the Business plan."));
    assert_eq!(PlanOffer::of(&dictation).map(|o| o.plan).as_deref(), Some("business"));
    // No plan has it, or the key can't be a plan's: the sentence names none and nothing is offered.
    for body in [json!({"code": "feature_not_in_plan", "feature": "live_captions"}), json!({"code": "feature_not_in_plan", "lowest_plan": "pro plan!"})] {
        let refused = stt_token_refusal(&body);
        assert!(refused.to_string().contains("not in your workspace's plan"), "{refused}");
        assert_eq!(PlanOffer::of(&refused), None);
    }
    // Any other 403 stays the server's error, with no offer.
    let other = stt_token_refusal(&json!({"code": "forbidden", "message": "Not allowed."}));
    assert!(matches!(other, AppError::Server { status: 403, .. }));
    assert_eq!(other.code(), Some("forbidden"));
    assert_eq!(PlanOffer::of(&other), None);
    assert_eq!(PlanOffer::of(&AppError::coded("feature_not_in_plan", json!({"text": "x"}))), None);
    // The caption window gets the offer only beside the line that says captions are not available; a dictation the
    // plan refused opens the upgrade sheet at once (the person just asked for it).
    let shared = include_str!("../src/stt/shared.rs");
    assert!(shared.contains("plan: if shown == Shown::Unavailable { state.stream.plan_offer() } else { None },"));
    let dictation = include_str!("../src/dictation/mod.rs");
    assert!(dictation.contains("if let Some(offer) = crate::stt::captions::PlanOffer::of(&e) {\n                crate::actions::see_plans(app, Some(offer.plan));"));
}

/// A call whose words are kept has its sound where the next stream takes it from. The capture's own way through a break
/// would take the sound away from there, so it is only for every other call.
#[test]
fn a_break_leaves_the_sound_of_a_call_whose_words_are_kept_where_it_is() {
    let shared = include_str!("../src/stt/shared.rs").replace("\r\n", "\n");
    let body = shared.split("fn terminate_and_keep(&self, end: &dyn Fn() -> u64) {").nth(2).expect("the app's own").split("\n    }\n").next().unwrap();
    let of = |what: &str| body.find(what).unwrap_or_else(|| panic!("{what} is not in {body}"));
    assert!(of("let kept = state.live.keep_sound(state.stream.call_wants());") < of("state.live.stop_through(end);"));
    assert!(of("state.live.stop_through(end);") < of("if !kept {\n            state.capture.keep_live_sound();\n        }"));
}

#[test]
fn the_next_recordings_live_assist_is_told_again_when_the_last_recording_ended_on_the_warning() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err(KEY_REFUSED.into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable"]);
    // The recording ends while the card still says it can't hear the call.
    stream.end(&app);
    *app.recording.lock().unwrap() = Some("rec-2".into());
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err(KEY_REFUSED.into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable", "captions_unavailable"], "the new card is told too");
}

#[test]
fn live_assist_turned_off_on_the_warning_and_on_again_is_told_of_the_next_refusal() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Assist);
    stream.session_ended(&app, app.last_open(), AAI, Err(KEY_REFUSED.into()));
    stream.release(&app, Feature::Assist);
    stream.want(&app, Feature::Assist);
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable"], "nothing said while it connects again");
    stream.session_ended(&app, app.last_open(), AAI, Err(KEY_REFUSED.into()));
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_unavailable", "captions_unavailable"]);
}

#[test]
fn practice_hears_on_the_microphone_alone_only_while_nothing_records() {
    // V23-08: with no recording, practice opens a run of its own (the microphone alone).
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    assert_eq!(app.opens(), 0, "captions need a recording");
    stream.want(&app, Feature::Practice);
    assert_eq!(app.opens(), 1, "practice opens with nothing recording");
    assert!(stream.practicing());
    assert_eq!(stream.shown(Feature::Practice), Shown::Connecting);
    stream.started(&app, app.last_open());
    assert_eq!(stream.shown(Feature::Practice), Shown::Live);
    // Its end ends the run at once: the microphone is never on longer than the practice (no linger).
    stream.end_practice(&app);
    assert!(app.log().last().is_some_and(|l| l.starts_with("terminate")), "{:?}", app.log());
    assert!(!stream.practicing());
    assert_eq!(stream.shown(Feature::Practice), Shown::Off);

    // A recording runs: practice never opens on it (it would hear the call).
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    assert_eq!(app.opens(), 0);
    assert!(!stream.practicing());
}

#[test]
fn a_recording_s_captions_take_the_stream_from_a_practice() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    // Practising, nothing records.
    assert_eq!(desktop_lib::stt::shared::want_steps(&mut plan, Feature::Practice, None, None, t0), Some(vec![Step::Open]));
    plan.started(t0);
    // A recording starts and its captions want the stream: the practice's run ends first, then the recording's opens.
    let steps = desktop_lib::stt::shared::want_steps(&mut plan, Feature::Captions, Some("rec-1"), None, t0 + secs(5)).unwrap();
    assert_eq!(steps, vec![Step::Terminate, Step::Open]);
    assert!(!plan.wants(Feature::Practice) && plan.wants(Feature::Captions));
    // Practice while it records: nothing.
    assert_eq!(desktop_lib::stt::shared::want_steps(&mut plan, Feature::Practice, Some("rec-1"), None, t0 + secs(6)), None);
    // A recording that ended opens nothing for its features.
    let mut plan = StreamPlan::default();
    assert_eq!(desktop_lib::stt::shared::want_steps(&mut plan, Feature::Assist, Some("rec-2"), Some("rec-2"), t0), None);
}

#[test]
fn a_note_is_heard_on_its_one_side_and_a_call_on_the_sides_the_server_allows() {
    use desktop_lib::audio::RecordingMode;
    use desktop_lib::audio::types::Channel;
    use desktop_lib::stt::shared::sides;
    for policy in ["both", "client_only", "off", ""] {
        assert_eq!(sides(RecordingMode::MicNote, policy), [Channel::Mic], "{policy}");
        assert_eq!(sides(RecordingMode::VoiceNote, policy), [Channel::System], "{policy}");
    }
    assert_eq!(sides(RecordingMode::Call, "client_only"), [Channel::System]);
    assert_eq!(sides(RecordingMode::Call, "both"), [Channel::Mic, Channel::System]);
    // The open asks for these and no others.
    let shared = include_str!("../src/stt/shared.rs");
    let open = &shared[shared.find("async fn open_run(").unwrap()..];
    let open = &open[..open.find("\n}\n").unwrap()];
    assert!(open.contains("let channels = sides(info.mode, &state.server_caption_channels());"));
}

#[test]
fn practice_never_opens_the_recording_s_two_sided_stream() {
    use desktop_lib::stt::shared::{RunKind, run_kind};
    // Nothing records: practice's own run on the microphone alone.
    assert_eq!(run_kind(false, true, false, false), RunKind::Practice);
    // A recording started while practice's run was opening, and nothing of the recording wants the stream: the
    // practice ends, nothing opens.
    assert_eq!(run_kind(true, true, false, false), RunKind::EndPractice);
    // The recording's own captions or Live Assist: its run (practice was ended by their want).
    assert_eq!(run_kind(true, false, false, true), RunKind::Recording);
    assert_eq!(run_kind(true, true, false, true), RunKind::Recording);
    assert_eq!(run_kind(true, false, false, false), RunKind::Recording);
    assert_eq!(run_kind(false, false, false, false), RunKind::Stale);
    // The open carries it out, ending the practice before anything of the recording opens.
    let shared = include_str!("../src/stt/shared.rs");
    let open = &shared[shared.find("async fn open_run(").unwrap()..];
    let open = &open[..open.find("\n}\n").unwrap()];
    let ends = open.find("RunKind::EndPractice => {\n            crate::assist::live::end_practice(app);\n            state.stream.end_practice(app);\n            return Ok(());").expect("ends the practice");
    assert!(ends < open.find("start_shared(").unwrap());
    assert!(open.contains("match run_kind(info.is_some(), state.stream.practicing(), state.stream.reading_only(), state.stream.call_wants())"));
    // Practice's run checks for a recording again right before its microphone opens.
    let practice = &shared[shared.find("async fn open_practice_run(").unwrap()..];
    let practice = &practice[..practice.find("\n}\n").unwrap()];
    assert!(practice.find("if state.capture.info().is_some() {\n        crate::assist::live::end_practice(app);").unwrap() < practice.find("practice_mic_into(").unwrap());
}

#[test]
fn a_call_is_read_only_while_nothing_records_and_its_run_ends_with_it() {
    let app = Recorder::default();
    let stream = SharedStream::default();
    assert_eq!((stream.reads(), stream.reading_only()), (Reads::Gone, false));
    stream.want(&app, Feature::ReadOnly);
    assert_eq!((app.opens(), stream.reads(), stream.reading_only()), (1, Reads::Coming, true));
    stream.started(&app, app.last_open());
    assert_eq!(stream.reads(), Reads::Live);
    // It has the stream alone: a practice does not come beside it.
    stream.want(&app, Feature::Practice);
    assert_eq!((app.opens(), stream.practicing(), stream.reads()), (1, false, Reads::Live));
    // A pause holds the run, and going on finds it.
    stream.release(&app, Feature::ReadOnly);
    stream.want(&app, Feature::ReadOnly);
    assert_eq!((app.log().len(), stream.reads()), (1, Reads::Live));
    // Its end ends the run at once, also in a pause: nothing listens longer than the call is read.
    for pauses in [false, true] {
        let app = Recorder::default();
        let stream = SharedStream::default();
        stream.want(&app, Feature::ReadOnly);
        stream.started(&app, app.last_open());
        if pauses {
            stream.release(&app, Feature::ReadOnly);
            assert_eq!(app.log().len(), 1);
        }
        stream.end_read_only(&app);
        assert!(app.log().last().is_some_and(|l| l.starts_with("terminate")), "in a pause: {pauses}, {:?}", app.log());
        assert_eq!((stream.reads(), stream.reading_only()), (Reads::Gone, false));
        stream.end_read_only(&app);
        assert_eq!(app.log().len(), 2, "once");
    }
    // Refused: it does not come by itself, and the server is told as for every call's captions.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::ReadOnly);
    stream.session_ended(&app, app.last_open(), AAI, Err(KEY_REFUSED.into()));
    assert_eq!(stream.reads(), Reads::Gone);
    assert_eq!(*app.refusals.lock().unwrap(), vec![("bad_key", "captions")]);
    // A recording runs: nothing opens.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::ReadOnly);
    assert_eq!((app.opens(), stream.reads()), (0, Reads::Gone));
}

#[test]
fn a_recording_s_captions_take_the_stream_from_a_call_that_is_read_only_and_a_practice_never_gives_way_to_it() {
    use desktop_lib::stt::shared::{RunKind, run_kind, want_steps};
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(want_steps(&mut plan, Feature::ReadOnly, None, None, t0), Some(vec![Step::Open]));
    plan.started(t0);
    let steps = want_steps(&mut plan, Feature::Captions, Some("rec-1"), None, t0 + secs(5)).unwrap();
    assert_eq!(steps, vec![Step::Terminate, Step::Open]);
    assert!(!plan.wants(Feature::ReadOnly) && plan.wants(Feature::Captions));
    let mut plan = StreamPlan::default();
    want_steps(&mut plan, Feature::Practice, None, None, t0);
    assert_eq!(want_steps(&mut plan, Feature::ReadOnly, None, None, t0), None);
    assert!(plan.wants(Feature::Practice));
    // What the open carries out: the call's own run only while nothing records.
    assert_eq!(run_kind(false, false, true, false), RunKind::ReadOnly);
    assert_eq!(run_kind(true, false, true, false), RunKind::Stale, "a recording runs and has no captions: nothing opens");
    assert_eq!(run_kind(true, false, true, true), RunKind::Recording);
}

#[test]
fn the_runs_of_a_call_that_is_read_only_have_a_name_no_recording_has() {
    use desktop_lib::stt::shared::{PRACTICE_RUN, read_only_name, read_only_run};
    assert_eq!(read_only_run(&read_only_name(7)), Some(7));
    for other in [PRACTICE_RUN, "rec-1", "read-only:", "read-only:x", "0198f3c2-7c3a-7e11-9d1e-000000000007", ""] {
        assert_eq!(read_only_run(other), None, "{other}");
    }
}

#[test]
fn say_it_in_urdu_first_reopens_practice_s_run_in_urdu_and_a_new_practice_starts_in_its_own_language() {
    // V23-23: the answer in Urdu is heard as Urdu (with English), not garbled by an English-only run.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    assert_eq!((stream.practice_language(), app.opens()), (None, 0), "nothing without a practice");
    stream.want(&app, Feature::Practice);
    stream.started(&app, app.last_open());
    assert_eq!(app.opens(), 1);
    let (stopped, _heard) = fake_mic(&stream, app.last_open());
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    assert_eq!(stream.practice_language().as_deref(), Some("ur"));
    assert_eq!(app.opens(), 2, "its run reopens in it at once");
    // Until the new run hears, the card says it starts (never "Say your answer in Urdu" to a run that isn't open), and
    // the microphone stays on through the gap, its audio kept for the new run.
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting"]);
    assert!(!stopped.load(Ordering::SeqCst) && stream.practice_parked_since().is_some(), "parked for the new run");
    let (to_new, _new) = tokio::sync::mpsc::unbounded_channel();
    assert_eq!(stream.resume_practice_mic(app.last_open(), to_new), Resume::Resumed, "the new run gets it");
    assert_eq!(stream.practice_parked_since(), None);
    stream.started(&app, app.last_open());
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting", "hearing"]);
    // Heard again: it stays on however long the practice goes.
    assert!(stream.tick(&app, Instant::now() + PRACTICE_PARK_MAX * 3, false));
    assert!(!stopped.load(Ordering::SeqCst) && stream.practice_mic_on());
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    assert_eq!(app.opens(), 2, "the same language: nothing reopens");
    assert_eq!(app.assist.lock().unwrap().len(), 2, "and nothing is said");
    // Back to the recordings' language: the same (its run opens once the start window allows; the card says it starts
    // meanwhile).
    stream.set_practice_language(&app, None);
    assert_eq!(app.assist.lock().unwrap().last().copied(), Some("starting"));
    assert!(stream.practice_parked_since().is_some());
    stream.end_practice(&app);
    assert!(stopped.load(Ordering::SeqCst) && !stream.practice_mic_on(), "a practice's end stops it");
    assert_eq!(stream.practice_language(), None, "a practice's end forgets it");
    stream.want(&app, Feature::Practice);
    assert_eq!(stream.practice_language(), None);
    let shared = include_str!("../src/stt/shared.rs");
    assert!(shared.contains("let language = state.stream.practice_language().or(state.settings().transcription_language);"));
    // The new run gets the gap's audio first, its words timed from where that audio starts.
    assert!(shared.contains("let since_start = state.stream.practice_parked_since().unwrap_or_else(|| state.assist.practice_ms().unwrap_or(0));"));
    assert!(shared.contains("state.stream.practice_mic_into(app, generation, sink)?;"));
}

/// A test's practice microphone: says when it was stopped.
struct FakeMic(Arc<AtomicBool>);

impl PracticeMic for FakeMic {
    fn stop(self: Box<Self>) {
        self.0.store(true, Ordering::SeqCst);
    }
}

/// Gives run `generation` of `stream` a practice microphone into a test's socket, as its open does once the device is
/// open: whether it stopped, and what the socket heard.
fn fake_mic(stream: &SharedStream, generation: u64) -> (Arc<AtomicBool>, tokio::sync::mpsc::UnboundedReceiver<Vec<u8>>) {
    let stopped = Arc::new(AtomicBool::new(false));
    let (socket, heard) = tokio::sync::mpsc::unbounded_channel();
    stream.place_practice_mic(generation, Box::new(FakeMic(stopped.clone())), Arc::new(PracticeRelay::new(socket)));
    (stopped, heard)
}

/// A practice whose run is live, with its microphone.
fn live_practice() -> (Recorder, SharedStream, Arc<AtomicBool>) {
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    stream.started(&app, app.last_open());
    let (stopped, _heard) = fake_mic(&stream, app.last_open());
    (app, stream, stopped)
}

#[test]
fn practice_s_microphone_fails_closed_whenever_nothing_listens() {
    let off = |stream: &SharedStream, stopped: &AtomicBool| stopped.load(Ordering::SeqCst) && !stream.practice_mic_on();
    // The reopen after a change of language fails (a dropped connection, or the server's refusal): it stops at once.
    for failure in [desktop_lib::error::AppError::Network(desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::Offline, detail: "offline".into() }), desktop_lib::error::AppError::NotPaired] {
        let (app, stream, stopped) = live_practice();
        stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
        assert!(!stopped.load(Ordering::SeqCst), "parked for the new run");
        stream.open_failed(&app, app.last_open(), failure);
        assert!(off(&stream, &stopped), "reopen fails after a language change");
        assert_eq!(stream.practice_parked_since(), None, "the gap's audio goes with it");
    }
    // The practice ends while the reopen waits for the start window (no Terminate: the old run is ended, the new one
    // not open).
    let (app, stream, stopped) = live_practice();
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    stream.started(&app, app.last_open());
    let (to_new, _new) = tokio::sync::mpsc::unbounded_channel();
    assert_eq!(stream.resume_practice_mic(app.last_open(), to_new), Resume::Resumed);
    stream.set_practice_language(&app, None);
    assert_eq!(app.opens(), 2, "the third start waits for the start window");
    assert!(!stopped.load(Ordering::SeqCst));
    stream.end_practice(&app);
    assert!(off(&stream, &stopped), "ended while the reopen waited");
    // Parked longer than its cap (the reopen still waiting): it stops, its audio gone.
    let (app, stream, stopped) = live_practice();
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    stream.started(&app, app.last_open());
    let (to_new, _new) = tokio::sync::mpsc::unbounded_channel();
    assert_eq!(stream.resume_practice_mic(app.last_open(), to_new), Resume::Resumed);
    stream.set_practice_language(&app, None);
    let parked = Instant::now();
    stream.tick(&app, parked + PRACTICE_PARK_MAX / 2, false);
    assert!(!stopped.load(Ordering::SeqCst), "within the cap");
    stream.tick(&app, parked + PRACTICE_PARK_MAX + Duration::from_secs(1), false);
    assert!(off(&stream, &stopped), "past the cap");
    // Practice let go (its run lingers for a minute with the audio held back): the microphone stops now.
    let (app, stream, stopped) = live_practice();
    stream.release(&app, Feature::Practice);
    assert_eq!(stream.shown(Feature::Practice), Shown::Off);
    assert!(off(&stream, &stopped), "lingering");
    // Its run ends on its own (the provider closed it): nothing listens until a new run opens a new microphone.
    let (app, stream, stopped) = live_practice();
    stream.session_ended(&app, app.last_open(), None, Err("closed".into()));
    assert!(off(&stream, &stopped), "its run ended");
    // A recording's captions take the stream: practice's run ends, and its microphone with it.
    let (app, stream, stopped) = live_practice();
    *app.recording.lock().unwrap() = Some("rec-1".into());
    stream.want(&app, Feature::Captions);
    assert!(off(&stream, &stopped), "a call took the stream");
    // While held back (muted, the question read aloud), the run stays open and so does the microphone, for a minute:
    // a hold that passes it ends both.
    let (app, stream, stopped) = live_practice();
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    stream.tick(&app, Instant::now() + PRACTICE_PARK_MAX * 2, false);
    assert!(!stopped.load(Ordering::SeqCst) && stream.practice_mic_on());
    stream.tick(&app, Instant::now() + LINGER + secs(1), false);
    assert!(off(&stream, &stopped), "held past the linger");
    // And the end of every Terminate that isn't a change of language stops it (the source keeps it in one place).
    let shared = include_str!("../src/stt/shared.rs");
    let terminate = &shared[shared.find("Step::Terminate => {").unwrap()..];
    assert!(terminate.contains("if self.practice_keep_mic.swap(false, Ordering::SeqCst) {\n                        self.park_practice_mic(app.practice_ms(), Instant::now());\n                    } else {\n                        self.retire_practice_mic();"));
    // A microphone taken off under the stream's lock stops once it is let go: every change, and each tick, stops them.
    assert_eq!(shared.matches("self.stop_retired();").count(), 7, "change, change_for, the change of language, the hold, tick, stop_practice_mic and place_practice_mic");
}

#[test]
fn a_late_run_never_leaves_its_microphone_on_nor_takes_the_place_of_the_stream_s() {
    let on = |stopped: &AtomicBool| !stopped.load(Ordering::SeqCst);
    // The practice ends while its run's microphone opens: that microphone stops as it comes, nothing stays on.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    let late = app.last_open();
    stream.started(&app, late);
    stream.end_practice(&app);
    let (stopped, _heard) = fake_mic(&stream, late);
    assert!(!on(&stopped) && !stream.practice_mic_on(), "a stale run after the practice's end");
    assert_eq!(stream.resume_practice_mic(late, tokio::sync::mpsc::unbounded_channel().0), Resume::Gone);
    // A newer run (a change of language) puts its microphone in place before the older run's opens: the older one stops,
    // the newer one stays on, and the older run resumes nothing.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    let older = app.last_open();
    stream.started(&app, older);
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    let newer = app.last_open();
    assert_ne!(older, newer);
    let (newer_stopped, mut newer_heard) = fake_mic(&stream, newer);
    let (older_stopped, _older_heard) = fake_mic(&stream, older);
    assert!(!on(&older_stopped), "the stale run's microphone stops");
    assert!(on(&newer_stopped) && stream.practice_mic_on(), "the current run keeps hearing");
    assert_eq!(stream.resume_practice_mic(older, tokio::sync::mpsc::unbounded_channel().0), Resume::Gone);
    assert!(newer_heard.try_recv().is_err());
    // A new run whose socket closed before it took the parked microphone: it stays parked, so the cap still stops it.
    let (app, stream, stopped) = live_practice();
    stream.set_practice_language(&app, Some(PRACTICE_URDU_LANGUAGE.into()));
    let (closed, gone) = tokio::sync::mpsc::unbounded_channel();
    drop(gone);
    assert_eq!(stream.resume_practice_mic(app.last_open(), closed), Resume::Gone);
    assert!(stream.practice_parked_since().is_some() && on(&stopped));
    stream.tick(&app, Instant::now() + PRACTICE_PARK_MAX + Duration::from_secs(1), false);
    assert!(!on(&stopped) && !stream.practice_mic_on(), "the cap covers it");
    // A change of language before anything opened ends no run: no flag is left for a later end to keep the microphone by.
    let shared = include_str!("../src/stt/shared.rs");
    assert!(shared.contains("if steps.contains(&Step::Terminate) {\n                self.practice_keep_mic.store(true, Ordering::SeqCst);"));
    // The device opens outside the stream's lock; the check and the placing are under it.
    let into = &shared[shared.find("pub fn practice_mic_into(").unwrap()..];
    let into = &into[..into.find("\n    }\n").unwrap()];
    assert!(!into.contains("lock(&self.order)") && into.contains("self.place_practice_mic(generation, Box::new(mic), relay);"));
    for function in ["pub fn place_practice_mic(", "pub fn resume_practice_mic("] {
        let body = &shared[shared.find(function).unwrap()..];
        let body = &body[..body.find("\n    }\n").unwrap()];
        assert!(body.find("let _order = lock(&self.order);").unwrap() < body.find("self.runs_practice(generation)").unwrap(), "{function}");
    }
}

#[test]
fn a_held_practice_hears_nothing_and_its_run_stays_open() {
    // V23-08: the card muted or paused holds practice's microphone back; the run stays, so the next answer is heard.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    stream.started(&app, app.last_open());
    assert!(app.hearing());
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    assert!(!app.hearing(), "nothing goes while held");
    assert!(stream.practice_held());
    assert_eq!(stream.shown(Feature::Practice), Shown::Live, "the run stays open");
    assert_eq!(app.opens(), 1);
    stream.hold_practice(&app, PracticeHold::Quiet, false);
    assert!(app.hearing(), "heard again");
    // Two reasons (muted while the question is read aloud): heard again only once both are gone.
    stream.hold_practice(&app, PracticeHold::Voice, true);
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    stream.hold_practice(&app, PracticeHold::Voice, false);
    assert!(!app.hearing(), "still muted");
    stream.hold_practice(&app, PracticeHold::Quiet, false);
    assert!(app.hearing());
    // Held when its run (re)opens: the new run starts held.
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    stream.session_ended(&app, app.last_open(), AAI, Ok(()));
    let reopen = Instant::now() + BACKOFF[0] + secs(1);
    stream.tick(&app, reopen, false);
    assert_eq!(app.opens(), 2, "{:?}", app.log());
    assert!(!app.hearing());
    // The practice's end forgets the hold: the next one is heard from the start.
    stream.end_practice(&app);
    stream.want(&app, Feature::Practice);
    assert!(!stream.practice_held());
    // Two starts a minute: the third opens a minute on.
    stream.tick(&app, Instant::now() + START_WINDOW + secs(1), false);
    assert_eq!(app.opens(), 3, "{:?}", app.log());
    assert!(app.hearing());
    // A call's stream is never held by it.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    assert!(app.hearing());
}

#[test]
fn a_practice_held_past_the_linger_ends_its_session_and_hearing_again_opens_a_new_one() {
    // A practice card muted or paused (or reading its question aloud) kept its session open with KeepAlive for as long as
    // the hold lasted. It keeps it for LINGER, as captions turned off do, then the session ends; hearing again opens one.
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    assert_eq!(plan.want(Feature::Practice, t0), vec![Step::Open]);
    plan.started(t0);
    let held = t0 + secs(5);
    assert!(plan.hold_practice(true, held).is_empty(), "the session stays, KeepAlive only");
    assert_eq!(plan.practice_held_since(), Some(held));
    assert_eq!(plan.due(), Some(held + LINGER));
    assert!(run_until(&mut plan, held, held + LINGER - secs(1)).is_empty(), "not before the linger");
    assert_eq!(plan.shown(Feature::Practice), Shown::Live);
    assert_eq!(plan.tick(held + LINGER), vec![Step::Terminate]);
    assert_eq!(plan.phase(), Phase::Idle);
    assert!(plan.wants(Feature::Practice) && !plan.running(), "the practice goes on with no session");
    assert_eq!(plan.due(), None, "nothing to tick for");
    assert!(run_until(&mut plan, held + LINGER, held + LINGER * 10).is_empty(), "none opens while the hold lasts");
    // Heard again: a new session, the only one opened since.
    let back = held + LINGER * 10;
    assert_eq!(plan.hold_practice(false, back), vec![Step::Open]);
    assert_eq!(plan.practice_held_since(), None);
    plan.started(back + secs(1));
    assert_eq!(plan.phase(), Phase::Open);
    assert_eq!(plan.opened_total(), 2);
}

#[test]
fn a_hold_shorter_than_the_linger_keeps_the_session_and_each_hold_counts_from_its_own_start() {
    let t0 = Instant::now();
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.started(t0);
    plan.hold_practice(true, t0 + secs(5));
    // Another reason meanwhile (muted while the question is read aloud): the hold keeps its start.
    assert!(plan.hold_practice(true, t0 + secs(20)).is_empty());
    assert_eq!(plan.practice_held_since(), Some(t0 + secs(5)));
    assert!(plan.hold_practice(false, t0 + secs(30)).is_empty(), "the session that runs hears at once");
    assert_eq!(plan.due(), None);
    assert!(run_until(&mut plan, t0 + secs(30), t0 + secs(30) + LINGER * 2).is_empty(), "never ended");
    assert_eq!(plan.opened_total(), 1);
    let again = t0 + secs(200);
    plan.hold_practice(true, again);
    assert!(run_until(&mut plan, again, again + LINGER - secs(1)).is_empty());
    assert_eq!(plan.tick(again + LINGER), vec![Step::Terminate]);
}

#[test]
fn a_held_practice_reconnects_within_the_linger_and_nothing_opens_after_it() {
    let t0 = Instant::now();
    // A drop within the hold's minute: the session reopens, still held, and the hold's minute still ends it.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.started(t0);
    plan.hold_practice(true, t0);
    assert_eq!(plan.ended(Ended::Dropped, t0 + secs(50)), vec![Step::Terminate]);
    assert_eq!(plan.tick(t0 + secs(50) + BACKOFF[0]), vec![Step::Open]);
    assert_eq!(plan.due(), Some(t0 + LINGER), "the hold's minute comes before the open's time limit");
    assert_eq!(plan.tick(t0 + LINGER), vec![Step::Terminate], "an open ends too");
    assert_eq!(plan.phase(), Phase::Idle);
    // Waiting to reconnect when the hold passes its minute: nothing to end, and the wait's end opens nothing.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.started(t0);
    plan.hold_practice(true, t0);
    plan.ended(Ended::Dropped, t0 + secs(58));
    assert!(plan.tick(t0 + LINGER).is_empty());
    assert_eq!(plan.phase(), Phase::Idle);
    assert!(run_until(&mut plan, t0 + LINGER, t0 + LINGER * 5).is_empty());
    // Nor does anything else meanwhile: a change of language (the next start is in it), sleep, Retry.
    assert!(plan.restart(t0 + LINGER * 5).is_empty());
    assert!(plan.interrupt(t0 + LINGER * 5).is_empty());
    assert!(plan.retry(t0 + LINGER * 5).is_empty());
    assert_eq!(plan.opened_total(), 1);
    // Heard again: a fresh start, its failures forgotten.
    assert_eq!(plan.hold_practice(false, t0 + LINGER * 6), vec![Step::Open]);
    assert_eq!(plan.shown(Feature::Practice), Shown::Connecting);
}

#[test]
fn a_hold_is_practice_s_alone_and_goes_with_it() {
    let t0 = Instant::now();
    // A call's stream is never held: its session never ends by a hold.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Captions, t0);
    plan.started(t0);
    assert!(plan.hold_practice(true, t0).is_empty());
    assert_eq!(plan.practice_held_since(), None);
    assert!(run_until(&mut plan, t0, t0 + LINGER * 2).is_empty());
    // A practice wanted anew starts heard: the hold goes, and the session that runs hears at once.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.started(t0);
    plan.hold_practice(true, t0);
    assert_eq!(plan.want(Feature::Practice, t0 + secs(10)), vec![Step::Audio(true)]);
    assert_eq!(plan.practice_held_since(), None);
    assert!(run_until(&mut plan, t0 + secs(10), t0 + LINGER * 2).is_empty());
    // Its end forgets the hold: the session lingers as after any feature's end.
    let ends = t0 + LINGER * 3;
    plan.hold_practice(true, ends);
    assert_eq!(plan.release(Feature::Practice, ends), vec![Step::Audio(false)]);
    assert_eq!(plan.practice_held_since(), None);
    assert_eq!(plan.phase(), Phase::Lingering { until: ends + LINGER });
    // And so does the end of everything (a recording's feature stops a practice so).
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.hold_practice(true, t0);
    assert_eq!(plan.stop(), vec![Step::Terminate]);
    assert_eq!(plan.practice_held_since(), None);
    // Given up, it stays given up: hearing again is no Retry.
    let mut plan = StreamPlan::default();
    plan.want(Feature::Practice, t0);
    plan.ended(Ended::Refused, t0);
    plan.hold_practice(true, t0 + secs(1));
    assert!(run_until(&mut plan, t0 + secs(1), t0 + LINGER * 2).is_empty());
    assert!(plan.hold_practice(false, t0 + LINGER * 2).is_empty());
    assert_eq!(plan.phase(), Phase::GaveUp);
}

#[test]
fn a_practice_held_past_the_linger_ends_its_run_and_microphone_and_hearing_again_opens_a_new_run() {
    // Muted or paused, a practice kept its AssemblyAI session open with KeepAlive for as long as it stayed so. A minute
    // on, its run ends, its microphone with it; unmuted or resumed, a new run opens, the card saying it starts until
    // that one hears.
    let (app, stream, stopped) = live_practice();
    stream.hold_practice(&app, PracticeHold::Quiet, true);
    let held = Instant::now();
    assert!(stream.tick(&app, held + LINGER - secs(2), false));
    assert!(!app.log().iter().any(|l| l.starts_with("terminate")), "{:?}", app.log());
    assert!(stream.practice_mic_on());
    stream.tick(&app, held + LINGER + secs(1), false);
    assert_eq!(app.log().last(), Some(&format!("terminate {}", app.last_open())));
    assert!(stopped.load(Ordering::SeqCst) && !stream.practice_mic_on(), "its microphone stops with it");
    assert!(stream.practicing() && stream.practice_held(), "the practice goes on, held");
    let told = app.assist.lock().unwrap().clone();
    assert!(told.is_empty(), "the card hears nothing of it: {told:?}");
    // Nothing left to tick for, and nothing opens while the hold lasts.
    assert!(!stream.tick(&app, held + LINGER * 5, false));
    assert_eq!(app.opens(), 1);
    // Another reason that comes and goes leaves it held.
    stream.hold_practice(&app, PracticeHold::Voice, true);
    stream.hold_practice(&app, PracticeHold::Voice, false);
    assert_eq!(app.opens(), 1);
    // Unmuted: a new run opens, hearing, the card saying it starts until that run hears.
    stream.hold_practice(&app, PracticeHold::Quiet, false);
    assert_eq!(app.opens(), 2, "{:?}", app.log());
    assert!(app.hearing());
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting"]);
    let (stopped, _heard) = fake_mic(&stream, app.last_open());
    assert!(stream.practice_mic_on() && !stopped.load(Ordering::SeqCst));
    stream.started(&app, app.last_open());
    assert_eq!(*app.assist.lock().unwrap(), vec!["starting", "hearing"]);
    assert_eq!(stream.shown(Feature::Practice), Shown::Live);
    // Within the minute nothing of that happens: the run that runs hears at once.
    let (app, stream, _stopped) = live_practice();
    stream.hold_practice(&app, PracticeHold::Voice, true);
    stream.tick(&app, Instant::now() + LINGER / 2, false);
    stream.hold_practice(&app, PracticeHold::Voice, false);
    let told = app.assist.lock().unwrap().clone();
    assert!(app.hearing() && app.opens() == 1 && told.is_empty(), "{:?} {told:?}", app.log());
}

#[test]
fn practice_speech_is_reported_as_practice_with_its_session_never_as_dictation() {
    use desktop_lib::stt::{UsageAs, reported_as};
    // A practice's run hears with dictation's token, and its usage report names the practice and its session, so the
    // server counts it against the practice minutes.
    let practice = UsageAs { use_case: desktop_lib::stt::shared::PRACTICE_USAGE.into(), session_id: Some("01JASSISTSESSION0000000001".into()) };
    assert_eq!(reported_as("dictation", None, Some(&practice)), ("practice".to_string(), Some("01JASSISTSESSION0000000001".to_string())));
    // Every other run reports as its token's use case, with its recording's session.
    assert_eq!(reported_as("live_captions", Some("01JREC".into()), None), ("live_captions".to_string(), Some("01JREC".to_string())));
    assert_eq!(reported_as("dictation", None, None), ("dictation".to_string(), None));
    let shared = include_str!("../src/stt/shared.rs");
    let practice = &shared[shared.find("async fn open_practice_run(").unwrap()..];
    assert!(practice.contains("let practice = state.assist.practice_id();\n    let hooks = RunHooks { usage: Some(super::UsageAs { use_case: PRACTICE_USAGE.to_string(), session_id: practice.clone() }), ..hooks };"));
    // Every run of a start (each hand-over's too) reports as its token was asked for.
    let stt = include_str!("../src/stt/mod.rs");
    assert!(stt.contains("let (token_use_case, token_session) = reported_as(use_case, session_id.clone(), hooks.as_ref().and_then(|h| h.usage.as_ref()));"));
    assert!(stt.contains("RunUsage::new(self.token_use_case.clone(), self.token_session.clone(), "));
}

#[test]
fn practice_asks_its_speech_token_as_practice_with_its_session_and_a_call_keeps_its_own() {
    use desktop_lib::stt::reported_as;
    // API 2.0.0-ax: the token is asked for as the run is reported. A practice's: `practice` with its practice session.
    let stt = include_str!("../src/stt/mod.rs");
    let spec = &stt[stt.find("    fn spec(").unwrap()..];
    let spec = &spec[..spec.find("\n    }\n").unwrap()];
    assert!(spec.contains("let (token_use_case, token_session) = reported_as(use_case, session_id.clone(), hooks.as_ref().and_then(|h| h.usage.as_ref()));"));
    assert!(stt.contains("grants_for(&self.app, self.person(), &self.token_use_case, &self.channels, self.token_session.as_deref(), self.language.clone(), fallback, refused).await"));
    // Only the recording that runs as a call has a person whose names are heard: a practice is none.
    let person = &stt[stt.find("    fn person(&self)").unwrap()..];
    assert!(person[..person.find("\n    }\n").unwrap()].contains("crate::madad::after::person_of(&self.app, recording)"));
    let after = include_str!("../src/madad/after.rs");
    let person_of = &after[after.find("pub fn person_of(").unwrap()..];
    assert!(person_of[..person_of.find("\n}\n").unwrap()].contains("if hear::recorded_now(app).as_deref() != Some(recording) {\n        return None;"));
    let shared_start = &stt[stt.find("pub async fn start_shared(").unwrap()..];
    let shared_start = &shared_start[..shared_start.find("\n    }\n").unwrap()];
    assert!(shared_start.contains("let fallback = hooks.fallback;") && shared_start.contains("let mut spec = self.spec(app, use_case, channels, targets, Some(recording.clone()), session_id, language, Some(hooks));"));
    assert!(shared_start.contains("let granted = spec.grants(fallback).await.inspect_err(|e| {"));
    // Where nobody has room, what was said since the ask waits; at any other no it goes, and so does that of a start that is over.
    assert!(shared_start.contains(".filter(|_| shared::waits_with_its_sound(e) && app.state::<crate::AppState>().stream.is_current(generation)) {\n                early.kept = None;\n            }\n        })?;"));
    // A call's run has no such hooks: its token is live captions' with its recording's session, as before; dictation's
    // own start never goes through them.
    assert_eq!(reported_as("live_captions", Some("01JREC".into()), None), ("live_captions".to_string(), Some("01JREC".to_string())));
    let shared = include_str!("../src/stt/shared.rs");
    assert!(shared.contains("open_run(&app, RunHooks { generation, audio: gate, usage: None, fallback, refused_by })"));
    assert_eq!(shared.matches("usage: Some(").count(), 1, "only practice's run is asked for and reported as another use case");
    let open = &shared[shared.find("async fn open_run(").unwrap()..];
    let open = &open[..open.find("\n}\n").unwrap()];
    assert!(open.contains("start_shared(app, \"live_captions\", &channels, TARGETS, base_offset_ms, session_id, language, hooks,"));
    let single = &stt[stt.find("pub async fn start(").unwrap()..];
    let single = &single[..single.find("\n    }\n").unwrap()];
    assert!(single.contains("let mut spec = self.spec(app, use_case, channels, targets, record_turns, session_id, language, None);"), "no hooks: its own use case");
    assert!(single.contains("let granted = match spec.grants(false).await {"), "dictation's own token, never the fallback");
}

#[test]
fn a_practice_out_of_practice_time_stops_and_an_ended_one_is_parked_never_asking_for_a_second_token() {
    use desktop_lib::error::AppError;
    use desktop_lib::stt::shared::{OpenFailed, PracticeStop};
    let server = |status: u16, code: &str| AppError::Server { status, message: "server words".into(), code: Some(code.into()), retry_after_secs: None };
    // The refused run names the practice its token was asked for (`hooks.usage`'s session): that practice is the one
    // stopped, never one started since.
    let refused_for = |error: AppError| OpenFailed { error, practice: Some("01JASSISTPRACTICE000000001".into()) };
    for (refused, stop) in [(server(402, "budget_exhausted"), PracticeStop::Budget), (server(409, "session_ended"), PracticeStop::Ended)] {
        let app = Recorder::default();
        let stream = SharedStream::default();
        stream.want(&app, Feature::Practice);
        assert_eq!(app.opens(), 1);
        stream.open_failed(&app, app.last_open(), refused_for(refused));
        assert_eq!(*app.stopped.lock().unwrap(), vec![(stop, Some("01JASSISTPRACTICE000000001".to_string()))]);
        // No retry, no second token: nothing opens again, however long it waits, and the card hears no stream trouble.
        for s in [5, 30, 120, 600] {
            stream.tick(&app, Instant::now() + secs(s), false);
        }
        assert_eq!(app.opens(), 1, "{stop:?}");
        assert!(!stream.practicing(), "{stop:?}");
        assert!(app.assist.lock().unwrap().is_empty(), "{stop:?}: its own line, not \"can't hear you\"");
    }
    assert_eq!((PracticeStop::Budget.reason(), PracticeStop::Ended.reason()), ("practice_budget", "practice_parked"));
    // A run with no practice known (none running when it asked) stops the stream and names none.
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    stream.open_failed(&app, app.last_open(), server(402, "budget_exhausted"));
    assert_eq!(*app.stopped.lock().unwrap(), vec![(PracticeStop::Budget, None)]);
    // The API's other refusals (API.md, `POST /api/stt/token`) as before: the provider's failure (`502 provider_error`),
    // a timeout, the server's throttle and a lost connection are tried again; speech not set up on the server (`503
    // provider_not_configured`) gives up, its card saying so, and stops no practice.
    for (failure, what) in [
        (server(502, "provider_error"), "502 provider_error"),
        (server(408, "timeout"), "a timeout"),
        (AppError::Server { status: 429, message: "slow down".into(), code: Some("rate_limited".into()), retry_after_secs: Some(2) }, "429"),
        (AppError::Network(desktop_lib::error::NetworkFailure { kind: desktop_lib::error::Connection::Offline, detail: "offline".into() }), "a lost connection"),
    ] {
        let app = Recorder::default();
        let stream = SharedStream::default();
        stream.want(&app, Feature::Practice);
        stream.open_failed(&app, app.last_open(), refused_for(failure));
        assert!(app.stopped.lock().unwrap().is_empty(), "{what}");
        stream.tick(&app, Instant::now() + secs(120), false);
        assert!(app.opens() > 1, "{what}: tried again");
        assert!(stream.practicing(), "{what}");
    }
    let app = Recorder::default();
    let stream = SharedStream::default();
    stream.want(&app, Feature::Practice);
    stream.open_failed(&app, app.last_open(), refused_for(server(503, "provider_not_configured")));
    assert!(app.stopped.lock().unwrap().is_empty(), "the practice goes on, its card saying why it can't hear");
    for s in [5, 30, 120, 600] {
        stream.tick(&app, Instant::now() + secs(s), false);
    }
    assert_eq!(app.opens(), 1, "given up: no retry");
    assert_eq!(*app.assist.lock().unwrap(), vec!["captions_off"], "its card says speech isn't set up, so it can't hear");
    // A recording's run never reads a 402 or 409 as a practice's.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    stream.open_failed(&app, app.last_open(), server(409, "session_not_recording"));
    assert!(app.stopped.lock().unwrap().is_empty());
}

// ---- Soniox (CA-A9): a stream that has started only once Soniox took it -------------------------------------------

/// The provider of a Soniox run: its refusals are never reported (the server counts AssemblyAI's).
const SONIOX: Option<&str> = Some("soniox");

fn soniox_refusal(code: i64) -> Result<(), String> {
    Err(desktop_lib::stt::protocol::soniox_error(code, "Refused for now."))
}

/// The seconds after now at which the stream opens its next run, ticking each second as the app does.
fn next_open(stream: &SharedStream, app: &Recorder) -> u64 {
    let (from, before) = (Instant::now(), app.opens());
    for s in 1..=300 {
        stream.tick(app, from + secs(s), false);
        if app.opens() > before {
            return s;
        }
    }
    panic!("never reopened: {:?}", app.log());
}

#[test]
fn a_run_whose_one_socket_starts_and_the_other_always_drops_ends_in_captions_aren_t_available() {
    // The run's microphone socket starts (live) and the other side's drops before it starts, on every try: the
    // failures in a row still count, so the waits grow and captions say they aren't available.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let (mut shown, mut waits) = (Vec::new(), Vec::new());
    for _ in 0..5 {
        stream.started_some(&app, app.last_open());
        assert_eq!(stream.shown(Feature::Captions), Shown::Live);
        stream.session_ended(&app, app.last_open(), AAI, Err("websocket: IO error: connection reset by peer".into()));
        shown.push(stream.shown(Feature::Captions));
        if shown.len() < 5 {
            waits.push(next_open(&stream, &app));
        }
    }
    assert_eq!(waits, BACKOFF.map(|w| w.as_secs()), "the waits grow: {:?}", app.log());
    assert_eq!(shown, [Shown::Reconnecting, Shown::Reconnecting, Shown::Unavailable, Shown::Unavailable, Shown::Unavailable]);
    assert_eq!(app.opens(), 5);
}

#[test]
fn a_soniox_busy_right_after_its_setup_never_shows_live_and_its_waits_grow_starting_then_reconnecting() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    // Refused at once each time (the run never said it started): "Starting…", 2, 4, 8 then every 15 s.
    let mut waits = Vec::new();
    for _ in 0..5 {
        stream.session_ended(&app, app.last_open(), SONIOX, soniox_refusal(429));
        assert_eq!(stream.shown(Feature::Captions), Shown::Starting);
        waits.push(next_open(&stream, &app));
        assert_eq!(stream.shown(Feature::Captions), Shown::Starting, "never Live before Soniox took it");
    }
    assert_eq!(waits, [2, 4, 8, 15, 15]);
    // Soniox took one: live; busy later is a reconnect, 5, 15, 30 then every 60 s.
    stream.started(&app, app.last_open());
    assert_eq!(stream.shown(Feature::Captions), Shown::Live);
    let mut waits = Vec::new();
    for _ in 0..5 {
        stream.session_ended(&app, app.last_open(), SONIOX, soniox_refusal(503));
        assert_eq!(stream.shown(Feature::Captions), Shown::Reconnecting);
        waits.push(next_open(&stream, &app));
    }
    assert_eq!(waits, [5, 15, 30, 60, 60]);
    assert!(app.refusals.lock().unwrap().is_empty(), "Soniox's refusals are never reported");
}

#[test]
fn a_run_of_soniox_server_errors_ends_in_captions_aren_t_available() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    stream.started(&app, app.last_open());
    let mut shown = Vec::new();
    for code in [500, 502, 500, 504, 500] {
        stream.session_ended(&app, app.last_open(), SONIOX, soniox_refusal(code));
        shown.push(stream.shown(Feature::Captions));
        if shown.len() < 5 {
            next_open(&stream, &app);
        }
    }
    assert_eq!(shown[..2], [Shown::Reconnecting, Shown::Reconnecting]);
    assert_eq!(shown[2..], [Shown::Unavailable, Shown::Unavailable, Shown::Unavailable], "after three in a row");
    assert_eq!(message(Shown::Unavailable), Some(UNAVAILABLE));
}

#[test]
fn a_soniox_that_never_takes_its_stream_is_ended_by_the_open_timeout() {
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let run = app.last_open();
    let from = Instant::now();
    stream.tick(&app, from + OPEN_TIMEOUT - secs(1), false);
    assert_eq!(app.opens(), 1);
    assert_eq!(stream.shown(Feature::Captions), Shown::Connecting, "still opening: never Live without Soniox's answer");
    stream.tick(&app, from + OPEN_TIMEOUT + secs(1), false);
    assert!(app.log().iter().any(|l| l.starts_with("terminate")), "{:?}", app.log());
    assert_eq!(stream.shown(Feature::Captions), Shown::Reconnecting);
    // Its socket's end afterwards is an older run's: nothing more.
    stream.session_ended(&app, run, SONIOX, Ok(()));
    assert_eq!(stream.shown(Feature::Captions), Shown::Reconnecting);
}

#[test]
fn only_a_queued_start_s_wait_is_spread_by_up_to_three_seconds() {
    use desktop_lib::stt::shared::{QUEUE_SPREAD, queue_wait};
    assert_eq!(QUEUE_SPREAD, secs(3));
    assert_eq!(queue_wait(secs(5), 0), secs(5));
    assert_eq!(queue_wait(secs(5), 3_000), secs(8));
    assert_eq!(queue_wait(secs(5), 3_001), secs(5), "never more than the spread");
    assert_eq!(queue_wait(secs(5), u128::MAX), secs(5) + Duration::from_millis((u128::MAX % 3_001) as u64));
    let shared = include_str!("../src/stt/shared.rs");
    assert!(shared.contains("OpenFailure::Queued(wait) => plan.queued(now, queue_wait(wait, uuid::Uuid::new_v4().as_u128())),"));
    assert!(shared.contains("OpenFailure::Throttled(wait) => plan.throttled(now, wait),"), "its throttle's wait as it is");
    // Through the stream: between the server's wait and three seconds more.
    let app = Recorder::recording("rec-1");
    let stream = SharedStream::default();
    stream.want(&app, Feature::Captions);
    let busy = desktop_lib::error::AppError::Server { status: 429, message: "Busy.".into(), code: Some("streaming_busy".into()), retry_after_secs: Some(5) };
    stream.open_failed(&app, app.last_open(), busy);
    let from = Instant::now();
    stream.tick(&app, from + Duration::from_millis(4_900), false);
    assert_eq!(app.opens(), 1, "never before the server's wait");
    stream.tick(&app, from + Duration::from_millis(8_100), false);
    assert_eq!(app.opens(), 2, "and at most three seconds after it");
}

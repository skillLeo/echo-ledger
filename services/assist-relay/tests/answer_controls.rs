//! The card's answer controls during a call: the natural style, the rewrites Detailed and Humanize, and the thinking
//! level (Less, Medium, More) with each level's expected wait for the first words. Every one changes from the next
//! answer on, without a new session.

mod common;

use assist_relay::marks::unmarked;

use assist_relay::config::RelayConfig;
use assist_relay::context::{CallContext, ContextBuilder, RewriteKind, SegmentKind, Task, Transcript};
use assist_relay::domain::{HintLevel, MeetingType, ProviderKind};
use assist_relay::pack::Pack;
use assist_relay::provider::Purpose;
use assist_relay::provider::mock::{MockBehavior, mock_reply};
use assist_relay::internal::Report;
use common::*;
use serde_json::json;

const QUESTION: &str = "What is your notice period?";

fn now_block(call: &CallContext, task: Task<'_>) -> String {
    let config = RelayConfig::built_in();
    let pack = Pack::built_in();
    let context = ContextBuilder { pack: &pack, config: &config.context }.build(
        call,
        &Transcript::new(&config.context),
        task,
        assist_relay::config::TranscriptScope::Full,
    );
    context.segments.iter().find(|s| s.kind == SegmentKind::Now).unwrap().text.clone()
}

#[test]
fn the_natural_style_is_a_hint_level_with_its_own_rules() {
    let level: HintLevel = serde_json::from_value(json!("natural")).unwrap();
    assert_eq!(level, HintLevel::Natural);
    let mut call = CallContext::default();
    call.brief.meeting_type = MeetingType::Interview;
    call.hint_level = Some(HintLevel::Natural);
    let now = now_block(&call, Task::Answer { turn_id: Some("o-1"), text: QUESTION, partial: false });
    assert!(now.contains("Style: natural."), "{now}");
    let rules = Pack::built_in().system_rules().to_owned();
    for needed in ["natural: the voice and the length above", "at most 45 words", "Start with the answer itself.", "such as lists, headings, bold", "great question", "furthermore"] {
        assert!(rules.contains(needed), "system rules lack {needed:?}");
    }
}

#[test]
fn every_style_is_short_enough_to_read_in_about_five_seconds() {
    let rules = Pack::built_in().system_rules().to_owned();
    assert!(rules.contains("at most 20 words"), "the first line can be said at once");
    assert!(rules.contains("at most 2 short points"));
    assert!(rules.contains("At most 35 words in all"));
    assert!(rules.contains("at most 45 words"), "the natural style too");
    let mut call = CallContext::default();
    call.brief.meeting_type = MeetingType::Boss;
    call.hint_level = Some(HintLevel::Full);
    let now = now_block(&call, Task::Answer { turn_id: Some("o-1"), text: QUESTION, partial: false });
    assert!(now.contains("Style: full.") && now.contains("in the full style of the rules"), "{now}");
}

#[test]
fn detailed_and_humanize_rewrite_the_whole_answer_in_their_own_shape() {
    // At a classic level, More detail keeps its bullets.
    let full = CallContext { hint_level: Some(HintLevel::Full), ..CallContext::default() };
    let detailed = now_block(&full, Task::Rewrite { kind: RewriteKind::Detailed, question: QUESTION, previous: "One month." });
    assert!(detailed.contains("do not output SKIP") && detailed.contains("at most 4 lines that start with") && detailed.contains("At most 70 words"), "{detailed}");
    // In the natural style, the default, it is spoken sentences.
    let natural = now_block(&CallContext::default(), Task::Rewrite { kind: RewriteKind::Detailed, question: QUESTION, previous: "One month." });
    assert!(natural.contains("4 to 6 spoken sentences") && !natural.contains("start with \"- \""), "{natural}");
    let humanize = now_block(&full, Task::Rewrite { kind: RewriteKind::Humanize, question: QUESTION, previous: "One month." });
    assert!(humanize.contains("natural spoken voice") && humanize.contains("no stock phrases"), "{humanize}");
}

#[tokio::test(start_paused = true)]
async fn detailed_and_humanize_replace_the_card() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-controls-rewrite"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let first = s.until("suggestion_end").await;
    let first_id = first[0]["suggestion_id"].as_str().unwrap().to_owned();
    for (message, kind, purpose) in [
        (json!({"type": "detailed", "suggestion_id": first_id}), "detailed", Purpose::Detailed),
        (json!({"type": "humanize"}), "humanize", Purpose::Humanize),
    ] {
        tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
        s.send(message).await;
        let seen = s.until("suggestion_end").await;
        let id = seen[0]["suggestion_id"].as_str().unwrap();
        assert_eq!(seen[0]["kind"], kind);
        assert!(seen[0]["replaces"].is_string(), "{kind} replaces the answer on the card");
        assert_eq!(text_of(&seen, id), unmarked(&mock_reply(purpose, QUESTION)), "{kind}");
    }
}

#[tokio::test(start_paused = true)]
async fn ready_names_the_thinking_level_and_one_wait_for_every_level() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-thinking-ready"));
    let ready = s.next().await;
    assert_eq!(ready["type"], "ready");
    let thinking = &ready["thinking"];
    assert_eq!(thinking["level"], "less", "Less until the app says otherwise");
    assert_eq!(thinking["model"], "claude-haiku-5-5", "the mode's model");
    // Live answers never think, so every level waits as long as Less.
    assert_eq!(thinking["first_words_ms"], json!({"less": 800, "medium": 800, "more": 800, "measured": false}));
}

/// The options of every request to the Anthropic mock but the warm-ups, in order.
fn anthropic_options(h: &Harness) -> Vec<toml::Table> {
    let mock = h.mock(ProviderKind::Anthropic);
    mock.requests().iter().zip(mock.options()).filter(|((_, purpose), _)| *purpose != Purpose::Warm).map(|(_, options)| options).collect()
}

#[tokio::test(start_paused = true)]
async fn every_answer_and_rewrite_runs_on_haiku_at_low_effort_whatever_the_level_and_mode() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-thinking-switch"));
    assert_eq!(s.next().await["type"], "ready");
    // Deep asks for Sonnet; the fast lane still answers on Haiku.
    s.send(json!({"type": "context_update", "settings": {"mode": "deep"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;

    // An older app still sends the level: it is taken and told back, and it changes nothing in the request.
    s.send(json!({"type": "context_update", "settings": {"thinking": "more"}})).await;
    let told = s.next().await;
    assert_eq!((told["type"].as_str(), told["level"].as_str()), (Some("thinking"), Some("more")), "{told}");
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "context_update", "settings": {"thinking": "medium"}})).await;
    assert_eq!(s.next().await["level"], "medium");
    s.send(json!({"type": "shorter"})).await;
    s.until("suggestion_end").await;

    let options = anthropic_options(&h);
    assert_eq!(options.len(), 3);
    let plain = RelayConfig::built_in().model("claude-haiku-5-5").unwrap().options.clone();
    for (i, sent) in options.iter().enumerate() {
        assert_eq!(sent, &plain, "request {i}: Haiku's plain options (effort low, thinking disabled)");
    }
    assert!(h.mock(ProviderKind::Anthropic).requests().iter().all(|(model, _)| model == "claude-haiku-5-5"), "the fast lane in every mode");
}

#[tokio::test(start_paused = true)]
async fn the_wait_is_the_measured_median_for_every_level_and_survives_a_new_session() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-thinking-measure"));
    assert_eq!(s.next().await["type"], "ready");
    // Measured at whatever level the card shows: every level runs the same.
    s.send(json!({"type": "context_update", "settings": {"thinking": "more"}})).await;
    let questions = ["What is your notice period?", "When can you start?", "Do you know Kotlin?", "Can you relocate?", "Why this role?"];
    for (i, question) in questions.iter().enumerate() {
        s.send(final_turn(&format!("o-{i}"), "other", question)).await;
        s.until("suggestion_end").await;
        s.send(final_turn(&format!("m-{i}"), "me", "Sure, that works for me.")).await;
    }
    // The next session of anyone reads what this one measured.
    let mut next = h.connect(claims("s-thinking-measure-2"));
    let ready = next.next().await;
    let waits = &ready["thinking"]["first_words_ms"];
    let less = waits["less"].as_u64().unwrap();
    assert!((340..=420).contains(&less), "the mocked Haiku's 350 ms first token, measured: {waits}");
    assert_eq!((waits["medium"].as_u64(), waits["more"].as_u64(), waits["measured"].as_bool()), (Some(less), Some(less), Some(true)), "{waits}");
}

#[tokio::test(start_paused = true)]
async fn a_new_mode_tells_its_models_waits() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-thinking-mode"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "deep", "thinking": "more"}})).await;
    let seen = s.drain(std::time::Duration::from_millis(50)).await;
    let thinking = of_type(&seen, "thinking");
    assert_eq!(thinking.len(), 1, "one thinking message for the two changes: {seen:?}");
    assert_eq!((thinking[0]["level"].as_str(), thinking[0]["model"].as_str()), (Some("more"), Some("claude-sonnet-5-5")));
}

#[test]
fn a_setting_this_relay_does_not_know_is_left_out_and_the_rest_of_the_update_applies() {
    let message: assist_relay::protocol::ClientMessage = serde_json::from_value(json!({
        "type": "context_update", "seq": 1,
        "brief": {"meeting_type": "interview", "title": "Backend role"},
        "settings": {"thinking": "max", "hint_level": "poetic", "mode": "fast"},
    }))
    .expect("the frame is taken");
    let assist_relay::protocol::ClientMessage::ContextUpdate(update) = message else { panic!("a context_update") };
    assert!(update.brief.is_some(), "the brief still applies");
    let settings = update.settings.unwrap();
    assert_eq!((settings.thinking, settings.hint_level), (None, None), "unknown values are left out");
    assert_eq!(settings.mode, Some(assist_relay::domain::Mode::Fast), "the known ones are kept");
}

#[tokio::test(start_paused = true)]
async fn an_update_with_an_unknown_setting_is_not_refused() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-lenient"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "brief": {"meeting_type": "boss", "title": "Weekly"}, "settings": {"thinking": "max", "hint_level": "poetic"}})).await;
    let seen = s.drain(std::time::Duration::from_millis(200)).await;
    assert!(of_type(&seen, "error").is_empty(), "{seen:?}");
}

#[tokio::test(start_paused = true)]
async fn rewrites_go_one_at_a_time_and_at_least_1_5_s_apart() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-rewrite-gap"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "regenerate"})).await;
    s.send(json!({"type": "regenerate"})).await;
    let refused = s.until("error").await;
    let error = refused.last().unwrap();
    assert_eq!((error["code"].as_str(), error["retry"].as_bool()), (Some("rate_limited"), Some(true)), "one in flight: {refused:?}");
    s.until("suggestion_end").await;
    s.send(json!({"type": "shorter"})).await;
    let soon = s.next().await;
    assert_eq!(soon["code"], "rate_limited", "too soon after the last: {soon}");
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "shorter"})).await;
    let later = s.until("suggestion_end").await;
    assert!(of_type(&later, "error").is_empty() && later[0]["kind"] == "shorter", "{later:?}");
    let rewrites = h.mock(ProviderKind::Anthropic).requests().iter().filter(|(_, p)| matches!(p, Purpose::Regenerate | Purpose::Shorter)).count();
    assert_eq!(rewrites, 2, "the refused presses never reached a model");
}

#[tokio::test(start_paused = true)]
async fn the_fast_lane_keeps_its_output_room_at_every_level_and_a_slow_first_word_is_hedged() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-thinking-room"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "context_update", "settings": {"thinking": "more"}})).await;
    s.next().await;
    // At More, a first word after 4 s is as late as at Less (Haiku's own timeout is 2.5 s): the fallback answers.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Late(std::time::Duration::from_millis(4000)));
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(seen.last().unwrap()["model"], "openai/gpt-oss-120b", "{seen:?}");
    let mock = h.mock(ProviderKind::Anthropic);
    let outputs: Vec<u32> =
        mock.requests().iter().zip(mock.outputs()).filter(|((_, p), _)| *p != Purpose::Warm).map(|(_, o)| o).collect();
    assert_eq!(outputs, [1120, 1120], "a live answer's cap and the room, at every level");
}

/// The output caps of the requests a session made to the Anthropic mock (warm-ups left out), in order.
fn anthropic_outputs(h: &Harness) -> Vec<u32> {
    let mock = h.mock(ProviderKind::Anthropic);
    mock.requests().iter().zip(mock.outputs()).filter(|((_, p), _)| *p != Purpose::Warm).map(|(_, o)| o).collect()
}

#[tokio::test(start_paused = true)]
async fn each_kind_of_answer_has_its_own_output_cap() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-caps"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    for kind in ["shorter", "detailed", "regenerate", "formal", "humanize"] {
        tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
        s.send(json!({"type": kind})).await;
        s.until("suggestion_end").await;
    }
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "translate", "language": "urdu"})).await;
    s.until("suggestion_end").await;
    s.send(json!({"type": "help_now"})).await;
    s.until("suggestion_end").await;
    assert_eq!(anthropic_outputs(&h), [1120, 1120, 1350, 1120, 1120, 1120, 1200, 1120], "answer, the rewrites, Explain in Urdu, help now: each its cap and the room of 1000");

    // The language-help line gets room of its own.
    s.send(json!({"type": "context_update", "settings": {"language_help": "urdu"}})).await;
    s.send(final_turn("o-2", "other", "When could you start?")).await;
    s.until("suggestion_end").await;
    assert_eq!(anthropic_outputs(&h).last(), Some(&1200), "1120, and 80 for the Urdu line");
}

#[tokio::test(start_paused = true)]
async fn a_first_word_that_never_came_counts_at_its_timeout() {
    // Without the hedge, so the first word really never comes.
    let mut config = RelayConfig::built_in();
    config.routes.hedge_after_ms = 0;
    let h = harness(config);
    let mut s = h.connect(claims("s-timeouts-count"));
    assert_eq!(s.next().await["type"], "ready");
    // Five different short questions (the same one again within seconds keeps its answer on the card; a hard one would
    // also go to the upgrade model).
    let questions = ["What is your notice period?", "When can you start?", "Do you know Kotlin?", "Can you relocate?", "Are you free on Monday?"];
    for (i, question) in questions.iter().enumerate() {
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Stall);
        s.send(final_turn(&format!("o-{i}"), "other", question)).await;
        s.until("suggestion_end").await;
        s.send(final_turn(&format!("m-{i}"), "me", "Sure.")).await;
    }
    let mut next = h.connect(claims("s-timeouts-count-2"));
    let waits = next.next().await["thinking"]["first_words_ms"].clone();
    assert_eq!(waits["less"], 2500, "Haiku's 2.5 s timeout, never a better-looking median: {waits}");
}

#[tokio::test(start_paused = true)]
async fn detailed_and_humanize_are_billed_as_regenerate_until_the_server_takes_them() {
    for (kinds, billed) in [(None, "regenerate"), (Some(vec!["regenerate".to_owned(), "detailed".to_owned()]), "detailed")] {
        let mut config = RelayConfig::built_in();
        config.usage_kinds = kinds;
        let h = harness(config);
        let mut s = h.connect(claims("s-usage-kind"));
        assert_eq!(s.next().await["type"], "ready");
        s.send(final_turn("o-1", "other", QUESTION)).await;
        s.until("suggestion_end").await;
        tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
        s.send(json!({"type": "detailed"})).await;
        let seen = s.until("suggestion_end").await;
        assert_eq!(seen[0]["kind"], "detailed", "the card still sees what it asked for");
        let id = seen[0]["suggestion_id"].as_str().unwrap().to_owned();
        tokio::time::sleep(std::time::Duration::from_millis(50)).await;
        let kind = h.reports.reports().iter().find_map(|r| match r {
            Report::Usage(u) if u.suggestion_id == id => Some(u.kind.as_str()),
            _ => None,
        });
        assert_eq!(kind, Some(billed));
    }
}

#[tokio::test(start_paused = true)]
async fn a_fallback_answers_without_reasoning_within_the_same_cap() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-fallback-level"));
    assert_eq!(s.next().await["type"], "ready");
    // Haiku never answers; meanwhile the card switches to More.
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Stall);
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.send(json!({"type": "context_update", "settings": {"thinking": "more"}})).await;
    let seen = s.until("suggestion_end").await;
    assert_eq!(seen.last().unwrap()["model"], "openai/gpt-oss-120b", "the fallback answered");
    let groq = h.mock(ProviderKind::Groq);
    let options = groq.options();
    let last = options.last().unwrap();
    assert_eq!(last["reasoning_effort"].as_str(), Some("low"), "the model's lowest reasoning, whatever the level: {last:?}");
    assert_eq!(groq.outputs().last().copied(), Some(1120), "the answer's cap and room, within what was held back for it");
}

/// What a model wrote when it ignored the natural style, and the plain paragraph the card shows instead.
const MARKDOWN: &str = "## Notice period\n- **One month**, as I said\n- I could start on **1 March**\nSay next: when would you like me to start?";
const MADE_PLAIN: &str = "Notice period. One month, as I said. I could start on 1 March. When would you like me to start?";
const PLAIN: &str = "Right, so it's one month, as I said. I could start on the first of March, if that works for you.";

/// One answer at hint level `hint` in `mode`, the model scripted to write `reply`: the card's text.
async fn card_text(mode: &str, hint: &str, reply: &str) -> String {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims(&format!("s-plain-{mode}-{hint}-{}", reply.len())));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "brief": {"meeting_type": "interview", "title": "Backend role"},
                  "settings": {"mode": mode, "hint_level": hint}}))
        .await;
    s.drain(std::time::Duration::from_millis(100)).await;
    // The draft and, for a hard question in Balanced, its upgrade: both wrote the same.
    for _ in 0..2 {
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.to_owned()));
    }
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let start = of_type(&seen, "suggestion_start");
    assert_eq!(start[0]["mode"], mode, "{seen:?}");
    text_of(&seen, start[0]["suggestion_id"].as_str().unwrap())
}

#[tokio::test(start_paused = true)]
async fn a_natural_answer_reaches_the_card_as_plain_sentences_on_every_tier() {
    for mode in ["fast", "balanced", "deep", "max"] {
        let text = card_text(mode, "natural", MARKDOWN).await;
        assert_eq!(text, MADE_PLAIN, "{mode}");
        assert!(assist_relay::eval::score::markdown_in(&text).is_empty(), "{mode}: {text:?}");
    }
}

#[tokio::test(start_paused = true)]
async fn a_natural_answer_that_followed_the_instruction_is_shown_as_it_is() {
    for mode in ["fast", "balanced", "deep", "max"] {
        assert_eq!(card_text(mode, "natural", PLAIN).await, PLAIN, "{mode}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_other_levels_keep_their_bullets() {
    for hint in ["keywords", "outline", "full"] {
        assert_eq!(card_text("fast", hint, MARKDOWN).await, MARKDOWN, "{hint}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_humanize_rewrite_is_plain_at_every_level_and_detailed_keeps_its_bullets_at_a_classic_level() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-plain-humanize"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"hint_level": "full"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    for (message, expected) in [(json!({"type": "humanize"}), MADE_PLAIN), (json!({"type": "detailed"}), MARKDOWN)] {
        tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
        h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(MARKDOWN.to_owned()));
        s.send(message.clone()).await;
        let seen = s.until("suggestion_end").await;
        let id = of_type(&seen, "suggestion_start")[0]["suggestion_id"].as_str().unwrap().to_owned();
        assert_eq!(text_of(&seen, &id), expected, "{message}");
    }
}

#[test]
fn the_natural_style_is_asked_for_first_in_every_meeting_type_and_mode() {
    let rules = Pack::built_in().system_rules().to_owned();
    let natural = rules.find("natural: the voice and the length above").expect("the styles name the natural style");
    assert!(natural < rules.find("keywords: no sentences").unwrap(), "before the older shapes");
    assert!(rules.contains("The natural style never does."));
    for meeting in [MeetingType::Interview, MeetingType::Boss, MeetingType::ExistingClient, MeetingType::NewClient, MeetingType::General] {
        for scope in [assist_relay::config::TranscriptScope::Recent, assist_relay::config::TranscriptScope::Full] {
            let mut call = CallContext::default();
            call.brief.meeting_type = meeting;
            call.hint_level = Some(HintLevel::Natural);
            let config = RelayConfig::built_in();
            let pack = Pack::built_in();
            let context = ContextBuilder { pack: &pack, config: &config.context }.build(
                &call,
                &Transcript::new(&config.context),
                Task::Answer { turn_id: Some("o-1"), text: QUESTION, partial: false },
                scope,
            );
            assert!(context.plain, "{meeting:?}");
            let now = &context.segments.iter().find(|s| s.kind == SegmentKind::Now).unwrap().text;
            let style = now.find("Style: natural.").expect(now);
            let task = now.find("Task: Answer the question as Me, following the rules").expect(now);
            assert!(style < task && now.contains("2 to 4 key words in ⟦ ⟧"), "{meeting:?}: {now}");
            call.hint_level = Some(HintLevel::Full);
            let full = now_block(&call, Task::Answer { turn_id: Some("o-1"), text: QUESTION, partial: false });
            assert!(!full.contains("key words in ⟦ ⟧"), "{meeting:?}: only the natural style gets the marks");
        }
    }
    let call = CallContext { hint_level: Some(HintLevel::Natural), ..CallContext::default() };
    let again = now_block(&call, Task::Rewrite { kind: RewriteKind::Regenerate, question: QUESTION, previous: "One month." });
    assert!(again.contains("Write a different answer") && again.contains("at most 45 words") && !again.contains("**"), "{again}");
}

#[tokio::test(start_paused = true)]
async fn the_fallback_models_answer_is_made_plain_too() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-plain-fallback"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "fast", "hint_level": "natural"}})).await;
    s.drain(std::time::Duration::from_millis(100)).await;
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Fail(assist_relay::provider::ProviderError::Unavailable));
    h.mock(ProviderKind::Groq).push(MockBehavior::Reply(MARKDOWN.to_owned()));
    s.send(final_turn("o-1", "other", QUESTION)).await;
    let seen = s.until("suggestion_end").await;
    let id = of_type(&seen, "suggestion_start").last().unwrap()["suggestion_id"].as_str().unwrap().to_owned();
    assert_eq!(text_of(&seen, &id), MADE_PLAIN, "{seen:?}");
}

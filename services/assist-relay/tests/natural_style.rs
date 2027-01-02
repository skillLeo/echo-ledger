//! The natural style (contract 1.9.0-t, pack 1.2.0, kept in pack 2.1.0): what every live answer sounds like by default. Spoken words Me
//! can say as they are: the point first, short sentences, key words marked, no question back, nothing invented, in
//! the session's answer language. And the variants the card asks for: Shorter, More detail, Go deeper, Professional
//! tone, Simple English, Explain in Urdu.

mod common;

use assist_relay::config::{RelayConfig, TranscriptScope};
use assist_relay::context::{CallContext, ContextBuilder, RewriteKind, SegmentKind, Task, Transcript};
use assist_relay::domain::{AnswerLanguage, HintLevel, MeetingType};
use assist_relay::pack::Pack;

const QUESTION: &str = "What do you know about the Laravel scheduler?";

fn context(call: &CallContext, task: Task<'_>) -> assist_relay::context::Context {
    let config = RelayConfig::built_in();
    let pack = Pack::built_in();
    ContextBuilder { pack: &pack, config: &config.context }.build(call, &Transcript::new(&config.context), task, TranscriptScope::Full)
}

fn now(call: &CallContext, task: Task<'_>) -> String {
    context(call, task).segments.iter().find(|s| s.kind == SegmentKind::Now).unwrap().text.clone()
}

fn answer() -> Task<'static> {
    Task::Answer { turn_id: Some("o-1"), text: QUESTION, partial: false }
}

fn rewrite(kind: RewriteKind) -> Task<'static> {
    Task::Rewrite { kind, question: QUESTION, previous: "I use the ⟦scheduler⟧ for timed jobs, like a nightly report." }
}

#[test]
fn natural_is_the_default_style_of_every_meeting_type() {
    let pack = Pack::built_in();
    for meeting in [MeetingType::Interview, MeetingType::Boss, MeetingType::ExistingClient, MeetingType::NewClient, MeetingType::General] {
        assert_eq!(pack.template(meeting).default_hint_level, HintLevel::Natural, "{meeting:?}");
        let call = CallContext { brief: assist_relay::protocol::Brief { meeting_type: meeting, ..Default::default() }, ..CallContext::default() };
        let built = context(&call, answer());
        assert!(built.plain, "{meeting:?}: an app that names no style gets the natural one, made plain");
        assert!(now(&call, answer()).contains("Style: natural."), "{meeting:?}");
    }
    assert_eq!((pack.version.as_str(), pack.contract.as_str()), ("2.2.0", "1.9.0-u"));
}

#[test]
fn the_natural_rules_say_how_a_person_speaks_and_never_script_a_filler() {
    let rules = Pack::built_in().system_rules().to_owned();
    for needed in [
        "Start with the answer itself.",
        "8 to 14 words",
        "common everyday words",
        "contractions",
        "one idea each",
        "we only for work Me's team did together",
        "Mark 2 to 4 key words",
        "⟦queued jobs⟧",
        "such as lists, headings, bold, italics",
        "do not end with a question to Them",
        "\"Does Thursday work?\"",
        "great question",
        "as an AI, delve, leverage as a verb",
        "furthermore",
        "in conclusion",
        "Never write a refusal and never lecture Me or Them.",
        "Speak in the first person only about what the CV, the brief or the call shows Me did",
        "I haven't used X in production, but I've used Y, which is similar.",
        "<language>",
        "Roman Urdu is Urdu written in English letters",
    ] {
        assert!(rules.contains(needed), "the system rules lack {needed:?}");
    }
    for scripted in ["Hmm, yeah, so", "thinking-aloud", "Right, I'd say"] {
        assert!(!rules.contains(scripted), "the rules still script {scripted:?}");
    }
    // The honesty rules stay as they were.
    for kept in ["Never invent experience, skills, numbers, dates, clients, results or promises.", "Never suggest a line that would mislead Them.", "When an answer needs a fact you do not have, suggest an honest line instead"] {
        assert!(rules.contains(kept), "{kept:?}");
    }
}

#[test]
fn every_template_asks_for_the_natural_style_before_the_other_shapes() {
    for meeting in [MeetingType::Interview, MeetingType::Boss, MeetingType::ExistingClient, MeetingType::NewClient, MeetingType::General] {
        let call = CallContext { brief: assist_relay::protocol::Brief { meeting_type: meeting, ..Default::default() }, ..CallContext::default() };
        let now = now(&call, answer());
        let style = now.find("Style: natural.").expect(&now);
        assert!(style < now.find("Task: Answer the question as Me").unwrap(), "{meeting:?}");
        assert!(now.contains("2 to 4 key words in ⟦ ⟧"), "{meeting:?}: {now}");
    }
}

#[test]
fn the_answer_language_follows_the_session_and_english_says_nothing_extra() {
    let mut call = CallContext { hint_level: Some(HintLevel::Natural), ..CallContext::default() };
    assert!(now(&call, answer()).contains("Answer language: English."), "English is the default");
    call.answer_language = AnswerLanguage::RomanUrdu;
    let roman = now(&call, answer());
    assert!(roman.contains("Answer language: Roman Urdu. Language help: off."), "{roman}");
    call.answer_language = AnswerLanguage::Urdu;
    assert!(now(&call, answer()).contains("Answer language: Urdu"));
    // A rewrite keeps the language: a Roman Urdu answer is made shorter in Roman Urdu.
    call.answer_language = AnswerLanguage::RomanUrdu;
    let shorter = now(&call, rewrite(RewriteKind::Shorter));
    assert!(shorter.contains("Answer language: Roman Urdu.") && !shorter.contains("English."), "{shorter}");
}

#[test]
fn each_variant_asks_for_its_own_length_in_the_natural_style() {
    let call = CallContext { hint_level: Some(HintLevel::Natural), ..CallContext::default() };
    for (kind, needed) in [
        (RewriteKind::Regenerate, vec!["a different answer", "at most 45 words"]),
        (RewriteKind::Shorter, vec!["one or two full spoken sentences", "at most 20 words"]),
        (RewriteKind::Detailed, vec!["4 to 6 spoken sentences", "at most 90 words", "one concrete example"]),
        (RewriteKind::Deeper, vec!["Go deeper", "at most 160 words", "the brief, the documents and the project memory", "Code:"]),
        (RewriteKind::Formal, vec!["formal setting", "the same length or shorter"]),
        (RewriteKind::Simpler, vec!["Simple English", "at most 12 words", "at most 45 words"]),
        (RewriteKind::Humanize, vec!["natural spoken voice", "the direct answer first", "at most 45 words"]),
    ] {
        let now = now(&call, rewrite(kind));
        for phrase in needed {
            assert!(now.contains(phrase), "{kind:?} lacks {phrase:?}: {now}");
        }
        assert!(now.contains("do not output SKIP"), "{kind:?}");
        assert!(!now.contains("Hmm"), "{kind:?} scripts a filler: {now}");
        assert!(now.contains("2 to 4 key words in ⟦ ⟧") || kind == RewriteKind::Shorter && now.contains("key words in ⟦ ⟧"), "{kind:?}: {now}");
    }
    // Explain in Urdu is for Me to read, as before: lines in Urdu, then the English line to say.
    let translate = now(&call, rewrite(RewriteKind::Translate(assist_relay::domain::LanguageHelp::Urdu)));
    assert!(translate.contains("starts with Urdu:") && translate.contains("starts with Say:"), "{translate}");
}

#[test]
fn the_natural_variants_reach_the_card_as_plain_sentences_and_go_deeper_keeps_its_code() {
    let natural = CallContext { hint_level: Some(HintLevel::Natural), ..CallContext::default() };
    for kind in [RewriteKind::Regenerate, RewriteKind::Shorter, RewriteKind::Detailed, RewriteKind::Formal, RewriteKind::Simpler, RewriteKind::Humanize] {
        assert!(context(&natural, rewrite(kind)).plain, "{kind:?}");
    }
    assert!(!context(&natural, rewrite(RewriteKind::Deeper)).plain, "its code block keeps its lines");
    assert!(!context(&natural, rewrite(RewriteKind::Translate(assist_relay::domain::LanguageHelp::Urdu))).plain);
    // The classic styles keep their shapes; Simple English is always the natural style.
    let outline = CallContext { hint_level: Some(HintLevel::Outline), ..CallContext::default() };
    assert!(!context(&outline, rewrite(RewriteKind::Detailed)).plain && !context(&outline, rewrite(RewriteKind::Shorter)).plain);
    assert!(context(&outline, rewrite(RewriteKind::Simpler)).plain);
    let shorter = now(&outline, rewrite(RewriteKind::Shorter));
    assert!(shorter.contains("at most one line that starts with \"- \""), "{shorter}");
}

// -----------------------------------------------------------------------------------------------------------------
// Through a session: the marks, the answer as a whole, the variants, the answer language.
// -----------------------------------------------------------------------------------------------------------------

use assist_relay::domain::ProviderKind;
use assist_relay::provider::{MockBehavior, Purpose};
use common::*;
use serde_json::json;

const MARKED: &str = "I use Laravel's ⟦scheduler⟧ for timed jobs, like a nightly report. Slow API calls go into ⟦queued jobs⟧.";
const UNMARKED: &str = "I use Laravel's scheduler for timed jobs, like a nightly report. Slow API calls go into queued jobs.";

async fn answered(h: &Harness, s: &mut Driver, turn: &str, reply: &str) -> Vec<serde_json::Value> {
    h.mock(ProviderKind::Anthropic).push(MockBehavior::Reply(reply.to_owned()));
    // A question of its own each time: the same words again within seconds keep the answer on the card.
    let question = if turn == "o-1" { QUESTION } else { "How do you keep slow API calls from blocking the page?" };
    s.send(final_turn(turn, "other", question)).await;
    s.until("suggestion_end").await
}

#[tokio::test(start_paused = true)]
async fn ready_lists_the_rewrites_and_the_key_word_marks_this_relay_takes() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-ready-rewrites"));
    let ready = s.next().await;
    assert_eq!(ready["rewrites"], json!(["regenerate", "shorter", "detailed", "deeper", "formal", "simpler", "humanize", "translate"]));
    assert_eq!(ready["key_words"], true);
}

#[tokio::test(start_paused = true)]
async fn an_older_app_gets_the_words_without_marks_and_a_new_one_with_them() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-marks"));
    assert_eq!(s.next().await["type"], "ready");
    let seen = answered(&h, &mut s, "o-1", MARKED).await;
    let id = seen[0]["suggestion_id"].as_str().unwrap();
    assert_eq!(text_of(&seen, id), UNMARKED, "an app that never asked: no marks on the card");
    let end = seen.last().unwrap();
    assert_eq!((end["text"].as_str(), end["key_words"].clone()), (Some(UNMARKED), json!(["scheduler", "queued jobs"])), "{end}");
    assert!(end.get("code").is_none());

    s.send(json!({"type": "context_update", "settings": {"key_words": "marked"}})).await;
    let seen = answered(&h, &mut s, "o-2", MARKED).await;
    let id = seen[0]["suggestion_id"].as_str().unwrap();
    assert_eq!(text_of(&seen, id), MARKED, "the card tints them");
    assert_eq!(seen.last().unwrap()["text"], UNMARKED, "Copy copies the words without marks");
    // The server's report shows the words, never the marks.
    tokio::time::sleep(std::time::Duration::from_millis(20)).await;
    let texts: Vec<String> = h.reports.reports().iter().filter_map(|r| match r {
        assist_relay::internal::Report::Suggestion(t) => Some(t.text.clone()),
        _ => None,
    }).collect();
    assert_eq!(texts, [UNMARKED, UNMARKED]);
}

#[tokio::test(start_paused = true)]
async fn a_cancelled_suggestion_ends_without_the_whole_answer() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-marks-cancel"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.send(json!({"type": "cancel"})).await;
    let end = s.until("suggestion_end").await.pop().unwrap();
    assert_eq!(end["status"], "cancelled");
    assert!(end.get("text").is_none() && end.get("key_words").is_none(), "{end}");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_takes_a_stronger_model_where_the_plan_allows_and_splits_off_its_code() {
    // Ultra in Balanced: Go deeper runs on the Deep mode's model, Haiku is its fallback, with 900 tokens of room to
    // show and 2048 more to think in.
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-deeper"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "deeper"})).await;
    let seen = s.until("suggestion_end").await;
    let start = &seen[0];
    assert_eq!((start["kind"].as_str(), start["model"].as_str()), (Some("deeper"), Some("claude-sonnet-5-5")), "{start}");
    assert!(start["replaces"].is_string());
    let end = seen.last().unwrap();
    assert_eq!(end["code"], "$schedule->job(new SendInvoices)->dailyAt('02:00');", "{end}");
    assert!(!end["text"].as_str().unwrap().contains("Code:"), "{end}");
    let sonnet = h.mock(ProviderKind::Anthropic);
    let deeper = sonnet.requests().iter().zip(sonnet.outputs()).find(|((_, p), _)| *p == Purpose::Deeper).map(|((m, _), o)| (m.clone(), o));
    assert_eq!(deeper, Some(("claude-sonnet-5-5".to_owned(), 900 + 2048)));
}

#[tokio::test(start_paused = true)]
async fn go_deeper_on_light_stays_on_the_fast_model_with_more_room() {
    // A plan with Go deeper, Light chosen (Free has no Go deeper at all: tests/budget.rs).
    let h = harness(RelayConfig::built_in());
    let mut token = claims("s-deeper-fast");
    token.modes = vec![assist_relay::domain::Mode::Fast, assist_relay::domain::Mode::Balanced];
    token.plan = assist_relay::domain::Plan::Pro;
    let mut s = h.connect(token);
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "fast", "deeper": "light"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "deeper"})).await;
    let seen = s.until("suggestion_end").await;
    let start = of_type(&seen, "suggestion_start")[0].clone();
    assert_eq!((start["kind"].as_str(), start["model"].as_str()), (Some("deeper"), Some("claude-haiku-5-5")));
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1900), "900, and the room for a fast model that thinks");
}

#[tokio::test(start_paused = true)]
async fn simple_english_is_a_rewrite_of_its_own_and_the_older_names_still_work() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-simpler"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    for (kind, purpose) in [("simpler", Purpose::Simpler), ("humanize", Purpose::Humanize), ("regenerate", Purpose::Regenerate), ("formal", Purpose::Formal)] {
        tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
        s.send(json!({"type": kind})).await;
        let seen = s.until("suggestion_end").await;
        assert_eq!(seen[0]["kind"], kind);
        assert_eq!(h.mock(ProviderKind::Anthropic).requests().last().map(|(_, p)| *p), Some(purpose), "{kind}");
    }
}

#[tokio::test(start_paused = true)]
async fn the_answer_language_reaches_the_prompt_and_gives_a_roman_urdu_answer_room() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-answer-language"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"answer_language": "roman_urdu"}})).await;
    s.send(final_turn("o-1", "other", "Laravel scheduler ke baare mein kya jaante hain?")).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1180), "1120, and 60 for Roman Urdu");
    // A value this relay doesn't know is left out; the language stays.
    s.send(json!({"type": "context_update", "settings": {"answer_language": "klingon"}})).await;
    assert!(s.drain(std::time::Duration::from_millis(50)).await.iter().all(|m| m["type"] != "error"));
}

#[tokio::test(start_paused = true)]
async fn an_answer_in_urdu_or_arabic_script_gets_room_for_its_letters_and_so_do_its_rewrites() {
    let h = harness(RelayConfig::built_in());
    let mut s = h.connect(claims("s-answer-urdu"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"answer_language": "urdu"}})).await;
    s.send(final_turn("o-1", "other", "آپ کا نوٹس پیریڈ کتنا ہے؟")).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1270), "1120, and 150 for Urdu script (about a token a letter)");
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "shorter"})).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1270), "Shorter in Urdu: 1120 and 150");
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "detailed"})).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1500), "More detail in Urdu: 1350 and 150");
    s.send(json!({"type": "context_update", "settings": {"answer_language": "arabic"}})).await;
    s.send(final_turn("o-2", "other", "متى يمكنك البدء؟")).await;
    s.until("suggestion_end").await;
    assert_eq!(h.mock(ProviderKind::Anthropic).outputs().last(), Some(&1270), "Arabic script too");
}

#[tokio::test(start_paused = true)]
async fn go_deeper_falls_back_to_the_modes_own_model_when_the_stronger_one_doesnt_fit_the_budget() {
    let mut config = RelayConfig::built_in();
    // Sonnet so dear that one Go deeper on it can't fit the session's 100 dollars; Haiku's still does. Since the fast
    // lane, the budget ladder steps the deep jobs down first: Balanced stands for Go deeper on Sonnet, so the session
    // runs Fast, where Go deeper is the fast model.
    config.models.get_mut("claude-sonnet-5-5").unwrap().price.output = 1_000_000.0;
    config.modes.get_mut(assist_relay::domain::Mode::Balanced).upgrade = None;
    let h = harness(config);
    let mut s = h.connect(claims("s-deeper-budget"));
    assert_eq!(s.next().await["type"], "ready");
    s.send(json!({"type": "context_update", "settings": {"mode": "balanced"}})).await;
    s.send(final_turn("o-1", "other", QUESTION)).await;
    s.until("suggestion_end").await;
    tokio::time::sleep(std::time::Duration::from_millis(1600)).await;
    s.send(json!({"type": "deeper"})).await;
    let seen = s.until("suggestion_end").await;
    let start = of_type(&seen, "suggestion_start")[0].clone();
    assert_eq!((start["kind"].as_str(), start["mode"].as_str(), start["model"].as_str()), (Some("deeper"), Some("fast"), Some("claude-haiku-5-5")), "{seen:?}");
}

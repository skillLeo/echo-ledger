//! What an answer of the "Record?" prompt that records the call brings, and what the person sees of it (pure but for its
//! steps, which come in as futures). The prompt goes only once the call records: a person who pressed Record and sees
//! nothing more believes the call is recorded. Whatever else was asked for and did not come is said, the call recording
//! on untouched.

use std::future::Future;

use crate::error::{AppError, AppResult};

/// What the person sees.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Sees {
    /// The call records: the prompt goes.
    Recorded,
    /// Nothing records the call, and why: the prompt stays with the reason, the main window comes to the front with it.
    NotRecorded(String),
    /// The call records; something else the answer asked for did not come, and why: a notification.
    Without(String),
}

/// "Always record …" whose rule could not be kept: the call records all the same.
pub const ALWAYS_NOT_KEPT: &str = "This call is recording. “Always record” couldn't be saved, so you may be asked again next time.";

/// Runs the answer: `rule` is what became of the rule "Always record …" keeps, `record` the recording's start and
/// `assistant` the Assistant's, when it was asked for too. It fails only when nothing records the call.
pub async fn run<R, A>(rule: AppResult<()>, record: R, assistant: Option<A>, mut sees: impl FnMut(Sees)) -> AppResult<()>
where
    R: Future<Output = AppResult<()>>,
    A: Future<Output = AppResult<()>>,
{
    if let Err(e) = record.await {
        sees(Sees::NotRecorded(e.to_string()));
        return Err(e);
    }
    sees(Sees::Recorded);
    if rule.is_err() {
        sees(Sees::Without(crate::words::tr(ALWAYS_NOT_KEPT)));
    }
    if let Some(assistant) = assistant
        && let Err(e) = assistant.await
        && let Some(why) = without_assistant(&e)
    {
        sees(Sees::Without(why));
    }
    Ok(())
}

/// What is said of a call the Assistant was asked for and did not join: that the call still records, and why it stays
/// away. None when the card asks about it (another session of this person), and for a start under way or stopped, or a
/// call that is over.
pub fn without_assistant(e: &AppError) -> Option<String> {
    if e.code() == Some("session_active") || crate::assist::live::quiet_for_automatic(e) {
        return None;
    }
    let off = crate::words::tr(&crate::words::named(crate::actions::ASSIST_EVERY_CALL_OFF));
    let why = crate::words::tr(&crate::actions::auto_help_notice(e));
    Some(format!("{off} {why}"))
}

#[cfg(test)]
mod tests {
    use std::sync::Mutex;
    use std::time::Duration;

    use super::*;

    /// Runs an answer whose steps end as given: what the person sees of it, in order, and whether it failed.
    async fn seen(rule: AppResult<()>, record: AppResult<()>, assistant: Option<AppResult<()>>) -> (Vec<Sees>, bool) {
        let mut all = Vec::new();
        let answer = run(rule, async move { record }, assistant.map(|a| async move { a }), |s| all.push(s)).await;
        (all, answer.is_err())
    }

    /// Record refused with `error`: nothing but the reason is seen, and the answer fails (its page shows the same words).
    async fn not_recorded(error: AppError, why: &str) {
        for assistant in [None, Some(Ok(()))] {
            let again = AppError::msg(error.to_string());
            assert_eq!(seen(Ok(()), Err(again), assistant).await, (vec![Sees::NotRecorded(why.to_string())], true));
        }
    }

    fn call_start() -> &'static str {
        let code = include_str!("../actions.rs");
        let start = &code[code.find("pub async fn start_call_recording_with(").unwrap()..];
        &start[..start.find("\n}\n").unwrap()]
    }

    #[tokio::test]
    async fn the_storage_is_full() {
        assert!(call_start().contains("return Err(AppError::Message(crate::storage::blocked_text()));"), "how the start refuses it");
        not_recorded(AppError::Message(crate::storage::blocked_text()), "Not recorded: your storage is full. Free up space to record calls again.").await;
    }

    #[tokio::test]
    async fn the_microphone_and_the_computer_s_sound_are_both_off() {
        use crate::permissions::{Access, Permissions, StartCheck, check_start};
        let off = Permissions { microphone: Access::Denied, system_audio: Access::Denied, screen: Access::Allowed };
        let StartCheck::Refuse(sentence) = check_start(crate::audio::RecordingMode::Call, &off) else { panic!("a call with no sound at all starts") };
        assert!(call_start().contains("checked_permissions(&state, RecordingMode::Call)?;"), "how the start refuses it");
        not_recorded(AppError::Message(crate::words::tr(&sentence)), "The microphone and system audio are both off for EchoLedger, so there is nothing to record. Allow them in System Settings.").await;
    }

    #[tokio::test]
    async fn the_sound_device_fails() {
        let device = crate::audio::types::CaptureError::Device("no default output device".into());
        let (_, start) = include_str!("../audio/mod.rs").split_once("let backend = match open(streams, tx.clone(), ").expect("the start opens the devices");
        let (start, _) = start.split_once("};").expect("and ends there");
        assert!(start.contains("Err(error) => return Err(refused(error)),"), "how the start refuses it");
        not_recorded(crate::audio::refused(device), "Audio error: audio device error: no default output device").await;
        // It gives no answer, as macOS while a question of it stands on the screen for this or another app (27 December 2026).
        not_recorded(crate::audio::refused(crate::audio::types::CaptureError::NoAnswer), crate::permissions::NOTHING_OPENED).await;
    }

    #[tokio::test]
    async fn nobody_is_signed_in_or_an_update_is_installing() {
        not_recorded(AppError::NotPaired, "This computer is not signed in to an EchoLedger server yet.").await;
        not_recorded(AppError::msg(crate::updates::INSTALLING), crate::updates::INSTALLING).await;
    }

    /// The call records and the Assistant was refused with `error`: the prompt goes, then the notification says so.
    async fn recorded_without_assistant(error: AppError, why: &str) {
        let (all, failed) = seen(Ok(()), Ok(()), Some(Err(error))).await;
        let off = crate::words::named("Call Assistant isn't helping on this call. The call is still recording.");
        assert_eq!(all, [Sees::Recorded, Sees::Without(format!("{off} {why}"))]);
        assert!(!failed, "the call records: the answer did what matters most");
    }

    #[tokio::test]
    async fn the_assistant_is_refused_as_this_month_s_minutes_are_used() {
        let used = AppError::Server { status: 402, message: "budget".into(), code: Some("budget_exhausted".into()), retry_after_secs: None };
        recorded_without_assistant(used, &crate::words::named("This month's Call Assistant minutes are used up. They start again next month.")).await;
    }

    #[tokio::test]
    async fn the_assistant_is_refused_as_the_server_can_t_be_reached() {
        recorded_without_assistant(AppError::Network("offline".into()), "EchoLedger couldn't reach the server. Try again in a moment.").await;
    }

    #[tokio::test]
    async fn an_assistant_start_the_card_asks_about_or_nobody_waits_for_says_nothing_more() {
        let coded = |code: &str, here: bool| AppError::coded(code, serde_json::json!({ "text": "x", "here": here }));
        for quiet in [coded("session_active", true), coded("session_active", false), coded(crate::assist::live::STILL_STARTING, false), coded(crate::assist::live::START_STOPPED, false)] {
            let named = format!("{quiet:?}");
            assert_eq!(seen(Ok(()), Ok(()), Some(Err(quiet))).await, (vec![Sees::Recorded], false), "{named}");
        }
    }

    #[tokio::test]
    async fn always_record_records_the_call_also_when_its_rule_can_t_be_kept() {
        let full_disk = || Err(AppError::Io(std::io::Error::other("no space left")));
        assert_eq!(seen(full_disk(), Ok(()), None).await, (vec![Sees::Recorded, Sees::Without(ALWAYS_NOT_KEPT.to_string())], false));
        // Neither kept nor recorded: the one thing that matters is said.
        assert_eq!(seen(full_disk(), Err(AppError::NotPaired), None).await, (vec![Sees::NotRecorded(AppError::NotPaired.to_string())], true));
    }

    #[tokio::test]
    async fn the_prompt_stays_while_the_start_is_tried_and_goes_before_the_assistant_answers() {
        let log = Mutex::new(Vec::new());
        let say = |what: &str| log.lock().unwrap().push(what.to_string());
        let record = async {
            say("starting");
            tokio::time::sleep(Duration::from_millis(5)).await;
            say("started");
            Ok(())
        };
        let assistant = async {
            say("the Assistant asked");
            Ok(())
        };
        run(Ok(()), record, Some(assistant), |s| say(&format!("{s:?}"))).await.unwrap();
        assert_eq!(*log.lock().unwrap(), ["starting", "started", "Recorded", "the Assistant asked"]);
    }
}

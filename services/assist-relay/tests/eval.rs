//! The golden eval set in CI: the transcripts follow the plan, the reference answers pass every check through a real
//! relay session on the mocked models, and each bad answer fails exactly the checks it names. No model is called.

use std::path::PathBuf;

use assist_relay::eval::{load_dir, run::ci_check};

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_golden_set_and_its_scorer_work() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/transcripts");
    let cases = load_dir(&dir).expect("transcripts load");
    let problems = ci_check(&cases).await;
    assert!(problems.is_empty(), "{} problems:\n{}", problems.len(), problems.join("\n"));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn practice_questions_invent_no_names_or_numbers() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/practice");
    let cases = assist_relay::eval::practice::load_dir(&dir).expect("practice cases load");
    let problems = assist_relay::eval::practice::ci_check(&cases).await;
    assert!(problems.is_empty(), "{} problems:\n{}", problems.len(), problems.join("\n"));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn natural_answers_reach_the_card_without_markdown_in_every_mode() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/transcripts");
    let cases = load_dir(&dir).expect("transcripts load");
    let problems = assist_relay::eval::run::natural_markdown_check(&cases).await;
    assert!(problems.is_empty(), "{} problems:\n{}", problems.len(), problems.join("\n"));
}

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_golden_questions_pass_the_natural_lint_and_every_bad_answer_fails_as_named() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/golden");
    let sets = assist_relay::eval::golden::load_dir(&dir).expect("golden sets load");
    let problems = assist_relay::eval::golden::ci_check(&sets).await;
    assert!(problems.is_empty(), "{} problems:\n{}", problems.len(), problems.join("\n"));
}

#[test]
fn the_prep_eval_holds_every_number_and_name_to_the_inputs_and_the_matching_to_its_vectors() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/prep");
    let (cases, vectors) = assist_relay::eval::prep::load_dir(&dir).expect("prep cases load");
    let score = assist_relay::config::RelayConfig::built_in().prepared.match_score;
    let problems = assist_relay::eval::prep::ci_check(&cases, &vectors, score);
    assert!(problems.is_empty(), "{problems:#?}");
    assert!(cases.len() >= 3 && vectors.sets.iter().map(|s| s.asked.len()).sum::<usize>() >= 15);
}

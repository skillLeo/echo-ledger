//! The screen-help golden sets in CI (plan CA-C2, CA-C3): 10 explain cases and 20 coding tasks, each replayed through
//! a real relay session on the mocked models. Every reference passes the lint and the sandbox; every bad answer fails
//! exactly the problems it names. No model is called.

use std::path::PathBuf;

use assist_relay::vision::eval::ci_check;

#[tokio::test(flavor = "multi_thread", worker_threads = 2)]
async fn the_screen_help_sets_their_lint_and_their_sandbox_work() {
    let dir = PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/screen");
    let (cases, bad, problems) = ci_check(&dir).await.expect("the cases load");
    assert_eq!(cases, 30, "10 explain cases and 20 coding tasks");
    assert!(bad >= 10, "{bad} bad answers");
    assert!(problems.is_empty(), "{} problems:\n{}", problems.len(), problems.join("\n"));
}

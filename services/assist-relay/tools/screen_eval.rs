//! The screen-help golden sets (plan CA-C2 and CA-C3): 10 explain cases and 20 coding tasks with synthetic pictures,
//! replayed through a relay session, linted, and their code checked in the sandbox where cheap.
//!
//!   cargo build --release
//!   target/release/assist-relay-screen-eval --ci                         # mocked models, no keys
//!   target/release/assist-relay-screen-eval --live --yes                 # plain looks on Standard (Claude Sonnet 5.5)
//!   target/release/assist-relay-screen-eval --live --yes --deeper        # screen Go deeper (Claude Sonnet 5.5)
//!   target/release/assist-relay-screen-eval --live --yes --out ~/screen-eval.md
//!
//! `--live` calls a paid API and sends nothing without `--yes`. The key is read from `ANTHROPIC_API_KEY` at run time
//! only and never printed or written. Exit code 0: every case passed; 1: some failed; 2: nothing ran.

use std::path::PathBuf;
use std::process::ExitCode;
use std::sync::Arc;

use assist_relay::config::RelayConfig;
use assist_relay::domain::{Mode, Plan, ProviderKind};
use assist_relay::internal::ProviderKeys;
use assist_relay::provider::{Endpoints, Providers, Retry};
use assist_relay::vision::eval::{ScreenRunner, ci_check, load_dir, report, validate};

struct Options {
    ci: bool,
    live: bool,
    yes: bool,
    deeper: bool,
    dir: PathBuf,
    out: Option<PathBuf>,
}

fn options() -> Result<Options, String> {
    let mut o = Options {
        ci: false,
        live: false,
        yes: false,
        deeper: false,
        dir: PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("eval/screen"),
        out: None,
    };
    let mut args = std::env::args().skip(1);
    while let Some(flag) = args.next() {
        let mut value = || args.next().ok_or(format!("{flag} needs a value"));
        match flag.as_str() {
            "--ci" => o.ci = true,
            "--live" => o.live = true,
            "--yes" => o.yes = true,
            "--deeper" => o.deeper = true,
            "--dir" => o.dir = PathBuf::from(value()?),
            "--out" => o.out = Some(PathBuf::from(value()?)),
            _ => return Err(format!("unknown option {flag}")),
        }
    }
    if o.ci == o.live {
        return Err("choose --ci or --live".into());
    }
    Ok(o)
}

fn main() -> ExitCode {
    let o = match options() {
        Ok(o) => o,
        Err(error) => {
            eprintln!("assist-relay-screen-eval: {error}\nUsage: assist-relay-screen-eval --ci | --live --yes [--deeper] [--out FILE]");
            return ExitCode::from(2);
        }
    };
    let runtime = match tokio::runtime::Builder::new_multi_thread().enable_all().build() {
        Ok(runtime) => runtime,
        Err(error) => {
            eprintln!("assist-relay-screen-eval: {error}");
            return ExitCode::from(2);
        }
    };
    if o.ci {
        return match runtime.block_on(ci_check(&o.dir)) {
            Ok((cases, bad, problems)) if problems.is_empty() => {
                println!("{cases} screen-help cases: the sets follow the plan, every reference passes, every one of {bad} bad answers fails as named.");
                ExitCode::SUCCESS
            }
            Ok((_, _, problems)) => {
                problems.iter().for_each(|p| println!("{p}"));
                ExitCode::FAILURE
            }
            Err(error) => {
                eprintln!("assist-relay-screen-eval: {error}");
                ExitCode::from(2)
            }
        };
    }
    let cases = match load_dir(&o.dir) {
        Ok(cases) => cases,
        Err(error) => {
            eprintln!("assist-relay-screen-eval: {error}");
            return ExitCode::from(2);
        }
    };
    let problems = validate(&cases, &o.dir);
    if !problems.is_empty() {
        problems.iter().for_each(|p| eprintln!("{p}"));
        return ExitCode::from(2);
    }
    let tier = if o.deeper { "screen Go deeper, Claude Sonnet 5.5" } else { "plain looks on Standard, Claude Sonnet 5.5" };
    println!("Live screen-help eval: {} cases on {tier}.", cases.len());
    if !o.yes {
        // Nothing is read from the environment before --yes.
        println!("Nothing sent and no key read: this calls a paid API ({} requests with pictures). Add --yes to run it.", cases.len());
        return ExitCode::from(2);
    }
    let Some(key) = std::env::var("ANTHROPIC_API_KEY").ok().filter(|k| !k.trim().is_empty()) else {
        println!("ANTHROPIC_API_KEY is not set: nothing sent.");
        return ExitCode::from(2);
    };
    let store = Arc::new(ProviderKeys::default());
    store.replace([(ProviderKind::Anthropic, key)].into_iter().collect());
    let providers = Providers::live(store, &Endpoints::default(), Retry::default());
    let mut runner = ScreenRunner::live(RelayConfig::built_in(), providers, &o.dir, Plan::Pro, Mode::Balanced);
    runner.deeper = o.deeper;
    let mut runs = Vec::new();
    for case in &cases {
        let run = runtime.block_on(runner.run_case(case, None));
        println!("{}: {}", case.id, if run.error.is_none() && run.problems.is_empty() { "pass" } else { "FAIL" });
        runs.push(run);
    }
    let (table, all_pass) = report(&cases, &runs);
    let text = format!(
        "# Screen-help golden sets\n\nRun {} on {tier}.\n\n{table}",
        assist_relay::time::iso8601(assist_relay::time::unix_now())
    );
    match &o.out {
        Some(path) => match std::fs::write(path, &text) {
            Ok(()) => println!("Report written to {}.", path.display()),
            Err(error) => eprintln!("The report could not be written: {error}"),
        },
        None => println!("\n{text}"),
    }
    if all_pass { ExitCode::SUCCESS } else { ExitCode::FAILURE }
}

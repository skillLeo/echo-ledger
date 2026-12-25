//! `madad-clip --engine <id>`: see `madad_engines::cli`.

use std::process::ExitCode;

#[tokio::main]
async fn main() -> ExitCode {
    madad_engines::cli::run().await
}

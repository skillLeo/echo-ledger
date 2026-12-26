fn main() {
    // Which app this build is: EchoLedger, or EchoLedger Test (tauri.test.conf.json). Said to the code in every build
    // (src/package.rs `TEST_APP`), so a variable of the computer it is built or run on never makes the one the other.
    let value = |name: &str| {
        println!("cargo:rerun-if-env-changed={name}");
        std::env::var(name).unwrap_or_default()
    };
    match test_app_of(&value("TAURI_CONFIG"), &value("ECHOLEDGER_TEST_FLAGS")) {
        Ok(test_app) => println!("cargo:rustc-env=ECHOLEDGER_TEST_APP={}", u8::from(test_app)),
        Err(why) => {
            eprintln!("{why}");
            std::process::exit(1);
        }
    }
    tauri_build::build();
    // Windows: where Tauri has just written the app's resource file (its manifest is in it). Tauri links it into the app
    // only; the library's test program takes the same file from here (src/package.rs).
    if std::env::var("CARGO_CFG_TARGET_ENV").as_deref() == Ok("msvc") {
        println!("cargo:rustc-link-search=native={}", std::env::var("OUT_DIR").unwrap_or_default());
    }
}

/// Whether a build is EchoLedger Test (pure), or why it may not be built: `config` is what `--config` laid over
/// tauri.conf.json (Tauri's `TAURI_CONFIG`), `switches` the test switches (ui_flags.rs `TEST_BUILD`). Switches the server
/// cannot turn off are never built into EchoLedger itself, whose name, recordings and sign-in are a person's own.
fn test_app_of(config: &str, switches: &str) -> Result<bool, &'static str> {
    let test_app = config.contains("\"com.echoledger.desktop.test\"");
    if !test_app && !switches.trim().is_empty() {
        return Err("Test switches are built only into EchoLedger Test: add --config src-tauri/tauri.test.conf.json.");
    }
    Ok(test_app)
}

//! The program's icon, its name in Windows' windows, its manifest and the window that asks for a password.
fn main() {
    println!("cargo::rerun-if-changed=resources");
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("windows") {
        embed_resource::compile("resources/program.rc", embed_resource::NONE).manifest_required().expect("the resources did not compile");
    }
}

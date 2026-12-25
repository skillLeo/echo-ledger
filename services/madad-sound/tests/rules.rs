//! What this crate must never do, read from its own source.

use madad_sound::{Clip, Encoder, Message, Packet, Ring, Sound};

/// `T` must not have the trait: with it there would be two ways to read the line, and it would not compile.
macro_rules! never {
    ($type:ty: $($bad:path),+) => {
        const _: fn() = || {
            trait Without<Way> {
                fn it() {}
            }
            impl<T: ?Sized> Without<()> for T {}
            $({
                #[allow(dead_code)]
                struct With;
                impl<T: ?Sized + $bad> Without<With> for T {}
            })+
            <$type as Without<_>>::it();
        };
    };
}

never!(Sound: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);
never!(Packet: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);
never!(Message: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);
never!(Encoder: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);
never!(Clip: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);
never!(Ring: std::fmt::Debug, std::fmt::Display, Clone, serde::Serialize);

/// The source without comments and without the tests at the end of a file.
fn sources() -> Vec<(String, String)> {
    let mut files = Vec::new();
    for entry in std::fs::read_dir(concat!(env!("CARGO_MANIFEST_DIR"), "/src")).unwrap() {
        let path = entry.unwrap().path();
        let text = std::fs::read_to_string(&path).unwrap();
        let code = text.split("#[cfg(test)]").next().unwrap();
        let code: Vec<&str> = code.lines().map(|line| line.split("//").next().unwrap()).collect();
        files.push((path.file_name().unwrap().to_str().unwrap().to_owned(), code.join("\n")));
    }
    assert!(files.len() >= 6, "only {} files: the search no longer looks at the source", files.len());
    files
}

#[test]
fn no_file_no_log_no_network_and_no_clock() {
    let never = ["fs::", "File", "net::", "io::", "process::", "time::", "Instant", "SystemTime", "print!", "println!", "eprint", "dbg!", "log::", "tracing"];
    for (name, code) in sources() {
        for word in never {
            assert!(!code.contains(word), "{name} has {word}");
        }
    }
}

#[test]
fn unsafe_stands_in_one_file_only() {
    for (name, code) in sources() {
        assert_eq!(code.contains("unsafe {"), name == "opus.rs", "{name}");
        assert_eq!(code.contains("allow(unsafe_code)"), name == "opus.rs", "{name}");
    }
}

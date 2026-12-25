//! Runs the check over a list of translations and prints how many it marks and how many it would ask a second engine for.
//!     cargo run --release --example pairs < pairs.tsv
//! One pair a row, with tabs: from, to, a word of yours for the set ("right", "lost"), the line, the translation. Only
//! counts are printed, never a text. With `--each` one row per pair: the fault and the suspicion.

use std::collections::BTreeMap;
use std::io::{BufRead, Write};

use madad_core::names::NameList;
use madad_translate::{fault, suspicion};

/// How many pairs a set has, and how many of them are marked or asked about, by what was found.
#[derive(Default)]
struct Count {
    pairs: usize,
    marks: BTreeMap<&'static str, usize>,
    asks: BTreeMap<&'static str, usize>,
}

fn main() -> std::io::Result<()> {
    let each = std::env::args().any(|arg| arg == "--each");
    let none = NameList::new(&[]);
    let mut sets: BTreeMap<String, Count> = BTreeMap::new();
    let mut out = std::io::BufWriter::new(std::io::stdout().lock());
    for row in std::io::stdin().lock().lines() {
        let row = row?;
        let parts: Vec<&str> = row.split('\t').collect();
        let [from, to, set, line, answer] = parts[..] else { continue };
        let found = [fault(line, None, answer, from, to, &none), suspicion(line, None, answer, from, to, &none)];
        if each {
            writeln!(out, "{}\t{}", found[0].unwrap_or("-"), found[1].unwrap_or("-"))?;
            continue;
        }
        let count = sets.entry(format!("{from}-{to} {set}")).or_default();
        count.pairs += 1;
        for (what, into) in found.into_iter().zip([&mut count.marks, &mut count.asks]) {
            if let Some(what) = what {
                *into.entry(what).or_default() += 1;
            }
        }
    }
    for (set, Count { pairs, marks, asks }) in sets {
        let share = |found: &BTreeMap<&str, usize>| 100.0 * found.values().sum::<usize>() as f64 / pairs as f64;
        writeln!(out, "{set}: {pairs} pairs, marked {:.2} in 100 {marks:?}, asked {:.2} in 100 {asks:?}", share(&marks), share(&asks))?;
    }
    Ok(())
}

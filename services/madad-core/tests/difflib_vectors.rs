//! The difflib port against Python: tests/difflib_vectors.json holds Python's matching blocks, opcodes and ratio for
//! seeded random pairs of character strings and word lists. The ratio must be the identical float, compared by its bits.

use std::hash::Hash;

use madad_core::difflib::SequenceMatcher;
use serde_json::Value as J;

fn usizes(v: &J) -> Vec<usize> {
    v.as_array().expect("list").iter().map(|x| x.as_u64().expect("number") as usize).collect()
}

fn check<T: Eq + Hash + Clone>(a: &[T], b: &[T], case: &J) -> Result<(), String> {
    let sm = SequenceMatcher::new(a, b);
    let blocks: Vec<Vec<usize>> = sm.get_matching_blocks().iter().map(|m| vec![m.a, m.b, m.size]).collect();
    let want_blocks: Vec<Vec<usize>> = case["blocks"].as_array().expect("blocks").iter().map(usizes).collect();
    if blocks != want_blocks {
        return Err(format!("blocks {blocks:?}, Python {want_blocks:?}"));
    }
    let ops: Vec<(String, Vec<usize>)> =
        sm.get_opcodes().iter().map(|&(t, i1, i2, j1, j2)| (t.to_string(), vec![i1, i2, j1, j2])).collect();
    let want_ops: Vec<(String, Vec<usize>)> = case["opcodes"]
        .as_array()
        .expect("opcodes")
        .iter()
        .map(|o| {
            let o = o.as_array().expect("opcode");
            (o[0].as_str().expect("tag").to_string(), usizes(&J::Array(o[1..].to_vec())))
        })
        .collect();
    if ops != want_ops {
        return Err(format!("opcodes {ops:?}, Python {want_ops:?}"));
    }
    let (ratio, bits) = (sm.ratio(), case["bits"].as_u64().expect("bits"));
    if ratio.to_bits() != bits {
        return Err(format!("ratio {ratio:?}, Python {}", case["ratio"]));
    }
    Ok(())
}

#[test]
fn difflib_matches_python() {
    let vectors: J = serde_json::from_str(include_str!("difflib_vectors.json")).expect("valid JSON");
    let cases = vectors["cases"].as_array().expect("cases");
    let mut wrong = Vec::new();
    for (n, case) in cases.iter().enumerate() {
        let result = match case["kind"].as_str() {
            Some("chars") => {
                let a: Vec<char> = case["a"].as_str().expect("a").chars().collect();
                let b: Vec<char> = case["b"].as_str().expect("b").chars().collect();
                check(&a, &b, case)
            }
            Some("words") => {
                let words = |v: &J| -> Vec<String> {
                    v.as_array().expect("words").iter().map(|w| w.as_str().expect("word").to_string()).collect()
                };
                check(&words(&case["a"]), &words(&case["b"]), case)
            }
            other => Err(format!("unknown kind {other:?}")),
        };
        if let Err(e) = result {
            wrong.push(format!("case {n} ({} vs {}): {e}", case["a"], case["b"]));
        }
    }
    println!("difflib: {} of {} vectors identical", cases.len() - wrong.len(), cases.len());
    assert!(cases.len() >= 600, "only {} vectors", cases.len());
    assert!(wrong.is_empty(), "{} of {} differ:\n{}", wrong.len(), cases.len(), wrong.join("\n"));
}

//! The shared table of Arabic numbers in parts (`data/number_parts.json`). The phone runs the same table against its own
//! rule (`NumberPartsTest.kt`).

use madad_core::number_parts::joined;

#[test]
fn every_row_of_the_table() {
    let table: serde_json::Value = serde_json::from_str(include_str!("../data/number_parts.json")).unwrap();
    let rows = table["cases"].as_array().unwrap();
    assert!(rows.len() > 60);
    let wrong: Vec<String> = rows
        .iter()
        .filter_map(|row| {
            let (heard, shown) = (row["heard"].as_str().unwrap(), row["shown"].as_str().unwrap());
            let got = joined(heard, row["closed"].as_bool().unwrap_or(true));
            // Nothing to join says so: the line is then exactly the engine's.
            let right = if heard == shown { got.is_none() } else { got.as_deref() == Some(shown) };
            (!right).then(|| format!("{row}: {got:?}"))
        })
        .collect();
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

#[test]
fn what_is_joined_is_never_joined_again() {
    let table: serde_json::Value = serde_json::from_str(include_str!("../data/number_parts.json")).unwrap();
    for row in table["cases"].as_array().unwrap() {
        let shown = row["shown"].as_str().unwrap();
        if row["heard"] != row["shown"] {
            assert_eq!(joined(shown, true), None, "{shown}");
        }
    }
}

#[test]
fn a_long_line_takes_no_time() {
    let line = "السعر 5 و70,000 ريال ".repeat(2_000);
    let started = std::time::Instant::now();
    assert_eq!(joined(&line, true).unwrap(), "السعر 75,000 ريال ".repeat(2_000));
    assert!(started.elapsed() < std::time::Duration::from_secs(2), "{:?}", started.elapsed());
}

//! How long one caption line takes: `read` on every sentence of the key facts table, and `settle` (both ears, names
//! included) on every case of the settle table with 100 names on the list. Ignored by default; run in a release build:
//!     cargo test --release --test speed -- --ignored --nocapture
//! The budget is under 1 ms a line, the worst line included.

use std::hint::black_box;
use std::time::Instant;

use madad_core::key_facts::read;
use madad_core::names::{NameIn, NameList};
use madad_core::settle::settle;
use serde_json::Value as J;

const FIRST: [(&str, &str); 10] = [
    ("Tariq", "طارق"),
    ("Rania", "رانيا"),
    ("Bilal", "بلال"),
    ("Huda", "هدى"),
    ("Faisal", "فيصل"),
    ("Layla", "ليلى"),
    ("Omar", "عمر"),
    ("Samira", "سميرة"),
    ("Ziad", "زياد"),
    ("Nadia", "نادية"),
];

const FAMILY: [(&str, &str); 10] = [
    ("Al Qasimi", "القاسمي"),
    ("Haddad", "حداد"),
    ("Al Najjar", "النجار"),
    ("Barakat", "بركات"),
    ("Al Shamsi", "الشامسي"),
    ("Khoury", "خوري"),
    ("Al Tamimi", "التميمي"),
    ("Saleh", "صالح"),
    ("Darwish", "درويش"),
    ("Al Marri", "المري"),
];

/// The settle table's own names first (its cases need them), then invented people up to 100.
fn hundred_names(table: &J) -> Vec<NameIn> {
    let mut out: Vec<NameIn> = table["names"]
        .as_array()
        .unwrap()
        .iter()
        .map(|n| NameIn {
            id: n["id"].as_str().unwrap().to_string(),
            kind: n.get("kind").and_then(J::as_str).map(str::to_string),
            forms: n["forms"].as_array().unwrap().iter().map(|f| f.as_str().unwrap().to_string()).collect(),
        })
        .collect();
    let mut i = 0;
    while out.len() < 100 {
        let ((first, first_ar), (family, family_ar)) = (FIRST[i % 10], FAMILY[(i / 10 + i) % 10]);
        out.push(NameIn { id: format!("x{i}"), kind: Some("person".into()), forms: vec![format!("{first} {family}"), format!("{first_ar} {family_ar}")] });
        i += 1;
    }
    out
}

/// Microseconds of one call: the fastest of 40 batches of 10, so other work on the machine does not count, and the mean
/// of them all.
fn time(mut run: impl FnMut()) -> (f64, f64) {
    for _ in 0..50 {
        run();
    }
    let (mut best, mut sum) = (f64::MAX, 0.0);
    for _ in 0..40 {
        let start = Instant::now();
        for _ in 0..10 {
            run();
        }
        let micros = start.elapsed().as_secs_f64() * 1e6 / 10.0;
        best = best.min(micros);
        sum += micros;
    }
    (best, sum / 40.0)
}

/// The mean and the worst over all lines; `loaded` is the plain mean, other work on the machine included.
#[derive(Default)]
struct Total {
    n: usize,
    sum: f64,
    loaded: f64,
    worst: f64,
    worst_id: String,
}

impl Total {
    fn add(&mut self, (best, mean): (f64, f64), id: &J) {
        self.n += 1;
        self.sum += best;
        self.loaded += mean;
        if best > self.worst {
            (self.worst, self.worst_id) = (best, id.to_string());
        }
    }

    fn show(&self, what: &str) {
        let n = self.n as f64;
        println!("{what}: {} lines, {:.1} µs a line, worst {:.1} µs ({}); with other work {:.1} µs", self.n, self.sum / n, self.worst, self.worst_id, self.loaded / n);
    }
}

#[test]
#[ignore = "speed: run with --release --ignored"]
fn a_line_takes_under_a_millisecond() {
    let facts: J = serde_json::from_str(include_str!("../data/key_facts.json")).unwrap();
    let moments: J = serde_json::from_str(include_str!("../data/settle.json")).unwrap();
    let names = hundred_names(&moments);
    assert_eq!(names.len(), 100);
    let list = NameList::new(&names);

    let mut reading = Total::default();
    for row in facts["read"].as_array().unwrap() {
        let (text, lang) = (row["text"].as_str().unwrap(), row["lang"].as_str());
        reading.add(
            time(|| {
                black_box(read(black_box(text), lang));
            }),
            &row["id"],
        );
    }
    let mut settling = Total::default();
    for c in moments["cases"].as_array().unwrap() {
        let confidence: Vec<(String, f64)> =
            c["confidence"].as_object().map(|m| m.iter().map(|(w, v)| (w.clone(), v.as_f64().unwrap())).collect()).unwrap_or_default();
        let (ear1, ear2, lang) = (c["ear1"].as_str().unwrap(), c["ear2"].as_str(), c["lang"].as_str().unwrap());
        settling.add(
            time(|| {
                black_box(settle(black_box(ear1), ear2, lang, &confidence, None, Some(&list)));
            }),
            &c["id"],
        );
    }
    reading.show("read");
    settling.show("settle with 100 names");
    if !cfg!(debug_assertions) {
        assert!(reading.worst < 1000.0 && settling.worst < 1000.0, "a line took over 1 ms");
    }
}

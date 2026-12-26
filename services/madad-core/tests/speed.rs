//! How long one caption line takes: `read` on every sentence of the key facts table, `settle` (both ears, names
//! included) on every case of the settle table, and the search for names in lines of 15 and 45 words, all with 100 names
//! on the list. Ignored by default; run in a release build:
//!     cargo test --release --test speed -- --ignored --nocapture
//! The budget is under 1 ms a line, the worst line included.

use std::hint::black_box;
use std::time::Instant;

use madad_core::key_facts::read;
use madad_core::names::{NameIn, NameList};
use madad_core::settle::settle;
use madad_core::text::tokens;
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
    ("Al Attar", "العطار"),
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

/// Lines of 15 words: names as the list writes them, names in other spellings, Arabic, and no name at all.
const FIFTEEN: [(&str, &str); 4] = [
    ("en", "Tariq Haddad said the Hamdan Trading contract is ready and Rania will call Bilal tomorrow"),
    ("en", "Tareq Hadad said the Hamdaan Tradng contract is ready and Raniya will call Bilaal tomorow"),
    ("ar", "قال طارق حداد إن عقد حمدان للتجارة جاهز وستتصل رانيا مع بلال غدا في المكتب"),
    ("en", "okay we can start on Sunday if you agree and send the papers before noon"),
];

/// One line of 45 words as each ear hears it: a long turn, before it is cut. `settle` looks for the names in it several
/// times.
const LONG: (&str, &str) = (
    "Tariq Haddad said the Hamdan Trading contract is ready and Rania will call Bilal tomorrow to check the delivery \
     date and the address of the new office with Omar Khoury before Layla sends the signed papers to Nadia Saleh and we \
     can all start today",
    "Tareq Hadad said the Hamdan Trading contract is ready and Raniya will call Bilal tomorrow to check the delivery \
     date and the address of the new office with Omer Khouri before Leila sends the signed papers to Nadya Saleh and we \
     can all start today",
);

/// A line of 48 words with two prices and a day that only one ear heard: what is compared a second time, because the question about the two
/// prices would take the day in. The day stands behind them, and between them.
const ONE_DAY: [(&str, &str); 2] = [
    ("you pay 4,000 riyals and 500 riyals", "you pay 4,000 riyals and 500 riyals tomorrow"),
    ("you pay 4,000 riyals tomorrow and 500 riyals", "you pay 4,000 riyals and 500 riyals"),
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

    let mut finding = Total::default();
    for (k, (lang, line)) in FIFTEEN.into_iter().enumerate() {
        assert_eq!(tokens(line, lang).len(), 15, "15 words: {line}");
        finding.add(
            time(|| {
                black_box(list.find(black_box(line), lang));
            }),
            &J::from(k + 1),
        );
    }
    let (mut finding_long, mut settling_long) = (Total::default(), Total::default());
    assert_eq!(tokens(LONG.0, "en").len(), 45);
    assert_eq!(tokens(LONG.1, "en").len(), 45);
    finding_long.add(
        time(|| {
            black_box(list.find(black_box(LONG.1), "en"));
        }),
        &J::from("ear 2"),
    );
    settling_long.add(
        time(|| {
            black_box(settle(black_box(LONG.0), Some(black_box(LONG.1)), "en", &[], None, Some(&list)));
        }),
        &J::from("both ears"),
    );

    let mut one_day = Total::default();
    for (k, (ear1, ear2)) in ONE_DAY.into_iter().enumerate() {
        let [ear1, ear2] = [(LONG.0, ear1), (LONG.1, ear2)].map(|(long, end)| long.replace("we can all start today", end));
        assert_eq!(tokens(&ear1, "en").len().max(tokens(&ear2, "en").len()), 48, "48 words: {ear1} / {ear2}");
        for (turned, one, two) in [(0, &ear1, &ear2), (1, &ear2, &ear1)] {
            one_day.add(
                time(|| {
                    black_box(settle(black_box(one), Some(black_box(two)), "en", &[], None, Some(&list)));
                }),
                &J::from(2 * k + turned + 1),
            );
        }
    }

    let all = [
        (reading, "read"),
        (settling, "settle"),
        (finding, "names in 15 words"),
        (finding_long, "names in 45 words"),
        (settling_long, "settle, 45 words"),
        (one_day, "settle, 48 words, a day in one ear"),
    ];
    for (total, what) in &all {
        total.show(what);
    }
    if !cfg!(debug_assertions) {
        for (total, what) in &all {
            assert!(total.worst < 1000.0, "{what}: a line took {:.1} µs, over 1 ms", total.worst);
        }
    }
}

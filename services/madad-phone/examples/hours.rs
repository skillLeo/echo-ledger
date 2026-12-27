//! An invented call of N hours (default 3) through the phone's layer, with a pretend relay that answers every job:
//! `hours [N]` prints processor time, the slowest single answer, memory and the bytes of the stream.
//!
//! `hours --write tests/call.jsonl` writes what goes into a short one of these calls, with everything else a call can
//! bring (a pause, names, a lost relay, a line taken back, rubbish). Kotlin and the crate answer that file, and the
//! answers have to be the same. Invented sentences only.

use std::collections::BTreeMap;

use madad_phone::call::Call;
use madad_record::keeper::Now;
use serde_json::{Value, json};

const START: u64 = madad_phone::call::INVENTED_START_MS;
const THEM: [(&str, &str); 4] = [
    ("I can pay fifteen percent first and the rest of five thousand riyals on Sunday.", "أستطيع دفع 15% أولًا والباقي من 5000 ريال يوم الأحد."),
    ("The website is ready, we only need the pictures from your side.", "الموقع جاهز، نحتاج فقط الصور من جهتك."),
    ("Let us meet at half past four at the office in Riyadh.", "لنلتقِ في الرابعة والنصف في المكتب في الرياض."),
    ("The delivery takes twelve days and costs three hundred and fifty riyals.", "التوصيل يستغرق 12 يومًا ويكلف 350 ريالًا."),
];
const ME: [(&str, &str); 5] = [
    ("طيب خلنا نتفق على خمسة آلاف ريال للموقع كامل", "Okay, let us agree on 5000 riyals for the whole website."),
    ("متى تقدر ترسل لي النسخة الأولى", "When can you send me the first version?"),
    ("أنا موافق على عشرين بالمئة مقدم", "I agree to 20% in advance."),
    ("يوم الثلاثاء الساعة عشرة الصبح مناسب", "Tuesday at ten in the morning is fine."),
    ("مجھے پندرہ فیصد پہلے چاہیے 😀", "I need 15% first 😀"),
];

fn cpu_us() -> u64 {
    let mut t = libc::timespec { tv_sec: 0, tv_nsec: 0 };
    unsafe { libc::clock_gettime(libc::CLOCK_THREAD_CPUTIME_ID, &mut t) };
    t.tv_sec as u64 * 1_000_000 + t.tv_nsec as u64 / 1_000
}

struct Run {
    phone: Call,
    waiting: BTreeMap<(u64, u64), (bool, Value)>,
    order: u64,
    /// When the keeper wants to be asked again.
    next: Option<u64>,
    took: Vec<u64>,
    sent: u64,
    sent_bytes: u64,
    kinds: BTreeMap<String, (u64, u64)>,
    jobs: BTreeMap<String, u64>,
    job_bytes: u64,
    answers: u64,
    /// What went in, in its order, for `--write`.
    written: Vec<Value>,
}

impl Run {
    fn plan(&mut self, at: u64, relay: bool, value: Value) {
        self.order += 1;
        self.waiting.insert((at, self.order), (relay, value));
    }

    fn call(&mut self, at: u64, from: &str, input: &str) {
        self.written.push(json!({"at": at, "from": from, "text": input}));
        let work = |phone: &mut Call, now| match from {
            "app" => phone.app(now, input),
            "relay" => phone.relay(now, input),
            _ => phone.tick(now),
        };
        let before = cpu_us();
        let text = work(&mut self.phone, Now { steady_ms: START + at, rec_ms: at });
        self.took.push(cpu_us() - before);
        for line in text.lines() {
            let (what, rest) = line.split_at(1);
            if what == "n" {
                self.next = rest.parse::<u64>().ok();
                continue;
            }
            if what == "m" {
                let mut parts = rest.splitn(3, ' ').skip(1);
                let (kind, message) = (parts.next().expect("a type"), parts.next().expect("a message"));
                self.sent += 1;
                self.sent_bytes += message.len() as u64;
                let entry = self.kinds.entry(kind.to_string()).or_default();
                entry.0 += 1;
                entry.1 += message.len() as u64;
                continue;
            }
            assert_eq!(what, "j", "{line}");
            let value: Value = serde_json::from_str(rest).expect("json");
            let job = value["do"].as_str().unwrap_or("?").to_string();
            *self.jobs.entry(job.clone()).or_default() += 1;
            self.job_bytes += rest.len() as u64;
            let data = &value["data"];
            match job.as_str() {
                "second_ear" => {
                    let mut facts = data["facts"].clone();
                    for fact in facts.as_array_mut().into_iter().flatten() {
                        fact["state"] = json!("clear");
                        fact["ears"] = json!(2);
                    }
                    let answer = json!({"in": "settled", "data": {"line_id": data["line_id"], "made_from": data["heard"], "shown": {"text": data["heard"], "from": "ear1"},
                        "ears": 2, "ear2": {"ms": 800, "agrees": true}, "facts": facts}});
                    self.plan(at + 800, true, answer);
                }
                "translate" => {
                    let text = data["text"].as_str().unwrap_or_default();
                    let to = THEM.iter().chain(&ME).find(|pair| pair.0 == text).map_or("…", |pair| pair.1);
                    self.plan(at + 600, true, json!({"in": "translation", "data": {"line_id": data["line_id"], "made_from": text, "text": to}}));
                }
                _ => {}
            }
        }
    }

    fn until(&mut self, at: u64) {
        loop {
            let tick = self.next.map(|ms| ms.saturating_sub(START)).filter(|ms| *ms <= at);
            let next = self.waiting.keys().next().copied().filter(|key| key.0 <= at);
            match (tick, next) {
                (Some(tick), Some(key)) if tick <= key.0 => self.call(tick, "time", ""),
                (_, Some(key)) => {
                    let (relay, value) = self.waiting.remove(&key).expect("there");
                    let text = value.to_string();
                    if relay {
                        self.answers += text.len() as u64;
                    }
                    self.call(key.0, if relay { "relay" } else { "app" }, &text);
                }
                (Some(tick), None) => self.call(tick, "time", ""),
                (None, None) => return,
            }
        }
    }
}

/// What else a call can bring, each once.
fn others(run: &mut Run) {
    let wall = |time: &str| format!("2026-12-22T{time}+03:00");
    let app = [
        (400, json!({"in": "names", "data": [{"id": "n_1", "kind": "person", "forms": ["Sara Khalid", "سارة خالد", "سارہ خالد"]}]})),
        (24_300, json!({"in": "call", "data": {"state": "paused", "wall": wall("11:00:24")}})),
        (24_500, json!({"in": "call", "data": {"state": "live", "wall": wall("11:05:00")}})),
        (30_000, json!({"in": "break", "data": {"side": "me"}})),
        (33_000, json!({"in": "relay", "data": "away"})),
        (41_000, json!({"in": "relay", "data": "on"})),
        (51_000, json!({"in": "gone", "data": {"side": "me", "ear_line": 12, "reason": "echo"}})),
        (52_000, json!({"in": "command", "data": {"command": "fact.pick", "command_id": "k-1", "call": "c_1", "data": {"line_id": "them-1", "fact_id": "them-1/f1", "reading": 0}}})),
        (53_000, json!("not an input")),
    ];
    for (at, value) in app {
        run.plan(at, false, value);
    }
    // The relay may only bring results.
    run.plan(54_000, true, json!({"in": "call", "data": {"state": "ended"}}));
    run.plan(55_000, true, json!({"in": "settled", "data": {"line_id": "them-900"}}));
    run.plan(69_000, false, json!({"in": "call", "data": {"state": "after", "wall": wall("11:05:45"), "captions": "off"}}));
    run.plan(69_900, false, json!({"in": "call", "data": {"state": "ended", "wall": wall("11:05:46"), "checks": "off"}}));
}

fn main() {
    let mut words = std::env::args().skip(1);
    let first = words.next();
    let file = if first.as_deref() == Some("--write") { words.next() } else { None };
    // Fourteen lines are enough for every sentence and for what else a call can bring.
    let hours: f64 = if file.is_some() { 70.0 / 3_600.0 } else { first.and_then(|text| text.parse().ok()).unwrap_or(3.0) };
    let length = (hours * 3_600_000.0) as u64;
    let state = json!({"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed",
        "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "file_id": "p_1"});
    let mut phone = Call::default();
    let opened = phone.open("c_1", Now { steady_ms: START, rec_ms: 0 }, &state.to_string(), true);
    assert!(opened.starts_with('n'), "{opened}");
    let written = vec![json!({"at": 0, "from": "open", "text": state.to_string()})];
    let mut run = Run { phone, next: None, written, waiting: BTreeMap::new(), order: 0, took: Vec::new(), sent: 0, sent_bytes: 0, kinds: BTreeMap::new(), jobs: BTreeMap::new(), job_bytes: 0, answers: 0 };
    if file.is_some() {
        others(&mut run);
    }
    let pieces = if file.is_some() { 5 } else { 16 };
    let (mut start, mut n) = (1_000u64, 0usize);
    let mut lines = 0u64;
    while start + 6_000 < length {
        let them = n % 2 == 0;
        let (text, _) = if them { THEM[n / 2 % 4] } else { ME[n / 2 % 5] };
        let (side, lang) = if them { ("them", "en") } else { ("me", "ar") };
        let words: Vec<&str> = text.split(' ').collect();
        let step = 4_000 / words.len() as u64;
        for piece in 1..=pieces {
            let at = start + piece * 4_000 / pieces;
            let heard = ((piece * 4_000 / pieces / step) as usize).clamp(1, words.len());
            let fixed = heard.saturating_sub(2);
            run.plan(at, false, json!({"in": "words", "data": {"side": side, "ear_line": n + 1, "start_ms": start, "fixed": &words[..fixed], "moving": &words[fixed..heard], "lang": lang}}));
        }
        let timed: Vec<Value> = words.iter().enumerate()
            .map(|(i, word)| json!({"text": word, "start_ms": start + i as u64 * step, "end_ms": start + (i as u64 + 1) * step - 20, "conf": 0.95})).collect();
        run.plan(start + 4_150, false, json!({"in": "end", "data": {"side": side, "ear_line": n + 1, "start_ms": start, "end_ms": start + 4_000, "text": text, "words": timed, "conf": 0.95, "lang": lang}}));
        lines += 1;
        n += 1;
        start += 4_500;
        run.until(start);
    }
    run.until(length);
    if let Some(file) = file {
        let text: String = run.written.iter().map(|line| format!("{line}\n")).collect();
        std::fs::write(&file, text).expect("the file");
        println!("{} inputs in {file}", run.written.len());
        return;
    }
    let total: u64 = run.took.iter().sum();
    let count = run.took.len();
    let tenth = count / 10;
    let (first, last): (u64, u64) = (run.took[..tenth].iter().sum(), run.took[count - tenth..].iter().sum());
    run.took.sort_unstable();
    let mut usage: libc::rusage = unsafe { std::mem::zeroed() };
    unsafe { libc::getrusage(libc::RUSAGE_SELF, &mut usage) };
    println!("{hours} h, {lines} lines, {count} calls into the keeper");
    println!("processor time {:.2} s = {:.4}% of one core over the call", total as f64 / 1e6, total as f64 / 10.0 / length as f64);
    println!("one call: middle {} us, 99 of 100 under {} us, slowest {} us", run.took[count / 2], run.took[count * 99 / 100], run.took[count - 1]);
    println!("first tenth of the call {:.3} s, last tenth {:.3} s", first as f64 / 1e6, last as f64 / 1e6);
    println!("most memory of this program (with this test's own lists): {:.1} MB", usage.ru_maxrss as f64 / if cfg!(target_os = "macos") { 1048576.0 } else { 1024.0 });
    println!("stream: {} messages, {:.2} MB an hour; jobs {:.2} MB an hour {:?}; answers of the relay {:.2} MB an hour", run.sent, run.sent_bytes as f64 / 1e6 / hours, run.job_bytes as f64 / 1e6 / hours, run.jobs, run.answers as f64 / 1e6 / hours);
    let mut kinds: Vec<_> = run.kinds.into_iter().collect();
    kinds.sort_by_key(|kind| std::cmp::Reverse(kind.1.1));
    for (kind, (number, bytes)) in kinds {
        println!("  {kind}: {number}, {:.2} MB an hour", bytes as f64 / 1e6 / hours);
    }
}

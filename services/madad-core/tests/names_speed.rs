//! How long `NameList::find` takes on a 15-word line with 100 names (invented, Arabic and English forms). Ignored by
//! default; run in a release build:
//!     cargo test --release --test names_speed -- --ignored --nocapture
//! The budget is under 1 ms a line.

use std::hint::black_box;
use std::time::Instant;

use madad_core::names::{NameIn, NameList};
use madad_core::text::tokens;

const FIRST: [(&str, &str); 25] = [
    ("Tariq", "طارق"),
    ("Rania", "رانيا"),
    ("Bilal", "بلال"),
    ("Huda", "هدى"),
    ("Faisal", "فيصل"),
    ("Layla", "ليلى"),
    ("Omar", "عمر"),
    ("Samira", "سميرة"),
    ("Zayd", "زيد"),
    ("Nadia", "نادية"),
    ("Karim", "كريم"),
    ("Dalia", "داليا"),
    ("Hassan", "حسن"),
    ("Maryam", "مريم"),
    ("Ziad", "زياد"),
    ("Amal", "أمل"),
    ("Rashid", "راشد"),
    ("Salma", "سلمى"),
    ("Jamal", "جمال"),
    ("Hind", "هند"),
    ("Adel", "عادل"),
    ("Reem", "ريم"),
    ("Majid", "ماجد"),
    ("Lubna", "لبنى"),
    ("Sultan", "سلطان"),
];

const FAMILY: [(&str, &str); 14] = [
    ("Al Qasimi", "القاسمي"),
    ("Haddad", "حداد"),
    ("Al Najjar", "النجار"),
    ("Barakat", "بركات"),
    ("Al Shamsi", "الشامسي"),
    ("Khoury", "خوري"),
    ("Al Tamimi", "التميمي"),
    ("Saleh", "صالح"),
    ("Al Harbi", "الحربي"),
    ("Nasser", "ناصر"),
    ("Al Zaabi", "الزعابي"),
    ("Darwish", "درويش"),
    ("Al Marri", "المري"),
    ("Hamdi", "حمدي"),
];

const COMPANY: [(&str, &str); 15] = [
    ("Wahat", "واحة"),
    ("Sahab", "سحاب"),
    ("Najm", "نجم"),
    ("Bayan", "بيان"),
    ("Rimal", "رمال"),
    ("Qimam", "قمم"),
    ("Yaqut", "ياقوت"),
    ("Marjan", "مرجان"),
    ("Fajr", "فجر"),
    ("Thuraya", "ثريا"),
    ("Dana", "دانة"),
    ("Sanabel", "سنابل"),
    ("Mizan", "ميزان"),
    ("Afaq", "آفاق"),
    ("Rawabi", "روابي"),
];

const PLACE: [(&str, &str); 10] = [
    ("Wadi Saqr", "وادي صقر"),
    ("Ras Hamra", "رأس حمراء"),
    ("Jebel Nour", "جبل نور"),
    ("Khor Lulu", "خور لؤلؤ"),
    ("Bandar Qamar", "بندر قمر"),
    ("Madinat Zahr", "مدينة زهر"),
    ("Ain Fida", "عين فداء"),
    ("Tal Rimah", "تل رماح"),
    ("Dar Saba", "دار سبأ"),
    ("Qasr Wafi", "قصر وافي"),
];

const PRODUCT: [(&str, &str); 5] = [
    ("BrightLedger", "برايت ليدجر"),
    ("CloudPilot", "كلاود بايلوت"),
    ("FalconPay", "فالكون باي"),
    ("Desert Desk", "ديزرت ديسك"),
    ("Oasis Sync", "واحة سينك"),
];

/// 70 people, 15 companies, 10 places, 5 products: 100 invented names.
fn hundred_names() -> Vec<NameIn> {
    let name = |id: String, kind: &str, forms: [String; 2]| NameIn { id, kind: Some(kind.to_string()), forms: forms.to_vec() };
    let mut out = Vec::new();
    for i in 0..70 {
        let ((first, first_ar), (family, family_ar)) = (FIRST[i % 25], FAMILY[(i * 3 + i / 25) % 14]);
        out.push(name(format!("p{i}"), "person", [format!("{first} {family}"), format!("{first_ar} {family_ar}")]));
    }
    let kinds = [("Trading", "للتجارة"), ("Logistics", "للخدمات اللوجستية"), ("Systems", "للأنظمة")];
    for (i, (word, word_ar)) in COMPANY.iter().enumerate() {
        let (kind, kind_ar) = kinds[i % 3];
        out.push(name(format!("c{i}"), "company", [format!("{word} {kind}"), format!("{word_ar} {kind_ar}")]));
    }
    for (i, (en, ar)) in PLACE.iter().enumerate() {
        out.push(name(format!("l{i}"), "place", [en.to_string(), ar.to_string()]));
    }
    for (i, (en, ar)) in PRODUCT.iter().enumerate() {
        out.push(name(format!("d{i}"), "product", [en.to_string(), ar.to_string()]));
    }
    out
}

/// Mean microseconds of one `find` on the line.
fn time_find(list: &NameList, line: &str, lang: &str) -> f64 {
    for _ in 0..200 {
        black_box(list.find(black_box(line), lang));
    }
    let rounds = 3000;
    let start = Instant::now();
    for _ in 0..rounds {
        black_box(list.find(black_box(line), lang));
    }
    start.elapsed().as_secs_f64() * 1e6 / rounds as f64
}

#[test]
#[ignore = "speed: run with --release --ignored"]
fn find_takes_under_a_millisecond() {
    let names = hundred_names();
    assert_eq!(names.len(), 100);
    let list = NameList::new(&names);
    let lines = [
        ("en", "Tariq Haddad said the Wahat Trading contract is ready and Rania will call Bilal tomorrow"),
        ("en", "Tareq Hadad said the Wahat Tradng contract is ready and Raniya will call Bilaal tomorow"),
        ("ar", "قال طارق حداد إن عقد واحة للتجارة جاهز وستتصل رانيا مع بلال غدا في وادي"),
        ("en", "okay we can start on Sunday if you agree and send the papers before noon"),
    ];
    let mut worst: f64 = 0.0;
    for (lang, line) in lines {
        assert_eq!(tokens(line, lang).len(), 15, "15 words: {line}");
        let found: Vec<String> = list.find(line, lang).iter().map(|f| format!("{} ({}, {})", f.text, f.ids[0], f.how)).collect();
        let micros = time_find(&list, line, lang);
        println!("{micros:8.1} µs  [{lang}] {line}\n           found: {}", found.join(", "));
        worst = worst.max(micros);
    }
    println!("worst: {worst:.1} µs a line, 100 names");
    if !cfg!(debug_assertions) {
        assert!(worst < 1000.0, "find took {worst:.1} µs, over 1 ms");
    }
}

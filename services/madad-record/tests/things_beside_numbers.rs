//! "500 riyals for the door and 900 riyals for the gate": the numbers of a translation are right and in their order, and the things have
//! changed places. No code knows the words for a door. What it can prove has no mark; for everything else a second engine is asked, and
//! where the two do not say the same, or nobody answers, the translation is marked. The same for "the shop, not the warehouse" and for who
//! gives and who takes. All sentences are invented.

mod one_line;

use one_line::{Call, is_marked};

/// Each in English, Arabic and Urdu: what was said, and the same with the things in each other's place.
const OPEN: [([&str; 3], [&str; 3]); 6] = [
    (
        ["We pay 500 riyals for the door and 900 riyals for the gate.", "ندفع 500 ريال للباب و900 ريال للبوابة.", "ہم دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
        ["We pay 500 riyals for the gate and 900 riyals for the door.", "ندفع 500 ريال للبوابة و900 ريال للباب.", "ہم گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال دیں گے۔"],
    ),
    (
        ["We need 3 trucks and 8 workers.", "نحتاج 3 شاحنات و8 عمال.", "ہمیں 3 ٹرک اور 8 مزدور چاہئیں۔"],
        ["We need 3 workers and 8 trucks.", "نحتاج 3 عمال و8 شاحنات.", "ہمیں 3 مزدور اور 8 ٹرک چاہئیں۔"],
    ),
    (
        ["The kitchen costs 7,000 riyals and the garden costs 4,000 riyals.", "المطبخ يكلف 7,000 ريال والحديقة تكلف 4,000 ريال.", "باورچی خانہ 7,000 ریال کا ہے اور باغ 4,000 ریال کا ہے۔"],
        ["The garden costs 7,000 riyals and the kitchen costs 4,000 riyals.", "الحديقة تكلف 7,000 ريال والمطبخ يكلف 4,000 ريال.", "باغ 7,000 ریال کا ہے اور باورچی خانہ 4,000 ریال کا ہے۔"],
    ),
    (
        ["The paint takes 3 days and the floor takes 5 days.", "الدهان ياخذ 3 أيام والأرضية تاخذ 5 أيام.", "رنگ میں 3 دن لگیں گے اور فرش میں 5 دن لگیں گے۔"],
        ["The floor takes 3 days and the paint takes 5 days.", "الأرضية تاخذ 3 أيام والدهان ياخذ 5 أيام.", "فرش میں 3 دن لگیں گے اور رنگ میں 5 دن لگیں گے۔"],
    ),
    (
        ["The discount is 10% on chairs and 15% on tables.", "الخصم 10% على الكراسي و15% على الطاولات.", "کرسیوں پر 10% اور میزوں پر 15% رعایت ہے۔"],
        ["The discount is 10% on tables and 15% on chairs.", "الخصم 10% على الطاولات و15% على الكراسي.", "میزوں پر 10% اور کرسیوں پر 15% رعایت ہے۔"],
    ),
    (
        ["The electrician comes on Monday and the plumber comes on Thursday.", "الكهربائي يجي يوم الاثنين والسباك يجي يوم الخميس.", "الیکٹریشن پیر کو آئے گا اور پلمبر جمعرات کو آئے گا۔"],
        ["The plumber comes on Monday and the electrician comes on Thursday.", "السباك يجي يوم الاثنين والكهربائي يجي يوم الخميس.", "پلمبر پیر کو آئے گا اور الیکٹریشن جمعرات کو آئے گا۔"],
    ),
];

/// The code knows a word beside one of the numbers in all three languages, or one of them has no thing of its own.
/// "X, not Y" with the "not" at the other one.
const DENIED: [([&str; 3], [&str; 3]); 3] = [
    (
        ["I will pay the shop, not the warehouse.", "بدفع للمحل، مو للمستودع.", "میں دکان کو دوں گا، گودام کو نہیں۔"],
        ["I will pay the warehouse, not the shop.", "ما بدفع للمحل، بس للمستودع.", "میں گودام کو دوں گا، دکان کو نہیں۔"],
    ),
    (
        ["We want the paint, not the glue.", "نبغى الدهان، مو الصمغ.", "ہمیں رنگ چاہیے، گوند نہیں۔"],
        ["We don't want the paint, but the glue.", "نبغى الصمغ، مو الدهان.", "ہمیں رنگ نہیں بلکہ گوند چاہیے۔"],
    ),
    (
        ["Send the invoice, not the contract.", "أرسل الفاتورة، مو العقد.", "انوائس بھیجیں، معاہدہ نہیں۔"],
        ["Send the contract, not the invoice.", "أرسل العقد، مو الفاتورة.", "معاہدہ بھیجیں، انوائس نہیں۔"],
    ),
];

/// Each in English, Arabic and Urdu: who gives and who takes, and the same turned round.
const PEOPLE: [([&str; 3], [&str; 3]); 2] = [
    (
        ["Khalid pays Fahad on Monday.", "خالد يدفع لفهد يوم الاثنين.", "خالد پیر کو فہد کو پیسے دیں گے۔"],
        ["Fahad pays Khalid on Monday.", "فهد يدفع لخالد يوم الاثنين.", "فہد پیر کو خالد کو پیسے دیں گے۔"],
    ),
    (
        ["Khalid sent the paper to Fahad.", "خالد أرسل الورقة لفهد.", "خالد نے فہد کو کاغذ بھیجا۔"],
        ["Fahad sent the paper to Khalid.", "فهد أرسل الورقة لخالد.", "فہد نے خالد کو کاغذ بھیجا۔"],
    ),
];

const PROVEN: [[&str; 3]; 18] = [
    ["You pay 60% now and 40% after the delivery.", "تدفعون 60% الحين و40% بعد التسليم.", "آپ 60% ابھی دیں گے اور 40% ڈیلیوری کے بعد۔"],
    ["The small one is 700 riyals and the big one is 900 riyals.", "الصغير سعره 700 ريال والكبير سعره 900 ريال.", "چھوٹا والا 700 ریال کا ہے اور بڑا والا 900 ریال کا ہے۔"],
    ["First 35,000 riyals, then 8,000 riyals a month.", "أول شي 35,000 ريال، وبعدين 8,000 ريال في الشهر.", "پہلے 35,000 ریال، پھر 8,000 ریال ماہانہ۔"],
    ["Did you say 15% or 50%?", "قلت 15% أو 50%؟", "آپ نے 15% کہا یا 50%؟"],
    ["Fifteen or fifty?", "خمسة عشر أم خمسون؟", "پندرہ یا پچاس؟"],
    ["Just to be sure: fifteen, one-five, or fifty, five-zero?", "للتأكد فقط: خمسة عشر أم خمسون؟", "صرف تصدیق کے لیے: پندرہ یا پچاس؟"],
    ["We need 3 or 4 chairs.", "نحتاج 3 أو 4 كراسي.", "ہمیں 3 یا 4 کرسیاں چاہئیں۔"],
    ["The warehouse is not open on Friday, so come on Saturday.", "المستودع مو فاتح يوم الجمعة، تعالوا يوم السبت.", "گودام جمعے کو کھلا نہیں ہوتا، اس لیے ہفتے کو آئیں۔"],
    ["Ask Khalid, not Fahad.", "اسأل خالد، لا فهد.", "فہد سے نہیں، خالد سے پوچھیں۔"],
    ["No, sorry, come on Saturday, not on Friday.", "لا، آسف، تعال السبت، وليس الجمعة.", "نہیں، معذرت، ہفتے کو آئیں، جمعے کو نہیں۔"],
    ["The visa takes 10 days, but it isn't included.", "الفيزا تاخذ 10 أيام، بس مو داخلة.", "ویزے میں 10 دن لگتے ہیں، لیکن یہ شامل نہیں ہے۔"],
    ["Khalid asked for 12%, and I said no.", "خالد طلب 12%، وأنا قلت لا.", "خالد نے 12% مانگا، اور میں نے کہا نہیں۔"],
    ["Ask Khalid, not Fahad.", "اسأل خالد، مو فهد.", "خالد سے پوچھیں، فہد سے نہیں۔"],
    ["Come on Saturday, not on Friday.", "تعال السبت، مو الجمعة.", "ہفتے کو آئیں، جمعے کو نہیں۔"],
    ["Khalid and Fahad will come on Monday.", "خالد وفهد جايين يوم الاثنين.", "خالد اور فہد پیر کو آئیں گے۔"],
    ["Khalid pays Fahad on Monday.", "خالد يدفع لفهد يوم الاثنين.", "خالد پیر کو فہد کو پیسے دیں گے۔"],
    ["Khalid sent the paper to Fahad.", "خالد أرسل الورقة لفهد.", "خالد نے فہد کو کاغذ بھیجا۔"],
    ["The price is 60,000 riyals, not 16,000 riyals.", "السعر 60,000 ريال، مو 16,000 ريال.", "قیمت 60,000 ریال ہے، 16,000 ریال نہیں۔"],
];

const LANGS: [&str; 3] = ["en", "ar", "ur"];

fn ways() -> impl Iterator<Item = (usize, usize)> {
    (0..3).flat_map(|from| (0..3).map(move |to| (from, to))).filter(|(from, to)| from != to)
}

/// `own`: what ear 1 wrote. `second`: what the model says when it is asked. `None`: nobody answers.
fn play(from: &str, to: &str, line: &str, own: &str, second: Option<&str>) -> Call {
    let mut call = Call::new(from, to, &[vec!["Khalid", "خالد"], vec!["Fahad", "فهد", "فہد"]]);
    call.end_with(line, from, Some(own));
    call.heard(2_900, line);
    let made = call.now()["shown"]["text"].as_str().expect("the words of the line").to_string();
    if let Some(second) = second.filter(|_| !call.asked.is_empty()) {
        call.answer(3_300, &made, second);
    }
    call.until(20_000);
    call
}

#[test]
fn things_that_change_places_never_stand_there_without_a_mark() {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in OPEN.iter().chain(&DENIED) {
            let line = right[from];
            for (own, second, must) in [
                (right[to], Some(right[to]), false),
                (turned[to], Some(right[to]), true),
                (right[to], Some(turned[to]), true),
                (right[to], None, true),
                (turned[to], None, true),
            ] {
                let call = play(LANGS[from], LANGS[to], line, own, second);
                if is_marked(call.now()) != must {
                    bad.push(format!("{}-{} {line} | {own} | {second:?}: {}", LANGS[from], LANGS[to], call.now()["translation"]));
                }
            }
        }
    }
    assert!(bad.is_empty(), "{} of {}: {:#?}", bad.len(), 5 * 6 * (OPEN.len() + DENIED.len()), bad.iter().take(12).collect::<Vec<_>>());
}

/// "Before" joins the two days and belongs to neither of them; each language has it at another place.
#[test]
fn a_word_between_two_days_is_no_sure_mark_on_a_right_translation() {
    let right = [
        ["Saturday comes before Sunday.", "يأتي السبت قبل الأحد.", "ہفتہ اتوار سے پہلے آتا ہے۔"],
        ["Monday comes after Sunday.", "يأتي الاثنين بعد الأحد.", "پیر اتوار کے بعد آتا ہے۔"],
    ];
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for row in &right {
            let call = play(LANGS[from], LANGS[to], row[from], row[to], Some(row[to]));
            if is_marked(call.now()) {
                bad.push(format!("{}-{} {} | {}: {}", LANGS[from], LANGS[to], row[from], row[to], call.now()["translation"]));
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

/// "علينا ولا عليكم" is "on us or on you", and no "on us, not on you". The second engine is right too, in other words.
#[test]
fn an_or_that_looks_like_a_not_is_no_contrast() {
    let line = "والتوصيل علينا ولا عليكم؟";
    let ur = ["اور ڈیلیوری ہمیں کرنی ہوگی یا آپ لوگوں کو؟", "اور ڈیلیوری کا خرچ ہمیں اٹھانا ہوگا یا آپ لوگوں کو؟"];
    for (own, second) in [(ur[0], ur[1]), (ur[1], ur[0])] {
        let call = play("ar", "ur", line, own, Some(second));
        assert!(!is_marked(call.now()), "{own} | {second}: {}", call.now()["translation"]);
    }
}

#[test]
fn nobody_is_asked_where_the_places_can_be_proven() {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for right in &PROVEN {
            let call = play(LANGS[from], LANGS[to], right[from], right[to], None);
            if is_marked(call.now()) || !call.asked.is_empty() {
                bad.push(format!("{}-{} {} | {}: asked {}, {}", LANGS[from], LANGS[to], right[from], right[to], call.asked.len(), call.now()["translation"]["doubt"]));
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

/// Where the code knows the words, two engines with the same mistake do not get through either.
#[test]
fn a_known_word_beside_the_other_number_is_marked_whoever_says_it() {
    let turned = [
        ["You pay 60% after the delivery and 40% now.", "تدفعون 60% بعد التسليم و40% الحين.", "آپ 60% ڈیلیوری کے بعد دیں گے اور 40% ابھی۔"],
        ["The big one is 700 riyals and the small one is 900 riyals.", "الكبير سعره 700 ريال والصغير سعره 900 ريال.", "بڑا والا 700 ریال کا ہے اور چھوٹا والا 900 ریال کا ہے۔"],
    ];
    for (from, to) in ways() {
        for (right, turned) in PROVEN.iter().zip(&turned) {
            let call = play(LANGS[from], LANGS[to], right[from], turned[to], Some(turned[to]));
            assert!(is_marked(call.now()), "{} | {}: {}", right[from], turned[to], call.now()["translation"]);
        }
    }
}

/// Who gives stands in front, or the other one has a "to" beside it. Where that is another person in the translation, a second engine is
/// asked.
#[test]
fn who_gives_and_who_takes_never_change_places_without_a_mark() {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in &PEOPLE {
            for second in [Some(right[to]), None] {
                let call = play(LANGS[from], LANGS[to], right[from], turned[to], second);
                if !is_marked(call.now()) && call.now()["translation"]["text"] != right[to] {
                    bad.push(format!("{}-{} {} | {} | {second:?}", LANGS[from], LANGS[to], right[from], turned[to]));
                }
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

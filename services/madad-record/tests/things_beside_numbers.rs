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

/// The list of a user can have one name two times: two people, or one that was written down twice.
#[test]
fn a_name_that_is_on_the_list_two_times_changes_places_with_a_mark_too() {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in &PEOPLE {
            let twice = [vec!["Khalid", "خالد"], vec!["Fahad", "فهد", "فہد"], vec!["Fahad", "فهد", "فہد"], vec!["Khalid", "خالد"]];
            let mut call = Call::new(LANGS[from], LANGS[to], &twice);
            call.end_with(right[from], LANGS[from], Some(turned[to]));
            call.heard(2_900, right[from]);
            call.until(20_000);
            if !is_marked(call.now()) {
                bad.push(format!("{}-{} {} | {}: {}", LANGS[from], LANGS[to], right[from], turned[to], call.now()["facts"]));
            }
        }
    }
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// The second engine leaves the coin out, or one price stands in the line two times: then the two cannot be compared by their numbers
/// alone, and that is no "they say the same".
#[test]
fn two_translations_that_cannot_be_compared_do_not_agree() {
    let cases = [
        ("en", "ar", "We pay 500 riyals for the door and 900 riyals for the gate.", "ندفع 500 ريال للبوابة و900 ريال للباب.", "ندفع 500 ريال للباب و900 للبوابة."),
        ("en", "ar", "We pay 500 for the door, 500 for the window and 900 for the gate.", "ندفع 500 للبوابة و500 للشباك و900 للباب.", "ندفع 500 للباب و500 للشباك و900 للبوابة."),
        ("ar", "en", "ندفع 500 للباب و500 للشباك و900 للبوابة.", "We pay 500 for the gate, 500 for the window and 900 for the door.", "We pay 500 for the door, 500 for the window and 900 for the gate."),
        ("en", "ur", "We pay 500 for the door, 500 for the window and 900 for the gate.", "ہم گیٹ کے لیے 500، کھڑکی کے لیے 500 اور دروازے کے لیے 900 دیں گے۔", "ہم دروازے کے لیے 500، کھڑکی کے لیے 500 اور گیٹ کے لیے 900 دیں گے۔"),
    ];
    let mut bad = Vec::new();
    for (from, to, line, right, turned) in cases.map(|(from, to, line, turned, right)| (from, to, line, right, turned)) {
        for (first, second) in [(turned, right), (right, turned)] {
            let call = play(from, to, line, first, Some(second));
            if !is_marked(call.now()) && call.now()["translation"]["text"] != right {
                bad.push(format!("{from}-{to} {first} | {second}: {}", call.now()["translation"]));
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

/// A day, a name or "today" in front of the line stands beside the first number in both, and says nothing about the door and the gate.
const IN_FRONT: [([&str; 3], [&str; 3]); 8] = [
    (
        ["On Monday we pay 500 riyals for the door and 900 riyals for the gate.", "يوم الاثنين ندفع 500 ريال للباب و900 ريال للبوابة.", "پیر کو ہم دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
        ["On Monday we pay 500 riyals for the gate and 900 riyals for the door.", "يوم الاثنين ندفع 500 ريال للبوابة و900 ريال للباب.", "پیر کو ہم گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال دیں گے۔"],
    ),
    (
        ["Khalid pays 500 riyals for the door and 900 riyals for the gate.", "خالد يدفع 500 ريال للباب و900 ريال للبوابة.", "خالد دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
        ["Khalid pays 500 riyals for the gate and 900 riyals for the door.", "خالد يدفع 500 ريال للبوابة و900 ريال للباب.", "خالد گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال دیں گے۔"],
    ),
    (
        ["Today we pay 500 riyals for the door and 900 riyals for the gate.", "اليوم ندفع 500 ريال للباب و900 ريال للبوابة.", "آج ہم دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
        ["Today we pay 500 riyals for the gate and 900 riyals for the door.", "اليوم ندفع 500 ريال للبوابة و900 ريال للباب.", "آج ہم گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال دیں گے۔"],
    ),
    (
        ["The new door is 500 riyals and the window is 900 riyals.", "الباب الجديد بـ 500 ريال والشباك بـ 900 ريال.", "نیا دروازہ 500 ریال کا ہے اور کھڑکی 900 ریال کی ہے۔"],
        ["The new window is 500 riyals and the door is 900 riyals.", "الشباك الجديد بـ 500 ريال والباب بـ 900 ريال.", "نئی کھڑکی 500 ریال کی ہے اور دروازہ 900 ریال کا ہے۔"],
    ),
    (
        ["After the delivery we pay 500 riyals for the door and 900 riyals for the gate.", "بعد التسليم ندفع 500 ريال للباب و900 ريال للبوابة.", "ڈیلیوری کے بعد ہم دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
        ["After the delivery we pay 500 riyals for the gate and 900 riyals for the door.", "بعد التسليم ندفع 500 ريال للبوابة و900 ريال للباب.", "ڈیلیوری کے بعد ہم گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال دیں گے۔"],
    ),
    (
        ["Khalid will pay the shop, not the warehouse.", "خالد بيدفع للمحل، مو للمستودع.", "خالد دکان کو دیں گے، گودام کو نہیں۔"],
        ["Khalid will pay the warehouse, not the shop.", "خالد بيدفع للمستودع، مو للمحل.", "خالد گودام کو دیں گے، دکان کو نہیں۔"],
    ),
    (
        ["Today I will pay the shop, not the warehouse.", "اليوم بدفع للمحل، مو للمستودع.", "آج میں دکان کو دوں گا، گودام کو نہیں۔"],
        ["Today I will pay the warehouse, not the shop.", "اليوم بدفع للمستودع، مو للمحل.", "آج میں گودام کو دوں گا، دکان کو نہیں۔"],
    ),
    (
        ["On Monday I will pay the shop, not the warehouse.", "يوم الاثنين بدفع للمحل، مو للمستودع.", "پیر کو میں دکان کو دوں گا، گودام کو نہیں۔"],
        ["On Monday I will pay the warehouse, not the shop.", "يوم الاثنين بدفع للمستودع، مو للمحل.", "پیر کو میں گودام کو دوں گا، دکان کو نہیں۔"],
    ),
];

#[test]
fn a_word_in_front_of_the_line_proves_nothing_about_the_things() {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in &IN_FRONT {
            for (own, second) in [(turned[to], None), (turned[to], Some(right[to])), (right[to], Some(turned[to]))] {
                let call = play(LANGS[from], LANGS[to], right[from], own, second);
                if !is_marked(call.now()) && call.now()["translation"]["text"] != right[to] {
                    bad.push(format!("{}-{} {} | {own} | {second:?}", LANGS[from], LANGS[to], right[from]));
                }
            }
        }
    }
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// Nobody hears a comma: the "not" of English and Arabic belongs to the number behind it, that of Urdu to the one in front of it.
#[test]
fn a_not_between_two_prices_without_a_comma_stays_with_its_own() {
    let right = ["The price is 500 riyals not 900 riyals.", "السعر 500 ريال مو 900 ريال.", "قیمت 500 ریال ہے 900 ریال نہیں۔"];
    let turned = ["The price is 900 riyals not 500 riyals.", "السعر 900 ريال مو 500 ريال.", "قیمت 500 ریال نہیں 900 ریال ہے۔"];
    let mut bad = Vec::new();
    for (from, to) in ways() {
        let call = play(LANGS[from], LANGS[to], right[from], right[to], Some(right[to]));
        if is_marked(call.now()) {
            bad.push(format!("{}-{} a needless mark: {}", LANGS[from], LANGS[to], right[to]));
        }
        for (own, second) in [(turned[to], None), (turned[to], Some(right[to])), (right[to], Some(turned[to]))] {
            let call = play(LANGS[from], LANGS[to], right[from], own, second);
            if !is_marked(call.now()) && call.now()["translation"]["text"] != right[to] {
                bad.push(format!("{}-{} {} | {own} | {second:?}", LANGS[from], LANGS[to], right[from]));
            }
        }
    }
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// Every way in which each pair can come out wrong: nobody answers, the second engine is right, and the second one is the wrong one.
fn without_a_mark(pairs: &[([&str; 3], [&str; 3])]) -> Vec<String> {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in pairs {
            for (own, second) in [(turned[to], None), (turned[to], Some(right[to])), (right[to], Some(turned[to]))] {
                let call = play(LANGS[from], LANGS[to], right[from], own, second);
                if !is_marked(call.now()) && call.now()["translation"]["text"] != right[to] {
                    bad.push(format!("{}-{} {} | {own} | {second:?}", LANGS[from], LANGS[to], right[from]));
                }
            }
        }
    }
    bad
}

/// The first and the last one change places, and the one between them stays. It can be one that is known here, and then it proves nothing
/// about the other two.
const THREE: [([&str; 3], [&str; 3]); 3] = [
    (
        [
            "The hotel room is 500 riyals, the visa is 900 riyals and the ticket is 700 riyals.",
            "غرفة الفندق 500 ريال، التأشيرة 900 ريال والتذكرة 700 ريال.",
            "ہوٹل کا کمرہ 500 ریال، ویزا 900 ریال اور ٹکٹ 700 ریال کا ہے۔",
        ],
        [
            "The ticket is 500 riyals, the visa is 900 riyals and the hotel room is 700 riyals.",
            "التذكرة 500 ريال، التأشيرة 900 ريال وغرفة الفندق 700 ريال.",
            "ٹکٹ 500 ریال، ویزا 900 ریال اور ہوٹل کا کمرہ 700 ریال کا ہے۔",
        ],
    ),
    (
        [
            "The door is 500 riyals, the gate is 900 riyals and the window is 700 riyals.",
            "الباب 500 ريال، البوابة 900 ريال والشباك 700 ريال.",
            "دروازہ 500 ریال، گیٹ 900 ریال اور کھڑکی 700 ریال کی ہے۔",
        ],
        [
            "The window is 500 riyals, the gate is 900 riyals and the door is 700 riyals.",
            "الشباك 500 ريال، البوابة 900 ريال والباب 700 ريال.",
            "کھڑکی 500 ریال، گیٹ 900 ریال اور دروازہ 700 ریال کا ہے۔",
        ],
    ),
    (
        [
            "The door is 500 riyals, the gate is 900 riyals, the lamp is 300 riyals and the window is 700 riyals.",
            "الباب 500 ريال، البوابة 900 ريال، المصباح 300 ريال والشباك 700 ريال.",
            "دروازہ 500 ریال، گیٹ 900 ریال، بتی 300 ریال اور کھڑکی 700 ریال کی ہے۔",
        ],
        [
            "The window is 500 riyals, the gate is 900 riyals, the lamp is 300 riyals and the door is 700 riyals.",
            "الشباك 500 ريال، البوابة 900 ريال، المصباح 300 ريال والباب 700 ريال.",
            "کھڑکی 500 ریال، گیٹ 900 ریال، بتی 300 ریال اور دروازہ 700 ریال کا ہے۔",
        ],
    ),
];

#[test]
fn the_first_and_the_last_of_three_change_places_with_a_mark_too() {
    let bad = without_a_mark(&THREE);
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// "قیمت 500 ریال ہے 900 ریال نہیں": in Urdu nothing stands between the two, and still they are not one thing.
#[test]
fn a_not_behind_the_second_of_two_prices_stays_there() {
    let pairs = [
        (
            ["The price is 500 riyals not 900 riyals.", "السعر 500 ريال مو 900 ريال.", "قیمت 500 ریال ہے 900 ریال نہیں۔"],
            ["The price is not 500 riyals but 900 riyals.", "السعر مو 500 ريال بل 900 ريال.", "قیمت 500 ریال نہیں 900 ریال ہے۔"],
        ),
        (["It is 15 not 50.", "هو 15 مو 50.", "15 ہے 50 نہیں۔"], ["It is not 15 but 50.", "مو 15 بل 50.", "15 نہیں 50 ہے۔"]),
        (["The discount is 10% not 15%.", "الخصم 10% مو 15%.", "رعایت 10% ہے 15% نہیں۔"], ["The discount is not 10% but 15%.", "الخصم مو 10% بل 15%.", "رعایت 10% نہیں 15% ہے۔"]),
    ];
    let bad = without_a_mark(&pairs);
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// A name that stands in the line two times gives or takes at one of the two places.
#[test]
fn a_name_that_stands_there_two_times_gives_and_takes_as_before() {
    let pairs = [
        (
            ["Khalid pays Fahad on Monday and Fahad signs.", "خالد يدفع لفهد يوم الاثنين وفهد يوقع.", "خالد پیر کو فہد کو پیسے دیں گے اور فہد دستخط کریں گے۔"],
            ["Fahad pays Khalid on Monday and Fahad signs.", "فهد يدفع لخالد يوم الاثنين وفهد يوقع.", "فہد پیر کو خالد کو پیسے دیں گے اور فہد دستخط کریں گے۔"],
        ),
        (
            ["Khalid sent the paper to Fahad, and Khalid has a copy.", "خالد أرسل الورقة لفهد، وخالد عنده نسخة.", "خالد نے فہد کو کاغذ بھیجا، اور خالد کے پاس کاپی ہے۔"],
            ["Fahad sent the paper to Khalid, and Khalid has a copy.", "فهد أرسل الورقة لخالد، وخالد عنده نسخة.", "فہد نے خالد کو کاغذ بھیجا، اور خالد کے پاس کاپی ہے۔"],
        ),
    ];
    let bad = without_a_mark(&pairs);
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
    let needless: Vec<String> = ways()
        .flat_map(|(from, to)| pairs.iter().map(move |(right, _)| (from, to, right)))
        .filter(|(from, to, right)| is_marked(play(LANGS[*from], LANGS[*to], right[*from], right[*to], None).now()))
        .map(|(from, to, right)| format!("{}-{} {}", LANGS[from], LANGS[to], right[from]))
        .collect();
    assert!(needless.is_empty(), "{needless:#?}");
}

/// "بنك" and "بینک" sound alike and stand between the two numbers in both. They say nothing about the door and the window.
#[test]
fn a_word_that_sounds_alike_between_two_prices_proves_nothing_about_the_things() {
    let pairs = [(
        [
            "We pay 500 riyals through the bank for the door and 900 riyals for the window.",
            "ندفع 500 ريال عن طريق البنك للباب و900 ريال للشباك.",
            "ہم 500 ریال بینک سے دروازے کے لیے اور 900 ریال کھڑکی کے لیے دیں گے۔",
        ],
        [
            "We pay 500 riyals through the bank for the window and 900 riyals for the door.",
            "ندفع 500 ريال عن طريق البنك للشباك و900 ريال للباب.",
            "ہم 500 ریال بینک سے کھڑکی کے لیے اور 900 ریال دروازے کے لیے دیں گے۔",
        ],
    )];
    let bad = without_a_mark(&pairs);
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

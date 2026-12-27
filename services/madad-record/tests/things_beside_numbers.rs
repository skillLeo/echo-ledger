//! "60% now and 40% later", "700 for the small one and 900 for the big one", "the paint, not the glue": the numbers of a translation are right
//! and in their order, and the things have changed places. Where both things are known in both languages (data/order.json) the swap has a mark,
//! whoever says it. Nothing else has one: no code knows the words for a door, and a mark that is wrong one time in ten is worse than none. How
//! much is caught stands in `what_no_list_knows_is_not_caught`. All sentences are invented.

mod one_line;

use one_line::{Call, is_marked};

/// Each in English, Arabic and Urdu: what was said, and the same with the things in each other's place. No list knows these things.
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

/// One of the two is known here, and the other one is not. Alone it proves nothing: it can stand at the other end of a right translation.
const ONE_KNOWN: [Pair; 2] = [
    (
        ["The visa is 900 riyals and the ticket is 700 riyals.", "التأشيرة 900 ريال والتذكرة 700 ريال.", "ویزا 900 ریال اور ٹکٹ 700 ریال کا ہے۔"],
        ["The ticket is 900 riyals and the visa is 700 riyals.", "التذكرة 900 ريال والتأشيرة 700 ريال.", "ٹکٹ 900 ریال اور ویزا 700 ریال کا ہے۔"],
    ),
    (
        ["Khalid gets 500 riyals and the driver gets 900 riyals.", "خالد له 500 ريال والسواق له 900 ريال.", "خالد کو 500 ریال اور ڈرائیور کو 900 ریال ملیں گے۔"],
        ["The driver gets 500 riyals and Khalid gets 900 riyals.", "السواق له 500 ريال وخالد له 900 ريال.", "ڈرائیور کو 500 ریال اور خالد کو 900 ریال ملیں گے۔"],
    ),
];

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

const LANGS: [&str; 3] = ["en", "ar", "ur"];

type Pair<'a> = ([&'a str; 3], [&'a str; 3]);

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

/// The same swap without a mark, in each direction and whoever writes it.
fn without_a_mark(pairs: &[Pair]) -> Vec<String> {
    let mut bad = Vec::new();
    for (from, to) in ways() {
        for (right, turned) in pairs {
            for second in [None, Some(right[to]), Some(turned[to])] {
                let call = play(LANGS[from], LANGS[to], right[from], turned[to], second);
                if !is_marked(call.now()) && call.now()["translation"]["text"] != right[to] {
                    bad.push(format!("{}-{} {} | {} | {second:?}", LANGS[from], LANGS[to], right[from], turned[to]));
                }
            }
        }
    }
    bad
}

/// The "not" belongs to one of two numbers. Nobody hears a comma, and in Urdu the "not" stands behind its number.
const NOT_THAT_ONE: [Pair; 3] = [
    (
        ["The price is 500 riyals not 900 riyals.", "السعر 500 ريال مو 900 ريال.", "قیمت 500 ریال ہے 900 ریال نہیں۔"],
        ["The price is not 500 riyals but 900 riyals.", "السعر مو 500 ريال بل 900 ريال.", "قیمت 500 ریال نہیں 900 ریال ہے۔"],
    ),
    (["It is 15 not 50.", "هو 15 مو 50.", "15 ہے 50 نہیں۔"], ["It is not 15 but 50.", "مو 15 بل 50.", "15 نہیں 50 ہے۔"]),
    (["The discount is 10%, not 15%.", "الخصم 10%، مو 15%.", "رعایت 10% ہے، 15% نہیں۔"], ["The discount is not 10%, but 15%.", "الخصم مو 10%، بل 15%.", "رعایت 10% نہیں، 15% ہے۔"]),
];

/// Right translations with a mark although a second engine is right too.
fn with_a_mark(rights: &[[&str; 3]]) -> Vec<String> {
    let plays = ways().flat_map(|(from, to)| rights.iter().map(move |right| (from, to, right)));
    let marked = plays.filter(|(from, to, right)| is_marked(play(LANGS[*from], LANGS[*to], right[*from], right[*to], Some(right[*to])).now()));
    marked.map(|(from, to, right)| format!("{}-{} {} | {}", LANGS[from], LANGS[to], right[from], right[to])).collect()
}

/// Where the code knows the words, two engines with the same mistake do not get through either.
#[test]
fn a_known_word_beside_the_other_number_is_marked_whoever_says_it() {
    let pairs: [Pair; 8] = [
        (PROVEN[0], ["You pay 60% after the delivery and 40% now.", "تدفعون 60% بعد التسليم و40% الحين.", "آپ 60% ڈیلیوری کے بعد دیں گے اور 40% ابھی۔"]),
        (PROVEN[1], ["The big one is 700 riyals and the small one is 900 riyals.", "الكبير سعره 700 ريال والصغير سعره 900 ريال.", "بڑا والا 700 ریال کا ہے اور چھوٹا والا 900 ریال کا ہے۔"]),
        // Another one stands between the two.
        (
            ["The small one is 700 riyals, the door is 300 riyals and the big one is 900 riyals.", "الصغير بـ 700 ريال، الباب بـ 300 ريال والكبير بـ 900 ريال.", "چھوٹا والا 700 ریال، دروازہ 300 ریال اور بڑا والا 900 ریال کا ہے۔"],
            ["The big one is 700 riyals, the door is 300 riyals and the small one is 900 riyals.", "الكبير بـ 700 ريال، الباب بـ 300 ريال والصغير بـ 900 ريال.", "بڑا والا 700 ریال، دروازہ 300 ریال اور چھوٹا والا 900 ریال کا ہے۔"],
        ),
        // "Now" and "later", Monday and Friday are where they were.
        (
            ["Khalid pays 500 riyals now and Fahad pays 900 riyals later.", "خالد يدفع 500 ريال الحين وفهد يدفع 900 ريال بعدين.", "خالد ابھی 500 ریال دیں گے اور فہد بعد میں 900 ریال دیں گے۔"],
            ["Fahad pays 500 riyals now and Khalid pays 900 riyals later.", "فهد يدفع 500 ريال الحين وخالد يدفع 900 ريال بعدين.", "فہد ابھی 500 ریال دیں گے اور خالد بعد میں 900 ریال دیں گے۔"],
        ),
        (
            [
                "The small one is 700 riyals on Monday and the big one is 900 riyals on Friday.",
                "الصغير بـ 700 ريال يوم الاثنين والكبير بـ 900 ريال يوم الجمعة.",
                "چھوٹا والا پیر کو 700 ریال کا ہے اور بڑا والا جمعے کو 900 ریال کا ہے۔",
            ],
            [
                "The big one is 700 riyals on Monday and the small one is 900 riyals on Friday.",
                "الكبير بـ 700 ريال يوم الاثنين والصغير بـ 900 ريال يوم الجمعة.",
                "بڑا والا پیر کو 700 ریال کا ہے اور چھوٹا والا جمعے کو 900 ریال کا ہے۔",
            ],
        ),
        // A name is known too.
        (
            ["Khalid gets 500 riyals and Fahad gets 900 riyals.", "خالد له 500 ريال وفهد له 900 ريال.", "خالد کو 500 ریال اور فہد کو 900 ریال ملیں گے۔"],
            ["Fahad gets 500 riyals and Khalid gets 900 riyals.", "فهد له 500 ريال وخالد له 900 ريال.", "فہد کو 500 ریال اور خالد کو 900 ریال ملیں گے۔"],
        ),
        (
            ["We want the small one, not the big one.", "نبغى الصغير، مو الكبير.", "ہمیں چھوٹا والا چاہیے، بڑا والا نہیں۔"],
            ["We want the big one, not the small one.", "نبغى الكبير، مو الصغير.", "ہمیں بڑا والا چاہیے، چھوٹا والا نہیں۔"],
        ),
        (
            ["Send it to Khalid, not to Fahad.", "أرسله لخالد، مو لفهد.", "خالد کو بھیجیں، فہد کو نہیں۔"],
            ["Send it to Fahad, not to Khalid.", "أرسله لفهد، مو لخالد.", "فہد کو بھیجیں، خالد کو نہیں۔"],
        ),
    ];
    let bad = [without_a_mark(&pairs), without_a_mark(&NOT_THAT_ONE)].concat();
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
    let right: Vec<[&str; 3]> = pairs.iter().map(|(right, _)| *right).collect();
    let needless = with_a_mark(&right);
    assert!(needless.is_empty(), "{needless:#?}");
}

/// "Before" joins the two days and belongs to neither of them; each language has it at another place. "علينا ولا عليكم" is "on us or on you",
/// and no "on us, not on you".
const NO_SWAP: [[&str; 3]; 6] = [
    ["Saturday comes before Sunday.", "يأتي السبت قبل الأحد.", "ہفتہ اتوار سے پہلے آتا ہے۔"],
    ["Monday comes after Sunday.", "يأتي الاثنين بعد الأحد.", "پیر اتوار کے بعد آتا ہے۔"],
    ["And is the delivery on us or on you?", "والتوصيل علينا ولا عليكم؟", "اور ڈیلیوری ہمیں کرنی ہوگی یا آپ لوگوں کو؟"],
    ["In Saudi Arabia VAT is 15%. For a customer outside the Gulf it can be 0%.", "الضريبة في السعودية 15%، وقد تكون 0% لعميل خارج الخليج.", "سعودی عرب میں VAT 15% ہے۔ خلیج سے باہر کے گاہک کے لیے 0% ہو سکتا ہے۔"],
    ["Khalid pays Fahad on Monday and Fahad signs.", "خالد يدفع لفهد يوم الاثنين وفهد يوقع.", "خالد پیر کو فہد کو پیسے دیں گے اور فہد دستخط کریں گے۔"],
    // Khalid stands at the end now, and "now" and "after the delivery" are where they were.
    ["Khalid pays 60% now and 40% after the delivery.", "60% الحين و40% بعد التسليم يدفعها خالد.", "60% ابھی اور 40% ڈیلیوری کے بعد خالد دیں گے۔"],
];

/// Right translations in which one known word, or one at each end of the sentence, stands at the other number: nothing has changed places.
const MOVED: [[&str; 3]; 14] = [
    ["We need 5 chairs and 3 tables today.", "اليوم نحتاج 5 كراسي و3 طاولات.", "آج ہمیں 5 کرسیاں اور 3 میزیں چاہئیں۔"],
    ["We pay 500 riyals for the door and 900 riyals for the gate tomorrow.", "بكرة ندفع 500 ريال للباب و900 ريال للبوابة.", "کل ہم دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
    ["3 trucks and 8 workers are coming on Monday.", "يوم الاثنين تجي 3 شاحنات و8 عمال.", "پیر کو 3 ٹرک اور 8 مزدور آ رہے ہیں۔"],
    ["The shop is not open on Friday and Saturday.", "المحل مو فاتح يوم الجمعة والسبت.", "دکان جمعہ اور ہفتے کو کھلی نہیں ہے۔"],
    ["We do not work on Friday and Saturday.", "ما نشتغل يوم الجمعة والسبت.", "ہم جمعہ اور ہفتے کو کام نہیں کرتے۔"],
    ["Khalid needs 5 chairs and 3 tables.", "نحتاج 5 كراسي و3 طاولات لخالد.", "خالد کو 5 کرسیاں اور 3 میزیں چاہئیں۔"],
    ["We pay 500 riyals for the door and 900 riyals for the gate in cash.", "كاش ندفع 500 ريال للباب و900 ريال للبوابة.", "ہم نقد دروازے کے لیے 500 ریال اور گیٹ کے لیے 900 ریال دیں گے۔"],
    ["Every month we pay 500 riyals for water and 900 riyals for power.", "ندفع 500 ريال للماء و900 ريال للكهرباء كل شهر.", "ہم ہر مہینے پانی کے 500 ریال اور بجلی کے 900 ریال دیتے ہیں۔"],
    ["Today we need 5 chairs and 3 tables for Khalid.", "نحتاج لخالد 5 كراسي و3 طاولات اليوم.", "خالد کے لیے 5 کرسیاں اور 3 میزیں آج چاہئیں۔"],
    ["Send the invoice, not the contract to Khalid.", "أرسل لخالد الفاتورة، مو العقد.", "خالد کو انوائس بھیجیں، معاہدہ نہیں۔"],
    ["Today we want the paint, not the glue.", "نبغى الدهان، مو الصمغ اليوم.", "ہمیں آج رنگ چاہیے، گوند نہیں۔"],
    ["It went from 900 riyals last month to 500 riyals.", "نزل الشهر الماضي من 900 ريال إلى 500 ريال.", "پچھلے مہینے یہ 900 ریال سے 500 ریال ہو گیا۔"],
    // In these two the numbers themselves stand in another order: an older check marks that where it sees it, and this one adds nothing.
    ["We need 3 big tables for 8 people.", "نحتاج 3 طاولات كبيرة لـ 8 أشخاص.", "ہمیں 8 لوگوں کے لیے 3 بڑی میزیں چاہئیں۔"],
    ["The visa for 2 people takes 5 days.", "تاخذ التأشيرة 5 أيام لشخصين.", "2 لوگوں کے ویزے میں 5 دن لگتے ہیں۔"],
];

/// Ear 1 is right. Nobody else is asked about it, so no other engine can put a swap in its place without a mark.
#[test]
fn a_word_that_moves_alone_marks_nothing_and_no_swap_takes_the_place_of_a_right_one() {
    let mut bad = with_a_mark(&MOVED[..12]);
    assert_eq!(with_a_mark(&MOVED[12..]).len(), 8, "as before");
    let turned = ["We pay 500 riyals for the gate and 900 riyals for the door tomorrow.", "ندفع 500 ريال للبوابة و900 ريال للباب بكرة.", "ہم گیٹ کے لیے 500 ریال اور دروازے کے لیے 900 ریال کل دیں گے۔"];
    for (from, to) in ways() {
        let call = play(LANGS[from], LANGS[to], MOVED[1][from], MOVED[1][to], Some(turned[to]));
        if !is_marked(call.now()) && call.now()["translation"]["text"] != MOVED[1][to] {
            bad.push(format!("{}-{} the right one is gone: {}", LANGS[from], LANGS[to], call.now()["translation"]["text"]));
        }
    }
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// No mark when a second engine is right too, and where the line has no "not" to prove, nobody is even asked.
#[test]
fn a_right_translation_has_no_mark_and_nobody_is_asked_about_the_places() {
    let of = |pairs: &[Pair<'static>]| pairs.iter().map(|(right, _)| *right).collect::<Vec<_>>();
    let with_nots = [of(&NOT_THAT_ONE), of(&DENIED), of(&IN_FRONT[5..]), NO_SWAP[2..3].to_vec()].concat();
    let others = [PROVEN.to_vec(), NO_SWAP[..2].to_vec(), NO_SWAP[3..].to_vec(), of(&OPEN), of(&PEOPLE), of(&IN_FRONT[..5]), of(&THREE), of(&ONE_KNOWN)].concat();
    let mut bad = Vec::new();
    for (n, right) in others.iter().chain(&with_nots).enumerate() {
        for (from, to) in ways() {
            let second = (n >= others.len()).then_some(right[to]);
            let call = play(LANGS[from], LANGS[to], right[from], right[to], second);
            if is_marked(call.now()) || (second.is_none() && !call.asked.is_empty()) {
                bad.push(format!("{}-{} {} | {}: asked {}, {}", LANGS[from], LANGS[to], right[from], right[to], call.asked.len(), call.now()["translation"]["doubt"]));
            }
        }
    }
    assert!(bad.is_empty(), "{} {bad:#?}", bad.len());
}

/// A limit, written down: these swaps have no mark when nobody answers. The eight of "not" and "in front" are lines from Urdu whose "not" nobody
/// can prove: they have the mark also when they are right. When one of these numbers grows, something is caught that was not; it must not
/// shrink.
#[test]
fn what_no_list_knows_is_not_caught() {
    let groups: [(&str, &[Pair]); 6] = [
        ("two numbers", &OPEN),
        ("one of the two is known", &ONE_KNOWN),
        ("not", &DENIED),
        ("giver and taker", &PEOPLE),
        ("a known word in front", &IN_FRONT),
        ("the first and the last of three", &THREE),
    ];
    let count = |(what, pairs): &(&str, &[Pair])| {
        let caught = |(from, to): (usize, usize)| pairs.iter().filter(|(right, turned)| is_marked(play(LANGS[from], LANGS[to], right[from], turned[to], None).now())).count();
        let all: Vec<usize> = ways().map(caught).collect();
        println!("{what}: {all:?} of {} each, en-ar en-ur ar-en ar-ur ur-en ur-ar", pairs.len());
        all.iter().sum::<usize>()
    };
    assert_eq!(groups.each_ref().map(count), [0, 0, 2, 0, 6, 0], "of 36, 12, 18, 12, 48 and 18");
}

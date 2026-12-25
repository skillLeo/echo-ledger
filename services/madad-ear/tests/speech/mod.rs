//! Invented speech for the tests of `madad_ear::cut` and `madad_ear::heard`: sentences said one after the other without a pause. What
//! stands in [brackets] is a number, a price, a date or a name: it may never be cut in two.
#![allow(dead_code)]

use madad_ear::protocol::HeardWord;
use madad_core::names::{NameIn, NameList};

pub const ENGLISH: [&str; 10] = [
    "so the whole website would come to [fifteen thousand riyals] for the first version",
    "and we can start on [the fifteenth of January] if you send us the pictures before that",
    "the app has its own price and that is [7,500 dollars] without the yearly support",
    "my colleague [Khalid Mansour] will call you about the papers and the stamp",
    "we need [twenty five percent] first and the rest when the pages are ready",
    "the meeting is at [3:30 pm] in the small room next to the stairs",
    "if the server stays quiet for [two weeks] then we close the ticket and send you a report",
    "you can reach the front desk at [0 5 5 1 2 3 4 5 6 7] every morning before lunch",
    "the second office in [Green Harbour] is open again and they have more space for the boxes",
    "we said [four to five thousand] for the photos but the album is not part of that",
];
pub const ARABIC: [&str; 8] = [
    "المبلغ كامل [خمسة عشر ألف ريال] للنسخة الأولى من الموقع",
    "ونقدر نبدأ في [الخامس عشر من يناير] إذا وصلتنا الصور قبل ذلك",
    "التطبيق له سعر منفصل وهو [7500 دولار] بدون الدعم السنوي",
    "زميلي [خالد منصور] سيتصل بك بخصوص الأوراق والختم",
    "نحتاج [خمسة وعشرين بالمئة] في البداية والباقي عندما تجهز الصفحات",
    "الاجتماع [الساعة الثالثة والنصف] في الغرفة الصغيرة بجانب الدرج",
    "إذا بقي الخادم هادئا لمدة [ثلاثة أسابيع] نغلق التذكرة ونرسل لك تقريرا",
    "رقم المكتب [0 5 5 1 2 3 4 5 6 7] كل صباح قبل الغداء",
];
pub const URDU: [&str; 8] = [
    "پوری ویب سائٹ کی قیمت [پندرہ ہزار روپے] ہے پہلے ورژن کے لیے",
    "ہم [پندرہ جنوری] سے کام شروع کر سکتے ہیں اگر آپ تصویریں پہلے بھیج دیں",
    "ایپ کی قیمت الگ ہے اور وہ [7500 ڈالر] ہے سالانہ مدد کے بغیر",
    "میرے ساتھی [خالد منصور] آپ کو کاغذات کے بارے میں فون کریں گے",
    "ہمیں پہلے [پچیس فیصد] چاہیے اور باقی جب صفحے تیار ہو جائیں",
    "ملاقات [ساڑھے تین بجے] چھوٹے کمرے میں ہے سیڑھیوں کے ساتھ",
    "اگر سرور [دو ہفتے] خاموش رہے تو ہم ٹکٹ بند کر دیتے ہیں اور رپورٹ بھیجتے ہیں",
    "دفتر کا نمبر [0 5 5 1 2 3 4 5 6 7] ہے صبح دوپہر کے کھانے سے پہلے",
];

pub fn names() -> NameList {
    NameList::new(&[NameIn { id: "p1".into(), kind: Some("person".into()), forms: vec!["Khalid Mansour".into(), "خالد منصور".into()] }])
}

/// The same numbers every run.
pub struct Dice(pub u64);

impl Dice {
    pub fn roll(&mut self, below: u64) -> u64 {
        self.0 = self.0.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
        (self.0 >> 33) % below
    }
}

/// Speech of at least `ms`, and the runs of words (from, to) that belong together. `gap` between two words; `marks`: a
/// comma now and then and a full stop after each sentence, as an engine that writes them.
pub fn speech(sentences: &[&str], ms: u64, seed: u64, gap: impl Fn(&mut Dice) -> u64, marks: bool) -> (Vec<HeardWord>, Vec<(usize, usize)>) {
    let mut dice = Dice(seed);
    let (mut words, mut together) = (Vec::new(), Vec::new());
    let mut now = 1_000;
    while now < ms {
        let sentence = sentences[dice.roll(sentences.len() as u64) as usize];
        let mut from = None;
        let count = sentence.split(' ').count();
        for (at, word) in sentence.split(' ').enumerate() {
            if word.starts_with('[') {
                from = Some(words.len());
            }
            let closes = word.ends_with(']');
            let mut text = word.trim_matches(['[', ']']).to_string();
            let length = 90 + 62 * text.chars().count() as u64 + dice.roll(80);
            if marks && at + 1 == count {
                text.push('.');
            }
            words.push(HeardWord { text, start_ms: Some(now), end_ms: Some(now + length), conf: Some(0.95), lang: None, speaker: None });
            now += length + gap(&mut dice);
            if closes {
                together.push((from.take().unwrap(), words.len() - 1));
            }
        }
    }
    (words, together)
}

/// The words of a line, one space between them.
pub fn text(words: &[HeardWord]) -> String {
    words.iter().map(|word| word.text.as_str()).collect::<Vec<_>>().join(" ")
}

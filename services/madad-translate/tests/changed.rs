//! Planted changes between two translations of one line, in the three languages, both ways, and pairs that only say it in other words.
//! Everything is invented.

use madad_core::names::{NameIn, NameList};
use madad_translate::{Said, changed};

/// (the line, its language, the language of the translations, one translation, another one, what is different)
type Case = (&'static str, &'static str, &'static str, &'static str, &'static str, &'static str);

fn found(line: &str, from: &str, to: &str, before: &str, now: &str, names: &NameList) -> &'static str {
    changed(Said { text: line, lang: from }, before, now, to, names).unwrap_or("")
}

fn both_ways(cases: &[Case], names: &NameList) {
    let mut wrong = Vec::new();
    for (line, from, to, one, two, what) in cases {
        for (before, now) in [(one, two), (two, one)] {
            let found = found(line, from, to, before, now, names);
            if found != *what {
                wrong.push(format!("{from}-{to} {before} => {now}: {found:?}, not {what:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

#[test]
fn a_changed_number_is_seen() {
    both_ways(
        &[
            ("السعر خمسمية ريال.", "ar", "en", "The price is 500 riyals.", "The price is 5,000 riyals.", "number"),
            ("قیمت پندرہ ہزار روپے ہے۔", "ur", "en", "The price is 15,000 rupees.", "The price is 50,000 rupees.", "number"),
            ("خصم سبعة بالمية.", "ar", "en", "A 7% discount.", "A 9% discount.", "number"),
            ("نقدر نوصل في ثلاث أيام.", "ar", "en", "We can deliver in three days.", "We can deliver in 13 days.", "number"),
            ("السعر خمسمية ريال.", "ar", "en", "The price is 500 riyals.", "The price is 500 dollars.", "number"),
            ("السعر خمسمية ريال.", "ar", "en", "The price is 500 riyals.", "The price is good.", "number"),
            ("5 boxes for 10 dollars.", "en", "ar", "5 صناديق بـ 10 دولار.", "10 صناديق بـ 5 دولار.", "number"),
            ("The price is 500 riyals.", "en", "ar", "السعر 500 ريال.", "السعر 5000 ريال.", "number"),
            ("The deposit is 15 percent.", "en", "ar", "العربون 15 بالمية.", "العربون 50 بالمية.", "number"),
            ("The price is 500 rupees.", "en", "ur", "قیمت 500 روپے ہے۔", "قیمت 5,000 روپے ہے۔", "number"),
            ("قیمت پندرہ ہزار روپے ہے۔", "ur", "ar", "السعر 15 ألف روبية.", "السعر 50 ألف روبية.", "number"),
            ("السعر خمسمية ريال.", "ar", "ur", "قیمت پانچ سو ریال ہے۔", "قیمت پانچ ہزار ریال ہے۔", "number"),
            ("التوصيل خلال 3 أسابيع.", "ar", "ur", "ڈیلیوری 3 ہفتوں میں ہوگی۔", "ڈیلیوری 3 دنوں میں ہوگی۔", "number"),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn a_changed_day_or_time_is_seen() {
    both_ways(
        &[
            ("التسليم يوم الثلاثاء.", "ar", "en", "Delivery is on Tuesday.", "Delivery is on Thursday.", "day"),
            ("الموعد عشرين مارس.", "ar", "en", "The date is March 20.", "The date is May 20.", "day"),
            ("الموعد عشرين مارس.", "ar", "en", "The date is March 20.", "The date is March 21.", "day"),
            ("نبدأ الساعة ثلاث.", "ar", "en", "We start at 3 o'clock.", "We start at 5 o'clock.", "day"),
            ("نبدأ بكرة.", "ar", "en", "We start tomorrow.", "We start today.", "day"),
            ("Delivery is on Tuesday.", "en", "ar", "التسليم يوم الثلاثاء.", "التسليم يوم الأربعاء.", "day"),
            ("The date is March 20.", "en", "ar", "الموعد 20 مارس.", "الموعد 20 مايو.", "day"),
            ("We start at half past four.", "en", "ar", "نبدأ الساعة 4 ونص.", "نبدأ الساعة 4 وربع.", "day"),
            ("Delivery is on Tuesday.", "en", "ur", "ڈیلیوری منگل کو ہے۔", "ڈیلیوری بدھ کو ہے۔", "day"),
            ("The date is March 20.", "en", "ur", "تاریخ 20 مارچ ہے۔", "تاریخ 20 مئی ہے۔", "day"),
            ("التسليم يوم الجمعة.", "ar", "ur", "ڈیلیوری جمعہ کو ہے۔", "ڈیلیوری ہفتے کو ہے۔", "day"),
            ("نوصل الأحد وندفع الثلاثاء.", "ar", "en", "We deliver on Sunday and pay on Tuesday.", "We deliver on Tuesday and pay on Sunday.", "day"),
            ("We deliver on Sunday and pay on Tuesday.", "en", "ur", "ہم اتوار کو ڈیلیوری اور منگل کو ادائیگی کریں گے۔", "ہم منگل کو ڈیلیوری اور اتوار کو ادائیگی کریں گے۔", "day"),
            ("ڈیلیوری جمعرات کو ہے۔", "ur", "ar", "التسليم يوم الخميس.", "التسليم يوم الجمعة.", "day"),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn a_changed_name_is_seen() {
    let plain: [Case; 16] = [
        ("سلمان بيتصل فيك.", "ar", "en", "I think Salman will call you.", "I think Sulaiman will call you.", "name"),
        ("ڈیلیوری کریم کریں گے۔", "ur", "en", "The delivery is with Karim.", "The delivery is with Akram.", "name"),
        ("كلم خالد عن العقد.", "ar", "en", "Talk to Khalid about the contract.", "Talk to Khalida about the contract.", "name"),
        ("المكتب في الشارقة.", "ar", "en", "The office is in Sharjah.", "The office is in Dubai.", "name"),
        ("مريم موافقة.", "ar", "en", "I heard that Maryam agrees.", "I heard that she agrees.", "name"),
        ("Please call Salman about the contract.", "en", "ar", "اتصل على سلمان عن العقد.", "اتصل على سليمان عن العقد.", "name"),
        ("Please call Brannock about the contract.", "en", "ar", "اتصل على برانوك عن العقد.", "اتصل على براندون عن العقد.", "name"),
        ("The office is in Sharjah.", "en", "ar", "المكتب في الشارقة.", "المكتب في دبي.", "name"),
        ("Please call Salman about the contract.", "en", "ur", "معاہدے کے بارے میں سلمان کو فون کریں۔", "معاہدے کے بارے میں سلیم کو فون کریں۔", "name"),
        ("The office is in Lahore.", "en", "ur", "دفتر لاہور میں ہے۔", "دفتر کراچی میں ہے۔", "name"),
        ("كلم سلمان عن العقد.", "ar", "ur", "معاہدے کے بارے میں سلمان سے بات کریں۔", "معاہدے کے بارے میں سلیمان سے بات کریں۔", "name"),
        ("سلمان سے بات کریں۔", "ur", "ar", "تكلم مع سلمان.", "تكلم مع سالم.", "name"),
        // the same two, the other way round
        ("خالد يحول لعمر.", "ar", "en", "Tomorrow Khalid pays Omar.", "Tomorrow Omar pays Khalid.", "name"),
        ("Tomorrow Khalid pays Omar.", "en", "ar", "بكرة خالد يدفع لعمر.", "بكرة عمر يدفع لخالد.", "name"),
        ("Tomorrow Khalid pays Omar.", "en", "ur", "کل خالد عمر کو پیسے دیں گے۔", "کل عمر خالد کو پیسے دیں گے۔", "name"),
        // in no list, and heard in two ways
        ("كلم زرقوم عن العقد.", "ar", "ur", "معاہدے کے بارے میں زرقوم سے بات کریں۔", "معاہدے کے بارے میں زرقون سے بات کریں۔", "name"),
    ];
    both_ways(&plain, &NameList::new(&[]));
    // The names of the call are known in every language.
    let person = |id: &str, forms: [&str; 3]| NameIn { id: id.to_string(), kind: Some("person".to_string()), forms: forms.map(str::to_string).to_vec() };
    let names = NameList::new(&[person("1", ["Tarvin", "تارفين", "تاروین"]), person("2", ["Belmar", "بلمار", "بیلمار"])]);
    both_ways(
        &[
            ("تارفين يوقع العقد.", "ar", "en", "Tarvin signs the contract.", "Belmar signs the contract.", "name"),
            ("تاروین دستخط کریں گے۔", "ur", "ar", "تارفين يوقع العقد.", "بلمار يوقع العقد.", "name"),
            ("بلمار يوقع العقد.", "ar", "ur", "بیلمار معاہدے پر دستخط کریں گے۔", "وہ معاہدے پر دستخط کریں گے۔", "name"),
        ],
        &names,
    );
}

#[test]
fn a_changed_not_is_seen() {
    both_ways(
        &[
            ("ما نقدر نوصل يوم الأحد.", "ar", "en", "We can't deliver on Sunday.", "We can deliver on Sunday.", "not"),
            ("ہم یہ قیمت قبول نہیں کرتے۔", "ur", "en", "We do not accept this price.", "We accept this price.", "not"),
            ("السعر بدون التوصيل.", "ar", "en", "The price is without delivery.", "The price is with delivery.", "not"),
            ("محد وافق.", "ar", "en", "Nobody agreed.", "Everybody agreed.", "not"),
            ("We can't deliver on Sunday.", "en", "ar", "ما نقدر نوصل يوم الأحد.", "نقدر نوصل يوم الأحد.", "not"),
            ("We will not sign.", "en", "ar", "وما راح نوقع.", "وراح نوقع.", "not"),
            ("The price is without delivery.", "en", "ar", "السعر بدون التوصيل.", "السعر مع التوصيل.", "not"),
            ("We can't deliver on Sunday.", "en", "ur", "ہم اتوار کو ڈیلیوری نہیں کر سکتے۔", "ہم اتوار کو ڈیلیوری کر سکتے ہیں۔", "not"),
            ("The price is without delivery.", "en", "ur", "قیمت ڈیلیوری کے بغیر ہے۔", "قیمت ڈیلیوری کے ساتھ ہے۔", "not"),
            ("ما نقدر نوصل يوم الأحد.", "ar", "ur", "ہم اتوار کو ڈیلیوری نہیں کر سکتے۔", "ہم اتوار کو ڈیلیوری کر سکتے ہیں۔", "not"),
            ("ہم دستخط نہیں کریں گے۔", "ur", "ar", "لن نوقع.", "سنوقع.", "not"),
            // a limit in both, and the "not" only in one
            ("ما نوصل قبل الأحد.", "ar", "en", "We won't deliver before Sunday.", "We will deliver before Sunday.", "not"),
            ("ما نوقع لين الخميس.", "ar", "en", "We won't sign until Thursday.", "We will sign until Thursday.", "not"),
            ("We won't sign until Thursday.", "en", "ar", "ما راح نوقع لين الخميس.", "راح نوقع لين الخميس.", "not"),
            ("We won't deliver before Sunday.", "en", "ur", "ہم اتوار سے پہلے ڈیلیوری نہیں کریں گے۔", "ہم اتوار سے پہلے ڈیلیوری کریں گے۔", "not"),
            ("We won't pay until you sign.", "en", "ur", "جب تک آپ دستخط نہ کریں، ہم ادائیگی نہیں کریں گے۔", "جب تک آپ دستخط نہ کریں، ہم ادائیگی کریں گے۔", "not"),
            // the same "not" beside another word
            ("ما نقدر نوصل بس نقدر ندفع.", "ar", "en", "We cannot deliver, but we can pay.", "We can deliver, but we cannot pay.", "not"),
            ("We cannot deliver, but we can pay.", "en", "ar", "ما نقدر نوصل لكن نقدر ندفع.", "نقدر نوصل لكن ما نقدر ندفع.", "not"),
            ("We will not deliver, but we will pay.", "en", "ur", "ہم ڈیلیوری نہیں کریں گے، لیکن ادائیگی کریں گے۔", "ہم ڈیلیوری کریں گے، لیکن ادائیگی نہیں کریں گے۔", "not"),
            // the limit is gone, and with it the "only"
            ("ما نبدأ إلا إذا دفعتم.", "ar", "en", "We won't start unless you pay.", "We start if you pay.", "not"),
            ("ما ندفع إلا النص.", "ar", "ur", "ہم صرف آدھا ادا کریں گے۔", "ہم آدھا ادا نہیں کریں گے۔", "not"),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn a_word_that_only_sounds_like_the_other_one_is_a_name_when_the_english_line_writes_it_as_one() {
    both_ways(
        &[
            ("Only the part, without the work.", "en", "ur", "صرف پرزہ، کام کے بغیر۔", "صرف پارٹ، کام کے بغیر۔", ""),
            ("The wooden ones are 500 rupees a desk.", "en", "ur", "لکڑی والے 500 روپے فی کس ہیں۔", "لکڑی والے 500 روپے فی ڈیسک ہیں۔", ""),
            ("Only Gulzin, without the others.", "en", "ur", "صرف گلزین، دوسروں کے بغیر۔", "صرف گلدین، دوسروں کے بغیر۔", "name"),
            // The first word has a capital letter, whatever it is.
            ("Gulzin will pay.", "en", "ur", "گلزین ادا کرے گا۔", "گلدین ادا کرے گا۔", "name"),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn other_words_for_the_same_are_no_change() {
    both_ways(
        &[
            ("تدفعون ستين بالمية الحين وأربعين بالمية بعد التسليم.", "ar", "en", "You pay 60% now and 40% after delivery.", "You pay sixty percent now, and forty percent after delivery.", ""),
            ("حمزة متأخر، نبدأ الساعة ثلاث.", "ar", "en", "Hamza is late, we'll start at 3.", "Hamza's late, so we start at 3 o'clock.", ""),
            ("ما نبدأ إلا إذا دفعتم.", "ar", "en", "We won't start unless you pay.", "We only start if you pay.", ""),
            ("لا تحاتين، كل شي جاهز.", "ar", "en", "Don't worry, everything is ready.", "Relax, everything is ready.", ""),
            ("كلم يوسف عن العقد.", "ar", "en", "Talk to Yousef about the contract.", "Please speak with Yusuf about the contract.", ""),
            ("عندي الإيصال.", "ar", "en", "Yes, I have the receipt.", "Yes, I've got the receipt.", ""),
            ("99 dollars for 4 users.", "en", "ar", "99 دولار لأربعة مستخدمين.", "لـ 4 مستخدمين بـ 99 دولار.", ""),
            ("Call Tariq on Thursday.", "en", "ar", "اتصل بطارق يوم الخميس.", "اتصل على طارق يوم الخميس.", ""),
            ("We start only if you pay.", "en", "ar", "نبدأ فقط إذا دفعتم.", "ما نبدأ إلا إذا دفعتم.", ""),
            ("Good, I will call you.", "en", "ar", "زين، أنا بتصل فيك.", "تمام، بتصل عليك.", ""),
            ("The hall holds 120 guests.", "en", "ar", "القاعة تسع 120 ضيف.", "القاعة تكفي 120 ضيف.", ""),
            ("Don't worry, the files are there.", "en", "ur", "فکر نہ کریں، فائلیں وہاں ہیں۔", "بے فکر رہیں، فائلیں وہاں موجود ہیں۔", ""),
            ("Come on Saturday at 8.", "en", "ur", "ہفتے کو 8 بجے آئیں۔", "ہفتے کے دن آٹھ بجے آ جائیں۔", ""),
            ("المتر بثمانية وأربعين ريال.", "ar", "ur", "میٹر 48 ریال کا ہے۔", "ایک میٹر اڑتالیس ریال کا ہے۔", ""),
            ("ما أقدر أوعدك لين أسأل المدير.", "ar", "en", "I can't promise that until I've asked the manager.", "I can't promise that without asking the manager.", ""),
            ("Is it included, or is it extra?", "en", "ar", "هل هي مشمولة ولا إضافية؟", "هل هي مشمولة أم إضافية؟", ""),
            ("The delivery is free.", "en", "ar", "التوصيل مجاني.", "التوصيل بدون مقابل.", ""),
            ("طيب، السعر زين.", "ar", "ur", "طیب، قیمت ٹھیک ہے۔", "اچھا، قیمت ٹھیک ہے۔", ""),
            ("ٹھیک ہے، بل بھیج دیں۔", "ur", "ar", "تمام، أرسلوا الفاتورة.", "زين، طرشوا الفاتورة.", ""),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn a_language_without_a_table_and_a_text_without_words_break_nothing() {
    let none = NameList::new(&[]);
    for (before, now) in [("", ""), ("", "500"), ("...", "؟"), ("😀 500", "500 😀"), ("'s", "’s"), ("ß's", "a's")] {
        for lang in ["en", "ar", "ur", "ur-Latn", "de", ""] {
            found("The price is 500.", "en", lang, before, now, &none);
            found("", "", lang, before, now, &none);
        }
    }
    assert_eq!(found("Es kostet 500.", "de", "en", "It costs 500.", "It costs 700.", &none), "number");
}

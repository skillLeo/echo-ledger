//! Planted changes between two translations of one line, in the three languages, both ways, and pairs that only say it in other words. Into
//! Arabic and Urdu every other word is shown ("word"), and only English texts are held against each other. Everything is invented.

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
            ("5 boxes for 10 dollars.", "en", "ar", "5 صناديق بـ 10 دولار.", "10 صناديق بـ 5 دولار.", "word"),
            ("The price is 500 riyals.", "en", "ar", "السعر 500 ريال.", "السعر 5000 ريال.", "word"),
            ("The deposit is 15 percent.", "en", "ar", "العربون 15 بالمية.", "العربون 50 بالمية.", "word"),
            ("The price is 500 rupees.", "en", "ur", "قیمت 500 روپے ہے۔", "قیمت 5,000 روپے ہے۔", "word"),
            ("قیمت پندرہ ہزار روپے ہے۔", "ur", "ar", "السعر 15 ألف روبية.", "السعر 50 ألف روبية.", "word"),
            ("السعر خمسمية ريال.", "ar", "ur", "قیمت پانچ سو ریال ہے۔", "قیمت پانچ ہزار ریال ہے۔", "word"),
            ("التوصيل خلال 3 أسابيع.", "ar", "ur", "ڈیلیوری 3 ہفتوں میں ہوگی۔", "ڈیلیوری 3 دنوں میں ہوگی۔", "word"),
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
            ("Delivery is on Tuesday.", "en", "ar", "التسليم يوم الثلاثاء.", "التسليم يوم الأربعاء.", "word"),
            ("The date is March 20.", "en", "ar", "الموعد 20 مارس.", "الموعد 20 مايو.", "word"),
            ("We start at half past four.", "en", "ar", "نبدأ الساعة 4 ونص.", "نبدأ الساعة 4 وربع.", "word"),
            ("Delivery is on Tuesday.", "en", "ur", "ڈیلیوری منگل کو ہے۔", "ڈیلیوری بدھ کو ہے۔", "word"),
            ("The date is March 20.", "en", "ur", "تاریخ 20 مارچ ہے۔", "تاریخ 20 مئی ہے۔", "word"),
            ("التسليم يوم الجمعة.", "ar", "ur", "ڈیلیوری جمعہ کو ہے۔", "ڈیلیوری ہفتے کو ہے۔", "word"),
            ("نوصل الأحد وندفع الثلاثاء.", "ar", "en", "We deliver on Sunday and pay on Tuesday.", "We deliver on Tuesday and pay on Sunday.", "day"),
            ("We deliver on Sunday and pay on Tuesday.", "en", "ur", "ہم اتوار کو ڈیلیوری اور منگل کو ادائیگی کریں گے۔", "ہم منگل کو ڈیلیوری اور اتوار کو ادائیگی کریں گے۔", "word"),
            ("ڈیلیوری جمعرات کو ہے۔", "ur", "ar", "التسليم يوم الخميس.", "التسليم يوم الجمعة.", "word"),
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
        ("Please call Salman about the contract.", "en", "ar", "اتصل على سلمان عن العقد.", "اتصل على سليمان عن العقد.", "word"),
        ("Please call Brannock about the contract.", "en", "ar", "اتصل على برانوك عن العقد.", "اتصل على براندون عن العقد.", "word"),
        ("The office is in Sharjah.", "en", "ar", "المكتب في الشارقة.", "المكتب في دبي.", "word"),
        ("Please call Salman about the contract.", "en", "ur", "معاہدے کے بارے میں سلمان کو فون کریں۔", "معاہدے کے بارے میں سلیم کو فون کریں۔", "word"),
        ("The office is in Lahore.", "en", "ur", "دفتر لاہور میں ہے۔", "دفتر کراچی میں ہے۔", "word"),
        ("كلم سلمان عن العقد.", "ar", "ur", "معاہدے کے بارے میں سلمان سے بات کریں۔", "معاہدے کے بارے میں سلیمان سے بات کریں۔", "word"),
        ("سلمان سے بات کریں۔", "ur", "ar", "تكلم مع سلمان.", "تكلم مع سالم.", "word"),
        // the same two, the other way round
        ("خالد يحول لعمر.", "ar", "en", "Tomorrow Khalid pays Omar.", "Tomorrow Omar pays Khalid.", "name"),
        ("Tomorrow Khalid pays Omar.", "en", "ar", "بكرة خالد يدفع لعمر.", "بكرة عمر يدفع لخالد.", "word"),
        ("Tomorrow Khalid pays Omar.", "en", "ur", "کل خالد عمر کو پیسے دیں گے۔", "کل عمر خالد کو پیسے دیں گے۔", "word"),
        // in no list, and heard in two ways
        ("كلم زرقوم عن العقد.", "ar", "ur", "معاہدے کے بارے میں زرقوم سے بات کریں۔", "معاہدے کے بارے میں زرقون سے بات کریں۔", "word"),
    ];
    both_ways(&plain, &NameList::new(&[]));
    // The names of the call are known in every language.
    let person = |id: &str, forms: [&str; 3]| NameIn { id: id.to_string(), kind: Some("person".to_string()), forms: forms.map(str::to_string).to_vec() };
    let names = NameList::new(&[person("1", ["Tarvin", "تارفين", "تاروین"]), person("2", ["Belmar", "بلمار", "بیلمار"])]);
    both_ways(
        &[
            ("تارفين يوقع العقد.", "ar", "en", "Tarvin signs the contract.", "Belmar signs the contract.", "name"),
            ("تاروین دستخط کریں گے۔", "ur", "ar", "تارفين يوقع العقد.", "بلمار يوقع العقد.", "word"),
            ("بلمار يوقع العقد.", "ar", "ur", "بیلمار معاہدے پر دستخط کریں گے۔", "وہ معاہدے پر دستخط کریں گے۔", "word"),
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
            ("We can't deliver on Sunday.", "en", "ar", "ما نقدر نوصل يوم الأحد.", "نقدر نوصل يوم الأحد.", "word"),
            ("We will not sign.", "en", "ar", "وما راح نوقع.", "وراح نوقع.", "word"),
            ("The price is without delivery.", "en", "ar", "السعر بدون التوصيل.", "السعر مع التوصيل.", "word"),
            ("We can't deliver on Sunday.", "en", "ur", "ہم اتوار کو ڈیلیوری نہیں کر سکتے۔", "ہم اتوار کو ڈیلیوری کر سکتے ہیں۔", "word"),
            ("The price is without delivery.", "en", "ur", "قیمت ڈیلیوری کے بغیر ہے۔", "قیمت ڈیلیوری کے ساتھ ہے۔", "word"),
            ("ما نقدر نوصل يوم الأحد.", "ar", "ur", "ہم اتوار کو ڈیلیوری نہیں کر سکتے۔", "ہم اتوار کو ڈیلیوری کر سکتے ہیں۔", "word"),
            ("ہم دستخط نہیں کریں گے۔", "ur", "ar", "لن نوقع.", "سنوقع.", "word"),
            // a limit in both, and the "not" only in one
            ("ما نوصل قبل الأحد.", "ar", "en", "We won't deliver before Sunday.", "We will deliver before Sunday.", "not"),
            ("ما نوقع لين الخميس.", "ar", "en", "We won't sign until Thursday.", "We will sign until Thursday.", "not"),
            ("We won't sign until Thursday.", "en", "ar", "ما راح نوقع لين الخميس.", "راح نوقع لين الخميس.", "word"),
            ("We won't deliver before Sunday.", "en", "ur", "ہم اتوار سے پہلے ڈیلیوری نہیں کریں گے۔", "ہم اتوار سے پہلے ڈیلیوری کریں گے۔", "word"),
            ("We won't pay until you sign.", "en", "ur", "جب تک آپ دستخط نہ کریں، ہم ادائیگی نہیں کریں گے۔", "جب تک آپ دستخط نہ کریں، ہم ادائیگی کریں گے۔", "word"),
            // the same "not" beside another word
            ("هو ما يقدر يجي وعمر يقدر.", "ar", "en", "He can't come and Omar can.", "He can come and Omar can't.", "not"),
            ("ما نقدر نوصل بس نقدر ندفع.", "ar", "en", "We cannot deliver, but we can pay.", "We can deliver, but we cannot pay.", "not"),
            ("We cannot deliver, but we can pay.", "en", "ar", "ما نقدر نوصل لكن نقدر ندفع.", "نقدر نوصل لكن ما نقدر ندفع.", "word"),
            ("We will not deliver, but we will pay.", "en", "ur", "ہم ڈیلیوری نہیں کریں گے، لیکن ادائیگی کریں گے۔", "ہم ڈیلیوری کریں گے، لیکن ادائیگی نہیں کریں گے۔", "word"),
            // the limit is gone, and with it the "only"
            ("ما نبدأ إلا إذا دفعتم.", "ar", "en", "We won't start unless you pay.", "We start if you pay.", "not"),
            ("ما ندفع إلا النص.", "ar", "ur", "ہم صرف آدھا ادا کریں گے۔", "ہم آدھا ادا نہیں کریں گے۔", "word"),
        ],
        &NameList::new(&[]),
    );
}

/// "One day" and "one week", "before Sunday" and "after Sunday": the same number and the same day stand in both, and the words beside them turn them
/// round.
#[test]
fn a_word_that_turns_a_number_or_a_day_round_is_seen() {
    let line = [("ar", "التوصيل خلال هالمدة."), ("ur", "ڈیلیوری اتنے وقت میں ہوگی۔"), ("en", "The delivery is in that time.")];
    let mut wrong = Vec::new();
    for (to, one, two, what) in [
        ("en", "Delivery takes one day.", "Delivery takes one week.", "number"),
        ("en", "It takes one hour.", "It takes one month.", "number"),
        ("en", "It takes a day.", "It takes a week.", "number"),
        ("en", "It costs one riyal.", "It costs one dollar.", "number"),
        ("en", "We take 1 percent.", "We take a commission.", "number"),
        ("en", "It is more than 500 riyals.", "It is less than 500 riyals.", "number"),
        ("en", "At least 500 riyals.", "At most 500 riyals.", "number"),
        ("en", "Not less than 500 riyals.", "Not more than 500 riyals.", "number"),
        ("en", "It is double the price.", "It is triple the price.", "number"),
        ("en", "It is on the second floor.", "It is on the third floor.", "number"),
        ("en", "We have dozens.", "We have hundreds.", "number"),
        ("en", "They raised the price.", "They lowered the price.", "number"),
        ("en", "We pay next week.", "We pay this week.", "day"),
        ("en", "We pay next Sunday.", "We pay last Sunday.", "day"),
        ("en", "We pay before Sunday.", "We pay after Sunday.", "day"),
        ("en", "We pay by Sunday, then we start.", "We pay after Sunday, then we start.", "day"),
        ("en", "Come in the morning.", "Come in the evening.", "day"),
        ("en", "We meet once a week.", "We meet twice a week.", "number"),
        ("en", "All boxes arrived.", "Some boxes arrived.", "number"),
        ("en", "It is 500 plus VAT.", "It is 500 including VAT.", "number"),
        ("en", "It costs $1.", "It costs €1.", "number"),
        ("en", "It costs 50 cents.", "It costs 50 dollars.", "number"),
        ("en", "We pay at the beginning of the month.", "We pay at the end of the month.", "day"),
        ("en", "The shop is open from Sunday.", "The shop is open until Sunday.", "day"),
        ("en", "Come early.", "Come late.", "day"),
        ("en", "We open in summer.", "We open in winter.", "day"),
        ("en", "He paid two days ago.", "He pays in two days.", "day"),
        ("en", "The shop is open.", "The shop is closed.", "not"),
        ("en", "We confirm the order.", "We cancel the order.", "not"),
        ("en", "The order is not confirmed.", "The order is cancelled.", "not"),
        ("en", "The shop is not open.", "The shop is open.", "not"),
        ("en", "The shop is not closed.", "The shop is closed.", "not"),
        ("en", "Continue the work.", "Stop the work.", "not"),
        ("en", "That is true.", "That is false.", "not"),
        ("en", "The news is good.", "The news is bad.", "not"),
        ("en", "We can't deliver until Sunday.", "We can deliver until Sunday.", "not"),
        ("en", "It is in stock.", "It is out of stock.", "not"),
        ("ar", "نجتمع مرة في الأسبوع.", "نجتمع مرتين في الأسبوع.", "word"),
        ("ar", "كل الصناديق وصلت.", "بعض الصناديق وصلت.", "word"),
        ("ar", "ندفع أول الشهر.", "ندفع آخر الشهر.", "word"),
        ("ar", "المحل مفتوح من الأحد.", "المحل مفتوح لين الأحد.", "word"),
        ("ar", "المحل مفتوح.", "المحل مسكر.", "word"),
        ("ar", "نأكد الطلب.", "نلغي الطلب.", "word"),
        ("ur", "ہم ہفتے میں ایک بار ملتے ہیں۔", "ہم ہفتے میں دو بار ملتے ہیں۔", "word"),
        ("ur", "سب ڈبے آ گئے۔", "کچھ ڈبے آ گئے۔", "word"),
        ("ur", "مہینے کے شروع میں دیں گے۔", "مہینے کے آخر میں دیں گے۔", "word"),
        ("ur", "دکان کھلی ہے۔", "دکان بند ہے۔", "word"),
        ("ur", "ہم آرڈر کی تصدیق کرتے ہیں۔", "ہم آرڈر منسوخ کرتے ہیں۔", "word"),
        // only left out
        ("en", "We pay before Sunday.", "We pay on Sunday.", "day"),
        ("en", "Send it by Thursday.", "Send it on Thursday.", "day"),
        ("en", "We met last Sunday.", "We meet on Sunday.", "day"),
        ("en", "Come tomorrow morning.", "Come tomorrow.", "day"),
        ("en", "It is more than 500 riyals.", "It is 500 riyals.", "number"),
        ("en", "We need at least 20 workers.", "We need 20 workers.", "number"),
        ("ar", "أرسلوا العقد قبل يوم الخميس.", "أرسلوا العقد يوم الخميس.", "word"),
        ("ar", "تعال بكرة الصبح.", "تعال بكرة.", "word"),
        ("ar", "السعر أكثر من 500 ريال.", "السعر 500 ريال.", "word"),
        ("ur", "اتوار سے پہلے دیں گے۔", "اتوار کو دیں گے۔", "word"),
        ("ur", "کل صبح آئیں۔", "کل آئیں۔", "word"),
        ("ur", "کم از کم 20 مزدور چاہییں۔", "20 مزدور چاہییں۔", "word"),
        ("en", "They disagreed.", "They agreed.", "not"),
        ("en", "We failed to deliver.", "We delivered.", "not"),
        ("en", "No, we can deliver.", "Yes, we can deliver.", "not"),
        ("ar", "التوصيل ياخذ يوم واحد.", "التوصيل ياخذ أسبوع واحد.", "word"),
        ("ar", "ياخذ يوم.", "ياخذ شهر.", "word"),
        ("ar", "ندفع النص الحين.", "ندفع الربع الحين.", "word"),
        ("ar", "السعر أكثر من 500 ريال.", "السعر أقل من 500 ريال.", "word"),
        ("ar", "في الدور الثاني.", "في الدور الثالث.", "word"),
        ("ar", "ندفع الأسبوع الجاي.", "ندفع هالأسبوع.", "word"),
        ("ar", "ندفع الأحد الجاي.", "ندفع الأحد اللي راح.", "word"),
        ("ar", "ندفع قبل الأحد.", "ندفع بعد الأحد.", "word"),
        ("ar", "تعال الصبح.", "تعال المسا.", "word"),
        ("ar", "لا، نقدر نوصل.", "إي، نقدر نوصل.", "word"),
        ("ur", "ڈیلیوری میں ایک دن لگے گا۔", "ڈیلیوری میں ایک ہفتہ لگے گا۔", "word"),
        ("ur", "ہم آدھا دیں گے۔", "ہم چوتھائی دیں گے۔", "word"),
        ("ur", "قیمت 500 ریال سے زیادہ ہے۔", "قیمت 500 ریال سے کم ہے۔", "word"),
        ("ur", "دوسری منزل پر ہے۔", "تیسری منزل پر ہے۔", "word"),
        ("ur", "ہم اگلے ہفتے دیں گے۔", "ہم اس ہفتے دیں گے۔", "word"),
        ("ur", "اتوار سے پہلے دیں گے۔", "اتوار کے بعد دیں گے۔", "word"),
        ("ur", "صبح آئیں۔", "شام کو آئیں۔", "word"),
        ("ur", "نہیں، ہم بھیج سکتے ہیں۔", "ہاں، ہم بھیج سکتے ہیں۔", "word"),
    ] {
        for (from, line) in line.iter().filter(|(from, _)| *from != to) {
            for (before, now) in [(one, two), (two, one)] {
                let found = found(line, from, to, before, now, &NameList::new(&[]));
                if found != what {
                    wrong.push(format!("{from}-{to} {before} => {now}: {found:?}, not {what:?}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// Two times the same word, and one of them becomes another one. The right word stands in both texts.
#[test]
fn each_of_two_words_counts() {
    let mut wrong = Vec::new();
    for (to, one, two, what) in [
        ("en", "Delivery takes a week and installation takes a week.", "Delivery takes a day and installation takes a week.", "number"),
        ("en", "Delivery takes a week and installation takes a day.", "Delivery takes a day and installation takes a week.", "number"),
        ("en", "We pay next week and deliver next week.", "We pay this week and deliver next week.", "day"),
        ("en", "We pay the day after tomorrow and deliver the day after tomorrow.", "We pay tomorrow and deliver the day after tomorrow.", "day"),
        ("en", "Delivery is one dollar and installation one dollar.", "Delivery is one riyal and installation one dollar.", "number"),
        ("en", "Less than 500 now and more than 300 later.", "More than 500 now and more than 300 later.", "number"),
        ("en", "Less than 500 now and more than 300 later.", "More than 500 now and less than 300 later.", "number"),
        ("en", "The shop is closed and the warehouse is closed.", "The shop is open and the warehouse is closed.", "not"),
        ("en", "The shop is closed and the warehouse is open.", "The shop is open and the warehouse is closed.", "not"),
        ("en", "The shop is on the third floor and the office on the third floor.", "The shop is on the second floor and the office on the third floor.", "number"),
        ("en", "Pay 10 now and 10 later, of 20 in all.", "Pay 20 now and 10 later, of 20 in all.", "number"),
        ("en", "On Sunday and on Monday, then again on Monday.", "On Sunday and on Monday, then again on Sunday.", "day"),
        ("en", "The commission is one riyal.", "The commission is one percent.", "number"),
        ("en", "The commission is 5 riyals.", "The commission is 5 percent.", "number"),
        ("en", "It is a few hundred riyals.", "It is a few thousand riyals.", "number"),
        ("en", "We pay next week.", "We pay the week after next.", "day"),
        ("en", "The cable is safe.", "The cable is unsafe.", "not"),
        ("en", "They are willing to pay.", "They are unwilling to pay.", "not"),
        ("en", "He has a permit.", "He lacks a permit.", "not"),
        ("en", "The cable is not safe.", "The cable is unsafe.", ""),
        ("ar", "ندفع الأسبوع الجاي ونوصل الأسبوع الجاي.", "ندفع هالأسبوع ونوصل الأسبوع الجاي.", "word"),
        ("ar", "التوصيل ياخذ أسبوع والتركيب أسبوع.", "التوصيل ياخذ يوم والتركيب أسبوع.", "word"),
        ("ar", "العمولة ريال واحد.", "العمولة واحد بالمية.", "word"),
        ("ar", "كم مية ريال.", "كم ألف ريال.", "word"),
        ("ur", "ہم اگلے ہفتے ادائیگی کریں گے اور اگلے ہفتے ڈیلیوری۔", "ہم اس ہفتے ادائیگی کریں گے اور اگلے ہفتے ڈیلیوری۔", "word"),
        ("ur", "ڈیلیوری میں ایک ہفتہ اور تنصیب میں ایک ہفتہ لگے گا۔", "ڈیلیوری میں ایک دن اور تنصیب میں ایک ہفتہ لگے گا۔", "word"),
        ("ur", "کمیشن ایک ریال ہے۔", "کمیشن ایک فیصد ہے۔", "word"),
        ("ur", "چند سو ریال۔", "چند ہزار ریال۔", "word"),
        ("ur", "وہ خوش ہے۔", "وہ ناخوش ہے۔", "word"),
    ] {
        let (from, line) = if to == "en" { ("ar", "تمام، بنشوف هالموضوع مع بعض.") } else { ("en", "Okay, we will look at it together.") };
        for (before, now) in [(one, two), (two, one)] {
            let found = found(line, from, to, before, now, &NameList::new(&[]));
            if found != what {
                wrong.push(format!("{from}-{to} {before} => {now}: {found:?}, not {what:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// Every word of `turns` in data/changed.json in the place of the first word of every other side: alone, and beside a second one that stays.
#[test]
fn every_word_of_the_table_counts() {
    let table: serde_json::Value = serde_json::from_str(include_str!("../data/changed.json")).expect("data/changed.json");
    let mut wrong = Vec::new();
    let mut tried = 0;
    for (lang, from, line, and) in [("en", "ar", "تمام، بنشوف هالموضوع مع بعض.", "and"), ("ar", "en", "Okay, we will look at it together.", "و"), ("ur", "en", "Okay, we will look at it together.", "اور")] {
        for set in table["turns"].as_array().expect("sets") {
            // beside a day, on the side where the language puts it
            let put = |word: &str| match (lang, set["beside"].is_null(), set["about"].as_str() == Some("which week")) {
                (_, true, _) => word.to_string(),
                ("en", ..) => format!("{word} Sunday"),
                ("ar", _, true) if !word.starts_with('ه') => format!("الأحد {word}"),
                ("ar", ..) => format!("{word} الأحد"),
                (_, _, true) => format!("{word} اتوار"),
                _ => format!("اتوار {word}"),
            };
            let sides: Vec<Vec<&str>> = set["sides"].as_array().expect("sides").iter().map(|side| side[lang].as_array().into_iter().flatten().filter_map(|word| word.as_str()).collect()).collect();
            for (i, one) in sides.iter().enumerate() {
                for other in sides.iter().enumerate().filter(|(k, _)| *k != i).filter_map(|(_, other)| other.first()) {
                    for word in one {
                        let (one, two) = (put(word), put(other));
                        let tries = [(one.clone(), two.clone()), (format!("{one} {and} {one}"), format!("{two} {and} {one}")), (format!("{one} {and} {two}"), format!("{two} {and} {one}"))];
                        for (before, now) in tries.into_iter().take(if set["any_order"] == true { 2 } else { 3 }) {
                            tried += 1;
                            if found(line, from, lang, &before, &now, &NameList::new(&[])).is_empty() {
                                wrong.push(format!("{lang} {before} => {now}"));
                            }
                        }
                    }
                }
            }
        }
    }
    assert!(tried > 3_000, "only {tried}");
    assert!(wrong.is_empty(), "{} of {tried}\n{}", wrong.len(), wrong.join("\n"));
}

/// Names of which nothing is left when they are read aloud: "bin", and every one in letters of another language.
#[test]
fn a_name_without_a_sound_stops_nothing() {
    let mut wrong = Vec::new();
    for (before, now, what) in [
        ("Khalid Bin Walid will come.", "Khalid Bin Walid is coming.", ""),
        ("Khalid Walid will come.", "Khalid bin Walid will come.", ""),
        ("Bin Walid pays Omar.", "Omar pays Bin Walid.", "name"),
        ("Omar pays Иван today.", "Иван pays Omar today.", "name"),
        ("We met Иван today.", "We met Пётр today.", "name"),
        ("We met Иван today.", "Today we met Иван.", ""),
    ] {
        for (before, now) in [(before, now), (now, before)] {
            let found = found("تمام، بنشوف هالموضوع مع بعض.", "ar", "en", before, now, &NameList::new(&[]));
            if found != what {
                wrong.push(format!("{before} => {now}: {found:?}, not {what:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// Whatever two models write: the comparison ends, and the call goes on. 12,000 pairs out of odd pieces, always the same ones.
#[test]
fn no_text_stops_it() {
    const PIECES: [&str; 84] = [
        "Bin", "bin", "Ibn", "Al", "El-", "Abu", "Khalid", "Omar", "Tim", "Иван", "Пётр", "李", "É", "Éa", "İstanbul", "ẞ", "ﬁne", "Ω", "A", "I", "I'm", "'s", "’s", "x's", "بن", "ابن", "ال", "الـ", "و", "ولا", "ما",
        "مو", "خالد", "عمر", "تسع", "ريال", "هادي", "ﷺ", "ﷲ", "ـ", "ّ", "نہیں", "نہ", "کل", "پرسوں", "اتوار", "یاسر", "not", "no", "without", "until", "unless", "un", "safe", "unsafe", "half", "hundred", "a hundred and",
        "0", "00", "1", "99999999999999999999", "1.5", "1,000", "50%", "%", "$", "٥", "۵", "٪", "3:00", "25:99", "31/02", "next", "week", "Sunday", "🙂", "👨\u{200d}👩", "\u{200f}", "\u{202b}", "\u{0}", "\u{feff}", "\n", "\u{301}",
    ];
    const BETWEEN: [&str; 8] = [" ", " ", " ", "", ". ", "، ", "-", "؟ "];
    let mut state: u64 = 100;
    let mut any = |of: usize| {
        state = state.wrapping_mul(6_364_136_223_846_793_005).wrapping_add(1_442_695_040_888_963_407);
        usize::try_from(state >> 40).expect("24 bits") % of
    };
    let names = NameList::new(&[]);
    for _ in 0..12_000 {
        let mut text = || (0..any(7)).map(|_| format!("{}{}", PIECES[any(PIECES.len())], BETWEEN[any(BETWEEN.len())])).collect::<String>();
        let (line, before, now) = (text(), text(), text());
        let (from, to) = [("ar", "en"), ("en", "ar"), ("ur", "en"), ("en", "ur"), ("ar", "ur"), ("ur", "ar"), ("en", "ur-Latn")][any(7)];
        found(&line, from, to, &before, &now, &names);
        assert_eq!(found(&line, from, to, &now, &now, &names), "", "the same text: {now:?}");
    }
}

/// Nobody has these names in a list. The line says them, and so does one of the two translations.
#[test]
fn a_name_in_no_list_is_seen_wherever_it_stands() {
    both_ways(
        &[
            ("زرقوم بيوقع العقد.", "ar", "en", "Zarqum will sign the contract.", "Farquh will sign the contract.", "name"),
            ("زرقوم بيوقع العقد.", "ar", "en", "Zarqum will sign the contract.", "He will sign the contract.", "name"),
            ("إي. زرقوم وافق.", "ar", "en", "Yes. Zarqum agreed.", "Yes. Farquh agreed.", "name"),
            // short ones, and such with only other vowels
            ("توم بيوقع العقد.", "ar", "en", "Tim will sign the contract.", "Tom will sign the contract.", "name"),
            ("انتقلت مع توم.", "ar", "en", "I moved with Tim.", "I moved with Tom.", "name"),
            ("جو بيدفع.", "ar", "en", "He will pay.", "Joe will pay.", "name"),
            ("مها بتدفع.", "ar", "en", "Maya will pay.", "Maha will pay.", "name"),
            ("لولو بتدفع.", "ar", "en", "Carrefour will pay.", "Lulu will pay.", "name"),
            ("نوہا آئے گی۔", "ur", "en", "Neha will come.", "Noha will come.", "name"),
            ("Bob will pay.", "en", "ar", "روب بيدفع.", "بوب بيدفع.", "word"),
            ("Joe will pay.", "en", "ar", "هو بيدفع.", "جو بيدفع.", "word"),
            ("Tom will pay.", "en", "ar", "تيم بيدفع.", "توم بيدفع.", "word"),
            ("Samir will pay.", "en", "ar", "سامر بيدفع.", "سمير بيدفع.", "word"),
            ("Rashad will pay.", "en", "ar", "راشد بيدفع.", "رشاد بيدفع.", "word"),
            ("Huda will pay.", "en", "ar", "هادي بيدفع.", "هدى بيدفع.", "word"),
            ("هنان بتدفع.", "ar", "en", "Hana will pay.", "Hanan will pay.", "name"),
            ("الرياض جاهزة.", "ar", "en", "We spoke with Riyadh today.", "We spoke with Riyad today.", ""),
            ("يوسف بيدفع.", "ar", "en", "Yousef will pay.", "Yusuf will pay.", ""),
            ("محمد بيدفع.", "ar", "en", "Mohammed will pay.", "Muhammad will pay.", ""),
            // the line was heard in another way
            ("إي. هو وافق.", "ar", "en", "Yes. Zarqum agreed.", "Yes. Farquh agreed.", "name"),
            ("برینوک ادا کرے گا۔", "ur", "en", "Brannock will pay.", "Brandon will pay.", "name"),
            ("شركة النور بتدفع.", "ar", "en", "Alnoor will pay.", "Almanar will pay.", "name"),
            ("شركة النور بتدفع.", "ar", "en", "Alnoor will pay.", "Al Noor will pay.", ""),
            ("Brannock will pay.", "en", "ar", "برانوك بيدفع.", "هو بيدفع.", "word"),
            ("Brannock will pay.", "en", "ur", "برینوک ادا کرے گا۔", "وہ ادا کرے گا۔", "word"),
            ("زرقوم بيوقع العقد.", "ar", "ur", "زرقوم معاہدے پر دستخط کریں گے۔", "برانوک معاہدے پر دستخط کریں گے۔", "word"),
            ("كلمنا زرقوم أمس.", "ar", "ur", "ہم نے کل زرقوم سے بات کی۔", "ہم نے کل اس سے بات کی۔", "word"),
            ("زرقوم معاہدے پر دستخط کریں گے۔", "ur", "ar", "زرقوم بيوقع العقد.", "برانوك بيوقع العقد.", "word"),
            // Arabic and Urdu share many words, and none of these is a name.
            ("التسليم زين.", "ar", "en", "Delivery is fine.", "Handover is good.", ""),
        ],
        &NameList::new(&[]),
    );
}

#[test]
fn a_word_that_only_sounds_like_the_other_one_is_a_name_when_the_english_line_writes_it_as_one() {
    both_ways(
        &[
            ("Only Gulzin, without the others.", "en", "ur", "صرف گلزین، دوسروں کے بغیر۔", "صرف گلدین، دوسروں کے بغیر۔", "word"),
            // The first word has a capital letter, whatever it is.
            ("Gulzin will pay.", "en", "ur", "گلزین ادا کرے گا۔", "گلدین ادا کرے گا۔", "word"),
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
            ("ما أقدر أوعدك لين أسأل المدير.", "ar", "en", "I can't promise that until I've asked the manager.", "I can't promise that without asking the manager.", ""),
            // the words that turn something round, in two ways of saying the same
            ("التوصيل خلال يوم.", "ar", "en", "Delivery takes one day.", "Delivery takes a day.", ""),
            ("ندفع قبل الأحد.", "ar", "en", "We pay before Sunday.", "We pay by Sunday.", ""),
            ("السعر أكثر من 500 ريال.", "ar", "en", "It is more than 500 riyals.", "It is over 500 riyals.", ""),
            ("ہم اگلے ہفتے ملیں گے۔", "ur", "en", "We'll meet next week.", "We meet in the coming week.", ""),
            ("أرسلوا العقد قبل الخميس.", "ar", "en", "Send the contract by Thursday.", "Send the contract before Thursday.", ""),
            ("نفتح من الاثنين للجمعة.", "ar", "en", "We're open from Monday to Friday.", "We're open Monday till Friday.", ""),
            ("لين الساعة تسعة بالليل.", "ar", "en", "Until 9 at night.", "Till 9 pm.", ""),
            ("ما يكلف أكثر من 5000 ريال.", "ar", "en", "At most 5,000 riyals.", "Not more than 5,000 riyals.", ""),
            ("السعر غير شامل الضريبة.", "ar", "en", "VAT is not included.", "VAT is excluded.", ""),
            ("ما نقدر ناخذ 200 إلا إذا انبنت الصفوف.", "ar", "en", "We can't take 200 until the classes are built.", "We can't take two hundred, not until the classrooms are built.", ""),
            ("المحل مو فاتح.", "ar", "en", "The shop is not open.", "The shop is closed.", ""),
            ("زیادہ سے زیادہ بارہ فیصد۔", "ur", "en", "Twelve percent max.", "Twelve percent at the most.", ""),
            ("ياخذ عشرة أيام بالكثير.", "ar", "en", "It takes at most ten days.", "It doesn't take more than ten days.", ""),
            ("ما عندي صلاحية فوق 1700.", "ar", "en", "I don't have authority over 1,700.", "I'm not authorised to go above 1,700.", ""),
        ],
        &NameList::new(&[]),
    );
}

/// Nothing is compared into Arabic and Urdu, because nobody can tell a short name from another word there. So these are shown too, although
/// they only say it in other words.
#[test]
fn into_arabic_and_urdu_every_other_word_is_shown() {
    both_ways(
        &[
            ("Tom will pay.", "en", "ur", "ٹم پیسے دے گا۔", "ٹوم پیسے دے گا۔", "word"),
            ("Brandon will pay.", "en", "ar", "برندن بيدفع.", "براندن بيدفع.", "word"),
            ("العقد جاهز.", "ar", "ur", "عقد تیار ہے۔", "معاہدہ تیار ہے۔", "word"),
            ("الموعد والسعر تمام.", "ar", "ur", "موعد اور قیمت ٹھیک ہیں۔", "وقت اور قیمت ٹھیک ہیں۔", "word"),
            ("قیمت اور وقت ٹھیک ہے۔", "ur", "ar", "القيمة والوقت تمام.", "السعر والموعد تمام.", "word"),
            ("Only the part, without the work.", "en", "ur", "صرف پرزہ، کام کے بغیر۔", "صرف پارٹ، کام کے بغیر۔", "word"),
            ("The wooden ones are 500 rupees a desk.", "en", "ur", "لکڑی والے 500 روپے فی کس ہیں۔", "لکڑی والے 500 روپے فی ڈیسک ہیں۔", "word"),
            ("99 dollars for 4 users.", "en", "ar", "99 دولار لأربعة مستخدمين.", "لـ 4 مستخدمين بـ 99 دولار.", "word"),
            ("Call Tariq on Thursday.", "en", "ar", "اتصل بطارق يوم الخميس.", "اتصل على طارق يوم الخميس.", "word"),
            ("We start only if you pay.", "en", "ar", "نبدأ فقط إذا دفعتم.", "ما نبدأ إلا إذا دفعتم.", "word"),
            ("Good, I will call you.", "en", "ar", "زين، أنا بتصل فيك.", "تمام، بتصل عليك.", "word"),
            ("The hall holds 120 guests.", "en", "ar", "القاعة تسع 120 ضيف.", "القاعة تكفي 120 ضيف.", "word"),
            ("Don't worry, the files are there.", "en", "ur", "فکر نہ کریں، فائلیں وہاں ہیں۔", "بے فکر رہیں، فائلیں وہاں موجود ہیں۔", "word"),
            ("Come on Saturday at 8.", "en", "ur", "ہفتے کو 8 بجے آئیں۔", "ہفتے کے دن آٹھ بجے آ جائیں۔", "word"),
            ("المتر بثمانية وأربعين ريال.", "ar", "ur", "میٹر 48 ریال کا ہے۔", "ایک میٹر اڑتالیس ریال کا ہے۔", "word"),
            ("Is it included, or is it extra?", "en", "ar", "هل هي مشمولة ولا إضافية؟", "هل هي مشمولة أم إضافية؟", "word"),
            ("The delivery is free.", "en", "ar", "التوصيل مجاني.", "التوصيل بدون مقابل.", "word"),
            ("طيب، السعر زين.", "ar", "ur", "طیب، قیمت ٹھیک ہے۔", "اچھا، قیمت ٹھیک ہے۔", "word"),
            ("ٹھیک ہے، بل بھیج دیں۔", "ur", "ar", "تمام، أرسلوا الفاتورة.", "زين، طرشوا الفاتورة.", "word"),
            ("الصيانة ما تكلف أكثر من 5000 ريال.", "ar", "ar", "لن تكلف الصيانة أكثر من 5,000 ريال.", "لن تتجاوز تكلفة الإصلاح 5,000 ريال.", "word"),
            ("The repair will not cost more than 5,000 riyals.", "en", "ur", "مرمت پانچ ہزار ریال سے زیادہ نہیں لگے گی۔", "مرمت پر 5,000 ریال سے زیادہ خرچ نہیں آئے گا۔", "word"),
            ("إذا ناقص واحد...", "ar", "ar", "وهو يدفع، وإذا ناقص واحد...", "وهو يدفع، وإذا كان واحد ناقص...", "word"),
            ("المستودع مو فاتح.", "ar", "ur", "گودام کھلا نہیں ہے۔", "گودام نہیں کھلا ہوتا۔", "word"),
            ("If they land before the 20th of December.", "en", "ur", "اگر دسمبر کی 20 تاریخ سے پہلے پہنچ گئے۔", "اگر 20 دسمبر سے پہلے پہنچ جائیں۔", "word"),
            ("The flight is on September 9 at 7:30.", "en", "ar", "الرحلة الساعة 7:30 يوم 9 سبتمبر.", "الرحلة يوم 9 سبتمبر الساعة 7:30.", "word"),
            ("للحين ما اندفع شي.", "ar", "ar", "للحين ما اندفع شي.", "ما اندفع شي لين الحين.", "word"),
            ("بنحسب له شاي.", "ar", "ar", "بنحسب له شاي وماء.", "بنحسب له حق الشاي.", "word"),
            ("I have bad news about your container.", "en", "ar", "عندي خبر سيئ عن حاويتك.", "عندي خبر مو زين عن الحاوية مالتك.", "word"),
            ("المستودع مو فاتح يوم الجمعة.", "ar", "ur", "گودام جمعہ کو کھلا نہیں ہے۔", "گودام جمعہ کو بند ہے۔", "word"),
            ("زیادہ سے زیادہ تین دن کی بات ہے۔", "ur", "ar", "ثلاثة أيام بالكثير.", "ما ياخذ أكثر من ثلاثة أيام.", "word"),
            ("بس ما أقدر أمسك لك الموعد أكثر من ثلاث أيام.", "ar", "ur", "میں 3 دن سے زیادہ آپ کے لیے تاریخ روک نہیں سکتی۔", "میں آپ کے لیے تاریخ 3 دن سے زیادہ روک کر نہیں رکھ سکتی۔", "word"),
            ("And at least 15 of them don't eat meat.", "en", "ur", "اور ان میں سے کم از کم 15 گوشت نہیں کھاتے۔", "اور ان میں سے کم از کم 15 لوگ گوشت نہیں کھاتے۔", "word"),
            ("آدھا پہلے اور آدھا مال ملنے کے بعد۔", "ur", "ar", "نصف المبلغ مقدما والنصف الثاني بعد الاستلام.", "نصف المبلغ مقدما والنصف الآخر بعد الاستلام.", "word"),
            ("والوزن ما يقل عن 20 كيلو.", "ar", "ur", "اور وزن کم از کم 20 کلو ہو۔", "اور وزن 20 کلو سے کم نہ ہو۔", "word"),
            // short names, which looked like any word
            ("بيدفعها علي بكرة.", "ar", "ur", "علی کل ادا کرے گا۔", "ریم کل ادا کرے گا۔", "word"),
            ("سامي بيدفع بكرة.", "ar", "ur", "رانا کل ادا کرے گا۔", "سامی کل ادا کرے گا۔", "word"),
            ("ہم الخور جائیں گے۔", "ur", "ar", "بنروح الوكرة.", "بنروح الخور.", "word"),
            ("David will pay.", "en", "ur", "ڈیوڈ ادا کرے گا۔", "ڈینیل ادا کرے گا۔", "word"),
            // a sign that belongs to a number
            ("المبلغ واحد ونص.", "ar", "ur", "رقم 1.5 ہے۔", "رقم 15 ہے۔", "word"),
            ("خمسة ستة.", "ar", "ur", "5/6 کو۔", "6/5 کو۔", "word"),
            ("خمسة وستة.", "ar", "ur", "5 6", "56", "word"),
            ("خصم عشرة بالمية.", "ar", "ur", "رعایت 10%", "رعایت 10", "word"),
            // only spaces and signs
            ("تمام، بكرة.", "ar", "ur", "ٹھیک ہے، کل۔", "ٹھیک ہے کل", ""),
            ("ٹھیک ہے، کل 500۔", "ur", "ar", "تمام، بكرة 500.", "تمام. بكرة: 500", ""),
            ("Okay, tomorrow.", "en", "ar", "إن شاء الله، بكرة!", "إنشاء الله بكرة", ""),
        ],
        &NameList::new(&[]),
    );
}

/// What the third review found, and what stands beside it.
#[test]
fn double_the_same_seldom_and_digits_with_a_sign_are_seen() {
    both_ways(
        &[
            ("التسليم خمسة ستة.", "ar", "en", "We deliver on 5/6.", "We deliver on 6/5.", "number"),
            ("التسليم خمسة ستة.", "ar", "en", "We deliver on 5/6.", "We deliver on 5/7.", "number"),
            ("التسليم خمسة ستة.", "ar", "en", "We deliver on 5/6.", "We deliver on 7/8.", "number"),
            ("النسبة ثلاثة لأربعة.", "ar", "en", "The ratio is 3:4.", "The ratio is 4:3.", "number"),
            ("السعر الجديد مثل القديم.", "ar", "en", "The new price is the same as the old one.", "The new price is double the old one.", "number"),
            ("دفعنا مرتين.", "ar", "en", "We paid twice.", "We paid.", "number"),
            ("الشحنة للحين ما وصلت.", "ar", "en", "The shipment is yet to arrive.", "The shipment has arrived.", "not"),
            ("نادرا نوصل.", "ar", "en", "We rarely deliver.", "We deliver.", "not"),
            ("ہم کم ہی بھیجتے ہیں۔", "ur", "en", "We seldom ship on Friday.", "We ship on Friday.", "not"),
            // and two ways to say the same
            ("التسليم خمسة ستة.", "ar", "en", "We deliver on 5/6.", "The delivery is on 5/6.", ""),
            ("نبدأ سبع ونص.", "ar", "en", "We start at 7:30.", "We start at half past seven.", ""),
            ("الشحنة للحين ما وصلت.", "ar", "en", "The shipment is yet to arrive.", "The shipment has not arrived.", ""),
            ("دفعنا مرتين.", "ar", "en", "We paid twice.", "We have paid twice.", ""),
        ],
        &NameList::new(&[]),
    );
}

/// The net under all of it: a word in no list that only one of the two has. Written small it looks like no name.
#[test]
fn a_word_that_nobody_can_place_is_shown() {
    both_ways(
        &[
            ("عندنا سكري.", "ar", "en", "We have sukkari today.", "We have khalas today.", "word"),
            ("عندنا سكري.", "ar", "en", "We have sukkari today.", "We have dates today.", "word"),
            ("نبي بلورب اليوم.", "ar", "en", "We need the blorb today.", "We need the flarp today.", "word"),
            // both have it, or it is an everyday word, a number or a word of the tables
            ("عندنا سكري.", "ar", "en", "We have sukkari today.", "Today we've got sukkari.", ""),
            ("عندنا ثلاثة عشر.", "ar", "en", "We have thirteen boxes.", "We have 13 boxes.", ""),
            ("خصم عشرة بالمية.", "ar", "en", "A 10% discount.", "A ten percent discount.", ""),
            ("السعر تسعة وتسعين دولار.", "ar", "en", "The price is $99.", "The price is 99 dollars.", ""),
            ("اثنا عشر بالمية كحد أقصى.", "ar", "en", "Twelve percent max.", "Twelve percent at the most.", ""),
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

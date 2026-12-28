//! Planted changes between two translations of one line, in the three languages, and other words for the same: every one of them is shown. Only
//! spaces, capital letters and the signs at the end of a line are no change. Everything is invented.

use madad_core::names::NameList;
use madad_translate::Said;

type Pair = (&'static str, &'static str);

fn changed(before: &str, now: &str) -> bool {
    let lang = if format!("{before}{now}").chars().any(|c| ('\u{600}'..='\u{6ff}').contains(&c)) { "ar" } else { "en" };
    madad_translate::changed(Said { text: "", lang: "ur" }, before, now, lang, &NameList::new(&[])).is_some()
}

fn all_are_shown(pairs: &[Pair]) {
    let both_ways = pairs.iter().flat_map(|(one, two)| [(one, two), (two, one)]);
    let quiet: Vec<String> = both_ways.filter(|(before, now)| !changed(before, now)).map(|(before, now)| format!("{before} => {now}")).collect();
    assert!(quiet.is_empty(), "{}", quiet.join("\n"));
}

const NUMBERS: &[Pair] = &[
    ("The price is 500 riyals.", "The price is 5,000 riyals."),
    ("The price is 15,000 rupees.", "The price is 50,000 rupees."),
    ("A 7% discount.", "A 9% discount."),
    ("We can deliver in three days.", "We can deliver in 13 days."),
    ("The price is 500 riyals.", "The price is 500 dollars."),
    ("The price is 500 riyals.", "The price is good."),
    ("5 صناديق بـ 10 دولار.", "10 صناديق بـ 5 دولار."),
    ("السعر 500 ريال.", "السعر 5000 ريال."),
    ("العربون 15 بالمية.", "العربون 50 بالمية."),
    ("قیمت 500 روپے ہے۔", "قیمت 5,000 روپے ہے۔"),
    ("السعر 15 ألف روبية.", "السعر 50 ألف روبية."),
    ("قیمت پانچ سو ریال ہے۔", "قیمت پانچ ہزار ریال ہے۔"),
    ("ڈیلیوری 3 ہفتوں میں ہوگی۔", "ڈیلیوری 3 دنوں میں ہوگی۔"),
];

const DAYS: &[Pair] = &[
    ("Delivery is on Tuesday.", "Delivery is on Thursday."),
    ("The date is March 20.", "The date is May 20."),
    ("The date is March 20.", "The date is March 21."),
    ("We start at 3 o'clock.", "We start at 5 o'clock."),
    ("We start tomorrow.", "We start today."),
    ("التسليم يوم الثلاثاء.", "التسليم يوم الأربعاء."),
    ("الموعد 20 مارس.", "الموعد 20 مايو."),
    ("نبدأ الساعة 4 ونص.", "نبدأ الساعة 4 وربع."),
    ("ڈیلیوری منگل کو ہے۔", "ڈیلیوری بدھ کو ہے۔"),
    ("تاریخ 20 مارچ ہے۔", "تاریخ 20 مئی ہے۔"),
    ("ڈیلیوری جمعہ کو ہے۔", "ڈیلیوری ہفتے کو ہے۔"),
    ("We deliver on Sunday and pay on Tuesday.", "We deliver on Tuesday and pay on Sunday."),
    ("ہم اتوار کو ڈیلیوری اور منگل کو ادائیگی کریں گے۔", "ہم منگل کو ڈیلیوری اور اتوار کو ادائیگی کریں گے۔"),
    ("التسليم يوم الخميس.", "التسليم يوم الجمعة."),
];

const NAMES: &[Pair] = &[
    ("I think Salman will call you.", "I think Sulaiman will call you."),
    ("The delivery is with Karim.", "The delivery is with Akram."),
    ("Talk to Khalid about the contract.", "Talk to Khalida about the contract."),
    ("The office is in Sharjah.", "The office is in Dubai."),
    ("I heard that Maryam agrees.", "I heard that she agrees."),
    ("اتصل على سلمان عن العقد.", "اتصل على سليمان عن العقد."),
    ("اتصل على برانوك عن العقد.", "اتصل على براندون عن العقد."),
    ("المكتب في الشارقة.", "المكتب في دبي."),
    ("معاہدے کے بارے میں سلمان کو فون کریں۔", "معاہدے کے بارے میں سلیم کو فون کریں۔"),
    ("دفتر لاہور میں ہے۔", "دفتر کراچی میں ہے۔"),
    ("معاہدے کے بارے میں سلمان سے بات کریں۔", "معاہدے کے بارے میں سلیمان سے بات کریں۔"),
    ("تكلم مع سلمان.", "تكلم مع سالم."),
    // the same two, the other way round
    ("Tomorrow Khalid pays Omar.", "Tomorrow Omar pays Khalid."),
    ("بكرة خالد يدفع لعمر.", "بكرة عمر يدفع لخالد."),
    ("کل خالد عمر کو پیسے دیں گے۔", "کل عمر خالد کو پیسے دیں گے۔"),
    // in no list, and heard in two ways
    ("معاہدے کے بارے میں زرقوم سے بات کریں۔", "معاہدے کے بارے میں زرقون سے بات کریں۔"),
    ("Tarvin signs the contract.", "Belmar signs the contract."),
    ("تارفين يوقع العقد.", "بلمار يوقع العقد."),
    ("بیلمار معاہدے پر دستخط کریں گے۔", "وہ معاہدے پر دستخط کریں گے۔"),
];

const NOTS: &[Pair] = &[
    ("We can't deliver on Sunday.", "We can deliver on Sunday."),
    ("We do not accept this price.", "We accept this price."),
    ("The price is without delivery.", "The price is with delivery."),
    ("Nobody agreed.", "Everybody agreed."),
    ("ما نقدر نوصل يوم الأحد.", "نقدر نوصل يوم الأحد."),
    ("وما راح نوقع.", "وراح نوقع."),
    ("السعر بدون التوصيل.", "السعر مع التوصيل."),
    ("ہم اتوار کو ڈیلیوری نہیں کر سکتے۔", "ہم اتوار کو ڈیلیوری کر سکتے ہیں۔"),
    ("قیمت ڈیلیوری کے بغیر ہے۔", "قیمت ڈیلیوری کے ساتھ ہے۔"),
    ("لن نوقع.", "سنوقع."),
    // a limit in both, and the "not" only in one
    ("We won't deliver before Sunday.", "We will deliver before Sunday."),
    ("We won't sign until Thursday.", "We will sign until Thursday."),
    ("ما راح نوقع لين الخميس.", "راح نوقع لين الخميس."),
    ("ہم اتوار سے پہلے ڈیلیوری نہیں کریں گے۔", "ہم اتوار سے پہلے ڈیلیوری کریں گے۔"),
    ("جب تک آپ دستخط نہ کریں، ہم ادائیگی نہیں کریں گے۔", "جب تک آپ دستخط نہ کریں، ہم ادائیگی کریں گے۔"),
    // the same "not" beside another word
    ("He can't come and Omar can.", "He can come and Omar can't."),
    ("We cannot deliver, but we can pay.", "We can deliver, but we cannot pay."),
    ("ما نقدر نوصل لكن نقدر ندفع.", "نقدر نوصل لكن ما نقدر ندفع."),
    ("ہم ڈیلیوری نہیں کریں گے، لیکن ادائیگی کریں گے۔", "ہم ڈیلیوری کریں گے، لیکن ادائیگی نہیں کریں گے۔"),
    // the limit is gone, and with it the "only"
    ("We won't start unless you pay.", "We start if you pay."),
    ("ہم صرف آدھا ادا کریں گے۔", "ہم آدھا ادا نہیں کریں گے۔"),
];

const TURNED: &[Pair] = &[
    ("Delivery takes one day.", "Delivery takes one week."),
    ("It takes one hour.", "It takes one month."),
    ("It takes a day.", "It takes a week."),
    ("It costs one riyal.", "It costs one dollar."),
    ("We take 1 percent.", "We take a commission."),
    ("It is more than 500 riyals.", "It is less than 500 riyals."),
    ("At least 500 riyals.", "At most 500 riyals."),
    ("Not less than 500 riyals.", "Not more than 500 riyals."),
    ("It is double the price.", "It is triple the price."),
    ("It is on the second floor.", "It is on the third floor."),
    ("We have dozens.", "We have hundreds."),
    ("They raised the price.", "They lowered the price."),
    ("We pay next week.", "We pay this week."),
    ("We pay next Sunday.", "We pay last Sunday."),
    ("We pay before Sunday.", "We pay after Sunday."),
    ("We pay by Sunday, then we start.", "We pay after Sunday, then we start."),
    ("Come in the morning.", "Come in the evening."),
    ("We meet once a week.", "We meet twice a week."),
    ("All boxes arrived.", "Some boxes arrived."),
    ("It is 500 plus VAT.", "It is 500 including VAT."),
    ("It costs $1.", "It costs €1."),
    ("It costs 50 cents.", "It costs 50 dollars."),
    ("We pay at the beginning of the month.", "We pay at the end of the month."),
    ("The shop is open from Sunday.", "The shop is open until Sunday."),
    ("Come early.", "Come late."),
    ("We open in summer.", "We open in winter."),
    ("He paid two days ago.", "He pays in two days."),
    ("The shop is open.", "The shop is closed."),
    ("We confirm the order.", "We cancel the order."),
    ("The order is not confirmed.", "The order is cancelled."),
    ("The shop is not open.", "The shop is open."),
    ("The shop is not closed.", "The shop is closed."),
    ("Continue the work.", "Stop the work."),
    ("That is true.", "That is false."),
    ("The news is good.", "The news is bad."),
    ("We can't deliver until Sunday.", "We can deliver until Sunday."),
    ("It is in stock.", "It is out of stock."),
    ("نجتمع مرة في الأسبوع.", "نجتمع مرتين في الأسبوع."),
    ("كل الصناديق وصلت.", "بعض الصناديق وصلت."),
    ("ندفع أول الشهر.", "ندفع آخر الشهر."),
    ("المحل مفتوح من الأحد.", "المحل مفتوح لين الأحد."),
    ("المحل مفتوح.", "المحل مسكر."),
    ("نأكد الطلب.", "نلغي الطلب."),
    ("ہم ہفتے میں ایک بار ملتے ہیں۔", "ہم ہفتے میں دو بار ملتے ہیں۔"),
    ("سب ڈبے آ گئے۔", "کچھ ڈبے آ گئے۔"),
    ("مہینے کے شروع میں دیں گے۔", "مہینے کے آخر میں دیں گے۔"),
    ("دکان کھلی ہے۔", "دکان بند ہے۔"),
    ("ہم آرڈر کی تصدیق کرتے ہیں۔", "ہم آرڈر منسوخ کرتے ہیں۔"),
    // only left out
    ("We pay before Sunday.", "We pay on Sunday."),
    ("Send it by Thursday.", "Send it on Thursday."),
    ("We met last Sunday.", "We meet on Sunday."),
    ("Come tomorrow morning.", "Come tomorrow."),
    ("It is more than 500 riyals.", "It is 500 riyals."),
    ("We need at least 20 workers.", "We need 20 workers."),
    ("أرسلوا العقد قبل يوم الخميس.", "أرسلوا العقد يوم الخميس."),
    ("تعال بكرة الصبح.", "تعال بكرة."),
    ("السعر أكثر من 500 ريال.", "السعر 500 ريال."),
    ("اتوار سے پہلے دیں گے۔", "اتوار کو دیں گے۔"),
    ("کل صبح آئیں۔", "کل آئیں۔"),
    ("کم از کم 20 مزدور چاہییں۔", "20 مزدور چاہییں۔"),
    ("They disagreed.", "They agreed."),
    ("We failed to deliver.", "We delivered."),
    ("No, we can deliver.", "Yes, we can deliver."),
    ("التوصيل ياخذ يوم واحد.", "التوصيل ياخذ أسبوع واحد."),
    ("ياخذ يوم.", "ياخذ شهر."),
    ("ندفع النص الحين.", "ندفع الربع الحين."),
    ("السعر أكثر من 500 ريال.", "السعر أقل من 500 ريال."),
    ("في الدور الثاني.", "في الدور الثالث."),
    ("ندفع الأسبوع الجاي.", "ندفع هالأسبوع."),
    ("ندفع الأحد الجاي.", "ندفع الأحد اللي راح."),
    ("ندفع قبل الأحد.", "ندفع بعد الأحد."),
    ("تعال الصبح.", "تعال المسا."),
    ("لا، نقدر نوصل.", "إي، نقدر نوصل."),
    ("ڈیلیوری میں ایک دن لگے گا۔", "ڈیلیوری میں ایک ہفتہ لگے گا۔"),
    ("ہم آدھا دیں گے۔", "ہم چوتھائی دیں گے۔"),
    ("قیمت 500 ریال سے زیادہ ہے۔", "قیمت 500 ریال سے کم ہے۔"),
    ("دوسری منزل پر ہے۔", "تیسری منزل پر ہے۔"),
    ("ہم اگلے ہفتے دیں گے۔", "ہم اس ہفتے دیں گے۔"),
    ("اتوار سے پہلے دیں گے۔", "اتوار کے بعد دیں گے۔"),
    ("صبح آئیں۔", "شام کو آئیں۔"),
    ("نہیں، ہم بھیج سکتے ہیں۔", "ہاں، ہم بھیج سکتے ہیں۔"),
];

const TWO_WORDS: &[Pair] = &[
    ("Delivery takes a week and installation takes a week.", "Delivery takes a day and installation takes a week."),
    ("Delivery takes a week and installation takes a day.", "Delivery takes a day and installation takes a week."),
    ("We pay next week and deliver next week.", "We pay this week and deliver next week."),
    ("We pay the day after tomorrow and deliver the day after tomorrow.", "We pay tomorrow and deliver the day after tomorrow."),
    ("Delivery is one dollar and installation one dollar.", "Delivery is one riyal and installation one dollar."),
    ("Less than 500 now and more than 300 later.", "More than 500 now and more than 300 later."),
    ("Less than 500 now and more than 300 later.", "More than 500 now and less than 300 later."),
    ("The shop is closed and the warehouse is closed.", "The shop is open and the warehouse is closed."),
    ("The shop is closed and the warehouse is open.", "The shop is open and the warehouse is closed."),
    ("The shop is on the third floor and the office on the third floor.", "The shop is on the second floor and the office on the third floor."),
    ("Pay 10 now and 10 later, of 20 in all.", "Pay 20 now and 10 later, of 20 in all."),
    ("On Sunday and on Monday, then again on Monday.", "On Sunday and on Monday, then again on Sunday."),
    ("The commission is one riyal.", "The commission is one percent."),
    ("The commission is 5 riyals.", "The commission is 5 percent."),
    ("It is a few hundred riyals.", "It is a few thousand riyals."),
    ("We pay next week.", "We pay the week after next."),
    ("The cable is safe.", "The cable is unsafe."),
    ("They are willing to pay.", "They are unwilling to pay."),
    ("He has a permit.", "He lacks a permit."),
    ("The cable is not safe.", "The cable is unsafe."),
    ("ندفع الأسبوع الجاي ونوصل الأسبوع الجاي.", "ندفع هالأسبوع ونوصل الأسبوع الجاي."),
    ("التوصيل ياخذ أسبوع والتركيب أسبوع.", "التوصيل ياخذ يوم والتركيب أسبوع."),
    ("العمولة ريال واحد.", "العمولة واحد بالمية."),
    ("كم مية ريال.", "كم ألف ريال."),
    ("ہم اگلے ہفتے ادائیگی کریں گے اور اگلے ہفتے ڈیلیوری۔", "ہم اس ہفتے ادائیگی کریں گے اور اگلے ہفتے ڈیلیوری۔"),
    ("ڈیلیوری میں ایک ہفتہ اور تنصیب میں ایک ہفتہ لگے گا۔", "ڈیلیوری میں ایک دن اور تنصیب میں ایک ہفتہ لگے گا۔"),
    ("کمیشن ایک ریال ہے۔", "کمیشن ایک فیصد ہے۔"),
    ("چند سو ریال۔", "چند ہزار ریال۔"),
    ("وہ خوش ہے۔", "وہ ناخوش ہے۔"),
];

const NO_SOUND: &[Pair] = &[
    ("Khalid Bin Walid will come.", "Khalid Bin Walid is coming."),
    ("Khalid Walid will come.", "Khalid bin Walid will come."),
    ("Bin Walid pays Omar.", "Omar pays Bin Walid."),
    ("Omar pays Иван today.", "Иван pays Omar today."),
    ("We met Иван today.", "We met Пётр today."),
    ("We met Иван today.", "Today we met Иван."),
];

const IN_NO_LIST: &[Pair] = &[
    ("Zarqum will sign the contract.", "Farquh will sign the contract."),
    ("Zarqum will sign the contract.", "He will sign the contract."),
    ("Yes. Zarqum agreed.", "Yes. Farquh agreed."),
    // short ones, and such with only other vowels
    ("Tim will sign the contract.", "Tom will sign the contract."),
    ("I moved with Tim.", "I moved with Tom."),
    ("He will pay.", "Joe will pay."),
    ("Maya will pay.", "Maha will pay."),
    ("Carrefour will pay.", "Lulu will pay."),
    ("Neha will come.", "Noha will come."),
    ("روب بيدفع.", "بوب بيدفع."),
    ("هو بيدفع.", "جو بيدفع."),
    ("تيم بيدفع.", "توم بيدفع."),
    ("سامر بيدفع.", "سمير بيدفع."),
    ("راشد بيدفع.", "رشاد بيدفع."),
    ("هادي بيدفع.", "هدى بيدفع."),
    ("Hana will pay.", "Hanan will pay."),
    ("We spoke with Riyadh today.", "We spoke with Riyad today."),
    ("Yousef will pay.", "Yusuf will pay."),
    ("Mohammed will pay.", "Muhammad will pay."),
    ("Brannock will pay.", "Brandon will pay."),
    ("Alnoor will pay.", "Almanar will pay."),
    ("Alnoor will pay.", "Al Noor will pay."),
    ("برانوك بيدفع.", "هو بيدفع."),
    ("برینوک ادا کرے گا۔", "وہ ادا کرے گا۔"),
    ("زرقوم معاہدے پر دستخط کریں گے۔", "برانوک معاہدے پر دستخط کریں گے۔"),
    ("ہم نے کل زرقوم سے بات کی۔", "ہم نے کل اس سے بات کی۔"),
    ("زرقوم بيوقع العقد.", "برانوك بيوقع العقد."),
    ("Delivery is fine.", "Handover is good."),
];

const LIKE_A_WORD: &[Pair] = &[
    ("صرف گلزین، دوسروں کے بغیر۔", "صرف گلدین، دوسروں کے بغیر۔"),
    ("گلزین ادا کرے گا۔", "گلدین ادا کرے گا۔"),
];

const SAME: &[Pair] = &[
    ("You pay 60% now and 40% after delivery.", "You pay sixty percent now, and forty percent after delivery."),
    ("Hamza is late, we'll start at 3.", "Hamza's late, so we start at 3 o'clock."),
    ("We won't start unless you pay.", "We only start if you pay."),
    ("Don't worry, everything is ready.", "Relax, everything is ready."),
    ("Talk to Yousef about the contract.", "Please speak with Yusuf about the contract."),
    ("Yes, I have the receipt.", "Yes, I've got the receipt."),
    ("I can't promise that until I've asked the manager.", "I can't promise that without asking the manager."),
    // the words that turn something round, in two ways of saying the same
    ("Delivery takes one day.", "Delivery takes a day."),
    ("We pay before Sunday.", "We pay by Sunday."),
    ("It is more than 500 riyals.", "It is over 500 riyals."),
    ("We'll meet next week.", "We meet in the coming week."),
    ("Send the contract by Thursday.", "Send the contract before Thursday."),
    ("We're open from Monday to Friday.", "We're open Monday till Friday."),
    ("Until 9 at night.", "Till 9 pm."),
    ("At most 5,000 riyals.", "Not more than 5,000 riyals."),
    ("VAT is not included.", "VAT is excluded."),
    ("We can't take 200 until the classes are built.", "We can't take two hundred, not until the classrooms are built."),
    ("The shop is not open.", "The shop is closed."),
    ("Twelve percent max.", "Twelve percent at the most."),
    ("It takes at most ten days.", "It doesn't take more than ten days."),
    ("I don't have authority over 1,700.", "I'm not authorised to go above 1,700."),
];

const INTO_ARABIC_AND_URDU: &[Pair] = &[
    ("ٹم پیسے دے گا۔", "ٹوم پیسے دے گا۔"),
    ("برندن بيدفع.", "براندن بيدفع."),
    ("عقد تیار ہے۔", "معاہدہ تیار ہے۔"),
    ("موعد اور قیمت ٹھیک ہیں۔", "وقت اور قیمت ٹھیک ہیں۔"),
    ("القيمة والوقت تمام.", "السعر والموعد تمام."),
    ("صرف پرزہ، کام کے بغیر۔", "صرف پارٹ، کام کے بغیر۔"),
    ("لکڑی والے 500 روپے فی کس ہیں۔", "لکڑی والے 500 روپے فی ڈیسک ہیں۔"),
    ("99 دولار لأربعة مستخدمين.", "لـ 4 مستخدمين بـ 99 دولار."),
    ("اتصل بطارق يوم الخميس.", "اتصل على طارق يوم الخميس."),
    ("نبدأ فقط إذا دفعتم.", "ما نبدأ إلا إذا دفعتم."),
    ("زين، أنا بتصل فيك.", "تمام، بتصل عليك."),
    ("القاعة تسع 120 ضيف.", "القاعة تكفي 120 ضيف."),
    ("فکر نہ کریں، فائلیں وہاں ہیں۔", "بے فکر رہیں، فائلیں وہاں موجود ہیں۔"),
    ("ہفتے کو 8 بجے آئیں۔", "ہفتے کے دن آٹھ بجے آ جائیں۔"),
    ("میٹر 48 ریال کا ہے۔", "ایک میٹر اڑتالیس ریال کا ہے۔"),
    ("هل هي مشمولة ولا إضافية؟", "هل هي مشمولة أم إضافية؟"),
    ("التوصيل مجاني.", "التوصيل بدون مقابل."),
    ("طیب، قیمت ٹھیک ہے۔", "اچھا، قیمت ٹھیک ہے۔"),
    ("تمام، أرسلوا الفاتورة.", "زين، طرشوا الفاتورة."),
    ("لن تكلف الصيانة أكثر من 5,000 ريال.", "لن تتجاوز تكلفة الإصلاح 5,000 ريال."),
    ("مرمت پانچ ہزار ریال سے زیادہ نہیں لگے گی۔", "مرمت پر 5,000 ریال سے زیادہ خرچ نہیں آئے گا۔"),
    ("وهو يدفع، وإذا ناقص واحد...", "وهو يدفع، وإذا كان واحد ناقص..."),
    ("گودام کھلا نہیں ہے۔", "گودام نہیں کھلا ہوتا۔"),
    ("اگر دسمبر کی 20 تاریخ سے پہلے پہنچ گئے۔", "اگر 20 دسمبر سے پہلے پہنچ جائیں۔"),
    ("الرحلة الساعة 7:30 يوم 9 سبتمبر.", "الرحلة يوم 9 سبتمبر الساعة 7:30."),
    ("للحين ما اندفع شي.", "ما اندفع شي لين الحين."),
    ("بنحسب له شاي وماء.", "بنحسب له حق الشاي."),
    ("عندي خبر سيئ عن حاويتك.", "عندي خبر مو زين عن الحاوية مالتك."),
    ("گودام جمعہ کو کھلا نہیں ہے۔", "گودام جمعہ کو بند ہے۔"),
    ("ثلاثة أيام بالكثير.", "ما ياخذ أكثر من ثلاثة أيام."),
    ("میں 3 دن سے زیادہ آپ کے لیے تاریخ روک نہیں سکتی۔", "میں آپ کے لیے تاریخ 3 دن سے زیادہ روک کر نہیں رکھ سکتی۔"),
    ("اور ان میں سے کم از کم 15 گوشت نہیں کھاتے۔", "اور ان میں سے کم از کم 15 لوگ گوشت نہیں کھاتے۔"),
    ("نصف المبلغ مقدما والنصف الثاني بعد الاستلام.", "نصف المبلغ مقدما والنصف الآخر بعد الاستلام."),
    ("اور وزن کم از کم 20 کلو ہو۔", "اور وزن 20 کلو سے کم نہ ہو۔"),
    // short names, which looked like any word
    ("علی کل ادا کرے گا۔", "ریم کل ادا کرے گا۔"),
    ("رانا کل ادا کرے گا۔", "سامی کل ادا کرے گا۔"),
    ("بنروح الوكرة.", "بنروح الخور."),
    ("ڈیوڈ ادا کرے گا۔", "ڈینیل ادا کرے گا۔"),
    // a sign that belongs to a number
    ("رقم 1.5 ہے۔", "رقم 15 ہے۔"),
    ("5/6 کو۔", "6/5 کو۔"),
    ("5 6", "56"),
    ("رعایت 10%", "رعایت 10"),
    // only spaces and signs
    ("ٹھیک ہے، کل۔", "ٹھیک ہے کل"),
    ("تمام، بكرة 500.", "تمام. بكرة: 500"),
    ("إن شاء الله، بكرة!", "إنشاء الله بكرة"),
];

const THIRD: &[Pair] = &[
    ("We deliver on 5/6.", "We deliver on 6/5."),
    ("We deliver on 5/6.", "We deliver on 5/7."),
    ("We deliver on 5/6.", "We deliver on 7/8."),
    ("The ratio is 3:4.", "The ratio is 4:3."),
    ("The new price is the same as the old one.", "The new price is double the old one."),
    ("We paid twice.", "We paid."),
    ("The shipment is yet to arrive.", "The shipment has arrived."),
    ("We rarely deliver.", "We deliver."),
    ("We seldom ship on Friday.", "We ship on Friday."),
    // and two ways to say the same
    ("We deliver on 5/6.", "The delivery is on 5/6."),
    ("We start at 7:30.", "We start at half past seven."),
    ("The shipment is yet to arrive.", "The shipment has not arrived."),
    ("We paid twice.", "We have paid twice."),
];

const UNKNOWN: &[Pair] = &[
    ("We have sukkari today.", "We have khalas today."),
    ("We have sukkari today.", "We have dates today."),
    ("We need the blorb today.", "We need the flarp today."),
    ("We have sukkari today.", "Today we've got sukkari."),
    ("We have thirteen boxes.", "We have 13 boxes."),
    ("A 10% discount.", "A ten percent discount."),
    ("The price is $99.", "The price is 99 dollars."),
];

const FOURTH: &[Pair] = &[
    ("We deliver on the 15th floor.", "We deliver on the 5th floor."),
    ("We need one.", "We need two."),
    ("We pay in Q3.", "We pay in Q4."),
    ("It is in Block B12.", "It is in Block B21."),
    ("There is no problem with the permit.", "There is a problem with the permit."),
    ("Of course not.", "Of course."),
    ("We are not at all satisfied.", "We are satisfied."),
    ("Omar met Khalid and Khalid will pay.", "Omar met Khalid and Omar will pay."),
    ("I spoke to Hala.", "I spoke to her."),
    ("Hafiz will pay.", "He will pay."),
    ("The contract is in Arabic.", "The contract is in English."),
    ("We pay within 30 days.", "We pay after 30 days."),
    ("This shipment arrives next Sunday.", "This shipment arrives on Sunday."),
    ("It costs more than 500 riyals.", "It costs only 500 riyals."),
    ("Don't send the invoice, send the contract.", "Send the invoice, don't send the contract."),
    ("It costs 500 riyals.", "It costs 500."),
    ("We take 5%.", "We take 5."),
];

const INSIDE: &[Pair] = &[
    ("The office is now here.", "The office is nowhere."),
    ("Yes, we pay.", "Yes. We pay."),
    ("Is it ready? Yes.", "Is it ready. Yes."),
    ("It is ready?", "It is ready."),
    ("السعر 500؟", "السعر 500."),
    ("قیمت 500 ہے؟", "قیمت 500 ہے۔"),
    ("The price is 1.5.", "The price is 15."),
];

const ALL: [&[Pair]; 15] = [NUMBERS, DAYS, NAMES, NOTS, TURNED, TWO_WORDS, NO_SOUND, IN_NO_LIST, LIKE_A_WORD, SAME, INTO_ARABIC_AND_URDU, THIRD, UNKNOWN, FOURTH, INSIDE];

#[test]
fn a_changed_number_is_seen() {
    all_are_shown(NUMBERS);
}

#[test]
fn a_changed_day_or_time_is_seen() {
    all_are_shown(DAYS);
}

#[test]
fn a_changed_name_is_seen() {
    all_are_shown(NAMES);
}

#[test]
fn a_changed_not_is_seen() {
    all_are_shown(NOTS);
}

#[test]
fn a_word_that_turns_a_number_or_a_day_round_is_seen() {
    all_are_shown(TURNED);
}

/// Two times the same word, and one of them becomes another one. The right word stands in both texts.
#[test]
fn each_of_two_words_counts() {
    all_are_shown(TWO_WORDS);
}

/// Names of which nothing is left when they are read aloud: "bin", and every one in letters of another language.
#[test]
fn a_name_without_a_sound_is_a_name() {
    all_are_shown(NO_SOUND);
}

/// Nobody has these names in a list.
#[test]
fn a_name_in_no_list_is_seen_wherever_it_stands() {
    all_are_shown(IN_NO_LIST);
}

#[test]
fn a_name_that_sounds_like_a_word_is_seen() {
    all_are_shown(LIKE_A_WORD);
}

/// Nobody can tell them from a change for sure: four reviews found new pairs that a comparison took for the same (29 December 2026).
#[test]
fn other_words_for_the_same_are_shown_too() {
    all_are_shown(SAME);
}

#[test]
fn into_arabic_and_urdu_every_other_word_is_shown() {
    all_are_shown(INTO_ARABIC_AND_URDU);
}

/// What the third review found, and what stands beside it.
#[test]
fn double_the_same_seldom_and_digits_with_a_sign_are_seen() {
    all_are_shown(THIRD);
}

#[test]
fn a_word_that_nobody_can_place_is_shown() {
    all_are_shown(UNKNOWN);
}

/// What the fourth review found: words that a list took for harmless.
#[test]
fn a_word_that_stood_in_a_list_is_seen() {
    all_are_shown(FOURTH);
}

/// A space that makes one word of two, a sign inside of the line, and a question mark.
#[test]
fn a_sign_inside_the_line_and_a_question_mark_are_seen() {
    all_are_shown(INSIDE);
}

/// The signs at the end of a line, without a question mark.
fn without_end(text: &str) -> &str {
    text.trim_end_matches(['.', '…', ',', ';', ':', '!', '،', '؛', '۔', ' '])
}

/// Whatever becomes of one word in any of these texts: it is gone, another one stands there, or it changes places with the next one.
#[test]
fn every_word_counts_wherever_it_stands() {
    let mut quiet = Vec::new();
    let mut tried = 0;
    for text in ALL.iter().copied().flatten().flat_map(|(one, two)| [*one, *two]) {
        let words: Vec<&str> = text.split_whitespace().collect();
        for i in (0..words.len()).filter(|i| words[*i].chars().any(char::is_alphanumeric)) {
            let mut gone = words.clone();
            gone.remove(i);
            let mut other = words.clone();
            other[i] = "xyzzy";
            let mut turned = words.clone();
            if words.get(i + 1).is_some_and(|next| without_end(next).to_lowercase() != without_end(words[i]).to_lowercase()) {
                turned.swap(i, i + 1);
            } else {
                turned.clone_from(&other);
            }
            for now in [gone, other, turned].map(|words| words.join(" ")) {
                tried += 1;
                if !changed(text, &now) || !changed(&now, text) {
                    quiet.push(format!("{text} => {now}"));
                }
            }
        }
    }
    assert!(tried > 5_000, "only {tried}");
    assert!(quiet.is_empty(), "{} of {tried}\n{}", quiet.len(), quiet.join("\n"));
}

/// Nothing else is quiet: more spaces, capital letters and the signs at the end. But a question mark that comes or goes is shown.
#[test]
fn only_spaces_capital_letters_and_the_signs_at_the_end_change_quietly() {
    for text in ALL.iter().copied().flatten().flat_map(|(one, two)| [*one, *two]) {
        let bare = without_end(text);
        let wide = format!(" {} ", text.split_whitespace().collect::<Vec<_>>().join("  "));
        let mut same = vec![text.to_string(), text.to_uppercase(), wide];
        if !bare.ends_with(['?', '؟']) {
            same.extend(["", ".", "!", "…", " ۔", "،", "..."].map(|end| format!("{bare}{end}")));
            for asks in ["?", "؟", "?!", " ؟"] {
                let now = format!("{bare}{asks}");
                assert!(changed(text, &now) && changed(&now, text), "{text} => {now}");
            }
        }
        for now in same {
            assert!(!changed(text, &now) && !changed(&now, text), "{text} => {now}");
        }
    }
}

/// Whatever two models write: it ends, and the call goes on. 12,000 pairs out of odd pieces, always the same ones.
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
    for _ in 0..12_000 {
        let mut text = || (0..any(7)).map(|_| format!("{}{}", PIECES[any(PIECES.len())], BETWEEN[any(BETWEEN.len())])).collect::<String>();
        let (before, now) = (text(), text());
        assert_eq!(changed(&before, &now), changed(&now, &before), "{before:?} {now:?}");
        assert!(!changed(&now, &now), "the same text: {now:?}");
    }
}

#[test]
fn a_text_without_words_and_another_language_break_nothing() {
    all_are_shown(&[("", "500"), ("...", "؟"), ("😀 500", "500 😀"), ("'s", "’s"), ("ß's", "a's"), ("Es kostet 500.", "Es kostet 700.")]);
    assert!(!changed("", "") && !changed("", "..."));
}

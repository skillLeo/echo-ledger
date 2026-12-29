//! `translated` and `swapped`: a line against its translation.

mod facts_help;

use facts_help::{at, heard, names};
use madad_record::facts::{InTranslation, finished, swapped, translated};
use madad_record::record::{Fact, Place, Reading, State};
use serde_json::{Value, json};

/// From, to, line, translation, where each fact stands (kind=words), what is marked (kind or "nobody", words), what to keep.
type Rows = &'static [(&'static str, &'static str, &'static str, &'static str, &'static str, &'static str, &'static str)];

/// Good translations: nothing is marked, and every fact that stands there is found.
const RIGHT: Rows = &[
    ("ar", "en", "ننتهي يوم 21 أغسطس سنة 2026.", "We finish on 21 August 2026.", "date=21 August 2026", "", ""),
    ("ur", "ar", "کام 21 اگست 2026ء کو ختم ہے۔", "ينتهي العمل يوم 21 أغسطس 2026م.", "date=يوم 21 أغسطس 2026م", "", ""),
    ("en", "ar", "We pay at least 5,000 riyals.", "ندفع على الأقل 5,000 ريال.", "amount=5,000 ريال", "", ""),
    ("ar", "en", "المبلغ لا يزيد عن 5,000 ريال.", "The amount is at most 5,000 riyals.", "not=- | amount=5,000 riyals", "", ""),
    ("ar", "en", "المبلغ لا يزيد عن 5,000 ريال.", "The amount is not more than 5,000 riyals.", "not=not | amount=5,000 riyals", "", ""),
    // the list has no Arabic letters for it, so nobody knows whether it is there
    ("en", "ar", "Send it to Blue Falcon.", "أرسله إلى الصقر الأزرق.", "name=-", "", ""),
    ("ar", "en", "نسلم قبل يوم الجمعة.", "We deliver before Friday.", "weekday=Friday", "", ""),
    ("en", "ar", "We can't deliver before March.", "لا نستطيع التسليم قبل مارس.", "not=لا", "", ""),
    ("en", "ur", "We don't agree.", "ہم متفق نہیں ہیں۔", "not=نہیں", "", ""),
    ("ar", "en", "نعم موافق.", "Yes, agreed.", "yesno=Yes", "", ""),
    ("ar", "en", "إن شاء الله.", "God willing.", "yesno=God willing", "", ""),
    ("ar", "en", "لا، ما نقدر.", "No, we can't.", "yesno=No | not=can't", "", ""),
    ("ar", "en", "لا، ما نقدر.", "We can't.", "yesno=can't | not=-", "", ""),
    ("ar", "en", "ما في مشكلة.", "No problem.", "yesno=No problem", "", ""),
    ("ar", "en", "طيب، خمسة آلاف.", "Okay, five thousand.", "number=five thousand", "", ""),
    ("ar", "en", "طيب، خمسة آلاف.", "Yes, five thousand.", "number=five thousand", "", ""),
    ("ar", "en", "خالد المنصوري بيدفع.", "Khalid Al Mansoori will pay.", "name=Khalid Al Mansoori", "", ""),
    ("ar", "en", "خالد المنصوري بيدفع.", "Khaled Al-Mansouri will pay.", "name=Khaled Al-Mansouri", "", ""),
    ("ar", "ur", "وليد بيدفع.", "ولید ادائیگی کرے گا۔", "name=ولید", "", ""),
    (
        "ar",
        "en",
        "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر.",
        "On 1 December we agreed 5,000 riyals for the website.",
        "amount=5,000 riyals | date=1 December",
        "",
        "",
    ),
    ("en", "ar", "The delivery is January 15.", "التسليم في 15 يناير.", "date=15 يناير", "", ""),
    ("en", "ar", "From 5 to 10 January.", "من 5 إلى 10 يناير.", "date=5 | date=10 يناير", "", ""),
    ("en", "ar", "Three days and two weeks.", "أسبوعان وثلاثة أيام.", "duration=وثلاثة أيام | duration=أسبوعان", "", ""),
    ("ur", "en", "کل بات ہوئی تھی۔", "We spoke yesterday.", "day=yesterday", "", ""),
    ("ur", "en", "کل ملیں گے۔", "We will meet tomorrow.", "day=tomorrow", "", ""),
    // "In total" is written like "tomorrow", and here nobody can read which one it is.
    ("ur", "en", "آپ کو کل کتنے جوڑے چاہییں؟", "How many sets do you need in total?", "day=total", "", ""),
    ("ur", "en", "آپ کو کل کتنے جوڑے چاہییں؟", "How many sets do you need tomorrow?", "day=tomorrow", "", ""),
    ("ur", "ar", "آپ کو کل کتنے جوڑے چاہییں؟", "كم طقما تحتاجون بالمجموع؟", "day=بالمجموع", "", ""),
    ("en", "ur", "How many sets do you need in total?", "آپ کو کل کتنے جوڑے چاہییں؟", "", "", ""),
    ("en", "ur", "How many sets do you need tomorrow?", "آپ کو کل کتنے جوڑے چاہییں؟", "day=کل", "", ""),
    // پرسوں is two days from today, on the side that the verb tells
    ("ur", "en", "میں پرسوں دوں گا۔", "I will give it the day after tomorrow.", "day=day after tomorrow", "", ""),
    ("ur", "en", "میں پرسوں دوں گا۔", "I will give it in two days.", "day=two days", "", ""),
    ("ur-Latn", "en", "main parson dunga", "I will give it the day after tomorrow.", "day=day after tomorrow", "", ""),
    ("ur-Latn", "en", "main parson dunga", "I will give it in two days.", "day=two days", "", ""),
    ("ur", "en", "پرسوں بات ہوئی تھی۔", "We spoke two days ago.", "day=two days", "", ""),
    ("en", "ar", "We deliver the day after tomorrow.", "نسلم بعد يومين.", "day=يومين", "", ""),
    ("ur", "ar", "میں پرسوں دوں گا۔", "سأعطيه بعد غد.", "day=بعد غد", "", ""),
    ("ur", "en", "ٹھیک ہے، پانچ ہزار۔", "All right, five thousand.", "yesno=All right | number=five thousand", "", ""),
    ("ur", "en", "انشاءاللہ اگلے ہفتے۔", "Hopefully next week.", "yesno=Hopefully | day=next week", "", ""),
    ("ur", "ar", "ہم نہیں کر سکتے۔", "لا نستطيع ذلك.", "not=لا", "", ""),
    ("en", "ar", "Fifty.", "50%.", "number=50%", "", ""),
    ("en", "ur", "SAR 9,000 per month.", "ماہانہ 9,000 سعودی ریال۔", "amount=9,000 سعودی ریال | per=ماہانہ", "", ""),
    ("en", "ar", "We deliver in Q3.", "سنسلم في الربع الثالث.", "event=الربع الثالث", "", ""),
    ("en", "ar", "Let's meet after Maghrib.", "لنلتقِ بعد المغرب.", "prayer=بعد المغرب", "", ""),
    ("en", "fr", "The price is 9,000 riyals.", "Le prix est de neuf mille riyals.", "amount=-", "", ""),
    // a language without lists: what stands there in digits is compared, and words that hold no value are left alone
    ("fr", "en", "Le bureau est ouvert.", "The office is open.", "", "", ""),
    ("fr", "en", "Le prix est de 9000 euros.", "The price is 9,000 euros.", "amount=9,000 euros", "", ""),
    ("en", "ar", "It takes about a week.", "يستغرق حوالي أسبوع.", "duration=-", "", ""),
    ("en", "ar", "I have a question.", "لدي سؤال واحد.", "", "", ""),
    ("en", "ar", "One moment please.", "لحظة من فضلك.", "", "", ""),
    ("en", "ar", "Send it to Five Star Trading.", "أرسله إلى فايف ستار للتجارة.", "name=فايف ستار للتجارة", "", ""),
    ("en", "ar", "Is it done?", "هل انتهى؟", "", "", ""),
    ("en", "ar", "That's right.", "نعم هذا صحيح.", "", "", ""),
    ("en", "ar", "No.", "لا.", "yesno=لا", "", ""),
    ("en", "ur", "Yes.", "جی ہاں۔", "yesno=جی ہاں", "", ""),
    ("en", "ur", "Sure.", "جی ہاں۔", "yesno=جی ہاں", "", ""),
    ("en", "ar", "You're welcome.", "عفوا.", "", "", ""),
    ("en", "ar", "We need it now, not tomorrow.", "نحتاجه الآن وليس غدا.", "not=وليس | day=غدا", "", ""),
    ("en", "ar", "At five I'll show it.", "في الساعة الخامسة سأعرضه.", "number=الساعة الخامسة", "", ""),
    ("ur", "en", "دو بجے دکھاؤں گا۔", "At two I'll show it.", "time=two", "", ""),
    ("ar", "en", "السعر 3,000 ريال في الشهر.", "The price is 3,000 riyals a month.", "amount=3,000 riyals | per=a month", "", ""),
    (
        "ar",
        "en",
        "السعر 3,000 ريال في الشهر القادم.",
        "The price is 3,000 riyals next month.",
        "amount=3,000 riyals | day=next month",
        "",
        "",
    ),
    ("en", "ar", "We need 15,000 for it.", "نحتاج 15,000 ريال لذلك.", "number=15,000 ريال", "", ""),
    ("en", "ar", "On the fifteenth of January.", "في الخامس عشر من يناير.", "date=الخامس عشر من يناير", "", ""),
    ("en", "ar", "4 to 5 thousand riyals a month.", "من 4 إلى 5 آلاف ريال شهريا.", "amount=4 | amount=5 آلاف ريال | per=شهريا", "", ""),
    ("en", "ar", "Send it to Khalid Al Mansoori and Walid.", "أرسله إلى خالد المنصوري ووليد.", "name=خالد المنصوري | name=ووليد", "", ""),
    ("en", "ur", "Walid agreed to 15%.", "ولید نے 15 فیصد مان لیا۔", "name=ولید | percent=15 فیصد", "", ""),
    ("ar", "en", "سارة قالت لا.", "Sara said no.", "name=Sara | not=no", "", ""),
    ("ur", "en", "سارہ نے نہیں کہا۔", "Sara did not say it.", "name=Sara | not=not", "", ""),
    ("en", "ur", "Yes, but only if you pay first.", "ہاں، لیکن صرف اگر آپ پہلے ادائیگی کریں۔", "yesno=ہاں، لیکن", "", ""),
    ("en", "ar", "Inshallah next week.", "إن شاء الله الأسبوع القادم.", "yesno=إن شاء الله | day=الأسبوع القادم", "", ""),
    ("en", "ar", "We'll see.", "سنرى.", "yesno=سنرى", "", ""),
    ("en", "ar", "No problem, send it.", "لا مشكلة، أرسله.", "yesno=لا مشكلة", "", ""),
    ("ar", "en", "لا، هذا كثير.", "No, that is too much.", "yesno=No", "", ""),
    ("ar", "ur", "لا نقبل بهذا السعر.", "ہم یہ قیمت قبول نہیں کرتے۔", "not=نہیں", "", ""),
    ("en", "ar", "Friday or Monday.", "الجمعة أو الاثنين.", "weekday=الجمعة | weekday=الاثنين", "", ""),
    ("en", "ar", "9,000 riyals.", "9,000 ريال سعودي.", "amount=9,000 ريال سعودي", "", ""),
    ("ur", "en", "تیس فیصد ابھی اور ستر فیصد بعد میں۔", "30% now and 70% later.", "percent=30% | percent=70%", "", ""),
    ("en", "ar", "About 5,000 riyals.", "حوالي 5,000 ريال.", "amount=5,000 ريال", "", ""),
    ("ur-Latn", "en", "hum nahi kar sakte", "We can't do it.", "not=can't", "", ""),
    ("ur-Latn", "ar", "haan ji, paanch hazar", "نعم، خمسة آلاف.", "yesno=نعم | number=خمسة آلاف", "", ""),
    ("ar", "en", "اليوم أو بكرة.", "Today or tomorrow.", "day=Today | day=tomorrow", "", ""),
    ("ar", "en", "بعد العيد.", "After Eid.", "event=After Eid", "", ""),
    (
        "ar",
        "en",
        "نتقابل بعد المغرب.",
        "Let's meet after 6:10 pm in Riyadh, 3:10 pm in London.",
        "prayer=6:10 pm in Riyadh, 3:10 pm",
        "",
        "",
    ),
    ("en", "en-GB", "The price is 9,000 riyals.", "The price is 9,000 riyals.", "amount=9,000 riyals", "", ""),
    ("en", "ar", "The price is 9,000 riyals.", "", "amount=-", "", "9,000 riyals"),
    ("en", "ar", "No, not five, fifty.", "لا، ليس خمسة، خمسون.", "yesno=لا | not=ليس | number=خمسة | number=خمسون", "", ""),
    ("en", "ar", "My number is 0551234567.", "رقمي 0551234567.", "code=0551234567", "", ""),
    ("en", "ar", "Good morning Khalid. How are you?", "صباح الخير يا خالد. كيف حالك؟", "", "", ""),
    ("ar", "en", "بخير ولله الحمد. خلّنا نراجع المشروع.", "I’m well, thank God. Let’s go over the project.", "", "", ""),
    ("en", "ar", "Okay.", "تمام.", "yesno=تمام", "", ""),
    ("ar", "en", "التصميم جاهز. هذه الصفحة الأولى.", "The design is ready. This is the first page.", "", "", ""),
    ("en", "ar", "It looks very good. My team likes it.", "يبدو رائعًا. وقد أعجب فريقي.", "", "", ""),
    ("ar", "en", "سنضيف الصور الجديدة هذا الأسبوع.", "We will add the new photos this week.", "", "", ""),
    ("en", "ar", "Perfect. Then let’s talk about the money.", "ممتاز. لنتحدث إذن عن المبلغ.", "", "", ""),
    (
        "en",
        "ar",
        "So it’s four thousand for everything, the website and the app, right?",
        "إذن 4,000 ريال لكل شيء، الموقع والتطبيق، صحيح؟",
        "number=4,000 ريال",
        "",
        "",
    ),
    (
        "ar",
        "en",
        "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر. التطبيق له سعر منفصل.",
        "On 1 December we agreed 5,000 riyals for the website. The app has its own price.",
        "amount=5,000 riyals | date=1 December",
        "",
        "",
    ),
    (
        "en",
        "ar",
        "Ah yes, you’re right. Five thousand. I can pay fifteen percent first.",
        "نعم، معك حق. 5,000. أستطيع دفع 15% أولًا.",
        "yesno=نعم | number=5,000 | percent=15%",
        "",
        "",
    ),
    (
        "ar",
        "en",
        "للتأكد فقط: خمسة عشر أم خمسون؟",
        "Just to be sure: fifteen, one-five, or fifty, five-zero?",
        "number=fifteen | number=fifty",
        "",
        "",
    ),
    (
        "en",
        "ar",
        "Fifty. Five-zero. Can it be live on Friday the fifteenth?",
        "خمسون، 50%. هل يمكن إطلاقه يوم الجمعة 15 يناير؟",
        "number=50% | weekday=الجمعة | date=15 يناير",
        "",
        "",
    ),
    (
        "ar",
        "en",
        "الخميس 14 يناير أنسب لنا. ونتكلم اليوم مرة ثانية بعد المغرب.",
        "Thursday 14 January is better for us. Let’s talk again today after 5:20 PM in Riyadh, 2:20 PM in London.",
        "weekday=Thursday | date=14 January | day=today | prayer=5:20 PM in Riyadh, 2:20 PM",
        "",
        "",
    ),
    (
        "en",
        "ar",
        "Sounds good. One question: do I pay Saudi VAT on this?",
        "ممتاز. سؤال واحد: هل أدفع ضريبة القيمة المضافة السعودية؟",
        "yesno=ممتاز",
        "",
        "",
    ),
    (
        "ar",
        "en",
        "الضريبة في السعودية 15%، وقد تكون 0% لعميل خارج الخليج. سأؤكد لك كتابيًا.",
        "In Saudi Arabia VAT is 15%. For a customer outside the Gulf it can be 0%. I will confirm in writing.",
        "percent=15% | percent=0%",
        "",
        "",
    ),
    ("en", "ar", "Great. So I’ll send thirty percent today.", "رائع. إذن سأرسل 30% اليوم.", "percent=30% | day=اليوم", "", ""),
    (
        "ar",
        "en",
        "قلت قبل قليل إن الدفعة الأولى 50%. هل نبقيها 50%؟",
        "Earlier in this call you said fifty percent first. Shall we keep fifty?",
        "percent=fifty percent | percent=fifty",
        "",
        "",
    ),
    ("en", "ar", "Sorry, yes. Fifty.", "عفوًا، نعم. 50%.", "yesno=نعم | number=50%", "", ""),
    (
        "ar",
        "en",
        "خلّني أراجع الاتفاق: الموقع 5,000 ريال، 50% مقدمًا، والإطلاق الخميس 14 يناير. والتطبيق منفصل. صحيح؟",
        "Let me read it back: website 5,000 riyals, 50% first, live on Thursday 14 January. The app is separate. Is that right?",
        "amount=5,000 riyals | percent=50% | weekday=Thursday | date=14 January",
        "",
        "",
    ),
    ("en", "ar", "Yes, that’s right.", "نعم، هذا صحيح.", "yesno=نعم", "", ""),
    ("ar", "en", "شكرًا يا جيمس. سأرسل لك هذا على واتساب.", "Thank you, James. I will send this to you on WhatsApp.", "", "", ""),
    (
        "en",
        "ar",
        "Great. At five I’ll show it to my partner here.",
        "رائع. في الساعة الخامسة سأعرضه على شريكي هنا.",
        "number=الساعة الخامسة",
        "",
        "",
    ),
    ("ar", "ur", "صباح الخير يا خالد. كيف حالك؟", "صبح بخیر خالد۔ آپ کیسے ہیں؟", "", "", ""),
    ("ur", "ar", "الحمدللہ ٹھیک ہوں۔ چلیں پروجیکٹ دیکھ لیتے ہیں۔", "بخير ولله الحمد. خلّنا نراجع المشروع.", "", "", ""),
    ("ar", "ur", "تمام.", "ٹھیک ہے۔", "yesno=ٹھیک ہے", "", ""),
    ("ur", "ar", "ڈیزائن تیار ہے۔ یہ پہلا صفحہ ہے۔", "التصميم جاهز. هذه الصفحة الأولى.", "", "", ""),
    ("ar", "ur", "يبدو رائعًا. وقد أعجب فريقي.", "بہت اچھا لگ رہا ہے۔ میری ٹیم کو بھی پسند آیا۔", "", "", ""),
    ("ur", "ar", "ہم نئی تصویریں اسی ہفتے لگا دیں گے۔", "سنضيف الصور الجديدة هذا الأسبوع.", "", "", ""),
    ("ar", "ur", "ممتاز. لنتحدث إذن عن المبلغ.", "بہترین۔ تو اب پیسوں کی بات کر لیتے ہیں۔", "", "", ""),
    (
        "ar",
        "ur",
        "إذن 4,000 ريال لكل شيء، الموقع والتطبيق، صحيح؟",
        "تو سب کچھ 4,000 ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟",
        "amount=4,000 ریال",
        "",
        "",
    ),
    (
        "ur",
        "ar",
        "یکم دسمبر کو ویب سائٹ کے 5,000 ریال طے ہوئے تھے۔ ایپ کی قیمت الگ ہے۔",
        "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر. التطبيق له سعر منفصل.",
        "date=1 ديسمبر | amount=5,000 ريال",
        "",
        "",
    ),
    (
        "ar",
        "ur",
        "نعم، معك حق. 5,000. أستطيع دفع 15% أولًا.",
        "جی ہاں، آپ ٹھیک کہہ رہے ہیں۔ 5,000۔ میں پہلے 15% دے سکتا ہوں۔",
        "yesno=جی ہاں | number=5,000 | percent=15%",
        "",
        "",
    ),
    ("ur", "ar", "صرف تصدیق کے لیے: پندرہ یا پچاس؟", "للتأكد فقط: خمسة عشر أم خمسون؟", "number=خمسة عشر | number=خمسون", "", ""),
    (
        "ar",
        "ur",
        "خمسون، 50%. هل يمكن إطلاقه يوم الجمعة 15 يناير؟",
        "پچاس، 50%۔ کیا یہ جمعہ 15 جنوری کو لائیو ہو سکتی ہے؟",
        "percent=50% | weekday=جمعہ | date=15 جنوری",
        "",
        "",
    ),
    (
        "ur",
        "ar",
        "ہمارے لیے جمعرات 14 جنوری بہتر ہے۔ آج مغرب کے بعد دوبارہ بات کرتے ہیں۔",
        "الخميس 14 يناير أنسب لنا. ونتكلم اليوم مرة ثانية بعد 5:20 م بتوقيت الرياض، 2:20 م بتوقيت لندن.",
        "weekday=الخميس | date=14 يناير | day=اليوم | prayer=5:20 م بتوقيت الرياض، 2:20 م",
        "",
        "",
    ),
    (
        "ar",
        "ur",
        "ممتاز. سؤال واحد: هل أدفع ضريبة القيمة المضافة السعودية؟",
        "بہت اچھا۔ ایک سوال: کیا مجھے سعودی VAT دینا ہوگا؟",
        "",
        "",
        "",
    ),
    (
        "ur",
        "ar",
        "سعودی عرب میں VAT 15% ہے۔ خلیج سے باہر کے گاہک کے لیے 0% ہو سکتا ہے۔ میں لکھ کر تصدیق کر دوں گا۔",
        "الضريبة في السعودية 15%، وقد تكون 0% لعميل خارج الخليج. سأؤكد لك كتابيًا.",
        "percent=15% | percent=0%",
        "",
        "",
    ),
    ("ar", "ur", "رائع. إذن سأرسل 30% اليوم.", "زبردست۔ تو میں آج 30% بھیج دیتا ہوں۔", "percent=30% | day=آج", "", ""),
    (
        "ur",
        "ar",
        "آپ نے اسی کال میں پہلے 50% کہا تھا۔ کیا 50% ہی رکھیں؟",
        "قلت قبل قليل إن الدفعة الأولى 50%. هل نبقيها 50%؟",
        "percent=50% | percent=50%",
        "",
        "",
    ),
    ("ar", "ur", "عفوًا، نعم. 50%.", "معاف کیجیے، جی ہاں۔ 50%۔", "yesno=جی ہاں | percent=50%", "", ""),
    (
        "ur",
        "ar",
        "میں دہرا دوں: ویب سائٹ 5,000 ریال، 50% پہلے، جمعرات 14 جنوری کو لائیو۔ ایپ الگ ہے۔ ٹھیک ہے؟",
        "خلّني أراجع الاتفاق: الموقع 5,000 ريال، 50% مقدمًا، والإطلاق الخميس 14 يناير. والتطبيق منفصل. صحيح؟",
        "amount=5,000 ريال | percent=50% | weekday=الخميس | date=14 يناير",
        "",
        "",
    ),
    ("ar", "ur", "نعم، هذا صحيح.", "جی ہاں، بالکل ٹھیک ہے۔", "yesno=جی ہاں", "", ""),
    ("ur", "ar", "شکریہ جیمز۔ میں یہ آپ کو واٹس ایپ پر بھیج دوں گا۔", "شكرًا يا جيمس. سأرسل لك هذا على واتساب.", "", "", ""),
    (
        "ar",
        "ur",
        "رائع. في الساعة السابعة سأعرضه على شريكي هنا.",
        "زبردست۔ سات بجے میں اسے یہاں اپنے ساتھی کو دکھاؤں گا۔",
        "time=سات بجے",
        "",
        "",
    ),
    ("ur", "en", "صبح بخیر خالد۔ آپ کیسے ہیں؟", "Good morning Khalid. How are you?", "", "", ""),
    ("en", "ur", "I’m well, thank God. Let’s go over the project.", "الحمدللہ ٹھیک ہوں۔ چلیں پروجیکٹ دیکھ لیتے ہیں۔", "", "", ""),
    ("ur", "en", "ٹھیک ہے۔", "Okay.", "yesno=Okay", "", ""),
    ("en", "ur", "The design is ready. This is the first page.", "ڈیزائن تیار ہے۔ یہ پہلا صفحہ ہے۔", "", "", ""),
    ("ur", "en", "بہت اچھا لگ رہا ہے۔ میری ٹیم کو بھی پسند آیا۔", "It looks very good. My team likes it.", "", "", ""),
    ("en", "ur", "We will add the new photos this week.", "ہم نئی تصویریں اسی ہفتے لگا دیں گے۔", "", "", ""),
    ("ur", "en", "بہترین۔ تو اب پیسوں کی بات کر لیتے ہیں۔", "Perfect. Then let’s talk about the money.", "", "", ""),
    (
        "ur",
        "en",
        "تو سب کچھ 4,000 ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟",
        "So it’s four thousand for everything, the website and the app, right?",
        "amount=four thousand",
        "",
        "",
    ),
    (
        "en",
        "ur",
        "On 1 December we agreed 5,000 riyals for the website. The app has its own price.",
        "یکم دسمبر کو ویب سائٹ کے 5,000 ریال طے ہوئے تھے۔ ایپ کی قیمت الگ ہے۔",
        "date=یکم دسمبر | amount=5,000 ریال",
        "",
        "",
    ),
    (
        "ur",
        "en",
        "جی ہاں، آپ ٹھیک کہہ رہے ہیں۔ 5,000۔ میں پہلے 15% دے سکتا ہوں۔",
        "Ah yes, you’re right. Five thousand. I can pay fifteen percent first.",
        "yesno=yes | number=Five thousand | percent=fifteen percent",
        "",
        "",
    ),
    (
        "en",
        "ur",
        "Just to be sure: fifteen, one-five, or fifty, five-zero?",
        "صرف تصدیق کے لیے: پندرہ یا پچاس؟",
        "number=پندرہ | number=پچاس",
        "",
        "",
    ),
    (
        "ur",
        "en",
        "پچاس، 50%۔ کیا یہ جمعہ 15 جنوری کو لائیو ہو سکتی ہے؟",
        "Fifty. Five-zero. Can it be live on Friday the fifteenth?",
        "percent=Fifty | weekday=Friday | date=fifteenth",
        "",
        "",
    ),
    (
        "en",
        "ur",
        "Thursday 14 January is better for us. Let’s talk again today after Maghrib.",
        "ہمارے لیے جمعرات 14 جنوری بہتر ہے۔ آج ریاض میں 5:20 PM کے بعد، لندن میں 2:20 PM کے بعد دوبارہ بات کرتے ہیں۔",
        "weekday=جمعرات | date=14 جنوری | day=آج | prayer=5:20 PM کے بعد، لندن میں 2:20 PM",
        "",
        "",
    ),
    ("ur", "en", "بہت اچھا۔ ایک سوال: کیا مجھے سعودی VAT دینا ہوگا؟", "Sounds good. One question: do I pay Saudi VAT on this?", "", "", ""),
    (
        "en",
        "ur",
        "In Saudi Arabia VAT is 15%. For a customer outside the Gulf it can be 0%. I will confirm in writing.",
        "سعودی عرب میں VAT 15% ہے۔ خلیج سے باہر کے گاہک کے لیے 0% ہو سکتا ہے۔ میں لکھ کر تصدیق کر دوں گا۔",
        "percent=15% | percent=0%",
        "",
        "",
    ),
    (
        "ur",
        "en",
        "زبردست۔ تو میں آج 30% بھیج دیتا ہوں۔",
        "Great. So I’ll send thirty percent today.",
        "day=today | percent=thirty percent",
        "",
        "",
    ),
    (
        "en",
        "ur",
        "Earlier in this call you said fifty percent first. Shall we keep fifty?",
        "آپ نے اسی کال میں پہلے 50% کہا تھا۔ کیا 50% ہی رکھیں؟",
        "percent=50% | number=50%",
        "",
        "",
    ),
    ("ur", "en", "معاف کیجیے، جی ہاں۔ 50%۔", "Sorry, yes. Fifty.", "yesno=yes | percent=Fifty", "", ""),
    (
        "en",
        "ur",
        "Let me read it back: website 5,000 riyals, 50% first, live on Thursday 14 January. The app is separate. Is that right?",
        "میں دہرا دوں: ویب سائٹ 5,000 ریال، 50% پہلے، جمعرات 14 جنوری کو لائیو۔ ایپ الگ ہے۔ ٹھیک ہے؟",
        "amount=5,000 ریال | percent=50% | weekday=جمعرات | date=14 جنوری",
        "",
        "",
    ),
    ("ur", "en", "جی ہاں، بالکل ٹھیک ہے۔", "Yes, that’s right.", "yesno=Yes", "", ""),
    ("en", "ur", "Thank you, James. I will send this to you on WhatsApp.", "شکریہ جیمز۔ میں یہ آپ کو واٹس ایپ پر بھیج دوں گا۔", "", "", ""),
    (
        "ur",
        "en",
        "زبردست۔ دو بجے میں اسے یہاں اپنے ساتھی کو دکھاؤں گا۔",
        "Great. At two I’ll show it to my partner here.",
        "time=two",
        "",
        "",
    ),
    ("ur", "ar", "قیمت سات ہزار روپے ہے۔", "السعر سبعة آلاف روبية.", "amount=سبعة آلاف روبية", "", ""),
];

/// Something was changed, left out or made up.
const WRONG: Rows = &[
    // The year is lost, or nobody said one.
    ("ar", "en", "ننتهي يوم 21 أغسطس سنة 2026.", "We finish on 21 August.", "date=21 August", "date 21 August", "يوم 21 أغسطس سنة 2026"),
    ("en", "ur", "We finish on 21 August 2026.", "کام 21 اگست کو ختم ہے۔", "date=21 اگست", "date 21 اگست", "21 August 2026"),
    ("ar", "en", "ننتهي يوم 21 أغسطس.", "We finish on 21 August 2026.", "date=21 August 2026", "date 21 August 2026", "يوم 21 أغسطس"),
    ("ar", "en", "ما نقدر نسلم يوم الخميس.", "We cannot deliver on Tuesday.", "not=cannot | weekday=Tuesday", "weekday Tuesday", "الخميس"),
    ("ar", "en", "نقدر نسلم يوم الخميس.", "Yes, we can deliver on Thursday.", "weekday=Thursday", "nobody Yes", ""),
    ("ar", "en", "نعم موافق.", "We will see.", "yesno=We will see", "yesno We will see", "نعم"),
    ("ar", "en", "إن شاء الله.", "Yes.", "yesno=Yes", "yesno Yes", "إن شاء الله"),
    ("ar", "en", "خالد المنصوري بيدفع.", "He will pay.", "name=-", "name He", "خالد المنصوري"),
    ("ar", "en", "خالد المنصوري بيدفع.", "Walid will pay.", "name=Walid", "name Walid", "خالد المنصوري"),
    (
        "ar",
        "en",
        "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر.",
        "On 5 December we agreed 1,000 riyals for the website.",
        "amount=1,000 riyals | date=5 December",
        "date 5 December | amount 1,000 riyals",
        "5,000 ريال | 1 ديسمبر",
    ),
    ("ur", "en", "کل بات ہوئی تھی۔", "We will speak tomorrow.", "day=tomorrow", "day tomorrow", "کل"),
    ("ur", "en", "کل ملیں گے۔", "We met yesterday.", "day=yesterday", "day yesterday", "کل"),
    ("ur", "en", "آپ کو کل کتنے جوڑے چاہییں؟", "How many sets do you need yesterday?", "day=yesterday", "day yesterday", "کل"),
    ("ur", "en", "کل ملیں گے، دس لوگ۔", "We meet, ten people in total.", "day=- | number=ten", "day We", "کل"),
    ("en", "ur", "How many sets do you need?", "آپ کو کل کتنے جوڑے چاہییں؟", "", "nobody کل", ""),
    ("en", "ar", "I need 15 pages.", "أحتاج 15%.", "number=15%", "number 15%", "15"),
    ("en", "ur", "SAR 9,000 per month.", "9,000 روپے ماہانہ۔", "amount=9,000 روپے | per=ماہانہ", "amount 9,000 روپے", "SAR 9,000"),
    ("en", "ur", "9,000 riyals per month.", "9,000 ریال۔", "amount=9,000 ریال | per=-", "per ریال", "per month"),
    ("ar", "en", "نتقابل بين المغرب والعشاء.", "Let's meet between 6:15 and 7:45.", "", "nobody 6:15 | nobody 7:45", ""),
    ("ar", "en", "نتقابل بعد المغرب.", "Let's meet after 6:15.", "prayer=-", "prayer meet | nobody 6:15", "بعد المغرب"),
    // Nobody can read the line, so nobody can say whether these are right: each has its mark, and never the whole text.
    ("fr", "en", "Le prix est de neuf mille euros.", "The price is 7,000 euros.", "", "nobody 7,000 euros", ""),
    ("hi", "en", "पंद्रह प्रतिशत से ज़्यादा नहीं.", "We can give more than 50 percent.", "", "nobody 50 percent", ""),
    ("fr", "en", "Nous n'avons pas encore commencé.", "We haven't started yet.", "", "nobody haven't", ""),
    ("fr", "en", "Nous payons vendredi.", "We pay on Friday.", "", "nobody Friday", ""),
    ("fr", "ar", "Nous payons neuf mille euros.", "ندفع 7,000 يورو.", "", "nobody 7,000 يورو", ""),
    ("fr", "en", "Le prix est bas.", "Yes, the price is 5% lower.", "", "nobody Yes | nobody 5%", ""),
    ("en", "fr", "The price is 15% less.", "Le prix est de 50% moins.", "percent=50%", "percent 50%", "15%"),
    ("en", "ar", "Send it to Five Star Trading.", "أرسله إليهم.", "name=-", "name إليهم", "Five Star Trading"),
    ("en", "ar", "No.", "نعم.", "yesno=نعم", "yesno نعم", "No"),
    ("en", "ar", "At five I'll show it.", "في الساعة السادسة سأعرضه.", "number=الساعة السادسة", "number الساعة السادسة", "five"),
    ("ur", "en", "دو بجے دکھاؤں گا۔", "At one I'll show it.", "time=-", "time At", "دو بجے"),
    (
        "en",
        "ar",
        "12 people for three days.",
        "3 أشخاص لمدة 12 يوما.",
        "number=3 | duration=12 يوما",
        "number 3 | duration 12 يوما",
        "12 | three days",
    ),
    (
        "en",
        "ar",
        "On the fifteenth of January.",
        "في الخامس من يناير.",
        "date=الخامس من يناير",
        "date الخامس من يناير",
        "fifteenth of January",
    ),
    ("ur", "en", "ہم تین سے پانچ بجے تک یہاں ہیں", "We are here from 3 to 6", "time=3 | time=6", "time 6", "پانچ بجے"),
    ("en", "ar", "Send it to Khalid Al Mansoori and Walid.", "أرسله إلى وليد.", "name=- | name=وليد", "name إلى", "Khalid Al Mansoori"),
    (
        "en",
        "ur",
        "Walid agreed to 15%.",
        "خالد المنصوری نے 15 فیصد مان لیا۔",
        "name=خالد المنصوری | percent=15 فیصد",
        "name خالد المنصوری",
        "Walid",
    ),
    ("en", "ur", "Yes, but only if you pay first.", "ہاں، آپ پہلے ادائیگی کریں۔", "yesno=ہاں", "yesno ہاں", "Yes, but"),
    ("en", "ar", "Inshallah next week.", "نعم، الأسبوع القادم.", "yesno=نعم | day=الأسبوع القادم", "yesno نعم", "Inshallah"),
    ("en", "ar", "Let me think about it.", "نعم، موافق.", "", "nobody نعم", ""),
    ("en", "ar", "No problem, send it.", "لا، لا ترسله.", "yesno=لا", "yesno لا", "No problem"),
    ("ar", "en", "لا، هذا كثير.", "That is too much.", "yesno=-", "yesno That", "لا"),
    ("en", "ur", "We will send it on Friday.", "ہم اسے جمعرات کو بھیجیں گے۔", "weekday=جمعرات", "weekday جمعرات", "Friday"),
    ("en", "ur", "We will send it on Friday.", "ہم اسے بھیج دیں گے۔", "weekday=-", "weekday گے", "Friday"),
    ("en", "ur", "We will send it.", "ہم اسے جمعہ کو بھیجیں گے۔", "", "nobody جمعہ", ""),
    (
        "en",
        "ar",
        "Monday, not Friday.",
        "الجمعة وليس الاثنين.",
        "weekday=الاثنين | not=وليس | weekday=الجمعة",
        "weekday الجمعة | weekday الاثنين",
        "Monday | Friday",
    ),
    ("en", "ar", "9,000 dollars.", "9,000 ريال.", "amount=9,000 ريال", "amount 9,000 ريال", "9,000 dollars"),
    (
        "en",
        "ar",
        "It is 30% now and 70% later.",
        "70% الآن و30% لاحقا.",
        "percent=و30% | percent=70%",
        "percent 70% | percent و30%",
        "30% | 70%",
    ),
    (
        "en",
        "ur",
        "It is 30% now and 70% later.",
        "70 فیصد ابھی اور 30 فیصد بعد میں۔",
        "percent=30 فیصد | percent=70 فیصد",
        "percent 70 فیصد | percent 30 فیصد",
        "30% | 70%",
    ),
    (
        "ur",
        "ar",
        "تیس فیصد ابھی اور ستر فیصد بعد میں۔",
        "سبعون بالمئة الآن وثلاثون بالمئة لاحقا.",
        "percent=وثلاثون بالمئة | percent=سبعون بالمئة",
        "percent سبعون بالمئة | percent وثلاثون بالمئة",
        "تیس فیصد | ستر فیصد",
    ),
    ("ur-Latn", "ar", "haan ji, paanch hazar", "لا، خمسة آلاف.", "yesno=لا | number=خمسة آلاف", "yesno لا", "haan ji"),
    ("ar", "en", "متى التسليم؟", "Yes, when is delivery?", "", "nobody Yes", ""),
    ("ar", "en", "بعد العيد.", "After Ramadan.", "event=After Ramadan", "event After Ramadan", "بعد العيد"),
    ("en", "ar", "The price is 9,000 riyals.", "...", "amount=-", "amount ...", "9,000 riyals"),
    (
        "en",
        "ar",
        "No, not five, fifty.",
        "لا، ليس خمسون، خمسة.",
        "yesno=لا | not=ليس | number=خمسة | number=خمسون",
        "number خمسون | number خمسة",
        "five | fifty",
    ),
    ("ar", "en", "ثلاثة آلاف ريال شهريا.", "3,000 riyals.", "amount=3,000 riyals | per=-", "per riyals", "شهريا"),
    ("ar", "en", "ثلاثة آلاف ريال.", "3,000 riyals a month.", "amount=3,000 riyals", "nobody a month", ""),
    ("en", "ar", "My number is 0551234567.", "رقمي 0551234568.", "code=0551234568", "code 0551234568", "0551234567"),
    ("ar", "ur", "السعر 9,000 ريال.", "قیمت 7,000 ریال ہے۔", "amount=7,000 ریال", "amount 7,000 ریال", "9,000 ريال"),
    ("ar", "ur", "نسلم يوم الخميس.", "ہم جمعہ کو دیں گے۔", "weekday=جمعہ", "weekday جمعہ", "الخميس"),
    ("ar", "ur", "خصم 15% اليوم.", "آج 50% رعایت ہے۔", "percent=50% | day=آج", "percent 50%", "15%"),
    ("ar", "ur", "وليد بيدفع.", "وہ ادائیگی کرے گا۔", "name=-", "name وہ", "وليد"),
    ("ar", "ur", "نعم، موافق.", "نہیں، منظور نہیں۔", "yesno=نہیں", "yesno نہیں", "نعم"),
    ("ur", "ar", "قیمت سات ہزار روپے ہے۔", "السعر تسعة آلاف روبية.", "amount=تسعة آلاف روبية", "amount تسعة آلاف روبية", "سات ہزار روپے"),
    ("ur", "ar", "دو ہفتے لگیں گے۔", "سيستغرق ثلاثة أسابيع.", "duration=ثلاثة أسابيع", "duration ثلاثة أسابيع", "دو ہفتے"),
    ("ur", "en", "پندرہ جنوری کو دیں گے۔", "We will deliver on 5 January.", "date=5 January", "date 5 January", "پندرہ جنوری"),
    ("en", "ar", "I agree.", "لا أوافق.", "", "nobody لا أوافق", ""),
    ("ur", "en", "میں پرسوں دوں گا۔", "I will give it tomorrow.", "day=tomorrow", "day tomorrow", "پرسوں"),
    ("ur-Latn", "en", "main parson dunga", "I will give it tomorrow.", "day=tomorrow", "day tomorrow", "parson"),
    ("ur", "en", "میں پرسوں دوں گا۔", "I gave it two days ago.", "day=two days", "day two days", "پرسوں"),
    ("ur", "en", "پرسوں بات ہوئی تھی۔", "We will speak in two days.", "day=two days", "day two days", "پرسوں"),
    // the number is right, and the limit is turned round
    ("en", "ar", "We pay at least 5,000 riyals.", "ندفع على الأكثر 5,000 ريال.", "amount=5,000 ريال", "nobody على الأكثر", "at least"),
    // the "not" of a limit is lost
    ("ar", "en", "المبلغ لا يزيد عن 5,000 ريال.", "The amount is more than 5,000 riyals.", "not=- | amount=5,000 riyals", "nobody more than", "لا يزيد عن"),
    ("en", "ar", "It is not more than 5,000 riyals.", "المبلغ أكثر من 5,000 ريال.", "not=- | amount=5,000 ريال", "nobody أكثر من", "not more than"),
    ("en", "ur", "It is more than 5,000 riyals.", "یہ 5,000 ریال سے زیادہ نہیں ہے۔", "amount=5,000 ریال", "nobody سے زیادہ نہیں", "more than"),
    ("en", "ur", "We deliver before Friday.", "ہم جمعہ کے بعد دیں گے۔", "weekday=جمعہ", "nobody کے بعد", "before"),
    ("ar", "en", "نسلم قبل يوم الجمعة.", "We deliver after Friday.", "weekday=Friday", "nobody after", "قبل"),
];

/// A "not" was lost or made up. services/madad-translate marks it, and here nothing is marked.
const NOT_FOR_US: Rows = &[
    ("en", "ar", "We can't deliver before March.", "نستطيع التسليم قبل مارس.", "not=-", "", ""),
    ("en", "ar", "We can deliver before March.", "لا نستطيع التسليم قبل مارس.", "", "", ""),
    ("en", "ur", "We don't agree.", "ہم متفق ہیں۔", "not=-", "", ""),
    ("ar", "en", "ما نقدر نسلم يوم الخميس.", "We can deliver on Thursday.", "not=- | weekday=Thursday", "", ""),
    ("ur", "ar", "ہم نہیں کر سکتے۔", "نستطيع ذلك.", "not=-", "", ""),
    ("ur", "en", "سارہ نے نہیں کہا۔", "Sara said it.", "name=Sara | not=-", "", ""),
    ("ar", "ur", "لا نقبل بهذا السعر.", "ہم اس قیمت پر راضی ہیں۔", "not=-", "", ""),
    ("ur-Latn", "en", "hum nahi kar sakte", "We can do it.", "not=-", "", ""),
];

fn check(rows: Rows) {
    let names = names();
    let mut wrong = Vec::new();
    for (from, to, line, translation, places, doubt, keep) in rows {
        let (shown, facts) = finished(&heard(line, from), &names);
        let got = translated(&shown.text, &facts, from, translation, to, &names);
        let words = |p: &Option<Place>| p.map_or("-".to_string(), |p| at(translation, p));
        let places_got: Vec<String> = facts.iter().zip(&got.places).map(|(f, p)| format!("{}={}", f.kind, words(p))).collect();
        let kind = |k: &Option<usize>| k.map_or("nobody", |k| facts[k].kind.as_str()).to_string();
        let doubt_got: Vec<String> = got.doubt.iter().map(|(k, p)| format!("{} {}", kind(k), at(translation, *p))).collect();
        let got = [places_got.join(" | "), doubt_got.join(" | "), got.keep.join(" | ")];
        if got != [*places, *doubt, *keep] {
            wrong.push(format!("{from}>{to} {line} / {translation}\n  wanted {:?}\n  got    {got:?}", [places, doubt, keep]));
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
}

#[test]
fn good_translations_have_no_mark() {
    check(RIGHT);
}

#[test]
fn wrong_translations_are_marked() {
    check(WRONG);
}

#[test]
fn a_lost_or_made_up_not_is_left_to_the_other_crate() {
    check(NOT_FOR_US);
}

#[test]
fn there_are_enough_lines_of_each() {
    assert!(RIGHT.len() >= 60 && WRONG.len() >= 40);
    for from in ["ar", "ur", "en"] {
        for to in ["ar", "ur", "en"].into_iter().filter(|to| *to != from) {
            assert!([RIGHT, WRONG].iter().all(|t| t.iter().any(|r| r.0 == from && r.1 == to)), "{from} to {to}");
        }
    }
}

// ---- the shared table

/// A value as the shared table writes it: a time in minutes, a date as "15-1".
fn as_shared(fact: &Fact) -> Value {
    match fact.value.as_ref().unwrap() {
        Value::Object(o) if o.contains_key("min") => o["min"].clone(),
        Value::Object(o) => json!(["day", "month"].iter().filter_map(|k| o.get(*k)).map(|v| v.to_string()).collect::<Vec<_>>().join("-")),
        v => v.clone(),
    }
}

fn equal(a: &Value, b: &Value) -> bool {
    // The fact of a line keeps the word: which day it is stands in the verb.
    let is_kal = a == "kal" && (b == "yesterday" || b == "tomorrow");
    is_kal || a == b || (a.is_number() && b.is_number() && (a.as_f64().unwrap() - b.as_f64().unwrap()).rem_euclid(720.0) == 0.0)
}

/// Whether the marked words of the translation say this value.
fn says(words: &str, lang: &str, wanted: &Value) -> bool {
    let (_, facts) = finished(&heard(words, lang), &names());
    facts.iter().any(|f| equal(&as_shared(f), wanted))
}

#[test]
fn every_row_of_the_shared_table() {
    let table: Value = serde_json::from_str(include_str!("../../madad-core/data/translation_cases.json")).unwrap();
    let rows = table["cases"].as_array().unwrap();
    let (mut wrong, mut nots) = (Vec::new(), 0);
    for row in rows {
        let text = |name: &str| row[name].as_str().unwrap();
        let (_, facts) = finished(&heard(text("source"), text("lang")), &names());
        let mut got = translated(text("source"), &facts, text("lang"), text("translation"), text("to"), &names());
        // a lost "not" is for services/madad-translate; when it is a part of an answer ("not agreed") it is marked here too
        let is_not = row["doubts"].as_array().unwrap().iter().any(|w| w[0] == "not");
        nots += usize::from(is_not);
        if is_not && got.doubt.iter().any(|d| d.0.is_some_and(|k| facts[k].kind == "yesno")) {
            got.doubt.retain(|d| d.0.is_none_or(|k| facts[k].kind != "yesno"));
            got.keep.clear();
        }
        let wanted: Vec<&Value> = row["doubts"].as_array().unwrap().iter().filter(|w| w[0] != "not").collect();
        let marked = |d: &(Option<usize>, Place)| at(text("translation"), d.1);
        let found = |w: &&Value| {
            got.doubt.iter().any(|d| {
                let heard = d.0.is_some_and(|k| (facts[k].kind == w[0] || facts[k].kind == "time") && equal(&as_shared(&facts[k]), &w[1]));
                (w[1].is_null() || heard) && (w[2].is_null() || says(&marked(d), text("to"), &w[2]))
            })
        };
        if got.doubt.len() != wanted.len() || !wanted.iter().all(found) {
            wrong.push(format!("{} wanted {wanted:?}, marked {:?}", text("id"), got.doubt.iter().map(marked).collect::<Vec<_>>()));
        }
        if got.keep.is_empty() != wanted.iter().all(|w| w[1].is_null()) {
            wrong.push(format!("{} keeps {:?}", text("id"), got.keep));
        }
    }
    println!("{} rows, {nots} of them about a \"not\"", rows.len());
    assert!(rows.len() - nots >= 211);
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
}

// ---- one fact by hand

fn reading(value: Value, unit: Option<&str>, text: &str) -> Reading {
    Reading { kind: None, value: Some(value), unit: unit.map(String::from), text: text.into(), ears: 2 }
}

fn fact(kind: &str, value: Value, unit: Option<&str>, state: State) -> Fact {
    let of = json!({"kind": kind, "value": value, "unit": unit, "state": "clear", "in_shown": [0, 1]});
    Fact { state, ..serde_json::from_value(of).unwrap() }
}

fn asked(kind: &str, readings: Vec<Reading>) -> Fact {
    let first = readings[0].clone();
    Fact { readings, ..fact(kind, first.value.unwrap(), first.unit.as_deref(), State::Ask) }
}

fn one(line: &str, from: &str, fact: Fact, words: &str, translation: &str, to: &str) -> InTranslation {
    let start = line.find(words).map(|b| line[..b].encode_utf16().count()).unwrap();
    let fact = Fact { in_shown: [start, start + words.encode_utf16().count()], ..fact };
    translated(line, &[fact], from, translation, to, &names())
}

#[test]
fn an_open_question_needs_both_readings() {
    let percents = || asked("percent", vec![reading(json!(15), None, "15%"), reading(json!(50), None, "50%")]);
    let test = |translation: &str| {
        let got = one("خصم 15% أو 50%؟", "ar", percents(), "15% أو 50%؟", translation, "en");
        (got.places[0].map(|p| at(translation, p)), got.doubt.iter().map(|(_, p)| at(translation, *p)).collect::<Vec<_>>())
    };
    assert_eq!(test("A discount of 15% or 50%?"), (Some("15% or 50%?".into()), vec![]));
    assert_eq!(
        test("A discount of fifteen or fifty percent?"),
        (Some("fifteen or fifty percent?".into()), vec![]),
        "the last word counts for both"
    );
    assert_eq!(test("A discount of 15%."), (Some("15%".into()), vec!["15%".into()]));
    assert_eq!(test("A discount of 20%."), (Some("20%".into()), vec!["20%".into()]), "one mark for one mistake");
    assert_eq!(test("A discount."), (None, vec!["A".into()]));
    let not = asked("not", vec![reading(json!("not"), None, "can't"), reading(Value::Null, None, "can")]);
    let got = one("We can't or can? sell.", "en", not, "can't or can?", "لا نستطيع البيع.", "ar");
    assert_eq!((got.doubt.len(), got.keep.len(), got.places[0]), (0, 0, None), "a \"not\" is not looked for here");
    let also_not = asked(
        "number",
        vec![reading(json!(50), None, "50"), Reading { kind: Some("not".into()), ..reading(json!("not"), None, "not 50") }],
    );
    assert_eq!(one("It is fifty.", "en", also_not.clone(), "fifty", "إنها 50.", "ar").doubt.len(), 0);
    assert_eq!(one("It is fifty.", "en", also_not, "fifty", "إنها 15.", "ar").doubt.len(), 1);
}

#[test]
fn what_was_never_said_may_not_stand_there() {
    let never = || Fact { value: Some(Value::Null), ..fact("percent", Value::Null, None, State::Clear) };
    assert_eq!(one("We can do it today", "en", never(), "do", "يمكننا ذلك", "ar").doubt.len(), 0);
    let got = one("We can do it", "en", never(), "do", "يمكننا بنسبة 15%", "ar");
    assert_eq!(got.doubt.len(), 1);
    assert_eq!(got.doubt[0].0, None);
}

// ---- swapped

/// Kind, unit, old value, new value, language, translation, the words of the old value, the new translation or "-".
type Swap = (&'static str, Option<&'static str>, f64, f64, &'static str, &'static str, &'static str, &'static str);
const SWAPS: &[Swap] = &[
    ("percent", None, 15.0, 50.0, "en", "A 15% discount today.", "15%", "A 50% discount today."),
    ("percent", None, 15.0, 50.0, "ar", "خصم ١٥٪ اليوم", "١٥٪", "خصم ٥٠٪ اليوم"),
    ("percent", None, 15.0, 50.0, "ar", "وبنسبة وخمسة عشر بالمئة", "وخمسة عشر بالمئة", "-"),
    ("percent", None, 2.5, 7.0, "en", "It is 2.5% now", "2.5%", "It is 7% now"),
    ("percent", None, 15.0, 50.0, "en", "15% now and 15% later", "15%", "-"),
    ("percent", None, 15.0, 50.0, "en", "fifteen percent now", "fifteen percent", "-"),
    ("percent", None, 20.0, 50.0, "en", "A 15% discount", "15%", "-"),
    ("amount", Some("riyal"), 7000.0, 9000.0, "ar", "السعر 7,000 ريال فقط", "7,000 ريال", "السعر 9,000 ريال فقط"),
    ("amount", Some("riyal"), 7000.0, 12500.0, "ur", "قیمت 7,000 ریال ہے", "7,000 ریال", "قیمت 12,500 ریال ہے"),
    ("amount", Some("riyal"), 7000.0, 9000.0, "en", "It is 7000 riyals", "7000 riyals", "It is 9000 riyals"),
    ("amount", Some("riyal"), 7000.0, 7.0, "ar", "السعر 7,000 ريال", "7,000 ريال", "-"),
    ("duration", Some("day"), 3.0, 5.0, "en", "within 3 days", "3 days", "within 5 days"),
    ("duration", Some("day"), 3.0, 1.0, "en", "within 3 days", "3 days", "-"),
    ("duration", Some("day"), 3.0, 13.0, "ar", "خلال 3 أيام", "3 أيام", "-"),
    ("number", None, 3.0, 5.0, "en", "We need 3 pages", "3", "We need 5 pages"),
    ("number", None, 2027.0, 2028.0, "en", "In 2027 we start", "2027", "In 2028 we start"),
];

#[test]
fn only_the_number_changes() {
    for (kind, unit, old, new, lang, translation, words, wanted) in SWAPS {
        let place = |t: &str| {
            let start = translation.find(t).map(|b| translation[..b].encode_utf16().count()).unwrap();
            [start, start + t.encode_utf16().count()]
        };
        let (old, new) = (fact(kind, json!(old), *unit, State::Checking), fact(kind, json!(new), *unit, State::Clear));
        let got = swapped(translation, place(words), &old, &new, lang);
        assert_eq!(got.as_deref().unwrap_or("-"), *wanted, "{translation}");
    }
}

#[test]
fn another_kind_or_unit_needs_a_new_translation() {
    let old = fact("amount", json!(7000), Some("riyal"), State::Checking);
    let text = "It is 7,000 riyals";
    for new in [
        fact("amount", json!(9000), Some("dollar"), State::Clear),
        fact("amount", json!(9000), None, State::Clear),
        fact("number", json!(9000), None, State::Clear),
        fact("amount", Value::Null, Some("riyal"), State::Clear),
    ] {
        assert_eq!(swapped(text, [6, 18], &old, &new, "en"), None);
    }
    let not = fact("not", json!("not"), None, State::Checking);
    assert_eq!(swapped("We can't", [3, 8], &not, &not, "en"), None);
    let right = fact("amount", json!(9000), Some("riyal"), State::Clear);
    for wrong_place in [[6, 6], [6, 400], [0, 5], [400, 401]] {
        assert_eq!(swapped(text, wrong_place, &old, &right, "en"), None);
    }
}

#[test]
fn an_answered_question_keeps_the_right_reading() {
    let old =
        asked("amount", vec![reading(json!(7000), Some("riyal"), "7,000 riyals"), reading(json!(9000), Some("riyal"), "9,000 riyals")]);
    let new = fact("amount", json!(9000), Some("riyal"), State::Clear);
    let text = "السعر 7,000 أو 9,000 ريال؟";
    assert_eq!(swapped(text, [6, 26], &old, &new, "ar").as_deref(), Some("السعر 9,000 ريال"));
    assert_eq!(swapped(text, [6, 25], &old, &new, "ar").as_deref(), Some("السعر 9,000 ريال"), "the place may leave the mark out");
    assert_eq!(swapped(text, [6, 11], &old, &new, "ar"), None, "only a part of the question");
    let third = fact("amount", json!(8000), Some("riyal"), State::Clear);
    assert_eq!(swapped(text, [6, 26], &old, &third, "ar"), None, "nobody asked about 8,000");
    let percents = asked("percent", vec![reading(json!(15), None, "15%"), reading(json!(50), None, "50%")]);
    let fifty = fact("percent", json!(50), None, State::Clear);
    assert_eq!(swapped("A discount of 15% or 50%? Good.", [14, 25], &percents, &fifty, "en").as_deref(), Some("A discount of 50% Good."));
}

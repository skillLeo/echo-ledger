//! What `finished` and `alone` make of written lines in Arabic, Urdu, Roman Urdu and English.
//!
//! One row is a line and its facts: `+` when one ear is enough for it, kind, value, unit, `/month`, `~` for "about", the end of a
//! range, `=` and the name's id, the words on the screen in «», and what a button shows when that is something else.

mod facts_help;

use facts_help::{at, heard, names, row, state, words};
use madad_record::facts::{HeardLine, alone, finished};

type Rows = &'static [(&'static str, &'static str, &'static str)];

/// Prices, percents, durations and other numbers, in words and in the digits of three scripts.
const VALUES: Rows = &[
    ("en", "The website is 9,000 riyals.", "amount 9000 riyal «9,000 riyals»"),
    ("en", "We can do nine thousand riyals.", "amount 9000 riyal «nine thousand riyals» 9,000 riyals"),
    ("en", "It is SAR 9,000 for the logo.", "amount 9000 SAR «SAR 9,000»"),
    ("en", "The price is $500.", "amount 500 dollar «$500»"),
    ("en", "Around 5,000 riyals, maybe less.", "amount 5000 riyal ~ «5,000 riyals»"),
    ("en", "Fifteen percent up front and the rest on delivery.", "percent 15 «Fifteen percent» 15%"),
    ("en", "30% now and 70% on delivery.", "percent 30 «30%» · percent 70 «70%»"),
    (
        "en",
        "5,000 riyals a month for one year.",
        "amount 5000 riyal /month «5,000 riyals» · + per month «a month» · + duration 1 year «one year» 1 year",
    ),
    ("en", "We pay 200 dollars per hour.", "amount 200 dollar /hour «200 dollars» · + per hour «per hour»"),
    ("en", "Can you do it for 6,000?", "+ number 6000 «6,000»"),
    ("en", "The deal is 5,000.", "number 5000 «5,000»"),
    ("en", "My number is 0551234567.", "code 0551234567 «0551234567»"),
    ("en", "It takes two weeks or so.", "duration 2 week ~ «two weeks» 2 weeks"),
    ("en", "About a week.", "+ duration 1 week ~ «a week» 1 week"),
    ("en", "Fifty. Five-zero.", "number 50 «Fifty» 50"),
    ("en", "One-five percent.", "percent 15 «One-five percent» 15%"),
    ("en", "Two and a half thousand dollars.", "amount 2500 dollar «Two and a half thousand dollars» 2,500 dollars"),
    ("en", "Half a million riyals.", "amount 500000 riyal «Half a million riyals» 500,000 riyals"),
    ("en", "The year is 2027.", "number 2027 «2027»"),
    ("en", "I need 3 pages and 2 logos.", "+ number 3 «3» · number 2 «2»"),
    ("en", "Khalid's price was 7,000 riyals.", "amount 7000 riyal «7,000 riyals»"),
    ("en", "We'll meet at four fifty.", "time 4:50 also number 450 «four fifty»"),
    ("ar", "السعر تسعة آلاف ريال.", "amount 9000 riyal «تسعة آلاف ريال» 9,000 ريال"),
    ("ar", "السعر 9,000 ريال سعودي.", "amount 9000 SAR «9,000 ريال سعودي»"),
    ("ar", "٩٠٠٠ ريال للموقع.", "amount 9000 riyal «٩٠٠٠ ريال» 9,000 ريال"),
    ("ar", "حوالي خمسة آلاف ريال.", "amount 5000 riyal ~ «خمسة آلاف ريال» 5,000 ريال"),
    ("ar", "خمسة آلاف ريال تقريبا.", "amount 5000 riyal ~ «خمسة آلاف ريال» 5,000 ريال"),
    ("ar", "خصم خمستعش بالمية.", "percent 15 «خمستعش بالمية» 15%"),
    ("ar", "خمسين بالمية مقدم والباقي بعد التسليم.", "percent 50 «خمسين بالمية» 50%"),
    ("ar", "ألفين ريال شهريا.", "amount 2000 riyal /month «ألفين ريال» 2,000 ريال · + per month «شهريا»"),
    ("ar", "بخمسين ريال.", "amount 50 riyal «بخمسين ريال» 50 ريال"),
    ("ar", "التسليم خلال أسبوعين.", "+ duration 2 week «أسبوعين»"),
    ("ar", "أسبوع أو أسبوعين.", "+ duration 2 week «أسبوعين»"),
    ("ar", "ساعة ونص.", "+ duration 1.5 hour «ساعة ونص»"),
    ("ar", "مليون ونص ريال.", "amount 1500000 riyal «مليون ونص ريال» 1,500,000 ريال"),
    ("ar", "طيب، خمسة وعشرين ألف درهم.", "+ amount 25000 dirham «خمسة وعشرين ألف درهم» 25,000 درهم"),
    ("ar", "رقمي صفر خمسة خمسة واحد اثنين.", "code 05512 «صفر خمسة خمسة واحد اثنين»"),
    ("ar", "خمسون، 50%.", "percent 50 «50%»"),
    ("ar", "المبلغ 3000 ريال في الشهر.", "amount 3000 riyal /month «3000 ريال» 3,000 ريال · + per month «في الشهر»"),
    ("ar", "كم السعر؟ سبعة آلاف؟", "number 7000 «سبعة آلاف» 7,000"),
    ("ur", "قیمت پندرہ ہزار روپے ہے۔", "+ amount 15000 rupee «پندرہ ہزار روپے» 15,000 روپے"),
    ("ur", "قیمت ۱۵۰۰۰ روپے ہے۔", "+ amount 15000 rupee «۱۵۰۰۰ روپے» 15,000 روپے"),
    ("ur", "تقریباً پانچ ہزار ریال۔", "+ amount 5000 riyal ~ «پانچ ہزار ریال» 5,000 ریال"),
    ("ur", "پانچ ہزار کے قریب۔", "+ number 5000 ~ «پانچ ہزار» 5,000"),
    ("ur", "پندرہ فیصد رعایت دیں۔", "+ percent 15 «پندرہ فیصد» 15%"),
    ("ur", "پچاس فیصد ایڈوانس۔", "percent 50 «پچاس فیصد» 50%"),
    ("ur", "ڈیڑھ لاکھ روپے ماہانہ۔", "amount 150000 rupee /month «ڈیڑھ لاکھ روپے» 150,000 روپے · + per month «ماہانہ»"),
    ("ur", "پانچ ہزار ریال مہینے کے۔", "+ amount 5000 riyal /month «پانچ ہزار ریال» 5,000 ریال · + per month «مہینے کے»"),
    ("ur", "دو ہفتے لگیں گے۔", "duration 2 week «دو ہفتے» 2 ہفتے"),
    ("ur", "دو اعشاریہ پانچ فیصد۔", "percent 2.5 «دو اعشاریہ پانچ فیصد» 2.5%"),
    ("ur-Latn", "budget pachees hazar rupay hai", "amount 25000 rupee «pachees hazar rupay» 25,000 rupay"),
    ("ur-Latn", "taqreeban paanch hazar riyal", "+ amount 5000 riyal ~ «paanch hazar riyal» 5,000 riyal"),
    ("ur-Latn", "paanch hazar ke qareeb", "+ number 5000 ~ «paanch hazar» 5,000"),
    ("ur-Latn", "pandrah fisad discount dein", "+ percent 15 «pandrah fisad» 15%"),
    ("ur-Latn", "saat lakh rupay mahana", "amount 700000 rupee /month «saat lakh rupay» 700,000 rupay · + per month «mahana»"),
    ("en", "Two hundred and fifty dollars.", "amount 250 dollar «Two hundred and fifty dollars» 250 dollars"),
    ("en", "It's 1,250.50 dollars.", "amount 1250.5 dollar «1,250.50 dollars»"),
    ("en", "Seven hundred riyals each.", "amount 700 riyal /piece «Seven hundred riyals» 700 riyals · + per piece «each»"),
    ("en", "We need fifty people in the hall.", "number 50 «fifty» 50"),
    ("en", "Twenty-five percent of the price.", "percent 25 «Twenty-five percent» 25%"),
    ("en", "Is 15% okay?", "percent 15 «15%»"),
    (
        "en",
        "Every month we pay in three installments.",
        "+ per month «Every month» · + duration 3 installment «three installments» 3 installments",
    ),
    ("en", "We need 12 people for three days.", "number 12 «12» · + duration 3 day «three days» 3 days"),
    ("en", "1,50,000 rupees.", "amount 150000 rupee «1,50,000 rupees» 150,000 rupees"),
    ("en", "AED 12,499.50 for the hall.", "amount 12499.5 AED «AED 12,499.50»"),
    ("ar", "ميتين وخمسين ريال.", "amount 250 riyal «ميتين وخمسين ريال» 250 ريال"),
    ("ar", "سبعمية ريال للواحد.", "amount 700 riyal /piece «سبعمية ريال» 700 ريال · + per piece «للواحد»"),
    ("ar", "المبلغ ١٢٬٥٠٠ درهم.", "+ amount 12500 dirham «١٢٬٥٠٠ درهم» 12,500 درهم"),
    ("ar", "٣٫٥ مليون ريال.", "amount 3500000 riyal «٣٫٥ مليون ريال» 3,500,000 ريال"),
    ("ar", "عشرين بالمئة من المبلغ.", "+ percent 20 «عشرين بالمئة» 20%"),
    ("ar", "الدفع على ثلاث دفعات.", "duration 3 installment «ثلاث دفعات» 3 دفعات"),
    ("ar", "وبخمسة وعشرين ألف.", "+ number 25000 «وبخمسة وعشرين ألف» 25,000"),
    ("ar", "السعر 3,000 ريال في الشهر.", "amount 3000 riyal /month «3,000 ريال» · + per month «في الشهر»"),
    ("ur", "ڈھائی سو روپے۔", "amount 250 rupee «ڈھائی سو روپے» 250 روپے"),
    ("ur", "سوا لاکھ روپے۔", "amount 125000 rupee «سوا لاکھ روپے» 125,000 روپے"),
    ("ur", "پونے دو لاکھ۔", "number 175000 «پونے دو لاکھ» 175,000"),
    ("ur", "بیس فیصد کم کر دیں۔", "+ percent 20 «بیس فیصد» 20%"),
    ("ur", "تین قسطوں میں دیں گے۔", "duration 3 installment «تین قسطوں» 3 قسطوں"),
    ("ur", "٥٠٪ ابھی، باقی بعد میں۔", "percent 50 «٥٠٪» 50%"),
    ("ur", "سات یا ساٹھ؟", "number 7 «سات» 7 · number 60 «ساٹھ» 60"),
    ("ur-Latn", "dhai sau rupay", "amount 250 rupee «dhai sau rupay» 250 rupay"),
    ("ur-Latn", "sava lakh rupay", "amount 125000 rupee «sava lakh rupay» 125,000 rupay"),
    ("ur-Latn", "bees fisad kam kar dein", "+ percent 20 «bees fisad» 20%"),
    ("ur-Latn", "teen qiston mein denge", "duration 3 installment «teen qiston» 3 qiston"),
    ("ur-Latn", "do hafte lagenge", "duration 2 week «do hafte» 2 hafte"),
    ("ur-Latn", "aath se das log", "number 8 low «aath» 8 · number 10 high «das» 10"),
    ("ur-Latn", "pachas pachas hazar", "number 50 «pachas» 50 · number 50000 «pachas hazar» 50,000"),
];

/// Days, dates, hours, prayers.
const DATES_AND_TIMES: Rows = &[
    ("en", "A 15% discount if you pay today.", "percent 15 «15%» · + day today «today»"),
    ("en", "The delivery is on 15 January.", "date 15.1 «15 January»"),
    ("en", "The meeting is on January 13 at 3:30 pm.", "date 13.1 «January 13» · time 3:30pm «3:30 pm»"),
    ("en", "Let's talk tomorrow at five o'clock.", "+ day tomorrow «tomorrow» · time 5:00 «five o'clock»"),
    ("en", "Send it on Friday before noon.", "+ weekday friday «Friday» · time 0:00pm «noon»"),
    ("en", "Khaled will call you after Maghrib.", "+ prayer maghrib after «after Maghrib»"),
    ("en", "It is quarter past four.", "time 4:15 «quarter past four»"),
    ("en", "After Eid we start.", "+ event eid after «After Eid»"),
    ("en", "You said yes yesterday.", "+ day yesterday «yesterday»"),
    ("ar", "خصم ١٥٪ إذا دفعت اليوم.", "percent 15 «١٥٪» 15% · + day today «اليوم»"),
    ("ar", "الاجتماع يوم الخميس الساعة ثلاث ونص العصر.", "+ weekday thursday «الخميس» · time 3:30pm «الساعة ثلاث ونص العصر»"),
    ("ar", "التسليم يوم 15 يناير.", "date 15.1 «يوم 15 يناير»"),
    ("ar", "التسليم ١٣ يناير ٢٠٢٧.", "date 13.1.2027 «١٣ يناير ٢٠٢٧»"),
    ("ar", "نتقابل بعد المغرب.", "+ prayer maghrib after «بعد المغرب»"),
    ("ar", "بكرة إن شاء الله.", "+ day tomorrow «بكرة»"),
    ("ar", "هل تقدر تسلم يوم الجمعة؟", "+ weekday friday «الجمعة»"),
    ("ar", "بعد رمضان بأسبوع.", "+ event ramadan after «بعد رمضان»"),
    ("ur", "ہم کل تین بجے ملیں گے۔", "+ day kal (yesterday|tomorrow) «کل» · time 3:00 «تین بجے»"),
    ("ur", "کل بات ہوئی تھی۔", "+ day kal (yesterday|tomorrow) «کل»"),
    ("ur", "پندرہ جنوری کو دیں گے۔", "date 15.1 «پندرہ جنوری»"),
    ("ur", "جمعہ کو ساڑھے تین بجے۔", "+ weekday friday «جمعہ» · time 3:30 «ساڑھے تین بجے»"),
    ("ur", "مغرب کے بعد فون کریں۔", "+ prayer maghrib after «مغرب کے بعد»"),
    ("ur", "کیا آپ کل آ سکتے ہیں؟", "+ day kal (yesterday|tomorrow) «کل»"),
    ("ur-Latn", "kal teen baje milte hain", "+ day kal (yesterday|tomorrow) «kal» · time 3:00 «teen baje»"),
    ("ur-Latn", "pandrah January ko denge", "date 15.1 «pandrah January»"),
    ("ur-Latn", "juma ko saadhe teen baje", "+ weekday friday «juma» · time 3:30 «saadhe teen baje»"),
    ("ur-Latn", "deadline 20 February 2027 hai", "date 20.2.2027 «20 February 2027»"),
    ("en", "It opens at 9 am and closes at 10 pm.", "time 9:00am «9 am» · time 10:00pm «10 pm»"),
    ("en", "The contract ends on 31 December 2027.", "date 31.12.2027 «31 December 2027»"),
    ("en", "Call me next week or the day after tomorrow.", "+ day next_week «next week» · + day day_after_tomorrow «day after tomorrow»"),
    ("ar", "نفتح الساعة تسعة الصبح.", "time 9:00am «الساعة تسعة الصبح»"),
    ("ar", "بعد بكرة إن شاء الله نسلم.", "+ day day_after_tomorrow «بعد بكرة»"),
    ("ar", "العقد ينتهي 31 ديسمبر 2027.", "date 31.12.2027 «31 ديسمبر 2027»"),
    ("ur", "شاید پندرہ تاریخ کو۔", "date 15 ~ «پندرہ تاریخ»"),
    ("ur", "صبح نو بجے کھلتا ہے۔", "time 9:00am «نو بجے»"),
    ("ur", "پرسوں تک بھیج دیں گے۔", "+ day parson (two days ago|in two days|day before yesterday|day after tomorrow) «پرسوں»"),
    ("ur", "عید کے بعد شروع کریں گے۔", "+ event eid after «عید کے بعد»"),
    ("ur", "معاہدہ 31 دسمبر 2027 کو ختم ہوگا۔", "date 31.12.2027 «31 دسمبر 2027»"),
    ("ur-Latn", "subah nau baje milte hain", "time 9:00am «nau baje»"),
    ("ur-Latn", "maghrib ke baad call karein", "+ prayer maghrib after «maghrib ke baad»"),
    ("ur-Latn", "eid ke baad shuru karenge", "+ event eid after «eid ke baad»"),
    ("en", "We deliver in the third quarter.", "+ event q3 «third quarter»"),
    ("en", "We deliver in Q3.", "+ event q3 «Q3»"),
    ("ar", "التسليم في الربع الثالث.", "+ event q3 «الربع الثالث»"),
    ("ur", "تیسری سہ ماہی میں دیں گے۔", "+ event q3 «تیسری سہ ماہی»"),
    ("ur-Latn", "teesri sehmahi mein denge", "+ event q3 «teesri sehmahi»"),
];

/// Two ends of one range, and the unit both share.
const RANGES: Rows = &[
    ("en", "It fell from 5,000 riyals to 4,000.", "amount 5000 riyal «5,000 riyals» · + number 4000 «4,000»"),
    ("en", "We gave 10% to 15 people.", "percent 10 «10%» · number 15 «15»"),
    ("en", "Is it 15 or 16 days?", "duration 15 day «15» · duration 16 day «16 days»"),
    ("en", "It costs 4 or 5 thousand.", "number 4000 low «4» 4,000 · number 5000 high «5 thousand» 5,000"),
    ("en", "We pay 15 or 50 riyals.", "amount 15 riyal «15» · amount 50 riyal «50 riyals»"),
    (
        "en",
        "It will take 4 to 5 thousand riyals.",
        "amount 4000 riyal low «4» 4,000 riyals · amount 5000 riyal high «5 thousand riyals» 5,000 riyals",
    ),
    ("en", "Between 10 and 15 percent.", "percent 10 low «10» 10% · percent 15 high «15 percent» 15%"),
    ("en", "SAR 4,000 to 5,000 for everything.", "amount 4000 SAR low «SAR 4,000» · amount 5000 SAR high «5,000» SAR 5,000"),
    ("en", "In two or three days.", "duration 2 day low «two» 2 days · duration 3 day high «three days» 3 days"),
    ("en", "From 5 to 10 January.", "date 5.1 low «5» · date 10.1 high «10 January»"),
    ("en", "From 3 to 5 pm.", "time 3:00 low «3» · time 5:00pm high «5 pm»"),
    ("ar", "من أربعة إلى خمسة آلاف ريال.", "amount 4000 riyal low «أربعة» 4,000 ريال · amount 5000 riyal high «خمسة آلاف ريال» 5,000 ريال"),
    ("ar", "بين عشرة وخمسة عشر بالمئة.", "percent 10 low «عشرة» 10% · percent 15 high «وخمسة عشر بالمئة» 15%"),
    ("ar", "يومين أو ثلاثة.", "duration 2 day low «يومين» · duration 3 day high «ثلاثة»"),
    ("ur", "چار سے پانچ ہزار ریال۔", "+ amount 4000 riyal low «چار» 4,000 ریال · + amount 5000 riyal high «پانچ ہزار ریال» 5,000 ریال"),
    ("ur", "دس پندرہ ہزار روپے۔", "+ amount 10000 rupee low «دس» 10,000 روپے · + amount 15000 rupee high «پندرہ ہزار روپے» 15,000 روپے"),
    ("ur", "دو تین دن۔", "duration 2 day low «دو» 2 دن · duration 3 day high «تین دن» 3 دن"),
    (
        "ur-Latn",
        "char se paanch hazar riyal",
        "+ amount 4000 riyal low «char» 4,000 riyal · + amount 5000 riyal high «paanch hazar riyal» 5,000 riyal",
    ),
    ("ur-Latn", "do teen din", "duration 2 day low «do» 2 din · duration 3 day high «teen din» 3 din"),
    (
        "en",
        "4 to 5 thousand riyals a month.",
        "amount 4000 riyal /month low «4» 4,000 riyals · amount 5000 riyal /month high «5 thousand riyals» 5,000 riyals · + per month «a month»",
    ),
    ("en", "It's five to ten people.", "number 5 low «five» 5 · number 10 high «ten» 10"),
    ("ar", "ثلاثة أشهر أو أربعة.", "duration 3 month low «ثلاثة أشهر» 3 أشهر · duration 4 month high «أربعة» 4 أشهر"),
    ("ar", "من خمسة إلى عشرة أشخاص.", "number 5 low «خمسة» 5 · number 10 high «عشرة» 10"),
    (
        "ar",
        "أربعة إلى خمسة آلاف ريال شهريا.",
        "amount 4000 riyal /month low «أربعة» 4,000 ريال · amount 5000 riyal /month high «خمسة آلاف ريال» 5,000 ريال · + per month «شهريا»",
    ),
    ("ur", "پانچ سے دس لوگ۔", "+ number 5 low «پانچ» 5 · + number 10 high «دس» 10"),
    ("ur", "تین مہینے یا چار مہینے۔", "duration 3 month low «تین مہینے» 3 مہینے · duration 4 month high «چار مہینے» 4 مہینے"),
    (
        "ur",
        "چار سے پانچ ہزار روپے ماہانہ۔",
        "+ amount 4000 rupee /month low «چار» 4,000 روپے · + amount 5000 rupee /month high «پانچ ہزار روپے» 5,000 روپے · + per month «ماہانہ»",
    ),
];

/// Names of the list, in both alphabets.
const NAMES: Rows = &[
    (
        "en",
        "Five Star Trading will pay five thousand.",
        "name Five_Star_Trading =five «Five Star Trading» · number 5000 «five thousand» 5,000",
    ),
    ("en", "Walid said three pages.", "name Walid =walid «Walid» · + number 3 «three» 3"),
    ("ar", "لخالد المنصوري خمسة آلاف.", "name خالد_المنصوري =khalid «لخالد المنصوري» · number 5000 «خمسة آلاف» 5,000"),
    ("ar", "خالد المنصوري بيتصل عليك.", "name خالد_المنصوري =khalid «خالد المنصوري»"),
    ("ar", "سارة ووليد موافقين.", "name سارة =sara «سارة» · name وليد =walid «ووليد»"),
    ("ur", "خالد المنصوری کل آئیں گے۔", "name خالد_المنصوری =khalid «خالد المنصوری» · + day kal (yesterday|tomorrow) «کل»"),
    ("ur", "سارہ نے کہا تین صفحے۔", "name سارہ =sara «سارہ» · number 3 «تین» 3"),
    (
        "ur-Latn",
        "Khalid Al Mansoori kal aayenge",
        "name Khalid_Al_Mansoori =khalid «Khalid Al Mansoori» · + day kal (yesterday|tomorrow) «kal»",
    ),
    (
        "en",
        "Khalid Al Mansuri and Sarah agreed.",
        "name Khalid_Al_Mansoori =khalid «Khalid Al Mansoori» Khalid Al Mansuri · name Sara =sara «Sara» Sarah",
    ),
    ("ar", "فايف ستار للتجارة تدفع 9,000 ريال.", "name فايف_ستار_للتجارة =five «فايف ستار للتجارة» · amount 9000 riyal «9,000 ريال»"),
    ("ar", "قال وليد خمستعش.", "name وليد =walid «وليد» · number 15 «خمستعش» 15"),
    ("ar", "في العليا، شارع سبعة.", "name العليا =olaya «العليا» · number 7 «سبعة» 7"),
    ("ur", "ولید نے دس فیصد کہا۔", "name ولید =walid «ولید» · + percent 10 «دس فیصد» 10%"),
    ("ur-Latn", "Walid ne das fisad kaha", "name Walid =walid «Walid» · + percent 10 «das fisad» 10%"),
];

/// Answers and "not", and lines that only look as if they had one.
const YES_NO_NOT: Rows = &[
    ("en", "We can't deliver before March.", "not not «can't»"),
    ("en", "I don't agree with that price.", "not not «don't»"),
    ("en", "Yes, we agree.", "yesno yes «Yes»"),
    ("en", "Ah yes, you're right. Five thousand.", "yesno yes «yes» · number 5000 «Five thousand» 5,000"),
    ("en", "Yes, but only if you pay first.", "yesno not_yet «Yes, but»"),
    ("en", "Inshallah, next week.", "yesno not_yet «Inshallah» · + day next_week «next week»"),
    ("en", "No, that is too much.", "yesno no «No»"),
    ("en", "No problem, I'll send it.", "yesno yes «No problem»"),
    ("en", "It's not fifteen, it's fifty.", "not not «not» · number 15 «fifteen» 15 · number 50 «fifty» 50"),
    ("en", "Can you send it?", ""),
    ("en", "Do you agree? Yes.", "yesno yes «Yes»"),
    ("ar", "إن شاء الله.", "yesno not_yet «إن شاء الله»"),
    ("ar", "نعم موافق.", "yesno yes «نعم»"),
    ("ar", "نعم، بس بعد العيد.", "yesno not_yet «نعم، بس» · + event eid after «بعد العيد»"),
    ("ar", "لا، ما نقدر.", "yesno no «لا» · not not «ما»"),
    ("ar", "ما نقدر نسلم قبل مارس.", "not not «ما» · + month 3 «مارس»"),
    ("ar", "ليس عندنا وقت.", "not not «ليس»"),
    ("ar", "ممنوع التأخير، والدفع كاش.", ""),
    ("ar", "ما عندي مانع.", "yesno yes «ما عندي مانع»"),
    ("ur", "ہم نہیں کر سکتے۔", "not not «نہیں»"),
    ("ur", "جی ہاں، منظور ہے۔", "yesno yes «جی ہاں»"),
    ("ur", "ہاں لیکن پہلے پیسے دیں۔", "yesno not_yet «ہاں لیکن»"),
    ("ur", "نہیں، یہ زیادہ ہے۔", "yesno no «نہیں»"),
    ("ur", "انشاءاللہ اگلے ہفتے۔", "yesno not_yet «انشاءاللہ» · + day next_week «اگلے ہفتے»"),
    ("ur", "ان شاء اللہ۔", "yesno not_yet «ان شاء اللہ»"),
    ("ur", "اسی ہفتے دے دیں گے۔", ""),
    ("ur", "کوئی مسئلہ نہیں۔", "yesno yes «کوئی مسئلہ نہیں»"),
    ("ur", "ٹھیک ہے، پانچ ہزار۔", "yesno yes «ٹھیک ہے» · + number 5000 «پانچ ہزار» 5,000"),
    ("ur-Latn", "hum nahi kar sakte", "not not «nahi»"),
    ("ur-Latn", "haan ji, theek hai", "yesno yes «haan ji»"),
    ("ur-Latn", "haan lekin pehle paise dein", "yesno not_yet «haan lekin»"),
    ("ur-Latn", "inshallah agle hafte", "yesno not_yet «inshallah» · + day next_week «agle hafte»"),
    ("ur-Latn", "koi masla nahi", "yesno yes «koi masla nahi»"),
    ("ur-Latn", "nahi, yeh zyada hai", "yesno no «nahi»"),
    ("en", "Not bad at all.", "not not «Not»"),
    ("en", "We never said that.", "not not «never»"),
    ("en", "I won't sign without a stamp.", "not not «won't» · not not «without»"),
    ("en", "Okay, but only for this month.", "yesno not_yet «Okay, but»"),
    ("en", "Sure, send me the contract.", "yesno yes «Sure»"),
    ("en", "We'll see.", "yesno not_yet «We'll see»"),
    ("en", "I like the first one.", ""),
    ("en", "👍 Yes! 9,000 riyals.", "yesno yes «Yes» · amount 9000 riyal «9,000 riyals»"),
    ("en", "He said \"fifteen\", didn't he?", "number 15 «fifteen» 15 · not not «didn't»"),
    ("ar", "ما قلت كذا أبدا.", "not not «ما»"),
    ("ar", "مو موافق على السعر.", "not not «مو»"),
    ("ar", "لن نوقع بدون ضمان.", "not not «لن» · not not «بدون»"),
    ("ar", "ما شاء الله، شغل حلو.", ""),
    ("ar", "إيه أكيد، أرسل العقد.", "yesno yes «إيه»"),
    ("ar", "تمام، بس لهذا الشهر.", "yesno not_yet «تمام، بس»"),
    ("ar", "الف مبروك على المشروع.", ""),
    ("ar", "لا تنسى الموعد.", "not not «لا»"),
    ("ar", "لا بأس، نكمل بكرة.", "not not «لا» · + day tomorrow «بكرة»"),
    ("ur", "میں نے یہ نہیں کہا۔", "not not «نہیں»"),
    ("ur", "بغیر رسید کے نہیں۔", "not not «بغیر» · not not «نہیں»"),
    ("ur", "جی، بھیج دیں۔", ""),
    ("ur", "بالکل نہیں۔", "not not «نہیں»"),
    ("ur", "دیکھتے ہیں۔", "yesno not_yet «دیکھتے ہیں»"),
    ("ur-Latn", "bilkul nahi", "not not «nahi»"),
    ("ur-Latn", "dekhte hain", "yesno not_yet «dekhte hain»"),
];

/// Lines the shared reader once read as another value, or as one value today and none tomorrow. A wrong one here is a wrong
/// price or day on the screen.
const ONCE_WRONG: Rows = &[
    ("ar", "لست موافق", "not not «لست»"),
    ("ur", "اسی ہفتے کریں گے", ""),
    ("en", "Be here at 24:00", "time 0:00 «24:00»"),
    ("en", "Five-zero percent", "percent 50 «Five-zero percent» 50%"),
    ("en", "Five-zero", "number 50 «Five-zero» 50"),
    ("en", "From SAR 4,000 to 5,000 now", "amount 4000 SAR low «SAR 4,000» · amount 5000 SAR high «5,000» SAR 5,000"),
    ("ar", "الساعة السابعة", "time 7:00 «الساعة السابعة»"),
    ("ar", "الساعة الثانية عشرة", "time 0:00 «الساعة الثانية عشرة»"),
    ("ar", "الخامس عشر من شهر يناير", "date 15.1 «الخامس عشر من شهر يناير»"),
    ("ar", "التسليم بعد أسبوعان", "+ duration 2 week «أسبوعان»"),
    ("ur", "یکم دسمبر", "date 1.12 «یکم دسمبر»"),
    ("ur-Latn", "chaar log aaye", "+ number 4 «chaar» 4"),
    ("ur-Latn", "chhay log aaye", "number 6 «chhay» 6"),
    ("ur-Latn", "chhe log aaye", "number 6 «chhe» 6"),
    ("ur-Latn", "chhey log aaye", "number 6 «chhey» 6"),
    ("ur-Latn", "saat log aaye", "number 7 «saat» 7"),
    ("ur-Latn", "aath log aaye", "number 8 «aath» 8"),
    ("ur-Latn", "unnis log aaye", "+ number 19 «unnis» 19"),
    ("ur-Latn", "bess log aaye", "+ number 20 «bess» 20"),
    ("ur-Latn", "baais log aaye", "+ number 22 «baais» 22"),
    ("ur-Latn", "chappan log aaye", "+ number 56 «chappan» 56"),
    ("ur-Latn", "chhappan log aaye", "+ number 56 «chhappan» 56"),
    ("ur-Latn", "saatth log aaye", "number 60 «saatth» 60"),
    ("ur-Latn", "satar log aaye", "number 70 «satar» 70"),
    ("ur-Latn", "dhaai log aaye", "number 2.5 «dhaai» 2.5"),
];

fn check(rows: Rows) {
    let names = names();
    let mut wrong = Vec::new();
    for (lang, text, wanted) in rows {
        let words = words(text, &[]);
        let line = HeardLine { words: &words, ..heard(text, lang) };
        let (shown, facts) = finished(&line, &names);
        assert_eq!(shown.text, names.write(text, lang), "the words of the screen are those of the list");
        assert_eq!(shown.names, shown.text != *text);
        let mut got = Vec::new();
        for (held, fact) in facts.iter().zip(alone(&line, facts.clone())) {
            assert_eq!((state(held), held.ears, held.tries, held.readings.len()), ("held", Some(1), Some(0), 1), "{text}");
            let place = at(&shown.text, held.in_shown);
            let button = &held.readings[0].text;
            let clear = if state(&fact) == "clear" { "+ " } else { "" };
            assert!(
                clear.is_empty() || !matches!(fact.kind.as_str(), "not" | "yesno" | "name" | "date" | "time"),
                "one ear is not enough: {text}"
            );
            let button = if *button == place { String::new() } else { format!(" {button}") };
            got.push(format!("{clear}{}{button}", row(held, &shown.text)));
        }
        if got.join(" · ") != *wanted {
            wrong.push(format!("{lang} {text}\n  wanted {wanted}\n  got    {}", got.join(" · ")));
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
}

#[test]
fn values() {
    check(VALUES);
}

#[test]
fn dates_and_times() {
    check(DATES_AND_TIMES);
}

#[test]
fn ranges() {
    check(RANGES);
}

#[test]
fn names_of_the_list() {
    check(NAMES);
}

#[test]
fn yes_no_and_not() {
    check(YES_NO_NOT);
}

#[test]
fn what_was_once_wrong() {
    check(ONCE_WRONG);
}

#[test]
fn there_are_at_least_150_lines() {
    assert!([VALUES, DATES_AND_TIMES, RANGES, NAMES, YES_NO_NOT].iter().map(|t| t.len()).sum::<usize>() >= 150);
}

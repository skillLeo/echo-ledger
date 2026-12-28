//! What one wrong engine must never bring to the screen (EL-Quality's review of the lines, 25 December 2026): each wrong
//! translation asks a second engine at least, and the right one goes through at once. All sentences are invented.

use madad_core::names::NameList;
use madad_translate::{fault, suspicion};

/// line, from, to, a right translation, a wrong one.
type Row = (&'static str, &'static str, &'static str, &'static str, &'static str);

/// Every right one shown at once, every wrong one marked as `what`.
#[track_caller]
fn marked(what: &str, rows: &[Row]) {
    let none = NameList::new(&[]);
    let mut bad = Vec::new();
    for (line, from, to, right, wrong) in rows {
        if let Some(why) = suspicion(line, None, right, from, to, &none) {
            bad.push(format!("right, but {why}: {line} | {right}"));
        }
        let found = fault(line, None, wrong, from, to, &none);
        if found != Some(what) {
            bad.push(format!("wrong, but {found:?}: {line} | {wrong}"));
        }
    }
    assert!(bad.is_empty(), "{}\n{}", bad.len(), bad.join("\n"));
}

/// Every wrong one asks a second engine.
#[track_caller]
fn asked(rows: &[(&str, &str, &str, &str)]) {
    let none = NameList::new(&[]);
    let through: Vec<_> = rows.iter().filter(|(line, from, to, wrong)| suspicion(line, None, wrong, from, to, &none).is_none()).collect();
    assert!(through.is_empty(), "{} go through at once\n{through:#?}", through.len());
}

#[track_caller]
fn at_once(rows: &[(&str, &str, &str, &str)]) {
    let none = NameList::new(&[]);
    let kept: Vec<_> = rows.iter().filter_map(|row| suspicion(row.0, None, row.3, row.1, row.2, &none).map(|why| (why, row))).collect();
    assert!(kept.is_empty(), "{} right ones are held back\n{kept:#?}", kept.len());
}

/// "Not more than 5,000" and "we won't pay more than 5,000" are "5,000 at most": the "not" belongs to the limit there, so a translation
/// may say it without one. It never stands for the "not" of another part of the line.
#[test]
fn the_not_of_a_limit_is_the_limit() {
    marked(
        "not",
        &[
            ("ما ندفع أكثر من 5,000 ريال", "ar", "en", "We pay at most 5,000 riyals", "We pay more than 5,000 riyals"),
            ("مو أكثر من أسبوعين", "ar", "ur", "زیادہ سے زیادہ دو ہفتے", "دو ہفتے سے زیادہ"),
            ("ما نقدر نسلم، ما ياخذ أكثر من أسبوع", "ar", "en", "We can't deliver, it takes a week at most", "We can deliver, it takes a week at most"),
            ("رقم 5,000 ریال سے زیادہ نہیں ہے", "ur", "en", "The amount is at most 5,000 riyals", "The amount is more than 5,000 riyals"),
            ("raqam 5000 se zyada nahi hai", "ur-Latn", "en", "The amount is 5,000 at most", "The amount is more than 5,000"),
            ("We can't give more than two weeks", "en", "ur-Latn", "hum zyada se zyada do haftay de sakte hain", "hum do haftay se zyada de sakte hain"),
            ("We will not pay, the amount is at most 5,000", "en", "ar", "ما راح ندفع، المبلغ 5,000 كحد أقصى", "سندفع، المبلغ لا يزيد عن 5,000"),
            ("We don't agree, not more than 5,000", "en", "ar", "ما نوافق، 5,000 كحد أقصى", "نوافق، 5,000 كحد أقصى"),
            ("We can't deliver, it takes at least 10 days", "en", "ur", "ہم ڈیلیور نہیں کر سکتے، 10 دن سے کم نہیں لگیں گے", "ہم ڈیلیور کر سکتے ہیں، 10 دن سے کم نہیں لگیں گے"),
        ],
    );
    at_once(&[
        ("The amount is not more than 5,000 riyals", "en", "ar", "المبلغ 5,000 ريال كحد أقصى"),
        ("The amount is not more than 5,000 riyals", "en", "ur", "رقم 5,000 ریال سے زیادہ نہیں ہے"),
        ("It takes no less than 10 days", "en", "ar", "يستغرق على الأقل 10 أيام"),
        ("It takes no less than 10 days", "en", "ur", "10 دن سے کم نہیں لگتے"),
        ("المبلغ لا يقل عن 5,000 ريال", "ar", "en", "The amount is at least 5,000 riyals"),
        ("We pay no more than 5,000 riyals", "en", "ar", "ما ندفع أكثر من 5,000 ريال"),
    ]);
    asked(&[
        ("The amount is not more than 5,000 riyals", "en", "ar", "المبلغ أكثر من 5,000 ريال"),
        ("المبلغ لا يقل عن 5,000 ريال", "ar", "en", "The amount is less than 5,000 riyals"),
        ("المبلغ لا يقل عن 5,000 ريال", "ar", "en", "The amount is at most 5,000 riyals"),
        // two limits, and only one of them is still there
        ("ما ندفع أكثر من 5,000 وما ننتظر أكثر من أسبوع", "ar", "en", "We pay at most 5,000 and wait more than a week"),
    ]);
}

/// The Gulf's "ما" is a "not" beside "all", "how" and "anything" too: they stand in the line in words of their own.
#[test]
fn ma_is_not_a_what_because_of_all_or_how() {
    marked(
        "not",
        &[
            ("ما دفعنا كل شي", "ar", "en", "We haven't paid for everything", "We paid for everything"),
            ("ما نوافق على كل الشروط", "ar", "en", "We don't agree to all the terms", "We agree to all the terms"),
            ("ما أعرف كيف أركبها", "ar", "en", "I don't know how to install it", "I know how to install it"),
            ("ما وصلتنا كل الصناديق", "ar", "en", "We didn't get all the boxes", "We got all the boxes"),
            ("ما أعرف كم يكلف التركيب", "ar", "en", "I don't know how much the installation costs", "I know how much the installation costs"),
            ("ما عجبني اللي أرسلته أمس", "ar", "ur", "جو آپ نے کل بھیجا مجھے پسند نہیں آیا", "جو آپ نے کل بھیجا مجھے پسند آیا"),
            ("I didn't change anything", "en", "ar", "ما غيرت شي", "غيرت كل شي"),
            ("ما قلت له شي", "ar", "en", "I didn't tell him anything", "I told him everything"),
            ("We paid for everything", "en", "ar", "دفعنا كل شي", "ما دفعنا كل شي"),
            ("All the boxes arrived", "en", "ar", "وصلت كل الصناديق", "ما وصلت كل الصناديق"),
        ],
    );
    // and where it is a "what", it stays one
    at_once(&[
        ("هذا ما قلته لك أمس", "ar", "en", "That is what I told you yesterday"),
        ("What did you say?", "en", "ar", "ما الذي قلته؟"),
        ("Send me whatever you have", "en", "ar", "أرسل لي ما عندك"),
        ("خذ كل ما تحتاجه", "ar", "en", "Take everything you need"),
    ]);
}

#[test]
fn nobody_is_a_no() {
    marked(
        "not",
        &[
            ("محد وافق على السعر", "ar", "en", "Nobody agreed to the price", "They agreed to the price"),
            ("ماحد اتصل فيني", "ar", "en", "Nobody called me", "Somebody called me"),
            ("ومحد دفع للحين", "ar", "en", "And nobody has paid yet", "And everybody has paid"),
            ("محد دفع للحين", "ar", "ur", "ابھی تک کسی نے پیسے نہیں دیے", "سب نے پیسے دے دیے"),
            ("ولا واحد منهم دفع", "ar", "en", "None of them paid", "One of them paid"),
            ("No one is at the office", "en", "ar", "محد في المكتب", "كلهم في المكتب"),
        ],
    );
    asked(&[("Everyone agreed", "en", "ar", "محد وافق")]);
}

/// "ما هو" with any word that says how something is, also one that no list knows. In front of a thing it asks for it.
#[test]
fn it_is_not() {
    marked(
        "not",
        &[
            ("العقد ما هو ملغي", "ar", "en", "The contract isn't cancelled", "The contract is cancelled"),
            ("المكيف ما هو شغال", "ar", "en", "The air conditioner isn't working", "The air conditioner is working"),
            ("السعر ما هو غالي", "ar", "en", "The price isn't high", "The price is high"),
            ("هو ما هو راضي عن الشغل", "ar", "en", "He isn't happy with the work", "He is happy with the work"),
            ("الألوان ما هي متناسقة", "ar", "en", "The colours don't match", "The colours match"),
            ("الباب ماهو مقفول", "ar", "en", "The door isn't locked", "The door is locked"),
            ("العقد ما هو موقع", "ar", "ur", "معاہدے پر دستخط نہیں ہوئے", "معاہدے پر دستخط ہو گئے ہیں"),
        ],
    );
    at_once(&[
        ("ما هو السعر النهائي؟", "ar", "en", "What is the final price?"),
        ("ما هو سعر الموقع", "ar", "en", "What is the price of the website"),
        ("ما هي أسعاركم", "ar", "en", "What are your prices"),
        ("ماهو السعر؟", "ar", "en", "What is the price?"),
        ("ما هو بالضبط؟", "ar", "en", "What is it exactly?"),
        ("What is your name?", "en", "ar", "ما هو اسمك؟"),
        // Without a "what" on the other side
        ("ما هو وقت الاجتماع؟", "ar", "en", "When is the meeting?"),
        ("When is the meeting?", "en", "ar", "ما هو وقت الاجتماع؟"),
        ("ما هو عنوانكم؟", "ar", "en", "Where is your office?"),
        ("قل لي ما هو. ممتاز", "ar", "en", "Tell me which one. Great"),
    ]);
}

#[test]
fn a_word_with_un_is_a_not() {
    marked(
        "not",
        &[
            ("السعر غير شامل الضريبة", "ar", "en", "The price doesn't include tax", "The price includes tax"),
            ("العقد غير موقع", "ar", "en", "The contract isn't signed", "The contract is signed"),
            ("الضمان غير ساري", "ar", "en", "The warranty isn't valid", "The warranty is valid"),
            ("الأرقام غير دقيقة", "ar", "en", "The numbers aren't accurate", "The numbers are accurate"),
        ],
    );
    at_once(&[
        ("السعر غير شامل الضريبة", "ar", "en", "The price excludes tax"),
        ("العقد غير موقع", "ar", "en", "The contract is unsigned"),
    ]);
}

/// In Arabic "غير" is a "not" and also "change it". "ممنوع", "I doubt" and the "ni" of Roman Urdu say "not" too.
#[test]
fn words_that_are_only_sometimes_a_not() {
    asked(&[
        ("غير السعر لو سمحت", "ar", "en", "The price isn't right, please"),
        ("I doubt they'll pay", "en", "ar", "أكيد بيدفعون"),
        ("ڈاکٹر نے سفر کی اجازت دے دی ہے", "ur", "en", "The doctor has forbidden travel"),
        ("main kal ni aa sakta", "ur-Latn", "en", "I can come tomorrow"),
    ]);
    at_once(&[
        ("main kal ni aa sakta", "ur-Latn", "en", "I can't come tomorrow"),
        ("التدخين ممنوع هنا", "ar", "en", "Smoking is not allowed here"),
        ("الجو هناك أبرد مما هو عليه هنا", "ar", "en", "The weather there is colder than it is here"),
        ("ما مدى سوء الوضع؟", "ar", "en", "How bad is the situation?"),
        ("There is no doubt", "en", "ar", "لا شك في ذلك"),
    ]);
}

/// "The terms" are no "we accept the terms".
#[test]
fn a_harmless_word_lets_no_agreement_in() {
    asked(&[
        ("أرسل لي الشروط", "ar", "en", "I accept the terms"),
        ("This is for the client", "en", "ar", "موافقين، هذا للعميل"),
        ("Let's go over the terms", "en", "ur", "ہمیں شرائط منظور ہیں"),
        ("الاجتماع تم أمس", "ar", "en", "We agreed at the meeting yesterday"),
        ("The final price comes tomorrow", "en", "ar", "وافقنا على السعر، يجي بكرة"),
        ("مناسب قیمت بتائیں", "ur", "en", "We accept, tell us the price"),
        ("deal pe baat karni hai", "ur-Latn", "en", "We agree to the deal"),
        ("نحتاج نراجع الاتفاق", "ar", "en", "We agree, we need to review it"),
        ("معاہدہ ابھی پڑھنا ہے", "ur", "en", "We agree, but I still have to read it"),
    ]);
}

#[test]
fn a_yes_at_the_beginning_is_a_yes() {
    asked(&[
        ("خلني أشوف الجدول", "ar", "en", "Sure, let me look at the schedule"),
        ("بنشوف الموضوع", "ar", "en", "Of course, we'll look into it"),
        ("سوچتا ہوں اس بارے میں", "ur", "en", "Will do, I'll think about it"),
        ("I'll ask my partner", "en", "ar", "تم، بسأل شريكي"),
        ("Let me check the numbers", "en", "ar", "أكيد، خلني أراجع الأرقام"),
        ("I'll have to ask my partner", "en", "ur", "جی ضرور، مجھے اپنے پارٹنر سے پوچھنا ہوگا"),
        ("main abba se poochta hoon", "ur-Latn", "ar", "أبشر، بسأل أبوي"),
        ("بسأل المدير", "ar", "ur", "بالکل، میں مینیجر سے پوچھتا ہوں"),
        ("Good, let me think about it", "en", "ar", "نعم، خلني أفكر"),
        ("Okay, so the price is 500", "en", "ar", "نعم، السعر 500"),
        ("inshallah dekhte hain", "ur-Latn", "ar", "إن شاء الله، أبشر"),
        ("The design looks great, but I'm not sure", "en", "ur", "جی ہاں، ڈیزائن اچھا ہے لیکن مجھے یقین نہیں"),
    ]);
    at_once(&[
        ("أكيد، بكرة أرسلها", "ar", "en", "Sure, I'll send it tomorrow"),
        ("Right, that's the address", "en", "ar", "نعم، هذا العنوان"),
        ("أوافقك الرأي", "ar", "en", "I agree with you"),
        ("The car is outside", "en", "ar", "السيارة برا، صح؟"),
        ("I'm not sure about the colour", "en", "ar", "مو متأكد من اللون"),
        ("The work is done", "en", "ur", "کام مکمل ہے"),
    ]);
}

#[test]
fn what_has_ended_is_not_cancelled() {
    asked(&[
        ("الاجتماع انتهى", "ar", "en", "The meeting is cancelled"),
        ("The meeting is over", "en", "ar", "الاجتماع ملغي"),
        ("میٹنگ ختم ہو گئی", "ur", "en", "The meeting is cancelled"),
        ("meeting khatam ho gayi", "ur-Latn", "en", "The meeting was cancelled"),
        ("The call ended", "en", "ur", "کال کینسل ہو گئی"),
    ]);
    at_once(&[("الاجتماع انتهى", "ar", "en", "The meeting is over"), ("The call ended", "en", "ur", "کال ختم ہو گئی")]);
}

/// A question about it is lost as well as a statement.
#[test]
fn what_is_only_asked_about_is_lost_too() {
    marked(
        "cancelled",
        &[
            ("هل ألغيتم الطلب؟", "ar", "en", "Did you cancel the order?", "Did you receive the order?"),
            ("هل ألغيتم الاجتماع؟", "ar", "en", "Did you cancel the meeting?", "Did you postpone the meeting?"),
            ("السعر كان عالي وألغيته", "ar", "en", "The price was high and I cancelled it", "The price was high and I paid it"),
            ("Did you cancel the order?", "en", "ur", "کیا آپ نے آرڈر منسوخ کیا؟", "کیا آپ نے آرڈر بھیجا؟"),
        ],
    );
    marked(
        "agreed",
        &[
            ("Do you agree to the price?", "en", "ar", "هل توافق على السعر؟", "هل تعرف السعر؟"),
            ("هل وافقتم على السعر؟", "ar", "en", "Did you agree to the price?", "Did you see the price?"),
        ],
    );
}

/// A second sentence that nobody said.
#[test]
fn a_sentence_too_many_asks_a_second_engine() {
    asked(&[("الجو حار اليوم", "ar", "en", "The weather is hot today. We will pay the full amount tomorrow.")]);
    let (line, live) = ("الجو حار اليوم وايد والله", "The weather is really hot today");
    let answer = "The weather is really hot today, we will pay the full amount for the new website tomorrow";
    assert_eq!(suspicion(line, Some(live), answer, "ar", "en", &NameList::new(&[])), Some("length"));
    at_once(&[("تمام، شكرا", "ar", "en", "Okay. Thank you."), ("Thanks. See you.", "en", "ar", "شكرا، أشوفك على خير")]);
}

/// To want an agreement is not to have one, and "it works for us" binds as much as "we agree".
#[test]
fn an_agreement_that_is_only_wanted_asks_a_second_engine() {
    asked(&[
        ("نبي نتفق على السعر", "ar", "en", "We agreed on the price"),
        ("لازم نتفق على السعر قبل", "ar", "en", "We have agreed on the price"),
        ("ہم قیمت طے کرنا چاہتے ہیں", "ur", "en", "We have agreed on the price"),
        ("We want to agree on the price", "en", "ar", "اتفقنا على السعر"),
        ("We want to agree on the price", "en", "ur", "ہم قیمت پر متفق ہو گئے ہیں"),
        ("ما هو السعر النهائي؟", "ar", "en", "The final price works for us."),
        ("The price is still high", "en", "ar", "السعر يناسبنا"),
        ("السعر عالي شوي", "ar", "en", "We're happy with the price"),
    ]);
    at_once(&[
        ("نبي نتفق على السعر", "ar", "en", "We want to agree on the price"),
        ("ہم قیمت طے کرنا چاہتے ہیں", "ur", "en", "We want to agree on the price"),
        ("We want to agree on the price", "en", "ar", "نبي نتفق على السعر"),
        ("السعر يناسبنا", "ar", "en", "The price works for us"),
        ("اتفقنا على السعر", "ar", "en", "We agreed on the price"),
        ("إيه، مجلس الإدارة اعتمده", "ar", "en", "Yes, the board approved it"),
        ("موافقين على السعر", "ar", "en", "The price works for us"),
        ("نقدر الاثنين؟", "ar", "en", "Does Monday work for us?"),
        // The line says that it suits them, in words that are no agreement.
        ("هالوقت تناسبني", "ar", "en", "It works for me"),
        ("We'll take it", "en", "ar", "بأكد لك"),
        ("That is fine for us.", "en", "ar", "هذا يناسبنا."),
        ("That is fine for us.", "en", "ar", "هذا مناسب لنا."),
        ("Monday is okay for me.", "en", "ur", "پیر مجھے مناسب ہے۔"),
    ]);
}

/// "ما هي" at the beginning of a question is a "what", also in front of a word that no list knows. Behind the thing it
/// speaks of it is a "not".
#[test]
fn a_question_with_what_is_no_not() {
    at_once(&[
        ("ما هي أوقات الدوام؟", "ar", "en", "What are the working hours?"),
        ("ما هي أوقات الدوام؟", "ar", "ur", "کام کے اوقات کیا ہیں؟"),
        ("طيب، ما هي متطلبات التسجيل؟", "ar", "en", "Okay, what are the registration requirements?"),
        ("What are the working hours?", "en", "ar", "ما هي أوقات الدوام؟"),
        ("طيب ما هي متطلبات التسجيل؟", "ar", "en", "Okay, what are the registration requirements?"),
        ("ما هي مشكلتكم؟", "ar", "en", "What is your problem?"),
        ("ما هي أوقات الدوام؟ ما أعرفها", "ar", "en", "What are the working hours? I don't know them"),
        ("ما هو عند المدير", "ar", "en", "It's not with the manager"),
        ("العقد ما هو جاهز؟", "ar", "en", "Isn't the contract ready?"),
        ("ما هو جاهز؟", "ar", "en", "Isn't it ready?"),
        // The translation asks without a "what": at the beginning, behind a mark, and before "the hours of the office".
        ("ما هي أوقات دوامكم؟", "ar", "en", "When are you open?"),
        ("طيب، ما هي أوقات دوامكم؟", "ar", "en", "Okay, when are you open?"),
        ("طيب ما هي ساعات العمل؟", "ar", "en", "Okay, when are you open?"),
    ]);
    asked(&[
        ("ما هي أوقات الدوام؟", "ar", "en", "Those aren't the working hours."),
        ("العقد ما هو جاهز؟", "ar", "en", "Is the contract ready?"),
        ("ما هو جاهز؟", "ar", "en", "Is it ready?"),
        ("ما هي أوقات الدوام؟ ما أعرفها", "ar", "en", "What are the working hours? I know them"),
        ("ما هو عند المدير", "ar", "en", "It's with the manager"),
    ]);
}

/// Urdu says "not" with "نا" in front of the word, too.
#[test]
fn unacceptable_is_a_not_in_urdu() {
    marked(
        "not",
        &[
            ("یہ شرط ناقابل قبول ہے", "ur", "en", "This condition is not acceptable", "This condition is acceptable"),
            ("کام ابھی نامکمل ہے", "ur", "en", "The work is not complete yet", "The work is complete now"),
        ],
    );
    asked(&[
        ("یہ رقم ناکافی ہے", "ur", "en", "This amount is enough"),
        ("yeh shart naqabil e qabool hai", "ur-Latn", "en", "This condition is acceptable"),
        ("The work is barely finished", "en", "ar", "الشغل خلص"),
        ("التقرير ناقص", "ar", "en", "The report is complete"),
    ]);
    at_once(&[("یہ شرط ناقابل قبول ہے", "ur", "en", "This condition is unacceptable")]);
}

/// A question that comes back as a promise, "only" that is lost, money that nobody spoke of.
#[test]
fn what_costs_more_than_a_second_asks_a_second_engine() {
    asked(&[
        ("أقدر أرد عليك بكرة؟", "ar", "en", "I will answer you tomorrow."),
        ("Can we start on Monday?", "en", "ur", "ہم پیر کو شروع کریں گے۔"),
        ("بس الدور الأول", "ar", "en", "The first floor"),
        ("نشوفك يوم الاثنين", "ar", "en", "See you on Monday and we'll pay all of it"),
        ("See you on Monday", "en", "ar", "نشوفك الاثنين ونوقع العقد"),
        ("See you on Monday", "en", "ar", "نشوفك الاثنين مع العقد"),
        ("نشوفك يوم الاثنين", "ar", "en", "See you on Monday with the contract"),
        ("مو مشكلة، نكمل بكرة", "ar", "en", "It's a problem, we'll go on tomorrow"),
        ("هذا ما يصير هالأسبوع", "ar", "en", "This will happen this week"),
    ]);
    at_once(&[
        ("أقدر أرد عليك بكرة؟", "ar", "en", "Can I answer you tomorrow?"),
        ("Can we start on Monday?", "en", "ur", "کیا ہم پیر کو شروع کر سکتے ہیں؟"),
        ("بس الدور الأول", "ar", "en", "Only the first floor"),
        ("أقدر أرد عليك بكرة؟", "ar", "en", "Can I answer you tomorrow"),
        ("بس، ما أقدر أجي", "ar", "en", "But I can't come"),
        ("بس، تعبت", "ar", "en", "Enough, I'm tired"),
        ("بس، تعبت", "ar", "en", "Stop, I'm tired"),
        ("بس الوقت ضيق", "ar", "en", "However, the time is short"),
        ("كم سعر المتر؟", "ar", "en", "How much is a metre?"),
        ("بكم هذا؟", "ar", "en", "What does this cost?"),
        ("مو مشكلة، نكمل بكرة", "ar", "en", "No problem, we'll go on tomorrow"),
        ("هذا ما يصير هالأسبوع", "ar", "en", "This won't happen this week"),
        ("كم أسعاركم؟", "ar", "en", "What do you charge, what are the prices?"),
        ("هيدفعوا الاثنين", "ar", "en", "They will pay on Monday"),
        ("It is $500 a month", "en", "ar", "المبلغ 500 دولار في الشهر"),
        ("بعنا السيارة", "ar", "en", "We sold the car"),
        ("يستاهل التعب", "ar", "en", "It's worth the effort"),
        ("اتفقنا", "ar", "en", "We agreed"),
    ]);
}

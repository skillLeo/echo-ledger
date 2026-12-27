//! What the sixty lines of madad-record's tests/six_ways.rs found: an "if" that became a "because", an "only" in front of a number that got
//! lost, and a "zero" of a number that stood for a lost "not". Each in its languages, with right ones beside them.

mod common;

use madad_core::names::NameList;
use madad_translate::{certain, fault};

/// From, to, the line, a right translation, a wrong one, and the group that says so.
const ROWS: &[(&str, &str, &str, &str, &str, &str)] = &[
    ("en", "ar", "If Hassan agrees, we start.", "إذا وافق حسن، نبدأ.", "لأن حسن موافق، نبدأ.", "if"),
    ("ur", "ar", "اگر حسن راضی ہیں تو ہم شروع کریں گے۔", "إذا حسن موافق، بنبدأ.", "بما أن حسن موافق، بنبدأ.", "if"),
    ("en", "ur", "If Hassan agrees, we will start.", "اگر حسن راضی ہیں تو ہم شروع کریں گے۔", "چونکہ حسن راضی ہیں تو ہم شروع کریں گے۔", "if"),
    ("ar", "ur", "إذا حسن موافق، بنبدأ.", "اگر حسن راضی ہیں تو ہم شروع کریں گے۔", "چونکہ حسن راضی ہیں تو ہم شروع کریں گے۔", "if"),
    ("ar", "en", "لأن حسن موافق، بنبدأ.", "Because Hassan agrees, we will start.", "If Hassan agrees, we will start.", "if"),
    ("ur", "en", "چونکہ حسن راضی ہیں تو ہم شروع کریں گے۔", "Since Hassan agrees, we will start.", "If Hassan agrees, we will start.", "if"),
    ("en", "ur", "If you order today, the price stays.", "اگر آپ آج آرڈر کریں تو قیمت یہی رہے گی۔", "آپ نے آج آرڈر کیا، قیمت یہی رہے گی۔", "if"),
    ("ar", "ur", "إذا طلبتوا اليوم، السعر يبقى.", "اگر آپ نے آج آرڈر کیا تو قیمت یہی رہے گی۔", "آپ نے آج آرڈر کیا ہے، قیمت یہی رہے گی۔", "if"),
    ("ar", "en", "باقي عندنا بس ست غرف.", "We have only six rooms left.", "We have six rooms left.", "only"),
    ("ar", "ur", "ناخذ بس 850 دينار على التصميم.", "ہم ڈیزائن کے صرف 850 دینار لیتے ہیں۔", "ہم ڈیزائن کے 850 دینار لیتے ہیں۔", "only"),
    ("ar", "en", "رقم الطلب 5509، وما غيرناه.", "The order number is five five zero nine, and we didn't change it.", "The order number is five five zero nine, and we changed it.", "not"),
    // More words for a reason, and a reason that became a condition.
    ("en", "ur", "If Hassan agrees, we start.", "اگر حسن راضی ہیں تو ہم شروع کریں گے۔", "کیوں کہ حسن راضی ہے تو ہم شروع کریں گے۔", "if"),
    ("en", "ur", "If Hassan agrees, we start.", "اگر حسن راضی ہیں تو ہم شروع کریں گے۔", "چوں کہ حسن راضی ہے تو ہم شروع کریں گے۔", "if"),
    ("en", "ar", "If Hassan agrees, we start.", "إذا وافق حسن، نبدأ.", "حيث أن حسن موافق، نبدأ.", "if"),
    ("en", "ar", "Since Hassan agrees, we start.", "بما أن حسن موافق، نبدأ.", "إذا حسن موافق، نبدأ.", "if"),
    ("en", "ur", "Since Hassan agrees, we start.", "چونکہ حسن راضی ہیں، ہم شروع کرتے ہیں۔", "اگر حسن راضی ہے تو ہم شروع کریں گے۔", "if"),
    ("ar", "en", "نبدأ إذا وافق حسن.", "We start if Hassan agrees.", "So we start since Hassan agrees.", "if"),
    ("ar", "en", "عشان حسن موافق، بنبدأ.", "Because Hassan agrees, we will start.", "If Hassan agrees, we will start.", "if"),
    ("en", "ar", "As Hassan agrees, we start.", "بما أن حسن موافق، نبدأ.", "إذا وافق حسن، نبدأ.", "if"),
    ("en", "ur", "Well, as the client agrees, we start.", "اچھا، چونکہ کلائنٹ راضی ہے، ہم شروع کرتے ہیں۔", "اچھا، اگر کلائنٹ راضی ہے تو ہم شروع کرتے ہیں۔", "if"),
    ("ar", "en", "إذا حسن موافق، بنبدأ.", "If Hassan agrees, we will start.", "As Hassan agrees, we will start.", "if"),
    // "Tell me if" is a condition for somebody else, and "لو سمحت" without a pause behind it is "if she allowed".
    ("en", "ar", "Tell me if the owner agrees.", "قل لي إذا وافق المالك.", "قل لي لأن المالك موافق.", "if"),
    ("ar", "en", "لو سمحت البلدية، نفتح بكرة.", "If the city allows it, we open tomorrow.", "Since the city allowed it, we open tomorrow.", "if"),
    ("ar", "ur", "لو سمحت البلدية، نفتح بكرة.", "اگر بلدیہ اجازت دے تو ہم کل کھولیں گے۔", "چونکہ بلدیہ نے اجازت دی ہے، ہم کل کھولیں گے۔", "if"),
    ("ar", "en", "بما أن السعر ثابت، نوقع.", "Since the price is fixed, we sign.", "If the price is fixed, we sign.", "if"),
    ("ur", "ar", "اگر دکان کھلی ہے تو ہم آئیں گے۔", "إذا المحل مفتوح، نجي.", "حيث أن المحل مفتوح، نجي.", "if"),
    // "Never mind" and "keep in mind" ask for nothing: the "if" behind them is one.
    ("en", "ar", "Never mind, if he pays we start.", "ما عليك، إذا دفع نبدأ.", "ما عليك، دفع ونبدأ.", "if"),
    ("en", "ur", "Keep in mind, if the price rises we stop.", "یاد رکھیں، اگر قیمت بڑھی تو ہم رک جائیں گے۔", "یاد رکھیں، قیمت بڑھ رہی ہے اور ہم رک رہے ہیں۔", "if"),
    // A "that" with "and", "so" or "with" in front of it, in one word, and with its shadda.
    ("en", "ar", "If the bank agrees, tell me.", "إذا وافق البنك، قل لي.", "قل لي بأن البنك موافق.", "if"),
    ("ur", "ar", "اگر بینک مان جائے تو مجھے بتائیں۔", "إذا وافق البنك، قل لي.", "قل لي بأن البنك موافق.", "if"),
    ("en", "ar", "If the bank agrees, tell me.", "إذا وافق البنك، قل لي.", "قل لي أنّ البنك موافق.", "if"),
    ("en", "ar", "If the shop is open, we come.", "إذا المحل مفتوح، نجي.", "أعتقد المحل مفتوح وأن نجي.", "if"),
    ("en", "ar", "If the shop is open, we come.", "إذا المحل مفتوح، نجي.", "المحل مفتوح فأن نجي جيد.", "if"),
    // "So", "then" and "that" are no "if".
    ("ar", "en", "إذا هو موافق، نبدأ.", "If he agrees, we start.", "He agrees, so we start.", "if"),
    ("ar", "en", "إذا هو موافق، نبدأ.", "If he agrees, we start.", "He agrees, then we start.", "if"),
    ("ur", "en", "اگر وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "If they agree, we start.", "They agree, so we start.", "if"),
    ("en", "ur", "If he agrees, we start.", "اگر وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "if"),
    ("ar", "ur", "إذا هو موافق، نبدأ.", "اگر وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "if"),
    ("en", "ar", "If he agrees, we start.", "إذا وافق، نبدأ.", "قال أنه موافق أن نبدأ.", "if"),
    ("ur", "ar", "اگر وہ راضی ہیں تو ہم شروع کرتے ہیں۔", "إذا وافقوا، نبدأ.", "اتفقنا أن نبدأ.", "if"),
    // "At", "for", "کو" and "بعد" are no "until".
    ("ar", "en", "المحل مفتوح لين الساعة 5.", "The shop is open until 5.", "The shop is open at 5.", "until"),
    ("ur", "en", "دکان 5 بجے تک کھلی ہے۔", "The shop is open until 5.", "The shop is open at 5.", "until"),
    ("en", "ur", "The offer is good until Friday.", "یہ پیشکش جمعہ تک ہے۔", "یہ پیشکش جمعہ کو ہے۔", "until"),
    ("ar", "ur", "العرض ساري لين الجمعة.", "یہ پیشکش جمعہ تک ہے۔", "یہ پیشکش جمعہ کو ہے۔", "until"),
    ("en", "ar", "The offer is good until Friday.", "العرض ساري لغاية الجمعة.", "العرض ساري بعد الجمعة.", "until"),
    ("ur", "ar", "یہ پیشکش جمعہ تک ہے۔", "العرض ساري لغاية الجمعة.", "العرض ساري بعد الجمعة.", "until"),
    ("ar", "en", "العرض ساري لين الجمعة.", "The offer is good until Friday.", "The offer is good for Friday.", "until"),
    // The zeros of a number, however many.
    ("ar", "en", "الرقم 1000، وما غيرناه.", "The number is one triple zero, and we didn't change it.", "The number is one triple zero, and we changed it.", "not"),
    ("ar", "en", "الرقم 1100، وما غيرناه.", "The number is eleven double zero, and we didn't change it.", "The number is eleven double zero, and we changed it.", "not"),
    ("ar", "en", "رقم الطلب 5500، وما غيرناه.", "The order number is five five zero zero, and we didn't change it.", "The order number is five five zero zero, and we changed it.", "not"),
    ("ar", "en", "الرقم 5000، وما غيرناه.", "The number is five zero zero zero, and we didn't change it.", "The number is five, zero, zero, zero, and we changed it.", "not"),
    ("ar", "en", "النسبة 0.5، وما غيرناها.", "The rate is zero point five, and we didn't change it.", "The rate is zero point five, and we changed it.", "not"),
    // An "only" behind the number, before an "about", and the English "just".
    ("ar", "en", "عندنا ست غرف بس.", "We have only six rooms.", "We have six rooms.", "only"),
    ("ar", "en", "ندفع بس حوالي 500 ريال.", "We only pay about 500 riyals.", "We pay about 500 riyals.", "only"),
    ("ar", "ur", "عندنا ست غرف بس، والباقي محجوز.", "ہمارے پاس صرف چھ کمرے ہیں، باقی بک ہیں۔", "ہمارے پاس چھ کمرے ہیں، باقی بک ہیں۔", "only"),
    ("en", "ar", "We have just six rooms.", "عندنا بس ست غرف.", "عندنا ست غرف.", "only"),
    ("en", "ar", "Just six rooms are left.", "باقي بس ست غرف.", "باقي ست غرف.", "only"),
    ("ar", "en", "الاجتماع بس 30 دقيقة.", "The meeting is only 30 minutes.", "The meeting is 30 minutes.", "only"),
];

#[test]
fn a_condition_an_only_and_a_not_are_not_lost() {
    let names = NameList::new(&[]);
    let mut bad = Vec::new();
    for (from, to, line, right, wrong, what) in ROWS {
        for (text, must) in [(right, None), (wrong, Some(*what))] {
            let is = fault(line, None, text, from, to, &names);
            bad.extend((is != must).then(|| format!("{line} | {text}: {is:?}")));
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

/// The same words, where they say nothing of the kind.
#[test]
fn a_but_a_whether_and_a_real_zero_stay_right() {
    let names = NameList::new(&[]);
    let mut bad = Vec::new();
    for (from, to, line, right) in [
        ("ar", "en", "العقد جاهز، بس ثلاثة ما وقعوا.", "The contract is ready, but three did not sign."),
        ("ar", "en", "العقد جاهز بس ثلاثة ما وقعوا.", "The contract is ready but three did not sign."),
        ("ar", "en", "خمسة آلاف ريال بس.", "Just five thousand riyals."),
        ("ar", "ur", "اسأله إذا يقدر يجي.", "ان سے پوچھیں کہ کیا وہ آ سکتے ہیں۔"),
        ("en", "ur", "Ask him if he can come.", "ان سے پوچھیں، کیا وہ آ سکتے ہیں؟"),
        ("en", "ar", "If you ask me, it is because of the rain.", "إذا تسألني، هذا لأن فيه مطر."),
        ("ar", "en", "لو سمحت أرسل العقد لأن العميل ينتظر.", "Please send the contract because the client is waiting."),
        ("en", "ar", "There is no fee.", "الرسوم صفر، ما في رسوم."),
        ("ar", "en", "ما في رسوم.", "The fee is zero."),
        ("ar", "en", "ننتظر من يوم الاثنين.", "We have been waiting since Monday."),
        ("en", "ur", "If nothing has come since Monday, call me.", "اگر پیر سے کچھ نہیں آیا تو مجھے کال کریں۔"),
        ("en", "ar", "If you like, we can start.", "إذا تحب، نقدر نبدأ."),
        ("en", "ur", "Tell me if he is ready.", "بتائیں وہ تیار ہے کیا۔"),
        ("ar", "en", "المحاسب وصل بس خمسة من الشباب ما جوا.", "The accountant came, although five of the guys did not."),
        ("ar", "en", "أنا بس دقيقتين وأكون عندك.", "I will be with you in two minutes."),
        ("en", "ar", "Just one second, please.", "ثانية وحدة لو سمحت."),
        ("en", "ar", "Just five minutes, please.", "خمس دقايق لو سمحت."),
        ("en", "ar", "He just paid 500 riyals.", "هو دفع 500 ريال توه."),
        ("en", "ar", "That was just 2 days ago.", "كان هذا قبل يومين."),
        ("ar", "en", "اسأله عشان نتأكد هو جاي.", "Ask him to see if he is coming."),
        ("ar", "en", "لو سمحت، أنا هنا من 2015.", "Excuse me, I have been here since 2015."),
        ("ur", "en", "ہمیں 5 بجے کی بس۔", "The 5 o'clock bus for us."),
        ("en", "ar", "As you like, we can start.", "إذا تحب، نقدر نبدأ."),
        ("en", "ur", "We stay for three days.", "ہم تین دن تک رہیں گے۔"),
        ("ur", "en", "ہم دس مہینے تک ماہانہ دیں گے۔", "We will pay monthly for ten months."),
        ("en", "ur", "Send it by Friday.", "جمعہ تک بھیج دیں۔"),
        ("en", "ur", "Keep it for three or four days.", "تین سے چار دن تک رکھیں۔"),
        // "So" and "then".
        ("ar", "en", "إذاً نبدأ يوم الاثنين.", "So we start on Monday."),
        ("ar", "en", "إذًا، نبدأ يوم الاثنين.", "We start on Monday, then."),
        ("ar", "en", "مين المسؤول إذا؟", "Who is in charge then?"),
        ("ar", "en", "إذا، المجموع 900 درهم.", "So, the total is 900 dirhams."),
        ("ar", "ur", "إذا، المجموع 900 درهم.", "تو کل 900 درہم ہوئے۔"),
        ("en", "ar", "Do you mind if I open the window?", "تمانع أن أفتح الشباك؟"),
        ("en", "ar", "Would you mind if I open the window?", "تمانع أن أفتح الشباك؟"),
        ("ar", "en", "تمانع إذا فتحت الشباك؟", "Do you mind if I open the window?"),
        ("en", "ar", "As soon as he pays, we start.", "إذا دفع، نبدأ على طول."),
    ] {
        let is = fault(line, None, right, from, to, &names);
        bad.extend(is.map(|what| format!("{line} | {right}: {what}")));
    }
    assert!(bad.is_empty(), "{bad:#?}");
    assert!(certain("إذا حسن موافق، بنبدأ.", None, "If Hassan agrees, we will start.", "ar", "en", &names));
}

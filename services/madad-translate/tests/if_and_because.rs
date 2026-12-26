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
];

#[test]
fn a_condition_an_only_and_a_not_are_not_lost() {
    let names = NameList::new(&[]);
    for (from, to, line, right, wrong, what) in ROWS {
        assert_eq!(fault(line, None, right, from, to, &names), None, "{line} | {right}");
        assert_eq!(fault(line, None, wrong, from, to, &names), Some(*what), "{line} | {wrong}");
    }
}

/// The same words, where they say nothing of the kind.
#[test]
fn a_but_a_whether_and_a_real_zero_stay_right() {
    let names = NameList::new(&[]);
    for (from, to, line, right) in [
        ("ar", "en", "العقد جاهز، بس ثلاثة ما وقعوا.", "The contract is ready, but three did not sign."),
        ("ar", "en", "العقد جاهز بس ثلاثة ما وقعوا.", "The contract is ready but three did not sign."),
        ("ar", "en", "خمسة آلاف ريال بس.", "Just five thousand riyals."),
        ("ar", "ur", "اسأله إذا يقدر يجي.", "ان سے پوچھیں کہ کیا وہ آ سکتے ہیں۔"),
        ("en", "ur", "Ask him if he can come.", "ان سے پوچھیں، کیا وہ آ سکتے ہیں؟"),
        ("en", "ar", "If you ask me, it is because of the rain.", "إذا تسألني، هذا لأن فيه مطر."),
        ("ar", "en", "لو سمحت أرسل العقد لأن العميل ينتظر.", "Please send the contract because the client is waiting."),
        ("en", "ar", "There is no fee.", "الرسوم صفر، ما في رسوم."),
    ] {
        assert_eq!(fault(line, None, right, from, to, &names), None, "{line} | {right}");
    }
    assert!(certain("إذا حسن موافق، بنبدأ.", None, "If Hassan agrees, we will start.", "ar", "en", &names));
}

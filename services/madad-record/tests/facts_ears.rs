//! What ear 2 makes of the facts of a line.

mod facts_help;

use facts_help::{at, ear2, heard, job, names, settled_row, state, words};
use madad_core::names::{NameIn, NameList};
use madad_record::facts::{Ear2Words, HeardLine, alone, finished, with_ear2, with_late_ear2};
use madad_record::input::{HeardWord, Settled};
use madad_record::output::SecondEar;
use madad_record::record::{Ear, Fact, State};
use serde_json::{Value, json};

/// Language, ear 1, ear 2, words ear 1 was not sure of, whose words are shown and whether they agree, and the facts:
/// `checking percent 15 «15%» [15=15%(1) | 50=50%(1)]` is a state, a fact, its words on the screen, and its readings with the number
/// of ears; `-heard-shown` is what is missing.
type Rows = &'static [(&'static str, &'static str, &'static str, &'static str, &'static str, &'static [&'static str])];

const PAIRS: Rows = &[
    (
        "ar",
        "الاجتماع الساعة أربع وربع.",
        "الاجتماع الساعة أربع وعشر.",
        "",
        "Ear1",
        &["checking time 4:15 «الساعة أربع وربع» [4:15=الساعة أربع وربع(1) | 4:10=الساعة أربع وعشر(1)]"],
    ),
    (
        "ar",
        "السعر تسعة آلاف ريال.",
        "السعر 9,000 ريال.",
        "",
        "Ear1 agrees",
        &["clear amount 9000 riyal «تسعة آلاف ريال» [9000 riyal=9,000 ريال(2)]"],
    ),
    (
        "ar",
        "السعر تسعة آلاف ريال.",
        "السعر سبعة آلاف ريال.",
        "",
        "Ear1",
        &["checking amount 9000 riyal «تسعة آلاف ريال» [9000 riyal=9,000 ريال(1) | 7000 riyal=7,000 ريال(1)]"],
    ),
    (
        "ar",
        "السعر تسعة آلاف ريال.",
        "السّعرُ تِسعةُ آلافِ ريال.",
        "",
        "Ear1 agrees",
        &["clear amount 9000 riyal «تسعة آلاف ريال» [9000 riyal=9,000 ريال(2)]"],
    ),
    (
        "en",
        "This one fifty riyals.",
        "This fifty riyals.",
        "",
        "Ear1",
        &["checking amount 150 riyal «one fifty riyals» [150 riyal=150 riyals(1) | 50 riyal=50 riyals(1)]"],
    ),
    (
        "ar",
        "خالد المنصوري بيدفع خمسين بالمية.",
        "خالد المنصوري بيدفع خمستعش بالمية.",
        "",
        "Ear1",
        &[
            "clear name خالد_المنصوري =khalid «خالد المنصوري» [خالد_المنصوري=خالد المنصوري(2)]",
            "checking percent 50 «خمسين بالمية» [50=50%(1) | 15=15%(1)]",
        ],
    ),
    (
        "ar",
        "خمسة وعشرين ألف.",
        "خمسة وثلاثين ألف.",
        "",
        "Ear1",
        &["checking number 25000 «خمسة وعشرين ألف» [25000=25,000(1) | 35000=35,000(1)]"],
    ),
    (
        "ar",
        "ما نقدر نسلم يوم الخميس.",
        "نقدر نسلم يوم الخميس.",
        "",
        "Ear1",
        &["checking not not «ما نقدر» [not=ما نقدر(1) | null=نقدر(1)]", "clear weekday thursday «الخميس» [thursday=الخميس(2)]"],
    ),
    ("ar", "نعم، موافق.", "لا، موافق.", "", "Ear1", &["checking yesno yes «نعم» [yes=نعم(1) | no=لا(1)]"]),
    (
        "ar",
        "نقدر نسلم يوم الخميس.",
        "ما نقدر نسلم يوم الخميس.",
        "",
        "Ear1",
        &["checking not not «نقدر» -heard-shown [null=نقدر(1) | not=ما نقدر(1)]", "clear weekday thursday «الخميس» [thursday=الخميس(2)]"],
    ),
    (
        "ar",
        "وليد بيدفع.",
        "خالد المنصوري بيدفع.",
        "",
        "Ear1",
        &["checking name وليد =walid «وليد» [وليد=وليد(1) | خالد_المنصوري=خالد المنصوري(1)]"],
    ),
    (
        "en",
        "4 to 5 thousand riyals.",
        "4 to 9 thousand riyals.",
        "",
        "Ear1",
        &[
            "held amount 4000 riyal low «4» [4000 riyal=4,000 riyals(2)]",
            "checking amount 5000 riyal high «5 thousand riyals» [5000 riyal=5,000 riyals(1) | 9000 riyal=9,000 riyals(1)]",
        ],
    ),
    (
        "en",
        "At 3:15 on Friday.",
        "At 3:50 on Friday.",
        "",
        "Ear1",
        &["checking time 3:15 «3:15» [3:15=3:15(1) | 3:50=3:50(1)]", "clear weekday friday «Friday» [friday=Friday(2)]"],
    ),
    ("en", "Fifty percent.", "Five-zero percent.", "", "Ear1 agrees", &["clear percent 50 «Fifty percent» [50=50%(2)]"]),
    ("en", "Fifty.", "Not fifty.", "", "Ear1", &["checking number 50 «Fifty» [50=50(2) | not:not=Not fifty(1)]"]),
    ("en", "Five.", "Faiz.", "", "Ear1", &["checking number 5 «Five» [5=5(1) | null=Faiz(1)]"]),
    (
        "en",
        "I can do it, not now.",
        "I can't do it now.",
        "",
        "Ear1",
        &["checking not not «can» -heard-shown [null=can(1) | not=can't(1)]", "checking not not «not now» [not=not now(1) | null=now(1)]"],
    ),
    ("en", "I need 3 pages.", "I need pages.", "", "Ear1", &["checking number 3 «3 pages» [3=3 pages(1) | null=pages(1)]"]),
    ("en", "I need pages.", "I need 3 pages.", "", "Ear1", &["checking number 3 «pages» -heard-shown [null=pages(1) | 3=3 pages(1)]"]),
    ("en", "It is a good plan for the shop.", "The weather was nice in the park.", "", "Ear1", &[]),
    (
        "en",
        "It takes 4 to 5 weeks.",
        "It takes 4 to 9 weeks.",
        "",
        "Ear1",
        &[
            "held duration 4 week low «4» [4 week=4 weeks(2)]",
            "checking duration 5 week high «5 weeks» [5 week=5 weeks(1) | 9 week=9 weeks(1)]",
        ],
    ),
    (
        "en",
        "It's fifty.",
        "It's not fifty.",
        "",
        "Ear1",
        &["checking not not «It's» -heard-shown [null=It's(1) | not=It's not(1)]", "clear number 50 «fifty» [50=50(2)]"],
    ),
    (
        "en",
        "Khaled Al Mansouri, 5,000.",
        "Khalid Al Mansoori, 5,000.",
        "",
        "Ear1",
        &[
            "clear name Khalid_Al_Mansoori =khalid «Khalid Al Mansoori» [Khalid_Al_Mansoori=Khaled Al Mansouri(2)]",
            "clear number 5000 «5,000» [5000=5,000(2)]",
        ],
    ),
    (
        "en",
        "On Friday 5,000 riyals.",
        "5,000 riyals on Friday.",
        "",
        "Ear1",
        &["clear weekday friday «Friday» [friday=Friday(2)]", "clear amount 5000 riyal «5,000 riyals» [5000 riyal=5,000 riyals(2)]"],
    ),
    (
        "en",
        "Send 5,000 to Walid on Friday, not Monday.",
        "Send 5,000 to Walid on Friday, not Monday.",
        "",
        "Ear1 agrees",
        &[
            "clear number 5000 «5,000» [5000=5,000(2)]",
            "clear name Walid =walid «Walid» [Walid=Walid(2)]",
            "clear weekday friday «Friday» [friday=Friday(2)]",
            "clear not not «not» [not=not(2)]",
            "clear weekday monday «Monday» [monday=Monday(2)]",
        ],
    ),
    (
        "en",
        "Send it to my partner now.",
        "Send it to my part now.",
        "partner",
        "Ear1",
        &["held word partner «partner» [partner=partner(1) | part=part(1)]"],
    ),
    (
        "en",
        "The first is 30% and the rest 70%.",
        "The first is 70% and the rest 30%.",
        "",
        "Ear1",
        &["checking percent 30 «30%» [30=30%(1) | 70=70%(1)]", "checking percent 70 «70%» [70=70%(1) | 30=30%(1)]"],
    ),
    (
        "en",
        "Walid will pay 5,000 riyals.",
        "Khaled will pay 5,000 riyals.",
        "",
        "Ear1",
        &[
            "checking name Walid =walid «Walid» [Walid=Walid(1) | Khaled=Khaled(1)]",
            "clear amount 5000 riyal «5,000 riyals» [5000 riyal=5,000 riyals(2)]",
        ],
    ),
    (
        "en",
        "Walid will pay 5,000 riyals.",
        "Well it will pay 5,000 riyals.",
        "",
        "Ear1",
        &[
            "checking name Walid =walid «Walid» [Walid=Walid(1) | Well_it=Well it(1)]",
            "clear amount 5000 riyal «5,000 riyals» [5000 riyal=5,000 riyals(2)]",
        ],
    ),
    (
        "en",
        "We can deliver on Friday.",
        "We can't deliver on Friday.",
        "",
        "Ear1",
        &["checking not not «can» -heard-shown [null=can(1) | not=can't(1)]", "clear weekday friday «Friday» [friday=Friday(2)]"],
    ),
    (
        "en",
        "We can do 15% today.",
        "We can do 50% today.",
        "",
        "Ear1",
        &["checking percent 15 «15%» [15=15%(1) | 50=50%(1)]", "clear day today «today» [today=today(2)]"],
    ),
    (
        "en",
        "We can do 15% today.",
        "We can do fifteen percent today.",
        "",
        "Ear1 agrees",
        &["clear percent 15 «15%» [15=15%(2)]", "clear day today «today» [today=today(2)]"],
    ),
    (
        "en",
        "We can't deliver on Friday.",
        "We can deliver on Friday.",
        "",
        "Ear1",
        &["checking not not «can't» [not=can't(1) | null=can(1)]", "clear weekday friday «Friday» [friday=Friday(2)]"],
    ),
    (
        "en",
        "We cannot pay, and we will wait.",
        "We can pay, and we will not wait.",
        "",
        "Ear1",
        &[
            "checking not not «cannot» [not=cannot(1) | null=can(1)]",
            "checking not not «wait» -heard-shown [null=wait(1) | not=not wait(1)]",
        ],
    ),
    (
        "en",
        "We meet on 5 to 10 January.",
        "We meet on 9 to 10 January.",
        "",
        "Ear1",
        &["checking date 5.1 low «5» [5.1=5(1) | 9.1=9(1)]", "held date 10.1 high «10 January» [10.1=10 January(2)]"],
    ),
    (
        "en",
        "We pay 5,000 riyals a month.",
        "We pay 5,000 riyals.",
        "",
        "Ear1",
        &[
            "held amount 5000 riyal /month «5,000 riyals» [5000 riyal=5,000 riyals(2)]",
            "checking per month «a month» [month=a month(1) | null=…(1)]",
        ],
    ),
    ("en", "We pay 9,000 riyals.", " ", "", "Ear1", &["held amount 9000 riyal «9,000 riyals» [9000 riyal=9,000 riyals(1)]"]),
    (
        "en",
        "We pay 9,000 riyals.",
        "We pay 9,000 dollars.",
        "",
        "Ear1",
        &["checking amount 9000 riyal «9,000 riyals» [9000 riyal=9,000 riyals(1) | 9000 dollar=9,000 dollars(1)]"],
    ),
    (
        "en",
        "We pay 9,000 riyals.",
        "We pay 9,000 riyals.",
        "9,000",
        "Ear1 agrees",
        &["held amount 9000 riyal «9,000 riyals» [9000 riyal=9,000 riyals(2)]"],
    ),
    (
        "en",
        "We pay 9,000 riyals.",
        "We pay 9,000.",
        "",
        "Ear1 agrees",
        &["held amount 9000 riyal «9,000 riyals» [9000 riyal=9,000 riyals(2)]"],
    ),
    (
        "en",
        "We pay 9,000 riyals.",
        "We pay SAR 9,000.",
        "",
        "Ear1 agrees",
        &["clear amount 9000 riyal «9,000 riyals» [9000 riyal=9,000 riyals(2)]"],
    ),
    (
        "en",
        "We will not pay the rest.",
        "We will pay the rest.",
        "",
        "Ear1",
        &["checking not not «not pay» [not=not pay(1) | null=pay(1)]"],
    ),
    (
        "en",
        "We will not sign, we do not agree.",
        "We will sign, we do not agree.",
        "",
        "Ear1",
        &["checking not not «not sign» [not=not sign(1) | null=sign(1)]", "clear not not «not» [not=not(2)]"],
    ),
    (
        "en",
        "We will pay the rest.",
        "We will not pay the rest.",
        "",
        "Ear1",
        &["checking not not «pay» -heard-shown [null=pay(1) | not=not pay(1)]"],
    ),
    ("en", "Yes, send it.", "No, send it.", "", "Ear1", &["checking yesno yes «Yes» [yes=Yes(1) | no=No(1)]"]),
    (
        "en",
        "Yes, tomorrow.",
        "Tomorrow.",
        "",
        "Ear1",
        &["checking yesno yes «Yes» [yes=Yes(1) | null=…(1)]", "clear day tomorrow «tomorrow» [tomorrow=tomorrow(2)]"],
    ),
    (
        "ur",
        "قیمت سات ہزار روپے ہے۔",
        "قیمت ساٹھ ہزار روپے ہے۔",
        "",
        "Ear1",
        &["checking amount 7000 rupee «سات ہزار روپے» [7000 rupee=7,000 روپے(1) | 60000 rupee=60,000 روپے(1)]"],
    ),
    (
        "ur",
        "قیمت پندرہ ہزار روپے ہے۔",
        "qeemat pachas hazar rupay hai",
        "",
        "Ear1",
        &["checking amount 15000 rupee «پندرہ ہزار روپے» [15000 rupee=15,000 روپے(1) | 50000 rupee=50,000 rupay(1)]"],
    ),
    (
        "ur",
        "قیمت پندرہ ہزار روپے ہے۔",
        "qeemat pandrah hazar rupay hai",
        "",
        "Ear1",
        &["clear amount 15000 rupee «پندرہ ہزار روپے» [15000 rupee=15,000 روپے(2)]"],
    ),
    ("ur", "ٹھیک ہے۔", "نہیں۔", "", "Ear1", &["checking yesno yes «ٹھیک ہے» [yes=ٹھیک ہے(1) | no=نہیں(1)]"]),
    ("ur", "ہم کر سکتے ہیں۔", "ہم نہیں کر سکتے۔", "", "Ear1", &["checking not not «کر» -heard-shown [null=کر(1) | not=نہیں کر(1)]"]),
    ("ur", "ہم کل ملیں گے۔", "ہم کل ملے گے۔", "", "Ear1", &["clear day kal (yesterday|tomorrow) «کل» [kal=کل(2)]"]),
    (
        "ur",
        "क़ीमत पंद्रह हज़ार रुपये है",
        "قیمت پندرہ ہزار روپے ہے۔",
        "",
        "Ear2",
        &["held amount 15000 rupee «پندرہ ہزار روپے» -heard [15000 rupee=15,000 روپے(1)]"],
    ),
    (
        "ur-Latn",
        "hum kar sakte hain",
        "hum nahi kar sakte",
        "",
        "Ear1",
        &["checking not not «kar» -heard-shown [null=kar(1) | not=nahi kar(1)]"],
    ),
    (
        "ur-Latn",
        "saat hazar rupay",
        "saath hazar rupay",
        "",
        "Ear1",
        &["checking amount 7000 rupee «saat hazar rupay» [7000 rupee=7,000 rupay(1) | 60000 rupee=60,000 rupay(1)]"],
    ),
    (
        "en",
        "A thousand riyals is fine.",
        "A hundred riyals is fine.",
        "",
        "Ear1",
        &["checking amount 1000 riyal «A thousand riyals» [1000 riyal=1,000 riyals(1) | 100 riyal=100 riyals(1)]"],
    ),
    ("en", "It costs a thousand.", "It costs a hundred.", "", "Ear1", &["checking number 1000 «a thousand» [1000=1,000(1) | 100=100(1)]"]),
    (
        "en",
        "The invoice is INV4721 today.",
        "The invoice is INV4271 today.",
        "",
        "Ear1",
        &["checking code INV4721 «INV4721» [INV4721=INV4721(1) | INV4271=INV4271(1)]", "clear day today «today» [today=today(2)]"],
    ),
    ("en", "One thing is missing here.", "1 thing is missing here.", "", "Ear1", &[]),
    ("ar", "عندي 1 طلب ثاني.", "عندي واحد طلب ثاني.", "", "Ear1 agrees", &["held number 1 «1» [1=1(1)]"]),
    (
        "ar",
        "السعر لخالد المنصوري أقل اليوم.",
        "السعر للحل المنصوري أقل اليوم.",
        "",
        "Ear1",
        &[
            "checking name خالد_المنصوري =khalid «لخالد المنصوري» [خالد_المنصوري=لخالد المنصوري(1) | للحل_المنصوري=للحل المنصوري(1)]",
            "clear day today «اليوم» [today=اليوم(2)]",
        ],
    ),
    (
        "en",
        "We can deliver it and we will not pay.",
        "We can not deliver it and we will pay.",
        "",
        "Ear1",
        &[
            "checking not not «deliver» -heard-shown [null=deliver(1) | not=not deliver(1)]",
            "checking not not «not pay» [not=not pay(1) | null=pay(1)]",
        ],
    ),
    (
        "en",
        "We meet before Eid.",
        "We meet after Eid.",
        "",
        "Ear1",
        &["checking event eid before «before Eid» [eid before=before Eid(1) | eid after=after Eid(1)]"],
    ),
    (
        "en",
        "We pay before the launch.",
        "We pay after the launch.",
        "",
        "Ear1",
        &["held word before «before» [before=before(1) | after=after(1)]"],
    ),
    (
        "en",
        "Not thirty, thirteen.",
        "Thirty, not thirteen.",
        "",
        "Ear1",
        &[
            "checking not not «Not» [not=Not(1) | null=…(1)]",
            "clear number 30 «thirty» [30=30(2)]",
            "checking number 13 «thirteen» [13=13(2) | not:not=not thirteen(1)]",
        ],
    ),
    (
        "en",
        "No, no, we can't do it.",
        "No, we can't do it.",
        "",
        "Ear1 agrees",
        &["clear yesno no «No» [no=No(2)]", "clear not not «no» [not=no(2)]", "clear not not «can't» [not=can't(2)]"],
    ),
    ("en", "Half of it is paid now.", "A quarter of it is paid now.", "", "Ear1", &["checking number ? «Half» [?=Half(1) | ?=quarter(1)]"]),
    ("ar", "لست موافق على السعر.", "لست موافق على السعر.", "", "Ear1 agrees", &["clear not not «لست» [not=لست(2)]"]),
    ("ar", "لست موافق على السعر.", "أنا موافق على السعر.", "", "Ear1", &["checking not not «لست» [not=لست(1) | null=أنا(1)]"]),
    (
        "en",
        "From SAR 4,000 to 5,000 for it.",
        "From SAR 4,000 to 5,000 for it.",
        "",
        "Ear1 agrees",
        &["clear amount 4000 SAR low «SAR 4,000» [4000 SAR=SAR 4,000(2)]", "clear amount 5000 SAR high «5,000» [5000 SAR=SAR 5,000(2)]"],
    ),
    ("en", "It takes a week.", "It takes week.", "", "Ear1", &["held duration 1 week «a week» [1 week=1 week(1)]"]),
    ("en", "He was sick in March.", "He was sick in May.", "", "Ear1", &["checking month 3 «March» [3=March(1) | 5=May(1)]"]),
    (
        "ar",
        "السعر ثلاثين، مو ثلاثة عشر.",
        "السعر مو ثلاثين، ثلاثة عشر.",
        "",
        "Ear1",
        &[
            "checking not not «السعر» -heard-shown [null=السعر(1) | not=السعر مو(1)]",
            "clear number 30 «ثلاثين» [30=30(2)]",
            "checking not not «مو» [not=مو(1) | null=…(1)]",
            "clear number 13 «ثلاثة عشر» [13=13(2)]",
        ],
    ),
    ("en", "Send it.", "Don't send it.", "", "Ear1", &["checking not not «Send» -heard-shown [null=Send(1) | not=Don't send(1)]"]),
    (
        "en",
        "We'll meet at 5 on Friday.",
        "We'll meet at nine on Friday.",
        "",
        "Ear1",
        &["checking number 5 also time 5:00 «5» [5=5(1) | 9=9(1)]", "clear weekday friday «Friday» [friday=Friday(2)]"],
    ),
    (
        "en",
        "It was 15 in 2026.",
        "It was 50 in 2026.",
        "",
        "Ear1",
        &["checking number 15 «15» [15=15(1) | 50=50(1)]", "clear number 2026 «2026» [2026=2026(2)]"],
    ),
    (
        "en",
        "Yes.",
        "Yes, but not now.",
        "",
        "Ear1",
        &["checking yesno yes «Yes» [yes=Yes(1) | not_yet=Yes, but(1) | not:not=Yes, but not(1)]"],
    ),
    ("ur", "میں نے ہاں کہا۔", "میں نے نہیں کہا۔", "", "Ear1", &["checking not not «ہاں» -heard-shown [null=ہاں(1) | not=نہیں(1)]"]),
    // A "not" right in front of a fact: both sides of the question are whole.
    ("ar", "50% آخر كلام", "مو 50% آخر كلام", "", "Ear1", &["checking percent 50 «50%» [50=50%(2) | not:not=مو 50%(1)]"]),
    ("ar", "٥٠٪ آخر كلام", "مو ٥٠٪ آخر كلام", "", "Ear1", &["checking percent 50 «٥٠٪» [50=50%(2) | not:not=مو ٥٠٪(1)]"]),
    (
        "ar",
        "خمسين بالمئة يوم الخميس",
        "مو خمسين بالمئة يوم الخميس",
        "",
        "Ear1",
        &[
            "checking percent 50 «خمسين بالمئة» [50=50%(2) | not:not=مو خمسين بالمئة(1)]",
            "clear weekday thursday «الخميس» [thursday=الخميس(2)]",
        ],
    ),
    (
        "en",
        "50% Friday",
        "not 50% Friday",
        "",
        "Ear1",
        &["checking percent 50 «50%» [50=50%(2) | not:not=not 50%(1)]", "clear weekday friday «Friday» [friday=Friday(2)]"],
    ),
    (
        "ar",
        "👍🏽 تسعة آلاف ريال آخر كلام",
        "👍🏽 مو ٩٠٠٠ ريال آخر كلام",
        "",
        "Ear1",
        &["checking amount 9000 riyal «تسعة آلاف ريال» [9000 riyal=9,000 ريال(2) | not:not=مو ٩٠٠٠ ريال(1)]"],
    ),
    (
        "en",
        "Twenty five thousand riyals.",
        "Not twenty five thousand riyals.",
        "",
        "Ear1",
        &["checking amount 25000 riyal «Twenty five thousand riyals» [25000 riyal=25,000 riyals(2) | not:not=Not twenty five thousand riyals(1)]"],
    ),
    // One phone number, said in two groupings.
    (
        "en",
        "Call 055 123 4567 now",
        "Call 0551234567 now",
        "",
        "Ear1 agrees",
        &["clear code 0551234567 «055 123 4567» [0551234567=055 123 4567(2)]"],
    ),
    (
        "en",
        "Call 0551234567 now",
        "Call 055 123 4567 now",
        "",
        "Ear1 agrees",
        &["clear code 0551234567 «0551234567» [0551234567=0551234567(2)]"],
    ),
];

fn settle(lang: &str, one: &str, other: &str, unsure: &str) -> Settled {
    let names = names();
    let unsure: Vec<&str> = unsure.split_whitespace().collect();
    with_ear2(&job(one, lang, words(one, &unsure), &names), &ear2(other), &names)
}

/// "clear amount 250 «two-fifty» [...]" without the words it stands on.
fn kinds_and_values(rows: &[String]) -> Vec<&str> {
    rows.iter().map(|row| row.split(" «").next().unwrap()).collect()
}

fn short(settled: &Settled) -> Vec<String> {
    settled.facts.iter().map(|f| settled_row(f, &settled.shown.text)).collect()
}

/// Whoever answers which name it was gets the line that one of the two ears heard: no word is lost, and none stands there twice.
#[test]
fn a_picked_name_takes_all_of_its_words() {
    let pairs = [
        ("ar", "السعر لخالد المنصوري أقل اليوم.", "السعر للحل المنصوري أقل اليوم."),
        ("en", "The price for Khalid Al Mansoori is low.", "The price for Colin Al Mansoori is low."),
        ("en", "Blue Falcon will pay.", "Blue Talcum will pay."),
        ("en", "Ask Five Star Trading today.", "Ask Fire Star Trading today."),
        ("en", "Khalid Al Mansoori, 5,000.", "Colin Al Mansoori, 5,000."),
    ];
    for (lang, one, other) in pairs.into_iter().flat_map(|(lang, a, b)| [(lang, a, b), (lang, b, a)]) {
        let settled = settle(lang, one, other, "");
        let asked: Vec<_> = settled.facts.iter().filter(|f| f.readings.len() > 1).collect();
        assert!(asked.len() == 1 && asked[0].kind == "name", "{one} / {other}: {:#?}", short(&settled));
        let (shown, [from, to]) = (&settled.shown.text, asked[0].in_shown);
        let all = shown.encode_utf16().count();
        let with = |reading: usize| format!("{}{}{}", at(shown, [0, from]), asked[0].readings[reading].text, at(shown, [to, all]));
        assert_eq!([with(0), with(1)], [one, other]);
    }
}

#[test]
fn two_ears_on_one_line() {
    let mut wrong = Vec::new();
    for (lang, one, other, unsure, who, facts) in PAIRS {
        let settled = settle(lang, one, other, unsure);
        let agrees = settled.ear2.as_ref().is_some_and(|e| e.agrees);
        let who_got = format!("{:?}{}", settled.shown.from, if agrees { " agrees" } else { "" });
        let got = short(&settled);
        if who_got != *who || got != *facts {
            wrong.push(format!("{lang} {one} / {other}\n  wanted {who} {facts:#?}\n  got    {who_got} {got:#?}"));
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), PAIRS.len(), wrong.join("\n"));
}

/// The engine of ear 1 writes an English word in Latin letters, the other one the same word in Arabic or Urdu letters. That is no other word,
/// so nobody has to look at it, whichever ear wrote which.
#[test]
fn one_english_word_in_two_alphabets_is_one_word() {
    let same: &[(&str, &str, &str, &str, &str)] = &[
        ("ar", "نحتاج printer جديد للمكتب.", "نحتاج برينتر جديد للمكتب.", "printer", "برينتر"),
        ("ar", "الـ catering علينا هذي المرة.", "الكيترينج علينا هذي المرة.", "catering", "الكيترينج"),
        ("ar", "متى يوصل الـ contract حقنا؟", "متى يوصل الكونتراكت حقنا؟", "contract", "الكونتراكت"),
        ("ar", "أرسل لي الـ presentation اليوم.", "أرسل لي البريزنتيشن اليوم.", "presentation", "البريزنتيشن"),
        ("ur", "ہمیں discount چاہیے جناب۔", "ہمیں ڈسکاؤنٹ چاہیے جناب۔", "discount", "ڈسکاؤنٹ"),
        ("ur", "کل delivery میں ملتے ہیں۔", "کل ڈلیوری میں ملتے ہیں۔", "delivery", "ڈلیوری"),
    ];
    let words = |settled: &Settled| short(settled).into_iter().filter(|row| row.contains(" word ")).collect::<Vec<_>>();
    let mut wrong = Vec::new();
    for (lang, one, other, latin, arabic) in same {
        for (one, other, unsure) in [(one, other, latin), (other, one, arabic)] {
            let settled = settle(lang, one, other, unsure);
            if !words(&settled).is_empty() || settled.shown.text != **one {
                wrong.push(format!("{lang} {one} / {other}: {:#?}", words(&settled)));
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), same.len() * 2, wrong.join("\n"));
}

/// Another word in the other alphabet stays a doubt, also when most of its letters are the same.
#[test]
fn another_word_in_the_other_alphabet_stays_a_doubt() {
    let others: &[(&str, &str, &str, &str)] = &[
        ("ar", "نحتاج printer جديد للمكتب.", "نحتاج بارتنر جديد للمكتب.", "printer"),
        ("ar", "نحتاج contract جديد للمكتب.", "نحتاج كونتراكتور جديد للمكتب.", "contract"),
        ("ar", "نحتاج contact جديد للمكتب.", "نحتاج كونتراكت جديد للمكتب.", "contact"),
        ("ar", "المكتب grab من السوق.", "المكتب قريب من السوق.", "grab"),
        ("ar", "هذا bait كبير لكم.", "هذا بيت كبير لكم.", "bait"),
        ("ar", "نحتاج printer جديد للمكتب.", "نحتاج بدون برينتر جديد للمكتب.", "printer"),
        ("ur", "ہمیں discount چاہیے جناب۔", "ہمیں ڈاکومنٹ چاہیے جناب۔", "discount"),
        ("ur", "کل meeting میں ملتے ہیں۔", "کل مارکیٹنگ میں ملتے ہیں۔", "meeting"),
        // November, in debt, "percent", before, an instalment, and two people
        ("ur", "ہمیں number میں چاہیے جناب۔", "ہمیں نومبر میں چاہیے جناب۔", "number"),
        ("ar", "المكتب building من زمان.", "المكتب بالدين من زمان.", "building"),
        ("ar", "نحتاج present في العقد الجديد.", "نحتاج برسنت في العقد الجديد.", "present"),
        ("ar", "التسليم cable الخميس القادم.", "التسليم قبل الخميس القادم.", "cable"),
        ("ar", "ندفع cost كل شهر للمكتب.", "ندفع قسط كل شهر للمكتب.", "cost"),
        ("ar", "التسليم عند Majed في المكتب.", "التسليم عند مجيد في المكتب.", "Majed"),
        // the same word, and too short to be sure of it
        ("ar", "متى يوصل الـ invoice حقنا؟", "متى يوصل الإنفويس حقنا؟", "invoice"),
        ("ur", "کل meeting میں ملتے ہیں۔", "کل میٹنگ میں ملتے ہیں۔", "meeting"),
    ];
    for (lang, one, other, unsure) in others {
        let settled = settle(lang, one, other, unsure);
        assert!(settled.facts.iter().any(|fact| fact.state != State::Clear), "{one} / {other}: {:#?}", short(&settled));
    }
}

/// The line shows one doubt about its words. When the first of them is one word in two alphabets, the next one is looked at.
#[test]
fn behind_a_word_in_two_alphabets_another_word_is_still_a_doubt() {
    let settled = settle("ar", "الـ printer حق المكتب عند الجار اليوم.", "البرينتر حق المكتب عند التاجر اليوم.", "printer الجار");
    let rows = short(&settled);
    assert!(rows.iter().any(|row| row.starts_with("held word الجار")), "{rows:#?}");
}

/// What the contract asks of every settled line, whatever the two ears heard.
fn check_contract(line: &str, job_facts: &[Fact], settled: &Settled) {
    let text = &settled.shown.text;
    assert_eq!(settled.made_from, line, "the words it was made from");
    for old in job_facts {
        assert_eq!(settled.facts.iter().filter(|f| f.id == old.id).count(), 1, "{line}: {} is lost or twice", old.id);
    }
    let mut end = 0;
    for (k, fact) in settled.facts.iter().enumerate() {
        let of = settled_row(fact, text);
        assert!(fact.in_shown[0] >= end && fact.in_shown[0] < fact.in_shown[1], "{line}: order or overlap: {of}");
        end = fact.in_shown[1];
        assert!(end <= text.encode_utf16().count(), "{line}: outside: {of}");
        assert!(!at(text, fact.in_shown).trim().is_empty() && !at(line, fact.in_heard.unwrap()).trim().is_empty());
        assert_eq!(fact.tries, Some(0));
        let sound = fact.sound.unwrap();
        assert!(sound[0] >= 10_000 && sound[0] < sound[1] && sound[1] <= 14_000, "{line}: sound: {of}");
        assert!(fact.readings.iter().all(|r| !r.text.trim().is_empty()), "{line}: a button without words: {of}");
        match fact.state {
            // one ear can be enough when the other one did not answer
            State::Clear => assert!(
                fact.ears == Some(settled.ears) && fact.missing.is_empty() && fact.value.is_some() && fact.readings.len() == 1,
                "{of}"
            ),
            State::Checking => assert!(fact.readings.len() >= 2, "{of}"),
            // two readings that differ are a doubt, but for the quiet check of a word
            State::Held => assert!(fact.readings.len() == 1 || fact.kind == "word", "{of}"),
            _ => panic!("{line}: no such state here: {of}"),
        }
        // heard by ear 2 only: the first reading is the one without it
        let only_second = fact.state == State::Checking && !fact.missing.is_empty();
        assert_eq!(only_second, fact.readings[0].value == Some(Value::Null), "{line}: {of}");
        if let Some(range) = &fact.range {
            let other = settled.facts.iter().position(|f| {
                f.id == range.with || format!("#{}", settled.facts.iter().position(|x| std::ptr::eq(x, f)).unwrap()) == range.with
            });
            assert!(other.is_some_and(|n| n.abs_diff(k) == 1), "{line}: the other end: {of}");
        }
    }
}

#[test]
fn every_settled_line_keeps_the_contract() {
    let names = names();
    for (lang, one, other, unsure, ..) in PAIRS {
        let unsure: Vec<&str> = unsure.split_whitespace().collect();
        for (a, b) in [(one, other), (other, one)] {
            if a.trim().is_empty() {
                continue;
            }
            for with_words in [words(a, &unsure), Vec::new()] {
                let job = job(a, lang, with_words, &names);
                check_contract(a, &job.facts, &with_ear2(&job, &ear2(b), &names));
                let late = with_late_ear2(&job, &ear2(b), &names);
                check_contract(a, &job.facts, &late);
                assert_eq!(
                    (late.shown.text.as_str(), late.shown.from),
                    (names.write(a, lang).as_str(), Ear::Ear1),
                    "the words of a settled line stay"
                );
            }
        }
    }
}

#[test]
fn a_doubt_is_a_doubt_from_both_sides() {
    let open = |s: &Settled| s.facts.iter().any(|f| f.state == State::Checking);
    for (lang, one, other, ..) in PAIRS.iter().filter(|p| !p.2.trim().is_empty()) {
        assert_eq!(open(&settle(lang, one, other, "")), open(&settle(lang, other, one, "")), "{one} / {other}");
    }
}

#[test]
fn the_same_words_leave_nothing_open() {
    for (lang, one, ..) in PAIRS {
        let settled = settle(lang, one, one, "");
        // Hindi letters are the wrong ones for Urdu: nobody has heard the line
        if settled.ear2.is_none() {
            continue;
        }
        if *one == "4 to 5 thousand riyals." {
            // Both ears wrote it, and it may still be 45,000: one question, and never a clear price.
            let row = "checking amount 5000 riyal «4 to 5 thousand riyals» [5000 riyal=4 to 5 thousand riyals(1) | 45000 riyal=45,000 riyals(1)]";
            assert_eq!(short(&settled), [row]);
            assert!(!settled.ear2.as_ref().unwrap().agrees, "{one}");
            continue;
        }
        assert!(settled.ear2.as_ref().unwrap().agrees, "{one}");
        let fine = |f: &Fact| f.state == State::Held || (f.ears == Some(2) && f.state == State::Clear);
        assert!(settled.facts.iter().all(fine), "{one}: {:?}", short(&settled));
    }
}

#[test]
fn a_late_ear_opens_a_doubt_on_a_fact_of_one_ear() {
    let names = names();
    let line = "المبلغ ١٢٬٥٠٠ درهم اليوم";
    let mut job = job(line, "ar", words(line, &[]), &names);
    job.facts = alone(&HeardLine { words: &job.words, ..heard(line, "ar") }, job.facts);
    assert_eq!(job.facts.iter().map(state).collect::<Vec<_>>(), ["held", "held"], "one ear is not enough");
    let late = with_late_ear2(&job, &ear2("المبلغ ٢٬٥٠٠ درهم اليوم"), &names);
    assert_eq!(short(&late)[0], "checking amount 12500 dirham «١٢٬٥٠٠ درهم» [12500 dirham=12,500 درهم(1) | 2500 dirham=2,500 درهم(1)]");
    let agreed = with_late_ear2(&job, &ear2("المبلغ 12500 درهم اليوم"), &names);
    assert_eq!((agreed.shown.text.as_str(), agreed.shown.from), (line, Ear::Ear1));
    assert!(agreed.facts.iter().all(|f| state(f) == "clear"));
}

#[test]
fn a_missing_confidence_is_neither_sure_nor_unsure() {
    let names = names();
    let line = "المبلغ ١٢٬٥٠٠ درهم اليوم";
    let states = |heard: &[HeardWord]| {
        let line = HeardLine { words: heard, ..facts_help::heard(line, "ar") };
        alone(&line, finished(&line, &names).1).iter().map(state).collect::<Vec<_>>().join(" ")
    };
    let sure = words(line, &[]);
    assert_eq!(states(&sure), "held held");
    // one ear is not enough when it did not say how sure it was: of no word, of one word of the fact, or without any words
    let without = |of: &dyn Fn(usize) -> bool| -> Vec<HeardWord> {
        sure.iter().enumerate().map(|(k, w)| HeardWord { conf: w.conf.filter(|_| !of(k)), ..w.clone() }).collect()
    };
    assert_eq!(states(&without(&|_| true)), "held held");
    assert_eq!(states(&without(&|k| k == 1)), "held held");
    assert_eq!(states(&without(&|k| k == 2)), "held held");
    assert_eq!(states(&[]), "held held");
    // and it is no doubt: two ears that agree are enough, and no word is marked where the engine was silent
    for line in [line, "We meet in the big hall at 9:30", "ہم پندرہ ہزار روپے دیں گے"] {
        let lang = if line.is_ascii() {
            "en"
        } else if line.contains('ہ') {
            "ur"
        } else {
            "ar"
        };
        let silent: Vec<HeardWord> = words(line, &[]).into_iter().map(|w| HeardWord { conf: None, ..w }).collect();
        let settled = with_ear2(&job(line, lang, silent.clone(), &names), &ear2(line), &names);
        assert!(
            !settled.facts.is_empty() && settled.facts.iter().all(|f| state(f) == "clear" && f.ears == Some(2)),
            "{line}: {:?}",
            short(&settled)
        );
        let other = line.replace("hall", "hole").replace("اليوم", "النوم").replace("دیں", "دے");
        let settled = with_ear2(&job(line, lang, silent, &names), &ear2(&other), &names);
        assert!(settled.facts.iter().all(|f| f.kind != "word"), "{line}: {:?}", short(&settled));
    }
}

#[test]
fn a_word_without_times_and_confidence_can_be_read_and_written() {
    let word: HeardWord = serde_json::from_str(r#"{"text":"five"}"#).unwrap();
    assert!(word.conf.is_none() && word.start_ms.is_none() && word.end_ms.is_none());
    assert_eq!(serde_json::to_string(&word).unwrap(), r#"{"text":"five"}"#);
}

#[test]
fn the_sound_of_a_fact_comes_from_its_words() {
    let names = names();
    let line = "We pay 9,000 riyals today";
    let word =
        |text: &str, start_ms, end_ms| HeardWord { text: text.into(), start_ms: Some(start_ms), end_ms: Some(end_ms), conf: Some(0.95) };
    let heard = vec![
        word("We", 10_000, 10_200),
        word("pay", 10_200, 10_600),
        word("9,000", 10_700, 11_500),
        word("riyals", 11_500, 12_000),
        word("today", 12_100, 12_600),
    ];
    let settled = with_ear2(&job(line, "en", heard, &names), &ear2(line), &names);
    assert_eq!(settled.facts.iter().map(|f| f.sound.unwrap()).collect::<Vec<_>>(), [[10_700, 12_000], [12_100, 12_600]]);
    // without its time a word is somewhere in the line, never outside of it
    let silent: Vec<HeardWord> = words(line, &[]).into_iter().map(|w| HeardWord { start_ms: None, end_ms: None, ..w }).collect();
    for fact in with_ear2(&job(line, "en", silent, &names), &ear2(line), &names).facts {
        let [from, to] = fact.sound.unwrap();
        assert!(10_000 <= from && from < to && to <= 14_000);
    }
}

#[test]
fn no_answer_and_wrong_letters_leave_the_line_as_it_was() {
    let names = names();
    let line = "قیمت پندرہ ہزار روپے ہے۔";
    let job = job(line, "ur", words(line, &[]), &names);
    for other in ["", "  ", "क़ीमत पंद्रह हज़ार रुपये है"] {
        let settled = with_ear2(&job, &Ear2Words { ms: 900, ..ear2(other) }, &names);
        assert_eq!((settled.shown.text.as_str(), settled.ears, settled.ear2.is_none()), (line, 1, true), "{other}");
        assert_eq!(settled.facts.len(), finished(&heard(line, "ur"), &names).1.len());
        assert!(settled.facts.iter().all(|f| f.ears == Some(1) && f.state != State::Checking));
    }
}

#[test]
fn where_ear_2_heard_no_word_nothing_is_clear() {
    let names = names();
    let settled = |line: &str, lang: &str, other: &str| with_ear2(&job(line, lang, words(line, &[]), &names), &ear2(other), &names);
    let price = "The price is four thousand riyals";
    let heard = words(price, &[]);
    let line = HeardLine { words: &heard, ..facts_help::heard(price, "en") };
    assert_eq!(
        alone(&line, finished(&line, &names).1).iter().map(state).collect::<Vec<_>>(),
        ["held"],
        "one ear is not enough, also when no other one answers"
    );
    for silent in ["", " ", "-", "…"] {
        let got = settled(price, "en", silent);
        assert_eq!((got.ears, got.ear2.is_none(), got.facts.iter().map(state).collect::<Vec<_>>()), (1, true, vec!["held"]), "{silent}");
        // an invented sentence has no fact that waits, so its words do
        let invented = settled("Thank you all for watching", "en", silent);
        let row =
            "held word Thank_you_all_for_watching «Thank you all for watching» [Thank_you_all_for_watching=Thank you all for watching(1)]";
        assert_eq!(short(&invented), [row]);
        assert!(settled("Thanks", "en", silent).facts.is_empty(), "a short word is often missed");
    }
}

#[test]
fn what_nobody_says_is_never_clear() {
    let names = names();
    for (line, other) in [
        ("We need 3hirtwo chairs", "We need 3hirtwo chairs"),
        ("This one fifty riyals", "This one fifty riyals"),
    ] {
        let settled = with_ear2(&job(line, "en", words(line, &[]), &names), &ear2(other), &names);
        // a held fact that two ears heard becomes clear when its time is over, so these say one
        let waits = |f: &Fact| state(f) == "held" && f.ears == Some(1) && f.readings.iter().all(|r| r.ears == 1);
        assert!(!settled.facts.is_empty() && settled.facts.iter().all(waits), "{line}: {:?}", short(&settled));
        let sure = words(line, &[]);
        let line = HeardLine { words: &sure, ..facts_help::heard(line, "en") };
        assert!(alone(&line, finished(&line, &names).1).iter().all(|f| state(f) == "held"), "one ear: {}", line.text);
    }
    // Two pieces of one number: a question, and each reading has one ear.
    let (line, other) = ("The rent is 6-6,000 dollars", "The rent is six to six thousand dollars");
    let settled = with_ear2(&job(line, "en", words(line, &[]), &names), &ear2(other), &names);
    let row = "checking amount 66000 dollar «66,000 dollars» [66000 dollar=66,000 dollars(1) | 6000 dollar=six to six thousand dollars(1)]";
    assert_eq!(short(&settled), [row]);
    let sure = words(line, &[]);
    let line = HeardLine { words: &sure, ..facts_help::heard(line, "en") };
    assert!(alone(&line, finished(&line, &names).1).iter().all(|f| state(f) == "held"), "one ear: {}", line.text);
}

#[test]
fn a_yes_against_a_no_is_a_doubt() {
    let names = names();
    for (lang, yes, no) in [("en", "Yes.", "No."), ("ar", "موافق.", "مو موافق."), ("ur", "ٹھیک ہے۔", "ٹھیک نہیں ہے۔")]
    {
        for (one, two) in [(yes, no), (no, yes)] {
            let settled = with_ear2(&job(one, lang, words(one, &[]), &names), &ear2(two), &names);
            assert!(settled.facts.iter().any(|f| state(f) == "checking"), "{one} / {two}: {:?}", short(&settled));
            assert!(settled.facts.iter().all(|f| f.kind != "yesno" || state(f) != "clear"), "{one} / {two}: {:?}", short(&settled));
        }
    }
}

/// A fact from somewhere else at the word "website", in which nobody reads one.
fn foreign(kind: &str, value: Value, unit: Option<&str>) -> Fact {
    let fact = json!({"id": "them-1/f1", "kind": kind, "value": value, "unit": unit, "state": "held", "ears": 1, "in_heard": [11, 18],
        "in_shown": [11, 18], "sound": [10_500, 11_000], "readings": [{"value": value, "unit": unit, "text": "website", "ears": 1}]});
    serde_json::from_value(fact).unwrap()
}

#[test]
fn one_ear_is_not_enough_even_where_the_shared_rules_see_nothing() {
    let sure = |fact: Fact, text: &str, lang: &str| {
        let words = words(text, &[]);
        state(&alone(&HeardLine { words: &words, ..heard(text, lang) }, vec![fact])[0])
    };
    let line = "We see the website now";
    assert_eq!(sure(foreign("amount", json!(4000), Some("riyal")), line, "en"), "clear");
    for (kind, value) in [
        ("date", json!({"day": 14, "month": 3})),
        ("time", json!({"min": 240})),
        ("not", json!("not")),
        ("yesno", json!("yes")),
        ("name", json!("Walid")),
    ] {
        assert_eq!(sure(foreign(kind, value, None), line, "en"), "held", "{kind}");
    }
    assert_eq!(sure(foreign("amount", json!(7000), Some("riyal")), line, "en"), "held", "seven and eleven");
    assert_eq!(sure(foreign("amount", json!(4000), Some("riyal")), line, "tr"), "held", "nobody knows what sounds alike in this language");
}

/// "Three point five" and "three point nine", "eleven fifty" and "eleven fifteen": what stands behind the point is said too.
#[test]
fn what_stands_behind_the_point_can_be_misheard_too() {
    let names = names();
    let states = |line: &str, lang: &str| {
        let sure = words(line, &[]);
        let line = HeardLine { words: &sure, ..facts_help::heard(line, lang) };
        alone(&line, finished(&line, &names).1).iter().map(state).collect::<Vec<_>>().join(" ")
    };
    for percent in ["3.5%", "3.9%", "2.5%", "1.15%", "1.50%", "0.5%", "0.9%"] {
        assert_eq!(states(&format!("We can pay {percent} first."), "en"), "held", "{percent}");
    }
    for price in ["11.15 riyals", "11.50 riyals", "4.9 million riyals"] {
        assert_eq!(states(&format!("We can pay {price} first."), "en"), "held", "{price}");
    }
    assert_eq!(states("ندفع 11.7 بالمئة الحين", "ar"), "held", "سبعة and تسعة");
    for alone in ["4.3%", "3.4%", "4 riyals"] {
        assert_eq!(states(&format!("We can pay {alone} first."), "en"), "held", "{alone}");
    }
}

/// "hum do hafte" sounds like the name Hamad with other words behind it. A name is never written over the words of a value.
#[test]
fn a_name_of_the_list_never_takes_the_words_of_a_value() {
    let names = NameList::new(&[NameIn { id: "hamad".into(), kind: None, forms: ["Hamad", "حمد"].map(String::from).to_vec() }]);
    for (lang, line, words) in [("ur-Latn", "hum do hafte de sakte hain", "do hafte"), ("ur", "ہم دو ہفتے دے سکتے ہیں", "دو ہفتے")] {
        let settled = with_ear2(&job(line, lang, facts_help::words(line, &[]), &names), &ear2(line), &names);
        assert_eq!((settled.shown.text.as_str(), settled.shown.names), (line, false));
        let facts: Vec<(&str, &str, String)> = settled.facts.iter().map(|f| (f.kind.as_str(), state(f), at(line, f.in_shown))).collect();
        assert_eq!(facts, [("duration", "clear", words.to_string())]);
    }
}

#[test]
fn a_fact_of_the_finished_line_never_goes_away() {
    let names = names();
    let line = "We see the website now";
    let job = SecondEar { facts: vec![foreign("amount", json!(4000), Some("riyal"))], ..job(line, "en", words(line, &[]), &names) };
    for other in [line, "We see the websites", "Nobody has seen it", ""] {
        for settled in [with_ear2(&job, &ear2(other), &names), with_late_ear2(&job, &ear2(other), &names)] {
            let kept: Vec<&Fact> = settled.facts.iter().filter(|f| f.id == "them-1/f1").collect();
            assert_eq!(kept.len(), 1, "{other}");
            assert_ne!(state(kept[0]), "clear", "{other}");
        }
    }
}

/// An engine calls a line in two languages by the one of most of its words. The English lists know no مو, so in a whole hour each
/// "not" of such a line was lost, and the line looked sure.
#[test]
fn a_line_in_two_languages_is_read_with_the_words_of_both() {
    let nots = |settled: &Settled| -> Vec<String> { short(settled).into_iter().filter(|row| row.split(' ').nth(1) == Some("not")).collect() };
    for (line, other) in [
        ("The breakfast مو included.", "The breakfast included."),
        ("The breakfast included.", "The breakfast مو included."),
        ("So we call مع Ahmed ووليد.", "So we call مع Ahmed مو وليد."),
        ("The delivery نہیں included.", "The delivery is included."),
    ] {
        let settled = settle("en", line, other, "");
        assert!(short(&settled).iter().any(|row| row.starts_with("checking") && row.contains("not")), "{line} / {other}: {:#?}", short(&settled));
    }
    for line in ["The breakfast مو included.", "The delivery نہیں included."] {
        let both = settle("en", line, line, "");
        assert!(matches!(&nots(&both)[..], [one] if one.starts_with("clear")), "{line}: {:#?}", short(&both));
        assert_eq!(finished(&heard(line, "en"), &names()).1.iter().filter(|f| f.kind == "not").count(), 1, "{line}");
    }
    // One word of Arabic or Urdu, a name too, takes nothing from what the English lists know, and gives nothing else its value.
    for (line, fact) in [
        ("The price is two-fifty a month, يا محمد.", "clear number 250 "),
        ("The price is one fifty, علی.", "clear number 150 "),
        ("بھائی one thirty thousand dollars", "clear amount 130000 dollar "),
        ("يعني we need it by the end of March.", "clear month 3 "),
    ] {
        let both = short(&settle("en", line, line, ""));
        assert!(both.iter().any(|row| row.starts_with(fact)), "{line}: {both:#?}");
        let plain: String = line.chars().filter(|c| c.is_ascii()).collect();
        assert_eq!(kinds_and_values(&both), kinds_and_values(&short(&settle("en", plain.trim(), plain.trim(), ""))), "{line}");
    }
    let settled = settle("en", "محمد we donot agree", "محمد we do agree", "");
    assert!(short(&settled).iter().any(|row| row.starts_with("checking")), "{:#?}", short(&settled));
    // Digits and marks of Arabic alone are no Arabic words, and English words in it are read as before.
    for (line, facts) in [("Pay ٥٠٠٠ riyals، please", 1), ("The minimum 54 كرسي before the 15th of February.", 2)] {
        assert_eq!(finished(&heard(line, "en"), &names()).1.len(), facts, "{line}");
    }
}

/// Every English line of the shared list, with a name in Arabic letters behind it and a word of Urdu before it: they do what an English
/// word does there. (Not nothing at all: "at 5.30" is a time only at the end of a line.)
#[test]
fn a_word_of_arabic_or_urdu_changes_no_fact_of_an_english_line() {
    let data: Value = serde_json::from_str(include_str!("../../madad-core/data/key_facts.json")).unwrap();
    let rows = data["read"].as_array().unwrap().iter().filter(|row| row["lang"] == "en").map(|row| row["text"].as_str().unwrap());
    let lines: Vec<&str> = rows.filter(|text| text.is_ascii()).collect();
    assert!(lines.len() > 300, "{}", lines.len());
    let facts = |line: &str| short(&settle("en", line, line, ""));
    let mut changed = Vec::new();
    for line in lines {
        let behind = |word: &str| facts(&format!("{} {word}", line.trim_end_matches('.')));
        let before = |word: &str| facts(&format!("{word} {line}"));
        for (mixed, plain) in [(behind("محمد"), behind("friend")), (before("بھائی"), before("friend"))] {
            if kinds_and_values(&mixed) != kinds_and_values(&plain) {
                changed.push(format!("{line}: {:?} and not {:?}", kinds_and_values(&mixed), kinds_and_values(&plain)));
            }
        }
    }
    assert!(changed.is_empty(), "{}:\n{}", changed.len(), changed.join("\n"));
}

/// The shared rules leave a "not" alone where the other ear wrote a word that may hold one. It was grey then, though the two ears had
/// written two things.
#[test]
fn a_not_that_only_one_ear_has_is_always_a_doubt() {
    // How many "not" of the line both ears have.
    for (line, other, both_have) in [
        ("الورشة مب فاتحة اليوم.", "الورشة مبفاتحة اليوم.", 0),
        ("ميوسف، خالد يدفع اليوم.", "موسى فخالد يدفع اليوم.", 0),
        ("السعر ما ينفع اليوم.", "السعر ينفع اليوم.", 0),
        // Another "not", that both ears have, says nothing about this one.
        ("السعر مو ثابت.", "السعر موثابت.", 0),
        ("ما عندنا مشكلة. السعر مو ثابت.", "ما عندنا مشكلة. السعر موثابت.", 1),
        ("السعر مو ثابت. ما عندنا مشكلة.", "السعر موثابت. ما عندنا مشكلة.", 1),
        ("ما نوافق على السعر ولا ندفع مقدم.", "ما نوافق على السعر وندفع مقدم.", 1),
    ] {
        for (one, two) in [(line, other), (other, line)] {
            let names = names();
            let job = job(one, "ar", words(one, &[]), &names);
            for settled in [with_ear2(&job, &ear2(two), &names), with_late_ear2(&job, &ear2(two), &names)] {
                let nots = settled.facts.iter().filter(|f| f.kind == "not" || f.readings.iter().any(|r| r.kind.as_deref() == Some("not")));
                let (shared, alone): (Vec<&Fact>, Vec<&Fact>) = nots.partition(|f| f.readings.iter().any(|r| r.ears == 2));
                assert_eq!(shared.len(), both_have, "{one} / {two}: {:?}", short(&settled));
                assert!(!alone.is_empty() && alone.iter().all(|f| state(f) == "checking"), "{one} / {two}: {:?}", short(&settled));
            }
        }
    }
    // "It is" and "it's" are the same words.
    for (one, two) in [
        ("It is not included.", "It's not included."),
        ("The price is fixed and we are not late.", "The price is fixed and we're not late."),
        ("I am not sure.", "I'm not sure."),
        ("We will not pay, and it is not included, and it is free.", "We'll not pay, and it's not included, and it is free."),
    ] {
        for (one, two) in [(one, two), (two, one)] {
            let rows = short(&settle("en", one, two, ""));
            let nots: Vec<&String> = rows.iter().filter(|row| row.contains("not")).collect();
            assert!(!nots.is_empty() && nots.iter().all(|row| row.starts_with("clear")), "{one} / {two}: {rows:?}");
        }
    }
    // And a comma parts them.
    for (one, two) in [
        ("It is not included.", "It's included."),
        ("It is not included.", "He's not included, it is."),
        ("Yes it is, not on Friday.", "Yes it's not, on Friday."),
        ("We are, not late.", "We're not late."),
    ] {
        for (one, two) in [(one, two), (two, one)] {
            let rows = short(&settle("en", one, two, ""));
            assert!(rows.iter().any(|row| row.starts_with("checking")), "{one} / {two}: {rows:?}");
        }
    }
    // Two different "not" of one line: each ear has one of them, and they are not one that both have heard. One is an Arabic or Urdu word in a
    // line that is read as English, or a word that may hold one.
    for (lang, one, two) in [
        ("en", "The breakfast مو included and we agree.", "The breakfast included and we do not agree."),
        ("en", "We do agree. The breakfast مو included.", "We do not agree. The breakfast included."),
        ("en", "The breakfast نہیں included and we agree.", "The breakfast included and we do not agree."),
        ("en", "We do agree. The breakfast نہیں included.", "We do not agree. The breakfast included."),
        ("en", "The breakfast مو included and lunch included.", "The breakfast included and lunch مو included."),
        ("ar", "السعر موثابت والعقد جاهز.", "السعر ثابت والعقد مو جاهز."),
        ("ar", "العقد جاهز والسعر موثابت.", "العقد مو جاهز والسعر ثابت."),
        ("en", "The breakfast مو included, lunch is free.", "The breakfast included, مو lunch is free."),
        ("en", "مو included.", "included مو."),
        ("en", "We do not agree but we pay.", "We do agree but we do not pay."),
        ("en", "No, not on Friday.", "No, on Friday."),
        // The "not" in "can't" stands behind "can", and the one in ماندفع before ندفع.
        ("en", "We can, not today.", "We can't, today."),
        ("en", "Yes we will, not on Friday.", "Yes we won't, on Friday."),
        ("ar", "اليوم ندفع ما نستلم.", "اليوم ماندفع نستلم."),
        ("ar", "ندفع، ما نرسل.", "ماندفع، نرسل."),
        // Both parts of the line are said with the same words.
        ("en", "Lunch is not included. Dinner is included.", "Lunch is included. Dinner is not included."),
        ("en", "Khalid said it is not ready. Omar said it is ready.", "Khalid said it is ready. Omar said it is not ready."),
        ("ar", "أحمد قال ما يدفع وخالد قال يدفع.", "أحمد قال يدفع وخالد قال ما يدفع."),
        ("ur", "کھانا شامل نہیں ہے، ہوٹل شامل ہے۔", "کھانا شامل ہے، ہوٹل شامل نہیں ہے۔"),
        // ولا is "and not" and "or", and only who hears it knows which.
        ("ar", "نوافق على السعر ولا ندفع مقدم.", "نوافق على السعر وندفع مقدم."),
        ("ar", "نوافق وندفع ولا نرسل.", "نوافق ولا ندفع ونرسل."),
        ("en", "We do not agree.", "We agree, do not pay."),
        ("en", "We don't agree but we pay.", "We agree but we do not pay."),
        ("ur", "شامل نہیں ہے۔ طے ہے۔", "شامل ہے۔ طے نہیں ہے۔"),
        ("ur", "قیمت شامل نہیں ہے اور رقم طے ہے۔", "qeemat shamil hai aur raqam tay nahi hai."),
        ("ur", "قیمت شامل ہے اور رقم طے نہیں ہے۔", "qeemat shamil nahi hai aur raqam tay hai."),
        ("ar", "ما نوافق ولا ندفع.", "نوافق ما ندفع."),
        // These Urdu words have no letter that Arabic has not.
        ("en", "Please مت send it, بھائی.", "Please send it, بھائی."),
        ("en", "بھائی we pay بنا tax.", "بھائی we pay tax."),
    ] {
        for (one, two) in [(one, two), (two, one)] {
            let names = names();
            let job = job(one, lang, words(one, &[]), &names);
            for settled in [with_ear2(&job, &ear2(two), &names), with_late_ear2(&job, &ear2(two), &names)] {
                let nots: Vec<&Fact> = settled.facts.iter().filter(|f| f.kind == "not" || f.readings.iter().any(|r| r.kind.as_deref() == Some("not"))).collect();
                // "Today" and "not today": both ears have the day, and one of them a "not" there.
                let is_alone = |f: &Fact| f.readings.iter().all(|r| r.ears < 2 || (f.kind != "not" && r.kind.as_deref() != Some("not")));
                assert!(!nots.is_empty() && nots.iter().all(|f| state(f) == "checking" && is_alone(f)), "{one} / {two}: {:?}", short(&settled));
            }
        }
    }
    // The same word at the same place in both ears is one that both have heard.
    for line in ["The breakfast مو included and we do not agree.", "We agree, but the breakfast نہیں included."] {
        let same = settle("en", line, line, "");
        assert!(same.facts.iter().all(|f| state(f) == "clear"), "{line}: {:?}", short(&same));
    }
    // Said twice by one ear and once by the other: nothing is lost. And one word in both ears, where only a comma tells what it means.
    for (lang, one, two) in [
        ("ar", "لا ما نقدر اليوم.", "ما نقدر اليوم."),
        ("ar", "كود الباب 03791، ولا تعطيه أحد.", "كود الباب 03791 ولا تعطيه أحد"),
        ("ar", "آخر كلام 9000 ريال، ولا فلس أقل.", "آخر كلام 9000 ريال ولا فلس أقل"),
    ] {
        let twice = settle(lang, one, two, "");
        assert!(twice.facts.iter().all(|f| state(f) != "checking"), "{one}: {:#?}", short(&twice));
    }
    // An answer is stricter: a "no" that a comma makes in one ear only stays a question, though both ears wrote the word.
    let (one, two) = ("The reference is 04872, no, wait, 03450.", "The reference is 04872, no wait, 03450.");
    for (one, two) in [(one, two), (two, one)] {
        let settled = settle("en", one, two, "");
        let answers: Vec<&str> = settled.facts.iter().filter(|f| f.readings.iter().any(|r| r.kind.as_deref() == Some("yesno")) || f.kind == "yesno").map(state).collect();
        assert_eq!(answers, ["checking"], "{one} / {two}: {:#?}", short(&settled));
    }
}

/// Two parts of a line, and in each of them one ear or the other has a "not" of any kind, or none: where only one of them has it, the line
/// is never sure, whatever stands in the other part.
#[test]
fn a_not_in_one_part_of_a_line_never_answers_for_one_in_the_other_part() {
    let mut wrong = Vec::new();
    for (lang, parts, nots) in [
        ("en", ["The breakfast {}included", "the lunch {}included."], &["", "not ", "مو ", "نہیں ", "ما "][..]),
        ("en", ["We do {}agree", "it is {}fixed."], &["", "not ", "مو ", "نہیں "]),
        ("ar", ["السعر {}ثابت", "العقد {}جاهز."], &["", "مو ", "مو", "مب ", "ليس "]),
        ("ur", ["قیمت {}شامل ہے", "رقم {}طے ہے۔"], &["", "نہیں ", "نہ "]),
        ("ur", ["قیمت شامل {}ہے", "رقم طے {}ہے۔"], &["", "نہیں ", "نہ "]),
        ("en", ["We {}agree", "we {}pay."], &["", "do not ", "don't ", "will not ", "cannot "]),
        ("en", ["It is {}fixed", "it is {}paid."], &["", "not ", "never "]),
    ] {
        let (names, and) = (names(), if lang == "en" { " and " } else { " و " });
        let all: Vec<[&str; 2]> = nots.iter().flat_map(|a| nots.iter().map(|b| [*a, *b])).collect();
        let line = |with: &[&str; 2]| [0, 1].map(|n| parts[n].replace("{}", with[n])).join(and);
        for (one, two) in all.iter().flat_map(|one| all.iter().map(move |two| (one, two))) {
            let is_same = (0..2).all(|n| one[n].is_empty() == two[n].is_empty());
            let (first, second) = (line(one), line(two));
            let job = job(&first, lang, words(&first, &[]), &names);
            for (when, settled) in [("in time", with_ear2(&job, &ear2(&second), &names)), ("late", with_late_ear2(&job, &ear2(&second), &names))] {
                let is_sure = settled.facts.iter().all(|f| state(f) == "clear");
                // The very same words are sure. Two other words for the same may be a doubt.
                if (!is_same && is_sure) || (one == two && !is_sure) {
                    wrong.push(format!("{lang}, {when}: {first} / {second}: {:?}", short(&settled)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of them: {:#?}", wrong.len(), &wrong[..wrong.len().min(12)]);
}

#[test]
fn a_name_that_is_not_sure_belongs_to_nobody() {
    let two = |a: &str, b: &str| {
        let one = |id: &str, form: &str| NameIn { id: id.into(), kind: None, forms: vec![form.into()] };
        NameList::new(&[one("a", a), one("b", b)])
    };
    let name = |line: &str, names: &NameList| {
        let fact = finished(&heard(line, "en"), names).1.into_iter().find(|f| f.kind == "name").expect("a name");
        (fact.value.and_then(|v| v.as_str().map(str::to_string)), fact.name_id)
    };
    // both sound like it: no value, so nobody takes one of them
    assert_eq!(name("Mohamed Ali will pay it", &two("Mohammed Ali", "Muhammad Ali")), (None, None));
    // only near: what was heard, and no person
    assert_eq!(name("Khalid Al Mansour will pay it", &two("Khalid Al Mansoori", "Sara")), (Some("Khalid Al Mansour".into()), None));
}

/// Ear 1 wrote the "not" and the name behind it as one word, and the names came only after the line had ended, so it had only its
/// "not". Two facts with one id: nobody could reach the second one again, and it stayed "checking" until the call was over.
#[test]
fn two_facts_of_one_word_do_not_share_an_id() {
    let one = |id: &str, forms: [&str; 2]| NameIn { id: id.into(), kind: None, forms: forms.map(String::from).to_vec() };
    let names = NameList::new(&[one("david", ["David", "ديفيد"]), one("omar", ["Omar", "عمر"])]);
    let first = "سوي كول مع عمر موديفيد.";
    let job = job(first, "ar", words(first, &[]), &NameList::new(&[]));
    assert_eq!(job.facts.iter().map(|f| f.kind.as_str()).collect::<Vec<_>>(), ["not"], "the line as it ended");
    let mut both = 0;
    for second in ["سوي كول مع عمر مديفيد.", "سوي كول مع عمر مو ديفيد.", "سوي كول مع عمر موديفيد.", "سوي كول مع عمر.", "سوي كول مع عمر مو سارة."] {
        for settled in [with_ear2(&job, &ear2(second), &names), with_late_ear2(&job, &ear2(second), &names)] {
            let ids: Vec<&str> = settled.facts.iter().map(|f| f.id.as_str()).filter(|id| !id.is_empty()).collect();
            for old in &job.facts {
                assert_eq!(ids.iter().filter(|id| **id == old.id).count(), 1, "{second}: {} of {ids:?}", old.id);
                let now = settled.facts.iter().find(|f| f.id == old.id).unwrap();
                assert_eq!(now.kind, old.kind, "{second}: {} is still what it was", old.id);
            }
            both += usize::from(["not", "name"].iter().all(|kind| settled.facts.iter().any(|f| f.kind == *kind && at(&settled.shown.text, f.in_shown) != "عمر")));
        }
    }
    assert!(both > 0, "no line had both facts in one word, so this proves nothing");
}

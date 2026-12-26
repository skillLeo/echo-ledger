//! "I will see", the way people really say it, after our user read the price back: it is no yes and it is no no. Nothing is
//! agreed, and the price they offered stays where it is. A yes in the same place is taken, so the calls here are real ones.

mod common;

use common::{Call, WELL, from, line, topic};
use madad_agreed::FilePoint;
use madad_record::record::{AgreedState, Side};
use serde_json::json;

/// A language: the languages an engine may also call it, what they offer, a yes, and twenty ways to put it off.
struct Speech {
    langs: &'static [&'static str],
    offer: &'static str,
    yes: &'static str,
    puts_off: [&'static str; 20],
}

const SPEECHES: [Speech; 3] = [
    Speech {
        langs: &["ar", "ur"],
        offer: "الموقع بخمسة آلاف ريال.",
        yes: "نعم، تمام.",
        puts_off: [
            "بشوف.",
            "إن شاء الله خير.",
            "نشوف.",
            "خليني أشوف.",
            "بشوف وأرد عليك.",
            "بفكر فيها.",
            "خليني أفكر شوي.",
            "بعدين.",
            "الله يسهل.",
            "ربك كريم.",
            "يصير خير.",
            "خير إن شاء الله.",
            "بنشوف وش يصير.",
            "أعطيني وقت.",
            "أراجعها وأكلمك.",
            "بكرة أعطيك خبر.",
            "أشاور وأرجع لك.",
            "مو متأكد الحين.",
            "لا تستعجل علي.",
            "سأرى.",
        ],
    },
    Speech {
        langs: &["ur", "ar"],
        offer: "ویب سائٹ پانچ ہزار ریال کی ہے۔",
        yes: "جی ہاں، ٹھیک ہے۔",
        puts_off: [
            "دیکھتے ہیں۔",
            "میں دیکھتا ہوں۔",
            "میں دیکھتی ہوں۔",
            "سوچ کر بتاتا ہوں۔",
            "سوچ کے بتاتی ہوں۔",
            "ان شاء اللہ دیکھیں گے۔",
            "اللہ خیر کرے گا۔",
            "بعد میں بتاتا ہوں۔",
            "ابھی کچھ کہہ نہیں سکتا۔",
            "تھوڑا وقت دیں۔",
            "کل بتاؤں گا۔",
            "گھر میں مشورہ کر لوں۔",
            "دیکھ کر بتاتے ہیں۔",
            "سوچنا پڑے گا۔",
            "ذرا سوچنے دیں۔",
            "چلیں دیکھتے ہیں۔",
            "ہو جائے گا ان شاء اللہ۔",
            "میں آپ کو فون کرتا ہوں۔",
            "جلدی کیا ہے۔",
            "غور کرتے ہیں۔",
        ],
    },
    Speech {
        langs: &["ur-Latn", "en", "ur"],
        offer: "Website paanch hazaar riyal ki hai.",
        yes: "Haan, theek hai.",
        puts_off: [
            "Dekhte hain.",
            "Soch ke batata hoon.",
            "Main dekhta hoon.",
            "Main dekhti hoon.",
            "Soch kar batati hoon.",
            "Inshallah dekhenge.",
            "Allah khair karega.",
            "Baad mein batata hoon.",
            "Abhi kuch keh nahi sakta.",
            "Thora time dein.",
            "Kal bataunga.",
            "Ghar mein mashwara kar loon.",
            "Dekh kar batate hain.",
            "Sochna parega.",
            "Zara sochne dein.",
            "Chalein dekhte hain.",
            "Ho jayega inshallah.",
            "Main aap ko call karta hoon.",
            "Jaldi kya hai.",
            "Ghaur karte hain.",
        ],
    },
];

/// The app was agreed in an earlier call. They offer the website, and our user reads it back: aloud, or he taps that he did.
fn waits_for_them(speech: &Speech, aloud: bool) -> Call {
    let mut call = Call::new(speech.langs[0]);
    let agreed = json!({"value": {"kind": "amount", "value": 2_000, "unit": "SAR"}, "proof": [{
        "kind": "call", "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them",
        "at": "2026-12-01T15:12:00+03:00", "playable": true, "quote": "Two thousand.", "quote_lang": "en"}]});
    call.file(vec![FilePoint { topic: topic("t-app"), version: 1, deal: Some(from(agreed)), offer: None }]);
    if aloud {
        call.read_out(speech.offer);
    } else {
        call.them(speech.offer);
        call.act(|deals, now| deals.read_back(now));
        call.ms += 3_000;
        call.act(|deals, now| deals.i_said_it(now));
    }
    assert!(call.state_now() == AgreedState::WaitingThem, "nobody waits for them: {}", speech.offer);
    call
}

/// They say it, in what the engine takes for `lang`. `yes_by_mistake`: both ears took it for a yes.
fn they_say(call: &mut Call, text: &str, lang: &str, yes_by_mistake: bool) {
    let at = [call.ms + 600, call.ms + 2_600];
    let id = call.next_id(Side::Them);
    let mut said = line(&id, Side::Them, at, text, lang, WELL);
    if yes_by_mistake {
        said.facts.retain(|fact| fact.kind != "yesno");
        said.facts.push(from(json!({
            "id": format!("{id}/yes"), "kind": "yesno", "value": "yes", "state": "clear", "ears": 2,
            "in_shown": [0, 1], "sound": at, "soft": false,
        })));
    }
    call.give(said);
}

/// What is wrong when they have only put it off: the price must stand there as an offer, and what was agreed before stays.
fn faults(call: &Call) -> Vec<String> {
    let (offer, deal, before) = (call.offer("t-website"), call.deal("t-website"), call.deal("t-app"));
    [
        (call.state_now() == AgreedState::Agreed).then(|| "it was taken for a yes".to_string()),
        call.seen.green.is_some().then(|| "a green card is out".to_string()),
        deal.map(|value| format!("{value} is agreed")),
        (offer != Some(5_000.0)).then(|| format!("the offer is {offer:?}")),
        (before != Some(2_000.0)).then(|| format!("what was agreed before is {before:?}")),
    ]
    .into_iter()
    .flatten()
    .collect()
}

/// Every way to put it off, in each of the languages the engine may name for it.
fn every_way() -> impl Iterator<Item = (&'static Speech, &'static str, &'static str)> {
    SPEECHES.iter().flat_map(|speech| speech.puts_off.iter().flat_map(move |text| speech.langs.iter().map(move |lang| (speech, *text, *lang))))
}

#[test]
fn putting_it_off_is_no_yes_and_the_offer_stays() {
    let mut wrong = Vec::new();
    for (speech, text, lang) in every_way() {
        for (aloud, yes_by_mistake) in [(true, false), (false, false), (true, true), (false, true)] {
            let mut call = waits_for_them(speech, aloud);
            they_say(&mut call, text, lang, yes_by_mistake);
            let at_once = faults(&call);
            call.me("Thank you, James.");
            let later = faults(&call);
            if !(at_once.is_empty() && later.is_empty() && call.seen.cards.is_empty()) {
                wrong.push(format!("{lang}: {text} (aloud {aloud}, yes by mistake {yes_by_mistake}): {at_once:?}, then {later:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

/// "Yes, okay." and right behind it "Let me think": the yes is gone, and the price is an offer again.
#[test]
fn putting_it_off_behind_a_yes_makes_it_an_offer_again() {
    let mut wrong = Vec::new();
    for (speech, text, lang) in every_way() {
        let mut call = waits_for_them(speech, true);
        call.them(speech.yes);
        assert!(call.state_now() == AgreedState::Agreed && call.deal("t-website") == Some(5_000.0), "no yes: {}", speech.yes);
        they_say(&mut call, text, lang, false);
        let found = faults(&call);
        if !found.is_empty() {
            wrong.push(format!("{lang}: {} {text}: {found:?}", speech.yes));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

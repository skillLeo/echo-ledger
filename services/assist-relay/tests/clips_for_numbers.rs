//! A line with a price, a date, a number, a name or a "not" never misses its second ear because the call has cut too much sound: what is
//! cut early, in a pause, gives way first, and then a line of ordinary words.

mod stage;

use madad_engines::EngineError;
use madad_sound::{Encoder, Format, Side};
use serde_json::{Value, json};
use stage::{App, EAR2, Relay, fails, relay, says};

/// When somebody speaks in a call of five and a half minutes, in tenths of a second: from and to. In a third of it both sides speak at once.
const ME: &[(u64, u64)] = &[
    (10, 40), (44, 63), (82, 111), (130, 155), (170, 187), (203, 218), (221, 237), (256, 301), (304, 318), (338, 354), (372, 388), (406, 422),
    (440, 500), (516, 531), (534, 564), (580, 597), (614, 631), (648, 662), (677, 723), (744, 769), (786, 823), (840, 861), (864, 889), (909, 966),
    (981, 991), (995, 1034), (1052, 1069), (1084, 1109), (1112, 1147), (1205, 1223), (1240, 1255), (1258, 1282), (1285, 1292), (1310, 1330),
    (1348, 1378), (1393, 1425), (1440, 1467), (1471, 1486), (1502, 1521), (1541, 1554), (1571, 1596), (1599, 1612), (1626, 1640), (1654, 1670),
    (1690, 1709), (1724, 1749), (1752, 1776), (1790, 1845), (1863, 1884), (1887, 1904), (1919, 1972), (1991, 2052), (2069, 2137), (2152, 2174),
    (2189, 2207), (2225, 2275), (2294, 2339),
];
const THEM: &[(u64, u64)] = &[
    (10, 75), (93, 130), (133, 174), (191, 209), (213, 232), (246, 276), (281, 292), (307, 349), (367, 389), (394, 414), (433, 453), (456, 487),
    (507, 556), (573, 594), (598, 614), (628, 650), (653, 668), (685, 694), (698, 738), (756, 788), (792, 806), (821, 827), (831, 851), (855, 882),
    (897, 914), (920, 942), (957, 963), (968, 980), (984, 999), (1020, 1030), (1034, 1059), (1062, 1100), (1120, 1168), (1183, 1209), (1213, 1249),
    (1266, 1315), (1332, 1374), (1390, 1419), (1423, 1431), (1435, 1448), (1468, 1518), (1575, 1613), (1618, 1636), (1657, 1697), (1713, 1750),
    (1754, 1770), (1774, 1787), (1806, 1825), (1829, 1869), (1883, 1932), (1946, 1986), (1990, 1999), (2012, 2060), (2078, 2090), (2093, 2132),
    (2151, 2185), (2198, 2247), (2264, 2305), (2322, 2333), (2337, 2367), (2371, 2400), (2416, 2461), (2480, 2495), (2498, 2525), (2529, 2536),
    (2557, 2599), (2602, 2614), (2636, 2658), (2665, 2680), (2684, 2696), (2713, 2746), (2749, 2777), (2796, 2828), (2831, 2857), (2875, 2924),
    (2939, 2976), (2980, 2990), (3006, 3050), (3067, 3086), (3090, 3113),
];

/// Its lines: whether it is the other side's, from, to, when the live engine has finished it, and whether it has something that must not be wrong.
const LINES: &[(bool, u64, u64, u64, bool)] = &[
    (false, 12, 59, 67, true), (true, 11, 73, 82, true), (false, 82, 110, 118, true), (false, 128, 151, 159, true), (true, 94, 173, 182, true),
    (false, 168, 184, 193, true), (true, 190, 233, 241, true), (false, 203, 234, 242, true), (true, 246, 292, 300, true), (false, 257, 317, 325, true),
    (true, 307, 349, 358, true), (false, 338, 350, 358, true), (false, 372, 385, 393, true), (true, 368, 414, 423, true), (false, 406, 420, 429, true),
    (true, 435, 485, 494, true), (false, 440, 498, 506, true), (false, 515, 547, 555, true), (true, 507, 554, 563, true), (false, 552, 562, 569, false),
    (false, 578, 593, 601, false), (true, 574, 612, 621, true), (false, 612, 628, 636, true), (false, 648, 659, 666, true), (true, 628, 667, 676, true),
    (false, 674, 721, 729, true), (true, 685, 738, 747, false), (false, 743, 766, 773, false), (true, 757, 805, 813, true), (false, 785, 820, 827, true),
    (true, 821, 881, 889, true), (false, 839, 886, 894, true), (true, 897, 940, 948, true), (false, 907, 964, 972, true), (true, 956, 996, 1005, true),
    (false, 980, 1031, 1039, true), (false, 1052, 1066, 1074, true), (true, 1019, 1098, 1107, true), (false, 1085, 1146, 1154, true),
    (true, 1119, 1166, 1176, true), (false, 1205, 1220, 1228, true), (true, 1183, 1247, 1256, true), (false, 1240, 1252, 1261, true),
    (false, 1256, 1289, 1297, true), (true, 1265, 1314, 1323, true), (false, 1308, 1328, 1336, true), (true, 1332, 1373, 1381, true),
    (false, 1346, 1375, 1383, true), (false, 1393, 1423, 1431, true), (true, 1390, 1447, 1456, true), (false, 1439, 1482, 1490, true),
    (true, 1469, 1516, 1524, true), (false, 1501, 1518, 1526, true), (false, 1541, 1552, 1560, true), (false, 1570, 1609, 1617, true),
    (true, 1576, 1636, 1646, true), (false, 1625, 1637, 1647, true), (false, 1653, 1668, 1676, true), (true, 1657, 1694, 1703, true),
    (false, 1689, 1705, 1713, true), (false, 1724, 1745, 1753, true), (false, 1751, 1775, 1783, true), (true, 1711, 1786, 1794, true),
    (false, 1791, 1841, 1849, true), (true, 1807, 1868, 1878, true), (false, 1863, 1901, 1909, true), (true, 1883, 1931, 1940, true),
    (false, 1918, 1952, 1961, true), (false, 1958, 1968, 1976, true), (true, 1946, 1996, 2004, true), (false, 1991, 2051, 2059, true),
    (true, 2012, 2059, 2068, true), (true, 2077, 2131, 2140, true), (false, 2068, 2134, 2141, true), (false, 2150, 2170, 2178, true),
    (true, 2150, 2182, 2190, true), (false, 2187, 2206, 2213, true), (true, 2198, 2246, 2255, true), (false, 2225, 2273, 2281, true),
    (true, 2264, 2303, 2312, true), (false, 2292, 2338, 2346, true), (true, 2322, 2366, 2375, true), (true, 2370, 2389, 2398, true),
    (true, 2395, 2399, 2407, false), (true, 2416, 2460, 2468, true), (true, 2480, 2524, 2533, true), (true, 2527, 2534, 2543, false),
    (true, 2557, 2612, 2621, true), (true, 2636, 2695, 2704, true), (true, 2713, 2731, 2741, true), (true, 2737, 2776, 2784, true),
    (true, 2795, 2856, 2866, true), (true, 2875, 2921, 2930, true), (true, 2938, 2989, 2998, true), (true, 3005, 3047, 3055, true),
    (true, 3065, 3110, 3120, true),
];

const FACT: &str = "The price is 5,000 dollars now.";
const PLAIN: &str = "That is really good to hear.";

fn quiet() -> Vec<Vec<u8>> {
    let mut encoder = Encoder::new(Format::Opus).unwrap();
    (0..5).map(|_| encoder.encode(&[0; 320]).unwrap().as_ref().to_vec()).collect()
}

/// Plays the whole call: both sides send their sound all the time, and each line comes when the live engine had it. The lines that got no clip,
/// with whether they had a fact.
async fn plays(app: &mut App) -> Vec<bool> {
    let (quiet, voice) = (quiet(), app.voice.clone());
    let speaks = |of: &[(u64, u64)], at: u64| of.iter().any(|(from, to)| (*from..*to).contains(&at));
    let mut refused = Vec::new();
    let mut lines = LINES.iter().peekable();
    for at in 0..LINES.last().unwrap().3 + 80 {
        for (side, of) in [(Side::Me, ME), (Side::Them, THEM)] {
            app.piece(side, at * 100, if speaks(of, at) { &voice } else { &quiet }).await;
        }
        let wait = ((at + 1) * 100).saturating_sub(app.at_ms());
        app.pass(wait).await;
        while let Some((is_them, from, to, _, has_fact)) = lines.next_if(|line| line.3 <= at) {
            let text = if *has_fact { FACT } else { PLAIN };
            let words: Vec<_> = text.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
            let side = if *is_them { "them" } else { "me" };
            let told = app.no_clip.len();
            app.put("end", json!({"side": side, "ear_line": from * 100, "start_ms": from * 100, "end_ms": to * 100, "text": text, "words": words, "conf": 0.9, "lang": "en"})).await;
            app.pass(20).await;
            refused.extend(app.no_clip[told..].iter().map(|_| *has_fact));
        }
    }
    refused
}

#[tokio::test(start_paused = true)]
async fn a_line_with_a_number_has_its_second_ear_also_when_both_talk_at_once() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(400, FACT));
    let mut app = App::new(&relay, EAR2).await;
    let refused = plays(&mut app).await;
    let with_a_fact = refused.iter().filter(|has_fact| **has_fact).count();
    assert_eq!(with_a_fact, 0, "{} lines without a second ear, {:?}", refused.len(), app.no_clip);
}

/// Both sides speak without a breath, five seconds a line, and each line has a price. How many lines got no clip.
async fn speak_at_once(app: &mut App, secs: u64) -> usize {
    let voice = app.voice.clone();
    for at in 0..secs * 10 + 10 {
        for side in [Side::Me, Side::Them] {
            app.piece(side, at * 100, &voice).await;
        }
        app.pass(((at + 1) * 100).saturating_sub(app.at_ms())).await;
        for side in ["me", "them"] {
            // The sound goes on behind the last line.
            if at % 50 == 49 && at < secs * 10 {
                let (from, to) = ((at - 49) * 100, (at + 1) * 100);
                let words: Vec<_> = FACT.split_whitespace().map(|word| json!({"text": word, "conf": 0.97})).collect();
                app.put("end", json!({"side": side, "ear_line": from, "start_ms": from, "end_ms": to, "text": FACT, "words": words, "conf": 0.9, "lang": "en"})).await;
            }
        }
    }
    app.pass(2_000).await;
    app.no_clip.len()
}

/// One connection may have several recordings, and the clock of each begins at nothing: what was heard late in the one before says nothing about this one.
#[tokio::test(start_paused = true)]
async fn another_recording_on_the_same_connection_has_it_too() {
    let relay = relay();
    relay.stage.does("mai-2.5", says(400, FACT));
    let app = App::new(&relay, EAR2).await;
    let mut app = App::over(app.socket, true, "c-late", 900_000).await;
    is_quiet(&mut app, 10).await;
    app.line(FACT, "en", "").await;
    app.pass(3_000).await;
    assert_eq!(relay.stage.who(), ["mai-2.5"], "it was heard, {:?}", app.no_clip);
    let mut app = App::over(app.socket, true, "c-another", 0).await;
    assert_eq!(speak_at_once(&mut app, 200).await, 0, "{:?}", app.no_clip);
}

async fn is_quiet(app: &mut App, tenths: u64) {
    let (quiet, from_ms) = (quiet(), app.at_ms().next_multiple_of(100));
    for at_ms in (from_ms..from_ms + tenths * 100).step_by(100) {
        app.pass((at_ms + 100).saturating_sub(app.at_ms())).await;
        app.piece(Side::Them, at_ms, &quiet).await;
    }
}

/// They speak for as long as each of these, in tenths of a second, with 0.4 s between two; then the live engine ends the line with these words.
async fn speaks(app: &mut App, parts: &[(u64, &str)], lang: &str) {
    let (quiet, voice) = (quiet(), app.voice.clone());
    let start_ms = app.at_ms().next_multiple_of(100);
    let (mut at_ms, mut words, mut end_ms) = (start_ms, Vec::new(), start_ms);
    for (n, (tenths, text)) in parts.iter().enumerate() {
        let from_ms = at_ms;
        let is_last = n + 1 == parts.len();
        for (sound, many) in [(&voice, *tenths), (&quiet, if is_last { 7 } else { 4 })] {
            for _ in 0..many {
                app.pass((at_ms + 100).saturating_sub(app.at_ms())).await;
                app.piece(Side::Them, at_ms, sound).await;
                at_ms += 100;
            }
        }
        end_ms = from_ms + tenths * 100;
        let said: Vec<&str> = text.split_whitespace().collect();
        let one = (end_ms - from_ms) / said.len() as u64;
        words.extend((0..).zip(said).map(|(k, word)| json!({"text": word, "conf": 0.97, "start_ms": from_ms + k * one, "end_ms": from_ms + (k + 1) * one})));
    }
    let text = parts.iter().map(|part| part.1).collect::<Vec<_>>().join(" ");
    app.put("end", json!({"side": "them", "ear_line": start_ms, "start_ms": start_ms, "end_ms": end_ms, "text": text, "words": words, "conf": 0.9, "lang": lang})).await;
}

/// The line `parts`, of which a second engine heard only the beginning, as `early`. `whole`: what it says to the whole line. The first number, and
/// whether it was red at any time.
async fn heard_early(relay: &Relay, parts: &[(u64, &str)], early: &'static str, whole: Option<&'static str>, lang: &str) -> (Value, bool) {
    heard_early_in(relay, parts, early, whole, lang, &mut None).await
}

/// The same, and `kept`: the app at its end.
async fn heard_early_in(relay: &Relay, parts: &[(u64, &str)], early: &'static str, whole: Option<&'static str>, lang: &str, kept: &mut Option<App>) -> (Value, bool) {
    let mut app = App::new(relay, EAR2).await;
    // Nobody starts early before the language of a call is known, nor right behind a hole in the sound.
    relay.stage.does("mai-2.5", says(300, "OK."));
    is_quiet(&mut app, 5).await;
    speaks(&mut app, &[(10, if lang == "en" { "Good morning." } else if lang == "ar" { "صباح الخير" } else { "السلام علیکم" })], lang).await;
    is_quiet(&mut app, 20).await;
    relay.stage.does("mai-2.5", says(300, early));
    let first_ms = parts[0].0 * 100;
    // The engine changes its mind while they still speak.
    let stage = &relay.stage;
    let play = async {
        speaks(&mut app, parts, lang).await;
        app.pass(9_000).await;
    };
    let change = async {
        tokio::time::sleep(std::time::Duration::from_millis(first_ms + 850)).await;
        stage.does("mai-2.5", whole.map_or(fails(100, EngineError::Network), |whole| says(300, whole)));
    };
    tokio::join!(play, change);
    let asked = relay.stage.asked().iter().filter(|asked| asked.clip_ms < first_ms + 700 && asked.clip_ms > first_ms).count();
    assert_eq!(asked, 1, "an engine heard the beginning");
    // Nobody hears the line any more, so nothing in it waits: not the number, and nothing beside it.
    let ended = app.seen.iter().rposition(|(_, message)| message["type"] == "line.final").unwrap();
    let mut closed = None;
    for (_, message) in &app.seen[ended..] {
        let Some(facts) = message.pointer("/data/line/facts").and_then(Value::as_array) else { continue };
        let is_open = facts.iter().any(|fact| fact["state"] == "held" || fact["state"] == "checking");
        closed = if is_open { None } else { closed.or(message["at_ms"].as_u64()) };
    }
    if whole.is_none() {
        assert!(app.now_shown()["facts"].as_array().unwrap().iter().all(|fact| fact["state"] != "held"), "{}", app.now_shown());
        let last_ms = closed.expect("nothing is open") - app.seen[ended].1["at_ms"].as_u64().unwrap();
        assert!(last_ms < 1_500, "{early}: {last_ms} ms after the line, {}", app.now_shown());
    }
    let number = |line: &Value| line["facts"].as_array()?.iter().find(|fact| fact["kind"] == "amount").cloned();
    let was_red = app.seen.iter().filter_map(|(_, message)| number(message.pointer("/data/line")?)).any(|fact| fact["state"] == "checking");
    let price = number(app.now_shown()).expect("a price");
    *kept = Some(app);
    (price, was_red)
}

fn values(fact: &Value) -> Vec<f64> {
    let mut values: Vec<f64> = fact["readings"].as_array().unwrap().iter().filter_map(|one| one["value"].as_f64()).collect();
    values.sort_by(f64::total_cmp);
    values
}

/// They pause after the price and go on, and nobody hears the whole line after all. As in a real call: 74,000 was said, ear 1 wrote 470,000, and the
/// early answer with the right number was thrown away.
#[tokio::test(start_paused = true)]
async fn a_price_that_was_heard_only_in_the_pause_is_a_question_when_it_differs() {
    for (lang, one, rest, early) in [
        ("ar", "عمال الحصاد ياخذوا 470,000 ريال كل أسبوع،", "والغدا من عندي.", "عمال الحصاد ياخذوا 74 ألف ريال كل أسبوع."),
        ("en", "The workers get 470,000 riyals every week,", "and the lunch is on me.", "The workers get 74,000 riyals every week."),
        ("ur", "مزدور 470,000 روپے ہر ہفتے لیتے ہیں،", "اور کھانا میری طرف سے ہے۔", "مزدور 74,000 روپے ہر ہفتے لیتے ہیں۔"),
    ] {
        let relay = relay();
        let (price, was_red) = heard_early(&relay, &[(25, one), (12, rest)], early, None, lang).await;
        assert_eq!((price["state"].as_str(), values(&price), was_red), (Some("ask"), vec![74_000.0, 470_000.0], true), "{lang}: {price}");
        // Whoever hears the whole line counts, and the beginning does not.
        let relay = self::relay();
        let whole: &'static str = Box::leak(format!("{one} {rest}").into_boxed_str());
        let (price, was_red) = heard_early(&relay, &[(25, one), (12, rest)], early, Some(whole), lang).await;
        assert_ne!(price["state"], "ask", "{lang}: {price}");
        assert_eq!((values(&price), was_red), (vec![470_000.0], false), "{lang}: {price}");
    }
}

/// The date beside the price waits for nobody either, and is not checked.
#[tokio::test(start_paused = true)]
async fn what_stands_beside_such_a_question_does_not_wait() {
    let relay = relay();
    let parts = [(25, "We pay 470,000 riyals on 15 March for it,"), (12, "and the lunch is on me.")];
    let mut app = None;
    let (price, was_red) = heard_early_in(&relay, &parts, "We pay 74,000 riyals on 15 March for it.", None, "en", &mut app).await;
    assert_eq!((price["state"].as_str(), values(&price), was_red), (Some("ask"), vec![74_000.0, 470_000.0], true));
    let app = app.unwrap();
    let date = app.now_shown()["facts"].as_array().unwrap().iter().find(|fact| fact["kind"] == "date").unwrap();
    assert_eq!(date["state"], "not_checked", "{date}");
}

/// A "subah" that was heard there directly before the same number is a question too, as in a whole line.
#[tokio::test(start_paused = true)]
async fn a_morning_that_was_heard_only_in_the_pause_is_asked() {
    for (lang, one, rest, early) in [
        ("ur", "کیا آپ تین لاکھ روپے کل دیں گے،", "اور کھانا میری طرف سے ہے۔", "کیا آپ صبح تین لاکھ روپے کل دیں گے"),
        ("ur-Latn", "Aap teen lakh rupay kal dein ge,", "aur khana meri taraf se hai.", "Aap subah teen lakh rupay kal dein ge"),
    ] {
        let (price, was_red) = heard_early(&relay(), &[(25, one), (12, rest)], early, None, lang).await;
        assert_eq!((price["state"].as_str(), values(&price), was_red), (Some("ask"), vec![300_000.0, 325_000.0], true), "{lang}: {price}");
    }
    // And one before another word is not.
    let (price, was_red) = heard_early(&relay(), &[(25, "کیا آپ تین لاکھ روپے کل دیں گے،"), (12, "اور کھانا میری طرف سے ہے۔")], "کیا آپ صبح ہی تین لاکھ روپے کل دیں گے", None, "ur").await;
    assert_eq!((price["state"].as_str(), was_red), (Some("not_checked"), false), "{price}");
}

/// The same number stands there two times, and the "subah" only before one of them: only that one is asked.
#[tokio::test(start_paused = true)]
async fn a_morning_that_was_heard_only_in_the_pause_is_about_its_own_number() {
    let own = "کیا آپ تین لاکھ روپے ابھی اور تین لاکھ روپے کل ہی دیں گے،";
    for (early, wanted) in [
        ("کیا آپ تین لاکھ روپے ابھی اور صبح تین لاکھ روپے کل ہی دیں گے", ["not_checked", "ask"]),
        ("کیا آپ صبح تین لاکھ روپے ابھی اور تین لاکھ روپے کل ہی دیں گے", ["ask", "not_checked"]),
    ] {
        let mut app = None;
        heard_early_in(&relay(), &[(25, own), (12, "اور کھانا میری طرف سے ہے۔")], early, None, "ur", &mut app).await;
        let app = app.unwrap();
        let facts = app.now_shown()["facts"].as_array().unwrap();
        let states: Vec<&str> = facts.iter().filter(|fact| fact["kind"] == "amount").filter_map(|fact| fact["state"].as_str()).collect();
        assert_eq!(states, wanted, "{early}: {}", app.now_shown());
    }
}

/// The same number, a number that goes on after the pause ("four hundred", and then "and fifty"), a number that is lost there, and words that have
/// none: no question, and nothing is surer than with one ear.
#[tokio::test(start_paused = true)]
async fn what_was_heard_in_the_pause_makes_nothing_sure_and_no_needless_question() {
    for (parts, early) in [
        ([(25, "The workers get 74,000 riyals every week,"), (12, "and the lunch is on me.")], "The workers get 74,000 riyals every week."),
        ([(25, "The price for it is four hundred"), (12, "and fifty riyals for you.")], "The price for it is 400"),
        ([(25, "The price for it is 450"), (12, "riyals and the lunch is on me.")], "The price for it is 400"),
        ([(25, "The workers get 74,000 riyals every week,"), (12, "and the lunch is on me.")], "The workers get riyals every week."),
        ([(25, "The workers get 74,000 riyals every week,"), (12, "and the lunch is on me.")], "Good morning to all of you."),
    ] {
        let (price, was_red) = heard_early(&relay(), &parts, early, None, "en").await;
        assert_eq!((price["state"].as_str(), was_red), (Some("not_checked"), false), "{early}: {price}");
        assert_eq!(price["ears"], 1, "{early}");
    }
}

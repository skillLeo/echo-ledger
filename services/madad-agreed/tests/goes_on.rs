//! A relay that begins in the middle of a call, and one that was away while our user confirmed a yes by hand: it learns which
//! points there are, never what was agreed.

mod common;

use common::{Call, WELL, line, text_value, topic};
use madad_agreed::{FilePoint, KnownPoint, News, Said};
use madad_record::record::*;
use serde_json::json;

const YES: &str = "Yes, that works.";

fn known(id: &str, version: u32, topic: Topic) -> KnownPoint {
    KnownPoint {
        id: id.to_string(),
        version,
        topic,
        yes: (version > 0).then(|| format!("them-{version}")),
    }
}

fn named(id: &str, en: &str) -> Topic {
    common::from(json!({"id": id, "names": {"en": en, "ar": "", "ur": ""}}))
}

/// The call goes on with a relay that knows nothing of it but this.
fn goes_on(points: Vec<KnownPoint>) -> Call {
    let mut call = Call::new("en");
    call.act(|deals, now| deals.goes_on(now, points));
    call
}

/// The website was agreed twice and the app once before this relay was there.
fn second() -> Call {
    goes_on(vec![
        known("ag-2", 2, topic("t-website")),
        known("ag-4", 1, topic("t-app")),
    ])
}

#[test]
fn a_new_yes_is_counted_on_from_what_the_app_has() {
    let mut call = second();
    // Nothing is said about them here, so nothing is claimed about them.
    let deal = call.seen.now().expect("a message");
    assert!(deal.items.is_empty() && deal.state != AgreedState::Agreed);
    assert_eq!(call.seen.keeps, ["ag-2", "ag-4"]);
    assert_eq!(call.seen.before, ["t-website", "t-app"]);
    // The server may have an older deal than our user confirmed by hand: this tells which one the app has.
    let of = [(2, "them-2".to_string()), (1, "them-1".to_string())];
    assert_eq!(call.seen.before_of, of);

    call.them("The website is 4,500 riyals.");
    let item = call.item("t-website").expect("the point");
    assert!(item.id == "ag-2" && item.version == 2 && item.deal.is_none());
    assert!(call.offer("t-website") == Some(4_500.0) && call.item("t-app").is_none());
    assert_eq!(call.seen.keeps, ["ag-2", "ag-4"]);

    call.read_out("The website is 4,500 riyals.");
    call.them(YES);
    let item = call.item("t-website").expect("the point");
    assert!(item.version == 3 && call.deal("t-website") == Some(4_500.0));
    assert!(call.state_now() == AgreedState::Agreed && call.seen.cards.len() == 1);
    // This one is from here now. The other one still is not.
    assert_eq!(call.seen.here, ["ag-2"]);
    assert_eq!(
        (&call.seen.keeps[..], &call.seen.before[..]),
        (&["ag-4".to_string()][..], &["t-app".to_string()][..])
    );

    // A topic that nobody had before gets a number that is free.
    call.them("Care plan is 900 riyals.");
    assert_eq!(call.item("t-care").expect("a new point").id, "ag-5");
}

/// Of the deal that the app has only their yes is read, and only by its name. In a form that the server does not take it is none.
#[test]
fn a_point_of_the_app_says_which_yes_it_stands_on() {
    let ours = json!({"kind": "this_call", "line_id": "me-8", "start_ms": 1, "end_ms": 2, "said_by": "me", "quote": "x", "quote_lang": "en"});
    let line = |side: &str, id: &str| json!({"kind": "this_call", "line_id": id, "start_ms": 3, "end_ms": 4, "said_by": side, "quote": "Yes.", "quote_lang": "en"});
    let by_hand = |said_by: &str, at: &str| json!({"kind": "user", "text": "x", "at": at, "said_by": said_by});
    let of_file = json!({"kind": "call", "recording_id": "r_1", "said_by": "them", "quote": "x", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00"});
    const AT: &str = "2027-01-05T11:19:50+03:00";
    let mut rows = vec![
        (json!([ours, line("them", "them-9")]), Some("them-9")),
        // Agreed in another call: that is with the server in any case.
        (json!([of_file]), None),
        (json!([line("them", "them-9"), ours]), None),
        (json!([line("them", "them-9"), by_hand("me", AT)]), None),
        (json!([ours, line("me", "them-9")]), None),
        (json!([]), None),
        (json!("them-9"), None),
        (json!([ours, {"kind": 7, "said_by": ["them"]}]), None),
    ];
    for id in ["them-", "them-1234567890", "me-9", "them-9 ", "them-٩", "them--9", ""] {
        rows.push((json!([ours, line("them", id)]), None));
    }
    for at in [AT, "2027-01-05T08:19:50Z", "2027-01-05T08:19:50.123456Z", "2027-01-05T08:19:50.1-08:00"] {
        rows.push((json!([ours, by_hand("them", at)]), Some(at)));
    }
    for at in ["2027-01-05", "2027-01-05T08:19:50", "2027-01-05 08:19:50Z", "2027-01-05T08:19:50.Z", "2027-01-05T08:19:50.1234567Z", "2027-01-05T08:19:50+0300", "2027-01-05T08:19:5٠Z", "later", ""] {
        rows.push((json!([ours, by_hand("them", at)]), None));
    }
    for (proof, yes) in rows {
        let deal = json!({"value": {"kind": "a later one"}, "proof": proof});
        let item = json!({"id": "ag-1", "version": 1, "topic": topic("t-website"), "deal": deal, "offer": {"by": "them"}});
        let known: KnownPoint = common::from(item);
        assert_eq!(known.yes.as_deref(), yes, "{proof}");
        let call = goes_on(vec![known]);
        assert_eq!(call.seen.keeps, ["ag-1"]);
        assert_eq!(call.seen.before_of, [(1, yes.unwrap_or_default().to_string())]);
    }
    for deal in [json!(null), json!("yes"), json!({"proof": null})] {
        let nothing = json!({"id": "ag-1", "version": 1, "topic": topic("t-website"), "deal": deal});
        assert!(common::from::<KnownPoint>(nothing).yes.is_none());
    }
    let nothing = json!({"id": "ag-1", "version": 1, "topic": topic("t-website")});
    assert!(common::from::<KnownPoint>(nothing).yes.is_none());
}

/// A line of it was corrected in the app: there it is not agreed any more, and whoever has it saved has to hear that. A read back
/// that runs goes on.
#[test]
fn a_deal_that_is_gone_in_the_app_is_told_as_gone() {
    let mut call = second();
    call.them("The website is 4,500 riyals.");
    call.act(|deals, now| deals.read_back(now));
    let mut gone = known("ag-4", 1, topic("t-app"));
    gone.yes = None;
    call.act(|deals, now| deals.goes_on(now, vec![gone]));
    let of = [(2, "them-2".to_string()), (1, String::new())];
    assert_eq!(call.seen.before_of, of);
    assert_eq!(call.seen.keeps, ["ag-2", "ag-4"]);
    assert!(call.state_now() == AgreedState::ReadingBack);
    // What it said before that, once more: it is not agreed again by an older version.
    let older = known("ag-2", 1, topic("t-website"));
    call.act(|deals, now| deals.goes_on(now, vec![older]));
    assert_eq!(call.seen.before_of, of);
}

#[test]
fn an_older_deal_of_the_file_is_not_shown_as_the_newest() {
    for is_file_first in [false, true] {
        let mut call = Call::new("en");
        let proof = json!([{"kind": "call", "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them",
            "quote": "5,000 for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]);
        let value = json!({"kind": "amount", "value": 5_000, "unit": "SAR"});
        let point = FilePoint {
            topic: topic("t-website"),
            version: 1,
            deal: Some(common::from(json!({"value": value, "proof": proof}))),
            offer: None,
        };
        let points = vec![known("ag-3", 2, topic("t-website"))];
        if is_file_first {
            call.file(vec![point.clone()]);
            assert!(call.deal("t-website") == Some(5_000.0));
        }
        call.act(|deals, now| deals.goes_on(now, points));
        if !is_file_first {
            call.file(vec![point]);
        }
        assert!(
            call.item("t-website").is_none(),
            "file first: {is_file_first}"
        );
        assert_eq!(call.seen.keeps, ["ag-3"]);
        call.them("The website is 4,500 riyals.");
        let item = call.item("t-website").expect("the point");
        assert!(item.id == "ag-3" && item.version == 2 && item.deal.is_none());
    }
}

/// Another call agreed on 5,000 while this one goes on, and in this one both had said yes once before the relay was there. The
/// deal of the file has the same count, and it is not the one of this call.
#[test]
fn a_deal_of_the_file_with_the_same_count_is_not_the_one_of_this_call() {
    let proof = json!([{"kind": "call", "recording_id": "r_1", "start_ms": 1_000, "end_ms": 2_000, "said_by": "them",
        "quote": "5,000 for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]);
    let value = json!({"kind": "amount", "value": 5_000, "unit": "SAR"});
    let point = FilePoint {
        topic: topic("t-website"),
        version: 1,
        deal: Some(common::from(json!({"value": value, "proof": proof}))),
        offer: None,
    };
    for has_yes in [true, false] {
        let mut call = Call::new("en");
        call.file(vec![point.clone()]);
        let mut of_app = known("ag-1", 1, topic("t-website"));
        of_app.yes.take_if(|_| !has_yes);
        call.act(|deals, now| deals.goes_on(now, vec![of_app]));
        // Without a yes of this call it is the deal of the file that the app shows as well.
        assert_eq!(call.item("t-website").is_none(), has_yes);
        assert_eq!(call.seen.before_of.len(), usize::from(has_yes));
    }
}

#[test]
fn its_own_word_that_comes_back_changes_nothing() {
    let mut call = Call::new("en");
    call.read_out("The website is 5,000 riyals.");
    call.them(YES);
    let count = call.seen.deals.len();
    for version in [1, 0] {
        let points = vec![known("ag-1", version, topic("t-website"))];
        call.act(|deals, now| deals.goes_on(now, points));
    }
    assert_eq!(call.seen.deals.len(), count);
    assert!(call.seen.keeps.is_empty() && call.deal("t-website") == Some(5_000.0));
    assert_eq!(call.seen.here, ["ag-1"]);

    // The same for a point that came up in the call, also after it got the topic of the file.
    let price = |topic: Topic| {
        News::Said(Said {
            line_id: "them-9".to_string(),
            fact_id: None,
            side: Side::Them,
            speaker: None,
            topic,
            value: text_value("Included"),
            asked: false,
        })
    };
    let mut call = Call::new("en");
    for (at, topic) in [named("c-1", "Mobile app"), topic("t-app")]
        .into_iter()
        .enumerate()
    {
        call.them("The mobile app comes with it.");
        let mut news = price(topic);
        if let News::Said(said) = &mut news {
            said.line_id = format!("them-{}", at + 1);
        }
        let pick = call.deals.pick();
        call.act(|deals, now| deals.said(now, pick, vec![news]));
        let count = call.seen.deals.len();
        let points = vec![known("ag-1", 0, named("c-1", "Mobile app"))];
        call.act(|deals, now| deals.goes_on(now, points));
        assert!(call.seen.deals.len() == count && call.seen.keeps.is_empty());
    }
}

/// An app says its points again when its connection comes back. The question that our user has just asked is still open then.
#[test]
fn the_same_points_said_again_do_not_end_a_read_back() {
    let mut call = second();
    call.read_out("The website is 4,500 riyals.");
    let count = call.seen.deals.len();
    let points = vec![
        known("ag-2", 2, topic("t-website")),
        known("ag-4", 1, topic("t-app")),
    ];
    call.act(|deals, now| deals.goes_on(now, points));
    assert!(call.seen.deals.len() == count && call.state_now() == AgreedState::WaitingThem);
    call.them(YES);
    let item = call.item("t-website").expect("the point");
    assert!(item.version == 3 && call.deal("t-website") == Some(4_500.0));
}

#[test]
fn without_a_file_there_is_nothing_to_go_on_from() {
    let mut call = Call::with_file("en", None);
    let count = call.seen.deals.len();
    let points = vec![known("ag-2", 2, topic("t-website"))];
    call.act(|deals, now| deals.goes_on(now, points));
    assert!(call.seen.deals.len() == count && call.seen.keeps.is_empty());
}

#[test]
fn a_yes_by_hand_that_happened_without_the_relay_ends_its_read_back() {
    let mut call = Call::new("en");
    call.read_out("The website is 5,000 riyals.");
    let points = vec![known("ag-1", 1, topic("t-website"))];
    call.act(|deals, now| deals.goes_on(now, points));
    // Nothing is open here any more: the app has the deal, and what was said before is history.
    assert!(call.state_now() == AgreedState::None && call.item("t-website").is_none());
    assert_eq!(call.seen.keeps, ["ag-1"]);
    call.them(YES);
    assert!(call.state_now() == AgreedState::None && call.seen.cards.is_empty());
    call.them("The website is 4,000 riyals.");
    let item = call.item("t-website").expect("the point");
    assert!(item.version == 1 && item.deal.is_none() && call.offer("t-website") == Some(4_000.0));
}

/// The server has the older value of it. Nothing agreed there is better than a wrong number.
#[test]
fn a_newer_deal_that_was_made_without_the_relay_is_not_kept_with_its_old_value() {
    let mut call = Call::new("en");
    call.read_out("The website is 5,000 riyals.");
    call.them(YES);
    assert_eq!(call.seen.here, ["ag-1"]);
    let points = vec![known("ag-1", 2, topic("t-website"))];
    call.act(|deals, now| deals.goes_on(now, points));
    assert!(call.seen.here.is_empty() && call.seen.before.is_empty());
    assert!(call.seen.keeps == ["ag-1"] && call.item("t-website").is_none());
    // From the next yes on it is one of ours again.
    call.read_out("The website is 4,000 riyals.");
    call.them(YES);
    let item = call.item("t-website").expect("the point");
    assert!(item.version == 3 && call.deal("t-website") == Some(4_000.0));
    assert!(call.seen.here == ["ag-1"] && call.seen.keeps.is_empty());

    // The same for one that was agreed before this relay was there.
    let mut call = second();
    let points = vec![known("ag-2", 3, topic("t-website"))];
    call.act(|deals, now| deals.goes_on(now, points));
    assert_eq!(call.seen.before, ["t-app"]);
    assert_eq!(call.seen.keeps, ["ag-2", "ag-4"]);
}

#[test]
fn a_topic_of_the_call_that_turns_out_to_be_one_from_before_keeps_its_new_yes() {
    let mut call = goes_on(vec![known("ag-4", 3, named("t-hosting", "Hosting"))]);
    let price = |line_id: &str, topic: Topic| {
        News::Said(Said {
            line_id: line_id.to_string(),
            fact_id: None,
            side: Side::Them,
            speaker: None,
            topic,
            value: common::from(json!({"kind": "amount", "value": 300, "unit": "SAR"})),
            asked: false,
        })
    };
    // The simple checks of these tests know no server, so the lines go in without them.
    let say = |call: &mut Call, side: Side, text: &str| {
        let id = call.next_id(side);
        let at = [call.ms + 600, call.ms + 2_600];
        let line = common::line(&id, side, at, text, "en", common::WELL);
        call.ms = at[1];
        call.act(|deals, now| deals.line(now, &line));
        id
    };
    let pick = call.deals.pick();
    let id = say(&mut call, Side::Them, "The server is 300 riyals.");
    let news = vec![price(&id, named("c-1", "Server"))];
    call.act(|deals, now| deals.said(now, pick, news));
    assert_eq!(call.item("c-1").expect("a new point").id, "ag-5");
    call.act(|deals, now| deals.read_back(now));
    say(&mut call, Side::Me, "The server is 300 riyals.");
    say(&mut call, Side::Them, YES);
    assert_eq!(call.item("c-1").expect("the point").version, 1);

    // The checks find that it is the topic of the file, which has both names.
    let hosting = common::from(
        json!({"id": "t-hosting", "names": {"en": "Server", "ar": "Hosting", "ur": ""}}),
    );
    let id = say(&mut call, Side::Them, "It is 300 riyals, as I said.");
    call.act(|deals, now| deals.said(now, pick, vec![price(&id, hosting)]));
    let item = call.item("t-hosting").expect("the same point");
    assert!(item.id == "ag-4" && item.version == 4 && item.deal.is_some());
    assert!(call.seen.keeps.is_empty() && call.seen.before.is_empty());
}

#[test]
fn our_user_takes_out_a_point_that_was_agreed_before() {
    let mut call = second();
    call.act(|deals, now| deals.remove(now, "ag-4"));
    assert_eq!(
        (&call.seen.keeps[..], &call.seen.before[..]),
        (&["ag-2".to_string()][..], &["t-website".to_string()][..])
    );
    call.them("The website is 4,500 riyals.");
    call.act(|deals, now| deals.remove(now, "ag-2"));
    assert!(
        call.seen.keeps.is_empty()
            && call.seen.before.is_empty()
            && call.item("t-website").is_none()
    );
}

#[test]
fn a_topic_of_the_call_is_never_taken_for_another_one_with_its_number() {
    let mut call = goes_on(vec![known("ag-1", 1, named("c-1", "Support"))]);
    call.them("The video comes too.");
    let pick = call.deals.pick();
    let video = News::Said(Said {
        line_id: "them-1".to_string(),
        fact_id: None,
        side: Side::Them,
        speaker: None,
        topic: named("c-1", "Video"),
        value: common::from(json!({"kind": "amount", "value": 700, "unit": "SAR"})),
        asked: false,
    });
    call.act(|deals, now| deals.said(now, pick, vec![video]));
    let item = call.item("c-1").expect("the video");
    assert!(item.id == "ag-2" && item.version == 0);
    assert_eq!(call.seen.keeps, ["ag-1"]);
}

/// "Support" came up in the call and was agreed before this relay was there. The website stands in the file, and nobody has said
/// a value for it, so the app does not name it. Whatever comes first, the two never get one number, or one gets the other's price.
#[test]
fn a_point_of_the_file_never_takes_the_number_of_a_topic_of_the_call() {
    let price = |line_id: &str, topic: Topic| {
        News::Said(Said {
            line_id: line_id.to_string(),
            fact_id: None,
            side: Side::Them,
            speaker: None,
            topic,
            value: common::from(json!({"kind": "amount", "value": 700, "unit": "SAR"})),
            asked: false,
        })
    };
    let support = || vec![known("ag-1", 1, named("c-1", "Support"))];
    for is_file_first in [false, true] {
        let website = FilePoint {
            topic: topic("t-website"),
            version: 0,
            deal: None,
            offer: None,
        };
        let mut call = Call::new("en");
        if is_file_first {
            call.file(vec![website.clone()]);
            assert_eq!(call.item("t-website").expect("the point").id, "ag-1");
        }
        call.act(|deals, now| deals.goes_on(now, support()));
        if !is_file_first {
            call.file(vec![website]);
        }
        assert_eq!(call.seen.keeps, ["ag-1"], "file first: {is_file_first}");
        call.read_out("The website is 4,500 riyals.");
        call.them(YES);
        let item = call.item("t-website").expect("the point");
        assert!(item.id == "ag-2" && item.version == 1, "{}", item.id);
        assert!(call.deal("t-website") == Some(4_500.0));
        assert_eq!(call.seen.keeps, ["ag-1"], "Support is as it was");
        assert_eq!(
            (&call.seen.here[..], &call.seen.before[..]),
            (&["ag-2".to_string()][..], &["c-1".to_string()][..])
        );
    }

    // The same for a topic that came up here, and has the other one's number twice: "c-1" and "ag-1".
    for name in ["Video", "Support"] {
        let mut call = Call::new("en");
        call.them("It comes too.");
        let pick = call.deals.pick();
        call.act(|deals, now| deals.said(now, pick, vec![price("them-1", named("c-1", name))]));
        assert_eq!(call.item("c-1").expect("the point").id, "ag-1");
        call.act(|deals, now| deals.goes_on(now, support()));
        assert_eq!(call.seen.keeps, ["ag-1"]);
        // Only the one with the same name is the same.
        call.them("As I said.");
        call.act(|deals, now| deals.said(now, pick, vec![price("them-2", named("c-1", name))]));
        let item = call.item("c-1").expect("the point");
        let (id, version) = if name == "Support" {
            ("ag-1", 1)
        } else {
            ("ag-2", 0)
        };
        assert!(
            item.id == id && item.version == version,
            "{name}: {}",
            item.id
        );
    }
}

#[test]
fn an_app_that_says_anything_makes_no_deal() {
    let long = "w".repeat(81);
    let mut points = vec![
        known("", 1, topic("t-website")),
        known("ag-", 1, topic("t-website")),
        known("ag-0", 1, topic("t-website")),
        known("ag--1", 1, topic("t-website")),
        known("ag-4294967295", 1, topic("t-website")),
        known("ag-7", u32::MAX, topic("t-website")),
        known("ag-8", 1, named("t-website", &long)),
        known("ag-9", 1, named(&long[..41], "x")),
    ];
    let mut call = goes_on(points.clone());
    assert!(call.seen.deals.is_empty(), "nothing of it is a point");
    points.extend((1..=500).map(|n| known(&format!("ag-{n}"), 1, named(&format!("t-{n}"), "x"))));
    call.act(|deals, now| deals.goes_on(now, points));
    assert_eq!(call.seen.keeps.len(), 64);
    assert!(call.state_now() != AgreedState::Agreed && call.seen.here.is_empty());
    call.act(|deals, now| deals.they_said_yes(now));
    call.act(|deals, now| deals.read_back(now));
    assert!(call.seen.nothing == 1 && call.seen.cards.is_empty());
    call.them("The website is 4,500 riyals.");
    assert_eq!(call.item("t-website").expect("a point").id, "ag-65");
    // Another file, and nothing of it is left.
    call.state.file_id = Some("p_sara".to_string());
    call.tell_state();
    assert!(call.seen.keeps.is_empty() && call.seen.before.is_empty());
}

/// They take their yes back, and our user confirms a newer one by hand while this relay is away. Then the line that took the
/// first one back turns out to be something else: the old agreement stands again, but not over the newer one.
#[test]
fn an_agreement_that_stands_again_does_not_hide_a_newer_one_from_elsewhere() {
    for is_newer in [false, true] {
        let mut call = Call::new("en");
        call.read_out("The website is 5,000 riyals.");
        call.them(YES);
        let item = call.item("t-website").expect("the point");
        let (id, version) = (item.id.clone(), item.version);
        call.ms += 5_000;
        let back = call.them("I take that back.");
        assert!(call.deal("t-website").is_none());
        if is_newer {
            let points = vec![known(&id, version + 1, topic("t-website"))];
            call.act(|deals, now| deals.goes_on(now, points));
        }
        let old = &call.lines[&back];
        let at = [old.start_ms, old.end_ms.expect("it has ended")];
        let mut again = line(&back, Side::Them, at, "I take the red bag.", "en", WELL);
        again.rev = old.rev + 1;
        call.give(again);
        assert_eq!(call.deal("t-website").is_some(), !is_newer);
        assert_eq!(call.seen.keeps.contains(&id), is_newer);
        // The same agreement has the same number: a reader drops only what is older.
        assert!(is_newer || call.item("t-website").is_some_and(|item| item.version == version));
    }
}

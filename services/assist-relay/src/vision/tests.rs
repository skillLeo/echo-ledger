use super::*;

#[test]
fn the_kind_of_question_comes_from_the_app_or_the_words() {
    assert_eq!(classify(Intent::Write, "explain this", true), Intent::Write, "the app's choice wins");
    assert_eq!(classify(Intent::Auto, "Can you walk me through what this controller does?", true), Intent::Explain);
    assert_eq!(classify(Intent::Auto, "Can you add an optional phone number to the signup?", true), Intent::Change);
    assert_eq!(classify(Intent::Auto, "Can you add an optional phone number to the signup?", false), Intent::Write, "no picture of the code");
    assert_eq!(classify(Intent::Auto, "Could you write the SQL for sales per customer?", false), Intent::Write);
    assert_eq!(classify(Intent::Auto, "", true), Intent::Explain);
    assert_eq!(classify(Intent::Auto, "Can you explain this report query?", true), Intent::Explain, "explain wins over a noun");
    assert_eq!(classify(Intent::Auto, "What does this script do?", true), Intent::Explain);
    assert_eq!(classify(Intent::Auto, "Can you design the database for bookings?", false), Intent::Write);
    assert_eq!(classify(Intent::Auto, "We're getting spam. Can you fix that quickly?", true), Intent::Change);
    assert_eq!(classify(Intent::Auto, "A query for monthly sales, please", false), Intent::Write);
    let request: ScreenHelpRequest =
        serde_json::from_str(r#"{"intent": "teleport", "trigger": "psychic", "frame": {"media_type": "image/png", "data": "x", "screen_of": "alien"}}"#)
            .unwrap();
    assert_eq!((request.intent, request.trigger), (Intent::Auto, Trigger::Tap), "unknown values are the defaults");
    assert_eq!(request.frame.unwrap().screen_of, ScreenOf::Me);
}

#[test]
fn the_labelled_answer_is_read_with_its_plan_and_one_block_per_file() {
    let parsed = parse(
        "**SAY:** I'd add a ⟦phone⟧ field to the validation.\nIt stays ⟦optional⟧.\nWHERE: In UserController.php, in the store method.\nNEXT: NONE\nSEEN: UserController.php, store\nPLAN:\n- app/Http/Controllers/UserController.php (+1 line)\n- database/migrations/add_phone_to_users.php (new)\nFILE: app/Http/Controllers/UserController.php\nLANGUAGE: PHP\nNOTE: optional phone\nCODE:\n```php\n'phone' => ['nullable', 'string'],\nSAY: not a label inside code\n```\nEND CODE\nFILE: database/migrations/add_phone_to_users.php\nCODE:\n$table->string('phone')->nullable();\nEND CODE",
    );
    assert_eq!(parsed.say, "I'd add a ⟦phone⟧ field to the validation.\nIt stays ⟦optional⟧.");
    assert_eq!(parsed.where_, "In UserController.php, in the store method.");
    assert_eq!(parsed.next, Next::None);
    assert_eq!(parsed.seen, "UserController.php, store");
    assert_eq!(
        parsed.plan,
        vec![
            PlanItem { file: "app/Http/Controllers/UserController.php".into(), change: "+1 line".into() },
            PlanItem { file: "database/migrations/add_phone_to_users.php".into(), change: "new".into() },
        ]
    );
    assert_eq!(parsed.blocks.len(), 2);
    assert_eq!(parsed.blocks[0].code, "'phone' => ['nullable', 'string'],\nSAY: not a label inside code");
    assert_eq!((parsed.blocks[0].language.as_str(), parsed.blocks[0].note.as_str()), ("php", "optional phone"));
    assert_eq!(parsed.blocks[1].code, "$table->string('phone')->nullable();");
    let bare = parse("Sure.\n```sql\nSELECT 1;\n```\nThat's it.");
    assert_eq!(bare.say, "Sure. That's it.");
    assert_eq!((bare.blocks[0].code.as_str(), bare.blocks[0].language.as_str()), ("SELECT 1;", "sql"));
    assert!(parse("SAY: x\nCODE:\nNONE\nEND CODE").blocks.is_empty());
    assert_eq!(parse("SAY: x\nNEXT: OPEN routes/web.php").next, Next::Open("routes/web.php".into()));
    assert_eq!(parse("SAY: x\nOPEN: `routes/web.php`").next, Next::Open("routes/web.php".into()), "the older label");
    assert_eq!(parse("SAY: x\nNEXT: SCROLL").next, Next::Scroll);
    let unended = parse("SAY: x\nFILE: a.js\nCODE:\nlet a = 1;\nFILE: b.js\nCODE:\nlet b = 2;");
    assert_eq!(unended.blocks.iter().map(|b| (b.file.as_str(), b.code.as_str())).collect::<Vec<_>>(), [("a.js", "let a = 1;"), ("b.js", "let b = 2;")]);
}

#[test]
fn the_spoken_part_is_plain_sentences_with_key_words() {
    assert_eq!(
        spoken("## Answer\n- **First**, I'd check the `store()` method\n- then the *routes*\n1. Done"),
        "Answer. ⟦First⟧, I'd check the store method. then the routes. Done."
    );
    assert_eq!(sentences("Open routes/web.php first. Then test it? Yes!"), vec!["Open routes/web.php first.", "Then test it?", "Yes!"]);
    assert_eq!(cap_marks("⟦a⟧ ⟦b⟧ ⟦c⟧ ⟦d⟧ ⟦e⟧", 4), "⟦a⟧ ⟦b⟧ ⟦c⟧ ⟦d⟧ e");
    assert_eq!(key_words("I use ⟦queues⟧ and ⟦Sanctum⟧."), ["queues", "Sanctum"]);
    assert_eq!(spoken("an **unpaired bold"), "an unpaired bold.");
}

#[test]
fn a_change_gets_the_caveat_scaled_to_its_size_and_the_model_s_own_is_dropped() {
    let small = parse(
        "SAY: Great question. I'd make the ⟦phone⟧ optional in the ⟦validation⟧. I wrote this without reviewing the project.\nWHERE: NONE\nNEXT: NONE\nFILE: app/Http/Controllers/UserController.php\nLANGUAGE: NONE\nCODE:\n'phone' => ['nullable', 'string', 'max:20'],\nEND CODE",
    );
    let body = finish(small, Intent::Change, None, ScreenOf::Me, None).unwrap();
    assert_eq!(
        body.say,
        "I'd make the ⟦phone⟧ optional in the ⟦validation⟧. I've written this without going through the whole project. The logic is right. To make it exact and tested, I'd need about 15 to 30 minutes after the call."
    );
    assert_eq!(body.estimate, Some(Estimate { min_minutes: 15, max_minutes: 30 }));
    assert_eq!(body.where_.as_deref(), Some("In app/Http/Controllers/UserController.php."));
    assert_eq!(body.code[0].language, "php", "from the file's extension");
    assert_eq!(Estimate::for_lines(20).spoken(), "15 to 30 minutes");
    assert_eq!(Estimate::for_lines(21).spoken(), "30 to 60 minutes");
    assert_eq!(Estimate::for_lines(100).spoken(), "30 to 60 minutes");
    assert_eq!(Estimate::for_lines(101).spoken(), "1 to 2 hours");
    // Steps but no code: the closing sentence still ends the answer.
    let steps = finish(parse("SAY: I'd move the ⟦check⟧ into the ⟦middleware⟧."), Intent::Change, None, ScreenOf::Me, None).unwrap();
    assert!(steps.say.ends_with("The logic is right. To make it exact and tested, I'd need about 15 to 30 minutes after the call."), "{}", steps.say);
    assert!(!steps.say.contains("I've written this"));
    assert_eq!(steps.estimate, Some(Estimate { min_minutes: 15, max_minutes: 30 }));
    let explain = finish(parse("SAY: It's a ⟦controller⟧. I see it loads ⟦orders⟧."), Intent::Explain, None, ScreenOf::Me, None).unwrap();
    assert!(explain.estimate.is_none() && !explain.say.contains("through the whole"));
}

#[test]
fn the_caveat_counts_every_file_of_the_change() {
    let code = "line();\n".repeat(15);
    let text = format!("SAY: I'd split it in ⟦two⟧ ⟦files⟧.\nFILE: a.php\nCODE:\n{code}END CODE\nFILE: b.php\nCODE:\n{code}END CODE");
    let body = finish(parse(&text), Intent::Change, None, ScreenOf::Me, None).unwrap();
    assert_eq!(body.estimate, Some(Estimate::for_lines(30)), "30 lines in all");
}

#[test]
fn without_a_picture_file_names_not_in_the_call_are_dropped_unless_planned_new() {
    let text = "SAY: I'd group the ⟦orders⟧ by ⟦customer⟧. I'd add it to app/Reports/SalesReport.php for now.\nWHERE: app/Reports/SalesReport.php\nPLAN:\nreports/monthly.sql (new)\nFILE: NONE\nLANGUAGE: sql\nCODE:\nSELECT customer_id, SUM(total) FROM orders GROUP BY customer_id;\nEND CODE\nFILE: reports/monthly.sql\nCODE:\nSELECT 1;\nEND CODE";
    let sources = "Could you write the SQL? We keep orders in an orders table.";
    let body = finish(parse(text), Intent::Write, Some(sources), ScreenOf::Me, None).unwrap();
    assert_eq!(body.say, "I'd group the ⟦orders⟧ by ⟦customer⟧.", "an existing file nothing names");
    assert!(body.where_.is_none());
    assert_eq!(body.code[0].file_hint, None);
    assert_eq!(body.code[1].file_hint.as_deref(), Some("reports/monthly.sql"), "a new file the plan names");
    let named = finish(parse(text), Intent::Write, Some("Add it to app/Reports/SalesReport.php please"), ScreenOf::Me, None).unwrap();
    assert!(named.say.contains("app/Reports/SalesReport.php") && named.where_.is_some());
}

#[test]
fn the_next_step_is_said_for_whose_screen_it_is() {
    let open = "SAY: This is the ⟦repo's⟧ home page. I can't see the ⟦routes⟧ here. Let me open the routes.\nNEXT: OPEN routes/web.php";
    let mine = finish(parse(open), Intent::Explain, None, ScreenOf::Me, None).unwrap();
    assert_eq!(mine.say, "This is the ⟦repo's⟧ home page. I can't see the ⟦routes⟧ here. Let me open ⟦routes/web.php⟧ first.");
    assert_eq!(mine.open_next.as_deref(), Some("routes/web.php"));
    let theirs = finish(parse(open), Intent::Explain, None, ScreenOf::Other, None).unwrap();
    assert!(theirs.say.ends_with("Can you open ⟦routes/web.php⟧?"), "{}", theirs.say);
    let scroll = finish(parse("SAY: The ⟦refund⟧ method is below.\nNEXT: SCROLL"), Intent::Explain, None, ScreenOf::Me, None).unwrap();
    assert!(scroll.scroll_down && scroll.say.ends_with("Let me scroll down a little."));
    assert!(finish(parse("SAY: NONE\nCODE:\nNONE"), Intent::Explain, None, ScreenOf::Me, None).is_none(), "nothing usable");
}

#[test]
fn file_names_are_found_and_products_are_not_files() {
    assert_eq!(
        file_names("Open ⟦routes/web.php⟧, then UserController.php. I use Node.js and Next.js; see https://x.example/a.php and/or this"),
        vec!["routes/web.php", "UserController.php"]
    );
    assert!(name_in("app/Http/Controllers/UserController.php", "the tab says UserController.php"));
    assert!(!name_in("app/Models/Invoice.php", "UserController.php"));
}

#[test]
fn the_last_30_seconds_of_the_call_are_read() {
    let turn = |id: &str, at: Option<u64>| TranscriptTurn { turn_id: id.into(), channel: crate::domain::Channel::Other, text: id.into(), start_ms: at };
    let turns = [turn("old", Some(10_000)), turn("a", Some(50_000)), turn("b", Some(70_000)), turn("c", Some(75_000))];
    assert_eq!(last_seconds(&turns, 30, 8), ["[00:50] Them: a", "[01:10] Them: b", "[01:15] Them: c"]);
    assert_eq!(last_seconds(&turns, 30, 2).len(), 2);
    assert_eq!(last_seconds(&[turn("x", None), turn("y", None)], 30, 8).len(), 2, "turns without times count as recent");
}

#[test]
fn the_context_carries_the_picture_s_description_the_memory_and_the_task() {
    let info = FrameInfo { width: 1100, height: 660, source: "Zoom Meeting".into(), screen_of: ScreenOf::Other };
    let context = context(&CallContext::default(), &["[00:10] Them: hi".into()], &["UserController.php, store".into()], "Explain this", Intent::Explain, Some(&info), None);
    let text = context.text();
    assert!(text.starts_with("# Live Assist: screen help"));
    assert!(text.contains("One window: Zoom Meeting, 1100 x 660 pixels, the other side's shared screen"));
    assert!(text.contains("## Seen earlier on screen\nUserController.php, store"));
    assert!(text.contains("the 3 to 10 key lines copied exactly from the screen"));
    assert!(text.ends_with("## The question\nExplain this"));
    assert_eq!(context.breakpoints(), 1, "the rules are cached");
}

#[test]
fn debug_output_never_shows_the_picture_the_question_or_the_window() {
    let request: ScreenHelpRequest = serde_json::from_str(
        r#"{"question": "SECRET-QUESTION", "frame": {"media_type": "image/png", "data": "SECRET-DATA", "source": "SECRET-WINDOW"}}"#,
    )
    .unwrap();
    let answer = ScreenAnswer {
        suggestion_id: "s".into(),
        intent: Intent::Change,
        say: "SECRET-SAY".into(),
        where_: Some("SECRET-WHERE".into()),
        plan: vec![PlanItem { file: "SECRET-PLAN".into(), change: "new".into() }],
        code: vec![CodeBlock { language: "php".into(), code: "SECRET-CODE".into(), file_hint: Some("SECRET-FILE".into()), note: None }],
        open_next: None,
        scroll_down: false,
        estimate: None,
        truncated: false,
        edits: None,
        looks_left: Some(3),
    };
    let info = FrameInfo { width: 1, height: 1, source: "SECRET-SOURCE".into(), screen_of: ScreenOf::Me };
    let shown = format!("{request:?} {answer:?} {info:?} {:?}", answer.plan);
    assert!(!shown.contains("SECRET"), "{shown}");
}

#[test]
fn the_built_in_settings_match_the_defaults() {
    assert_eq!(crate::config::RelayConfig::built_in().screen_help, ScreenHelpConfig::default());
}

#[test]
fn a_file_comment_inside_code_stays_code() {
    let parsed = parse(
        "SAY: I'd add ⟦logging⟧ to the ⟦sync⟧.\nFILE: sync.py\nLANGUAGE: python\nCODE:\n# File: app.py\nimport logging\n# FILE: still a comment\nlogging.info('x')\nEND CODE\nFILE: report.sql\nCODE:\n-- File: report.sql\nSELECT 1;\n  FILE: indented, still code\nEND CODE",
    );
    assert_eq!(parsed.blocks.len(), 2);
    assert_eq!(parsed.blocks[0].code, "# File: app.py\nimport logging\n# FILE: still a comment\nlogging.info('x')");
    assert_eq!(parsed.blocks[1].code, "-- File: report.sql\nSELECT 1;\n  FILE: indented, still code");
    let forgot = parse("SAY: x\nFILE: a.py\nCODE:\n# File: a.py\nx = 1\nFILE: b.py\nCODE:\ny = 2");
    assert_eq!(forgot.blocks.iter().map(|b| b.code.as_str()).collect::<Vec<_>>(), ["# File: a.py\nx = 1", "y = 2"], "only a bare FILE: at column 0 ends a block");
}

#[test]
fn key_word_marks_are_always_well_formed() {
    assert_eq!(spoken("I use **⟦queues⟧** here"), "I use ⟦queues⟧ here.");
    assert_eq!(fix_marks("⟦⟦x⟧⟧ and ⟦y⟧"), "⟦x⟧ and ⟦y⟧");
    assert_eq!(fix_marks("an ⟦open mark and ⟦a⟧ pair"), "an open mark and a pair", "an unclosed mark goes");
    assert_eq!(fix_marks("a stray⟧ close and ⟦⟧ empty"), "a stray close and  empty");
    let capped = cap_marks(&fix_marks("⟦⟦a⟧⟧ ⟦b⟧ ⟦c⟧ ⟦d⟧ ⟦e⟧"), 4);
    assert_eq!(capped, "⟦a⟧ ⟦b⟧ ⟦c⟧ ⟦d⟧ e");
    assert_eq!(key_words(&capped).len(), 4);
}

#[test]
fn with_a_next_step_the_model_keeps_three_key_words() {
    let body = finish(parse("SAY: I see ⟦a⟧, ⟦b⟧, ⟦c⟧ and ⟦d⟧ here.\nNEXT: OPEN routes/web.php"), Intent::Explain, None, ScreenOf::Me, None).unwrap();
    assert_eq!(body.say, "I see ⟦a⟧, ⟦b⟧, ⟦c⟧ and d here. Let me open ⟦routes/web.php⟧ first.");
    assert_eq!(key_words(&body.say).len(), 4);
}

#[test]
fn only_markdown_asterisks_go_and_wrapped_lines_join() {
    assert_eq!(spoken("It multiplies 5 * 3 and\nmatches *.php files, *quickly*."), "It multiplies 5 * 3 and matches *.php files, quickly.");
    assert_eq!(spoken("I'd check the\nstore method first. Then\nthe routes."), "I'd check the store method first. Then the routes.");
    assert_eq!(sentences(&spoken("I'd check the\nstore method first.")), ["I'd check the store method first."]);
}

#[test]
fn slashes_in_words_are_not_paths_and_products_are_not_files() {
    assert!(file_names("client-side/server-side, B2B/B2C, 2FA/OTP and either/or").is_empty());
    assert!(file_names("I use Alpine.js, Inertia.js, Day.js, Moment.js and Nest.js").is_empty());
    assert_eq!(file_names("Open src/components then app/Http/Controllers and routes/"), ["src/components", "app/Http/Controllers", "routes/"]);
}

#[test]
fn new_code_s_files_are_new_files() {
    let text = "SAY: I'd keep the ⟦keywords⟧ in a ⟦JSON⟧ file.\nFILE: chatbot/intents.json\nLANGUAGE: json\nCODE:\n{}\nEND CODE";
    let body = finish(parse(text), Intent::Write, Some("Add a chatbot to this PHP site"), ScreenOf::Me, None).unwrap();
    assert_eq!(body.code[0].file_hint.as_deref(), Some("chatbot/intents.json"));
    let change = finish(parse(text), Intent::Change, Some("Add a chatbot"), ScreenOf::Me, None).unwrap();
    assert_eq!(change.code[0].file_hint, None, "a change's existing file must be seen");
}

#[test]
fn the_spoken_part_streams_one_finished_sentence_at_a_time() {
    let mut stream = SayStream::new(Intent::Explain, None);
    let mut got = Vec::new();
    for piece in ["SA", "Y: Great question. I can see the ⟦Log", "inController⟧ here.", " It checks the ", "⟦email⟧.\nWH", "ERE: NONE\nSAY: no"] {
        got.extend(stream.push(piece));
    }
    assert_eq!(got, ["I can see the ⟦LoginController⟧ here.", "It checks the ⟦email⟧."], "fillers dropped, nothing after SAY");
    let mut plain = SayStream::new(Intent::Write, Some("orders table".into()));
    let got = plain.push("SAY: I'd put it in app/Models/Invoice.php first. I'd group the ⟦orders⟧.\nPLAN: NONE");
    assert_eq!(got, ["I'd group the ⟦orders⟧."], "a file name nothing shows waits for the end");
}

#[test]
fn key_word_marks_stay_in_say_balanced_and_at_most_four() {
    let text = "SAY: I'd add **⟦rate⟧** ⟦limits⟧ to the ⟦login⟧ ⟦form⟧ and the ⟦reset⟧ form.\nWHERE: In the ⟦store⟧ method.\nPLAN:\n⟦routes/web.php⟧ (+1 ⟦line⟧)\nFILE: ⟦routes/web.php⟧\nNOTE: the ⟦limit⟧\nCODE:\nRoute::post('/login')->middleware('throttle:5,1'); // ⟦five⟧ a minute\nEND CODE";
    let body = finish(parse(text), Intent::Change, None, ScreenOf::Me, None).unwrap();
    let marks = key_words(&body.say);
    assert!((2..=4).contains(&marks.len()), "{marks:?}");
    assert_eq!(body.say.matches('\u{27E6}').count(), body.say.matches('\u{27E7}').count());
    let elsewhere = format!("{:?}{:?}{}{}", body.where_, body.plan.iter().map(|p| (&p.file, &p.change)).collect::<Vec<_>>(), body.code[0].code, body.code[0].file_hint.clone().unwrap_or_default());
    assert!(!elsewhere.contains('\u{27E6}') && !elsewhere.contains('\u{27E7}'), "{elsewhere}");
    assert_eq!(body.code[0].file_hint.as_deref(), Some("routes/web.php"));
}

#[test]
fn edits_come_only_for_a_connected_project_and_must_match_its_files() {
    let file = ProjectFile { path: "app/Http/Controllers/UserController.php".into(), text: "            'email' => ['required'],\n            'password' => ['required'],\n".into() };
    let text = "SAY: I'd add a ⟦phone⟧ ⟦rule⟧.\nPLAN:\napp/Http/Controllers/UserController.php (+1 line)\nEDIT: app/Http/Controllers/UserController.php\nFIND:\n            'email' => ['required'],\nREPLACE:\n            'email' => ['required'],\n            'phone' => ['nullable'],\nEND EDIT\nEDIT: app/Http/Controllers/UserController.php\nFIND:\n            'name' => ['required'],\nREPLACE:\nx\nEND EDIT\nEDIT: database/migrations/add_phone.php\nFIND:\nREPLACE:\n<?php // new\nEND EDIT\nEDIT: ../outside.php\nFIND:\nREPLACE:\nx\nEND EDIT\nEDIT: ./here.php\nFIND:\nREPLACE:\nx\nEND EDIT\nEDIT: C:\\\\temp\\\\x.php\nFIND:\nREPLACE:\nx\nEND EDIT\nEDIT: ~/x.php\nFIND:\nREPLACE:\nx\nEND EDIT\nEDIT: a\\\\b.php\nFIND:\nREPLACE:\nx\nEND EDIT";
    let connected = ProjectData { connected: true, files: vec![file.clone()] };
    let body = finish(parse(text), Intent::Change, None, ScreenOf::Me, Some(&connected)).unwrap();
    let edits = body.edits.expect("edits for a connected folder");
    assert_eq!(edits.iter().map(|e| e.path.as_str()).collect::<Vec<_>>(), ["app/Http/Controllers/UserController.php", "database/migrations/add_phone.php"], "a find that isn't in the file, and paths outside the folder (.., ./, \\, :, ~), are dropped");
    assert_eq!(edits[0].replace, "            'email' => ['required'],\n            'phone' => ['nullable'],");
    assert!(body.say.contains("I've written this"), "edits are written code");
    let read_only = ProjectData { connected: false, files: vec![file] };
    assert!(finish(parse(text), Intent::Change, None, ScreenOf::Me, Some(&read_only)).unwrap().edits.is_none());
    assert!(finish(parse(text), Intent::Change, None, ScreenOf::Me, None).unwrap().edits.is_none());
}

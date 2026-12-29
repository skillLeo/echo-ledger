//! The translator is told which words an ear is not sure of and where a word was not heard, and code reads from its answer where they
//! stand in the translation. Every line is invented.

use madad_core::names::NameIn;
use madad_translate::every_line::{Question, Said, text, text_with};
use madad_translate::{MOST_MARKS, Request, UNSURE_RULE, Unsure, Who, read_marks};

/// Where a word stands in a text, in UTF-16 units: its first place.
fn place(text: &str, word: &str) -> [usize; 2] {
    let byte = text.find(word).unwrap_or_else(|| panic!("{word} is not in the line"));
    let from = text[..byte].encode_utf16().count();
    [from, from + word.encode_utf16().count()]
}

/// The words at a place.
fn at(text: &str, [from, to]: [usize; 2]) -> String {
    String::from_utf16(&text.encode_utf16().collect::<Vec<_>>()[from..to]).unwrap()
}

/// A line, the words in it that an ear is not sure of, and the word before which one was not heard.
const LINES: [(&str, &str, [&str; 2], &str); 3] = [
    ("en", "we can't deliver fifteen units before Friday", ["can't", "fifteen"], "before"),
    ("ur", "ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے", ["پندرہ", "نہیں"], "بھیج"),
    ("ar", "ما نقدر نسلم خمسطعش قطعة قبل الجمعة", ["ما", "خمسطعش"], "قبل"),
];

fn marks_of(line: &str, words: [&str; 2], hole_before: &str) -> Unsure {
    Unsure { words: words.iter().map(|word| place(line, word)).collect(), holes: vec![place(line, hole_before)[0]] }
}

#[test]
fn the_marks_stand_around_the_unsure_words_and_where_a_word_was_not_heard() {
    let marked: Vec<String> = LINES.iter().map(|(_, line, words, hole)| marks_of(line, *words, hole).mark(line).unwrap()).collect();
    assert_eq!(marked[0], "we ⟦can't⟧ deliver ⟦fifteen⟧ units  ⟦…⟧ before Friday");
    assert_eq!(marked[1], "ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧  ⟦…⟧ بھیج سکتے");
    assert_eq!(marked[2], "⟦ما⟧ نقدر نسلم ⟦خمسطعش⟧ قطعة  ⟦…⟧ قبل الجمعة");
}

#[test]
fn the_model_is_told_what_the_marks_are_only_for_a_line_that_has_some() {
    let names = [NameIn { id: "a".into(), kind: None, forms: vec!["Khalid".into()] }];
    for (from, line, words, hole) in LINES {
        for to in ["en", "ur", "ar"].into_iter().filter(|to| *to != from) {
            let marks = marks_of(line, words, hole);
            let plain = Request::new(line, from, to).before(&["ok"]).names(&names);
            let marked = plain.clone().unsure(&marks);
            // The part that is the same for every line of a call stays the same, to the letter.
            assert_eq!(marked.instruction(), plain.instruction());
            assert!(!plain.text().contains(UNSURE_RULE) && !plain.text().contains('⟦'), "{from}: a line without marks is asked as before");
            assert_eq!(plain.clone().unsure(&Unsure::default()).text(), plain.text());
            let one_row = |text: &str| text.split_whitespace().collect::<Vec<_>>().join(" ");
            let asked = marked.text();
            assert!(asked.ends_with(&format!("{UNSURE_RULE}\n<line>\n{}\n</line>", one_row(&marks.mark(line).unwrap()))), "{from} to {to}");
            assert_eq!(asked.matches('⟦').count() - UNSURE_RULE.matches('⟦').count(), 3, "two words and a hole");

            // And the same for the model that translates every line.
            let (who, before) = (Who { by: "the other one", is: None }, [Said { by: "our user", text: "ok" }]);
            let every = text(who, line, None, &before, &names);
            assert_eq!(text_with(&Unsure::default(), who, line, None, &before, &names), every);
            assert!(!every.contains('⟦'));
            let every_marked = text_with(&marks, who, line, None, &before, &names);
            assert!(every_marked.ends_with(&format!("{UNSURE_RULE}\n<line>\n{}\n</line>", one_row(&marks.mark(line).unwrap()))), "{from} to {to}");
            assert_eq!(every_marked.replace(&format!("{UNSURE_RULE}\n"), "").replace(['⟦', '⟧', '…'], "").split_whitespace().collect::<Vec<_>>(), every.split_whitespace().collect::<Vec<_>>());
            let question = Question::short();
            assert_eq!(question.instruction(from, to, false), Question::short().instruction(from, to, false));
        }
    }
}

#[test]
fn an_unsure_word_stays_unsure_in_the_translation_and_a_hole_stays_a_hole() {
    // What a model that keeps the marks answers, for the three lines, each into the two other languages.
    let answers = [
        ("en", "ur", "ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج سکتے", ["پندرہ", "نہیں"]),
        ("en", "ar", "⟦لا نستطيع⟧ تسليم ⟦خمس عشرة⟧ وحدة ⟦…⟧ قبل الجمعة", ["لا نستطيع", "خمس عشرة"]),
        ("ur", "en", "We ⟦can't⟧ ⟦…⟧ send ⟦fifteen⟧ units before Friday.", ["can't", "fifteen"]),
        ("ur", "ar", "⟦لا⟧ نستطيع ⟦…⟧ إرسال ⟦خمس عشرة⟧ وحدة قبل الجمعة", ["لا", "خمس عشرة"]),
        ("ar", "en", "We ⟦can't⟧ deliver ⟦fifteen⟧ pieces ⟦ … ⟧ before Friday.", ["can't", "fifteen"]),
        ("ar", "ur", "ہم جمعہ سے ⟦...⟧ پہلے ⟦ پندرہ ⟧ ٹکڑے ⟦نہیں⟧ دے سکتے", ["پندرہ", "نہیں"]),
    ];
    for (from, to, answer, words) in answers {
        let (_, line, unsure, hole) = LINES.iter().find(|(lang, ..)| *lang == from).unwrap();
        let read = read_marks(answer, &marks_of(line, *unsure, hole), line, Some(from), to);
        assert!(!read.all, "{from} to {to}");
        assert!(!read.text.contains(['⟦', '⟧']) && !read.text.contains("  "), "{from} to {to}: {}", read.text);
        let mut got: Vec<String> = read.words.iter().map(|place| at(&read.text, *place)).collect();
        got.sort();
        let mut want: Vec<String> = words.iter().map(|word| (*word).to_owned()).collect();
        want.sort();
        assert_eq!(got, want, "{from} to {to}");
        assert_eq!(read.holes.len(), 1);
        assert_eq!(at(&read.text, [read.holes[0], read.holes[0] + 1]), "…", "{from} to {to}: the hole is shown, never filled");
        // Nothing but the signs is gone.
        let bare = |text: &str| text.replace(['⟦', '⟧', '…', '.'], " ").split_whitespace().map(str::to_owned).collect::<Vec<_>>();
        assert_eq!(bare(&read.text), bare(answer), "{from} to {to}");
    }
}

#[test]
fn when_the_marks_of_an_answer_are_not_the_ones_it_got_all_of_it_is_unsure() {
    let (_, line, words, hole) = LINES[0];
    let sent = marks_of(line, words, hole);
    for (answer, why) in [
        ("ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے", "no mark at all: the model made it smooth"),
        ("ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ نہیں ⟦…⟧ بھیج سکتے", "one mark is lost"),
        ("ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧ بھیج سکتے", "the hole is filled"),
        ("ہم ⟦جمعہ⟧ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج سکتے", "one mark more"),
        ("ہم جمعہ سے پہلے ⟦پندرہ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج سکتے", "a mark inside a mark"),
        ("ہم جمعہ سے پہلے پندرہ⟧ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج سکتے", "an end without a beginning"),
        ("ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦نہیں⟧ ⟦…⟧ بھیج ⟦سکتے", "a mark that never ends"),
        ("ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ ⟦،⟧ ⟦…⟧ بھیج سکتے", "a mark around no word"),
    ] {
        let read = read_marks(answer, &sent, line, Some("en"), "ur");
        assert!(read.all && read.words.is_empty() && read.holes.is_empty(), "{why}");
        assert!(!read.text.contains(['⟦', '⟧']), "{why}: no sign is ever shown");
        for word in ["ہم", "جمعہ", "پہلے", "پندرہ", "یونٹ", "بھیج", "سکتے"] {
            assert!(read.text.contains(word), "{why}: no word of the answer is lost");
        }
    }
    // An answer to a line without marks is read as it is, and nothing in it is unsure because of marks.
    let read = read_marks("ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے", &Unsure::default(), line, Some("en"), "ur");
    assert_eq!((read.all, read.text.as_str()), (false, "ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے"));
    assert_eq!(format!("{read:?}"), "Marked(0 words, 0 holes, all: false)", "never a word of the call");
}

#[test]
fn places_that_do_not_fit_the_line_set_no_mark_and_then_all_of_the_answer_is_unsure() {
    let line = "we can't 🙂 deliver";
    let good = Unsure { words: vec![place(line, "deliver")], holes: vec![] };
    assert_eq!(good.mark(line).as_deref(), Some("we can't 🙂 ⟦deliver⟧"), "a character of two units before it");
    let units = line.encode_utf16().count();
    let many = Unsure { words: Vec::new(), holes: (0..=MOST_MARKS).collect() };
    for (bad, why) in [
        (Unsure { words: vec![[3, units + 1]], holes: vec![] }, "behind the end"),
        (Unsure { words: vec![[10, 12]], holes: vec![] }, "inside a character"),
        (Unsure { words: vec![[3, 3]], holes: vec![] }, "empty"),
        (Unsure { words: vec![[2, 3]], holes: vec![] }, "only a space"),
        (Unsure { words: vec![[0, 5], [3, 8]], holes: vec![] }, "two that overlap"),
        (Unsure { words: vec![[3, 8]], holes: vec![5] }, "a hole inside a word"),
        (Unsure { words: vec![], holes: vec![units + 1] }, "a hole behind the end"),
        (many, "too many"),
    ] {
        assert_eq!(bad.mark(line), None, "{why}");
        let asked = Request::new(line, "en", "ur").unsure(&bad).text();
        assert_eq!(asked, Request::new(line, "en", "ur").text(), "{why}: asked as a line without marks");
        assert!(read_marks("ہم نہیں دے سکتے", &bad, line, Some("en"), "ur").all, "{why}");
    }
}

#[test]
fn a_mark_that_went_away_from_a_not_or_a_number_makes_all_of_it_unsure() {
    // Which word of the answer stands for which word of the line, no code can read. But a "not" and a number are known in the three
    // languages: the doubt about one of them never goes to another word, and a "not" that was heard well never looks unsure.
    let en = "we can't deliver fifteen units before Friday";
    let ur = "ہم جمعہ سے پہلے پندرہ یونٹ نہیں بھیج سکتے";
    let ar = "لا نستطيع تسليم خمس عشرة قطعة قبل الجمعة";
    let one = |line: &str, word: &str| Unsure { words: vec![place(line, word)], holes: vec![] };
    for (line, from, word, to, answer, all, why) in [
        (en, "en", "can't", "ur", "ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ نہیں بھیج سکتے", true, "from the not to the number"),
        (en, "en", "can't", "ur", "ہم جمعہ سے پہلے پندرہ یونٹ نہیں ⟦بھیج⟧ سکتے", true, "from the not to a plain word"),
        (en, "en", "can't", "ur", "ہم جمعہ سے پہلے پندرہ یونٹ ⟦نہیں⟧ بھیج سکتے", false, "the not is still the unsure word"),
        (en, "en", "can't", "ur", "ہم جمعہ سے پہلے پندرہ یونٹ ⟦نہیں بھیج سکتے⟧", false, "the not with its verb"),
        (en, "en", "can't", "ar", "⟦لا نستطيع⟧ تسليم خمس عشرة قطعة قبل الجمعة", false, "the not is still the unsure word"),
        (en, "en", "can't", "ar", "لا نستطيع ⟦تسليم⟧ خمس عشرة قطعة قبل الجمعة", true, "from the not to a plain word"),
        (en, "en", "fifteen", "ur", "ہم جمعہ سے پہلے ⟦پندرہ⟧ یونٹ نہیں بھیج سکتے", false, "the number is still the unsure word"),
        (en, "en", "fifteen", "ur", "ہم جمعہ سے پہلے پندرہ ⟦یونٹ⟧ نہیں بھیج سکتے", true, "from the number to a plain word"),
        (en, "en", "fifteen", "ar", "لا نستطيع تسليم ⟦15⟧ قطعة قبل الجمعة", false, "a number in digits is a number"),
        (en, "en", "deliver", "ur", "ہم جمعہ سے پہلے پندرہ یونٹ ⟦نہیں⟧ بھیج سکتے", true, "a not that was heard well looks unsure"),
        (en, "en", "deliver", "ur", "ہم جمعہ سے پہلے پندرہ یونٹ نہیں ⟦بھیج⟧ سکتے", false, "a plain word for a plain word"),
        (ur, "ur", "نہیں", "en", "We can't send ⟦fifteen⟧ units before Friday.", true, "from the not to the number"),
        (ur, "ur", "نہیں", "en", "We ⟦can't⟧ send fifteen units before Friday.", false, "the not is still the unsure word"),
        (ur, "ur", "پندرہ", "en", "We ⟦can't⟧ send fifteen units before Friday.", true, "from the number to the not"),
        (ur, "ur", "پندرہ", "ar", "لا نستطيع إرسال ⟦خمس عشرة⟧ وحدة قبل الجمعة", false, "the number is still the unsure word"),
        (ar, "ar", "لا", "en", "We can't deliver ⟦fifteen⟧ pieces before Friday.", true, "from the not to the number"),
        (ar, "ar", "لا", "en", "We ⟦can't⟧ deliver fifteen pieces before Friday.", false, "the not is still the unsure word"),
        (ar, "ar", "خمس عشرة", "ur", "ہم جمعہ سے پہلے پندرہ ٹکڑے ⟦نہیں⟧ دے سکتے", true, "from the number to the not"),
        (ar, "ar", "خمس عشرة", "ur", "ہم جمعہ سے پہلے ⟦پندرہ⟧ ٹکڑے نہیں دے سکتے", false, "the number is still the unsure word"),
    ] {
        for from in [Some(from), None] {
            let read = read_marks(answer, &one(line, word), line, from, to);
            assert_eq!(read.all, all, "{word} to {to}, language of the line known: {}: {why}", from.is_some());
            assert_eq!(read.words.is_empty(), all, "{word} to {to}: {why}");
            assert!(!read.text.contains(['⟦', '⟧']), "{why}: no sign is ever shown");
        }
    }
    // A hole that the model filled and marked, while the unsure "not" became the hole.
    let both = Unsure { words: vec![place(en, "can't")], holes: vec![place(en, "fifteen")[0]] };
    assert!(read_marks("ہم ⟦…⟧ ⟦بیس⟧ یونٹ دے سکتے ہیں", &both, en, Some("en"), "ur").all);
    assert!(!read_marks("ہم ⟦…⟧ یونٹ ⟦نہیں⟧ دے سکتے", &both, en, Some("en"), "ur").all);
}

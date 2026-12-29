//! Three ears on one line, word by word (`listen_again::word_by_word`): what two of them heard wins, a word that only one heard is
//! unsure, and a number, a date, a name or a "not" is never decided here. All sentences are invented.

use madad_core::compare::two_ears;
use madad_core::listen_again::{Of3, Word3, after_three, word_by_word};

const NO_NAMES: [&[(usize, usize)]; 3] = [&[], &[], &[]];

/// Where `word` stands in `text`, in characters.
fn at(text: &str, word: &str) -> (usize, usize) {
    let bytes = text.find(word).unwrap_or_else(|| panic!("{word} is not in {text}"));
    let from = text[..bytes].chars().count();
    (from, from + word.chars().count())
}

fn voted(first: &str, second: &str, third: &str, lang: &str) -> Vec<Word3> {
    word_by_word(first, second, third, lang, NO_NAMES)
}

fn changed(first: &str, word: &str, to: &str) -> Word3 {
    Word3 { at: at(first, word), what: Of3::Changed, words: Some(to.to_string()), others: 2 }
}

/// Both other ears wrote another word there.
fn unsure(first: &str, word: &str) -> Word3 {
    Word3 { at: at(first, word), what: Of3::Unsure, words: None, others: 2 }
}

fn added(first: &str, before: &str, words: &str) -> Word3 {
    let gap = at(first, before).0;
    Word3 { at: (gap, gap), what: Of3::Added, words: Some(words.to_string()), others: 2 }
}

#[test]
fn what_two_ears_heard_wins_over_the_word_of_one() {
    let first = "the driver left the keys in the garden";
    let other = "The driver left the keys in the garage.";
    let out = voted(first, "the driver left the keys in the garage", other, "en");
    assert_eq!(out, [changed(first, "garden", "garage")]);
    assert_eq!(after_three(first, &out), "the driver left the keys in the garage");
}

#[test]
fn a_word_that_another_ear_heard_too_stays_and_is_sure() {
    let first = "the driver left the keys in the garden";
    assert_eq!(voted(first, first, "the driver left the keys in the garage", "en"), []);
    assert_eq!(voted(first, "the driver left the keys in the garage", first, "en"), []);
    assert_eq!(voted(first, first, first, "en"), []);
}

#[test]
fn a_word_that_each_ear_heard_differently_stays_and_is_unsure() {
    let first = "the driver left the keys in the garden";
    let out = voted(first, "the driver left the keys in the garage", "the driver left the keys in the carriage", "en");
    assert_eq!(out, [unsure(first, "garden")]);
    assert_eq!(after_three(first, &out), first, "an unsure word is never changed");
}

#[test]
fn a_word_that_only_ear_1_heard_is_unsure_and_is_not_taken_out() {
    let first = "the driver quickly left the keys";
    let out = voted(first, "the driver left the keys", "the driver left the keys", "en");
    assert_eq!(out, [Word3 { others: 0, ..unsure(first, "quickly") }], "and it says that nobody else wrote a word there");
    assert_eq!(after_three(first, &out), first);
}

#[test]
fn a_word_that_ears_2_and_3_heard_and_ear_1_lost_is_added_in_its_place() {
    let first = "send the papers to office";
    let both = "send the papers to the office";
    let out = voted(first, both, both, "en");
    assert_eq!(out, [added(first, "office", "the")]);
    assert_eq!(after_three(first, &out), both);
    // only one of them heard it: nothing happens
    assert_eq!(voted(first, both, first, "en"), []);
    assert_eq!(voted(first, first, both, "en"), []);
}

#[test]
fn another_spelling_of_the_same_word_is_no_doubt() {
    let first = "the meeting is in the harbour";
    assert_eq!(voted(first, "the meeting is in the harbor", "the meeting is in the arbour", "en"), []);
}

#[test]
fn every_place_gets_one_answer_in_the_order_of_the_line() {
    let first = "the driver quickly left the keys in garden";
    let both = "the driver left the keys in the garage";
    let out = voted(first, both, both, "en");
    assert_eq!(out, [Word3 { others: 0, ..unsure(first, "quickly") }, added(first, "garden", "the"), changed(first, "garden", "garage")]);
    assert_eq!(after_three(first, &out), "the driver quickly left the keys in the garage");
}

/// Two ears that are wrong in the same way must not make a number sure, or put theirs in its place: the vote does not look at numbers.
/// The doubt comes from the rules for two ears, as before.
#[test]
fn two_ears_never_change_a_number() {
    for (first, both) in [
        ("the rent is fifteen thousand", "the rent is fifty thousand"),
        ("the rent is 15,000 dirhams", "the rent is 50,000 dirhams"),
        ("we need seventeen boxes", "we need seventy boxes"),
        ("come on the thirteenth of March", "come on the thirtieth of March"),
    ] {
        let out = voted(first, both, both, "en");
        assert_eq!(out, [], "{first}");
        assert_eq!(after_three(first, &out), first);
        assert!(!two_ears(first, both, "en").doubts.is_empty(), "{first}: the difference is a doubt of the two ears");
    }
    let (first, both) = ("کرایہ سترہ ہزار ہے", "کرایہ ستر ہزار ہے");
    assert_eq!(voted(first, both, both, "ur"), []);
    let (first, both) = ("الإيجار خمسة عشر ألف", "الإيجار خمسين ألف");
    assert_eq!(voted(first, both, both, "ar"), []);
}

/// A "not" that only one ear heard, or that only one ear did not hear: the vote neither writes it nor takes it out. The line shows
/// doubt through the rules for two ears.
#[test]
fn a_not_is_never_written_or_taken_out_by_the_vote() {
    for (first, second, third) in [
        ("we can deliver on Monday", "we cannot deliver on Monday", "we can deliver on Monday"),
        ("we can deliver on Monday", "we can't deliver on Monday", "we can't deliver on Monday"),
        ("we cannot deliver on Monday", "we can deliver on Monday", "we can deliver on Monday"),
        ("he did sign the contract", "he did not sign the contract", "he did not sign the contract"),
        ("he didn't sign the contract", "he did sign the contract", "he did sign the contract"),
    ] {
        let out = voted(first, second, third, "en");
        assert!(out.iter().all(|word| word.what == Of3::Unsure), "{first}: {out:?}");
        assert_eq!(after_three(first, &out), first, "{first}");
        assert!(!two_ears(first, second, "en").doubts.is_empty(), "{first}: the two ears doubt it");
    }
    let (first, both) = ("ہم پیر کو سامان بھیج سکتے ہیں", "ہم پیر کو سامان نہیں بھیج سکتے");
    assert_eq!(after_three(first, &voted(first, both, both, "ur")), first);
    let (first, both) = ("نقدر نسلم يوم الاثنين", "ما نقدر نسلم يوم الاثنين");
    assert_eq!(after_three(first, &voted(first, both, both, "ar")), first);
    let (first, both) = ("مو موافق على السعر", "موافق على السعر");
    assert_eq!(after_three(first, &voted(first, both, both, "ar")), first);
}

#[test]
fn before_and_after_are_never_changed_only_doubted() {
    let first = "send the papers before the meeting";
    let both = "send the papers after the meeting";
    let out = voted(first, both, both, "en");
    assert_eq!(out, [unsure(first, "before")]);
    assert_eq!(after_three(first, &out), first);
    assert_eq!(voted(first, first, first, "en"), []);
}

#[test]
fn a_name_of_the_list_is_never_changed() {
    let first = "ask Khalid about the contract";
    let both = "ask Khulood about the contract";
    let name = [at(first, "Khalid")];
    assert_eq!(word_by_word(first, both, both, "en", [&name, &[], &[]]), []);
    // and the same name in the other ears' texts is never written over an ordinary word
    let theirs = [at(both, "Khulood")];
    assert_eq!(word_by_word(first, both, both, "en", [&[], &theirs, &theirs]), []);
    // without a list it is a word like every other
    assert_eq!(voted(first, both, both, "en"), [changed(first, "Khalid", "Khulood")]);
}

#[test]
fn without_three_ears_for_this_line_nothing_is_voted() {
    let first = "the driver left the keys in the garden";
    let other = "the driver left the keys in the garage";
    assert_eq!(voted(first, other, "", "en"), [], "ear 3 heard nothing");
    assert_eq!(voted(first, "  ", other, "en"), [], "ear 2 heard nothing");
    assert_eq!(voted("", other, other, "en"), [], "no line");
    assert_eq!(voted(first, other, "nobody answered the phone this morning", "en"), [], "ear 3 heard another line");
    assert_eq!(voted(first, "thank you very much, see you tomorrow", other, "en"), [], "ear 2 heard another line");
    let again_and_again = "garage ".repeat(1_001);
    assert_eq!(voted(first, other, &again_and_again, "en"), [], "an engine that says one word for ever");
    let first = "ہم کل سامان بھیج دیں گے";
    let other = "ہم کل سامان بیچ دیں گے";
    assert_eq!(voted(first, other, "हम कल सामान बेच देंगे", "ur"), [], "Urdu in Hindi letters is no answer");
}

#[test]
fn it_works_in_urdu_and_arabic() {
    let first = "ہم سامان گودام میں بھیج رہے ہیں";
    let both = "ہم سامان دکان میں بھیج رہے ہیں";
    let out = voted(first, both, both, "ur");
    assert_eq!(out, [changed(first, "گودام", "دکان")]);
    assert_eq!(after_three(first, &out), both);
    let first = "وصلت الشحنة إلى المخزن";
    let both = "وصلت الشحنة إلى المصنع";
    let out = voted(first, both, "وصلت الشحنة إلى المصنع.", "ar");
    assert_eq!(out, [changed(first, "المخزن", "المصنع")]);
    assert_eq!(after_three(first, &out), both);
    let out = voted(first, both, "وصلت الشحنة إلى المتجر", "ar");
    assert_eq!(out, [unsure(first, "المخزن")]);
}

#[test]
fn the_words_that_come_in_are_ear_2s_own_and_keep_the_rest_of_the_line() {
    let first = "Yes, the driver left the keys in the garden, I think.";
    let out = voted(first, "Yes. The driver left the keys in the Garage, I think", "yes the driver left the keys in the garage i think", "en");
    assert_eq!(out, [changed(first, "garden", "Garage")]);
    assert_eq!(after_three(first, &out), "Yes, the driver left the keys in the Garage, I think.");
}

#[test]
fn a_word_at_the_end_of_the_line_is_added_with_a_space_before_it() {
    let first = "send the papers to the office";
    let both = "send the papers to the office please";
    let out = voted(first, both, both, "en");
    let end = first.chars().count();
    assert_eq!(out, [Word3 { at: (end, end), what: Of3::Added, words: Some("please".to_string()), others: 2 }]);
    assert_eq!(after_three(first, &out), both);
    let first = "send the papers to the office.";
    assert_eq!(after_three(first, &voted(first, both, both, "en")), "send the papers to the office please.");
}

/// What two ears wrote beside a number or a date is often their way to write that number ("in the year", "of"): it never comes in.
#[test]
fn no_word_is_added_beside_a_number_a_date_or_a_not() {
    for (first, both) in [
        ("the two parts were joined on 15 March 1990", "the two parts were joined on the fifteenth of March of the year 1990"),
        ("the shop opens at 9", "the shop opens at 9 sharp"),
        ("we pay 500 a month", "we pay about 500 a month"),
        ("he did not sign it", "he did really not sign it"),
        ("حيث دمجت الشركتان في 15 مارس 1990.", "حيث دمجت الشركتان في الخامس عشر من مارس من عام ألف وتسعمئة وتسعين"),
    ] {
        let out = voted(first, both, both, if first.is_ascii() { "en" } else { "ar" });
        assert!(out.iter().all(|word| word.what != Of3::Added), "{first}: {out:?}");
        assert_eq!(after_three(first, &out), first);
    }
}

/// The two other ears are of one kind and tidy up fast Arabic in the same way: they drop an article, an ending, a "wa". Counted on natural
/// talk, their word made a line wrong more often than right there. A really different word still comes in (`it_works_in_urdu_and_arabic`).
#[test]
fn in_arabic_another_ending_or_article_of_the_same_word_changes_nothing() {
    for (first, both) in [
        ("كيف يمكنك البحث عن الوظائف الجديدة", "كيف يمكنك البحث عن وظائف الجديدة"),
        ("هذه أمور لم نتناولها لأننا أخذناها من قبل", "هذه أمور لم نتناولها لأننا أخذنا من قبل"),
        ("سنلعب وضد المدارس الأخرى", "سنلعب ضد المدارس الأخرى"),
    ] {
        assert_eq!(voted(first, both, both, "ar"), [], "{first}");
    }
    // in English the ending is a word of its own right
    let first = "he walk to the office every morning";
    let both = "he walked to the office every morning";
    assert_eq!(voted(first, both, both, "en"), [changed(first, "walk", "walked")]);
}

#[test]
fn in_arabic_no_word_is_added() {
    let first = "وصلت الشحنة إلى المخزن";
    let both = "وصلت الشحنة كلها إلى المخزن";
    assert_eq!(voted(first, both, both, "ar"), []);
}

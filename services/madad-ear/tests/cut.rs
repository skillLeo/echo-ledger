//! Where a long line is cut (`madad_ear::cut`): five minutes of invented speech without a pause in English, Arabic and Urdu,
//! heard word by word as an engine settles them.

mod speech;

use madad_ear::cut::{LONGEST_MS, MOST_UNITS, NEAR_UNITS, cut, translation_share};
use madad_ear::protocol::HeardWord;
use madad_core::names::NameList;
use speech::{ARABIC, Dice, ENGLISH, URDU, names, speech, text};

/// The words as a stream settles them, two to six behind what is said, cut as they come. Returns the lines (from, to).
fn lines(words: &[HeardWord], lang: Option<&str>, names: &NameList, seed: u64) -> Vec<(usize, usize)> {
    let mut dice = Dice(seed);
    let (mut from, mut settled) = (0, 0);
    let mut lines = Vec::new();
    for heard in 1..=words.len() {
        settled = settled.max(heard.saturating_sub(2 + dice.roll(5) as usize));
        while let Some(at) = {
            // The engine's guess for what is not settled yet is not the word it will be.
            let mut now = words[from..heard].to_vec();
            for word in &mut now[settled.max(from) - from..] {
                word.text = word.text.chars().take(2).collect();
            }
            cut(&now, settled.saturating_sub(from), false, lang, Some(names))
        } {
            assert!(at > 0 && from + at <= settled, "only settled words go: {at} of {}", settled - from);
            lines.push((from, from + at));
            from += at;
        }
    }
    while let Some(at) = cut(&words[from..], words.len() - from, true, lang, Some(names)) {
        lines.push((from, from + at));
        from += at;
    }
    lines.push((from, words.len()));
    lines
}

fn check(name: &str, words: &[HeardWord], together: &[(usize, usize)], lines: &[(usize, usize)]) {
    // None lost and none twice, in the order they were said.
    let said: String = lines.iter().map(|&(from, to)| text(&words[from..to])).collect::<Vec<_>>().join(" ");
    assert_eq!(said, text(words), "{name}");
    for &(from, to) in lines {
        let line = &words[from..to];
        let ms = line.last().unwrap().end_ms.unwrap() - line[0].start_ms.unwrap();
        assert!(ms <= LONGEST_MS, "{name}: {ms} ms: {}", text(line));
        assert!(text(line).encode_utf16().count() <= MOST_UNITS);
        for &(first, last) in together {
            assert!(last < from || first >= to || (first >= from && last < to), "{name}: \"{}\" is cut in two: \"… {}\"", text(&words[first..=last]), text(&words[to.saturating_sub(5).max(from)..to]));
        }
    }
}

#[test]
fn five_minutes_without_a_pause_have_no_line_over_18_seconds_and_no_fact_or_name_cut_in_two() {
    let names = names();
    for (name, lang, sentences) in [("English", "en", &ENGLISH[..]), ("Arabic", "ar", &ARABIC[..]), ("Urdu", "ur", &URDU[..])] {
        for seed in 1..=4 {
            let (words, together) = speech(sentences, 300_000, seed, |dice| dice.roll(40), false);
            assert!(words.last().unwrap().end_ms.unwrap() >= 300_000 && together.len() > 30);
            let lines = lines(&words, Some(lang), &names, seed + 100);
            check(name, &words, &together, &lines);
            // Not crumbs either: most lines fill about two rows.
            assert!(lines.len() <= 300_000 / 8_000 + 3, "{name}: {} lines", lines.len());
        }
    }
}

#[test]
fn a_line_ends_with_its_sentence_near_160_units_when_there_is_one() {
    let names = names();
    for (name, lang, sentences) in [("English", "en", &ENGLISH[..]), ("Arabic", "ar", &ARABIC[..]), ("Urdu", "ur", &URDU[..])] {
        for seed in 1..=4 {
            let (words, together) = speech(sentences, 300_000, seed, |dice| dice.roll(40), true);
            let lines = lines(&words, Some(lang), &names, seed + 100);
            check(name, &words, &together, &lines);
            let whole = lines.iter().filter(|&&(_, to)| words[to - 1].text.ends_with('.')).count();
            assert!(whole * 10 >= lines.len() * 9, "{name}: {whole} of {} lines end with their sentence", lines.len());
            let units: usize = lines.iter().map(|&(from, to)| text(&words[from..to]).encode_utf16().count()).sum::<usize>() / lines.len();
            assert!(units.abs_diff(NEAR_UNITS) <= 40, "{name}: {units} units on average");
        }
    }
}

fn spoken(text: &str, word_ms: u64, gaps: &[(usize, u64)]) -> Vec<HeardWord> {
    let mut now = 0;
    let word = |(at, text): (usize, &str)| {
        let start = now;
        now += word_ms;
        let word = HeardWord { text: text.into(), start_ms: Some(start), end_ms: Some(now), ..HeardWord::default() };
        now += gaps.iter().find(|(after, _)| *after == at + 1).map_or(10, |(_, ms)| *ms);
        word
    };
    text.split(' ').enumerate().map(word).collect()
}

fn first(words: &[HeardWord]) -> Option<usize> {
    cut(words, words.len(), false, Some("en"), None)
}

#[test]
fn a_short_line_is_never_cut_and_after_12_seconds_the_next_small_pause_ends_it() {
    let short = spoken("we will send the first pages tomorrow and then you can tell us what you think", 400, &[]);
    assert_eq!(first(&short), None);
    // Slow speech, few letters: 0.7 s a word, a breath after the 14th (9.9 s), the 19th (13.4 s) and the 21st.
    let slow = spoken("so I go to it and he is in it as we do it on my own if so we do it at an end or so", 700, &[(14, 200), (19, 200), (21, 300)]);
    assert_eq!(first(&slow[..18]), None, "12 s are not over");
    assert_eq!(first(&slow), Some(19), "the first small pause after them");
    // Nobody breathes: before 18 s are over.
    let breathless = spoken("go on ".repeat(20).trim_end(), 700, &[]);
    let at = first(&breathless).expect("cut");
    assert!(breathless[at - 1].end_ms.unwrap() <= LONGEST_MS);
    assert_eq!(first(&breathless[..25]), None, "25 words are 17.7 s");
}

#[test]
fn a_price_or_a_date_at_the_edge_waits_until_it_is_whole() {
    // The comma just before 160 units comes in the middle of nothing; the price behind the pause goes on.
    let lead = "the first part of the work takes us about a month and the second part of it needs a little more time because the pages have to be written again and it costs";
    let at = lead.split(' ').count();
    let words = spoken(&format!("{lead} fifteen thousand riyals and that is all of it"), 60, &[(at, 600), (at + 1, 700), (at + 2, 700)]);
    let mut cuts = 0;
    for heard in at..=words.len() {
        for settled in 1..=heard {
            if let Some(end) = cut(&words[..heard], settled, false, Some("en"), None) {
                assert!(end <= at || end >= at + 3, "\"{}\" ({settled} of {heard})", text(&words[..end]));
                cuts += 1;
            }
        }
    }
    assert!(cuts > 0);
    // "On the fifteenth" may still get its month.
    let words = spoken(&format!("{lead} much, so we begin on the fifteenth of January I think and then we see"), 60, &[(at + 7, 500)]);
    let fifteenth = words.iter().position(|w| w.text == "fifteenth").unwrap() + 1;
    for settled in fifteenth..fifteenth + 2 {
        assert_ne!(cut(&words[..settled + 1], settled, false, Some("en"), None), Some(fifteenth));
        assert_ne!(cut(&words[..settled + 1], settled, false, Some("en"), None), Some(fifteenth + 1));
    }
}

#[test]
fn no_line_ends_between_the_and_a_day_said_with_its_month() {
    let lead = "the first part of the work takes us about a month and the second part of it needs a little more time because the pages have to be written again";
    for date in ["fifteenth of January", "15 January", "3rd of March"] {
        // A long breath right after "the": the best place of all, if it were one. The next one comes behind "I think".
        let the = lead.split(' ').count() + 5;
        let month = the + date.split(' ').count();
        let words = spoken(&format!("{lead} so we begin on the {date} I think and then we see how it goes on from there"), 60, &[(the, 900), (month + 2, 500)]);
        assert_eq!(words[the - 1].text, "the");
        let mut cuts = 0;
        for heard in the..=words.len() {
            for settled in the..=heard {
                if let Some(end) = cut(&words[..heard], settled, false, Some("en"), None) {
                    // Before the month was heard nothing says that a date comes.
                    assert!(end < the || end >= month || settled < month, "\"{}\" ({settled} of {heard})", text(&words[..end]));
                    cuts += 1;
                }
            }
        }
        assert!(cuts > 0);
    }
}

#[test]
fn words_without_times_are_cut_by_their_length_and_marks_alone_and_2000_units_are_the_end() {
    let names = names();
    let sentences = ENGLISH.map(|s| s.replace(['[', ']'], "") + ".").join(" ");
    let words = bare(&sentences);
    let mut from = 0;
    let mut lines = Vec::new();
    while let Some(at) = cut(&words[from..], words.len() - from, true, Some("en"), Some(&names)) {
        lines.push(text(&words[from..from + at]));
        from += at;
    }
    lines.push(text(&words[from..]));
    assert_eq!(lines.join(" "), sentences);
    assert!(lines.len() > 3 && lines.iter().all(|line| line.ends_with('.') && line.len() <= 220), "{lines:?}");
    // One number, longer than any line may be: only the hard limit cuts it.
    let endless = bare("7 ".repeat(1_500).trim_end());
    let at = cut(&endless, endless.len(), true, Some("en"), None).expect("the hard limit");
    assert!((900..=1_000).contains(&at), "{at}");
}

// ---- what of the translation goes with it ------------------------------------------------------------------------------

fn bare(text: &str) -> Vec<HeardWord> {
    text.split(' ').map(|text| HeardWord { text: text.into(), ..HeardWord::default() }).collect()
}

/// The words of a translation, those after each `/` one chunk that came when so many words had been heard.
fn ours<'a>(text: &'a str, heard: &[usize]) -> Vec<(&'a str, usize)> {
    text.split(" / ").zip(heard).flat_map(|(chunk, heard)| chunk.split(' ').map(|word| (word, *heard))).collect()
}

#[test]
fn a_line_cut_at_the_end_of_a_sentence_takes_the_translation_of_that_sentence() {
    let words = bare("نقدر ندفع خمسة عشر بالمئة أولاً. والباقي عندما تجهز الصفحات كلها");
    let (said, rest) = words.split_at(6);
    let all = ours("We can pay / fifteen percent first. And / the rest when", &[5, 9, 11]);
    assert_eq!(translation_share(said, rest, &all[..3], 0, false), None, "its end has not come");
    for come in 6..=all.len() {
        assert_eq!(translation_share(said, rest, &all[..come], 0, false), Some(6), "{come} words have come");
    }
    assert_eq!(translation_share(said, rest, &all, 0, true), Some(6));
}

#[test]
fn a_line_cut_inside_a_sentence_takes_its_share_and_what_came_before_later_words_were_heard() {
    let words = bare("the first part of the work takes us about a month and the second part needs a little more time");
    let (said, rest) = words.split_at(10);
    let all = ours("الجزء الأول من العمل / يأخذ منا حوالي شهر، والجزء الثاني / يحتاج وقتا أطول قليلا", &[8, 16, 20]);
    assert_eq!(translation_share(said, rest, &all[..6], 0, false), None, "too little has come to see where it ends");
    let at = translation_share(said, rest, &all, 0, false).expect("enough has come");
    assert_eq!(all[at - 1].0, "شهر،", "up to the comma");
    assert_eq!(translation_share(said, rest, &all, 0, true), Some(at));
    // All of it came while only these words had been heard: all of it is theirs.
    let sure = ours("الجزء الأول من العمل يأخذ منا حوالي شهر كامل وأكثر", &[10]);
    assert_eq!(translation_share(said, rest, &sure, 0, true), Some(sure.len()));
    // Nothing has come, and nothing will.
    assert_eq!(translation_share(said, rest, &[], 0, true), Some(0));
    assert_eq!(translation_share(said, rest, &[], 0, false), None);
}

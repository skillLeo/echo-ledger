//! What the tests that search a log share.

/// The first line of the log that has this word in it. The time of a line does not count: it goes down to the microsecond, so once in a
/// while it has every number of four digits in it ("49.384391Z"). All the rest of the line counts, as it was written.
pub fn line_with<'a>(log: &'a str, word: &str) -> Option<&'a str> {
    log.lines().find(|line| without_its_time(line).contains(word))
}

fn without_its_time(line: &str) -> &str {
    let time_and_rest = line.strip_prefix("{\"timestamp\":\"").and_then(|line| line.split_once('"'));
    // What stands there and is no time is looked at like everything else.
    time_and_rest.filter(|(time, _)| is_a_time(time)).map_or(line, |(_, rest)| rest)
}

fn is_a_time(text: &str) -> bool {
    text.replace(|digit: char| digit.is_ascii_digit(), "0") == "0000-00-00T00:00:00.000000Z"
}

//! Tech checks answered at once, with no model call: "Can you hear me?" gets "Yes, I can hear you clearly." The whole
//! line must be the check (a few words, any of the listed ways to say it), so a real question that only starts like
//! one still goes to the model.

/// The `model` named in the suggestion of an instant reply.
pub const MODEL: &str = "instant";

const HEAR: [&str; 14] = [
    "can you hear me",
    "can you hear me now",
    "can you hear me clearly",
    "can everyone hear me",
    "can you all hear me",
    "are you able to hear me",
    "do you hear me",
    "am i audible",
    "is my voice clear",
    "is my audio clear",
    "is my audio okay",
    "is my audio ok",
    "is my voice coming through",
    "am i coming through",
];
const HEAR_UR: [&str; 6] = [
    "meri awaz aa rahi hai",
    "kya meri awaz aa rahi hai",
    "awaz aa rahi hai",
    "meri awaz sun rahe hain",
    "kya aap mujhe sun sakte hain",
    "میری آواز آ رہی ہے",
];
const SCREEN: [&str; 8] = [
    "can you see my screen",
    "can you see the screen",
    "can you see it",
    "is my screen visible",
    "is the screen visible",
    "are you able to see my screen",
    "can everyone see my screen",
    "can you all see my screen",
];
const SCREEN_UR: [&str; 3] = ["screen nazar aa rahi hai", "kya screen nazar aa rahi hai", "kya meri screen nazar aa rahi hai"];
const THERE: [&str; 5] = ["are you there", "are you still there", "you there", "hello are you there", "are you with me"];

/// The line as it is compared: lower case, no punctuation, single spaces, without a leading "hello", "hi", "okay"
/// or "so".
fn normalized(text: &str) -> String {
    let lower: String = text.to_lowercase().chars().map(|c| if c.is_alphanumeric() || c.is_whitespace() { c } else { ' ' }).collect();
    let mut words: Vec<&str> = lower.split_whitespace().collect();
    while words.first().is_some_and(|w| matches!(*w, "hello" | "hi" | "hey" | "okay" | "ok" | "so" | "um" | "uh")) && words.len() > 2 {
        words.remove(0);
    }
    words.join(" ")
}

/// The instant reply to a tech check, or `None` for anything else.
pub fn reply(text: &str) -> Option<&'static str> {
    let line = normalized(text);
    if line.split(' ').count() > 8 {
        return None;
    }
    let is = |list: &[&str]| list.contains(&line.as_str());
    if is(&HEAR) {
        Some("Yes, I can hear you clearly.")
    } else if is(&HEAR_UR) {
        Some("Ji, aap ki awaz saaf aa rahi hai.")
    } else if is(&SCREEN) {
        Some("Yes, I can see your screen.")
    } else if is(&SCREEN_UR) {
        Some("Ji, screen saaf nazar aa rahi hai.")
    } else if is(&THERE) {
        Some("Yes, I'm here.")
    } else {
        None
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn tech_checks_get_a_reply_and_real_questions_do_not() {
        assert_eq!(reply("Can you hear me?"), Some("Yes, I can hear you clearly."));
        assert_eq!(reply("Hello, can you hear me now?"), Some("Yes, I can hear you clearly."));
        assert_eq!(reply("Okay so, can you see my screen?"), Some("Yes, I can see your screen."));
        assert_eq!(reply("Meri awaz aa rahi hai?"), Some("Ji, aap ki awaz saaf aa rahi hai."));
        assert_eq!(reply("Are you there?"), Some("Yes, I'm here."));
        assert_eq!(reply("Can you hear me explain why the payment service failed last week?"), None);
        assert_eq!(reply("Can you see any problem with this design?"), None);
        assert_eq!(reply("What is your notice period?"), None);
    }
}

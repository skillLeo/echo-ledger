//! Text helpers: normalising speech-engine text, spotting questions in English, Urdu (script and Roman) and Arabic,
//! spotting replies that need no answer, comparing a partial with its final, and estimating tokens.
//!
//! The question test only decides when a suggestion may start early. A miss costs speed, not an answer (the end of the
//! turn starts one anyway); a false alarm costs one request the model answers with SKIP.

use std::collections::HashSet;
use std::sync::LazyLock;

/// Lower case, Arabic-script letters folded to one form, diacritics and tatweel dropped, punctuation turned into
/// spaces (question marks kept), whitespace collapsed.
pub fn normalize(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    let mut space = true;
    for c in text.chars() {
        let folded = match c {
            // Arabic and Urdu forms of the same letters, so one word list covers both.
            'ك' => 'ک',
            'ي' | 'ى' | 'ې' => 'ی',
            'ه' | 'ە' => 'ہ',
            'أ' | 'إ' | 'آ' | 'ٱ' => 'ا',
            'ؤ' => 'و',
            'ة' => 'ہ',
            '?' | '؟' => '?',
            // Harakat, superscript alef and tatweel carry no meaning for matching.
            '\u{064B}'..='\u{065F}' | '\u{0670}' | '\u{0640}' => continue,
            c if c.is_alphanumeric() || c == '\'' || c == '’' => c,
            _ => ' ',
        };
        if folded == ' ' {
            if !space {
                out.push(' ');
                space = true;
            }
            continue;
        }
        if folded == '?' && !space {
            out.push(' ');
        }
        for lower in folded.to_lowercase() {
            out.push(if lower == '’' { '\'' } else { lower });
        }
        space = folded == '?';
        if space {
            out.push(' ');
        }
    }
    out.trim_end().to_owned()
}

/// The likely type of a question (plan V23-05, research 4.3): a cheap, deterministic hint for the answer's shape. The
/// model is told to follow the question when the hint is wrong.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum QuestionType {
    Intro,
    Story,
    Concept,
    Design,
    Fact,
    Update,
    Greeting,
}

impl QuestionType {
    /// The hint line under now (the shape within the length rules; the same words in the server's copy).
    pub fn hint(self) -> &'static str {
        match self {
            QuestionType::Intro => "Likely question type: tell me about yourself. Say what Me does now, what Me did before that matters here, and why this role.",
            QuestionType::Story => "Likely question type: a story. The situation in one short sentence, mostly what Me did, then the result, with a number when there is one.",
            QuestionType::Concept => "Likely question type: a technical concept. The plain answer first, then how it works or why it matters, then one example.",
            QuestionType::Design => "Likely question type: how Me would do something. The approach first, then the main step, then one trade-off or risk.",
            QuestionType::Fact => "Likely question type: a quick fact or a yes or no. One or two sentences, up to about 25 words.",
            QuestionType::Update => "Likely question type: a status update. What is done, what is left only when something is, and the next step.",
            QuestionType::Greeting => "Likely question type: small talk. One short, friendly sentence.",
        }
    }
}

/// The likely type of Them's words, from word lists in English, Roman Urdu and Urdu; `None` when nothing matches.
pub fn question_type(text: &str) -> Option<QuestionType> {
    let normalized = normalize(text);
    let line = format!(" {} ", normalized.replace(" ?", ""));
    let has = |phrases: &[&str]| phrases.iter().any(|p| line.contains(&format!(" {} ", normalize(p))));
    let starts = |phrases: &[&str]| phrases.iter().any(|p| line.starts_with(&format!(" {} ", normalize(p))));
    if has(&["tell me about yourself", "introduce yourself", "walk me through your background", "apne baare mein", "apna taaruf", "اپنے بارے میں"]) {
        return Some(QuestionType::Intro);
    }
    if has(&["tell me about a time", "give me an example", "describe a situation", "a time when", "have you ever had to"]) {
        return Some(QuestionType::Story);
    }
    if has(&["how are you", "can you hear me", "good morning", "good afternoon", "assalam o alaikum", "assalamu alaikum", "السلام علیکم"]) {
        return Some(QuestionType::Greeting);
    }
    if has(&["update", "status", "where are we", "what did you get done", "progress"]) {
        return Some(QuestionType::Update);
    }
    let fact_words = has(&["when can you", "notice period", "salary", "how many years", "kab"]);
    if fact_words {
        return Some(QuestionType::Fact);
    }
    if has(&["what's the difference", "what is the difference", "difference between", "explain", "what do you mean by", "kya hota hai", "samjhao", "کیا ہوتا ہے"])
        || starts(&["what is", "what's", "what are"]) && !has(&["your", "you"]) && words(&normalized).len() <= 10
    {
        return Some(QuestionType::Concept);
    }
    if has(&["how would you", "how do you", "design", "approach", "kaise karenge", "کیسے کریں گے"]) {
        return Some(QuestionType::Design);
    }
    let short = words(&normalized).len() <= 12;
    if short && starts(&["what is your", "what's your", "do you", "does", "did you", "are you", "is it", "is there", "have you", "has", "can you", "could you", "will you", "would you"])
    {
        return Some(QuestionType::Fact);
    }
    None
}

/// The words of normalised text, question marks left out.
pub fn words(normalized: &str) -> Vec<&str> {
    normalized.split(' ').filter(|w| !w.is_empty() && *w != "?").collect()
}

/// The normalised words of `entries` ("mm-hmm" gives "mm" and "hmm").
fn set(entries: &[&str]) -> HashSet<String> {
    entries.iter().flat_map(|entry| normalize(entry).split(' ').map(str::to_owned).collect::<Vec<_>>()).collect()
}

/// Words a speaker opens with before the question itself.
static FILLERS: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "so", "and", "but", "okay", "ok", "um", "umm", "uh", "er", "well", "alright", "right", "now", "then", "also",
        "achha", "acha", "accha", "to", "toh", "aur", "phir", "ji", "اچھا", "تو", "اور", "پھر", "جی", "طیب", "یعنی",
        "و", "طب",
    ])
});

/// A question when the utterance (after fillers) starts with one of these.
static START_WORDS: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        // English: question words, auxiliaries, and requests that expect an answer.
        "what", "what's", "whats", "why", "how", "how's", "when", "where", "who", "whom", "whose", "which", "can",
        "could", "would", "will", "should", "shall", "do", "does", "did", "is", "are", "was", "were", "have", "has",
        "had", "may", "might", "am", "isn't", "aren't", "don't", "doesn't", "didn't", "won't", "wouldn't", "can't",
        "couldn't", "shouldn't", "haven't", "hasn't", "tell", "describe", "explain", "walk", "share",
        // Roman Urdu.
        "kya", "kia", "kyun", "kyon", "kiyun", "kaise", "kese", "kaisay", "kaisa", "kab", "kahan", "kahaan", "kaun",
        "kon", "kitna", "kitni", "kitne", "konsa", "kaunsa", "konsi", "kis", "batao", "bataen", "bataiye", "bataein",
        "batayen", "batain", "samjhao",
        // Urdu.
        "کیا", "کیوں", "کیسے", "کیسا", "کب", "کہاں", "کون", "کتنا", "کتنی", "کتنے", "کونسا", "کونسی", "کس", "بتائیں",
        "بتایئے", "بتاؤ", "بتاو", "سمجھائیں",
        // Arabic (Gulf and Levantine forms too).
        "هل", "ماذا", "لماذا", "لیش", "کیف", "متی", "این", "وین", "من", "کم", "ما", "شو", "ایش", "ممکن", "اشرح",
        "اخبرنی", "خبرنی", "حدثنی", "عرفنی",
    ])
});

/// Question words that mark a question wherever they stand (Urdu puts them mid-sentence).
static ANYWHERE_WORDS: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "kya", "kyun", "kyon", "kaise", "kaisay", "kab", "kahan", "kahaan", "kaun", "kitna", "kitni", "kitne", "konsa",
        "kaunsa", "batao", "bataen", "bataiye", "bataein", "batayen", "batain", "samjhao", "کیوں", "کیسے", "کب", "کہاں",
        "کون", "کتنا", "کتنی", "کتنے", "کونسا", "کونسی", "بتائیں", "بتایئے", "بتاؤ", "بتاو", "سمجھائیں", "ماذا", "لماذا",
        "کیف", "متی", "وین", "لیش", "ایش", "شو",
    ])
});

/// Word sequences that ask for an answer.
static PHRASES: LazyLock<Vec<Vec<String>>> = LazyLock::new(|| {
    [
        "can you", "could you", "would you", "will you", "do you", "did you", "have you", "are you", "were you",
        "tell me", "walk me through", "give me an example", "what about", "how about", "any questions", "your thoughts",
        "kya aap", "kya tum", "aap ka kya", "kya hai", "کیا آپ", "کیا ہے", "کیا تم", "آپ کا کیا", "ممکن تشرح",
        "ممکن تقول",
    ]
    .iter()
    .map(|phrase| normalize(phrase).split(' ').map(str::to_owned).collect())
    .collect()
});

/// A question when the utterance ends with one of these tags ("..., right").
static END_TAGS: LazyLock<Vec<Vec<String>>> = LazyLock::new(|| {
    ["right", "isn't it", "don't you", "correct", "na", "hai na", "nahi", "نا", "ہے نا", "نہیں", "صح", "صحیح"]
        .iter()
        .map(|tag| normalize(tag).split(' ').map(str::to_owned).collect())
        .collect()
});

/// Short replies that never need an answer.
static BACKCHANNEL: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "ok", "okay", "yeah", "yes", "yep", "yup", "right", "sure", "mm", "mmm", "mhm", "mm-hmm", "uh-huh", "hmm",
        "uh", "huh", "alright", "great", "cool", "nice", "got", "it", "i", "see", "thanks", "thank", "you", "perfect", "good",
        "fine", "achha", "acha", "accha", "theek", "thik", "hai", "ji", "jee", "haan", "han", "bilkul", "sahi",
        "shukriya", "اچھا", "ٹھیک", "ہے", "جی", "ہاں", "بالکل", "صحیح", "شکریہ", "نعم", "ای", "ایوہ", "تمام", "طیب",
        "حسنا", "ماشی", "صح", "شکرا", "اوکی",
    ])
});

fn contains_sequence(words: &[&str], sequence: &[String]) -> bool {
    !sequence.is_empty() && words.windows(sequence.len()).any(|window| window.iter().zip(sequence).all(|(w, s)| *w == s))
}

fn ends_with_sequence(words: &[&str], sequence: &[String]) -> bool {
    words.len() >= sequence.len() && words[words.len() - sequence.len()..].iter().zip(sequence).all(|(w, s)| *w == s)
}

/// Whether text from the speech engine reads like a question or a request that needs an answer.
pub fn looks_like_question(text: &str) -> bool {
    let normalized = normalize(text);
    if normalized.contains('?') {
        return true;
    }
    let all = words(&normalized);
    let start = all.iter().position(|w| !FILLERS.contains(*w)).unwrap_or(all.len());
    let rest = &all[start..];
    let Some(first) = rest.first() else {
        return false;
    };
    START_WORDS.contains(*first)
        || rest.iter().any(|w| ANYWHERE_WORDS.contains(*w))
        || PHRASES.iter().any(|p| contains_sequence(rest, p))
        || (rest.len() > 2 && END_TAGS.iter().any(|t| ends_with_sequence(rest, t)))
}

/// "Okay", "theek hai", "تمام": a short reply that needs no suggestion (and no request to the model).
pub fn is_backchannel(text: &str) -> bool {
    let normalized = normalize(text);
    if normalized.contains('?') {
        return false;
    }
    let all = words(&normalized);
    !all.is_empty() && all.len() <= 3 && all.iter().all(|w| BACKCHANNEL.contains(*w))
}

/// Small talk in a call: a tech check the relay answers itself, or words that need no answer at all.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SmallTalk {
    /// "Can you hear me?"
    HearMe,
    /// "Can you see my screen?"
    SeeScreen,
    /// "Hello", "one second", "let me share my screen": nothing to answer.
    Other,
}

/// Words that only greet, soften or pad a tech check ("hello", "please", "now", "everyone").
static SMALL_TALK_PADDING: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "hello", "hi", "hey", "hii", "helo", "ok", "okay", "so", "um", "umm", "uh", "please", "pls", "now", "guys", "everyone",
        "everybody", "all", "sir", "madam", "maam", "ji", "jee", "again", "clearly", "properly", "well", "yes", "yeah", "sorry",
        "just", "quickly", "actually", "there", "right", "kya", "kia", "achha", "acha", "haan", "aap", "کیا", "آپ", "جی",
    ])
});

fn phrases(list: &[&str]) -> HashSet<String> {
    list.iter().map(|phrase| words(&normalize(phrase)).join(" ")).collect()
}

static HEAR_ME: LazyLock<HashSet<String>> = LazyLock::new(|| {
    phrases(&[
        "can you hear me", "do you hear me", "are you able to hear me", "you can hear me", "can you hear us", "am i audible",
        "is my voice clear", "is my audio clear", "is my voice audible", "is my voice coming through", "is my audio fine",
        "is my audio working", "is the audio clear", "can you hear me fine", "meri awaz aa rahi hai", "meri awaaz aa rahi hai",
        "meri aawaz aa rahi hai", "awaz aa rahi hai", "awaaz aa rahi hai", "aawaz aa rahi hai", "mujhe sun sakte hain",
        "mujhe sun rahe hain", "mujhe sun pa rahe hain", "میری آواز آ رہی ہے", "آواز آ رہی ہے", "مجھے سن سکتے ہیں", "مجھے سن رہے ہیں",
    ])
});

static SEE_SCREEN: LazyLock<HashSet<String>> = LazyLock::new(|| {
    phrases(&[
        "can you see my screen", "can you see the screen", "can see my screen", "do you see my screen",
        "is my screen visible", "is the screen visible", "are you able to see my screen", "you can see my screen",
        "meri screen nazar aa rahi hai", "screen nazar aa rahi hai", "meri screen dikh rahi hai", "screen dikh rahi hai",
        "میری اسکرین نظر آ رہی ہے", "اسکرین نظر آ رہی ہے",
    ])
});

static NO_ANSWER: LazyLock<HashSet<String>> = LazyLock::new(|| {
    phrases(&[
        "one second", "a second", "one sec", "a sec", "a moment", "one moment", "give me a second", "give me a sec",
        "give me a moment", "give me a minute", "give me one second", "give me one moment", "give me two minutes", "hold on",
        "hold on a second", "wait", "wait a second", "wait a moment", "let me share my screen", "let me share the screen",
        "let me share my screen with you", "let me share", "bear with me", "about that", "good morning", "good afternoon",
        "good evening", "assalam o alaikum", "assalamualaikum", "assalam alaikum", "salam", "salaam", "walaikum assalam",
        "wa alaikum assalam", "ek second", "ek minute", "ek sec", "ek lamha", "ruko", "ruken", "rukiye", "ایک سیکنڈ", "ایک منٹ",
        "السلام علیکم", "وعلیکم السلام",
    ])
});

/// Whether the other side's words are only small talk: the whole utterance, once greetings and padding are left out,
/// is a tech check or a phrase that needs no answer. A longer sentence ("can you hear me explain the design?") is not.
pub fn small_talk(text: &str) -> Option<SmallTalk> {
    let normalized = normalize(text);
    let all = words(&normalized);
    if all.is_empty() {
        return None;
    }
    let rest: Vec<&str> = all.iter().copied().filter(|w| !SMALL_TALK_PADDING.contains(*w)).collect();
    if rest.is_empty() {
        return Some(SmallTalk::Other);
    }
    let rest = rest.join(" ");
    if HEAR_ME.contains(&rest) {
        Some(SmallTalk::HearMe)
    } else if SEE_SCREEN.contains(&rest) {
        Some(SmallTalk::SeeScreen)
    } else if NO_ANSWER.contains(&rest) {
        Some(SmallTalk::Other)
    } else {
        None
    }
}

/// Whether a final turn says the same as the partial a suggestion was started on: equal words, or at most one word
/// in ten changed, added or dropped (speech engines fix a word or two when they finish a turn).
pub fn same_question(started_on: &str, final_text: &str) -> bool {
    let a = expanded_words(started_on);
    let b = expanded_words(final_text);
    let allowed = (a.len().max(b.len()) / 10).max(1);
    a.len().abs_diff(b.len()) <= allowed && word_distance(&a, &b) <= allowed
}

/// Normalised words with English contractions written out, so "what's" and "what is" compare equal.
fn expanded_words(text: &str) -> Vec<String> {
    const SUFFIXES: [(&str, &str); 6] = [("'s", "is"), ("'re", "are"), ("'ll", "will"), ("'ve", "have"), ("'m", "am"), ("'d", "would")];
    let normalized = normalize(text);
    let mut out = Vec::new();
    for word in words(&normalized) {
        if let Some(stem) = word.strip_suffix("n't") {
            out.push(match stem {
                "ca" => "can".to_owned(),
                "wo" => "will".to_owned(),
                _ => stem.to_owned(),
            });
            out.push("not".to_owned());
        } else if let Some((stem, full)) = SUFFIXES.iter().find_map(|(s, full)| word.strip_suffix(s).map(|stem| (stem, *full))) {
            out.push(stem.to_owned());
            out.push(full.to_owned());
        } else {
            out.push(word.to_owned());
        }
    }
    out
}

/// Edit distance in words.
fn word_distance(a: &[String], b: &[String]) -> usize {
    let mut previous: Vec<usize> = (0..=b.len()).collect();
    let mut current = vec![0; b.len() + 1];
    for (i, wa) in a.iter().enumerate() {
        current[0] = i + 1;
        for (j, wb) in b.iter().enumerate() {
            let substitution = previous[j] + usize::from(wa != wb);
            current[j + 1] = substitution.min(previous[j + 1] + 1).min(current[j] + 1);
        }
        std::mem::swap(&mut previous, &mut current);
    }
    previous[b.len()]
}

/// About how many tokens `text` costs: four characters a token for ASCII, two for other scripts. Used for block sizes
/// and budget estimates only; the provider reports the real counts.
pub fn estimate_tokens(text: &str) -> u32 {
    let (ascii, other) = text.chars().fold((0u64, 0u64), |(a, o), c| if c.is_ascii() { (a + 1, o) } else { (a, o + 1) });
    let tokens = ascii.div_ceil(4) + other.div_ceil(2);
    u32::try_from(tokens).unwrap_or(u32::MAX)
}

/// An upper bound of what `text` costs, for budget bounds (worst cases and reservations), apart from the estimate
/// the mode choice uses: one token per non-ASCII character (Urdu and Arabic often cost about that), one per three
/// ASCII characters, and 10 % on top.
pub fn upper_tokens(text: &str) -> u32 {
    let (ascii, other) = text.chars().fold((0u64, 0u64), |(a, o), c| if c.is_ascii() { (a + 1, o) } else { (a, o + 1) });
    let tokens = ascii.div_ceil(3) + other;
    u32::try_from((tokens + tokens.div_ceil(10)).max(1)).unwrap_or(u32::MAX)
}

/// Lower-cased words of `text` for phrase checks ("walk me through").
pub fn has_phrase(text: &str, phrases: &[String]) -> bool {
    let normalized = normalize(text);
    let all = words(&normalized);
    phrases.iter().any(|phrase| {
        let wanted = normalize(phrase);
        let wanted: Vec<String> = words(&wanted).into_iter().map(str::to_owned).collect();
        contains_sequence(&all, &wanted)
    })
}

/// Whether `c` is a letter of the Arabic script (Urdu and Arabic, Nastaliq or Naskh).
pub fn is_arabic_script(c: char) -> bool {
    matches!(c, '\u{0600}'..='\u{06FF}' | '\u{0750}'..='\u{077F}' | '\u{08A0}'..='\u{08FF}' | '\u{FB50}'..='\u{FDFF}' | '\u{FE70}'..='\u{FEFF}')
        && c.is_alphabetic()
}

/// A language-help line written in the wrong letters, as a metric name: an "Urdu:" or "Arabic:" line without a letter
/// of the Arabic script, or a "Roman Urdu:" line in Urdu script. `None` when every language line is right (or there
/// is none).
pub fn language_line_problem(text: &str) -> Option<&'static str> {
    for line in text.lines().map(str::trim_start) {
        let wrong = |rest: &str, arabic: bool| {
            let letters = rest.chars().any(char::is_alphabetic);
            letters && rest.chars().any(is_arabic_script) != arabic
        };
        if let Some(rest) = line.strip_prefix("Urdu:")
            && wrong(rest, true)
        {
            return Some("urdu_not_in_urdu_script");
        }
        if let Some(rest) = line.strip_prefix("Arabic:")
            && wrong(rest, true)
        {
            return Some("arabic_not_in_arabic_script");
        }
        if let Some(rest) = line.strip_prefix("Roman Urdu:")
            && rest.chars().any(is_arabic_script)
        {
            return Some("roman_urdu_in_urdu_script");
        }
    }
    None
}

/// Words a question's meaning doesn't rest on, left out when it is matched to Me's prepared questions: English and
/// Roman Urdu (the server's `PassageSearch::STOP` and more), and Urdu.
static MATCH_STOP: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "the", "a", "an", "and", "or", "for", "of", "to", "in", "on", "at", "by", "with", "from", "about", "as", "is",
        "are", "was", "were", "be", "been", "am", "do", "does", "did", "have", "has", "had", "can", "could", "would",
        "will", "should", "shall", "may", "might", "what", "what's", "whats", "when", "where", "which", "who", "whom",
        "why", "how", "that", "this", "these", "those", "there", "their", "they", "it", "its", "you", "your", "yours",
        "me", "my", "i", "we", "us", "our", "so", "okay", "ok", "um", "uh", "well", "please", "tell", "us", "share",
        "describe", "explain", "give", "some", "any", "much", "many", "more", "most", "very", "really", "just", "like",
        "kind", "sort", "bit", "little", "one", "also", "now", "then", "here", "kya", "kia", "hai", "hain", "tha", "thi",
        "ki", "ka", "ke", "ko", "aur", "mein", "main", "se", "aap", "ap", "apna", "apni", "apne", "yeh", "ye", "woh",
        "wo", "bhi", "to", "toh", "na", "ji", "zara", "batao", "bataen", "bataiye", "bataein", "batayen", "batain", "kitna",
        "kitni", "kitne", "chahiye", "chahie", "before", "ever", "yet", "too", "still", "کیا", "ہے", "ہیں", "تھا",
        "کی", "کا", "کے", "کو", "اور", "میں", "سے", "آپ", "اپنا", "اپنی", "اپنے", "یہ", "وہ", "بھی", "تو", "بتائیں", "ذرا",
    ])
});

/// A phrasing group: its tag, and its phrases as normalised words.
type Phrasing = (&'static str, Vec<Vec<String>>);

/// Ways of asking the same thing: a phrase of a group counts as one shared term, so "introduce yourself" matches
/// "Tell me about yourself". Every phrase is two words or more: a single word ("salary", "yourself") is only a word,
/// so "Is the salary negotiable?" is not "What is your expected salary?".
static PHRASINGS: LazyLock<Vec<Phrasing>> = LazyLock::new(|| {
    let groups: [(&'static str, &[&str]); 11] = [
        ("~intro", &["about yourself", "introduce yourself", "walk me through your background", "your background",
            "apne baare mein", "apna taaruf", "apna introduction", "اپنے بارے میں", "اپنا تعارف"]),
        ("~strength", &["your strengths", "your strength", "strong points", "good at"]),
        ("~weakness", &["your weaknesses", "your weakness", "weak points", "areas to improve", "area of improvement"]),
        ("~why", &["why this role", "why do you want", "why are you interested", "interested in this", "why should we hire",
            "why us", "why this company", "why join"]),
        ("~salary", &["expected salary", "salary expectation", "salary expectations", "salary do you expect", "how much do you expect",
            "pay expectation", "tankhwah kitni", "kitni tankhwah", "salary kitni", "kitni salary", "تنخواہ کتنی", "کتنی تنخواہ"]),
        ("~notice", &["notice period", "when can you join", "when can you start", "start date", "joining date", "kab join"]),
        ("~status", &["the status of", "status of", "what is left", "what's left", "whats left", "where are we", "how is it going",
            "kahan tak", "کہاں تک"]),
        ("~ask", &["any questions", "questions for us", "anything to ask", "anything you want to ask"]),
        ("~time", &["tell me about a time", "a time when", "difficult situation"]),
        ("~used", &["have you used", "have you worked with", "worked with", "experience with", "experience in", "familiar with"]),
        ("~leave", &["why are you leaving", "why leave", "why did you leave", "leaving your", "job change", "naukri kyun"]),
    ];
    groups
        .into_iter()
        .map(|(tag, phrases)| (tag, phrases.iter().map(|p| normalize(p).split(' ').map(str::to_owned).collect()).collect()))
        .collect()
});

/// Words that say something is wrong: a question with one the prepared question lacks is a different question
/// ("Payments are failing on live" is not "When is payments live?").
static PROBLEM_WORDS: LazyLock<HashSet<String>> = LazyLock::new(|| {
    set(&[
        "fail", "fails", "failing", "failed", "failure", "error", "errors", "bug", "bugs", "broken", "break", "breaks", "crash",
        "crashed", "crashing", "issue", "issues", "problem", "problems", "down", "wrong", "stuck", "masla", "masle", "masail",
        "kharab", "مسئلہ", "مسائل", "خراب",
    ])
});

static PROBLEM_PHRASES: LazyLock<Vec<Vec<String>>> = LazyLock::new(|| {
    ["not working", "doesn't work", "does not work", "isn't working", "nahi chal", "nahin chal", "kaam nahi", "نہیں چل"]
        .iter()
        .map(|p| normalize(p).split(' ').map(str::to_owned).collect())
        .collect()
});

/// The problem words and phrases in a text.
fn problems_in(text: &str) -> HashSet<String> {
    let normalized = normalize(text);
    let all = words(&normalized);
    let mut found: HashSet<String> = all.iter().filter(|w| PROBLEM_WORDS.contains(**w)).map(|w| stem(w)).collect();
    for phrase in PROBLEM_PHRASES.iter() {
        if contains_sequence(&all, phrase) {
            found.insert(phrase.join(" "));
        }
    }
    found
}

/// A word as it is compared: a plural, a past or an -ing form folded to its stem ("routes", "routing" → "rout").
fn stem(word: &str) -> String {
    let chars = word.chars().count();
    for suffix in ["ing", "ed", "es", "s"] {
        if chars > suffix.len() + 3 && word.is_ascii() && word.ends_with(suffix) {
            return word[..word.len() - suffix.len()].to_owned();
        }
    }
    word.to_owned()
}

/// What a question is about, for matching: its words less the stop words, stemmed, plus a tag for each phrasing group
/// it uses (the phrase's own words then count only as the tag).
fn question_terms(text: &str) -> HashSet<String> {
    let normalized = normalize(text);
    let all = words(&normalized);
    let mut terms: HashSet<String> = all.iter().filter(|w| !MATCH_STOP.contains(**w) && w.chars().count() > 1).map(|w| stem(w)).collect();
    for (tag, phrases) in PHRASINGS.iter() {
        let used: Vec<&Vec<String>> = phrases.iter().filter(|phrase| contains_sequence(&all, phrase)).collect();
        if !used.is_empty() {
            terms.insert((*tag).to_owned());
            for word in used.into_iter().flatten() {
                terms.remove(&stem(word));
            }
        }
    }
    terms
}

/// Of what Them asked, the share a prepared question must cover.
const MIN_COVERAGE: f64 = 0.75;

/// How well what Them asked matches a prepared question, from 0 to 1: the shared terms over both questions' terms
/// (Dice), after stop words, with common phrasings as one term. Zero, whatever is shared, when the asked question:
/// - has too little to go on: one word that is no phrasing ("Salary?"), or nothing;
/// - is not mostly covered: less than three quarters of its own terms are in the prepared question;
/// - says something is wrong (fail, error, bug, down, not working, masla…) that the prepared question doesn't.
pub fn prepared_score(asked: &str, prepared: &str) -> f64 {
    let (a, b) = (question_terms(asked), question_terms(prepared));
    let tagged = a.iter().any(|t| t.starts_with('~'));
    if a.is_empty() || b.is_empty() || (a.len() < 2 && !tagged) {
        return 0.0;
    }
    if !problems_in(asked).is_subset(&problems_in(prepared)) {
        return 0.0;
    }
    let shared = a.intersection(&b).count();
    if (shared as f64) < MIN_COVERAGE * a.len() as f64 {
        return 0.0;
    }
    2.0 * shared as f64 / (a.len() + b.len()) as f64
}

/// The prepared question that what Them asked matches best, with its score, when it reaches `min_score`.
pub fn best_prepared<'a>(asked: &str, prepared: impl IntoIterator<Item = &'a str>, min_score: f64) -> Option<(usize, f64)> {
    prepared
        .into_iter()
        .enumerate()
        .map(|(index, question)| (index, prepared_score(asked, question)))
        .filter(|(_, score)| *score >= min_score)
        .max_by(|a, b| a.1.total_cmp(&b.1).then(b.0.cmp(&a.0)))
}

/// Filler words in an answer (English, Roman Urdu and Urdu; the call report's list): "um", "uh", "like", "you know",
/// "matlab", "yaani"…
pub fn filler_count(text: &str) -> u32 {
    static FILLER_WORDS: LazyLock<HashSet<String>> =
        LazyLock::new(|| set(&["um", "umm", "uh", "uhh", "er", "erm", "ah", "hmm", "basically", "actually", "literally", "matlab", "yaani", "yani", "مطلب", "یعنی"]));
    static FILLER_PHRASES: LazyLock<Vec<Vec<String>>> = LazyLock::new(|| {
        ["you know", "i mean", "kind of", "sort of", "like i said"].iter().map(|p| normalize(p).split(' ').map(str::to_owned).collect()).collect()
    });
    let normalized = normalize(text);
    let all = words(&normalized);
    let single = all.iter().filter(|w| FILLER_WORDS.contains(**w)).count();
    let phrases: usize = FILLER_PHRASES.iter().map(|phrase| all.windows(phrase.len()).filter(|w| w.iter().zip(phrase).all(|(a, b)| *a == b)).count()).sum();
    u32::try_from(single + phrases).unwrap_or(u32::MAX)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_language_line_in_the_wrong_letters_is_named() {
        assert_eq!(language_line_problem("One month.\nUrdu: Woh notice period pooch rahi hain."), Some("urdu_not_in_urdu_script"));
        assert_eq!(language_line_problem("One month.\nArabic: He asks about the notice."), Some("arabic_not_in_arabic_script"));
        assert_eq!(language_line_problem("One month.\nRoman Urdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔"), Some("roman_urdu_in_urdu_script"));
        // Only letters count: the Urdu full stop alone is not Urdu script.
        assert_eq!(language_line_problem("One month.\nUrdu: Woh notice period pooch rahi hain۔"), Some("urdu_not_in_urdu_script"));
        for right in [
            "One month.\nUrdu: وہ نوٹس پیریڈ پوچھ رہی ہیں۔",
            "One month.\nUrdu: وہ notice period پوچھ رہی ہیں۔",
            "One month.\nRoman Urdu: Woh notice period pooch rahi hain.",
            "One month.\nRoman Urdu: Woh notice period pooch rahi hain۔",
            "One month.\nArabic: يسأل عن فترة الإشعار.",
            "One month.",
            "Urdu: 30",
        ] {
            assert_eq!(language_line_problem(right), None, "{right:?}");
        }
    }

    #[test]
    fn normalising_folds_scripts_and_punctuation() {
        assert_eq!(normalize("  What's  YOUR notice-period?? "), "what's your notice period ? ?");
        assert_eq!(normalize("كيف حالك؟"), normalize("کیف حالک?"));
        assert_eq!(normalize("مُحَمَّد"), "محمد");
        assert_eq!(normalize("It’s"), "it's");
    }

    #[test]
    fn english_questions_are_spotted() {
        for text in [
            "What is your notice period",
            "so how did you handle that",
            "Could you walk me through the design",
            "Tell me about yourself",
            "You worked with React before, right",
            "Any questions for us",
            "is that okay?",
            "Okay and when can you start",
        ] {
            assert!(looks_like_question(text), "{text}");
        }
    }

    #[test]
    fn urdu_questions_are_spotted_in_both_scripts() {
        for text in [
            "Aap ka experience kitna hai",
            "React mein aap ne kya kaam kiya",
            "kya aap kal available hain",
            "achha to aap kab join kar sakte hain",
            "کیا آپ کل آ سکتے ہیں",
            "آپ کی تنخواہ کی توقع کتنی ہے",
            "یہ پروجیکٹ کب ختم ہوگا",
            "آپ نے یہ کام کیوں چھوڑا",
            "اپنے بارے میں بتائیں",
        ] {
            assert!(looks_like_question(text), "{text}");
        }
    }

    #[test]
    fn arabic_questions_are_spotted() {
        for text in [
            "هل لديك خبرة في الإدارة",
            "كيف تتعامل مع ضغط العمل",
            "متى يمكنك البدء",
            "لماذا تركت وظيفتك",
            "ممكن تشرح لي المشروع",
            "شو رأيك بالعرض",
        ] {
            assert!(looks_like_question(text), "{text}");
        }
    }

    #[test]
    fn statements_are_not_questions() {
        for text in [
            "We will send you the contract tomorrow",
            "Our team is based in Dubai",
            "I think that works for us",
            "Thanks for joining today",
            "ہم آپ کو کل ای میل کریں گے",
            "Hum aap ko kal email karenge",
            "سنرسل لك العقد غدا",
            "",
            "um",
        ] {
            assert!(!looks_like_question(text), "{text}");
        }
    }

    #[test]
    fn backchannels_need_no_reply() {
        for text in ["Okay.", "mm-hmm", "Got it", "theek hai", "جی", "ٹھیک ہے", "تمام", "Thank you"] {
            assert!(is_backchannel(text), "{text}");
        }
        for text in ["Okay?", "Okay, and your salary expectation", "Sure, tell me more about it", ""] {
            assert!(!is_backchannel(text), "{text}");
        }
    }

    #[test]
    fn a_final_matches_its_partial_when_at_most_a_word_changed() {
        assert!(same_question("what is your notice period", "What is your notice period?"));
        assert!(same_question("what is your notice period", "what is your notice period then"));
        assert!(same_question("what's your notice period", "what is your notice period"));
        assert!(same_question("you don't use kotlin", "you do not use kotlin"));
        assert!(!same_question("what is your notice period", "what is your notice period and your expected salary"));
        assert!(!same_question("do you know rust", "do you know kotlin and swift"));
    }

    #[test]
    fn tech_checks_and_small_talk_are_known_and_real_questions_are_not() {
        for text in ["Can you hear me?", "hello, can you hear me now?", "Can you please hear me", "Are you able to hear me?", "Is my voice clear?",
            "Kya meri awaz aa rahi hai?", "Aap mujhe sun sakte hain?", "کیا میری آواز آ رہی ہے؟"] {
            assert_eq!(small_talk(text), Some(SmallTalk::HearMe), "{text}");
        }
        for text in ["Can you see my screen?", "Can everyone see my screen?", "Is my screen visible?", "Meri screen nazar aa rahi hai?"] {
            assert_eq!(small_talk(text), Some(SmallTalk::SeeScreen), "{text}");
        }
        for text in ["Hello?", "Hi everyone", "Good morning", "One second.", "Just a moment please", "Give me a sec", "Hold on",
            "Let me share my screen.", "Sorry about that", "Assalam o alaikum", "Ek minute", "ایک سیکنڈ"] {
            assert_eq!(small_talk(text), Some(SmallTalk::Other), "{text}");
        }
        for text in ["Can you hear me explain the design?", "What is your notice period?", "Can you see any risk in this plan?",
            "Hello, tell me about yourself", "How are you?", "Can you share your screen and walk me through it?",
            "Can you see it?", "Can you see my screen? Explain this code.", ""] {
            assert_eq!(small_talk(text), None, "{text}");
        }
    }

    #[test]
    fn token_estimates_follow_the_script() {
        assert_eq!(estimate_tokens(""), 0);
        assert_eq!(estimate_tokens("abcd"), 1);
        assert_eq!(estimate_tokens("abcde"), 2);
        assert_eq!(estimate_tokens("کیا"), 2);
    }

    #[test]
    fn phrases_match_whole_words() {
        let phrases = vec!["walk me through".to_owned(), "why".to_owned()];
        assert!(has_phrase("Can you walk me through it", &phrases));
        assert!(has_phrase("Why?", &phrases));
        assert!(!has_phrase("whyever not", &phrases));
    }

    #[test]
    fn a_question_matches_its_prepared_one_by_meaning_words_and_common_phrasings() {
        let prepared = ["Tell me about yourself.", "How big was your route?", "Why do you want this role?"];
        assert_eq!(best_prepared("Could you introduce yourself?", prepared, 0.6).map(|m| m.0), Some(0));
        assert_eq!(best_prepared("Walk me through your background", prepared, 0.6).map(|m| m.0), Some(0));
        assert_eq!(best_prepared("Apne baare mein batayen", prepared, 0.6).map(|m| m.0), Some(0));
        assert_eq!(best_prepared("So how big was the route?", prepared, 0.6).map(|m| m.0), Some(1));
        // Near misses: a problem the prepared question doesn't have, a single word, too little covered.
        assert_eq!(best_prepared("Payments are failing on live", ["When is payments live?"], 0.6), None);
        assert_eq!(best_prepared("Describe yourself in one word", prepared, 0.6), None);
        assert_eq!(best_prepared("Is the salary negotiable?", ["What is your expected salary?"], 0.6), None);
        assert_eq!(best_prepared("Salary?", ["What is your expected salary?"], 0.6), None);
        assert_eq!(best_prepared("How big was the route you covered last year in Lahore?", prepared, 0.6), None);
        assert_eq!(best_prepared("What is your notice period?", prepared, 0.6), None);
        assert_eq!(best_prepared("", prepared, 0.6), None);
        assert!((prepared_score("Tell me about yourself", "Tell me about yourself.") - 1.0).abs() < 1e-9);
    }

    #[test]
    fn fillers_are_counted_in_english_roman_urdu_and_urdu() {
        assert_eq!(filler_count("Um, I mean, I basically did sales, you know, matlab field sales"), 5);
        assert_eq!(filler_count("یعنی میں نے سیلز کی"), 1);
        assert_eq!(filler_count("I led the payments team."), 0);
    }
}

#[cfg(test)]
mod question_type_tests {
    use super::{QuestionType, question_type};

    #[test]
    fn the_hint_follows_the_question_s_words() {
        for (text, expected) in [
            ("Tell me about yourself.", Some(QuestionType::Intro)),
            ("Apne baare mein batayein", Some(QuestionType::Intro)),
            ("Tell me about a time you disagreed with your manager.", Some(QuestionType::Story)),
            ("What's the difference between props and state?", Some(QuestionType::Concept)),
            ("Queue kya hota hai?", Some(QuestionType::Concept)),
            ("How would you speed up a slow API endpoint?", Some(QuestionType::Design)),
            ("What's your notice period?", Some(QuestionType::Fact)),
            ("What is your notice", Some(QuestionType::Fact)),
            ("What is a race condition?", Some(QuestionType::Concept)),
            ("Have you worked with GraphQL?", Some(QuestionType::Fact)),
            ("Can you give us a quick update on the app?", Some(QuestionType::Update)),
            ("Hi Ali, can you hear me okay?", Some(QuestionType::Greeting)),
            ("We were thinking the blue one looks better overall to the team", None),
        ] {
            assert_eq!(question_type(text), expected, "{text}");
        }
    }
}

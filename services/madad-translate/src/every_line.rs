//! What a model gets that translates every finished line of a call, and not only a doubtful one. It is asked while ear 1's translation stands
//! there already, so it has one try, and no words that must stay.
//!
//! There are two questions, each measured on the same 800 lines (28 December 2026): the short one (data/every_line_question.json) for a
//! model of OpenAI, and the long one (data/every_line_question_long.json) for one of Anthropic. That one also has good examples behind
//! it, the same for every line, so the company may keep it for the next line, and it ends with a word against long thinking: with that
//! 92 of 100 lines were there within 2.5 s and not 77, with as many mistakes. Nobody who speaks Arabic or Urdu has read them yet.
//!
//! Into Urdu both have the owner's rules (`rules`): how a deposit, "agreed", a half hour and a clerk have to be said. They were measured on
//! 224 more lines, only in that direction (28 December 2026): 19 translations broke a rule before, with them 6 of the short question and
//! 1 of the long one. The mistakes in the meaning stayed as many. So two examples of the long one are others into Urdu, and only there.

use std::sync::LazyLock;

use madad_core::names::{NameIn, NameList};
use serde_json::Value;

use crate::lang::Lang;
use crate::request::{Who, has_forms, language, plain, rows_of, sides};
use crate::unsure::{RULE, Unsure};

/// How many lines before this one it sees.
pub const EVERY_LINE_BEFORE: usize = 6;
/// The most letters of a question, all its parts together: each line pays for them.
const MOST_LETTERS: usize = 6_000;

/// A line and who said it: never a name, only which of the two sides.
#[derive(Clone, Copy)]
pub struct Said<'a> {
    pub by: &'a str,
    pub text: &'a str,
}

/// What the model is told. The server may give another one than ours, to try a text without building anything.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Question {
    text: String,
    /// What else counts, by the language that it goes into: in the place `{rules}` of the text, with a line of its own.
    rules: Vec<(String, String)>,
    /// Another one for a translation into English.
    into_english: Option<String>,
    /// How the words have to be, by the language that they are in. Without a row it is the name of the language.
    into: Vec<(String, String)>,
    /// It also wants to know who is spoken to, and of both whether that is a man or a woman.
    to_whom: bool,
    /// What another one is told as well when our user has said that of one of them.
    when_known: Option<String>,
    /// And what it is told when nobody has.
    when_not_known: Option<String>,
    /// What stands in front of the examples, and they.
    examples: Option<(String, Vec<Example>)>,
    /// What stands behind all of it.
    last: Option<String>,
}

/// One sentence in three languages. A line in Arabic is spoken, its translation into Arabic is written.
#[derive(Debug, Clone, PartialEq, Eq)]
struct Example {
    who: Option<String>,
    en: String,
    ar_said: String,
    ar: String,
    ur: String,
    /// Only for a translation into one of these. Empty: for all.
    into: Vec<String>,
}

impl Example {
    fn read(row: &Value) -> Option<Self> {
        let words = |key: &str| row[key].as_str().filter(|words| !words.trim().is_empty()).map(str::to_string);
        let into = match &row["into"] {
            Value::Null => Vec::new(),
            into => into.as_array()?.iter().map(|lang| lang.as_str().map(str::to_string)).collect::<Option<_>>()?,
        };
        Some(Example { who: words("who"), en: words("en")?, ar_said: words("ar_said")?, ar: words("ar")?, ur: words("ur")?, into })
    }

    fn is_for(&self, to: Lang) -> bool {
        self.into.is_empty() || self.into.iter().any(|lang| Lang::of(lang) == Some(to))
    }

    /// `None`: a language that it does not have.
    fn row(&self, from: Lang, to: Lang) -> Option<String> {
        let said = match from {
            Lang::En => &self.en,
            Lang::Ar => &self.ar_said,
            Lang::Ur => &self.ur,
            Lang::UrLatn => return None,
        };
        let written = match to {
            Lang::En => &self.en,
            Lang::Ar => &self.ar,
            Lang::Ur => &self.ur,
            Lang::UrLatn => return None,
        };
        let who = self.who.as_ref().map(|who| format!("({who}) ")).unwrap_or_default();
        Some(format!("{who}{said}\n= {written}"))
    }
}

/// Our own two. Each is read once.
macro_rules! ours {
    ($file:literal) => {{
        static OURS: LazyLock<Question> =
            LazyLock::new(|| Question::read(&serde_json::from_str(include_str!($file)).unwrap_or_default()).expect("our own question has all its parts"));
        OURS.clone()
    }};
}

impl Question {
    pub fn short() -> Self {
        ours!("../data/every_line_question.json")
    }

    pub fn long() -> Self {
        ours!("../data/every_line_question_long.json")
    }

    /// `{"text", "into": {"ar": …}}`, and `"text_into_english"`, `"rules"` (as `into`), `"to_whom"`, `"when_known"`, `"when_not_known"`,
    /// `"examples"` and `"last"` when it has them. `None`: a part is missing or has no place in the text, or it is far too long.
    pub fn read(question: &Value) -> Option<Self> {
        let whole = |text: &Value| {
            let is_whole = |text: &&str| ["{from}", "{to}", "{into}", "<line>"].iter().all(|place| text.contains(place));
            text.as_str().filter(is_whole).map(str::to_string)
        };
        let text = whole(&question["text"])?;
        let into_english = match &question["text_into_english"] {
            Value::Null => None,
            text => Some(whole(text)?),
        };
        let by_language = |all: &Value| -> Option<Vec<(String, String)>> {
            let rows = all.as_object()?.iter();
            rows.map(|(lang, words)| Some((lang.clone(), words.as_str().filter(|words| !words.trim().is_empty())?.to_string()))).collect()
        };
        let into = by_language(&question["into"])?;
        let rules = match &question["rules"] {
            Value::Null => Vec::new(),
            rules => by_language(rules).filter(|_| text.contains("{rules}"))?,
        };
        let examples = match &question["examples"] {
            Value::Null => None,
            examples => Some((examples["about"].as_str()?.to_string(), examples["rows"].as_array()?.iter().map(Example::read).collect::<Option<Vec<_>>>()?)),
        };
        let more = |words: &Value| match words {
            Value::Null => Some(None),
            words => Some(Some(words.as_str().filter(|words| !words.trim().is_empty())?.to_string())),
        };
        let [when_known, when_not_known, last] = [more(&question["when_known"])?, more(&question["when_not_known"])?, more(&question["last"])?];
        let one = [Some(&text), into_english.as_ref(), when_known.as_ref(), when_not_known.as_ref(), last.as_ref()];
        let words = one.into_iter().flatten().chain(into.iter().chain(&rules).map(|(_, words)| words));
        let in_rows = examples.iter().flat_map(|(about, rows)| std::iter::once(about).chain(rows.iter().flat_map(|row| [&row.en, &row.ar_said, &row.ar, &row.ur])));
        let letters = words.chain(in_rows).map(|words| words.chars().count()).sum::<usize>();
        let to_whom = question["to_whom"] == true;
        (!into.is_empty() && letters <= MOST_LETTERS).then_some(Question { text, rules, into_english, into, to_whom, when_known, when_not_known, examples, last })
    }

    /// Whether [`text`] has to say who is spoken to, and whether the two are men or women. `is_known`: our user has said it of one of them.
    pub fn asks_who_they_are(&self, to: &str, is_known: bool) -> bool {
        self.to_whom || (is_known && self.of_the_two(to, true).is_some())
    }

    /// What a question without `to_whom` says of a man and a woman.
    fn of_the_two(&self, to: &str, is_known: bool) -> Option<&str> {
        let more = if is_known { &self.when_known } else { &self.when_not_known };
        more.as_deref().filter(|_| !self.to_whom && has_forms(to))
    }

    /// The part that is the same for every line of one side. `is_known`: as for [`Self::asks_who_they_are`].
    pub fn instruction(&self, from: &str, to: &str, is_known: bool) -> String {
        let row = |rows: &[(String, String)]| rows.iter().find(|(of, _)| Lang::of(of).is_some() && Lang::of(of) == Lang::of(to)).map(|(_, words)| words.clone());
        let into = row(&self.into).unwrap_or_else(|| language(to));
        let rules = row(&self.rules).map(|rules| rules + "\n").unwrap_or_default();
        let text = self.into_english.as_ref().filter(|_| Lang::of(to) == Some(Lang::En)).unwrap_or(&self.text);
        let told = text.replace("{rules}", &rules).replace("{into}", &into).replace("{from}", &language(from)).replace("{to}", &language(to));
        let examples = self.examples.as_ref().zip(Lang::of(from).zip(Lang::of(to))).and_then(|((about, rows), (from, to))| {
            let rows: Vec<String> = rows.iter().filter(|example| example.is_for(to)).map(|example| example.row(from, to)).collect::<Option<_>>()?;
            Some(format!("\n\n{about}\n{}", rows.join("\n")))
        });
        let last = self.last.as_ref().map(|last| format!("\n\n{last}"));
        let of_the_two = self.of_the_two(to, is_known).map(|more| format!("\n{more}"));
        told + &of_the_two.unwrap_or_default() + &examples.unwrap_or_default() + &last.unwrap_or_default()
    }
}

/// The part of this line. `to_whom`: who is spoken to, for a question that wants to know it ([`Question::asks_who_they_are`]); then it is
/// also said of both whether that is a man or a woman, or that nobody knows it. `before`: the lines before it, the oldest first; only the
/// last [`EVERY_LINE_BEFORE`] are taken.
pub fn text(who: Who<'_>, line: &str, to_whom: Option<Who<'_>>, before: &[Said<'_>], names: &[NameIn]) -> String {
    text_with(&Unsure::default(), who, line, to_whom, before, names)
}

/// [`text`] for a line with words that an ear is not sure of, or with a word nobody heard: the line has its marks, and what they mean
/// stands before it. Without a mark that fits the line it is [`text`], to the letter.
pub fn text_with(marks: &Unsure, who: Who<'_>, line: &str, to_whom: Option<Who<'_>>, before: &[Said<'_>], names: &[NameIn]) -> String {
    let marked = marks.mark(line);
    let rule = if marked.is_some() { format!("{RULE}\n") } else { String::new() };
    let line = marked.as_deref().unwrap_or(line);
    let last = &before[before.len().saturating_sub(EVERY_LINE_BEFORE)..];
    let before: Vec<String> = last.iter().map(|said| format!("{}: {}", plain(said.by), plain(said.text))).collect();
    let mut out = String::new();
    for (tag, rows) in [("before", before), ("names", rows_of(names))] {
        if !rows.is_empty() {
            out += &format!("<{tag}>\n{}\n</{tag}>\n", rows.join("\n"));
        }
    }
    let who = to_whom.map_or_else(|| format!("<speaker>{}</speaker>", plain(who.by)), |to| sides(who, to));
    out + &format!("{who}\n{rule}<line>\n{}\n</line>", plain(line))
}

// ---- its answer

/// Words of one region that no Arab from another one has to understand: the Gulf, Egypt, the Levant, the Maghreb.
const OF_ONE_REGION: &str = "وايد ربعي ربعنا ربعك ربعه شلون شلونك شنو وش ايش إيش باجر باچر الحين للحين دحين مو مب موب هب أبي ابي أبغى ابغى نبي نبغى \
    تبي تبغى تبون يبي يبغى يبيله تبيله شوي خوش زين زينة جذي چذي هني طرش بطرش نطرش يطرش عقب عقبها هالحين توه وياه وياكم وياك اللحين شفيك منو لين عيل \
    تحاتي طرشت طرشنا طرشوا طرشوه جم عايز عايزة عاوز عايزين ازاي إزاي دلوقتي كده ده فين بتاع بتاعة بتاعتي امتى إمتى النهارده النهاردة بكره برضه هلأ \
    هلق شو كتير بدي بدنا بدك بدكم بدو منيح ليك هيك هون لسا مشان بزاف واش ديال ديالنا دابا كاين غادي بغيت شحال";
/// How spoken verbs begin.
const SPOKEN: &str = "بياخذ بيوصل بنفتح بتكون بيكون بنرسل بنخلص بنشوف بيشوف بنحول بتوصل بنعطي بيعطي بنسوي";
const SPOKEN_WHOLE: &str = "نسوي نسوين نسو نسون تسوي تسوين تسو تسون";
/// The forms of "tum" and "tu".
const TUM: &str = "تم تمہیں تمہارا تمہاری تمہارے تجھے تیرا تیری تیرے بھیجو کرو بتاؤ آؤ جاؤ رکھو دیکھو سنو کہو لاؤ لکھو پوچھو بھیجوگے کروگے دکھاؤ بناؤ \
    لگاؤ کراؤ چھوڑو سمجھو بیٹھو پڑھو مانو مانگو خریدو بیچو";
const TUM_IN_TWO: [(&str, &str); 8] =
    [("دے", "دو"), ("کر", "دو"), ("لے", "لو"), ("بھیج", "دو"), ("بتا", "دو"), ("رکھ", "دو"), ("چھوڑ", "دو"), ("لے", "آؤ")];
/// Before "ہو": "you do", "you want". On their own they are polite too.
const BEFORE_HO: [&str; 6] = ["تے", "رہے", "سکتے", "چاہتے", "چکے", "گئے"];

/// Whether an answer has words that business people do not write to each other: of one region in Arabic, or a familiar "you" in Urdu. That is
/// only counted. Its numbers and names can be right, and what the engine that hears wrote for the line is wrong more often. A name of the
/// call may be such a word (زين, Zain).
pub fn is_off_style(answer: &str, to: &str, names: &NameList) -> bool {
    let named = names.find(answer, to);
    let is_named = |at: usize| named.iter().any(|name| name.how == "same" && (name.start..name.end).contains(&at));
    let answer: String = answer.chars().enumerate().map(|(at, c)| if is_named(at) { ' ' } else { c }).collect();
    let has = |list: &str, word: &str| list.split_whitespace().any(|one| one == word);
    match Lang::of(to) {
        Some(Lang::Ar) => {
            let bare: String = answer.chars().filter(|c| !matches!(c, '\u{64b}'..='\u{652}' | '\u{670}' | '\u{640}')).collect();
            bare.split(|c: char| !matches!(c, 'ء'..='ي' | 'چ')).filter(|word| !word.is_empty()).any(|word| {
                let and = word.strip_prefix(['و', 'ف']).filter(|rest| rest.chars().count() > 2);
                // "هالمرة" is "this time", "هالة" is a name.
                let this = word.strip_prefix("هال").is_some_and(|rest| rest.chars().count() > 2 && !["ة", "ات", "ك", "ا"].iter().any(|end| rest.starts_with(end)));
                has(OF_ONE_REGION, word)
                    || and.is_some_and(|rest| has(OF_ONE_REGION, rest))
                    || this
                    || has(SPOKEN_WHOLE, word)
                    || SPOKEN.split_whitespace().any(|begin| word.starts_with(begin))
            })
        }
        Some(Lang::Ur) => {
            let plain = answer.replace('ي', "ی").replace('ك', "ک");
            let words: Vec<&str> = plain.split(|c: char| !c.is_alphanumeric()).filter(|word| !word.is_empty()).collect();
            words.iter().any(|word| has(TUM, word))
                || words.windows(2).any(|two| {
                    TUM_IN_TWO.contains(&(two[0], two[1]))
                        || (two[1] == "گے" && two[0].ends_with('و') && two[0].chars().count() > 1)
                        || (two[1] == "ہو" && BEFORE_HO.iter().any(|end| two[0].ends_with(end)))
                })
        }
        _ => false,
    }
}

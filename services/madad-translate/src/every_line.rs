//! What a model gets that translates every finished line of a call, and not only a doubtful one. It is asked while ear 1's translation stands
//! there already, so it has one try, and no words that must stay. The question stands only in data/every_line_question.json.
//! Its words were measured on 600 lines, and of 400 of them the answers were read (27 December 2026).

use std::sync::LazyLock;

use madad_core::names::{NameIn, NameList};
use serde_json::Value;

use crate::lang::Lang;
use crate::request::{language, plain, rows_of};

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
    /// How the words have to be, by the language that they are in. Without a row it is the name of the language.
    into: Vec<(String, String)>,
}

impl Default for Question {
    fn default() -> Self {
        static OURS: LazyLock<Question> = LazyLock::new(|| {
            let ours = serde_json::from_str(include_str!("../data/every_line_question.json"));
            Question::read(&ours.unwrap_or_default()).expect("our own question has all its parts")
        });
        OURS.clone()
    }
}

impl Question {
    /// `{"text", "into": {"ar": …}}`. `None`: a part is missing, or it is far too long.
    pub fn read(question: &Value) -> Option<Self> {
        let text = question["text"].as_str()?;
        let rows = question["into"].as_object()?.iter();
        let into: Vec<(String, String)> = rows.map(|(lang, words)| Some((lang.clone(), words.as_str().filter(|words| !words.trim().is_empty())?.to_string()))).collect::<Option<_>>()?;
        let letters = text.chars().count() + into.iter().map(|(_, words)| words.chars().count()).sum::<usize>();
        let is_whole = ["{from}", "{to}", "{into}", "<line>"].iter().all(|place| text.contains(place));
        (is_whole && !into.is_empty() && letters <= MOST_LETTERS).then(|| Question { text: text.to_string(), into })
    }

    /// The part that is the same for every line of one side.
    pub fn instruction(&self, from: &str, to: &str) -> String {
        let row = |lang: &str| self.into.iter().find(|(of, _)| Lang::of(of).is_some() && Lang::of(of) == Lang::of(lang));
        let into = row(to).map_or_else(|| language(to), |(_, words)| words.clone());
        self.text.replace("{into}", &into).replace("{from}", &language(from)).replace("{to}", &language(to))
    }
}

/// The part of this line. `before`: the lines before it, the oldest first; only the last [`EVERY_LINE_BEFORE`] are taken.
pub fn text(line: Said<'_>, before: &[Said<'_>], names: &[NameIn]) -> String {
    let last = &before[before.len().saturating_sub(EVERY_LINE_BEFORE)..];
    let before: Vec<String> = last.iter().map(|said| format!("{}: {}", plain(said.by), plain(said.text))).collect();
    let mut out = String::new();
    for (tag, rows) in [("before", before), ("names", rows_of(names))] {
        if !rows.is_empty() {
            out += &format!("<{tag}>\n{}\n</{tag}>\n", rows.join("\n"));
        }
    }
    out + &format!("<speaker>{}</speaker>\n<line>\n{}\n</line>", plain(line.by), plain(line.text))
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

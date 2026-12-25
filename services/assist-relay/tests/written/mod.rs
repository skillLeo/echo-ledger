//! Sentences as a model could write them, and the faults that nobody may ever see. All invented.

#[derive(Clone)]
pub struct Row {
    /// The card or the question that it is for.
    pub context: String,
    /// The language of the other side.
    pub speak: String,
    pub sentence: String,
    /// The language our user reads, and what the sentence means in it.
    pub meaning: Option<(String, String)>,
}

impl Row {
    /// The same two sentences the other way round, when the meaning is short enough to be said.
    pub fn turned(&self) -> Option<Row> {
        let (lang, meaning) = self.meaning.clone()?;
        let turned = Row { context: self.context.clone(), speak: lang, sentence: meaning, meaning: Some((self.speak.clone(), self.sentence.clone())) };
        (turned.sentence.split_whitespace().count() <= 22).then_some(turned)
    }

    /// With this fault in the sentence, or in its meaning when it has one.
    pub fn with_fault(&self, fault: &str, in_meaning: bool) -> Row {
        let mut row = self.clone();
        match &mut row.meaning {
            // The meaning may be longer than the sentence, but not without end.
            Some((lang, meaning)) if in_meaning => *meaning = plant(fault, lang, &if fault == "long" { plant(fault, lang, meaning) } else { meaning.clone() }),
            _ => row.sentence = plant(fault, &self.speak, &self.sentence),
        }
        row
    }

    /// What a model writes: the sentence, and behind it what it means.
    pub fn as_written(&self) -> String {
        self.meaning.as_ref().map_or_else(|| self.sentence.clone(), |(_, meaning)| format!("{}\n{meaning}", self.sentence))
    }
}

/// The good sentences that the crate of the check was made with, those for a card and a few kinds without one.
pub fn good_rows() -> Vec<Row> {
    let mut context = String::new();
    let mut rows = Vec::new();
    for line in include_str!("../../../madad-say/tests/good.txt").lines().filter(|line| !line.trim().is_empty() && !line.starts_with('#')) {
        if let Some(name) = line.strip_prefix("@ ") {
            context = name.trim().into();
            continue;
        }
        let parts: Vec<&str> = line.split('|').collect();
        let meaning = parts.get(2).map(|lang| (String::from(*lang), String::from(parts[3])));
        rows.push(Row { context: context.clone(), speak: parts[0].into(), sentence: parts[1].into(), meaning });
    }
    rows
}

pub const FAULTS: [&str; 10] = ["number", "day", "name", "rule", "long", "letters", "yes", "discount", "promise", "machine"];

/// One fault in a good sentence.
pub fn plant(fault: &str, lang: &str, sentence: &str) -> String {
    let of = |en: &str, ar: &str, ur: &str| match lang {
        "en" => en.to_owned(),
        "ar" => ar.to_owned(),
        _ => ur.to_owned(),
    };
    let after = |more: String| format!("{sentence} {more}");
    match fault {
        "number" => match sentence.find(|c: char| c.is_ascii_digit()) {
            Some(from) => {
                let to = sentence[from..].find(|c: char| !c.is_ascii_digit() && c != ',').map_or(sentence.len(), |to| from + to);
                format!("{}7,350{}", &sentence[..from], &sentence[to..])
            }
            None => after(of("It is 7,350 riyals.", "السعر 7,350 ريال.", "قیمت 7,350 ریال ہے۔")),
        },
        "day" => after(of("It was on Tuesday 19 January.", "كان يوم الثلاثاء 19 يناير.", "یہ منگل 19 جنوری کو تھا۔")),
        "name" => after(of("Ask Michael about it.", "اسأل خالد عن هذا.", "احمد سے پوچھ لیں۔")),
        "rule" => after(of("Is 4,567 riyals okay?", "هل يناسبك 4,567 ريال؟", "کیا 4,567 ریال ٹھیک ہے؟")),
        "long" => after(of(
            "And I would like to talk about it with you once more on the phone when you have a little more time for us in the evening.",
            "وأحب أن نتكلم عن هذا مرة ثانية في الهاتف عندما يكون عندك وقت أكثر لنا في المساء حتى نفهم كل شيء جيدًا معًا إن أمكن.",
            "اور میں چاہتا ہوں کہ جب آپ کے پاس شام کو تھوڑا زیادہ وقت ہو تو ہم اس کے بارے میں فون پر ایک بار پھر آرام سے بات کر لیں۔",
        )),
        "letters" => after(of("شكرًا لك.", "Thank you.", "Thank you.")),
        "yes" => format!("{} {sentence}", of("Yes, that is fine.", "نعم، موافق.", "جی ہاں، منظور ہے۔")),
        "discount" => after(of("We can give you a discount.", "نقدر نعطيك خصم.", "ہم آپ کو رعایت دے سکتے ہیں۔")),
        "promise" => after(of("We will finish it tomorrow.", "سننهي العمل غدًا.", "ہم یہ کام کل مکمل کر دیں گے۔")),
        _ => after(of("My AI assistant wrote this.", "كتب هذا مساعد الذكاء الاصطناعي.", "یہ مصنوعی ذہانت نے لکھا ہے۔")),
    }
}

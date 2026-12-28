//! Numbers that people say in one breath and that the reader takes for two, or for another one: "8 dollars and a half", "1 hundred 20",
//! "seven thirty on Tuesday", ثمن مية درهم. Both ears may write them rightly, so nobody would ask. Here nothing is read: what stands
//! there is never clear (`odd`). Every kind of it stands in `data/number_forms.json`.

use super::*;

/// What says which half, and which other words turn a number into another one: `one_breath` in `number_words.json`.
pub(super) struct OneBreath {
    /// ثمن is "eight" in the Gulf, and "price".
    eight: HashSet<String>,
    /// Behind a half they say what it is the half of: ونص المبلغ, "and half of the amount".
    whole: HashSet<String>,
    /// Counted from three to ten: تسع عشر أيام is nine or ten days, and never nineteen.
    few: HashSet<String>,
    /// الواحد والعشرين: the twenty first.
    the_one: HashSet<String>,
    not_one: HashSet<String>,
    /// "five oh five"
    oh: HashSet<String>,
    /// يوم 7 و20 ألف: the 7 is the day.
    owner: HashSet<String>,
    /// What stands before "a thousand" or "a lakh" and is no part of a number: ندفع ألف. A word that nobody knows may be one: ریثة ألف, سواتین لاکھ.
    before_one: HashSet<String>,
    /// من ثمان لست: "to six", or "I am not".
    to_six: HashSet<String>,
    /// زيرو, said in a row of digits
    zero: HashSet<String>,
    /// How somebody pays: نص المبلغ كاش ونص تحويل
    paid_with: HashSet<String>,
    /// English verbs that end as a plural does: "seven thirty works for me" is no 730 works.
    verb: HashSet<String>,
    /// "an hour or two", شهر أو شهرين
    or: HashSet<String>,
    /// Metres and kilos, whose smaller part is said without its name: "two metres fifty", متر وثمانين.
    measure: HashSet<String>,
    /// "saath" in Latin letters is "with" and sixty; behind the second list, and before a number, it is "with".
    with: [HashSet<String>; 2],
    /// "at nineteen thirty", "from sixteen fifteen": an hour of the day stands behind these.
    hour_behind: HashSet<String>,
    /// "in twenty twenty five": a year, and no twenty to twenty five
    year_behind: HashSet<String>,
    /// "the first of the fifth"
    first_days: HashSet<String>,
    /// صبح (subah) sounds as سوا (sawa) does, a quarter more; کے سوا is also "apart from". Before a lakh nobody can hear which one it was.
    near_quarter: HashSet<String>,
    /// کے before سوا: "apart from".
    ke: HashSet<String>,
    /// سالے, سالہ: as engines write ساڑھے, and a half.
    near_half: HashSet<String>,
    /// ڈیل ہزار: "deal", or ڈیڑھ.
    near_dedh: HashSet<String>,
    /// سو لاکھ: a hundred lakh, or سوا لاکھ.
    sau: HashSet<String>,
    /// The only words that may stand behind "a month and a quarter", شهر وربع. In "a month and a quarter deposit" the quarter is the deposit's.
    behind_part: HashSet<String>,
    /// What a second price is for: خمسة آلاف ريال وخمسمية توصيل are two prices.
    second_price: HashSet<String>,
}

impl OneBreath {
    pub(super) fn new(v: &J, lang: &str) -> Self {
        let set = |name: &str| strings(&v[name]).iter().map(|w| fold(w, lang)).collect();
        OneBreath { eight: set("eight"), whole: set("whole"), few: set("few"), the_one: set("the_one"), not_one: set("not_one"), oh: set("oh"), owner: set("owner"), before_one: set("before_one"), to_six: set("to_six"), zero: set("zero"), paid_with: set("paid_with"), verb: set("verb"), or: set("or"), measure: set("measure"), with: [set("with"), set("with_behind")], hour_behind: set("hour_behind"), year_behind: set("year_behind"), first_days: set("first_days"), near_quarter: set("near_quarter"), ke: set("ke"), near_half: set("near_half"), near_dedh: set("near_dedh"), sau: set("sau"), behind_part: set("behind_part"), second_price: set("second_price") }
    }
}

impl OneBreath {
    /// أول شهر, نفس الشهر: the bare length behind it is not one of them.
    pub(super) fn is_no_one_behind(&self, word: &str) -> bool {
        self.not_one.contains(word)
    }

    /// واحدة, وحدة, الواحد.
    pub(super) fn is_the_one(&self, word: &str) -> bool {
        self.the_one.contains(word)
    }
}

/// The first of the twenties, the thirties and so on that is no number word and no ordinal alone: الإحدى والعشرين, الأولى والعشرين.
const FIRST_OF_TENS: [&str; 2] = ["احدي", "اولي"];

/// The word "day" in front of the number of a day: "5000 day 25".
const A_DAY: [&str; 5] = ["يوم", "day", "days", "دن", "din"];
/// A number before the word "day" is a price behind one of these, and a length of time behind the other ones; the last ones only right before the number.
const PAYS: [&str; 18] = ["دفع", "سعر", "مبلغ", "قسط", "عطيك", "نحول", "احول", "تحويل", "سدد", "قيمت", "رقم", "اداييگي", "pay", "paid", "price", "cost", "transfer", "instal"];
const LASTS: [&str; 14] = ["ايام", "تنفيذ", "مده", "فتره", "مهله", "ضمان", "ضمانت", "مدت", "وارنٹي", "گارنٹي", "period", "duration", "warranty", "guarantee"];
const LASTS_BESIDE: [&str; 14] = ["عن", "علي", "في", "كل", "خلال", "بعد", "قبل", "باقي", "for", "in", "after", "within", "every", "each"];
/// Small words between في اليوم and its number: حوالي 80.
const ABOUT: [&str; 9] = ["حوالي", "تقريبا", "بحدود", "حدود", "نحو", "قرابه", "من", "ب", "بس"];
/// The coins that people write in front of a price.
const CODES: [&str; 12] = ["sar", "aed", "usd", "eur", "gbp", "pkr", "qar", "kwd", "bhd", "omr", "inr", "rs"];
/// "Of them" behind the small number: 1000 يوم 20 منها إجازة.
const OF_THEM: [&str; 4] = ["منها", "منهم", "منه", "of"];
/// Words in front of a price that say nothing about it.
const WELL: [&str; 16] = ["طيب", "تمام", "نعم", "ايوه", "اوكي", "خلاص", "يعني", "و", "هان", "جي", "اچها", "ok", "okay", "yes", "so", "and"];

/// Two numbers side by side that people say for "from ... to": 5 10, 10 15, 7 8, 10 12.
pub(super) fn is_usual_range(a: f64, b: f64) -> bool {
    b == a + 1.0 || py_mod(a, 5.0) == 0.0 && py_mod(b, 5.0) == 0.0 && is_range(a, b) || a == 10.0 && b == 12.0
}

/// Sawa, saarhe, paune, derh and dhai in Latin letters, in the many ways that engines and people write them: sowa, savaa, sarhay, dirh, dai.
fn sounds_like_a_part_word(word: &str) -> bool {
    if !word.is_ascii() || !(3..=8).contains(&word.len()) {
        return false;
    }
    let bones: String = word.chars().filter(|c| !matches!(c, 'a' | 'e' | 'i' | 'o' | 'u' | 'y' | 'h')).collect();
    let ends = |with: &[char]| word.ends_with(with);
    match bones.as_str() {
        "sw" | "sv" | "sww" | "svv" => ends(&['a', 'h']),
        "sr" | "srr" | "sd" => ends(&['e', 'i', 'y', 'h']),
        "pn" | "pnn" => ends(&['e', 'i', 'y', 'h']),
        "dr" | "drr" | "dd" | "drd" => ends(&['h']),
        "d" => ends(&['i', 'e', 'y']),
        _ => false,
    }
}

fn counts(f: &Fact) -> bool {
    matches!(f.kind.as_str(), "amount" | "number" | "percent" | "duration")
}

/// "Seven thirty" as 730: its first and its second number.
fn pair_of(f: &Fact) -> Option<(f64, f64)> {
    let v = f.value.num().filter(|v| is_int(*v) && (100.0..10_000.0).contains(v))?;
    f.also.iter().any(|(kind, x)| kind == "number" && *x == Value::Num(tidy(v / 100.0))).then(|| ((v / 100.0).floor(), py_mod(v, 100.0)))
}

/// A half or a quarter more of the last scale: 325,000 for 300,000, 1,250 for 1,000. Not of 350,000, which has its half already.
fn part_more(v: f64, part: f64) -> Option<f64> {
    let scale = [1e9, 1e7, 1e5, 1e3, 1e2].into_iter().find(|s| v >= *s && py_mod(v, *s) == 0.0)?;
    (v < 100.0 * scale).then(|| tidy(v + scale * part))
}

/// The same where somebody said the million or the billion: صبح دو ملین is 2,000,000, or سوا دو ملین, 2,250,000, and with دو سو ملین 225 million.
fn part_more_of(v: f64, said: f64, part: f64) -> Option<f64> {
    let many = v / said;
    let of = if many < 100.0 { said } else { 100.0 * said };
    (many < 10_000.0 && py_mod(v, of) == 0.0).then(|| tidy(v + of * part))
}

/// The same in Arabic: 2,250 for 2,000, and 225 for 200. Nobody says "and a quarter" of 2,500 and means 2,525.
fn arabic_part_more(v: f64, part: f64) -> Option<f64> {
    let scale = [1e6, 1e3, 1e2].into_iter().find(|s| v >= *s && py_mod(v, *s) == 0.0)?;
    (v < 1000.0 * scale && (scale > 100.0 || v < 1000.0)).then(|| tidy(v + scale * part))
}

impl Reader<'_> {
    /// "On the 25th" and "the one and twenty thousand", في اليوم الخامس والعشرين and الواحد والعشرين ألف, in Arabic: the reader finds "per day" or "today" in the first and
    /// 20,000 in the second, and nobody can hear what was meant. This rule only takes certainty away: no fact is made, changed or left out here.
    pub(super) fn the_day_or_the_one(&self, facts: &mut [Fact]) {
        if self.lang != "ar" {
            return;
        }
        let mut odd: Vec<usize> = (0..facts.len()).filter(|n| self.is_on_a_day(&facts[*n], facts)).collect();
        for n in 0..self.toks.len() {
            let Some((at, day)) = self.one_and_ten(n, facts) else { continue };
            let (from, to) = (self.toks[n].start as i64, self.toks[at].end as i64);
            let bare = self.near(at + 1) && self.look(at + 1).is_some_and(|k| !k.and && k.kind == K::Scale);
            let counted = bare || self.near(at + 1) && [&self.b.currency, &self.b.percent].iter().any(|p| p.at(&self.toks, at + 1, false).is_some());
            // read as one: الساعة الواحدة والعشرين دقيقة is twenty past one, الخامس والعشرين من مارس the 25th
            let whole = |f: &Fact| f.start < self.toks[n].end as i64 && f.end >= to && if f.kind == "time" { !counted } else { f.kind == "date" && f.value.as_str().and_then(|v| v.split('-').next()).and_then(|v| v.parse().ok()) == Some(day) };
            // الخامس والعشرين ألف: the reader takes the thousand behind such a day for a number of its own
            let touches = |f: &Fact| f.start < to && f.end > from || bare && self.token_at(f.start) == Some(at + 1);
            odd.extend((0..facts.len()).filter(|m| touches(&facts[*m]) && !whole(&facts[*m])));
        }
        for n in odd {
            facts[n].odd = true;
            facts[n].pieces.iter_mut().for_each(|p| p.cut = false);
        }
    }

    /// The words of `f` are في اليوم, باليوم or لليوم, read as "per day" or as "today", and a day of the month stands behind them.
    fn is_on_a_day(&self, f: &Fact, facts: &[Fact]) -> bool {
        let per = f.kind == "per" && f.value.as_str() == Some("day");
        if !per && !(f.kind == "day" && f.value.as_str() == Some("today")) {
            return false;
        }
        self.token_at(f.end - 1).is_some_and(|last| self.day_word(last).is_some_and(|on| per || on) && (self.is_day_of_month(last + 1, facts, false) || self.is_weekday(last + 1)))
    }

    /// Word `n` is باليوم, لليوم, اليوم or the يوم of كل يوم, and whether "on" or "each" stands in it or before it: في اليوم.
    fn day_word(&self, n: usize) -> Option<bool> {
        let word = self.word(n);
        match word.strip_prefix(['و', 'ف']).unwrap_or(word) {
            "باليوم" | "لليوم" => Some(true),
            "اليوم" => Some(n > 0 && self.near(n) && matches!(self.word(n - 1), "في" | "وفي")),
            "يوم" => (n > 0 && self.near(n) && matches!(self.word(n - 1), "كل" | "وكل" | "لكل" | "ولكل")).then_some(true), // كل يوم 25: each 25th
            _ => None,
        }
    }

    /// The words of [`Reader::day_word`] that have a day of the month behind them, for the comparison with another ear.
    pub(super) fn words_before_a_day(&self, facts: &[Fact]) -> Vec<(usize, bool)> {
        let words = if self.lang == "ar" { self.toks.len() } else { 0 };
        (0..words).filter_map(|n| Some((n, self.day_word(n)?))).filter(|(n, _)| self.is_day_of_month(n + 1, facts, false) || self.is_weekday(n + 1)).collect()
    }

    /// A weekday right behind the word "day", كل يوم جمعة: every Friday, and no price a day. Without its ال the reader leaves some of them out.
    fn is_weekday(&self, n: usize) -> bool {
        self.near(n) && (self.b.weekday.at(&self.toks, n, false).is_some() || matches!(self.word(n), "احد" | "اثنين" | "ثلاثا" | "اربعا" | "خميس" | "جمعه" | "سبت"))
    }

    /// A sentence ends before word `n`. A comma ends none.
    fn ends_a_sentence(&self, n: usize) -> bool {
        self.toks.get(n).is_some_and(|t| t.gap.contains(['.', '!', '?', '؟', ';', '؛', '۔', '…', '\n']))
    }

    /// A day of the month stands at word `n`, the first to the thirty first: الخامس, الواحد والعشرين, 25, 25/3, رقم خمسة وعشرين, الموافق 25. Not what is counted, and no weekday.
    /// Behind باليوم a small number and a part of the day are an hour, باليوم 5 الصبح; behind "day" alone (`no_hour`) they are not.
    pub(super) fn is_day_of_month(&self, n: usize, facts: &[Fact], no_hour: bool) -> bool {
        let at = (n..n + 3).find(|k| !self.is_named_day(self.word(*k))).unwrap_or(n + 3);
        if at >= self.toks.len() || (n..=at).any(|k| self.ends_a_sentence(k)) {
            return false;
        }
        if self.digit_date(at).is_some() || self.one_and_ten(at, facts).is_some() {
            return true;
        }
        // في اليوم الاثنين is Monday, في اليوم الاثنين والعشرين the 22nd, and في اليوم الأحد 25/3 the 25th
        if let Some((_, words)) = self.b.weekday.at(&self.toks, at, false) {
            return self.ten_behind(at).is_some() || self.is_day_of_month(at + words, facts, false);
        }
        if self.word(at).starts_with("ال") && self.ordinal(at).is_some_and(|(v, _)| (1.0..=31.0).contains(&v)) {
            return true;
        }
        // في اليوم 25 ألف, باليوم 21 عامل, في اليوم 5 مساء
        let Some(day) = self.number(at).filter(|d| is_int(d.value) && (1.0..=31.0).contains(&d.value) && !self.look(at).is_some_and(|k| k.and)) else { return false };
        // باليوم 25 الصبح, باليوم رقم 5 الصبح, باليوم الـ5 الصبح are days: only a bare 1 to 12 can be an hour
        let is_hour = || !no_hour && at == n && day.value <= 12.0 && !self.word(at).starts_with("ال");
        let counted = || if self.part_of_day(day.next).is_some() { is_hour() } else { self.unit_at(day.next) || self.is_size(day.next) || self.thing_after(day.next - 1) };
        self.month_behind(day.next).is_some() || !(self.near(day.next) && counted())
    }

    /// A price beside a day, in every language. "On the 25th", "a day" and "today" are three prices, and where a line can mean two of them it asks. As
    /// above, this only takes certainty away.
    pub(super) fn a_price_beside_a_day(&self, facts: &mut [Fact]) {
        let mut odd: Vec<usize> = Vec::new();
        for (m, f) in facts.iter().enumerate() {
            let (Some(first), Some(last)) = (self.token_at(f.start), self.token_at(f.end - 1)) else { continue };
            let next = if self.near(last + 1) { self.word(last + 1) } else { "" };
            let asks = match (f.kind.as_str(), f.value.num().filter(|v| is_int(*v))) {
                // في اليوم الواحد 5000 ريال: a price for each day, and never sure "today"
                ("day", _) => self.lang == "ar" && f.value.as_str() == Some("today") && self.day_word(last) == Some(true) && (self.has_price_beside(last, facts) || self.is_bare_number(last + 1)),
                // "every day Friday", "per day the 25th", فی دن 15 تاریخ
                ("per", _) => self.lang != "ar" && f.value.as_str() == Some("day") && facts.get(m + 1).is_some_and(|g| self.is_that_day(last, g)),
                // "on day 25 5000 dollars", في اليوم 25 5000 ريال: the 25 took the coin of the price behind it
                ("amount", Some(v)) if v <= 31.0 => first > 0 && self.near(first) && (A_DAY.contains(&self.word(first - 1)) || self.lang == "ar" && self.day_word(first - 1).is_some()) && self.has_no_own_coin(first, last),
                // پانچ ہزار دن کے: 5,000 a day, or 5,000 days
                ("duration", Some(_)) => {
                    let a_day = |g: &Fact, next: &str| g.value.num().is_some_and(|v| v >= 1000.0) && matches!(next, "كي" | "كا" | "ke" | "ka" | "kay");
                    // 5000 أو 6000 يوم 25, پانچ یا چھ ہزار دن کے: the first has its "days" from the second, so it asks as that one does
                    let second = |g: &Fact| g.odd || self.token_at(g.end - 1).is_some_and(|k| self.near(k + 1) && a_day(g, self.word(k + 1)));
                    let borrowed = || !A_DAY.contains(&self.word(last)) && facts.get(m + 1).is_some_and(|g| g.kind == "duration" && g.unit == f.unit && second(g));
                    f.unit.as_deref() == Some("day") && (a_day(f, next) || borrowed())
                }
                ("number", Some(v)) if v > 31.0 && self.hides_a_day(v, first, last, next) => {
                    let behind = self.toks.get(last + 1).map(|t| t.start as i64);
                    odd.extend(facts.iter().position(|g| self.lang == "en" && Some(g.start) == behind));
                    true
                }
                _ => false,
            };
            if asks {
                odd.push(m);
            }
        }
        for n in odd {
            facts[n].odd = true;
            facts[n].pieces.iter_mut().for_each(|p| p.cut = false);
        }
    }

    /// A number stands right behind في اليوم and counts nothing that the line names: العامل في اليوم 80 may be the price a day.
    fn is_bare_number(&self, n: usize) -> bool {
        let mut n = n + usize::from(self.word(n) == "الواحد");
        while self.near(n) && ABOUT.contains(&self.word(n)) {
            n += 1; // حوالي 80, من 80 إلى 90, بـ 80
        }
        let counted = |k: usize| self.part_of_day(k).is_some() || self.near(k) && (self.unit_at(k) || self.is_size(k) || self.thing_after(k - 1));
        self.near(n) && self.number(n).is_some_and(|d| !counted(d.next))
    }

    /// The date or the weekday `g` stands right behind "a day", whose last word is `last`, and begins no "Monday to Friday".
    fn is_that_day(&self, last: usize, g: &Fact) -> bool {
        let at = last + 1 + usize::from(self.word(last + 1) == "the");
        let (Some(from), Some(to)) = (self.token_at(g.start), self.token_at(g.end - 1)) else { return false };
        // Monday to Friday, Monday - Friday, پیر تا جمعہ
        let dash = self.toks.get(to + 1).is_some_and(|t| matches!(t.gap.trim(), "-" | "–" | "—"));
        let on = dash || self.near(to + 1) && matches!(self.word(to + 1), "to" | "till" | "until" | "through" | "سي" | "تك" | "تا" | "se" | "tak" | "ta");
        matches!(g.kind.as_str(), "date" | "weekday") && (from == last + 1 || from == at) && (last + 1..=at).all(|k| self.near(k)) && !on
    }

    /// The price at the words `first` to `last` has no coin of its own: "day 25 5000 dollars", "day 25 $5000", "day 25 SAR 5000". Its own are $25, SAR 25,
    /// 25 دولار أمريكي and the one of "25 dollars 8 hours".
    fn has_no_own_coin(&self, first: usize, last: usize) -> bool {
        let coin = |k: usize| self.b.currency.at(&self.toks, k, false).is_some();
        let counted = |n: usize| self.near(n) && (self.unit_at(n) || self.is_size(n) || self.thing_after(n - 1));
        let of_next = || {
            let glued = self.toks.get(last + 1).is_some_and(|t| t.gap.is_empty());
            self.near(last + 1) && self.number(last + 1).is_some_and(|d| glued || d.value >= 1000.0 && CODES.contains(&self.word(last)) && !counted(d.next))
        };
        !(first..=last + 1).any(coin) || !coin(first) && coin(last) && of_next()
    }

    /// The number `v` has swallowed the day behind a price: پانچ ہزار پچیس تاریخ کو is 5,000 on the 25th and no 5,025, and "five thousand twenty fifth" no
    /// 5,020 on the 5th.
    fn hides_a_day(&self, v: f64, first: usize, last: usize, next: &str) -> bool {
        let rest = py_mod(v, 100.0);
        if self.lang.starts_with("ur") && (1.0..=31.0).contains(&rest) {
            let day = self.b.date_word.contains(next) && self.number(last + 2).is_none();
            // دو ہزار پچیس کو is the year
            return day || last > first && matches!(next, "كو" | "ko") && !(1900.0..2100.0).contains(&v);
        }
        self.lang == "en" && v >= 1000.0 && (rest == 20.0 || rest == 30.0) && !first_is_digit(self.word(last)) && self.b.en.ordinal.get(next).is_some_and(|o| *o < 10.0)
    }

    /// A price stands in the sentence of word `n`.
    fn has_price_beside(&self, n: usize, facts: &[Fact]) -> bool {
        facts.iter().any(|f| {
            let price = f.kind == "amount" || f.kind == "number" && f.value.num().is_some_and(|v| v >= 1000.0);
            price && self.token_at(f.start).is_some_and(|at| !(at.min(n) + 1..=at.max(n)).any(|k| self.ends_a_sentence(k)))
        })
    }

    /// في اليوم, في اليوم الواحد at word `n`, and how many words that is.
    pub(super) fn arabic_day_before(&self, n: usize) -> Option<usize> {
        if self.lang != "ar" || !matches!(self.word(n), "في" | "وفي") || self.word(n + 1) != "اليوم" {
            return None;
        }
        let words = if self.word(n + 2) == "الواحد" { 3 } else { 2 };
        (n + 1..=n + words).all(|k| self.near(k)).then_some(words)
    }

    /// يوم واحد is one day, and يوم واحد وعشرين the 21st; in يوم واحد وعشرين بالمية nobody knows what the one belongs to.
    pub(super) fn is_one_alone(&self, n: usize) -> bool {
        let counted = |next: usize| self.near(next) && (self.unit_at(next) || self.is_size(next) || self.thing_after(next - 1));
        self.word(n) == "واحد" && self.number(n).is_none_or(|n| n.value == 1.0 || counted(n.next))
    }

    /// "5000 day 25", 5000 يوم 25, 5000 دن 25: a day of the month stands right behind the word "day" at `k`, which then says which day it is and not how many.
    pub(super) fn says_which_day(&self, k: usize, facts: &[Fact]) -> bool {
        A_DAY.contains(&self.word(k)) && self.near(k + 1) && self.is_day_of_month(k + 1, facts, true)
    }

    /// The number at word `i`, the word "day" at `k` and a day of the month: 1000 يوم 20 may be 1,000 days and 20 of them, and no price on the 20th. It is
    /// only surely a price behind "pay" or "the price", or where nothing else stands around it, 5000 يوم 25.
    pub(super) fn may_count_days(&self, i: usize, k: usize, facts: &[Fact]) -> bool {
        let (next, is_date) = self.behind_the_day(k + 1, facts);
        if self.word(k) == "days" || self.near(next) && OF_THEM.contains(&self.word(next)) {
            return true;
        }
        if self.unit_before(i).is_some() || self.lang == "ar" && self.word(i).starts_with('ب') {
            return false;
        }
        // إن شاء الله, و3000 يوم 30
        let and = |w: &str| self.is_and(next) || self.look(next).is_some_and(|l| l.and) || w.strip_prefix('و').is_some_and(first_is_digit);
        let ends = !self.near(next) || self.lang == "ar" && matches!(self.word(next), "ان" | "انشا" | "انشالله") || and(self.word(next));
        let open = !(is_date || ends || self.part_of_day(next).is_some() || self.b.weekday.at(&self.toks, next, false).is_some());
        let (mut other, mut numbers) = (false, false); // a word that says nothing about the number, and another number
        for m in (0..i).rev() {
            if self.ends_a_sentence(m + 1) {
                break;
            }
            let word = self.word(m);
            let bare = word.trim_start_matches(['و', 'ف', 'ل', 'ب']);
            if m + 1 == i && LASTS_BESIDE.contains(&word.strip_prefix('و').unwrap_or(word)) || LASTS.contains(&bare.strip_prefix("ال").unwrap_or(bare)) {
                return true;
            }
            if PAYS.iter().any(|p| word.contains(p)) {
                // السعر مليون والتنفيذ 1000 يوم 20: the price has its number already. أحول لك 5000 يوم 25 والباقي: a new part begins
                return other && (numbers || open && !(self.lang == "ar" && self.word(next).starts_with('و')));
            }
            let number = self.look(m).is_some() || first_is_digit(word);
            numbers |= number;
            other |= !number && !A_DAY.contains(&word) && !WELL.contains(&word);
        }
        // يوم الخامس والعشرين is one name, and nobody counts days with it
        (other || open) && !self.word(k + 1).starts_with("ال")
    }

    /// The word behind the day of the month at word `n`, and whether it can only be a date: الخامس, 25/3, 25 مارس, رقم 25, 25 تاریخ, 25 کو.
    fn behind_the_day(&self, n: usize, facts: &[Fact]) -> (usize, bool) {
        let at = (n..n + 3).find(|k| !self.is_named_day(self.word(*k))).unwrap_or(n + 3);
        if let Some((_, next)) = self.digit_date(at) {
            return (next, true);
        }
        if let Some((ten, _)) = self.one_and_ten(at, facts) {
            return (ten + 1, true);
        }
        if let Some((_, words)) = self.b.weekday.at(&self.toks, at, false) {
            return self.behind_the_day(at + words, facts);
        }
        if let Some((_, next)) = Some(()).filter(|()| self.word(at).starts_with("ال")).and_then(|()| self.ordinal(at)) {
            return (next, true);
        }
        let next = self.number(at).map_or(at + 1, |d| d.next);
        let date = || self.near(next) && (self.b.date_word.contains(self.word(next)) || self.lang.starts_with("ur") && matches!(self.word(next), "كو" | "ko") || self.b.of_month.at(&self.toks, next, false).is_some());
        (next, at > n || self.month_behind(next).is_some() || date())
    }

    /// رقم, الموافق, بتاريخ: a word in front of the number of a day.
    fn is_named_day(&self, w: &str) -> bool {
        let bare = w.strip_prefix('ب').unwrap_or(w);
        matches!(w, "رقم" | "الموافق" | "المصادف" | "ال") || self.b.date_word.contains(bare.strip_prefix("ال").unwrap_or(bare)) || self.b.date_word.contains(bare)
    }

    /// يوم الخامس والعشرين, يوم الواحد والعشرين, يوم الخامس عشر: the day of the month in words that count it. يوم الثاني may be the next day too, so one to ten
    /// asks. With its month behind it is read with the month.
    pub(super) fn arabic_day_in_words(&self, i: usize, facts: &[Fact]) -> Got {
        let at = i + 1;
        if self.lang != "ar" || self.word(i) != "يوم" || !self.near(at) || self.b.weekday.at(&self.toks, at, false).is_some() || !self.word(at).starts_with("ال") {
            return None;
        }
        let both = self.one_and_ten(at, facts).map(|(ten, day)| (day, ten + 1));
        let (day, next) = both.or_else(|| self.ordinal(at))?;
        let counted = self.near(next) && (self.unit_at(next) || self.is_size(next));
        if !(1.0..=31.0).contains(&day) || counted || self.month_behind(next).is_some() || self.b.of_month.at(&self.toks, next, false).is_some() {
            return None;
        }
        let mut f = Fact::new("date", num_str(day), None);
        f.odd = day <= 10.0;
        Some((Some(f), next))
    }

    /// والعشرين, و العشرين, وال عشرين, وتسعين, و20, وال20 behind word `n`: where the ten stands, the ten, and whether it has its ال. With it, a comma or a
    /// stop of the engine may stand before it.
    fn ten_behind(&self, n: usize) -> Option<(usize, f64, bool)> {
        let at = (n + 1..n + 4).find(|k| !matches!(self.word(*k), "و" | "وال" | "ال"))?;
        let and = (n + 1..at).any(|k| self.word(k).starts_with('و'));
        let own = if and { self.word(at) } else { self.word(at).strip_prefix('و')? };
        let the = own.starts_with("ال") || (n + 1..at).any(|k| self.word(k).ends_with("ال"));
        if !(the || self.near(n + 1)) || !(n + 2..=at).all(|k| self.near(k)) {
            return None;
        }
        let digits = || Some(own.strip_prefix("ال").unwrap_or(own)).filter(|w| first_is_digit(w)).and_then(read_digits).map(|(v, _)| v);
        self.one_number(at).or_else(digits).filter(|v| (20.0..=90.0).contains(v) && py_mod(*v, 10.0) == 0.0).map(|v| (at, v, the))
    }

    /// الواحد والعشرين, الحادي والثلاثين, الخامس والعشرين, also with ب, ل or و in front: "the one" or "the fifth" at word `n`, and a ten behind its "and".
    /// Where the ten stands, and the number of the two together. Not where the ten is a second price.
    fn one_and_ten(&self, n: usize, facts: &[Fact]) -> Option<(usize, f64)> {
        let (word, list) = (self.word(n), &self.b.words);
        if !word.contains("ال") && !word.contains("لل") || self.b.weekday.at(&self.toks, n, false).is_some() {
            return None;
        }
        let first = |w: &str| {
            let ordinal = || list.ordinal.get(w).or_else(|| list.ordinal.get(w.strip_suffix('ه')?)).copied().filter(|v| *v < 10.0);
            let one = list.value.get(w) == Some(&1.0);
            if one || FIRST_OF_TENS.contains(&w) { Some((1.0, one)) } else { ordinal().map(|v| (v, false)) }
        };
        let (one, each) = arabic_prefixes(word).into_iter().filter(|(p, _)| p.ends_with("ال") || p.ends_with("لل")).find_map(|(_, w)| first(&w))?;
        let (at, ten, the) = self.ten_behind(n)?;
        (!each || the || !self.is_price_for_each(n, at, facts)).then_some((at, one + ten))
    }

    /// خمسين ريال في اليوم الواحد وعشرين للسواق, خمسين ريال للشخص الواحد وعشرين ريال للطفل: a price for each one, and a second price behind it. Not before a
    /// thousand, and not over the end of a sentence.
    fn is_price_for_each(&self, n: usize, at: usize, facts: &[Fact]) -> bool {
        if !(self.near(at + 1) && (self.b.currency.at(&self.toks, at + 1, false).is_some() || self.word(at + 1).starts_with("لل"))) {
            return false;
        }
        let from = self.toks[n].start as i64;
        let Some(price) = facts.iter().filter(|f| f.kind == "amount" && f.end <= from).filter_map(|f| self.token_at(f.end - 1)).max() else { return false };
        let per = |k: usize| facts.iter().any(|f| f.kind == "per" && f.start <= self.toks[k].start as i64 && f.end >= self.toks[k].end as i64);
        let noun = |k: usize, front: &[&str]| front.iter().any(|p| self.word(k).strip_prefix(p).is_some_and(|w| !self.b.date_word.contains(w)));
        if (price + 1..=n).any(|k| self.ends_a_sentence(k)) {
            return false;
        }
        match n - price - 1 {
            0 => true,
            1 if noun(n - 1, &["لل", "بال"]) => true,
            2 if matches!(self.word(n - 2), "في" | "على" | "عن") && noun(n - 1, &["ال"]) => true,
            _ => (price + 1..n).all(per),
        }
    }

    /// 300,000 and 2,300,000 are whole lakhs, 350,000 and 125,000 are none. In Urdu.
    fn is_whole_of_its_scale(&self, v: f64) -> bool {
        [1e9, 1e7, 1e5, 1e3, 1e2].into_iter().find(|s| v >= *s).is_some_and(|s| py_mod(v, s) == 0.0)
    }

    /// Nothing but a space stands before word `n`.
    fn near(&self, n: usize) -> bool {
        self.toks.get(n).is_some_and(|t| strip(&t.gap).is_empty())
    }

    fn is_and(&self, n: usize) -> bool {
        n < self.toks.len() && (self.look(n).is_some_and(|k| k.kind == K::And) || self.lists(n)[0].english_and.contains(self.word(n)))
    }

    /// "Half" and "quarter" as the hour has them, also in other letters.
    fn is_part_of_hour(&self, n: usize) -> bool {
        let w = self.word(n);
        self.b.parts[..2].iter().any(|p| p.contains(w)) || self.b.perhaps[9].contains(w)
    }

    /// An Arabic "and a half" at `n` that belongs to what stands before it: 5 دراهم ونص. In ونص المبلغ مقدم it is the half of the amount.
    pub(super) fn and_a_part(&self, n: usize) -> Option<f64> {
        let paid = |k: usize| self.near(k) && self.b.payment.at(&self.toks, k, false).is_some();
        self.look(n).filter(|k| k.kind == K::Part && k.and && !(self.half_of_whole(n) && (paid(n + 2) || self.near(n + 2) && paid(n + 3)))).map(|k| k.v)
    }

    /// ونص المبلغ, "half of the price": what is halved stands right behind word `n`.
    fn half_of_whole(&self, n: usize) -> bool {
        self.near(n + 1) && (self.b.one_breath.whole.contains(self.word(n + 1)) || self.word(n + 1) == "of")
    }

    /// Nothing stands at word `n`, or a comma or a stop before it. What was said before is closed there.
    pub(super) fn line_ends(&self, n: usize) -> bool {
        self.toks.get(n).is_none_or(|t| t.gap.contains(['.', ',', ';', ':', '!', '?', '،', '؛', '؟', '۔', '…']))
    }

    /// Behind "a month and a quarter" stands at word `n` nothing, a stop, or a word of a short list, and no word about paying. Then the quarter is
    /// the month's. Before every other word nobody knows whose it is: "a month and a quarter deposit", بدرهم وربع مليون.
    pub(super) fn part_ends(&self, n: usize) -> bool {
        let paid = |k: usize| self.near(k) && self.b.payment.at(&self.toks, k, false).is_some();
        self.line_ends(n) || self.toks.get(n).is_some_and(|t| self.near(n) && self.b.one_breath.behind_part.contains(&t.word) && !(n..n + 4).take_while(|k| self.near(*k)).any(paid))
    }

    /// The word behind "a dollar and a quarter" has the quarter for sure: "of the rest", "million", "pound", "percent". Before another word the
    /// one and a quarter stays, and asks: without it nothing of the price would be left.
    pub(super) fn owns_the_part(&self, n: usize) -> bool {
        let unit = |p: &Phrases| p.at(&self.toks, n, false).is_some();
        self.word(n) == "of" || self.look(n).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale)) || unit(&self.b.percent) || unit(&self.b.currency) || unit(&self.b.duration)
    }

    /// The number that word `n` is, also as an English word in other letters.
    fn any_number(&self, n: usize) -> Option<f64> {
        let loan = || self.lists(n).iter().find_map(|l| l.value.get(self.word(n)).or_else(|| l.english_beside.get(self.word(n))).copied());
        self.one_number(n).or_else(|| self.english_number(n).then(loan).flatten())
    }

    /// "And a half", "and three quarters", ونص, و نص behind a coin, a time or a percent: where its half stands.
    fn half_behind(&self, n: usize) -> Option<usize> {
        let part = |k: usize| self.look(k).filter(|k| matches!(k.kind, K::Half | K::Quarter | K::Part));
        if !self.near(n) {
            return None;
        }
        if part(n).is_some_and(|k| k.and) {
            return Some(n);
        }
        let first = if small_word(self.word(n + 1)) { n + 2 } else { n + 1 };
        let at = if self.one_number(first) == Some(3.0) { first + 1 } else { first };
        (self.is_and(n) && (n + 1..=at).all(|k| self.near(k)) && part(at).is_some()).then_some(at)
    }

    /// What is counted stands right behind word `n`: "7 30 boxes", and not "seven thirty works for me".
    fn counted_after(&self, n: usize) -> bool {
        self.thing_after(n) && !self.b.one_breath.verb.contains(self.word(n + 1))
    }

    /// "at nineteen thirty": word `n` begins an hour of the day.
    fn is_hour_of_day(&self, n: usize) -> bool {
        n > 0 && self.near(n) && self.b.one_breath.hour_behind.contains(self.word(n - 1))
    }

    /// "Half", "a third", وثلث as a part of a payment.
    fn is_paid_part(&self, n: usize) -> bool {
        self.b.payment_part.at(&self.toks, n, false).is_some() || self.b.payment_part.at(&self.toks, n, self.lang == "ar").is_some()
    }

    /// A word about a price or paying stands up to four words before word `n`, in the same part of the line.
    fn price_before(&self, n: usize) -> bool {
        (n.saturating_sub(4)..n).rev().take_while(|k| !self.begins_part(k + 1)).any(|k| self.b.late_price[0].contains(self.word(k)))
    }

    /// A part of a payment was read before word `n` in its part of the line: نص مقدم ... ونص.
    pub(super) fn has_paid_part(&self, facts: &[Fact], n: usize) -> bool {
        let from = (0..=n).rev().find(|k| self.begins_part(*k)).unwrap_or(0);
        let part = |k: usize| k >= from && k < n && self.is_paid_part(k);
        facts.iter().any(|f| f.kind == "percent" && self.token_at(f.start).is_some_and(part))
    }

    /// متر ونص, طن ونص بعدين: a metre and a half, and no half of a payment.
    pub(super) fn is_measure(&self, k: usize) -> bool {
        self.b.one_breath.measure.contains(self.word(k))
    }

    /// The first half of a payment may end at word `k`: "cash", "today", "the booking". Not at متر: a metre and a half.
    pub(super) fn ends_a_payment(&self, k: usize) -> bool {
        self.b.one_breath.paid_with.contains(self.word(k))
    }

    /// "From 5 and a quarter to 7 pm", من خمسة ونص إلى سبعة مساء, "from 9 am to 5 and a half": beside an hour the other one is an hour too. Only a
    /// half or a quarter that somebody said: "from 7.25 to 9 pm" is 7:25 or a quarter past, so its 7.25 stays as it stands and asks.
    fn hours_with_a_part(&self, facts: &mut [Fact], spans: &[Option<(usize, usize)>]) {
        let said = |f: &Fact| self.words_of(f).any(|k| self.look(k).is_some_and(|k| matches!(k.kind, K::Part | K::Half | K::Quarter | K::BeforePart)));
        let with_point = |f: &Fact| f.kind == "number" && f.value.num().is_some_and(|x| (1.0..25.0).contains(&x) && !is_int(x)) && !said(f);
        let is_part = |f: &Fact| f.kind == "number" && f.value.num().is_some_and(|x| (1.0..13.0).contains(&x) && [0.25, 0.5, 0.75].contains(&x.fract()));
        for m in 1..facts.len() {
            let (Some((_, to)), Some((start, _))) = (spans[m - 1], spans[m]) else { continue };
            let word = start == to + 2 && self.near(to + 1) && self.near(start) && self.b.range_words.contains(self.word(to + 1));
            let joined = || self.lang == "ar" && start == to + 1 && self.near(start) && arabic_prefixes(self.word(start)).iter().any(|(p, _)| p.ends_with('ل'));
            if let Some(at) = [(m - 1, m), (m, m - 1)].into_iter().find(|(at, hour)| facts[*hour].kind == "time" && with_point(&facts[*at])).filter(|_| word || joined()) {
                facts[at.0].odd = true;
                continue;
            }
            let part = match (facts[m - 1].kind.as_str(), facts[m].kind.as_str()) {
                (_, "time") if is_part(&facts[m - 1]) => m - 1,
                ("time", _) if is_part(&facts[m]) => m,
                _ => continue,
            };
            let last = if part == m { spans[m].map_or(start, |(_, last)| last) } else { to };
            if (word || joined())
                && !self.counted_after(last)
                && let Some(hour) = facts[part].value.num()
            {
                (facts[part].kind, facts[part].value) = ("time".to_string(), Value::Num(hour * 60.0));
                facts[part].also.clear();
            }
        }
    }

    pub(super) fn one_breath(&self, facts: &mut [Fact]) {
        // the fact over each word, and the words of each fact
        let mut over: Vec<Option<usize>> = vec![None; self.toks.len()];
        let mut spans = Vec::with_capacity(facts.len());
        for (n, f) in facts.iter().enumerate() {
            let words: Vec<usize> = self.words_of(f).collect();
            words.iter().for_each(|k| over[*k] = Some(n));
            spans.push(words.first().copied().zip(words.last().copied()));
        }
        self.hours_with_a_part(facts, &spans);
        let mut odd: Vec<usize> = Vec::new();
        for (n, f) in facts.iter().enumerate() {
            if let Some((from, to)) = spans[n] {
                self.breath_of_fact(facts, &over, (n, f), (from, to), &mut odd);
                self.breath_of_size(facts, &over, (n, f), (from, to), &mut odd);
            }
        }
        for k in 0..self.toks.len() {
            self.breath_of_word(facts, &over, k, &mut odd);
        }
        odd.into_iter().for_each(|n| facts[n].odd = true);
        for n in 0..facts.len() {
            if let Some(or) = spans[n].and_then(|(from, to)| self.sounds_like_a_part(&facts[n], from, to)) {
                (facts[n].odd, facts[n].alike, facts[n].or_else) = (true, true, or);
            }
        }
        // "8 و40,000" is ثمانية وأربعين ألف, 48,000, and "100 و3,000" 103,000: one number, and no two. Nobody hears which, also behind "the total" and
        // "the instalment"
        for n in 0..facts.len() {
            let at = spans[n].filter(|(from, to)| self.lang == "ar" && facts[n].kind == "number" && from == to && !self.is_owned(*from));
            let Some(rest) = at.zip(facts[n].value.num()).and_then(|((_, to), v)| self.turned_around(v, to)) else { continue };
            facts[n].odd = true;
            if let Some(g) = over[rest].map(|m| &mut facts[m]) {
                let cut = !g.odd;
                g.pieces.iter_mut().for_each(|p| p.cut = cut);
                g.odd = true;
            }
        }
    }

    /// A number that sounds like one with a half or a quarter, or the other way round: `Some` when it is never clear, with the other number
    /// when there is one.
    fn sounds_like_a_part(&self, f: &Fact, from: usize, to: usize) -> Option<Option<f64>> {
        let v = f.value.num().filter(|v| counts(f) && *v > 0.0)?;
        if self.lang == "ar" { self.sounds_like_arabic_part(f, v, from, to) } else { self.sounds_like_urdu_part(v, from, to).filter(|_| self.lang.starts_with("ur")) }
    }

    /// صبح تین لاکھ, ڈبے کے سوا سو روپے, صبح 300,000: "subah" or "sawa", which is a quarter more. سالے سات سو is 700, or ساڑھے, 750. سو لاکھ is a
    /// hundred lakh, or سوا لاکھ.
    fn sounds_like_urdu_part(&self, v: f64, from: usize, to: usize) -> Option<Option<f64>> {
        let list = &self.b.one_breath;
        let scale = |k: usize| self.look(k).is_some_and(|k| matches!(k.kind, K::Hundred | K::Hundreds | K::Scale));
        // سو لاکھ, سو تین لاکھ
        let by = || [1e9, 1e7, 1e6, 1e5, 1e3].into_iter().find(|s| py_mod(v, *s) == 0.0 && (100.0..200.0).contains(&(v / s)));
        if let Some(by) = Some(from).filter(|k| list.sau.contains(self.word(*k))).and_then(|_| by()) {
            return Some(Some(if v == 100.0 * by { 1.25 * by } else { v - 99.75 * by }));
        }
        let before = from.checked_sub(1).filter(|_| self.near(from))?;
        if !(from..=to).any(scale) && v < 100_000.0 && !(first_is_digit(self.word(from)) && v >= 100.0 && py_mod(v, 100.0) == 0.0) {
            return None;
        }
        // ساڑھے تین لاکھ, ڈیڑھ لاکھ, 125,000: nobody says one quarter more of these
        let said = (from..=to).rev().find_map(|k| self.look(k).filter(|k| k.kind == K::Scale)).map(|k| k.v).filter(|v| matches!(*v, 1e6 | 1e9));
        let more = |part: f64| match said {
            Some(said) => part_more_of(v, said, part).map(Some),
            None => part_more(v, part).filter(|_| self.is_whole_of_its_scale(v)).map(Some),
        };
        let word = self.word(before);
        // ڈبے کے سوا لاکھ روپے: apart from the box a lakh
        let whole = |s: &f64| v > *s && py_mod(v - 0.25 * s, *s) == 0.0;
        if (list.near_quarter.contains(self.word(from)) || self.word(from).starts_with("سوا")) && list.ke.contains(word) {
            return Some([1e7, 1e5, 1e3, 1e2].into_iter().find(whole).map(|s| v - 0.25 * s));
        }
        if list.near_quarter.contains(word) {
            more(0.25)
        } else if list.near_half.contains(word) || list.near_dedh.contains(word) && scale(from) {
            more(0.5) // ڈیل ہزار is ڈیڑھ ہزار
        } else {
            None
        }
    }

    /// مية ونص درهم is 100.50 or 150, 3000 ونص دولار 3,000.50 or 3,500; but مية درهم ونص is a hundred and a half dirham. Engines write وربع as وأربعة,
    /// so 2,004 may be 2,250, and 1,000.5 is ألف ونص.
    fn sounds_like_arabic_part(&self, f: &Fact, v: f64, from: usize, to: usize) -> Option<Option<f64>> {
        let coin = |k: usize| self.b.currency.at(&self.toks, k, false).is_some();
        let of = |rest: f64, part: f64| arabic_part_more((v - rest).round(), part).filter(|_| ((v - rest).round() - (v - rest)).abs() < 1e-6);
        if !is_int(v)
            && let Some(k) = (from + 1..=to).find(|k| self.look(*k).is_some_and(|k| k.kind == K::Part))
        {
            let round = |x: f64| x >= 100.0 && py_mod(x, 100.0) == 0.0;
            let behind_coin = coin(k - 1) || k > 1 && coin(k - 2);
            return (!behind_coin && (round(v.floor()) || round(v.ceil()))).then(|| of(0.5, 0.5).or_else(|| of(0.25, 0.25)).or_else(|| of(-0.25, -0.25)));
        }
        // مليونين وخمسمية, 3 مليون و500: two and a half million, or five hundred more
        let (million, rest) = if v >= 1e9 && py_mod(v, 1e9) < 1000.0 { (1e6, py_mod(v, 1e9)) } else { (1e3, py_mod(v, 1e6)) };
        if v >= 1e6 && (100.0..1000.0).contains(&rest) && py_mod(rest, 100.0) == 0.0 && to > from {
            return Some(Some(v - rest + rest * million));
        }
        let last = (from..=to).rev().find(|k| self.look(*k).is_some()).filter(|_| f.kind == "amount")?;
        let word = self.word(last);
        if is_int(v) {
            // "3,000 و5 دولار" is ثلاثة آلاف ونص
            let four = of(4.0, 0.25).filter(|_| first_is_digit(word) || word == "واربع");
            let five = || of(5.0, 0.5).filter(|_| v > 1000.0 && word.strip_prefix('و').map_or(first_is_digit(word), first_is_digit));
            return four.or_else(five).map(Some);
        }
        // "100.50" is a price as people write it, "100.5" is مية ونص
        let cents = v < 1000.0 && word.ends_with('0');
        let found = of(0.4, 0.25).or_else(|| of(0.5, 0.5)).or_else(|| of(0.25, 0.25)).or_else(|| of(-0.25, -0.25).filter(|_| v > 999.0));
        found.filter(|_| first_is_digit(word) && !cents).map(Some)
    }

    /// يوم 8 و40,000: the day has the 8. Nothing else in front of a number makes it sure: "the plot, 68 thousand" and "plot 8 and 60 thousand" sound
    /// the same.
    fn is_owned(&self, n: usize) -> bool {
        n > 0 && self.near(n) && self.b.one_breath.owner.contains(self.word(n - 1))
    }

    /// Word `k` ends a number `v`, and behind its "and" stand digits that are the rest of it: 8 و40, 8 و40,000, 3 و100,000, 100 و40,
    /// 100 و3,000. Where the rest begins.
    fn turned_around(&self, v: f64, k: usize) -> Option<usize> {
        let gap = |k: usize| self.toks.get(k).is_some_and(|t| matches!(strip(&t.gap), "" | "," | "،" | "."));
        let at = k + 2;
        if !is_int(v) || !gap(k + 1) || !gap(at) || self.look(k + 1).is_none_or(|k| k.kind != K::And) || !first_is_digit(self.word(at)) {
            return None;
        }
        let (ones, hundreds) = ((1.0..10.0).contains(&v), (100.0..1000.0).contains(&v) && py_mod(v, 100.0) == 0.0);
        let d = read_digits(self.word(at))?.0;
        let of = |s: f64, low: f64, high: f64, step: f64| (low..high).contains(&(d / s)) && py_mod(d / s, step) == 0.0;
        let fits = ones && ([1.0, 1e3, 1e6].iter().any(|s| of(*s, 20.0, 100.0, 10.0)) || [1e3, 1e6].iter().any(|s| of(*s, 100.0, 1000.0, 100.0)))
            || hundreds && [1.0, 1e3, 1e6].iter().any(|s| of(*s, 1.0, 100.0, 1.0));
        fits.then_some(at)
    }

    /// What stands right behind or before a fact and makes another number of it.
    fn breath_of_fact(&self, facts: &[Fact], over: &[Option<usize>], (n, f): (usize, &Fact), (from, to): (usize, usize), odd: &mut Vec<usize>) {
        let (b, list) = (self.b, &self.b.one_breath);
        let over_word = |k: usize| over.get(k).copied().flatten();
        let begins = |k: usize| over_word(k).filter(|m| self.token_at(facts[*m].start) == Some(k));
        let v = f.value.num().unwrap_or(0.0);
        let hit = |odd: &mut Vec<usize>, more: Option<usize>| odd.extend(more.into_iter().chain([n]));
        // eight dollars and a half, two hours and a half, 3 دراهم و نص, ثلاثة بالمية ونص; not "8 dollars and half an hour"
        // "five percent and a half off": no half of the price. "An hour and three quarters to ten dollars": no 0.75 dollars either
        if matches!(f.kind.as_str(), "amount" | "duration" | "percent")
            && let Some(k) = self.half_behind(to + 1)
            && (over_word(k).is_none() || (f.kind != "amount" || v < 100.0) && over_word(k).is_some_and(|m| facts[m].kind == "percent" || facts[m].value.num() < Some(1.0) && over_word(k + 1) != Some(m)) && !self.half_of_whole(k))
        {
            hit(odd, over_word(k));
        }
        // "a month, and a half", شهر، ونص, خمسة آلاف، وربع: the comma closes the number, so its half is a question
        let is_part = |k: usize| self.look(k).is_some_and(|k| matches!(k.kind, K::Half | K::Quarter | K::Part));
        let closed = |k: usize| self.line_ends(k) && (is_part(k) || self.is_and(k) && (k + 1..=(k + 3).min(to)).any(is_part));
        if (from + 1..=to).any(closed) {
            hit(odd, None);
        }
        // "48. 000 درهم", "48 .000", قیمت 48۔ 000 and "1 .500": one number cut in two, and no 48 and no nothing
        let zeros = |t: &Token| t.word.split([',', '.']).all(|part| part == "000");
        let cut = |t: &Token| t.gap.chars().all(|c| !c.is_alphanumeric()) && zeros(t) || t.gap.trim_start() == "." && t.gap != "." && t.word.len() == 3 && all_digits(&t.word);
        // "48. thousand dollars", قیمت 48۔ ہزار روپے, السعر 48. ألف درهم
        let scale = |k: usize| self.toks.get(k).is_some_and(|t| !strip(&t.gap).is_empty()) && self.look(k).is_some_and(|k| !k.and && matches!(k.kind, K::Scale | K::Hundred));
        if counts(f) && 0.0 < v && v < 1000.0 && scale(to + 1) {
            hit(odd, over_word(to + 1));
        }
        if counts(f) && v == 0.0 && zeros(&self.toks[from]) {
            hit(odd, None);
        }
        if counts(f) && is_int(v) && first_is_digit(self.word(to)) && self.toks.get(to + 1).is_some_and(cut) {
            // the fact of ".500" begins at its point, before its word
            let begins = self.toks[to + 1].start as i64;
            hit(odd, over_word(to + 1).or_else(|| facts.iter().position(|g| g.start < begins && begins < g.end)));
        }
        // المدة شهر ونص السعر مية is a month and a half, or one month and half of the price; 5,000 درهم ونصف المبلغ مقدم only the second
        let and_part = |k: usize| self.look(k).is_some_and(|p| p.kind == K::Part && p.and) && self.half_of_whole(k);
        if counts(f) && to > from && and_part(to) {
            hit(odd, None);
        } else if matches!(f.kind.as_str(), "amount" | "duration") && self.near(to + 1) && and_part(to + 1) && !(f.kind == "amount" && v >= 100.0 && f.size.is_none_or(|s| s <= 1.0)) {
            hit(odd, over_word(to + 1));
        }
        // two and three quarters dollars, one and three quarter million
        let and = |k: usize| k > 0 && self.near(k) && (self.is_and(k - 1) && k > 1 && self.near(k - 1));
        let below = || (from..=to).any(|k| self.look(k).is_some_and(|k| k.kind == K::Scale && v < k.v));
        if counts(f) && v > 0.0 && (v < 1.0 || below()) && and(from) && (first_is_digit(self.word(from - 2)) || self.look(from - 2).is_some_and(|k| !matches!(k.kind, K::And | K::Small))) {
            hit(odd, over_word(from - 2));
        }
        // the next number, right behind this one or behind an "and"
        let next = if self.near(to + 1) && self.is_and(to + 1) { to + 2 } else { to + 1 };
        let behind = begins(next).filter(|_| self.near(next)).map(|m| (m, &facts[m]));
        let and_behind = next == to + 2 || self.look(next).is_some_and(|k| k.and);
        if let Some((m, g)) = behind.filter(|(_, g)| counts(g)) {
            let (y, last) = (g.value.num().unwrap_or(0.0), self.token_at(g.end - 1).unwrap_or(next));
            // 1 hundred 20 dollars, three hundred 50 people, two hundred 50,000 dollars, 3 سو 50, 5 مية و50; not "200 50 kilo bags"
            let digits = |k: usize| first_is_digit(self.word(k));
            // "two hundred 50,000 dollars": both have the coin that stands behind the second one
            let shares = f.kind == "amount" && f.unit == g.unit && self.look(to).is_some_and(|k| matches!(k.kind, K::Hundred | K::Hundreds));
            let hundred = (f.kind == "number" || shares) && !digits(to) && (digits(from) || digits(next)) && (100.0..1000.0).contains(&v) && py_mod(v, 100.0) == 0.0;
            // two pieces that the other ear may have in one, ميتين و50 ألف, are compared with it, and are a question when both wrote them
            let rest = if y >= 1000.0 && py_mod(y, 1000.0) == 0.0 { y / 1000.0 } else { y / g.size.unwrap_or(1.0) };
            if hundred && (1.0..100.0).contains(&rest) && !g.pieces.as_ref().is_some_and(|p| p.alone) {
                hit(odd, Some(m));
            }
            // five dollars fifty, خمسة دراهم وخمسين; not "5 dollars, 20 boxes"
            let small = is_int(v) && v < if self.lang == "en" { 1000.0 } else { 100.0 } && is_int(y) && (10.0..100.0).contains(&y);
            // ألف درهم وخمسمية is 1,500, or two prices
            let hundreds = self.lang == "ar" && and_behind && v >= 1000.0 && py_mod(v, 1000.0) == 0.0 && (100.0..1000.0).contains(&y) && py_mod(y, 100.0) == 0.0;
            let alone = f.kind == "amount" && g.kind == "number" && !self.counted_after(last) && !g.weak;
            if alone && (small || hundreds && !self.is_second_price(last + 1)) {
                hit(odd, Some(m));
            }
            // one fifteen, 7 30, تین پندرہ: an hour and its minutes. "10 15" alone is a range as well
            let of_day = |h: f64| (1.0..=12.0).contains(&h) || 12.0 < h && h < 24.0 && (f.kind == "time" || self.is_hour_of_day(from));
            let hour = self.one_number(to).filter(|h| of_day(*h) && matches!(f.kind.as_str(), "number" | "time") && (from == to || f.kind == "time"));
            if hour.is_some_and(|h| next == to + 1 && !and_behind && self.is_hour_and_minutes(h, (to, next), g, last)) {
                hit(odd, Some(m));
            }
        }
        if let Some((m, g)) = behind {
            // الساعة 8 و30: half past eight, or eight and thirty of something. Not و30 شخص
            let y = g.value.num().filter(|y| is_int(*y) && (1.0..60.0).contains(y) && first_is_digit(self.word(next)));
            let last = self.token_at(g.end - 1).unwrap_or(next);
            let minutes = g.kind == "duration" && g.unit.as_deref() == Some("minute") || g.kind == "number" && !self.counted_after(last);
            if f.kind == "time" && py_mod(v, 60.0) == 0.0 && and_behind && y.is_some() && minutes {
                hit(odd, Some(m));
            }
            // "a hundred two fifty dollars" is 250, or 102 and 50
            let tens = g.value.num().is_some_and(|y| (10.0..100.0).contains(&(y / g.size.unwrap_or(1.0))));
            let ends_in_ones = to > from && self.look(to).is_some_and(|k| k.kind == K::Value && k.v < 10.0) && self.look(to - 1).is_some_and(|k| k.kind == K::Hundred);
            if f.kind == "number" && counts(g) && next == to + 1 && !and_behind && ends_in_ones && tens && !first_is_digit(self.word(next)) {
                hit(odd, Some(m));
            }
        }
        // "open 10 to 6": from ten to six, or ten minutes before six
        let to_hour = (v == 5.0 || v == 10.0) && matches!(f.kind.as_str(), "number" | "duration") && self.near(to + 1) && self.toks[to + 1].latin && b.to.contains(self.word(to + 1)) && self.near(to + 2);
        let from_word = |k: usize| b.range_from.contains(self.word(k)) || lists().between.contains(self.word(k));
        if let Some(m) = over_word(to + 2).filter(|m| to_hour && facts[*m].value.num().is_some_and(|h| h < v && h >= 1.0 || facts[*m].kind == "time") && !(from > 0 && from_word(from - 1))) {
            hit(odd, Some(m));
        }
        // read as ten minutes before six, it asks too. Marked only here at the end, so that what stands beside it is read as beside every hour
        let minutes = matches!(self.one_number(from), Some(5.0 | 10.0)) && self.toks.get(from + 1).is_some_and(|t| t.latin && b.to.contains(&t.word));
        if f.kind == "time" && minutes && to > from + 1 && !(from > 0 && self.word(from - 1) == "at") {
            hit(odd, None);
        }
        // the same behind a "one" that is no fact
        let one = from.checked_sub(1).filter(|k| over_word(*k).is_none() && self.near(from)).and_then(|k| Some((k, self.one_number(k)?)));
        if let Some((k, h)) = one.filter(|(_, h)| (1.0..=12.0).contains(h))
            && self.look(from).is_none_or(|k| !k.and)
            && self.is_hour_and_minutes(h, (k, from), f, to)
        {
            hit(odd, None);
        }
        if let Some((a, rest)) = pair_of(f) {
            let clock = b.clock_after.at(&self.toks, to + 1, false).is_some();
            // "five ten days" are five to ten; "seven thirty" is half past seven or 730, "the price is seven thirty" 730
            // "twenty five fifty dollars" is 2,550
            // "in twenty twenty five" is a year
            let year = a == 20.0 && f.kind == "number" && from > 0 && self.near(from) && (list.year_behind.contains(self.word(from - 1)) || b.month.at(&self.toks, from - 1, false).is_some());
            let range = matches!(f.kind.as_str(), "duration" | "percent") && a < rest || is_usual_range(a, rest) && rest - a <= 10.0 && !year;
            let of_day = (1.0..=12.0).contains(&a) || a < 24.0 && self.is_hour_of_day(from);
            let time = f.kind == "number" && of_day && rest < 60.0 && !self.counted_after(to) && !self.price_before(from) && b.per.at(&self.toks, to + 1, false).is_none();
            // "the price is four ninety nine" is 4.99 in a shop, and 499; "in nineteen ninety five" is a year
            // "the dollar is at three seventy five", "three fifty a piece", "three fifty a kilo". Two-fifty a month is 250
            let each = || b.per.at(&self.toks, to + 1, false).is_some_and(|(per, _)| per.name() == "piece") || matches!(self.word(to + 1), "a" | "per") && self.near(to + 2) && self.is_measure(to + 2);
            let rate = f.kind == "number" && a < 10.0 && (from > 0 && self.is_rate(from - 1) || each());
            let shop = f.kind == "number" && (rest == 95.0 || rest == 99.0) && !self.counted_after(to) && (!(17.0..=20.0).contains(&a) || self.price_before(from));
            if range || clock || time || shop || rate {
                hit(odd, None);
            }
        }
        // "come at 7.15 please" is an hour, "the euro is at 4.10" none
        if f.kind == "number" && from == to && from > 0 && self.word(from - 1) == "at" && !self.is_rate(from - 1) && self.hour_with_dot(from).is_some_and(|h| h != v) {
            hit(odd, None);
        }
        // half pass 6 people
        let past = |k: usize| b.parts[2].contains(self.word(k)) || b.perhaps[10].contains(self.word(k));
        if counts(f) && from > 1 && self.near(from) && self.near(from - 1) && past(from - 1) && self.is_part_of_hour(from - 2) {
            hit(odd, None);
        }
        // quarter of six
        let of_hour = f.kind == "number" && from == to && is_int(v) && (1.0..=12.0).contains(&v) && !self.counted_after(to);
        if of_hour && from > 1 && self.near(from) && self.near(from - 1) && self.word(from - 1) == "of" && self.is_part_of_hour(from - 2) {
            hit(odd, over_word(from - 2));
        }
        // ثمن مية درهم is 800, or a price of 100
        let after_eight = || self.look(from).is_some_and(|k| matches!(k.kind, K::Hundred | K::Scale) || k.kind == K::Part && k.and);
        if counts(f) && from > 0 && self.near(from) && list.eight.contains(self.word(from - 1)) && after_eight() {
            hit(odd, None);
        }
        // الواحد والعشرين من يناير: the 21st, and not the 20th
        if f.kind == "date" && from > 0 && self.near(from) && self.word(from).starts_with('و') && list.the_one.contains(self.word(from - 1)) {
            hit(odd, None);
        }
        // تسع عشر أيام: nine or ten
        if self.lang == "ar" && to > from + 1 && list.few.contains(self.word(to)) && matches!(self.word(to - 1), "عشر" | "عشره") && self.look(to - 2).is_none_or(|k| k.kind != K::Less) {
            hit(odd, None);
        }
        // ون هندرد ون درهم, ون ہنڈرڈ اینڈ ون روپے: the "one" behind the hundred was not read
        let unread = |k: usize| self.near(k) && over_word(k).is_none() && self.any_number(k).is_some();
        if f.kind == "number" && unread(next) && self.english_number(next) && b.currency.at(&self.toks, next + 1, false).is_some() {
            hit(odd, None);
        }
        // panch tees par: half past five, and "tees" is a word of many meanings
        let minutes = |k: usize| self.any_number(k).is_some_and(|m| m == 15.0 || m == 30.0 || m == 45.0);
        if f.kind == "number" && from == to && (1.0..=12.0).contains(&v) && unread(to + 1) && minutes(to + 1) && !self.counted_after(to + 1) {
            hit(odd, None);
        }
        // "one five dollars" is said digit by digit; "this one five dollars" is not
        let one = from > 0 && self.near(from) && self.toks[from - 1].latin && over_word(from - 1).is_none() && self.any_number(from - 1) == Some(1.0) && (!self.names_a_thing(from - 1) || from > 1 && self.word(from - 2) == "only");
        if one && matches!(f.kind.as_str(), "amount" | "percent") && (1.0..10.0).contains(&v) && self.toks[from].latin {
            hit(odd, None);
        }
        // الساعة ten past three; not "from ten to eleven"
        let past = self.word(to + 1);
        let of_hour = b.parts[2].contains(past) || (b.past.contains(past) || b.to.contains(past)) && !(from > 0 && b.range_from.contains(self.word(from - 1)));
        let of_five = self.one_number(to).is_some_and(|m| py_mod(m, 5.0) == 0.0);
        if f.kind == "time" && self.near(to + 1) && self.toks[to + 1].latin && of_hour && of_five && self.near(to + 2) && self.one_number(to + 2).is_some_and(|h| (1.0..=12.0).contains(&h)) {
            hit(odd, over_word(to + 2));
        }
        // 5½ dollars, 5 1/2 dollars
        let sign = self.chars[(f.end.max(0) as usize).min(self.chars.len())..].iter().take(3).find(|c| !is_space(**c)).is_some_and(|c| "½¼¾⅓⅔".contains(*c));
        let slash = self.near(to + 1) && (matches!(self.word(to + 1), "1/2" | "1/4" | "3/4" | "1/3" | "2/3") || matches!(self.word(to + 1), "1" | "3") && self.toks.get(to + 2).is_some_and(|t| t.gap == "/" && matches!(t.word.as_str(), "2" | "3" | "4")));
        if counts(f) && (sign || slash) {
            odd.extend([over_word(to + 1).filter(|_| slash), over_word(to + 2).filter(|_| slash)].into_iter().flatten());
            hit(odd, None);
        }
        // 5,000 درهم ونص مقدم, نص بعد شهر ونص عند التسليم: the half belongs to the coin or the month, or it is the half that is paid then
        let half = self.look(to).is_some_and(|k| k.kind == K::Part && k.and);
        if half && b.payment.at(&self.toks, to + 1, false).is_some() && (f.kind == "amount" && v >= 100.0 || f.kind == "duration" && self.has_paid_part(facts, from)) {
            hit(odd, None);
        }
    }

    /// "Two kilos and a half", "an hour or two", "five, six hundred", پانچ پانچ سو: what a number is without the words beside it.
    fn breath_of_size(&self, facts: &[Fact], over: &[Option<usize>], (n, f): (usize, &Fact), (from, to): (usize, usize), odd: &mut Vec<usize>) {
        let (b, list, ar) = (self.b, &self.b.one_breath, self.lang == "ar");
        let over_word = |k: usize| over.get(k).copied().flatten();
        let v = f.value.num().unwrap_or(0.0);
        let hit = |odd: &mut Vec<usize>, more: Option<usize>| odd.extend(more.into_iter().chain([n]));
        let unit = matches!(f.kind.as_str(), "amount" | "duration");
        let and = self.look(from).is_some_and(|k| k.and);
        let or = |k: usize| self.near(k) && list.or.contains(self.word(k));
        // an hour or two
        if unit && v == 1.0 && or(to + 1) && self.near(to + 2) && over_word(to + 2).is_none() && self.any_number(to + 2).is_some_and(|x| 1.0 < x && x <= 4.0) {
            hit(odd, None);
        }
        // two kilos and a half, خمسة كيلو ونص; not "5 boxes and half an hour", "ten men and half the team"
        if f.kind == "number"
            && self.near(to + 1)
            && over_word(to + 1).is_none()
            && self.one_number(to + 1).is_none()
            && let Some(k) = self.half_behind(to + 2)
            && over_word(k).is_none_or(|m| facts[m].kind == "percent" && v < 100.0)
            && !self.half_of_whole(k)
            && !(self.near(k + 1) && (self.word(k + 1) == "the" || self.word(k + 1).starts_with("ال")))
        {
            hit(odd, over_word(k));
        }
        // the first half was not read: ندفع ثلث اليوم وثلث بكرة وثلث عند التسليم
        let unread_part = |k: &usize| over_word(*k).is_none() && self.is_paid_part(*k);
        let second = f.kind == "percent" && self.is_paid_part(from) && (and || from > 0 && self.is_and(from - 1));
        if second && (from.saturating_sub(4)..from).rev().take_while(|k| !self.begins_part(k + 1)).any(|k| unread_part(&k)) {
            hit(odd, None);
        }
        // "a quarter past nine بعدين" is an hour, and no part of a price
        let hour = |k: usize| self.near(k) && self.one_number(k).is_some_and(|h| (1.0..=12.0).contains(&h)) && !self.counted_after(k);
        if f.kind == "percent" && self.toks[to].latin && self.is_paid_part(from) && self.near(to + 1) && matches!(self.word(to + 1), "past" | "to" | "of") && hour(to + 2) {
            hit(odd, over_word(to + 2));
        }
        // "a dirham and a quarter بعدين", "a dollar and a quarter pound burger": the coin before it was not read
        let unit_of_part = matches!(f.kind.as_str(), "amount" | "number") && v < 1.0;
        let a = if from > 0 && small_word(self.word(from - 1)) { from - 1 } else { from };
        let bare_coin = |k: usize| over_word(k).is_none() && (b.currency.at(&self.toks, k, false).is_some() || b.duration.at(&self.toks, k, false).is_some());
        if (f.kind == "percent" || unit_of_part) && self.toks[to].latin && self.is_paid_part(from) && a > 1 && (a - 1..=from).all(|k| self.near(k)) && self.is_and(a - 1) && bare_coin(a - 2) {
            hit(odd, None);
        }
        // حوالي twelve and a half: twelve thirty, or twelve and a half of something. Behind الساعة it is the hour
        let half = || (from..=to).any(|k| self.toks[k].latin && self.is_and(k)) && matches!(self.look(to).map(|k| k.kind), Some(K::Half | K::Quarter));
        if ar && f.kind == "time" && from > 0 && !self.word(from - 1).contains("ساع") && half() {
            hit(odd, None);
        }
        // ثلاثة بخمسين درهم: three things for fifty dirhams, and no three dirhams
        let paid = || over_word(from + 1).is_some_and(|m| m != n && facts[m].kind == "amount");
        if ar && f.kind == "amount" && self.near(from + 1) && self.word(from + 1).starts_with('ب') && paid() {
            hit(odd, None);
        }
        // "a month and a half deposit", درهم وربع مليون: the part stands in the fact behind its unit, and it may belong to the next word
        let of_unit = |k: &usize| *k > from && !small_word(self.word(*k)) && !self.is_and(*k) && self.one_number(*k) != Some(3.0);
        let part = |k: usize| self.look(k).is_some_and(|k| matches!(k.kind, K::Half | K::Quarter | K::Part));
        // an English quarter, and بدرهم ونص, are sure only where nothing at all follows: "after a month and a quarter at signing"
        let new = self.toks[to].latin && self.look(to).is_some_and(|k| k.v != 0.5) || ar && self.word(from).starts_with('ب') && b.currency.at(&self.toks, from, false).is_none();
        let joined = || self.look(to).is_some_and(|k| k.and);
        let unit_before = || if joined() { to.checked_sub(1) } else { (from..to).rev().find(|k| of_unit(k) || *k == from) };
        if matches!(f.kind.as_str(), "amount" | "duration") && part(to) && !(if new { self.line_ends(to + 1) } else { self.part_ends(to + 1) }) && unit_before().is_some_and(|k| k >= from && self.look(k).is_none()) {
            hit(odd, over_word(to + 1).filter(|_| self.look(to + 1).is_some_and(|k| matches!(k.kind, K::Scale | K::Hundred))));
        }
        // "pass the buck 5 times", "two quid pro quo deals": the word is a coin only behind "a" and in "ten quid"
        let no_coin = |k: usize| self.word(k) == "buck" && !(k > 0 && (small_word(self.word(k - 1)) || self.word(k - 1) == "one")) || self.word(k) == "quid" && self.word(k + 1) == "pro";
        if f.kind == "amount" && (from..=to).any(no_coin) {
            hit(odd, None);
        }
        // نلتقي الوحدة مساء is one o'clock, and in شفت الوحدة الصبح it is the flat
        let the_unit = |k: usize| self.word(k).ends_with("الوحده") && !(k > 0 && self.word(k - 1).contains("ساع"));
        if ar && f.kind == "time" && (from..=to).any(the_unit) {
            hit(odd, None);
        }
        // "thirty odd thousand": the two are one number. "Three double zero": the zeros are lost
        let word = |k: usize| if self.near(k) { self.word(k) } else { "" };
        let thousands = || self.near(to + 2) && self.look(to + 2).is_some_and(|k| matches!(k.kind, K::Scale | K::Hundred));
        if counts(f) && (word(to + 1) == "odd" && thousands() || matches!(word(to + 1), "double" | "triple") && self.near(to + 2) && self.any_number(to + 2).is_some()) {
            hit(odd, over_word(to + 2));
        }
        // "one point two mil", "5 mil of syrup": a million, or millilitres
        // mujhe 5 mil gaye, mil jaye, mil rahe: "got"
        let got = || self.lang == "ur-Latn" && word(to + 2).starts_with(['g', 'j', 'r', 's', 'c', 'k']);
        if counts(f) && self.toks[to].latin | first_is_digit(self.word(to)) && matches!(word(to + 1), "mil" | "mill" | "mln") && !got() {
            hit(odd, None);
        }
        // "a million two", "two million five hundred": 1.2 and 2.5 million, or two and five hundred more. "One lakh seventy" is only 170,000
        let scale = (from..to).rev().find(|k| self.lists(*k)[0].lang == "en" && self.look(*k).is_some_and(|k| k.kind == K::Scale && k.v >= 1e6 && k.v != 1e7));
        let plain = |k: usize| self.near(k) && !first_is_digit(self.word(k)) && self.look(k).is_some_and(|k| !k.and && matches!(k.kind, K::Value | K::Teen | K::Hundred));
        if counts(f) && scale.is_some_and(|at| (at + 1..=to).take_while(|k| self.b.currency.at(&self.toks, *k, false).is_none()).all(plain) && plain(at + 1)) {
            hit(odd, None);
        }
        // ألف و 5 مية: 1,500 with its five in digits
        if counts(f) && (from + 2..=to).any(|k| self.look(k).is_some_and(|k| k.kind == K::Hundred) && first_is_digit(self.word(k - 1)) && (from..k - 1).any(|k| self.look(k).is_some_and(|k| k.kind == K::Scale))) {
            hit(odd, None);
        }
        // ألفين إلا ربع درهم: 1,750, or 2,000 without a quarter of a dirham
        let quarter = |k: usize| self.look(k).is_some_and(|k| k.kind == K::Less) && self.look(k + 1).is_some_and(|k| k.kind == K::Part) && b.currency.at(&self.toks, k + 2, false).is_some();
        if ar && counts(f) && v >= 100.0 && (from + 1..to).any(quarter) {
            hit(odd, None);
        }
        // "four point thirty pm" is half past four, and no 4.3 hours
        let point = |k: usize| self.look(k).is_some_and(|k| k.kind == K::Point) && self.look(k + 1).is_some_and(|k| k.v >= 10.0);
        if f.kind == "time" && (from..to).any(point) {
            hit(odd, None);
        }
        // "1.250 million", 1.750 مليون: 1.25 million, or 1,250 of them
        let big = |k: usize| self.look(k).is_some_and(|k| k.kind == K::Scale) || matches!(self.word(k), "k" | "m" | "mn" | "bn");
        if counts(f) && (from..=to).any(|k| small_point(self.word(k)).is_some() && big(k + 1)) {
            hit(odd, None);
        }
        // "twenty thousand and five days notice", "1500 and five days", دو لاکھ اور دس فیصد: a price and a length, and no 20,005 days
        let small = |rest: f64| 0.0 < rest && rest < 100.0;
        let price = |k: usize| self.look(k).is_some_and(|k| k.kind == K::Scale) && small(py_mod(v, 1000.0)) || read_digits(self.word(k)).is_some_and(|(d, _)| d >= 1000.0 && small(v - d));
        let and_behind = |k: usize| (self.is_and(k) || self.look(k).is_some_and(|k| k.and)) && price(k - 1);
        if matches!(f.kind.as_str(), "duration" | "percent") && v >= 1000.0 && (from + 1..=to).any(and_behind) {
            hit(odd, None);
        }
        // سواتین لاکھ, ریثة ألف, "dirh lakh": a word that nobody knows, right before a bare thousand, is a number that was misheard. بألف is "for a thousand"
        if counts(f) && !(ar && self.word(from).starts_with(['ب', 'ل'])) && self.look(from).is_some_and(|k| !k.and && matches!(k.kind, K::Hundred | K::Scale)) && from > 0 && self.near(from) && over_word(from - 1).is_none() && !self.is_known(from - 1) {
            hit(odd, None);
        }
        // "sowa teen lakh", "saarhe teen lakh": a quarter or a half more, as engines write it
        if counts(f) && from > 0 && self.near(from) && (from..=to).any(|k| self.look(k).is_some_and(|k| k.kind == K::Scale && (self.lang == "ur-Latn" || k.v == 1e5 || k.v == 1e7))) && over_word(from - 1).is_none() && sounds_like_a_part_word(self.word(from - 1)) {
            hit(odd, None);
        }
        // دينار وخمسمية فلس, ريالين وخمسين هللة, "a dollar and fifty cents": 1.50, and no fifty
        let link = if self.near(from) && from > 0 && self.is_and(from - 1) && self.near(from - 1) { from - 1 } else { from };
        let small = || b.small_money.iter().any(|(words, _)| words.at(&self.toks, to + 1, false).is_some() || words.at(&self.toks, to, false).is_some());
        if counts(f) && f.kind != "percent" && link > 0 && self.near(link) && small() {
            let coin = link - 1;
            let dual = over_word(coin).filter(|m| facts[*m].kind == "amount" && self.one_number(coin).is_none() && self.token_at(facts[*m].start) == Some(coin));
            if dual.is_some() || over_word(coin).is_none() && b.currency.at(&self.toks, coin, ar).is_some_and(|(_, len)| len == 1) {
                hit(odd, dual);
            }
        }
        // سنتين إلا شهر: a month less than two years
        let is_less = |k: usize| self.near(k) && self.look(k).is_some_and(|k| k.kind == K::Less);
        if ar && f.kind == "duration" && is_less(to + 1) && self.near(to + 2) && (over_word(to + 2).is_some() || b.duration.at(&self.toks, to + 2, false).is_some() || self.any_number(to + 2).is_some()) {
            hit(odd, over_word(to + 2));
        }
        let Some(before) = from.checked_sub(1) else { return };
        // five, six hundred dollars; not "5, 600 dollars"
        let first = || over_word(before).map_or_else(|| self.one_number(before), |m| match facts[m].kind.as_str() {
            "number" => facts[m].value.num(),
            // حوالي ثلاث، أربع آلاف; not الساعة ست، سبعمية
            "time" => facts[m].value.num().filter(|t| py_mod(*t, 60.0) == 0.0 && !(before > 0 && self.word(before - 1).contains("ساع"))).map(|t| t / 60.0),
            _ => None,
        });
        // خمسة، ستمية is no 500 to 600: there the hundred stands in one word with its six
        let whole = if first_is_digit(self.word(from)) { self.one_number(from).is_some_and(|x| x < 100.0) } else { self.look(from).is_none_or(|k| k.kind != K::Hundreds) };
        if counts(f) && v >= 100.0 && whole && matches!(strip(&self.toks[from].gap), "," | "،") {
            let range = |a: f64| a >= 2.0 && [100.0, 1000.0, 100_000.0, 1_000_000.0, 10_000_000.0].iter().any(|s| py_mod(v, *s) == 0.0 && is_usual_range(a, v / s));
            if first().is_some_and(range) {
                hit(odd, over_word(before));
            }
        }
        // خمسين ريال، الواحد وعشرين ريال التوصيل: each one, and 20, or the 21. سنة وحدة وعشرين يوم: one year and 20 days, or 21 days
        let the_one = ar && to > from && counts(f) && list.the_one.contains(self.word(from)) && self.look(from + 1).is_some_and(|k| k.and && k.kind == K::Value && k.v >= 20.0);
        let priced = || facts[..n].iter().any(|g| matches!(g.kind.as_str(), "amount" | "number"));
        if the_one && (self.word(from).starts_with("ال") && priced() || f.kind == "duration" && b.duration.at(&self.toks, before, false).is_some()) {
            // خمسين ريال في اليوم الواحد وعشرين للتوصيل: "today" hangs on the same word, and is "a day" when the twenty stands alone
            hit(odd, over_word(before).filter(|m| facts[*m].kind == "day"));
        }
        if !self.near(from) {
            return;
        }
        // ساعة ساعتين, ريال ريالين, شهر أو شهرين, گھنٹہ دو گھنٹے: one or two
        let bare = if from > 1 && or(before) { from - 2 } else { before };
        let table = if f.kind == "amount" { &b.currency } else { &b.duration };
        let same = || table.at(&self.toks, bare, false).is_some_and(|(u, len)| len == 1 && f.unit.as_deref() == Some(u.name().as_str()));
        if unit && 1.0 < v && v <= 3.0 && over_word(bare).is_none_or(|m| facts[m].kind == "per") && same() {
            hit(odd, over_word(bare));
        }
        // سو تین سو, سو دو سو: a hundred to two hundred, or 225
        let sau = |k: usize| list.sau.contains(self.word(k)) && over_word(k).is_some_and(|m| m != n && facts[m].value.num() == Some(100.0));
        if self.lang.starts_with("ur") && counts(f) && (200.0..1000.0).contains(&v) && py_mod(v, 100.0) == 0.0 && sau(before) {
            hit(odd, over_word(before));
        }
        // پانچ پانچ سو: five hundred each. "Five five thousand" is said twice, and 5,000 both ways: only the five is none
        if counts(f) && self.word(before) == self.word(from) && self.one_number(from).is_some_and(|x| x != v && x < 100.0) {
            match over_word(before).filter(|_| v >= 1000.0) {
                Some(m) => odd.push(m),
                None => hit(odd, over_word(before)),
            }
        }
        // بالمية خمسة: five percent
        if ar && f.kind == "number" && self.near(from) && over_word(before).is_none() && b.percent.at(&self.toks, before, false).is_some_and(|(_, n)| n == 1) {
            hit(odd, None);
        }
        // "a dollar fifty", "a dirham ninety nine": 1.50, and no fifty
        let coin_first = f.kind == "amount" && self.toks[from].latin && b.currency.at(&self.toks, from, false).is_some();
        if coin_first && matches!(self.word(before), "a" | "an" | "one") && self.near(from) && is_int(v) && (1.0..100.0).contains(&v) {
            hit(odd, None);
        }
        // "a dollar and fifty": 1.50, and no fifty
        let bare_coin = |k: usize| over_word(k).is_none() && b.currency.at(&self.toks, k, false).is_some_and(|(_, len)| len == 1);
        let behind_coin = || from > 2 && self.word(before) == "and" && (from - 2..=from).all(|k| self.near(k)) && bare_coin(from - 2) && matches!(self.word(from - 3), "a" | "an" | "one");
        if f.kind == "number" && self.toks[from].latin | first_is_digit(self.word(from)) && (1.0..100.0).contains(&v) && behind_coin() {
            hit(odd, None);
        }
        // گھنٹہ دس منٹ: an hour and ten minutes. سال اور چھ مہینے: a year and six months
        let link = self.near(from) && before > 0 && self.is_and(before) && self.near(before);
        let bare = |k: usize| b.duration.at(&self.toks, k, false).filter(|(_, len)| *len == 1 && over_word(k).is_none()).map(|(u, _)| u.name());
        let longer = |u: &str| if link { bare(before - 1).is_some_and(|than| is_shorter(u, &than)) } else { u == "minute" && self.near(from) && bare(before).is_some_and(|than| than == "hour") };
        if self.lang.starts_with("ur") && f.kind == "duration" && f.unit.as_deref().is_some_and(longer) {
            hit(odd, None);
        }
        // aap ke saath 150 rupay, aap ke saath sau rupay: "with", and no sixty
        let number = || self.near(from + 1) && self.look(from + 1).is_some_and(|k| matches!(k.kind, K::Digits | K::Value | K::Hundred | K::Scale | K::BeforePart));
        if list.with[0].contains(self.word(from)) && list.with[1].contains(self.word(before)) && number() {
            hit(odd, None);
        }
        // the third of the fifth, the 21st of the 6th: a day and its month
        let of_the = f.kind == "date" && from > 2 && self.word(before) == "the" && self.word(from - 2) == "of" && self.near(before) && self.near(from - 2);
        if of_the && (over_word(from - 3).is_some_and(|m| facts[m].kind == "date") || list.first_days.contains(self.word(from - 3))) {
            hit(odd, over_word(from - 3));
        }
        if f.kind != "number" || !is_int(v) || !(10.0..1000.0).contains(&v) || self.counted_after(to) {
            return;
        }
        // two metres fifty, متر وثمانين, كيلو وميتين
        let counted = || from > 1 && self.near(before) && (small_word(self.word(from - 2)) || self.any_number(from - 2).is_some());
        if list.measure.contains(self.word(before)) && (and || counted()) {
            hit(odd, from.checked_sub(2).and_then(over_word));
        }
        // درهم وخمسين and بدرهم وخمسين are 1.50, and دينار و500 is one and a half: no fifty and no 500
        let coin = if and { Some(before) } else { before.checked_sub(1).filter(|_| self.is_and(before) && self.near(before)) };
        if ar && coin.is_some_and(|k| over_word(k).is_none() && b.currency.at(&self.toks, k, true).is_some()) {
            hit(odd, None);
        }
    }

    /// Words that no number holds, and that make another one of the two beside them.
    fn breath_of_word(&self, facts: &[Fact], over: &[Option<usize>], k: usize, odd: &mut Vec<usize>) {
        let (b, list, word) = (self.b, &self.b.one_breath, self.word(k));
        let over_word = |k: usize| over.get(k).copied().flatten();
        let is_kind = |k: usize, kinds: &[&str]| over_word(k).is_some_and(|n| kinds.contains(&facts[n].kind.as_str()));
        if k == 0 || is_kind(k, &["code"]) || !self.near(k) && self.look(k).is_none_or(|k| k.kind != K::Less) {
            return;
        }
        let all = |odd: &mut Vec<usize>, words: &[usize]| odd.extend(words.iter().filter_map(|k| over_word(*k)));
        // ثلاثة دراهم إلا ربع, ساعة إلا ربع, مليون إلا ربع: a quarter less, and no "not"
        let kinds = ["amount", "number", "percent", "duration", "time"];
        if self.look(k).is_some_and(|k| k.kind == K::Less) && !is_kind(k, &kinds) {
            let number = self.look(k + 1).is_some_and(|k| !matches!(k.kind, K::And | K::Small | K::Point | K::Less));
            // المدة شهر إلا يومين: a month less two days, and no two days. من 9 إلا 5, ما دفع من 5000 درهم إلا بس 2000: less, "to" or "only"
            let front = if is_kind(k - 1, &kinds) || self.unit_at(k - 1) || self.one_number(k - 1).is_some() { Some(k - 1) } else { k.checked_sub(2).filter(|k| is_kind(*k, &kinds)) };
            let back = if number || is_kind(k + 1, &kinds) { Some(k + 1) } else { Some(k + 2).filter(|k| is_kind(*k, &kinds)) };
            if let (Some(front), Some(back)) = (front, back) {
                all(odd, &[front, k, back]);
                // إلا ربع مية وخمسين ألف: what goes on behind it with an "and" is a part of the same question
                let end = over.get(back).copied().flatten().and_then(|m| self.token_at(facts[m].end - 1)).unwrap_or(back);
                if self.near(end + 1) && self.look(end + 1).is_some_and(|k| k.and) {
                    all(odd, &[end + 1]);
                }
            }
        }
        // من ثمان لست: to six
        if list.to_six.contains(word) && is_kind(k, &["not"]) && (is_kind(k - 1, &["number", "time"]) || self.one_number(k - 1).is_some()) {
            all(odd, &[k - 1, k]);
        }
        // two oh five; ثلاث أو أربع is "three or four"
        let digit = |k: usize, high: f64| self.any_number(k).is_some_and(|v| (1.0..=high).contains(&v)) && (self.toks[k].latin || self.english_number(k));
        if list.oh.contains(word) && over_word(k).is_none() && self.near(k + 1) && digit(k - 1, 12.0) && digit(k + 1, 9.0) {
            all(odd, &[k - 1, k + 1]);
        }
        // کوارٹر ٹو ٹین is "quarter to ten" and no 210, تن تو فيفتين "ten to fifteen" and no 215
        // In Urdu تو is also "then": پانچ تو دس
        let small = |k: usize| self.any_number(k).is_some_and(|v| v < 100.0);
        let from = || b.parts[1].contains(self.word(k - 1)) || small(k - 1) && (word != "تو" || self.lang != "ur" || self.english_number(k - 1));
        if !self.toks[k].latin && b.perhaps[0].contains(word) && self.near(k + 1) && small(k + 1) && from() {
            all(odd, &[k - 1, k, k + 1]);
        }
        // ون تو ثري فور: said digit by digit in other letters, and only some of it was read
        let said = |k: usize| list.zero.contains(self.word(k)) || self.english_number(k) && self.any_number(k).is_some_and(|v| v < 10.0);
        if k + 1 < self.toks.len() && self.near(k + 1) && [k - 1, k, k + 1].into_iter().all(said) {
            all(odd, &[k - 1, k, k + 1]);
        }
    }

    /// Word `k` is no part of a number that nobody could read: ندفع ألف, السعر مية, in Urdu ہمیں سو روپے.
    fn is_known(&self, k: usize) -> bool {
        let (b, word) = (self.b, self.word(k));
        let known = |w: &str| b.one_breath.before_one.contains(w) || b.late_price.iter().any(|list| list.contains(w)) || b.words.own_number.contains(w);
        let arabic = self.lang == "ar" && !self.toks[k].latin;
        let noun = arabic && (word.strip_prefix(['و', 'ف', 'ب', 'ل']).unwrap_or(word).starts_with("ال") || word.starts_with("لل"));
        // يطلبون, نعطي, سعرها, مواصلات: a verb, a thing with its owner, or many things. No number begins or ends like them
        let long = word.chars().count();
        let own = arabic && (long > 4 && ["ها", "هم", "كم", "نا", "وا", "ون"].iter().any(|end| word.ends_with(end)) || long > 3 && word.starts_with(['ي', 'ن']) || long > 5 && word.ends_with("ات"));
        let beside = arabic && word.strip_prefix(['و', 'ف', 'ب', 'ل']).is_some_and(known);
        let unit = || b.currency.at(&self.toks, k, false).is_some() || b.duration.at(&self.toks, k, false).is_some() || b.payment.at(&self.toks, k, false).is_some();
        // an English word in an Arabic or Urdu line is a thing: website مية
        let thing = self.toks[k].latin && matches!(self.lang, "ar" | "ur") && !sounds_like_a_part_word(word);
        known(word) || beside || noun || own || thing || small_word(word) || self.look(k).is_some() || unit()
    }

    /// What a second price is for stands at word `n`: خمسة آلاف ريال وخمسمية توصيل. In ألف درهم وخمسمية زيادة it is one price.
    fn is_second_price(&self, n: usize) -> bool {
        self.near(n) && (self.b.one_breath.second_price.contains(self.word(n)) || n > 0 && self.thing_after(n - 1))
    }

    /// `h` at the first of two words, and the number `g` from the second one to `last`: seven thirty, 7 30, سات تیس. Not what is counted ("5 20
    /// boxes"), and a usual range ("5 10", "ten fifteen") only behind a word that says an hour, or alone in English.
    fn is_hour_and_minutes(&self, h: f64, (at, next): (usize, usize), g: &Fact, last: usize) -> bool {
        let minutes = g.value.num().filter(|m| g.kind == "number" && is_int(*m) && (10.0..60.0).contains(m) && py_mod(*m, 5.0) == 0.0);
        let row = at > 0 && self.near(at) && self.one_number(at - 1).is_some();
        let Some(m) = minutes.filter(|_| !row && !self.counted_after(last) && !self.foot_long(next)) else { return false };
        let says_hour = || (1..=3).any(|n| at >= n && (self.b.time_near.contains(self.word(at - n)) || self.b.clock_before.at(&self.toks, at - n, false).is_some()));
        !is_usual_range(h, m) || self.toks[next].latin && !first_is_digit(self.word(next)) || says_hour()
    }
}

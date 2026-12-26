//! Which names a call has: those the app sends and those of the open file's pack, in one list and each once. The second engine
//! listens for them, and the app gets the same list for its own checks (PROTOCOL.md, "Relay → app, in a call"). Pure.

use std::collections::HashMap;

use madad_core::key_facts;
use madad_core::names::NameIn;

use super::lines::{MAX_FORM_CHARS, MAX_FORMS, MAX_NAMES};

/// The most bytes of all names together, about as they are sent.
const MAX_BYTES: usize = 60_000;
/// What the numbers of a line are called. A name that holds one is in no list: an engine leans towards what it is told to listen
/// for, and would hear 5,000 where 4,000 was said.
const NUMBERS: [&str; 7] = ["amount", "number", "percent", "duration", "date", "time", "code"];

/// The names as they came.
#[derive(Default)]
pub(super) struct Named {
    app: Vec<NameIn>,
    /// With the id of their file.
    file: Option<(String, Vec<NameIn>)>,
}

impl Named {
    pub(super) fn by_app(&mut self, names: Vec<NameIn>) {
        self.app = names;
    }

    pub(super) fn by_file(&mut self, file_id: String, names: Vec<NameIn>) {
        self.file = Some((file_id, names));
    }

    /// The names of the file go. False: none was read.
    pub(super) fn close_file(&mut self) -> bool {
        self.file.take().is_some()
    }

    /// The file that was read, also when nobody is named in it.
    pub(super) fn file_id(&self) -> Option<&str> {
        self.file.as_ref().map(|(file_id, _)| file_id.as_str())
    }

    /// One list, the likeliest first: the app's own names, then those of the file. Two that share a spelling are one, with the
    /// spellings of both.
    pub(super) fn together(&self) -> Vec<NameIn> {
        let mut all: Vec<NameIn> = Vec::new();
        let mut there: HashMap<String, usize> = HashMap::new();
        let mut bytes = 0;
        let of_file = self.file.iter().flat_map(|(_, names)| names);
        for name in self.app.iter().chain(of_file) {
            let forms: Vec<&String> = name.forms.iter().filter(|form| is_safe(form)).collect();
            let id = format!("#{}", name.id);
            let same = forms.iter().map(|form| form.to_lowercase()).chain([id.clone()]).find_map(|form| there.get(&form).copied());
            if forms.is_empty() || (same.is_none() && all.len() == MAX_NAMES) {
                continue;
            }
            let n = same.unwrap_or(all.len());
            if same.is_none() {
                bytes += 40 + name.id.len();
                all.push(NameIn { id: name.id.clone(), kind: name.kind.clone(), forms: Vec::new() });
            }
            there.entry(id).or_insert(n);
            for form in forms {
                let is_new = !there.contains_key(&form.to_lowercase());
                if is_new && all[n].forms.len() < MAX_FORMS && bytes + form.len() + 3 <= MAX_BYTES {
                    bytes += form.len() + 3;
                    there.insert(form.to_lowercase(), n);
                    all[n].forms.push(form.clone());
                }
            }
            all[n].kind = all[n].kind.take().or_else(|| name.kind.clone());
        }
        all.retain(|name| !name.forms.is_empty());
        all
    }
}

/// What these names count for: their letters, and a little for each.
pub(super) fn bytes(names: &[NameIn]) -> usize {
    names.iter().map(|name| 40 + name.id.len() + name.forms.iter().map(|form| form.len() + 3).sum::<usize>()).sum()
}

/// A spelling that an engine may be told: not empty, not too long, and without a number, in digits or in words.
fn is_safe(form: &str) -> bool {
    !form.trim().is_empty()
        && form.chars().count() <= MAX_FORM_CHARS
        && !form.chars().any(char::is_numeric)
        && !key_facts::read(form, None).iter().any(|fact| NUMBERS.contains(&fact.kind.as_str()))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn name(id: &str, kind: Option<&str>, forms: &[&str]) -> NameIn {
        NameIn { id: id.into(), kind: kind.map(str::to_owned), forms: forms.iter().map(|form| (*form).to_owned()).collect() }
    }

    fn of(app: Vec<NameIn>, file: Vec<NameIn>) -> Vec<NameIn> {
        let mut named = Named::default();
        named.by_app(app);
        named.by_file("p_1".into(), file);
        named.together()
    }

    #[test]
    fn the_names_of_the_app_come_first_and_each_name_is_there_once_with_all_its_spellings() {
        let app = vec![name("a1", None, &["Yusuf", "يوسف"]), name("a2", Some("company"), &["Noor Trading"])];
        let file = vec![name("n-c1", Some("person"), &["YUSUF", "یوسف"]), name("n-k1", Some("product"), &["Zentrix"]), name("a2", None, &["نور"])];
        let all = [name("a1", Some("person"), &["Yusuf", "يوسف", "یوسف"]), name("a2", Some("company"), &["Noor Trading", "نور"]), name("n-k1", Some("product"), &["Zentrix"])];
        assert_eq!(of(app, file), all);
        assert_eq!(of(vec![], vec![]), []);
    }

    #[test]
    fn a_spelling_with_a_number_is_in_no_list_whoever_sent_it() {
        let bad = ["Studio 54", "5,000", "٥٠٠٠", "۴۵", "five thousand", "خمسة آلاف", "پانچ ہزار", "half past three", "27 December", "", "  "];
        let long = "k".repeat(MAX_FORM_CHARS + 1);
        for form in bad.into_iter().chain([long.as_str()]) {
            assert_eq!(of(vec![name("a", None, &[form])], vec![name("b", None, &[form, "Zentrix"])]), [name("b", None, &["Zentrix"])], "{form}");
        }
    }

    #[test]
    fn the_likeliest_names_stay_when_there_are_too_many_or_they_are_too_long() {
        let letters = |n: usize| format!("Name{}", n.to_string().chars().map(|c| char::from(c as u8 - b'0' + b'a')).collect::<String>());
        let many: Vec<NameIn> = (0..MAX_NAMES + 20).map(|n| name(&n.to_string(), None, &[&letters(n)])).collect();
        assert_eq!(of(many.clone(), vec![]), many[..MAX_NAMES]);
        let long: Vec<NameIn> = (0..900).map(|n| name(&n.to_string(), None, &[&format!("{}{}", letters(n), "k".repeat(110))])).collect();
        let kept = of(vec![], long.clone());
        assert!(bytes(&kept) <= MAX_BYTES && kept.len() > 300 && kept[..] == long[..kept.len()], "{}", kept.len());
    }

    #[test]
    fn the_names_of_a_file_go_with_it_and_those_of_the_app_stay() {
        let mut named = Named::default();
        named.by_app(vec![name("a", None, &["Yusuf"])]);
        assert!(!named.close_file());
        named.by_file("p_1".into(), vec![name("b", None, &["Zentrix"])]);
        assert_eq!((named.file_id(), named.together().len()), (Some("p_1"), 2));
        assert!(named.close_file());
        assert_eq!((named.file_id(), named.together()), (None, vec![name("a", None, &["Yusuf"])]));
    }
}

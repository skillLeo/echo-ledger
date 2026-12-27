//! The names of the call: those that the app knows by itself, and those that the relay has from the person's file. Every line is
//! read with them, and every translation is held against them. The names of one person go before those of the next one come.

use madad_core::names::{NameIn, NameList};

use super::Keeper;
use crate::input::{FileNames, Name};

#[derive(Default)]
pub struct Listed {
    own: Vec<Name>,
    /// The app's own ones are among them: the relay says all that it has.
    of_file: Vec<Name>,
}

impl Listed {
    /// Each name once: an own one that the relay has under another id is the relay's.
    fn all(&self) -> Vec<NameIn> {
        let is_there = |own: &Name| self.of_file.iter().any(|name| name.id == own.id || name.forms.iter().any(|form| own.forms.contains(form)));
        let own = self.own.iter().filter(|own| !is_there(own));
        self.of_file.iter().chain(own).map(|name| NameIn { id: name.id.clone(), kind: name.kind.clone(), forms: name.forms.clone() }).collect()
    }
}

impl Keeper {
    pub(super) fn own_names(&mut self, names: Vec<Name>) {
        if self.listed.own != names {
            self.listed.own = names;
            self.read_with_names();
            self.hold_against_new_names();
        }
    }

    /// The relay says the same list again after every break: that changes nothing.
    pub(super) fn names_of_the_file(&mut self, said: FileNames) {
        let is_of_another = said.file_id.is_some() && said.file_id != self.state.file_id;
        if !is_of_another && self.listed.of_file != said.names {
            self.listed.of_file = said.names;
            self.read_with_names();
            self.hold_against_new_names();
        }
    }

    /// Our user has picked another person.
    pub(super) fn forget_names_of_the_file(&mut self) {
        if !self.listed.of_file.is_empty() {
            self.listed.of_file.clear();
            self.read_with_names();
        }
    }

    fn read_with_names(&mut self) {
        self.names = NameList::new(&self.listed.all());
        self.compared.take();
    }
}

//! Where a word, a number or a sign begins and ends. The facts and the record use this one rule, so what the one calls whole the
//! other never refuses (contract, section 2, rule 3).

use madad_core::text::is_space;

/// Belongs to the character before it: accents and vowel marks, the parts of an emoji, and the sign between two halves of a word.
pub fn is_added(c: char) -> bool {
    if c.is_ascii() {
        return false;
    }
    matches!(c as u32,
        0x0300..=0x036F | 0x0483..=0x0489 | 0x0591..=0x05BD | 0x05BF..=0x05C7 | 0x0610..=0x061A | 0x064B..=0x065F | 0x0670
        | 0x06D6..=0x06DC | 0x06DF..=0x06E4 | 0x06E7..=0x06E8 | 0x06EA..=0x06ED | 0x0711 | 0x0730..=0x074A | 0x07A6..=0x07B0
        | 0x0816..=0x082D | 0x0859..=0x085B | 0x0897..=0x089F | 0x08CA..=0x0903 | 0x093A..=0x093C | 0x093E..=0x094F
        | 0x0951..=0x0957 | 0x0962..=0x0963 | 0x200C..=0x200D | 0x1AB0..=0x1ACE | 0x1DC0..=0x1DFF | 0x20D0..=0x20F0
        | 0x302A..=0x302F | 0x3099..=0x309A | 0xFE00..=0xFE0F | 0xFE20..=0xFE2F | 0x1F3FB..=0x1F3FF | 0xE0020..=0xE007F
        | 0xE0100..=0xE01EF)
}

/// Space, or a sign that nobody sees and that no word has: it turns the direction of the text, or it is a space without a width.
/// Engines write such signs around numbers in Arabic and Urdu.
pub fn is_blank(c: char) -> bool {
    is_space(c) || matches!(c, '\u{61c}' | '\u{200b}' | '\u{200e}' | '\u{200f}' | '\u{202a}'..='\u{202e}' | '\u{2060}' | '\u{2066}'..='\u{2069}' | '\u{feff}')
}

/// A letter or a digit, or something that belongs to one.
pub fn is_part(c: char) -> bool {
    c.is_alphanumeric() || is_added(c)
}

/// A sign inside a word or a number: can't, twenty-five, 5,000, 3:30.
fn joins(before: char, sign: char, after: char) -> bool {
    match sign {
        '\'' | '’' | '-' => (before.is_alphabetic() || is_added(before)) && after.is_alphabetic(),
        '.' | ',' | ':' | '/' | '٫' | '٬' => before.is_numeric() && after.is_numeric(),
        _ => false,
    }
}

/// Whether a text would be cut here inside a word, a number or a sign. `before`: what stands in front, the nearest first.
/// `after`: what stands behind.
pub fn is_inside(mut before: impl Iterator<Item = char>, mut after: impl Iterator<Item = char>) -> bool {
    let (Some(last), Some(next)) = (before.next(), after.next()) else { return false };
    is_added(next)
        || last == '\u{200d}'
        || (is_part(last) && is_part(next))
        || before.next().is_some_and(|c| joins(c, last, next))
        || after.next().is_some_and(|c| joins(last, next, c))
}

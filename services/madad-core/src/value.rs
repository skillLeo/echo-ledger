//! Values that behave like the Python reference's: a number is a number whether it came as 7000 or 7000.0, a string is a
//! string, and the two never meet. Helpers for Python's rounding, modulo and printing of numbers.

use std::fmt;

/// A fact's value or a vote: a number (Python int or float) or a word (a date like "15-1", a code, "month", "not").
#[derive(Clone, Debug)]
pub enum Value {
    Num(f64),
    Str(String),
}

impl Value {
    pub fn num(&self) -> Option<f64> {
        match self {
            Value::Num(v) => Some(*v),
            Value::Str(_) => None,
        }
    }

    pub fn as_str(&self) -> Option<&str> {
        match self {
            Value::Str(s) => Some(s),
            Value::Num(_) => None,
        }
    }

    /// Python's `isinstance(v, int)` for a value made by the reader: its numbers are tidied, so a whole number is an int.
    pub fn is_int(&self) -> bool {
        matches!(self, Value::Num(v) if is_int(*v))
    }

    /// A key that is equal exactly when Python's dict keys are equal (7000 and 7000.0 are one key).
    pub fn key(&self) -> ValueKey {
        match self {
            Value::Num(v) if is_int(*v) && v.abs() < 9.2e18 => ValueKey::Int(*v as i64),
            Value::Num(v) => ValueKey::Float(v.to_bits()),
            Value::Str(s) => ValueKey::Str(s.clone()),
        }
    }

    /// Python's `str(v)`.
    pub fn py_str(&self) -> String {
        match self {
            Value::Num(v) => num_str(*v),
            Value::Str(s) => s.clone(),
        }
    }
}

impl PartialEq for Value {
    fn eq(&self, other: &Self) -> bool {
        match (self, other) {
            (Value::Num(a), Value::Num(b)) => a == b,
            (Value::Str(a), Value::Str(b)) => a == b,
            _ => false,
        }
    }
}

impl fmt::Display for Value {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.py_str())
    }
}

impl From<f64> for Value {
    fn from(v: f64) -> Self {
        Value::Num(v)
    }
}

impl From<&str> for Value {
    fn from(s: &str) -> Self {
        Value::Str(s.to_string())
    }
}

impl From<String> for Value {
    fn from(s: String) -> Self {
        Value::Str(s)
    }
}

/// Hashable form of a [`Value`] with Python's dict equality.
#[derive(Clone, Debug, PartialEq, Eq, Hash)]
pub enum ValueKey {
    Int(i64),
    Float(u64),
    Str(String),
}

/// A whole, finite number.
pub fn is_int(v: f64) -> bool {
    v.is_finite() && v.fract() == 0.0
}

/// Python's `round(v, n)`: the nearest value with `n` decimals, halves to even, on the exact binary value.
pub fn py_round(v: f64, n: usize) -> f64 {
    if !v.is_finite() {
        return v;
    }
    format!("{v:.n$}").parse().unwrap_or(v)
}

/// Python's `round(v)`: the nearest whole number, halves to even.
pub fn py_round_int(v: f64) -> f64 {
    v.round_ties_even()
}

/// `key_facts.tidy`: rounded to 4 decimals; a whole number becomes an int.
pub fn tidy(v: f64) -> f64 {
    let r = py_round(v, 4);
    if r == 0.0 { 0.0 } else { r }
}

/// Python's `a % b`: the result has the sign of `b`.
pub fn py_mod(a: f64, b: f64) -> f64 {
    let r = a % b;
    if r != 0.0 && (r < 0.0) != (b < 0.0) { r + b } else { r }
}

/// Python's `a // b`.
pub fn py_floordiv(a: f64, b: f64) -> f64 {
    (a / b).floor()
}

/// Python's `str()` of a tidied number: an int prints with no point, a float like Python's `repr`.
pub fn num_str(v: f64) -> String {
    if is_int(v) && v.abs() < 1e16 {
        return format!("{}", v as i64);
    }
    py_float_repr(v)
}

/// "20,250": a whole number the way most engines write a long one.
pub fn num_with_commas(v: f64) -> String {
    let digits = num_str(v);
    let mut out = String::new();
    for (i, c) in digits.chars().enumerate() {
        if i > 0 && (digits.len() - i).is_multiple_of(3) {
            out.push(',');
        }
        out.push(c);
    }
    out
}

/// Python's `repr(float)`: the shortest digits that read back the same, fixed notation for exponents from -4 to 15,
/// else `1e-05` style.
pub fn py_float_repr(v: f64) -> String {
    if v.is_nan() {
        return "nan".into();
    }
    if v.is_infinite() {
        return if v > 0.0 { "inf".into() } else { "-inf".into() };
    }
    let sci = format!("{v:e}"); // shortest round-trip digits, e.g. "1.5e4" or "-2.5e-1"
    let (mantissa, exp) = sci.split_once('e').unwrap_or((&sci, "0"));
    let exp: i32 = exp.parse().unwrap_or(0);
    let negative = mantissa.starts_with('-');
    let digits: String = mantissa.chars().filter(char::is_ascii_digit).collect();
    let sign = if negative { "-" } else { "" };
    if (-4..16).contains(&exp) {
        let point = exp + 1; // digits before the point
        let body = if point <= 0 {
            format!("0.{}{}", "0".repeat((-point) as usize), digits)
        } else if point as usize >= digits.len() {
            format!("{}{}.0", digits, "0".repeat(point as usize - digits.len()))
        } else {
            format!("{}.{}", &digits[..point as usize], &digits[point as usize..])
        };
        return format!("{sign}{body}");
    }
    let rest = if digits.len() > 1 { format!("{}.{}", &digits[..1], &digits[1..]) } else { digits.clone() };
    let e_sign = if exp < 0 { "-" } else { "+" };
    format!("{sign}{rest}e{e_sign}{:02}", exp.abs())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn python_numbers() {
        assert_eq!(Value::Num(7000.0), Value::Num(7000.0));
        assert_ne!(Value::Num(7.0), Value::Str("7".into()));
        assert_eq!(Value::Num(15000.0).key(), Value::Num(15000.0).key());
        assert_eq!(py_round_int(2.5), 2.0);
        assert_eq!(py_round_int(289.998), 290.0);
        assert_eq!(tidy(4.833_333_333), 4.8333);
        assert_eq!(py_mod(-5.0, 720.0), 715.0);
        assert_eq!(num_str(15000.0), "15000");
        assert_eq!(num_str(2.5), "2.5");
        assert_eq!(py_float_repr(0.00001), "1e-05");
        assert_eq!(py_float_repr(0.0001), "0.0001");
        assert_eq!(py_float_repr(1e16), "1e+16");
        assert_eq!(py_float_repr(123.25), "123.25");
    }
}

use madad_days::money::{Unit, grouped, in_lakh, plain};

#[test]
fn lakh_and_crore_in_plain_numbers() {
    for (said, amount, help) in [
        ("2 lakh", 200_000, "200,000"),
        ("dhai lakh riyal", 250_000, "250,000"),
        ("25 Lakhs", 2_500_000, "2,500,000"),
        ("aadha lakh", 50_000, "50,000"),
        ("دو لاکھ ریال", 200_000, "200,000"),
        ("ڈیڑھ کروڑ", 15_000_000, "15,000,000"),
        ("1.5 crore", 15_000_000, "15,000,000"),
    ] {
        assert_eq!(plain(said, amount).as_deref(), Some(help), "{said}");
    }
}

#[test]
fn no_help_when_there_is_nothing_to_explain_or_it_does_not_fit() {
    for (said, amount) in [
        ("200,000 riyal", 200_000),
        ("two million", 2_000_000),
        ("we lack 200,000", 200_000),
        ("الفين ريال", 2_000),
        // Read wrong somewhere: better no help than a wrong one.
        ("2 lakh", 200),
        ("2 lakh", 200_000_000),
        ("", 5),
    ] {
        assert_eq!(plain(said, amount), None, "{said}");
    }
}

#[test]
fn plain_numbers_in_lakh_and_crore() {
    let lakh = |n: &str| Some((n.to_owned(), Unit::Lakh));
    let crore = |n: &str| Some((n.to_owned(), Unit::Crore));
    for (amount, words) in [
        (99_999, None),
        (100_000, lakh("1")),
        (250_000, lakh("2.5")),
        (1_205_000, lakh("12.05")),
        (123_456, None),
        (9_999_999, None),
        (10_000_000, crore("1")),
        (12_500_000, crore("1.25")),
        (1_500_000_000, crore("150")),
    ] {
        assert_eq!(in_lakh(amount), words, "{amount}");
    }
    assert_eq!(grouped(0), "0");
    assert_eq!(grouped(1_000), "1,000");
    assert_eq!(grouped(u64::MAX), "18,446,744,073,709,551,615");
}

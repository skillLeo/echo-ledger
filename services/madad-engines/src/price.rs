//! What a call costs, in millionths of a US dollar. The prices are the vendors' own list prices, with the page and the
//! day they were read; the vendor's bill is the truth.

use serde::Serialize;

/// One engine's price row.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
pub struct Price {
    pub rate: Rate,
    /// What the row leaves out or is not sure of.
    pub note: &'static str,
    /// The vendor's page.
    pub page: &'static str,
    /// The day the page was read.
    pub read_on: &'static str,
}

/// Amounts in micro-USD.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Rate {
    /// By the length of the clip.
    Sound {
        per_hour: u64,
        /// A shorter clip is billed as this long.
        min_billed_ms: u64,
        /// More per hour when names are sent.
        terms_per_hour: u64,
        /// More for each name sent, whatever the clip's length.
        per_term: u64,
    },
    /// By the length of the clip in whole steps, at least one: the vendor counts whole seconds, or whole credits.
    Steps { per_hour: u64, step_ms: u64 },
    /// By tokens, for a judge. The sound counts as input.
    Tokens { input_per_million: u64, output_per_million: u64, sound_per_second: u64 },
}

const HOUR_MS: u128 = 3_600_000;

impl Rate {
    /// A price by the hour alone.
    pub const fn per_hour(per_hour: u64) -> Rate {
        Rate::Sound { per_hour, min_billed_ms: 0, terms_per_hour: 0, per_term: 0 }
    }
}

impl Price {
    /// How long the vendor bills a clip of `ms`.
    pub fn billed_ms(&self, ms: u64) -> u64 {
        match self.rate {
            Rate::Sound { min_billed_ms, .. } => ms.max(min_billed_ms),
            Rate::Steps { step_ms, .. } => ms.max(1).checked_next_multiple_of(step_ms).unwrap_or(ms),
            Rate::Tokens { .. } => ms,
        }
    }

    /// The price of one clip of `ms` with `terms` names, rounded up: never less than the vendor takes.
    pub fn sound_cost(&self, ms: u64, terms: usize) -> u64 {
        let (per_hour, terms_per_hour, per_term) = match self.rate {
            Rate::Sound { per_hour, terms_per_hour, per_term, .. } => (per_hour, terms_per_hour, per_term),
            Rate::Steps { per_hour, .. } => (per_hour, 0, 0),
            Rate::Tokens { .. } => return 0,
        };
        let hourly = u128::from(per_hour) + if terms > 0 { u128::from(terms_per_hour) } else { 0 };
        let cost = (u128::from(self.billed_ms(ms)) * hourly).div_ceil(HOUR_MS) + u128::from(per_term) * terms as u128;
        u64::try_from(cost).unwrap_or(u64::MAX)
    }

    /// The price of one judge call, rounded up.
    pub fn token_cost(&self, input: u64, output: u64) -> u64 {
        let Rate::Tokens { input_per_million, output_per_million, .. } = self.rate else {
            return 0;
        };
        let cost = (u128::from(input) * u128::from(input_per_million) + u128::from(output) * u128::from(output_per_million))
            .div_ceil(1_000_000);
        u64::try_from(cost).unwrap_or(u64::MAX)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(rate: Rate) -> Price {
        Price { rate, note: "", page: "", read_on: "" }
    }

    #[test]
    fn a_clip_costs_its_seconds_rounded_up() {
        let price = row(Rate::per_hour(300_000));
        assert_eq!(price.sound_cost(3_600_000, 5), 300_000);
        assert_eq!(price.sound_cost(5_000, 0), 417, "416.67 is rounded up");
        assert_eq!(price.sound_cost(0, 0), 0);
    }

    #[test]
    fn a_minimum_and_the_price_of_names_count() {
        let price = row(Rate::Sound { per_hour: 111_000, min_billed_ms: 10_000, terms_per_hour: 0, per_term: 0 });
        assert_eq!((price.billed_ms(2_000), price.billed_ms(12_000)), (10_000, 12_000));
        assert_eq!(price.sound_cost(2_000, 0), price.sound_cost(10_000, 0));
        let price = row(Rate::Sound { per_hour: 200_000, min_billed_ms: 0, terms_per_hour: 50_000, per_term: 14 });
        assert_eq!(price.sound_cost(3_600_000, 0), 200_000);
        assert_eq!(price.sound_cost(3_600_000, 2), 250_028);
    }

    #[test]
    fn a_vendor_that_counts_in_steps_takes_the_whole_last_one() {
        let price = row(Rate::Steps { per_hour: 540_000, step_ms: 1_000 });
        assert_eq!([0, 1, 1_000, 1_001, 2_400].map(|ms| price.billed_ms(ms)), [1_000, 1_000, 1_000, 2_000, 3_000]);
        assert_eq!(price.sound_cost(2_400, 9), 450, "3 seconds at 0.54 USD an hour");
        let credits = row(Rate::Steps { per_hour: 210_000, step_ms: 600 });
        assert_eq!((credits.billed_ms(1_300), credits.sound_cost(1_300, 0)), (1_800, 105), "3 credits of 35 millionths");
        assert_eq!(price.billed_ms(u64::MAX), u64::MAX, "a nonsense length never stops us");
    }

    #[test]
    fn a_judge_costs_its_tokens() {
        let price = row(Rate::Tokens { input_per_million: 1_500_000, output_per_million: 7_500_000, sound_per_second: 32 });
        assert_eq!(price.token_cost(1_000_000, 0), 1_500_000);
        assert_eq!(price.token_cost(100, 10), 225);
        assert_eq!(price.sound_cost(5_000, 0), 0);
        assert_eq!(price.token_cost(u64::MAX, u64::MAX), u64::MAX, "a nonsense count never wraps around");
    }
}

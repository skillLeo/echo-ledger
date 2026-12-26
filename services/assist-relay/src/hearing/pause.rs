//! Finds the moment a person stops speaking, in the sound alone, so that a second engine can start before the line is
//! finished: the live engine takes up to a second to say so.
//!
//! Voice, then [`QUIET_MS`] of quiet, is a pause. When the person goes on, the question that was asked early is thrown
//! away: it did not hold the whole line. A line gets at most [`EARLY`] such questions, as a slow speaker with many pauses
//! must not cost many times as much.
//!
//! What is voice depends on the room: louder than anybody's silence, and clearly louder than this side's own noise, which
//! is followed all the time.

/// Quiet that makes a pause. A comma is about 200 ms.
pub const QUIET_MS: u64 = 300;
/// Early questions for one line.
pub const EARLY: u8 = 2;

/// One packet of the call's sound: each has one loudness.
const FRAME_MS: u64 = madad_sound::PACKET_MS;
/// Voice this short is a click or a knock.
const VOICE_MS: u64 = 60;
/// Less voice than this is a "hm", for which nobody is asked early.
const WORTH_MS: u64 = 300;
/// Quieter than this is silence in every room (-46 dBFS; 1.0 is the loudest there is).
const SILENCE: f32 = 0.005;
/// Voice is this many times as loud as the room (10 dB).
const ABOVE_ROOM: f32 = 3.2;
/// How fast the noise of the room is believed to grow: by a fifth in a second. It falls at once, so it stays below a long
/// speech, which has a quiet moment in every word.
const ROOM_GROWS: f32 = 1.004;
/// An early clip and a line may differ by this much and still be the same words: engines and ears put the edges of a word
/// differently.
pub(super) const EDGE_MS: u64 = 150;
/// No line has this much quiet in it: the live engines end one 1 to 2.6 s after its last word (web: `FirstEar`,
/// `AssemblyAiDriver`). What is said next is another line, also when nobody has said that the one before ended: the live
/// engine is away, or its line comes late.
const ANOTHER_LINE_MS: u64 = 3_000;

/// What happened on this side.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Turn {
    /// Somebody spoke from `from_ms` and stopped at `to_ms`: ask now.
    Paused { from_ms: u64, to_ms: u64 },
    /// They speak again, and it is the same line: throw away what was asked.
    GoesOn,
}

/// One side of a call.
#[derive(Debug, Default)]
pub struct Pauses {
    /// Where the next piece must begin.
    next_ms: Option<u64>,
    /// Since when the sound has had no hole.
    whole_since_ms: u64,
    /// Unknown until there is sound; the first of it is taken for the room, as calls seldom begin in the middle of a word.
    room: Option<f32>,
    /// First and last voice since the last line's end.
    voice: Option<(u64, u64)>,
    /// How much voice there was in it, and how much of it without a break until now.
    voiced_ms: u64,
    running_ms: u64,
    /// A pause was given out, and nobody has spoken since.
    paused: bool,
    early: u8,
    /// Where the last finished line ends.
    ended_ms: Option<u64>,
}

impl Pauses {
    /// How loud the next packets of this side are ([`madad_sound::Loudness`]), from `start_ms` on. A hole in the sound
    /// begins everything anew: nobody knows what was said in it.
    pub fn hear(&mut self, start_ms: u64, levels: &[f32]) -> Option<Turn> {
        let mut turn = None;
        if self.next_ms.is_some_and(|next| next != start_ms) {
            turn = self.paused.then_some(Turn::GoesOn);
            *self = Pauses {
                room: self.room,
                ended_ms: self.ended_ms,
                ..Pauses::default()
            };
        }
        if self.next_ms.is_none() {
            self.whole_since_ms = start_ms;
        }
        let mut at = start_ms;
        for level in levels {
            // The later one counts: a pause that is over before the caller hears of it needs no question.
            turn = self.frame(at, *level).or(turn);
            at += FRAME_MS;
        }
        self.next_ms = Some(at);
        turn
    }

    fn frame(&mut self, at: u64, level: f32) -> Option<Turn> {
        let room = self.room.unwrap_or(level);
        let voice = level > SILENCE.max(room * ABOVE_ROOM);
        self.room = Some(
            level
                .max(SILENCE / 10.0)
                .min(room.max(SILENCE / 10.0) * ROOM_GROWS),
        );
        // The sound can come behind its line, after a break of the connection. That line has been heard.
        let is_over = |ended: u64| at + FRAME_MS <= ended + EDGE_MS;
        if voice && self.ended_ms.is_some_and(is_over) {
            self.running_ms = 0;
            return None;
        }
        if voice {
            self.running_ms += FRAME_MS;
            if self.running_ms < VOICE_MS {
                return None;
            }
            // The first frames of it are voice too.
            let new = if self.running_ms < VOICE_MS + FRAME_MS {
                self.running_ms
            } else {
                FRAME_MS
            };
            self.voiced_ms += new;
            let end = at + FRAME_MS;
            self.voice = Some((self.voice.map_or(end - new, |(from, _)| from), end));
            return std::mem::take(&mut self.paused).then_some(Turn::GoesOn);
        }
        self.running_ms = 0;
        let (from_ms, to_ms) = self.voice?;
        let quiet = at + FRAME_MS - to_ms;
        if quiet >= ANOTHER_LINE_MS {
            (self.voice, self.voiced_ms) = (None, 0);
            (self.paused, self.early) = (false, 0);
            return None;
        }
        if self.paused || quiet < QUIET_MS || self.voiced_ms < WORTH_MS || self.early >= EARLY {
            return None;
        }
        // Voice right behind a hole began in it, as far as anybody knows: its first word is not there, and an engine that
        // hears the rest must not count for the line. What comes after this pause is heard as something new.
        if from_ms < self.whole_since_ms + QUIET_MS {
            (self.voice, self.voiced_ms) = (None, 0);
            return None;
        }
        self.paused = true;
        self.early += 1;
        Some(Turn::Paused { from_ms, to_ms })
    }

    /// The live engine finished a line that ends at `end_ms`: what is said after it belongs to the next one.
    pub fn line_ended(&mut self, end_ms: u64) {
        // The app sends a line again with each change.
        if self.ended_ms.is_some_and(|ended| end_ms <= ended) {
            return;
        }
        self.ended_ms = Some(end_ms);
        self.early = 0;
        self.paused = false;
        self.voiced_ms = 0;
        self.voice = self
            .voice
            .filter(|(_, to_ms)| *to_ms > end_ms + EDGE_MS)
            .map(|(from_ms, to_ms)| {
                let from_ms = from_ms.max(end_ms);
                self.voiced_ms = to_ms - from_ms;
                (from_ms, to_ms)
            });
    }
}

/// Whether what was asked early (voice from `early.0` to `early.1`) is the whole finished `line` and nothing else.
pub fn is_the_line(early: (u64, u64), line: (u64, u64)) -> bool {
    let all_of_it = early.0 <= line.0 + EDGE_MS && early.1 + EDGE_MS >= line.1;
    all_of_it && early.0 + 2 * EDGE_MS >= line.0 && early.1 <= line.1 + 2 * EDGE_MS
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A side with noise of one level under everything, fed in messages of 100 ms.
    struct Room {
        pauses: Pauses,
        at: u64,
        noise: f32,
        seed: u32,
    }

    impl Room {
        fn new(noise: f32) -> Self {
            Room {
                pauses: Pauses::default(),
                at: 0,
                noise,
                seed: 7,
            }
        }

        /// `ms` of sound as loud as `level`; what happened, with the end of the message in which it did.
        fn play(&mut self, level: f32, ms: u64) -> Vec<(u64, Turn)> {
            let mut turns = Vec::new();
            for _ in 0..ms / 100 {
                let samples: Vec<f32> = (0..1_600)
                    .map(|i| {
                        self.seed = self
                            .seed
                            .wrapping_mul(1_664_525)
                            .wrapping_add(1_013_904_223);
                        let noise = (self.seed >> 16) as f32 / 32_768.0 - 1.0;
                        let tone = (i as f32 * 0.08).sin() * level * std::f32::consts::SQRT_2;
                        tone + noise * self.noise * 1.732
                    })
                    .collect();
                let loud = |packet: &[f32; 320]| {
                    (packet.iter().map(|s| s * s).sum::<f32>() / 320.0).sqrt()
                };
                let levels: Vec<f32> = samples.as_chunks().0.iter().map(loud).collect();
                let turn = self.pauses.hear(self.at, &levels);
                self.at += 100;
                turns.extend(turn.map(|turn| (self.at, turn)));
            }
            turns
        }

        fn quiet(&mut self, ms: u64) -> Vec<(u64, Turn)> {
            self.play(0.0, ms)
        }

        fn voice(&mut self, ms: u64) -> Vec<(u64, Turn)> {
            self.play(0.1, ms)
        }
    }

    #[test]
    fn a_pause_is_found_300_ms_after_the_last_word() {
        for noise in [0.0, 0.002, 0.01] {
            let mut room = Room::new(noise);
            assert_eq!(room.quiet(1_000), [], "noise {noise}");
            assert_eq!(room.voice(2_000), [], "noise {noise}");
            assert_eq!(
                room.quiet(1_000),
                [(
                    3_300,
                    Turn::Paused {
                        from_ms: 1_000,
                        to_ms: 3_000
                    }
                )],
                "noise {noise}"
            );
            assert_eq!(room.quiet(30_000), [], "said once");
        }
    }

    #[test]
    fn a_comma_is_no_pause() {
        let mut room = Room::new(0.002);
        let turns = [
            room.quiet(500),
            room.voice(800),
            room.quiet(200),
            room.voice(800),
            room.quiet(200),
            room.voice(400),
        ];
        assert_eq!(turns.concat(), []);
        assert_eq!(
            room.quiet(500),
            [(
                3_200,
                Turn::Paused {
                    from_ms: 500,
                    to_ms: 2_900
                }
            )]
        );
    }

    #[test]
    fn who_goes_on_takes_the_question_back_and_a_line_gets_two_at_most() {
        let mut room = Room::new(0.002);
        room.quiet(500);
        room.voice(1_000);
        assert_eq!(room.quiet(500).len(), 1);
        assert_eq!(room.voice(1_000), [(2_100, Turn::GoesOn)]);
        assert_eq!(
            room.quiet(500),
            [(
                3_300,
                Turn::Paused {
                    from_ms: 500,
                    to_ms: 3_000
                }
            )],
            "from the first word on"
        );
        assert_eq!(room.voice(1_000), [(3_600, Turn::GoesOn)]);
        assert_eq!(
            room.quiet(500),
            [],
            "the third pause of this line asks nobody"
        );
        assert_eq!(room.voice(1_000), [], "so there is nothing to take back");

        room.pauses.line_ended(room.at);
        room.quiet(500);
        room.voice(1_000);
        assert_eq!(
            room.quiet(500),
            [(
                room.at - 200,
                Turn::Paused {
                    from_ms: room.at - 1_500,
                    to_ms: room.at - 500
                }
            )]
        );
    }

    #[test]
    fn what_is_said_while_the_line_is_being_finished_belongs_to_the_next() {
        let mut room = Room::new(0.0);
        room.quiet(500);
        room.voice(1_000);
        room.quiet(400);
        room.voice(600);
        // The live engine now says that a line ended at 1.5 s.
        room.pauses.line_ended(1_500);
        assert_eq!(
            room.quiet(500),
            [(
                2_800,
                Turn::Paused {
                    from_ms: 1_500,
                    to_ms: 2_500
                }
            )]
        );
        // The same line again, with a price that is clear now: nothing of the next one is forgotten.
        room.pauses.line_ended(1_500);
        assert_eq!(room.voice(100), [(3_100, Turn::GoesOn)]);
        // Nothing was said after this one.
        room.pauses.line_ended(3_100);
        assert_eq!(room.quiet(2_000), []);
    }

    #[test]
    fn the_sound_of_a_line_that_is_over_asks_nobody_and_does_not_belong_to_the_next() {
        let mut room = Room::new(0.002);
        room.quiet(500);
        // After a break the app's words are here before the sound they were made from.
        room.pauses.line_ended(1_500);
        assert_eq!([room.voice(1_000), room.quiet(500)].concat(), []);
        assert_eq!(room.voice(1_000), []);
        let next = Turn::Paused {
            from_ms: 2_000,
            to_ms: 3_000,
        };
        assert_eq!(room.quiet(500), [(3_300, next)]);
    }

    #[test]
    fn a_line_that_never_came_is_not_heard_with_the_next_one() {
        let mut room = Room::new(0.002);
        room.quiet(500);
        room.voice(1_000);
        assert_eq!(room.quiet(500).len(), 1);
        // The live engine was away: nobody says that this line has ended.
        assert_eq!([room.quiet(6_000), room.voice(1_000)].concat(), []);
        let next = Turn::Paused {
            from_ms: 8_000,
            to_ms: 9_000,
        };
        assert_eq!(room.quiet(500), [(9_300, next)]);
    }

    /// The live engine ends a line a second after its last word, so no line has so long a quiet in it. Nobody has said that
    /// the first one ended: the live engine is away, or the app could not tell it here.
    #[test]
    fn two_lines_with_a_long_quiet_between_them_are_never_one_question() {
        for quiet_ms in [3_000, 5_200] {
            let mut room = Room::new(0.002);
            room.quiet(500);
            room.voice(2_500);
            assert_eq!(room.quiet(quiet_ms).len(), 1);
            let from_ms = room.at;
            // What was asked for the first line stays: its line may still come.
            assert_eq!(room.voice(1_800), [], "{quiet_ms} ms");
            let next = Turn::Paused {
                from_ms,
                to_ms: from_ms + 1_800,
            };
            assert_eq!(room.quiet(500), [(from_ms + 2_100, next)], "{quiet_ms} ms");
        }
        // Somebody who stops to think for as long as a live engine waits is still in the same line.
        for quiet_ms in [1_000, 2_500] {
            let mut room = Room::new(0.002);
            room.quiet(500);
            room.voice(1_000);
            assert_eq!(room.quiet(quiet_ms).len(), 1);
            let goes_on = (room.at + 100, Turn::GoesOn);
            assert_eq!(room.voice(1_000), [goes_on], "{quiet_ms} ms");
            let to_ms = room.at;
            let whole = Turn::Paused {
                from_ms: 500,
                to_ms,
            };
            assert_eq!(room.quiet(500), [(to_ms + 300, whole)], "{quiet_ms} ms");
        }
    }

    #[test]
    fn a_click_and_a_hm_ask_nobody() {
        let mut pauses = Pauses::default();
        let (click, silence) = ([0.6; 2], [0.0; 50]);
        assert_eq!(pauses.hear(0, &click), None);
        assert_eq!(pauses.hear(40, &silence), None);

        let mut room = Room::new(0.002);
        room.quiet(500);
        assert_eq!([room.voice(200), room.quiet(2_000)].concat(), []);
    }

    #[test]
    fn a_loud_room_is_no_voice_and_voice_above_it_is() {
        let mut room = Room::new(0.02);
        assert_eq!(
            room.quiet(20_000),
            [],
            "a fan or a street from the first moment on"
        );
        room.pauses.line_ended(room.at);
        assert_eq!([room.voice(1_500), room.quiet(500)].concat().len(), 1);

        // Somebody turns a fan on. For a while it may pass for voice; then a pause is found again.
        room.noise = 0.05;
        room.quiet(10_000);
        room.pauses.line_ended(room.at);
        assert_eq!([room.play(0.4, 1_500), room.quiet(500)].concat().len(), 1);
    }

    #[test]
    fn a_long_speech_does_not_become_the_room() {
        let mut room = Room::new(0.002);
        room.quiet(500);
        assert_eq!(room.voice(8_000), []);
        assert_eq!(room.quiet(500).len(), 1);
    }

    #[test]
    fn a_hole_in_the_sound_begins_anew() {
        let mut room = Room::new(0.0);
        room.quiet(500);
        room.voice(1_000);
        assert_eq!(room.quiet(500).len(), 1);
        room.at += 700;
        assert_eq!(
            room.quiet(100),
            [(room.at, Turn::GoesOn)],
            "nobody knows what was said in it"
        );
        assert_eq!(room.quiet(1_000), []);

        room.voice(1_000);
        room.at += 700;
        assert_eq!(
            room.quiet(1_000),
            [],
            "voice before the hole is no pause after it"
        );
    }

    #[test]
    fn voice_right_behind_a_hole_asks_nobody_and_the_next_line_does() {
        for (quiet_ms, asks) in [(0, 0), (200, 0), (300, 1)] {
            let mut room = Room::new(0.002);
            room.quiet(500);
            // A lost piece: the first word of the line may have been in it.
            room.at += 100;
            room.quiet(quiet_ms);
            assert_eq!(room.voice(1_000), []);
            assert_eq!(room.quiet(700).len(), asks, "{quiet_ms} ms behind the hole");
            room.pauses.line_ended(room.at - 700);
            assert_eq!([room.voice(1_000), room.quiet(500)].concat().len(), 1);
        }
    }

    #[test]
    fn a_line_with_its_start_in_a_hole_is_nobodys_and_blocks_no_later_pause() {
        let mut room = Room::new(0.002);
        room.quiet(500);
        room.at += 100;
        let hole_ends = room.at;
        assert_eq!([room.voice(600), room.quiet(300)].concat(), []);
        // The person goes on, and the live engine has not finished anything: this may be asked, but it is not the line that
        // began in the hole or up to the edge of an ear behind it.
        let from_ms = room.at;
        room.voice(1_000);
        let pause = Turn::Paused { from_ms, to_ms: room.at };
        assert_eq!(room.quiet(500), [(room.at - 200, pause)]);
        assert!(!is_the_line((from_ms, room.at - 500), (hole_ends + EDGE_MS, room.at - 500)));
    }

    #[test]
    fn an_early_clip_counts_only_for_the_whole_line() {
        let line = (1_000, 3_000);
        for (early, is) in [
            ((1_000, 3_000), true),
            ((900, 3_200), true),
            ((1_150, 2_850), true),
            ((1_200, 3_000), false), // the first word is missing
            ((1_000, 2_800), false), // the last one
            ((600, 3_000), false),   // words of the line before
            ((1_000, 3_400), false), // of the line after
        ] {
            assert_eq!(is_the_line(early, line), is, "{early:?}");
        }
    }
}

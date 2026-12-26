// What is left of Groq's day. Its free plan hears 100 clips a day, for our whole account and whoever asks, and every answer
// says how many are left (https://console.groq.com/docs/rate-limits, read on 26 December 2026). The last word is kept in a
// small file, so that the next machine knows it before it asks. There is no key and no word of a call in it.

import { readFileSync, renameSync, writeFileSync } from 'node:fs';

/** Behind AssemblyAI Groq is asked only in a doubt, or when AssemblyAI has no answer: so often in one play. */
export const MOST_OF_A_PLAY = 6;
const DAY_MS = 86_400_000;

/** A word is good for one day. Until then it is taken as it is, though Groq gives back a clip now and then. */
export const stillGood = (day) => (day && Date.now() - Date.parse(day.said_at) < DAY_MS ? day : undefined);

export function readDay(file) {
  try {
    const { left, of, said_at } = JSON.parse(readFileSync(file, 'utf8'));
    return Number.isInteger(left) && Number.isFinite(Date.parse(said_at)) ? stillGood({ left, of, said_at }) : undefined;
  } catch {
    return undefined;
  }
}

/** Nobody ever reads half a file. */
export function keepDay(file, day) {
  writeFileSync(`${file}.${process.pid}`, JSON.stringify(day));
  renameSync(`${file}.${process.pid}`, file);
}

const times = (n) => `${n} ${n === 1 ? 'time' : 'times'}`;
const leftOf = ({ left, of }) => `${left}${of ? ` of ${of}` : ''} left today`;
const clock = (at) => new Date(at).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

/** How often Groq was asked, for a table: what WayOut.groq says. */
export const groqSays = ({ asked, held_back, ...day }) => `${times(asked)}${held_back ? `, and ${times(held_back)} not, for a play may ask it ${MOST_OF_A_PLAY} times` : ''}; ${day.left === undefined ? 'it has not said how many are left today' : `${leftOf(day)}, as of ${clock(day.said_at)}`}`;

/** Why a play does not begin, and the exit code of a play that did not. */
export const NOT_PLAYED = 3;
export const notEnough = (day, needs) => Object.assign(new Error(`Groq has ${leftOf(day)}, as of ${clock(day.said_at)}, and a play may use ${needs}. If it has more by now: --groq-left <number>`), { exit_code: NOT_PLAYED });

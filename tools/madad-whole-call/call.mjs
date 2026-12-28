// A call as calls/*.json writes it down, made into two tapes and the answers of the pretend companies.
//
// No voice is needed. A line is a tone, and its loudness says which line it is: line 3 is 3000 at its loudest. Every engine
// finds its answer by it, however the clip was cut. The live engine gets the sound as it is; an engine that hears a line
// again gets it out of Opus, a little louder or quieter.

import { readFileSync } from 'node:fs';

export const RATE = 16_000;
/** One wave of the tone is 32 samples, and every one of them has a sample at its very top. */
const WAVE = 32;
const LOUDER_BY = 1000;
/** A voice comes and goes; one that stops at its loudest is a hole in the sound for the app (services/madad-sound/src/measured.rs). */
const FADES_MS = 20;
/** Opus makes a tone a little louder or quieter: up to 1.4% was seen. The lines are further apart than twice this. */
const AFTER_OPUS = 0.03;
const MOST_LINES = 16;
const PRESSED_AFTER_MS = 2_000;

/** The checking model at tools/madad-pretend-engines. */
export const MODEL = 'claude-messages';
/** And the one that translates every line, when the server names no other one (MADAD_TRANSLATES). */
export const EVERY_LINE = 'gpt-6-luna';
/** How the question about any finished line begins, to tell it from the others that go to the same company (services/madad-translate). */
const ASKS_EVERY_LINE = 'Translate one line of a live business phone call';
/** The models that the server names for every line, the first one first. */
export const translatorsOf = ({ by }) => by.split(',');
/** Whether a pretend company was asked for a finished line. */
export const isEveryLine = ({ method, body }) => method === 'POST' && body.includes(ASKS_EVERY_LINE);
/** How the question of the look for problems begins (services/assist-relay/src/checks/look.rs). */
export const ASKS_LOOK = 'You help a program that follows a business call between ME (our user) and THEM (the other side).';
/** Whether a company was asked what a line of the call is about. */
export const isLook = ({ method, body }) => method === 'POST' && body.includes(ASKS_LOOK);
/** The engines that hear a line again, when the call names none: the third of each row of the relay, asked while the first two are not open. */
const EARS = ['gpt-transcribe'];
/** Asked about more of the call an engine gets 1.5 s more on both sides; the usual clip has 0.3 s (services/madad-engines). */
const MORE_OF_THE_CALL_MS = 2_000;
/** Where the number of a line begins, also as the first word of a sentence. */
const NUMBER = / (?:(?:[Tt]wo|[Tt]hree|[Ff]our|[Ff]ive|[Ss]ix|[Ss]even|[Ee]ight|[Nn]ine) thousand|بثلاثة آلاف|تین ہزار)/;
const THOUSANDS = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine'];

const HERE = new URL('./calls/', import.meta.url);
/** The first test call, for a machine that stands (stand.mjs). seen.mjs says what must be seen in it, and nothing else of it is checked. */
export const TEST_CALL = 'harbour';
/** Every call that is checked in all its parts, the one with the faults first. */
export const CALLS = ['ten-lines', 'changes', 'wrong-price', 'agreed', 'will-see-en', 'will-see-ar', 'will-see-ur', 'doubts-en', 'doubts-ar', 'doubts-ur', 'all-of-me', 'added-name'];

/**
 * The call, each line with its number, its loudness and its place. A call with `rounds` says its lines so many times, one
 * round after the other: they sound the same each time, and their place tells them apart. With `every_line` a model
 * translates every finished line, and that is what it writes of one; `by` is its name, or two names with a comma, and a line waits
 * `within_ms` for it. A `customer` is not on the list of our trial.
 */
export function readCall(name, { rounds, grant_s, ends_ms, every_line, by = EVERY_LINE, within_ms, translator_cents, customer = false } = {}) {
  const call = JSON.parse(readFileSync(new URL(`${name}.json`, HERE), 'utf8'));
  call.rounds = rounds ?? call.rounds ?? 1;
  if (grant_s !== undefined) call.grant_s = grant_s;
  if (ends_ms !== undefined) call.ends_ms = ends_ms;
  let at = call.starts_ms;
  call.name = name;
  Object.assign(call, { every_line, by, within_ms, translator_cents, customer });
  call.ears ??= EARS;
  // A line that only voices say has no tone: it is small talk, and there are not enough loudnesses for all.
  const tones = call.lines.map((line, i) => ({ ...line, n: i + 1 })).filter((line) => !line.only_voices);
  const said = Array.from({ length: call.rounds }, (_, round) => tones.map((line) => ({ ...line, n: line.n + round * call.lines.length }))).flat();
  call.lines = said.map((line, i) => {
    const start_ms = at;
    at += line.ms + call.pause_ms;
    return { ...line, loudness: ((i % tones.length) + 1) * LOUDER_BY, start_ms, end_ms: start_ms + line.ms };
  });
  // What our user presses after a line: it is settled by then, and nobody speaks yet. "name.add" is "Add this name" with the name `adds`.
  call.commands = call.lines.filter((line) => line.then).map(({ then, adds, end_ms }) => ({ command: then, ...(adds && { name: adds }), at_ms: end_ms + PRESSED_AFTER_MS }));
  call.duration_ms = at - call.pause_ms + call.ends_ms;
  if (call.lines.some((line) => line.ms % 10) || tones.length > MOST_LINES) throw new Error(`${name}: a line lasts whole 10 ms, and there are at most ${MOST_LINES} of them`);
  return call;
}

/** The sound of one side: 16-bit samples, the other side's lines are silence. */
export function tapeOf(call, side) {
  const tape = new Int16Array((call.duration_ms * RATE) / 1000);
  for (const line of call.lines.filter((one) => one.side === side)) {
    const from = (line.start_ms * RATE) / 1000;
    const [samples, fades] = [(line.ms * RATE) / 1000, (FADES_MS * RATE) / 1000];
    for (let i = 0; i < samples; i++) tape[from + i] = Math.round(line.loudness * Math.min(1, i / fades, (samples - i) / fades) * Math.sin((2 * Math.PI * i) / WAVE));
  }
  return Buffer.from(tape.buffer);
}

/** The first three words of a line as an engine may write them: a comma, a full stop or nothing between them, and digits. */
function waysToWrite(text) {
  const words = text.replace(NUMBER, (number) => ` ${number.trim().replace(' ', '_')}`).split(/\s+/).slice(0, 3).map((word) => word.replace(/[.,?!]+$/, ''));
  const forms = (word) => {
    const thousands = THOUSANDS.indexOf(word.split('_')[0].toLowerCase());
    return word.includes('_') && thousands >= 0 ? [word.replace('_', ' '), `${thousands},000`, `${thousands}000`] : [word];
  };
  const capital = (word) => word[0].toUpperCase() + word.slice(1);
  return words.slice(1).reduce((ways, word) => ways.flatMap((before) => forms(word).flatMap((one) => [`${before} ${one}`, `${before}, ${one}`, `${before}. ${capital(one)}`])), forms(words[0]));
}

/**
 * What the pretend checking model says of a line, by the words the line begins with: up to its number, which the relay may
 * write in digits. A line without a `look` is small talk to it. A `new_topic` is one that no fact of the file is about yet: it
 * has the name that was spoken, in the language of the line. A later line in another language calls it `c-1`, as the relay
 * does. A `topic` that the relay did not give to the model makes the whole answer worth nothing: no offer comes.
 * `f` is the price of the line when it is not the first fact: "Yes, five thousand" has a yes before it.
 * It translates too: with `by_model`, or as the live engine does it. And it writes the sentence `say` when a price has changed.
 * With `voices` a real engine writes the line, with its own commas and digits: then it is known by its first three words.
 */
export function looksOf(call, { voices = false } = {}) {
  const answer = ({ topic, new_topic, ...look } = {}, language) => JSON.stringify({
    act: look.act ?? 'small_talk', use: 'now', facts: topic || new_topic ? [{ f: look.f ?? 'f1', topic: topic ?? 'new', is: 'total', use: 'now', better: 'unknown', covers: [] }] : [],
    includes: [], open: [], new_topics: new_topic ? [{ key: 'new', kind: 'price', names: { [language]: new_topic } }] : [], asks_me: look.asks_me ?? false, answer_from: look.answer_from ?? 'none',
  });
  const about = call.lines.filter((line) => line.look).flatMap((line) => [line.text.split(NUMBER)[0], ...(voices ? waysToWrite(line.text) : [])].map((begins) => ({
    engine: MODEL, asks: `"line":{"side":"${line.side}","lang":"${call.sides[line.side].speaks}","text":"${begins}`, writes: answer(line.look, call.sides[line.side].speaks),
  })));
  const translations = call.lines.filter((line) => line.by_model ?? line.translated).map((line) => ({ engine: MODEL, asks: `<line>\n${line.text}\n</line>`, writes: line.by_model ?? line.translated }));
  // A card asks for a sentence: what is spoken, and under it what it means (services/assist-relay/src/checks/say.rs).
  const sentences = call.lines.filter(({ say }) => say).map(({ say }) => ({ engine: MODEL, asks: '"about":"changed_since_agreed"', writes: `${say.speak}\n${say.read}` }));
  return [...about, ...translations, ...sentences, { engine: MODEL, writes: answer() }];
}

/** What the pretend companies answer (tools/madad-pretend-engines/README.md, "The answers"). */
export function answersOf(call) {
  const tones = call.lines.slice(0, call.lines.length / (call.rounds ?? 1));
  const live = tones.map(({ loudness, text, translated }) => ({ engine: 'soniox-live', clip: loudness, text, ...(translated && { translated }) }));
  // An answer goes by the exact loudness, so there is one for each that Opus can make of a line. `hears` says what an engine
  // makes of the line, and as a second text what it hears when it is asked about more of the call. Without it, it stays with
  // `again`, or with the words of the live engine.
  const again = tones.flatMap(({ loudness, ms, text, again: other, hears = {} }) => {
    const [least, most] = [1 - AFTER_OPUS, 1 + AFTER_OPUS].map((times) => Math.round(loudness * times));
    const own = Object.entries(hears).flatMap(([engine, said]) => {
      const [first, later] = [said].flat();
      return [...(later ? [{ engine, longer_than_ms: ms + MORE_OF_THE_CALL_MS, text: later }] : []), { engine, text: first }];
    });
    return Array.from({ length: most - least + 1 }, (_, i) => [...own, { text: other ?? text }].map((row) => ({ ...row, clip: least + i }))).flat();
  });
  // Said of nobody else's question: a doubtful line has no speaker in it.
  const every = call.every_line ? translatorsOf(call).flatMap((model) => tones.filter((line) => line.translated).map((line) => ({
    ...(model === EVERY_LINE ? { engine: EVERY_LINE, asks: `</speaker>\n<line>\n${line.text}\n</line>` } : { engine: MODEL, asks: `</to>\n<line>\n${line.text}\n</line>` }),
    writes: call.every_line(line, model),
  }))) : [];
  return [...live, ...again, ...every, ...looksOf(call)];
}

/** The line a clip of an engine is, by its loudness; undefined when it is none of them. */
export function lineOf(call, loudest) {
  return call.lines.find((line) => Math.abs(loudest - line.loudness) < LOUDER_BY / 2);
}

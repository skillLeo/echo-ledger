// Munsit, both models (munsit and munsit-en-ar), as its pages describe it, read on 25 December 2026:
//   https://docs.munsit.com/speech-to-text/transcribe and https://docs.munsit.com/openapi.json
//   https://docs.munsit.com/errors
//
// Its odd sides are kept on purpose: munsit-en-ar gives no word times unless asked; how sure it is comes only when asked;
// a language it does not know is no error; sound and text stay with the vendor. The page says they are deleted "through
// the history endpoints", but no page shows that call. So here it does not exist, and the copy stays: a driver that takes
// the 404 for "it is gone" is seen in `copies`. What the pages do not say is marked "guessed".

import { randomUUID } from 'node:crypto';
import { formOf, soundKind } from '../read.mjs';
import { Mistake } from '../mistake.mjs';
import { phrasesOf } from '../said.mjs';

const MODELS = ['munsit', 'munsit-en-ar'];
const LONGEST_MS = 3 * 60 * 60 * 1000;

const refuse = (status, errorCode, errorMessage) => ({ status, json: { errorCode, errorMessage } });
/** "Request validation failed." That a sound it cannot read is one of these is guessed. */
const invalid = (message) => refuse(400, 40001, message);

function transcribe({ parts, pick, store }) {
  const form = formOf(parts);
  if (form.text('audio_url') !== undefined) throw new Mistake('this pretend Munsit fetches nothing: send the clip as file');
  const sound = form.file('file')?.body;
  if (!sound?.length) return refuse(400, 40013, 'No audio source given — supply file or audio_url');
  const model = form.text('model') ?? 'munsit';
  if (!MODELS.includes(model)) return invalid(`model must be one of: ${MODELS.join(', ')}`);
  // Which files it takes is on no page: guessed that raw samples are none.
  if (soundKind(sound) === null) return invalid('The audio file could not be read');
  const asked = (name, usual) => (form.text(name) ?? String(usual)) === 'true';
  const { row, ms } = pick(sound, { languages: [model === 'munsit' ? 'ar' : form.text('language')].filter(Boolean) });
  if (ms > LONGEST_MS) return refuse(413, 41303, 'The audio is longer than 3 hours');
  if (!row) return null;

  const phrases = phrasesOf(row, ms);
  const timestamps = phrases.flatMap((phrase) => phrase.words.map((word) => ({
    word: word.text,
    ...(word.start_ms !== undefined && { start: word.start_ms / 1000, end: word.end_ms / 1000 }),
    ...(asked('return_confidence', false) && { confidence: word.confidence ?? phrase.confidence ?? 0.9 }),
  })));
  const transcriptionId = randomUUID();
  store.keep('transcript', transcriptionId);
  // "Rounded down to whole credits."
  const credits = Math.floor(ms / 600);
  return {
    status: 200,
    json: {
      statusCode: 200,
      data: {
        transcriptionId,
        transcription: phrases.map((phrase) => phrase.text).join(' '),
        duration: ms / 1000,
        // Guessed: that the list is empty when it was not asked for.
        timestamps: asked('return_timestamps', model === 'munsit') ? timestamps : [],
        summary: '',
        stats: { creditsConsumed: credits, billing: { total_credits: credits, price_version: '2026-11' } },
      },
      message: 'Success',
    },
  };
}

export default {
  id: 'munsit',
  key: { header: 'x-api-key' },
  wrong: invalid,
  routes: { 'POST /api/v1/audio/transcribe': transcribe },
  refuse: {
    key: refuse(401, 40101, 'Invalid API key'),
    money: refuse(402, 40201, 'Insufficient wallet balance'),
    busy: refuse(429, 42901, 'Concurrency limit exceeded'),
    // The page has no 503.
    down: refuse(500, 50001, 'Internal server error'),
  },
};

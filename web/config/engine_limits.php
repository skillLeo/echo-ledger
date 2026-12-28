<?php

declare(strict_types=1);

/*
 * How long the server waits for an engine that writes a finished recording (App\Stt\EngineLimits). After it the next engine
 * of the language takes the recording. The one place for these numbers; a changed one needs `php artisan config:cache`.
 *
 * Checked on 2026-12-28. The companies say: Groq ten minutes of sound in 2 to 4 seconds, AssemblyAI an hour in 35 seconds,
 * Soniox an hour in "minutes". Our own server saw slower ones in its last 30 days, waiting in our queue included: Groq up to 245
 * seconds for a recording under ten minutes and 648 for one under thirty (several pieces), Soniox up to 39 minutes for one
 * under thirty. The limits stand above these, so that an answer which is still coming is not given up and paid for twice.
 */
return [
    // No connection at all.
    'connect_seconds' => (int) env('ENGINE_CONNECT_SECONDS', 15),

    // An engine that answers with the text in the same call (Groq): a piece of ten minutes may take four minutes.
    'answer' => [
        'base_seconds' => (float) env('ENGINE_ANSWER_BASE_SECONDS', 120),
        'per_audio_second' => (float) env('ENGINE_ANSWER_PER_AUDIO_SECOND', 0.2),
        // Also for sound whose length nobody knows.
        'most_seconds' => (float) env('ENGINE_ANSWER_MOST_SECONDS', 600),
    ],

    // Sending the file to an engine that writes the text later (Soniox, AssemblyAI). Two files for one recording and the
    // start of both jobs must fit into TranscribeFinalJob::$timeout.
    'send' => [
        'base_seconds' => (float) env('ENGINE_SEND_BASE_SECONDS', 60),
        'bytes_per_second' => (float) env('ENGINE_SEND_BYTES_PER_SECOND', 250_000),
        'most_seconds' => (float) env('ENGINE_SEND_MOST_SECONDS', 360),
    ],

    // A job the engine has taken and does not finish.
    'finish' => [
        'base_minutes' => (float) env('ENGINE_FINISH_BASE_MINUTES', 45),
        'per_audio_minute' => (float) env('ENGINE_FINISH_PER_AUDIO_MINUTE', 0.5),
        'most_minutes' => (float) env('ENGINE_FINISH_MOST_MINUTES', 360),
    ],

    // A long recording sent piece by piece goes on in a new run after this, before TranscribeFinalJob::$timeout (900) kills it.
    'run_seconds' => (int) env('ENGINE_RUN_SECONDS', 780),
];

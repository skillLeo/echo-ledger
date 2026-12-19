<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Services\Documents\DocumentReader;

/**
 * Get ready's model calls (V23-14): reading PDFs and photos (DocumentReader), a long document's digest, the
 * preparation itself (one structured call) and a correction ("Something wrong? Tell me"). Everything it reads is the
 * person's own material; it is never used for training.
 */
interface AssistPrepAi extends DocumentReader
{
    /**
     * A short digest of a long document, at most `assist_prep.digest_tokens`.
     *
     * @return array{text: string, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     *
     * @throws AssistPrepFailed
     */
    public function digest(string $text): array;

    /**
     * The preparation, as the schema of AssistPrepBuild::schema() says, from [$input] (AssistPrepBuild::input()).
     *
     * @param  array<string, mixed>  $input
     * @return array{data: array<string, mixed>, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     *
     * @throws AssistPrepFailed when the provider is not set up, refuses, can't be reached or doesn't answer with it
     */
    public function build(array $input, string $model): array;

    /**
     * The preparation again after the person's [$correction], changing only what the correction is about.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $input
     * @return array{data: array<string, mixed>, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     *
     * @throws AssistPrepFailed
     */
    public function correct(array $result, string $correction, array $input, string $model): array;
}

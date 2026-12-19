<?php

declare(strict_types=1);

namespace App\Services\Documents;

/**
 * What reads the documents the server can't read by itself: a PDF (pages as images plus their text, so scanned and Urdu
 * PDFs work) and a photo, through a model.
 */
interface DocumentReader
{
    /**
     * @return array{text: string, pages: int, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     */
    public function pdfText(string $pdf, string $name): array;

    /**
     * @return array{text: string, model: string, tokens: array{input: int, cached: int, written: int, output: int}}
     */
    public function imageText(string $bytes, string $mime, string $name): array;
}

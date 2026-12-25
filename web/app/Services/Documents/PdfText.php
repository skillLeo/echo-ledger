<?php

declare(strict_types=1);

namespace App\Services\Documents;

/** What PageText found in a PDF: a state (PopplerTool's), and its pages when that is `ok`. */
final class PdfText
{
    /** @param list<PdfPage> $pages */
    public function __construct(public readonly string $state, public readonly array $pages = []) {}

    public function ok(): bool
    {
        return $this->state === PopplerTool::OK;
    }

    /** A page by its number (1-based). */
    public function page(int $number): ?PdfPage
    {
        return $this->pages[$number - 1] ?? null;
    }

    /** All pages as a file's text is stored: each page starts with its mark, which PassageSearch splits at. */
    public function text(): string
    {
        return implode("\n\n", array_map(fn (PdfPage $page): string => rtrim("=== Page {$page->number} ===\n".$page->text), $this->pages));
    }
}

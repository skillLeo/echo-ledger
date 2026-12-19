<?php

declare(strict_types=1);

use App\Services\Documents\DocumentReader;
use App\Services\Documents\DocumentText;
use Tests\TestCase;

uses(TestCase::class);

/*
 * The shared document reader (V23-14): projects' files and prep bubbles read the same way. Word and text on the server,
 * PDFs and photos through the model, with the Word size guard and the photo scaled before it is read.
 */

function documentTextReader(): DocumentReader
{
    return new class implements DocumentReader
    {
        public array $sent = [];

        public function pdfText(string $pdf, string $name): array
        {
            $this->sent[] = ['pdf', strlen($pdf)];

            return ['text' => '=== Page 1 ===\nScanned CV', 'pages' => 1, 'model' => 'claude-haiku-5-5', 'tokens' => ['input' => 10, 'cached' => 0, 'written' => 0, 'output' => 5]];
        }

        public function imageText(string $bytes, string $mime, string $name): array
        {
            $this->sent[] = ['image', $mime, getimagesizefromstring($bytes)];

            return ['text' => 'Photo text', 'model' => 'claude-haiku-5-5', 'tokens' => ['input' => 10, 'cached' => 0, 'written' => 0, 'output' => 5]];
        }
    };
}

function documentTextDocx(string $body): string
{
    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>'.$body.'</w:t></w:r></w:p><w:p><w:r><w:t>Line two</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

it('knows the types it reads, from the declared type or the name', function () {
    expect(DocumentText::type('application/pdf', 'x'))->toBe('application/pdf')
        ->and(DocumentText::type(null, 'cv.DOCX'))->toBe('application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        ->and(DocumentText::type(null, 'notes.markdown'))->toBe('text/markdown')
        ->and(DocumentText::type('image/heic', 'p.heic'))->toBeNull()
        ->and(DocumentText::type(null, 'photo.JPG'))->toBe('image/jpeg')
        ->and(DocumentText::type('image/png', 'x.png'))->toBe('image/png')
        ->and(DocumentText::type('audio/mpeg', 'song.mp3'))->toBeNull();
});

it('reads Word and text files on the server, and PDFs and photos through the model', function () {
    $reader = documentTextReader();
    $text = new DocumentText($reader);

    expect($text->read(documentTextDocx('Ayesha &amp; Co'), 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'cv.docx')['text'])->toBe("Ayesha & Co\nLine two")
        ->and($text->read("# Notes\nOne", 'text/markdown', 'n.md')['text'])->toBe("# Notes\nOne")
        ->and($text->read('%PDF-1.4', 'application/pdf', 'cv.pdf'))->toMatchArray(['text' => '=== Page 1 ===\nScanned CV', 'pages' => 1, 'model' => 'claude-haiku-5-5']);
    $png = (function (): string {
        $image = imagecreatetruecolor(3000, 1000);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    expect($text->read($png, 'image/png', 'p.png')['text'])->toBe('Photo text');
    $sent = $reader->sent[1];
    expect($sent[1])->toBe('image/jpeg')->and([$sent[2][0], $sent[2][1]])->toBe([1568, 523]);
});

it('refuses a Word file whose body unpacks too large, and counts a PDF\'s pages', function () {
    $huge = documentTextDocx(str_repeat('a', DocumentText::MAX_WORD_BODY_BYTES + 10));
    expect(fn () => DocumentText::docxText($huge))->toThrow(RuntimeException::class);
    expect(DocumentText::pdfPages("<< /Type /Pages /Count 3 >>\n<< /Type /Page >>\n<< /Type /Page >>\n<</Type/Page>>"))->toBe(3)
        ->and(DocumentText::pdfPages('no pages here'))->toBeNull();
});

it('tags the language of a text', function () {
    expect(DocumentText::language('I sold textiles to forty shops.'))->toBe('en')
        ->and(DocumentText::language('میں نے چالیس دکانوں کو کپڑا بیچا'))->toBe('ur')
        ->and(DocumentText::language('Main ne 40 shops ko kapra becha hai aur mera target poora hua'))->toBe('roman_ur')
        ->and(DocumentText::language('Main Laravel developer hoon. میں نے'))->toBe('mixed')
        ->and(DocumentText::language(''))->toBeNull();
});

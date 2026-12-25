<?php

declare(strict_types=1);

use App\Services\Documents\DocumentReader;
use App\Services\Documents\DocumentText;
use App\Services\Documents\PdfTool;
use Tests\TestCase;

require_once __DIR__.'/../Support/pdf_fixture.php';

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
            $this->sent[] = ['pdf', strlen($pdf), $pdf];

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
        ->and($text->read("# Notes\nOne", 'text/markdown', 'n.md')['model'])->toBeNull();
    $png = (function (): string {
        $image = imagecreatetruecolor(3000, 1000);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    expect($text->read($png, 'image/png', 'p.png')['text'])->toBe('Photo text');
    $sent = $reader->sent[0];
    expect($sent[1])->toBe('image/jpeg')->and([$sent[2][0], $sent[2][1]])->toBe([1568, 523]);
});

it('reads a damaged Word file, with a question mark for each byte that is no letter', function (string $body, string $read) {
    $text = DocumentText::docxText(documentTextDocx($body));

    expect($text)->toBe($read."\nLine two")->and(json_encode($text))->not->toBeFalse();
})->with([
    'between words' => ["Paid \xE9 in full, 50% upfront", 'Paid ? in full, 50% upfront'],
    'right before a tag' => ["Total 9,000\xD9", 'Total 9,000?'],
    'half a letter in an Arabic word' => ["بعد التسلي\xD9 &amp; خمسون", 'بعد التسلي? & خمسون'],
]);

it('refuses a Word file whose body unpacks too large', function () {
    $huge = documentTextDocx(str_repeat('a', DocumentText::MAX_WORD_BODY_BYTES + 10));
    expect(fn () => DocumentText::docxText($huge))->toThrow(RuntimeException::class, DocumentText::WORD_TOO_LARGE);
});

it('tags the language of a text', function () {
    expect(DocumentText::language('I sold textiles to forty shops.'))->toBe('en')
        ->and(DocumentText::language('میں نے چالیس دکانوں کو کپڑا بیچا'))->toBe('ur')
        ->and(DocumentText::language('Main ne 40 shops ko kapra becha hai aur mera target poora hua'))->toBe('roman_ur')
        ->and(DocumentText::language('Main Laravel developer hoon. میں نے'))->toBe('mixed')
        ->and(DocumentText::language(''))->toBeNull();
});

it('counts a PDF\'s pages with qpdf, and refuses to guess when it can\'t', function () {
    requireQpdf();
    $pdf = new PdfTool;
    expect($pdf->pages(pdfFixture(7)))->toBe(7)
        ->and($pdf->pages('not a pdf'))->toBeNull()
        // Page objects alone, with no page tree to read, are no count.
        ->and($pdf->pages("%PDF-1.4\n<< /Type /Page >>\n<< /Type /Page >>\n%%EOF"))->toBeNull();

    // An encrypted PDF can't be counted without its password.
    $plain = tempnam(sys_get_temp_dir(), 'pdf');
    $locked = $plain.'.locked';
    file_put_contents($plain, pdfFixture(3));
    exec(escapeshellarg((string) config('assist_prep.qpdf')).' --encrypt secret owner 256 -- '.escapeshellarg($plain).' '.escapeshellarg($locked));
    expect($pdf->pages((string) file_get_contents($locked)))->toBeNull();
    @unlink($plain);
    @unlink($locked);

    // Without qpdf on the server, no PDF is counted (and so none is read).
    config(['assist_prep.qpdf' => '/nonexistent/qpdf']);
    expect($pdf->pages(pdfFixture(7)))->toBeNull();
});

it('cuts a long PDF into parts and reads one part as a PDF of its own, with its pages from qpdf', function () {
    requireQpdf();
    config(['assist_prep.pdf_part_pages' => 10]);
    expect(DocumentText::pdfParts(25))->toBe([[1, 10], [11, 20], [21, 25]])
        ->and(DocumentText::pdfParts(10))->toBe([[1, 10]]);

    $reader = documentTextReader();
    $text = new DocumentText($reader);
    $part = $text->readPdfPart(pdfFixture(25), 21, 25, 'cv.pdf');
    expect($part['model'])->toBe('claude-haiku-5-5')->and((new PdfTool)->pages($reader->sent[0][2]))->toBe(5);

    // A whole read: the pages are qpdf's (the model's page markers say 1), and what it used is reported.
    $used = [];
    $whole = $text->read(pdfFixture(7), DocumentText::PDF, 'cv.pdf', function (array $u) use (&$used): void {
        $used[] = $u['model'];
    });
    expect($whole['pages'])->toBe(7)->and($used)->toBe(['claude-haiku-5-5']);
    expect(fn () => $text->read('%PDF-1.4 broken', DocumentText::PDF, 'x.pdf'))->toThrow(RuntimeException::class, DocumentText::PDF_PAGES_UNKNOWN);
});

it('tells whether qpdf runs here', function () {
    requireQpdf();
    expect((new PdfTool)->version())->toStartWith('qpdf version');
    config(['assist_prep.qpdf' => '/nonexistent/qpdf-'.uniqid()]);
    expect((new PdfTool)->available())->toBeFalse();
});

it('knows a file by its first bytes, not its name', function () {
    $png = (function (): string {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    expect(DocumentText::sniff(pdfFixture(1), DocumentText::PDF))->toBe(DocumentText::PDF)
        ->and(DocumentText::sniff('<html>', DocumentText::PDF))->toBeNull()
        ->and(DocumentText::sniff(documentTextDocx('x'), DocumentText::DOCX))->toBe(DocumentText::DOCX)
        ->and(DocumentText::sniff("PK\x03\x04 just a zip", DocumentText::DOCX))->toBeNull()
        ->and(DocumentText::sniff($png, 'image/png'))->toBe('image/png')
        // A PNG sent as a JPEG reads as the PNG it is; a script sent as a photo is no picture.
        ->and(DocumentText::sniff($png, 'image/jpeg'))->toBe('image/png')
        ->and(DocumentText::sniff('<?php echo 1;', 'image/jpeg'))->toBeNull()
        ->and(DocumentText::sniff("Notes\nOne", 'text/plain'))->toBe('text/plain')
        ->and(DocumentText::sniff("MZ\0\0binary", 'text/plain'))->toBeNull()
        ->and(DocumentText::sniff("\xff\xfe\xfa", 'text/markdown'))->toBeNull();
});

it('puts a transparent picture on white before it becomes a JPEG', function () {
    $png = (function (): string {
        $image = imagecreatetruecolor(20, 20);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    $jpeg = imagecreatefromstring(DocumentText::scaledPhoto($png));
    $rgb = imagecolorat($jpeg, 10, 10);
    expect([($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF])->each->toBeGreaterThan(245);
});

it('sets a photo upright as the phone noted it, so its page is not read lying on its side', function (int $orientation, array $size, string $redAt) {
    // 60 x 20, its left third red, as the camera's chip saw it; the note says how to turn it.
    $image = imagecreatetruecolor(60, 20);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 0, 0, 255));
    imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 255, 0, 0));
    ob_start();
    imagejpeg($image, null, 95);
    $jpeg = (string) ob_get_clean();
    $exif = "Exif\0\0II".pack('v', 42).pack('V', 8).pack('v', 1).pack('vvV', 0x0112, 3, 1).pack('vv', $orientation, 0).pack('V', 0);
    $photo = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

    $out = imagecreatefromstring(DocumentText::scaledPhoto($photo));
    [$width, $height] = [imagesx($out), imagesy($out)];
    $places = ['left' => [3, intdiv($height, 2)], 'right' => [$width - 4, intdiv($height, 2)], 'top' => [intdiv($width, 2), 3], 'bottom' => [intdiv($width, 2), $height - 4]];
    $red = array_keys(array_filter($places, fn (array $at): bool => (imagecolorat($out, ...$at) >> 16 & 0xFF) > 150));
    expect([$width, $height])->toBe($size)->and($red)->toBe([$redAt]);
})->with([
    'as it is' => [1, [60, 20], 'left'],
    'upside down' => [3, [60, 20], 'right'],
    'a page held upright' => [6, [20, 60], 'top'],
    'held upright the other way round' => [8, [20, 60], 'bottom'],
]);

it('refuses a photo too large to open safely before decoding it', function () {
    // A small PNG that says it is 10,000 x 10,000 pixels (100 MP).
    $png = (function (): string {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();

        return substr($bytes, 0, 16).pack('NN', 10000, 10000).substr($bytes, 24);
    })();
    expect(DocumentText::photoPixels($png))->toBe(100_000_000)
        ->and(fn () => DocumentText::scaledPhoto($png))->toThrow(RuntimeException::class, 'too large');
});

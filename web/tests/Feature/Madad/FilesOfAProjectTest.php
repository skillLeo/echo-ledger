<?php

declare(strict_types=1);

use App\Jobs\ExtractClientFileJob;
use App\Jobs\RefreshClientBriefJob;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\ClientAi\PassageSearch;
use App\Services\CredentialVault;
use App\Services\Documents\DocumentText;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/client_workspace_helpers.php';

/*
| Excel sheets and photos of papers in a project (MM-03f): kept as what their own bytes are, read once, found by Ask, and
| refused with a sentence that says what to do. All firms and prices are invented.
*/

beforeEach(function () {
    Storage::fake('recordings');
    Queue::fake();
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->client = Client::factory()->create(['user_id' => $this->device->user_id, 'name' => 'Acme']);
    $this->ai = fakeClientAi();
    $this->add = function (string $name, string $bytes, ?string $mime = null) {
        // It holds the file: without it the file is gone before the server reads it.
        $made = UploadedFile::fake()->createWithContent($name, $bytes);
        // The type the sender's own device names; the stand-in knows only the one of the name.
        $file = $mime === null ? $made : new UploadedFile($made->getPathname(), $name, $mime, null, true);

        return $this->post("/api/clients/{$this->client->id}/files", ['file' => $file], ['Accept' => 'application/json']);
    };
    // What the job does with the file that was just added.
    $this->read = function (string $id): ClientFile {
        (new ExtractClientFileJob($id))->handle(app(ClientWorkspace::class));

        return ClientFile::query()->findOrFail($id);
    };
});

/**
 * An Excel file with these rows of words on one sheet for each name; a row in `hidden` is there and not shown.
 *
 * @param  array<string, list<list<string>>>  $sheets
 * @param  list<int>  $hidden
 */
function excelOf(array $sheets, array $hidden = []): string
{
    $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    [$list, $links, $parts] = ['', '', []];
    foreach (array_keys($sheets) as $n => $name) {
        $xml = '';
        foreach ($sheets[$name] as $r => $cells) {
            $row = $r + 1;
            $xml .= '<row r="'.$row.'"'.(in_array($row, $hidden, true) ? ' hidden="1"' : '').'>'.implode('', array_map(static fn (int $c, string $words): string => '<c r="'.chr(65 + $c).$row.'" t="inlineStr"><is><t>'.htmlspecialchars($words).'</t></is></c>', array_keys($cells), $cells)).'</row>';
        }
        $parts["xl/worksheets/sheet{$n}.xml"] = "<worksheet {$main}><sheetData>{$xml}</sheetData></worksheet>";
        $list .= '<sheet name="'.htmlspecialchars($name).'" sheetId="'.($n + 1).'" r:id="s'.$n.'"/>';
        $links .= "<Relationship Id=\"s{$n}\" Type=\"{$type}worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
    }

    return zipOf($parts + [
        '_rels/.rels' => "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"b\" Type=\"{$type}officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>",
        'xl/workbook.xml' => "<workbook {$main}><sheets>{$list}</sheets></workbook>",
        'xl/_rels/workbook.xml.rels' => "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">{$links}</Relationships>",
    ]);
}

/** @param  array<string, string>  $parts */
function zipOf(array $parts): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'el-test-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($parts as $name => $part) {
        $zip->addFromString($name, $part);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** A small picture whose header says it has this many pixels. */
function pictureThatSays(int $width, int $height): string
{
    ob_start();
    imagepng(imagecreatetruecolor(10, 10));
    $png = (string) ob_get_clean();

    return substr($png, 0, 16).pack('NN', $width, $height).substr($png, 24);
}

/** How a photo of an iPhone begins: a box that names its kind, and the kinds it can be read as. No picture is in it. */
function heicPhoto(string $kind = 'heic'): string
{
    return "\0\0\0\x18ftyp{$kind}\0\0\0\0mif1heic".str_repeat("\0", 64);
}

/** A photo as a phone keeps it: lying on its side, with a note to turn it and the place where it was taken. Its top is red. */
function phonePhoto(): string
{
    $image = imagecreatetruecolor(600, 300);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
    // Turned right by a quarter, the left edge is the top.
    imagefilledrectangle($image, 0, 0, 40, 299, (int) imagecolorallocate($image, 255, 0, 0));
    ob_start();
    imagejpeg($image, null, 95);
    $jpeg = (string) ob_get_clean();
    $exif = "Exif\0\0MM\x00\x2A".pack('N', 8).pack('n', 1).pack('nnN', 0x0112, 3, 1).pack('n', 6)."\0\0".pack('N', 0).'GPS 24.7136 46.6753';

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

it('reads an Excel file by code: sheet by sheet, each cell with its place, nothing that is hidden, and nothing is paid', function () {
    $id = ($this->add)('Prices.xlsx', excelOf(['Prices' => [['Service', 'Price'], ['Website', '5,000 riyals'], ['Our own cost', '3,100 riyals']], 'Terms' => [['Half before the start']]], hidden: [3]))
        ->assertCreated()->assertJsonPath('data.status', 'extracting')->assertJsonPath('data.mime', ClientWorkspace::XLSX)->json('data.id');
    Queue::assertPushed(ExtractClientFileJob::class, 1);

    $file = ($this->read)($id);

    expect($file->status)->toBe('ready')->and($file->text)->toBe("=== Sheet Prices ===\nA1: Service\tB1: Price\nA2: Website\tB2: 5,000 riyals\n\n=== Sheet Terms ===\nA1: Half before the start")
        ->and(UsageLedgerEntry::query()->count())->toBe(0)->and($this->ai->calls)->toBe([])
        ->and(Storage::disk('recordings')->get((string) $file->path))->not->toContain('xl/workbook.xml');
    Queue::assertPushed(RefreshClientBriefJob::class, 1);

    $this->postJson("/api/clients/{$this->client->id}/ask", ['question' => 'What is the price of the website?'])->assertOk();
    expect(json_encode($this->ai->calls[0][1]['passages']))->toContain('A2: Website\tB2: 5,000 riyals');
});

it('gives Ask whole rows of a long price list, each piece with its sheet and the heads of its columns', function () {
    $rows = array_map(static fn (int $n): array => ["Service number {$n}", number_format(1000 + $n).' riyals'], range(1, 400));
    $file = ($this->read)(($this->add)('Long.xlsx', excelOf(['Price list' => [['Service', 'Price'], ...$rows]]))->json('data.id'));

    $passages = (new PassageSearch(app(SettingsRepository::class)))->top($this->client, 'What is the price of service number 377?', 100);

    $blocks = array_merge(...array_column($passages, 'blocks'));
    $lines = array_merge(...array_map(static fn (string $block): array => explode("\n", $block), $blocks));
    expect(count($blocks))->toBeGreaterThan(5)
        ->and(array_filter($blocks, static fn (string $block): bool => ! str_starts_with($block, "=== Sheet Price list ===\nA1: Service\tB1: Price\n")))->toBe([])
        ->and($lines)->toContain("A378: Service number 377\tB378: 1,377 riyals")
        ->and(array_values(array_diff(explode("\n", (string) $file->text), $lines)))->toBe([]);
});

it('never cuts a number of a long text in two for Ask', function () {
    $text = str_repeat('The website is 5,000 riyals and the app 12,500 riyals, ', 200);
    app(ClientWorkspace::class)->addInstructions($this->client, $text, 'Prices', $this->device->user_id);

    $passages = (new PassageSearch(app(SettingsRepository::class)))->top($this->client, 'riyals', 100);

    $blocks = array_merge(...array_column($passages, 'blocks'));
    preg_match_all('/\d[\d,]*\d|\d/', implode(' | ', $blocks), $numbers);
    expect(count($blocks))->toBeGreaterThan(5)->and(array_count_values($numbers[0]))->toBe(['5,000' => 200, '12,500' => 200]);
});

it('leaves nothing of a file out of Ask because of a very long gap in it, and cuts no number there', function (string $gap) {
    $text = 'The website is 5,000 riyals.'.str_repeat($gap, 1_200_000).str_repeat('The app is 12,500 riyals, ', 60);
    ClientFile::query()->create(['workspace_id' => $this->client->workspace_id, 'user_id' => $this->device->user_id, 'client_id' => $this->client->id, 'name' => 'Offer.txt', 'mime' => 'text/plain',
        'size_bytes' => strlen($text), 'status' => 'ready', 'text' => $text]);

    $passages = (new PassageSearch(app(SettingsRepository::class)))->top($this->client, 'riyals', 100);

    $blocks = array_merge(...array_column($passages, 'blocks'));
    preg_match_all('/\d[\d,]*\d|\d/', implode(' | ', $blocks), $numbers);
    expect(array_count_values($numbers[0]))->toBe(['5,000' => 1, '12,500' => 60])
        ->and(max(array_map(mb_strlen(...), $blocks)))->toBeLessThanOrEqual(1200)->and(array_filter($blocks, static fn (string $block): bool => trim($block) === ''))->toBe([]);
})->with(['spaces' => [' '], 'spaces that never break' => ["\u{00A0}"], 'a tab' => ["\t"]]);

it('still has a text for Ask that the search for its lines gives up on', function () {
    $text = 'riyals-'.str_repeat('میم', 1000);
    app(ClientWorkspace::class)->addInstructions($this->client, $text, 'One word', $this->device->user_id);
    $was = [ini_set('pcre.jit', '0'), ini_set('pcre.backtrack_limit', '1000')];
    try {
        $passages = (new PassageSearch(app(SettingsRepository::class)))->top($this->client, 'riyals', 100);
    } finally {
        ini_set('pcre.jit', (string) $was[0]);
        ini_set('pcre.backtrack_limit', (string) $was[1]);
    }

    expect(implode('', array_merge(...array_column($passages, 'blocks'))))->toBe($text);
});

it('reads the words of a photo once, upright and small, pays for it like for a PDF, and forgets where it was taken', function () {
    $id = ($this->add)('Offer.JPEG', phonePhoto())->assertCreated()->assertJsonPath('data.status', 'extracting')->assertJsonPath('data.mime', 'image/jpeg')->json('data.id');

    $file = ($this->read)($id);

    expect($file->status)->toBe('ready')->and($file->text)->toBe("Offer\nWebsite\t5,000 riyals")
        ->and(UsageLedgerEntry::query()->sole()->only(['use_case', 'client_id', 'output_tokens']))->toBe(['use_case' => 'client_file', 'client_id' => $this->client->id, 'output_tokens' => 60]);
    [$what, $sent] = $this->ai->calls[0];
    $picture = imagecreatefromstring($sent);
    expect($what)->toBe('photo')->and([imagesx($picture), imagesy($picture)])->toBe([300, 600])
        ->and(imagecolorat($picture, 150, 10) >> 16 & 0xFF)->toBeGreaterThan(200)->and(imagecolorat($picture, 150, 10) & 0xFF)->toBeLessThan(60)
        ->and(imagecolorat($picture, 150, 590) & 0xFF)->toBeGreaterThan(200);
    $kept = app(RecordingFiles::class)->decryptToMemory((string) $file->path, $file->id);
    $kept->rewind();
    expect((string) $kept->fread(1_000_000))->toStartWith("\xFF\xD8")->not->toContain('GPS');

    Queue::assertPushed(RefreshClientBriefJob::class, 1);
    app(ClientWorkspace::class)->refreshBrief($this->client, true);
    expect($this->ai->calls[1][1]['documents'])->toBe([['title' => 'Offer.JPEG', 'text' => "Offer\nWebsite\t5,000 riyals"]]);
});

it('keeps a photo without words, and tells the brief nothing of it', function () {
    app()->instance(ClientAi::class, $ai = Mockery::mock(ClientAi::class));
    $ai->shouldReceive('photoText')->once()->andReturn(['text' => '', 'input_tokens' => 1_600, 'output_tokens' => 5, 'model' => 'claude-haiku-5-5']);

    $file = ($this->read)(($this->add)('Garden.jpg', phonePhoto())->json('data.id'));

    expect($file->status)->toBe('ready')->and($file->text)->toBeNull();
    Queue::assertNotPushed(RefreshClientBriefJob::class);
    app(ClientWorkspace::class)->refreshBrief($this->client, true);
});

it('takes the usual photo of a newer iPhone, 24.5 million pixels', function () {
    ($this->add)('IMG_0412.png', pictureThatSays(5_712, 4_284))->assertCreated();
});

it('pays nothing for a picture that came through a request link', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'el-test-');
    file_put_contents($path, phonePhoto());

    $file = app(ClientWorkspace::class)->storeFile($this->client, $path, 'photo.jpg', 'image/jpeg', (int) filesize($path), $this->device->user_id);
    @unlink($path);

    expect($file->status)->toBe('ready');
    Queue::assertNothingPushed();
});

it('refuses what it cannot read with a sentence that says what to do, and keeps nothing', function (string $name, Closure $bytes, ?string $mime, string $says) {
    ($this->add)($name, $bytes(), $mime)->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.file.0', $says);

    expect(ClientFile::query()->count())->toBe(0)->and(Storage::disk('recordings')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'an old Excel file' => ['Prices.xls', fn (): string => "\xD0\xCF\x11\xE0 Workbook", null, 'This is an old Excel file. Save it as .xlsx and add it again.'],
    'an old one with the new name' => ['Prices.xlsx', fn (): string => "\xD0\xCF\x11\xE0 Workbook", null, 'This is an old Excel file. Save it as .xlsx and add it again.'],
    'a locked one' => ['Prices.xlsx', fn (): string => "\xD0\xCF\x11\xE0 ".mb_convert_encoding('EncryptedPackage', 'UTF-16LE'), null, 'This Excel file has a password. Save it without one and add it again.'],
    'a Word file that calls itself Excel' => ['Prices.xlsx', fn (): string => zipOf(['word/document.xml' => '<w:document/>']), null, ClientWorkspace::NOT_WHAT_IT_SAYS],
    'words that call themselves Excel' => ['Prices.xlsx', fn (): string => 'Website,5000', null, ClientWorkspace::NOT_WHAT_IT_SAYS],
    'a program that calls itself a photo' => ['Offer.png', fn (): string => "MZ\0\0", null, ClientWorkspace::NOT_WHAT_IT_SAYS],
    'a picture that opens into gigabytes' => ['Offer.png', fn (): string => pictureThatSays(5_001, 5_000), null, DocumentText::PHOTO_TOO_LARGE],
    'a photo of an iPhone' => ['IMG_0412.HEIC', fn (): string => heicPhoto(), 'image/heic', ClientWorkspace::A_HEIC_PHOTO],
    'one that says nothing about its kind' => ['IMG_0412.heif', fn (): string => heicPhoto(), 'application/octet-stream', ClientWorkspace::A_HEIC_PHOTO],
    'one without a name for it' => ['photo', fn (): string => heicPhoto(), 'application/octet-stream', ClientWorkspace::A_HEIC_PHOTO],
    'one that calls itself a JPEG' => ['IMG_0412.jpg', fn (): string => heicPhoto(), 'image/jpeg', ClientWorkspace::A_HEIC_PHOTO],
    'one that begins as other programs write it' => ['IMG_0412.jpg', fn (): string => heicPhoto('mif1'), 'image/jpeg', ClientWorkspace::A_HEIC_PHOTO],
    'a film that calls itself a JPEG' => ['Film.jpg', fn (): string => "\0\0\0\x18ftypisom\0\0\0\0isomavc1".str_repeat("\0", 64), 'image/jpeg', ClientWorkspace::NOT_WHAT_IT_SAYS],
    'a voice note' => ['PTT-20261225-WA0001.opus', fn (): string => 'OggS', null, ClientWorkspace::A_RECORDING],
    'a sound without a name for it' => ['note', fn (): string => 'OggS', 'audio/ogg', ClientWorkspace::A_RECORDING],
    'a program' => ['setup.exe', fn (): string => 'MZ', null, 'Add a PDF, Word (.docx), Excel (.xlsx), text or Markdown file, or a photo.'],
]);

it('says why a file that was taken could not be read, and pays nothing', function (string $name, Closure $bytes, string $says) {
    $file = ($this->read)(($this->add)($name, $bytes())->assertCreated()->json('data.id'));

    expect($file->status)->toBe('failed')->and($file->error)->toBe($says)->and($file->text)->toBeNull()->and(UsageLedgerEntry::query()->count())->toBe(0);
    Queue::assertNotPushed(RefreshClientBriefJob::class);
})->with([
    'an Excel file that is broken inside' => ['Prices.xlsx', fn (): string => zipOf(['xl/workbook.xml' => 'no xml']), 'This Excel file could not be opened.'],
    'one with more words than anybody reads' => ['Prices.xlsx', fn (): string => excelOf(['All' => array_map(static fn (int $n): array => [str_repeat("Row {$n} says a lot. ", 1500)], range(1, 45))]), 'This Excel file is too large to read.'],
    'a photo that is cut off' => ['Offer.png', function (): string {
        ob_start();
        imagepng(imagecreatetruecolor(40, 40));

        return substr((string) ob_get_clean(), 0, 40);
    }, 'This picture could not be opened.'],
]);

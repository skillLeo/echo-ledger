<?php

declare(strict_types=1);

use App\Filament\Support\V2CopyForAi;
use App\Models\Transcript;
use App\Services\Screens\MeetingPack;
use App\Services\ShareLinks;
use App\Services\Sharing\WhatsAppMessage;
use App\Services\TranscriptExporter;
use Livewire\Livewire;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/check_call.php';

/*
| Madad MA-11a: a recording with nothing to check gives exactly the bytes it gave before the "Check amount" mark was
| built. golden/unmarked-exports.json was written by the code before it (13d2cb8af). Only ids, a link's token and the
| fonts inside the meeting pack are left out. A change on purpose: UPDATE_GOLDEN=1, and say why in the commit.
*/

/** The call: an unsure word, a line kept in its original words, amounts that are right in every view. */
function unmarkedCall(object $test, array $more): Transcript
{
    $price = translationCase('T43')['source'];

    return callWithViews($test->device, 'ur', [
        ['Me', 'السلام علیکم'],
        ['Client', $price, [['text' => 'قیمت', 'start_ms' => 5000, 'end_ms' => 5400, 'confidence' => 0.2]]],
        ['Client', 'A <b> & "c"'],
    ], [
        'roman' => ['Assalam o alaikum', '[?qeemat] pandrah hazar rupay hai', 'A <b> & "c"'],
        'english' => ['Hello', 'The [?price] is 15,000 rupees', null],
    ], ['kept' => ['english' => [2]], ...$more]);
}

/** Every text the server writes of the call, by name, without what differs on each run. */
function everyExportOf(object $test, Transcript $transcript): array
{
    $session = $transcript->captureSession;
    $exporter = app(TranscriptExporter::class);
    $out = [];
    foreach (['original' => null, 'roman' => 'roman', 'english' => 'english'] as $name => $view) {
        foreach (TranscriptExporter::FORMATS as $format) {
            $body = $exporter->export($transcript, $format, ['view' => $view])['body'];
            $out["{$name}.{$format}"] = $format === 'docx' ? goldenZipEntries($body, '/\.xml$/') : $body;
        }
        foreach (MeetingPack::FORMATS as $format) {
            $file = app(MeetingPack::class)->build($session, $format, $name)['path'];
            $body = (string) file_get_contents($file);
            unlink($file);
            $out["{$name}.pack.{$format}"] = $format === 'zip' ? goldenZipEntries($body, '/\.md$/') : (string) preg_replace('/base64,[^")]+/', 'base64,', $body);
        }
        ['url' => $url] = app(ShareLinks::class)->make($session, ['audience' => 'public', 'include_audio' => false, 'allow_download' => true, 'expires_at' => null, 'view' => $view], null);
        $page = $test->get((string) parse_url($url, PHP_URL_PATH))->assertOk()->getContent();
        $out["{$name}.share"] = str_replace([basename((string) parse_url($url, PHP_URL_PATH)), url('/')], ['TOKEN', ''], (string) $page);
        $out["{$name}.whatsapp"] = WhatsAppMessage::transcriptText($session, $view);
    }
    $out['ai'] = V2CopyForAi::forMany([$session->fresh()])['text'];

    return array_map(fn (string|array $body): string|array => str_replace([$session->id, $transcript->id], ['SESSION', 'TRANSCRIPT'], $body), $out);
}

/** The entries of a zip whose name matches [$names]: their bytes, without the zip's own times. */
function goldenZipEntries(string $bytes, string $names): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'el-golden');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string) $zip->getNameIndex($i);
        if (preg_match($names, $name) === 1) {
            $out[$name] = (string) $zip->getFromIndex($i);
        }
    }
    $zip->close();
    unlink($path);

    return $out;
}

beforeEach(function () {
    // Livewire adds its styles to the next page after a component was drawn, also one an earlier test drew. On the server
    // every request starts without that memory, so these do too.
    Livewire::flushState();
    [$this->device] = $this->enroll(platform: 'windows');
});

it('writes the same bytes as before the mark was built, in every export, the pack, the share page and Copy for AI', function (array $more) {
    $golden = __DIR__.'/golden/unmarked-exports.json';
    $now = everyExportOf($this, unmarkedCall($this, $more));
    if (getenv('UPDATE_GOLDEN') === '1') {
        file_put_contents($golden, json_encode($now, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }
    $before = json_decode((string) file_get_contents($golden), true);

    expect(array_keys($now))->toBe(array_keys($before));
    foreach ($now as $name => $body) {
        expect($body)->toBe($before[$name], $name);
    }
})->with([
    'views made before the check' => [[]],
    'views with nothing to check' => [['check' => []]],
    'views whose other view has a line to check' => [['check' => ['urdu' => ['1' => [['kind' => 'amount', 'heard' => 'x', 'shown' => 'y', 'at' => [0, 1]]]]]]],
]);

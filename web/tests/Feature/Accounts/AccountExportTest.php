<?php

declare(strict_types=1);

use App\Filament\Auth\EditProfile;
use App\Mail\ExportReadyMail;
use App\Models\AccountExport;
use App\Models\AppFeedback;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientKeyterm;
use App\Models\ClientPageDraft;
use App\Models\ClientSentences;
use App\Models\FilingRule;
use App\Models\Screen;
use App\Models\Transcript;
use App\Services\Accounts\AccountExporter;
use App\Services\Accounts\WebProof;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Where;
use App\Services\RecordingCipher;
use App\Services\Screens\ScreenStore;
use App\Services\Views\TranscriptViews;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/../Api/Support/screen_helpers.php';

beforeEach(function () {
    Filament::setCurrentPanel('app');
    Mail::fake();
});

/** A library with one of everything the export carries; returns what the test checks against. */
function exportLibrary(object $test, $device): array
{
    $audio = Fixtures::audio(5000, 'EXPORT-AUDIO-MARKER');
    $project = Client::factory()->create(['user_id' => $device->user_id, 'name' => 'Acme Builders', 'notes' => 'Call before noon.']);
    $session = $test->makeReadySession($device, $audio, ['title' => 'Budget call', 'client_id' => $project->id, 'status' => 'completed']);
    $segments = [Fixtures::segment(['text' => 'Aap kaise hain', 'start_ms' => 0, 'end_ms' => 1500])];
    $transcript = $session->transcripts()->create(['kind' => 'final', 'provider' => 'groq', 'status' => 'completed', 'language' => 'ur', 'text' => 'Aap kaise hain', 'segments' => $segments]);
    $transcript->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($transcript), 'roman' => ['ROMAN-VIEW-LINE'], 'urdu' => ['URDU-VIEW-LINE'], 'english' => ['ENGLISH-VIEW-LINE']]]])->save();
    $picture = screenPicture();
    $plain = tempnam(sys_get_temp_dir(), 'scr');
    file_put_contents($plain, $picture);
    app(ScreenStore::class)->add($session, $plain, ScreenStore::sniff($plain) ?? [], ['at_ms' => 65000, 'width' => 1280, 'height' => 720, 'trigger' => 'manual', 'sha256' => hash('sha256', $picture)]);
    @unlink($plain);
    CallNote::query()->create(['workspace_id' => $session->workspace_id, 'client_id' => $project->id, 'capture_session_id' => $session->id, 'status' => 'ready', 'language' => 'en', 'sections' => ['decisions' => [['text' => 'NOTE-DECISION']]]]);
    $doc = tempnam(sys_get_temp_dir(), 'doc');
    file_put_contents($doc, 'PROJECT-FILE-CONTENT');
    app(ClientWorkspace::class)->storeFile($project, $doc, 'scope.txt', 'text/plain', 20, $device->user_id);
    @unlink($doc);

    return ['audio' => $audio, 'picture' => $picture, 'session' => $session];
}

/** Downloads the export's link and opens the ZIP. */
function openExport(object $test, string $url): ZipArchive
{
    $response = $test->get($url)->assertOk()->assertHeader('Content-Type', 'application/zip');
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $response->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    return $zip;
}

it('makes one ZIP of the account: audio, every view as .txt and .json, screens, notes, project files and a manifest', function () {
    $user = Fx::user(['email' => 'keeper@example.test']);
    [$device, $token] = $this->enroll($user);
    $made = exportLibrary($this, $device);
    $project = Client::query()->withoutGlobalScopes()->where('user_id', $user->id)->sole();
    Where::say($project, ['country' => 'PK', 'city' => 'karachi']);
    $sentence = ['en' => 'Will the logo payment come?', 'ar' => 'هل ستصل دفعة الشعار؟', 'ur' => 'کیا لوگو کی ادائیگی آ جائے گی؟'];
    ClientSentences::query()->create(['workspace_id' => $project->workspace_id, 'user_id' => $user->id, 'client_id' => $project->id, 'mark' => str_repeat('a', 64), 'state' => 'written', 'items' => [['n' => 0, ...$sentence]]]);
    $call = CaptureSession::query()->withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail();
    $onPage = ['group' => 'price_dates', 'who' => null, 'label' => ['en' => 'Logo'], 'text' => ['en' => ''], 'value' => ['money' => 50000, 'unit' => 'SAR'], 'note' => []];
    ClientPageDraft::query()->create(['workspace_id' => $project->workspace_id, 'user_id' => $user->id, 'client_id' => $project->id, 'capture_session_id' => $call->id, 'state' => 'ready', 'languages' => 'en', 'wanted_at' => now(),
        'body' => ['lines' => [['id' => 'p1', ...$onPage]], 'left_out' => [['words' => 'maybe the app', 'why' => 'ask maybe', 'line' => 3]], 'not_said' => [], 'now' => ['confirm', 'price or date'], 'changed' => []]]);
    $other = Fx::user();
    CaptureSession::factory()->create(['user_id' => $other->id, 'title' => 'SOMEONE-ELSES-CALL']);

    $started = $this->asToken($token)->postJson('/api/account/export')->assertStatus(202);
    expect($started->json('status'))->toBeIn(['making', 'ready']);
    $status = $this->asToken($token)->getJson('/api/account/export/'.$started->json('id'))->assertOk()
        ->assertJsonPath('status', 'ready')->assertJsonPath('id', $started->json('id'));
    $url = (string) $status->json('url');
    expect($url)->toContain('/account/export/')->toContain('signature=')
        ->and($status->json('expires_at'))->not->toBeNull();
    // The email opens Privacy & data (signed in, "Confirm it's you"), never the ZIP itself.
    Mail::assertQueued(ExportReadyMail::class, fn (ExportReadyMail $mail): bool => $mail->hasTo('keeper@example.test') && $mail->url === EditProfile::settingsUrl('privacy', 'privacy.export'));

    // Stored encrypted, with nothing readable on the disk.
    $export = AccountExport::query()->findOrFail($started->json('id'));
    $stored = (string) Storage::disk('recordings')->get((string) $export->path);
    expect(substr($stored, 0, 4))->toBe(RecordingCipher::MAGIC)->and($stored)->not->toContain('EXPORT-AUDIO-MARKER');

    app('auth')->forgetGuards();
    $zip = openExport($this, $url);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }
    $folder = 'recordings/'.$made['session']->started_at->format('Y-m-d').' Budget call';
    expect($names)->toContain('manifest.json', "{$folder}/audio-primary.ogg", "{$folder}/transcript.txt", "{$folder}/transcript.json",
        "{$folder}/transcript-roman.txt", "{$folder}/transcript-roman.json", "{$folder}/transcript-urdu.txt", "{$folder}/transcript-english.json",
        "{$folder}/screens/001-1-05.webp", "{$folder}/screens.json", "{$folder}/notes.json",
        'projects/Acme Builders/notes.txt', 'projects/Acme Builders/files/scope.txt');
    expect($zip->getFromName("{$folder}/audio-primary.ogg"))->toBe($made['audio'])
        ->and($zip->getFromName("{$folder}/screens/001-1-05.webp"))->toBe($made['picture'])
        ->and($zip->getFromName("{$folder}/transcript-roman.txt"))->toContain('ROMAN-VIEW-LINE')
        ->and($zip->getFromName("{$folder}/transcript.txt"))->toContain('Aap kaise hain')
        ->and($zip->getFromName("{$folder}/notes.json"))->toContain('NOTE-DECISION')
        ->and($zip->getFromName('projects/Acme Builders/files/scope.txt'))->toBe('PROJECT-FILE-CONTENT');
    $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
    expect($manifest['format'])->toBe('echoledger-account-export')
        ->and($manifest['account']['email'])->toBe('keeper@example.test')
        ->and($manifest['recordings'])->toHaveCount(1)
        ->and($manifest['recordings'][0]['project'])->toBe('Acme Builders')
        ->and($manifest['projects'][0]['name'])->toBe('Acme Builders')
        ->and($manifest['projects'][0]['where'])->toBe(['country' => 'PK', 'city' => 'karachi', 'tz' => 'Asia/Karachi'])
        // The sentences before a call, as they are kept.
        ->and($manifest['projects'][0]['sentences'])->toBe([$sentence])
        ->and($manifest['projects'][0]['pages_in_preparation'])->toBe([['recording_id' => $call->id, 'lines' => [$onPage], 'left_out' => [['words' => 'maybe the app', 'why' => 'ask maybe']]]]);
    $all = '';
    foreach ($names as $name) {
        $all .= (string) $zip->getFromName($name);
    }
    expect($all)->not->toContain('SOMEONE-ELSES-CALL');
    $zip->close();
    expect(is_dir(storage_path('app/private/export-work/'.$export->id)))->toBeFalse();
});

it('has how a project is set up, and a recording\'s labels, bookmarks and every version of its words', function () {
    $user = Fx::user();
    $project = Fx::client($user, 'Acme Builders');
    Fx::client($user, 'Empty');
    ClientContact::query()->create(['client_id' => $project->id, 'name' => 'Omar', 'phone' => '+923001234567', 'email' => 'omar@example.test']);
    ClientKeyterm::query()->create(['client_id' => $project->id, 'term' => 'Nightingale']);
    FilingRule::query()->create(['workspace_id' => $project->workspace_id, 'user_id' => $user->id, 'client_id' => $project->id, 'kind' => 'title', 'value' => 'shipment', 'match_value' => 'shipment']);
    ClientContact::query()->create(['client_id' => Fx::client(Fx::user())->id, 'name' => 'SOMEONE-ELSES-CONTACT']);
    // No transcript: the bookmarks stand in the list all the same.
    $bare = Fx::session($user, null, ['title' => 'Bare', 'client_id' => $project->id]);
    $bare->markers()->create(['at_ms' => 1000, 'note' => 'Price here', 'source' => 'device']);
    $bare->labels()->create(['label' => 'Clients']);
    $edited = Fx::session($user, null, ['title' => 'Edited', 'client_id' => $project->id]);
    Fx::transcript($edited, 'After the edit')->revisions()->create(['source' => 'original', 'segments' => [['text' => 'Before the edit']], 'text' => 'Before the edit']);

    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $zip = openExport($this, (string) $export->fresh()->downloadUrl());
    $read = fn (string $name): mixed => json_decode((string) $zip->getFromName($name), true);
    $listed = collect($read('manifest.json')['recordings'])->keyBy('title');
    $history = 'recordings/'.$edited->started_at->format('Y-m-d').' Edited/transcript-history.json';

    expect($read('projects/Acme Builders/contacts.json'))->toBe([['name' => 'Omar', 'phone' => '+923001234567', 'email' => 'omar@example.test', 'language' => null]])
        ->and($read('projects/Acme Builders/words.json'))->toBe(['Nightingale'])
        ->and($read('projects/Acme Builders/filing-rules.json')[0])->toMatchArray(['kind' => 'title', 'value' => 'shipment'])
        ->and($listed['Bare'])->toMatchArray(['labels' => ['Clients'], 'pinned' => false, 'bookmarks' => [['at_ms' => 1000, 'tag' => null, 'note' => 'Price here']]])
        ->and($listed['Edited']['files'])->toContain($history)->and($read($history)[0])->toMatchArray(['source' => 'original', 'text' => 'Before the edit'])
        ->and(collect($read('manifest.json')['projects'])->firstWhere('name', 'Empty')['files'])->toBe([])
        ->and($zip->getFromName('projects/Acme Builders/contacts.json'))->not->toContain('SOMEONE-ELSES');
    $zip->close();
});

it('takes the versions of a long transcript one by one, or the worker has no memory left and there is no export', function () {
    $user = Fx::user();
    $transcript = Fx::transcript(Fx::session($user, null, ['title' => 'Long']), 'As it is now');
    $words = array_map(static fn (int $i): array => ['text' => "word{$i}", 'start_ms' => $i * 300, 'end_ms' => $i * 300 + 250, 'confidence' => 0.98], range(1, 12));
    $segments = (string) json_encode(array_map(static fn (int $i): array => ['speaker' => 'A', 'text' => "line {$i}", 'start_ms' => $i * 4000, 'end_ms' => $i * 4000 + 3900, 'words' => $words], range(1, 900)));
    foreach (range(1, 20) as $n) {
        DB::table('transcript_revisions')->insert(['id' => (string) Str::ulid(now()->addSeconds($n)), 'transcript_id' => $transcript->id, 'source' => $n === 1 ? 'original' : 'edit',
            'segments' => $segments, 'text' => "Version {$n}", 'created_at' => now()->addSeconds($n)]);
    }
    unset($segments);

    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    app(AccountExporter::class)->build($export);
    expect(memory_get_peak_usage() - $before)->toBeLessThan(60 * 1024 * 1024);

    $zip = openExport($this, (string) $export->fresh()->downloadUrl());
    $name = collect(range(0, $zip->numFiles - 1))->map(fn (int $i): string => (string) $zip->getNameIndex($i))->first(fn (string $name): bool => str_ends_with($name, '-history.json'));
    $versions = json_decode((string) $zip->getFromName((string) $name), true, flags: JSON_THROW_ON_ERROR);
    $zip->close();
    expect(array_column($versions, 'text'))->toBe(array_map(static fn (int $n): string => "Version {$n}", range(1, 20)))
        ->and($versions[0]['source'])->toBe('original')->and($versions[19]['segments'])->toHaveCount(900);
});

it('keeps one export at a time, and answers 404 for another account\'s', function () {
    $user = Fx::user();
    [, $token] = $this->enroll($user);
    $making = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);

    $this->asToken($token)->postJson('/api/account/export')->assertStatus(202)->assertJsonPath('id', $making->id)->assertJsonPath('status', 'making')
        ->assertJsonPath('url', null);
    expect(AccountExport::query()->count())->toBe(1);

    $theirs = AccountExport::query()->create(['user_id' => Fx::user()->id, 'status' => 'making']);
    $this->asToken($token)->getJson('/api/account/export/'.$theirs->id)->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('deletes the ZIP after 24 hours, after which the link no longer works', function () {
    $user = Fx::user();
    [$device, $token] = $this->enroll($user);
    $this->makeReadySession($device, Fixtures::audio(3000));
    $id = $this->asToken($token)->postJson('/api/account/export')->json('id');
    $export = AccountExport::query()->findOrFail($id);
    $url = (string) $export->downloadUrl();
    expect(Storage::disk('recordings')->exists((string) $export->path))->toBeTrue();

    $this->travel(AccountExport::HOURS)->hours();
    $this->travel(1)->minutes();
    app('auth')->forgetGuards();
    $this->get($url)->assertForbidden();
    Artisan::call('echoledger:prune-exports');

    expect(AccountExport::query()->find($id))->toBeNull()
        ->and(Storage::disk('recordings')->exists((string) $export->path))->toBeFalse();
});

it('starts an export from the profile and offers the download once it is ready', function () {
    $user = Fx::user();
    $this->actingAs($user, 'web');
    // Since the launch check the window asks "Confirm it's you" first (ExportProofTest); here it was given just now.
    WebProof::remember();

    Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->assertSee('Export my data')
        ->callAction('exportData')->assertNotified('Making your export');

    $export = AccountExport::query()->where('user_id', $user->id)->sole();
    expect($export->status)->toBe('ready');
    Livewire::test(EditProfile::class, ['subpage' => 'privacy'])->assertSee('Ready until')->assertSeeHtml('/account/export/'.$export->id.'/download?')->assertSee('Delete my account');
});

it('says in the window and the note, in Urdu too, that the email only says it is ready and the download is here', function () {
    $user = Fx::user();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    $this->actingAs($user->fresh(), 'web');
    app()->setLocale('ur');
    WebProof::remember();

    Livewire::test(EditProfile::class, ['subpage' => 'privacy'])
        ->assertActionExists('exportData', fn (Action $a): bool => $a->getModalHeading() === 'میرا ڈیٹا ایکسپورٹ کریں؟'
            && str_contains((string) $a->getModalDescription(), 'تیار ہونے پر ہم آپ کو ای میل کریں گے، اور آپ اسے 24 گھنٹوں تک یہیں سے ڈاؤن لوڈ'))
        ->callAction('exportData')->assertNotified('آپ کا ایکسپورٹ بن رہا ہے');
});

it('includes a recording\'s other engines, live captions and finished runs of Compare engines, each in files of its own', function () {
    $user = Fx::user();
    [$device, $token] = $this->enroll($user);
    $session = $this->makeReadySession($device, Fixtures::audio(3000), ['title' => 'Engines']);
    $segment = [Fixtures::segment(['text' => 'Hello there'])];
    $session->transcripts()->create(['kind' => 'live', 'provider' => 'assemblyai', 'status' => 'completed', 'text' => 'LIVE-TEXT', 'segments' => [Fixtures::segment(['text' => 'LIVE-TEXT'])]]);
    Transcript::query()->create(['capture_session_id' => $session->id, 'kind' => 'trial', 'provider' => 'soniox', 'status' => 'completed', 'text' => 'TRIAL-TEXT', 'segments' => [Fixtures::segment(['text' => 'TRIAL-TEXT'])]]);
    $session->transcripts()->create(['kind' => 'alternate', 'provider' => 'elevenlabs', 'status' => 'completed', 'text' => 'Hello there', 'segments' => $segment]);

    $id = $this->asToken($token)->postJson('/api/account/export')->json('id');
    app('auth')->forgetGuards();
    $zip = openExport($this, (string) AccountExport::query()->findOrFail($id)->downloadUrl());
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = (string) $zip->getNameIndex($i);
    }

    expect(implode("\n", $names))->toContain('/live-captions.txt')->toContain('/transcript-elevenlabs-');
    $with = fn (string $words): array => array_values(array_filter($names, fn (string $name): bool => str_contains((string) $zip->getFromName($name), $words)));
    expect($with('LIVE-TEXT'))->not->toBe([])
        // The words of a run stand in its own two files, and never in the transcript of the recording.
        ->and($with('TRIAL-TEXT'))->toHaveCount(2)->each->toContain('/comparison-soniox-');
});

it('puts a recording full of screens in the ZIP from files, without holding the pictures in memory', function () {
    $user = Fx::user();
    [$device] = $this->enroll($user);
    $session = $this->makeReadySession($device, Fixtures::audio(2000), ['title' => 'Many screens']);
    $disk = Storage::disk('recordings');
    $disk->makeDirectory('screens/export-test');
    $plain = (string) tempnam(sys_get_temp_dir(), 'scr');
    $last = '';
    // 48 MB of pictures that do not compress, as a long screen-sharing call keeps them.
    for ($i = 1; $i <= 24; $i++) {
        $last = "\x89PNG\r\n\x1a\n".random_bytes(2 * 1024 * 1024);
        file_put_contents($plain, $last);
        $screen = unscoped(fn () => Screen::query()->create([
            'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id, 'at_ms' => $i * 1000, 'width' => 1920, 'height' => 1080,
            'trigger' => 'change', 'sha256' => hash('sha256', $last), 'mime' => 'image/png', 'image_path' => "screens/export-test/{$i}.elr", 'bytes' => strlen($last),
        ]));
        app(RecordingCipher::class)->encryptFile($plain, $disk->path("screens/export-test/{$i}.elr"), $screen->id);
    }
    @unlink($plain);
    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);

    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    app(AccountExporter::class)->build($export);
    $used = memory_get_peak_usage() - $before;

    expect($used)->toBeLessThan(16 * 1024 * 1024);
    $zip = openExport($this, (string) $export->fresh()->downloadUrl());
    $folder = 'recordings/'.$session->started_at->format('Y-m-d').' Many screens';
    expect($zip->getFromName("{$folder}/screens/024-0-24.png"))->toBe($last)
        ->and(json_decode((string) $zip->getFromName("{$folder}/screens.json"), true))->toHaveCount(24)
        ->and(File::isDirectory(AccountExporter::workDirectory($export->id)))->toBeFalse();
});

it('puts what the person wrote with Send feedback in feedback.json, without ids, and nothing when they wrote none', function () {
    $user = Fx::user();
    [$device, $token] = $this->enroll($user);
    $other = Fx::user();
    AppFeedback::query()->create(['user_id' => $other->id, 'kind' => 'idea', 'message' => 'SOMEONE-ELSES-FEEDBACK', 'platform' => 'web']);

    $exportOf = function () use ($token): ZipArchive {
        $started = $this->asToken($token)->postJson('/api/account/export')->assertStatus(202);
        $url = (string) $this->asToken($token)->getJson('/api/account/export/'.$started->json('id'))->assertOk()->json('url');
        app('auth')->forgetGuards();

        return openExport($this, $url);
    };

    $zip = $exportOf();
    expect($zip->getFromName('feedback.json'))->toBeFalse()
        ->and(json_decode((string) $zip->getFromName('manifest.json'), true)['feedback'])->toBeNull();
    AccountExport::query()->where('user_id', $user->id)->delete();

    AppFeedback::query()->create(['user_id' => $user->id, 'device_id' => $device->id, 'kind' => 'problem', 'message' => 'Uploads stop at 99%.', 'platform' => 'android', 'app_version' => '2.2.0']);
    AppFeedback::query()->create(['user_id' => $user->id, 'kind' => 'idea', 'message' => 'اردو میں رپورٹ', 'platform' => 'web']);

    $zip = $exportOf();
    $rows = json_decode((string) $zip->getFromName('feedback.json'), true);
    expect(json_decode((string) $zip->getFromName('manifest.json'), true)['feedback'])->toBe('feedback.json')
        ->and($rows)->toHaveCount(2)
        ->and(array_keys($rows[0]))->toBe(['kind', 'message', 'platform', 'app_version', 'sent_at'])
        ->and($rows[0])->toMatchArray(['kind' => 'problem', 'message' => 'Uploads stop at 99%.', 'platform' => 'android', 'app_version' => '2.2.0'])
        ->and($rows[1])->toMatchArray(['kind' => 'idea', 'message' => 'اردو میں رپورٹ', 'platform' => 'web', 'app_version' => null])
        ->and((string) $zip->getFromName('feedback.json'))->not->toContain('SOMEONE-ELSES-FEEDBACK')->not->toContain((string) $device->id);
});

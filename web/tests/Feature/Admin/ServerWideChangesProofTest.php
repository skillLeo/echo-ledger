<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Models\Client;
use App\Services\Accounts\WebProof;
use App\Services\SettingsRepository;
use Filament\Facades\Filament;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| A recording's page in the app lets the super admin change two things for every recording on the server: "Make default
| for <language>" in Engine results (the engine order) and a word added to the shared vocabulary. Both ask "Confirm it's
| you" first, as Settings does for the same values, and not again for 10 minutes (WebProof).
*/

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Filament::setCurrentPanel('app');
    $this->admin = Fx::superAdmin();
    $this->rec = Fx::session($this->admin, null, ['title' => 'Call with Omar', 'language' => 'ur', 'status' => 'completed']);
    Fx::readyRecording($this->rec);
    Fx::transcript($this->rec, 'We agreed on Friday.');
    $this->trial = fn (string $provider) => $this->rec->allTranscripts()->create(['kind' => TranscriptKind::Trial, 'provider' => $provider,
        'status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => 'We agreed on Friday.', 'segments' => []]);
    $this->run = ($this->trial)('soniox');
    elevenLabsHearsCustomers();
    $this->actingAs($this->admin, 'web');
    $this->page = fn () => Livewire::test(ViewCaptureSession::class, ['record' => $this->rec->id]);
    // The server's first engine for Urdu and its shared words, as stored now.
    $this->first = fn (): string => (new SettingsRepository)->get('routing.final')['ur'][0];
    $this->words = fn (): array => (new SettingsRepository)->globalKeyterms();
    // The admin's code of now (each works once), or one that is wrong.
    $this->code = function (bool $right = true): string {
        $code = app(Google2FA::class)->getCurrentOtp(Fx::STAFF_TOTP_SECRET);

        return $right ? $code : ($code === '000000' ? '111111' : '000000');
    };
});

afterEach(fn () => Fx::cleanupDisks());

it('asks for a code before an engine becomes the default for a language, once in 10 minutes', function () {
    expect(($this->first)())->not->toBe('soniox');
    $page = ($this->page)()->call('pickEngine', $this->run->id)->assertActionMounted('confirmItsYou');
    $page->callMountedAction()->assertHasActionErrors(['proof' => 'required']);
    $page->fillForm(['proof' => ($this->code)(right: false)])->callMountedAction()->assertHasActionErrors(['proof']);
    expect(($this->first)())->not->toBe('soniox')->and(WebProof::fresh())->toBeFalse();

    $page->fillForm(['proof' => ($this->code)()])->callMountedAction()->assertHasNoActionErrors()->assertActionNotMounted()
        ->assertNotified('Soniox is now the first engine for Urdu');
    expect(($this->first)())->toBe('soniox');

    $page->call('pickEngine', ($this->trial)('elevenlabs')->id)->assertActionNotMounted();
    expect(($this->first)())->toBe('elevenlabs');

    $this->travel(11)->minutes();
    $page->call('pickEngine', $this->run->id)->assertActionMounted('confirmItsYou');
    expect(($this->first)())->toBe('elevenlabs');
});

it('asks on top of Engine results, which stays open once the engine is the default', function () {
    $page = ($this->page)()->mountAction('engine_results')->call('pickEngine', $this->run->id);
    expect(array_column($page->get('mountedActions'), 'name'))->toBe(['engine_results', 'confirmItsYou'])
        ->and(($this->first)())->not->toBe('soniox');

    // Engine results has no form of its own, so the page is asked for errors and not the window that is left.
    $page->fillForm(['proof' => ($this->code)()])->callMountedAction()->assertHasNoErrors();
    expect(array_column($page->get('mountedActions'), 'name'))->toBe(['engine_results'])
        ->and(($this->first)())->toBe('soniox');
});

it('asks before a word goes into the vocabulary for every recording, once in 10 minutes', function () {
    $page = ($this->page)()->call('addToVocabulary', 'Faisalabad')->assertReturned([])->assertActionMounted('confirmItsYou');
    $page->fillForm(['proof' => ($this->code)(right: false)])->callMountedAction()->assertHasActionErrors(['proof']);
    expect(($this->words)())->toBe([]);

    $page->fillForm(['proof' => ($this->code)()])->callMountedAction()->assertHasNoActionErrors()->assertActionNotMounted()
        ->assertNotified('Added “Faisalabad” to the vocabulary');
    expect(($this->words)())->toBe(['Faisalabad']);

    $page->call('addToVocabulary', 'Ittefaq')->assertReturned(['ok' => true])->assertActionNotMounted();
    expect(($this->words)())->toBe(['Faisalabad', 'Ittefaq']);
});

it('asks for no code when nothing would change for every recording', function () {
    app(SettingsRepository::class)->set('vocabulary.keyterms', ['Faisalabad']);
    $page = ($this->page)()->call('addToVocabulary', 'faisalabad')->assertReturned(['ok' => true])->assertActionNotMounted();
    expect($page->call('addToVocabulary', '')->effects['returns'][0]['error'] ?? null)->toBeString();
    $page->assertActionNotMounted();

    // A project's own word counts for that project only.
    $client = Client::factory()->create(['user_id' => $this->admin->id, 'name' => 'Qureshi Textiles']);
    $this->rec->update(['client_id' => $client->id]);
    ($this->page)()->call('addToVocabulary', 'Ittefaq')->assertReturned(['ok' => true])->assertActionNotMounted();
    expect($client->fresh()->keytermList())->toBe(['Ittefaq'])->and(($this->words)())->toBe(['Faisalabad'])->and(WebProof::fresh())->toBeFalse();
});

it('says so when the vocabulary was filled up while the code was asked for', function () {
    $page = ($this->page)()->call('addToVocabulary', 'Faisalabad')->assertActionMounted('confirmItsYou');
    $full = array_map(fn (int $n): string => 'Term'.$n, range(1, 200));
    app(SettingsRepository::class)->set('vocabulary.keyterms', $full);

    $page->fillForm(['proof' => ($this->code)()])->callMountedAction()->assertNotified('The vocabulary already has 200 keyterms. Remove one first.');
    expect(($this->words)())->toBe($full);
});

it('changes nothing for a window opened by hand, and opens for nobody but the super admin', function () {
    foreach ([['run' => $this->run->id], ['word' => 'Faisalabad'], []] as $asked) {
        ($this->page)()->call('mountAction', 'confirmItsYou', $asked)->call('callMountedAction')->assertHasActionErrors(['proof' => 'required']);
    }

    $owner = Fx::user();
    $theirs = Fx::session($owner, null, ['title' => 'Call with Sana', 'status' => 'completed']);
    Fx::readyRecording($theirs);
    $this->actingAs($owner, 'web');
    WebProof::remember();
    Livewire::test(ViewCaptureSession::class, ['record' => $theirs->id])->call('mountAction', 'confirmItsYou', ['word' => 'Faisalabad'])->assertSet('mountedActions', []);

    expect(($this->first)())->not->toBe('soniox')->and(($this->words)())->toBe([]);
});

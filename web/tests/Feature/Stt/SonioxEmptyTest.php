<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\EngineFallbackJob;
use App\Jobs\TranscribeFinalJob;
use App\Models\Setting;
use App\Models\Transcript;
use App\Services\CredentialVault;
use App\Services\SettingsRepository;
use App\Stt\LanguageRouter;
use App\Stt\SttRefusals;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(InteractsWithDeviceApi::class);

/*
 * Soniox says that our account is empty (HTTP 402). No text waits for that: the next engine has the recording at once. And
 * the super admins get one mail, at most one in 24 hours, as long as Soniox goes on saying it.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-28 09:00:00'));
    Fx::superAdmin();
    /** @return list<string> the mails so far, subject and text */
    $this->mails = fn (): array => app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($sent): string => $sent->getOriginalMessage()->getSubject()."\n".$sent->getOriginalMessage()->getTextBody())->values()->all();
    $this->empty = fn () => app(SttRefusals::class)->noteSonioxEmpty();
    $this->alert = fn () => Artisan::call('stt:refusal-alert');
});

describe('the mail', function () {
    it('says in three lines what is broken, what the customer sees and what to do', function () {
        app(SettingsRepository::class)->set('display.timezone', 'Asia/Karachi');
        ($this->alert)();
        expect(($this->mails)())->toBe([]);

        ($this->empty)();
        ($this->alert)();

        $mails = ($this->mails)();
        expect($mails)->toHaveCount(1);
        [$subject, $broken, $sees, $do] = explode("\n", $mails[0]);
        expect($subject)->toBe('['.config('app.name').'] Soniox has no credit or budget left')
            ->and($broken)->toStartWith('What is broken: ')->toContain('Dec 28, 2:00 PM PKT')
            ->and($sees)->toStartWith('What the customer sees: ')
            ->and($do)->toStartWith('What to do: ')->toContain('https://console.soniox.com')
            ->and(explode("\n", trim($mails[0])))->toHaveCount(4);
    });

    it('goes once in 24 hours, only after Soniox said it again, and no more once it works', function () {
        ($this->empty)();
        ($this->empty)(); // two recordings in the same second
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(1);

        // Still empty: every recording is told so, nobody else is, also past midnight.
        foreach ([1, 10, 12] as $hours) {
            $this->travel($hours)->hours();
            ($this->empty)();
            ($this->alert)();
        }
        expect(($this->mails)())->toHaveCount(1);

        // A day after the mail and still empty: one more.
        $this->travel(61)->minutes();
        ($this->empty)();
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(2);

        // It works again: Soniox says it no more.
        $this->travel(25)->hours();
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(2);
    });

    it('does not come a second time when it works again, however late the last refusal was on the first day', function (int $minutes) {
        ($this->empty)();
        ($this->alert)();
        // Refused again after the mail, then credit was added: the next two days, every hour.
        $this->travel($minutes)->minutes();
        ($this->empty)();
        foreach (range(1, 48) as $_) {
            $this->travel(1)->hours();
            ($this->alert)();
        }

        expect(($this->mails)())->toHaveCount(1);
    })->with([30, 12 * 60, 23 * 60 + 59]);

    it('names the monthly budget too: Soniox answers the same when that is reached', function () {
        ($this->empty)();
        ($this->alert)();

        [$subject, $broken, , $do] = explode("\n", ($this->mails)()[0]);
        expect($subject)->toContain('budget')->and($broken)->toContain('monthly budget')->and($do)->toContain('add credit')->toContain('raise the monthly budget');
    });

    it('is not sent again when a deploy empties the cache', function () {
        ($this->empty)();
        ($this->alert)();
        Cache::flush();
        $this->travel(2)->hours();
        ($this->empty)();
        ($this->alert)();

        expect(($this->mails)())->toHaveCount(1);
    });

    it('goes once when two runs meet', function () {
        ($this->empty)();
        $nested = false;
        Event::listen(MessageSending::class, function () use (&$nested): void {
            if (! $nested) {
                $nested = true;
                Artisan::call('stt:refusal-alert');
            }
        });
        ($this->alert)();

        expect($nested)->toBeTrue()->and(($this->mails)())->toHaveCount(1);
    });

    it('is tried again an hour later when the mail server is down', function () {
        $down = true;
        Event::listen(MessageSending::class, function () use (&$down): void {
            if ($down) {
                throw new TransportException('Connection could not be established with host "smtp.example.test:587"');
            }
        });
        ($this->empty)();
        ($this->alert)();

        $down = false;
        $this->travel(30)->minutes();
        ($this->alert)();
        expect(($this->mails)())->toBe([]);

        $this->travel(31)->minutes();
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(1);
    });

    it('does not tell of a day that is over', function () {
        ($this->empty)();
        $this->travel(25)->hours();
        ($this->alert)();

        expect(($this->mails)())->toBe([]);
    });

    it('leaves the alert about AssemblyAI as it is, and that one leaves this mail as it is', function () {
        ($this->empty)();
        expect(app(SttRefusals::class)->alert())->toBeNull();
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(1);

        app(SttRefusals::class)->record('no_credit', 'captions');
        ($this->alert)();
        expect(($this->mails)())->toHaveCount(2)->and(($this->mails)()[1])->toContain('no AssemblyAI credit');
    });
});

describe('a recording', function () {
    beforeEach(function () {
        Queue::fake();
        [$this->device] = $this->enroll();
        foreach (['soniox', 'groq'] as $company) {
            app(CredentialVault::class)->put($company, 'api_key', "{$company}_test_key_1234567890");
        }
        app(SettingsRepository::class)->set('routing.final', ['ar' => ['soniox', 'groq']]);
        Http::fake(fn (HttpRequest $request) => Http::response(['message' => 'Organization balance exhausted.'], 402));
        $this->session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['language' => 'ar', 'final_provider' => 'soniox']);
        $this->send = function (): Transcript {
            $transcript = $this->session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Pending, 'language' => 'ar']);
            app()->call([new TranscribeFinalJob($transcript->id), 'handle']);

            return $transcript->refresh();
        };
        $this->read = fn (): Transcript => $this->session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'soniox', 'status' => TranscriptStatus::Submitted,
            'language' => 'ar', 'provider_job_id' => 'job_1', 'provider_transcript_id' => 'file_1', 'submitted_at' => now()->subMinutes(11)]);
    });

    it('whose text cannot be read for want of credit is one the super admins hear of', function () {
        ($this->read)();
        Artisan::call('stt:reconcile');
        expect(($this->mails)())->toBe([], 'the recording never waits for a mail');

        ($this->alert)();
        expect(($this->mails)())->toHaveCount(1)->and(($this->mails)()[0])->toContain('Soniox has no credit or budget left');
    });

    it('that is refused when it is sent goes to the next engine at once, and the super admins hear of it', function () {
        $transcript = ($this->send)();
        expect($transcript->status)->toBe(TranscriptStatus::Failed)->and(($this->mails)())->toBe([], 'the recording never waits for a mail');
        Queue::assertPushed(EngineFallbackJob::class, 1);
        (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq');

        ($this->alert)();
        expect(($this->mails)())->toHaveCount(1)->and(($this->mails)()[0])->toContain('Soniox has no credit or budget left');
    });

    it('goes to the next engine all the same when the note cannot be written, and no mail goes out on its way', function () {
        config(['echoledger.alerts.email' => 'alarms@example.test', 'echoledger.alerts.cache_store' => 'array']);
        $tried = 0;
        Setting::saving(function (Setting $setting) use (&$tried): void {
            if ($setting->key === SttRefusals::SONIOX_EMPTY) {
                $tried++;
                throw new RuntimeException('The database is gone.');
            }
        });
        $transcript = ($this->send)();

        expect($tried)->toBe(1)->and($transcript->status)->toBe(TranscriptStatus::Failed)
            ->and($transcript->error)->toContain('Organization balance exhausted')->and(($this->mails)())->toBe([]);
        (new EngineFallbackJob($transcript->id))->handle(app(LanguageRouter::class));
        expect($transcript->refresh()->status)->toBe(TranscriptStatus::Pending)->and($transcript->provider)->toBe('groq');
    });

    it('that Soniox refuses for another reason is no empty account', function (int $status) {
        Http::swap(new Factory);
        Http::fake(fn () => Http::response(['message' => 'No.'], $status));
        ($this->send)();
        ($this->alert)();

        expect(($this->mails)())->toBe([])->and(app(SettingsRepository::class)->get(SttRefusals::SONIOX_EMPTY))->toBeNull();
    })->with([400, 401, 403, 429, 500]);
});

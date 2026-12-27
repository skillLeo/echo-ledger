<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Enums\SttProviderKey;
use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementVoice;
use App\Services\Assist\PrepVoice;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Spending;
use App\Services\Storage\RecordingFiles;
use App\Services\Usage\AiOff;
use App\Services\Usage\BudgetGuard;
use App\Services\Usage\UsageLedger;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Audio\AudioPrep;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * What the other person says about a page after a call instead of writing it (docs/MADAD_API.md, AG-08b): two minutes at the most.
 * The sound comes up once, waits encrypted, is heard by two engines, and is erased right then, whether they understood it or not.
 * One that nobody got to is erased by the sweep before it is an hour old. What was heard changes nothing by itself: SaidChanges
 * makes a list of it, and only Send sends that.
 *
 * The page's owner pays, inside their limits. The other person never learns of a limit: they are asked to write.
 */
class PageVoices
{
    public const SECONDS = 120;

    /** Where a sound waits, encrypted. It is in no backup: it is gone within the hour. */
    public const FOLDER = 'page-voices/';

    /** How it is booked: `client_page_voice`. */
    public const PURPOSE = 'page_voice';

    /** The sweep comes every ten minutes, so nothing is there for an hour. */
    public const SOUND_MINUTES = 45;

    /** Longer than an opened page can be sent. After it the words are erased. */
    public const WORDS_HOURS = 48;

    /** A recorder stops a moment late. */
    private const SLACK_SECONDS = 3;

    private const A_DAY = 10;

    /** How often the model is asked about the same words. */
    private const ASKS = 2;

    /** Longer than two engines and the model take. */
    private const HEAR_SECONDS = 180;

    /** So long the second press of the same button waits for the first one. */
    private const WAIT_SECONDS = 45;

    private const SWEPT_AT_ONCE = 200;

    private const LABEL = 'page-voice';

    public function __construct(
        private readonly RecordingFiles $store,
        private readonly AgreementLinks $links,
        private readonly VoiceEars $ears,
        private readonly VoiceModel $model,
        private readonly AudioPrep $audio,
        private readonly Paying $paying,
        private readonly Spending $spending,
    ) {}

    /** Whether "Say it" would work now. Without it the page has no such button. */
    public function isOffered(ClientAgreementLink $link): bool
    {
        return $this->model->isOpen() && $this->audio->available() && $this->ears->areThere($link->workspace_id, $link->user_id) && $this->mayPay($link);
    }

    /** The same for the page at the link [$token]. */
    public function isOfferedOn(string $token): bool
    {
        $link = $this->links->find($token, ofPage: true);

        return $link !== null && $this->isOffered($link);
    }

    /**
     * Keeps a sound that came up. The same one twice is one.
     *
     * @param  resource  $body
     *
     * @throws NotClear with the sentence for the person
     */
    public function keep(ClientAgreementLink $link, PageOnLink $page, string $fingerprint, string $sha256, $body): ClientAgreementVoice
    {
        $most = ChunkedUploadService::advertisedChunkSize();
        $bytes = (string) stream_get_contents($body, $most + 1);
        if (strlen($bytes) > $most) {
            throw new NotClear('voice_long');
        }
        if (! hash_equals($sha256, hash('sha256', $bytes)) || ! PrepVoice::isAudio($bytes)) {
            throw new NotClear('voice_again');
        }
        if (! $this->isOffered($link)) {
            throw new NotClear('voice_write');
        }
        $voice = null;
        // While nobody else presses on this page: two phones never get past the limit together.
        $page->press(function (Page $now) use ($link, $fingerprint, $sha256, &$voice): void {
            $link = $this->links->locked($link) ?? throw new Refused(Reason::TakenBack);
            if ($now->state()->isAgreed() || ! in_array((string) $link->person, $now->others, true)) {
                throw new Refused(Reason::NotOnThisPage);
            }
            if ($now->fingerprint() !== $fingerprint) {
                throw new Refused(Reason::OldVersion);
            }
            $voice = $this->of($link)->where(['sha256' => $sha256, 'fingerprint' => $fingerprint])->where('state', '!=', ClientAgreementVoice::FAILED)->orderBy('id')->first();
            if ($voice !== null) {
                return;
            }
            if (RateLimiter::hit('page-voices:'.$link->agreement_id.':'.$link->person, 86_400) > self::A_DAY) {
                throw new NotClear('voice_write');
            }
            $voice = ClientAgreementVoice::query()->create(['workspace_id' => $link->workspace_id, 'user_id' => $link->user_id, 'client_id' => $link->client_id, 'link_id' => $link->id,
                'fingerprint' => $fingerprint, 'sha256' => $sha256, 'state' => ClientAgreementVoice::WAITS]);
        }, $link->id);
        if ($voice === null) {
            throw new Refused(Reason::NotPossibleNow);
        }
        if ($voice->state === ClientAgreementVoice::WAITS && $voice->path === null) {
            $this->put($voice, $bytes);
        }

        return $voice;
    }

    /** One of the messages of the person of [$link]; null for anybody else's. */
    public function find(ClientAgreementLink $link, string $id): ?ClientAgreementVoice
    {
        return $this->of($link)->whereKey($id)->first();
    }

    /**
     * Has it heard, once: a second press waits for the first one and gets the same.
     *
     * @throws NotClear with the sentence for the person
     */
    public function hear(ClientAgreementVoice $voice, ClientAgreementLink $link, Page $page, string $lang): ClientAgreementVoice
    {
        try {
            return Cache::lock('page-voice:'.$voice->id, self::HEAR_SECONDS)->block(self::WAIT_SECONDS, fn (): ClientAgreementVoice => $this->heard($voice->id, $link, $page, $lang));
        } catch (LockTimeoutException) {
            throw new NotClear('voice_again');
        }
    }

    /** They say it again, or go another way: the sound and the words are erased. */
    public function forget(ClientAgreementVoice $voice): void
    {
        $voice->delete();
        $this->eraseBytes([$voice]);
    }

    /**
     * What the store keeps of messages whose rows are gone.
     *
     * @param  iterable<ClientAgreementVoice>  $voices
     */
    public function eraseBytes(iterable $voices): void
    {
        foreach ($voices as $voice) {
            $this->store->erase(self::pathOf($voice));
        }
    }

    /** Erases every sound that is still there after SOUND_MINUTES, whatever became of who should have heard it, and every word after WORDS_HOURS. */
    public function sweep(): int
    {
        $before = now()->subMinutes(self::SOUND_MINUTES);
        $removed = 0;
        foreach (ClientAgreementVoice::acrossPeople()->whereIn('state', [ClientAgreementVoice::WAITS, ClientAgreementVoice::HEARING])->where('created_at', '<', $before)->orderBy('created_at')->limit(self::SWEPT_AT_ONCE)->get() as $voice) {
            $this->end($voice);
            $removed++;
        }
        // And whatever else lies there: one whose row is gone, or that a store did not let go at first.
        $disk = $this->store->disk();
        foreach ($disk->directoryExists(self::FOLDER) ? $disk->allFiles(self::FOLDER) : [] as $path) {
            if ($disk->lastModified($path) < $before->getTimestamp()) {
                $this->store->erase($path);
                $removed++;
            }
        }
        foreach (glob(config('echoledger.tmp_dir').DIRECTORY_SEPARATOR.self::LABEL.'-*') ?: [] as $plain) {
            $removed += @filemtime($plain) < $before->getTimestamp() && @unlink($plain) ? 1 : 0;
        }
        foreach (ClientAgreementVoice::acrossPeople()->where('created_at', '<', now()->subHours(self::WORDS_HOURS))->where('state', '!=', ClientAgreementVoice::SENT)->orderBy('created_at')->limit(self::SWEPT_AT_ONCE)->get() as $voice) {
            $sent = $this->sentOf($voice);
            if ($sent !== null) {
                // The words go too. Which of the changes they sent were spoken stays, for the page's owner.
                $voice->update(['state' => ClientAgreementVoice::SENT, 'heard' => $sent]);

                continue;
            }
            $this->forget($voice);
            $removed++;
        }

        return $removed;
    }

    /**
     * The ids of those changes in the open answer of the person of [$link] that they said by voice and checked: about a line that they
     * spoke about, or a new line in their spoken words. For the page's owner, who sees it beside the change. Only what was said since
     * this version of [$page] was sent counts: a line that they spoke about once can be typed the next time.
     *
     * @return list<string>
     */
    public function saidByVoice(ClientAgreementLink $link, Page $page): array
    {
        $answer = $page->answerOf((string) $link->person);
        $sent = array_find($page->events(), static fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $page->version());
        $changes = $answer['data']['changes'] ?? [];
        if ($sent === null || $changes === []) {
            return [];
        }
        // Two versions can read the same (the owner kept what stood there), so the text alone does not tell them apart.
        $voices = $this->of($link)->where('fingerprint', $page->fingerprint())->where('created_at', '>=', Carbon::createFromTimestamp($sent['at']))->whereIn('state', [ClientAgreementVoice::HEARD, ClientAgreementVoice::SENT])->get()->all();

        return array_values(array_unique(array_merge(...array_map(static fn (ClientAgreementVoice $voice): array => self::among($voice, $changes), $voices))));
    }

    /** @return array{lines: list<string>, new: list<string>}|null which of the changes they sent since come from [$voice]; null when none does */
    private function sentOf(ClientAgreementVoice $voice): ?array
    {
        $link = $voice->state === ClientAgreementVoice::HEARD ? ClientAgreementLink::acrossPeople()->find($voice->link_id) : null;
        $page = $link === null ? null : ProjectFacts::pageOnLink($link->agreement_id, $link->client_id, $link->workspace_id, $link->user_id)?->page;
        $sent = null;
        foreach ($page?->events() ?? [] as $event) {
            if ($event['what'] !== 'changes' || $event['who'] !== $link?->person || $event['at'] < $voice->created_at->getTimestamp()) {
                continue;
            }
            $ids = self::among($voice, $event['data']['changes'] ?? []);
            foreach (array_filter($event['data']['changes'] ?? [], static fn (array $change): bool => in_array($change['id'] ?? null, $ids, true)) as $change) {
                $sent ??= ['lines' => [], 'new' => []];
                is_array($change['line']) ? array_push($sent['new'], ...self::textsOf($change['line'])) : $sent['lines'][] = (string) $change['line'];
            }
        }

        return $sent;
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return list<string>
     */
    private static function among(ClientAgreementVoice $voice, array $changes): array
    {
        [$lines, $new] = array_map(static fn (string $key): array => is_array($voice->heard[$key] ?? null) ? $voice->heard[$key] : [], ['lines', 'new']);

        return array_values(array_filter(array_map(static function (array $change) use ($lines, $new): ?string {
            $line = $change['line'] ?? null;
            $isSaid = is_array($line) ? array_intersect(self::textsOf($line), $new) !== [] : in_array($line, $lines, true);

            return $isSaid && is_string($change['id'] ?? null) ? $change['id'] : null;
        }, $changes)));
    }

    /**
     * @param  array<string, mixed>  $line  a new line, in one language or more
     * @return list<string>
     */
    private static function textsOf(array $line): array
    {
        return array_values(array_filter([...array_values((array) ($line['text'] ?? [])), ...array_values((array) ($line['label'] ?? []))], is_string(...)));
    }

    private function heard(string $id, ClientAgreementLink $link, Page $page, string $lang): ClientAgreementVoice
    {
        $voice = $this->find($link, $id) ?? throw new NotClear('voice_again');
        if ($voice->state === ClientAgreementVoice::HEARING) {
            // Nobody holds it any more, so whoever heard it died on the way. It is not paid for twice.
            $this->end($voice);
        }
        if ($voice->state === ClientAgreementVoice::FAILED) {
            throw new NotClear('voice_again');
        }
        if ($voice->state === ClientAgreementVoice::WAITS) {
            $this->listen($voice, $link);
        }
        if ($voice->state === ClientAgreementVoice::WORDS) {
            $this->point($voice, $link, $page, $lang);
        }

        return $voice;
    }

    /** Both engines, and then the sound is gone, however it went. */
    private function listen(ClientAgreementVoice $voice, ClientAgreementLink $link): void
    {
        [$plain, $wav] = [RecordingFiles::tempPath(self::LABEL), RecordingFiles::tempPath(self::LABEL)];
        try {
            if ($voice->path === null || ! $this->mayPay($link)) {
                throw new NotClear($voice->path === null ? 'voice_again' : 'voice_write');
            }
            $voice->update(['state' => ClientAgreementVoice::HEARING]);
            $this->store->decryptToFile($voice->path, $plain, $voice->id);
            // What is measured is what the engines get.
            $seconds = $this->audio->soundUpTo($plain, self::SECONDS + 2 * self::SLACK_SECONDS, $wav);
            if ($seconds === null || $seconds <= 0.0) {
                throw new NotClear('voice_again');
            }
            if ($seconds > self::SECONDS + self::SLACK_SECONDS) {
                throw new NotClear('voice_long');
            }
            $texts = $this->ears->hear($wav, $seconds, $voice->workspace_id, $voice->user_id,
                static fn (SttProviderKey $engine, int $ms) => app(UsageLedger::class)->recordPageVoice($voice->user_id, $voice->workspace_id, $voice->id, $engine, $ms)) ?? throw new NotClear('voice_again');
            if (in_array('', $texts, true)) {
                throw new NotClear('voice_silent');
            }
            $voice->update(['state' => ClientAgreementVoice::WORDS, 'path' => null, 'heard' => (new Heard(...$texts))->toArray()]);
        } catch (NotClear $notClear) {
            $this->end($voice);
            throw $notClear;
        } catch (Throwable $e) {
            $this->end($voice);
            Log::warning('A voice on a page was not heard.', ['error' => class_basename($e)]);
            throw new NotClear('voice_again');
        } finally {
            @unlink($plain);
            @unlink($wav);
            $this->eraseBytes([$voice]);
        }
    }

    /** The one question to the model. */
    private function point(ClientAgreementVoice $voice, ClientAgreementLink $link, Page $page, string $lang): void
    {
        if ($voice->asked >= self::ASKS) {
            throw new NotClear('voice_write');
        }
        $tries = $voice->asked + 1;
        $voice->update(['asked' => $tries]);
        $words = $voice->words();
        try {
            $project = Client::acrossPeople()->findOrFail($voice->client_id);
            ['points' => $points, 'question' => $question] = $this->model->point($page, (string) $link->person, $words->first, $lang, $this->paying->of($project, self::PURPOSE));
        } catch (NotRead $e) {
            throw new NotClear($e->later && in_array($e->why, ['busy', 'time'], true) && $tries < self::ASKS ? 'voice_later' : 'voice_write');
        } catch (Throwable $e) {
            Log::warning('Nobody pointed at what a voice on a page asks for.', ['error' => class_basename($e)]);
            throw new NotClear('voice_write');
        }
        $heard = Heard::of($words->first, $words->second, $points, $question);
        // A line is kept by its own id too: its number says nothing beside another version of the page.
        $lines = array_values(array_filter(array_map(static fn (array $point): mixed => $page->body()['points'][$point['line']]['id'] ?? null, $heard->points)));
        $new = array_merge(...array_map(static fn (array $point): array => $point['do'] === 'add' ? array_values(array_filter([$point['words'], $point['about']])) : [], $heard->points));
        $voice->update(['state' => ClientAgreementVoice::HEARD, 'heard' => [...$heard->toArray(), 'lines' => $lines, 'new' => $new]]);
    }

    /** Nobody will hear it any more. */
    private function end(ClientAgreementVoice $voice): void
    {
        $this->eraseBytes([$voice]);
        $voice->update(['state' => ClientAgreementVoice::FAILED, 'path' => null]);
    }

    private function put(ClientAgreementVoice $voice, string $bytes): void
    {
        $plain = RecordingFiles::tempPath(self::LABEL);
        $path = self::pathOf($voice);
        try {
            file_put_contents($plain, $bytes);
            $this->store->encryptInto($plain, $path, $voice->id);
            $isKept = DB::transaction(static fn (): bool => ClientAgreementVoice::acrossPeople()->whereKey($voice->id)->where('state', ClientAgreementVoice::WAITS)->lockForUpdate()->first()?->update(['path' => $path]) === true, attempts: 3);
        } catch (Throwable $e) {
            $this->end($voice);
            throw $e;
        } finally {
            @unlink($plain);
        }
        if (! $isKept) {
            $this->store->erase($path); // the project or the link went in the same moment
            throw new NotClear('voice_again');
        }
        $voice->refresh();
    }

    /** Whether the page's owner can pay for the ears and for the question behind them: nobody is heard for nothing. */
    private function mayPay(ClientAgreementLink $link): bool
    {
        try {
            app(ClientWorkspace::class)->assertCanSpend($link->workspace_id);
        } catch (ApiError) {
            return false;
        }

        $project = Client::acrossPeople()->find($link->client_id);

        return $project !== null && ! $this->spending->isUsedUp($project) && ! AiOff::is(AiOff::TRANSCRIPTION) && ! app(BudgetGuard::class)->limitReached() && ! app(PlanLimits::class)->minutesReached($link->workspace_id, $link->user_id) && $this->paying->whyNot() === null;
    }

    private static function pathOf(ClientAgreementVoice $voice): string
    {
        return self::FOLDER.$voice->id.'.elr';
    }

    /** @return Builder<ClientAgreementVoice> those of the person of [$link] on its page, also through a link they had before */
    private function of(ClientAgreementLink $link): Builder
    {
        return ClientAgreementVoice::acrossPeople()->whereIn('link_id', ClientAgreementLink::acrossPeople()
            ->where(['client_id' => $link->client_id, 'agreement_id' => $link->agreement_id, 'person' => $link->person])->select('id'));
    }
}

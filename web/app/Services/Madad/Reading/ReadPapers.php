<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Models\Client;
use App\Models\ClientFile;
use App\Models\RequestUpload;
use App\Models\User;
use App\Services\Documents\DocumentText;
use App\Services\InterfaceFlags;
use App\Services\Madad\ProjectFacts;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Which papers of a project are read for facts, and when; the queue, its order and who may ask are those of the calls
 * (ReadForFacts). A new paper is read by itself when it has at most PaperPrice::BY_ITSELF pages and fits into what is left of
 * the month; a photo of a paper has one page. A longer one, every older one and every one that came through a request link is only counted, which costs
 * nothing: the person sees the price first.
 *
 * @phpstan-import-type Going from CallReader
 */
final class ReadPapers
{
    /** A paper that came so long ago is an old one, wherever it is now. */
    private const NEW_DAYS = 7;

    /** So many papers it looks at that nobody told us about. */
    private const MISSED = 2000;

    public function __construct(
        private readonly InterfaceFlags $flags,
        private readonly ReadForFacts $reading,
        private readonly PaperReader $reader,
    ) {}

    /** Papers have a switch of their own (config/madad.php): off, calls are read as before and no paper is. */
    public static function isOn(): bool
    {
        return config('madad.MX-20.papers') !== false;
    }

    private static function isOpen(): bool
    {
        return self::isOn() && ReadForFacts::isOpen();
    }

    /** ClientFile::saved: a paper can be read now, or it went to another project (RequestSubmissionChanges). */
    public static function saved(ClientFile $paper): void
    {
        $from = $paper->wasChanged('client_id') ? $paper->getOriginal('client_id') : null;
        $isReady = $paper->status === 'ready' && ($paper->wasRecentlyCreated || $paper->wasChanged('status'));
        if (is_string($from)) {
            self::gone($paper, $from);
        }
        if ((is_string($from) || $isReady) && self::isOpen()) {
            self::later($paper->id, static fn (self $papers) => $papers->arrived($paper->id));
        }
    }

    /** RequestUpload::saved: what somebody sent through a link is a file of the project now. A photo of theirs was not stored before. */
    public static function sent(RequestUpload $upload): void
    {
        $paper = $upload->wasChanged('client_file_id') ? $upload->client_file_id : null;
        if ($paper !== null && self::isOpen()) {
            self::later($paper, static fn (self $papers) => $papers->arrived($paper));
        }
    }

    /**
     * ClientFile::deleted: what was found in a paper went with it. The names that only it gave to things go too, whatever is
     * switched off, and the copy of it that was left out may be read now.
     */
    public static function gone(ClientFile $paper, ?string $from = null): void
    {
        $project = $from ?? $paper->client_id;
        self::later($paper->id, static function (self $papers) use ($paper, $project): void {
            $file = Client::acrossPeople()->whereKey($project)->where(['workspace_id' => $paper->workspace_id, 'user_id' => $paper->user_id])->first();
            $copies = $file === null ? [] : ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id)->forgetPaper($paper->id);
            foreach (self::isOpen() ? $copies : [] as $copy) {
                $papers->arrived($copy);
            }
        });
    }

    /**
     * One paper of a file, or its next part.
     *
     * @param  Going|null  $going
     * @return string|null the fixed word why it was not read; null when it was, or when it is another job's by now
     */
    public function read(ProjectFacts $door, Client $file, User $person, string $id, ?array $going): ?string
    {
        $paper = ClientFile::query()->withoutGlobalScopes()->whereKey($id)->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])->first();

        return $paper === null ? null : $this->reader->read($door, $file, $person, $paper, $going);
    }

    /** Once a night: papers of the last days that no job was told about, and copies of one that is no longer there. */
    public function nightly(): void
    {
        foreach (ProjectFacts::missedPapers(now()->subDays(2), now()->subHour(), self::MISSED) as $id) {
            self::quietly($id, fn () => $this->arrived($id));
        }
    }

    /**
     * What it costs to read the papers of a file that wait for the person, or [$only] some of them: asked before anything is
     * paid. Those that nobody counted yet are counted now, by a job and for nothing; ask again while there are some.
     *
     * @param  list<string>|string|null  $only
     * @return array{papers: int, pages: int, usd: float, counting: int}
     */
    public function priceOf(Client $file, User $person, array|string|null $only = null): array
    {
        $papers = $this->mayRead($file, $person) ? $this->waiting($file, $only) : [];
        $counted = array_filter($papers, static fn (array $paper): bool => $paper['pages'] > 0);
        if (count($counted) < count($papers)) {
            foreach (array_filter($papers, static fn (array $paper): bool => $paper['pages'] === null) as $paper) {
                $this->door($file)->waits([...$paper, 'pages' => 0], again: true);
            }
            ReadForFacts::start($file);
        }
        $pages = (int) array_sum(array_column($counted, 'pages'));

        return ['papers' => count($counted), 'pages' => $pages, 'usd' => PaperPrice::usd(...array_column($counted, 'pages')), 'counting' => count($papers) - count($counted)];
    }

    /**
     * The person says yes to the sum they saw, for all papers that wait for it or for [$only] some.
     *
     * @param  list<string>|string|null  $only
     * @return int|null how many wait to be read now; null when it costs more by now than [$seenUsd]: show the new sum
     */
    public function readOld(Client $file, User $person, float $seenUsd, array|string|null $only = null): ?int
    {
        if (! $this->mayRead($file, $person)) {
            return 0;
        }
        $papers = array_filter($this->waiting($file, $only), static fn (array $paper): bool => $paper['pages'] > 0);
        if (PaperPrice::usd(...array_column($papers, 'pages')) > $seenUsd) {
            return null;
        }
        $door = $this->door($file);
        $waiting = count(array_filter($papers, static fn (array $paper): bool => $door->waits($paper, reason: 'asked', again: true)));
        if ($waiting > 0) {
            ReadForFacts::start($file);
        }

        return $waiting;
    }

    /** A paper is there and can be read: a new one waits to be read, an old one to be counted. */
    private function arrived(string $id): void
    {
        $paper = ClientFile::query()->withoutGlobalScopes()->whereKey($id)->where('status', 'ready')->first();
        $file = $paper === null ? null : Client::acrossPeople()->whereKey($paper->client_id)->where(['workspace_id' => $paper->workspace_id, 'user_id' => $paper->user_id])->first();
        $person = $file === null ? null : User::query()->find($file->user_id);
        if ($paper === null || $file === null || $person === null || ! $this->mayRead($file, $person)) {
            return;
        }
        // A photo is ready before it is stored. sent() comes again when it is.
        if ($paper->path === null && DocumentText::isImage($paper->mime)) {
            return;
        }
        // One that came through a request link is a stranger's: it costs nothing before the person said yes, however short it is.
        $isSent = $paper->request_submission_id !== null || RequestUpload::query()->where('client_file_id', $paper->id)->exists();
        $goesByItself = ! $isSent && $paper->created_at->isAfter(now()->subDays(self::NEW_DAYS));
        if ($this->door($file)->waits([...PaperReader::source($paper), 'pages' => $goesByItself ? null : 0], again: true)) {
            ReadForFacts::start($file);
        }
    }

    /**
     * @param  list<string>|string|null  $only
     * @return list<array{source_type: string, client_file_id: string, happened_at: Carbon, pages: int|null}>
     */
    private function waiting(Client $file, array|string|null $only): array
    {
        return array_values(array_filter($this->door($file)->unreadPapers(), static fn (array $paper): bool => $only === null || in_array($paper['client_file_id'], (array) $only, true)));
    }

    /** The person's own file, with the page of it and the AI notes on. */
    private function mayRead(Client $file, User $person): bool
    {
        return (int) $file->user_id === (int) $person->id && self::isOpen() && $this->flags->active(InterfaceFlags::MD_PEOPLE, $person, (int) $file->workspace_id) && $this->reading->mayAsk($file, $person);
    }

    private function door(Client $file): ProjectFacts
    {
        return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
    }

    /** @param  Closure(self): void  $do  after the file is saved for good */
    private static function later(string $id, Closure $do): void
    {
        DB::afterCommit(static fn () => self::quietly($id, static fn () => $do(app(self::class))));
    }

    /** Adding or deleting a file never fails because of this, and no word of it gets into a log. */
    private static function quietly(string $id, Closure $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            Log::warning('A paper does not wait to be read for facts', ['file' => $id, 'error' => $e::class]);
        }
    }
}

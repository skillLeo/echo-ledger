<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Services\ChunkedUploadService;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\PlanLimits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The files that the other person adds to their changes on a page after a call (docs/MADAD_API.md, AG-08): a contract, a
 * picture, a plan. They lie beside the changes and are never read, so a file can change no line.
 *
 * What a file may be is decided by the checks of Request files (RequestLinks), by its content and not by its name. It comes in
 * parts, waits encrypted, and belongs to an answer only when that is sent. One that was picked and never sent is erased.
 */
final class PageFiles
{
    /** With one answer. */
    public const MOST = 3;

    /** Where they are kept, encrypted, and where their parts wait. */
    public const FOLDER = 'page-files/';

    public const PARTS = 'page-file-parts';

    /** Longer than an opened page can be sent (AgreementLinks: a day), so what somebody is about to send is still there. */
    public const UNSENT_HOURS = 48;

    /** Kept of one person of a page, whatever becomes of their answers. They fill the storage of the page's owner. */
    private const OF_A_PERSON = 9;

    private const STARTS_A_DAY = 30;

    private const SWEPT_AT_ONCE = 200;

    /** Longer than putting a file of 20 MB together takes. */
    private const FINISH_SECONDS = 300;

    public function __construct(private readonly RecordingFiles $store, private readonly AgreementLinks $links) {}

    /**
     * A file that begins to come. The same file once more goes on where it stopped. It counts in the storage of the page's owner
     * from here on, so files that come together do not get past it together.
     *
     * @throws NotClear with the sentence for the person
     */
    public function start(ClientAgreementLink $link, PageOnLink $page, string $name, string $type, int $size, string $sha256): ClientAgreementFile
    {
        $name = RequestLinks::fileName(mb_scrub($name));
        // What the browser calls it helps only a name without an ending. A wrong ending is no file for here, whatever it is called.
        $mime = RequestLinks::documentType($name, self::endingOf($name) === '' ? $type : null);
        if ($mime === null || $size < 1) {
            throw new NotClear('file_kind');
        }
        if ($size > ClientWorkspace::MAX_FILE_BYTES) {
            throw new NotClear('file_big');
        }
        $file = null;
        // While nobody else presses on this page: two phones never get past the limits together.
        $page->press(function (Page $now) use ($link, $name, $mime, $size, $sha256, &$file): void {
            $link = $this->links->locked($link) ?? throw new Refused(Reason::TakenBack);
            if ($now->state()->isAgreed() || ! in_array((string) $link->person, $now->others, true)) {
                throw new Refused(Reason::NotOnThisPage);
            }
            $file = $this->of($link)->whereNull('press')->where('sha256', $sha256)->where('size_bytes', $size)->orderBy('id')->first();
            if ($file !== null) {
                return;
            }
            if ($this->of($link)->count() >= self::OF_A_PERSON || RateLimiter::hit('page-files:'.$link->id, 86_400) > self::STARTS_A_DAY) {
                throw new NotClear('file_full');
            }
            try {
                app(PlanLimits::class)->assertStorage($link->workspace_id, $size, $link->user_id);
            } catch (ApiError) {
                throw new NotClear('file_full'); // that their storage is full is nobody else's business
            }
            $chunk = ChunkedUploadService::advertisedChunkSize();
            $file = ClientAgreementFile::query()->create(['workspace_id' => $link->workspace_id, 'user_id' => $link->user_id, 'client_id' => $link->client_id, 'link_id' => $link->id,
                'name' => $name, 'mime' => $mime, 'size_bytes' => $size, 'sha256' => $sha256, 'chunk_size_bytes' => $chunk, 'total_chunks' => (int) ceil($size / $chunk)]);
        }, $link->id);

        return $file ?? throw new Refused(Reason::NotPossibleNow);
    }

    /** One of the files of the person of [$link], whole or not; null for the file of anybody else. */
    public function find(ClientAgreementLink $link, string $id): ?ClientAgreementFile
    {
        return $this->of($link)->whereKey($id)->first();
    }

    /**
     * Keeps the part [$index]. The same part twice is the same part.
     *
     * @param  resource  $body
     */
    public function part(ClientAgreementFile $file, int $index, string $sha256, $body): void
    {
        if ($file->path !== null) {
            return; // it is whole already
        }
        try {
            $bytes = $index >= 0 && $index < $file->total_chunks ? RequestLinks::part($body, $index, $file->size_bytes, $file->chunk_size_bytes, $sha256) : throw new NotClear('file_again');
        } catch (ApiError) {
            throw new NotClear('file_again');
        }
        if ($index === 0 && RequestLinks::sniffDocument(substr($bytes, 0, RequestLinks::SNIFF_BYTES), $file->name) === null) {
            $this->erase($file);
            throw new NotClear('file_kind');
        }
        $this->store->putPart($file->partsFolder().'/'.$index.'.part', $bytes);
        $file->touch();
    }

    /**
     * Puts the parts together, looks at the whole file, and keeps it encrypted.
     *
     * @return list<int> the parts that are still missing; none: the file is there
     */
    public function finish(ClientAgreementFile $file): array
    {
        return Cache::lock('page-file:'.$file->id, self::FINISH_SECONDS)->get(fn (): array => $this->put($file->refresh())) ?: ($file->refresh()->path !== null ? [] : throw new NotClear('file_again'));
    }

    /**
     * The files with these ids that the person of [$link] may send, in this order: whole ones of their own.
     *
     * @param  list<string>  $ids
     * @return Collection<int, ClientAgreementFile>
     */
    public function ready(ClientAgreementLink $link, array $ids): Collection
    {
        $rows = $ids === [] ? collect() : $this->of($link)->whereKey($ids)->whereNotNull('path')->get()->keyBy('id');

        return collect($ids)->map(static fn (string $id): ?ClientAgreementFile => $rows->get($id))->filter()->values();
    }

    /** @return Collection<int, ClientAgreementFile> what was sent with [$press] */
    public function sentWith(ClientAgreementLink $link, string $press): Collection
    {
        return $press === '' ? collect() : $this->of($link)->where('press', $press)->whereNotNull('path')->orderBy('id')->get();
    }

    /**
     * Sends the files [$ids] along with [$press]: inside the press, so that either both are saved or nothing is.
     *
     * @param  list<string>  $ids
     */
    public function send(ClientAgreementLink $link, array $ids, string $press): void
    {
        if ($ids === []) {
            return;
        }
        if (count($ids) > self::MOST) {
            throw new NotClear('file_many');
        }
        $files = $this->of($link)->whereKey($ids)->whereNotNull('path')->orderBy('id')->lockForUpdate()->get();
        if ($files->count() !== count($ids)) {
            throw new NotClear('file_gone');
        }
        foreach ($files as $file) {
            $file->update(['press' => $press, 'sent_at' => $file->sent_at ?? now()]);
        }
    }

    /** Erases a file that was not sent. One that was sent stays, as the words of an answer stay. */
    public function erase(ClientAgreementFile $file): bool
    {
        $gone = DB::transaction(function () use ($file): bool {
            $now = ClientAgreementFile::acrossPeople()->whereKey($file->id)->whereNull('press')->lockForUpdate()->first();

            return $now?->delete() === true;
        }, attempts: 3);
        if ($gone) {
            $this->eraseBytes([$file]);
        }

        return $gone;
    }

    /**
     * What the store keeps of files whose rows are gone.
     *
     * @param  list<ClientAgreementFile>  $files
     */
    public function eraseBytes(array $files): void
    {
        foreach ($files as $file) {
            $this->store->erase($file->path);
            $this->store->eraseFolder($file->partsFolder());
        }
    }

    /** Erases what was picked and never sent, and what a request that died left behind. */
    public function sweep(): int
    {
        $before = now()->subHours(self::UNSENT_HOURS);
        $removed = 0;
        foreach (ClientAgreementFile::acrossPeople()->whereNull('press')->where('updated_at', '<', $before)->orderBy('updated_at')->limit(self::SWEPT_AT_ONCE)->get() as $file) {
            $removed += $this->erase($file) ? 1 : 0;
        }
        $disk = $this->store->disk();
        foreach ($disk->directoryExists(self::PARTS) ? $disk->directories(self::PARTS) : [] as $folder) {
            $isComing = ClientAgreementFile::acrossPeople()->whereKey(basename($folder))->whereNull('path')->exists();
            $removed += ! $isComing && $this->store->newestChange($folder) < $before->getTimestamp() && $this->store->eraseFolder($folder) ? 1 : 0;
        }
        foreach ($disk->directoryExists(self::FOLDER) ? $disk->allFiles(self::FOLDER) : [] as $path) {
            if ($disk->lastModified($path) < $before->getTimestamp() && ! ClientAgreementFile::acrossPeople()->where('path', $path)->exists()) {
                $this->store->erase($path);
                $removed++;
            }
        }

        return $removed;
    }

    /** @return list<int> */
    private function put(ClientAgreementFile $file): array
    {
        if ($file->path !== null) {
            return [];
        }
        $there = array_flip($this->store->disk()->directoryExists($file->partsFolder()) ? $this->store->namesIn($file->partsFolder()) : []);
        $missing = array_values(array_filter(range(0, $file->total_chunks - 1), static fn (int $index): bool => ! isset($there[$index.'.part'])));
        if ($missing !== []) {
            return $missing;
        }
        $plain = RecordingFiles::tempPath('page-file');
        $path = self::pathOf($file);
        try {
            if (! RequestLinks::together($file->partsFolder(), $file->total_chunks, $file->size_bytes, $file->sha256, $plain)) {
                $this->erase($file);
                throw new NotClear('file_again');
            }
            try {
                $mime = RequestLinks::checkedDocument($plain, $file->name);
            } catch (ApiError $e) {
                $this->erase($file);
                throw new NotClear($e->apiCode() === 'too_large' ? 'file_big' : 'file_kind');
            }
            $this->store->encryptInto($plain, $path, $file->id);
            // Taken out or swept in the same moment: then nothing of it stays.
            $isKept = DB::transaction(fn (): bool => ClientAgreementFile::acrossPeople()->whereKey($file->id)->whereNull('path')->lockForUpdate()->first()
                ?->update(['path' => $path, 'mime' => $mime, 'name' => self::named($file->name, $mime)]) === true, attempts: 3);
        } catch (NotClear $notClear) {
            throw $notClear;
        } catch (Throwable $e) {
            $this->store->erase($path);
            throw $e;
        } finally {
            @unlink($plain);
        }
        if (! $isKept) {
            $this->store->erase($path);
            throw new NotClear('file_again');
        }
        $this->store->eraseFolder($file->partsFolder());

        return [];
    }

    /** [$name] with the ending of what the file really is, so nobody gets a program that calls itself a text, or a text that calls itself a PDF. */
    private static function named(string $name, string $mime): string
    {
        $ending = self::endingOf($name);
        if ((RequestLinks::DOCUMENTS[$ending] ?? null) === $mime) {
            return $name;
        }

        return rtrim($ending === '' ? $name : mb_substr($name, 0, -mb_strlen($ending)), '.').'.'.array_search($mime, RequestLinks::DOCUMENTS, true);
    }

    private static function endingOf(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    private static function pathOf(ClientAgreementFile $file): string
    {
        return 'page-files/'.$file->link_id.'/'.$file->id.'.elr';
    }

    /** @return Builder<ClientAgreementFile> those of the person of [$link] on its page, also through a link they had before */
    private function of(ClientAgreementLink $link): Builder
    {
        return ClientAgreementFile::acrossPeople()->whereIn('link_id', ClientAgreementLink::acrossPeople()
            ->where(['client_id' => $link->client_id, 'agreement_id' => $link->agreement_id, 'person' => $link->person])->select('id'));
    }
}

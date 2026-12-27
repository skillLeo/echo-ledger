<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use App\Jobs\MakeAgreedPaperJob;
use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementPaper;
use App\Models\ClientAgreementSignedPaper;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\ProjectFacts;
use App\Services\SettingsRepository;
use Generator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The PDF of a page after a call that everybody said yes to (docs/MADAD_API.md, AG-10): made once for each version and kept with
 * its SHA-256, so the file is the same every time, and a file that somebody brings can be compared with it.
 *
 * A job makes it right after the last yes. Reading it never makes it. An agreement that both signed has its own table: one that was
 * signed before the PDF had signatures in it keeps its first file there, and gets the one with them when somebody asks for it.
 */
final class AgreedPapers
{
    /** Who asks names the project and its person too: an id alone opens nothing. */
    public function find(string $pageId, int $version, string $projectId, int $userId, Kind $kind): ?ClientAgreementPaper
    {
        return self::model($kind)::acrossPeople()->where(['agreement_id' => $pageId, 'version' => $version, 'client_id' => $projectId, 'user_id' => $userId])->first();
    }

    /**
     * The PDFs of one project for the export of its person's account, one at a time; null for one that cannot be opened.
     *
     * @return Generator<string, string|null>
     */
    public static function ofProject(string $projectId, int $userId): Generator
    {
        foreach (['agreed-page' => Kind::Confirm, 'signed-agreement' => Kind::Agreement] as $name => $kind) {
            $papers = self::model($kind)::acrossPeople()->where(['client_id' => $projectId, 'user_id' => $userId]);
            foreach ((clone $papers)->orderBy('created_at')->orderBy('id')->pluck('id') as $id) {
                $paper = (clone $papers)->find($id);
                if ($paper !== null) {
                    yield "{$name}-v{$paper->version}-".strtolower(substr($paper->id, -6)).'.pdf' => rescue(static fn (): string => $paper->file, null, false);
                }
            }
        }
    }

    /** The paper of the page as it is agreed now, made when there is none yet. Null when it is not agreed, or gone. */
    public function make(string $pageId, string $projectId, int $workspaceId, int $userId): ?ClientAgreementPaper
    {
        $page = ProjectFacts::of($projectId, $workspaceId, $userId)->page($pageId);
        if ($page === null || ! PaperText::isAgreed($page)) {
            return null;
        }
        $find = fn (): ?ClientAgreementPaper => $this->find($pageId, $page->version(), $projectId, $userId, $page->kind);
        if (($paper = $find()) !== null) {
            return $paper;
        }
        $mark = self::mark($pageId, $page->version());
        $file = PaperPdf::make(PaperText::of($page, self::zone($userId)), $mark);
        try {
            return self::model($page->kind)::query()->create(['workspace_id' => $workspaceId, 'user_id' => $userId, 'client_id' => $projectId, 'agreement_id' => $pageId, 'version' => $page->version(),
                'sha256' => hash('sha256', $file), 'mark_hash' => hash('sha256', $mark), 'file' => $file]);
        } catch (UniqueConstraintViolationException) {
            return $find(); // Somebody else made it in the same second: that one is the file.
        }
    }

    /** Somebody answered through [$link]: when it was the last yes that was missing, the PDF is made now. */
    public static function answered(ClientAgreementLink $link): void
    {
        if ($link->person !== null && $link->wasChanged('last_answer_at')) {
            // After the answer is saved, and an answer never fails because of its PDF: that can be asked for again.
            DB::afterCommit(static fn () => rescue(static fn () => self::ask($link)));
        }
    }

    public static function ask(ClientAgreementLink $link): void
    {
        MakeAgreedPaperJob::dispatch($link->agreement_id, $link->client_id, (int) $link->workspace_id, (int) $link->user_id);
    }

    /**
     * What a file is, by its SHA-256 and the mark that was found in it: "original", "changed" for one that began here and is
     * another one now, or "unknown". Nothing of a page is told but the number of its version.
     *
     * @return array{is: 'original'|'changed'|'unknown', version: int|null}
     */
    public function check(string $sha256, ?string $mark): array
    {
        $isOurs = false;
        foreach (Kind::cases() as $kind) {
            $paper = self::model($kind)::acrossPeople()->where('sha256', $sha256)->first(['version']);
            if ($paper !== null) {
                return ['is' => 'original', 'version' => $paper->version];
            }
            $isOurs = $isOurs || $mark !== null && self::model($kind)::acrossPeople()->where('mark_hash', hash('sha256', $mark))->exists();
        }

        return ['is' => $isOurs ? 'changed' : 'unknown', 'version' => null];
    }

    /** @return class-string<ClientAgreementPaper> */
    private static function model(Kind $kind): string
    {
        return $kind === Kind::Agreement ? ClientAgreementSignedPaper::class : ClientAgreementPaper::class;
    }

    /** The mark in the bytes of a file; null when there is none. */
    public static function markIn(string $bytes): ?string
    {
        return preg_match('/'.PaperPdf::MARK.'/', $bytes, $found) === 1 ? strtolower($found[1]) : null;
    }

    /** The clock of the page's owner, for a page that names no city. */
    public static function zone(int $userId): string
    {
        return app(SettingsRepository::class)->timezoneFor(User::query()->find($userId));
    }

    /** Always the same for one version of a page, so a file that is made again is the same file. It says nothing about it. */
    private static function mark(string $pageId, int $version): string
    {
        return substr(hash_hmac('sha256', "agreed-paper|{$pageId}|{$version}", (string) config('app.key')), 0, 32);
    }
}

<?php

declare(strict_types=1);

use App\Jobs\MakeAgreedPaperJob;
use App\Models\ClientAgreementPaper;
use App\Models\ClientAgreementSignedPaper;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Papers\PaperWord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Support/sign_world.php';
require_once __DIR__.'/Support/page_pdf.php';

/*
| The PDF of an agreement that both signed (docs/MADAD_API.md, AG-11; picture 67): both signatures under the text, and a proof of who,
| when, which version, how each of them was known, from which internet address, and the fingerprint. Everything is signed through the
| real addresses. Invented people only.
*/

beforeEach(fn () => signOpen());

/** Both signed: Khalid with a drawing, James with what stands in [$with]. */
function signedByBoth(array $with = [], array $server = ['REMOTE_ADDR' => '203.0.113.7']): array
{
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    // Another drawing than that of Khalid: the same one twice would stand in the file once.
    signOther($token, signPress($token, signCode($token), ['drawn' => '[[[60,210],[120,80],[135,130],[120,200],[205,100],[210,190],[280,110],[300,180],[640,160]]]', ...$with]), $server)->assertStatus(303);

    return [...$w, 'agreement' => $id, 'token' => $token];
}

function signedPaper(array $w): PaperText
{
    return PaperText::of($w['door']->page($w['agreement']), 'Asia/Riyadh');
}

function keptPaper(array $w): ?ClientAgreementPaper
{
    return app(AgreedPapers::class)->make($w['agreement'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
}

/** How many lines are drawn on a sheet with the colour of ink of a signature. */
function inkIn(string $pdf): int
{
    preg_match_all('~stream\r?\n(.*?)\r?\nendstream~s', $pdf, $streams);

    return array_sum(array_map(static fn (string $stream): int => preg_match_all('/0\.169 0\.298 0\.549 (?:RG|SCN)/', (string) @gzuncompress($stream)), $streams[1]));
}

it('has both signatures and the whole proof together on one sheet', function () {
    $w = signedByBoth();
    $page = $w['door']->page($w['agreement']);
    $file = keptPaper($w)->file;
    $reads = pdfReads($file);

    expect($reads)->toContain('Signed agreement · Version 1')
        ->toContain('Between: Khalid Al Amri, Al Amri Studio, Riyadh; James Carter, Harbor Foods, London')
        // When each of them signed, on their own clock, under their name.
        ->toContain('5 January 2027, 12:00 PM in Riyadh')->toContain('5 January 2027, 9:00 AM in London')
        ->toContain('Made from Confirmed summary, version 1')
        ->toContain('Khalid Al Amri Signed while signed in to the account of this page · internet address 127.0.0.1')
        ->toContain('James Carter Signed with a code sent to j•••@h•••.example · internet address 203.0.113.7')
        ->toContain('Any later change to this file can be seen')
        ->toContain('Made with Madad from the confirmed summary, version 1.')
        ->not->toContain('james@harbor.example')
        ->and(str_replace(' ', '', $reads))->toContain('Fingerprintofthetext'.$page->fingerprint())
        ->and(strpos($reads, 'Between: '))->toBeLessThan(strpos($reads, '5,000 SAR'))
        ->and(substr_count($reads, 'Between: '))->toBe(1)
        // Under each other on the last sheet: the names, the proof and how to check the file.
        ->and(strrpos($reads, 'Page 2 of 2'))->not->toBeFalse()->and(strpos($reads, '9:00 AM in London', strpos($reads, 'Page 1 of 2')))->not->toBeFalse()
        ->and(inkIn($file))->toBe(2);
});

it('writes a typed signature with its letters, also in Arabic', function (string $letters) {
    $w = signedByBoth(['way' => 'type', 'letters' => $letters, 'drawn' => '']);

    expect(signedPaper($w)->hands[1]['hand']->letters)->toBe($letters)->and(pdfReads(PaperPdf::make(signedPaper($w))))->toContain('Signed agreement')
        ->and(inkIn(PaperPdf::make(signedPaper($w))))->toBe(1);
})->with(['James Carter', 'جيمس كارتر']);

it('says how somebody was known and from where only in the PDF, never in the Word file', function () {
    $w = signedByBoth();
    $zip = new ZipArchive;
    $path = Storage::fake('local')->path('page.docx');
    file_put_contents($path, PaperWord::make(signedPaper($w)));
    $zip->open($path);
    $word = strip_tags((string) $zip->getFromName('word/document.xml'));

    expect($word)->toContain('Between: Khalid Al Amri')->toContain('Both sign on the page, not in this file.')
        ->not->toContain('203.0.113.7')->not->toContain('internet address')->not->toContain('j•••@')->not->toContain($w['door']->page($w['agreement'])->fingerprint());
});

it('is the same file every time, for both of them, and the page that checks files knows it', function () {
    $w = signedByBoth();
    $paper = keptPaper($w);
    expect($paper)->toBeInstanceOf(ClientAgreementSignedPaper::class)->and(keptPaper($w)->id)->toBe($paper->id)
        ->and(PaperPdf::make(signedPaper($w), AgreedPapers::markIn($paper->file)))->toBe($paper->file);

    auth()->forgetGuards();
    $theirs = pageGet($w['token'], '/pdf')->assertOk();
    $own = $this->actingAs($w['user'])->get("/madad/pages/{$w['agreement']}/file/pdf")->assertOk();
    expect($theirs->getContent())->toBe($paper->file)->and($own->getContent())->toBe($paper->file)
        ->and($own->headers->get('Content-Disposition'))->toContain('"signed-agreement-v1-');

    $papers = app(AgreedPapers::class);
    expect($papers->check($paper->sha256, null))->toBe(['is' => 'original', 'version' => 1])
        ->and($papers->check(str_repeat('0', 64), AgreedPapers::markIn($paper->file)))->toBe(['is' => 'changed', 'version' => null])
        ->and($papers->check(str_repeat('0', 64), str_repeat('0', 32)))->toBe(['is' => 'unknown', 'version' => null]);
});

it('leads the other person to the PDF from their own page, in every language', function (string $language) {
    $w = signedByBoth();
    auth()->forgetGuards();

    foreach (['?step=done&lang='.$language, '?lang='.$language] as $query) {
        $links = pageDocument(pageGet($w['token'], $query)->assertOk())->querySelectorAll('a[href*="/'.$w['token'].'/pdf"]');
        expect($links->length)->toBe(1, $query)->and($links->item(0)->hasAttribute('download'))->toBeFalse(); // it can be a page that says "in a moment"
        expect(inkIn(pageGet($w['token'], '/pdf?lang='.$language)->assertOk()->getContent()))->toBe(2);
    }
})->with(['en', 'ar', 'ur']);

it('makes the file with the signatures when somebody opens one that has an older file, and leaves that one as it is', function (string $who) {
    $w = signedByBoth();
    DB::table('client_agreement_signed_papers')->delete();
    $old = ClientAgreementPaper::query()->create(['workspace_id' => $w['client']->workspace_id, 'user_id' => $w['user']->id, 'client_id' => $w['client']->id, 'agreement_id' => $w['agreement'],
        'version' => 1, 'sha256' => hash('sha256', '%PDF- old'), 'mark_hash' => hash('sha256', str_repeat('a', 32)), 'file' => '%PDF- old']);
    $before = DB::table('client_agreement_papers')->get()->all();

    if ($who === 'owner') {
        $file = $this->actingAs($w['user'])->get("/madad/pages/{$w['agreement']}/file/pdf")->assertOk()->getContent();
    } else {
        auth()->forgetGuards();
        pageGet($w['token'], '/pdf')->assertOk()->assertSee('Your PDF comes in a moment');
        $this->post("/m/a/{$w['token']}/pdf")->assertOk();
        $file = pageGet($w['token'], '/pdf')->assertOk()->getContent();
    }

    expect($file)->toStartWith('%PDF-')->not->toBe('%PDF- old')->and(inkIn($file))->toBe(2)
        ->and(DB::table('client_agreement_papers')->get()->all())->toEqual($before)
        ->and(app(AgreedPapers::class)->check($old->sha256, null)['is'])->toBe('original')
        ->and(app(AgreedPapers::class)->check(hash('sha256', $file), null)['is'])->toBe('original');
})->with(['owner', 'reader']);

it('keeps one file when two ask in the same second, and puts it into the export', function () {
    $w = signedByBoth();
    keptPaper($w);
    keptPaper($w);
    expect(ClientAgreementSignedPaper::acrossPeople()->count())->toBe(1);

    $names = array_keys(iterator_to_array(AgreedPapers::ofProject($w['client']->id, (int) $w['user']->id)));
    expect($names)->toContain('signed-agreement-v1-'.strtolower(substr(ClientAgreementSignedPaper::acrossPeople()->sole()->id, -6)).'.pdf');
});

it('is made right after the last signature, and not after the first', function () {
    Queue::fake([MakeAgreedPaperJob::class]);
    $w = signWorld();
    Queue::fake([MakeAgreedPaperJob::class]);
    ['agreement' => $id, 'token' => $token] = signSent($w);
    Queue::assertNotPushed(MakeAgreedPaperJob::class, fn (MakeAgreedPaperJob $job): bool => $job->pageId === $id);
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    Queue::assertPushed(MakeAgreedPaperJob::class, fn (MakeAgreedPaperJob $job): bool => $job->pageId === $id);
});

it('has no signature in the file of one that is not signed by both, and is never changed or taken out', function () {
    $w = signWorld();
    ['agreement' => $id] = signSent($w);
    $paper = PaperText::of($w['door']->page($id), 'Asia/Riyadh');
    expect($paper->hands)->toBe([])->and($paper->proofInPdf)->toBe($paper->proof)->and(inkIn(PaperPdf::make($paper)))->toBe(0)
        ->and(app(AgreedPapers::class)->find($id, 1, $w['client']->id, (int) $w['user']->id, Kind::Agreement))->toBeNull();

    $signed = keptPaper(signedByBoth());
    expect(fn () => $signed->update(['version' => 2]))->toThrow(LogicException::class)->and(fn () => $signed->delete())->toThrow(LogicException::class);
});

it('keeps the proof together on a sheet of its own when the text is long', function () {
    $w = signWorld();
    ['agreement' => $id, 'token' => $token] = signSent($w);
    signNewVersion($w, $id, function (array $body): array {
        foreach (range(1, 34) as $n) {
            $body['points'][] = ['id' => "more{$n}", 'group' => 'tasks', 'who' => 'james', 'text' => ['en' => "Sends part {$n} of the pictures for the pages about fish, bread and fruit", 'ar' => "إرسال الجزء {$n} من الصور لصفحات السمك والخبز والفواكه"]];
        }

        return $body;
    });
    signOther($token, signPress($token, signCode($token)))->assertStatus(303);
    $file = PaperPdf::make(PaperText::of($w['door']->page($id), 'Asia/Riyadh'));
    $sheets = preg_match_all('~/Type /Page\b~', $file);
    $reads = pdfReads($file);
    $last = strrpos($reads, 'Page '.($sheets - 1)." of {$sheets}");

    expect($sheets)->toBeGreaterThan(1)->and($last)->not->toBeFalse()
        ->and(strpos($reads, '9:00 AM in London', $last))->not->toBeFalse()
        ->and(strpos($reads, 'Fingerprint of the text'))->toBeGreaterThan($last);
});

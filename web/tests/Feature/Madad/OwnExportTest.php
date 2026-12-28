<?php

declare(strict_types=1);

use App\Models\AccountExport;
use App\Models\AssistSuggestion;
use App\Models\AssistUsage;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientAgreementFile;
use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementSigning;
use App\Models\ClientAgreementVoice;
use App\Models\ClientBrief;
use App\Models\ClientPageDraft;
use App\Models\ClientSentences;
use App\Models\ClientTopic;
use App\Models\User;
use App\Services\Accounts\AccountExporter;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Signing\AgreementMaker;
use App\Services\Madad\Signing\Handwriting;
use App\Services\Madad\Signing\Signatures;
use App\Services\Madad\Signing\Wishes;
use App\Services\Madad\SpeakTo;
use App\Services\Storage\RecordingFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Deletions\Support\DeletionWorld;

require_once dirname(__DIR__).'/Facts/Support/fact_world.php';
require_once __DIR__.'/Support/page_world.php';

/*
| "Export my data" holds what is known about the people of an account: facts, own rules, agreements and what the clients
| answered. The last test looks at every table with a person's or a client's data: it is in the export, or it says why not.
*/

beforeEach(function (): void {
    Storage::fake('recordings');
    Mail::fake();
});

/** @return array<string, string> every file of [$user]'s export, by its name */
function ownExport(User $user): array
{
    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    expect($export->fresh()->status)->toBe('ready');
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    app(RecordingFiles::class)->decryptToFile((string) $export->fresh()->path, $path, $export->id);
    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    @unlink($path);

    return $files;
}

/** @return array<string, mixed> what the export's list says about [$project] */
function ownExportEntry(array $files, Client $project): array
{
    return collect(json_decode($files['manifest.json'], true)['projects'])->firstWhere('id', $project->id);
}

it('has the facts, the own rules, the agreements and the answers of every project in every workspace, and nobody else\'s', function (): void {
    $worlds = factsTwoOfEverything();
    $files = ownExport($worlds['A1X']['user']);
    $all = implode("\n", $files);

    foreach (['A1X', 'A1Y', 'A2X', 'A2Y'] as $name) {
        $entry = ownExportEntry($files, $worlds[$name]['client']);
        $made = array_map(fn (string $file): string => $entry['folder'].'/'.$file, ['facts.json', 'rules.json', 'agreements.json']);
        [$facts, $rules, $agreements] = array_map(fn (string $file): array => json_decode($files[$file], true), $made);

        expect(array_values(array_intersect($entry['files'], $made)))->toBe($made)->and($entry)->not->toHaveKey('could_not_be_opened')
            ->and(array_column($facts['topics'], 'id'))->toEqualCanonicalizing($worlds[$name]['topics'])
            ->and(array_column($facts['facts'], 'id'))->toEqualCanonicalizing($worlds[$name]['facts'])
            ->and(array_column($rules, 'id'))->toBe($worlds[$name]['rules'])
            ->and(array_column($agreements['agreements'], 'id'))->toBe($worlds[$name]['agreements']);
    }
    expect($all)->toContain('MARKFACTA1X', 'MARKRULEA2Y', 'MARKDEALA2X', 'MARKTOPICA1Y')
        ->not->toMatch('/MARK[A-Z]+B[12][XY]/');
});

it('has nothing that somebody else keeps about the same project', function (): void {
    $w = factsWorld();
    factsFill($w, 'OTHER');
    app(AgreementLinks::class)->make(factsAgreement($w, ['status' => 'sent', 'sent_at' => now()])->id, $w['client']->id, (int) $w['client']->workspace_id, $w['user']->id);
    $other = User::factory()->create();
    foreach (['client_topics', 'client_facts', 'client_rules', 'client_agreements', 'client_agreement_links', 'client_sentences'] as $table) {
        expect(DB::table($table)->where('client_id', $w['client']->id)->update(['user_id' => $other->id]))->toBeGreaterThan(0, $table);
    }
    $own = factsDocumentFact($w, ['quote' => 'MARKOWN on paper']);

    $files = ownExport($w['user']);
    $folder = ownExportEntry($files, $w['client'])['folder'];
    $facts = json_decode($files[$folder.'/facts.json'], true);

    expect([$facts['topics'], array_column($facts['facts'], 'id')])->toBe([[], [$own->id]])
        ->and($files)->not->toHaveKey($folder.'/rules.json')->not->toHaveKey($folder.'/agreements.json')
        ->and(implode("\n", $files))->toContain('MARKOWN')->not->toMatch('/MARK[A-Z]+OTHER/');
});

it('shows each of them as the person knows it: the words, the value, where it is from and what came of it', function (): void {
    $w = factsWorld();
    $all = factsTopic($w, 'everything', 'scope', 'All of it');
    $site = factsTopic($w);
    $all->cover($site);
    $deal = factsFact($w, ['topic_id' => $site->id, 'verdict' => 'right', 'value' => ['kind' => 'amount', 'value' => 5000.0, 'unit' => 'SAR']]);
    factsRule($w, ['topic_id' => $site->id]);
    $agreement = factsAgreement($w, ['status' => 'sent', 'sent_at' => now(), 'points' => [['topic' => $site->id]], 'lines' => ['yes' => ['quote' => 'Yes, agreed']]]);
    $link = app(AgreementLinks::class)->make($agreement->id, $w['client']->id, (int) $w['client']->workspace_id, $w['user']->id)['link'];
    DB::table('client_agreement_answers')->insert(['id' => (string) Str::ulid(), 'link_id' => $link->id, 'agreement_id' => $agreement->id, 'version' => 1, 'fingerprint' => $agreement->text_hash,
        'answer' => 'different', 'line' => 0, 'words' => encrypt('Not 5,000', false), 'code_hash' => hash('sha256', 'the code'), 'created_at' => now()]);

    $files = ownExport($w['user']);
    $folder = ownExportEntry($files, $w['client'])['folder'];
    $facts = json_decode($files[$folder.'/facts.json'], true);
    $agreed = json_decode($files[$folder.'/agreements.json'], true);

    expect(array_column($facts['topics'], 'holds', 'id'))->toBe([$all->id => [$site->id], $site->id => []])
        ->and($facts['facts'][0])->toMatchArray(['id' => $deal->id, 'topic_id' => $site->id, 'quote' => 'five thousand riyals', 'status' => 'agreed', 'your_answer' => 'right',
            'said_by' => 'me', 'recording_id' => $w['session']->id, 'start_ms' => 0])
        ->and($facts['facts'][0]['yes']['quote'])->toBe('Yes, agreed')
        ->and($files[$folder.'/facts.json'])->toContain('"value": 5000')
        ->and(json_decode($files[$folder.'/rules.json'], true)[0])->toMatchArray(['op' => 'at_least', 'text' => 'Never below 4,321 riyals', 'private' => true])
        ->and($agreed['agreements'][0])->toMatchArray(['version' => 1, 'status' => 'sent', 'text' => factsShown(), 'recording_id' => $w['session']->id])
        ->and($agreed['agreements'][0]['lines']['yes']['quote'])->toBe('Yes, agreed')
        ->and($agreed['links'][0]['answers'][0])->toMatchArray(['answer' => 'different', 'line' => 0, 'words' => 'Not 5,000', 'version' => 1]);
    // Nothing that opens a link, and no fingerprint.
    $stored = ClientAgreementLink::acrossPeople()->sole();
    expect(implode("\n", $files))->not->toContain($stored->token_hash)->not->toContain(hash('sha256', 'the code'))->not->toContain($agreement->text_hash);
});

it('leaves the facts of a call in Trash with that call, and an agreement stands on its own', function (): void {
    $w = factsWorld();
    factsFact($w, ['quote' => 'MARKTRASH five thousand']);
    factsDocumentFact($w);
    factsAgreement($w);
    CaptureSession::query()->withoutGlobalScopes()->findOrFail($w['session']->id)->delete();
    $files = ownExport($w['user']);
    $folder = ownExportEntry($files, $w['client'])['folder'];

    expect(array_column(json_decode($files[$folder.'/facts.json'], true)['facts'], 'source'))->toBe(['document'])
        ->and(implode("\n", $files))->not->toContain('MARKTRASH')
        ->and(json_decode($files[$folder.'/agreements.json'], true)['agreements'])->toHaveCount(1);
});

it('adds nothing for a project where nothing is known', function (): void {
    $w = factsWorld();
    $entry = ownExportEntry(ownExport($w['user']), $w['client']);

    expect($entry['files'])->toBe([$entry['folder'].'/files/Quotation.pdf.txt'])->and($entry)->not->toHaveKey('could_not_be_opened');
});

it('leaves out only the row that cannot be opened, and says so in its list', function (): void {
    $w = factsWorld();
    $broken = factsFact($w);
    $whole = factsDocumentFact($w);
    factsRule($w);
    DB::table('client_facts')->where('id', $broken->id)->update(['quote' => 'not a sealed text']);
    $files = ownExport($w['user']);
    $entry = ownExportEntry($files, $w['client']);

    expect(array_column(json_decode($files[$entry['folder'].'/facts.json'], true)['facts'], 'id'))->toBe([$whole->id])
        ->and($entry['could_not_be_opened'])->toBe([$entry['folder'].'/facts.json'])
        ->and($files)->toHaveKey($entry['folder'].'/rules.json');
});

/** Table → the file of the export that has it (a pattern), and words of the invented account that must stand there. */
const OWN_EXPORT_HAS = [
    'users' => ['manifest.json', 'Nadia'],
    'capture_sessions' => ['manifest.json', "Nadia's call"],
    'session_markers' => ['recordings/*/transcript.json', 'Here'],
    'recordings' => ['recordings/*/audio-primary.ogg', 'Nadia audio'],
    'transcripts' => ['recordings/*/transcript.txt', 'Nadia said this'],
    'clients' => ['manifest.json', "Nadia's project"],
    'client_files' => ['projects/*/files/notes.pdf', 'Words of notes.pdf'],
    'request_submissions' => ['projects/*/files/Message from Ahmed.txt', 'Words of Message from Ahmed.txt'],
    'request_uploads' => ['projects/*/files/order.pdf', 'Words of order.pdf'],
    'client_memory_items' => ['projects/*/memory.json', 'Launch in May'],
    'client_briefs' => ['projects/*/brief.json', 'Pays on Fridays'],
    'client_places' => ['manifest.json', '"country": "AE"'],
    'client_sentences' => ['manifest.json', 'Shall we begin with the invoice?'],
    'client_page_drafts' => ['manifest.json', 'Photos of the shop'],
    'client_topics' => ['projects/*/facts.json', 'ویب سائٹ'],
    'client_topic_covers' => ['projects/*/facts.json', 'HOLDS'],
    'client_facts' => ['projects/*/facts.json', 'five thousand riyals'],
    'client_rules' => ['projects/*/rules.json', 'Never below 4,321 riyals'],
    'client_agreements' => ['projects/*/agreements.json', '50% before the work starts'],
    'client_agreement_links' => ['projects/*/agreements.json', '"last_sent_at"'],
    'client_agreement_answers' => ['projects/*/agreements.json', 'Not 5,000'],
    // Its name is longer than a name in the export can be: what is cut is never the ending, or a text would come out as a program.
    'client_agreement_files' => ['projects/*/files/Plan of the shop xxx*x.txt', 'The door is on the left side'],
    'client_agreement_events' => ['projects/*/agreements.json', '"what": "sent"'],
    // That they spoke, and never the words: those are theirs until they send them.
    'client_agreement_voices' => ['projects/*/agreements.json', '"said_at"'],
    'client_agreement_papers' => ['projects/*/agreed/agreed-page-v1-*.pdf', '%PDF-'],
    'client_agreement_signed_papers' => ['projects/*/agreed/signed-agreement-v1-*.pdf', '%PDF-'],
    'client_agreement_signings' => ['projects/*/agreements.json', 'Harbor Foods Ltd'],
    'client_agreement_signatures' => ['projects/*/agreements.json', '"known_by": "signed in"'],
    'assist_preps' => ['live-assist/preps.json', 'Interview'],
    'assist_prep_documents' => ['live-assist/preps.json', 'notes.pdf'],
    'assist_prep_items' => ['live-assist/get-ready.json', 'The job'],
    'assist_library_files' => ['live-assist/get-ready.json', 'My CV'],
    'assist_sessions' => ['live-assist/sessions/*/session.json', 'They agreed'],
    'assist_turns' => ['live-assist/sessions/*/session.json', 'Can you start in May?'],
    'assist_suggestions' => ['live-assist/sessions/*/session.json', 'Say yes to May'],
    'assist_usage' => ['live-assist/sessions/*/session.json', '"input_tokens": 1234'],
    'label_lists' => ['library.json', 'Clients'],
    'saved_views' => ['library.json', 'Long calls'],
    'call_rules' => ['call-rules.json', '+923009990001'],
    'app_feedback' => ['feedback.json', 'It stops'],
    'ai_feedback' => ['answer-feedback.json', '"surface": "ask"'],
];

/** In the export too; the test that shows it. */
const OWN_EXPORT_SHOWN_IN = [
    'transcript_line_records' => 'Madad/CallLinesTest.php',
    'engine_runs' => 'Madad/EngineRunsTest.php',
    'screens' => 'Accounts/AccountExportTest.php',
    'call_notes' => 'Accounts/AccountExportTest.php',
];

/** Why a table with a person's or a client's data is not in the export. */
const OWN_EXPORT_NOT = [
    // What opens an account: keys and marks of a sign-in, nothing the person wrote.
    'signing in' => ['devices', 'device_pairing_codes', 'device_sign_in_codes', 'email_codes', 'password_reset_tokens', 'sessions', 'known_browsers', 'passkeys',
        'personal_access_tokens', 'client_agreement_codes', 'connected_apps', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_clients', 'oauth_refresh_tokens'],
    // Counts and orders, on the person's own pages about the plan.
    'plans, minutes and money' => ['usage_ledger', 'stt_grants', 'assist_uncharged', 'assist_prep_voice_counts', 'practice_speech_grants', 'madad_calls', 'madad_pages_made', 'trial_claims', 'upgrade_requests',
        'upgrade_request_proofs', 'freemius_licenses', 'promo_codes', 'promo_code_uses', 'user_addons', 'storage_addons', 'storage_bonuses'],
    // That something was asked, read, opened or missed, without what was said in it.
    'marks of the work' => ['account_exports', 'ai_exports', 'client_fact_sources', 'retranscribe_jobs', 'webhook_events', 'session_opens', 'unsaved_calls', 'missed_recordings', 'call_declined_offers',
        'device_reports', 'share_check_results', 'notifications'],
    // The export has the thing itself: a list with its colour (library.json). The table from before the lists is kept for a rollback,
    // an Undo is gone after a while, and what a company still has to delete is no copy of anything.
    'told another way' => ['label_colors', 'label_list_undos', 'provider_deletions'],
    // Written by the staff, or the record of what happened in an account.
    'the staff\'s records' => ['admin_notes', 'audit_events'],
    // Who is in a team, and links to what the export has. A link itself opens a door, so it is never given.
    'teams and links' => ['workspace_user', 'workspace_invitations', 'workspace_invite_links', 'share_links', 'share_link_views', 'request_links', 'request_sends', 'sent_items'],
    // BW-196: they belong into it, and go up to OWN_EXPORT_HAS once that is in.
    'to be added' => ['client_contacts', 'client_keyterms', 'filing_rules', 'session_labels', 'transcript_revisions'],
];

it('holds what was pressed on a page after a call, by whom, and nothing that opens its link', function (): void {
    pageSwitch(true);
    madadOpen(base_path('routes/madad'));
    $w = pageWorld();
    $token = pageLink($w);
    pagePress($token, ['answer' => 'no', 'reason' => 'more time', 'words' => 'NEXTWEEK'])->assertOk();

    $files = ownExport($w['user']);
    $agreed = json_decode($files[ownExportEntry($files, $w['client'])['folder'].'/agreements.json'], true);
    expect($agreed['agreements'][0])->toMatchArray(['id' => $w['page'], 'page' => 'confirm', 'page_state' => 'no'])
        ->and(array_map(fn (array $press): array => [$press['first_version_id'], $press['version'], $press['what'], $press['who']], $agreed['presses']))->toBe([[$w['page'], 1, 'sent', 'khalid'], [$w['page'], 1, 'no', 'james']])
        ->and($agreed['presses'][1]['said'])->toMatchArray(['reason' => 'more time', 'words' => 'NEXTWEEK'])
        ->and($agreed['links'][0])->toMatchArray(['person' => 'james', 'phone_ends_in' => '4711'])
        ->and(implode("\n", $files))->not->toContain($token)->not->toContain(hash('sha256', $token));
});

it('holds every table with a person\'s or a client\'s data, or says why not', function (): void {
    $w = DeletionWorld::of('Nadia');
    $holder = factsTopic(['client' => $w->project], 'everything', 'scope', 'HOLDS');
    SpeakTo::say($w->project, 'Sara', 'her');
    SpeakTo::sayOurs($w->person, 'him');
    $holder->cover(ClientTopic::acrossPeople()->findOrFail($w->topic->id));
    ClientBrief::query()->forceCreate(['workspace_id' => $w->project->workspace_id, 'client_id' => $w->project->id, 'sections' => ['habits' => ['Pays on Fridays']], 'status' => 'ready']);
    ClientSentences::query()->forceCreate(['workspace_id' => $w->project->workspace_id, 'user_id' => $w->person->id, 'client_id' => $w->project->id, 'mark' => hash('sha256', 'one'), 'state' => 'written',
        'items' => [['n' => 0, 'en' => 'Shall we begin with the invoice?', 'ar' => 'x', 'ur' => 'x']]]);
    ClientPageDraft::query()->forceCreate(['workspace_id' => $w->project->workspace_id, 'user_id' => $w->person->id, 'client_id' => $w->project->id, 'capture_session_id' => $w->recording->id, 'state' => 'ready', 'languages' => 'en', 'wanted_at' => now(),
        'body' => ['lines' => [['id' => 'p1', 'group' => 'tasks', 'label' => ['en' => 'Photos of the shop']]], 'left_out' => []]]);
    $door = ProjectFacts::of($w->project->id, (int) $w->project->workspace_id, (int) $w->person->id);
    $pageId = $door->addPage(Book::table('agreed_page')['pages']['website'], 'khalid', ['james']);
    $door->press($pageId, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $door->press($pageId, fn (Page $page, int $at) => $page->yes('james', $page->fingerprint(), 'James Carter', 'p1', $at));
    app(AgreedPapers::class)->make($pageId, $w->project->id, (int) $w->project->workspace_id, (int) $w->person->id);
    // An agreement to sign that was made from that page.
    $maker = AgreementMaker::of($pageId, (int) $w->project->workspace_id, $w->person);
    $wishes = Wishes::of(['p' => ['khalid' => ['name' => 'Khalid Al Amri', 'city' => 'Riyadh'], 'james' => ['name' => 'James Carter', 'company' => 'Harbor Foods Ltd', 'city' => 'London']], 'mail' => 'james@harbor.example', 'std' => ['proof']], $maker->source, (string) $w->person->email, 'en');
    $signedId = $maker->sign($wishes, $maker->draft($wishes)->fingerprint(), Handwriting::typed('Khalid Al Amri'), str_repeat('a', 32), '203.0.113.7');
    // Both signed it, so its PDF is kept too.
    $door->press($signedId, fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $seal = Signatures::seal($signedId, $door->page($signedId), 'james', 'James Carter', Handwriting::typed('James Carter'), 'code', 'j•••@h•••.example', '203.0.113.7', str_repeat('b', 32));
    $door->press($signedId, fn (Page $page, int $at) => $page->sign('james', $page->fingerprint(), 'James Carter', Signatures::press($seal), $at, codeOk: true));
    Signatures::keep(ClientAgreementSigning::acrossPeople()->where('agreement_id', $signedId)->sole(), $seal);
    app(AgreedPapers::class)->make($signedId, $w->project->id, (int) $w->project->workspace_id, (int) $w->person->id);
    $w->prep->forceFill(['client_id' => $w->project->id])->save();
    $w->prep->documents()->attach($w->file->id);
    // A file that the other person added to their changes on that page.
    $sent = ClientAgreementLink::acrossPeople()->where('client_id', $w->project->id)->firstOrFail();
    $added = ClientAgreementFile::query()->create(['client_id' => $w->project->id, 'link_id' => $sent->id, 'name' => 'Plan of the shop '.str_repeat('x', 59).'.bat.txt', 'mime' => 'text/plain', 'size_bytes' => 28, 'sha256' => str_repeat('a', 64),
        'chunk_size_bytes' => 28, 'total_chunks' => 1, 'path' => 'page-files/one.elr', 'press' => str_repeat('b', 32), 'sent_at' => now()]);
    file_put_contents($plain = RecordingFiles::tempPath('own-export'), 'The door is on the left side');
    app(RecordingFiles::class)->encryptInto($plain, 'page-files/one.elr', $added->id);
    unlink($plain);
    // And something they said about it, of which they sent nothing yet.
    ClientAgreementVoice::query()->create(['client_id' => $w->project->id, 'link_id' => $sent->id, 'fingerprint' => str_repeat('c', 64), 'sha256' => str_repeat('d', 64), 'state' => ClientAgreementVoice::HEARD, 'heard' => ['first' => 'Between us, I would pay more']]);
    AssistSuggestion::query()->create(['assist_session_id' => $w->callAssistant->id, 'suggestion_id' => 'one', 'kind' => 'answer', 'mode' => 'fast', 'model' => 'a-model', 'text' => 'Say yes to May']);
    AssistUsage::query()->create(['assist_session_id' => $w->callAssistant->id, 'workspace_id' => $w->callAssistant->workspace_id, 'user_id' => $w->person->id, 'suggestion_id' => 'one',
        'kind' => 'suggestion', 'provider' => 'a-company', 'model' => 'a-model', 'mode' => 'fast', 'input_tokens' => 1234, 'cached_tokens' => 0, 'written_tokens' => 0, 'output_tokens' => 1, 'cost_usd' => 0.01, 'occurred_at' => now()]);
    Storage::disk('recordings')->delete([(string) $w->screen->image_path, (string) $w->screen->thumb_path]); // Not real pictures there.
    $files = ownExport($w->person);
    foreach (OWN_EXPORT_HAS as $table => [$name, $words]) {
        $found = array_filter($files, fn (string $text, string $file): bool => Str::is($name, $file) && str_contains($text, $words), ARRAY_FILTER_USE_BOTH);
        expect($found)->not->toBe([], "{$table}: “{$words}” is not in {$name}");
    }
    expect(array_find($files, static fn (string $text, string $file): bool => $file === 'manifest.json'))->toMatch('/"spoken_to_as": \{\s*"sara": "her"\s*\}/')->toContain('"spoken_to_as": "him"');
    // What the other person said is theirs until they send it: that they spoke is there, the words are not.
    expect(implode("\n", $files))->not->toContain('Between us, I would pay more');
    expect(implode("\n", $files))->not->toContain('203.0.113.7');
    foreach (OWN_EXPORT_SHOWN_IN as $test) {
        expect(File::get(dirname(__DIR__).'/'.$test))->toContain('AccountExporter');
    }

    // A person, a client or a call: by the name of a column, or by a tie to a table that has one.
    $names = '/(^|_)(user_id|client_id|capture_session_id|transcript_id|assist_session_id|assist_prep_id|device_id|access_token_id)$|^(owner_id|created_by|email|notifiable_id|tokenable_id)$/';
    $tables = collect(Schema::getTables())->pluck('name')->reject(fn (string $table): bool => str_starts_with($table, 'sqlite_'))->values();
    $personal = $tables->filter(fn (string $table): bool => $table === 'users' || preg_grep($names, Schema::getColumnListing($table)) !== [])->all();
    do {
        $before = count($personal);
        foreach ($tables->diff($personal) as $table) {
            $ties = array_diff(array_column(Schema::getForeignKeys($table), 'foreign_table'), ['users', 'workspaces']);
            if (array_intersect($ties, $personal) !== []) {
                $personal[] = $table;
            }
        }
    } while (count($personal) > $before);

    $known = [...array_keys(OWN_EXPORT_HAS), ...array_keys(OWN_EXPORT_SHOWN_IN), ...array_merge(...array_values(OWN_EXPORT_NOT))];
    expect(array_values(array_diff($personal, $known)))->toBe([], 'a new table: put it into the export (AccountExporter), or give the reason here')
        ->and(array_values(array_diff($known, $personal)))->toBe([], 'not a table with such data any more')
        ->and(array_values(array_diff_assoc($known, array_unique($known))))->toBe([]);
});

<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Models\Client;
use App\Models\ClientFile;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Documents\DocumentText;

/*
 * W-209: a project's page (and the Projects list's rows) were hard-coded English, so the new frame in Urdu showed them
 * in English. Their words now go through the translations: in Urdu every tab, heading, label and note is Urdu, and in
 * English (and in classic) nothing changes.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner, $this->pages] = webParityWorld();
});

function projectPage(object $test, bool $v2, string $language, string $page): string
{
    webParityDesign($v2);
    $prefs = is_array($test->owner->console_preferences) ? $test->owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->owner->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($test->owner->fresh(), 'web')->get($test->pages[$page])->assertOk()->getContent();
}

/** What the page says, without its markup. */
function projectWords(string $html): string
{
    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? ''))) ?? '';
}

/** Per page: the English words it shows in this world (text, or an attribute's value when it starts with an `=`). */
const PROJECT_ENGLISH = [
    'project-overview' => ['Overview', 'Files', 'Rules', 'Last call', 'New subfolder', 'Notes after every call, the memory and suggested fixes.',
        'AI this month:', 'this project', 'The brief, the memory and the latest call notes, to paste into a chat.', 'Make again',
        'Memory', 'No brief yet. Add documents or instructions on Files', 'Decisions, open questions, changes and scope from the calls collect here.',
        'Line to remember', 'Open question', 'Latest call notes', 'Notes are written after each call filed under',
        '="Add a line to remember"', '="AI budget used this month"'],
    'project-recordings' => ['Search in this project', 'Newest first', 'Oldest first', 'By title', 'Longest first', '="Search in Qureshi Textiles"'],
    'project-screens' => ['No screens yet', 'When a meeting filed under Qureshi Textiles shares a screen'],
    'project-files' => ['Drop a document here, or', 'choose a file', 'kept encrypted', 'Paste instructions', 'Add instructions',
        'Nothing yet. The brief is written from the call notes', 'Uploading…', '="Paste the brief, an email or your own notes"', '="Add a document"'],
    'project-ask' => ['Ask anything about Qureshi Textiles', 'Answers come from the brief, the memory, the files and the transcripts',
        'Asking…', '="What did we agree about the deadline?"'],
    'project-rules' => ['Add a rule', 'Recordings that end without a project are filed here by the first match', 'Title contains',
        'Caller is (phone or email)', '="Words in the title, like Acme weekly"', '="Remove this rule?"'],
    'projects' => ['2 recordings'],
];

/** Whether the English is on the page: in its words, or in an attribute for an `=`. */
function projectHas(string $html, string $english): bool
{
    return str_starts_with($english, '=')
        ? str_contains(html_entity_decode($html), $english)
        : str_contains(projectWords($html), $english);
}

it('shows a project\'s page in Urdu in the new frame: none of its English tabs, headings, labels or notes are left', function () {
    foreach (PROJECT_ENGLISH as $page => $phrases) {
        $html = projectPage($this, true, 'ur', $page);
        foreach ($phrases as $english) {
            expect(projectHas($html, $english))->toBeFalse("{$page}: \"{$english}\" is still in English");
        }
    }
    expect(projectWords(projectPage($this, true, 'ur', 'project-overview')))->toContain('جائزہ')->toContain('یادداشت')->toContain('بریف');
    expect(projectWords(projectPage($this, true, 'ur', 'project-rules')))->toContain('قاعدہ');
    expect(projectWords(projectPage($this, true, 'ur', 'projects')))->toContain('ریکارڈنگ');
});

it('keeps a project\'s page in English in English and in classic', function () {
    foreach ([[true, 'en'], [false, 'en']] as [$v2, $language]) {
        foreach (PROJECT_ENGLISH as $page => $phrases) {
            $html = projectPage($this, $v2, $language, $page);
            foreach ($phrases as $english) {
                expect(projectHas($html, $english))->toBeTrue(($v2 ? 'v2' : 'classic')." {$page}: \"{$english}\" is missing");
            }
        }
    }
});

// W-214: since B8 the translator isolates every :value in Urdu; the views' own isolation doubled it. A name inside a
// translated sentence is isolated once, not twice.
it('isolates a name inside a translated sentence once in Urdu (the translator does it, not the view too)', function () {
    $html = projectPage($this, true, 'ur', 'project-recordings');
    expect($html)->toContain("\u{2068}Qureshi Textiles\u{2069}")
        ->not->toContain("\u{2068}\u{2068}Qureshi Textiles");
    expect(projectPage($this, true, 'en', 'project-recordings'))->not->toContain("\u{2068}");
});

// The computer's list says "Excel" and "Photo" (desktop/src/v2/workspace/FilesTab.tsx); here stood "XLSX" and "JPG".
it('says what a file is in the words of the computer app', function (string $name, string $mime, string $en, string $ur) {
    $client = Client::query()->where('name', 'Qureshi Textiles')->sole();
    ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'user_id' => $this->owner->id,
        'name' => $name, 'path' => 'client-files/one', 'mime' => $mime, 'size_bytes' => 1_258_291, 'status' => 'ready']);

    expect(projectPage($this, true, 'en', 'project-files'))->toContain("el-row-meta\">{$en} · 1.2 MB<")
        ->and(projectPage($this, true, 'ur', 'project-files'))->toContain("el-row-meta\">{$ur} · \u{2068}1.2 MB\u{2069}<");
})->with([
    ['Prices.xlsx', ClientWorkspace::XLSX, 'Excel', 'Excel'],
    ['Paper.jpg', 'image/jpeg', 'Photo', 'تصویر'],
    ['Paper.png', 'image/png', 'Photo', 'تصویر'],
    ['Paper.webp', 'image/webp', 'Photo', 'تصویر'],
    ['Offer.docx', DocumentText::DOCX, 'Word', 'Word'],
    ['Notes.txt', 'text/plain', 'Text', 'ٹیکسٹ'],
    ['Notes.md', 'text/markdown', 'Markdown', 'Markdown'],
    ['Old.bin', 'application/octet-stream', 'File', 'فائل'],
]);

// A document's size reads as written in Urdu ("1.2 MB", never "MB 1.2"): the view isolates it, as Get ready's files do.
it('keeps a project document\'s size in its own direction in Urdu, and as before in English', function () {
    $client = Client::query()->where('name', 'Qureshi Textiles')->sole();
    ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'client_id' => $client->id, 'user_id' => $this->owner->id,
        'name' => 'Rate card.pdf', 'path' => 'client-files/rate-card.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1_258_291, 'status' => 'ready']);

    $ur = projectPage($this, true, 'ur', 'project-files');
    expect($ur)->toContain("el-row-meta\">PDF · \u{2068}1.2 MB\u{2069}<")->not->toContain("\u{2068}\u{2068}1.2 MB");
    expect(projectPage($this, true, 'en', 'project-files'))->toContain('el-row-meta">PDF · 1.2 MB<')->not->toContain("\u{2068}1.2 MB");
});

<?php

declare(strict_types=1);

use App\Models\RequestLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Vite;

/*
| A request link's page as a message (flag request_messages, docs/API.md "Request messages"):
| share/request-message.blade.php with resources/js/request/*.js. The server's controller shows it while the flag is
| on for the link's maker; here the view itself: every part and step, the words its scripts show (English and Urdu),
| a toolbar offering only what the server keeps, and nothing the public pages' nonce-only script policy would block.
| The decisions in its scripts (counting, pasted sizes and colours, Word lists, voice-note types and gestures) are
| checked in Node (tests/js/request-*.test.mjs); the browsers' part (recording, pasting, sending and resuming) by the
| e2e journey once the server takes submissions.
*/

/** The page for a link as the controller would show it, in [$locale]. */
function requestMessagePage(string $locale = 'en', array $config = []): string
{
    App::setLocale($locale);
    $link = (new RequestLink)->forceFill(['title' => 'Files for the Lahore office move', 'max_files' => 10, 'max_mb' => 200, 'expires_at' => Carbon::parse('2027-01-03 12:00', 'UTC')]);

    return view('share.request-message', [
        'link' => $link,
        'takesDocuments' => true,
        'config' => [
            'store' => url('/r/'.str_repeat('A', 43).'/files'),
            'csrf' => 'token',
            'maxBytes' => 200 * 1024 * 1024,
            'maxDocumentBytes' => 50 * 1024 * 1024,
            'maxFiles' => 10,
            'audio' => ['webm', 'm4a', 'mp3'],
            'documents' => ['pdf', 'docx', 'png'],
            'nativeHashMaxBytes' => 100 * 1024 * 1024,
            'messageMaxChars' => 20000,
            'voiceMaxSeconds' => 1800,
            'nameRequired' => false,
            'emailRequired' => false,
            'turnstileSiteKey' => null,
            ...$config,
        ],
    ])->render();
}

/** The JSON a data- attribute of the page's root holds. */
function requestMessageData(string $html, string $name): array
{
    expect(preg_match('/<div class="card rq" id="request"[^>]*\sdata-'.$name.'=\'([^\']*)\'/', $html, $m))->toBe(1, "data-{$name}");

    return json_decode(html_entity_decode($m[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
}

afterEach(fn () => App::setLocale('en'));

it('shows the message box: its toolbar, the counter at the link\'s limit and the draft note', function () {
    $html = requestMessagePage('en', ['messageMaxChars' => 5000]);

    expect($html)
        ->toContain('Your message')->toContain('role="toolbar" aria-label="Formatting"')->toContain('aria-label="Bold"')
        ->toContain('Paste or type a link')->toContain('0 / 5,000')->toContain('class="rq-draft"')
        ->toContain('Up to 10 files, 200 MB each.')->toContain('Open until 3 Jan 2027')
        ->toContain('Sending a message needs JavaScript.')
        ->and(requestMessageData($html, 'words')['message']['placeholder'])->toBe('Add instructions or details (optional)');
});

it('shows the voice recorder and a place for the kept notes', function () {
    $html = requestMessagePage('en', ['voiceMaxSeconds' => 600]);

    expect($html)
        ->toContain('Voice notes')->toContain('Tap the microphone to record')->toContain('Up to 10 minutes each.')
        ->toContain('Or hold it: slide up to lock, slide back to delete.')->toContain('aria-label="Record a voice note"')
        ->toContain('<ul class="rq-notes"')->toContain('<template id="rq-note">')
        ->not->toMatch('/rq-voice-part"[^>]*\shidden/');

    // While the server cannot read voice notes (docs/API.md), the page offers none.
    expect(requestMessagePage('en', ['voiceNotes' => false]))->toMatch('/rq-voice-part"[^>]*\shidden/');
});

it('takes screenshots and files, saying which ones', function () {
    expect(requestMessagePage())->toContain('Screenshots and files')->toContain('Choose files')->toContain('Take screenshot')
        ->toContain('Sound, video, PDF, Word, text and pictures.');
    expect(requestMessagePage('en', ['documents' => []]))->toContain('Sound and video files.')
        ->not->toContain('Sound, video, PDF, Word, text and pictures.');
});

it('asks for the sender, then walks through review, sending and sent', function () {
    expect(requestMessagePage())
        ->toContain('Your name')->toContain('Your email, for a reply')->toContain('Review and send')
        ->toContain('Check before sending')->toContain('Keep this page open until it says Sent.')->toContain('Sent.')->toContain('Send more')
        ->toContain('data-step="compose"')->toContain('data-step="review" hidden')->toContain('data-step="sending" hidden')->toContain('data-step="sent" hidden');
});

it('gives its scripts every word they show, and the link\'s limits', function () {
    $html = requestMessagePage();
    $words = requestMessageData($html, 'words');
    $config = requestMessageData($html, 'config');

    // The words each script reads (words.<part>.<key> in resources/js/request/*.js), all there and none empty.
    $read = [];
    foreach (['page' => 'steps', 'editor' => 'message', 'voice' => 'voice', 'files' => 'files'] as $script => $part) {
        if (! file_exists(resource_path("js/request/{$script}.js"))) {
            continue;
        }
        preg_match_all('/\b(?:w|words)\.([a-zA-Z]+)\b/', (string) file_get_contents(resource_path("js/request/{$script}.js")), $m);
        foreach (array_unique($m[1]) as $key) {
            if (! in_array($key, ['steps', 'message', 'voice', 'files'], true)) {
                $read[] = "{$part}.{$key}";
            }
        }
    }
    $missing = array_values(array_filter($read, fn (string $path): bool => data_get($words, $path) === null || data_get($words, $path) === ''));
    expect($read)->not->toBe([])
        ->and($missing)->toBe([])
        ->and($config)->toMatchArray(['messageMaxChars' => 20000, 'voiceMaxSeconds' => 1800, 'maxFiles' => 10]);
});

it('has help for unblocking the microphone in each browser', function () {
    expect(array_keys(requestMessageData(requestMessagePage(), 'words')['voice']['blocked']))
        ->toEqualCanonicalizing(['chrome', 'safari', 'firefox', 'iphone', 'android']);
});

it('offers only the formatting the server keeps', function () {
    preg_match_all('/data-format="([^"]+)"/', requestMessagePage(), $m);

    // docs/API.md "Request messages": h2, h3, strong, em, u, s, ul, ol, blockquote, a, span data-size and data-color.
    expect(array_values(array_unique($m[1])))->toEqualCanonicalizing([
        'paragraph:none', 'heading:2', 'heading:3', 'textSize:small', 'textSize:normal', 'textSize:large',
        'bold', 'italic', 'underline', 'strike', 'bulletList', 'orderedList', 'blockquote', 'link',
        'textColor:none', 'textColor:gray', 'textColor:red', 'textColor:amber', 'textColor:green', 'textColor:blue', 'textColor:purple',
    ]);
    expect((string) file_get_contents(resource_path('js/request/message-core.js')))
        ->toContain("export const COLORS = ['gray', 'red', 'amber', 'green', 'blue', 'purple'];");
});

it('says under the message how long its draft stays in the browser, as the script keeps it', function () {
    expect(requestMessageData(requestMessagePage(), 'words')['message']['draftSaved'])->toBe('Draft saved in this browser for 7 days')
        ->and((string) file_get_contents(resource_path('js/request/message-core.js')))->toContain('const DRAFT_DAYS = 7;');
});

it('reads right to left in Urdu, with every word of the page in Urdu', function () {
    $html = requestMessagePage('ur');
    $words = requestMessageData($html, 'words');

    expect($html)->toContain('<html lang="ur" dir="rtl">')
        ->toContain('آپ کا پیغام')->toContain('ریکارڈ کرنے کے لیے مائیکروفون پر ٹیپ کریں')->toContain('دیکھیں اور بھیجیں')
        ->toContain("ہر ایک \u{2068}200 MB\u{2069} تک۔")
        ->not->toContain('Review and send')->not->toContain('Tap the microphone to record')
        ->and($words['steps']['sentAll'])->toBe(':owner کو آپ کا پیغام اور :count فائلیں مل گئیں۔')
        ->and($words['voice']['blocked']['iphone'])->toStartWith('اس صفحے کے لیے مائیکروفون بند ہے۔');
});

it('keeps the other shared pages in English, left to right', function () {
    App::setLocale('en');
    $html = view('share.gone')->render();

    expect($html)->toContain('<html lang="en" dir="ltr">');
});

it('says which fields the link needs, and leaves the rest optional', function () {
    $html = requestMessagePage('en', ['nameRequired' => true]);

    expect($html)->toMatch('/name="sender_name"[^>]*\srequired/')
        ->not->toMatch('/name="sender_email"[^>]*\srequired/');
});

it('has nothing the nonce-only script policy would block', function () {
    // As SecurityHeaders does for every page outside the console.
    $nonce = Vite::useCspNonce();
    $html = requestMessagePage();
    preg_match_all('/<script\b[^>]*>/i', $html, $tags);

    expect(array_filter($tags[0], fn (string $tag): bool => ! str_contains($tag, 'nonce="'.$nonce.'"') && ! str_contains($tag, ' src=')))->toBe([])
        ->and(preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html))->toBe(0)
        ->and(preg_match('/\sx-(data|init|on:)|\s@click=|\swire:/', $html))->toBe(0);
    foreach (glob(resource_path('js/request/*.js')) as $script) {
        expect((string) file_get_contents($script))->not->toContain('eval(')->not->toContain('new Function(');
    }
});

it('counts, pastes and records as the Node tests say', function () {
    $tests = array_map(fn (string $file): string => 'tests/js/'.basename($file), glob(base_path('tests/js/request-*.test.mjs')) ?: []);
    $result = Process::path(base_path())->timeout(60)->run(['node', '--test', ...$tests]);
    expect($tests)->not->toBe([]);
    expect($result->exitCode())->toBe(0, $result->output().$result->errorOutput());
})->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');

<?php

declare(strict_types=1);

use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\CallNote;
use App\Models\ClientBrief;
use App\Models\ClientMemoryItem;
use App\Models\Plan;
use App\Models\Workspace;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Voice\VoiceModel;
use GuzzleHttp\Psr7\Response;
use Http\Discovery\ClassDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Http\Discovery\Strategy\DiscoveryStrategy;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\Email;
use Symfony\Component\Process\ExecutableFinder;

require_once __DIR__.'/../../Workspaces/Support/isolation_cases.php';

/*
| Every door that shows what a project knows today, opened and searched for the marker words of Bob's project
| (factsFill): his own rule, his facts and his agreements. A sweep gives [door => what it showed]; the word planted on
| purpose (PRIVATE_DOORS_PLANT) stands in Bob's notes, titles and transcript, so a sweep that finds it did look.
*/

/** The word planted where the doors really look: his project's name and notes, his recording's title and transcript. */
const PRIVATE_DOORS_PLANT = 'MARKPLANTBOB';

/**
 * Every marker word of Bob's in [$body], also inside a ZIP or a Word file. Small letters count: search columns hold them.
 *
 * @return list<string>
 */
function privateDoorsWords(string $body): array
{
    preg_match_all('/MARK(?:TOPIC|FACT|RULE|DEAL|PLANT)BOB/i', privateDoorsUnzipped($body), $found);

    return array_values(array_unique(array_map('strtoupper', $found[0])));
}

/** [$bytes], and when they are a ZIP the names and contents of its files, a ZIP inside it too. */
function privateDoorsUnzipped(string $bytes): string
{
    if (! str_starts_with($bytes, "PK\x03\x04")) {
        return $bytes;
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'door');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    if ($zip->open($path) === true) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $bytes .= "\n".$zip->getNameIndex($i)."\n".privateDoorsUnzipped((string) $zip->getFromIndex($i));
        }
        $zip->close();
    }
    unlink($path);

    return $bytes;
}

/** What every encrypted value in [$raw] says: shows where words lie under the encryption, and that the search reads there. */
function privateDoorsDecrypted(string $raw): string
{
    preg_match_all('/eyJpdiI6[A-Za-z0-9+\/=]+/', $raw, $found);
    $words = '';
    foreach (array_unique($found[0]) as $value) {
        try {
            $words .= ' '.Crypt::decryptString($value);
        } catch (DecryptException) {
            // Another key's value: nothing this server can read.
        }
    }

    return $words;
}

/** What a response gave, a streamed or a stored file too. */
function privateDoorsBody(TestResponse $response): string
{
    return match (true) {
        $response->baseResponse instanceof StreamedResponse => $response->streamedContent(),
        $response->baseResponse instanceof BinaryFileResponse => (string) file_get_contents($response->baseResponse->getFile()->getPathname()),
        default => (string) $response->getContent(),
    }.' '.$response->headers->get('Location').' '.$response->headers->get('Content-Disposition');
}

/**
 * The doors of [$shown] in which any of [$words] stands, each with the words found there.
 *
 * @param  array<string, string>  $shown  door => what it showed
 * @param  list<string>  $words  RULE, FACT, DEAL, TOPIC or PLANT
 * @return array<string, string>
 */
function privateDoorsWith(array $shown, array $words): array
{
    $wanted = array_map(fn (string $word): string => "MARK{$word}BOB", $words);
    $doors = [];
    foreach ($shown as $door => $body) {
        if (($found = array_intersect(privateDoorsWords($body), $wanted)) !== []) {
            $doors[$door] = implode(', ', $found);
        }
    }

    return $doors;
}

/** The doors in which the planted word was found: the ones that were searched for certain. */
function privateDoorsSearched(array $shown): array
{
    return array_keys(privateDoorsWith($shown, ['PLANT']));
}

/**
 * Bob with everything a person can have (isoWorld), his project filled with facts, his own rule and agreements, and
 * the planted word in what the doors show of a project today: its name, brief, memory and call notes, its recording.
 *
 * @return array<string, mixed>
 */
function privateDoorsWorld(): array
{
    $b = isoWorld();
    $plant = PRIVATE_DOORS_PLANT;
    unscoped(function () use ($b, $plant): void {
        $ids = ['workspace_id' => $b['client']->workspace_id, 'client_id' => $b['client']->id];
        // Business: no page, tool or question stays shut because of the plan.
        Workspace::query()->whereKey($b['client']->workspace_id)->update(['plan_id' => Plan::query()->where('key', 'business')->value('id'), 'plan_expires_at' => now()->addMonth()]);
        $b['client']->update(['name' => "{$plant} Trading", 'notes' => "{$plant} asked for a website", 'description' => "{$plant} the website"]);
        $b['session']->update(['title' => "{$plant} first call"]);
        $b['transcript']->update(['text' => "{$plant} the website is five thousand riyals", 'segments' => [
            ['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 1000, 'text' => "{$plant} the website is five thousand riyals", 'words' => []],
            ['channel' => 2, 'speaker' => 'Client', 'start_ms' => 1500, 'end_ms' => 3000, 'text' => 'Yes, agreed', 'words' => []],
        ]]);
        $b['file']->update(['text' => "=== Page 1 ===\n{$plant} website 5,000 SAR"]);
        CallNote::query()->create([...$ids, 'capture_session_id' => $b['session']->id, 'status' => 'ready', 'language' => 'en', 'model' => 'made-up', 'sections' => [
            'asked_for' => [['text' => "{$plant} a website", 'verify' => false, 'lines' => [0], 'at_ms' => 0]],
            'decisions' => [['text' => "{$plant} 5,000 riyals", 'verify' => false, 'lines' => [1], 'at_ms' => 1500]],
        ]]);
        ClientBrief::query()->create([...$ids, 'status' => 'ready', 'model' => 'made-up', 'generated_at' => now(),
            'sections' => [...ClientBrief::emptySections(), 'goal' => "{$plant} a new website"]]);
        ClientMemoryItem::query()->create([...$ids, 'kind' => 'decision', 'text' => "{$plant} the website first", 'happened_on' => now()->toDateString(),
            'source_type' => 'call', 'source_id' => $b['session']->id, 'at_ms' => 0]);
        $b['requestSubmission']->update(['message_html' => "<p>{$plant} here is the logo</p>", 'message_text' => "{$plant} here is the logo"]);
        $b['assistPrep']->update(['title' => "{$plant} call", 'meeting_type' => 'existing_client', 'client_id' => $b['client']->id, 'use_project' => true]);
        // What Bob sent to the people who run the server: staff read it, so it holds the planted word for their pages.
        AppFeedback::query()->create(['user_id' => $b['bob']->id, 'workspace_id' => $b['client']->workspace_id, 'device_id' => $b['device']->id,
            'platform' => 'android', 'kind' => 'other', 'message' => "{$plant} the app is fine"]);
        AiFeedback::query()->create(['user_id' => $b['bob']->id, 'surface' => 'ask', 'rating' => 'down', 'reason' => 'wrong', 'note' => "{$plant} it was not so",
            'answer_excerpt' => "{$plant} the website first", 'client' => 'web']);
    });
    app('auth')->forgetGuards();

    return $b;
}

/**
 * James speaks about a page after a call of Bob's project, on the page itself ("Say it"). The page was sent two times: what only
 * its first version said, and the name of the thing in Bob's own list, are marker words. Two pretend engines hear him, and the
 * real class asks the writing model.
 *
 * @param  array<string, mixed>  $b  privateDoorsWorld()
 * @return ArrayObject<int, array{request: RequestInterface}> what went out
 */
function privateDoorsSpokenAbout(array $b): ArrayObject
{
    madadOpen(base_path('routes/madad'));
    pageSwitch(true);
    $plant = PRIVATE_DOORS_PLANT;
    voiceOn("{$plant} the price should be 4,500.");
    [$model, $sent] = voiceClaude([claudeAnswer((string) json_encode(['changes' => [voiceAt('0', 'the price should be 4,500')], 'question' => '']))]);
    app()->instance(VoiceModel::class, $model);
    $w = ['client' => $b['client'], 'user' => $b['bob'], 'door' => ProjectFacts::of($b['client']->id, (int) $b['client']->workspace_id, (int) $b['bob']->id)];
    $now = array_replace_recursive(pageBody(), ['points' => [['topic' => 'MARKTOPICBOB site', 'label' => ['en' => "{$plant} website"], 'value' => ['money' => 500_000]]]]);
    $before = array_replace_recursive($now, ['points' => [['value' => ['money' => 390_000]]]]);
    $before['points'][] = ['id' => 'gone', 'group' => 'not_included', 'topic' => 'MARKTOPICBOB shop', 'text' => ['en' => 'MARKFACTBOB the shop']];
    $w['page'] = $w['door']->addPage($before, 'khalid', ['james'], recordingId: $b['session']->id);
    $w['door']->press($w['page'], static fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));
    $w['door']->press($w['page'], static fn (Page $page, int $at) => $page->sendNewVersion($now, $page->standing(), $at));
    voiceSpoken(pageLink($w));

    return $sent;
}

/**
 * The GET routes that [$which] picks, by their name (or address, when they have none).
 *
 * @param  callable(RouteDefinition): bool  $which
 * @return array<string, RouteDefinition>
 */
function privateDoorsRoutes(callable $which): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $r): bool => in_array('GET', $r->methods(), true) && $which($r))
        ->mapWithKeys(fn (RouteDefinition $r): array => [(string) ($r->getName() ?? $r->uri()) => $r])->all();
}

function privateDoorsPdfReader(): ?string
{
    return (new ExecutableFinder)->find('pdftotext');
}

/** The words drawn in a PDF, where pdftotext is installed; else nothing. */
function privateDoorsPdf(string $pdf): string
{
    $reader = privateDoorsPdfReader();
    if ($reader === null) {
        return '';
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'door');
    file_put_contents($path, $pdf);
    $words = (string) shell_exec(escapeshellarg($reader).' '.escapeshellarg($path).' - 2>/dev/null');
    unlink($path);

    return $words;
}

/** Every email sent so far: addresses, subject and both bodies, as they are read. */
function privateDoorsMails(): string
{
    $transport = app('mailer')->getSymfonyTransport();
    $mails = '';
    foreach ($transport instanceof ArrayTransport ? $transport->messages() : [] as $sent) {
        $mail = $sent->getOriginalMessage();
        $mails .= $mail instanceof Email ? implode("\n", [implode(', ', array_map(fn ($to): string => $to->toString(), $mail->getTo())), $mail->getSubject(), $mail->getTextBody(), $mail->getHtmlBody()])."\n" : '';
    }

    return $mails;
}

/** The file a console button gave to download. */
function privateDoorsDownload(Testable $page): string
{
    return (string) base64_decode((string) ($page->effects['download']['content'] ?? ''), true);
}

/** @return list<class-string> every class of the application that writes to the writing model through its SDK */
function privateDoorsSenders(): array
{
    $senders = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match('/^use Anthropic\\\\Client;/m', (string) file_get_contents($file->getPathname())) === 1) {
            $senders[] = 'App\\'.strtr(substr($file->getPathname(), strlen(app_path()) + 1, -4), '/', '\\');
        }
    }
    sort($senders);

    return $senders;
}

/**
 * Stands where the SDK of the writing model puts its HTTP client while a test listens: nothing leaves the process, and
 * every request is kept as the raw body that would have gone out, under the class and method that asked for it. Raw
 * bodies, not what a fake of ours was handed: a word added on the way out is seen too.
 */
final class PrivateDoorsWire implements ClientInterface, DiscoveryStrategy
{
    /** @var array<string, string> "ClaudeClientAi::brief 2" (the third request) => the body it sent */
    public static array $sent = [];

    /** @var array<string, mixed> what every request is answered with */
    public static array $answer = [];

    /** @var iterable<string>|null */
    private static ?iterable $before = null;

    /** @param  array<string, mixed>  $answer */
    public static function listen(array $answer): void
    {
        self::$sent = [];
        self::$answer = $answer;
        self::$before ??= ClassDiscovery::getStrategies();
        Psr18ClientDiscovery::prependStrategy(self::class);
    }

    public static function stop(): void
    {
        if (self::$before !== null) {
            ClassDiscovery::setStrategies([...self::$before]);
            self::$before = null;
        }
    }

    public static function getCandidates($type): array
    {
        return $type === ClientInterface::class ? [['class' => self::class]] : [];
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $by = self::sender();
        self::$sent[$by.' '.count(self::$sent)] = (string) $request->getBody();

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_made_up', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5', 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'content' => [['type' => 'text', 'text' => json_encode(self::$answer, JSON_THROW_ON_ERROR)]],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ], JSON_THROW_ON_ERROR));
    }

    /** The class that wrote the request and its method the rest of the application called. */
    private static function sender(): string
    {
        $senders = privateDoorsSenders();
        $class = $method = '';
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $in = $frame['class'] ?? '';
            if (($class === '' && in_array($in, $senders, true)) || ($class !== '' && $in === $class)) {
                [$class, $method] = [$in, $frame['function']];
            }
        }

        return class_basename($class).'::'.$method;
    }
}

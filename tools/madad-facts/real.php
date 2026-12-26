<?php

declare(strict_types=1);

/*
| Finished calls that are made up, read by the real Claude the way of the product, to the end: CallReader, ClaudeFactModel, the gates and
| the saver, each call in a file of its own in an empty SQLite in memory. Only the line to the company is ours (KeptAnswers): it keeps every
| answer, so the same question is never paid twice, and the kept answers can be read with the rules of any commit. For measuring; nothing in
| web/ knows this file. Start it with real.sh, which takes the key out of the environment and sends it through a pipe.
|   php real.php <sheets folder> <runs folder> [options]        only <sheets folder>/open/ is read, and of it the calls and voice notes
|   --most=NUMBER    US$ for everything in the runs folder together: 0
|   --room=NUMBER    the most tokens of an answer, when less than the product allows
|   --rules=COMMIT   the rules (web/app/Services/Madad) as they were in this commit
|   --only=ID,ID     only these calls
|   --again=ID,ID    ask these once more although no whole answer came to their question
|   --say=facts      no Claude at all: a reader who points at exactly the facts of the sheet
|   --beside=ID,ID   calls in which the second person (them2) sits beside our user: their voice comes with the microphone
|   --server=URL     a pretend company on this computer (http://127.0.0.1:…), for the tests
| It prints how far it came. What stands in the file of each call is written to <runs folder>/read-<commit>.json, for end.mjs and table.mjs.
*/

use App\Enums\SourceApp;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\Transcript;
use App\Models\User;
use App\Services\CredentialVault;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Reading\Claims;
use App\Services\Madad\Reading\ClaudeFactModel;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\FactPrompt;
use App\Services\Madad\TwoValues;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http as Web;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$key = stream_isatty(STDIN) ? '' : trim((string) stream_get_contents(STDIN));
$options = ['most' => '0', 'room' => '', 'rules' => '', 'only' => '', 'again' => '', 'say' => '', 'server' => '', 'beside' => ''];
$places = [];
foreach (array_slice($argv, 1) as $word) {
    if (preg_match('/^--(\w+)=(.*)$/', $word, $found) !== 1) {
        $places[] = $word;
    } elseif (isset($options[$found[1]])) {
        $options[$found[1]] = $found[2];
    } else {
        exit("real.php does not know {$word}\n");
    }
}
[$folder, $runs] = $places + ['', ''];
$options['server'] === '' || preg_match('#^http://127\.0\.0\.1:\d+$#', $options['server']) === 1 || exit("--server is only for this computer.\n");
is_dir("{$folder}/open") && $runs !== '' || exit("real.php <sheets folder> <runs folder> [options]\n");
$root = dirname(__DIR__, 2);
$git = static fn (string $words): string => trim((string) shell_exec('git -C '.escapeshellarg($root).' '.$words));

// ---- The product with an empty database in memory --------------------------------------------------------------------

is_file("{$root}/web/bootstrap/cache/config.php") && exit("The settings are kept (config:cache): this program could meet a real database.\n");
foreach (simplexml_load_file("{$root}/web/phpunit.xml")->php->env as $env) {
    [$name, $value] = [(string) $env['name'], (string) $env['value']];
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require "{$root}/web/vendor/autoload.php";
$rules = $git('rev-parse --short=9 HEAD').($git('status --porcelain -- web/app/Services/Madad web/resources/madad') === '' ? '' : '-changed');
if ($options['rules'] !== '') {
    preg_match('/^[0-9a-f]{7,40}$/', $options['rules']) === 1 || exit("--rules takes the number of a commit.\n");
    $rules = $git("rev-parse --short=9 {$options['rules']}");
    $theirs = "{$root}/desktop/src-tauri/target/scratch/rules-{$rules}";
    if (! is_dir($theirs)) {
        mkdir($theirs, 0o700, true);
        shell_exec('git -C '.escapeshellarg($root)." archive {$rules} web/app/Services/Madad web/resources/madad | tar -x -C ".escapeshellarg($theirs));
    }
    is_file("{$theirs}/web/app/Services/Madad/ProjectFacts.php") || exit("The rules of {$rules} are not there.\n");
    spl_autoload_register(static function (string $class) use ($theirs): void {
        $file = "{$theirs}/web/app/".str_replace('\\', '/', substr($class, 4)).'.php';
        str_starts_with($class, 'App\\Services\\Madad\\') && is_file($file) && require $file;
    }, prepend: true);
}
$app = require "{$root}/web/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();
config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:' || exit("This is not the empty database.\n");
config(['madad.open' => true, 'logging.default' => 'null']);
Artisan::call('migrate', ['--force' => true]);
Queue::fake();
Web::preventStrayRequests();
require __DIR__.'/sheets.php';
require __DIR__.'/KeptAnswers.php';
require "{$root}/web/tests/Feature/Madad/Support/reading_on.php";
readingOn();
app(CredentialVault::class)->put('anthropic', 'api_key', KeptAnswers::NO_KEY);

// ---- One call -------------------------------------------------------------------------------------------------------

/** A reader who points at every fact of the sheet and at nothing else: what the rules make of a perfect answer. */
final class SheetSays implements FactModel
{
    public array $sheet = [];

    public function version(): string
    {
        return FactPrompt::VERSION;
    }

    public function read(string $source, array $lines, array $topics, Closure $pay): Claims
    {
        return (new FactPrompt($source, $lines, $topics))->claims($this->said());
    }

    public function said(): array
    {
        $facts = array_values(array_filter($this->sheet['facts'], static fn (array $one): bool => ! ($one['optional'] ?? false)));
        $named = [];
        foreach ($this->sheet['topics'] as $id => $topic) {
            $kinds = array_unique(array_column(array_filter($facts, static fn (array $one): bool => $one['topic'] === $id), 'kind'));
            $named[] = ['id' => "N {$id}", 'is' => count($kinds) === 1 && in_array(end($kinds), ['person', 'place'], true) ? end($kinds) : 'thing', ...array_fill_keys(['en', 'ar', 'ur'], $topic['names'][0]), 'said' => $topic['names']];
        }

        return ['topics' => $named, 'facts' => array_map(static fn (array $one): array => ['line' => 'L'.$one['n'], 'quote' => $one['quote'], 'kind' => $one['kind'], 'topic' => 'N '.$one['topic'], 'use' => 'now',
            'status' => $one['status'] === 'said' ? 'said' : 'offered', 'yes_line' => isset($one['yes']) ? 'L'.$one['yes']['n'] : null, 'yes_quote' => $one['yes']['quote'] ?? null], $facts)];
    }
}

/** @return array{0: Client, 1: User, 2: CaptureSession, 3: Transcript, 4: list<array<string, mixed>>} the call of a sheet in an empty file, taken by a person who has said which voice is theirs */
function fileOf(array $sheet): array
{
    $person = User::factory()->create(['timezone' => $sheet['tz'] ?? 'Asia/Riyadh']);
    $file = Client::factory()->create(['user_id' => $person->id])->refresh();
    $start = Carbon::parse($sheet['start'], $person->timezone)->utc();
    $session = CaptureSession::factory()->create(['user_id' => $person->id, 'client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'started_at' => $start, 'ended_at' => $start->copy()->addMinutes(60),
        ...($sheet['source'] === 'voice_note' ? ['source_app' => SourceApp::VoiceNote] : [])]);
    $isOne = $sheet['recording'] === 'one_channel';
    $me = $isOne ? $sheet['speaker_me'] : 'Me';
    $other = $isOne ? ($me === 'Speaker A' ? 'Speaker B' : 'Speaker A') : 'Client';
    $isMine = static fn (string $who): bool => $who === 'me' || ($who !== 'them' && in_array($sheet['id'], explode(',', $GLOBALS['options']['beside']), true));
    $segments = array_map(static fn (array $line, int $n): array => ['channel' => $isOne || $isMine($line['who']) ? 1 : 2, 'speaker' => $isMine($line['who']) ? $me : $other, 'start_ms' => $line['at_ms'] ?? $n * 8000,
        'end_ms' => $line['end_ms'] ?? $n * 8000 + 5000, 'text' => $line['text'], 'language' => preg_replace('/-(?!Latn).*$/', '', $sheet['language']), 'words' => []], $sheet['lines'], array_keys($sheet['lines']));
    $transcript = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => 'en', 'text' => 'x', 'segments' => $segments]);
    if ($isOne) {
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $person->id);
        $door->waits(CallReader::source($session, $transcript));
        $door->iAm($session->id, $transcript->id, $me) || throw new LogicException('Nobody knows who the person is.');
    }

    return [$file, $person, $session->refresh(), $transcript, $segments];
}

/** @return list<array<string, mixed>> every fact of the file, with how it stands: sure, asked (it waits beside another price) or behind (another one took its place) */
function rowsOf(Client $file, ProjectFacts $door): array
{
    $topics = array_column($door->topics(), null, 'id');

    return ClientFact::acrossPeople()->where('client_id', $file->id)->orderBy('start_ms')->orderBy('id')->get()->map(static function (ClientFact $fact) use ($topics): array {
        $topic = $topics[$fact->topic_id] ?? null;
        $names = $topic === null ? [] : array_values(array_unique([...array_values($topic['names']), ...array_merge(...array_values($topic['words'] ?? []))]));

        return ['topic' => $names[0] ?? null, 'topics' => $names, 'thing' => $topic['slug'] ?? null, 'kind' => $fact->kind, 'value' => $fact->value, 'status' => $fact->status, 'quote' => $fact->quote,
            'segment_index' => $fact->segment_index, 'answer' => $fact->answer, 'line_ref' => null,
            'state' => $fact->replaced_at !== null ? 'behind' : ['ok' => 'sure', 'changed' => 'asked'][$fact->proof_state] ?? $fact->proof_state];
    })->all();
}

/** @return list<array<string, mixed>> what was pointed at, and the rule that let it fall when it stands alone */
function claimsOf(array $sheet, array $said, array $segments): array
{
    $lines = Lines::ofCall($segments, $sheet['speaker_me'] ?? null);
    $claims = (new FactPrompt($sheet['source'], $lines, []))->claims($said);
    $where = $claims->where($lines);

    // Claims::where can add a claim behind the ones it was given.
    return array_map(static fn (Claim $claim): array => ['ref' => $claim->ref, 'quote' => $claim->quote, 'kind' => $claim->kind, 'status' => $claim->status, 'use' => $claim->use, 'yes' => $claim->yesRef, 'yes_quote' => $claim->yesQuote,
        'topics' => ($where->topics[$claim->topic ?? ''] ?? null)?->all() ?? [], 'topic_kept' => $claim->topic !== null,
        'why' => array_key_first(Gates::run($sheet['source'], $lines, [$claim], Carbon::parse($sheet['start']))->dropped)], $where->claims);
}

// ---- All of them ----------------------------------------------------------------------------------------------------

[$only, $again] = array_map(static fn (string $name): array => array_values(array_filter(explode(',', $options[$name]))), ['only', 'again']);
$out = ['facts' => [], 'said' => [], 'notRead' => [], 'last' => [], 'asks' => [], 'version' => FactPrompt::VERSION, 'rules' => $rules, 'reader' => $options['say'] === '' ? 'Claude, the way of the product' : 'the sheet itself'];
$sheets = array_map(static fn (string $file): array => json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR), glob("{$folder}/open/*.json") ?: []);
$sheets = array_values(array_filter($sheets, static fn (array $sheet): bool => $sheet['source'] !== 'document' && ($only === [] || in_array($sheet['id'], $only, true))));
// The ones that matter most first: when the money ends, the others are left.
usort($sheets, static fn (array $a, array $b): int => [$a['order'] ?? 0, $a['id']] <=> [$b['order'] ?? 0, $b['id']]);
$stopped = null;
$send = $options['server'] === '' ? null : static fn (RequestInterface $request, array $how): ResponseInterface => (new Http)->send($request->withUri(new Uri($options['server'].$request->getUri()->getPath())), $how);
try {
    $kept = new KeptAnswers("{$runs}/answers", $key === '' ? null : $key, (float) $options['most'], $options['room'] === '' ? null : (int) $options['room'], $again, $send);
} catch (NoMoreQuestions $e) {
    exit("STOPPED: {$e->getMessage()}\n");
}
unset($key);
$model = $options['say'] === '' ? new ClaudeFactModel(app(CredentialVault::class), app(AiSteps::class), new Http(['handler' => $kept])) : new SheetSays;
app()->instance(FactModel::class, $model);
foreach ($sheets as $sheet) {
    $kept->call = $sheet['id'];
    $model instanceof SheetSays ? $model->sheet = $sheet : null;
    $asked = $kept->asked;
    for ($try = 1, $isLate = true; $try <= 2 && $isLate; $try++) {
        [$file, $person, $session, $transcript, $segments] = fileOf($sheet);
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $person->id);
        try {
            $why = app(CallReader::class)->read($door, $file, $person, $session, $transcript, null);
        } catch (NoMoreQuestions) {
            $why = 'error';
        }
        $isLate = $kept->isOnlyLate($why);
    }
    if ($why !== null && $kept->why === 'not asked yet') {
        // CallReader gives every error one fixed word; the reason of this one is ours.
        $stopped ??= $kept->stopped;
        $out['notRead'][$sheet['id']] = 'not asked yet';

        continue;
    }
    if ($why !== null) {
        $out['notRead'][$sheet['id']] = $kept->why ?? $why;

        continue;
    }
    $said = $model instanceof SheetSays ? $model->said() : $kept->said();
    $out['facts'][$sheet['id']] = rowsOf($file, $door);
    $out['said'][$sheet['id']] = claimsOf($sheet, $said, $segments);
    $ask = TwoValues::ask(Known::of($file->fresh()));
    $out['asks'][$sheet['id']] = $ask === null ? [] : array_map(static fn (array $fact): mixed => $fact['value']['value'], $ask['facts']);
    $out['last'][$sheet['id']] = array_map(static fn (array $topic): array => ['thing' => $topic['id'], 'last' => $topic['last']['value']['value'] ?? null], CallPack::of($file->fresh())['topics']);
    if ($kept->asked > $asked) {
        fwrite(STDERR, sprintf("  %s: read. US$%.4f so far\n", $sheet['id'], $kept->sum()['usd']));
    }
}
$sum = $kept->sum();
$out += ['cost' => ['asked' => $sum['questions'], 'in' => $sum['in'], 'out' => $sum['out'], 'seconds' => $sum['seconds'], 'usd' => $sum['usd']]];
$name = "{$runs}/read-{$rules}".($options['say'] === '' ? '' : '-sheet').'.json';
file_put_contents($name, json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
$left = count(array_filter($out['notRead'], static fn (string $why): bool => $why === 'not asked yet'));
printf("%d calls: %d read, %d not read, %d not asked yet. Rules of %s.\n", count($sheets), count($out['facts']), count($out['notRead']) - $left, $left, $rules);
printf("Answers in the folder: %d (%d not whole), %d + %d tokens, US$%.4f. Asked now: %d.\n", $sum['questions'], $sum['not_whole'], $sum['in'], $sum['out'], $sum['usd'], $kept->asked);
$stopped === null || printf("STOPPED: %s\n", $stopped);
echo $name, "\n";

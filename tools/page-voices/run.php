<?php

declare(strict_types=1);

/*
| Plays the 30 spoken messages of "Say it" through the real code of the server and counts what is right: two real engines hear the
| sound, the real model points at lines, and the gates decide. The right answers stood in voice_messages.json before.
|
|   python3 tools/page-voices/sounds.py <folder>
|   GROQ_API_KEY=… SONIOX_API_KEY=… ANTHROPIC_API_KEY=… php tools/page-voices/run.php <folder> [--most 1.80] [--only en-01,ar-02]
|   the same with --check                                 free: says whether all is there, and sends nothing
|   php tools/page-voices/run.php <folder> --pretend      free: what the file says is heard and pointed at
|
| Only invented words go out. Nothing is saved but <folder>/result.json; the keys are kept in memory. It stops before a question that
| could bring the sum above --most (US$).
*/

use App\Enums\SttProviderKey;
use App\Models\User;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\AiSteps;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Reading\Paying;
use App\Services\Madad\Voice\Ask;
use App\Services\Madad\Voice\ClaudeVoiceModel;
use App\Services\Madad\Voice\Heard;
use App\Services\Madad\Voice\SaidChanges;
use App\Services\Madad\Voice\VoiceEars;
use App\Services\Usage\UnusableAnswer;
use App\Services\Usage\UsageLedger;
use App\Stt\Audio\AudioPrep;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

$folder = rtrim($argv[1] ?? '', '/');
$isPretend = in_array('--pretend', $argv, true);
$option = static fn (string $name): ?string => ($at = array_search($name, $argv, true)) === false ? null : ($argv[$at + 1] ?? null);
$most = (float) ($option('--most') ?? 1.80);
$only = $option('--only') === null ? null : explode(',', (string) $option('--only'));
if (! is_dir($folder)) {
    exit("php tools/page-voices/run.php <folder with the sounds> [--pretend] [--most 1.80] [--only id,id]\n");
}

foreach (['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)), 'ECHOLEDGER_RECORDINGS_KEY' => base64_encode(random_bytes(32)), 'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:', 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'LOG_CHANNEL' => 'null'] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
$web = dirname(__DIR__, 2).'/web';
require $web.'/vendor/autoload.php';
$app = require $web.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
Artisan::call('migrate', ['--force' => true]);
$user = User::factory()->create();
$workspace = (int) $user->current_workspace_id;

$keys = ['groq' => 'GROQ_API_KEY', 'soniox' => 'SONIOX_API_KEY', 'elevenlabs' => 'ELEVENLABS_API_KEY', 'gemini' => 'GEMINI_API_KEY', 'anthropic' => 'ANTHROPIC_API_KEY'];
foreach ($isPretend ? [] : $keys as $company => $name) {
    getenv($name) === false || getenv($name) === '' || app(CredentialVault::class)->put($company, 'api_key', (string) getenv($name));
}
$ears = app(VoiceEars::class);
$engines = array_map(static fn (SttProviderKey $engine): string => $engine->value, $isPretend ? [] : $ears->engines($workspace, $user->id));
if (! $isPretend && (count($engines) < 2 || ! app(CredentialVault::class)->has('anthropic', 'api_key'))) {
    exit('Two engines and the model need a key here. Engines with one: '.(implode(', ', $engines) ?: 'none')."\n");
}
if (! app(AudioPrep::class)->available()) {
    exit("ffmpeg is not found here. Put FFMPEG_PATH=/opt/homebrew/bin/ffmpeg before the line.\n");
}
echo $isPretend ? "pretend, free\n" : 'engines '.implode(', ', array_slice($engines, 0, 2)).' · model '.ClaudeVoiceModel::MODEL." · at most US$ {$most}\n";

/** What the list changes, by the line of the page, as the messages write it. */
$listed = static function (PageChanges $list): array {
    $says = [];
    foreach ($list->changes as $change) {
        $from = is_array($change['line']) ? $change['line'] : $change;
        $value = $from['value'] ?? [];
        $parts = [...(is_array($change['line']) ? array_values(array_intersect_key($from, ['who' => 0])) : array_values($from['text'] ?? [])), ...(isset($value['money']) ? [(string) ($value['money'] / 100).' '.$value['unit']] : []),
            ...(isset($value['percent']) ? [$value['percent'].'%'] : []), ...array_values(array_intersect_key($value, ['date' => 0, 'time' => 0]))];
        $says[is_array($change['line']) ? 'new' : $change['line']] = $change['kind'] === 'remove' ? 'out' : implode('|', $parts);
    }
    foreach ($list->picks as $line => $value) {
        $says[$line] = implode('|', $value);
    }

    return $says;
};
/** What the person meant, once it asked where it was not sure. The words of a new line differ with the ears, so only who and when. */
$meant = static function (array $message): array {
    $all = [...$message['want']['changes'], ...($message['after'] ?? [])];
    if (isset($all['new'])) {
        $all['new'] = substr($all['new'], strpos($all['new'], '|') + 1);
    }

    return $all;
};
/** He presses what he meant, writes it when it is not there, and leaves the rest as it is. */
$answer = static function (Ask $ask, ?string $right): array {
    if ($right === null) {
        return SaidChanges::STAYS;
    }
    $bare = explode(' ', $right)[0];
    foreach ($ask->choices as $choice) {
        $typed = array_map(static fn (string $value): string => is_numeric($value) ? (string) (float) $value : $value, $choice['typed']);
        // Of a new line: who does it, and by when.
        $isNew = str_contains($right, '|') && array_diff(explode('|', $right), $typed) === [];
        if ($isNew || in_array(rtrim($bare, '%'), $typed, true) || ($right === 'out' && isset($typed[SaidChanges::OUT]))) {
            return $choice['typed'];
        }
    }
    $part = match (true) {
        str_ends_with($right, '%') => 'percent', preg_match('/\A\d{4}-\d\d-\d\d\z/', $right) === 1 => 'date', default => 'money'
    };

    return isset($ask->fields[$part]) ? [...$ask->fields, $part => rtrim($bare, '%')] : SaidChanges::STAYS;
};

$body = json_decode((string) file_get_contents($web.'/resources/madad/data/agreed_page.json'), true, flags: JSON_THROW_ON_ERROR)['pages']['website'];
$page = Page::saved([$body], [], 'khalid', ['james'], Kind::Confirm);
$lines = array_column($body['points'], 'id');
$messages = json_decode((string) file_get_contents($web.'/tests/Feature/Madad/Support/voice_messages.json'), true, flags: JSON_THROW_ON_ERROR)['messages'];
[$spent, $sound, $results] = [0.0, 0.0, []];
$model = $isPretend ? null : app(ClaudeVoiceModel::class);
if ($model !== null) {
    // The switches of this server in memory, as Admin › AI in calls has them once the model may be asked. What is still to do before
    // people's words may go to a company (madad.MA-14a.to_do) holds the real server back, and not this run: its words are invented.
    config(['madad.MA-14a.to_do' => ['anthropic' => []]]);
    // The key for calls has to be another one than the key that is used here, and only has to be there.
    app(EngineKeys::class)->saveKey('anthropic', 'no question goes out with this one', null);
    app(AiSteps::class)->set(Paying::STEP, true, 60_000, 40, 400, 0);
    app(Engines::class)->set(ClaudeVoiceModel::MODEL, true, 4_000, 0);
}
if (in_array('--check', $argv, true)) {
    exit(($model?->isOpen() ?? true) ? "ready: nothing was sent\n" : 'The model is not open here, this is missing: '.implode(', ', app(Engines::class)->missing(ClaudeVoiceModel::MODEL))."\n");
}
foreach ($messages as $message) {
    if ($only !== null && ! in_array($message['id'], $only, true)) {
        continue;
    }
    $wav = tempnam(sys_get_temp_dir(), 'pv');
    $seconds = app(AudioPrep::class)->soundUpTo("{$folder}/{$message['id']}.webm", 126, $wav) ?? exit("{$message['id']} is no sound.\n");
    $why = '';
    if ($isPretend) {
        $heard = Heard::of($message['first'], $message['second'], $message['points'], $message['question'] ?? '');
    } else {
        $texts = $ears->hear($wav, $seconds, $workspace, $user->id, static function (SttProviderKey $engine, int $ms) use (&$sound, $user, $workspace, $message): void {
            $sound += (float) (app(UsageLedger::class)->recordPageVoice($user->id, $workspace, $message['id'], $engine, $ms)?->cost_usd ?? 0);
        }) ?? ['', ''];
        $asked = ['points' => [], 'question' => ''];
        if (! in_array('', $texts, true)) {
            $pay = static function (array $worst, Closure $call) use (&$spent, &$sound, $most): array {
                [$in, $out] = ClaudeClientAi::price($worst['model'], $worst['input_tokens']);
                $cost = static fn (array $usage): float => ($usage['input_tokens'] * $in + $usage['output_tokens'] * $out) / 1_000_000;
                if ($spent + $sound + $cost($worst) > $most) {
                    throw new NotRead('money', later: true, asked: false);
                }
                try {
                    $answer = $call(60_000);
                } catch (UnusableAnswer $e) {
                    $spent += $cost($e->usage + $worst);
                    throw $e;
                }
                $spent += $cost($answer);

                return $answer;
            };
            try {
                $asked = $model->point($page, 'james', $texts[0], 'en', $pay);
            } catch (NotRead $e) {
                $why = $e->why;
            }
        }
        $heard = Heard::of($texts[0], $texts[1], $asked['points'], $asked['question']);
    }
    unlink($wav);
    $of = static fn (array $answers): SaidChanges => SaidChanges::of(PageChanges::none($page), $heard, $answers, 'james', 'en', '2027-01-05');
    $right = $meant($message);
    $first = $said = $of([]);
    $answers = $trap = [];
    for ($n = 0; $n < 20 && $said->asks !== []; $n++) {
        $ask = $said->asks[0];
        $answers[$ask->id] = $answer($ask, $right[$ask->which === '' ? 'new' : $lines[(int) $ask->which]] ?? null);
        // One button, and not what he meant: whoever presses without reading gets it wrong.
        if (count($ask->choices) === 1 && ! in_array($answers[$ask->id], array_column($ask->choices, 'typed'), true)) {
            $trap[] = $ask->choices[array_key_first($ask->choices)]['says'];
        }
        $said = $of($answers);
    }
    $got = $listed($said->list);
    $wrong = array_filter($got, static fn (string $value, string $line): bool => ($right[$line] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
    $missed = array_diff_key($right, $got);
    // Before he checks anything: a change in the list that he never said.
    $sure = array_filter($listed($first->list), static fn (string $value, string $line): bool => ($right[$line] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
    $results[] = ['id' => $message['id'], 'wrong' => $wrong, 'wrong_before' => $sure, 'missed' => $missed, 'trap' => $trap, 'asks' => $n, 'left' => $said->left, 'question' => $said->question !== '', 'got' => $got, 'why' => $why, 'heard' => $heard->toArray()];
    printf("%-7s %-6s asks %d · %s%s%s\n", $message['id'], $wrong !== [] || $sure !== [] ? 'WRONG' : ($missed !== [] ? 'missed' : 'right'), $n, $got === [] ? 'no change' : json_encode($got, JSON_UNESCAPED_UNICODE),
        $missed === [] ? '' : ' · missed '.json_encode($missed, JSON_UNESCAPED_UNICODE), $why === '' ? '' : " · no answer: {$why}");
}
file_put_contents("{$folder}/result.json", json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$count = static fn (string $what): int => count(array_filter($results, static fn (array $one): bool => $one[$what] !== []));
printf("%d messages: %d with a wrong change after his check, %d with one before it, %d missed something, %d questions in %d of them, %d with only a button that is wrong. Model US$ %.4f, engines US$ %.4f.\n",
    count($results), $count('wrong'), $count('wrong_before'), $count('missed'), array_sum(array_column($results, 'asks')), count(array_filter($results, static fn (array $one): bool => $one['asks'] > 0)), $count('trap'), $spent, $sound);
exit($count('wrong') + $count('wrong_before') > 0 ? 1 : 0);

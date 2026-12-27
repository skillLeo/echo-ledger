<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Models\ClientAgreementVoice;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Reading\NotRead;
use App\Services\Madad\Voice\VoiceEars;
use App\Services\Madad\Voice\VoiceModel;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/page_browser.php';
require_once __DIR__.'/reading_on.php';

/*
| Somebody speaks about a page after a call (docs/MADAD_API.md, AG-08b), without a microphone, an engine or a model: the bytes are
| made up, and what two engines hear and where the model points is said here. Invented people and words only.
*/

/** Begins as a recording of a browser does. */
const VOICE_BYTES = "\x1A\x45\xDF\xA3 made up, and nobody speaks in it";

/** What the pretend engines hear, the pretend model points at, and how often each was asked. */
final class PretendVoice
{
    /** @var array{0: string, 1: string}|Throwable|Closure|null null: there were no two */
    public array|Throwable|Closure|null $hears = ['', ''];

    /** @var list<array<string, mixed>>|Throwable|Closure */
    public array|Throwable|Closure $points = [];

    public string $question = '';

    public bool $areThere = true;

    /** How long the sound is; null: it is none. */
    public ?float $seconds = 14.0;

    /** @var list<string> what the sound tool was told */
    public array $told = [];

    public int $heard = 0;

    public int $asked = 0;

    /** Files with sound in plain bytes that the engines were given. */
    public array $given = [];
}

/** Everything that "Say it" needs is there, and hears [$first] and [$second]. */
function voiceOn(string $first = '', ?string $second = null, array $points = [], string $question = ''): PretendVoice
{
    readingOn();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'made-up-key-of-a-test');
    $says = new PretendVoice;
    [$says->hears, $says->points, $says->question] = [[$first, $second ?? $first], $points, $question];
    app()->instance(AudioPrep::class, new AudioPrep(app(SettingsRepository::class), function (array $args) use ($says): array {
        $says->told = $args;
        if ($says->seconds === null) {
            throw new RuntimeException('ffmpeg failed: '.VOICE_BYTES);
        }
        file_put_contents((string) end($args), str_repeat("\0", 44 + (int) ($says->seconds * 32_000)));

        return [0, ''];
    }));
    app()->instance(VoiceEars::class, new class($says) extends VoiceEars
    {
        public function __construct(private readonly PretendVoice $says) {}

        public function areThere(int $workspaceId, int $userId): bool
        {
            return $this->says->areThere;
        }

        public function hear(string $wav, float $seconds, int $workspaceId, int $userId, Closure $paid): ?array
        {
            $this->says->heard++;
            $this->says->given[] = $wav;
            $hears = $this->says->hears instanceof Closure ? ($this->says->hears)() : $this->says->hears;
            if ($hears instanceof Throwable) {
                throw $hears;
            }
            $paid(SttProviderKey::Groq, (int) ($seconds * 1000));
            $paid(SttProviderKey::Soniox, (int) ($seconds * 1000));

            return $hears;
        }
    });
    app()->instance(VoiceModel::class, new class($says) implements VoiceModel
    {
        public function __construct(private readonly PretendVoice $says) {}

        public function isOpen(): bool
        {
            return true;
        }

        public function point(Page $page, string $reader, string $words, string $lang, Closure $pay): array
        {
            $this->says->asked++;
            $points = $this->says->points instanceof Closure ? ($this->says->points)() : $this->says->points;
            if ($points instanceof Throwable) {
                throw $points;
            }
            $pay(['input_tokens' => 900, 'output_tokens' => 2000, 'model' => 'claude-sonnet-5-6'], static fn (): array => ['input_tokens' => 800, 'output_tokens' => 300, 'model' => 'claude-sonnet-5-6']);

            return ['points' => $points, 'question' => $this->says->question];
        }
    });

    return $says;
}

/** A point as the model gives it. */
function voiceAt(string $line, string $words, array $with = []): array
{
    return [...['line' => $line, 'do' => $line === '' ? 'add' : 'change', 'words' => $words, 'about' => '', 'why' => 'want', 'needs' => [], 'group' => '', 'who' => ''], ...$with];
}

/** The recorder, as somebody finds it who presses "Say it" on their list. */
function voicePress(string $token): TestResponse
{
    return pageTap($token, pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk(), 'do', 'say:')->assertOk();
}

/** What the script of the recorder does with the sound. */
function voiceUp(string $token, TestResponse $page, string $bytes = VOICE_BYTES, array $headers = [], array $cookies = []): TestResponse
{
    $form = pageForm($page);

    return test()->call('POST', "/m/a/{$token}/voice", [], $cookies, [], test()->transformHeadersToServerVars(['Content-Type' => 'application/octet-stream', 'Upload-Code' => $form['code'], 'Upload-Page' => $form['fingerprint'],
        'Upload-Chunk-Sha256' => hash('sha256', $bytes), ...$headers]), $bytes);
}

/** And then: the form goes on with its id. */
function voiceHear(string $token, TestResponse $page, string $id): TestResponse
{
    $form = pageDocument($page)->getElementById('page');
    $sent = [];
    foreach ($form->querySelectorAll('input[type="hidden"]') as $field) {
        $sent[$field->getAttribute('name')] = $field->getAttribute('value');
    }

    return test()->call('POST', "/m/a/{$token}/voice?lang=en", [...$sent, 'do' => 'hear:'.$id]);
}

/** Somebody speaks and sees what Madad understood. */
function voiceSpoken(string $token): TestResponse
{
    $page = voicePress($token);

    return voiceHear($token, $page, voiceUp($token, $page)->assertOk()->json('id'));
}

/** Nothing they say goes into the list by itself: presses the only button of each question until none is left. */
function voiceTapped(string $token, TestResponse $page): TestResponse
{
    for ($n = 0; $n < 20 && preg_match('/value="(pick:p[0-9]+:)a"/', (string) $page->assertOk()->getContent(), $found) === 1; $n++) {
        expect(pageHas($page, 'do', $found[1].'b'))->toBeFalse()->and(pageHas($page, 'answer', 'changes'))->toBeFalse();
        $page = pageTap($token, $page, 'do', $found[1].'a');
    }
    expect($n)->toBeGreaterThan(0);

    return $page->assertOk();
}

function voiceRow(): ?ClientAgreementVoice
{
    return ClientAgreementVoice::acrossPeople()->orderByDesc('id')->first();
}

function voiceBusy(): NotRead
{
    return new NotRead('busy', later: true);
}

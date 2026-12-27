<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Plan;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\InterfaceFlags;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\NameWriter;
use App\Services\Madad\Pack\SentenceWriter;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/pack_world.php';
require_once __DIR__.'/open_engines.php';

/*
| The sentences before a call: a model that writes what it is told to, for the story of pack_world. Its page shows three points:
| 0 the website for 5,000 riyals plus tax, agreed; 1 the logo payment they promised by 27 December; 2 the first payment of 50%
| we offered. Nobody asks a real model.
*/

/** Remembers what it was asked. */
final class PretendSentenceWriter extends SentenceWriter
{
    /** @var list<list<array{topic: array<string, string>, fact: string}>> what went out, question by question */
    public array $asked = [];

    /** @param  Closure(int): list<array<string, mixed>>  $says  gets how many questions there were, with this one */
    public function __construct(public Closure $says) {}

    public function write(array $points, string $model, int $timeoutMs): array
    {
        $this->asked[] = array_map(static fn ($point): array => $point->sent(), $points);

        return ['sentences' => ($this->says)(count($this->asked)), 'input_tokens' => 1500, 'output_tokens' => 900, 'model' => $model];
    }
}

/** The page also has names written in other letters (NameWriter). Nobody is asked for that here either. */
final class SilentNameWriter extends NameWriter
{
    public function __construct() {}

    public function write(array $names, int $timeoutMs): array
    {
        return ['names' => [], 'input_tokens' => 0, 'output_tokens' => 0];
    }
}

/** A question that no stand-in caught goes to a door of this computer that is shut, never to the company. */
function nobodyIsReached(): void
{
    putenv('ANTHROPIC_BASE_URL=http://127.0.0.1:1');
}

/** As it was before the test. */
function everybodyIsReached(): void
{
    putenv('ANTHROPIC_BASE_URL');
}

/** One right sentence for each point of the story. */
const SENTENCES = [
    ['n' => 0, 'en' => 'We agreed on 5,000 riyals plus tax for the website, is that still right?', 'ar' => 'اتفقنا على 5,000 ريال زائد الضريبة للموقع، هل ما زال هذا صحيحًا؟', 'ur' => 'ہم نے ویب سائٹ کے لیے 5,000 ریال پلس ٹیکس طے کیے تھے، کیا یہ اب بھی ٹھیک ہے؟'],
    ['n' => 1, 'en' => 'Will the logo payment come by 27 December?', 'ar' => 'هل ستصل دفعة الشعار قبل 27 ديسمبر؟', 'ur' => 'کیا لوگو کی ادائیگی 27 دسمبر تک آ جائے گی؟'],
    ['n' => 2, 'en' => 'What do you think about the first payment of 50%?', 'ar' => 'ما رأيك في الدفعة الأولى بنسبة 50%؟', 'ur' => '50% کی پہلی ادائیگی کے بارے میں آپ کی کیا رائے ہے؟'],
];

/** @param  list<array<string, mixed>>|Closure(int): list<array<string, mixed>>  $says */
function sentenceWriter(array|Closure $says = SENTENCES): PretendSentenceWriter
{
    openEngines();
    app(CallSwitch::class)->row()['at'] === null && app(CallSwitch::class)->set(true, 0);
    app(CredentialVault::class)->put('anthropic', 'api_key', 'pretend-key-for-the-server');
    app(AiSteps::class)->set('before_call', true, 20000, 3, 30, 1);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_CHECK, true, 0, [], [], 'everyone');
    app()->instance(NameWriter::class, new SilentNameWriter);
    app()->instance(SentenceWriter::class, $writer = new PretendSentenceWriter($says instanceof Closure ? $says : static fn (): array => $says));

    return $writer;
}

/** Whoever keeps [$file] is on [$plan]: calls with captions come with Pro. The month's AI money of the plan is ten dollars. */
function sentencePlan(Client $file, string $plan = 'pro'): void
{
    Plan::query()->where('key', $plan)->update(['ai_credits_usd' => 10]);
    Workspace::query()->whereKey($file->workspace_id)->update(['plan_id' => Plan::query()->where('key', $plan)->value('id'), 'plan_expires_at' => null]);
    app(Entitlements::class)->forget();
}

/**
 * The story of pack_world for somebody who may have sentences.
 *
 * @return array{user: User, file: Client, calls: array<string, mixed>, topics: array<string, mixed>, facts: array<string, mixed>, rules: array<string, string>}
 */
function sentenceStory(): array
{
    $story = packStory();
    sentencePlan($story['file']);

    return $story;
}

/** @return array{state: string, items: list<array{id: string, lang: string, text: string, meaning: array<string, string>}>} what the page of [$file] says now */
function sentencesOf(Client $file): array
{
    return BeforeCall::of($file->fresh())['sentences'];
}

/** The page is opened, its question is asked behind it (at once: the queue of the tests runs in the request), and it is looked at again. */
function sentencesAfter(Client $file): array
{
    sentencesOf($file);

    return sentencesOf($file);
}

/** @return list<string> */
function sentenceTexts(array $sentences): array
{
    return array_column($sentences['items'], 'text');
}

/** How many questions of [$file] stand in the usage of its person. */
function sentencesPaid(Client $file): int
{
    return UsageLedgerEntry::query()->withoutGlobalScopes()->where(['client_id' => $file->id, 'use_case' => 'client_call_sentences'])->count();
}

/** What the table keeps of [$file], nothing decrypted. */
function sentenceRows(Client $file): array
{
    return DB::table('client_sentences')->where('client_id', $file->id)->orderBy('id')->get()->all();
}

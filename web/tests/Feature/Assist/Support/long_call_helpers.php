<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Device;
use App\Services\Assist\AssistAskAi;
use App\Services\Assist\AssistReportAi;

/*
 * Made-up calls of hours, as fast as people talk (letters a minute with spaces: English 845, Urdu 720, Arabic 585; 12.5
 * lines a minute), in which a price, a date and a "not" are said one time only, in the middle. And an AI that knows
 * nothing but the lines it is given.
 */

/** What is said in the middle alone, by the other side and in no question: [the price, the date, the "not"]. */
const LONG_CALL_MIDDLE = [
    'en' => ['For the whole job we agree on 4,700 dollars.', 'The work begins on the 14th of March.', 'We do not pay for the delivery.'],
    'ur' => ['پورے کام کے لیے ہم 4,700 ڈالر پر متفق ہیں۔', 'کام 14 مارچ کو شروع ہوگا۔', 'ڈیلیوری کے پیسے ہم نہیں دیں گے۔'],
    'ar' => ['نتفق على 4,700 دولار للعمل كله.', 'يبدأ العمل يوم 14 مارس.', 'لن ندفع ثمن التوصيل.'],
];

/** The words the rest of the call is made of: no price, no date, no "not". */
const LONG_CALL_WORDS = [
    'en' => ['the', 'team', 'looked', 'at', 'screens', 'and', 'people', 'like', 'this', 'colour', 'because', 'it', 'feels', 'warm', 'while', 'reading', 'long', 'pages', 'with', 'many', 'pictures'],
    'ur' => ['ہماری', 'ٹیم', 'نے', 'صفحے', 'دیکھے', 'اور', 'لوگوں', 'کو', 'یہ', 'رنگ', 'اچھا', 'لگا', 'کیونکہ', 'پڑھنے', 'میں', 'آسانی', 'رہتی', 'ہے', 'تصویریں', 'بھی', 'صاف', 'ہیں'],
    'ar' => ['فريقنا', 'شاهد', 'الصفحات', 'وأعجب', 'الناس', 'هذا', 'اللون', 'لأنه', 'مريح', 'عند', 'القراءة', 'والصور', 'واضحة', 'كذلك', 'في', 'كل', 'مكان'],
];

/**
 * The lines of a call of [$minutes].
 *
 * @return list<array{channel: string, start_ms: int, end_ms: int, text: string, is_question: bool}>
 */
function longCallLines(string $language, int $minutes): array
{
    $letters = (int) round(['en' => 845, 'ur' => 720, 'ar' => 585][$language] / 12.5);
    $words = LONG_CALL_WORDS[$language];
    $count = (int) ($minutes * 12.5);
    $middle = intdiv($count, 2);
    $lines = [];
    for ($i = 0, $w = 0; $i < $count; $i++) {
        $text = '';
        while (mb_strlen($text) < $letters - 3) {
            $text .= ($text === '' ? '' : ' ').$words[($w++ * 7 + $i) % count($words)];
        }
        // The other side asks about 47 times an hour, never in the minute in the middle.
        $isQuestion = $i % 16 === 0 && abs($i - $middle) > 12;
        $lines[] = ['channel' => $i % 2 === 0 ? 'other' : 'me', 'start_ms' => $i * 4800, 'end_ms' => $i * 4800 + 4600, 'text' => $text, 'is_question' => $isQuestion];
    }
    foreach (LONG_CALL_MIDDLE[$language] as $n => $said) {
        $lines[$middle + 2 * $n] = ['channel' => 'other', 'is_question' => false, 'text' => $said] + $lines[$middle + 2 * $n];
    }

    return $lines;
}

/** An ended Live Assist session of [$device]'s person with those lines. */
function longCallSession(Device $device, string $language, int $minutes): AssistSession
{
    $session = AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'mode' => 'fast', 'plan' => 'pro', 'practice' => false, 'platform' => 'android', 'status' => 'active', 'started_at' => now()->subMinutes($minutes)]);
    foreach (longCallLines($language, $minutes) as $i => $line) {
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => "l{$i}", 'language' => $language, ...$line]);
    }
    AssistSessionController::close($session, now());

    return $session->fresh();
}

/** The lines of [$given] that say what was said in the middle alone; what the AI makes of it when it finds none. */
function longCallFinds(array $given, string $language): array
{
    return array_values(array_filter($given, fn (string $line): bool => array_filter(LONG_CALL_MIDDLE[$language], fn (string $said): bool => str_contains($line, $said)) !== []));
}

/** The report's AI: its summary is what it finds of the middle in the lines it is given, or that there was nothing. */
function longCallReportAi(string $language): object
{
    $fake = new class($language) implements AssistReportAi
    {
        /** @var list<array<string, mixed>> */
        public array $inputs = [];

        public function __construct(private readonly string $language) {}

        public function promptText(array $input): string
        {
            return (string) json_encode($input, JSON_UNESCAPED_UNICODE);
        }

        public function write(array $input): array
        {
            $this->inputs[] = $input;
            $found = longCallFinds($input['transcript'], $this->language);

            return ['data' => ['summary' => $found === [] ? 'No price was agreed.' : implode("\n", $found)], 'model' => 'claude-sonnet-5-5',
                'tokens' => ['input' => 1000, 'cached' => 0, 'written' => 0, 'output' => 100]];
        }
    };
    app()->instance(AssistReportAi::class, $fake);

    return $fake;
}

/** Ask's AI: it answers with what it finds of the middle in the lines it is given, and names them. */
function longCallAskAi(string $language): object
{
    $fake = new class($language) implements AssistAskAi
    {
        /** @var list<array<string, mixed>> */
        public array $inputs = [];

        public function __construct(private readonly string $language) {}

        public function promptText(array $input): string
        {
            return (string) json_encode($input, JSON_UNESCAPED_UNICODE);
        }

        public function ask(array $input): array
        {
            $this->inputs[] = $input;
            $found = array_filter($input['lines'], fn (array $line): bool => longCallFinds([$line['text']], $this->language) !== []);

            return ['data' => ['answer' => $found === [] ? 'No, you did not.' : implode("\n", array_column($found, 'text')), 'lines' => array_column($found, 'n')],
                'model' => 'claude-haiku-5-5', 'tokens' => ['input' => 1000, 'cached' => 0, 'written' => 0, 'output' => 100]];
        }
    };
    app()->instance(AssistAskAi::class, $fake);

    return $fake;
}

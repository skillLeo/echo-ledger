<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CallNote;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\ClientAi\ClientAi;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\CredentialVault;
use App\Services\Titles\AutoTitles;
use App\Services\Titles\TitleBackfill;
use App\Services\Titles\TitleWriter;
use App\Services\Views\SureWords;
use App\Services\Views\TranscriptViews;
use App\Support\HindiLetters;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Finder\Finder;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

/*
| A title, a notice, a file name and an email's subject have no room for "Check amount": a number that is not clear never
| stands there alone. A project's brief has room, and keeps the sign of the notes it is made from.
*/

uses(InteractsWithDeviceApi::class);

beforeEach(function (): void {
    Queue::fake();
    [$this->device, $token] = $this->enroll(platform: 'android');
    $this->asToken($token);
});

/**
 * A finished recording that says [$lines]; a word in [$unsure] is one the engine was not sure of.
 *
 * @param  list<string>  $lines
 * @param  list<string>  $unsure
 * @param  array<string, mixed>|null  $views  the views as they are kept, without their state
 */
function callThatSays(object $test, array $lines, string $language = 'en', array $unsure = [], ?array $views = null): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => $language, 'status' => 'completed', 'source_app' => 'voice_note', 'title' => null]);
    $segments = [];
    foreach ($lines as $i => $line) {
        $words = array_map(fn (string $w): array => ['text' => $w, 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 500, 'confidence' => in_array($w, $unsure, true) ? 0.2 : 0.95], explode(' ', $line));
        $segments[] = ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900, 'text' => $line, 'words' => $words];
    }
    $final = $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'groq', 'status' => TranscriptStatus::Completed, 'language' => $language,
        'completed_at' => now(), 'text' => 'Me: '.implode("\nMe: ", $lines), 'segments' => $segments]);
    if ($views !== null) {
        $final->forceFill(['meta' => ['views' => ['status' => 'ready', 'fingerprint' => TranscriptViews::fingerprint($final), 'made_at' => now()->toAtomString(), 'model' => 'x', ...$views]]])->save();
    }

    return $final->refresh();
}

/** The automatic title of [$final]'s recording; [$answer] is what the title writer says, null without a key. */
function titleOf(Transcript $final, ?string $answer = null): ?string
{
    if ($answer !== null) {
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    }
    $writer = new class($answer ?? '') implements TitleWriter
    {
        public ?string $read = null;

        public function __construct(private readonly string $answer) {}

        public function title(string $transcript, string $language, bool $roman = false): array
        {
            $this->read = $transcript;

            return ['title' => $this->answer, 'input_tokens' => 300, 'output_tokens' => 20, 'model' => 'claude-haiku-5-5'];
        }
    };
    app()->instance(TitleWriter::class, $writer);
    $session = CaptureSession::query()->findOrFail($final->capture_session_id);
    app(AutoTitles::class)->make($session);
    test()->read = $writer->read;

    return $session->refresh()->title;
}

describe('a title', function (): void {
    it('is never made from a line of the view that has something to check', function (): void {
        $said = ['پندرہ ہزار روپے ایڈوانس', 'کل میٹنگ ہے'];
        $views = fn (array $check): array => ['roman' => ['50,000 rupay advance', 'kal meeting hai'], 'check' => $check];
        $doubt = [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupay', 'at' => [0, 12]]];

        expect(titleOf(callThatSays($this, $said, 'ur', views: $views(['roman' => ['0' => $doubt]]))))->toBe('kal meeting hai')
            // What is wrong in another view is not wrong here.
            ->and(titleOf(callThatSays($this, $said, 'ur', views: $views(['english' => ['0' => $doubt]]))))->toBe('50,000 rupay advance kal meeting hai');
    });

    it('takes the call\'s own words when no line of the view is sure', function (): void {
        $final = callThatSays($this, ['پندرہ ہزار روپے'], 'ur', views: ['roman' => ['50,000 rupay'],
            'check' => ['roman' => ['0' => [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupay', 'at' => [0, 12]]]]]]);

        expect(AutoTitles::romanText($final))->toBe('')->and(titleOf($final))->toBe('پندرہ ہزار روپے');
    });

    it('leaves out a line with a number the engine was not sure of, whole, and keeps an unsure word that is none', function (): void {
        expect(titleOf(callThatSays($this, ['It is not fifteen thousand', 'Send the draft today'], unsure: ['fifteen'])))->toBe('Send the draft today')
            ->and(titleOf(callThatSays($this, ['It is fifteen thousand', 'Send the draft today'], unsure: ['draft'])))->toBe('It is fifteen thousand Send the draft today')
            ->and(titleOf(callThatSays($this, ['It is [unclear] thousand', 'Send the draft'])))->toBe('Send the draft')
            ->and(titleOf(callThatSays($this, ['It is [unclear: fifteen] thousand', 'Send the draft'])))->toBe('Send the draft')
            ->and(titleOf(callThatSays($this, ['[unclear] please send the draft of 15 pages'])))->toBe('please send the draft of 15 pages')
            // Nothing sure was said: no title, and the recording shows its date and its app.
            ->and(titleOf(callThatSays($this, ['It is fifteen thousand'], unsure: ['fifteen'])))->toBeNull();
    });

    it('never ends inside a number', function (): void {
        $final = callThatSays($this, ['We can do all of this for fifteen thousand dirhams']);
        expect(titleOf($final))->toBe('We can do all of this for')
            ->and(titleOf(callThatSays($this, ['We can do it for fifteen thousand dirhams'])))->toBe('We can do it for fifteen thousand dirhams')
            // Two lines side by side are not one number.
            ->and(titleOf(callThatSays($this, ['Bring fifteen', 'thousand things to do'])))->toBe('Bring fifteen');
    });

    it('is the first words when the writer names a number nobody said', function (): void {
        $says = fn (): Transcript => callThatSays($this, ['It is fifteen thousand for the shop']);
        expect(titleOf($says(), 'Shop for 50,000'))->toBe('It is fifteen thousand for the shop')
            ->and(titleOf($says(), 'Shop for 15,000'))->toBe('Shop for 15,000')
            ->and(titleOf($says(), 'The new shop'))->toBe('The new shop')
            // Urdu letters heard, Roman Urdu written.
            ->and(titleOf(callThatSays($this, ['دکان کے لیے پندرہ ہزار روپے'], 'ur'), 'Dukan ke liye 15,000'))->toBe('Dukan ke liye 15,000')
            ->and(titleOf(callThatSays($this, ['دکان کے لیے پندرہ ہزار روپے'], 'ur'), 'Dukan ke liye 50,000'))->toBe('دکان کے لیے پندرہ ہزار روپے')
            ->and(titleOf(callThatSays($this, ['السعر خمستعش ألف ريال'], 'ar'), 'السعر ١٥ ألف ريال'))->toBe('السعر ١٥ ألف ريال')
            ->and(titleOf(callThatSays($this, ['السعر خمستعش ألف ريال'], 'ar'), 'السعر خمسين ألف ريال'))->toBe('السعر خمستعش ألف ريال');
    });

    it('gives the writer only what is sure', function (): void {
        titleOf(callThatSays($this, ['It is fifteen thousand', 'Send the draft today'], unsure: ['fifteen']), 'The draft');
        expect($this->read)->toBe('Send the draft today');
    });

    it('is made the same way for an older recording', function (): void {
        $final = callThatSays($this, ['It is fifteen thousand', 'Send the draft today'], unsure: ['fifteen']);
        app(TitleBackfill::class)->run(false);
        expect(CaptureSession::query()->findOrFail($final->capture_session_id)->title)->toBe('Send the draft today');
    });
});

/*
| A mark on a number word is an unsure number, whatever stands beside it: a word that is often no number ("نو", "دو", "do")
| proves one all the same when a text is checked against its line.
*/
it('sees an unsure number in a mark on a number word alone, in every kind of letters', function (?string $language, string $marked): void {
    foreach (['%s', 'x %s y', 'ہمیں %s پیج چاہیے', '%s، اور کچھ', 'we need %s pages', 'hamein %s bande chahiye'] as $line) {
        expect(SureWords::isSure(sprintf($line, $marked), $language))->toBeFalse(sprintf($line, $marked));
    }
})->with([null, 'ur'])->with(['[?نو]', '[?دو]', '[?سو]', '[?ایک]', '[?نائن]', '[?پانچ ہزار]', '[?پانچ لوگ]', '[?نو،]', '[?नौ]', '[?दो]', '[?९]', '[?9]', '[?۹]', '[?5k]', '[?nau]', '[?do]', '[?saat]', '[?nine]', '[?one]', '[?Five thousand]']);

it('reads a line of a call whose language is not known in each it may be in', function (string $line): void {
    expect(SureWords::isSure($line, null))->toBeFalse();
})->with(['[?sawa] hazar rupay', 'paanch [?so] log', '[?نصف] ألف ريال', 'نريد [?تسع] صفحات']);

it('sees one in an English and an Arabic call too, and none in a word that is no number there', function (): void {
    foreach (['We need [?two] pages', 'We need [?one] page', 'That is [?12] users'] as $line) {
        expect(SureWords::isSure($line, 'en'))->toBeFalse($line);
    }
    expect(SureWords::isSure('نريد [?تسع] صفحات', 'ar'))->toBeFalse()->and(SureWords::isSure('نريد [?واحد] منهم', 'ar'))->toBeFalse()
        // "So" and "do" are a hundred and two only in Urdu.
        ->and(SureWords::isSure('[?So] we need 5 pages', 'en'))->toBeTrue()->and(SureWords::isSure('We [?do] need 5 pages', 'en'))->toBeTrue();
});

it('reads a word by its letters, not by the language the call is noted as', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with(['السعر [?تسعة] آلاف ريال', 'نريد [?تسع] صفحات', 'قیمت [?نو] ہزار ریال ہے', 'ہمیں [?پانچ] پیج چاہیے']);

/*
| Before a lakh an unsure word may have been its number, and behind one the rest of it: "[?so] lakh" may be a hundred lakh.
*/
it('takes a hundred, a thousand, a lakh, a crore or a million beside an unsure word as unsure', function (?string $language, string $size): void {
    foreach (["[?xyz] {$size}", "We pay [?xyz] {$size} dollars", "It is 5 {$size} [?xyz] for the shop", "[?xyz], {$size}", "[unclear] {$size}"] as $line) {
        expect(SureWords::isSure($line, $language))->toBeFalse($line);
    }
})->with([null, 'en', 'ur', 'ar'])->with(['hundred', 'thousand', 'lakh', 'crore', 'million', 'سو', 'ہزار', 'لاکھ', 'کروڑ', 'ملین', 'مئة', 'ألف', 'آلاف', 'مليون']);

it('keeps a line sure whose unsure word stands away from the hundred or the thousand', function (?string $language): void {
    foreach (['It is five thousand dollars for the [?shop]', 'The [?shop] costs five thousand dollars', 'It is five thousand dollars', 'قیمت پانچ ہزار روپے ہے', '[?دکان] کی قیمت پانچ ہزار روپے ہے', 'السعر تسعة آلاف ريال'] as $line) {
        expect(SureWords::isSure($line, $language))->toBeTrue($line);
    }
})->with([null, 'en', 'ur', 'ar']);

it('looks past one joining word between a number and an unsure word', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with([
    'two hundred and [?fitty] dollars', 'It is [?xyz] and thousand dollars', 'paanch hazar aur [?panso] rupay', '[?xyz] aur hazar rupay', 'پانچ ہزار اور [?پنسؤ] روپے', '[?شاید] اور ہزار روپے',
    'خمسة آلاف و[?خمسمسة] ريال', 'خمسة آلاف و [?خمسمسة] ريال', '[?يمكن] وألف ريال', '5 thousand wa [?xyz] riyal', 'twenty and [?fife] dollars', '5 and [?fife] dollars',
    // An Urdu number and an Arabic "and".
    'تين و [?المحل] ريال',
    // The rest of a number stands behind "point" and "minus" too.
    'five point [?sicks] dollars', '5 point [?sicks] dollars', 'خمسة آلاف إلا [?ربغ] ريال',
]);

it('looks past up to two small words between a number and an unsure word', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with([
    'five and a [?haf] dollars', 'five or [?sicks] dollars', 'five to [?sicks] dollars', 'five or a [?sicks] dollars', '5 and an [?ate] dollars', "five \u{200E} and \u{200E} a \u{200E} [?haf] dollars",
    'paanch ya [?chay] hazar', 'paanch ya [?chay] rupay', 'paanch se [?chay] rupay', 'paanch ta [?chay] rupay', 'paanch aur ya [?chay] rupay',
    'پانچ سے [?چھ] ہزار', 'پانچ سے [?چہے] روپے', 'پانچ یا [?چہے] روپے', 'پانچ تا [?چہے] روپے', 'پانچ اور یا [?چہے] روپے',
    'خمسة أو [?ستة] آلاف', 'خمسة أو [?صتة] ريال', 'خمسة او [?صتة] ريال', 'خمسة إلى [?صتة] ريال', 'خمسة الى [?صتة] ريال', 'خمسة و أو [?صتة] ريال',
    '[?xyz] or a thousand dollars', '[?xyz] to thousand dollars', '[?شاید] یا ہزار روپے', '[?يمكن] أو ألف ريال',
]);

it('looks past no third small word and past no other word', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeTrue($line);
})->with([null, 'en', 'ur', 'ar'])->with(['five or to a [?shop]', 'five dollars or [?sicks]', '[?about] or five thousand dollars', '[?about] a five dollars', 'It is five thousand dollars to [?send]']);

it('looks past signs that nobody sees between a number and an unsure word', function (?string $language, string $sign): void {
    foreach (["[?so]{$sign} lakh rupees", "[?so] {$sign} lakh rupees", "five thousand {$sign} [?draft] dollars", "twenty {$sign} [?fife] dollars", "two hundred {$sign} and {$sign} [?fitty] dollars"] as $line) {
        expect(SureWords::isSure($line, $language))->toBeFalse(bin2hex($sign).' '.$line);
    }
})->with([null, 'en', 'ur', 'ar'])->with(["\u{200B}", "\u{200C}", "\u{200D}", "\u{200E}", "\u{200F}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}", "\u{FEFF}", "\u{00AD}", "\u{200E}\u{2066}", "\u{200E} \u{200F}",
    "\u{061C}", "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{0640}", "\u{202A}\u{202C}", "\u{202B} \u{200F}"]);

it('looks past such a sign alone in Urdu, Arabic and Roman Urdu too', function (?string $language, string $sign): void {
    foreach (["بیس {$sign} [?پانج] روپے", "پانچ ہزار {$sign} اور {$sign} [?پنسؤ] روپے", "عشرين {$sign} [?خمصة] ريال", "[?يمكن] {$sign} ألف ريال", "bees {$sign} [?panj] rupay", "[?shayad] {$sign} lakh rupay"] as $line) {
        expect(SureWords::isSure($line, $language))->toBeFalse(bin2hex($sign).' '.$line);
    }
})->with([null, 'en', 'ur', 'ar'])->with(["\u{061C}", "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{0640}", "\u{202B}\u{202C}"]);

it('looks past a filler between a number and an unsure word', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with([
    'five uh [?sicks] dollars', 'five um [?sicks] dollars', 'five er [?sicks] dollars', 'five, hmm, [?sicks] dollars', '5 uh [?sicks] dollars', 'Five Uh or [?sicks] dollars', 'two hundred and uh [?fitty] dollars', '[?xyz] uh thousand dollars',
    'bees matlab [?panj] rupay', 'bees uh [?panj] rupay', 'paanch hazar matlab aur [?panso] rupay', '[?shayad] matlab lakh rupay',
    'بیس یعنی [?پانج] روپے', 'بیس مطلب [?پانج] روپے', 'بیس اہ [?پانج] روپے', 'بیس آہ [?پانج] روپے', 'پانچ ہزار اور یعنی [?پنسؤ] روپے', '[?شاید] مطلب ہزار روپے', '۵ یعنی [?چہے] روپے',
    'عشرين يعني [?خمصة] ريال', 'عشرين آه [?خمصة] ريال', 'عشرين اه [?خمصة] ريال', 'خمسة آلاف يعني و[?خمسمسة] ريال', '[?يمكن] يعني ألف ريال', '٥ يعني [?صتة] ريال',
    'بجٹ paanch یعنی [?chay] rupay ہے', 'twenty يعني [?fife] dollars',
]);

it('looks past "yani", "uhh" and "umm" too, and past "matlab" and "yani" as Hindi letters give them', function (?string $language, string $line): void {
    $line = HindiLetters::inUrdu($line);
    expect(SureWords::isSure($line, $language))->toBeFalse($line)
        ->and(SureWords::isSure(str_replace(['[?', ']'], '', $line), $language))->toBeTrue($line);
})->with([null, 'en', 'ur', 'ar'])->with([
    'बीस मतलब [?पंज] रुपये', 'बीस यानी [?पंज] रुपये', 'بیس متلب [?پانج] روپے', 'بیس یانی [?پانج] روپے', 'bees yani [?panj] rupay', 'Bees, yani, [?panj] rupay', 'five uhh [?sicks] dollars', 'five umm [?sicks] dollars',
]);

it('looks past no third filler, and past none behind another word', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeTrue($line);
})->with([null, 'en', 'ur', 'ar'])->with(['five uh um er [?shop]', 'five uh or um [?shop]', 'five dollars uh [?sicks]', 'It is five thousand dollars, um, [?send]', '[?about] uh five dollars', 'paanch rupay matlab [?shayad]', 'پانچ روپے یعنی [?شاید]', 'خمسة ريال يعني [?يمكن]']);

it('takes digits with a letter for thousand or million before an unsure word as unsure', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with([
    '5k [?sicks] dollars', '$5k [?xyz]', '10K or [?xyz]', '5m [?xyz]', '5M [?xyz]', '2.5k [?xyz]', '5 k [?xyz]', '5mn [?xyz]', '5bn [?xyz]', '5k-6k [?xyz] dollars', '5k uh [?sicks] dollars', '5k [unclear: xyz] dollars',
    'budget 5k [?panso] rupay', '10k ya [?xyz] rupay', 'بجٹ 5k [?پنسؤ] روپے', '۵k یا [?چہے] روپے', 'السعر 5k [?خمسمسة] ريال', '٥k أو [?صتة] ريال',
]);

it('takes no other letter behind digits for a number, and no such letter alone', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeTrue($line);
})->with([null, 'en', 'ur', 'ar'])->with(['5kg [?xyz]', '5km [?xyz]', '5pm [?xyz]', '5 m [?xyz]', '5 pages, plan k [?xyz]', '[?about] 5k dollars', 'It is 5k dollars for the [?shop]', '5k دکان [?شاید]']);

it('finds the word before a mark behind another reading in Arabic or Urdu letters', function (?string $language): void {
    foreach (['[?abc|شكرا جزيلا جدا والله] we pay you twenty [?fife] dollars', '[?shop|دکان کی ویبسائٹ] ka budget bees [?panj] rupay', '[?شاپ|دکان کا نام] کی قیمت بیس [?پانج] روپے', '[?المحل|الدكان الجديد] بسعر عشرين [?خمصة] ريال'] as $line) {
        expect(SureWords::isSure($line, $language))->toBeFalse($line);
    }
    foreach (['[?abc|شكرا جزيلا جدا والله] the [?shop] is new and we pay you twenty dollars', '[?شاپ|دکان کا نام] کی [?جگہ] اچھی ہے، قیمت بیس روپے'] as $line) {
        expect(SureWords::isSure($line, $language))->toBeTrue($line);
    }
})->with([null, 'en', 'ur', 'ar']);

it('takes every number right before an unsure word as unsure, in words and in digits', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with(['twenty [?fife] dollars', '5 [?luck] rupees', '۵ [?لاخ] روپے', '٥ [?ملبون] ريال', 'بیس [?پانج] روپے', 'عشرين [?خمصة] ريال', 'eleven [unclear] dollars', '2.5 [?luck] rupees', '5,000 [?fife] dollars']);

it('changes nothing for a mark before a number that is no size', function (?string $language): void {
    foreach (['It costs [?about] five thousand dollars', '[?About] 5,000 dollars', '[?about] and five dollars', 'یہ [?تقریبا] پانچ ہزار روپے ہے', '[?shayad] paanch hazar rupay'] as $line) {
        expect(SureWords::isSure($line, $language))->toBeTrue($line);
    }
})->with([null, 'en', 'ur', 'ar']);

it('reads a line with Arabic and Latin letters in the languages of both', function (?string $language, string $line): void {
    expect(SureWords::isSure($line, $language))->toBeFalse($line);
})->with([null, 'en', 'ur', 'ar'])->with(['بجٹ paanch lac [unclear: xyz] rupay ہے', 'بجٹ paanch hazar [?xyz] rupay ہے', 'بجٹ [?paanch] pages ہے', 'السعر nau [?xyz] ريال']);

it('changes nothing for a mark on another word and for a line without a mark', function (string $line): void {
    foreach ([null, 'ur', 'en'] as $language) {
        expect(SureWords::isSure($line, $language))->toBeTrue($line);
    }
})->with(['ہمیں پانچ پیج کی [?ویبسائٹ] چاہیے', '[?no], پانچ پیج نہیں', 'ہمیں نو پیج چاہیے', 'We need 5 pages for the [?shop]', 'We need nine pages', 'Hamein nau pages chahiye']);

it('leaves out every number when the check itself breaks, and logs no word', function (): void {
    expect(SureWords::keepsNumbers('Shop for 15,000', [['no text']], 'en'))->toBeFalse() // @phpstan-ignore argument.type
        ->and(SureWords::keepsNumbers('The new shop', [['no text']], 'en'))->toBeTrue(); // @phpstan-ignore argument.type
});

describe('a brief made from call notes', function (): void {
    /** The brief the AI writes as [$lines] after a call whose notes are [$items]. */
    $brief = function (array $items, array $lines): array {
        $session = $this->makeReadySession($this->device, Fixtures::audio(4000), ['title' => 'Kick-off', 'started_at' => '2026-12-25 10:00:00']);
        $client = Client::factory()->create(['workspace_id' => $session->workspace_id, 'user_id' => $session->user_id]);
        $session->forceFill(['client_id' => $client->id])->save();
        CallNote::query()->withoutGlobalScopes()->create(['workspace_id' => $session->workspace_id, 'client_id' => $client->id, 'capture_session_id' => $session->id, 'status' => 'ready', 'language' => 'en',
            'sections' => ['numbers' => array_map(fn (string $text, bool $verify): array => ['text' => $text, 'verify' => $verify, 'lines' => [0], 'at_ms' => 750_000], array_keys($items), $items)]]);
        app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
        $ai = Mockery::mock(ClientAi::class);
        $ai->shouldReceive('brief')->once()->andReturn(['sections' => ['goal' => $lines[0], 'scope' => array_slice($lines, 1), 'constraints' => [], 'deadlines' => [], 'budget' => [], 'people' => [], 'glossary' => []],
            'input_tokens' => 10, 'output_tokens' => 10, 'model' => 'claude-sonnet-5-5']);
        app()->instance(ClientAi::class, $ai);
        checkNumbers(); // Its sign in a brief is behind this switch.
        $made = app(ClientWorkspace::class)->refreshBrief($client);
        expect($made->status)->toBe('ready');

        return [$made->sections['goal'], ...$made->sections['scope']];
    };

    it('never shows a number without the sign its note has', function () use ($brief): void {
        $long = str_pad('The budget is 50,000 and ', 299, 'very ').'.';
        expect($brief->call($this, ['Budget: 50,000' => true, 'Three pages by 5 March' => false, 'Deposit: 20%' => true], [
            'A shop for 50,000', 'Budget: 50,000 (verify)', 'Budget: fifty thousand', '3 pages by March 5', 'A deposit of 20%', 'Login', $long,
        ]))->toBe([
            'A shop for 50,000 (verify)', 'Budget: 50,000 (verify)', 'Budget: fifty thousand (verify)', '3 pages by March 5', 'A deposit of 20% (verify)', 'Login', mb_substr($long, 0, 291).' (verify)',
        ]);
    });

    it('gives the sign to a number no note has, and none to a number a sure note has', function () use ($brief): void {
        expect($brief->call($this, ['Budget: 50,000' => true, 'He agreed to 70,000' => false], ['A shop', 'They agreed to 70,000', 'Budget: 60,000', 'Call at 12:30', 'Start on Dec 25']))
            // "[12:30]" behind a note is the moment of the call and "Dec 25" its day: nobody named them.
            ->toBe(['A shop', 'They agreed to 70,000', 'Budget: 60,000 (verify)', 'Call at 12:30 (verify)', 'Start on Dec 25 (verify)']);
    });

    it('reads notes in Roman Urdu: the English brief says the same number in its own words', function () use ($brief): void {
        expect($brief->call($this, ['Budget dhai lakh hai' => false, 'Advance pandrah hazar' => false], ['What they do is a shop', 'Budget: 2.5 lakh', 'Advance: 15,000', 'Advance: 50,000']))
            ->toBe(['What they do is a shop', 'Budget: 2.5 lakh', 'Advance: 15,000', 'Advance: 50,000 (verify)']);
    });

    it('gives the sign back to a line made from a note to check, also when a sure note has the same number', function () use ($brief): void {
        $notes = ['Advance 15 thousand' => true, 'He asked for 20 thousand in advance and sends 15 thousand' => false, 'The form opens in a new page' => true, 'The shop opens in March' => false];
        expect($brief->call($this, $notes, ['Advance 15 thousand', 'Asked for 20 thousand in advance, sends 15 thousand', 'The form opens in a new page', 'The shop has a new name']))
            ->toBe(['Advance 15 thousand (verify)', 'Asked for 20 thousand in advance, sends 15 thousand', 'The form opens in a new page (verify)', 'The shop has a new name']);
    });
});

/*
| Every place on the server that reads the words of a call. One of them shows the marks, hands them on, or works with the
| words only (an engine, a search). A new place turns this red: show "Check amount" there, or, where a mark has no room,
| take the words from SureWords. Then write the file here, with what it does.
*/
it('knows every place that reads the words of a call', function (): void {
    $known = [
        'Console/Commands/RomanUrduCheck.php' => 'a check for the owner, in the terminal', 'Console/Commands/ViewsCheck.php' => 'a check for the owner, in the terminal',
        'Filament/Concerns/ImprovesTranscript.php' => 'asks which letters the call has', 'Filament/Infolists/TranscriptPlayerEntry.php' => 'the recording\'s page',
        'Filament/Resources/CaptureSessions/Pages/ViewCaptureSession.php' => 'the recording\'s page', 'Filament/Support/V2CopyForAi.php' => 'the copied text, with its note',
        'Filament/Support/V2RecordingRow.php' => 'a row\'s preview', 'Http/Controllers/Api/TranscriptEditController.php' => 'the line a person edits',
        'Http/Controllers/PublicShareController.php' => 'the share page', 'Http/Resources/LibraryItemResource.php' => 'a row\'s preview', 'Http/Resources/TranscriptResource.php' => 'the transcript for the apps',
        'Models/Transcript.php' => 'the transcript', 'Services/Accounts/AccountExporter.php' => 'the account\'s export', 'Services/Accuracy/AccuracyLab.php' => 'scores of engines',
        'Services/AiExport/AiExportBuilder.php' => 'the export for an AI', 'Services/ClientAi/ClientWorkspace.php' => 'notes and brief, with (verify)', 'Services/ClientAi/PassageSearch.php' => 'passages for Ask',
        'Services/Connector/ConnectorLibrary.php' => 'the connector', 'Services/DoubleCheck.php' => 'a second engine', 'Services/LibrarySearch.php' => 'the search', 'Services/Screens/MeetingPack.php' => 'the meeting pack',
        'Services/Madad/Agreed/Draft/PageMaker.php' => 'makes a draft that only its owner sees: a value comes from a fact that the gates let through, and one in doubt asks',
        'Services/Madad/Reading/CallReader.php' => 'reads a call for facts: its lines say what is unsure, and the gates take no value from that',
        'Services/Madad/Reading/ReadForFacts.php' => 'asks which voices the call has, and no word',
        'Services/RiyalWords.php' => 'mends riyals in the engine\'s own words before they are saved, no translated line',
        'Services/Sharing/Teammates.php' => 'a copy for a teammate', 'Services/Sharing/WhatsAppMessage.php' => 'a message a person sends', 'Services/ShortNoteCheck.php' => 'a second engine',
        'Services/TranscriptEditor.php' => 'the editor', 'Services/TranscriptExporter.php' => 'the exports', 'Services/TranscriptStore.php' => 'keeps the transcript', 'Services/Views/SureWords.php' => 'only sure words',
        'Services/Views/TranscriptViews.php' => 'makes the views',
    ];
    $reads = '/textsFor\(|rowPreview\(|previewOf\(|\$[a-zA-Z>-]*(?:[fF]inal|[tT]ranscript)\??->(?:preview\(|text\b|segments\b)/';
    $found = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match($reads, $file->getContents()) === 1) {
            $found[] = str_replace('\\', '/', $file->getRelativePathname());
        }
    }

    expect($found)->toContain('Services/Views/SureWords.php')->and(array_values(array_diff($found, array_keys($known))))->toBe([]);
});

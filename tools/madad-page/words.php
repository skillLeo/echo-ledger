<?php

declare(strict_types=1);

/*
| Words that an owner types on the check page, written in the other language of the page by the real Claude (OwnerWords, ClaudeOtherWords) and
| held against each other by code (TwoLanguages). For measuring; nothing in web/ knows this file. Start it with words.sh.
|   php words.php <folder of the answers> [--most=NUMBER] [--only=en-ar,ur-en] [--server=http://127.0.0.1:…]
| It prints a table and every line with both languages, for somebody who reads them. The lines are invented.
*/

use Anthropic\Client as Company;
use App\Services\ClientAi\ClaudeClientAi;
use App\Services\CredentialVault;
use App\Services\Madad\Agreed\Draft\ClaudeOtherWords;
use App\Services\Madad\Agreed\Draft\OwnerWords;
use App\Services\Madad\Agreed\Draft\PageQuestion;
use App\Services\Madad\AiSteps;
use GuzzleHttp\Client as Http;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http as Web;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

const LINES = [
    ['en' => 'Sends 12 photos of the shop', 'ar' => 'إرسال 12 صورة للمحل', 'ur' => 'دکان کی 12 تصاویر بھیجنا'],
    ['en' => 'At least 5 changes, not unlimited', 'ar' => '5 تعديلات على الأقل، وليست غير محدودة', 'ur' => 'کم از کم 5 تبدیلیاں، لامحدود نہیں'],
    ['en' => 'Open until 5 pm', 'ar' => 'مفتوح حتى الساعة 5 مساءً', 'ur' => 'شام 5 بجے تک کھلا'],
    ['en' => 'Hosting is not in this price', 'ar' => 'الاستضافة غير مشمولة في هذا السعر', 'ur' => 'ہوسٹنگ اس قیمت میں شامل نہیں'],
    ['en' => 'Khalid brings the boxes to Khobar', 'ar' => 'خالد يحضر الصناديق إلى الخبر', 'ur' => 'خالد ڈبے الخبر لائے گا'],
    ['en' => 'Free repair only if it leaks again', 'ar' => 'إصلاح مجاني فقط إذا تسرب مرة أخرى', 'ur' => 'مرمت مفت صرف اگر دوبارہ ٹپکے'],
    ['en' => 'You send the logo before the work starts', 'ar' => 'إرسال الشعار من طرفكم قبل بدء العمل', 'ur' => 'کام شروع ہونے سے پہلے لوگو آپ کی طرف سے'],
    ['en' => '3 pages in 2 languages', 'ar' => '3 صفحات بلغتين', 'ur' => '2 زبانوں میں 3 صفحے'],
    ['en' => 'Up to 80 guests, without dinner', 'ar' => 'حتى 80 ضيفًا، بدون عشاء', 'ur' => 'زیادہ سے زیادہ 80 مہمان، رات کے کھانے کے بغیر'],
    ['en' => 'About 2 hours on WhatsApp each week', 'ar' => 'حوالي ساعتين على واتساب كل أسبوع', 'ur' => 'ہر ہفتے واٹس ایپ پر تقریباً 2 گھنٹے'],
];

const PEOPLE = [['en' => 'Khalid', 'ar' => 'خالد', 'ur' => 'خالد']];

$key = stream_isatty(STDIN) ? '' : trim((string) stream_get_contents(STDIN));
$options = ['most' => '0', 'only' => '', 'server' => ''];
$runs = '';
foreach (array_slice($argv, 1) as $word) {
    if (preg_match('/^--(\w+)=(.*)$/', $word, $found) !== 1) {
        $runs = $word;
    } elseif (isset($options[$found[1]])) {
        $options[$found[1]] = $found[2];
    } else {
        exit("words.php does not know {$word}\n");
    }
}
is_dir($runs) || exit("words.php <folder of the answers> [options]\n");
$options['server'] === '' || preg_match('#^http://127\.0\.0\.1:\d+$#', $options['server']) === 1 || exit("--server is only for this computer.\n");
$root = dirname(__DIR__, 2);

// ---- The product with an empty database in memory --------------------------------------------------------------------

is_file("{$root}/web/bootstrap/cache/config.php") && exit("The settings are kept (config:cache): this program could meet a real database.\n");
foreach (simplexml_load_file("{$root}/web/phpunit.xml")->php->env as $env) {
    [$name, $value] = [(string) $env['name'], (string) $env['value']];
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}
require "{$root}/web/vendor/autoload.php";
$app = require "{$root}/web/bootstrap/app.php";
$app->make(Kernel::class)->bootstrap();
config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:' || exit("This is not the empty database.\n");
config(['madad.open' => true, 'logging.default' => 'null']);
Artisan::call('migrate', ['--force' => true]);
Web::preventStrayRequests();
require "{$root}/web/tests/Feature/Madad/Support/reading_on.php";
readingOn();

/** Why no question goes out any more; it never holds a word of a line or a key. */
final class NoMoreQuestions extends RuntimeException {}

/** The line to the company: every answer is kept, the same question gets the kept one, and the highest cost is never passed. */
final class KeptWords implements ClientInterface
{
    /** What the product is given as its key. The real one is put in its place on the way out, and stands nowhere else. */
    public const NO_KEY = 'no-key-of-anybody';

    public ?string $stopped = null;

    /** @var list<float> */
    public array $seconds = [];

    /** @var resource */
    private $lock;

    public function __construct(private readonly string $folder, private readonly string $key, private readonly float $most, private readonly string $server)
    {
        is_dir($folder) || mkdir($folder, 0o700, true);
        $this->lock = fopen("{$folder}/.lock", 'c') ?: exit("The folder of the answers cannot be written.\n");
        flock($this->lock, LOCK_EX | LOCK_NB) || exit("Another run uses this folder.\n");
    }

    public function spent(): float
    {
        return array_sum(array_map(static fn (string $file): float => json_decode((string) file_get_contents($file), true)['usd'], glob("{$this->folder}/*.json") ?: []));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $body = (string) $request->getBody();
        $file = "{$this->folder}/".substr(hash('sha256', $body), 0, 16).'.json';
        $kept = is_file($file) ? json_decode((string) file_get_contents($file), true) : $this->asked($request, $body, $file);
        if (($kept['answer'] ?? null) === null) {
            throw new NoMoreQuestions($this->stopped ??= 'An earlier answer never came. Its file can be deleted to ask once more.');
        }
        $this->seconds[] = $kept['seconds'];

        return new Response(200, ['Content-Type' => 'application/json'], json_encode($kept['answer'], JSON_THROW_ON_ERROR));
    }

    /** @return array{answer: array<string, mixed>, usd: float, seconds: float} */
    private function asked(RequestInterface $request, string $body, string $file): array
    {
        $this->key !== '' && $this->stopped === null || throw new NoMoreQuestions($this->stopped ??= 'There is no key.');
        $question = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        [$in, $out] = ClaudeClientAi::price($question['model'], intdiv(strlen($body), 3));
        $worst = ((strlen($body) / 3 + 500) * $in + $question['max_tokens'] * $out) / 1e6;
        $spent = $this->spent();
        $spent + $worst <= $this->most || throw new NoMoreQuestions($this->stopped = sprintf('The highest cost is near: US$%.4f of %.2f are spent, and the next question can cost %.4f.', $spent, $this->most, $worst));
        // Until its answer is there it counts with the most it can cost.
        file_put_contents($file, json_encode(['answer' => null, 'usd' => $worst, 'seconds' => 0.0], JSON_THROW_ON_ERROR));
        $at = microtime(true);
        try {
            $reply = (new Http)->send(($this->server === '' ? $request : $request->withUri(new Uri($this->server.$request->getUri()->getPath())))->withHeader('x-api-key', $this->key), ['http_errors' => false, 'timeout' => 60]);
        } catch (Throwable) {
            // The text of the error can hold the request, and that one holds the key.
            throw new NoMoreQuestions($this->stopped = 'The line broke while a question was on its way. It counts with the most it can have cost.');
        }
        $answer = json_decode((string) $reply->getBody(), true);
        if ($reply->getStatusCode() !== 200 || ! is_array($answer)) {
            $reply->getStatusCode() < 500 ? unlink($file) : null;
            throw new NoMoreQuestions($this->stopped = "The company says {$reply->getStatusCode()} (".preg_replace('/\W+/', ' ', (string) ($answer['error']['type'] ?? 'no word why')).').');
        }
        $kept = ['answer' => $answer, 'usd' => ($answer['usage']['input_tokens'] * $in + $answer['usage']['output_tokens'] * $out) / 1e6, 'seconds' => round(microtime(true) - $at, 1)];
        file_put_contents($file, json_encode($kept, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $kept;
    }
}

// ---- All of them ----------------------------------------------------------------------------------------------------

app(CredentialVault::class)->put('anthropic', 'api_key', KeptWords::NO_KEY);
$line = new KeptWords("{$runs}/answers", $key, (float) $options['most'], $options['server']);
unset($key);
$question = new class(app(CredentialVault::class), app(AiSteps::class), $line) extends PageQuestion
{
    public function __construct(CredentialVault $vault, AiSteps $steps, private readonly KeptWords $line)
    {
        parent::__construct($vault, $steps);
    }

    protected function client(string $key): Company
    {
        return new Company(apiKey: $key, requestOptions: ['transporter' => $this->line]);
    }
};
$words = new OwnerWords(new ClaudeOtherWords($question));
$sum = ['lines' => 0, 'by a rule' => 0, 'at the first question' => 0, 'at the second question' => 0, 'one language only' => 0];
foreach ($options['only'] === '' ? ['en-ar', 'ar-en', 'en-ur', 'ur-en', 'ar-ur', 'ur-ar'] : explode(',', $options['only']) as $way) {
    [$from, $to] = explode('-', $way) + ['', ''];
    foreach (LINES as $n => $is) {
        isset($is[$from], $is[$to]) || exit("No such direction: {$way}\n");
        $asked = 0;
        $pay = static function (array $worst, Closure $send) use (&$asked): array {
            $asked++;

            return $send(60_000);
        };
        try {
            $both = $words->inBoth(['text' => [$from => $is[$from], $to => '']], [], [$from, $to], PEOPLE, null, $pay);
        } catch (NoMoreQuestions) {
            break 2;
        }
        $sum['lines']++;
        $sum[match (true) {
            $both === [] => 'one language only', $asked === 0 => 'by a rule', $asked === 1 => 'at the first question', default => 'at the second question'
        }]++;
        printf("%s %2d  %s  |  %s\n", $way, $n + 1, $is[$from], $both['text'][$to] ?? '(did not say the same twice: only the owner\'s words stand)');
    }
}
echo "\n";
foreach ($sum as $what => $count) {
    printf("%4d  %s\n", $count, $what);
}
sort($line->seconds);
printf("US\$%.4f of %.2f; the slowest question took %.1f s%s\n", $line->spent(), (float) $options['most'], $line->seconds === [] ? 0 : end($line->seconds), $line->stopped === null ? '' : ". STOPPED: {$line->stopped}");

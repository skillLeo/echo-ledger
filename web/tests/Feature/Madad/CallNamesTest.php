<?php

declare(strict_types=1);

use Anthropic\Core\Exceptions\APITimeoutException;
use App\Jobs\MakeNameFormsJob;
use App\Models\Client;
use App\Models\Device;
use App\Models\Plan;
use App\Models\UsageLedgerEntry;
use App\Models\User;
use App\Models\Workspace;
use App\Services\CredentialVault;
use App\Services\Entitlements\Entitlements;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\LikelyNames;
use App\Services\Madad\Pack\NameForms;
use App\Services\Madad\Pack\NameWriter;
use App\Services\Madad\Pack\PackNames;
use App\Services\Madad\Pack\SameName;
use App\Services\Madad\ProjectFacts;
use App\Services\Usage\AiResting;
use App\Stt\SttManager;
use GuzzleHttp\Psr7\Request;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The names of a call for both ears (MA-10): which of them an engine is told, in which order and in which letters, and how the
| other two alphabets come to be. All names are invented.
*/

require_once __DIR__.'/Support/pack_world.php';
require_once __DIR__.'/Support/madad_routes.php';
require_once __DIR__.'/Support/call_tickets.php';
require_once __DIR__.'/Support/open_engines.php';

uses(ApiClient::class);

/** A small model that writes what it is told to, and remembers what it was asked. */
final class PretendNameWriter extends NameWriter
{
    /** @var list<list<string>> */
    public array $asked = [];

    /** The company takes nothing of our account. */
    public bool $rests = false;

    /** It takes the question, and no answer comes in time. */
    public bool $late = false;

    /** @param  array<string, array<string, string>>  $knows  by the name as it was typed */
    public function __construct(public array $knows = [], public bool $breaks = false, public bool $silent = false) {}

    public function write(array $names, int $timeoutMs): array
    {
        $this->asked[] = $names;
        if ($this->breaks) {
            throw new RuntimeException('the company is down');
        }
        if ($this->rests) {
            throw new AiResting;
        }
        if ($this->late) {
            throw new APITimeoutException(new Request('POST', 'https://api.anthropic.com'));
        }

        return ['names' => $this->silent ? [] : array_map(fn (string $name): array => $this->knows[$name] ?? [], $names), 'input_tokens' => 1000, 'output_tokens' => 2000];
    }
}

/** Whoever keeps [$file] is on [$plan]. */
function namesPlan(Client $file, string $plan): void
{
    Workspace::query()->whereKey($file->workspace_id)->update(['plan_id' => Plan::query()->where('key', $plan)->value('id'), 'plan_expires_at' => null]);
    app(Entitlements::class)->forget();
}

/** A project with these contacts, and these words in its vocabulary. Its plan has captions. */
function namesFile(array $contacts = [], array $terms = [], ?User $user = null, string $name = 'Harbour Works'): Client
{
    $file = Client::factory()->create(['user_id' => ($user ?? User::factory()->create())->id, 'name' => $name, 'kind' => 'client']);
    foreach ($contacts as $contact) {
        $file->contacts()->create(['name' => $contact]);
    }
    $file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], $terms));
    namesPlan($file, 'pro');

    return $file->refresh();
}

function namesDoor(Client $file): ProjectFacts
{
    return ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $file->user_id);
}

/** @return array<string, mixed> the call pack of [$file], as the relay reads it */
function namesPack(Client $file): array
{
    return json_decode((string) json_encode(CallPack::of($file->refresh())), true);
}

/** @param  array<string, array<string, string>>  $knows */
function namesWriter(array $knows = [], bool $breaks = false): PretendNameWriter
{
    openEngines();
    madadInCallsOn();
    app(AiSteps::class)->set('before_call', true, 20000, 3, 30, 1);
    app()->instance(NameWriter::class, $writer = new PretendNameWriter($knows, $breaks));

    return $writer;
}

/** @return list<string> the names of [$file] as they were typed, the likeliest first */
function namesOrder(Client $file): array
{
    return array_map(PackNames::typed(...), LikelyNames::all($file));
}

/** Different invented words without a number in them. */
function namesMany(int $count, string $start = 'Zu'): array
{
    return array_map(static fn (int $n): string => $start.chr(97 + $n % 26).'mo'.chr(97 + intdiv($n, 26) % 26).'ri', range(0, $count - 1));
}

describe('one name in three alphabets', function (): void {
    it('knows a name again in other letters', function (string $latin, string $arabic): void {
        expect(SameName::is($latin, $arabic))->toBeTrue();
    })->with([
        ['Khalid', 'خالد'], ['Khaled', 'خالد'], ['Ayesha', 'عائشہ'], ['Aisha', 'عائشة'], ['Tariq', 'طارق'], ['Adnan', 'عدنان'], ['Fahad', 'فہد'], ['Layla', 'ليلى'], ['Muhammad', 'محمد'],
        ['Abdul Rahman', 'عبدالرحمن'], ['Abdurrahman', 'عبد الرحمن'], ['Khalid Al Mansoori', 'خالد المنصوري'], ['Mansoori', 'المنصوري'], ['James', 'جيمس'], ['David', 'ڈیوڈ'], ['David', 'ديفيد'],
        ['Omar', 'عمر'], ['Ammar', 'عمار'], ['Karim', 'كريم'], ['Aliya', 'عالیہ'], ['Rania', 'رانية'], ['Taha', 'طه'], ['Fatimah Ali', 'فاطمہ علی'], ['Abdullah Khan', 'عبد اللہ خان'], ['Fathi', 'فتحي'], ['Azhar', 'أزهر'],
        ['Chaudhry', 'چوہدری'], ['Farah', 'فرح'], ['Nooh', 'نوح'], ['Zahid', 'زاہد'], ['Harbor Foods', 'هاربور فودز'], ['Blue Lantern', 'بلو لانترن'], ['Charles', 'تشارلز'], ['Alex', 'أليكس'], ['Hussain', 'حسین'],
    ]);

    it('takes no other name for it', function (string $latin, string $arabic): void {
        expect(SameName::is($latin, $arabic))->toBeFalse();
    })->with([
        ['Hassan', 'حسين'], ['Hussain', 'حسن'], ['Khalid', 'خالدة'], ['Khalid', 'خليل'], ['Salem', 'سليم'], ['Saleem', 'سالم'], ['Rashid', 'رشيد'], ['Ahmed', 'حمد'], ['Hamad', 'أحمد'], ['Noura', 'نور'],
        // Letters alone would take these for one: which vowel is long stands only in the Arabic or Urdu name.
        ['Omar', 'عمار'], ['Umar', 'عمار'], ['Ammar', 'عمر'], ['Amir', 'عمیر'], ['Amir', 'عمر'], ['Karim', 'كرم'], ['Asad', 'اسعد'], ['Muaz', 'معز'], ['Salman', 'سليمان'], ['Yasir', 'يسير'],
        ['Ali', 'عالية'], ['Aly', 'عالیہ'], ['Rania', 'رنا'], ['Hadia', 'هادي'], ['Saliha', 'صالح'], ['Zahid', 'زيد'], ['Zaid', 'زاهد'], ['Talha', 'تالا'],
        ['Tariq', 'تاريخ'], ['Aisha', 'عيسى'], ['Blue Lantern', 'المصباح الأزرق'], ['Khalid', 'Khalid'], ['خالد', 'خالد'], ['Khalid', ''], ['', 'خالد'],
    ]);

    it('mixes up none of the names of the measurements', function (): void {
        $rows = array_filter(file(dirname(base_path()).'/tools/madad-bench/names.tsv', FILE_IGNORE_NEW_LINES) ?: [], static fn (string $row): bool => ! str_starts_with($row, '#'));
        $names = array_map(static fn (string $row): array => array_slice(explode("\t", $row), 3, 3), array_values($rows));
        $wrong = $right = [];
        foreach ($names as $n => [$latin]) {
            foreach ($names as $m => [, $arabic, $urdu]) {
                foreach ([$arabic, $urdu] as $form) {
                    if (SameName::is($latin, $form)) {
                        $n === $m ? $right[] = "{$latin} {$form}" : $wrong[] = "{$latin} {$form}";
                    }
                }
            }
        }
        // The rest goes out as it was typed: "الشارقة" is Sharjah only for somebody who knows it.
        expect($wrong)->toBe([])->and(count($names))->toBeGreaterThan(40)->and(count($right))->toBeGreaterThanOrEqual(2 * count($names) - 2);
    });
});

describe('the other alphabets', function (): void {
    it('asks the small model once for each new name and keeps what is right', function (): void {
        $writer = namesWriter([
            'Khalid' => ['en' => 'Khaled', 'ar' => 'خالد', 'ur' => 'خالد'],
            'Hassan Raza' => ['en' => 'Hassan Raza', 'ar' => 'حسين رضا', 'ur' => 'حسن رضا'],
            'طارق' => ['en' => 'Tariq', 'ar' => 'تارك', 'ur' => 'طارق'],
        ]);
        $file = namesFile(['Khalid', 'Hassan Raza', 'طارق']);
        (new MakeNameFormsJob($file->id))->handle(app(NameForms::class));

        expect($writer->asked)->toBe([['Khalid', 'Hassan Raza', 'طارق']]);
        // What was typed is never replaced, a similar name and a translation are not kept.
        expect(array_map(PackNames::words(...), LikelyNames::all($file)))->toBe([
            ['en' => 'Khalid', 'ar' => 'خالد', 'ur' => 'خالد'],
            ['en' => 'Hassan Raza', 'ur' => 'حسن رضا'],
            ['ar' => 'طارق', 'en' => 'Tariq', 'ur' => 'طارق'],
        ]);
        $paid = UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'name_forms')->sole();
        expect([$paid->client_id, $paid->user_id, $paid->input_tokens, $paid->output_tokens, (float) $paid->cost_usd])->toBe([$file->id, $file->user_id, 1000, 2000, 0.0011]);

        // Nobody is asked again, also not for the names without a form; only the new one.
        app(NameForms::class)->make($file);
        $file->contacts()->create(['name' => 'Bilal']);
        app(NameForms::class)->make($file);
        expect(array_slice($writer->asked, 1))->toBe([['Bilal']]);
    });

    it('gives them to the call pack, and shows them nowhere as something the project knows', function (): void {
        namesWriter(['James Carter' => ['en' => '', 'ar' => 'جيمس كارتر', 'ur' => 'جیمز کارٹر']]);
        ['file' => $file] = packStory();
        $before = namesPack($file);
        app(NameForms::class)->make($file);
        $pack = namesPack($file);

        expect($pack['names'][0])->toBe([...$before['names'][0], 'ar' => 'جيمس كارتر', 'ur' => 'جیمز کارٹر'])
            ->and($pack['topics'])->toBe($before['topics'])
            ->and(namesDoor($file)->nameForms())->toHaveCount(count($before['names']))
            ->and(json_encode(namesDoor($file)->topics()))->not->toContain('name-');
    });

    it('forgets them with the name', function (): void {
        namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد']]);
        $file = namesFile(['Khalid', 'Bilal']);
        app(NameForms::class)->make($file);
        $file->contacts()->where('name', 'Khalid')->delete();

        // At once for every engine, and in the memory with the next look at the page before a call.
        expect(json_encode(LikelyNames::all($file), JSON_UNESCAPED_UNICODE))->not->toContain('Khalid')->not->toContain('خالد');
        app(NameForms::class)->make($file);
        expect(array_keys(namesDoor($file)->nameForms()))->toBe([NameForms::idOf('Bilal')]);
    });

    it('is asked for by the page before a call, behind it, and by no call', function (): void {
        packDoor();
        namesWriter();
        Queue::fake();
        $device = Fx::device();
        $file = Fx::client($device->user, 'Harbour Works');
        $file->forceFill(['workspace_id' => $device->workspace_id])->save();
        $file->contacts()->create(['name' => 'Khalid']);
        $open = fn () => $this->api(Fx::token($device))->getJson("/api/madad/projects/{$file->id}/before")->assertOk();
        $open();
        $open();
        Queue::assertPushed(MakeNameFormsJob::class, 1);

        LikelyNames::all($file);
        namesPack($file);
        Queue::assertPushed(MakeNameFormsJob::class, 1);
        // Everything has a form or was asked about: nothing to do.
        app(NameForms::class)->make($file);
        Cache::flush();
        $open();
        Queue::assertPushed(MakeNameFormsJob::class, 1);
    });

    it('asks nobody while a switch is off', function (Closure $off): void {
        $writer = namesWriter();
        $file = namesFile(['Khalid']);
        $off($file);

        expect(app(NameForms::class)->make($file->refresh()))->toBe(0)->and($writer->asked)->toBe([])->and(namesDoor($file)->nameForms())->toBe([]);
    })->with([
        'all of Madad in calls' => [fn () => app(CallSwitch::class)->set(false, 1)],
        'before a call, in Admin' => [fn () => app(AiSteps::class)->set('before_call', false, 20000, 3, 30, 1)],
        'the money of a question' => [fn () => config(['madad.MM-14b.asks.before_call.models' => []])],
        'the AI of this project' => [fn (Client $file) => $file->update(['ai_notes' => false])],
    ]);

    it('asks nobody for a plan without captions, and what is gone still goes', function (): void {
        $writer = namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد']]);
        $file = namesFile(['Khalid']);
        app(NameForms::class)->make($file);
        $before = count(namesDoor($file)->nameForms());
        $file->contacts()->delete();
        $file->contacts()->create(['name' => 'Nasser']);
        namesPlan($file, 'free');
        $writer->asked = [];

        expect(app(NameForms::class)->make($file->refresh()))->toBe(0)->and($writer->asked)->toBe([])
            ->and(count(namesDoor($file)->nameForms()))->toBe($before - 1);
        Queue::fake();
        NameForms::wanted($file);
        Queue::assertNothingPushed();
        namesPlan($file, 'pro');
        NameForms::wanted($file);
        Queue::assertPushed(MakeNameFormsJob::class, 1);
    });

    it('keeps no number the model wrote beside a name', function (): void {
        expect(NameForms::right('en', 'Khalid', ['ar' => 'خالد ٥٠٠٠', 'ur' => 'خالد 5000']))->toBe([])
            ->and(NameForms::right('en', 'Khalid', ['ar' => 'خالد', 'ur' => 'خالد']))->toBe(['ar' => 'خالد', 'ur' => 'خالد']);
    });

    it('forgets them at night in a project nobody opens any more', function (): void {
        $writer = namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد']]);
        [$file, $other] = [namesFile(['Khalid', 'Bilal']), namesFile(['Khalid'])];
        app(NameForms::class)->make($file);
        app(NameForms::class)->make($other);
        $file->contacts()->where('name', 'Khalid')->delete();
        $writer->asked = [];

        $night = collect(app(Schedule::class)->events())->sole(static fn ($event): bool => $event->description === 'madad-forget-old-names');
        $night->run(app());
        expect(array_keys(namesDoor($file)->nameForms()))->toBe([NameForms::idOf('Bilal')])
            ->and(namesDoor($other)->nameForms())->toHaveCount(1)->and($writer->asked)->toBe([]);
    });

    it('takes a refused or broken answer for none, and asks again the next day', function (): void {
        $writer = namesWriter();
        $file = namesFile(['Khalid']);
        $writer->silent = true;

        expect(app(NameForms::class)->make($file))->toBe(0)->and(namesDoor($file)->nameForms())->toBe([])
            ->and(UsageLedgerEntry::query()->withoutGlobalScopes()->where('use_case', 'name_forms')->count())->toBe(1);
        Queue::fake();
        NameForms::wanted($file);
        Queue::assertNothingPushed();
        $this->travel(25)->hours();
        NameForms::wanted($file);
        Queue::assertPushed(MakeNameFormsJob::class, 1);
    });

    it('asks for all the names of a big project, forty at a time', function (): void {
        $writer = namesWriter();
        $file = namesFile(namesMany(90));
        MakeNameFormsJob::dispatchSync($file->id);

        expect(array_map(count(...), $writer->asked))->toBe([40, 40, 10])->and(array_unique(array_merge(...$writer->asked)))->toHaveCount(90);

        // A question that brings nothing further has no other one behind it, and there is an end in any case.
        $writer->asked = [];
        $file = namesFile(namesMany(90, 'Ko'));
        MakeNameFormsJob::dispatchSync($file->id, 2);
        expect($writer->asked)->toHaveCount(2);
    });

    it('asks nobody again for two contacts that turn out to be one name', function (): void {
        $writer = namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد'], 'خالد' => ['en' => 'Khalid', 'ur' => 'خالد']]);
        $file = namesFile(['Khalid', 'خالد']);
        app(NameForms::class)->make($file);
        app(NameForms::class)->make($file);

        expect($writer->asked)->toHaveCount(1)->and(NameForms::todo($file))->toBe(['new' => [], 'gone' => []])
            ->and(array_map(PackNames::words(...), LikelyNames::all($file)))->toHaveCount(1);
    });

    it('asks three times a day at most about names that got no answer, and again when there is another name or on a new day', function (): void {
        $writer = namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد']]);
        $writer->late = true;
        $file = namesFile(['Khalid']);
        // Somebody opens the page before a call again and again. Each question may be paid.
        $open = function (int $times) use ($file): void {
            foreach (range(1, $times) as $time) {
                rescue(static fn () => NameForms::wanted($file->refresh()), report: false);
                $this->travel(11)->minutes();
            }
        };

        $open(5);
        expect($writer->asked)->toBe(array_fill(0, 3, ['Khalid']));

        $file->contacts()->create(['name' => 'Bilal']);
        $open(5);
        expect(array_slice($writer->asked, 3))->toBe(array_fill(0, 3, ['Khalid', 'Bilal']));

        // What is gone still goes meanwhile.
        $file->contacts()->where('name', 'Bilal')->delete();
        $open(2);
        expect($writer->asked)->toHaveCount(6);

        $this->travel(1)->days();
        $writer->late = false;
        $open(2);
        expect($writer->asked)->toHaveCount(7)->and(array_keys(namesDoor($file)->nameForms()))->toBe([NameForms::idOf('Khalid')]);
    });

    it('asks as often as before when a question cost nothing', function (): void {
        $writer = namesWriter(breaks: true);
        $file = namesFile(['Khalid']);
        foreach (range(1, 5) as $time) {
            rescue(static fn () => NameForms::wanted($file), report: false);
            $this->travel(11)->minutes();
        }

        expect($writer->asked)->toHaveCount(5);
    });

    it('asks again later when the company takes nothing of our account, and no job fails for it', function (): void {
        $writer = namesWriter();
        $file = namesFile(['Khalid']);
        $writer->rests = true;
        expect(app(NameForms::class)->make($file))->toBe(0)->and($writer->asked)->toHaveCount(1);
        $writer->rests = false;
        expect(app(NameForms::class)->make($file))->toBe(1)->and($writer->asked)->toHaveCount(2);
    });

    it('asks again later when the company was down', function (): void {
        $writer = namesWriter(breaks: true);
        $file = namesFile(['Khalid']);
        expect(fn () => app(NameForms::class)->make($file))->toThrow(RuntimeException::class);
        $writer->breaks = false;

        expect(app(NameForms::class)->make($file))->toBe(1)->and($writer->asked)->toHaveCount(2);
    });
});

describe('which names, and in which order', function (): void {
    it('puts first who is likeliest to be said', function (): void {
        $file = namesFile(['Imran'], ['Falcon Desk', 'Kamran Shah']);
        $file->update(['speaker_names' => ['1' => 'Old Speaker']]);
        packTopic($file, 'nadia', 'person', ['en' => 'Nadia']);
        foreach ([['2026-12-01', 'Older Caller'], ['2026-12-05', 'Zainab'], ['2026-12-10', 'WhatsApp'], ['2026-12-15', 'Bilal']] as [$day, $caller]) {
            packCall($file, "{$day} 10:00:00")->forceFill(['caller_name' => $caller, 'speaker_names' => $caller === 'Bilal' ? ['1' => 'Faisal'] : null])->save();
        }
        $order = ['Imran', 'Bilal', 'Faisal', 'Zainab', 'Nadia', 'Old Speaker', 'Falcon Desk', 'Kamran Shah'];
        expect(namesOrder($file))->toBe($order);

        // Whom an open promise names comes before the others, as soon as not all of them fit.
        $file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], namesMany(120)));
        $call = packCall($file, '2026-11-20 10:00:00');
        packSaid($call, packTopic($file, 'samples', 'promise', ['en' => 'Samples']), 1000, 'I will send them to Kamran Shah next week.', ['value' => ['kind' => 'day', 'value' => 'next week', 'due' => '2026-12-27']]);
        expect(array_slice(namesOrder($file), 0, 6))->toBe(['Imran', 'Bilal', 'Faisal', 'Zainab', 'Kamran Shah', 'Nadia']);
    });

    it('takes no title of a meeting for a person, and nobody from the call of somebody else', function (): void {
        $file = namesFile();
        $called = static fn (string $day, array $what) => packCall($file, "2026-12-{$day} 10:00:00")->forceFill($what)->save();
        $called('05', ['caller_name' => 'Dismissal talk about Omar', 'caller_source' => 'window_title', 'source_app' => 'microsoft_teams', 'speaker_names' => ['1' => 'Faisal']]);
        $called('06', ['caller_name' => 'Push Noura below her price', 'caller_source' => 'calendar', 'source_app' => 'whatsapp']);
        // The window of a chat carries the name of the person.
        $called('07', ['caller_name' => 'Zainab', 'caller_source' => 'window_title', 'source_app' => 'whatsapp']);
        expect(namesOrder($file))->toBe(['Zainab', 'Faisal']);

        $called('08', ['caller_name' => 'Bilal, owes us money', 'caller_source' => 'contacts', 'source_app' => 'phone_call', 'speaker_names' => ['2' => 'Kamran (difficult)']]);
        $called('09', ['caller_name' => 'Stranger', 'caller_source' => 'contacts', 'source_app' => 'phone_call', 'user_id' => User::factory()->create()->id]);
        expect(namesOrder($file))->toBe(['Bilal', 'Kamran', 'Zainab']);
    });

    it('tells nothing of the title of a project', function (string $title): void {
        expect(namesOrder(namesFile(name: $title)))->toBe([])->and(namesOrder(namesFile(['Bilal'], ['Falcon'], name: $title)))->toBe(['Bilal', 'Falcon']);
    })->with([
        'James · Harbour Foods', 'Harbour Foods', 'James (Harbour Foods)', 'Dismissal of Omar', 'Omar - Final Warning', 'Noura · my sister', 'Noura | HR complaint',
        'James · Harbour Foods - pays late, push him hard', 'فصل عمر من العمل', 'خالد · يتأخر في الدفع', 'بلال ۔ پیسے نہیں دیتا',
    ]);

    it('tells no note and no address of a contact', function (): void {
        $file = namesFile(['Bilal, owes us money', 'Khalid - do not trust him', 'Noura <sister>', 'omar.khan@example.com', "Hamza\n Tariq", 'Zainab 0500000000'], ['noura@example.com', 'Falcon', 'www.example.com']);
        expect(namesOrder($file))->toBe(['Bilal', 'Khalid', 'Noura', 'Hamza Tariq', 'Falcon']);

        // And not beside them either, where the vocabulary brings the contacts once more.
        $words = LikelyNames::besides($file, app(SttManager::class)->keytermsFor($file));
        expect(array_column(LikelyNames::heard(LikelyNames::all($file), $words, 'en', 'ar', 9000), 'source'))->toBe(['Bilal', 'Khalid', 'Noura', 'Hamza Tariq', 'Falcon', 'Zainab']);
    });

    it('says one name once, with all its letters', function (): void {
        $file = namesFile(['Khalid', 'خالد', 'KHALID']);
        packTopic($file, 'khalid', 'person', ['en' => 'Khalid', 'ar' => 'خالد']);

        expect(array_map(PackNames::words(...), LikelyNames::all($file)))->toBe([['en' => 'Khalid', 'ar' => 'خالد']]);
    });

    it('keeps two ways to write a name', function (): void {
        namesWriter(['Khalid' => ['ar' => 'خالد'], 'Khaled' => ['ar' => 'خالد']]);
        $file = namesFile(['Khalid', 'Khaled', 'خالد']);
        app(NameForms::class)->make($file);

        expect(array_map(PackNames::words(...), LikelyNames::all($file)))->toBe([['en' => 'Khalid', 'ar' => 'خالد'], ['en' => 'Khaled', 'ar' => 'خالد']]);
    });

    it('tells an engine a name in the letters it hears, and how the captions write it', function (): void {
        $names = [['id' => 'n-1', 'kind' => 'person', 'en' => 'James', 'ar' => 'جيمس', 'ur' => 'جیمز'], ['id' => 'n-2', 'kind' => 'company', 'en' => 'Blue Dunes']];
        $told = static fn (?string $speaks, string $into, int $chars = 9000): array => array_map(static fn (array $term): string => "{$term['source']} > {$term['target']}",
            LikelyNames::heard($names, ['Falcon', 'james'], $speaks, $into, $chars));

        // "james" is in the vocabulary too: he was told in the letters of this side already.
        expect($told('ar', 'ur'))->toBe(['جيمس > جیمز', 'Blue Dunes > Blue Dunes', 'Falcon > Falcon'])
            ->and($told('en', 'ar'))->toBe(['James > جيمس', 'Blue Dunes > Blue Dunes', 'Falcon > Falcon'])
            // Nobody knows yet what is spoken: as it was typed, the other letters last.
            ->and($told(null, 'ur'))->toBe(['James > جیمز', 'Blue Dunes > Blue Dunes', 'Falcon > Falcon', 'جيمس > جیمز', 'جیمز > جیمز'])
            ->and($told('en', 'ar', 14))->toBe(['James > جيمس'])
            // An engine that waits for a number hears it.
            ->and(array_column(LikelyNames::heard([], ['$ave', 'Falcon', '50 percent'], 'en', 'ar', 9000), 'source'))->toBe(['Falcon']);
    });
});

/** Demand D-23: an engine that listens is told names of this project only, and at most a hundred in one request. */
describe('what leaves for an engine', function (): void {
    beforeEach(function (): void {
        madadOpen(base_path('routes/madad'));
        madadFlag(['gt_captions', 'md_window'], true);
        app(CredentialVault::class)->put('soniox', 'api_key', 'ACCOUNT-KEY');
        Http::fake(['api.soniox.com/*' => Http::response(['api_key' => 'STREAM-KEY'], 201)]);
        $this->device = Fx::device();
        $this->device->forceFill(['app_version' => '2.3.0'])->save();
        callChecksFor($this->device, [], 'pro');
        /** The first message for each side of a call with [$file]. */
        $this->context = function (Device $device, ?Client $file): array {
            Cache::flush(); // a person has one translated call at a time: the one before has ended
            $call = Fx::session($device->user, $device, ['status' => 'recording', 'workspace_id' => $device->workspace_id]);
            $answer = $this->api(Fx::token($device))->postJson("/api/madad/calls/{$call->id}/ear1", ['reports_all' => true, 'file_id' => $file?->id,
                'sides' => ['me' => ['language' => 'en', 'chosen' => true, 'into' => 'ar'], 'client' => ['language' => 'ar', 'into' => 'en']]])->assertOk();

            return [$answer->json('grants.0.init_messages.0.context'), $answer->json('grants.1.init_messages.0.context'), $answer->content()];
        };
        $this->file = function (string $marker, int $more = 0): Client {
            $file = Fx::client($this->device->user, "Titlemark {$marker}");
            $file->forceFill(['workspace_id' => $this->device->workspace_id])->save();
            $file->contacts()->create(['name' => $marker]);
            $file->keyterms()->createMany(array_map(static fn (string $term): array => ['term' => $term], $more > 0 ? namesMany($more) : []));

            return $file->refresh();
        };
    });

    it('is never more than a hundred names in one request, the likeliest of them', function (): void {
        [$me, $client, $answer] = ($this->context)($this->device, ($this->file)('Markerone', 260));

        expect($me['terms'])->toHaveCount(100)->and($client['terms'])->toHaveCount(100)
            ->and($me['terms'][0])->toBe('Markerone')
            ->and(array_column($me['translation_terms'], 'source'))->toBe($me['terms'])
            // The answer says that not all of them went.
            ->and(json_decode($answer, true)['names_cut'])->toBeTrue()->and($answer)->not->toContain('Titlemark');
        [, , $answer] = ($this->context)($this->device, ($this->file)('Markertwo'));
        expect($answer)->not->toContain('names_cut');
    });

    it('is never a name of another project', function (): void {
        [$one, $other] = [($this->file)('Markerone'), ($this->file)('Markertwo')];
        namesWriter(['Markertwo' => ['ar' => 'ماركرتو']]);
        app(NameForms::class)->make($other);

        [, , $first] = ($this->context)($this->device, $one);
        [, , $none] = ($this->context)($this->device, null);
        expect($first)->toContain('Markerone')->not->toContain('Titlemark')->not->toContain('Markertwo')->not->toContain('ماركرتو')
            ->and($none)->not->toContain('Markerone')->not->toContain('Markertwo');
    });

    it('carries each side in its own letters', function (): void {
        namesWriter(['Khalid' => ['ar' => 'خالد', 'ur' => 'خالد']]);
        $file = ($this->file)('Khalid');
        app(NameForms::class)->make($file);
        [$me, $client] = ($this->context)($this->device, $file);

        expect($me['translation_terms'][0])->toBe(['source' => 'Khalid', 'target' => 'خالد'])
            ->and($client['translation_terms'][0])->toBe(['source' => 'خالد', 'target' => 'Khalid']);
    });
});

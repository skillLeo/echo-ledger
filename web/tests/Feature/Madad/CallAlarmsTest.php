<?php

declare(strict_types=1);

use App\Services\Madad\CallNumbers;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Support/alarm_mails.php';

/*
| calls:alarm: one mail to the super admins, in three lines, when more than 2 of 100 lines of a language that were sent to be
| translated came back without a translation, or when a clear fact was wrong and had no mark, and one mail when it is over
| (App\Services\Madad\CallAlarms). Counts only.
*/

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2027-03-10 09:00:00', 'UTC'));
    config(['madad.open' => true]);
    $this->admin = Fx::superAdmin(['email' => 'boss@example.test']);
    Fx::user(['email' => 'person@example.test']);
});

/** Lines of [$language] that were sent to be translated, and why some got none. */
function translated(string $language, int $tries, array $none = [], ?Carbon $at = null, string $engine = 'claude-haiku-5-5', string $job = 'translation'): void
{
    CallNumbers::count([['language' => $language, 'engine' => $engine, 'job' => $job, 'tries' => $tries, ...$none]], [], $at ?? now());
}

function unmarked(string $language, int $checked, int $wrong, ?Carbon $at = null): void
{
    CallNumbers::count([], [['language' => $language, 'clear_checked' => $checked, 'clear_wrong' => $wrong]], $at ?? now());
}

/** @return list<string> what is broken, or over, in each mail that went since the last look */
function alarms(object $test): array
{
    static $seen = null;
    $seen ??= new WeakMap;
    $test->artisan('calls:alarm')->assertSuccessful();
    $new = array_slice(alarmMails(), $seen[$test] ?? 0);
    $seen[$test] = count(alarmMails());
    array_map(expectThreeLines(...), $new);

    return array_map(fn (array $mail): string => substr($mail['lines'][0], strlen('What is broken: ')), $new);
}

it('tells the super admins, and nobody else, of a language that loses translations', function (): void {
    $staff = Fx::superAdmin(['email' => 'gone@example.test', 'suspended_at' => now()]);
    translated('ur', 200, ['no_timeout' => 4, 'no_network' => 1]);
    translated('ur', 40, ['no_bad_answer' => 1], engine: 'claude-sonnet-5-6');
    translated('ar-AE', 200, ['no_timeout' => 4]); // 2 of 100: as many as may be

    expect(alarms($this))->toBe(['In calls in Urdu, 6 of 240 lines got no translation.']);
    expect(array_column(alarmMails(), 'to'))->toBe(['boss@example.test'])->and($staff->email)->not->toBe('boss@example.test')
        ->and(implode(' ', alarmMails()[0]['lines']))->toContain('Nothing was switched off.');
});

it('tells at once of one clear fact that was wrong without a mark, each language on its own', function (): void {
    unmarked('ar-AE', 350, 1);
    unmarked('en', 900, 0);
    unmarked('ur', 40, 3);

    expect(alarms($this))->toBe([
        'In calls in Arabic, Emirates, 1 of 350 clear facts were wrong and had no mark.',
        'In calls in Urdu, 3 of 40 clear facts were wrong and had no mark.',
    ]);
});

it('is quiet when nothing is wrong, or too little to say', function (Closure $count): void {
    $count();

    expect(alarms($this))->toBe([]);
})->with([
    'nothing was counted' => [fn () => null],
    'two lines of ten' => [fn () => translated('ur', 10, ['no_timeout' => 2])],
    'exactly 2 of 100' => [fn () => translated('ur', 1000, ['no_timeout' => 20])],
    // The line said something else by then, or the call was over: nobody missed that translation.
    'lines that nobody waited for any more' => [fn () => translated('ur', 100, ['no_other' => 60])],
    'another job of the same company' => [fn () => translated('ur', 100, ['no_timeout' => 60], job: 'answers')],
    'facts that were marked' => [fn () => CallNumbers::count([], [['language' => 'ur', 'marked' => 9, 'question' => 9, 'clear_checked' => 50]], now())],
    'a week that is long over' => [fn () => unmarked('ur', 50, 5, now()->subWeeks(2))],
]);

it('counts the lost ones of those that somebody waited for', function (): void {
    translated('ur', 100, ['no_other' => 60, 'no_auth' => 3]);

    expect(alarms($this))->toBe(['In calls in Urdu, 3 of 40 lines got no translation.']);
});

it('says a thing one time, however much more of it comes, and each language on its own', function (): void {
    unmarked('ur', 100, 1);
    expect(alarms($this))->toHaveCount(1)->and(alarms($this))->toBe([]);

    unmarked('ur', 100, 1);
    $this->travel(1)->hours();
    expect(alarms($this))->toBe([]);
    unmarked('ar', 60, 2);
    expect(alarms($this))->toBe(['In calls in Arabic, 2 of 60 clear facts were wrong and had no mark.']);
    $this->travel(23)->hours();
    expect(alarms($this))->toBe([]);
});

it('is not closed by hand: the numbers of the week stay what they were', function (): void {
    unmarked('ur', 100, 1);
    expect(alarms($this))->toHaveCount(1);
    $this->artisan('echoledger:alarms --done='.explode(':', explode(' ', alarmMails()[0]['subject'])[4])[0])->assertFailed();
    expect(alarms($this))->toBe([]);
});

it('hears of what is counted for last week only after it is over, and says that it is over when both weeks are clean', function (): void {
    $this->travelTo(Carbon::parse('2027-03-14 23:30:00', 'UTC'));
    unmarked('ur', 100, 1);
    expect(alarms($this))->toHaveCount(1);

    $this->travelTo(Carbon::parse('2027-03-15 08:00:00', 'UTC'));
    expect(alarms($this))->toBe([]);
    unmarked('en', 80, 1, Carbon::parse('2027-03-14 23:50:00', 'UTC')); // its call began on Sunday and was compared today
    expect(alarms($this))->toBe(['In calls in English, 1 of 80 clear facts were wrong and had no mark.']);
    // The week goes on where it was: what was told of Urdu as this week is not told once more as the week before.
    foreach (range(1, 6) as $_) {
        $this->travel(1)->days();
        expect(alarms($this))->toBe([]);
    }

    $this->travelTo(Carbon::parse('2027-03-22 08:00:00', 'UTC'));
    expect(alarms($this))->toEqualCanonicalizing([
        'Nothing any more. It was: In calls in Urdu, 1 of 100 clear facts were wrong and had no mark.',
        'Nothing any more. It was: In calls in English, 1 of 80 clear facts were wrong and had no mark.',
    ])->and(alarms($this))->toBe([]);
});

it('says so when the mail could not go, and tries again', function (): void {
    unmarked('ur', 100, 1);
    $down = true;
    Event::listen(MessageSending::class, function () use (&$down): void {
        if ($down) {
            throw new RuntimeException('no mail server');
        }
    });
    $this->artisan('calls:alarm')->assertFailed();
    expect(alarmMails())->toBe([]);

    $down = false;
    $this->travel(1)->hours();
    expect(alarms($this))->toHaveCount(1);
});

it('leaves it to the other one when two run at the same moment', function (): void {
    unmarked('ur', 100, 1);
    $other = Cache::lock('call-alarms', 60);
    expect($other->get())->toBeTrue()->and(alarms($this))->toBe([]);
    $other->release();
    expect(alarms($this))->toHaveCount(1);
});

it('does nothing while the door is closed', function (): void {
    unmarked('ur', 100, 5);
    config(['madad.open' => false]);
    alarmMails(); // the first look at the mailer reads the mail settings: that question is the test's own
    DB::enableQueryLog();
    expect(alarms($this))->toBe([])->and(DB::getQueryLog())->toBe([]);
    DB::disableQueryLog();

    config(['madad.open' => true]);
    expect(alarms($this))->toHaveCount(1);
});

it('runs every hour', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'calls:alarm'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('25 * * * *')->and($event->withoutOverlapping)->toBeTrue();
});

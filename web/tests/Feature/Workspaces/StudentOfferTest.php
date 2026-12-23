<?php

declare(strict_types=1);

use App\Exceptions\ApiError;
use App\Filament\Admin\Pages\SignUpSettings;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Upgrade\ChoosePlan;
use App\Filament\Support\SettingsContext;
use App\Mail\StudentEmailMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\UpgradeRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Entitlements\StudentOffer;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\SettingsRepository;
use App\Support\Api\AccountRules;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| PR-H06: the student offer. A person adds a university email (.edu, .edu.XX, .ac.XX or a domain staff added), opens
| the link we send there, and then sees 30% off Pro wherever Pro's price shows; a request for Pro is priced with it.
| One university address counts for one account. Card checkout's hook (StudentOffer::checkout) names the discount.
*/

uses(ApiClient::class);

beforeEach(function () {
    $this->provesOnSignIn = true; // admin changes ask Confirm it's you (Admin/AdminProofTest)
    Mail::fake();
    Plan::query()->where('key', 'pro')->update(['on_offer' => true, 'price_pkr' => 2999]);
    Filament::setCurrentPanel('app');
    $this->student = Fx::user(['name' => 'Ali Raza', 'consent_seen_at' => now()]);
    Workspace::query()->whereKey($this->student->current_workspace_id)->update(['plan_id' => Plan::free()->id]);
});

afterEach(fn () => Carbon::setTestNow());

/** The link of the newest StudentEmailMail to [$to]. */
function studentLink(string $to): string
{
    $url = null;
    Mail::assertQueued(StudentEmailMail::class, function (StudentEmailMail $mail) use ($to, &$url): bool {
        if ($mail->hasTo($to)) {
            $url = $mail->url;
        }

        return true;
    });

    return (string) $url;
}

/** Sends the link to [$email] and opens it as the person would: the page, then its button. */
function confirmStudent(User $user, string $email): void
{
    app(StudentOffer::class)->send($user, $email);
    $link = studentLink(strtolower($email));
    // The link works for the account that asked, signed in.
    test()->actingAs($user->fresh(), 'web');
    test()->get($link)->assertOk()->assertSee('Confirm my university email');
    test()->post($link)->assertOk()->assertSee('You get the student price');
}

it('takes only university addresses: .edu, .edu.XX, .ac.XX and the domains staff add', function (string $email, bool $ok) {
    app(SettingsRepository::class)->set(StudentOffer::DOMAINS_SETTING, ['uni.example']);

    expect(app(StudentOffer::class)->isUniversityEmail($email))->toBe($ok);
})->with([
    ['ali@mit.edu', true],
    ['ali@lums.edu.pk', true],
    ['ali@student.uol.edu.pk', true],
    ['ali@ox.ac.uk', true],
    ['ali@u-tokyo.ac.jp', true],
    ['ali@uni.example', true],
    ['ali@mail.uni.example', true],
    ['ali@gmail.com', false],
    ['ali@edu.pk', false],
    ['ali@education.com', false],
    ['ali@notuni.example', false],
    ['ali@ac.com', false],
    ['not an email', false],
]);

it('sends a link to the university email, and the link page confirms only with its button', function () {
    $this->actingAs($this->student, 'web');
    Livewire::test(EditProfile::class, ['subpage' => 'plan'])
        ->callAction('studentOffer', ['email' => 'Ali@LUMS.edu.pk'])->assertHasNoActionErrors();

    $user = $this->student->fresh();
    expect($user->student_pending_email)->toBe('ali@lums.edu.pk')->and(StudentOffer::status($user))->toBe('pending')
        ->and(AuditEvent::query()->where('event', 'student_email_sent')->exists())->toBeTrue();
    $link = studentLink('ali@lums.edu.pk');
    expect($link)->toContain('/student/confirm/'.$user->id)->not->toContain('lums');

    // Opening the link (a mail scanner does too) only shows the page.
    $this->get($link)->assertOk()->assertSee('Confirm my university email');
    expect(StudentOffer::status($user->fresh()))->toBe('pending');

    $this->post($link)->assertOk()->assertSee('30% off Pro');
    $user = $user->fresh();
    expect(StudentOffer::status($user))->toBe('active')->and($user->student_email)->toBe('ali@lums.edu.pk')
        ->and($user->student_pending_email)->toBeNull()
        ->and(StudentOffer::until($user)?->toDateString())->toBe(now()->addMonths(12)->toDateString())
        ->and(AuditEvent::query()->where('event', 'student_verified')->exists())->toBeTrue();
    // Used once: the link no longer works.
    $this->post($link)->assertStatus(410);
});

it('refuses an address that is not a university one, and too many links', function () {
    $this->actingAs($this->student, 'web');
    Livewire::test(EditProfile::class, ['subpage' => 'plan'])
        ->callAction('studentOffer', ['email' => 'ali@gmail.com'])->assertHasActionErrors(['email']);
    Mail::assertNothingQueued();

    foreach (range(1, StudentOffer::SENDS_PER_HOUR) as $i) {
        app(StudentOffer::class)->send($this->student, "ali{$i}@mit.edu");
    }
    expect(fn () => app(StudentOffer::class)->send($this->student, 'ali9@mit.edu'))->toThrow(ApiError::class, 'Too many tries');
});

it('only works signed, for its own account and the latest address, within 24 hours', function () {
    $this->actingAs($this->student, 'web');
    app(StudentOffer::class)->send($this->student, 'ali@mit.edu');
    $link = studentLink('ali@mit.edu');

    // Tenant isolation: the link for one account does nothing for another, and a changed id breaks the signature.
    $other = Fx::user();
    $this->get(str_replace('/student/confirm/'.$this->student->id, '/student/confirm/'.$other->id, $link))->assertForbidden();
    $this->post(str_replace('/student/confirm/'.$this->student->id, '/student/confirm/'.$other->id, $link))->assertForbidden();
    // Unsigned: refused.
    $this->get(route('student.confirm', ['user' => $this->student->id, 'address' => StudentOffer::digest('ali@mit.edu')]))->assertForbidden();
    expect(StudentOffer::status($other->fresh()))->toBe('none');

    // Another address asked for since: the first link no longer works.
    app(StudentOffer::class)->send($this->student, 'ali@stanford.edu');
    $this->post($link)->assertStatus(410);
    expect(StudentOffer::status($this->student->fresh()))->toBe('pending');

    // Over a day old: refused.
    $fresh = studentLink('ali@stanford.edu');
    Carbon::setTestNow(now()->addHours(25));
    $this->post($fresh)->assertForbidden();
    // A link over its 24 hours is no longer waiting.
    expect(StudentOffer::status($this->student->fresh()))->toBe('none');
});

it('gives one university address to one account', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    $other = Fx::user();

    expect(fn () => app(StudentOffer::class)->send($other, 'ali@mit.edu'))->toThrow(ApiError::class, 'used by another account');
    expect(StudentOffer::status($other->fresh()))->toBe('none');
});

it('shows 30% off Pro on Settings, on Upgrade, and prices the request with it', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    $this->actingAs($this->student->fresh(), 'web');
    SettingsContext::forget();

    $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
    expect($html)->toContain('id="setting-plan.student"')->toContain('data-student-status="active"')->toContain('30% off Pro')
        ->toContain('Rs 2,099 a month')->toContain('<s class="is-muted">Rs 2,999 a month</s>');

    Livewire::test(ChoosePlan::class)->assertSet('plan', 'pro')->assertSee('Student offer: 30% off Pro')->assertSee('Rs 2,099')->assertSee('Student price')
        ->call('submit');
    $request = UpgradeRequest::query()->where('user_id', $this->student->id)->firstOrFail();
    expect($request->amount_due_pkr)->toBe(2099)->and($request->percent)->toBe(30)->and($request->offer)->toBe('student')
        ->and($request->promo_code)->toBeNull()->and($request->amount_due)->toBe('Rs 2,099 a month');
});

it('keeps the full price for a plan the offer is not for, and without a confirmed address', function () {
    $plain = app(UpgradeRequests::class)->create($this->student, (int) $this->student->current_workspace_id, 'pro', null);
    expect($plain->amount_due_pkr)->toBe(2999)->and($plain->offer)->toBeNull();
    $plain->forceFill(['status' => UpgradeRequest::DECLINED, 'cancelled_at' => now()])->save();

    confirmStudent($this->student, 'ali@mit.edu');
    Plan::query()->where('key', 'business')->update(['on_offer' => true, 'price_pkr' => 12499]);
    $business = app(UpgradeRequests::class)->create($this->student->fresh(), (int) $this->student->current_workspace_id, 'business', null);
    expect($business->amount_due_pkr)->toBe(12499)->and($business->offer)->toBeNull();
});

it('ends after 12 months, and can be removed', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    Carbon::setTestNow(now()->addMonths(12)->addDay());
    expect(StudentOffer::status($this->student->fresh()))->toBe('expired')
        ->and(StudentOffer::percentFor($this->student->fresh(), Plan::query()->where('key', 'pro')->firstOrFail()))->toBe(0);
    Carbon::setTestNow();

    $this->actingAs($this->student->fresh(), 'web');
    Livewire::test(EditProfile::class, ['subpage' => 'plan'])->callAction('removeStudentOffer');
    expect(StudentOffer::status($this->student->fresh()))->toBe('none')
        ->and(AuditEvent::query()->where('event', 'student_removed')->exists())->toBeTrue();
});

it('names the discount card checkout applies (the Paddle hook)', function () {
    config(['echoledger.site.student_offer.paddle_discount_id' => 'dsc_student30']);
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    expect(StudentOffer::checkout($this->student, $pro))->toBeNull();

    confirmStudent($this->student, 'ali@mit.edu');
    expect(StudentOffer::checkout($this->student->fresh(), $pro))->toBe(['offer' => 'student', 'percent' => 30, 'paddle_discount_id' => 'dsc_student30']);
});

it('tells the apps whether the person has it', function () {
    $device = Fx::device($this->student);
    $offer = $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()->json('student_offer');
    expect($offer)->toMatchArray(['status' => 'none', 'percent' => 30, 'plan' => 'pro', 'email' => null]);

    confirmStudent($this->student, 'ali@mit.edu');
    $offer = $this->api(Fx::token($device))->getJson('/api/me/entitlements')->assertOk()->json('student_offer');
    expect($offer['status'])->toBe('active')->and($offer['email'])->toBe('a…@mit.edu')->and($offer['until'])->not->toBeNull();
});

it('is hidden while the offer is off', function () {
    config(['echoledger.site.student_offer.live' => false]);
    $this->actingAs($this->student, 'web');

    expect((string) $this->get(EditProfile::settingsUrl('plan'))->getContent())->not->toContain('setting-plan.student');
});

it('reads its link page in the person\'s language', function () {
    $this->student->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    app(StudentOffer::class)->send($this->student->fresh(), 'ali@mit.edu');

    $this->actingAs($this->student->fresh(), 'web');
    $this->get(studentLink('ali@mit.edu'))->assertOk()->assertSee('dir="rtl"', false)->assertSee('lang="ur"', false);
});

it('lets staff add university domains and see who has the student price', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    $other = Fx::user();
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');

    Livewire::test(SignUpSettings::class)->set('data.student_domains', ['@Uni.Example', 'bad domain'])->call('save');
    expect(app(StudentOffer::class)->extraDomains())->toBe(['uni.example']);

    Livewire::test(ListCustomers::class)->filterTable('student', 'active')
        ->assertCanSeeTableRecords([$this->student])->assertCanNotSeeTableRecords([$other]);
});

it('keeps the university address in one form: lower case, without its plus part, for storing and for one account each', function () {
    app(StudentOffer::class)->send($this->student, '  Ali+Offer@MIT.edu ');
    expect($this->student->fresh()->student_pending_email)->toBe('ali@mit.edu');
    $this->actingAs($this->student->fresh(), 'web');
    $this->post(studentLink('ali+offer@mit.edu'))->assertOk();
    expect($this->student->fresh()->student_email)->toBe('ali@mit.edu');

    $other = Fx::user();
    expect(fn () => app(StudentOffer::class)->send($other, 'ALI+second@mit.edu'))->toThrow(ApiError::class, 'used by another account');
});

it('takes only known academic zones, not any edu or ac before a country code', function (string $email, bool $ok) {
    expect(app(StudentOffer::class)->isUniversityEmail($email))->toBe($ok);
})->with([
    ['ali@lums.edu.pk', true],
    ['ali@iitb.ac.in', true],
    ['ali@unimelb.edu.au', true],
    ['ali@made-up.ac.zz', false],
    ['ali@made-up.edu.qq', false],
    ['ali@something.ac.xy', false],
]);

it('lets one address be confirmed by one account even when two confirm at the same time', function () {
    $other = Fx::user();
    // Both have a link waiting for the same address (made before either was confirmed).
    $this->student->forceFill(['student_pending_email' => 'ali@mit.edu', 'student_sent_at' => now()])->save();
    $other->forceFill(['student_pending_email' => 'ali@mit.edu', 'student_sent_at' => now()])->save();

    expect(app(StudentOffer::class)->confirm($this->student, StudentOffer::digest('ali@mit.edu')))->toBe('confirmed')
        ->and(app(StudentOffer::class)->confirm($other, StudentOffer::digest('ali@mit.edu')))->toBe('in_use');
    // The database itself refuses a second account with the address.
    expect(fn () => $other->forceFill(['student_email' => 'ali@mit.edu', 'student_verified_at' => now()])->save())
        ->toThrow(UniqueConstraintViolationException::class);
});

it('frees an address whose offer ended for another account to confirm', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    Carbon::setTestNow(now()->addMonths(13));
    $other = Fx::user();

    confirmStudent($other, 'ali@mit.edu');
    expect(StudentOffer::status($other->fresh()))->toBe('active')->and($this->student->fresh()->student_email)->toBeNull();
});

it('lets nobody hold an address by asking first: whoever opens their link first gets it', function () {
    // A asks first; B asks for the same address and confirms first (only the mailbox's owner can open a link).
    $a = $this->student;
    $b = Fx::user();
    app(StudentOffer::class)->send($a, 'ali@mit.edu');
    app(StudentOffer::class)->send($b, 'ali@mit.edu');
    $links = [];
    Mail::assertQueued(StudentEmailMail::class, function (StudentEmailMail $mail) use (&$links): bool {
        $links[] = $mail->url;

        return true;
    });

    $this->actingAs($b->fresh(), 'web')->post($links[1])->assertOk()->assertSee('You get the student price');
    expect(StudentOffer::status($b->fresh()))->toBe('active');
    $this->actingAs($a->fresh(), 'web')->post($links[0])->assertStatus(409);
    expect(StudentOffer::status($a->fresh()))->toBe('pending')->and($a->fresh()->student_email)->toBeNull();
});

it('confirms only for the account that asked, signed in: a guest is sent to sign in, another account is refused', function () {
    app(StudentOffer::class)->send($this->student, 'ali@mit.edu');
    $link = studentLink('ali@mit.edu');

    // Signed out: to the sign-in page, and back to the link after it.
    $this->get($link)->assertRedirect(Filament::getPanel('app')->getLoginUrl());
    $this->post($link)->assertRedirect(Filament::getPanel('app')->getLoginUrl());
    expect(StudentOffer::status($this->student->fresh()))->toBe('pending');

    // Signed in as someone else: refused, nothing changes for either.
    $other = Fx::user(['consent_seen_at' => now()]);
    $this->actingAs($other, 'web')->get($link)->assertForbidden()->assertSee('another account');
    $this->actingAs($other, 'web')->post($link)->assertForbidden();
    expect(StudentOffer::status($this->student->fresh()))->toBe('pending')->and(StudentOffer::status($other->fresh()))->toBe('none');

    $this->actingAs($this->student->fresh(), 'web')->post($link)->assertOk();
    expect(StudentOffer::status($this->student->fresh()))->toBe('active');
});

it('names the account that asked in the email, with what to do if it was not you', function () {
    app(StudentOffer::class)->send($this->student, 'ali@mit.edu');

    Mail::assertQueued(StudentEmailMail::class, function (StudentEmailMail $mail): bool {
        $html = $mail->render();
        $masked = AccountRules::maskEmail($this->student->email);

        return $mail->account === $masked && str_contains($html, e($masked)) && str_contains($html, 'If this wasn')
            && ! str_contains($html, $this->student->email);
    });
});

it('sends at most 3 links a day to one address, whichever accounts ask', function () {
    foreach (range(1, 3) as $i) {
        app(StudentOffer::class)->send(Fx::user(), 'Ali+'.$i.'@MIT.edu');
    }
    expect(fn () => app(StudentOffer::class)->send(Fx::user(), 'ali@mit.edu'))->toThrow(ApiError::class, 'Too many tries');
    Mail::assertQueuedCount(3);

    Carbon::setTestNow(now()->addDay()->addMinute());
    app(StudentOffer::class)->send(Fx::user(), 'ali@mit.edu');
    Mail::assertQueuedCount(4);
});

it('says a new link waits while the offer still runs, and keeps the student price meanwhile', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    $pro = Plan::query()->where('key', 'pro')->firstOrFail();
    app(StudentOffer::class)->send($this->student->fresh(), 'ali@stanford.edu');

    expect(StudentOffer::status($this->student->fresh()))->toBe('pending')
        ->and(StudentOffer::percentFor($this->student->fresh(), $pro))->toBe(30);
    expect(StudentOffer::payload($this->student->fresh()))->toMatchArray(['status' => 'pending', 'active' => true]);

    // Settings keeps the running offer and its Remove, with the waiting link under them.
    $this->actingAs($this->student->fresh(), 'web');
    SettingsContext::forget();
    $html = (string) $this->get(EditProfile::settingsUrl('plan'))->assertOk()->getContent();
    expect($html)->toContain('data-student-status="active"')->toContain('Remove the student offer')->toContain('data-student-waiting')
        ->toContain('We sent a link to ali@stanford.edu.');

    Carbon::setTestNow(now()->addHours(StudentOffer::LINK_HOURS + 1));
    expect(StudentOffer::status($this->student->fresh()))->toBe('active');
});

it('shows staff the student price only while it applies, and a sent link only while it works', function () {
    confirmStudent($this->student, 'ali@mit.edu');
    $waiting = Fx::user();
    app(StudentOffer::class)->send($waiting, 'sara@mit.edu');
    $stale = Fx::user();
    $stale->forceFill(['student_pending_email' => 'old@mit.edu', 'student_sent_at' => now()->subHours(StudentOffer::LINK_HOURS + 1)])->save();
    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListCustomers::class)->filterTable('student', 'pending')
        ->assertCanSeeTableRecords([$waiting])->assertCanNotSeeTableRecords([$stale, $this->student]);

    // Under the Trial column while it applies; after its 12 months only the filter's own choice says it.
    $count = fn (): int => substr_count(Livewire::test(ListCustomers::class)->html(), 'Student price');
    $during = $count();
    Carbon::setTestNow(now()->addMonths(13));
    expect($count())->toBe($during - 1);
});

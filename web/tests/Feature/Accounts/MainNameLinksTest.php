<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Mail\EmailChangedMail;
use App\Mail\InvitationMail;
use App\Mail\ResetPasswordMail;
use App\Mail\TranscriptReadyMail;
use App\Mail\VerifyEmailMail;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Services\Accounts\EmailChange;
use App\Services\Accounts\Invitations;
use App\Services\Accounts\InviteLinks;
use App\Services\Entitlements\StudentOffer;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestLinks;
use App\Support\ServerNames;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| With two names (ServerNamesTest), a link someone opens later goes to the main one, https://echoledger.test here,
| even when it was asked for on the older name: share links, and every link in an email. Signed links are made on the
| main name and still pass their signature check there.
*/

beforeEach(function () {
    config(['echoledger.other_urls' => ['https://second.test']]);
});

/** Boots links as production does for a request to [$url] (the host check and URL root of AppServiceProvider). */
function linksAskedOn(string $url): void
{
    app()['env'] = 'production';
    $request = Request::create($url);
    app()->instance('request', $request);
    URL::setRequest($request);
    AppServiceProvider::useAppUrl(app());
}

/** Whether [$url] is on the main name and its signature holds there. */
function signedOnMain(string $url): bool
{
    return str_starts_with($url, 'https://echoledger.test/') && URL::hasValidSignature(Request::create($url));
}

/** @return list<string> the HTML of each email the array mailer sent */
function sentHtml(): array
{
    return app('mailer')->getSymfonyTransport()->messages()
        ->map(fn ($sent): string => (string) $sent->getOriginalMessage()->getHtmlBody())->values()->all();
}

it('makes share, request and invite links on the main name, and the page\'s own links stay on its name', function () {
    linksAskedOn('https://second.test/app');

    expect(ShareLinks::url('tok'))->toBe('https://echoledger.test/s/tok')
        ->and(ShareLinks::projectUrl('tok'))->toBe('https://echoledger.test/p/tok')
        ->and(RequestLinks::url('tok'))->toBe('https://echoledger.test/r/tok')
        ->and(InviteLinks::url('tok'))->toBe('https://echoledger.test/join/tok')
        ->and(url('/app/login'))->toBe('https://second.test/app/login');
});

it('mails a password reset and an email confirmation asked for on the older name with signed links on the main name', function () {
    Mail::fake();
    $user = Fx::user();
    linksAskedOn('https://second.test/app/password-reset/request');

    $user->sendPasswordResetNotification(Password::createToken($user));
    $user->sendEmailVerificationNotification();

    expect(signedOnMain(Mail::queued(ResetPasswordMail::class)->last()->url))->toBeTrue()
        ->and(signedOnMain(Mail::queued(VerifyEmailMail::class)->last()->url))->toBeTrue()
        ->and(url('/app'))->toBe('https://second.test/app');
});

it('mails an invitation, an email restore and a student confirmation with signed links on the main name', function () {
    Mail::fake();
    $inviter = Fx::user();
    $invited = Fx::user(['email' => 'invited@example.test']);
    linksAskedOn('https://second.test/app');

    app(Invitations::class)->invite(Workspace::query()->findOrFail($inviter->current_workspace_id), $inviter, $invited->email, WorkspaceRole::Member);
    $moved = Fx::user(['email' => 'new@example.test']);
    app(EmailChange::class)->tellOldAddress($moved, 'old@example.test');
    $student = Fx::user()->forceFill(['student_pending_email' => 'me@uni.example.test']);

    expect(signedOnMain(Mail::queued(InvitationMail::class)->last()->url))->toBeTrue()
        ->and(signedOnMain((string) Mail::queued(EmailChangedMail::class)->last()->restoreUrl))->toBeTrue()
        ->and(signedOnMain(StudentOffer::link($student)))->toBeTrue();
});

it('sends an email\'s links to the older name on the main name, and leaves signed links and other hosts alone', function () {
    linksAskedOn('https://second.test/app');

    Mail::to('person@example.test')->queue(new TranscriptReadyMail('Weekly call', url('/app/sessions/5')));
    Mail::html(implode(' ', [
        '<a href="https://second.test/app/settings?tab=plan">plan</a>',
        '<a href="https://second.test/app/x?expires=1&amp;signature=abc">signed</a>',
        'https://second.testing/a https://second.test.evil.test/b https://second.test:8443/c',
    ]), fn ($message) => $message->to('person@example.test')->subject('Links'));

    [$ready, $links] = sentHtml();
    expect($ready)->toContain('https://echoledger.test/app/sessions/5')->not->toContain('second.test')
        ->and($links)->toContain('href="https://echoledger.test/app/settings?tab=plan"')
        ->toContain('https://second.test/app/x?expires=1&amp;signature=abc')
        ->toContain('https://second.testing/a')->toContain('https://second.test.evil.test/b')->toContain('https://second.test:8443/c');
});

it('changes nothing on a server with one name', function () {
    config(['echoledger.other_urls' => []]);
    URL::setRequest(Request::create('http://127.0.0.1:8000/app'));

    Mail::html('<a href="http://127.0.0.1:8000/app">open</a>', fn ($message) => $message->to('person@example.test')->subject('Links'));

    expect(ShareLinks::url('tok'))->toBe('http://127.0.0.1:8000/s/tok')
        ->and(ServerNames::linksOnMain('x'))->toBe('x')
        ->and(sentHtml()[0])->toContain('http://127.0.0.1:8000/app');
});

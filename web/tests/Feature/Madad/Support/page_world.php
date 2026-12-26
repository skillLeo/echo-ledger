<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientAgreement;
use App\Models\ClientAgreementEvent;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Madad\PageLinks;
use App\Services\Madad\PageSwitch;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/madad_routes.php';
require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

/*
| A page after a call that was sent, with a link for each person (docs/MADAD_API.md, AG-02). The pages are those of the shared
| table: Khalid asks James (and Helen) whether a website for 5,000 riyals is what they said. Invented people and words only.
*/

/** The switch `md_page` for everybody. Until the list of switches names it, the class that asks for it says yes here. */
function pageSwitch(bool $on): void
{
    if (in_array(PageSwitch::FLAG, InterfaceFlags::all(), true)) {
        madadFlag(PageSwitch::FLAG, $on);

        return;
    }
    // Read each time it is asked, as the real one is: a test sends many requests with one controller.
    config(['madad.page_switch_in_tests' => $on]);
    app()->bind(PageSwitch::class, fn (): PageSwitch => new class(app(InterfaceFlags::class)) extends PageSwitch
    {
        public function isOn(User $owner, int $workspaceId): bool
        {
            return config('madad.page_switch_in_tests') === true;
        }
    });
}

/** @return array<string, mixed> the page [$name] of the shared table */
function pageBody(string $name = 'website'): array
{
    return Book::table('agreed_page')['pages'][$name];
}

/**
 * A page of [$user] (a new person when null) that was sent.
 *
 * @param  list<string>  $others
 * @return array{user: User, client: Client, door: ProjectFacts, page: string}
 */
function pageWorld(string $body = 'website', array $others = ['james'], ?User $user = null): array
{
    $w = factsWorld($user);
    $w['door'] = ProjectFacts::of($w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id);
    $w['page'] = $w['door']->addPage(pageBody($body), 'khalid', $others, recordingId: $w['session']->id);
    $w['door']->press($w['page'], fn (Page $page, int $at) => $page->send($page->fingerprint(), $at));

    return $w;
}

/** The key of a new link for [$person] to the page of [$w]. */
function pageLink(array $w, string $person = 'james', ?string $last4 = '4711'): string
{
    return basename(app(PageLinks::class)->make($w['page'], $w['client']->id, (int) $w['client']->workspace_id, (int) $w['user']->id, $person, $last4)['url']);
}

/** Opens the page of [$token] on a phone that keeps nothing but [$cookies]. */
function pageGet(string $token, string $rest = '', array $cookies = []): TestResponse
{
    return test()->call('GET', "/m/a/{$token}{$rest}", cookies: $cookies);
}

/** @return array{fingerprint: string, code: string, last: string} what the form of an opened page sends besides its button */
function pageForm(TestResponse $page): array
{
    return ['fingerprint' => Str::match('/name="fingerprint" value="([0-9a-f]{64})"/', (string) $page->getContent()), 'code' => Str::match('/name="code" value="([^"]+)"/', (string) $page->getContent()),
        'last' => Str::match('/name="last" value="([0-9a-f]{64})"/', (string) $page->getContent())];
}

/** @param  array<string, string>  $with */
function pagePost(string $token, array $with, array $cookies = [], array $headers = []): TestResponse
{
    return test()->call('POST', "/m/a/{$token}", $with, $cookies, [], test()->transformHeadersToServerVars($headers));
}

/** Opens the page of [$token] and presses on it. */
function pagePress(string $token, array $with, array $cookies = []): TestResponse
{
    return pagePost($token, [...pageForm(pageGet($token, cookies: $cookies)->assertOk()), ...$with], $cookies);
}

/** @return array<string, string> the cookies [$answer] leaves on a phone, by name */
function pageKept(TestResponse $answer): array
{
    $kept = [];
    foreach ($answer->headers->getCookies() as $cookie) {
        $kept[$cookie->getName()] = (string) $cookie->getValue();
    }

    return $kept;
}

/** @return list<string> what was pressed on the page of [$w], in its order */
function pagePresses(array $w): array
{
    return ClientAgreementEvent::acrossPeople()->where('agreement_id', $w['page'])->orderBy('n')->pluck('what')->all();
}

/** @return list<ClientAgreement> */
function pageVersions(array $w): array
{
    return ClientAgreement::acrossPeople()->whereKey($w['page'])->orWhere('root_id', $w['page'])->orderBy('version')->get()->all();
}

<?php

declare(strict_types=1);

use App\Enums\SourceApp;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Support\AllProjectsV2;
use App\Filament\Support\MemberAvatars;
use App\Filament\Support\ProjectMembers;
use App\Filament\Support\SettingsContext;
use App\Filament\Support\Shell;
use App\Models\Client;
use App\Models\SentItem;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\ShareLinks;
use App\Services\Sharing\Teammates;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * A project's member avatars in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 2 and 3): in its page's header
 * and on its card on All projects (grid and list), the people its Members tab shows the person, by name only: the person
 * first as "(you)", up to three faces, then "+N", the whole stack one picture named "Members: …" to a screen reader. Nothing
 * while nobody else can open the project, nothing on a project shared with the person (its Members tab is its maker's),
 * nothing with the flag off. The cards' members are read for every card at once.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00', 'UTC'));
    Fx::fakeRecordingsDisk();
    $this->owner = Fx::user(['name' => 'Zainab Ahmed', 'email' => 'zainab@example.test']);
    $this->acme = Fx::client($this->owner, 'Acme Holdings');
    $this->quiet = Fx::client($this->owner, 'Quiet');
    Fx::session($this->owner, Fx::device($this->owner), ['title' => 'Kick-off', 'source_app' => SourceApp::Zoom, 'client_id' => $this->acme->id, 'started_at' => now()->subHour()]);
    // Acme: sent to three teammates (the newest send first, as the Members tab lists them) and opened by a fourth person
    // through a people-only link, known by an address alone.
    $this->omar = memberAvatarsSend($this, $this->acme, 'Omar Ali', 'omar@example.test', 4);
    $this->hina = memberAvatarsSend($this, $this->acme, 'Hina Shah', 'hina@example.test', 3);
    $this->bilal = memberAvatarsSend($this, $this->acme, 'Bilal Qureshi', 'bilal@example.test', 2);
    memberAvatarsLink($this->acme, ['zara.malik@example.test']);
    Filament::setCurrentPanel('app');
    memberAvatarsFlags(true);
});

function memberAvatarsFlags(bool $projects): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    app(InterfaceFlags::class)->set(InterfaceFlags::PROJECTS_V2, $projects, 0, [], [], $projects ? 'everyone' : 'off');
}

/** Sends [$project] to a new teammate [$daysAgo] days ago. */
function memberAvatarsSend(object $test, Client $project, string $name, string $email, int $daysAgo): User
{
    $teammate = Fx::user(['name' => $name, 'email' => $email]);
    SentItem::query()->create(['workspace_id' => $project->workspace_id, 'from_user_id' => $test->owner->id, 'to_user_id' => $teammate->id,
        'kind' => 'project', 'client_id' => $project->id, 'title' => $project->name, 'sent_at' => now()->subDays($daysAgo)]);

    return $teammate;
}

/** @param  list<string>  $people */
function memberAvatarsLink(Client $project, array $people): ShareLink
{
    return ShareLink::query()->create(['client_id' => $project->id, 'token_hash' => hash('sha256', Str::random(40)), 'audience' => 'people',
        'people' => $people, 'view_count' => 0, 'created_by' => $project->user_id]);
}

/** A page as read: without Livewire's block markers and the direction marks around names, its entities decoded. */
function memberAvatarsRead(string $html): string
{
    return html_entity_decode((string) preg_replace(['/<!--\[if (?:END)?BLOCK\]><!\[endif\]-->/', '/[\x{2066}-\x{2069}]/u'], '', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** The page at [$url] for [$who] (the project's maker unless said) in [$language], as the server sent it. */
function memberAvatarsGet(object $test, string $url, ?User $who = null, string $language = 'en'): string
{
    $who ??= $test->owner;
    Shell::remember($who->fresh(), 'app_language', $language);
    app('auth')->forgetGuards();
    SettingsContext::forget();

    return (string) $test->actingAs($who->fresh(), 'web')->get($url)->assertOk()->getContent();
}

/**
 * The member avatar stacks of [$html], read as a browser reads them: each one's size, name (aria-label) and count, its
 * faces' names as the pointer shows them (title), and its "+N" (0 without one). The direction marks around names left out.
 *
 * @return list<array{size: string, label: string, count: int, faces: list<string>, more: int, shown: string}>
 */
function memberAvatarsStacks(string $html): array
{
    $xpath = memberAvatarsXPath($html);
    $words = fn (DOMElement $e, string $name): string => (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $e->getAttribute($name));
    $stacks = [];
    foreach ($xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' v2-faces ')]") ?: [] as $stack) {
        $faces = array_values(array_filter(iterator_to_array($xpath->query('.//*[@data-project-member]', $stack) ?: []), fn ($n): bool => $n instanceof DOMElement));
        $more = $xpath->query('.//*[@data-project-members-more]', $stack)?->item(0);
        $stacks[] = [
            'size' => str_contains($stack->getAttribute('class'), 'v2-faces--md') ? 'md' : 'sm',
            'label' => $words($stack, 'aria-label'),
            'count' => (int) $stack->getAttribute('data-project-members'),
            'faces' => array_map(fn (DOMElement $f): string => $words($f, 'title'), $faces),
            'more' => $more instanceof DOMElement ? (int) $more->getAttribute('data-project-members-more') : 0,
            // What the eye reads: each face's initials, then "+N".
            'shown' => trim((string) preg_replace('/\s+/', ' ', $stack->textContent)),
        ];
    }

    return $stacks;
}

/** [$html] parsed, to look its elements up. */
function memberAvatarsXPath(string $html): DOMXPath
{
    $dom = new DOMDocument;
    $errors = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($errors);

    return new DOMXPath($dom);
}

/**
 * What a screen reader finds in the member avatar stacks of [$html], in order: each name and word it can reach. Nothing
 * under aria-hidden is reached, nor anything inside a picture (role="img"), whose name stands for all of it.
 *
 * @return list<string>
 */
function memberAvatarsHeard(string $html): array
{
    $heard = [];
    $read = function (DOMNode $node) use (&$read, &$heard): void {
        if ($node instanceof DOMText) {
            $heard[] = trim((string) $node->nodeValue);
        }
        if (! $node instanceof DOMElement || $node->getAttribute('aria-hidden') === 'true') {
            return;
        }
        $heard[] = (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $node->getAttribute('aria-label'));
        foreach ($node->getAttribute('role') === 'img' ? [] : $node->childNodes as $child) {
            $read($child);
        }
    };
    foreach (memberAvatarsXPath($html)->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' v2-faces ')]") ?: [] as $stack) {
        $read($stack);
    }

    return array_values(array_filter($heard, fn (string $words): bool => $words !== ''));
}

/** The project page's header, as drawn. */
function memberAvatarsHeader(string $html): string
{
    return preg_match('~<header\s[^>]*\bfi-header\b.*?</header>~s', $html, $m) === 1 ? $m[0] : '';
}

// ---- The project page's header -----------------------------------------------------------------------------------------

it('shows the person and the first two others in the header, then +2 for the rest, as one named picture', function () {
    $header = memberAvatarsHeader(memberAvatarsGet($this, '/app/clients/'.$this->acme->id));

    expect(memberAvatarsStacks($header))->toBe([[
        'size' => 'md',
        'label' => 'Members: Zainab Ahmed (you), Bilal Qureshi, Hina Shah and 2 more',
        'count' => 5,
        'faces' => ['Zainab Ahmed (you)', 'Bilal Qureshi', 'Hina Shah'],
        'more' => 2,
        'shown' => 'ZA BQ HS +2',
    ]])
        // Beside the card's line under the name; "+N" says how many more on hover.
        ->and(memberAvatarsRead($header))->toMatch('~<span class="v2-pp-meta"><span class="v2-pp-line" data-project-line>1 recording · Last call Today</span><span class="v2-faces v2-faces--md" role="img"~')
        ->toContain('<span class="v2-faces-more" title="2 more" aria-hidden="true" data-project-members-more="2">');
});

it('shows nothing in the header of a project nobody else can open, not the person\'s face alone', function () {
    $html = memberAvatarsGet($this, '/app/clients/'.$this->quiet->id);

    expect(memberAvatarsStacks($html))->toBe([])
        ->and($html)->not->toContain('v2-faces')->not->toContain('data-project-members')->not->toContain('v2-pp-meta')
        ->and(memberAvatarsRead(memberAvatarsHeader($html)))->toContain('<span class="v2-pp-line" data-project-line>No recordings yet</span>');
});

it('never puts an address on the page, a teammate\'s or a link\'s', function () {
    $html = memberAvatarsGet($this, '/app/clients/'.$this->acme->id);

    // The one known by an address alone is one of the +2, never written.
    expect(memberAvatarsStacks($html)[0]['more'])->toBe(2);
    foreach (['omar@example.test', 'hina@example.test', 'bilal@example.test', 'zara.malik@example.test', 'zara'] as $address) {
        expect(memberAvatarsRead($html))->not->toContain($address);
    }
});

it('counts someone known by an address alone as one more, also when they are the only one', function () {
    $harbour = Fx::client($this->owner, 'Harbour');
    memberAvatarsLink($harbour, ['farah@example.test']);
    $html = memberAvatarsGet($this, '/app/clients/'.$harbour->id);

    expect(memberAvatarsStacks(memberAvatarsHeader($html)))->toBe([[
        'size' => 'md', 'label' => 'Members: Zainab Ahmed (you) and 1 more', 'count' => 2,
        'faces' => ['Zainab Ahmed (you)'], 'more' => 1, 'shown' => 'ZA +1',
    ]])->and(memberAvatarsRead($html))->not->toContain('farah');
});

it('tells a screen reader each name once, in the header and on a card', function () {
    // The stack's own name says them all: the faces are its picture, not the same names over again.
    $once = ['Members: Zainab Ahmed (you), Bilal Qureshi, Hina Shah and 2 more'];

    expect(memberAvatarsHeard(memberAvatarsGet($this, '/app/clients/'.$this->acme->id)))->toBe($once)
        ->and(memberAvatarsHeard(memberAvatarsGet($this, '/app/clients')))->toBe($once);
});

it('counts the person once: their own address on a link, or the project sent to themselves, is nobody else', function () {
    // As the console makes them: Share's "Only people I name" and Send to a teammate both take the person's own address.
    $share = fn (string ...$people) => app(ShareLinks::class)->make($this->quiet, ['audience' => 'people', 'people' => $people,
        'include_audio' => true, 'allow_download' => false, 'expires_at' => null], null);
    $share('Zainab@example.test');
    app(Teammates::class)->send($this->owner, $this->quiet, ['zainab@example.test'], null);
    expect(SentItem::query()->where('client_id', $this->quiet->id)->pluck('to_user_id')->all())->toBe([$this->owner->id])
        // Nobody else can open Quiet, so its header has no stack and its card none either: Acme's is the only one.
        ->and(memberAvatarsStacks(memberAvatarsGet($this, '/app/clients/'.$this->quiet->id)))->toBe([])
        ->and(memberAvatarsStacks(memberAvatarsGet($this, '/app/clients')))->toHaveCount(1);

    // With someone else on it too, the person is still one face, not one of the more.
    $share('zainab@example.test', 'farah@example.test');
    $stack = memberAvatarsStacks(memberAvatarsGet($this, '/app/clients/'.$this->quiet->id))[0];
    expect($stack['label'])->toBe('Members: Zainab Ahmed (you) and 1 more')->and($stack['count'])->toBe(2);
});

it('takes an address typed as a name for no name: one of the more, and You for the person', function () {
    $harbour = Fx::client($this->owner, 'Harbour');
    memberAvatarsSend($this, $harbour, 'sana.mir@example.test', 'sana.mir@example.test', 1);
    $header = fn (): string => memberAvatarsHeader(memberAvatarsGet($this, '/app/clients/'.$harbour->id));
    $html = $header();
    expect(memberAvatarsStacks($html)[0]['label'])->toBe('Members: Zainab Ahmed (you) and 1 more')
        ->and($html)->not->toContain('sana.mir')
        ->and(memberAvatarsRead(memberAvatarsGet($this, '/app/clients')))->not->toContain('sana.mir');

    $this->owner->forceFill(['name' => 'Zainab <zainab@example.test>'])->save();
    $html = $header();
    expect(memberAvatarsStacks($html)[0]['label'])->toBe('Members: You and 1 more')
        ->and($html)->not->toContain('zainab@example.test');
});

it('follows a send and Stop sharing at once: the page drawn after either shows who can open it now', function () {
    $this->actingAs($this->owner->fresh(), 'web');
    $page = Livewire::test(ViewClient::class, ['record' => $this->quiet->id]);
    $label = fn (): ?string => memberAvatarsStacks((string) $page->html())[0]['label'] ?? null;
    expect($label())->toBeNull();

    $page->callAction('send', ['to' => ['omar@example.test']])->assertHasNoActionErrors();
    expect($label())->toBe('Members: Zainab Ahmed (you) and Omar Ali');

    $page->call('stopSharing', (string) SentItem::query()->where('client_id', $this->quiet->id)->value('id'));
    expect($label())->toBeNull();
});

it('keeps the members of the person\'s other workspace out', function () {
    $home = $this->owner->current_workspace_id;
    $studio = app(Workspaces::class)->createFor($this->owner, 'Studio');
    $this->owner->forceFill(['current_workspace_id' => $studio->id])->save();
    $there = Client::query()->create(['user_id' => $this->owner->id, 'workspace_id' => $studio->id, 'name' => 'Studio launch']);
    memberAvatarsSend($this, $there, 'Sana Mir', 'sana@example.test', 1);

    expect(array_column(memberAvatarsStacks(memberAvatarsGet($this, '/app/clients')), 'label'))->toBe(['Members: Zainab Ahmed (you) and Sana Mir']);
    $this->owner->forceFill(['current_workspace_id' => $home])->save();
    $html = memberAvatarsGet($this, '/app/clients');
    expect(array_column(memberAvatarsStacks($html), 'label'))->toBe(['Members: Zainab Ahmed (you), Bilal Qureshi, Hina Shah and 2 more'])
        ->and($html)->not->toContain('Sana Mir')->not->toContain('Studio launch');
});

it('shows the people the Members tab shows: those of the project it sits in too, never another project\'s', function () {
    $invoices = Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Invoices', 'parent_id' => $this->acme->id]);
    memberAvatarsSend($this, Fx::client($this->owner, 'Northwind'), 'Sana Mir', 'sana@example.test', 1);
    $html = memberAvatarsGet($this, '/app/clients/'.$invoices->id);
    $this->actingAs($this->owner);

    expect(array_column(ProjectMembers::of($invoices, $this->owner)['people'], 'who'))->toBe(['Bilal Qureshi', 'Hina Shah', 'Omar Ali', 'zara.malik@example.test'])
        ->and(memberAvatarsStacks(memberAvatarsHeader($html))[0]['label'])->toBe('Members: Zainab Ahmed (you), Bilal Qureshi, Hina Shah and 2 more')
        ->and(memberAvatarsRead($html))->not->toContain('Sana Mir');
});

it('names the stack and the more in Urdu, the person as آپ, with +N kept left to right', function () {
    $header = memberAvatarsHeader(memberAvatarsGet($this, '/app/clients/'.$this->acme->id, language: 'ur'));
    $stack = memberAvatarsStacks($header)[0];

    expect($stack['label'])->toBe('ممبرز: Zainab Ahmed (آپ)، Bilal Qureshi، Hina Shah اور 2 مزید')
        ->and($stack['faces'])->toBe(['Zainab Ahmed (آپ)', 'Bilal Qureshi', 'Hina Shah'])->and($stack['shown'])->toBe('ZA BQ HS +2')
        ->and(memberAvatarsRead($header))->toContain('title="2 مزید"')->toContain('<span class="v2-faces-count" dir="ltr">+2</span>');
});

it('keeps the classic project page as it was with the flag off', function () {
    memberAvatarsFlags(false);
    $html = memberAvatarsGet($this, '/app/clients/'.$this->acme->id);

    expect(memberAvatarsStacks($html))->toBe([])
        ->and($html)->not->toContain('v2-faces')->not->toContain('data-project-members')->not->toContain('v2-pp-meta')->not->toContain('v2-pp-line')
        ->and(memberAvatarsRead(memberAvatarsHeader($html)))->toContain('1 recording · Last call');
});

// ---- All projects' cards ---------------------------------------------------------------------------------------------

it('shows a card\'s member avatars after its words, in the grid and in the list, only where someone else can open it', function () {
    foreach (['grid', 'list'] as $view) {
        Shell::remember($this->owner->fresh(), 'projects_page_view', $view);
        $html = memberAvatarsGet($this, '/app/clients');

        expect(memberAvatarsStacks($html))->toBe([[
            'size' => 'sm', 'label' => 'Members: Zainab Ahmed (you), Bilal Qureshi, Hina Shah and 2 more', 'count' => 5,
            'faces' => ['Zainab Ahmed (you)', 'Bilal Qureshi', 'Hina Shah'], 'more' => 2, 'shown' => 'ZA BQ HS +2',
        ]])
            // In the card's link, after its words, whose last is the counts line in its parts (BW-91); Quiet has none.
            ->and(memberAvatarsRead($html))->toContain('v2-ap-tiles--'.$view)
            ->toMatch('~data-project-tile="'.$this->acme->id.'".*?<span class="v2-ap-tile-meta" data-project-line>(?:<span class="v2-ap-tile-part">[^<]*</span>[^<]*)+</span>\s*</span>\s*<span class="v2-faces v2-faces--sm" role="img"~s')
            ->not->toMatch('~data-project-tile="'.$this->quiet->id.'"(?:(?!</li>).)*v2-faces~s');
    }
});

it('says the cards\' stacks in Urdu', function () {
    $stack = memberAvatarsStacks(memberAvatarsGet($this, '/app/clients', language: 'ur'))[0];

    expect($stack['label'])->toBe('ممبرز: Zainab Ahmed (آپ)، Bilal Qureshi، Hina Shah اور 2 مزید')
        ->and($stack['faces'])->toBe(['Zainab Ahmed (آپ)', 'Bilal Qureshi', 'Hina Shah'])->and($stack['more'])->toBe(2);
});

it('puts no address on the cards', function () {
    $html = memberAvatarsGet($this, '/app/clients');

    expect(memberAvatarsStacks($html))->toHaveCount(1);
    foreach (['omar@example.test', 'hina@example.test', 'bilal@example.test', 'zara.malik@example.test'] as $address) {
        expect(memberAvatarsRead($html))->not->toContain($address);
    }
});

it('shows no members on a project shared with the person: who else can open it is for its maker\'s Members tab', function () {
    // A project of his own too, or All projects is its first-run page without the Shared with me tab.
    Fx::client($this->omar, 'Omar\'s notes');
    $html = memberAvatarsGet($this, '/app/clients?show=shared', $this->omar);

    expect(memberAvatarsStacks($html))->toBe([])
        ->and(memberAvatarsRead($html))->toContain('data-project-tile="shared-')->toContain('Acme Holdings')
        ->not->toContain('v2-faces')->not->toContain('Hina Shah')->not->toContain('Bilal Qureshi');
});

it('keeps the classic projects list as it was with the flag off', function () {
    memberAvatarsFlags(false);
    $html = memberAvatarsGet($this, '/app/clients');

    expect(memberAvatarsStacks($html))->toBe([])
        ->and($html)->toContain('data-project-card=')->not->toContain('v2-faces')->not->toContain('data-project-members');
});

it('reads the members of every card at once: the same queries for six shared projects as for two', function () {
    $count = function (): array {
        app('auth')->forgetGuards();
        $this->actingAs($this->owner->fresh(), 'web');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $tiles = AllProjectsV2::data('mine', '', 'activity')['tiles'];
        $queries = array_map(plainSql(...), array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        return ['queries' => count($queries), 'stacks' => count(array_filter(array_column($tiles, 'members'))),
            // The members' own: the sends and the links of every card, one query each.
            'sends' => count(preg_grep('~from sent_items where .*from_user_id = \?~', $queries)),
            'links' => count(preg_grep('~from share_links~', $queries))];
    };
    // Each counted the second time, so what is read once and kept (the settings, the person's role) is not counted.
    $count();
    $two = $count();
    foreach (range(1, 4) as $n) {
        $project = Fx::client($this->owner, "Shared {$n}");
        memberAvatarsSend($this, $project, "Teammate {$n}", "teammate{$n}@example.test", $n);
        memberAvatarsLink($project, ["guest{$n}@example.test"]);
    }
    $count();
    $six = $count();

    expect($two['stacks'])->toBe(1)->and($six['stacks'])->toBe(5)
        ->and($six['queries'])->toBe($two['queries'])
        ->and($two['sends'])->toBe(1)->and($six['sends'])->toBe(1)
        ->and($two['links'])->toBe(1)->and($six['links'])->toBe(1);
});

// ---- The stack's words and looks ---------------------------------------------------------------------------------------

it('names the faces shown and how many more, and says You for a person with no name', function () {
    $named = fn (string ...$names): array => array_map(fn (string $n): array => ['who' => $n, 'name' => $n, 'email' => strtolower($n).'@example.test', 'person' => null], $names);
    $address = ['who' => 'guest@example.test', 'name' => null, 'email' => null, 'person' => null];

    expect(MemberAvatars::of(['people' => []], $this->owner))->toBeNull()
        ->and(MemberAvatars::of(['people' => $named('Omar')], $this->owner)['label'])->toBe('Members: Zainab Ahmed (you) and Omar')
        ->and(MemberAvatars::of(['people' => $named('Omar', 'Hina')], $this->owner)['label'])->toBe('Members: Zainab Ahmed (you), Omar and Hina')
        ->and(MemberAvatars::of(['people' => [$address]], $this->owner)['label'])->toBe('Members: Zainab Ahmed (you) and 1 more');

    $big = MemberAvatars::of(['people' => [...$named('Omar', 'Hina', 'Bilal', 'Sana'), $address]], $this->owner);
    expect($big['label'])->toBe('Members: Zainab Ahmed (you), Omar, Hina and 3 more')
        ->and(array_column($big['faces'], 'name'))->toBe(['Zainab Ahmed (you)', 'Omar', 'Hina'])
        ->and($big['more'])->toBe(3)->and($big['moreLabel'])->toBe('3 more')
        // Only names and looks: no address reaches the page.
        ->and((string) json_encode($big))->not->toContain('@example.test');

    $nameless = User::factory()->make(['name' => '', 'email' => 'nameless@example.test']);
    expect(MemberAvatars::of(['people' => $named('Omar')], $nameless)['label'])->toBe('Members: You and Omar');
});

it('draws a person\'s photo when they have one, else their initials on their colour', function () {
    $this->omar->forceFill(['avatar_version' => 1766580000])->save();
    // Omar's send is the oldest, so he is one of the more until it is sent to him again.
    expect(memberAvatarsGet($this, '/app/clients/'.$this->acme->id))->not->toContain('/api/avatars/'.$this->omar->id.'/');
    SentItem::query()->where('to_user_id', $this->omar->id)->update(['sent_at' => now()]);
    $html = memberAvatarsRead(memberAvatarsGet($this, '/app/clients/'.$this->acme->id));

    expect(memberAvatarsStacks($html)[0]['faces'])->toBe(['Zainab Ahmed (you)', 'Omar Ali', 'Bilal Qureshi'])
        ->and($html)->toMatch('~title="Omar Ali" aria-hidden="true" data-project-member><img class="v2-avatar is-photo" src="[^"]*/api/avatars/'.$this->omar->id.'/1766580000\?~')
        ->toMatch('~title="Bilal Qureshi" aria-hidden="true" data-project-member><span class="v2-avatar is-coloured" data-avatar-color="'.$this->bilal->avatarColor().'" style="background-color: var\(--el-role-avatar-'.$this->bilal->avatarColor().'\)" aria-hidden="true">BQ</span>~');
});

it('reads the same rows for many projects at once as for each alone', function () {
    $invoices = Client::query()->create(['user_id' => $this->owner->id, 'name' => 'Invoices', 'parent_id' => $this->acme->id]);
    // Its link is newer than Acme's, so its person comes first.
    Carbon::setTestNow(now()->addMinute());
    memberAvatarsLink($invoices, ['farah@example.test']);
    $this->actingAs($this->owner);
    $many = ProjectMembers::ofMany(collect([$this->acme, $invoices, $this->quiet]), $this->owner);

    expect(array_keys($many))->toEqualCanonicalizing([(string) $this->acme->id, (string) $invoices->id, (string) $this->quiet->id]);
    foreach ([$this->acme, $invoices, $this->quiet] as $project) {
        expect($many[(string) $project->id])->toEqual(ProjectMembers::of($project, $this->owner));
    }
    expect($many[(string) $this->quiet->id]['people'])->toBe([])
        ->and(array_column($many[(string) $invoices->id]['people'], 'who'))->toBe(['Bilal Qureshi', 'Hina Shah', 'Omar Ali', 'farah@example.test', 'zara.malik@example.test']);
});

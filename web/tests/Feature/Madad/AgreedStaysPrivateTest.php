<?php

declare(strict_types=1);

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Madad\Person;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientTopic;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Madad\AfterCall;
use App\Services\Madad\Agreed\OnlyThisChange;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Workspaces\Workspaces;
use Filament\Facades\Filament;
use Livewire\Livewire;

require_once __DIR__.'/Support/agreed_world.php';

/*
| What one person agreed on stays with that person (AG-12): two people, each with two workspaces and two projects in each, every one with an agreed page,
| and a third person who runs the first workspace too. Every door is asked by everybody.
*/

/** @return array<string, array{user: User, file: Client, call: CaptureSession, live: CaptureSession, page: string, topic: ClientTopic, offer: string}> */
function privateAgreed(): array
{
    test()->travelTo(packTime('2027-01-12 11:00'));
    packDoor();
    pageSwitch(true);
    $files = [];
    $number = 10;
    $add = function (string $name, User $user, int $workspace) use (&$files, &$number): void {
        $number++;
        $file = Client::factory()->create(['user_id' => $user->id, 'workspace_id' => $workspace, 'name' => "MARKNAME{$name}", 'kind' => 'client']);
        // The same short name in every project, as "website" has it in real ones.
        $topic = packTopic($file, 'website', 'price', ['en' => "MARKLINE{$name}"], ['en' => ["marktopic{$name}"]]);
        $call = packCall($file, '2027-01-10 10:00');
        $page = agreedYesPage($file, null, [agreedLine('price', $topic, agreedMoney($number * 1000 + 7), "MARKLINE{$name}"),
            agreedLine('task', packTopic($file, 'logo', 'promise', ['en' => "MARKLOGO{$name}"]), ['date' => '2027-01-14'], "MARKTASK{$name}", ['group' => 'tasks', 'who' => 'them', 'text' => ['en' => "MARKDOES{$name}"]])], '2027-01-05 10:00');
        $offer = packSaid($call, $topic, 60_000, "MARKSAID{$name}", ['status' => 'offered', 'verdict' => 'right', 'confirmed_at' => now(), 'value' => ['kind' => 'amount', 'value' => $number * 1000 + 3, 'unit' => 'SAR']]);
        $live = CaptureSession::factory()->open()->create(['user_id' => $user->id, 'workspace_id' => $workspace]);
        $files[$name] = ['user' => $user, 'file' => $file, 'call' => $call, 'live' => $live, 'page' => $page, 'topic' => $topic, 'offer' => (string) $offer->id];
    };
    foreach (['A', 'B'] as $person) {
        $user = User::factory()->create(['timezone' => 'Asia/Riyadh']);
        foreach ([1 => (int) $user->current_workspace_id, 2 => app(Workspaces::class)->createFor($user, "Second {$person}")->id] as $n => $workspace) {
            $add("{$person}{$n}X", $user, $workspace);
            $add("{$person}{$n}Y", $user, $workspace);
        }
    }
    // A colleague who runs A's first workspace too.
    $colleague = User::factory()->create(['timezone' => 'Asia/Riyadh']);
    $first = Workspace::query()->findOrFail($files['A1X']['file']->workspace_id);
    app(Workspaces::class)->addMember($first, $colleague, WorkspaceRole::Admin);
    $colleague->forceFill(['current_workspace_id' => $first->id])->save();
    $add('C1X', $colleague, $first->id);

    return $files;
}

/** @return list<string> the marks of the other files in [$answer] */
function privateMarks(mixed $answer, string $own, array $files): array
{
    $text = is_string($answer) ? $answer : (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $others = array_diff_key($files, [$own => true]);

    return array_values(array_filter(array_merge(...array_map(fn (string $name): array => ["MARKNAME{$name}", "MARKTOPIC{$name}", "marktopic{$name}", "MARKLINE{$name}", "MARKLOGO{$name}", "MARKTASK{$name}", "MARKDOES{$name}", "MARKSAID{$name}", $files[$name]['page']], array_keys($others))),
        fn (string $mark): bool => str_contains($text, $mark)));
}

beforeEach(function (): void {
    assistRelaySetUp();
    packAllLookedAt();
});

it('gives each project only what was agreed in it, through every door', function () {
    $files = privateAgreed();
    foreach ($files as $name => ['user' => $user, 'file' => $file, 'call' => $call, 'live' => $live]) {
        app('auth')->forgetGuards();
        $user->forceFill(['current_workspace_id' => $file->workspace_id])->save();
        $this->actingAs($user->fresh(), 'web');
        Filament::setCurrentPanel('app');
        $doors = [
            'pack' => CallPack::of($file->fresh()), 'before' => BeforeCall::of($file->fresh()), 'after' => AfterCall::of($call->fresh(), $file->fresh()), 'person' => People::one($file->fresh()),
            'offers' => [OnlyThisChange::offers($file->fresh(), $call->id), "MARKLINE{$name}"],
            'tab' => Livewire::test(Person::class, ['project' => $file->id])->set('tab', 'agreed')->html(), 'facts' => Livewire::test(Person::class, ['project' => $file->id])->html(),
            'relay' => (string) packAsk($live->id, $file->id)->assertOk()->getContent(),
        ];
        foreach ($doors as $door => $answer) {
            // The list at the side of a page names all projects of this person, and only those.
            $seen = in_array($door, ['tab', 'facts'], true) ? array_values(array_filter(privateMarks($answer, $name, $files), fn (string $mark): bool => ! str_starts_with($mark, 'MARKNAME'))) : privateMarks($answer, $name, $files);
            expect($seen)->toBe([], "{$door} of {$name}")
                ->and(str_contains(is_string($answer) ? $answer : (string) json_encode($answer), $name))->toBeTrue("{$door} of {$name} says nothing of its own");
        }
        // There is something to give away: a price on the page, and an offer since.
        $known = Known::of($file->fresh());
        expect(array_map(fn ($page): string => $page->id, $known->pages))->toBe([$files[$name]['page']])
            ->and($known->deals[$files[$name]['topic']->id]['agreed_page']['id'])->toBe($files[$name]['page'])->and($doors['offers'][0])->not->toBe([]);
    }
});

it('opens nothing of somebody else, whoever asks', function () {
    $files = privateAgreed();
    $asked = 0;
    foreach (['A1X', 'B1X', 'C1X'] as $who) {
        app('auth')->forgetGuards();
        $files[$who]['user']->forceFill(['current_workspace_id' => $files[$who]['file']->workspace_id])->save();
        $this->actingAs($files[$who]['user']->fresh(), 'web');
        // Their own opens.
        $this->get("/madad/pages/{$files[$who]['page']}/answer")->assertOk();
        $this->get("/app/people/{$files[$who]['file']->id}?tab=agreed")->assertOk();
        foreach ($files as $name => $theirs) {
            if ($theirs['user']->is($files[$who]['user'])) {
                continue;
            }
            app('auth')->forgetGuards();
            $this->actingAs($files[$who]['user']->fresh(), 'web');
            foreach (["/app/people/{$theirs['file']->id}?tab=agreed", "/madad/pages/{$theirs['page']}/answer", "/madad/pages/{$theirs['page']}/send"] as $address) {
                $answer = $this->get($address);
                expect($answer->getStatusCode())->toBe(404, "{$who} asks for {$address} of {$name}")->and(privateMarks((string) $answer->getContent(), $who, $files))->toBe([]);
                $asked++;
            }
            // Neither their page with my change, nor my page with theirs.
            foreach ([[$theirs['page'], $theirs['offer']], [$theirs['page'], $files[$who]['offer']], [$files[$who]['page'], $theirs['offer']]] as [$page, $fact]) {
                expect($this->post("/madad/pages/{$page}/only-change", ['fact' => $fact])->getStatusCode())->toBe(404);
                $asked++;
            }
        }
    }
    expect($asked)->toBeGreaterThan(80);
    // The relay names the call of one person that is on now, and a file of another person or of their own other workspace.
    app('auth')->forgetGuards();
    foreach ([['A1X', 'B1X'], ['A1X', 'C1X'], ['C1X', 'A1X'], ['A1X', 'A2X']] as [$call, $file]) {
        expect(packAsk($files[$call]['live']->id, $files[$file]['file']->id)->getStatusCode())->toBe(404, "call of {$call} with the file of {$file}");
    }
});

it('takes no topic of somebody else that stands on a page', function () {
    $files = privateAgreed();
    $mine = $files['A1X']['file'];
    agreedYesPage($mine, null, [agreedLine('stolen', $files['B1X']['topic'], agreedMoney(66_006), 'Garden')], '2027-01-08 10:00');
    $pack = CallPack::of($mine->fresh());
    expect(privateMarks($pack, 'A1X', $files))->toBe([])->and(array_column($pack['topics'], 'id'))->not->toContain('garden')
        ->and(json_encode(array_column($pack['topics'], 'deal')))->not->toContain('66006')
        ->and(json_encode(CallPack::of($files['B1X']['file']->fresh())))->not->toContain('66006')->not->toContain('66,006');
});

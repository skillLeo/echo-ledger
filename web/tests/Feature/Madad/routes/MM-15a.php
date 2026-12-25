<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Device;
use App\Services\Madad\ProjectFacts;
use App\Services\Workspaces\CurrentWorkspace;

/** A file of [$of] with one topic and one rule, made as that person: somebody else can be signed in by then. */
$file = fn (Device $of): array => CurrentWorkspace::runAs((int) $of->workspace_id, function () use ($of): array {
    $client = Client::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id]);
    $door = ProjectFacts::of($client->id, (int) $of->workspace_id, (int) $of->user_id);

    $rule = $door->addRule(['kind' => 'price', 'op' => 'at_least', 'text' => 'Not below 4,321 SAR', 'value' => ['kind' => 'amount', 'value' => 4321, 'unit' => 'SAR']]);

    return [
        'rules' => "/api/madad/projects/{$client->id}/rules",
        'topic' => $door->saveTopic('website', 'price', ['en' => 'Website'], 'user'),
        'rule' => $rule,
        'seen' => $door->privateRules()[0]['updated_at']->toIso8601String(),
    ];
}, (int) $of->user_id);
$typed = ['text' => 'Not below 4,500 SAR', 'op' => 'at_least', 'kind' => 'price'];
$change = fn (array $of): array => [...$typed, 'updated_at' => $of['seen']];
$write = ['right' => 'sessions:write', 'flag' => 'md_window'];

return [
    'api.madad.projects.rules.index' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['rules']]],
    'api.madad.projects.rules.read-back' => ['method' => 'POST', ...$write, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['rules'].'/read-back', 'body' => ['text' => $typed['text']]],
        'mixes' => fn (Device $owner, Device $stranger): array => [['uri' => $file($owner)['rules'].'/read-back', 'body' => [...$typed, 'topic_id' => $file($stranger)['topic']]]]],
    'api.madad.projects.rules.store' => ['method' => 'POST', ...$write, 'answer' => 201,
        'make' => fn (Device $owner): array => ['uri' => $file($owner)['rules'], 'body' => $typed],
        'mixes' => fn (Device $owner, Device $stranger): array => [['uri' => $file($owner)['rules'], 'body' => [...$typed, 'topic_id' => $file($stranger)['topic']]]]],
    'api.madad.projects.rules.update' => ['method' => 'PUT', ...$write, 'answer' => 200,
        'make' => function (Device $owner) use ($file, $change): array {
            $own = $file($owner);

            return ['uri' => "{$own['rules']}/{$own['rule']}", 'body' => $change($own)];
        },
        'mixes' => function (Device $owner, Device $stranger) use ($file, $change): array {
            [$own, $other, $theirs] = [$file($owner), $file($owner), $file($stranger)];

            return [
                ['uri' => "{$own['rules']}/{$theirs['rule']}", 'body' => $change($theirs)],
                ['uri' => "{$theirs['rules']}/{$own['rule']}", 'body' => $change($own)],
                ['uri' => "{$own['rules']}/{$other['rule']}", 'body' => $change($other)],
                ['uri' => "{$own['rules']}/{$own['rule']}", 'body' => [...$change($own), 'topic_id' => $other['topic']]],
            ];
        }],
    'api.madad.projects.rules.destroy' => ['method' => 'DELETE', ...$write, 'answer' => 204,
        'make' => function (Device $owner) use ($file): array {
            ['rules' => $rules, 'rule' => $rule] = $file($owner);

            return ['uri' => "{$rules}/{$rule}"];
        },
        'mixes' => function (Device $owner, Device $stranger) use ($file): array {
            [$own, $other, $theirs] = [$file($owner), $file($owner), $file($stranger)];

            return [['uri' => "{$own['rules']}/{$theirs['rule']}"], ['uri' => "{$theirs['rules']}/{$own['rule']}"], ['uri' => "{$own['rules']}/{$other['rule']}"]];
        }],
];

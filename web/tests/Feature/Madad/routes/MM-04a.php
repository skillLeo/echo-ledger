<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\User;

require_once dirname(__DIR__, 2).'/Facts/Support/fact_world.php';

/** A project of [$of] with one topic and a yes in a call that waits for them. */
$waits = function (Device $of): array {
    $w = factsWorld(User::query()->findOrFail($of->user_id), ['workspace_id' => $of->workspace_id]);
    $topic = factsTopic($w)->id;

    return ['topic' => $topic, 'fact' => factsFact($w, ['topic_id' => $topic, 'status' => 'accepted'])->id];
};
$call = fn (Device $of): string => CaptureSession::factory()->create(['user_id' => $of->user_id, 'workspace_id' => $of->workspace_id])->id;
$which = fn (string $topic, string $fact): array => ['uri' => "/api/madad/topics/{$topic}/answer", 'body' => ['fact_id' => $fact]];
$answers = ['method' => 'POST', 'right' => 'sessions:write', 'flag' => ['md_window', 'md_people'], 'answer' => 200];

return [
    'api.madad.calls.after' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_window', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => "/api/madad/calls/{$call($owner)}/after"]],
    'api.madad.facts.answer' => [...$answers,
        'make' => fn (Device $owner): array => ['uri' => "/api/madad/facts/{$waits($owner)['fact']}/answer", 'body' => ['answer' => 'right']]],
    'api.madad.topics.answer' => [...$answers,
        'make' => fn (Device $owner): array => $which(...array_values($waits($owner))),
        'mixes' => function (Device $owner, Device $stranger) use ($waits, $which): array {
            [$own, $other, $theirs] = [$waits($owner), $waits($owner), $waits($stranger)];

            return [$which($own['topic'], $theirs['fact']), $which($theirs['topic'], $own['fact']), $which($own['topic'], $other['fact'])];
        }],
];

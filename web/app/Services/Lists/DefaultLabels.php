<?php

declare(strict_types=1);

namespace App\Services\Lists;

use App\Models\LabelList;
use App\Models\User;
use App\Models\Workspace;
use App\Services\InterfaceFlags;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The default labels for whole accounts (contract 2.0.0-ce, docs/API.md "Labels v2", The default labels): a new account
 * gets them at sign-up once labels_v2 is on for everyone, and the accounts there were when it went on get them once from
 * `echoledger:default-labels`, which the admin runs then (never part of an update). Each person's own, in every
 * workspace where they keep their own lists (not where they are a viewer), named in their language.
 * `users.default_labels_at` says an account was settled (given the defaults, or left as it was because it had labels),
 * so nobody is looked at twice.
 */
final class DefaultLabels
{
    public function __construct(private readonly LabelLists $lists, private readonly InterfaceFlags $flags) {}

    /** At sign-up (App\Services\Accounts\SignUp): the defaults, once labels_v2 is on for everyone. */
    public function atSignUp(User $user): void
    {
        if (! $this->flags->forEveryone(InterfaceFlags::LABELS_V2)) {
            return;
        }
        $this->give($user);
    }

    /**
     * Every account not settled yet: one with no lists at all, and no label on a recording, gets the defaults in every
     * workspace where it keeps its own lists; one with labels is left as it is. Both are then settled. A dry run counts
     * and changes nothing.
     *
     * @return array{given: int, kept: int}
     */
    public function fill(bool $dryRun): array
    {
        $given = 0;
        $kept = 0;
        User::query()->whereNull('default_labels_at')->orderBy('id')->chunkById(200, function (Collection $users) use ($dryRun, &$given, &$kept): void {
            foreach ($users as $user) {
                /** @var User $user */
                if ($this->hasLabels($user)) {
                    $kept++;
                    if (! $dryRun) {
                        $user->forceFill(['default_labels_at' => now()])->saveQuietly();
                    }

                    continue;
                }
                // Someone who is a viewer everywhere gets nothing (and is settled all the same).
                if ($this->workspaces($user) !== []) {
                    $given++;
                }
                if (! $dryRun) {
                    $this->give($user);
                }
            }
        });

        return ['given' => $given, 'kept' => $kept];
    }

    /**
     * The defaults in every workspace where the person keeps their own lists, in their language, and the account
     * settled; all or nothing.
     */
    private function give(User $user): void
    {
        $language = $user->preferredLocale();
        DB::transaction(function () use ($user, $language): void {
            foreach ($this->workspaces($user) as $workspaceId) {
                // Made by the server, not by the person: not in their activity log.
                $this->lists->addDefaults($workspaceId, (int) $user->id, $language, audit: false);
            }
            $user->forceFill(['default_labels_at' => now()])->saveQuietly();
        });
    }

    /**
     * The person's workspaces where they may make and change their own recordings and lists (ownContent): a viewer
     * changes no list, so none is made for them there.
     *
     * @return list<int>
     */
    private function workspaces(User $user): array
    {
        return $user->workspaces()->get()->filter(fn (Workspace $workspace): bool => Gate::forUser($user)->allows('ownContent', $workspace))
            ->map(fn (Workspace $workspace): int => (int) $workspace->id)->values()->all();
    }

    /** Whether the person has a list, or a label on a recording (a fixed chip's word aside), in any workspace. */
    private function hasLabels(User $user): bool
    {
        if (LabelList::query()->where('user_id', $user->id)->exists()) {
            return true;
        }
        $labels = DB::table('session_labels')->join('capture_sessions', 'capture_sessions.id', '=', 'session_labels.capture_session_id')
            ->where('capture_sessions.user_id', $user->id)->distinct()->pluck('session_labels.label');
        foreach ($labels as $label) {
            if (! LabelLists::reserved(LabelLists::key((string) $label))) {
                return true;
            }
        }

        return false;
    }
}

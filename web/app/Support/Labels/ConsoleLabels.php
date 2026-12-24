<?php

declare(strict_types=1);

namespace App\Support\Labels;

use App\Exceptions\ApiError;
use App\Models\User;
use App\Services\Lists\LabelLists;
use App\Services\Workspaces\CurrentWorkspace;

/**
 * The console's labels while labels_v2 is on: the person's own lists in the workspace they are in, changed through the
 * same service as the API (App\Services\Lists\LabelLists), so a change here is the change the apps get. Every refusal is
 * the server's ApiError; the console says it in its own words (LabelWindows).
 */
final class ConsoleLabels
{
    public function __construct(private readonly LabelLists $lists) {}

    /**
     * The person's labels in their order, each with its colour, icon and how many of their recordings it is on.
     *
     * @return list<array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}>
     */
    public function index(): array
    {
        [$ws, $user] = self::owner();

        return array_map(fn (array $list): array => ['icon' => null, ...$list], $this->lists->index($ws, $user));
    }

    /** @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}|null */
    public function find(string $key): ?array
    {
        foreach ($this->index() as $list) {
            if ($list['key'] === $key) {
                return $list;
            }
        }

        return null;
    }

    /** @return array{key: string, name: string, color: string|null, position: int, count: int} */
    public function create(string $name, string $color, ?string $icon): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->create($ws, $user, $name, $color);
    }

    /**
     * A new name (null keeps the one it has: an older name longer than 30 stays as it is), colour and icon.
     *
     * @return array{key: string, name: string, color: string|null, position: int, count: int}
     */
    public function update(string $key, ?string $name, string $color, ?string $icon): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->update($ws, $user, $key, $name !== null, $name, true, $color);
    }

    /** Deletes the label (its recordings stay); until when Undo can bring it back, or null when it cannot. */
    public function delete(string $key): ?string
    {
        [$ws, $user] = self::owner();
        $gone = $this->lists->delete($ws, $user, $key);

        return is_string($gone['restore_until'] ?? null) ? $gone['restore_until'] : null;
    }

    /**
     * Undo: the label back with its name, colour, icon and place, and on the recordings that lost it.
     *
     * @return array{key: string, name: string}
     */
    public function restore(string $key): array
    {
        throw new ApiError(410, 'restore_expired', __('It can no longer be brought back.'));
    }

    /**
     * Add suggested labels and Restore default labels: the five defaults the person lacks, in their language.
     *
     * @return list<string> the keys of those added
     */
    public function defaults(): array
    {
        return [];
    }

    /**
     * The labels in this order (drag in the sidebar, Move up and Move down).
     *
     * @param  list<string>  $keys
     */
    public function order(array $keys): void
    {
        [$ws, $user] = self::owner();
        $this->lists->order($ws, $user, $keys);
    }

    /** @return array{0: int, 1: int} the workspace and the person whose labels these are */
    private static function owner(): array
    {
        abort_unless(auth()->user() instanceof User && CurrentWorkspace::id() !== null, 403);

        return [(int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId()];
    }
}

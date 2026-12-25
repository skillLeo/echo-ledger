<?php

declare(strict_types=1);

namespace App\Support\Labels;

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

        return $this->lists->index($ws, $user);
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

    /** @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int} */
    public function create(string $name, string $color, ?string $icon): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->create($ws, $user, $name, $color, $icon);
    }

    /**
     * A new name (null keeps the one it has: an older name longer than 30 stays as it is), colour and icon (one the
     * label has is kept while the editor offers none to choose).
     *
     * @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}
     */
    public function update(string $key, ?string $name, string $color, ?string $icon): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->update($ws, $user, $key, $name !== null, $name, true, $color, $icon !== null, $icon);
    }

    /** Deletes the label (its recordings stay); until when Undo can bring it back, or null when it cannot. */
    public function delete(string $key): ?string
    {
        [$ws, $user] = self::owner();
        $gone = $this->lists->delete($ws, $user, $key);

        return is_string($gone['restore_until'] ?? null) ? $gone['restore_until'] : null;
    }

    /**
     * Undo: the label back with its name, colour, icon and place, and on the recordings that lost it (within the
     * server's minute; after it `410 restore_expired`).
     *
     * @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}
     */
    public function restore(string $key): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->restore($ws, $user, $key)['data'];
    }

    /**
     * Add suggested labels and Restore default labels: the five defaults the person lacks, named in the console's
     * language (Urdu or English).
     *
     * @return list<string> the keys of those added
     */
    public function defaults(): array
    {
        [$ws, $user] = self::owner();

        return $this->lists->addDefaults($ws, $user, app()->getLocale() === 'ur' ? 'ur' : 'en');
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

<?php

declare(strict_types=1);

namespace App\Services\Lists;

use App\Exceptions\ApiError;
use App\Filament\Support\V2RecordingRow;
use App\Models\LabelColor;
use App\Models\LabelList;
use App\Models\LabelListUndo;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLog;
use App\Services\Deletions\DeletionList;
use App\Services\InterfaceFlags;
use App\Services\Library\LibraryFacets;
use App\Services\LibraryOrganiser;
use App\Support\IconsAndColours;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A person's lists in one workspace (contract 2.0.0-m, docs/API.md "Lists"): the apps' row of All · Unread · Important
 * · the person's lists. A list is a label: renaming one relabels every recording of the person that carries it, deleting
 * one takes the label off them (the recordings stay), and labelling a recording makes the list when it is new. Labels
 * are compared ignoring capitals only (mb_strtolower), as label colours are since 2.0.0-i.
 *
 * Since 2.0.0-ce (docs/API.md "Labels v2") a list has an icon and any "#rrggbb" colour, always; while the interface flag
 * labels_v2 is on for the person, a new name or label is at most 30 characters, a person has at most 100 lists in a
 * workspace, the default labels can be added, and a deleted list can be brought back for a minute. Every read and write
 * names the person and the workspace: a list never crosses people or workspaces.
 */
final class LabelLists
{
    /** The apps' fixed chips (All, Unread, Important) in English and Urdu: no list takes one of these names. */
    public const RESERVED = ['all', 'unread', 'important', 'سب', 'نہ پڑھی گئی', 'اہم'];

    /** A list is a label: at most as long as one. */
    public const MAX_NAME = LibraryOrganiser::MAX_LABEL_CHARS;

    /** Since 2.0.0-ce, while labels_v2 is on: a new name or label is at most this long (longer ones made before stay). */
    public const MAX_NAME_V2 = 30;

    /** Since 2.0.0-ce, while labels_v2 is on: a person's lists in one workspace (someone with more keeps them, adds none). */
    public const MAX_LISTS = 100;

    /** Since 2.0.0-ce, while labels_v2 is on: how long a deleted list can be brought back. */
    public const UNDO_SECONDS = 60;

    /**
     * The default labels (contract 2.0.0-ce), in the table's order: key => the name in English and Urdu, the preset colour
     * (IconsAndColours::COLOURS) and the icon. The key names a default in `added`, whatever language it was named in.
     */
    public const DEFAULTS = [
        'urgent' => ['en' => 'Urgent', 'ur' => 'فوری', 'color' => 'red', 'icon' => 'flame'],
        'pending' => ['en' => 'Pending', 'ur' => 'زیر التوا', 'color' => 'amber', 'icon' => 'clock-hour-4'],
        'in progress' => ['en' => 'In progress', 'ur' => 'جاری', 'color' => 'blue', 'icon' => 'progress'],
        'follow up' => ['en' => 'Follow up', 'ur' => 'فالو اپ', 'color' => 'purple', 'icon' => 'arrow-back-up'],
        'done' => ['en' => 'Done', 'ur' => 'مکمل', 'color' => 'green', 'icon' => 'circle-check'],
    ];

    /**
     * The colours a list can have: the design system's eight label colours, in the apps' picker order.
     *
     * @return list<string>
     */
    public static function colours(): array
    {
        return array_values(V2RecordingRow::LABEL_COLOURS);
    }

    /** The key of a list (and of a label): the name in lower case. */
    public static function key(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * The person's lists in their order, each with how many of their recordings (not in Trash) are in it. A label one
     * of their recordings carries without a list yet (written before 2.0.0-m by some other way) gets one first.
     *
     * @return list<array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}>
     */
    public function index(int $workspaceId, int $userId): array
    {
        $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        $counts = $this->counts($workspaceId, $userId);

        return $this->rows($workspaceId, $userId)->map(fn (LabelList $list): array => self::payload($list, $counts[$list->label_key] ?? 0))->values()->all();
    }

    /** @return Collection<int, LabelList> */
    public function rows(int $workspaceId, int $userId): Collection
    {
        return LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * The person's lists as they are now, all locked until the transaction ends: the first thing a change of labels reads,
     * before the recordings, so that two devices wait for each other here and never each for the other. The workspace and the
     * person before them, shared: a new list points at both (docs/runbooks/DATABASE_LOCKS.md).
     *
     * @return Collection<int, LabelList>
     */
    public function hold(int $workspaceId, int $userId): Collection
    {
        Workspace::query()->whereKey($workspaceId)->sharedLock()->value('id');
        User::query()->whereKey($userId)->sharedLock()->value('id');

        return LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * Makes the lists for these labels that the person has not got yet, at the end of the row and without a colour
     * (the apps draw it in their neutral colour until one is chosen). Called whenever a recording is labelled. A label
     * spelt as a fixed chip ("Important", "Unread", written before 2.0.0-m) stays on its recordings but is never a list.
     *
     * @param  iterable<string>  $labels  labels as stored (LibraryOrganiser::cleanLabel)
     * @param  bool  $capped  since 2.0.0-ce: the labels bring one new to the person (admit() said so), so the 100 is
     *                        counted again under the lock below
     */
    public function ensure(int $workspaceId, int $userId, iterable $labels, bool $capped = false): void
    {
        $wanted = [];
        foreach ($labels as $label) {
            $key = self::key($label);
            if (! self::reserved($key)) {
                $wanted[$key] ??= $label;
            }
        }
        $person = fn () => LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId);
        // Most calls find every list there already: answered without a lock.
        if ($wanted === [] || array_diff_key($wanted, $person()->pluck('label_key')->flip()->all()) === []) {
            return;
        }
        DB::transaction(function () use ($workspaceId, $userId, $wanted, $person, $capped): void {
            // The person's lists, locked before the end of the row is read: two devices labelling at once queue here,
            // so each new list gets a place of its own.
            $have = $person()->lockForUpdate()->get(['label_key', 'position']);
            $existing = $have->pluck('label_key')->flip()->all();
            $next = $have->isEmpty() ? 0 : (int) $have->max('position') + 1;
            $rows = [];
            foreach (array_diff_key($wanted, $existing) as $key => $label) {
                $rows[] = ['workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => (string) $key, 'name' => $label, 'color' => null,
                    'position' => $next++, 'created_at' => now(), 'updated_at' => now()];
            }
            if ($rows === []) {
                return;
            }
            // Since 2.0.0-ce, while labels_v2 is on: admit() counted without a lock, and another device's new list may
            // have come in since. Counted again here, the 101st is refused and the caller's transaction rolls back.
            if ($capped && $have->count() + count($rows) > self::MAX_LISTS) {
                throw self::full();
            }
            // Two devices labelling at once: the unique index keeps one list, the other insert is skipped.
            LabelList::query()->insertOrIgnore($rows);
            // Written without model events: the Library's counts are told themselves (a new list is an option).
            LibraryFacets::forget($workspaceId, $userId);
            // With no list of the person's to lock yet (their first ones), two inserts can still take one place: the
            // row is put back in order, with no gaps.
            $this->renumber($workspaceId, $userId);
        });
    }

    /** True for a fixed chip's word (All, Unread, Important, in English or Urdu): never the name of a list. */
    public static function reserved(string $key): bool
    {
        return in_array($key, self::RESERVED, true);
    }

    /** Whether the interface flag labels_v2 is on for the person in this workspace (contract 2.0.0-ce). */
    public function v2(int $workspaceId, int $userId): bool
    {
        $user = User::query()->find($userId);

        return $user instanceof User && app(InterfaceFlags::class)->active(InterfaceFlags::LABELS_V2, $user, $workspaceId);
    }

    /**
     * POST /api/lists: a new, empty list at the end of the row. Without a colour it takes the one fewest of the person's
     * lists have (the earliest of those in the picker's order). Since 2.0.0-ce with an icon (or none), and while
     * labels_v2 is on, a name of at most 30 characters and at most 100 lists.
     *
     * @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}
     */
    public function create(int $workspaceId, int $userId, mixed $name, ?string $color, ?string $icon = null): array
    {
        // A label of theirs without a list yet is a list all the same: its name is taken.
        $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        $v2 = $this->v2($workspaceId, $userId);
        $name = $this->freeName($workspaceId, $userId, $name, null, $v2 ? self::MAX_NAME_V2 : self::MAX_NAME);
        $color = $color === null ? $this->leastUsedColour($workspaceId, $userId) : self::colour($color);
        $icon = self::icon($icon);
        try {
            $list = DB::transaction(function () use ($workspaceId, $userId, $name, $color, $icon, $v2): LabelList {
                // The person's lists, locked before the row is counted: two devices adding at once queue here, so each
                // gets a place of its own and the limit holds.
                $have = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->lockForUpdate()->get(['id', 'position']);
                if ($v2 && $have->count() >= self::MAX_LISTS) {
                    throw self::full();
                }

                return LabelList::query()->create(['workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => self::key($name), 'name' => $name,
                    'color' => $color, 'icon' => $icon, 'position' => $have->isEmpty() ? 0 : (int) $have->max('position') + 1]);
            });
        } catch (UniqueConstraintViolationException) {
            // Made by another device in the same moment.
            throw self::exists($name);
        }
        app(AuditLog::class)->record('list_created', null, null, "List made: {$name}");

        return self::payload($list, $this->counts($workspaceId, $userId)[$list->label_key] ?? 0);
    }

    /**
     * PATCH /api/lists/{key}: a new name, a new colour, a new icon (since 2.0.0-ce), or any of them. A new name is the
     * label's new spelling on every recording of the person that carries it, all in one transaction; a change of
     * capitals alone is allowed. While labels_v2 is on, a new name is at most 30 characters (the name it has stays
     * whatever its length). Only what the call changes is written, on the list as it is under the lock.
     *
     * @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}
     */
    public function update(int $workspaceId, int $userId, string $key, bool $renaming, mixed $name, bool $recolouring, ?string $color,
        bool $changingIcon = false, ?string $icon = null): array
    {
        $found = $this->find($workspaceId, $userId, $key);
        if ($renaming) {
            $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        }
        $newName = $renaming ? $this->freeName($workspaceId, $userId, $name, $found, $this->v2($workspaceId, $userId) ? self::MAX_NAME_V2 : self::MAX_NAME) : $found->name;
        $newColor = $recolouring ? self::colour((string) $color) : $found->color;
        $newIcon = $changingIcon ? self::icon($icon) : $found->icon;
        // What this call changes: what differs from the list as it was read.
        $renamed = $newName !== $found->name;
        $recoloured = $newColor !== $found->color;
        $reiconed = $newIcon !== $found->icon;
        if (! $renamed && ! $recoloured && ! $reiconed) {
            return self::payload($found, $this->counts($workspaceId, $userId)[$found->label_key] ?? 0);
        }
        $oldName = $found->name;
        try {
            $list = DB::transaction(function () use ($workspaceId, $userId, $found, $newName, $newColor, $newIcon, $renamed, $recoloured, $reiconed, &$oldName): LabelList {
                // Read again under the lock, and changed as it is now: when another device renamed it meanwhile, the
                // recordings that carry its name now get the new one, so the list and its recordings keep one name.
                $list = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereKey($found->id)->lockForUpdate()->first();
                if (! $list instanceof LabelList) {
                    throw new ApiError(404, 'list_not_found', 'List not found.');
                }
                $oldName = $list->name;
                $labels = $this->labelsOf($workspaceId, $userId);
                $carriers = array_values(array_filter($labels, fn (object $l): bool => self::key((string) $l->label) === $list->label_key));
                if ($renamed && $newName !== $list->name) {
                    $newKey = self::key($newName);
                    // The recordings that already carry the new name (read with the carriers, in the same locked
                    // read): they keep one label. So does one that carries the old name twice in other capitals.
                    $twinned = [];
                    foreach ($labels as $l) {
                        if ($newKey !== $list->label_key && self::key((string) $l->label) === $newKey) {
                            $twinned[(string) $l->capture_session_id] = true;
                        }
                    }
                    $drop = $keep = [];
                    foreach ($carriers as $l) {
                        $session = (string) $l->capture_session_id;
                        if (isset($twinned[$session])) {
                            $drop[] = (int) $l->id;
                        } else {
                            $keep[] = (int) $l->id;
                            $twinned[$session] = true;
                        }
                    }
                    // A set of statements whatever the number of recordings: one delete, one update (a chunk a
                    // thousand, within every database's limit on bound values).
                    foreach (array_chunk($drop, 1000) as $ids) {
                        DB::table('session_labels')->whereIn('id', $ids)->delete();
                    }
                    foreach (array_chunk($keep, 1000) as $ids) {
                        DB::table('session_labels')->whereIn('id', $ids)->update(['label' => $newName]);
                    }
                    $list->label_key = $newKey;
                    $list->name = $newName;
                }
                if ($recoloured) {
                    $list->color = $newColor;
                }
                if ($reiconed) {
                    $list->icon = $newIcon;
                }
                $list->save();
                // The other devices read the lists again when their library changes: the recordings in it sync.
                self::touch(array_map(fn (object $l): string => (string) $l->capture_session_id, $carriers));

                return $list;
            });
        } catch (UniqueConstraintViolationException) {
            // Another device gave a list this name in the same moment, or a recording carries a label the database
            // counts as the same ("Résumé" and "Resume" under MySQL's accent-blind collation): nothing changed.
            throw self::exists($this->clashing($workspaceId, $userId, $newName, $found->id));
        }
        app(LibraryOrganiser::class)->forgetColors($workspaceId, $userId);
        if ($list->name !== $oldName) {
            app(AuditLog::class)->record('list_renamed', null, null, "List renamed: {$oldName} → {$list->name}");
        }

        return self::payload($list, $this->counts($workspaceId, $userId)[$list->label_key] ?? 0);
    }

    /**
     * DELETE /api/lists/{key}: the label comes off every recording of the person that carries it, in one transaction;
     * the recordings stay. Returns how many recordings were changed. Since 2.0.0-ce, while labels_v2 is on, the server
     * keeps what it took away for a minute (`restore_until`), so restore() can bring it back.
     *
     * @return array{key: string, changed: int, restore_until?: string}
     */
    public function delete(int $workspaceId, int $userId, string $key): array
    {
        $found = $this->find($workspaceId, $userId, $key);
        $until = null;
        if ($this->v2($workspaceId, $userId)) {
            $this->forgetExpired($workspaceId, $userId);
            $until = Carbon::now()->startOfSecond()->addSeconds(self::UNDO_SECONDS);
        }
        $changed = 0;
        $list = DB::transaction(function () use ($workspaceId, $userId, $found, $until, &$changed): LabelList {
            // Read again under the lock, and worked on as it is now: when two devices delete it at once, the second
            // finds it gone (and keeps no empty Undo over the first one's); when another device renamed it meanwhile,
            // its new name comes off the recordings with it.
            // All of them are locked, for the row is put in order again at the end.
            $list = $this->hold($workspaceId, $userId)->find($found->id);
            if (! $list instanceof LabelList) {
                throw new ApiError(404, 'list_not_found', 'List not found.');
            }
            $carriers = $this->carriers($workspaceId, $userId, $list->label_key);
            DB::table('session_labels')->whereIn('id', array_map(fn (object $l): int => (int) $l->id, $carriers))->delete();
            $sessions = array_values(array_unique(array_map(fn (object $l): string => (string) $l->capture_session_id, $carriers)));
            self::touch($sessions);
            $changed = count($sessions);
            if ($until !== null) {
                // What Undo puts back: the list as it is, and each recording with the label as it spelt it.
                $spelt = [];
                foreach ($carriers as $l) {
                    $spelt[(string) $l->label][] = (string) $l->capture_session_id;
                }
                LabelListUndo::query()->where(fn ($q) => $q->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('label_key', $list->label_key))->orWhere('id', $list->id)->delete();
                (new LabelListUndo)->forceFill(['id' => $list->id, 'created_at' => $list->created_at, 'workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => $list->label_key,
                    'name' => $list->name, 'color' => $list->color, 'icon' => $list->icon, 'position' => $list->position, 'labels' => $spelt, 'restore_until' => $until])->save();
            }
            $list->delete();
            // The row keeps no gaps.
            $this->renumber($workspaceId, $userId);

            return $list;
        });
        app(LibraryOrganiser::class)->forgetColors($workspaceId, $userId);
        app(AuditLog::class)->record('list_deleted', null, null, "List deleted: {$list->name}");

        $answer = ['key' => $list->label_key, 'changed' => $changed];
        if ($until !== null) {
            $answer['restore_until'] = $until->copy()->utc()->toAtomString();
        }

        return $answer;
    }

    /**
     * POST /api/lists/{key}/restore (since 2.0.0-ce, while labels_v2 is on): within the minute after a delete, from any
     * device of the person in this workspace, the list comes back with its name, colour, icon and place, and its label
     * goes back on the recordings that lost it and are still there (Trash too). After the minute, once it was restored,
     * or with nothing deleted under this key (another person's or another workspace's delete is none of theirs),
     * 410 restore_expired; when a list of that name was made meanwhile, 409 list_exists, and nothing changes. It works
     * whatever the number of lists: it brings back what was there a minute ago, and the 100 counts new labels only.
     *
     * @return array{data: array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}, changed: int}
     */
    public function restore(int $workspaceId, int $userId, string $key): array
    {
        $key = self::key(LibraryOrganiser::cleanLabel($key) ?? $key);
        $this->forgetExpired($workspaceId, $userId);
        // A label of theirs without a list yet is a list all the same: its name is taken.
        $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        $changed = 0;
        try {
            $list = DB::transaction(function () use ($workspaceId, $userId, $key, &$changed): LabelList {
                $undo = LabelListUndo::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('label_key', $key)->lockForUpdate()->first();
                if (! $undo instanceof LabelListUndo || ! $undo->restore_until->isFuture()) {
                    throw new ApiError(410, 'restore_expired', 'This label can no longer be brought back.');
                }
                // The person's lists, locked before the row is read, as ensure() does.
                $have = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->lockForUpdate()->get(['id', 'label_key', 'name', 'position']);
                $taken = $have->first(fn (LabelList $l): bool => $l->label_key === $key);
                if ($taken instanceof LabelList) {
                    throw self::exists($taken->name);
                }
                $position = min($undo->position, $have->count());
                LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('position', '>=', $position)->increment('position');
                // The same list again, by its number and the time it was made: a restored backup keeps it too.
                $same = LabelList::query()->whereKey($undo->id)->exists() ? [] : ['id' => $undo->id, 'created_at' => $undo->created_at];
                $list = (new LabelList)->forceFill([...$same, 'workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => $undo->label_key, 'name' => $undo->name,
                    'color' => $undo->color, 'icon' => $undo->icon, 'position' => $position]);
                $list->save();
                DeletionList::note('label_list', $list, back: true);
                $changed = $this->relabel($workspaceId, $userId, $undo->label_key, $undo->labels);
                $undo->delete();
                $this->renumber($workspaceId, $userId);

                return $list->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            // Another device made a list of this name in the same moment: nothing changed.
            throw self::exists($this->clashing($workspaceId, $userId, $key, 0));
        }
        LibraryFacets::forget($workspaceId, $userId);
        app(LibraryOrganiser::class)->forgetColors($workspaceId, $userId);
        app(AuditLog::class)->record('list_restored', null, null, "List brought back: {$list->name}");

        return ['data' => self::payload($list, $this->counts($workspaceId, $userId)[$list->label_key] ?? 0), 'changed' => $changed];
    }

    /**
     * The default labels the person has not got (POST /api/lists/defaults, a new account, the fill command; contract
     * 2.0.0-ce), at the end of the row in the table's order, named in [$language] (en or ur). A default is there when one
     * of their lists has its English or its Urdu name, capitals and spaces ignored, so none is ever added twice; only as
     * many as fit under MAX_LISTS are added. Returns the keys of those added (DEFAULTS' keys, whatever the language).
     *
     * @return list<string>
     */
    public function addDefaults(int $workspaceId, int $userId, string $language, bool $audit = true): array
    {
        $language = $language === 'ur' ? 'ur' : 'en';
        $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        $added = [];
        DB::transaction(function () use ($workspaceId, $userId, $language, &$added): void {
            // The person's lists, locked before the end of the row is read (as ensure() does).
            $have = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->lockForUpdate()->get(['label_key', 'position']);
            $present = [];
            foreach ($have as $list) {
                $present[self::squashed($list->label_key)] = true;
            }
            $room = max(0, self::MAX_LISTS - $have->count());
            $next = $have->isEmpty() ? 0 : (int) $have->max('position') + 1;
            $rows = [];
            foreach (self::DEFAULTS as $id => $default) {
                if (count($rows) >= $room) {
                    break;
                }
                if (isset($present[self::squashed($default['en'])]) || isset($present[self::squashed($default['ur'])])) {
                    continue;
                }
                $name = $default[$language];
                $rows[] = ['workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => self::key($name), 'name' => $name,
                    'color' => IconsAndColours::COLOURS[$default['color']], 'icon' => $default['icon'], 'position' => $next++, 'created_at' => now(), 'updated_at' => now()];
                $added[$id] = $name;
            }
            if ($rows === []) {
                return;
            }
            // Two devices asking at once for a person with no list to lock yet: the unique index keeps one of each.
            LabelList::query()->insertOrIgnore($rows);
            // Written without model events: the Library's counts are told themselves (a new list is an option).
            LibraryFacets::forget($workspaceId, $userId);
            $this->renumber($workspaceId, $userId);
        });
        if ($audit) {
            foreach ($added as $name) {
                app(AuditLog::class)->record('list_created', null, null, "List made: {$name}");
            }
        }

        return array_keys($added);
    }

    /**
     * Since 2.0.0-ce, while labels_v2 is on for the person: a label new to them (no list or label of theirs has it, a
     * fixed chip's word aside) is at most 30 characters, and makes at most 100 lists. Checked before a recording is
     * labelled (PATCH /api/sessions/{id} `labels`, POST /api/sessions/bulk `label`): 422 validation_failed under
     * [$field], or 409 label_limit_reached, and nothing changes. A quick check without a lock: true when the labels
     * bring one new to the person, and the caller's ensure() then counts the 100 again under its lock.
     *
     * @param  iterable<string|null>  $labels  as given, spaces cleaned but not cut (LibraryOrganiser::spacedLabel)
     */
    public function admit(int $workspaceId, int $userId, iterable $labels, string $field): bool
    {
        $given = [];
        foreach ($labels as $label) {
            if (is_string($label) && $label !== '' && ! self::reserved(self::key($label))) {
                $given[self::key($label)] ??= $label;
            }
        }
        if ($given === [] || ! $this->v2($workspaceId, $userId)) {
            return false;
        }
        $known = $this->knownKeys($workspaceId, $userId);
        $new = array_diff_key($given, $known);
        foreach ($new as $label) {
            if (mb_strlen($label) > self::MAX_NAME_V2) {
                throw self::tooLong($field);
            }
        }
        if ($new !== [] && count($known) + count($new) > self::MAX_LISTS) {
            throw self::full();
        }

        return $new !== [];
    }

    /**
     * PUT /api/lists/order: the person's lists in a new order. `keys` names every list of theirs exactly once, else
     * 422 and nothing moves.
     *
     * @param  list<mixed>  $keys
     * @return list<array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int}>
     */
    public function order(int $workspaceId, int $userId, array $keys): array
    {
        $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
        $wanted = array_map(fn (mixed $k): string => self::key(LibraryOrganiser::cleanLabel($k) ?? (is_string($k) ? $k : '')), $keys);
        $given = $wanted;
        sort($given);
        DB::transaction(function () use ($workspaceId, $userId, $wanted, $given): void {
            // Compared and moved under the lock: a list made or deleted by another device meanwhile is one of them too.
            $rows = $this->hold($workspaceId, $userId)->keyBy('label_key');
            $have = $rows->keys()->map(fn ($k): string => (string) $k)->sort()->values()->all();
            if ($given !== $have) {
                throw new ApiError(422, 'validation_failed', 'Name each of your lists once.', ['errors' => ['keys' => ['Name each of your lists once.']]]);
            }
            foreach ($wanted as $position => $key) {
                $list = $rows[$key];
                if ($list->position !== $position) {
                    $list->forceFill(['position' => $position])->save();
                }
            }
        });

        return $this->index($workspaceId, $userId);
    }

    /**
     * PUT /api/labels/color (2.0.0-i), kept on the list since 2.0.0-m: the colour of a label one of the person's
     * recordings carries (any #rrggbb, or none).
     */
    public function setColour(int $workspaceId, int $userId, string $spelt, ?string $color): void
    {
        if (self::reserved(self::key($spelt))) {
            // A label spelt as a fixed chip has no list: its colour stays where 2.0.0-i kept it.
            $row = ['workspace_id' => $workspaceId, 'user_id' => $userId, 'label_key' => self::key($spelt)];
            $color === null
                ? LabelColor::query()->where($row)->delete()
                : LabelColor::query()->upsert([[...$row, 'color' => $color, 'created_at' => now(), 'updated_at' => now()]],
                    ['workspace_id', 'user_id', 'label_key'], ['color', 'updated_at']);

            return;
        }
        $this->ensure($workspaceId, $userId, [$spelt]);
        LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('label_key', self::key($spelt))
            ->update(['color' => $color, 'updated_at' => now()]);
        // Written without model events: the Labels section's colour is read again (LibraryFacets).
        LibraryFacets::forget($workspaceId, $userId);
    }

    /**
     * The person's label colours, key => "#rrggbb", for the labels that have one.
     *
     * @return array<string, string>
     */
    public function colors(int $workspaceId, int $userId): array
    {
        // One read: the lists' colours, and (a label spelt as a fixed chip has no list) the colour 2.0.0-i kept for one.
        $reserved = DB::table('label_colors')->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereIn('label_key', self::RESERVED)
            ->select(['label_key', 'color', DB::raw('1 as fallback')]);
        $colors = [];
        foreach (DB::table('label_lists')->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereNotNull('color')
            ->select(['label_key', 'color', DB::raw('0 as fallback')])->unionAll($reserved)->get() as $row) {
            $colors[(string) $row->label_key] ??= strtolower((string) $row->color);
        }

        return $colors;
    }

    /** The colour fewest of the person's lists have, the earliest in the picker's order on a tie. */
    public function leastUsedColour(int $workspaceId, int $userId): string
    {
        $used = array_fill_keys(self::colours(), 0);
        foreach (LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereNotNull('color')->pluck('color') as $c) {
            $c = strtolower((string) $c);
            if (isset($used[$c])) {
                $used[$c]++;
            }
        }
        $best = self::colours()[0];
        foreach ($used as $colour => $n) {
            if ($n < $used[$best]) {
                $best = $colour;
            }
        }

        return $best;
    }

    /** @return array{key: string, name: string, color: string|null, icon: string|null, position: int, count: int} */
    private static function payload(LabelList $list, int $count): array
    {
        return ['key' => $list->label_key, 'name' => $list->name, 'color' => $list->color === null ? null : strtolower($list->color),
            // Since 2.0.0-ce, always: a name from the shared icon list, or null for the dot.
            'icon' => $list->icon, 'position' => $list->position, 'count' => $count];
    }

    private function find(int $workspaceId, int $userId, string $key): LabelList
    {
        $key = self::key(LibraryOrganiser::cleanLabel($key) ?? $key);
        $find = fn (): ?LabelList => LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('label_key', $key)->first();
        $list = $find();
        if ($list === null && in_array($key, array_map(self::key(...), $this->carried($workspaceId, $userId, true)), true)) {
            $this->ensure($workspaceId, $userId, $this->carried($workspaceId, $userId, true));
            $list = $find();
        }
        if (! $list instanceof LabelList) {
            throw new ApiError(404, 'list_not_found', 'List not found.');
        }

        return $list;
    }

    /**
     * A name the person can give a list: cleaned as a label, at most [$max] characters (the name the list already has
     * stays whatever its length), not a fixed chip's word, not another list's name.
     */
    private function freeName(int $workspaceId, int $userId, mixed $name, ?LabelList $self, int $max): string
    {
        $raw = LibraryOrganiser::spacedLabel($name) ?? '';
        if ($raw === '') {
            throw new ApiError(422, 'validation_failed', 'The name is required.', ['errors' => ['name' => ['The name is required.']]]);
        }
        if (mb_strlen($raw) > $max && $raw !== $self?->name) {
            if ($max === self::MAX_NAME_V2) {
                throw self::tooLong('name');
            }
            throw new ApiError(422, 'validation_failed', 'The name is at most :max characters.', ['errors' => ['name' => ['The name is at most '.$max.' characters.']]], values: ['max' => $max]);
        }
        if (self::reserved(self::key($raw))) {
            throw new ApiError(422, 'name_reserved', ':name is one of the fixed lists. Choose another name.', ['errors' => ['name' => ["{$raw} is one of the fixed lists."]]], values: ['name' => $raw]);
        }
        $other = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('label_key', self::key($raw))
            ->when($self !== null, fn ($q) => $q->whereKeyNot($self->id))->first();
        if ($other instanceof LabelList) {
            throw self::exists($other->name);
        }

        return $raw;
    }

    private static function exists(string $name): ApiError
    {
        return new ApiError(409, 'list_exists', 'You already have a list called :name.', ['name' => $name], values: ['name' => $name]);
    }

    /** Since 2.0.0-ce, while labels_v2 is on: the 101st list. */
    private static function full(): ApiError
    {
        return new ApiError(409, 'label_limit_reached', 'You can have at most :max labels.', values: ['max' => self::MAX_LISTS]);
    }

    /** Since 2.0.0-ce, while labels_v2 is on: a new name or label over 30 characters. */
    private static function tooLong(string $field): ApiError
    {
        return new ApiError(422, 'validation_failed', 'Use at most :max characters.', ['errors' => [$field => ['Use at most '.self::MAX_NAME_V2.' characters.']]], values: ['max' => self::MAX_NAME_V2]);
    }

    /** A list's colour: since 2.0.0-ce any "#rrggbb" (a preset or a custom colour), kept in lower case. */
    private static function colour(string $color): string
    {
        $color = strtolower(trim($color));
        if (preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
            throw new ApiError(422, 'validation_failed', 'Choose a colour.', ['errors' => ['color' => ['Choose a colour.']]]);
        }

        return $color;
    }

    /** A list's icon (since 2.0.0-ce): a name from the shared icon list, or null for the coloured dot. */
    private static function icon(?string $icon): ?string
    {
        if ($icon !== null && ! IconsAndColours::isIcon($icon)) {
            throw new ApiError(422, 'validation_failed', 'Choose an icon from the list.', ['errors' => ['icon' => ['Choose an icon from the list.']]]);
        }

        return $icon;
    }

    /** A name with capitals and spaces ignored: how a default label is found among the person's lists. */
    private static function squashed(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $name));
    }

    /**
     * The keys of the person's lists and of the labels their recordings carry (Trash too; a fixed chip's word aside):
     * everything that already is, or becomes on the next read, one of their lists.
     *
     * @return array<string, true>
     */
    private function knownKeys(int $workspaceId, int $userId): array
    {
        $known = [];
        foreach (LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->pluck('label_key') as $key) {
            $known[(string) $key] = true;
        }
        foreach ($this->carried($workspaceId, $userId, true) as $label) {
            if (! self::reserved(self::key($label))) {
                $known[self::key($label)] = true;
            }
        }

        return $known;
    }

    /**
     * Puts a list's label back on the recordings that lost it when it was deleted (restore()): those still there, Trash
     * included, and still the person's in this workspace; one that carries it again already, or has as many labels as a
     * recording can, is left as it is. Each gets the label as it spelt it. Returns how many recordings changed.
     *
     * @param  array<array-key, list<string>>  $spelt  the label as spelt => the recordings that carried it
     */
    private function relabel(int $workspaceId, int $userId, string $key, array $spelt): int
    {
        $ids = [];
        foreach ($spelt as $sessions) {
            foreach ($sessions as $id) {
                $ids[(string) $id] = true;
            }
        }
        // Still there, and still this person's in this workspace: nothing else is ever labelled. Locked before their labels
        // are read: a transcript stored or a rename in the same moment waits, and never stops an Undo that has a minute.
        $mine = [];
        ksort($ids);
        foreach (array_chunk(array_map(strval(...), array_keys($ids)), 500) as $chunk) {
            foreach (DB::table('capture_sessions')->whereIn('id', $chunk)->where('workspace_id', $workspaceId)->where('user_id', $userId)
                ->orderBy('id')->lockForUpdate()->pluck('id') as $id) {
                $mine[(string) $id] = true;
            }
        }
        $carrying = $counts = [];
        foreach (array_chunk(array_keys($mine), 500) as $chunk) {
            foreach (DB::table('session_labels')->whereIn('capture_session_id', $chunk)->get(['capture_session_id', 'label']) as $l) {
                $session = (string) $l->capture_session_id;
                $counts[$session] = ($counts[$session] ?? 0) + 1;
                if (self::key((string) $l->label) === $key) {
                    $carrying[$session] = true;
                }
            }
        }
        $rows = [];
        foreach ($spelt as $label => $sessions) {
            foreach ($sessions as $session) {
                $session = (string) $session;
                if (! isset($mine[$session]) || isset($carrying[$session]) || ($counts[$session] ?? 0) >= LibraryOrganiser::MAX_LABELS) {
                    continue;
                }
                // One label back on each recording, even one that carried it twice in other capitals.
                $rows[$session] = ['capture_session_id' => $session, 'label' => (string) $label];
                $carrying[$session] = true;
            }
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DB::table('session_labels')->insertOrIgnore($chunk);
        }
        self::touch(array_keys($rows));

        return count($rows);
    }

    /** The person's deleted lists whose minute is over: nothing brings them back now. */
    private function forgetExpired(int $workspaceId, int $userId): void
    {
        LabelListUndo::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->where('restore_until', '<=', now())->delete();
    }

    /**
     * The person's labels on this key: every recording of theirs in the workspace, those in Trash too (so a recording
     * brought back has the list's name), compared in PHP as setLabelColor does.
     *
     * @return list<object{id: int, capture_session_id: string, label: string}>
     */
    private function carriers(int $workspaceId, int $userId, string $key): array
    {
        return array_values(array_filter($this->labelsOf($workspaceId, $userId), fn (object $l): bool => self::key((string) $l->label) === $key));
    }

    /**
     * Every label on the person's recordings in the workspace (Trash too), locked until the transaction ends.
     *
     * @return list<object{id: int, capture_session_id: string, label: string}>
     */
    private function labelsOf(int $workspaceId, int $userId): array
    {
        return DB::table('session_labels')->join('capture_sessions', 'capture_sessions.id', '=', 'session_labels.capture_session_id')
            ->where('capture_sessions.workspace_id', $workspaceId)->where('capture_sessions.user_id', $userId)
            ->orderBy('session_labels.id')->lockForUpdate()
            ->get(['session_labels.id', 'session_labels.capture_session_id', 'session_labels.label'])->values()->all();
    }

    /** The person's lists numbered from 0 in their order (position, then age), with no gaps and no place twice. */
    private function renumber(int $workspaceId, int $userId): void
    {
        foreach ($this->rows($workspaceId, $userId) as $i => $list) {
            if ($list->position !== $i) {
                $list->forceFill(['position' => $i])->save();
            }
        }
    }

    /**
     * The name of the person's list a rename ran into: the one whose name matches ignoring capitals and accents (as
     * the database's collation does), else the name asked for.
     */
    private function clashing(int $workspaceId, int $userId, string $name, int $self): string
    {
        $fold = fn (string $s): string => mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($s, \Normalizer::FORM_D)));
        $other = LabelList::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)->whereKeyNot($self)->get(['name'])
            ->first(fn (LabelList $l): bool => $fold($l->name) === $fold($name));

        return $other instanceof LabelList ? $other->name : $name;
    }

    /**
     * The labels the person's recordings carry, each spelt as its first recording does.
     *
     * @return list<string>
     */
    private function carried(int $workspaceId, int $userId, bool $withTrashed): array
    {
        $out = [];
        DB::table('session_labels')->join('capture_sessions', 'capture_sessions.id', '=', 'session_labels.capture_session_id')
            ->where('capture_sessions.workspace_id', $workspaceId)->where('capture_sessions.user_id', $userId)
            ->when(! $withTrashed, fn ($q) => $q->whereNull('capture_sessions.deleted_at'))
            ->selectRaw('session_labels.label, MIN(session_labels.id) as first')->groupBy('session_labels.label')->orderBy('first')->get()
            ->each(function (object $l) use (&$out): void {
                $out[self::key((string) $l->label)] ??= (string) $l->label;
            });

        return array_values($out);
    }

    /**
     * How many of the person's recordings (not in Trash) carry each label, key => count.
     *
     * @return array<string, int>
     */
    private function counts(int $workspaceId, int $userId): array
    {
        $counts = [];
        DB::table('session_labels')->join('capture_sessions', 'capture_sessions.id', '=', 'session_labels.capture_session_id')
            ->where('capture_sessions.workspace_id', $workspaceId)->where('capture_sessions.user_id', $userId)->whereNull('capture_sessions.deleted_at')
            ->selectRaw('session_labels.label, COUNT(*) as aggregate')->groupBy('session_labels.label')->get()
            ->each(function (object $l) use (&$counts): void {
                $key = self::key((string) $l->label);
                $counts[$key] = ($counts[$key] ?? 0) + (int) $l->aggregate;
            });

        return $counts;
    }

    /** @param list<string> $ids recordings whose labels changed: a new updated_at, so the other devices sync them */
    private static function touch(array $ids): void
    {
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            DB::table('capture_sessions')->whereIn('id', $chunk)->update(['updated_at' => now()]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Sidebar;

use App\Models\User;
use App\Services\InterfaceFlags;
use App\Support\Api\FieldErrors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The person's own sidebar (contract 2.0.0-cg, docs/API.md "Customizing the sidebar"): the order of its items by fixed
 * ids, the hidden ones, names under the icons or icons only, the items already seen and the phone's bottom-bar tabs.
 * Kept for the person, not a workspace or a device, so every app draws the same. Only what differs from the default is
 * stored: a person who changed nothing follows the default as it is at the time (with the Call Assistant's names or
 * without). Everything read or sent goes through the same normalizing, so every app gets a layout it can draw.
 */
final class SidebarLayout
{
    /** Every item, in the default order (2.0.0-cg). A later item gets a new id here, in its default place. */
    public const IDS = ['record', 'library', 'projects', 'live', 'coach', 'ask', 'activity', 'help', 'settings', 'account'];

    /** The default order with the Call Assistant's names (`ca_names`): Coach and Ask before Live, as the rail is today. */
    public const NAMED_IDS = ['record', 'library', 'projects', 'coach', 'ask', 'live', 'activity', 'help', 'settings', 'account'];

    /** The ids of 2.0.0-cg: seen by everyone from the start, so only a later item gets its "New" dot. */
    public const FIRST_IDS = self::IDS;

    /** Always first. */
    public const FIRST = 'record';

    /** Always last, in this order. */
    public const LAST = ['settings', 'account'];

    /** Never hidden. */
    public const LOCKED = ['record', 'settings', 'account'];

    /** The items the phone's bottom bar can have as tabs, and its default tabs. */
    public const PHONE = ['library', 'projects', 'live', 'coach', 'ask', 'activity'];

    public const PHONE_DEFAULT = ['library', 'projects', 'live', 'ask'];

    public const PHONE_MAX = 4;

    /** The most ids a list may carry, and the longest id, in a PUT. */
    public const MAX_IDS = 50;

    public const MAX_ID_LENGTH = 40;

    /** The fields a PUT may carry. */
    private const FIELDS = ['order', 'hidden', 'names', 'seen', 'phone_tabs', 'reset'];

    /** The lists among them. */
    private const LISTS = ['order', 'hidden', 'seen', 'phone_tabs'];

    public function __construct(private readonly InterfaceFlags $flags) {}

    /**
     * GET /api/settings/sidebar: the layout, what is new, whether it is the default's, the version, and the default.
     *
     * @return array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, new: list<string>, phone_tabs: list<string>, is_default: bool, version: int, updated_at: string|null, default: array{order: list<string>, hidden: list<string>, names: bool, phone_tabs: list<string>}}
     */
    public function payload(User $user, ?int $workspaceId): array
    {
        $default = $this->defaults($user, $workspaceId);
        $layout = self::layout($this->stored($user), $default);

        return [
            'order' => $layout['order'],
            'hidden' => $layout['hidden'],
            'names' => $layout['names'],
            'seen' => $layout['seen'],
            'new' => array_values(array_diff($layout['order'], $layout['seen'])),
            'phone_tabs' => $layout['phone_tabs'],
            'is_default' => self::sameLayout($layout, $default),
            'version' => (int) $user->getAttribute('sidebar_version'),
            'updated_at' => $user->getAttribute('sidebar_updated_at')?->toIso8601ZuluString(),
            'default' => $default,
        ];
    }

    /** `GET /api/config`'s `sidebar`: the version the apps compare with theirs. @return array{version: int} */
    public function config(User $user): array
    {
        return ['version' => (int) $user->getAttribute('sidebar_version')];
    }

    /**
     * PUT /api/settings/sidebar: any of order, hidden, names, seen and phone_tabs, or reset. What is left out stays as
     * it was; reset puts the layout back to the default and keeps what was seen. One version per PUT.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, ?int $workspaceId, array $input): void
    {
        $input = self::checked($input);
        $default = $this->defaults($user, $workspaceId);

        DB::transaction(function () use ($user, $input, $default): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $layout = self::layout($this->stored($locked), $default);
            if (($input['reset'] ?? false) === true) {
                $layout = [...$default, 'seen' => $layout['seen']];
            }
            foreach (['order', 'hidden', 'names', 'phone_tabs'] as $field) {
                if (array_key_exists($field, $input)) {
                    $layout[$field] = $input[$field];
                }
            }
            // What is seen on one device is never new again on another.
            $layout['seen'] = [...$layout['seen'], ...($input['seen'] ?? [])];
            $layout = self::layout($layout, $default);

            $changes = ['sidebar' => json_encode(self::differences($layout, $default), JSON_THROW_ON_ERROR),
                'sidebar_version' => (int) $locked->getAttribute('sidebar_version') + 1, 'sidebar_updated_at' => now()];
            $locked->forceFill($changes)->save();
            $user->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
        });
    }

    /**
     * The default layout for [$user] now: the order follows the Call Assistant's names.
     *
     * @return array{order: list<string>, hidden: list<string>, names: bool, phone_tabs: list<string>}
     */
    public function defaults(User $user, ?int $workspaceId): array
    {
        $named = $this->flags->active(InterfaceFlags::CA_NAMES, $user, $workspaceId);

        return ['order' => $named ? self::NAMED_IDS : self::IDS, 'hidden' => [], 'names' => true, 'phone_tabs' => self::PHONE_DEFAULT];
    }

    /**
     * [$saved] (what was stored, or a whole layout to clean) made whole and normalized against [$default].
     *
     * @param  array<string, mixed>|null  $saved
     * @param  array{order: list<string>, hidden: list<string>, names: bool, phone_tabs: list<string>}  $default
     * @return array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, phone_tabs: list<string>}
     */
    public static function layout(?array $saved, array $default): array
    {
        $saved ??= [];
        $order = self::order(is_array($saved['order'] ?? null) ? $saved['order'] : $default['order'], $default['order']);
        $hidden = array_values(array_intersect($order, array_diff(self::ids($saved['hidden'] ?? []), self::LOCKED)));
        $seen = array_values(array_intersect(self::IDS, self::ids(is_array($saved['seen'] ?? null) ? $saved['seen'] : self::FIRST_IDS)));
        $tabs = array_slice(array_values(array_unique(array_intersect(self::ids($saved['phone_tabs'] ?? []), self::PHONE))), 0, self::PHONE_MAX);

        return ['order' => $order, 'hidden' => $hidden, 'names' => is_bool($saved['names'] ?? null) ? $saved['names'] : $default['names'],
            'seen' => $seen, 'phone_tabs' => $tabs !== [] ? $tabs : $default['phone_tabs']];
    }

    /**
     * Every known id once, in [$ids]' order: an unknown id and a repeat are dropped, a missing one goes back right after
     * the nearest id before it in [$default] that is in the list (first when there is none); then Record first and
     * Settings and the account last.
     *
     * @param  array<mixed>  $ids
     * @param  list<string>  $default
     * @return list<string>
     */
    public static function order(array $ids, array $default): array
    {
        $order = array_values(array_unique(array_intersect(self::ids($ids), $default)));
        foreach ($default as $i => $id) {
            if (in_array($id, $order, true)) {
                continue;
            }
            $at = 0;
            for ($before = $i - 1; $before >= 0; $before--) {
                $found = array_search($default[$before], $order, true);
                if ($found !== false) {
                    $at = $found + 1;
                    break;
                }
            }
            array_splice($order, $at, 0, [$id]);
        }
        $middle = array_values(array_filter($order, fn (string $id): bool => ! in_array($id, self::LOCKED, true)));

        return [self::FIRST, ...$middle, ...self::LAST];
    }

    /**
     * [$order] with the items a console drew ([$drawn], in their new order) in the slots drawn items had: the others
     * (an item that console doesn't draw) keep theirs, as the apps' Customize mode does.
     *
     * @param  list<string>  $order
     * @param  list<string>  $drawn
     * @return list<string>
     */
    public static function withDrawnOrder(array $order, array $drawn): array
    {
        $next = $drawn;
        $out = [];
        foreach ($order as $id) {
            $out[] = in_array($id, $drawn, true) ? (string) array_shift($next) : $id;
        }

        return $out;
    }

    /** The stored row, or null when there is none or it cannot be read (then logged, by the person's id only). @return array<string, mixed>|null */
    private function stored(User $user): ?array
    {
        $raw = $user->getAttribute('sidebar');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $saved = json_decode($raw, true);
        if (is_array($saved) && ! array_is_list($saved) && self::readable($saved)) {
            return $saved;
        }
        Log::warning('Sidebar layout could not be read; the default is used', ['user_id' => $user->id]);

        return null;
    }

    /** Whether each stored field has its shape: lists of strings, and names true or false. @param array<string, mixed> $saved */
    private static function readable(array $saved): bool
    {
        foreach (self::LISTS as $list) {
            if (array_key_exists($list, $saved) && (! is_array($saved[$list]) || ! array_is_list($saved[$list])
                || array_filter($saved[$list], fn (mixed $id): bool => ! is_string($id)) !== [])) {
                return false;
            }
        }

        return ! array_key_exists('names', $saved) || is_bool($saved['names']);
    }

    /**
     * What the layout changes of the default, the only part stored (and every id seen): a field like the default's is
     * left out, so it follows the default later.
     *
     * @param  array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, phone_tabs: list<string>}  $layout
     * @param  array{order: list<string>, hidden: list<string>, names: bool, phone_tabs: list<string>}  $default
     * @return array<string, mixed>
     */
    private static function differences(array $layout, array $default): array
    {
        return array_filter(['order' => $layout['order'] !== $default['order'] ? $layout['order'] : null,
            'hidden' => $layout['hidden'] !== [] ? $layout['hidden'] : null,
            'names' => $layout['names'] !== $default['names'] ? $layout['names'] : null,
            'phone_tabs' => $layout['phone_tabs'] !== $default['phone_tabs'] ? $layout['phone_tabs'] : null,
            'seen' => $layout['seen']], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array{order: list<string>, hidden: list<string>, names: bool, seen: list<string>, phone_tabs: list<string>}  $layout
     * @param  array{order: list<string>, hidden: list<string>, names: bool, phone_tabs: list<string>}  $default
     */
    private static function sameLayout(array $layout, array $default): bool
    {
        return $layout['order'] === $default['order'] && $layout['hidden'] === [] && $layout['names'] === $default['names']
            && $layout['phone_tabs'] === $default['phone_tabs'];
    }

    /** The strings of [$list] (anything else dropped). @return list<string> */
    private static function ids(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * A PUT's body, checked for its shape: lists of at most 50 strings of at most 40 characters, names and reset true
     * or false, and at least one field. Unknown ids are no error (the normalizing drops them).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function checked(array $input): array
    {
        $input = array_intersect_key($input, array_flip(self::FIELDS));
        if ($input === []) {
            throw FieldErrors::fail(array_map(fn (): array => [['required', 'Send order, hidden, names, seen, phone_tabs or reset.']], array_flip(self::FIELDS)));
        }
        $strict = fn (string $attribute, mixed $value, \Closure $fail) => is_bool($value) ? null : $fail('The :attribute field must be true or false.');
        $rules = ['names' => ['sometimes', $strict], 'reset' => ['sometimes', $strict]];
        foreach (self::LISTS as $list) {
            $rules[$list] = ['sometimes', 'list', 'max:'.self::MAX_IDS];
            $rules[$list.'.*'] = ['string', 'max:'.self::MAX_ID_LENGTH];
        }

        return FieldErrors::validate($input, $rules);
    }
}

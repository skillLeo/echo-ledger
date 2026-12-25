<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use Illuminate\Support\Number;

/**
 * A project's member avatars (projects_v2, PROJECTS_REDESIGN.md 2 and 3: its card on All projects and its page's header,
 * drawn by x-el.v2.avatar-stack): the people its Members tab shows the person (ProjectMembers), the person first as
 * "(you)", then the others in the tab's order. Up to three faces, then how many more. Names only, never an address:
 * someone known by an address alone (a people-only share link's) has no name to show, so they are one of the more.
 * Nothing while nobody else can open the project, not the person's own face alone.
 */
final class MemberAvatars
{
    /** Faces drawn before "+N". */
    public const SHOWN = 3;

    /**
     * The stack for ProjectMembers' rows of a project of [$me]'s, or null when nobody else can open it. Each face has
     * the person's name and their look (PersonAvatar: their photo, else their initials on their colour, as the Members
     * tab draws them), and nothing else: no address reaches the page.
     *
     * @param  array{people: list<array{name: string|null, email: string|null, person: User|null}>}  $members
     * @return array{faces: list<array{name: string, look: array{photo: string|null, initials: string, color: int}}>, more: int, moreLabel: string|null, label: string}|null
     */
    public static function of(array $members, User $me): ?array
    {
        if ($members['people'] === []) {
            return null;
        }
        $named = [['name' => filled($me->name) ? __(':name (you)', ['name' => $me->name]) : __('You'), 'look' => PersonAvatar::of($me)]];
        $unnamed = 0;
        foreach ($members['people'] as $member) {
            if (filled($member['name'])) {
                $named[] = ['name' => (string) $member['name'], 'look' => PersonAvatar::of($member['person'], $member['name'], $member['email'])];
            } else {
                $unnamed++;
            }
        }
        $faces = array_slice($named, 0, self::SHOWN);
        $more = count($named) - count($faces) + $unnamed;
        $moreLabel = $more > 0 ? __(':count more', ['count' => Number::format($more)]) : null;

        return ['faces' => $faces, 'more' => $more, 'moreLabel' => $moreLabel,
            'label' => __('Members: :names', ['names' => self::list([...array_column($faces, 'name'), ...($moreLabel !== null ? [$moreLabel] : [])])])];
    }

    /**
     * "Ali, Sara and 2 more" in the console's language ("علی، سارہ اور 2 مزید").
     *
     * @param  list<string>  $items
     */
    private static function list(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : __(':first and :second', ['first' => implode(__(', '), $items), 'second' => (string) $last]);
    }
}

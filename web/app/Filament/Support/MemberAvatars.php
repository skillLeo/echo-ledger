<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\User;
use Illuminate\Support\Number;

/**
 * A project's member avatars (projects_v2, PROJECTS_REDESIGN.md 2 and 3: its card on All projects and its page's header,
 * drawn by x-el.v2.avatar-stack): the people its Members tab shows the person (ProjectMembers), the person first as
 * "(you)", then the others in the tab's order. Up to three faces, then how many more. Names only, never an address:
 * someone known by an address alone (a people-only share link's), or whose name is one, has no name to show, so they are
 * one of the more. Nothing while nobody else can open the project, not the person's own face alone or a second time: their
 * own address on a link, or the project sent to themselves, is nobody else.
 */
final class MemberAvatars
{
    /** Faces drawn before "+N". */
    public const SHOWN = 3;

    /** An address where a name goes ("omar@example.com", "Omar <omar@example.com>"). */
    private const ADDRESS = '/[^\s@]+@[^\s@]+\.[^\s@]+/u';

    /**
     * The stack for ProjectMembers' rows of a project of [$me]'s, or null when nobody else can open it. Each face has
     * the person's name and their look (PersonAvatar: their photo, else their initials on their colour, as the Members
     * tab draws them), and nothing else: no address reaches the page.
     *
     * @param  array{people: list<array{who: string, name: string|null, email: string|null, person: User|null}>}  $members
     * @return array{faces: list<array{name: string, look: array{photo: string|null, initials: string, color: int}}>, more: int, moreLabel: string|null, label: string}|null
     */
    public static function of(array $members, User $me): ?array
    {
        // Without the person's own rows; someone known by an address alone has it in `who`.
        $others = array_filter($members['people'], fn (array $m): bool => ! ($m['person']?->is($me) ?? false)
            && ! User::sameAddress((string) $me->email, $m['email'] ?? $m['who']));
        if ($others === []) {
            return null;
        }
        $mine = self::name($me->name);
        $named = [['name' => $mine !== null ? __(':name (you)', ['name' => $mine]) : __('You'), 'look' => PersonAvatar::of($me)]];
        $unnamed = 0;
        foreach ($others as $member) {
            $name = self::name($member['name']);
            if ($name !== null) {
                $named[] = ['name' => $name, 'look' => PersonAvatar::of($member['person'], $name, $member['email'])];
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

    /** A name to show, or null for none: a blank one, or an address. */
    private static function name(?string $name): ?string
    {
        return filled($name) && preg_match(self::ADDRESS, (string) $name) !== 1 ? (string) $name : null;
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

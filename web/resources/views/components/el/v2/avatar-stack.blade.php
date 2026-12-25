{{--
    projects_v2: a project's member avatars on its card on All projects and in its page's header (PROJECTS_REDESIGN.md 2
    and 3), as App\Filament\Support\MemberAvatars worked them out: up to three faces (the person's photo, else their
    initials on their colour, x-el.avatar), then "+N", each with its name on hover (title). For a screen reader the whole
    stack is one picture named "Members: Ali, Sara and 2 more", in the header and in a card's link alike: the faces are
    hidden from it, so it says each name once. Each face is cut out of the one before it and they overlap toward the
    reading end, so right to left the other way. Names only: the stack is given no address.

    stack: MemberAvatars::of(). size: sm (24 px, a card), md (28 px, a project's header).
--}}
@props(['stack', 'size' => 'sm'])
<span {{ $attributes->class(['v2-faces', 'v2-faces--'.$size]) }} role="img" aria-label="{{ $stack['label'] }}" data-project-members="{{ count($stack['faces']) + $stack['more'] }}">
    @foreach ($stack['faces'] as $face)
        <span class="v2-faces-face" title="{{ $face['name'] }}" aria-hidden="true" data-project-member><x-el.avatar :look="$face['look']" /></span>
    @endforeach
    @if ($stack['more'] > 0)
        <span class="v2-faces-more" title="{{ $stack['moreLabel'] }}" aria-hidden="true" data-project-members-more="{{ $stack['more'] }}"><span class="v2-faces-count" dir="ltr">+{{ \Illuminate\Support\Number::format($stack['more']) }}</span></span>
    @endif
</span>

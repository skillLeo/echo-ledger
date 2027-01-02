{{--
    A project's Members (UX-09), as the apps' MembersTab: who can open it (you; the teammates it was sent to, or a
    project it sits in was; the people of its share links; anyone with a link), its open share links with how often
    each was viewed, and Share and Send to a teammate…. A line of the console's words reads in the page's direction (an
    email in it isolated), as the apps' Said; a person's name in its own.
--}}
@php($me = auth()->user())
@php($note = $members['shared']
    ? __('Only you and these can open :name. Change who can from Share.', ['name' => $client->name])
    : __('Only you can open :name: a project is private until you share it, even in a team.', ['name' => $client->name]))
<div class="v2-stack v2-narrow v2-members" data-members>
    <section aria-labelledby="members-title">
        <h2 class="v2-group-title" id="members-title">{{ __('Who can open it') }}</h2>
        <ul class="v2-list" aria-label="{{ __('Members') }}">
            <li class="v2-row" data-member="you">
                <x-el.avatar :person="$me" size="list" />
                <span class="v2-row-main">
                    <span class="v2-row-title">{{ __(':name (you)', ['name' => $me->name ?: $me->email]) }}</span>
                    <span class="v2-row-meta">{{ __('Created by you') }}</span>
                </span>
            </li>
            @foreach ($members['people'] as $member)
                <li class="v2-row" data-member wire:key="member-{{ md5($member['email'] ?? $member['who']) }}">
                    <x-el.avatar :person="$member['person']" :name="$member['email'] !== null ? $member['who'] : null" :email="$member['email'] ?? $member['who']" size="list" />
                    <span class="v2-row-main">
                        <span class="v2-row-title" dir="auto">{{ $member['who'] }}</span>
                        <span class="v2-row-meta">@if ($member['email'] !== null)<bdi dir="ltr">{{ $member['email'] }}</bdi> · @endif{{ $member['how'] }}</span>
                    </span>
                </li>
            @endforeach
            @if ($members['anyone'] !== null)
                <li class="v2-row" data-member="anyone">
                    <span class="v2-row-tile"><x-el.v2.icon name="link" /></span>
                    <span class="v2-row-main">
                        <span class="v2-row-title">{{ $members['anyone']['who'] }}</span>
                        <span class="v2-row-meta">{{ $members['anyone']['how'] }}</span>
                    </span>
                </li>
            @endif
        </ul>
        <p class="v2-help v2-members-note">{{ $note }}</p>
    </section>

    @if ($members['links'] !== [])
        <section aria-labelledby="members-links">
            <h2 class="v2-group-title" id="members-links">{{ __('Share links') }}</h2>
            <ul class="v2-list" aria-label="{{ __('Share links') }}">
                @foreach ($members['links'] as $link)
                    <li class="v2-row" data-member-link wire:key="member-link-{{ $link['id'] }}">
                        <span class="v2-row-tile"><x-el.v2.icon name="link" /></span>
                        <span class="v2-row-main">
                            <span class="v2-row-title">{{ $link['who'] }}</span>
                            <span class="v2-row-meta">{{ $link['about'] }}</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    {{-- What came in by itself (LinkYes): its own share links show it only after the yes, which stands here and can be taken back. Never what is in its folders. --}}
    @if ($linkYes || $linkWaits > 0)
        <div class="v2-members-actions" data-link-yes="{{ $linkYes ? 'stop' : 'ask' }}">
            <p class="v2-help v2-members-note">{{ $linkYes ? __("The project's own share links also show recordings that come in by themselves.")
                : trans_choice(":count recording came into this project by itself. The project's own share links don't show it.|:count recordings came into this project by themselves. The project's own share links don't show them.", $linkWaits, ['count' => $linkWaits]) }}</p>
            @if ($saysLinkYes)
                <button type="button" class="v2-btn v2-btn-secondary" wire:click="{{ $linkYes ? 'stopShowingWhatComes' : "mountAction('showWhatComes')" }}">{{ $linkYes ? __('Stop showing them') : __('Show them…') }}</button>
            @endif
        </div>
    @endif
    @if ($linkFolders > 0)
        <p class="v2-help v2-members-note" data-link-yes="folders">{{ trans_choice(":count recording in the folders of this project came in by itself. The project's own share links don't show it.|:count recordings in the folders of this project came in by themselves. The project's own share links don't show them.", $linkFolders, ['count' => $linkFolders]) }}</p>
    @endif

    <div class="v2-members-actions">
        <button type="button" class="v2-btn v2-btn-secondary" wire:click="mountAction('share')"><x-el.v2.icon name="share" />{{ __('Share') }}</button>
        <button type="button" class="v2-btn v2-btn-secondary" wire:click="mountAction('send')" title="{{ __('They can open it, read-only and kept current, until you stop sharing') }}"><x-el.v2.icon name="users" />{{ __('Send to a teammate…') }}</button>
    </div>
</div>

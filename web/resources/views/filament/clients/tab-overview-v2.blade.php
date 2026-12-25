{{--
    A project's Overview in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 3; the apps' ProjectOverview.tsx):
    while its AI is on, what it is and where it stands, as the server's summary says it (PD3: its goal, open questions
    and decisions, each line from a call linked to that moment); an Ask box that asks in Ask; its five newest recordings
    with View all. A project with nothing in it yet shows three first steps instead: Record here, Request files, Add a
    filing rule.
--}}
<div class="v2-po" data-project-overview>
    @if ($steps !== [])
        <section class="v2-po-card" aria-labelledby="po-start" data-project-steps>
            <h3 id="po-start" class="v2-po-title">{{ __('Get started') }}</h3>
            <ol class="v2-po-steps">
                @if (isset($steps['record']))
                    <li class="v2-po-step">
                        <x-el.v2.icon name="record" />
                        <span class="v2-po-step-text"><a class="v2-po-step-link" href="{{ $steps['record'] }}" data-step="record">{{ __('Record here') }}</a><span class="v2-po-muted">{{ __('A call or meeting you record goes straight into :name.', ['name' => $client->name]) }}</span></span>
                    </li>
                @endif
                @if (isset($steps['request']))
                    <li class="v2-po-step">
                        <x-el.v2.icon name="inbox" />
                        <span class="v2-po-step-text"><a class="v2-po-step-link" href="{{ $steps['request'] }}" data-step="request">{{ __('Request files') }}</a><span class="v2-po-muted">{{ __('Send a link; voice notes and files people send land here.') }}</span></span>
                    </li>
                @endif
                @if (isset($steps['rule']))
                    <li class="v2-po-step">
                        <x-el.v2.icon name="tune" />
                        <span class="v2-po-step-text"><button type="button" class="v2-po-step-link" wire:click="setTab('settings')" data-step="rule">{{ __('Add a filing rule') }}</button><span class="v2-po-muted">{{ __('Calls that match a rule go into this project by themselves.') }}</span></span>
                    </li>
                @endif
            </ol>
        </section>
    @endif

    @if ($summary !== null)
        {{-- The server's summary (PD3, ProjectOverview): read from the brief and memory its AI keeps; its first brief
             being written says so, and the page refreshes until it is. --}}
        <section class="v2-po-card" aria-labelledby="po-summary" data-project-summary="{{ $summary['status'] }}">
            <h3 id="po-summary" class="v2-po-title">{{ __('Summary') }}</h3>
            @if ($summary['what'])
                <p class="v2-po-what" dir="auto">{{ $summary['what'] }}</p>
            @endif
            @foreach (['open' => __('Open questions'), 'decisions' => __('Decisions')] as $key => $label)
                @if ($summary[$key] !== [])
                    <h4 class="v2-po-subtitle">{{ $label }}</h4>
                    <ul class="v2-po-lines" data-summary="{{ $key }}">
                        @foreach ($summary[$key] as $line)
                            <li>
                                <span dir="auto">{{ $line['text'] }}</span>
                                @if ($line['day'] || $line['url'])
                                    <span class="v2-po-line-meta">
                                        @if ($line['day'])<time class="v2-po-muted">{{ $line['day'] }}</time>@endif
                                        @if ($line['url'])<a class="v2-po-at" href="{{ $line['url'] }}" wire:navigate data-summary-call>{{ $line['from'] }}</a>@endif
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endforeach
            @if ($summary['status'] === 'working' && ! $summary['what'] && $summary['open'] === [] && $summary['decisions'] === [])
                <p class="v2-po-muted" role="status" data-summary-working>{{ __('Writing the summary. This updates by itself.') }}</p>
            @endif
        </section>
    @endif

    @if ($canAsk)
        <form class="v2-po-ask" wire:submit="askFromOverview" data-project-ask>
            <label class="el-sr" for="po-question">{{ __('Ask anything about this project') }}</label>
            <x-el.v2.icon name="sparkle" />
            <input id="po-question" type="text" class="v2-po-ask-input" maxlength="500" wire:model="question" dir="auto"
                placeholder="{{ __('Ask anything about this project') }}">
            <button type="submit" class="v2-po-ask-btn">{{ __('Ask') }}</button>
        </form>
    @endif

    @if ($recent !== [])
        <section class="v2-po-card" aria-labelledby="po-recent" data-project-recent>
            <div class="v2-po-head">
                <h3 id="po-recent" class="v2-po-title">{{ __('Recent') }}</h3>
                @if ($total > count($recent))
                    <button type="button" class="v2-po-all" wire:click="viewAllRecordings" data-project-view-all>{{ __('View all :count', ['count' => \Illuminate\Support\Number::format($total)]) }}</button>
                @endif
            </div>
            <ul class="v2-po-recent">
                @foreach ($recent as $item)
                    <li>
                        <a class="v2-po-rec" href="{{ $item['url'] }}" data-recent="{{ $item['id'] }}">
                            <x-el.v2.icon :name="$item['icon']" />
                            <span class="v2-po-rec-title" dir="auto"><bdi>{{ $item['title'] }}</bdi></span>
                            <time class="v2-po-muted" datetime="{{ $item['iso'] }}">{{ $item['when'] }}</time>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>

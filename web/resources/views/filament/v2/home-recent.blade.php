{{--
    Home's "Recent recordings" in the new design (App\Filament\Widgets\V2RecentRecordingsWidget): the last five, each a
    link to its page with the source's mark, the title, the time and the length, as the apps' Home lists them; a row's
    state ("Failed · Retry", "Waiting to upload"…) as its Library row says it.
--}}
<x-filament-widgets::widget>
    <section class="v2-group" aria-labelledby="home-recent" data-home-recent>
        <div class="flex items-center justify-between gap-3">
            <h2 class="v2-group-title" id="home-recent">{{ __('Recent recordings') }}</h2>
            <a href="{{ $library }}" class="v2-link v2-group-title">{{ __('Open Library') }}</a>
        </div>
        @if ($rows === [])
            <p class="v2-help" data-home-recent-empty>{{ __('Your recordings appear here once you record a call or import a file.') }}</p>
            {{-- The first page of a new account is all zeros: here is the first step. --}}
            <div class="v2-home-first" data-home-first>
                <a href="{{ \App\Filament\Pages\GetTheApps::getUrl() }}" class="v2-btn v2-btn-primary">{{ __('Get the apps') }}</a>
                @if (\App\Filament\Pages\Upload::canAccess())
                    <a href="{{ \App\Filament\Pages\Upload::getUrl() }}" class="v2-btn v2-btn-secondary">{{ __('Upload') }}</a>
                @endif
            </div>
        @else
            <ul class="v2-list">
                @foreach ($rows as $row)
                    <li>
                        <a href="{{ $row['url'] }}" class="v2-row" data-recent="{{ $row['id'] }}">
                            @include('filament.v2.components.source-logo', ['app' => $row['app'], 'device' => $row['device_kind'], 'label' => $row['source_words'], 'fallback' => $row['icon']])
                            <span class="v2-row-main">
                                @if ($row['file_title'])
                                    <span class="v2-row-title is-name" dir="auto" title="{{ $row['title'] }}">@include('filament.v2.name', ['name' => $row['title']])</span>
                                @else
                                    <span class="v2-row-title" dir="auto">{{ $row['title'] }}</span>
                                @endif
                                @if ($row['status'] !== null)
                                    <span class="v2-lib-line">
                                        <span @class(['v2-status', 'is-'.$row['status']['tone']]) data-recent-status="{{ $row['status']['state'] }}">
                                            <x-el.v2.icon :name="$row['status']['icon']" />{{ $row['status']['label'] }}
                                        </span>
                                        @include('filament.v2.row-line')
                                    </span>
                                @else
                                    @include('filament.v2.row-line')
                                @endif
                            </span>
                            <span class="v2-row-value">
                                <span>{{ $row['time'] }}</span>
                                @if ($row['length'] !== '')<span dir="ltr">{{ $row['length'] }}</span>@endif
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-filament-widgets::widget>

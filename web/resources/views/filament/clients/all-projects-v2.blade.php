{{--
    All projects in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 2, as the apps' AllProjects.tsx): the tabs
    Your projects, Archived and Shared with me, a search through every level, Sort (Last activity, Name, Date created)
    and Grid or List, both kept for the person; each project a card or a row (its mark, name, counts, pin and, while
    someone else can open it, its member avatars), pinned first. The whole card opens it; its chevron, a right click and
    Shift+F10 open the project menu. With no project yet: what a project is and Create your first project, as without
    the flag. Title, line, Request files and New project are the page's header.
--}}
@php
    $data = $this->allProjects();
    $tabs = ['mine' => __('Your projects'), 'archived' => __('Archived')] + ($data['sharing'] ? ['shared' => __('Shared with me')] : []);
    $sorts = array_map(fn (string $label): string => __($label), \App\Filament\Support\AllProjectsV2::SORTS);
    $sortWords = __('Sort: :sort', ['sort' => $sorts[$data['sort']]]);
    $first = ! \App\Services\Workspaces\ConsoleAccess::readOnly() && \App\Filament\Resources\Clients\ClientResource::canCreate();
    $searching = trim($this->find) !== '';
@endphp
<div class="v2-ap-page" data-all-projects="{{ $data['tab'] }}">
    @include('filament.v2.object-menus', ['menus' => $this->objectMenus()])
    @if ($data['none'])
        <div class="fi-ta-empty-state" role="status" data-projects-none>
            <div class="fi-ta-empty-state-content">
                <div class="fi-ta-empty-state-icon-bg">{{ \Filament\Support\generate_icon_html(\Filament\Support\Icons\Heroicon::OutlinedFolder, size: \Filament\Support\Enums\IconSize::Large) }}</div>
                <h2 class="fi-ta-empty-state-heading">{{ __('No projects yet') }}</h2>
                <p class="fi-ta-empty-state-description">@include('filament.clients.first-project')</p>
                @if ($first)
                    <div class="fi-ta-actions fi-align-center fi-wrapped">
                        <x-filament::button wire:click="mountAction('firstProject')" icon="heroicon-o-plus" data-first-project>{{ __('Create your first project') }}</x-filament::button>
                    </div>
                @endif
            </div>
        </div>
    @else
        <nav class="el-tabbar v2-ap-tabs" role="tablist" aria-label="{{ \App\Support\PlaceNames::t('name') }}">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" id="ap-tab-{{ $key }}" aria-controls="ap-panel" aria-selected="{{ $data['tab'] === $key ? 'true' : 'false' }}"
                    wire:click="showTab('{{ $key }}')" wire:key="ap-tab-{{ $key }}" data-projects-tab="{{ $key }}">{{ $label }}@if (($data['counts'][$key] ?? 0) > 0)<span class="el-tab-count" aria-label=", {{ $data['counts'][$key] }}">{{ \Illuminate\Support\Number::format($data['counts'][$key]) }}</span>@endif</button>
            @endforeach
        </nav>
        <div role="tabpanel" id="ap-panel" aria-labelledby="ap-tab-{{ $data['tab'] }}">
            <div class="v2-ap-toolbar">
                <label class="v2-ap-search">
                    <span class="el-sr">{{ __('Search projects') }}</span>
                    <x-el.v2.icon name="search" />
                    <input type="search" class="v2-ap-search-input" placeholder="{{ __('Search projects') }}" wire:model.live.debounce.300ms="find" data-projects-search>
                </label>
                @if ($data['tab'] !== 'shared')
                    <div class="v2-ap-sort" x-data="{ menu: false }" x-on:keydown.escape.stop="menu = false" x-on:click.outside="menu = false">
                        <button type="button" class="v2-ap-sort-btn" aria-haspopup="menu" aria-expanded="false" x-bind:aria-expanded="menu ? 'true' : 'false'"
                            x-on:click="menu = ! menu" data-projects-page-sort>
                            <x-el.v2.icon name="sort" /><span>{{ $sortWords }}</span><x-el.v2.icon name="chevron-down" />
                        </button>
                        <div class="v2-pv2-sort-menu v2-ap-sort-menu" role="menu" aria-label="{{ __('Sort projects') }}" x-show="menu" x-cloak>
                            @foreach ($sorts as $value => $label)
                                <button type="button" class="v2-pv2-sort-item" role="menuitemradio" aria-checked="{{ $data['sort'] === $value ? 'true' : 'false' }}"
                                    wire:click="sortProjectsPage('{{ $value }}')" x-on:click="menu = false" data-projects-page-sort-choice="{{ $value }}">
                                    <span class="v2-pv2-sort-check" aria-hidden="true">@if ($data['sort'] === $value)<x-el.v2.icon name="check" />@endif</span>
                                    <span>{{ $label }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
                <div class="v2-ap-views" role="group" aria-label="{{ __('Show as') }}">
                    @foreach (['grid' => __('Grid'), 'list' => __('List')] as $value => $label)
                        <button type="button" class="v2-ap-view" aria-pressed="{{ $data['view'] === $value ? 'true' : 'false' }}" wire:click="showProjectsAs('{{ $value }}')"
                            title="{{ $label }}" data-projects-view="{{ $value }}"><x-el.v2.icon :name="$value" /><span class="el-sr">{{ $label }}</span></button>
                    @endforeach
                </div>
            </div>

            @if ($data['tiles'] !== [])
                <ul class="v2-ap-tiles v2-ap-tiles--{{ $data['view'] }}" aria-label="{{ $tabs[$data['tab']] }}">
                    @foreach ($data['tiles'] as $tile)
                        @php
                            $own = empty($tile['shared']);
                            $moreWords = __('More for :name', ['name' => $tile['name']]);
                        @endphp
                        <li class="v2-ap-tile" wire:key="ap-{{ $tile['id'] }}" data-project-tile="{{ $tile['id'] }}"
                            @if ($own) data-v2-object="project" data-v2-object-id="{{ $tile['id'] }}" data-v2-object-pinned="{{ $tile['pinned'] ? '1' : '0' }}" data-v2-object-archived="{{ $tile['archived'] ? '1' : '0' }}" @endif>
                            <a class="v2-ap-tile-main" href="{{ $tile['url'] }}">
                                <x-el.v2.project-icon :looks="$tile['looks']" size="md" />
                                <span class="v2-ap-tile-text">
                                    <span class="v2-ap-tile-head">
                                        <span class="v2-ap-tile-name" dir="auto">{{ $tile['name'] }}</span>
                                        @if ($tile['pinned'])
                                            <span class="v2-ap-tile-pin" title="{{ __('Pinned') }}" data-project-pinned><x-el.v2.icon name="pin" /><span class="el-sr">{{ __(', pinned') }}</span></span>
                                        @endif
                                    </span>
                                    @if ($tile['context'])
                                        <span class="v2-ap-tile-meta" data-project-context>{{ $tile['context'] }}</span>
                                    @endif
                                    @if ($tile['description'] ?? null)
                                        <span class="v2-ap-tile-description" dir="auto" data-project-description>{{ $tile['description'] }}</span>
                                    @endif
                                    {{-- BW-91: the whole line, wrapping between its parts and never inside one; a dot never starts a line. --}}
                                    <span class="v2-ap-tile-meta" data-project-line>{!! collect(explode(' · ', $tile['line']))->map(fn (string $part): string => '<span class="v2-ap-tile-part">'.e($part).'</span>')->implode('&nbsp;· ') !!}</span>
                                </span>
                                @if ($tile['members'] ?? null)
                                    <x-el.v2.avatar-stack :stack="$tile['members']" />
                                @endif
                            </a>
                            @if ($own)
                                <button type="button" class="v2-ap-tile-more" aria-haspopup="menu" aria-expanded="false" aria-label="{{ $moreWords }}" title="{{ $moreWords }}"
                                    x-on:click="window.elV2ContextMenu && window.elV2ContextMenu.openObjectFromButton($el, $event)" data-project-more="{{ $tile['id'] }}"><x-el.v2.icon name="chevron-down" /></button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @else
                <div class="fi-ta-empty-state v2-ap-empty" role="status" data-projects-empty="{{ $searching ? 'search' : $data['tab'] }}">
                    <div class="fi-ta-empty-state-content">
                        <div class="fi-ta-empty-state-icon-bg">{{ \Filament\Support\generate_icon_html($searching ? \Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass : ($data['tab'] === 'shared' ? \Filament\Support\Icons\Heroicon::OutlinedUsers : \Filament\Support\Icons\Heroicon::OutlinedFolder), size: \Filament\Support\Enums\IconSize::Large) }}</div>
                        @if ($searching)
                            <h2 class="fi-ta-empty-state-heading">{{ __('No project matches') }}</h2>
                        @elseif ($data['tab'] === 'archived')
                            <h2 class="fi-ta-empty-state-heading">{{ __('No archived projects') }}</h2>
                            <p class="fi-ta-empty-state-description">{{ __('Archived projects show here.') }}</p>
                        @elseif ($data['tab'] === 'shared')
                            <h2 class="fi-ta-empty-state-heading">{{ __('Nothing sent to you yet') }}</h2>
                            <p class="fi-ta-empty-state-description">{{ __('When a teammate sends you a recording or a project, it shows here.') }}</p>
                        @else
                            {{-- Every project archived: Your projects is empty, the way back is Archived or New project. --}}
                            <h2 class="fi-ta-empty-state-heading">{{ __('No projects yet') }}</h2>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
{{-- The page's dialogs (New project, Create your first project, the project menu's): Filament draws a page's dialogs with
     its table, and this page has none with the flag on. --}}
<x-filament-actions::modals />

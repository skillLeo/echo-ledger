{{--
    Get the apps in the new frame (DES-07): a tab of Settings' Setup & health, laid out as Settings › Devices is (the
    same title, tabs and width), then "Your account is ready…" while no setup step is open, then the downloads.
--}}
@php
    $steps = \App\Filament\Support\NavFrame::setupOpenSteps();
@endphp
<x-filament-panels::page class="el-settings-page">
    <div class="el-settings-wrap">
        <div class="el-settings is-framed" data-mode="page" data-page="get-the-apps">
            <main class="el-settings-main" id="el-set-content">
                <h1 class="el-set-h1">{{ $this->getTitle() }}</h1>
                @include('filament.v2.setup-tabs', ['tabs' => \App\Filament\Support\NavFrame::setupTabs($this), 'steps' => $steps])
                @if ($steps === [])
                    <p class="v2-setup-ready" data-apps-ready>{{ \App\Filament\Pages\GetTheApps::ready() }}</p>
                @endif
                {{ $this->content }}
            </main>
        </div>
    </div>
</x-filament-panels::page>

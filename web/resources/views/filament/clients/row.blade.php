{{-- One project, as the phone lists it: initials (or its emoji) on its colour, the name, its subfolders and recordings. --}}
@php
    $client = $getRecord();
    $count = (int) ($client->capture_sessions_count ?? 0);
    $children = (int) ($client->children_count ?? 0);
    $last = $client->capture_sessions_max_started_at ?? null;
    $zone = app(\App\Services\SettingsRepository::class)->displayTimezone();
    $initials = filled($client->avatar) ? $client->avatar : \App\Filament\Support\InitialsAvatarProvider::initials($client->name);
    $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $client->color) === 1 ? $client->color : '#0F6E6A';
    $line = collect([
        $children > 0 ? ($children === 1 ? __(':n subfolder', ['n' => 1]) : __(':n subfolders', ['n' => $children])) : null,
        $count === 0 ? ($children === 0 ? __('No recordings yet') : null) : ($count === 1 ? __(':n recording', ['n' => 1]) : __(':n recordings', ['n' => $count])),
        $count > 0 && $last ? __('Last call :date', ['date' => \App\Filament\Support\ConsoleDates::day(\Illuminate\Support\Carbon::parse($last, 'UTC')->setTimezone($zone))]) : null,
    ])->filter()->implode(' · ');
    // A search lists every level: say which folder a subfolder is in, and that a project is archived (UX-09).
    $parent = $client->relationLoaded('parent') ? $client->parent?->name : null;
@endphp
<div class="el-row">
    <span class="el-avatar" style="--tile: {{ $color }}" aria-hidden="true">{{ $initials }}</span>
    <span class="el-row-main">
        <span class="el-row-title" dir="auto">{{ $client->name }}</span>
        <span class="el-row-sub"><span class="el-row-meta">@if ($client->archived_at !== null)<span data-project-archived>{{ __('Archived') }}</span> · @endif{{ $parent ? __('In :folder', ['folder' => $parent]).' · ' : '' }}{{ $line }}</span></span>
    </span>
</div>

{{--
    The live lists' one source (App\Filament\Support\LiveList): a quiet check every few seconds while a row is moving,
    every 10 seconds otherwise, at once when the window gets focus or the tab is shown again, and when the Library says
    it changed (a drop on a project, an upload). The page is drawn again only when what it shows changed.
--}}
@php($liveInterval = $this->liveDrawn())
<div hidden data-live-watch="{{ $liveInterval }}" wire:key="live-watch" wire:poll.{{ $liveInterval }}="liveCheck"
    x-data x-on:focus.window.debounce.300ms="$wire.liveCheck()" x-on:visibilitychange.document.debounce.300ms="document.hidden || $wire.liveCheck()"
    x-on:el-library-changed.window.debounce.400ms="$wire.liveCheck()"></div>

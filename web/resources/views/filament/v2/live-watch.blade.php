{{--
    The live lists' one source (App\Filament\Support\LiveList): a quiet check every few seconds while a row is moving,
    every 10 seconds otherwise, at once when the window gets focus or the tab is shown again, and when the Library says
    it changed (a drop on a project, an upload). The page is drawn again only when what it shows changed. A hidden tab
    asks nothing at all (a browser only slows a poll there): the timer reads data-live-watch each second, so a redraw
    that changes the pace counts at once.
--}}
@php($liveInterval = $this->liveDrawn())
<div hidden data-live-watch="{{ $liveInterval }}" wire:key="live-watch"
    x-data="{ timer: null, last: Date.now(), init() { this.timer = setInterval(() => { if (document.hidden || Date.now() - this.last < (parseInt(this.$el.dataset.liveWatch, 10) || 10) * 1000) return; this.last = Date.now(); this.$wire.liveCheck() }, 1000) }, destroy() { clearInterval(this.timer) } }"
    x-on:focus.window.debounce.300ms="$wire.liveCheck()" x-on:visibilitychange.document.debounce.300ms="document.hidden || $wire.liveCheck()"
    x-on:el-library-changed.window.debounce.400ms="$wire.liveCheck()"></div>

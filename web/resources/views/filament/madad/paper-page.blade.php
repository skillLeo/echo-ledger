{{--
    One page of a paper, as it looks: what "Open" beside a fact from a paper leads to (App\Filament\Pages\Madad\Person,
    paperAction). The picture is the answer to this one look: it stands in the browser's own memory while the window is open.
--}}
<div class="el-pp" lang="{{ $words->lang }}" dir="{{ $words->rtl ? 'rtl' : 'ltr' }}" wire:ignore data-paper data-failed="{{ $words->w('failedAbout') }}"
    x-data="{
        picture: '', why: '',
        async look() {
            this.why = '';
            let got = {};
            try { got = await this.$wire.paperPage(@js($file), @js($page)); } catch {}
            this.picture = got.picture ?? '';
            this.why = this.picture ? '' : got.why ?? this.$root.dataset.failed;
        },
    }" x-init="look()">
    <img class="pp-paper" x-cloak x-show="picture" x-bind:src="picture || null" alt="{{ $title }}">
    <p class="pp-calm" role="status" x-show="! picture && ! why">{{ $words->w('loading') }}</p>
    <div class="pp-empty" role="alert" x-cloak x-show="why">
        <h2>{{ $words->w('failed') }}</h2>
        <p class="pp-calm" x-text="why"></p>
        <button type="button" class="pp-small pp-main" x-on:click="look()">{{ $words->w('again') }}</button>
    </div>
</div>

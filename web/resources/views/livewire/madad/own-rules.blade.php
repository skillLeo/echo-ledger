{{--
    "Your rules" of one file (App\Livewire\Madad\OwnRules). The words of a rule are not in this page: they come as the answer
    to one press and stand only in the browser's own memory (x-data), until Hide is pressed or the page is left.
--}}
@php
    $pick = fn (array $keys, string $of): array => array_combine($keys, array_map(fn (string $key): string => $words->w($of.'.'.$key), $keys));
@endphp
<div class="pp-rules" data-own-rules
    x-data="{
        text: '', asks: null, op: '', kind: '', wrong: '', busy: false, seen: {}, fixes: null, gone: null,
        // Words are only shown beside the moment they are from: a rule changed in another window is hidden again.
        known(id, stamp) { return this.seen[id]?.seen === stamp ? this.seen[id] : null; },
        async run(work) {
            if (this.busy) return;
            this.busy = true; this.wrong = '';
            try { await work(); } catch { this.wrong = this.$root.dataset.failed; } finally { this.busy = false; }
        },
        clear() { this.text = ''; this.asks = null; this.op = ''; this.kind = ''; this.fixes = null; },
        typed() { if (this.asks) { this.asks = null; this.op = ''; this.kind = ''; } this.wrong = ''; },
        ready() { return this.text.trim() !== '' && (! this.asks || ((this.asks.op || this.op) && (this.asks.kind || this.kind))); },
        save() {
            return this.run(async () => {
                const text = this.text.trim();
                if (text === '') return;
                if (! this.asks) {
                    const means = await this.$wire.read(text);
                    if (means.why) { this.wrong = means.why; return; }
                    if (! means.whole) { this.asks = means; return; }
                }
                const said = [text, this.op || null, this.kind || null];
                const done = this.fixes ? await this.$wire.change(this.fixes.id, this.fixes.seen, ...said) : await this.$wire.add(...said);
                if (done.why) { this.wrong = done.why; return; }
                if (this.fixes) delete this.seen[this.fixes.id];
                this.clear(); this.gone = null;
            });
        },
        show(id, stamp) { return this.run(async () => { if (this.known(id, stamp)) delete this.seen[id]; else this.seen[id] = await this.$wire.words(id); }); },
        fix(id) {
            return this.run(async () => {
                // Always asked anew, never from what this page remembers.
                const words = await this.$wire.words(id);
                this.clear(); this.text = words.text; this.fixes = { id, seen: words.seen };
                this.$nextTick(() => this.$refs.field.focus());
            });
        },
        remove(id) {
            return this.run(async () => {
                const gone = await this.$wire.remove(id);
                if (gone.why) { this.wrong = gone.why; return; }
                delete this.seen[id];
                if (this.fixes?.id === id) this.clear();
                this.gone = gone;
            });
        },
        undo() {
            return this.run(async () => {
                const done = await this.$wire.add(this.gone.text, this.gone.op, this.gone.kind, this.gone.topic);
                if (done.why) { this.wrong = done.why; return; }
                this.gone = null;
            });
        },
    }"
    data-failed="{{ $words->w('notSaved') }}">
    <p class="pp-quiet pp-state">@svg('heroicon-o-lock-closed', ['aria-hidden' => 'true']){{ $words->w('onlyYou') }}</p>
    @if ($rules !== [])
        <ol class="pp-rows" aria-label="{{ $words->w('rules') }}">
            @foreach ($rules as $rule)
                @php($n = $loop->iteration)
                @php($known = "known('{$rule['id']}', '{$rule['seen']}')")
                <li class="pp-row" wire:key="rule-{{ $rule['id'] }}-{{ $rule['seen'] }}">
                    <span class="pp-number" aria-hidden="true">{{ $n }}</span>
                    <div class="pp-what">
                        <b x-show="! {!! $known !!}">{{ $words->w('hidden') }}</b>
                        <b class="pp-said" x-cloak x-show="{!! $known !!}" x-text="{!! $known !!}?.text" x-bind:lang="{!! $known !!}?.lang" x-bind:dir="{!! $known !!}?.dir"></b>
                    </div>
                    <div class="pp-end">
                        <button type="button" class="pp-small pp-plain" x-on:click="show('{{ $rule['id'] }}', '{{ $rule['seen'] }}')" x-bind:aria-expanded="!! {!! $known !!}"
                            x-bind:aria-label="{!! $known !!} ? @js($words->w('hideOf', ['n' => $n])) : @js($words->w('showOf', ['n' => $n]))"
                            x-text="{!! $known !!} ? @js($words->w('hide')) : @js($words->w('show'))">{{ $words->w('show') }}</button>
                        <button type="button" class="pp-small" x-on:click="fix('{{ $rule['id'] }}')" aria-label="{{ $words->w('fixRule', ['n' => $n]) }}">{{ $words->w('fix') }}</button>
                        <button type="button" class="pp-small pp-plain pp-bad" x-on:click="remove('{{ $rule['id'] }}')" aria-label="{{ $words->w('remove') }}: {{ $words->n('rules', $n) }}">{{ $words->w('remove') }}</button>
                    </div>
                </li>
            @endforeach
        </ol>
    @endif
    <div class="pp-told" role="status" x-cloak x-show="gone">
        <div class="pp-does"><span>{{ $words->w('ruleGone') }}</span><button type="button" class="pp-small" x-on:click="undo()">{{ $words->w('undo') }}</button></div>
    </div>
    <form class="pp-rules" x-on:submit.prevent="save()">
        <div class="pp-add">
            <label class="pp-hide" for="own-rule-field">{{ $words->w('rulePlace') }}</label>
            <input id="own-rule-field" class="pp-field" x-ref="field" x-model="text" x-on:input="typed()" x-bind:dir="text === '' ? '{{ $words->rtl ? 'rtl' : 'ltr' }}' : 'auto'" placeholder="{{ $words->w('rulePlace') }}" maxlength="{{ (int) config('madad.MM-15a.letters') }}" autocomplete="off">
            <button type="submit" class="pp-small pp-main" x-bind:disabled="busy || ! ready()" x-text="fixes || asks ? @js($words->w('save')) : @js($words->w('addIt'))">{{ $words->w('addIt') }}</button>
            <button type="button" class="pp-small" x-cloak x-show="fixes || asks" x-on:click="clear()">{{ $words->w('cancel') }}</button>
        </div>
        <div class="pp-told" x-cloak x-show="asks">
            <template x-for="line in asks?.says ?? []"><p role="status" x-text="line"></p></template>
            <label x-show="asks && ! asks.op">{{ $words->w('ruleMeans') }}
                <select class="pp-pick" x-model="op"><option value="">{{ $words->w('choose') }}</option>@foreach ($pick(\App\Services\Madad\Rules::OPS, 'op') as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            </label>
            <label x-show="asks && ! asks.kind">{{ $words->w('ruleAbout') }}
                <select class="pp-pick" x-model="kind"><option value="">{{ $words->w('choose') }}</option>@foreach ($pick(\App\Services\Madad\Rules::KINDS, 'kind') as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            </label>
        </div>
        <p class="pp-wrong" role="alert" x-cloak x-show="wrong" x-text="wrong"></p>
        <p class="pp-calm">{{ $words->w('ruleNote', ['name' => $name]) }}</p>
    </form>
</div>

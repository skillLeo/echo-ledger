{{--
    One prep's Get ready page (V23-30, App\Filament\Pages\LiveAssist\AssistPrepPage): the two boxes of its kind of call
    as columns of messages, the name and the tier, Get ready, then "Here's what I understood" to read and fix. While
    ca_prep_v2 is on, as the desktop: the opening's Edit and Shorter, "Save this CV for next time?" after the first CV
    file, and the microphone (a voice note for a box, a quick question's spoken answer: assist-prep-voice-script). While
    a file is read or Get ready works it looks again every 2 s.
--}}
@php
    use App\Filament\Pages\LiveAssist\AssistPrepPage;
    use App\Support\Formats;

    $accept = '.pdf,.docx,.txt,.md,.markdown,.png,.jpg,.jpeg,.webp,application/pdf,text/plain,text/markdown,image/png,image/jpeg,image/webp,application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    $full = $files >= $limits['files'];
    $kindIcon = ['file' => 'heroicon-o-document-text', 'voice' => 'heroicon-o-microphone', 'saved_cv' => 'heroicon-o-identification', 'project' => 'heroicon-o-folder'];
    $clock = fn (int $ms): string => sprintf('%d:%02d', intdiv(intdiv($ms, 1000), 60), intdiv($ms, 1000) % 60);
    // A file's size is one isolate in Urdu, so the right-to-left line reads "0.2 MB" as written, never "MB 0.2".
    $size = fn (int $bytes): string => \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale())
        ? \App\Support\Translation\IsolatingTranslator::isolate(Formats::size($bytes)) : Formats::size($bytes);
    $meta = function (\App\Models\AssistPrepItem $item) use ($clock, $size): string {
        $parts = [];
        if ($item->kind === 'voice') {
            $parts[] = __('Voice note');
            if ($item->duration_ms) {
                $parts[] = $clock((int) $item->duration_ms);
            }
        } elseif ($item->kind === 'saved_cv') {
            $parts[] = __('Saved CV');
        } elseif ($item->kind === 'project') {
            $parts[] = __('From the project');
        } else {
            $parts[] = str_starts_with((string) $item->mime, 'image/') ? __('Photo') : strtoupper(pathinfo((string) $item->name, PATHINFO_EXTENSION) ?: 'file');
            if ($item->pages) {
                $parts[] = $item->pages === 1 ? __(':n page', ['n' => 1]) : __(':n pages', ['n' => $item->pages]);
            }
            if ($item->size_bytes) {
                $parts[] = $size((int) $item->size_bytes);
            }
        }
        if ($item->edited) {
            $parts[] = __('Edited');
        }

        return implode(' · ', $parts);
    };
    $r = $result ?? [];
    // The microphone's words for elPrepVoice (assist-prep-voice-script), in the console's language.
    $voiceWords = fn (bool $answer): array => [
        'timer' => $answer ? __('Recording your answer, :time', ['time' => ':time']) : __('Recording a voice note, :time', ['time' => ':time']),
        'cannot' => __('This browser can’t record. Type or attach instead.'),
        'blocked' => __('Allow the microphone for this site in your browser, then try again.'),
        'noMic' => __('Check your microphone and the audio device, then try again.'),
    ];
    $list = fn (string $key): array => array_values(array_filter((array) ($r[$key] ?? []), fn ($v) => is_string($v) && trim($v) !== ''));
@endphp
<x-filament-panels::page class="el-prep-page">
    @if ($voice)
        @include('filament.pages.assist-prep-voice-script')
    @endif
    <div class="el-prep" @if ($state === 'building' || $reading) wire:poll.2s @endif>
        <p class="el-muted el-prep-lead">{{ __('Tell the assistant what you know, in any language. Type, paste or attach, then press Get ready.') }}</p>

        @foreach ($boxes as $section => $box)
            <section class="el-card el-prep-box" aria-labelledby="box-{{ $section }}" wire:key="box-{{ $section }}"
                @if ($canChange && ! $full) x-data="{ over: false }" x-on:dragover.prevent="over = true" x-on:dragleave="over = false"
                x-on:drop.prevent="over = false; $event.dataTransfer.files.length && $wire.upload('uploads.{{ $section }}', $event.dataTransfer.files[0])"
                x-bind:data-over="over ? '' : null" @endif>
                <h2 id="box-{{ $section }}" class="el-card-title">{{ $box['heading'] }}</h2>

                @if ($box['items']->isNotEmpty())
                    <ul class="el-prep-bubbles" role="list">
                        @foreach ($box['items'] as $item)
                            <li class="el-prep-bubble" wire:key="item-{{ $item->id }}" data-kind="{{ $item->kind }}">
                                @if ($item->kind !== 'text')
                                    <span class="el-prep-kind" aria-hidden="true">
                                        @svg(str_starts_with((string) $item->mime, 'image/') ? 'heroicon-o-photo' : ($kindIcon[$item->kind] ?? 'heroicon-o-document-text'))
                                    </span>
                                @endif
                                <div class="el-prep-bubble-main">
                                    @if ($item->kind === 'text')
                                        <p class="el-prep-text" dir="auto">{{ $item->text }}</p>
                                    @else
                                        @if ($item->name && $item->kind !== 'voice')
                                            <p class="el-prep-name" dir="auto">{{ $item->name }}</p>
                                        @endif
                                        @if ($item->kind === 'voice' && $item->text)
                                            <p class="el-prep-text" dir="auto">{{ $item->text }}</p>
                                        @endif
                                    @endif
                                    <p class="el-caption el-prep-meta">
                                        @if ($item->kind !== 'text')<span>{{ $meta($item) }}</span>@elseif ($item->edited)<span>{{ __('Edited') }}</span>@endif
                                        @if ($item->status === 'reading')
                                            @include('filament.library.status', ['status' => ['label' => 'Reading', 'tone' => 'brand', 'icon' => 'heroicon-o-arrow-path', 'spin' => true]])
                                        @endif
                                    </p>
                                    @if ($item->status === 'failed')
                                        <p class="el-caption" role="alert" style="color: var(--danger)">{{ AssistPrepPage::problem((string) $item->error) }}</p>
                                    @endif
                                </div>
                                @if ($canChange)
                                    <div class="el-prep-bubble-tools">
                                        @if (in_array($item->kind, ['text', 'voice'], true) && $item->status === 'ready')
                                            <button type="button" class="el-icon-btn" wire:click="mountAction('editItem', { item: '{{ $item->id }}' })" aria-label="{{ __('Edit this message') }}" title="{{ __('Edit') }}">
                                                @svg('heroicon-o-pencil', ['aria-hidden' => 'true'])
                                            </button>
                                        @endif
                                        <button type="button" class="el-icon-btn" wire:click="mountAction('deleteItem', { item: '{{ $item->id }}' })" aria-label="{{ __('Delete this message') }}" title="{{ __('Delete') }}">
                                            @svg('heroicon-o-trash', ['aria-hidden' => 'true'])
                                        </button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canChange)
                    @if ($section === 'cv' && $savedCvs->isNotEmpty())
                        <div class="el-chips">
                            @foreach ($savedCvs as $cv)
                                <button type="button" class="el-chip" wire:click="useSavedCv('{{ $cv->id }}')" wire:key="cv-{{ $cv->id }}">
                                    @svg('heroicon-o-identification', ['aria-hidden' => 'true', 'style' => 'width:16px;height:16px'])
                                    {{ __('Use my saved CV: :name', ['name' => $cv->name]) }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                    <form class="el-prep-composer" wire:submit="send('{{ $section }}')">
                        <label class="el-sr" for="draft-{{ $section }}">{{ $box['heading'] }}</label>
                        <textarea id="draft-{{ $section }}" class="el-field-input el-prep-field" rows="2" dir="auto" wire:model="drafts.{{ $section }}"
                            maxlength="{{ $limits['item_chars'] }}" placeholder="{{ $box['hint'] }}"
                            x-data x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 320) + 'px'"
                            x-on:keydown.meta.enter.prevent="$el.form.requestSubmit()" x-on:keydown.ctrl.enter.prevent="$el.form.requestSubmit()"></textarea>
                        @if ($voice)
                            <div class="el-prep-voice" x-data="elPrepVoice(@js(['target' => 'voiceNotes.'.$section, 'max' => $voice['seconds'], 'words' => $voiceWords(false)]))">
                        @endif
                        <div class="el-prep-composer-row" @if ($voice) x-show="! recording" @endif>
                            @if ($full)
                                <span class="el-caption">{{ __('No more files: :n of :n', ['n' => $limits['files']]) }}</span>
                            @else
                                <label class="el-text-btn el-prep-attach">
                                    @svg('heroicon-o-paper-clip', ['aria-hidden' => 'true', 'style' => 'width:18px;height:18px'])
                                    <span>{{ __('Attach') }}</span>
                                    <input type="file" class="el-sr" wire:model="uploads.{{ $section }}" accept="{{ $accept }}" aria-label="{{ __('Attach a file to :box', ['box' => $box['heading']]) }}">
                                </label>
                                <span class="el-caption" wire:loading wire:target="uploads.{{ $section }}" role="status">{{ __('Uploading…') }}</span>
                            @endif
                            @if ($voice)
                                {{-- A voice note: recorded only on this click, heard by the server as the apps' are. --}}
                                {{-- A prep whose voice notes are used up keeps its mic off: Alpine's binding replaces the server's disabled. --}}
                                <button type="button" class="el-icon-btn el-prep-mic" x-ref="mic" x-on:click="start()" x-bind:disabled="@js($voice['full']) || state !== 'idle' || $store.elVoice.on"
                                    @disabled($voice['full']) aria-label="{{ __('Voice note') }}"
                                    title="{{ $voice['full'] ? AssistPrepPage::problem('limit_reached', ['limit' => 'voice_notes', 'value' => $voice['limit']]) : __('Voice note') }}">
                                    @svg('heroicon-o-microphone', ['aria-hidden' => 'true'])
                                </button>
                            @endif
                            <button type="submit" class="el-pill el-pill-sm el-prep-add" wire:loading.attr="disabled" wire:target="send">{{ __('Add') }}</button>
                        </div>
                        @if ($voice)
                                @include('filament.pages.assist-prep-recording', ['answer' => false])
                            </div>
                        @endif
                    </form>
                    @if ($section === 'cv' && $offeredCv)
                        {{-- After the first CV file attached here, while no CV is saved (the desktop's offer). --}}
                        <div class="el-prep-offer" role="group" aria-label="{{ __('Save this CV for next time?') }}" wire:key="cv-offer-{{ $offeredCv->id }}">
                            <span dir="auto">{{ __('Save this CV for next time?') }} <bdi class="el-muted">{{ $offeredCv->name }}</bdi></span>
                            <span class="el-prep-offer-actions">
                                <button type="button" class="el-pill el-pill-sm el-pill-primary" wire:click="saveCv" wire:loading.attr="disabled" wire:target="saveCv">{{ __('Save') }}</button>
                                <button type="button" class="el-text-btn" wire:click="notNowCv">{{ __('Not now') }}</button>
                            </span>
                        </div>
                    @endif
                @elseif ($box['items']->isEmpty())
                    <p class="el-muted" style="margin: 0">{{ __('Nothing here yet.') }}</p>
                @endif
            </section>
        @endforeach

        <section class="el-card el-prep-ready" aria-labelledby="get-ready">
            <h2 id="get-ready" class="el-sr">{{ __('Get ready') }}</h2>
            @if ($canChange)
                <div class="el-prep-fields">
                    <label class="el-prep-label">
                        <span>{{ __('Your name') }}</span>
                        <input type="text" class="el-field-input" wire:model{{ \App\Services\NumberChecks::on() ? '.live.blur' : '' }}="myName" maxlength="100" autocomplete="name">
                        <span class="el-caption">{{ \App\Filament\Support\HintLine::for($myName) ?? __('How you introduce yourself in the call.') }}</span>
                    </label>
                    @if (count($tiers) > 1)
                        {{-- Quality (the desktop's words): each tier with its one line. --}}
                        <fieldset class="el-prep-quality">
                            <legend>{{ __('Quality') }}</legend>
                            @foreach ($tiers as $key => $label)
                                <label class="el-prep-quality-option">
                                    <input type="radio" name="prep-quality" value="{{ $key }}" wire:model.live="tier">
                                    <span><span class="el-prep-quality-name">{{ $label }}</span><span class="el-caption">{{ __(\App\Filament\Pages\LiveAssist\AssistPrepPage::TIER_LINES[$key]) }}</span></span>
                                </label>
                            @endforeach
                        </fieldset>
                    @endif
                </div>
                <div class="el-prep-go">
                    <button type="button" class="el-pill el-pill-primary el-prep-go-btn" wire:click="getReady" wire:loading.attr="disabled" wire:target="getReady"
                        @disabled($state === 'building' || ! $hasWords || $reading)>
                        @if ($state === 'building')
                            <span class="el-spinner" aria-hidden="true"></span>{{ __('Getting ready…') }}
                        @else
                            @svg('heroicon-s-clipboard-document-check', ['aria-hidden' => 'true', 'style' => 'width:18px;height:18px'])
                            {{ in_array($state, ['ready', 'stale', 'failed'], true) ? __('Get ready again') : __('Get ready') }}
                        @endif
                    </button>
                    <p class="el-caption" role="status">
                        @if ($state === 'building')
                            {{ __('This takes about 20 seconds. You can leave this page.') }}
                        @elseif ($reading)
                            {{ __('Reading your files…') }}
                        @elseif (! $hasWords)
                            {{ __('Add something first: type, paste or attach.') }}
                        @else
                            {{ __(':used of :limit files · PDF, Word, text or a photo, up to :size each', ['used' => $files, 'limit' => $limits['files'], 'size' => $limits['file_mb'].' MB']) }}@if ($voice) · {{ trans_choice(':used of :count voice note|:used of :count voice notes', $voice['limit'], ['used' => $voice['used'], 'count' => $voice['limit']]) }}@endif
                        @endif
                    </p>
                </div>
            @endif
            @if ($failure)
                <p class="el-prep-alert" role="alert">{{ $failure }}</p>
            @endif
        </section>

        @if ($result)
            <section class="el-card el-prep-result" aria-labelledby="understood">
                <h2 id="understood" class="el-card-title">{{ __('Here’s what I understood') }}</h2>
                @if ($state === 'stale')
                    <p class="el-prep-alert el-prep-alert-soft" role="status">{{ __('You changed something since. Press Get ready again to use it.') }}</p>
                @endif
                @if (($prep->prep_notice ?? null) === 'prep_light_to_save')
                    <p class="el-caption">{{ __('Made with Light to save this month’s preparing.') }}</p>
                @endif
                @if (filled($r['summary'] ?? null))
                    <p class="el-prep-summary" dir="auto">{{ $r['summary'] }}</p>
                @endif

                @php($quick = array_values(array_filter((array) ($r['missing_info'] ?? []), fn ($m) => is_array($m) && filled($m['question'] ?? null))))
                @if ($quick !== [] && $canChange)
                    <div class="el-prep-part">
                        <h3 class="el-section-header">{{ __('A few quick questions') }}</h3>
                        @foreach ($quick as $i => $q)
                            @php($speak = $voice && $voice['spoken'])
                            <form class="el-prep-quick" wire:submit="answerQuick({{ $i }})" wire:key="quick-{{ $i }}">
                                <label for="quick-{{ $i }}" dir="auto">{{ $q['question'] }}</label>
                                @if ($speak)
                                    <div class="el-prep-voice" x-data="elPrepVoice(@js(['target' => 'spoken.'.$i, 'max' => $voice['seconds'], 'words' => $voiceWords(true)]))">
                                @endif
                                <div class="el-prep-composer-row" @if ($speak) x-show="! recording" @endif>
                                    <input id="quick-{{ $i }}" type="text" class="el-field-input" dir="auto" wire:model="quick.{{ $i }}" maxlength="1000">
                                    @if ($speak)
                                        {{-- A spoken answer: only its words come back, into the field, to read first. --}}
                                        <button type="button" class="el-icon-btn el-prep-mic" x-ref="mic" x-on:click="start()" x-bind:disabled="state !== 'idle' || $store.elVoice.on"
                                            aria-label="{{ __('Answer by speaking: :question', ['question' => $q['question']]) }}" title="{{ __('Answer by speaking: :question', ['question' => $q['question']]) }}">
                                            @svg('heroicon-o-microphone', ['aria-hidden' => 'true'])
                                        </button>
                                    @endif
                                    <button type="submit" class="el-pill el-pill-sm">{{ __('Add') }}</button>
                                </div>
                                @if ($speak)
                                        @include('filament.pages.assist-prep-recording', ['answer' => true])
                                    </div>
                                @endif
                            </form>
                        @endforeach
                    </div>
                @endif

                @if ($meeting === 'interview')
                    @if (filled($r['intro'] ?? null))
                        <div class="el-prep-part">
                            <h3 class="el-section-header">{{ __('Your 60-second intro') }}</h3>
                            <blockquote class="el-prep-quote" dir="auto">{{ $r['intro'] }}</blockquote>
                        </div>
                    @endif
                @else
                    @if (filled($r['opening'] ?? null) && $prepV2)
                        {{-- The opening as the desktop shows it: Edit and Shorter, each one of the prep's corrections. --}}
                        @php($fixOpening = $canChange && $state !== 'stale')
                        <div class="el-prep-part el-prep-opening">
                            <h3 class="el-section-header">{{ __('Your opening') }}</h3>
                            <p class="el-caption">{{ __('Shown on the card when the call starts.') }}</p>
                            @if ($editingOpening && $fixOpening)
                                <form class="el-prep-opening-edit" wire:submit="saveOpening">
                                    <label class="el-sr" for="opening-draft">{{ __('Your opening') }}</label>
                                    <textarea id="opening-draft" class="el-field-input el-prep-field" rows="4" dir="auto" wire:model="openingDraft" maxlength="1900" x-data x-init="$el.focus()"></textarea>
                                    <div class="el-prep-opening-tools">
                                        <button type="button" class="el-text-btn" wire:click="cancelOpening">{{ __('Cancel') }}</button>
                                        <button type="submit" class="el-pill el-pill-sm el-pill-primary" wire:loading.attr="disabled" wire:target="saveOpening"
                                            x-data x-bind:disabled="! ($wire.openingDraft || '').trim()">{{ __('Save') }}</button>
                                    </div>
                                </form>
                            @else
                                <blockquote class="el-prep-quote" dir="auto">{{ $r['opening'] }}</blockquote>
                                @if ($fixOpening)
                                    <div class="el-prep-opening-tools">
                                        <button type="button" class="el-text-btn" wire:click="editOpening" @disabled($correctionsLeft === 0)>
                                            @svg('heroicon-o-pencil', ['aria-hidden' => 'true', 'style' => 'width:16px;height:16px'])
                                            <span>{{ __('Edit') }}</span>
                                        </button>
                                        <button type="button" class="el-text-btn" wire:click="shorterOpening" wire:loading.attr="disabled" wire:target="shorterOpening" @disabled($correctionsLeft === 0)>{{ __('Shorter') }}</button>
                                    </div>
                                @endif
                            @endif
                            @if ($fixOpening)
                                <p class="el-caption">{{ $correctionsLeft === 0 ? __('Press Get ready again.') : trans_choice('Uses 1 correction. :count left.|Uses 1 correction. :count left.', $correctionsLeft, ['count' => $correctionsLeft]) }}</p>
                            @endif
                        </div>
                    @elseif (filled($r['opening'] ?? null))
                        <div class="el-prep-part">
                            <h3 class="el-section-header">{{ __('Start with this') }}</h3>
                            <blockquote class="el-prep-quote" dir="auto">{{ $r['opening'] }}</blockquote>
                        </div>
                    @endif
                    @if ($list('done') !== [] || ($r['not_done'] ?? []) !== [])
                        <div class="el-prep-part el-prep-two">
                            @if ($list('done') !== [])
                                <div>
                                    <h3 class="el-section-header">{{ __('Done so far') }}</h3>
                                    <ul class="el-prep-list">@foreach ($list('done') as $line)<li>{{ $line }}</li>@endforeach</ul>
                                </div>
                            @endif
                            @if (($r['not_done'] ?? []) !== [])
                                <div>
                                    <h3 class="el-section-header">{{ __('Not done yet') }}</h3>
                                    <ul class="el-prep-list">
                                        @foreach ((array) $r['not_done'] as $row)
                                            <li>{{ $row['item'] ?? '' }}@if (filled($row['status'] ?? null)) <span class="el-muted">· {{ $row['status'] }}</span>@endif @if (filled($row['date'] ?? null)) <span class="el-muted">· {{ $row['date'] }}</span>@endif</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>
                    @endif
                @endif

                @if (($r['questions'] ?? []) !== [])
                    <div class="el-prep-part">
                        <h3 class="el-section-header">{{ __('Likely questions, and what you can say') }}</h3>
                        <ol class="el-prep-qa" role="list">
                            @foreach ((array) $r['questions'] as $i => $q)
                                <li wire:key="q-{{ $i }}">
                                    <p class="el-prep-q" dir="auto">{{ $q['q'] ?? '' }}</p>
                                    <p class="el-prep-a" dir="auto">{{ $q['answer'] ?? '' }}</p>
                                    <div class="el-prep-qa-foot">
                                        @if ($q['own'] ?? false)
                                            <span class="el-status el-status-brand">{{ __('Your words') }}</span>
                                        @endif
                                        @if ($canChange)
                                            <button type="button" class="el-text-btn" wire:click="mountAction('editAnswer', { index: {{ (int) $i }} })">{{ __('Edit') }}</button>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                @endif

                @if ($meeting === 'interview' && $list('gaps') !== [])
                    <div class="el-prep-part">
                        <h3 class="el-section-header">{{ __('What the job asks that you haven’t shown yet') }}</h3>
                        <ul class="el-prep-list">@foreach ($list('gaps') as $line)<li>{{ $line }}</li>@endforeach</ul>
                    </div>
                @endif
                @if ($meeting === 'interview' && ($r['stories'] ?? []) !== [])
                    <div class="el-prep-part">
                        <h3 class="el-section-header">{{ __('Your stories') }}</h3>
                        @foreach ((array) $r['stories'] as $story)
                            <p class="el-prep-story" dir="auto"><strong>{{ $story['title'] ?? '' }}</strong> {{ trim(($story['situation'] ?? '').' '.($story['action'] ?? '').' '.($story['result'] ?? '')) }}</p>
                        @endforeach
                    </div>
                @endif
                @if ($list('ask_them') !== [])
                    <div class="el-prep-part">
                        <h3 class="el-section-header">{{ __('Questions to ask them') }}</h3>
                        <ul class="el-prep-list">@foreach ($list('ask_them') as $line)<li>{{ $line }}</li>@endforeach</ul>
                    </div>
                @endif

                @if ($canChange && $state !== 'stale')
                    <form class="el-prep-part el-prep-fix" wire:submit="correct">
                        <label for="correction" class="el-section-header">{{ __('Something wrong? Tell me') }}</label>
                        <textarea id="correction" class="el-field-input el-prep-field" rows="2" dir="auto" wire:model="correction" maxlength="2000"
                            placeholder="{{ __('e.g. My notice period is one month, not two.') }}" @disabled($correctionsLeft === 0)></textarea>
                        <div class="el-prep-composer-row">
                            <span class="el-caption">{{ $correctionsLeft === 0 ? __('Press Get ready again.') : __(':n left', ['n' => $correctionsLeft]) }}</span>
                            <button type="submit" class="el-pill el-pill-sm" @disabled($correctionsLeft === 0) wire:loading.attr="disabled" wire:target="correct">{{ __('Send') }}</button>
                        </div>
                    </form>
                @endif

                <p class="el-caption el-prep-foot">{{ __('Start the call from the desktop or phone app. The assistant uses this preparation.') }}</p>
            </section>
        @endif
    </div>

    <style>
        .el-prep { display: flex; flex-direction: column; gap: var(--space-4); max-width: 760px; }
        /* The title, its crumbs and Details · Delete end where the column ends, in both directions. */
        .el-prep-page .fi-header { max-width: 760px; }
        .el-prep-lead { margin: 0; font-size: 14px; line-height: 20px; }
        .el-prep-box { display: flex; flex-direction: column; gap: var(--space-3); transition: border-color var(--motion-fast, .15s); }
        .el-prep-box[data-over] { border-color: var(--accent); }
        .el-prep-bubbles { display: flex; flex-direction: column; gap: var(--space-2); margin: 0; padding: 0; list-style: none; }
        .el-prep-bubble { display: flex; align-items: flex-start; gap: var(--space-3); padding: var(--space-2) var(--space-3); border-radius: var(--radius-md);
            background-color: var(--accent-soft); }
        .el-prep-bubble-main { display: flex; flex: 1; flex-direction: column; gap: 2px; min-width: 0; padding-block: 4px; }
        .el-prep-bubble-tools { display: flex; flex: none; gap: 2px; }
        /* A file's or voice note's kind: a plain icon at the line's start, no coloured tile. */
        .el-prep-kind { display: inline-flex; flex: none; padding-block: 5px; color: var(--text-muted); }
        .el-prep-kind > svg { width: 20px; height: 20px; }
        .el-prep-text { margin: 0; font-size: 14px; line-height: 20px; white-space: pre-line; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 8; -webkit-box-orient: vertical; overflow: hidden; }
        .el-prep-name { margin: 0; font-weight: 600; overflow-wrap: anywhere; }
        .el-prep-meta { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-2); margin: 0; }
        .el-prep-composer { display: flex; flex-direction: column; gap: var(--space-2); }
        .el-prep-field { resize: none; min-height: 64px; }
        .el-prep-composer-row { display: flex; align-items: center; gap: var(--space-2); }
        .el-prep-composer-row > .el-field-input { flex: 1; }
        .el-prep-add { margin-inline-start: auto; }
        .el-prep-attach { cursor: pointer; color: var(--accent-text); }
        .el-prep-fields { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--space-4); }
        .el-prep-label { display: flex; flex-direction: column; gap: var(--space-1); font-size: 14px; font-weight: 600; }
        .el-prep-label > .el-caption { font-weight: 400; }
        .el-prep-go { display: flex; flex-wrap: wrap; align-items: center; gap: var(--space-3); margin-top: var(--space-4); }
        .el-prep-go-btn { min-height: 44px; padding-inline: var(--space-5); font-size: 14px; }
        .el-prep-go-btn:disabled { opacity: .55; cursor: not-allowed; }
        .el-prep-go .el-caption { margin: 0; }
        .el-prep-alert { margin: var(--space-3) 0 0; padding: var(--space-2) var(--space-3); border-radius: var(--radius-sm); background-color: var(--danger-soft); color: var(--danger-strong); font-size: 14px; }
        .el-prep-alert-soft { margin: 0; background-color: var(--warning-fill); color: var(--text); }
        .el-prep-result { display: flex; flex-direction: column; gap: var(--space-3); }
        .el-prep-summary { margin: 0; font-size: 14px; line-height: 20px; white-space: pre-line; }
        .el-prep-part { display: flex; flex-direction: column; gap: var(--space-2); padding-top: var(--space-3); border-top: 1px solid var(--border); }
        .el-prep-part > .el-section-header { margin: 0; }
        .el-prep-two { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--space-4); }
        .el-prep-quote { margin: 0; padding: var(--space-2) var(--space-3); background-color: var(--surface-2); border-radius: var(--radius-sm); font-size: 14px; line-height: 20px; }
        .el-prep-quality { display: flex; flex-direction: column; gap: var(--space-2); margin: 0; padding: 0; border: 0; min-width: 0; }
        .el-prep-quality > legend { padding: 0; margin-bottom: var(--space-1); font-size: 14px; font-weight: 600; }
        .el-prep-quality-option { display: flex; align-items: flex-start; gap: var(--space-2); font-size: 14px; cursor: pointer; }
        .el-prep-quality-option > input { margin-top: 3px; accent-color: var(--accent); }
        .el-prep-quality-option > span { display: flex; flex-direction: column; }
        .el-prep-quality-name { font-weight: 600; }
        /* An empty box follows the page's direction, so a placeholder mixing Urdu and English reads in order; typed words follow their own (dir="auto"). */
        [dir="rtl"] .el-prep textarea:placeholder-shown, [dir="rtl"] .el-prep input:placeholder-shown { direction: rtl; unicode-bidi: isolate; }
        .el-prep-list { margin: 0; padding-inline-start: 1.25rem; list-style: disc; display: flex; flex-direction: column; gap: 4px; }
        .el-prep-qa { margin: 0; padding: 0; list-style: none; display: flex; flex-direction: column; gap: var(--space-3); }
        .el-prep-q { margin: 0; font-weight: 600; }
        .el-prep-a { margin: 2px 0 0; color: var(--text-muted); line-height: 22px; white-space: pre-line; }
        .el-prep-qa-foot { display: flex; align-items: center; gap: var(--space-2); margin-top: 2px; }
        .el-prep-opening-edit { display: flex; flex-direction: column; gap: var(--space-2); }
        .el-prep-opening-tools { display: flex; align-items: center; justify-content: flex-end; gap: var(--space-3); }
        .el-prep-opening-tools .el-text-btn { display: inline-flex; align-items: center; gap: 4px; }
        .el-prep-offer { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: var(--space-2) var(--space-3);
            padding: var(--space-2) var(--space-3); border: 1px solid var(--border); border-radius: var(--radius-md); }
        .el-prep-offer-actions { display: flex; align-items: center; gap: var(--space-3); }
        .el-prep-voice { display: flex; flex-direction: column; gap: var(--space-1); }
        .el-prep-mic > svg { width: 20px; height: 20px; }
        .el-prep-recording { display: flex; align-items: center; gap: var(--space-3); min-height: 36px; }
        .el-prep-rec-state { display: inline-flex; flex: 1; align-items: center; gap: var(--space-2); min-width: 0; font-size: 14px; }
        /* At 390 px the time stays on one line; the state's words give way first, with an ellipsis. */
        .el-prep-rec-state > [role='timer'], .el-prep-level, .el-prep-rec-dot { flex: none; white-space: nowrap; }
        .el-prep-rec-words { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .el-prep-rec-dot { width: 10px; height: 10px; border-radius: 50%; background-color: var(--danger); animation: el-prep-rec 1.2s ease-in-out infinite; }
        @keyframes el-prep-rec { 50% { opacity: .35; } }
        @media (prefers-reduced-motion: reduce) { .el-prep-rec-dot { animation: none; } }
        .el-prep-level { display: inline-flex; align-items: flex-end; gap: 2px; height: 14px; }
        .el-prep-level > span { width: 3px; height: 4px; border-radius: 1px; background-color: var(--border); }
        .el-prep-level > span:nth-child(2) { height: 6px; } .el-prep-level > span:nth-child(3) { height: 9px; }
        .el-prep-level > span:nth-child(4) { height: 11px; } .el-prep-level > span:nth-child(5) { height: 14px; }
        .el-prep-level > span[data-on] { background-color: var(--accent); }
        .el-prep-voice-error { margin: 0; color: var(--danger); }
        .el-prep-story { margin: 0; line-height: 22px; }
        .el-prep-quick { display: flex; flex-direction: column; gap: var(--space-1); }
        .el-prep-quick > label { font-size: 14px; }
        .el-prep-foot { margin: 0; padding-top: var(--space-3); border-top: 1px solid var(--border); }
    </style>
</x-filament-panels::page>

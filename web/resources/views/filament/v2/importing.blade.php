{{--
    The Library's group Importing: a file is a row of the list from its first second until it is ready (docs/USER_GUIDE.md
    "Import files"), in the computer app's language: its sign, one thin ring round it as far as it is, its name, one quiet
    line, and at the row's end when it will be ready. The browser draws it, as it alone knows the files this page holds
    (elImporting, filament.v2.importing-script, over the uploader of every design, filament.library.uploader-script, which
    sends them exactly as before); what the server knows of the person's files comes with each drawing of the page beside it
    (filament.v2.importing-feed). On the Library it stands between the toolbar and the list and the drop zone shows only
    while files are dragged over the page; the Upload page has the drop zone and no list.
--}}
@php
    $config ??= null;
    $compact = $compact ?? false;
    // Once a page: a redraw brings the list's news, and the scripts are there already.
    $first = ! \Livewire\Livewire::isLivewireRequest();
@endphp
{{-- A read-only console uploads nothing: only when a recording will be ready is said there. A redraw sends the group's place
     alone, as the page has it (wire:ignore), with the same nodes before it: one blank more and the group would be moved. --}}
@if ($config === null)
@elseif (! $first)
<div wire:ignore wire:key="importing" class="v2-way" data-uploader></div>
@else
<div wire:ignore wire:key="importing" @class(['v2-way', 'is-page' => ! $compact, 'el-uploader-compact' => $compact]) data-uploader x-bind:data-first="first && rows.length ? '' : null"
    x-data="elImporting(@js(\Illuminate\Support\Arr::except($config, ['clients', 'languages'])), @js(\App\Filament\Support\ImportingWords::all()))"
    x-on:el-upload-pick.window="pick()"
    x-on:el-upload-record.window="$refs.recorder.click()"
    x-on:dragenter.window="dragEnter($event)"
    x-on:dragover.window="dragOver($event)"
    x-on:dragleave.window="dragLeave($event)"
    x-on:drop.window="drop($event)">
    <input type="file" hidden multiple x-ref="input" x-on:change="add($event.target.files)"
        accept="{{ collect($config['extensions'])->map(fn (string $e): string => '.'.$e)->push('audio/*', 'video/mp4', 'video/webm')->implode(',') }}">
    {{-- Record on a phone opens its voice recorder; the note comes back here to be uploaded. --}}
    <input type="file" hidden x-ref="recorder" accept="audio/*" capture x-on:change="add($event.target.files)">

    <button type="button" class="el-drop" x-on:click="pick()" x-bind:data-dragging="dragging ? '' : null">
        <x-filament::icon icon="heroicon-o-arrow-up-tray" class="el-drop-icon" />
        <span class="el-drop-title">{{ __('Drop sound or video files here, or') }} <span class="el-drop-link">{{ __('choose files') }}</span></span>
        <span class="el-drop-hint">
            {{ collect($config['extensions'])->map(fn (string $e): string => '.'.$e)->implode(' ') }}
            · {{ __('each file becomes its own recording, titled from its name') }}
        </span>
    </button>

    {{-- While the page starts: the room its rows take, so the list under them does not jump. --}}
    @if (($rows = count($feed['items'] ?? [])) > 0)
        <div class="v2-way-room" x-bind:hidden="loaded" style="--rows: {{ $rows > 3 ? 1 : $rows }}" aria-hidden="true"></div>
    @endif

    <section class="v2-way-group" x-bind:hidden="! loaded || ! rows.length" hidden aria-labelledby="v2-way-title" data-way-group>
        <div class="v2-way-head">
            <h2 class="v2-way-title" id="v2-way-title" tabindex="-1" x-ref="title"><span x-text="heading"></span> <span class="v2-way-count" x-text="'· ' + rows.length"></span></h2>
            <p class="v2-way-note" x-bind:hidden="! note" x-text="note" data-way-note></p>
            <button type="button" class="v2-way-act v2-way-all" x-bind:hidden="! folds" x-on:click="unfolded = ! unfolded" x-bind:aria-expanded="unfolded ? 'true' : 'false'" aria-controls="v2-way-files"
                x-text="unfolded ? w.less : w.all" data-way-all></button>
        </div>

        {{-- Before anything is sent: where these files go and what is spoken in them, for all of them at once. --}}
        <div class="v2-way-choice" x-bind:hidden="! waiting.length" data-way-choice>
            <label class="v2-way-field">
                <span>{{ __('Project') }}</span>
                <span class="v2-way-select"><select x-model="clientId">
                    <option value="">{{ __('No project') }}</option>
                    @foreach ($config['clients'] as $client)
                        <option value="{{ $client['value'] }}">{{ $client['label'] }}</option>
                    @endforeach
                </select><x-el.v2.icon name="chevron-down" /></span>
            </label>
            <label class="v2-way-field">
                <span>{{ __('Language') }}</span>
                <span class="v2-way-select"><select x-model="language">
                    @foreach ($config['languages'] as $group => $choice)
                        @if (is_array($choice))
                            <optgroup label="{{ $group }}">
                                @foreach ($choice as $code => $label)
                                    <option value="{{ $code }}">{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        @else
                            <option value="{{ $group }}">{{ $choice }}</option>
                        @endif
                    @endforeach
                </select><x-el.v2.icon name="chevron-down" /></span>
            </label>
            <span class="v2-way-go">
                <button type="button" class="v2-btn v2-btn-primary" x-on:click="begin()" x-text="fill(w.upload, { files: plural(waiting.length) })" data-way-start></button>
                <button type="button" class="v2-way-act" x-on:click="clearWaiting()" data-way-clear>{{ __('Clear') }}</button>
            </span>
        </div>

        <ul class="v2-way-files" id="v2-way-files">
            <template x-for="row in inSight" :key="row.key">
                <li class="v2-way-row" x-bind="rowAttributes">
                    <template x-if="opens(row)">
                        <a class="v2-way-hit" x-bind:href="urlOf(row)" x-bind:aria-label="nameOf(row)" x-bind:aria-describedby="row.key + '-line'" x-on:click="openRow(row, $event)"></a>
                    </template>
                    <span class="v2-way-mark">
                        <span class="v2-way-sign" aria-hidden="true">
                            @foreach (['film', 'wave', 'file'] as $sign)
                                <template x-if="signOf(row) === '{{ $sign }}'"><x-el.v2.icon :name="$sign" /></template>
                            @endforeach
                        </span>
                        <span class="v2-ring" x-bind:hidden="! ringOf(row)" x-bind="ringAttributes">
                            <svg viewBox="0 0 32 32" fill="none" focusable="false" aria-hidden="true"><circle class="v2-ring-track" cx="16" cy="16" r="15" /><circle class="v2-ring-arc" cx="16" cy="16" r="15" pathLength="100" stroke-linecap="round" /></svg>
                        </span>
                    </span>
                    {{-- Two lines, each as wide as the row: its name with the way out of it (and, with a pointer, when it will be ready in the same place); how it stands with what helps (on a touch screen with the time). --}}
                    <span class="v2-row-main">
                        <span class="v2-way-line">
                            <span class="v2-row-title is-name" dir="auto" x-bind:title="nameOf(row)"><span class="v2-name-head" x-text="halvesOf(row)[0]"></span><span class="v2-name-tail" x-text="halvesOf(row)[1]"></span></span>
                            <span class="v2-way-end">
                                <span class="v2-way-when" x-bind:hidden="! soonOf(row)" x-text="soonOf(row)" data-ready-in></span>
                                <button type="button" class="v2-way-act is-quiet" x-bind:hidden="! quietOf(row)" x-on:click="away(row, $event)" x-text="quietOf(row)" x-bind:aria-label="quietOf(row) + ': ' + nameOf(row)" data-way-cancel></button>
                            </span>
                        </span>
                        <span class="v2-way-line is-under">
                            <span class="v2-way-says" x-bind:id="row.key + '-line'" x-bind:class="{ 'is-stopped': stoppedRed(row) }"><template x-if="stoppedRed(row)"><x-el.v2.icon name="warning" /></template><template x-if="row.item?.ready?.from"><span class="v2-row-from"><span x-text="row.item.ready.from[0]"></span><bdi class="is-name"><span class="v2-name-head" x-text="nameHalves(row.item.ready.from[1])[0]"></span><span class="v2-name-tail" x-text="nameHalves(row.item.ready.from[1])[1]"></span></bdi><span x-text="row.item.ready.from[2]"></span></span></template><bdi x-text="lineOf(row)"></bdi><bdi class="v2-way-short" x-bind:hidden="! shortOf(row)" x-text="shortOf(row)"></bdi></span>
                            <span class="v2-way-end">
                                <span class="v2-way-when" x-bind:hidden="! soonOf(row)" x-text="soonOf(row)"></span>
                                <button type="button" class="v2-way-act is-main" x-bind:hidden="! canAgain(row)" x-on:click="again(row, $event)" x-text="againWord(row)" x-bind:aria-label="againWord(row) + ': ' + nameOf(row)" data-way-again></button>
                            </span>
                        </span>
                    </span>
                </li>
            </template>
        </ul>
        {{-- What ends well or badly is said once; the percent is read only when asked (the ring). --}}
        <span class="v2-sr" role="status" x-text="said"></span>
    </section>
</div>
@endif
@include('filament.v2.importing-feed')
{{-- After the group: when the next drawing leaves them out, the group does not move in the page (a moved element loses the keyboard). --}}
@includeWhen($first && $config !== null, 'filament.library.uploader-script')
@includeWhen($first, 'filament.v2.on-the-way-script')
@includeWhen($first && $config !== null, 'filament.v2.importing-script')

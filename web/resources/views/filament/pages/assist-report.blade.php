{{--
    A Call Assistant session's report (v1.9 L7/L8, App\Filament\Pages\LiveAssist\AssistReportPage): the summary, the Q&A
    table, coaching, mistakes, promises, action items and the follow-up email. Being made: it looks again every 5 s, and
    each minute while it waits for another call to be over.
    Since V23-30, after the summary: a client or boss call's follow-up message (Copy, Open WhatsApp, Open email), an
    interview's questions to practice again, and what came up from the prep with "Use again for the next round".
--}}
@php
    use App\Filament\Support\ConsoleDates;
    use App\Filament\Support\Shell;
    use App\Services\Assist\AssistRecords;
    use App\Support\NotRead;
    $r = $report ?? [];
    $clock = fn (int $ms): string => sprintf('%d:%02d', intdiv(intdiv($ms, 1000), 60), intdiv($ms, 1000) % 60);
    // The theme's line colour (--border), light and dark alike; --gray-200 is a text colour in the dark.
    $cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);vertical-align:top;';
    // Each heading at the start of its column, in both directions (a th centres itself otherwise).
    $head = 'padding:.5rem .75rem;text-align:start;';
    $muted = 'color:var(--gray-500);';
    // A sentence and its button beside it, or under it on a narrow screen.
    $besides = 'display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;';
    $sentence = 'margin:0;flex:1 1 18rem;';
    $tone = ['good' => 'success', 'weak' => 'warning', 'missed' => 'danger'];
    $c = (array) ($r['coaching'] ?? []);
    $aiNote = match ($reason) {
        'budget' => __("This month's allowance was used up, so the AI did not write the summary, the better answers or the email."),
        'not_set_up' => __('The AI is not set up on the server, so this report has no summary, better answers or email.'),
        'unavailable' => ($r['ai']['cut'] ?? false)
            ? __('The AI did not finish its part of this report: there was too much in this call for one answer. The rest is below.')
            : __('The AI could not write its part of this report. The rest is below.'),
        \App\Services\Usage\AiRest::REASON => __(\App\Services\Usage\AiRest::REPORT),
        \App\Services\Assist\AssistBudget::HELD => $session->practice
            ? __('A practice is running now. When it is over, the AI adds its part of this report by itself. The rest is below.')
            : __('A call is running now. When it is over, the AI adds its part of this report by itself. The rest is below.'),
        'nothing_said' => __('Nothing you said was heard, so there is nothing to coach.'),
        default => null,
    };
@endphp
<x-filament-panels::page>
    <div @if ($making || ! $session->ended()) wire:poll.5s @elseif ($waitsForCall) wire:poll.60s @endif style="display:flex;flex-direction:column;gap:1.5rem" class="el-assist-report">
        <p style="{{ $muted }} margin:0">
            {{ $session->practice ? __('Practice') : __('Call') }} · {{ $meetingType }} ·
            {{ ConsoleDates::dateTime($session->started_at->copy()->setTimezone($tz), Shell::timeFormat()) }} · {{ AssistRecords::duration($session->seconds()) }}
        </p>

        @if ($answers !== [])
            <x-filament::section :heading="__('Your questions')" :description="__('Answered from this session. Not kept: they go when you leave the page.')" data-assist-answers>
                <div style="display:flex;flex-direction:column;gap:1rem">
                    @foreach ($answers as $a)
                        <div>
                            <p style="margin:0;font-weight:600" dir="auto">{{ $a['question'] }}</p>
                            <p style="margin:.25rem 0 0;white-space:pre-line" dir="auto">{{ $a['answer'] }}</p>
                            @if (is_array($a['not_read'] ?? null))
                                <p style="margin:.25rem 0 0;font-weight:600" role="note" data-not-read>{{ NotRead::sentence($a['not_read']) }}</p>
                            @endif
                            @if ($a['citations'] !== [])
                                <ul style="margin:.5rem 0 0;padding-inline-start:1.25rem;list-style:disc;font-size:.875rem">
                                    @foreach ($a['citations'] as $cite)
                                        <li><span style="{{ $muted }}font-variant-numeric:tabular-nums"><bdi>{{ $clock((int) $cite['at_ms']) }}</bdi> · {{ $cite['channel'] === 'me' ? __('You') : __('Them') }}</span> <bdi>“{{ $cite['text'] }}”</bdi></li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endforeach
                </div>
            </x-filament::section>
        @endif

        @if (! $session->ended())
            <x-filament::section><p style="margin:0">{{ __('This session is on now. Its report is made when it ends.') }}</p></x-filament::section>
        @elseif ($report === null && $session->report_status === 'failed')
            <x-filament::section>
                <div style="{{ $besides }}">
                    <p style="{{ $sentence }}">{{ __('The report could not be made. Your words and the suggestions are kept; ask about the session, or delete it.') }}</p>
                    @if ($canAskAgain) {{ $this->againAction }} @endif
                </div>
            </x-filament::section>
        @elseif ($report === null)
            <x-filament::section><p style="margin:0" role="status">{{ __('The report is being made. It shows here in a moment.') }}</p></x-filament::section>
        @else
            @if ($making)
                <p style="{{ $muted }}margin:0" role="status">{{ $noAi ? __('The report is being made. It shows here in a moment.') : __('Updating with the last words of the call…') }}</p>
            @elseif ($aiNote)
                <x-filament::section compact>
                    <div style="{{ $besides }}">
                        <p style="{{ $sentence }}">{{ $aiNote }}</p>
                        @if ($canAskAgain) {{ $this->againAction }} @endif
                    </div>
                </x-filament::section>
            @endif

            @if (is_array($r['not_read'] ?? null))
                <x-filament::section compact data-not-read><p style="margin:0" role="note"><span style="font-weight:600">{{ NotRead::sentence($r['not_read']) }}</span> {{ __('What was said there can be missing from this report.') }}</p></x-filament::section>
            @endif

            @if (filled($r['summary'] ?? null))
                <x-filament::section :heading="__('Summary')">
                    <p style="margin:0;white-space:pre-line" dir="auto">{{ $r['summary'] }}</p>
                    @if (is_array($r['summary_translation'] ?? null))
                        <p style="margin:.75rem 0 0;white-space:pre-line" @if (($r['summary_translation']['language'] ?? '') !== 'roman_urdu') dir="auto" @endif
                           lang="{{ ['urdu' => 'ur', 'roman_urdu' => 'ur-Latn', 'arabic' => 'ar'][$r['summary_translation']['language']] ?? '' }}">{{ $r['summary_translation']['text'] }}</p>
                    @endif
                </x-filament::section>
            @endif

            @if (is_array($r['follow_up'] ?? null))
                @php
                    $followUp = (string) $r['follow_up']['message'];
                    $subject = $r['follow_up_email']['subject'] ?? (filled($r['title'] ?? null) ? $r['title'] : __('Following up on our call'));
                    $copyFollowUp = '{ text: '.\Illuminate\Support\Js::from($followUp).', copied: '.\Illuminate\Support\Js::from(__('Copied')).' }';
                @endphp
                <x-filament::section :heading="__('Follow-up message')" :description="__('A draft from what was said in the call. Read it, then send it.')" data-assist-follow-up>
                    <p style="margin:0;white-space:pre-line" dir="auto">{{ $followUp }}</p>
                    <div style="display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem">
                        <x-filament::button size="sm" icon="heroicon-o-clipboard" :x-data="$copyFollowUp"
                            x-on:click="window.navigator.clipboard.writeText(text); $tooltip(copied, { timeout: 1500 })">{{ __('Copy') }}</x-filament::button>
                        <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-chat-bubble-left-right" target="_blank" rel="noopener noreferrer"
                            :href="'https://wa.me/?text='.rawurlencode($followUp)">{{ __('Open WhatsApp') }}</x-filament::button>
                        <x-filament::button tag="a" color="gray" size="sm" icon="heroicon-o-envelope"
                            :href="'mailto:?subject='.rawurlencode((string) $subject).'&body='.rawurlencode($followUp)">{{ __('Open email') }}</x-filament::button>
                    </div>
                </x-filament::section>
            @endif

            @if (($r['practice_again'] ?? []) !== [])
                @php($better = collect($r['qa'] ?? [])->keyBy('index'))
                <x-filament::section :heading="count($r['practice_again']) === 1 ? __('Practice this question again') : __('Practice the :count hardest questions again', ['count' => count($r['practice_again'])])"
                    :description="__('Say your answers out loud in Practice on the desktop or phone app.')" data-assist-practice-again>
                    {{-- The numbers are written out, each in its own isolate, so they read "1." on a right-to-left page too. --}}
                    <ol style="margin:0;padding:0;list-style:none;display:flex;flex-direction:column;gap:.5rem">
                        @foreach ($r['practice_again'] as $q)
                            <li style="display:flex;gap:.5rem">
                                <span style="flex:none;font-variant-numeric:tabular-nums" aria-hidden="true"><bdi>{{ $loop->iteration }}.</bdi></span>
                                <div style="min-width:0">
                                    <bdi>{{ $q['question'] }}</bdi>
                                    @if (filled($better[$q['index']]['better_answer'] ?? null))
                                        <p style="{{ $muted }}margin:.25rem 0 0">{{ __('Try:') }} <bdi>{{ $better[$q['index']]['better_answer'] }}</bdi></p>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </x-filament::section>
            @endif

            @if (is_array($r['prep_coverage'] ?? null) || $canUseAgain)
                {{-- The prep by name (a link to it) with Use again beside the heading; what came up from it under them. --}}
                <x-filament::section :heading="__('From your prep')" data-assist-from-prep>
                    @if ($prepLink)
                        <x-slot name="description"><a href="{{ $prepLink['url'] }}" wire:navigate style="color:inherit;text-decoration:underline;text-underline-offset:2px"><bdi>{{ $prepLink['title'] }}</bdi></a></x-slot>
                    @endif
                    @if ($canUseAgain)
                        <x-slot name="afterHeader">{{ $this->useAgainAction }}</x-slot>
                    @endif
                    @if (is_array($r['prep_coverage'] ?? null))
                        <p style="margin:0">{{ trans_choice(':came of :total question came up|:came of :total questions came up', (int) $r['prep_coverage']['total'], ['came' => (int) $r['prep_coverage']['came_up'], 'total' => (int) $r['prep_coverage']['total']]) }}</p>
                        @if (($r['prep_coverage']['questions'] ?? []) !== [])
                            <ul style="margin:.5rem 0 0;padding-inline-start:1.25rem;list-style:disc;{{ $muted }}">
                                @foreach ($r['prep_coverage']['questions'] as $q)
                                    <li><bdi>{{ $q }}</bdi></li>
                                @endforeach
                            </ul>
                        @endif
                    @endif
                </x-filament::section>
            @endif

            <x-filament::section :heading="__('Questions and answers')" :description="count($r['qa'] ?? []) === 0 ? __('No questions were asked.') : null">
                @if (($r['qa'] ?? []) !== [])
                    @php($hasHints = collect($r['qa'])->contains(fn ($row) => filled($row['hint']['text'] ?? null)))
                    <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ __('Questions and answers') }}">
                        <table style="width:100%;border-collapse:collapse;font-size:.875rem">
                            <thead><tr>
                                <th scope="col" style="{{ $head }}">{{ __('Question') }}</th>
                                <th scope="col" style="{{ $head }}">{{ __('What you said') }}</th>
                                @if ($hasHints)
                                    <th scope="col" style="{{ $head }}">{{ __('Suggested') }}</th>
                                @endif
                                <th scope="col" style="{{ $head }}white-space:nowrap">{{ __('How it went') }}</th>
                            </tr></thead>
                            <tbody>
                            @foreach ($r['qa'] as $row)
                                <tr>
                                    <td style="{{ $cell }}"><span style="{{ $muted }}font-variant-numeric:tabular-nums"><bdi>{{ $clock((int) $row['at_ms']) }}</bdi></span> <bdi>{{ $row['question'] }}</bdi></td>
                                    <td style="{{ $cell }}">{!! $row['answer'] === null ? '<span style="'.$muted.'">'.e(__('Not answered')).'</span>' : '<bdi>'.e($row['answer']).'</bdi>' !!}</td>
                                    @if ($hasHints)
                                        <td style="{{ $cell }}">
                                            @if ($row['hint'])
                                                {{-- The card's key words in bold (**words**), as the apps show them; the rest as text. --}}
                                                <bdi>{!! preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', e($row['hint']['text'])) !!}</bdi>
                                                @if (($row['hint']['action'] ?? null) === 'used')
                                                    <x-filament::badge color="gray" size="sm">{{ __('assist_context.suggestion_used') }}</x-filament::badge>
                                                @endif
                                            @else
                                                <span style="{{ $muted }}">—</span>
                                            @endif
                                        </td>
                                    @endif
                                    <td style="{{ $cell }}">
                                        @if ($row['verdict'])
                                            <x-filament::badge :color="$tone[$row['verdict']] ?? 'gray'">{{ __(AssistRecords::VERDICTS[$row['verdict']]) }}</x-filament::badge>
                                        @endif
                                        @if ($row['better_answer'])
                                            <p style="margin:.5rem 0 0"><strong>{{ __('Better:') }}</strong> <bdi>{{ $row['better_answer'] }}</bdi></p>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-filament::section>

            <x-filament::section :heading="__('Coaching')">
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(10rem,1fr));gap:1rem">
                    @foreach ([
                        [__('Words per minute'), $c['words_per_minute'] ?? '—', __('About 120–150 is easy to follow')],
                        [__('Filler words'), (string) ($c['filler_words']['count'] ?? 0), collect($c['filler_words']['top'] ?? [])->map(fn ($f) => $f['word'].' ×'.$f['count'])->implode(', ') ?: __('None heard')],
                        [__('You talked'), isset($c['talk_ratio']['me']) ? $c['talk_ratio']['me'].'%' : '—', __('of the time either of you spoke')],
                        [__('Long pauses'), (string) ($c['long_pauses']['count'] ?? 0), __('before an answer, :seconds s or more', ['seconds' => intdiv((int) ($c['long_pauses']['threshold_ms'] ?? 3000), 1000)])],
                    ] as [$label, $value, $hint])
                        <div>
                            <div style="{{ $muted }}font-size:.875rem">{{ $label }}</div>
                            <div style="font-size:1.5rem;font-weight:600;font-variant-numeric:tabular-nums">{{ $value }}</div>
                            <div style="{{ $muted }}font-size:.75rem">{{ $hint }}</div>
                        </div>
                    @endforeach
                </div>
                @if (($c['grammar'] ?? []) !== [])
                    <h3 style="font-weight:600;margin:1.25rem 0 .5rem">{{ __('Grammar') }}</h3>
                    <ul style="margin:0;padding-inline-start:1.25rem;list-style:disc;display:flex;flex-direction:column;gap:.5rem">
                        @foreach ($c['grammar'] as $fix)
                            <li>
                                <s style="{{ $muted }}"><bdi>{{ $fix['said'] }}</bdi></s>
                                <span style="display:block"><strong>{{ __('Better:') }}</strong> <bdi>{{ $fix['better'] }}</bdi>@if (filled($fix['why'] ?? null)) <span style="{{ $muted }}">· <bdi>{{ $fix['why'] }}</bdi></span>@endif</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-filament::section>

            {{-- A promise that Action items already lists is shown there only. --}}
            @php($lists = ['mistakes' => (array) ($r['mistakes'] ?? []), 'promises' => AssistRecords::newPromises((array) ($r['promises'] ?? []), (array) ($r['action_items'] ?? [])), 'action_items' => (array) ($r['action_items'] ?? [])])
            @foreach ([['mistakes', __('Against the facts')], ['promises', __('Promises you made')], ['action_items', __('Action items')]] as [$key, $heading])
                @if ($lists[$key] !== [])
                    <x-filament::section :heading="$heading">
                        <ul style="margin:0;padding-inline-start:1.25rem;list-style:disc">
                            @foreach ($lists[$key] as $item)
                                @if (is_array($item))
                                    <li><bdi>{{ $item['said'] }}</bdi> <span style="{{ $muted }}">— <bdi>{{ $item['fact'] }}</bdi></span></li>
                                @else
                                    <li><bdi>{{ $item }}</bdi></li>
                                @endif
                            @endforeach
                        </ul>
                    </x-filament::section>
                @endif
            @endforeach

            @if (is_array($r['follow_up_email'] ?? null) && ! is_array($r['follow_up'] ?? null))
                @php($copyEmail = '{ text: '.\Illuminate\Support\Js::from($r['follow_up_email']['subject']."\n\n".$r['follow_up_email']['body']).', copied: '.\Illuminate\Support\Js::from(__('Copied')).' }')
                <x-filament::section :heading="__('Follow-up email')">
                    @if (($r['follow_up_email']['left_out'] ?? []) !== [])
                        <p style="{{ $muted }}margin:0 0 .75rem" data-assist-left-out>{{ __('Left out, because nobody said this in the call:') }}
                            @foreach ($r['follow_up_email']['left_out'] as $sentence)<bdi>“{{ $sentence }}”</bdi>@if (! $loop->last), @endif @endforeach</p>
                    @endif
                    <p style="margin:0 0 .5rem;font-weight:600" dir="auto">{{ $r['follow_up_email']['subject'] }}</p>
                    <p style="margin:0;white-space:pre-line" dir="auto">{{ $r['follow_up_email']['body'] }}</p>
                    <div style="margin-top:.75rem">
                        <x-filament::button color="gray" size="sm" icon="heroicon-o-clipboard" :x-data="$copyEmail"
                            x-on:click="window.navigator.clipboard.writeText(text); $tooltip(copied, { timeout: 1500 })">{{ __('Copy email') }}</x-filament::button>
                    </div>
                </x-filament::section>
            @endif

            @if (($r['email_left_out'] ?? []) !== [] && ! is_array($r['follow_up'] ?? null))
                <x-filament::section :heading="__('Follow-up email')">
                    <p style="{{ $muted }}margin:0" data-assist-left-out>{{ __('Left out, because nobody said this in the call:') }}
                        @foreach ($r['email_left_out'] as $sentence)<bdi>“{{ $sentence }}”</bdi>@if (! $loop->last), @endif @endforeach</p>
                </x-filament::section>
            @endif

            @if (($r['facts'] ?? []) !== [])
                <x-filament::section :heading="__('Facts noted during the call')" collapsible collapsed>
                    <ul style="margin:0;padding-inline-start:1.25rem;list-style:disc">
                        @foreach ($r['facts'] as $fact)
                            <li><bdi>{{ $fact }}</bdi></li>
                        @endforeach
                    </ul>
                </x-filament::section>
            @endif
        @endif
    </div>
    <style>
        @media print {
            .fi-sidebar, .fi-topbar, .fi-header-actions, .fi-breadcrumbs { display: none !important; }
            .el-assist-report .fi-section { break-inside: avoid; }
        }
    </style>
</x-filament-panels::page>

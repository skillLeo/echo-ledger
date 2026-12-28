<x-filament-panels::page>
    @php
        $pct = fn (?float $v): string => $v === null ? '—' : number_format($v * 100, 1).'%';
        $cell = 'padding:.5rem .75rem;border-top:1px solid var(--border);';
        $num = $cell.'text-align:right;font-variant-numeric:tabular-nums;';
        $head = 'padding:.5rem .75rem;text-align:right';
    @endphp

    <div style="display:flex;flex-direction:column;gap:1.5rem">
        <x-filament::section heading="How to test the engines" collapsible :collapsed="$report['recordings'] !== []">
            <ol style="list-style:decimal;padding-left:1.25rem;display:flex;flex-direction:column;gap:.35rem;font-size:.875rem">
                <li>Pick about 10 typical recordings per category: Urdu, English, Arabic and mixed (real calls, both speakers, a few noisy ones).</li>
                <li>On each recording choose <strong>⋯ → Use as Accuracy Lab reference</strong>: correct the words exactly as spoken, or paste or upload a corrected text (TurboScribe's .txt, .srt, .vtt or .docx; time codes and speaker labels are removed). Add the Roman Urdu text too to score the Roman Urdu view, and choose the category.</li>
                <li>Choose <strong>⋯ → Compare engines</strong> with up to three engines (Gemini is one once its key is on API Credentials and Google Gemini may hear customers is on in Settings). Some engines are listed once per model, such as Scribe v2 and Scribe v3: pick both to see them side by side, they run one after the other. A new run of the same model replaces its earlier run on that recording, with its score.</li>
                <li>Come back here when the runs are done: each one is scored against your references, the original transcript and its Roman Urdu view apart.</li>
                <li>Press <strong>Apply winners</strong> to make the best engine the first one of each category's list (Urdu, English, Auto for mixed calls, and Arabic). The other engines keep their order. Mixed Arabic and English has no list of its own, so its scores are only shown. Microsoft can be tried on Arabic and Urdu but never becomes their first engine. A model you chose by name puts its engine first only when it is the model set on Settings, as that is the one new recordings run.</li>
            </ol>
            <p style="font-size:.8125rem;color:var(--text-muted);margin-top:.5rem">
                Word error rate (WER) and character error rate (CER) count the words or letters an engine got wrong, left out or added,
                after ignoring case, punctuation and Urdu spelling variants; Roman Urdu also ignores doubled letters ("theek" and "thik" are the same word).
                Lower is better. The winner has the lowest WER on the original transcript; Roman Urdu breaks ties. Long recordings are scored on their first 4,000 words.
            </p>
        </x-filament::section>

        @forelse ($report['languages'] as $language)
            <x-filament::section :heading="$language['label']">
                <div style="overflow-x:auto" tabindex="0" role="region" aria-label="{{ $language['label'] }}">
                    <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                        <thead><tr style="text-align:left">
                            <th style="padding:.5rem .75rem">Engine</th><th style="{{ $head }}">Recordings</th><th style="{{ $head }}">WER</th><th style="{{ $head }}">CER</th>
                            @if ($language['roman'])
                                <th style="{{ $head }}">Roman Urdu WER</th><th style="{{ $head }}">Roman Urdu CER</th>
                            @endif
                            <th style="{{ $head }}">Seconds per audio minute</th><th style="{{ $head }}">Cost per audio hour</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($language['engines'] as $engine)
                                <tr>
                                    <td style="{{ $cell }}">{{ $engine['label'] }} @if ($engine['provider'] === $language['winner']) <span style="font-size:.6875rem;color:var(--text-muted)">· best</span> @elseif ($engine['wer'] === null && $engine['roman_wer'] === null) <span style="font-size:.6875rem;color:var(--text-muted)">· not scored yet</span> @endif</td>
                                    <td style="{{ $num }}">{{ max($engine['recordings'], $engine['roman_recordings']) }}</td>
                                    <td style="{{ $num }}">{{ $pct($engine['wer']) }}</td>
                                    <td style="{{ $num }}">{{ $pct($engine['cer']) }}</td>
                                    @if ($language['roman'])
                                        <td style="{{ $num }}">{{ $pct($engine['roman_wer']) }}</td>
                                        <td style="{{ $num }}">{{ $pct($engine['roman_cer']) }}</td>
                                    @endif
                                    <td style="{{ $num }}">{{ $engine['seconds_per_audio_minute'] ?? '—' }}</td>
                                    <td style="{{ $num }}">{{ $engine['cost_per_hour_usd'] === null ? '—' : '$'.number_format($engine['cost_per_hour_usd'], 3) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($language['winner_note'] !== null)
                    <p style="font-size:.8125rem;color:var(--text-muted);margin-top:.5rem">Apply winners leaves this list as it is. {{ $language['winner_note'] }}</p>
                @endif
            </x-filament::section>
        @empty
            <x-filament::section>
                <p style="color:var(--text-muted)">No scores yet. Mark a recording as a reference and run "Compare engines" on it.</p>
            </x-filament::section>
        @endforelse

        @if ($report['recordings'] !== [])
            <x-filament::section heading="Reference recordings">
                <div style="overflow-x:auto" tabindex="0" role="region" aria-label="Reference recordings">
                    <table style="width:100%;font-size:.875rem;border-collapse:collapse">
                        <thead><tr style="text-align:left"><th style="padding:.5rem .75rem">Recording</th><th style="padding:.5rem .75rem">Category</th><th style="padding:.5rem .75rem">Word error rate per engine (original · Roman Urdu)</th></tr></thead>
                        <tbody>
                            @foreach ($report['recordings'] as $recording)
                                <tr>
                                    <td style="{{ $cell }}"><a href="{{ \App\Filament\Resources\CaptureSessions\CaptureSessionResource::getUrl('view', ['record' => $recording['id']], panel: 'app') }}" style="text-decoration:underline" dir="auto">{{ $recording['title'] }}</a></td>
                                    <td style="{{ $cell }}">{{ $recording['language'] }}</td>
                                    <td style="{{ $cell }}">
                                        @forelse ($recording['scores'] as $provider => $score)
                                            <span style="margin-right:.75rem">{{ \App\Services\Accuracy\EnginePick::parse((string) $provider)?->label() ?? $provider }}:
                                                @if ($score === null)
                                                    scoring…
                                                @else
                                                    {{ $pct($score['wer']) }}@if ($score['roman_wer'] !== null) · {{ $pct($score['roman_wer']) }}@elseif ($score['roman_pending']) · Roman Urdu being made…@endif
                                                @endif
                                            </span>
                                        @empty
                                            <span style="color:var(--text-muted)">No "Compare engines" runs yet</span>
                                        @endforelse
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>

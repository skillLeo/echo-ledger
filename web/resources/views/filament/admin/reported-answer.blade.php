{{-- Admin → Reported answers → Read (PR-H08): one report in full, as the person sent it. --}}
@php
    /** @var \App\Models\AiFeedback $report */
    $where = (\App\Models\AiFeedback::SURFACES[$report->surface] ?? $report->surface).' · '.(\App\Models\AiFeedback::CLIENTS[$report->client] ?? $report->client);
@endphp
<div class="space-y-4 text-sm">
    <p class="text-gray-500 dark:text-gray-400">
        {{ $report->user->email }} · {{ $where }} · {{ $report->created_at->format('M j, Y H:i') }}
        @if ($report->rating === 'down') · Thumbs down @elseif ($report->rating === 'up') · Thumbs up @endif
    </p>
    <div>
        <p class="font-medium">Their note</p>
        <p class="mt-1 whitespace-pre-line" dir="auto">{{ filled($report->note) ? $report->note : 'No note.' }}</p>
    </div>
    <div>
        <p class="font-medium">The answer they reported</p>
        @if (filled($report->answer_excerpt))
            <blockquote class="mt-1 whitespace-pre-line rounded-lg border border-gray-200 p-3 dark:border-white/10" dir="auto">{{ $report->answer_excerpt }}</blockquote>
        @else
            <p class="mt-1 text-gray-500 dark:text-gray-400">The app did not send the answer.</p>
        @endif
    </div>
    @if ($report->reviewed_at !== null)
        <p class="text-gray-500 dark:text-gray-400">Reviewed {{ $report->reviewed_at->format('M j, Y H:i') }}@if ($report->reviewer !== null) by {{ $report->reviewer->name }}@endif.</p>
    @endif
</div>

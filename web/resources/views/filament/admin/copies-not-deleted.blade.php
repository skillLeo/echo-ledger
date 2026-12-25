{{-- Copies of recordings that several deletes could not remove at a speech company (ProviderCopyEraser::stuck). --}}
<div data-copies-not-deleted role="status">
    <x-filament::callout color="warning" icon="heroicon-o-trash"
        heading="Copies of recordings are still at a speech company"
        description="The server asked for them to be deleted several times and keeps asking until it works. Check the company's key in API Credentials. If the key is right, delete the copies on the company's own website.">
        <x-slot name="footer">
            <ul style="margin:0;padding-inline-start:1.1rem;list-style:disc;font-size:.875rem">
                @foreach ($copies as $row)
                    <li><strong>{{ $row['company'] }}</strong>: {{ $row['copies'] }} {{ $row['copies'] === 1 ? 'copy' : 'copies' }}, the oldest since {{ $row['since']->format('Y-m-d') }}</li>
                @endforeach
            </ul>
        </x-slot>
    </x-filament::callout>
</div>

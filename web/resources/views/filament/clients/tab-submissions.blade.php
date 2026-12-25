{{-- What came through this project's request links (App\Livewire\Submissions), for its maker. --}}
<div style="max-width: 880px">
    @livewire(\App\Livewire\Submissions::class, ['clientId' => (string) $client->id], key('submissions-'.$client->id))
</div>

{{-- The Library's Submissions (App\Filament\Pages\SubmissionsPage): those with no project. --}}
<div>
    @livewire(\App\Livewire\Submissions::class, ['clientId' => null], key('submissions-none'))
</div>

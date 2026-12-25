<?php

declare(strict_types=1);

namespace App\Livewire\Labels;

use App\Exceptions\ApiError;
use App\Filament\Support\Notice;
use App\Filament\Support\Refusal;
use App\Livewire\Shell\Sidebar;
use App\Services\Workspaces\ConsoleAccess;
use App\Support\Labels\ConsoleLabels;
use App\Support\Labels\DataColours;
use App\Support\Labels\LabelsV2;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Settings › Labels (labels_v2, LABELS.md 1–4), as the desktop's: the person's labels with their colour and how many
 * recordings each is on, Edit and Delete for each (the label windows), New label, and the suggested labels (Urgent,
 * Pending, In progress, Follow up, Done) added only where missing. The same labels as the sidebar's.
 */
class LabelSettings extends Component
{
    /** A label changed here or anywhere on the page: the list draws again. */
    #[On(LabelWindows::CHANGED)]
    public function refreshLabels(): void {}

    /** Add suggested labels (none yet) and Restore default labels: the five the person lacks, in their language. */
    public function addSuggested(): void
    {
        if (! LabelsV2::on() || ConsoleAccess::readOnly()) {
            return;
        }
        try {
            $added = app(ConsoleLabels::class)->defaults();
        } catch (ApiError $e) {
            Notice::make()->title(Refusal::words($e))->warning()->send();

            return;
        }
        if ($added !== []) {
            $this->dispatch(Sidebar::LIVE_EVENT);
        }
        Notice::make()->title($added !== []
            ? trans_choice(':count suggested label added|:count suggested labels added', count($added), ['count' => count($added)])
            : __('You already have every suggested label.'))->success()->send();
    }

    public function render(): View
    {
        $labels = LabelsV2::on() ? app(ConsoleLabels::class)->index() : [];

        return view('livewire.labels.label-settings', [
            'labels' => array_map(fn (array $label): array => [...$label, 'look' => DataColours::look($label['color'])], $labels),
            'readOnly' => ConsoleAccess::readOnly(),
        ]);
    }
}

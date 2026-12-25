<?php

declare(strict_types=1);

namespace App\Livewire\Labels;

use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Support\Notice;
use App\Filament\Support\Refusal;
use App\Livewire\Shell\Sidebar;
use App\Services\LibraryOrganiser;
use App\Services\Lists\LabelLists;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use App\Support\Labels\ConsoleLabels;
use App\Support\Labels\DataColours;
use App\Support\Labels\LabelsV2;
use Filament\Actions\Action;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The console's label windows while labels_v2 is on (LABELS.md 3 and 4), once at the end of every page so the
 * sidebar, Settings › Labels and a row's menu open the same ones: the label editor (a name of at most 30 characters,
 * unique in any letter case; one of the 12 presets and grey, or a custom colour; the chip as it will look; Enter
 * saves) and Delete's question (how many recordings it is on; they stay), then a toast with Undo for a few seconds.
 * The icon picker joins once the console draws the shared icons (LB5); until then a label's icon is kept as it is.
 */
class LabelWindows extends Component
{
    public const EDITOR = 'el-label-editor';

    public const DELETE = 'el-label-delete';

    /** After any change: the sidebar and Settings › Labels draw the labels again. */
    public const CHANGED = 'el-labels-changed';

    /** The label being changed, or null while making one. */
    public ?string $editing = null;

    public string $name = '';

    /** A preset's name, or "custom". */
    public string $preset = 'red';

    /** The custom colour as typed: # and six digits or letters. */
    public string $code = '';

    /** The label's icon, kept as it is (the console has no picker yet). */
    public ?string $icon = null;

    /** The server's refusal, said above the fields. */
    public ?string $refused = null;

    public ?string $deleting = null;

    public string $deletingName = '';

    public int $deletingCount = 0;

    /**
     * The recordings a new label goes on once made (a row's Labels › New label…): only the person's own, as the
     * Library's list has them, at most as many as a bulk change takes.
     *
     * @var list<string>
     */
    #[Locked]
    public array $for = [];

    /** @param  array<int, mixed>  $for */
    #[On('el-label-new')]
    public function openNew(string $name = '', array $for = []): void
    {
        if (! $this->allowed()) {
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $for), fn (string $id): bool => $id !== '')));
        $this->for = $ids === [] ? [] : CaptureSessionResource::getEloquentQuery()->whereIn('id', array_slice($ids, 0, LibraryOrganiser::MAX_BULK))
            ->pluck('id')->map(fn (mixed $id): string => (string) $id)->values()->all();
        $this->resetErrorBag();
        $this->editing = null;
        $this->name = mb_substr(trim($name), 0, LabelsV2::MAX_NAME);
        $this->setColour(DataColours::next(array_column($this->labels()->index(), 'color')));
        $this->icon = null;
        $this->refused = null;
        $this->dispatch('open-modal', id: self::EDITOR);
    }

    #[On('el-label-edit')]
    public function openEdit(string $key): void
    {
        $label = $this->allowed() ? $this->labels()->find($key) : null;
        if ($label === null) {
            return;
        }
        $this->resetErrorBag();
        $this->editing = $label['key'];
        $this->name = $label['name'];
        $this->setColour(DataColours::isStored($label['color']) ? strtolower((string) $label['color']) : DataColours::PRESETS['grey']);
        $this->icon = $label['icon'];
        $this->refused = null;
        $this->dispatch('open-modal', id: self::EDITOR);
    }

    /** Custom colour: the code field starts with the colour the label has now. */
    public function updatedPreset(string $value): void
    {
        if ($value === 'custom') {
            if (! DataColours::isStored($this->code)) {
                $this->code = strtoupper(DataColours::PRESETS['red']);
            }

            return;
        }
        if (! isset(DataColours::PRESETS[$value])) {
            $this->preset = 'red';
        }
    }

    public function updatedCode(string $value): void
    {
        $this->resetErrorBag('code');
    }

    public function updatedName(): void
    {
        $this->refused = null;
    }

    /** The colour the editor holds as the server stores it, or null while the custom code is not a colour yet. */
    public function colour(): ?string
    {
        if ($this->preset !== 'custom') {
            return DataColours::PRESETS[$this->preset] ?? DataColours::PRESETS['grey'];
        }
        $code = trim($this->code);
        $code = str_starts_with($code, '#') ? $code : '#'.$code;

        return DataColours::isStored($code) ? strtolower($code) : null;
    }

    public function save(): void
    {
        if (! $this->allowed()) {
            return;
        }
        $this->refused = null;
        $name = trim((string) preg_replace('/\s+/u', ' ', $this->name));
        $own = $this->editing !== null ? $this->labels()->find($this->editing) : null;
        if ($this->editing !== null && $own === null) {
            $this->dispatch('close-modal', id: self::EDITOR);

            return;
        }
        $problems = [];
        $nameProblem = $this->nameProblem($name, $own);
        if ($nameProblem !== null) {
            $problems['name'] = $nameProblem;
        }
        $colour = $this->colour();
        if ($colour === null) {
            $problems['code'] = __('Type the colour as # and 6 digits or letters.');
        }
        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
        try {
            if ($own === null) {
                $saved = $this->labels()->create($name, (string) $colour, $this->icon);
            } else {
                $saved = $this->labels()->update($own['key'], $name === $own['name'] ? null : $name, (string) $colour, $this->icon);
            }
        } catch (ApiError $e) {
            $this->refuse($e);

            return;
        }
        $this->dispatch('close-modal', id: self::EDITOR);
        if ($own === null && $this->for !== []) {
            $this->labelRecordings($saved['name']);
        }
        $this->changed();
        Notice::make()->title($own === null ? __(':name added', ['name' => $saved['name']]) : __('Saved'))->success()->send();
    }

    #[On('el-label-delete')]
    public function askDelete(string $key): void
    {
        $label = $this->allowed() ? $this->labels()->find($key) : null;
        if ($label === null) {
            return;
        }
        $this->deleting = $label['key'];
        $this->deletingName = $label['name'];
        $this->deletingCount = $label['count'];
        $this->dispatch('open-modal', id: self::DELETE);
    }

    public function delete(): void
    {
        if (! $this->allowed() || $this->deleting === null) {
            return;
        }
        $key = $this->deleting;
        $name = $this->deletingName;
        try {
            $until = $this->labels()->delete($key);
        } catch (ApiError $e) {
            $this->dispatch('close-modal', id: self::DELETE);
            Notice::make()->title(Refusal::words($e))->warning()->send();

            return;
        }
        $this->deleting = null;
        $this->dispatch('close-modal', id: self::DELETE);
        $this->changed();
        $notice = Notice::make()->title(__(':name deleted · its recordings are still in your Library', ['name' => $name]))->success();
        if ($until !== null) {
            $notice->duration(LabelsV2::UNDO_SECONDS * 1000)
                ->actions([Action::make('undo')->label(__('Undo'))->link()->dispatch('el-label-restore', ['key' => $key])->close()]);
        }
        $notice->send();
    }

    /** Undo, from the toast: the label back on its recordings, on this device or any other of the person's. */
    #[On('el-label-restore')]
    public function restore(string $key): void
    {
        if (! $this->allowed()) {
            return;
        }
        try {
            $back = $this->labels()->restore($key);
        } catch (ApiError $e) {
            Notice::make()->title(match ($e->apiCode()) {
                'list_exists' => __('You already have a label called :name.', ['name' => (string) ($e->extra()['name'] ?? $key)]),
                'label_limit_reached' => __('You can have at most 100 labels.'),
                default => __('It can no longer be brought back.'),
            })->warning()->send();

            return;
        }
        $this->changed();
        Notice::make()->title(__(':name is back', ['name' => $back['name']]))->success()->send();
    }

    public function render(): View
    {
        $colour = $this->colour();
        $own = $this->editing !== null ? $this->labels()->find($this->editing) : null;

        return view('livewire.labels.label-windows', [
            'words' => DataColours::words(),
            'order' => DataColours::ORDER,
            'presets' => DataColours::PRESETS,
            'look' => DataColours::look($colour ?? DataColours::PRESETS['grey']),
            'custom' => $colour !== null && $this->preset === 'custom' ? $colour : null,
            // An older name longer than 30 may stay as it is: the field lets it be that long.
            'maxName' => max(LabelsV2::MAX_NAME, $own !== null ? mb_strlen($own['name']) : 0),
            // The name isolated in the question, in either direction.
            'deleteTitle' => new HtmlString(str_replace('%name%', '<bdi>'.e($this->deletingName).'</bdi>', e(__('Delete “:name”?', ['name' => '%name%'])))),
            'deleteBody' => $this->deletingCount > 0
                ? trans_choice("It's on :count recording. The recording stays; only the label is removed.|It's on :count recordings. The recordings stay; only the label is removed.", $this->deletingCount, ['count' => number_format($this->deletingCount)])
                : __("It isn't on any recording."),
        ]);
    }

    private function setColour(string $stored): void
    {
        $name = DataColours::name($stored);
        $this->preset = $name ?? 'custom';
        $this->code = $name === null ? strtoupper($stored) : '';
    }

    /**
     * Empty, too long (a new name), a fixed chip's name, or another label's in any letter case; null when fine.
     *
     * @param  array<string, mixed>|null  $own
     */
    private function nameProblem(string $name, ?array $own): ?string
    {
        if ($name === '') {
            return __('Give the label a name.');
        }
        $key = LabelLists::key($name);
        $same = $own !== null && $key === LabelLists::key($own['name']);
        if (mb_strlen($name) > LabelsV2::MAX_NAME && ! $same) {
            return __('Use at most :n characters.', ['n' => LabelsV2::MAX_NAME]);
        }
        if ($same) {
            return null;
        }
        if (LabelLists::reserved($key)) {
            return __(":name is one of the Library's views. Choose another name.", ['name' => $name]);
        }
        foreach ($this->labels()->index() as $label) {
            if (LabelLists::key($label['name']) === $key && $label['key'] !== ($own['key'] ?? null)) {
                return __('You already have a label called :name.', ['name' => $label['name']]);
            }
        }

        return null;
    }

    /** The server's refusal in the console's words: under the name when it is about the name, else above the fields. */
    private function refuse(ApiError $e): void
    {
        $extra = $e->extra();
        $code = $e->apiCode();
        if ($code === 'list_exists') {
            $this->addError('name', __('You already have a label called :name.', ['name' => (string) ($extra['name'] ?? trim($this->name))]));

            return;
        }
        if ($code === 'name_reserved') {
            $this->addError('name', __(":name is one of the Library's views. Choose another name.", ['name' => trim($this->name)]));

            return;
        }
        if ($code === 'label_limit_reached') {
            $this->refused = __('You can have at most 100 labels.');

            return;
        }
        $errors = $extra['errors'] ?? [];
        if (is_array($errors) && isset($errors['name'][0])) {
            $this->addError('name', Refusal::words($e));

            return;
        }
        $this->refused = Refusal::words($e);
    }

    /** The recordings of a row's Labels › New label… go in the label just made. */
    private function labelRecordings(string $name): void
    {
        $ids = $this->for;
        $this->for = [];
        try {
            app(LibraryOrganiser::class)->bulk((int) CurrentWorkspace::id(), $ids, 'label', null, $name, auth()->user());
        } catch (ApiError $e) {
            Notice::make()->title(Refusal::words($e))->warning()->send();
        }
    }

    /** The sidebar, Settings › Labels and the Library's rows draw the labels again. */
    private function changed(): void
    {
        $this->dispatch(self::CHANGED);
        $this->dispatch(Sidebar::LIVE_EVENT);
        $this->dispatch('el-library-changed');
    }

    private function allowed(): bool
    {
        return LabelsV2::on() && ! ConsoleAccess::readOnly();
    }

    private function labels(): ConsoleLabels
    {
        return app(ConsoleLabels::class);
    }
}

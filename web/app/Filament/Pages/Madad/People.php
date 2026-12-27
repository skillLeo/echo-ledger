<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad;

use App\Exceptions\ApiError;
use App\Filament\Support\PeoplePages;
use App\Filament\Support\Refusal;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\LibraryOrganiser;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\CurrentWorkspace;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;

/**
 * People & projects on the website (design pictures 22 and 25): everybody the person talks with, what was agreed last and
 * what is still to settle, and the calls that stand in no file yet. It reads what the apps read (PeopleView).
 */
class People extends Page
{
    use Concerns\IsOwnPeoplePage;

    private const NO_LABEL = 'none';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'people';

    protected string $view = 'filament.madad.people';

    /** Private words: the browser keeps no copy of the page. */
    protected static string|array $routeMiddleware = ['cache.headers:no_store;private'];

    /**
     * The calls that were put into a file just now, so they can be taken out again.
     *
     * @var array{project: string, calls: list<string>}|null
     */
    #[Locked]
    public ?array $filed = null;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'madad.people';
    }

    public function getTitle(): string
    {
        return self::words()->w('title');
    }

    /** A name is enough: the new file opens at once. */
    public function addAction(): Action
    {
        $words = self::words();

        return Action::make('add')->label($words->w('add'))->modalHeading($words->w('add'))->modalDescription($words->w('addAbout'))->modalWidth('lg')
            ->schema([
                TextInput::make('name')->label($words->w('name'))->placeholder($words->w('nameHint'))->maxLength(120)->autofocus()
                    // Not required(): the browser would say it first, in its own words and its own language.
                    ->rule('required')->validationMessages(['required' => $words->w('nameMissing')])
                    ->rule(fn (): Closure => static function (string $field, mixed $value, Closure $fail) use ($words): void {
                        $name = is_string($value) ? trim($value) : '';
                        if ($name !== '' && app(ProjectTree::class)->nameClash((int) CurrentWorkspace::id(), null, $name) !== null) {
                            $fail($words->w('nameTaken', ['name' => $name]));
                        }
                    }),
                Radio::make('kind')->label($words->w('who'))->inline()->default(self::NO_LABEL)
                    ->options([...array_combine(Client::KINDS, array_map(static fn (string $kind): string => $words->w('label.'.$kind), Client::KINDS)), self::NO_LABEL => $words->w('label.none')]),
            ])
            ->modalSubmitActionLabel($words->w('addIt'))->modalCancelActionLabel($words->w('cancel'))
            ->action(function (array $data, Action $action): void {
                $name = trim((string) $data['name']);
                $workspace = (int) CurrentWorkspace::id();
                try {
                    $person = PeoplePages::mayChange();
                    // Checked again where it lands, with the other changes of the workspace's projects waiting.
                    $made = app(ProjectTree::class)->place($workspace, static function () use ($workspace, $name, $data, $person): Client {
                        app(ProjectTree::class)->assertNameFree($workspace, null, $name);

                        return Client::query()->create(['workspace_id' => $workspace, 'user_id' => $person->id, 'name' => $name,
                            'kind' => in_array($data['kind'] ?? null, Client::KINDS, true) ? $data['kind'] : null]);
                    });
                } catch (ApiError $e) {
                    Refusal::notice($e)->send();
                    $action->halt();

                    return;
                }
                $this->redirect(PeoplePages::fileUrl((string) $made->id));
            });
    }

    /**
     * Yes to what the page asked: these calls into this file. When the question is another one by now (a call came, somebody
     * was renamed), nothing moves and the page asks anew.
     */
    public function putIn(string $project, string $calls): void
    {
        $asks = self::view()->list((int) CurrentWorkspace::id(), PeoplePages::person()->id)['suggestion'];
        if ($asks !== null && $asks['id'] === $project && implode(',', $asks['calls']) === $calls) {
            $this->put($asks['id'], $asks['calls']);
        }
    }

    public function chooseAction(): Action
    {
        $words = self::words();
        $list = fn (): array => once(static fn (): array => self::view()->list((int) CurrentWorkspace::id(), PeoplePages::person()->id));

        return Action::make('choose')->label($words->w('chooseMyself'))->color('gray')->modalHeading($words->w('chooseMyself'))->modalWidth('lg')
            ->schema([
                CheckboxList::make('calls')->label($words->w('whichCalls'))->rule('required')->validationMessages(['required' => $words->w('whichCalls')])
                    ->options(fn (): array => array_column(array_map(static fn (array $call): array => ['id' => $call['id'], 'text' => $call['title']['text']], $list()['loose']['calls']), 'text', 'id'))
                    ->descriptions(fn (): array => array_column($list()['loose']['calls'], 'about', 'id')),
                Select::make('project')->label($words->w('whoseFile'))->placeholder($words->w('choose'))->rule('required')->validationMessages(['required' => $words->w('whoseFile')])->searchable()
                    ->options(fn (): array => array_map(static fn (array $name): string => $name['text'], array_column($list()['people'], 'name', 'id'))),
            ])
            ->modalSubmitActionLabel($words->w('putThere'))->modalCancelActionLabel($words->w('cancel'))
            ->action(fn (array $data) => $this->put((string) $data['project'], array_values(array_map(strval(...), $data['calls']))));
    }

    /** Undo: the calls that still stand where they were put. */
    public function putBack(): void
    {
        $filed = $this->filed;
        $this->filed = null;
        if ($filed !== null) {
            $this->move(self::own($filed['calls'], PeoplePages::file($filed['project'])->id), null);
        }
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $list = self::view()->list((int) CurrentWorkspace::id(), PeoplePages::person()->id);
        $filed = $this->filed === null ? null : array_find($list['people'], fn (array $one): bool => $one['id'] === $this->filed['project']);

        return [...$list, 'words' => self::words(), 'filedIn' => $filed === null ? null : $filed['short']];
    }

    /** @param  list<string>  $calls */
    private function put(string $project, array $calls): void
    {
        $file = PeoplePages::file($project);
        $own = self::own($calls, null);
        if ($own !== [] && $this->move($own, (string) $file->id)) {
            $this->filed = ['project' => (string) $file->id, 'calls' => $own];
        }
    }

    /**
     * Of [$calls], the person's own that stand in [$project] (null: in no file).
     *
     * @param  list<string>  $calls
     * @return list<string>
     */
    private static function own(array $calls, ?string $project): array
    {
        return array_values(CaptureSession::query()->where(['workspace_id' => (int) CurrentWorkspace::id(), 'user_id' => PeoplePages::person()->id, 'client_id' => $project])
            ->whereKey($calls)->pluck('id')->map(strval(...))->all());
    }

    /** @param  list<string>  $calls */
    private function move(array $calls, ?string $project): bool
    {
        try {
            app(LibraryOrganiser::class)->bulk((int) CurrentWorkspace::id(), $calls, 'move', $project, null, PeoplePages::mayChange());
        } catch (ApiError $e) {
            Refusal::notice($e)->send();

            return false;
        }

        return true;
    }
}

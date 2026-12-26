<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad;

use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\PeoplePages;
use App\Filament\Support\Refusal;
use App\Filament\Support\SharingActions;
use App\Models\Client;
use App\Services\Madad\Places;
use App\Services\Madad\Shown\PeopleView;
use App\Services\Madad\Where;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * One person or project on the website (design picture 23): what is known, each with its proof and the way to it, the calls,
 * the papers and the person's own rules. It reads what the apps read (PeopleView); the rules are a part of their own
 * (App\Livewire\Madad\OwnRules), so their words are in nothing that this page sends.
 */
class Person extends Page
{
    use Concerns\IsOwnPeoplePage;

    public const TABS = ['facts', 'calls', 'documents', 'rules'];

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'people/{project}';

    protected string $view = 'filament.madad.person';

    /** Private words: the browser keeps no copy of the page. */
    protected static string|array $routeMiddleware = ['cache.headers:no_store;private'];

    #[Locked]
    public string $projectId = '';

    #[Url]
    public string $tab = 'facts';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'madad.person';
    }

    public function mount(string $project): void
    {
        $this->projectId = (string) PeoplePages::file($project)->id;
    }

    public function getTitle(): string
    {
        return $this->projectId === '' ? self::words()->w('title') : PeoplePages::file($this->projectId)->name;
    }

    /** What kind of person or project it is; it changes nothing in how the project works. */
    public function label(?string $kind): void
    {
        abort_unless($kind === null || in_array($kind, Client::KINDS, true), 404);
        $this->change(static fn (Client $file) => $file->update(['kind' => $kind]));
    }

    public function renameProjectAction(): Action
    {
        return SharingActions::renameProject()->record(fn (): Client => PeoplePages::file($this->projectId))->label(self::words()->w('rename'))->icon(null)
            ->before(fn () => PeoplePages::mayChange());
    }

    public function whereAction(): Action
    {
        $words = self::words();
        $name = fn (): string => PeopleView::short(PeoplePages::file($this->projectId)->name);

        return Action::make('where')->label(fn (): string => $words->w('whereIs', ['name' => $name()]))->color('gray')
            ->modalHeading(fn (): string => $words->w('whereIs', ['name' => $name()]))->modalDescription($words->w('whereWhy'))->modalWidth('lg')
            ->fillForm(function (): array {
                $place = Where::of(PeoplePages::file($this->projectId));

                return ['place' => $place === null ? null : PeopleView::placeId($place)];
            })
            ->schema([Select::make('place')->label($words->w('place'))->placeholder($words->w('choose'))->searchable()->rule('required')->options(self::places(...))
                ->validationMessages(['required' => $words->w('placeMissing'), 'in' => $words->w('placeMissing')])])
            ->modalSubmitActionLabel($words->w('save'))->modalCancelActionLabel($words->w('cancel'))
            ->action(fn (array $data) => $this->say((string) $data['place']));
    }

    /** Yes to the place the page asked about, and to no other: the question may be older than what is known now. */
    public function sayYes(string $place): void
    {
        if (self::view()->where(PeoplePages::file($this->projectId))['place'] === $place) {
            $this->say($place);
        }
    }

    /** No, or the answer is taken away: nobody asks again. */
    public function takeAway(): void
    {
        $this->change(static fn (Client $file) => Where::say($file, null));
    }

    /** The number of rules beside their tab. */
    #[On('own-rules-changed')]
    public function rulesChanged(): void {}

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $file = PeoplePages::file($this->projectId);
        $view = self::view();

        return [
            'words' => self::words(), 'file' => $file, 'one' => $view->one($file), 'where' => $view->where($file),
            'at' => in_array($this->tab, self::TABS, true) ? $this->tab : self::TABS[0],
            'recording' => static fn (string $id, ?int $ms = null): string => CaptureSessionResource::getUrl('view', ['record' => $id]).($ms === null ? '' : '?t='.$ms),
            'project' => ClientResource::getUrl('view', ['record' => $file]),
        ];
    }

    private function say(string $place): void
    {
        [$country, $city] = [...explode('/', $place, 2), null];
        $found = Places::find($country, $city) ?? abort(404);
        $this->change(static fn (Client $file) => Where::say($file, $found));
    }

    private function change(\Closure $change): void
    {
        $file = PeoplePages::file($this->projectId);
        try {
            PeoplePages::mayChange();
            $change($file);
        } catch (ApiError $e) {
            Refusal::notice($e)->send();
        }
    }

    /** @return array<string, string> cities first, then whole countries, each by its name in the page's language */
    private static function places(): array
    {
        $view = self::view();
        $all = Places::all();
        $names = [];
        foreach ([...$all['cities'], ...array_map(static fn (array $country): array => ['country' => $country['id']], $all['countries'])] as $one) {
            $place = ['country' => $one['country'], ...(isset($one['id']) ? ['city' => $one['id']] : [])];
            $names[PeopleView::placeId($place)] = $view->place([...$place, ...Places::names($place)]);
        }

        return $names;
    }
}

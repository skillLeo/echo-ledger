<?php

declare(strict_types=1);

namespace App\Filament\Pages\Madad;

use App\Exceptions\ApiError;
use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\PeoplePages;
use App\Filament\Support\Refusal;
use App\Filament\Support\SharingActions;
use App\Http\Controllers\Api\Madad\FactAnswerController;
use App\Models\Client;
use App\Models\ClientFile;
use App\Services\Madad\Correction;
use App\Services\Madad\PagePicture;
use App\Services\Madad\Places;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Shown\PeopleView;
use App\Services\Madad\Shown\ValueWords;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Illuminate\Contracts\View\View;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One person or project on the website (design picture 23): what is known, each with its proof and the way to it, the calls,
 * the papers and the person's own rules. It reads what the apps read (PeopleView); the rules are a part of their own
 * (App\Livewire\Madad\OwnRules), so their words are in nothing that this page sends. What nobody has looked at says so at its
 * value, and is answered here: Right, Fix or Not important.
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

    /** "Open" beside a fact from a paper: the page it stands on, and the way to all files. */
    public function paperAction(): Action
    {
        $words = self::words();
        $title = fn (array $arguments): string => $words->dots($this->paper((string) $arguments['file'])->name, $words->w('page', ['n' => (int) $arguments['page']]));

        return Action::make('paper')->modalWidth('3xl')->stickyModalHeader()->stickyModalFooter()
            // A window's title takes its direction from its first letter: the name of a paper would turn an Arabic one around.
            ->modalHeading(static fn (array $arguments): HtmlString => new HtmlString('<bdi lang="'.$words->lang.'" dir="'.($words->rtl ? 'rtl' : 'ltr').'">'.e($title($arguments)).'</bdi>'))
            ->modalContent(static fn (array $arguments): View => view('filament.madad.paper-page', ['words' => $words, 'title' => $title($arguments), 'file' => (string) $arguments['file'], 'page' => (int) $arguments['page']]))
            ->modalSubmitAction(false)->modalCancelActionLabel($words->w('close'))
            ->extraModalFooterActions(fn (): array => [Action::make('allFiles')->label($words->w('allFiles'))->color('gray')->url($this->project().'?tab=files')]);
    }

    /**
     * The picture of a page is the answer to one look and stands in nothing that Livewire sends along.
     *
     * @return array{picture: string}|array{why: string}
     */
    #[Renderless]
    public function paperPage(string $file, int $page): array
    {
        $project = PeoplePages::file($this->projectId);
        try {
            return ['picture' => 'data:image/png;base64,'.base64_encode(app(PagePicture::class)->of((int) $project->workspace_id, (int) $project->user_id, (string) $project->id, $file, $page))];
        } catch (ApiError $e) {
            return ['why' => self::words()->w($e->apiCode() === 'rate_limited' ? 'why.rate_limited' : 'failedAbout')];
        }
    }

    /** "Right": what a program read is so, and the mark goes, here and in every app. */
    public function right(string $fact): void
    {
        $this->answer('after.savedRight', static fn (ProjectFacts $door): bool => $door->confirm($fact), $fact);
    }

    /** "Not important": it is in no list and no question any more. */
    public function notImportant(string $fact): void
    {
        $this->answer('after.leftOut', static fn (ProjectFacts $door): bool => $door->notImportant($fact), $fact);
    }

    /** "Fix": what the person types stands in its place, read as strictly as a call (Correction). */
    public function fixAction(): Action
    {
        $words = self::words();
        $fact = fn (array $arguments): ?array => $this->facts()->fact((string) ($arguments['fact'] ?? ''));

        return Action::make('fix')->modalWidth('md')->modalHeading($words->w('fix'))
            ->fillForm(static fn (array $arguments): array => ['text' => ValueWords::text($fact($arguments)['value'] ?? [], $words->lang)])
            ->schema(fn (array $arguments): array => [TextInput::make('text')->label($words->w('after.whatIsRight'))->maxLength(FactAnswerController::LETTERS)->autofocus()->autocomplete(false)
                ->rule('required')->validationMessages(['required' => $words->w('after.whatIsRight')])
                ->rule(fn (): Closure => function (string $field, mixed $value, Closure $fail) use ($arguments, $fact, $words): void {
                    $old = $fact($arguments);
                    try {
                        $old === null || Correction::read(trim((string) $value), $old, $this->zone());
                    } catch (ApiError $e) {
                        $fail($words->w(['fix_needs_day' => 'after.needsDay', 'fix_needs_included' => 'after.needsIncluded'][$e->apiCode()] ?? 'after.needsValue'));
                    }
                })])
            ->modalSubmitActionLabel($words->w('save'))->modalCancelActionLabel($words->w('cancel'))
            ->action(function (array $data, array $arguments): void {
                $id = (string) ($arguments['fact'] ?? '');
                $this->answer('after.savedFixed', function (ProjectFacts $door, array $old) use ($id, $data): bool {
                    $text = trim((string) $data['text']);
                    $read = Correction::read($text, $old, $this->zone());

                    return $door->fix($id, $text, $read['value'], $read['language'], $read['value'] === null ? null : $read['reader']) !== null;
                }, $id);
            });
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
            'project' => $this->project(),
        ];
    }

    /** The page of the project, with its files. */
    private function project(): string
    {
        return ClientResource::getUrl('view', ['record' => PeoplePages::file($this->projectId)]);
    }

    /** A paper of this file; every other one does not exist. */
    private function paper(string $id): ClientFile
    {
        $file = PeoplePages::file($this->projectId);

        return ClientFile::query()->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])->find($id) ?? throw new NotFoundHttpException;
    }

    /** Everything known in this file. */
    private function facts(): ProjectFacts
    {
        $file = PeoplePages::file($this->projectId);

        return ProjectFacts::of((string) $file->id, (int) $file->workspace_id, (int) $file->user_id);
    }

    /** The person's own time zone: a call has its day there. */
    private function zone(): string
    {
        return app(SettingsRepository::class)->timezoneFor(PeoplePages::person());
    }

    /**
     * What the person says about a fact of this file, as the apps say it (FactAnswerController). One of another file, one that is
     * gone and one that was corrected elsewhere meanwhile change nothing: the page is drawn anew and shows how it stands.
     *
     * @param  Closure(ProjectFacts, array<string, mixed>): bool  $answer
     */
    private function answer(string $says, Closure $answer, string $fact): void
    {
        $this->change(function () use ($says, $answer, $fact): void {
            $door = $this->facts();
            $old = $door->fact($fact);
            $notice = $old !== null && $answer($door, $old) ? Notification::make()->success()->title(self::words()->w($says)) : Notification::make()->warning()->title(self::words()->w('after.notSaved'));
            $notice->send();
        });
    }

    private function say(string $place): void
    {
        [$country, $city] = [...explode('/', $place, 2), null];
        $found = Places::find($country, $city) ?? abort(404);
        $this->change(static fn (Client $file) => Where::say($file, $found));
    }

    private function change(Closure $change): void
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

<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Exceptions\ApiError;
use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use App\Services\Projects\FilingRules;
use App\Services\Projects\ProjectLooks as Looks;
use App\Services\Projects\ProjectTree;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * New project in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 4; the desktop's NewProjectDialog.tsx): its
 * name, with its mark drawn as it is typed (its initials on the colour its name gives it, until one is picked), its
 * colour and icon, one line on what it is, and the calls to file into it from a contact (a filing rule). Create project always
 * looks ready: with no name, the field says so. Then the project's Overview opens, with its three first steps. The
 * Projects panel's + (App\Livewire\Shell\Sidebar) and All projects open the same dialog.
 */
final class NewProjectV2
{
    public static function action(string $name = 'newProject'): Action
    {
        return Action::make($name)->label(__('New project'))->icon(Heroicon::OutlinedPlus)
            ->modalHeading(__('New project'))
            ->modalDescription(__('A project keeps its calls, files, a brief and notes together, and Ask answers from all of them.'))
            ->modalWidth('lg')
            ->modalSubmitActionLabel(__('Create project'))
            ->visible(fn (): bool => ConsoleV2::projectsV2() && ! ConsoleAccess::readOnly() && ClientResource::canCreate())
            ->extraModalWindowAttributes(['data-new-project-dialog' => true])
            ->schema([
                // Required as a rule, not as the input's own attribute: with no name the field says so below it, in the
                // console's language, rather than the browser stopping Create project with a bubble in its own.
                TextInput::make('name')->label(__('Name'))->rule('required')->markAsRequired()->maxLength(120)->autofocus()->live(debounce: 300)
                    ->validationMessages(['required' => __('Give the project a name.')])
                    // As it is typed, the message under it goes (the desktop's dialog does the same).
                    ->afterStateUpdated(fn (TextInput $component, $livewire) => $livewire->resetValidation($component->getStatePath()))
                    ->extraInputAttributes(['dir' => 'auto', 'data-new-project-name' => true])
                    // Unique among the person's projects at the top, capitals ignored, as the API checks.
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        $clash = is_string($value) ? app(ProjectTree::class)->nameClash((int) CurrentWorkspace::id(), null, $value) : null;
                        if ($clash !== null) {
                            $fail(__($clash));
                        }
                    }),
                // Its mark as it is typed, on the colour its name gives it until one is picked, and its icon, starting on
                // No icon (the desktop's dialog, PROJECTS_REDESIGN 4 "Icon + colour").
                ProjectLookField::make('color_token')->label(__('Colour'))->iconField('icon')
                    ->projectName(fn (Get $get): string => trim((string) $get('name')) !== '' ? trim((string) $get('name')) : __('New project')),
                ProjectLookField::icon(),
                // One line, cleaned as the API keeps it (ProjectLooks::description), so at most 140 once cleaned.
                TextInput::make('description')->label(__('What is this project?'))->helperText(__('One line, if you like.'))
                    ->maxLength(Looks::DESCRIPTION_MAX)->extraInputAttributes(['dir' => 'auto', 'data-new-project-description' => true])
                    ->dehydrateStateUsing(fn (mixed $state): ?string => Looks::description($state)),
                TextInput::make('from')->label(__('Auto-file calls from'))->maxLength(120)->placeholder('+92 300 1234567')
                    ->helperText(__("A contact's number or email: their calls go into this project by themselves."))
                    ->extraInputAttributes(['dir' => 'ltr', 'data-new-project-from' => true])
                    // A number or an email, as a filing rule takes it (FilingRules::normalise).
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_string($value) || trim($value) === '') {
                            return;
                        }
                        try {
                            FilingRules::normalise('contact', $value);
                        } catch (ApiError $e) {
                            $fail(__($e->getMessage()));
                        }
                    }),
            ])
            ->action(function (array $data, Action $action): void {
                $workspace = (int) CurrentWorkspace::id();
                $name = trim((string) $data['name']);
                try {
                    // With the other changes of the workspace's projects waiting, checked again where it lands (as POST /api/clients).
                    $project = app(ProjectTree::class)->place($workspace, function () use ($workspace, $name, $data): Client {
                        app(ProjectTree::class)->assertNameFree($workspace, null, $name);

                        return Client::query()->create(['workspace_id' => $workspace, 'user_id' => auth()->id(), 'name' => $name,
                            'color_token' => in_array($data['color_token'] ?? null, Looks::COLOR_TOKENS, true) ? $data['color_token'] : null,
                            'icon' => in_array($data['icon'] ?? null, Looks::ICONS, true) ? $data['icon'] : null,
                            'description' => Looks::description($data['description'] ?? null)]);
                    });
                    $from = trim((string) ($data['from'] ?? ''));
                    if ($from !== '') {
                        app(FilingRules::class)->add($project, 'contact', $from);
                    }
                } catch (ApiError $e) {
                    Notice::make()->title(__($e->getMessage()))->url(NoticeTargets::forError($e))->danger()->send();
                    $action->halt();

                    return;
                }
                $action->redirect(ClientResource::getUrl('view', ['record' => $project]));
            });
    }
}

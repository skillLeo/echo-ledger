<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\Projects\ProjectLooks as Looks;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Illuminate\Support\Str;

/**
 * A project's colour in a Filament form (projects_v2): its mark and the six swatches of x-el.v2.project-look, as the
 * apps' New project and Settings show them. Its state is a token from ProjectLooks::COLOR_TOKENS, or null while none
 * is picked (the one the name gives). projectName() is the name the mark and the swatches draw the initials of.
 * iconField() names the form's field that keeps the project's icon (ProjectLookField::icon()): the look then offers
 * the 30 icons too, as the desktop's New project and Settings do, and the mark draws the one picked.
 */
final class ProjectLookField extends Field
{
    protected string $view = 'filament.forms.project-look-field';

    protected string|Closure $projectName = '';

    protected ?string $iconField = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hiddenLabel()->nullable()->in(ProjectLooks::COLOR_TOKENS);
    }

    /** The field that keeps a project's icon beside its look: one of the 30 (2.0.0-cd), or null for its initials. */
    public static function icon(string $name = 'icon'): Hidden
    {
        return Hidden::make($name)->nullable()->in(Looks::ICONS)
            ->dehydrateStateUsing(fn (mixed $state): ?string => is_string($state) && in_array($state, Looks::ICONS, true) ? $state : null);
    }

    public function projectName(string|Closure $name): static
    {
        $this->projectName = $name;

        return $this;
    }

    public function getProjectName(): string
    {
        return (string) $this->evaluate($this->projectName);
    }

    public function iconField(?string $name): static
    {
        $this->iconField = $name;

        return $this;
    }

    /** The Livewire path of the icon's field, a sibling of this one, or null without one. */
    public function getIconStatePath(): ?string
    {
        if ($this->iconField === null) {
            return null;
        }
        $path = $this->getStatePath();

        return (str_contains($path, '.') ? Str::beforeLast($path, '.').'.' : '').$this->iconField;
    }

    public function getIconState(): ?string
    {
        $path = $this->getIconStatePath();
        $state = $path === null ? null : data_get($this->getLivewire(), $path);

        return is_string($state) && $state !== '' ? $state : null;
    }
}

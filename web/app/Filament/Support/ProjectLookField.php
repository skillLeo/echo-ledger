<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Closure;
use Filament\Forms\Components\Field;

/**
 * A project's colour in a Filament form (projects_v2): its mark and the six swatches of x-el.v2.project-look, as the
 * apps' New project and Settings show them. Its state is a token from ProjectLooks::COLOR_TOKENS, or null while none
 * is picked (the one the name gives). projectName() is the name the mark and the swatches draw the initials of.
 */
final class ProjectLookField extends Field
{
    protected string $view = 'filament.forms.project-look-field';

    protected string|Closure $projectName = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->hiddenLabel()->nullable()->in(ProjectLooks::COLOR_TOKENS);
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
}

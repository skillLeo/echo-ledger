{{--
    All projects with no project yet (PROJECTS_REDESIGN.md 0, owner 24 Dec; the apps' empty Projects page): what a
    project is, in three short points, under "No projects yet"; the one way to start is the empty state's button,
    Create your first project. Nothing opens by itself. Spans in a list's roles: Filament puts the text in a <p>.
--}}
<span class="v2-first-project" role="list">
    @foreach (["Keep a client's calls, voice notes and files in one place.", 'Calls can go in by themselves, with a filing rule.', 'Ask questions about everything in it.'] as $point)
        <span class="v2-first-project-point" role="listitem"><x-el.v2.icon name="check" /><span>{{ __($point) }}</span></span>
    @endforeach
</span>

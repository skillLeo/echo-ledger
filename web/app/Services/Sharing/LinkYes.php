<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\FilingRule;
use App\Models\RequestLink;
use App\Models\ShareLink;
use App\Services\Projects\ProjectTree;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a project's share link may open (docs/API.md "What comes into a project by itself"). A recording that a person put
 * into the project or a folder below: always. One that came by itself (`link_waits`: the project an app files everything in,
 * a caller, a rule, a request link): only when it lies directly in the link's own project and that project's maker said yes.
 * Nobody meant that one recording for the people with the link.
 *
 * One yes, one project, its own links: nothing goes to folders, up, or along with a move. Only who made the project can say
 * it: who calls this looks for that.
 */
final readonly class LinkYes
{
    public function __construct(private ProjectTree $projects) {}

    /**
     * The one place that decides it: the recordings of [$project] and its folders that a link of it may open now.
     *
     * @return Builder<CaptureSession>
     */
    public function opened(Client $project): Builder
    {
        return self::in($project, $this->projects->withDescendants($project))->where(fn (Builder $q) => $q->where('link_waits', false)
            ->when($project->link_yes_at !== null, fn (Builder $q) => $q->orWhere('client_id', $project->id)));
    }

    /** How many recordings the yes would show that its links don't show now. */
    public function waiting(Client $project): int
    {
        return $project->link_yes_at !== null ? 0 : self::in($project, [$project->id])->where('link_waits', true)->count();
    }

    /** How many came by themselves into its folders: no link of [$project] shows them. */
    public function inFolders(Client $project): int
    {
        return self::in($project, $this->projects->descendantIds($project))->where('link_waits', true)->count();
    }

    /** Whether there is something to ask about [$project]: one waits, or a caller, a rule or a request link may bring one. */
    public function asks(Client $project): bool
    {
        return $this->waiting($project) > 0
            || ClientContact::query()->where('client_id', $project->id)->exists()
            || FilingRule::query()->where('client_id', $project->id)->exists()
            || self::open(RequestLink::acrossPeople(), $project);
    }

    /** Whether a share link of [$project] itself is open. One of a project above shows nothing that waits here. */
    public function hasLink(Client $project): bool
    {
        return self::open(ShareLink::query(), $project);
    }

    /** The maker of [$project] says yes, or takes it back. One row, without a lock that a recording being saved could wait for. */
    public function say(Client $project, bool $yes): void
    {
        $project->refresh();
        if ($yes === ($project->link_yes_at === null)) {
            $project->forceFill(['link_yes_at' => $yes ? now() : null])->save();
        }
    }

    /** @param  Builder<RequestLink>|Builder<ShareLink>  $links */
    private static function open(Builder $links, Client $project): bool
    {
        return $links->where('client_id', $project->id)->whereNull('revoked_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /**
     * @param  list<string>  $projects
     * @return Builder<CaptureSession>
     */
    private static function in(Client $project, array $projects): Builder
    {
        // Since v1.5 the project's maker's recordings: nobody else's is filed in it.
        return CaptureSession::acrossPeople()->where('user_id', $project->user_id)->whereIn('client_id', $projects);
    }
}

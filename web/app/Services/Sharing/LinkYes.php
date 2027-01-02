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
 * into the project: always. One that came by itself (`link_waits`: the project an app files everything in, a caller, a rule,
 * a request link) only once the project's maker said yes. Nobody meant that one recording for the people with the link.
 *
 * The yes belongs to the project whose link is opened, and to that one alone: it counts for all its link opens, the folders
 * below too, what came before and what comes after. A folder's own yes is for the folder's own links. So sharing a project
 * gives and takes nobody else's yes, and a project with a yes that moves under another one is not opened by it.
 * Only who made the project can say it: who calls this looks for that.
 */
final readonly class LinkYes
{
    public function __construct(private ProjectTree $projects) {}

    /**
     * The one place that decides it: the recordings of [$project] and its folders that a link may open now.
     *
     * @return Builder<CaptureSession>
     */
    public function opened(Client $project): Builder
    {
        return $this->in($project)->when($project->link_yes_at === null, fn (Builder $q) => $q->where('link_waits', false));
    }

    /** How many recordings its link would open with the yes that it doesn't open now, those of its folders too. */
    public function waiting(Client $project): int
    {
        return $project->link_yes_at !== null ? 0 : $this->in($project)->where('link_waits', true)->count();
    }

    /** Whether there is something to ask about [$project]: one waits, or a caller, a rule or a request link may bring one. */
    public function asks(Client $project): bool
    {
        $folders = $this->projects->withDescendants($project);

        return $this->waiting($project) > 0
            || ClientContact::query()->whereIn('client_id', $folders)->exists()
            || FilingRule::query()->whereIn('client_id', $folders)->exists()
            || RequestLink::acrossPeople()->whereIn('client_id', $folders)->whereNull('revoked_at')
                ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /** Whether a link of [$project] itself is open: the yes is about these. One of a project above asks that one. */
    public function hasLink(Client $project): bool
    {
        return self::openLinks()->where('client_id', $project->id)->exists();
    }

    /**
     * The names of the projects whose open links would open [$project] once it is in [$into], the nearest first. Not those
     * that open it where it is now.
     *
     * @return list<string>
     */
    public function opensIn(Client $project, ?string $into): array
    {
        $parents = $this->projects->parents($project->workspace_id, $project->user_id);
        $above = function (?string $id) use ($parents): array {
            for ($ids = []; $id !== null && ! in_array($id, $ids, true); $id = $parents[$id] ?? null) {
                $ids[] = $id;
            }

            return $ids;
        };
        $new = array_values(array_diff($above($into), $above($project->parent_id)));
        $names = Client::acrossPeople()->where('user_id', $project->user_id)->whereKey($new)->whereIn('id', self::openLinks()->whereNotNull('client_id')->select('client_id'))->pluck('name', 'id');

        return array_values(array_filter(array_map(fn (string $id): ?string => $names[$id] ?? null, $new)));
    }

    /** The maker of [$project] says yes, or takes it back. */
    public function say(Client $project, bool $yes): void
    {
        $project->refresh();
        if ($yes === ($project->link_yes_at === null)) {
            $project->forceFill(['link_yes_at' => $yes ? now() : null])->save();
        }
    }

    /** @return Builder<CaptureSession> */
    private function in(Client $project): Builder
    {
        // Since v1.5 the project's maker's recordings: nobody else's is filed in it.
        return CaptureSession::acrossPeople()->where('user_id', $project->user_id)->whereIn('client_id', $this->projects->withDescendants($project));
    }

    /** @return Builder<ShareLink> */
    private static function openLinks(): Builder
    {
        return ShareLink::query()->whereNull('revoked_at')->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}

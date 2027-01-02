<?php

declare(strict_types=1);

namespace App\Services\Sharing;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\FilingRule;
use App\Models\RequestLink;
use App\Services\Projects\ProjectTree;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a project's share link may open (docs/API.md "What comes into a project by itself"). A recording that a person put
 * into the project: always. One that came by itself (`link_waits`: the project an app files everything in, a caller, a rule,
 * a request link) only once the project's maker said yes. Nobody meant that one recording for the people with the link.
 *
 * Two projects say it: the one whose link is opened, and the one the recording is in. One in between closes nothing. A yes
 * also goes to the folders the project has at that moment, so a folder that comes later, new or moved in, opens nothing until
 * it is asked; and a project that gets another parent begins without one, its folders too: it was said for other people.
 * Only who made the project can say it: who calls this looks for that.
 */
final readonly class LinkYes
{
    /** After a yes: what a folder that came later holds. */
    public const IN_FOLDERS = ":count recording in the folders of this project came in by itself. The project's own share links don't show it.|:count recordings in the folders of this project came in by themselves. The project's own share links don't show them.";

    public function __construct(private ProjectTree $projects) {}

    /**
     * The one place that decides it: the recordings of [$project] and its folders that a link may open now.
     *
     * @return Builder<CaptureSession>
     */
    public function opened(Client $project): Builder
    {
        return $this->in($project)->where(fn (Builder $q) => $q->where('link_waits', false)
            ->when($project->link_yes_at !== null, fn (Builder $q) => $q->orWhereIn('client_id', self::withYes())));
    }

    /** How many recordings its own link doesn't show now: what a yes said now opens, in it and in its folders. */
    public function waiting(Client $project): int
    {
        return $this->in($project)->where('link_waits', true)->when($project->link_yes_at !== null, fn (Builder $q) => $q->whereNotIn('client_id', self::withYes()))->count();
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

    /** The maker of [$project] says yes, for it and the folders it has now; or takes back its own. */
    public function say(Client $project, bool $yes): void
    {
        // With the other changes of the workspace's projects waiting, so a folder that moves is in it or not.
        DB::transaction(function () use ($project, $yes): void {
            ProjectTree::lock($project->workspace_id);
            $this->write($yes ? $this->projects->withDescendants($project) : [$project->id], $yes);
        });
        $project->refresh();
    }

    /** The folders below [$project] when it gets another parent; its own yes ends as it is saved (Client). */
    public function movedWith(Client $project): void
    {
        $this->write($this->projects->descendantIds($project), false);
    }

    /** @param  list<string>  $projects */
    private function write(array $projects, bool $yes): void
    {
        // One by one: a yes that ends is noted for a restore (DeletedKinds).
        foreach (Client::acrossPeople()->whereKey($projects)->orderBy('id')->lockForUpdate()->get() as $each) {
            if ($yes === ($each->link_yes_at === null)) {
                $each->forceFill(['link_yes_at' => $yes ? now() : null])->save();
            }
        }
    }

    /** @return Builder<CaptureSession> */
    private function in(Client $project): Builder
    {
        // Since v1.5 the project's maker's recordings: nobody else's is filed in it.
        return CaptureSession::acrossPeople()->where('user_id', $project->user_id)->whereIn('client_id', $this->projects->withDescendants($project));
    }

    /** @return Builder<Client> */
    private static function withYes(): Builder
    {
        return Client::acrossPeople()->whereNotNull('link_yes_at')->select('id');
    }
}

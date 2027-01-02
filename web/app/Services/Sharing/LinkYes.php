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
 * The yes stands on the project the recordings are in, and counts for what came before it and what comes after. A folder
 * has its own. Only who made the project can say it: who calls this looks for that.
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
        return $this->in($project)->where(fn (Builder $q) => $q->where('link_waits', false)->orWhereIn('client_id', self::withYes()));
    }

    /** How many recordings of [$project] and its folders wait for the yes. */
    public function waiting(Client $project): int
    {
        return $this->in($project)->where('link_waits', true)->whereNotIn('client_id', self::withYes())->count();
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

    /** The maker of [$project] says yes, or takes it back: for it and the folders it has now. */
    public function say(Client $project, bool $yes): void
    {
        // With the other changes of the workspace's projects waiting, so a folder that moves is in it or not.
        DB::transaction(function () use ($project, $yes): void {
            ProjectTree::lock($project->workspace_id);
            // One by one: a yes that is taken back is noted for a restore (DeletedKinds).
            foreach (Client::acrossPeople()->whereKey($this->projects->withDescendants($project))->orderBy('id')->lockForUpdate()->get() as $each) {
                if ($yes === ($each->link_yes_at === null)) {
                    $each->forceFill(['link_yes_at' => $yes ? now() : null])->save();
                }
            }
        });
        $project->refresh();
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

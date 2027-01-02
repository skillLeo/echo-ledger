<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Device;
use App\Services\Accounts\Avatars;
use App\Services\Sharing\LinkYes;
use App\Services\Sharing\ProjectMembers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/clients/{id}/members (since 2.0.0-bp): who can open one of the person's projects besides them, as the
 * console's Members tab counts it (ProjectMembers): the people, each with every way they have (`sent` or `link`, of this
 * project or of a project it sits in), and the open share links that open it, the folders' included. The apps word it.
 */
final class ProjectMembersController extends Controller
{
    public function __construct(private readonly ProjectMembers $members, private readonly LinkYes $yes) {}

    public function __invoke(Request $request, string $id): JsonResponse
    {
        /** @var Device $device */
        $device = $request->user();
        $project = Client::query()->where('workspace_id', $device->workspace_id)->where('user_id', $device->user_id)->find($id);
        if (! $project instanceof Client) {
            throw new ApiError(404, 'client_not_found', 'Project not found.');
        }
        $members = $this->members->of($project, $device->user);

        return response()->json([
            'people' => array_map(fn (array $p): array => ['name' => $p['name'], 'email' => $p['email'], ...Avatars::of($p['user']), 'ways' => $p['ways']],
                $members['people']),
            // Since 2.0.0-dt: the maker's yes, how many recordings wait for it in the project and its folders, and whether
            // there is something to ask about when a link is made (LinkYes).
            'link_yes' => $project->link_yes_at !== null,
            'link_waits' => $this->yes->waiting($project),
            'link_asks' => $this->yes->asks($project),
            'links' => array_map(fn (array $l): array => [...$l['link']->toApi(), 'project' => $l['project']], $members['links']),
        ]);
    }
}

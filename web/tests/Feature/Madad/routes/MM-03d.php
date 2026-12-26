<?php

declare(strict_types=1);

use App\Models\ClientFactSource;
use App\Models\ClientFile;
use App\Models\Device;
use App\Services\CredentialVault;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\PaperReader;
use App\Services\Workspaces\CurrentWorkspace;

require_once dirname(__DIR__).'/Support/page_pdf.php';
require_once dirname(__DIR__).'/Support/paper_world.php';
require_once dirname(__DIR__).'/Support/project_papers.php';

/** A paper of eleven pages that waits for a yes to its price. Made as that person: somebody else can be signed in by then. */
$long = fn (Device $of): ClientFile => CurrentWorkspace::runAs((int) $of->workspace_id, function () use ($of): ClientFile {
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app()->instance(FactModel::class, new PaperModel);
    $paper = projectPaper($of, 'OWNERS-SENTENCE', 'text/plain');
    ProjectFacts::of($paper->client_id, (int) $of->workspace_id, (int) $of->user_id)->waits([...PaperReader::source($paper), 'pages' => 0]);
    ClientFactSource::query()->withoutGlobalScopes()->where('client_file_id', $paper->id)->update(['reason' => 'long', 'pages' => 11]);

    return $paper;
}, (int) $of->user_id);
$papers = fn (ClientFile $of, string $what = ''): string => "/api/madad/projects/{$of->client_id}/old-papers{$what}";
$yes = fn (ClientFile $project, ClientFile ...$to): array => ['uri' => $papers($project, '/read'), 'body' => ['paper_ids' => array_column($to, 'id'), 'usd' => 0.33 * count($to)]];

return [
    'api.madad.projects.old-papers.index' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_people', 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => $papers($long($owner))]],
    'api.madad.projects.old-papers.read' => ['method' => 'POST', 'right' => 'sessions:write', 'flag' => 'md_people', 'answer' => 202,
        'make' => function (Device $owner) use ($long, $yes): array {
            $own = $long($owner);

            return $yes($own, $own);
        },
        // The paper of another project of theirs, the stranger's, one of each together, and the stranger's project with their own.
        'mixes' => function (Device $owner, Device $stranger) use ($long, $yes): array {
            [$own, $other, $theirs] = [$long($owner), $long($owner), $long($stranger)];

            return [$yes($own, $other), $yes($own, $theirs), $yes($own, $own, $theirs), $yes($theirs, $own)];
        }],
    'api.madad.projects.files.page' => ['method' => 'GET', 'right' => 'library:read', 'flag' => 'md_people', 'answer' => 200,
        'make' => function (Device $owner): array {
            pretendPoppler(['pdftotext' => 'echo "pdftotext version 26.12.0" >&2', 'pdftoppm' => "printf '\\211PNG a page'"]);

            return ['uri' => pageAddress(projectPaper($owner))];
        },
        // Their own project with the stranger's file, and the other way round.
        'mixes' => function (Device $owner, Device $stranger): array {
            [$own, $other] = [projectPaper($owner), projectPaper($stranger)];

            return [
                ['uri' => "/api/madad/projects/{$own->client_id}/files/{$other->id}/pages/1"],
                ['uri' => "/api/madad/projects/{$other->client_id}/files/{$own->id}/pages/1"],
            ];
        }],
];

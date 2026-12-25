<?php

declare(strict_types=1);

use App\Models\Device;

require_once dirname(__DIR__).'/Support/page_pdf.php';
require_once dirname(__DIR__).'/Support/project_papers.php';

return [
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

<?php

declare(strict_types=1);

use App\Models\Device;

return [
    // The open engines and the room at their companies: they name nobody and are sent nothing.
    'api.internal.madad.engines' => ['method' => 'GET', 'nobodys' => true, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => '/api/internal/madad/engines']],
];

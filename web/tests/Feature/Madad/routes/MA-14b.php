<?php

declare(strict_types=1);

use App\Models\Device;

return [
    // The companies' keys: they name nobody and are sent nothing.
    'api.internal.madad.engine-keys' => ['method' => 'GET', 'nobodys' => true, 'answer' => 200,
        'make' => fn (Device $owner): array => ['uri' => '/api/internal/madad/engine-keys']],
];

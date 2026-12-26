<?php

use App\Providers\AppServiceProvider;
use App\Providers\ConnectorServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\Filament\AppPanelProvider;
use App\Providers\MadadServiceProvider;
use App\Providers\PageDraftProvider;

return [
    AppServiceProvider::class,
    ConnectorServiceProvider::class,
    MadadServiceProvider::class,
    PageDraftProvider::class,
    AppPanelProvider::class,
    AdminPanelProvider::class,
];

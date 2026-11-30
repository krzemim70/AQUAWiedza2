<?php

namespace App\Filament\Resources\ActivityLogs\Pages;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use Filament\Resources\Pages\ViewRecord;

/** Podgląd pojedynczego wpisu audytu (układ 2/3 + 1/3, bez akcji mutujących). */
class ViewActivityLog extends ViewRecord
{
    protected static string $resource = ActivityLogResource::class;
}

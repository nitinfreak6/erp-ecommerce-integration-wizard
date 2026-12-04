<?php

namespace App\Filament\Resources\SyncSessions\Pages;

use App\Filament\Resources\SyncSessions\SyncSessionResource;
use Filament\Resources\Pages\ListRecords;

class ListSyncSessions extends ListRecords
{
    protected static string $resource = SyncSessionResource::class;
}

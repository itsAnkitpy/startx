<?php

namespace App\Filament\Resources\IntegrationConnections\Pages;

use App\Filament\Resources\IntegrationConnections\IntegrationConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageIntegrationConnections extends ManageRecords
{
    protected static string $resource = IntegrationConnectionResource::class;

    protected static ?string $title = 'Connections';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add a connection'),
        ];
    }
}

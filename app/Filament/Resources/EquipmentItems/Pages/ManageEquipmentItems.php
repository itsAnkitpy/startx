<?php

namespace App\Filament\Resources\EquipmentItems\Pages;

use App\Filament\Resources\EquipmentItems\EquipmentItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageEquipmentItems extends ManageRecords
{
    protected static string $resource = EquipmentItemResource::class;

    protected static ?string $title = 'Equipment';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add an item'),
        ];
    }
}

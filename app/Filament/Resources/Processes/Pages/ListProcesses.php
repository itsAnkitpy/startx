<?php

namespace App\Filament\Resources\Processes\Pages;

use App\Filament\Resources\Processes\ProcessResource;
use Filament\Resources\Pages\ListRecords;

class ListProcesses extends ListRecords
{
    protected static string $resource = ProcessResource::class;

    public function getSubheading(): ?string
    {
        return 'The steps your exits, onboardings and hiring requests go through. One that is switched off cannot be started until you make it live.';
    }
}

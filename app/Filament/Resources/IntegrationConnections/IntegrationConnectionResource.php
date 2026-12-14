<?php

namespace App\Filament\Resources\IntegrationConnections;

use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Filament\Resources\IntegrationConnections\Schemas\IntegrationConnectionForm;
use App\Filament\Resources\IntegrationConnections\Tables\IntegrationConnectionsTable;
use App\Models\IntegrationConnection;
use App\Policies\IntegrationConnectionPolicy;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * The company's connections to its other tools (module 11): a Slack or Teams channel, any tool
 * that takes plain JSON, or a helpdesk (step 2), each reached at the web address the company
 * pasted.
 *
 * One page with modals, as the designations are: a connection is four fields, and a helpdesk's
 * sign-in and ticket layout besides. Whether
 * somebody may open it is {@see IntegrationConnectionPolicy}.
 */
class IntegrationConnectionResource extends Resource
{
    protected static ?string $model = IntegrationConnection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static string|UnitEnum|null $navigationGroup = 'Company setup';

    protected static ?string $navigationLabel = 'Connections';

    protected static ?string $modelLabel = 'connection';

    /** After the settings at 90: set up once, rarely visited. */
    protected static ?int $navigationSort = 95;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return IntegrationConnectionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return IntegrationConnectionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageIntegrationConnections::route('/'),
        ];
    }
}

<?php

namespace App\Filament\Resources\EquipmentItems;

use App\Filament\Resources\EquipmentItems\Pages\ManageEquipmentItems;
use App\Filament\Resources\EquipmentItems\Schemas\EquipmentItemForm;
use App\Filament\Resources\EquipmentItems\Tables\EquipmentItemsTable;
use App\Models\EquipmentItem;
use App\Models\User;
use App\Policies\EquipmentItemPolicy;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The equipment a team keeps (module 10 step 6): each item's type and tag, the role that keeps
 * it, and where it is now. One page with modals, as the designations screen is. Items are
 * assigned and marked returned here too, for a keeper who cannot open people's pages.
 *
 * Narrowed to the items kept by the roles the person holds (P17), so IT sees IT's laptops and
 * Admin its ID cards. Whether somebody may open it at all is {@see EquipmentItemPolicy}.
 */
class EquipmentItemResource extends Resource
{
    protected static ?string $model = EquipmentItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static string|UnitEnum|null $navigationGroup = 'Your work';

    protected static ?string $navigationLabel = 'Equipment';

    /** After the cases at 1. */
    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'tag';

    public static function form(Schema $schema): Schema
    {
        return EquipmentItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EquipmentItemsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        /** @var User|null $person */
        $person = auth()->user();

        return parent::getEloquentQuery()
            ->whereIn('role_id', $person === null ? [] : EquipmentItem::rolesKeptBy($person)->all());
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageEquipmentItems::route('/'),
        ];
    }
}

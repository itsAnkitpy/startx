<?php

namespace App\Filament\Resources\EquipmentItems\Schemas;

use App\Filament\Forms\UniqueNameInThisCompany;
use App\Models\EquipmentItem;
use App\Models\Role;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class EquipmentItemForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Only the roles the person holds, which the list's own validation holds the
                // answer to as well.
                Select::make('role_id')
                    ->label('Kept by')
                    ->options(fn (): array => Role::query()
                        ->whereKey(self::person() === null ? [] : EquipmentItem::rolesKeptBy(self::person())->all())
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    // Filled in when they hold only one, as most will.
                    ->default(function (): ?int {
                        $roles = self::person() === null ? collect() : EquipmentItem::rolesKeptBy(self::person());

                        return $roles->count() === 1 ? $roles->first() : null;
                    })
                    // Fixed while it is set aside or with somebody: the get-ready step of the
                    // role it moved from could no longer untick it. Disabled is never saved.
                    ->disabled(fn (?EquipmentItem $record): bool => $record !== null
                        && EquipmentItem::query()->whereKey($record->getKey())->free()->doesntExist())
                    ->helperText(fn (Select $component): string => $component->isDisabled()
                        ? 'It is set aside or with somebody, so it stays with this role until it is free.'
                        : 'The get-ready step this role holds offers this item to tick.')
                    ->required(),

                TextInput::make('asset_type')
                    ->label('Type')
                    ->helperText('What it is — "Laptop", "Phone", "ID card".')
                    ->required()
                    ->maxLength(255)
                    ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state)),

                // One tag per company whichever way it is capitalised, which the database
                // holds too (P20).
                TextInput::make('tag')
                    ->label('Tag')
                    ->helperText('The asset tag or serial number on the sticker.')
                    ->required()
                    ->maxLength(255)
                    ->dehydrateStateUsing(fn (?string $state): string => trim((string) $state))
                    ->rule(fn (?EquipmentItem $record): UniqueNameInThisCompany => new UniqueNameInThisCompany(
                        EquipmentItem::class,
                        $record,
                        'Another item already has this tag.',
                        'tag',
                    )),
            ]);
    }

    private static function person(): ?User
    {
        $person = auth()->user();

        return $person instanceof User ? $person : null;
    }
}

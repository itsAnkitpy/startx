<?php

namespace App\Filament\Resources\IntegrationConnections\Tables;

use App\Models\IntegrationConnection;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class IntegrationConnectionsTable
{
    /**
     * Where each one goes shows only the tool's own server, never the address, which is the
     * secret. No delete: see the policy.
     */
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('key')->label('Short name')->color('gray'),
                TextColumn::make('adapter')
                    ->label('What it is')
                    ->formatStateUsing(fn (string $state): string => IntegrationConnection::Kinds[$state] ?? $state),
                TextColumn::make('goes_to')
                    ->label('Goes to')
                    ->state(fn (IntegrationConnection $record): string => $record->goesTo()),
            ])
            ->defaultSort('name')
            ->emptyStateHeading('No connections yet')
            ->emptyStateDescription('Add the Slack or Teams channel, or the other tool, your steps post to. Paste the web address the tool gave you.')
            ->recordActions([
                EditAction::make(),
            ]);
    }
}

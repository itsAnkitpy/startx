<?php

namespace App\Filament\Resources\IntegrationConnections\Tables;

use App\Models\IntegrationConnection;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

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
            ->emptyStateDescription('Add the Slack or Teams channel, the helpdesk, or the other tool your steps send to. Paste the web address the tool gave you.')
            ->recordActions([
                // A helpdesk's user, password, key or token is never sent to the browser, and
                // stays as saved when its box is left empty, while the form lets it: see
                // IntegrationConnectionForm::keepsItsSignIn().
                EditAction::make()
                    ->mutateRecordDataUsing(function (array $data, IntegrationConnection $record): array {
                        $data['credentials'] = Arr::only((array) $record->credentials, ['by', 'header']);

                        return $data;
                    })
                    ->mutateDataUsing(function (array $data, IntegrationConnection $record): array {
                        $saved = (array) $record->credentials;

                        if (isset($data['credentials']) && ($data['credentials']['by'] ?? null) === ($saved['by'] ?? null)) {
                            $data['credentials'] += Arr::only($saved, ['user', 'secret']);
                        }

                        return $data;
                    }),
            ]);
    }
}

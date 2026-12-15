<?php

namespace App\Filament\Resources\IntegrationConnections\Tables;

use App\Models\IntegrationConnection;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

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
                // The key a helpdesk calls us with to say a ticket is closed (module 11 step 3),
                // shown once here as a step's link is shown once on the case, and kept only hashed.
                Action::make('makeAKey')
                    ->label(fn (IntegrationConnection $record): string => $record->inbound_key_hash === null ? 'Make a key' : 'Make a new key')
                    ->icon('heroicon-o-key')
                    ->visible(fn (IntegrationConnection $record): bool => $record->adapter === 'helpdesk')
                    ->authorize('update')
                    ->requiresConfirmation()
                    ->modalHeading(fn (IntegrationConnection $record): string => "A key for {$record->name} to tell StartX a ticket is closed")
                    ->modalDescription(fn (IntegrationConnection $record): string => ($record->inbound_key_hash === null ? '' : 'The key it has now stops working. ')
                        .'The key is shown once, so have the helpdesk\'s settings open.')
                    ->modalSubmitActionLabel('Make the key')
                    ->action(function (IntegrationConnection $record): void {
                        $key = $record->makeAKey();
                        $address = Tenant::query()->findOrFail(TenantContext::id())->addressFor('/api/tickets/');

                        Notification::make()
                            ->success()
                            ->persistent()
                            ->title("{$record->name}'s key")
                            ->body(Str::markdown(
                                "`{$key}`\n\nCopy it now: it is not shown again.\n\n"
                                ."When a ticket closes, have {$record->name} send a POST to `{$address}<ticket number>/closed`, "
                                .'with the number it gave when the ticket was raised. In Freshservice that is `{{ticket.id_numeric}}`.'
                                ."\n\nSign in with the key as the user and any password, as Freshservice does, or send it as `Authorization: Bearer <key>`."
                            ))
                            ->send();
                    }),
            ]);
    }
}

<?php

namespace App\Filament\Resources\IntegrationConnections\Schemas;

use App\Filament\Forms\UniqueNameInThisCompany;
use App\Models\IntegrationConnection;
use Closure;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use InvalidArgumentException;

class IntegrationConnectionForm
{
    /**
     * **The address is never sent back to the browser.** It is the secret, so editing a
     * connection shows an empty box: left empty, the saved address stays; filled, it replaces
     * it, and is checked the same way as a new one.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->helperText('What your people call it, such as "HR channel".')
                    ->required()
                    ->maxLength(255),

                // Fixed once saved, because the company's process names it.
                TextInput::make('key')
                    ->label('Short name')
                    ->helperText('The name your process uses for it, in small letters and dashes, such as hr-channel. It cannot be changed once saved, because your steps name it.')
                    ->required()
                    ->maxLength(255)
                    ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/')
                    ->validationMessages(['regex' => 'Use small letters, numbers and single dashes only, such as hr-channel.'])
                    ->disabledOn('edit')
                    ->rule(fn (?IntegrationConnection $record): UniqueNameInThisCompany => new UniqueNameInThisCompany(
                        IntegrationConnection::class,
                        $record,
                        'You already have a connection with this short name.',
                        'key',
                    )),

                Radio::make('adapter')
                    ->label('What it is')
                    ->options(IntegrationConnection::Kinds)
                    ->required(),

                TextInput::make('address')
                    ->label('Web address')
                    ->password()
                    ->revealable()
                    // A space pasted with it passes the check but would be saved and called.
                    ->trim()
                    ->maxLength(2048)
                    ->helperText(fn (?IntegrationConnection $record): string => $record === null
                        ? 'The address the tool gave you to post to. It starts with https://. Anybody who has it can post in your channel, so it is kept encrypted and never shown again.'
                        : 'Leave empty to keep the address saved now, which goes to '.$record->goesTo().'. Paste a new one to replace it.')
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->formatStateUsing(fn (): ?string => null)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        try {
                            IntegrationConnection::publicIpOf((string) $value);
                        } catch (InvalidArgumentException $refused) {
                            $fail($refused->getMessage());
                        }
                    }),
            ])
            ->columns(1);
    }
}

<?php

namespace App\Filament\Resources\IntegrationConnections\Schemas;

use App\Filament\Forms\UniqueNameInThisCompany;
use App\Models\IntegrationConnection;
use App\Notifications\Wording;
use Closure;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use InvalidArgumentException;

class IntegrationConnectionForm
{
    private const LeaveItEmpty = 'Leave empty to keep the one saved now, while both addresses go to the same server.';

    /**
     * **The address and a helpdesk's user, password, key or token are never sent back to the
     * browser.** They are the secrets, so editing a connection shows an empty box for each:
     * left empty, the saved one stays; filled, it replaces it, and is checked the same way as a
     * new one. Keeping the saved one is the edit action's, in the table.
     *
     * A helpdesk also says how it signs in and how its tool lays out a ticket (step 2), typed
     * once by whoever looks after the tool, from its own API pages.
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
                    ->required()
                    ->live(),

                TextInput::make('address')
                    ->label('Web address')
                    ->password()
                    ->revealable()
                    // A space pasted with it passes the check but would be saved and called.
                    ->trim()
                    ->maxLength(2048)
                    ->helperText(fn (?IntegrationConnection $record, Get $get): string => match (true) {
                        $record !== null => 'Leave empty to keep the address saved now, which goes to '.$record->goesTo().'. Paste a new one to replace it.',
                        $get('adapter') === 'helpdesk' => 'The address a new ticket is sent to, from your helpdesk\'s API pages, such as https://yourcompany.freshservice.com/api/v2/tickets. It is kept encrypted and never shown again.',
                        default => 'The address the tool gave you to post to. It starts with https://. Anybody who has it can post in your channel, so it is kept encrypted and never shown again.',
                    })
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

                Section::make('How it signs in')
                    ->visible(fn (Get $get): bool => $get('adapter') === 'helpdesk')
                    ->schema([
                        Radio::make('credentials.by')
                            ->hiddenLabel()
                            ->options([
                                'user' => 'A user and a password or key',
                                'header' => 'A token in a header',
                            ])
                            ->required()
                            ->live(),

                        // Never sent back either: Freshservice takes its API key as the user.
                        TextInput::make('credentials.user')
                            ->label('User')
                            ->password()
                            ->revealable()
                            ->helperText(fn (?IntegrationConnection $record): string => 'As the helpdesk asks for it. Freshservice takes your API key here. '
                                .(self::signsInBy($record) === 'user' ? self::LeaveItEmpty : 'It is kept encrypted and never shown again.'))
                            ->visible(fn (Get $get): bool => $get('credentials.by') === 'user')
                            ->required(fn (?IntegrationConnection $record, Get $get): bool => ! self::keepsItsSignIn($record, $get))
                            ->trim()
                            ->maxLength(255)
                            ->dehydrated(fn (?string $state): bool => filled($state)),

                        TextInput::make('credentials.header')
                            ->label('Header')
                            ->default('Authorization')
                            ->visible(fn (Get $get): bool => $get('credentials.by') === 'header')
                            ->required()
                            ->trim()
                            ->maxLength(255)
                            ->regex('/^[A-Za-z0-9-]+$/')
                            ->validationMessages(['regex' => 'A header\'s name has only letters, numbers and dashes, such as Authorization.']),

                        TextInput::make('credentials.secret')
                            ->visible(fn (Get $get): bool => filled($get('credentials.by')))
                            ->label(fn (Get $get): string => $get('credentials.by') === 'header' ? 'Token' : 'Password or key')
                            ->password()
                            ->revealable()
                            ->trim()
                            ->maxLength(2048)
                            ->helperText(fn (?IntegrationConnection $record, Get $get): string => ($get('credentials.by') === 'header'
                                ? 'Exactly as the header takes it, such as Bearer followed by the token. '
                                : '')
                                .(self::signsInBy($record) === $get('credentials.by')
                                    ? self::LeaveItEmpty
                                    : 'It is kept encrypted and never shown again.'))
                            ->required(fn (?IntegrationConnection $record, Get $get): bool => ! self::keepsItsSignIn($record, $get))
                            ->dehydrated(fn (?string $state): bool => filled($state)),
                    ]),

                Section::make('How its tickets are laid out')
                    ->description('In the JSON your helpdesk\'s API pages show. Put {{ ticket.title }} and {{ ticket.details }} where the words go, and {{ ticket.number }} where a close names the ticket. Your process gives the words.')
                    ->visible(fn (Get $get): bool => $get('adapter') === 'helpdesk')
                    ->schema([
                        Textarea::make('ticket_settings.open')
                            ->label('What a new ticket looks like')
                            ->helperText('For Freshservice: {"subject": "{{ ticket.title }}", "description": "{{ ticket.details }}", "email": "it@yourcompany.com", "priority": 1, "status": 2}')
                            ->rows(6)
                            ->required()
                            ->rule(self::aLayout()),

                        TextInput::make('ticket_settings.number_at')
                            ->label('Where its number is in the reply')
                            ->helperText('Names joined by dots, such as ticket.id for Freshservice, or key for Jira.')
                            ->required()
                            ->trim()
                            ->maxLength(255)
                            ->regex('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*$/')
                            ->validationMessages(['regex' => 'Use names joined by dots, such as ticket.id.']),

                        Select::make('ticket_settings.close_method')
                            ->label('How a ticket is closed')
                            ->options(['PUT' => 'PUT', 'POST' => 'POST', 'PATCH' => 'PATCH'])
                            ->required(),

                        TextInput::make('ticket_settings.close_address')
                            ->label('Address a close is sent to')
                            ->helperText('With {{ ticket.number }} where the ticket goes, such as https://yourcompany.freshservice.com/api/v2/tickets/{{ ticket.number }}.')
                            ->required()
                            ->trim()
                            ->maxLength(2048)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (! Wording::uses((string) $value, 'ticket.number')) {
                                    $fail('Put {{ ticket.number }} where the ticket goes in the address.');

                                    return;
                                }

                                try {
                                    IntegrationConnection::publicIpOf(Wording::filledIn((string) $value, ['ticket.number' => '1']));
                                } catch (InvalidArgumentException $refused) {
                                    $fail($refused->getMessage());
                                }
                            }),

                        Textarea::make('ticket_settings.close')
                            ->label('What a close sends')
                            ->helperText('For Freshservice: {"status": 5}')
                            ->rows(3)
                            ->required()
                            ->rule(self::aLayout()),
                    ]),
            ])
            ->columns(1);
    }

    /** How a saved helpdesk signs in now, or null for a connection that does not yet. */
    private static function signsInBy(?IntegrationConnection $record): ?string
    {
        return $record?->credentials['by'] ?? null;
    }

    /**
     * Whether a saved helpdesk's sign-in stays as saved when its boxes are left empty: only
     * while it signs in the same way and both its addresses go to the servers they went to.
     * A new way of signing in needs its own secret, not the old one's. A new server needs the
     * sign-in typed again, or whoever edits it could send the sign-in nobody is shown to a
     * server of their own.
     */
    private static function keepsItsSignIn(?IntegrationConnection $record, Get $get): bool
    {
        $server = fn (mixed $address): string => strtolower((string) parse_url((string) $address, PHP_URL_HOST));

        return $record !== null
            && self::signsInBy($record) === $get('credentials.by')
            && (blank($get('address')) || $server($get('address')) === $server($record->address))
            && $server($get('ticket_settings.close_address')) === $server($record->ticket_settings['close_address'] ?? null);
    }

    /** JSON the helpdesk takes: one object with at least one field, as every one we checked takes. */
    private static function aLayout(): Closure
    {
        return fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
            $layout = json_decode((string) $value, true);

            if (! is_array($layout) || $layout === [] || array_is_list($layout)) {
                $fail('This must be JSON with at least one field, in curly brackets, as your helpdesk\'s API pages show it.');
            }
        };
    }
}

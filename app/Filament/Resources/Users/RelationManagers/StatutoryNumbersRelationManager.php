<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Models\EmployeeStatutoryId;
use App\Models\StatutoryIdReveal;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * The tax, provident-fund, bank and passport numbers one person has on file. This is the
 * only screen in the product that can show one, which is rule 3 of this module.
 *
 * **Every value on this screen is read through the record's own reader**, never by reading
 * the column. The reader asks the separate identifier action and answers with a marker
 * saying the value is on file and withheld — so somebody who may see a person's record
 * still sees *which* numbers are held, and "no tax number on file" never looks the same as
 * "not yours to see". That ambiguity is how a number ends up entered twice.
 *
 * The list shows the last four digits behind dots and the whole number opens in a pop-up
 * from a control that says what it does, which is what the products checked here do and what
 * the payment-card rule requires: a whole number reaches only somebody with a stated need
 * for it. The masked tail comes through the same reader, so nobody without the action gets
 * the last four digits either.
 *
 * Nothing here is edited. An edit form fills its boxes from the record, which would hand
 * over a value the reader exists to withhold, so a wrong number is removed and entered
 * again. Removing one takes nothing out of anybody's history: no letter or job row keeps a
 * copy, and the onboarding that collected it keeps its own, encrypted and shown to nobody
 * (module 10 step 5).
 *
 * Every time the whole number is shown is recorded and listed under "Who has looked", kept
 * even after the number is removed (module 10 step 5).
 */
class StatutoryNumbersRelationManager extends RelationManager
{
    protected static string $relationship = 'statutoryIds';

    protected static ?string $title = 'Tax and bank numbers';

    /**
     * The kinds the record already accepts, each in the words a client's administrator would
     * use rather than the word the column holds.
     */
    public const Kinds = [
        'pan' => 'PAN — income tax number',
        'universal_account_number' => 'Universal account number — provident fund',
        'provident_fund' => 'Provident fund account',
        'state_insurance' => 'State insurance (ESI) number',
        'bank_account' => 'Bank account number',
        'ifsc' => 'IFSC — bank branch code',
        'passport' => 'Passport number',
        'driving_licence' => 'Driving licence number',
    ];

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->label('What it is')
                    ->options(self::Kinds)
                    ->required(),

                TextInput::make('country')
                    ->label('Country')
                    ->helperText('The two-letter code — IN for India. Somebody may hold the same kind of number in two countries.')
                    ->required()
                    ->default('IN')
                    ->maxLength(2)
                    ->dehydrateStateUsing(fn (?string $state): ?string => blank($state) ? null : strtoupper(trim($state)))
                    ->regex('/^[A-Za-z]{2}$/')
                    ->validationMessages([
                        'regex' => 'Write the country as its two-letter code — IN for India.',
                    ]),

                TextInput::make('value')
                    ->label('The number')
                    ->helperText('Stored encrypted, and shown only to somebody whose role carries reading these.')
                    ->required()
                    ->maxLength(255)
                    ->rule(fn (Get $get): Closure => self::whatTheKindTakes($get)),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->label('What it is')
                    ->formatStateUsing(fn (?string $state): string => self::Kinds[$state] ?? Str::headline((string) $state)),

                TextColumn::make('country')
                    ->label('Country'),

                TextColumn::make('value')
                    ->label('The number')
                    ->state(fn (EmployeeStatutoryId $record): string => $this->asShown($record)),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('Add a number')
                    ->modalHeading('Add a number to their file')
                    ->modalSubmitActionLabel('Add it')
                    // Asked about this person rather than about the action anywhere, which
                    // is all the record's own check can see before the number exists.
                    // Adding needs the reading action for a stated reason — entering a
                    // number without being able to check the one already on file is how
                    // one ends up recorded twice — and that reason only holds if it is the
                    // reading of *their* numbers being asked about.
                    ->authorize(fn (): bool => $this->mayReadTheirNumbers())
                    ->authorizationMessage('Adding a number needs the same permission as reading one, over this person\'s own part of the company.'),
            ])
            ->emptyStateHeading('No numbers on file')
            ->emptyStateDescription('A tax number, a provident-fund number or a bank account is added here. Reading one is a separate tick-box on a role, so it need not be in the same hands as the rest of somebody\'s record.')
            ->recordActions([
                Action::make('showTheWholeNumber')
                    ->label('Show the whole number')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading('The whole number')
                    ->modalDescription('On screen only for as long as this stays open. That you looked, and when, is listed under "Who has looked".')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->infolist([
                        TextEntry::make('value')
                            ->label(fn (EmployeeStatutoryId $record): string => self::Kinds[$record->type] ?? 'The number')
                            // The look is recorded here, where the number is drawn, and not on
                            // opening: the browser can write which pop-up is open without asking
                            // the server to open it, which skips everything Filament does on
                            // opening (the security review of 8 December).
                            ->state(function (EmployeeStatutoryId $record): string {
                                $shown = $record->valueFor($this->actor());

                                if ($shown !== EmployeeStatutoryId::Withheld) {
                                    $record->reveals()->create([
                                        'user_id' => $record->user_id,
                                        'type' => $record->type,
                                        'looked_by' => $this->actor()->getKey(),
                                    ]);
                                }

                                return $shown;
                            })
                            ->copyable(),
                    ])
                    // Hidden outright rather than opening on the withheld marker: the list
                    // already says the value is on file and not theirs to see, and a control
                    // offering to show it and then refusing reads as a fault.
                    ->visible(fn (EmployeeStatutoryId $record): bool => $record->valueFor($this->actor())
                        !== EmployeeStatutoryId::Withheld),

                Action::make('whoHasLooked')
                    ->label('Who has looked')
                    ->icon(Heroicon::OutlinedClock)
                    ->modalHeading('Who has looked')
                    ->modalDescription('Everybody shown the whole number, newest first. Kept for good.')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->infolist([
                        TextEntry::make('looks')
                            ->hiddenLabel()
                            // Asked again here, because the browser can open this pop-up without
                            // the visibility below being checked (the security review of 8 December).
                            ->state(fn (EmployeeStatutoryId $record): array => $record->valueFor($this->actor()) === EmployeeStatutoryId::Withheld ? [] : $record->reveals()
                                ->with('lookedBy')->latest('id')->get()
                                ->map(fn (StatutoryIdReveal $look): string => $look->lookedBy->name.', '
                                    .$look->created_at->timezone(FilamentTimezone::get())->format('j F Y \a\t g:i a'))
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('Nobody has been shown it yet.'),
                    ])
                    ->visible(fn (EmployeeStatutoryId $record): bool => $record->valueFor($this->actor())
                        !== EmployeeStatutoryId::Withheld),

                DeleteAction::make()
                    ->label('Remove')
                    ->modalHeading('Remove this number')
                    ->modalDescription('The onboarding that collected it keeps its own copy, encrypted and shown to nobody, and who has looked at it is kept. Removing it takes nothing out of their history.'),
            ]);
    }

    /**
     * May this reader see the numbers on *this person's* file, rather than somebody's
     * numbers somewhere in the company?
     *
     * The same question {@see EmployeeStatutoryId::valueFor()} answers per row, asked once
     * for the whole file — which is all a screen adding a number that does not exist yet
     * has to go on.
     */
    private function mayReadTheirNumbers(): bool
    {
        /** @var User $person */
        $person = $this->getOwnerRecord();

        return EmployeeStatutoryId::mayBeReadBy($this->actor(), $person);
    }

    /**
     * One row as this reader may see it: the last four digits behind dots, or the plain words
     * for a value that is on file and withheld.
     *
     * Read through the record's own reader in both cases. Masking the column directly would
     * hand the last four digits of somebody's bank account to a reader the record was about
     * to refuse.
     *
     * ponytail: the reader is asked twice per row — here, and again by the reveal control's
     * own visibility — and each ask re-reads the person and their most recent job row.
     * Measured rather than guessed: four numbers on one person cost 23 queries against 3 for
     * none, so about five a row on a tab that opens by hand and holds a handful of rows.
     * Left alone. Hand the answer down from {@see mayReadTheirNumbers()} the day a file
     * carries dozens of numbers, which no client's does.
     */
    private function asShown(EmployeeStatutoryId $identifier): string
    {
        $value = $identifier->valueFor($this->actor());

        if ($value === EmployeeStatutoryId::Withheld) {
            return 'On file — not yours to see';
        }

        // Nothing this short is a real tax or bank number, and showing the last four of a
        // five-character value is showing almost all of it.
        if (Str::length($value) <= 5) {
            return str_repeat('•', 8);
        }

        return str_repeat('•', 4).' '.Str::substr($value, -4);
    }

    /**
     * Refuse an Aadhaar number, or a number not shaped as its kind is, under the box and in
     * ordinary words: the same rule the candidate's link applies (module 10 step 5).
     *
     * The record refuses an Aadhaar number too, and would otherwise reach a client as an error
     * page. Says nothing while the kind above is empty.
     */
    private static function whatTheKindTakes(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            $kind = (string) $get('type');

            if (! array_key_exists($kind, self::Kinds)) {
                return;
            }

            $wrong = EmployeeStatutoryId::whatIsWrongWith($kind, (string) $value);

            if ($wrong !== null) {
                $fail($wrong);
            }
        };
    }

    private function actor(): User
    {
        /** @var User $person */
        $person = auth()->user();

        return $person;
    }
}

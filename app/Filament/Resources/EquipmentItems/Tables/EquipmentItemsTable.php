<?php

namespace App\Filament\Resources\EquipmentItems\Tables;

use App\Exceptions\ProcessRefused;
use App\Models\EquipmentItem;
use App\Models\ProcessCase;
use App\Models\User;
use App\Process\Equipment;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class EquipmentItemsTable
{
    /**
     * Where each item is, read from its open assignment and its "set aside" mark, never stored
     * (P13). A free item is assigned from here and one with somebody marked returned (P22, P23);
     * removing is offered only while it is free (P21).
     *
     * ponytail: a candidate's name reads their onboarding's answers, a few reads per item set
     * aside; load them with the list if a team ever has hundreds set aside at once.
     */
    public static function configure(Table $table): Table
    {
        // The company's day, which the write checks against; the server's runs behind India's
        // between midnight and half past five.
        $today = fn (): string => CarbonImmutable::now(self::person()->tenant->timezone)->toDateString();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['role', 'openAssignment.user', 'openAssignment.item', 'setAsideFor.template']))
            ->columns([
                TextColumn::make('asset_type')
                    ->label('Type')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('tag')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('role.name')
                    ->label('Kept by'),

                TextColumn::make('where')
                    ->label('Where it is')
                    ->badge()
                    ->state(fn (EquipmentItem $record): string => self::whereItIs($record))
                    ->color(fn (string $state): string => $state === 'Free' ? 'success' : 'gray'),
            ])
            ->defaultSort('tag')
            ->emptyStateHeading('No equipment yet')
            ->emptyStateDescription('Add each tagged item your team keeps, such as a laptop or a phone. Your get-ready step on an onboarding then offers the free ones to tick.')
            ->recordActions([
                // Here as well as on the person's Equipment tab, for a keeper who holds only
                // the role and so cannot open people's pages. The same writes, which ask again
                // whether the role is held.
                Action::make('assign')
                    ->label('Assign')
                    ->modalHeading(fn (EquipmentItem $record): string => 'Assign '.$record->name())
                    ->modalSubmitActionLabel('Assign it')
                    ->schema([
                        Select::make('person')
                            ->label('To')
                            ->options(fn (): array => User::everybodyHere())
                            ->searchable()
                            ->required(),

                        DatePicker::make('assigned_on')
                            ->label('Assigned on')
                            ->default($today)
                            ->maxDate($today)
                            ->required(),
                    ])
                    ->action(function (EquipmentItem $record, array $data, Action $action): void {
                        try {
                            (new Equipment)->assign(User::query()->findOrFail($data['person']), $record->getKey(), (string) $data['assigned_on'], self::person());
                        } catch (ProcessRefused $refused) {
                            Notification::make()->danger()->title('Nothing was assigned')->body($refused->getMessage())->send();

                            $action->halt();
                        }
                    })
                    ->successNotificationTitle('Assigned.')
                    ->visible(fn (EquipmentItem $record): bool => self::whereItIs($record) === 'Free'),

                Action::make('markReturned')
                    ->label('Mark returned')
                    ->modalHeading(fn (EquipmentItem $record): string => 'Mark '.$record->name().' returned')
                    ->modalDescription(fn (EquipmentItem $record): string => 'From '.$record->openAssignment?->user->name.'. Recorded as returned today. It is free again for your team.')
                    ->modalSubmitActionLabel('Mark returned')
                    ->schema([
                        // The one the window named: another keeper may have returned the item
                        // and assigned it again since it opened.
                        Hidden::make('assignment')
                            ->default(fn (EquipmentItem $record): ?int => $record->openAssignment?->getKey()),

                        Textarea::make('note')
                            ->label('Note on its state')
                            ->helperText('Optional — "screen cracked", "charger missing".')
                            ->maxLength(2000)
                            ->rows(2),
                    ])
                    ->action(function (EquipmentItem $record, array $data, Action $action): void {
                        try {
                            (new Equipment)->markReturned($record->assignments()->findOrFail($data['assignment']), $data['note'] ?? null, self::person());
                        } catch (ProcessRefused $refused) {
                            Notification::make()->danger()->title('It was not marked returned')->body($refused->getMessage())->send();

                            $action->halt();
                        }
                    })
                    ->successNotificationTitle('Marked returned.')
                    ->visible(fn (EquipmentItem $record): bool => $record->openAssignment !== null
                        && (new Equipment)->mayLookAfter($record->openAssignment, self::person())),

                EditAction::make(),

                DeleteAction::make()
                    ->label('Remove')
                    ->modalHeading(fn (EquipmentItem $record): string => 'Remove '.$record->name())
                    ->modalDescription('Anybody it was assigned to before keeps it on their record, with its type and tag.')
                    ->modalSubmitActionLabel('Remove it')
                    ->successNotificationTitle('Removed')
                    // The button is checked before the press; somebody can still tick it on an
                    // onboarding in the moment between, which the removal finds under its lock.
                    ->using(function (EquipmentItem $record, DeleteAction $action): bool {
                        try {
                            (new Equipment)->remove($record, self::person());
                        } catch (ProcessRefused $refused) {
                            Notification::make()->danger()->title('It was not removed')->body($refused->getMessage())->send();

                            $action->halt();
                        }

                        return true;
                    }),
            ]);
    }

    private static function person(): User
    {
        /** @var User $person */
        $person = auth()->user();

        return $person;
    }

    private static function whereItIs(EquipmentItem $item): string
    {
        if ($item->openAssignment !== null) {
            return 'With '.$item->openAssignment->user->name;
        }

        if ($item->setAsideFor?->state === ProcessCase::Open) {
            return 'Set aside for '.($item->setAsideFor->personName() ?? 'an onboarding');
        }

        return 'Free';
    }
}

<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Exceptions\ProcessRefused;
use App\Models\EmployeeAsset;
use App\Models\EquipmentItem;
use App\Models\User;
use App\Process\Equipment;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * What one person holds and has held (module 10 step 6): each item's type and tag as it was
 * assigned, "Assigned on" and "Returned on". The exit's "holds any equipment" reads the same
 * rows.
 *
 * Read by whoever may see the person. "Assign equipment" (P22) and "Mark returned" (P23) are
 * for whoever holds the role keeping the item (P17), asked inside each write rather than by
 * the buttons being shown: the browser can open a pop-up without asking whether it is shown
 * (the security review of 8 December).
 */
class EquipmentRelationManager extends RelationManager
{
    protected static string $relationship = 'assets';

    protected static ?string $title = 'Equipment';

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('asset_type')
                    ->label('Type'),

                TextColumn::make('identifier')
                    ->label('Tag')
                    ->placeholder('No tag'),

                TextColumn::make('issued_at')
                    ->label('Assigned on')
                    ->date()
                    ->sortable(),

                TextColumn::make('returned_at')
                    ->label('Returned on')
                    ->date()
                    ->placeholder('Not returned'),

                TextColumn::make('return_condition_note')
                    ->label('Note on return')
                    ->wrap()
                    ->placeholder('—'),
            ])
            ->defaultSort('issued_at', 'desc')
            ->emptyStateHeading('No equipment')
            ->emptyStateDescription('Equipment ticked on their onboarding is theirs from the joining day. A laptop they already had is added with "Assign equipment".')
            ->headerActions([
                Action::make('assignEquipment')
                    ->label('Assign equipment')
                    ->modalHeading('Assign equipment')
                    ->modalSubmitActionLabel('Assign it')
                    ->schema([
                        Select::make('item')
                            ->label('Item')
                            ->options(fn (): array => EquipmentItem::query()
                                ->whereIn('role_id', EquipmentItem::rolesKeptBy($this->actor())->all())
                                ->free()
                                ->orderBy('asset_type')
                                ->orderBy('tag')
                                ->get()
                                ->mapWithKeys(fn (EquipmentItem $item): array => [$item->getKey() => $item->name()])
                                ->all())
                            ->helperText('The free items your team keeps.')
                            ->searchable()
                            ->required(),

                        // The company's day, which the write checks against.
                        DatePicker::make('assigned_on')
                            ->label('Assigned on')
                            ->default(fn (): string => $this->companysToday())
                            ->maxDate(fn (): string => $this->companysToday())
                            ->required(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        /** @var User $person */
                        $person = $this->getOwnerRecord();

                        try {
                            (new Equipment)->assign($person, (int) $data['item'], (string) $data['assigned_on'], $this->actor());
                        } catch (ProcessRefused $refused) {
                            Notification::make()->danger()->title('Nothing was assigned')->body($refused->getMessage())->send();

                            $action->halt();
                        }
                    })
                    ->successNotificationTitle('Assigned.')
                    // For somebody whose role keeps any equipment at all.
                    ->visible(fn (): bool => EquipmentItem::query()
                        ->whereIn('role_id', EquipmentItem::rolesKeptBy($this->actor())->all())
                        ->exists()),
            ])
            ->recordActions([
                Action::make('markReturned')
                    ->label('Mark returned')
                    ->modalHeading('Mark returned')
                    ->modalDescription('Recorded as returned today. It is free again for your team.')
                    ->modalSubmitActionLabel('Mark returned')
                    ->schema([
                        Textarea::make('note')
                            ->label('Note on its state')
                            ->helperText('Optional — "screen cracked", "charger missing".')
                            ->maxLength(2000)
                            ->rows(2),
                    ])
                    ->action(function (EmployeeAsset $record, array $data, Action $action): void {
                        try {
                            (new Equipment)->markReturned($record, $data['note'] ?? null, $this->actor());
                        } catch (ProcessRefused $refused) {
                            Notification::make()->danger()->title('It was not marked returned')->body($refused->getMessage())->send();

                            $action->halt();
                        }
                    })
                    ->successNotificationTitle('Marked returned.')
                    ->visible(fn (EmployeeAsset $record): bool => $record->returned_at === null
                        && (new Equipment)->mayLookAfter($record, $this->actor())),
            ]);
    }

    private function companysToday(): string
    {
        return CarbonImmutable::now($this->getOwnerRecord()->tenant->timezone)->toDateString();
    }

    private function actor(): User
    {
        /** @var User $person */
        $person = auth()->user();

        return $person;
    }
}

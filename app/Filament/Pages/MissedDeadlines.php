<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Cases\CaseResource;
use App\Models\DeadlineBreach;
use App\Process\CaseHistory;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Every exit that missed its legal deadline for paying, as the every-minute pass saved it
 * (module 13 step 2), grouped by month, by the leaver's department or by the step it was
 * waiting on, with the number of exits in each, and a CSV of the same rows.
 *
 * **Only exits the cases screen shows the same person**, read through that screen's own
 * query, so the two cannot come to disagree.
 *
 * A month is the month of the deadline missed, so an exit already late when this shipped
 * sits in the month it was late, and closing the exit later moves nothing.
 */
class MissedDeadlines extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'Your work';

    protected static ?string $navigationLabel = 'Missed deadlines';

    protected static ?string $title = 'Missed deadlines';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-exclamation-triangle';

    /** Under the cases, whose rule on who sees which exit it follows. */
    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return CaseResource::canViewAny();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $history = new CaseHistory;

        return $table
            ->query(fn (): Builder => DeadlineBreach::query()
                ->whereIn('case_id', CaseResource::getEloquentQuery()->select('cases.id'))
                ->with(['case.subject', 'case.subjectEmploymentRecord.orgUnit.parent', 'step', 'holder']))
            ->columns([
                TextColumn::make('case.number')
                    ->label('Exit')
                    ->prefix('#'),
                TextColumn::make('leaver')
                    ->label('Leaver')
                    ->state(fn (DeadlineBreach $record): string => (string) $record->case->subject?->name)
                    // Distinct exits, because an exit waiting on two steps has two rows.
                    ->summarize(Summarizer::make('exits')
                        ->label('Exits')
                        ->using(fn (QueryBuilder $query): int => $query->distinct()->count('case_id'))),
                TextColumn::make('case.subjectEmploymentRecord.orgUnit.name')
                    ->label('Department'),
                TextColumn::make('due_at')
                    ->label('Deadline')
                    ->date('j F Y')
                    ->sortable(),
                TextColumn::make('step.name')
                    ->label('Waiting on')
                    ->placeholder('Nothing was waiting'),
                TextColumn::make('holder.name')
                    ->label('Picked up by')
                    ->placeholder('Not picked up'),
                TextColumn::make('exit_now')
                    ->label('Exit now')
                    ->badge()
                    ->state(fn (DeadlineBreach $record): string => $history->stateOf($record->case))
                    ->color(fn (string $state): string => match ($state) {
                        'Finished' => 'success',
                        'Cancelled' => 'gray',
                        default => 'info',
                    }),
                TextColumn::make('detected_at')
                    ->label('Saved')
                    ->dateTime('j F Y, g:i a'),
            ])
            ->groups([
                Group::make('month')
                    ->column('due_at')
                    ->label('Month')
                    ->titlePrefixedWithLabel(false)
                    ->getKeyFromRecordUsing(fn (DeadlineBreach $record): string => $record->due_at->format('Y-m'))
                    ->getTitleFromRecordUsing(fn (DeadlineBreach $record): string => $record->due_at->format('F Y'))
                    ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderBy('due_at', $direction))
                    ->scopeQueryByKeyUsing(function (Builder $query, string $key): Builder {
                        $month = CarbonImmutable::createFromFormat('!Y-m', $key);

                        return $query->whereBetween('due_at', [$month->toDateString(), $month->endOfMonth()->toDateString()]);
                    }),
                // By the department itself, not its name, which two departments can share. The
                // heading names the one above it too, because Filament starts a new group only
                // where the heading changes.
                Group::make('department')
                    ->column('case.subjectEmploymentRecord.org_unit_id')
                    ->label('Department')
                    ->titlePrefixedWithLabel(false)
                    ->getTitleFromRecordUsing(function (DeadlineBreach $record): string {
                        $unit = $record->case->subjectEmploymentRecord?->orgUnit;

                        return $unit?->parent === null ? (string) $unit?->name : $unit->name.' ('.$unit->parent->name.')';
                    })
                    // Inside its own brackets, so the "or" Filament adds for a blank group cannot
                    // reach past the rule on who sees which exit.
                    ->scopeQueryByKeyUsing(fn (Builder $query, ?string $key): Builder => $query->where(fn (Builder $rows): Builder => filled($key)
                        ? $rows->whereRelation('case.subjectEmploymentRecord', 'org_unit_id', $key)
                        : $rows->whereDoesntHave('case.subjectEmploymentRecord'))),
                Group::make('step.name')
                    ->label('Waiting on')
                    ->titlePrefixedWithLabel(false)
                    ->scopeQueryByKeyUsing(fn (Builder $query, ?string $key): Builder => $query->where(fn (Builder $rows): Builder => filled($key)
                        ? $rows->whereRelation('step', 'name', $key)
                        : $rows->whereNull('step_id'))),
            ])
            // Latest deadline first, and one exit's steps in the order they were saved.
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('due_at')->orderBy('id'))
            ->recordUrl(fn (DeadlineBreach $record): string => CaseResource::getUrl('view', ['record' => $record->case]))
            ->headerActions([
                Action::make('downloadCsv')
                    ->label('Download CSV')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->action(fn (): StreamedResponse => $this->csv($history)),
            ])
            ->emptyStateHeading('No missed deadlines')
            ->emptyStateDescription('An exit appears here once its deadline for paying has passed with it still open.');
    }

    /** The rows on the list, every page of them, in its order. */
    private function csv(CaseHistory $history): StreamedResponse
    {
        $rows = $this->getFilteredSortedTableQuery()->get()->map(fn (DeadlineBreach $miss): array => array_map(self::asText(...), [
            '#'.$miss->case->number,
            (string) $miss->case->subject?->name,
            (string) $miss->case->subjectEmploymentRecord?->orgUnit?->name,
            $miss->due_at->toDateString(),
            (string) $miss->step?->name,
            (string) $miss->holder?->name,
            $history->stateOf($miss->case),
            $miss->detected_at->timezone(FilamentTimezone::get())->format('Y-m-d H:i'),
        ]));

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            // Excel reads a file as UTF-8 only when it starts with this mark.
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Exit', 'Leaver', 'Department', 'Deadline', 'Waiting on', 'Picked up by', 'Exit now', 'Saved'], escape: '');

            foreach ($rows as $row) {
                fputcsv($out, $row, escape: '');
            }

            fclose($out);
        }, 'missed-deadlines.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A cell a spreadsheet would run as a formula, made to read as text. */
    private static function asText(string $cell): string
    {
        return preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell;
    }
}

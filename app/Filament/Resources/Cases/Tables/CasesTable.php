<?php

namespace App\Filament\Resources\Cases\Tables;

use App\Filament\Resources\Cases\CaseResource;
use App\Filament\Resources\Cases\Pages\ListCases;
use App\Models\ProcessCase;
use App\Process\CaseHistory;
use Carbon\CarbonImmutable;
use Filament\Actions\ViewAction;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CasesTable
{
    /**
     * How far ahead an exit's deadline is marked as coming up. A warning, not the law: it
     * stays two working days whatever a country's own deadline turns out to be.
     */
    private const WarnWithinWorkingDays = 2;

    /**
     * Every case this client has run, newest first.
     *
     * **Filters rather than tabs or grouping**, which is settled and worth not reopening:
     * grouping eight identical rows under a ninth heading leaves eight identical rows, and
     * a client running eleven processes cannot have eleven tabs. Jira Service Management
     * offers request type and status as the two filters it always puts in front of a
     * request list and hides everything else, which is exactly these two.
     *
     * **The one tab is a different list, not a process** (module 13, Ankit, 13 December
     * 2026): open exits, earliest deadline for paying first, so a missed one stays at the top
     * until its case closes. Zendesk's known weakness is the opposite, a missed ticket
     * dropping off its list. On that tab the columns about a case's state, its process and
     * who raised it give way to its deadline, its gratuity date and what it is waiting on,
     * which needs the room, with the case page's Chase on each row.
     *
     * The one mark carried here rather than left to the case's own page is a step nobody
     * was ever asked for, because that is the whole reason this screen exists and a client
     * should not have to open two hundred cases to find the one that finished without an
     * approval.
     */
    public static function configure(Table $table): Table
    {
        // One reader for the whole page, so the answer about a process version is worked
        // out once however many of the client's cases ran on it.
        $history = new CaseHistory;

        $onTheDeadlinesTab = fn (HasTable $livewire): bool => ($livewire->activeTab ?? null) === ListCases::ExitsByDeadline;
        $isNarrowed = fn (HasTable $livewire): bool => $livewire->getTable()->getFilterIndicators() !== [];

        return $table
            ->recordTitle(fn (ProcessCase $record): string => '#'.$record->number)
            ->columns([
                // Searched with or without the hash. The hash is only painted on, so a
                // client told to quote case #4 and typing it back exactly as they were
                // given it found nothing at all — on the one column this screen exists to
                // put in front of them. Matched as text, so a name typed into the same box
                // never asks Postgres to read a word as a number.
                TextColumn::make('number')
                    ->label('Case')
                    ->prefix('#')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $digits = ltrim(trim($search), '#');

                        return $digits === ''
                            ? $query
                            : $query->whereRaw('cast(cases.number as text) like ?', ['%'.$digits.'%']);
                    })
                    ->sortable(),

                // The client's own words for what a case is about: the person's name where
                // there is one, and otherwise the first things their own form asks, because
                // whoever wrote the form put the question that identifies a request at the
                // top of it. Searched on the person's name, which is the half a database
                // can look through.
                TextColumn::make('subject.first_name')
                    ->label('What it is about')
                    ->state(fn (ProcessCase $record): string => $history->whatItIsAbout($record))
                    ->searchable(['first_name', 'last_name'])
                    ->wrap(),

                TextColumn::make('template.name')
                    ->label('Process')
                    ->searchable()
                    ->sortable()
                    ->hidden($onTheDeadlinesTab),

                // Words rather than a colour standing alone, the same as every other list
                // in this module.
                TextColumn::make('closed_at')
                    ->label('State')
                    ->badge()
                    ->state(fn (ProcessCase $record): string => $history->stateOf($record))
                    ->color(fn (ProcessCase $record): string => match ($history->stateOf($record)) {
                        'Finished' => 'success',
                        'Cancelled' => 'gray',
                        default => 'info',
                    })
                    ->hidden($onTheDeadlinesTab),

                // The failure the check at publishing exists to prevent, said out loud on
                // the row it happened to. Without it the case reads exactly like one that
                // ran properly. Empty on every ordinary case, so the mark keeps meaning
                // something when it does appear.
                TextColumn::make('id')
                    ->label('Warning')
                    ->badge()
                    ->color('danger')
                    ->state(function (ProcessCase $record) use ($history): ?string {
                        $missing = $history->stepsNobodyWasAskedFor($record);

                        return match (true) {
                            $missing === 0 => null,
                            $missing === 1 => 'A step never happened',
                            default => $missing.' steps never happened',
                        };
                    })
                    ->hidden($onTheDeadlinesTab),

                // The date as stored: it has no time of day, so it is never moved onto
                // anybody's clock.
                TextColumn::make('statutory_due_at')
                    ->label('Pay by')
                    ->date('j F Y')
                    ->sortable()
                    ->visible($onTheDeadlinesTab),

                // Shape and words as well as colour, so it reads without the colour.
                TextColumn::make('deadline')
                    ->label('Deadline')
                    ->badge()
                    ->state(fn (ProcessCase $record): string => self::deadline($record))
                    ->color(fn (string $state): string => match ($state) {
                        'Missed' => 'danger',
                        'Due today' => 'warning',
                        'On track' => 'success',
                        default => 'info',
                    })
                    ->icon(fn (string $state): string => match ($state) {
                        'Missed' => 'heroicon-m-exclamation-triangle',
                        'On track' => 'heroicon-m-check-circle',
                        default => 'heroicon-m-clock',
                    })
                    ->visible($onTheDeadlinesTab),

                // Thirty plain days, a different statute, so shown and never marked missed:
                // nothing here records gratuity as paid (module 13, Ankit, 13 December 2026).
                TextColumn::make('gratuity_due_at')
                    ->label('Gratuity by')
                    ->date('j F Y')
                    ->placeholder('Not owed')
                    ->visible($onTheDeadlinesTab),

                TextColumn::make('waiting_on')
                    ->label('Waiting on')
                    ->state(fn (ProcessCase $record): array => $history->waitingOn($record))
                    ->listWithLineBreaks()
                    ->wrap()
                    ->visible($onTheDeadlinesTab),

                TextColumn::make('opened_at')
                    ->label('Started')
                    // A moment shown as a day, on the reader's calendar rather than UTC's.
                    ->date(timezone: FilamentTimezone::get())
                    ->sortable()
                    ->hidden($onTheDeadlinesTab),

                TextColumn::make('initiatedBy.first_name')
                    ->label('Raised by')
                    ->state(fn (ProcessCase $record): string => $record->initiatedBy?->name ?? 'The system')
                    ->searchable(['first_name', 'last_name'])
                    ->toggleable()
                    ->hidden($onTheDeadlinesTab),
            ])
            ->defaultSort(
                fn (HasTable $livewire): string => $onTheDeadlinesTab($livewire) ? 'statutory_due_at' : 'opened_at',
                fn (HasTable $livewire): string => $onTheDeadlinesTab($livewire) ? 'asc' : 'desc',
            )
            ->filters([
                SelectFilter::make('state')
                    ->label('State')
                    ->options([
                        'running' => 'Running',
                        'finished' => 'Finished',
                        'cancelled' => 'Cancelled',
                    ])
                    // Read off the two timestamps, because that is where a case's state
                    // lives — there is no status column for a filter to disagree with.
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'running' => $query->whereNull('closed_at')->whereNull('cancelled_at'),
                        'finished' => $query->whereNotNull('closed_at')->whereNull('cancelled_at'),
                        'cancelled' => $query->whereNotNull('cancelled_at'),
                        default => $query,
                    }),

                SelectFilter::make('process')
                    ->label('Process')
                    ->options(fn (): array => CaseResource::processNames())
                    // On the permanent name rather than the version, so a client asking for
                    // their exits gets every exit rather than the ones that opened on
                    // whichever version happens to be live today.
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('template', fn (Builder $version) => $version->where('key', $data['value']))
                        : $query),
            ])
            // Three different empty lists, and only one of them means nothing has started. Read from
            // the marks above the list, as the queue does, so the search box counts too.
            ->emptyStateHeading(fn (HasTable $livewire): string => match (true) {
                $isNarrowed($livewire) => 'No case matches the filter',
                $onTheDeadlinesTab($livewire) => 'No open exits',
                default => 'No cases yet',
            })
            ->emptyStateDescription(fn (HasTable $livewire): string => match (true) {
                $isNarrowed($livewire) => 'Clear the filter or the search to see every one again.',
                $onTheDeadlinesTab($livewire) => 'An exit appears here as soon as one starts that you can see, and leaves when it finishes or is withdrawn.',
                default => 'A case appears here as soon as one starts that you can see, including anything you raise yourself.',
            })
            ->recordActions([
                ViewAction::make()->label('Open'),
                CaseResource::chase()->hidden(fn (HasTable $livewire): bool => ! $onTheDeadlinesTab($livewire)),
            ]);
    }

    /**
     * Where an open exit stands against its legal deadline for paying.
     *
     * Missed once the company's own date has passed it, which is how the breach warning
     * reads it. The warning counts the leaver's office's working days, as the deadline
     * itself does, so a Friday with a Monday holiday warns about the Wednesday.
     */
    public static function deadline(ProcessCase $case): string
    {
        $today = self::today();
        $due = $case->statutory_due_at->toDateString();
        $warnUpTo = $case->calendar()?->addWorkingDays(CarbonImmutable::parse($today), self::WarnWithinWorkingDays)->toDateString();

        return match (true) {
            $due < $today => 'Missed',
            $due === $today => 'Due today',
            $warnUpTo !== null && $due <= $warnUpTo => 'Due within 2 working days',
            default => 'On track',
        };
    }

    /**
     * Today on the company's own calendar, which the deadline is kept against; the server's
     * runs behind India's between midnight and half past five.
     */
    public static function today(): string
    {
        return CarbonImmutable::now(auth()->user()->tenant->timezone)->toDateString();
    }
}

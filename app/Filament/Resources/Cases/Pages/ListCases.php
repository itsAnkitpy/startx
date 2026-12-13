<?php

namespace App\Filament\Resources\Cases\Pages;

use App\Filament\Resources\Cases\CaseResource;
use App\Filament\Resources\Cases\Tables\CasesTable;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListCases extends ListRecords
{
    /**
     * The tab that ranks open exits by their legal deadline for paying (module 13).
     */
    public const ExitsByDeadline = 'exits_by_deadline';

    protected static string $resource = CaseResource::class;

    protected static ?string $title = 'Cases';

    public function getSubheading(): ?string
    {
        return 'Everything your company has run. Open one to see what happened at each of its steps.';
    }

    /**
     * Every case, and the open exits ranked by their legal deadline for paying (module 13,
     * decided by Ankit on 13 December 2026).
     *
     * **A tab here rather than a screen of its own**, because this screen already decides who
     * sees which case, and a second screen would need its own copy of that rule. Zendesk and
     * Jira put the deadline on the ordinary work list for the same reason.
     *
     * An exit is a case with a deadline for paying: nothing else carries one. The tab carries
     * how many have missed it, counted over the same cases the list would show this person.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $openExits = fn (Builder $query): Builder => $query
            ->whereNotNull('statutory_due_at')
            ->whereNull('closed_at')
            ->whereNull('cancelled_at');

        return [
            'all' => Tab::make('All cases'),

            self::ExitsByDeadline => Tab::make('Exits by deadline')
                ->modifyQueryUsing($openExits)
                ->badge(function () use ($openExits): ?string {
                    $missed = $openExits(CaseResource::getEloquentQuery())
                        ->where('statutory_due_at', '<', CasesTable::today())
                        ->count();

                    return $missed === 0 ? null : $missed.' missed';
                })
                ->badgeColor('danger'),
        ];
    }
}

<?php

namespace App\Filament\Resources\Processes;

use App\Filament\Resources\Processes\Pages\EditProcess;
use App\Filament\Resources\Processes\Pages\ListProcesses;
use App\Filament\Resources\Processes\Pages\ViewProcess;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Policies\ProcessTemplatePolicy;
use App\Process\ProcessInWords;
use App\Process\StaffingCheck;
use BackedEnum;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The company's processes: a list, one process read in plain words and made live (module 12
 * step 1), and the steps and questions of a draft edited (steps 2 and 3).
 *
 * Replaced versions are left out until the history that explains them is built (step 8).
 * Whether somebody may open it is {@see ProcessTemplatePolicy}.
 */
class ProcessResource extends Resource
{
    protected static ?string $model = ProcessTemplate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Company setup';

    protected static ?string $navigationLabel = 'Processes';

    protected static ?string $modelLabel = 'process';

    protected static ?string $slug = 'processes';

    /** Before the settings at 90. */
    protected static ?int $navigationSort = 85;

    protected static ?string $recordTitleAttribute = 'name';

    /** @return Builder<ProcessTemplate> */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('status', '!=', ProcessTemplate::Archived);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Process')
                    ->description(fn (ProcessTemplate $record): string => 'Version '.$record->version),

                TextColumn::make('status')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (ProcessTemplate $record): string => self::stateOf($record))
                    ->color(fn (string $state): string => $state === ProcessTemplate::Published ? 'success' : 'gray'),

                TextColumn::make('jobs_to_fill')
                    ->label('Jobs nobody holds')
                    ->wrap()
                    ->placeholder('None')
                    ->state(fn (ProcessTemplate $record): string => implode(', ', array_keys((new StaffingCheck($record))->jobsNobodyHolds()))),

                TextColumn::make('on_older_versions')
                    ->label('Running on older versions')
                    ->placeholder('None')
                    ->state(self::onOlderVersions(...)),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('name')->orderBy('version'))
            ->paginated(false)
            ->emptyStateHeading('No processes yet')
            ->emptyStateDescription('A new company starts with an exit, an onboarding and a hiring request. Ask us to add them.');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('About this process')
                ->columnSpanFull()
                ->columns(4)
                ->schema([
                    TextEntry::make('about')
                        ->label('What it is about')
                        ->state(fn (ProcessTemplate $record): string => (new ProcessInWords($record))->about()),

                    TextEntry::make('version')->label('Version'),

                    TextEntry::make('status')
                        ->label('State')
                        ->badge()
                        ->formatStateUsing(fn (ProcessTemplate $record): string => self::stateOf($record))
                        ->color(fn (string $state): string => $state === ProcessTemplate::Published ? 'success' : 'gray'),

                    TextEntry::make('made_live')
                        ->label('Made live')
                        ->state(fn (ProcessTemplate $record): string => self::madeLive($record)),
                ]),

            Section::make('Its steps')
                ->columnSpanFull()
                ->description('In the order they run.')
                ->schema([
                    RepeatableEntry::make('steps')
                        ->hiddenLabel()
                        ->state(fn (ProcessTemplate $record): array => (new ProcessInWords($record))->steps())
                        ->columns(2)
                        ->schema([
                            TextEntry::make('step')->hiddenLabel()->weight(FontWeight::SemiBold)->columnSpanFull(),
                            TextEntry::make('who')->label('Who does it'),
                            TextEntry::make('may')->label('What they may answer'),
                            TextEntry::make('opens')->label('When it opens'),
                            TextEntry::make('limit')->label('Time limit'),
                            TextEntry::make('asks')->label('What it asks')->bulleted()->columnSpanFull()->hidden(self::saysNothing(...)),
                            TextEntry::make('does')->label('What it does by itself')->bulleted()->columnSpanFull()->hidden(self::saysNothing(...)),
                        ]),
                ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProcesses::route('/'),
            'view' => ViewProcess::route('/{record}'),
            'edit' => EditProcess::route('/{record}/edit'),
        ];
    }

    /** A step with no questions, or nothing it does by itself, leaves the line out. */
    private static function saysNothing(TextEntry $component): bool
    {
        return blank($component->getState());
    }

    /** How many cases still run on a version this one replaced. They finish there. */
    private static function onOlderVersions(ProcessTemplate $process): ?int
    {
        return $process->status !== ProcessTemplate::Published ? null : (ProcessCase::query()
            ->whereNull('closed_at')
            ->whereNull('cancelled_at')
            ->whereHas('template', fn (Builder $version) => $version->where('key', $process->key)->where('status', ProcessTemplate::Archived))
            ->count() ?: null);
    }

    /** A first draft has never run, so it is off. A later one waits beside the live version. */
    private static function stateOf(ProcessTemplate $process): string
    {
        return match (true) {
            $process->status === ProcessTemplate::Published => 'Live',
            $process->version === 1 => 'Switched off',
            default => 'Draft',
        };
    }

    private static function madeLive(ProcessTemplate $process): string
    {
        if ($process->status !== ProcessTemplate::Published) {
            return 'Not yet';
        }

        // Neither was recorded before module 12, and our own command names nobody.
        return $process->made_live_at === null
            ? 'Before this was recorded'
            : $process->made_live_at->setTimezone($process->tenant->timezone)->format('j F Y, H:i')
                .($process->madeLiveBy === null ? '' : ' by '.$process->madeLiveBy->name);
    }
}

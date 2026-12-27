<?php

namespace App\Filament\Resources\Processes\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\CompanySettings;
use App\Filament\Resources\Processes\ProcessResource;
use App\Models\ProcessTemplate;
use App\Process\AssigneeResolver;
use App\Process\PublishCheck;
use App\Process\StaffingCheck;
use App\Settings\Settings;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\DB;

/** One process in plain words, and the button that makes it live (module 12 step 1). */
class ViewProcess extends ViewRecord
{
    protected static string $resource = ProcessResource::class;

    /**
     * What stops it going live, worked out once for each request: the box, its button and the
     * press all ask.
     *
     * @var list<string>|null
     */
    private ?array $problems = null;

    public function getTitle(): string
    {
        return $this->process()->name;
    }

    protected function getHeaderActions(): array
    {
        return [$this->makeLive()];
    }

    /**
     * Never greyed out: pressing it is how somebody finds out what is missing, all of it at
     * once. With something missing the box has no button to go on with.
     */
    private function makeLive(): Action
    {
        return Action::make('makeLive')
            ->label('Make live')
            ->icon('heroicon-o-check-circle')
            ->authorize('update')
            ->visible(fn (): bool => $this->process()->status === ProcessTemplate::Draft)
            ->modalHeading(fn (): string => $this->whatStopsIt() === []
                ? "Make \"{$this->process()->name}\" live"
                : "\"{$this->process()->name}\" cannot go live yet")
            ->schema(fn (): array => $this->whatStopsIt() === [] ? $this->beforeItGoesLive() : [
                Text::make('Put these right first, then press "Make live" again.'),
                $this->listed('what_stops_it', $this->whatStopsIt()),
            ])
            ->modalSubmitActionLabel('Make live')
            ->modalCancelActionLabel(fn (): string => $this->whatStopsIt() === [] ? 'Cancel' : 'Close')
            ->modalSubmitAction(fn (Action $action): Action|false => $this->whatStopsIt() === [] ? $action : false)
            ->action(function (array $data, Action $action): void {
                $process = $this->process();

                // Asked again on the press, whatever the box showed: somebody may have left since.
                // It also refuses anybody who may not choose the fallback person where none is set,
                // so whoever gets past it with one chosen may choose them.
                if ($this->whatStopsIt() !== []) {
                    $this->didNotGoLive(implode(' ', $this->whatStopsIt()));
                    $action->halt();
                }

                try {
                    DB::transaction(function () use ($process, $data): void {
                        if (isset($data['fallback'])) {
                            app(Settings::class)->set(AssigneeResolver::StandInSetting, (int) $data['fallback']);
                        }

                        $process->publish(auth()->user());
                    });
                } catch (ProcessRefused $refused) {
                    // The setting was rolled back with the rest, and is remembered for the request.
                    app(Settings::class)->forget();

                    $this->didNotGoLive($refused->getMessage());
                    $action->halt();
                }

                Notification::make()->success()->title("{$process->name} is live.")->send();
            });
    }

    private function didNotGoLive(string $why): void
    {
        Notification::make()->danger()->title('It did not go live')->body($why)->send();
    }

    /** @return list<string> */
    private function whatStopsIt(): array
    {
        if ($this->problems !== null) {
            return $this->problems;
        }

        $process = $this->process();
        $staffing = new StaffingCheck($process);
        $problems = [...(new PublishCheck($process))->problems(), ...array_values($staffing->jobsNobodyHolds())];

        // Somebody who may change the settings is asked for the fallback person in the box.
        if (! $staffing->hasAFallbackPerson() && ! CompanySettings::canAccess()) {
            $problems[] = 'Nobody is chosen to pick up a step nobody holds. Somebody who can change Settings has to choose them there.';
        }

        return $this->problems = $problems;
    }

    /** @return list<Component> what somebody reads, and may have to choose, before confirming */
    private function beforeItGoesLive(): array
    {
        $process = $this->process();
        $staffing = new StaffingCheck($process);
        $gaps = $staffing->gaps();

        return array_values(array_filter([
            Text::make($process->version === 1
                ? 'People can start it as soon as you press "Make live".'
                : 'Everything started from now on uses this version. Anything already running stays on the version it started on.'),

            $gaps === [] ? null : Callout::make('Some parts of the company have nobody for a step')
                ->warning()
                ->footer([$this->listed('gaps', $gaps)]),

            $staffing->hasAFallbackPerson() ? null : Select::make('fallback')
                ->label(Settings::declarationOf(AssigneeResolver::StandInSetting)->label)
                ->helperText('Any step nobody holds goes to this person, so nothing is left waiting. You can change it later under Settings.')
                ->options(CompanySettings::whoCanSignIn(...))
                ->searchable()
                ->required()
                ->validationMessages(['required' => 'Choose who picks up a step nobody holds.']),
        ]));
    }

    /** @param  list<string>  $sentences */
    private function listed(string $name, array $sentences): TextEntry
    {
        return TextEntry::make($name)->hiddenLabel()->state($sentences)->bulleted();
    }

    private function process(): ProcessTemplate
    {
        /** @var ProcessTemplate $process */
        $process = $this->getRecord();

        return $process;
    }
}

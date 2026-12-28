<?php

namespace App\Filament\Resources\Processes\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\CompanySettings;
use App\Filament\Resources\Processes\ProcessResource;
use App\Models\ProcessTemplate;
use App\Process\AssigneeResolver;
use App\Process\DraftSteps;
use App\Process\PublishCheck;
use App\Process\StaffingCheck;
use App\Process\StarterProcesses;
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
use Livewire\Attributes\Locked;

/**
 * One process in plain words, and the buttons that make it live (module 12 step 1), open its draft,
 * throw that draft away or start it again from the ready-made one (step 2).
 */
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

    /** What the draft held as this page opened, so that nobody makes live, or throws away, what they have not read. */
    #[Locked]
    public string $openedOn = '';

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->openedOn = (new DraftSteps($this->process()))->mark();
    }

    public function getTitle(): string
    {
        return $this->process()->name;
    }

    protected function getHeaderActions(): array
    {
        return [$this->makeLive(), $this->edit(), $this->startAgain(), $this->discard()];
    }

    /** One draft, shared: whoever presses it opens the same one. */
    private function edit(): Action
    {
        return Action::make('edit')
            ->label(fn (): string => $this->process()->status === ProcessTemplate::Published && $this->process()->unfinishedDraft() !== null
                ? 'Edit the draft'
                : 'Edit')
            ->icon('heroicon-o-pencil-square')
            ->color('gray')
            ->authorize('update')
            ->action(fn () => $this->redirect(ProcessResource::getUrl('edit', ['record' => $this->process()->draftToEdit()])));
    }

    private function startAgain(): Action
    {
        return Action::make('reset')
            ->label('Reset')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->authorize('update')
            ->visible(fn (): bool => StarterProcesses::has($this->process()->key))
            ->requiresConfirmation()
            ->modalHeading(fn (): string => "Reset \"{$this->process()->name}\" to the ready-made one")
            ->modalDescription($this->whatResettingDoes(...))
            ->modalSubmitActionLabel('Reset it')
            ->action(fn (Action $action) => $this->orSayWhyNot($action, function (): void {
                $draft = $this->process()->resetToReadyMade(auth()->user());

                Notification::make()->success()->title('The draft is the ready-made one again. It is not live yet.')->send();
                $this->redirect(ProcessResource::getUrl('view', ['record' => $draft]));
            }));
    }

    private function whatResettingDoes(): string
    {
        $draft = $this->process()->unfinishedDraft();
        $savedBy = $draft?->savedBy?->name;

        return implode(' ', array_filter([
            $draft === null ? null : 'Every change in the unfinished draft is thrown away'.($savedBy === null ? '.' : ", last saved by {$savedBy}."),
            $draft === null ? 'This starts a draft with the steps and questions StartX comes with.' : 'The draft goes back to the steps and questions StartX comes with.',
            $this->process()->liveVersion() === null ? null : 'What is live now stays as it is until you make the draft live.',
        ]));
    }

    private function discard(): Action
    {
        return Action::make('discard')
            ->label('Discard draft')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->authorize('update')
            // The first version has nothing live behind it, so it is reset and never thrown away.
            ->visible(fn (): bool => $this->process()->status === ProcessTemplate::Draft && $this->process()->liveVersion() !== null)
            ->requiresConfirmation()
            ->modalHeading('Discard this draft')
            ->modalDescription('Every change in it is thrown away, and there is no undo. What is live now stays as it is.')
            ->modalSubmitActionLabel('Discard it')
            ->action(fn (Action $action) => $this->orSayWhyNot($action, function (): void {
                $live = $this->process()->liveVersion();

                DB::transaction(function (): void {
                    (new DraftSteps($this->process()))->refuseIfChangedSince($this->openedOn);
                    $this->process()->discard();
                });

                Notification::make()->success()->title('Draft discarded.')->send();
                $this->redirect(ProcessResource::getUrl('view', ['record' => $live]));
            }));
    }

    private function orSayWhyNot(Action $action, callable $act): void
    {
        try {
            $act();
        } catch (ProcessRefused $refused) {
            Notification::make()->danger()->title('Nothing was changed')->body($refused->getMessage())->send();
            $action->halt();
        }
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
                        (new DraftSteps($process))->refuseIfChangedSince($this->openedOn);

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
        $check = new PublishCheck($process);
        $problems = [...$check->problems(), ...$check->sendsBackToNowhere(), ...array_values($staffing->jobsNobodyHolds())];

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

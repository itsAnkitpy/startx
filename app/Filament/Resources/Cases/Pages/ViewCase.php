<?php

namespace App\Filament\Resources\Cases\Pages;

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\MyQueue;
use App\Filament\Pages\StartOnboarding;
use App\Filament\Resources\Cases\CaseResource;
use App\Filament\Resources\Cases\Schemas\WhatHappenedOnIt;
use App\Models\IntegrationAttempt;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\SettlementLine;
use App\Models\Succession;
use App\Models\User;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\CsvFile;
use App\Process\DocumentLinks;
use App\Process\Onboarding;
use App\Process\Outbox;
use App\Process\StepForm;
use App\Process\StepLink;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One case, with the whole story of it underneath — and, on somebody's exit, the six
 * things that can be done to it from this screen: change its last working day, withdraw
 * it, override a clearance on hold, hand over their work, send the leaver a fresh link
 * to their documents, and issue them a document once it has closed, and once they have left,
 * download their settlement for payroll (module 11). On an approved hiring
 * request, start an onboarding from it. For somebody with no email, open their own page or
 * their documents to go through with them at the desk, or send either on WhatsApp (module 10.2).
 * On any case, go to the queue where a step of it waits on you, download its history as a PDF
 * (module 13), and send again a post to another tool that could not be sent (module 11).
 */
class ViewCase extends ViewRecord
{
    /**
     * India's 36 state and union territory codes, as ISO's list stood on 15 December 2026, for
     * the payroll file (module 11 step 4): 28 states and 8 union territories. Since November 2023
     * Odisha is IN-OD, Chhattisgarh IN-CG, Telangana IN-TS and Uttarakhand IN-UK, IN-DH replaced
     * IN-DD and IN-DN, and IN-LA is Ladakh. Kept beside its only reader.
     */
    private const IndianStateCodes = [
        'IN-AN', 'IN-AP', 'IN-AR', 'IN-AS', 'IN-BR', 'IN-CG', 'IN-CH', 'IN-DH', 'IN-DL',
        'IN-GA', 'IN-GJ', 'IN-HP', 'IN-HR', 'IN-JH', 'IN-JK', 'IN-KA', 'IN-KL', 'IN-LA',
        'IN-LD', 'IN-MH', 'IN-ML', 'IN-MN', 'IN-MP', 'IN-MZ', 'IN-NL', 'IN-OD', 'IN-PB',
        'IN-PY', 'IN-RJ', 'IN-SK', 'IN-TN', 'IN-TR', 'IN-TS', 'IN-UK', 'IN-UP', 'IN-WB',
    ];

    protected static string $resource = CaseResource::class;

    /**
     * Somebody we wrote to about this case who may not open it goes to their queue instead.
     *
     * Every email about a case links here, and a step can belong to somebody who holds it and
     * nothing else: IT, asked for the laptop, got "not found". Settled here rather than in the
     * emails, so it also holds for one already sent, one a client has reworded, and the daily
     * summary. Whoever was never written to is still told nothing, not even that it exists.
     */
    public function mount(int|string $record): void
    {
        try {
            parent::mount($record);
        } catch (ModelNotFoundException $keptFromThem) {
            $weWroteToThem = NotificationDelivery::query()
                ->where('case_id', $record)
                ->where('recipient_user_id', auth()->id())
                ->exists();

            if (! $weWroteToThem) {
                throw $keptFromThem;
            }

            Notification::make()
                ->title('You cannot open that case')
                ->body('Anything on it that is waiting on you is in this list.')
                ->info()
                ->send();

            // At once: Filament asks for the case again after this, and would answer not found.
            abort(new RedirectResponse(MyQueue::getUrl()));
        }
    }

    public function getTitle(): string
    {
        /** @var ProcessCase $case */
        $case = $this->getRecord();

        return '#'.$case->number.' · '.(new CaseHistory)->whatItIsAbout($case);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->answerInMyQueue(),
            $this->startOnboarding(),
            CaseResource::chase(),
            $this->fillInWithThem(),
            $this->sendOnWhatsApp(),
            // One button for both, so the case's title keeps its room on an exit (step 4's walk).
            ActionGroup::make([
                $this->goThroughTheirDocuments(),
                $this->sendTheirDocumentsOnWhatsApp(),
            ])
                ->label('Their documents')
                ->icon('heroicon-o-document-check')
                ->dropdownWidth(Width::ExtraSmall)
                ->button(),
            $this->sendAFreshLink(),
            $this->issueADocument(),
            // One button for the date and for stopping it, so the title keeps its room.
            ActionGroup::make([
                $this->changeLastWorkingDay(),
                $this->withdraw(),
                $this->changeJoiningDate(),
                $this->cancelOnboarding(),
            ])
                ->label('Change or cancel')
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->dropdownWidth(Width::ExtraSmall)
                ->button(),
            $this->overrideAHold(),
            $this->handOverTheirWork(),
            $this->sendThePostsAgain(),
            // One button for both downloads, so the title keeps its room (module 11 step 4's walk).
            ActionGroup::make([
                $this->downloadAsPdf(),
                $this->downloadForPayroll(),
            ])
                ->label('Download')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->dropdownWidth(Width::ExtraSmall)
                ->button(),
        ];
    }

    /**
     * To their queue, for somebody a step of this case is waiting on. An email opens this page for
     * whoever may read the case, and nothing is answered here.
     */
    private function answerInMyQueue(): Action
    {
        return Action::make('answerInMyQueue')
            ->label('Answer in my queue')
            ->icon('heroicon-o-inbox-stack')
            ->visible(fn (): bool => auth()->user() instanceof User
                && (new AvailableSteps)->waitingOn(auth()->user(), only: $this->theCase())->isNotEmpty())
            ->url(MyQueue::getUrl());
    }

    /**
     * Put everything sent to another tool about this case that was given up on back in line
     * (module 11), for once its connection is mended. The next every-minute pass sends each in
     * the same words with the same key, as the connection is set up now, a ticket before its
     * close, and tries again as before.
     */
    private function sendThePostsAgain(): Action
    {
        return Action::make('sendThePostsAgain')
            ->label('Send again')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->visible(fn (): bool => $this->theCase()->callsMade->contains(fn (IntegrationAttempt $call): bool => $call->mayBeSentAgain()))
            ->modalHeading('Send again what could not be sent')
            ->modalDescription(fn (): string => 'It goes out within a minute, in the same words, as each connection is set up now: '
                .$this->theCase()->callsMade->filter->mayBeSentAgain()->pluck('connection.name')->unique()->join(', ', ' and ')
                .'. If an address was wrong, mend it under Connections first.')
            ->modalSubmitActionLabel('Send again')
            ->action(function (): void {
                $case = $this->theCase();
                $count = (new Outbox)->sendAgain($case);
                $case->unsetRelation('callsMade');

                Notification::make()
                    ->success()
                    ->title($count === 1 ? 'It is back in line' : $count.' are back in line')
                    ->body('It goes out within a minute. How it went shows below under what we sent.')
                    ->send();
            });
    }

    /**
     * The case's history as a PDF, for a dispute or an audit (module 13 step 3). Anybody who can
     * open the page may download it, and it holds only what the page shows them.
     */
    private function downloadAsPdf(): Action
    {
        return Action::make('downloadAsPdf')
            ->label('Download as PDF')
            ->icon('heroicon-o-document-arrow-down')
            ->color('gray')
            ->action(function (): StreamedResponse {
                $pdf = WhatHappenedOnIt::asPdf($this->theCase(), $this->getTitle());

                return response()->streamDownload(
                    function () use ($pdf): void {
                        echo $pdf;
                    },
                    'case-'.$this->theCase()->number.'.pdf',
                    ['Content-Type' => 'application/pdf'],
                );
            });
    }

    /**
     * The exit's settlement as a CSV for payroll (module 11 step 4): one row for each amount on
     * the statement, read through the statement's own method so the two cannot disagree, claimed
     * first and then owed, as the page lists them. No total or net row, which a payroll's import
     * would read as one more amount. A disputed amount is in it and marked, as it counts in the net.
     *
     * Only once they have left, as their final letters are, and only to whoever may see the money
     * on this exit. Refused, saying why, while their office has no real Indian state code, since
     * professional tax follows the state they worked in, or their job row has no employee code.
     */
    private function downloadForPayroll(): Action
    {
        return Action::make('downloadForPayroll')
            ->label('Download for payroll')
            ->icon('heroicon-o-banknotes')
            ->color('gray')
            ->visible(fn (): bool => $this->theCase()->statutory_from !== null
                && DocumentLinks::theyLeftBy($this->theCase())
                && (auth()->user()?->can('viewSettlement', $this->theCase()) ?? false))
            ->action(function (): ?StreamedResponse {
                $case = $this->theCase();
                $refused = $this->whyPayrollCannotTakeIt($case);

                if ($refused !== null) {
                    Notification::make()
                        ->danger()
                        ->title('Not downloaded')
                        ->body($refused)
                        ->send();

                    return null;
                }

                $job = $case->subjectEmploymentRecord;
                $clock = FilamentTimezone::get();

                $rows = collect(SettlementLine::onTheStatementOf($case))
                    ->sortBy(fn (array $row): bool => $row['line']->direction === SettlementLine::Payable)
                    ->map(fn (array $row): array => [
                        (string) $job->employee_code,
                        (string) $case->subject?->name,
                        '#'.$case->number,
                        $case->statutory_from->toDateString(),
                        (string) $job->office->state_code,
                        $row['clearance'],
                        $row['line']->label,
                        (string) $row['line']->reason,
                        $row['line']->direction === SettlementLine::Recovery ? 'Claimed' : 'Owed',
                        number_format($row['line']->amount_paise / 100, 2, '.', ''),
                        $row['disputed'] ? 'Yes' : 'No',
                        $row['filed_at']->timezone($clock)->toDateString(),
                    ]);

                return CsvFile::download('settlement-'.$case->number.'.csv', [
                    'Employee code', 'Name', 'Exit', 'Last working day', 'State code', 'Clearance',
                    'Asked as', 'Reason', 'Claimed or owed', 'Amount in rupees', 'Disputed', 'Filed on',
                ], $rows);
            });
    }

    /**
     * Why payroll cannot be handed this exit, or null when it can.
     *
     * The code is read off the office as it stands now, not the copy the job row kept of it: a
     * job row is never changed once written, while a mistyped code is corrected on the office's
     * own form, which is where this sends HR.
     */
    private function whyPayrollCannotTakeIt(ProcessCase $case): ?string
    {
        $office = $case->subjectEmploymentRecord?->office;

        if ($office === null) {
            return $case->subject?->name.'\'s job row names no office, so payroll cannot be told which state\'s professional tax applies.';
        }

        // Payroll matches each amount to a person by their code, so a row without one reaches nobody.
        if (blank($case->subjectEmploymentRecord->employee_code)) {
            return $case->subject?->name.'\'s job row has no employee code, so payroll cannot tell whose amounts these are.';
        }

        if (! in_array($office->state_code, self::IndianStateCodes, true)) {
            return 'The state code of '.$office->name.' is '.($office->state_code ?? 'empty').', which is not one of India\'s 36. Payroll needs it for professional tax. Correct it under Offices, then download again.';
        }

        return null;
    }

    /**
     * Close a clearance on hold over the department holding it, because whoever holds it is
     * away or the argument is holding up a legal settlement (module 07, "A hold is never a
     * wall").
     *
     * Nothing is approved: the step reads as overridden, in this person's name with the
     * holder's beside it, anything the department recorded stays on it, and the holder is
     * emailed. A hold this person holds themselves is not offered; they end it from their
     * own queue.
     */
    private function overrideAHold(): Action
    {
        return Action::make('overrideHold')
            ->label('Override the hold')
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->visible(fn (): bool => $this->holdsThatCanBeOverridden() !== [])
            ->modalHeading(fn (): string => 'Override a hold on '.$this->leaver()?->name.'\'s exit')
            ->modalDescription('The clearance closes without saying the department agreed, so the exit can go on. Their hold, your name and your reason stay on the record, anything they recorded such as an amount to recover stays on it, and whoever still has it is emailed.')
            ->modalSubmitActionLabel('Override it')
            ->schema([
                Select::make('sequence')
                    ->label('Which clearance')
                    ->options(fn (): array => $this->holdsThatCanBeOverridden())
                    ->default(fn (): ?int => count($this->holdsThatCanBeOverridden()) === 1 ? array_key_first($this->holdsThatCanBeOverridden()) : null)
                    ->native(false)
                    ->required()
                    ->validationMessages([
                        'required' => 'Choose which clearance to override.',
                    ]),

                Textarea::make('reason')
                    ->label('Why you are overriding it')
                    ->helperText('Whoever still has it is emailed this reason.')
                    ->required()
                    ->maxLength(255)
                    ->rows(2)
                    ->validationMessages([
                        'required' => 'Say why you are overriding it.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $case = $this->theCase();

                try {
                    $overridden = (new CaseEngine)->resolveHold($case, (int) $data['sequence'], 'force_closed', auth()->user(), (string) $data['reason']);
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('The hold was not overridden')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                // The story below is read off the case's trail, loaded before this line was.
                $case->refresh();

                Notification::make()
                    ->success()
                    ->title('Hold overridden')
                    // Brought back to be ended, where whoever put it on hold had handed their work on.
                    ->body($overridden->assignee?->name.($overridden->wasChanged('superseded_at')
                        ? ' no longer had it, so they were not emailed.'
                        : ' has been emailed.'))
                    ->send();
            });
    }

    /**
     * Each clearance on hold this person may override, named with who is holding it.
     *
     * **Private, for the reason {@see self::whatWouldMove()} gives**: a public method on a
     * page is one the browser may call by name.
     *
     * @return array<int, string>
     */
    private function holdsThatCanBeOverridden(): array
    {
        $case = $this->theCase();
        $person = auth()->user();

        if ($case->state !== ProcessCase::Open || ! $person instanceof User || $person->cannot('overrideHold', $case)) {
            return [];
        }

        // Not remembered for the request, unlike the chase list: the override itself and the
        // redraw after it are one request, and a remembered list would keep the button there.
        return (new AvailableSteps)->for($case)
            ->filter(fn (AvailableStep $waiting): bool => $waiting->isOnHold()
                && (int) $waiting->hold()->assignee_id !== (int) $person->getKey())
            ->mapWithKeys(fn (AvailableStep $waiting): array => [
                (int) $waiting->step->sequence => $waiting->step->name
                    .($waiting->attempt === null ? ' — left on hold by ' : ' — held by ').$waiting->hold()->assignee?->name,
            ])
            ->all();
    }

    /**
     * Move the last working day, or correct how the employment is ending, and both legal
     * deadlines with them.
     *
     * **The new deadlines are on screen before anybody saves**, and the dialog says plainly
     * when the settlement date has already passed: an absconder's real last day is in the
     * past, and refusing it would make HR type a false date (module 07, grill 4).
     */
    private function changeLastWorkingDay(): Action
    {
        return Action::make('changeLastWorkingDay')
            ->label('Change last working day')
            ->icon('heroicon-o-calendar-days')
            ->color('gray')
            ->visible(fn (): bool => $this->mayBeChangedHere())
            ->modalHeading(fn (): string => 'Change '.$this->leaver()?->name.'\'s last working day')
            ->modalDescription('Both legal deadlines are worked out again from what you choose here. A time limit counted from the last working day moves with it. If the date changes, everybody working on the exit and the person leaving are emailed the new date. If how their employment ends changes, steps that only open for some ways of leaving can open or be skipped.')
            ->modalSubmitActionLabel('Save the change')
            ->fillForm(fn (): array => [
                'last_working_day' => $this->theCase()->statutory_from?->toDateString(),
                'employment_ended_by' => $this->theCase()->employment_ended_by,
            ])
            ->schema([
                DatePicker::make('last_working_day')
                    ->label('Last working day')
                    ->required()
                    ->rule(fn (): Closure => StepForm::aYearNotMistyped())
                    ->live()
                    ->validationMessages([
                        'required' => 'Give their last working day.',
                    ]),

                Select::make('employment_ended_by')
                    ->label('How their employment ends')
                    ->options(ProcessCase::WaysEmploymentEnds)
                    ->native(false)
                    ->required()
                    ->live()
                    ->validationMessages([
                        'required' => 'Choose how their employment is ending.',
                    ]),

                Text::make(fn (Get $get): string => $this->theDeadlinesItWouldHave($get('last_working_day'), $get('employment_ended_by')))
                    ->key('deadlines'),

                $this->theHandoverStaysAsItIs(),

                Textarea::make('reason')
                    ->label('Why it is changing')
                    ->helperText('If the date changes, the person leaving is emailed this reason.')
                    ->required()
                    ->maxLength(255)
                    ->rows(2)
                    ->validationMessages([
                        'required' => 'Say why it is changing.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $case = $this->theCase();

                try {
                    $changed = (new CaseEngine)->amendTheDateTheClocksCountFrom(
                        $case,
                        (string) $data['last_working_day'],
                        auth()->user(),
                        (string) $data['reason'],
                        (string) $data['employment_ended_by'],
                    );
                } catch (ProcessRefused $refused) {
                    // The engine may have written the new dates onto this copy before the
                    // database refused them.
                    $case->refresh();

                    Notification::make()
                        ->danger()
                        ->title('The last working day was not changed')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                // The page reads the change off the case's own trail and lists what was
                // sent, and the copy it holds was loaded before either existed.
                $case->refresh();

                if (! $changed) {
                    Notification::make()
                        ->info()
                        ->title('Nothing changed')
                        ->body('That is already its last working day and how their employment ends.')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Last working day changed')
                    ->body('Settlement is now due by '.$case->statutory_due_at->format('j F Y').'.'
                        .($case->state === ProcessCase::Closed ? ' Nothing is left to do on the exit, so it has finished.' : ''))
                    ->send();
            });
    }

    /**
     * Withdraw the exit, because the person is staying.
     *
     * Nothing already done is undone: what each department said stays readable, and the
     * case reads as cancelled for ever. Deepak withdrawing his own resignation does it from
     * the raise screen, because this page is not his to read.
     */
    private function withdraw(): Action
    {
        return Action::make('withdraw')
            ->label('Withdraw')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (): bool => $this->mayBeChangedHere())
            ->modalHeading(fn (): string => 'Withdraw '.$this->leaver()?->name.'\'s exit')
            ->modalDescription('Nothing already done on it is undone or deleted, and it can never be finished afterwards. Everybody working on it, the person leaving and whoever raised it are emailed.')
            ->modalSubmitActionLabel('Withdraw it')
            ->schema([
                $this->theHandoverStaysAsItIs(),

                Textarea::make('reason')
                    ->label('Why it is being withdrawn')
                    ->helperText('The person leaving is emailed this reason.')
                    ->required()
                    ->maxLength(255)
                    ->rows(2)
                    ->validationMessages([
                        'required' => 'Say why it is being withdrawn.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $case = $this->theCase();

                try {
                    (new CaseEngine)->cancel($case, auth()->user(), (string) $data['reason']);
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('This exit was not withdrawn')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                $case->refresh();

                Notification::make()
                    ->success()
                    ->title('Exit withdrawn')
                    ->body('Everybody working on it has been emailed.')
                    ->send();
            });
    }

    /**
     * Move the day a candidate joins (module 12), for whoever may start an onboarding from its
     * hiring request, until there is an employee, whose record keeps its own joining date.
     *
     * The candidate is emailed the new date, or HR is told to tell them where there is no email.
     * Letters they already have stay as they are, and the dialog names them. The engine asks who
     * may again on the press.
     */
    private function changeJoiningDate(): Action
    {
        return Action::make('changeJoiningDate')
            ->label('Change joining date')
            ->icon('heroicon-o-calendar-days')
            ->color('gray')
            ->visible(fn (): bool => $this->theCase()->state === ProcessCase::Open
                && $this->theCase()->subject === null
                && (new Onboarding)->mayCancel(auth()->user(), $this->theCase()))
            ->modalHeading(fn (): string => 'Change '.$this->theCase()->personName().'\'s joining date')
            ->modalDescription(function (): string {
                $theirLetters = $this->theCase()->issuedDocuments->unique('kind')
                    ->map(fn (IssuedDocument $letter): string => strtolower($letter->name()));

                return 'A time limit counted from the joining date moves with it, and everybody working on the onboarding is emailed. '
                    .($this->theCase()->whereToReachThem() === null
                        ? 'The candidate has no personal email, so tell them the new date yourself.'
                        : 'The candidate is emailed the new date too.')
                    .($theirLetters->isEmpty() ? '' : ' The '.$theirLetters->join(', ', ' and ').' they already have '
                        .($theirLetters->count() === 1 ? 'stays as it is, so check the date on it.' : 'stay as they are, so check the date on them.'));
            })
            ->modalSubmitActionLabel('Save the change')
            ->fillForm(fn (): array => ['joining_date' => $this->theCase()->joiningDate()?->toDateString()])
            ->schema([
                DatePicker::make('joining_date')
                    ->label('Joining date')
                    ->helperText('They can be created as an employee from this day, or straight away if it has passed.')
                    ->required()
                    ->rule(fn (): Closure => StepForm::aYearNotMistyped())
                    ->validationMessages([
                        'required' => 'Give their joining date.',
                    ]),

                Textarea::make('reason')
                    ->label('Why it is changing')
                    ->helperText(fn (): string => 'Everybody emailed about it reads this reason'
                        .($this->theCase()->whereToReachThem() === null ? '.' : ', the candidate included.'))
                    ->required()
                    ->maxLength(255)
                    ->rows(2)
                    ->validationMessages([
                        'required' => 'Say why it is changing.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                $case = $this->theCase();

                try {
                    $changed = (new CaseEngine)->changeJoiningDate($case, (string) $data['joining_date'], auth()->user(), (string) $data['reason']);
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('The joining date was not changed')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                $case->refresh();

                if (! $changed) {
                    Notification::make()
                        ->info()
                        ->title('Nothing changed')
                        ->body('That is already their joining date.')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Joining date changed')
                    ->body($case->whereToReachThem() === null
                        ? 'Everybody working on it has been emailed. '.$case->personName().' has no personal email, so tell them the new date yourself.'
                        : 'Everybody working on it and '.$case->personName().' have been emailed.')
                    ->send();
            });
    }

    /**
     * Cancel an onboarding that will not go ahead, such as when the candidate took another
     * offer (module 10 step 6, P24), for whoever may start one from its hiring request.
     *
     * It stays on record and can never be finished; its position and anything set aside for
     * the candidate are free again. Everybody working on it is emailed, and the candidate is
     * not: HR tells them. The engine asks who may again on the press.
     */
    private function cancelOnboarding(): Action
    {
        return Action::make('cancelOnboarding')
            ->label('Cancel onboarding')
            ->icon('heroicon-o-x-circle')
            ->color('gray')
            ->visible(fn (): bool => $this->theCase()->state === ProcessCase::Open
                && (new Onboarding)->mayCancel(auth()->user(), $this->theCase()))
            ->modalHeading(fn (): string => 'Cancel '.$this->theCase()->personName().'\'s onboarding')
            ->modalDescription('It stays on record and cannot be started again; its place on the hiring request and anything set aside for them are free again. Everybody working on it is emailed. The candidate is not, so tell them yourself.')
            ->modalSubmitActionLabel('Yes, cancel it')
            ->modalCancelActionLabel('No, keep it')
            ->schema([
                Textarea::make('reason')
                    ->label('Why it is being cancelled')
                    ->required()
                    ->maxLength(255)
                    ->rows(2)
                    ->validationMessages([
                        'required' => 'Say why it is being cancelled.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                try {
                    (new CaseEngine)->cancel($this->theCase(), auth()->user(), (string) $data['reason']);
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('This onboarding was not cancelled')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                $this->theCase()->refresh();

                Notification::make()
                    ->success()
                    ->title('Onboarding cancelled')
                    ->body('Everybody working on it has been emailed.')
                    ->send();
            });
    }

    /**
     * Whether this person may change this case from here: an exit still running, in the
     * part of the company they look after, and not their own.
     */
    private function mayBeChangedHere(): bool
    {
        $case = $this->theCase();

        return $case->state === ProcessCase::Open
            && $case->subject_user_id !== null
            && (auth()->user()?->can('changeExit', $case) ?? false);
    }

    /**
     * The settlement and gratuity deadlines the dialog's answers would give, said before
     * anybody saves.
     */
    private function theDeadlinesItWouldHave(?string $day, ?string $endedBy): string
    {
        if (blank($day)) {
            return '';
        }

        $case = $this->theCase();

        try {
            [$settlement, $gratuity] = (new CaseEngine)->deadlinesIfItCountedFrom($case, $day, $endedBy);
        } catch (ProcessRefused $refused) {
            return $refused->getMessage();
        } catch (InvalidFormatException) {
            return '';
        }

        $passed = $settlement->toDateString() < CarbonImmutable::now($case->tenant->timezone)->toDateString();

        return 'Settlement would be due by '.$settlement->format('j F Y').'.'
            .($passed ? ' That date has already passed.' : '')
            .' Gratuity: '.($gratuity === null ? 'not owed.' : 'due by '.$gratuity->format('j F Y').'.');
    }

    /**
     * The warning both dialogs carry once the leaver's work has been handed on: who took it,
     * from when and what moved, and that it stays where it is. Withdrawing is still allowed,
     * because refusing it would switch off somebody who is staying (module 07, grill 5), and
     * there is no undo for a handover.
     */
    private function theHandoverStaysAsItIs(): Callout
    {
        return Callout::make('Their work has already been handed over')
            ->key('handover')
            ->warning()
            ->description(function (): string {
                $handover = (new CaseHistory)->handoverSettled($this->theCase());

                if ($handover === null) {
                    return '';
                }

                return $handover['to'].' took it on from '.CarbonImmutable::parse($handover['on'])->format('j F Y').': '
                    .$handover['moved']['roles'].' '.($handover['moved']['roles'] === 1 ? 'role' : 'roles').', '
                    .$handover['moved']['reporting_lines'].' '.($handover['moved']['reporting_lines'] === 1 ? 'person' : 'people').' reporting to them and '
                    .$handover['moved']['approvals'].' '.($handover['moved']['approvals'] === 1 ? 'step' : 'steps').' they had picked up or put on hold. '
                    .($handover['moved']['handed_back'] > 0
                        ? $handover['moved']['handed_back'].' '.($handover['moved']['handed_back'] === 1 ? 'step' : 'steps')
                            .' they had picked up while covering for somebody went back to whoever they covered for. '
                        : '')
                    .($handover['moved']['stand_in'] ? 'They also became the one who picks up a step nobody holds. ' : '')
                    .'That stays as it is. Give roles and people back by hand on the roles and people screens'
                    .($handover['moved']['stand_in'] ? ', and who picks up a step nobody holds on the settings screen.' : '.');
            })
            ->visible(fn (): bool => (new CaseHistory)->handoverSettled($this->theCase()) !== null);
    }

    /**
     * Start an onboarding for one candidate, on an approved hiring request (module 10 step
     * 2), for whoever raised it or may add people to its department. The page it opens asks
     * again on the press, the count of positions included.
     */
    private function startOnboarding(): Action
    {
        return Action::make('startOnboarding')
            ->label('Start onboarding')
            ->icon('heroicon-o-user-plus')
            ->visible(fn (): bool => (new Onboarding)->mayStart(auth()->user(), $this->theCase())
                && (new Onboarding)->process() !== null)
            ->url(fn (): string => StartOnboarding::getUrl(['request' => $this->theCase()->getKey()]));
    }

    private function theCase(): ProcessCase
    {
        /** @var ProcessCase $case */
        $case = $this->getRecord();

        return $case;
    }

    /**
     * Send the leaver a fresh link to the documents issued on their exit (module 09 step 4,
     * P14), for an email that never arrived, such as to an address since corrected. Open or
     * closed, while a document this person may open waits for an answer, and once a day, as a
     * chase is. The address is the one on the record, never one typed here.
     */
    private function sendAFreshLink(): Action
    {
        return Action::make('sendAFreshLink')
            ->label('Send a fresh link')
            ->icon('heroicon-o-envelope')
            // With no personal email there is nowhere to send it: their documents are gone
            // through at the desk instead (module 10.2, D2).
            ->visible(fn (): bool => $this->documentsWaitingThatTheyMayOpen() && $this->theCase()->whereToReachThem() !== null)
            ->modalHeading(fn (): string => 'Send '.$this->theCase()->personName().' a fresh link to their documents')
            ->modalDescription('It goes to the personal email address on their record, and any link sent before stops working. Use it when the first email never arrived, for example because the address was wrong and has since been corrected. Once a day.')
            ->modalSubmitActionLabel('Send it')
            ->action(function (Action $action): void {
                $case = $this->theCase();

                // The list of what was sent below was read before this one existed.
                $case->unsetRelation('messagesSent');

                try {
                    (new DocumentLinks)->sendByHand($case, auth()->user());
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('Nothing was sent')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('A fresh link is on its way to '.$case->personName())
                    ->body('How it went shows below under what we sent.')
                    ->send();
            });
    }

    /**
     * Issue a document to the leaver once the exit has closed (module 09 step 5): the yearly
     * salary tax certificate payroll produced, or a letter drawn again. It goes to them at once
     * with a fresh link naming only it.
     *
     * The dialog names the leaver with their employee code before anything is sent (P23): an
     * issued document can never be taken back, so a certificate put on the wrong exit stays.
     */
    private function issueADocument(): Action
    {
        return Action::make('issueADocument')
            ->label('Issue a document')
            ->icon('heroicon-o-document-plus')
            ->color('gray')
            ->visible(fn (): bool => $this->documentsTheyMayIssue() !== [])
            ->modalHeading(fn (): string => 'Issue a document to '.$this->leaver()?->name)
            ->modalDescription(fn (): string => 'For '.$this->leaver()?->name
                .', employee code '.($this->theCase()->subjectEmploymentRecord?->employee_code ?? 'not recorded')
                .'. Check it is the right person: a document once issued cannot be taken back. '
                .($this->theCase()->whereToReachThem() === null
                    ? 'They have no personal email, so it waits on this page to be gone through with them at the desk.'
                    : 'It goes to their personal email address straight away, with a fresh link that names only this document.'))
            ->modalSubmitActionLabel('Issue it')
            ->schema([
                Select::make('kind')
                    ->label('Which document')
                    ->options(fn (): array => $this->documentsTheyMayIssue())
                    ->native(false)
                    ->required()
                    ->live()
                    ->validationMessages([
                        'required' => 'Choose which document to issue.',
                    ]),

                FileUpload::make('certificate')
                    ->label('The certificate, as payroll produced it')
                    ->helperText('A PDF, at most 20 MB. It is kept exactly as uploaded, so a digital signature on it stays valid.')
                    ->storeFiles(false)
                    ->acceptedFileTypes(['application/pdf'])
                    ->maxSize(StepForm::DocumentKilobytes)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('kind') === IssuedDocument::TaxCertificate)
                    ->validationMessages([
                        'required' => 'Choose the certificate to upload.',
                        'mimetypes' => 'This needs to be a PDF.',
                        'max' => 'This file is larger than 20 MB.',
                    ]),

                Text::make('Drawn from your company\'s wording as it is now, dated today. Any issued before stays on the exit beside it.')
                    ->key('drawnAgain')
                    ->visible(fn (Get $get): bool => in_array($get('kind'), [IssuedDocument::RelievingLetter, IssuedDocument::ExperienceLetter], true)),
            ])
            ->action(function (array $data, Action $action): void {
                $case = $this->theCase();
                $upload = Arr::first(Arr::wrap($data['certificate'] ?? null));

                try {
                    $issued = (new DocumentLinks)->issueAfterClose(
                        $case,
                        (string) $data['kind'],
                        $upload instanceof TemporaryUploadedFile ? (string) $upload->get() : null,
                        auth()->user(),
                    );
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('Nothing was issued')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                // The documents and what was sent below were read before this one existed.
                $case->unsetRelation('issuedDocuments');
                $case->unsetRelation('messagesSent');

                // With no personal email nothing went: the issuer is told here, and nobody is
                // emailed (module 10.2, D3). Pointed at the button only when they have it, and
                // told that any link already out, one sent on WhatsApp included, has stopped (step 4).
                $case->whereToReachThem() === null
                    ? Notification::make()
                        ->success()
                        ->title('The '.strtolower($issued->name()).' was issued to '.$case->subject?->name)
                        ->body((new DocumentLinks)->mayGoThroughWithThem($case, auth()->user())
                            ? 'They have no personal email: go through it with them from "Their documents" above. Any earlier link to their documents has stopped.'
                            : 'They have no personal email, and you may not open all their documents: ask somebody who may to go through them at the desk. Any earlier link to their documents has stopped.')
                        ->send()
                    : Notification::make()
                        ->success()
                        ->title('The '.strtolower($issued->name()).' is on its way to '.$case->subject?->name)
                        ->body('A fresh link went to their personal email address. How it went shows below under what we sent.')
                        ->send();
            });
    }

    /**
     * Each document this person may issue here, by name: only once the leaver has left by the
     * exit, never one withdrawn or turned down, and only what they may open themselves (P16).
     *
     * @return array<string, string>
     */
    private function documentsTheyMayIssue(): array
    {
        $case = $this->theCase();
        $person = auth()->user();

        if (! $person instanceof User || $person->cannot('issueAfterClose', $case) || ! DocumentLinks::theyLeftBy($case)) {
            return [];
        }

        return collect(DocumentLinks::IssuedAfterClose)
            ->filter(fn (string $kind): bool => $person->can(IssuedDocument::openedByOf($kind), $case))
            ->mapWithKeys(fn (string $kind): array => [$kind => IssuedDocument::nameOf($kind)])
            ->all();
    }

    /** Private, as every question this page asks: a public method is one the browser may call. */
    private function documentsWaitingThatTheyMayOpen(): bool
    {
        $case = $this->theCase();
        $reader = auth()->user();

        // Never on a cancelled onboarding, whose link no longer opens (P24).
        return $case->cancelled_at === null
            && $case->issuedDocuments->contains(fn (IssuedDocument $document): bool => $document->waitsOnTheirLink()
                && ($reader?->can($document->openedBy(), $case) ?? false));
    }

    /**
     * Open the own page of a candidate or leaver with no email to fill in with them at the desk
     * (module 10.2, P4), for whoever {@see StepLink::mayFillIn()} allows: the step's link, made on the press and sent
     * nowhere (D1). It opens from the notice, in a new tab, so this page stays where it is, and
     * the case's history names who opened it. The link asks again who may, on the press.
     *
     * ponytail: the first such step waiting. A process with two of the person's own steps side
     * by side offers the second once the first is answered.
     */
    private function fillInWithThem(): Action
    {
        return Action::make('fillInWithThem')
            ->label('Fill in with them')
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (): bool => $this->stepToFillInWithThem() !== null)
            ->action(function (Action $action): void {
                $case = $this->theCase();
                $step = $this->stepToFillInWithThem();

                try {
                    $address = (new StepLink)->fillInWithThem($case, (int) $step?->step->sequence, auth()->user());
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('Their page was not opened')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                // The story below is read off the case's rows, loaded before this one existed.
                $case->refresh();

                Notification::make()
                    ->success()
                    ->persistent()
                    ->title($case->personName().'\'s page is ready')
                    ->body('Open it to go through "'.$step->step->name.'" with them. It works for the next '
                        .StepLink::LastsHours.' hours, and the case\'s history names you as having opened it.')
                    ->actions([
                        Action::make('openTheirPage')
                            ->label('Open their page')
                            ->button()
                            ->url($address, shouldOpenInNewTab: true),
                    ])
                    ->send();
            });
    }

    /**
     * Open the documents page of somebody with no personal email to go through with them at the
     * desk (module 10.2, D2), for whoever {@see DocumentLinks::mayGoThroughWithThem()} allows:
     * every document on it one they may open. Made on the press and sent nowhere; it opens from
     * the notice in a new tab, as "Fill in with them" does. Open or closed, as "Send a fresh
     * link" is, since an exit closes as its letters are issued.
     */
    private function goThroughTheirDocuments(): Action
    {
        return Action::make('goThroughTheirDocuments')
            ->label('Go through them with them')
            ->icon('heroicon-o-document-check')
            ->visible(fn (): bool => auth()->user() instanceof User && (new DocumentLinks)->mayGoThroughWithThem($this->theCase(), auth()->user()))
            ->action(function (Action $action): void {
                $case = $this->theCase();

                try {
                    $address = (new DocumentLinks)->goThroughWithThem($case, auth()->user());
                } catch (ProcessRefused $refused) {
                    Notification::make()
                        ->danger()
                        ->title('Their documents were not opened')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->persistent()
                    ->title($case->personName().'\'s documents are ready')
                    ->body('Open them to go through each one with them. The page works for the next '
                        .StepLink::LastsHours.' hours, and their answers are recorded as given with you.')
                    ->actions([
                        Action::make('openTheirDocuments')
                            ->label('Open their documents')
                            ->button()
                            ->url($address, shouldOpenInNewTab: true),
                    ])
                    ->send();
            });
    }

    /**
     * Send the step "Fill in with them" opens to their phone instead, written into WhatsApp on this
     * person's own device (module 10.2, P5), for whoever may press that and only with a number
     * WhatsApp can open. Made on the press; WhatsApp opens from the notice, in a new tab.
     */
    private function sendOnWhatsApp(): Action
    {
        return Action::make('sendOnWhatsApp')
            ->label('Send on WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->visible(fn (): bool => $this->stepToFillInWithThem() !== null && $this->theCase()->whatsAppNumber() !== null)
            ->action(function (Action $action): void {
                $case = $this->theCase();

                try {
                    $opensWhatsApp = (new StepLink)->sendOnWhatsApp($case, (int) $this->stepToFillInWithThem()?->step->sequence, auth()->user());
                } catch (ProcessRefused $refused) {
                    Notification::make()->danger()->title('Their link was not made')->body($refused->getMessage())->send();

                    $action->halt();

                    return;
                }

                $case->refresh();
                $this->whatsAppIsReady($case, $opensWhatsApp);
            });
    }

    /**
     * Send the documents page "Go through them with them" opens to their phone
     * instead, written into WhatsApp on this person's own device (module 10.2 step 4, D1), for
     * whoever may press that and only with a number WhatsApp can open.
     */
    private function sendTheirDocumentsOnWhatsApp(): Action
    {
        return Action::make('sendTheirDocumentsOnWhatsApp')
            ->label('Send them on WhatsApp')
            ->icon('heroicon-o-chat-bubble-left-ellipsis')
            ->visible(fn (): bool => auth()->user() instanceof User
                && $this->theCase()->whatsAppNumber() !== null
                && (new DocumentLinks)->mayGoThroughWithThem($this->theCase(), auth()->user()))
            ->action(function (Action $action): void {
                $case = $this->theCase();

                try {
                    $opensWhatsApp = (new DocumentLinks)->sendOnWhatsApp($case, auth()->user());
                } catch (ProcessRefused $refused) {
                    Notification::make()->danger()->title('Their link was not made')->body($refused->getMessage())->send();

                    $action->halt();

                    return;
                }

                $this->whatsAppIsReady($case, $opensWhatsApp);
            });
    }

    /**
     * The notice WhatsApp opens from, naming the number in full so a wrong one is seen before it
     * is sent (step 4, D2). Nothing has gone yet: HR presses send in WhatsApp.
     */
    private function whatsAppIsReady(ProcessCase $case, string $opensWhatsApp): void
    {
        Notification::make()
            ->success()
            ->persistent()
            ->title('A link for '.$case->personName().' is ready to send')
            ->body('WhatsApp opens with the message to +'.$case->whatsAppNumber().' written in. Check the number, then press send there. '
                .'The link works for the next '.StepLink::LastsHours.' hours, and this page names you as having opened WhatsApp to send it.')
            ->actions([
                Action::make('openWhatsApp')
                    ->label('Open WhatsApp')
                    ->button()
                    ->url($opensWhatsApp, shouldOpenInNewTab: true),
            ])
            ->send();
    }

    /**
     * The step waiting to be filled in with the person at this person's desk, if they may.
     *
     * Private, as the list below is: a public method on a page is one the browser may call.
     */
    private function stepToFillInWithThem(): ?AvailableStep
    {
        $case = $this->theCase();
        $person = auth()->user();

        if (! $person instanceof User || $case->state !== ProcessCase::Open) {
            return null;
        }

        $links = new StepLink;

        return (new AvailableSteps)->for($case)
            ->first(fn (AvailableStep $waiting): bool => $links->mayFillIn($case, $waiting->step, $person));
    }

    /**
     * Settle who takes on the work of the person this case is about.
     *
     * **It lives on the exit rather than on a form of its own**, because there is no
     * handover without a departure behind it: the record reads who is leaving off the case,
     * so the two can never disagree about whose work is moving. Workday reaches the same
     * shape from the other direction, settling a leaver's pending work as a step inside its
     * own termination process.
     *
     * **What would move is on screen before anybody confirms.** Reassigning approvals while
     * quietly rewriting the org chart is not acceptable; doing it deliberately with the
     * consequences in front of the person confirming is exactly right, because it is the one
     * moment the company knows it is happening.
     *
     * Hidden once it has been settled. A second attempt is refused by the record with a
     * sentence naming who holds the work now, and offering a control that can only be
     * refused is how a screen teaches somebody not to trust it.
     */
    private function handOverTheirWork(): Action
    {
        return Action::make('handOverTheirWork')
            ->label('Hand over their work')
            ->icon('heroicon-o-arrows-right-left')
            ->color('danger')
            ->visible(fn (): bool => $this->mayBeSettledHere())
            ->modalHeading(fn (): string => 'Hand over '.$this->leaver()?->name.'\'s work')
            ->modalDescription(fn (): string => $this->whatWouldMove())
            ->modalSubmitActionLabel('Hand it over')
            ->schema([
                Select::make('successor')
                    ->label('Who takes it on')
                    ->options(fn (): array => $this->whoCouldTakeItOn())
                    ->searchable()
                    ->required()
                    ->validationMessages([
                        'required' => 'Choose who takes this work on.',
                    ]),

                DatePicker::make('effective_at')
                    ->label('From which day')
                    // Today on the reader's calendar, not UTC's: at half past one in the
                    // morning in India, UTC's today is still yesterday.
                    ->default(fn (): string => today(FilamentTimezone::get())->toDateString())
                    ->required()
                    ->helperText('Usually the day after their last working day. Everybody who reported to them gets a new dated row starting on this date, and their old one keeps its end date.')
                    ->validationMessages([
                        'required' => 'Say which day the handover takes effect.',
                    ]),
            ])
            ->action(function (array $data, Action $action): void {
                /** @var ProcessCase $case */
                $case = $this->getRecord();

                $successor = User::query()->find($data['successor']);

                if (! $successor instanceof User) {
                    // The picker only ever offers people who work here, and what comes
                    // back is checked against that list before it reaches this, so nothing
                    // on the screen can get here today and there is no test that could.
                    // It is said rather than passed over anyway: the control closing with
                    // nothing on the screen looks exactly like a handover that worked, on
                    // the one action in the product that cannot be undone.
                    Notification::make()
                        ->danger()
                        ->title('This work cannot be handed over')
                        ->body('That person is no longer somebody the work can pass to. Choose somebody else.')
                        ->send();

                    $action->halt();

                    return;
                }

                try {
                    $moved = Succession::handOver($case, $successor, auth()->user(), $data['effective_at']);
                } catch (ProcessRefused $refused) {
                    // Every one of these already reads as a sentence written for a client,
                    // so it is said as it stands rather than translated a second time —
                    // unlike the cover screen's one refusal, whose sentence named a process
                    // by a permanent name no client ever sees.
                    Notification::make()
                        ->danger()
                        ->title('This work cannot be handed over')
                        ->body($refused->getMessage())
                        ->send();

                    $action->halt();

                    return;
                }

                // The page reads the handover off the case's own trail, and the copy of the
                // case it is holding was loaded before that line existed.
                $case->refresh();

                Notification::make()
                    ->success()
                    ->title($successor->name.' has taken the work on')
                    ->body('From '.$moved->effective_at->format('j F Y').'. Everything that moved is recorded on this case and on each case whose step changed hands.')
                    ->send();
            });
    }

    /**
     * Whether this case is one a handover can be settled from, and by this person.
     *
     * Asked of the policy, which wants the action over the whole client company for the
     * same reason cover does: the grants being moved can cover the whole company
     * themselves, so somebody responsible for one branch would otherwise inherit the
     * finance head's company-wide role by settling her exit.
     */
    private function mayBeSettledHere(): bool
    {
        /** @var ProcessCase $case */
        $case = $this->getRecord();

        return (new CaseHistory)->handoverSettled($case) === null
            && (auth()->user()?->can('settleHandover', $case) ?? false);
    }

    private function leaver(): ?User
    {
        /** @var ProcessCase $case */
        $case = $this->getRecord();

        return $case->subject;
    }

    /**
     * Everybody who could take the work on, which is everybody still working here bar the
     * person leaving.
     *
     * The person confirming is deliberately still on the list even though the record
     * refuses them: "you cannot be the one confirming that the work passes to you" is a
     * thing an HR person will genuinely try, and a sentence saying so teaches the rule
     * where a missing name teaches nothing.
     *
     * @return array<int, string>
     */
    private function whoCouldTakeItOn(): array
    {
        $leaver = (int) ($this->leaver()?->getKey() ?? 0);

        $everybody = User::everybodyHere();

        unset($everybody[$leaver]);

        return $everybody;
    }

    /**
     * The sentence above the confirm button: what moves, counted now.
     *
     * It counts what the handover moves, the steps the leaver picked up or put on hold, read
     * off the rows, so that figure is the same before and after their sign-in goes off. Approvals
     * nobody has started are not counted: they follow the roles and the team, and the
     * sentence says so in words.
     *
     * **Private, and it has to stay private.** Every public method a Filament page declares
     * is one the browser may call by name and read the answer to, so this being public
     * handed the roles somebody holds, the size of their team and the work waiting on them
     * to anybody who could open their exit — the roles screen asks for a grant before it
     * shows any of that. A test reads the sentence off the mounted control instead, which
     * is the sentence a person is actually shown rather than merely the one this returns.
     */
    private function whatWouldMove(): string
    {
        $leaver = $this->leaver();

        if (! $leaver instanceof User) {
            return '';
        }

        $moving = Succession::whatWouldMove($leaver);

        $roles = $moving['roles'] === []
            ? 'no roles'
            : 'these roles: '.implode(', ', $moving['roles']);

        return 'Whoever takes this on inherits '
            .$moving['steps_picked_up'].' '.($moving['steps_picked_up'] === 1 ? 'step' : 'steps')
            .' '.$leaver->name.' picked up or put on hold, '
            .$moving['direct_reports'].' '.($moving['direct_reports'] === 1 ? 'person' : 'people')
            .' reporting to them, and '.$roles.'. '
            .($moving['steps_going_back'] > 0
                ? $moving['steps_going_back'].' '.($moving['steps_going_back'] === 1 ? 'step' : 'steps').' '.$leaver->name
                    .' picked up while covering for a colleague '.($moving['steps_going_back'] === 1 ? 'goes' : 'go').' back to whoever they were covering for. '
                : '')
            .'Approvals nobody has started yet go with the roles and the team, and any that name '.$leaver->name
            .' personally go to their manager once they can no longer sign in. '
            .($moving['stand_in'] ? 'They also become the one who picks up a step nobody holds. ' : '')
            .'It happens in one go and there is no undo. What '.$leaver->name
            .' has already answered stays recorded in their name.';
    }
}

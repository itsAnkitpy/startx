<?php

namespace App\Process;

use App\Models\CaseEvent;
use App\Models\CaseStep;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Succession;
use App\Models\User;
use App\Notifications\Chasing;
use Carbon\CarbonImmutable;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Collection;

/**
 * What actually happened on a case, in the words somebody reading it a year later needs.
 *
 * The queue screen answers "what is waiting on me", and that was the only question the
 * product could answer until this existed. It cannot show the failure the publishing
 * check exists to prevent, because that failure is an absence: a step that never opened
 * is missing from a list that only ever holds steps that did. So an exit could reach the
 * end with an approval never given and every screen would look exactly as it does when
 * the approval was given properly.
 *
 * This is where that is visible. The steps are read from the frozen version the case
 * opened on rather than from what was done, so a step nobody ever touched still has a
 * line — named, in the position it should have been in, on the case that closed without
 * it.
 *
 * **The red mark has to mean something, so it is spent carefully.** A rejected exit, a
 * withdrawn one and a step that only applies to some exits all leave steps with no row
 * behind them, and not one of them is a failure. Marking those red would spend the mark
 * on ordinary Tuesdays and leave nothing to say with when the real thing happens.
 *
 * Read-only, and asked by both halves of the Cases screen — the list, which needs a
 * heading and a state per row, and the case's own page, which needs the whole story. It
 * sits here beside the engine rather than on either of them because a screen working any
 * of this out for itself is a screen that comes to disagree with the queue about the same
 * case.
 */
class CaseHistory
{
    /**
     * How each outcome reads on the case, in the words of what was actually done rather
     * than the word stored against it. The two hold resolutions are here because a case
     * that ended in an argument has to say so a year later.
     */
    private const Said = [
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'held' => 'Put on hold',
        'sent_back' => 'Sent back',
        'closed_disputed' => 'Closed with the disagreement on the record',
        'force_closed' => 'Closed over the hold',
    ];

    /**
     * How much of an answer fits in a heading before it stops being one. A client's own
     * form decides what identifies a request, and a client is free to open theirs with a
     * paragraph — half a paragraph is not a heading, so a long answer is passed over
     * rather than cut short.
     */
    private const HeadingRoom = 40;

    /**
     * Whether each version already read would be refused if it were made live today,
     * remembered for the life of the request. A client's cases run on a handful of
     * versions between them, so this is asked once each however long the list is.
     *
     * @var array<int, bool>
     */
    private array $versionIsFlawed = [];

    /**
     * The steps that are somebody's turn right now, by case.
     *
     * @var array<int, Collection<int, AvailableStep>>
     */
    private array $openNow = [];

    /**
     * The handover settled inside each case already read, because the case's own page asks
     * for it five times in one draw: once to decide whether the section is there at all,
     * and once for each figure in it.
     *
     * @var array<int, array{to: string, on: string, moved: array{approvals: int, roles: int, reporting_lines: int, stand_in: bool}}|null>
     */
    private array $handovers = [];

    /**
     * Every step of the version this case opened on, and what happened at it.
     *
     * A step can come round more than once — sent back and answered again, or held and
     * then cleared — and the row the engine keeps is one per step, so the line above can
     * only ever say what happened last. What came before it is under `earlier`, read from
     * the case's own trail, which is where every pass survives.
     *
     * @return list<array{sequence: int, name: string, said: string, tone: string, earlier: list<string>}>
     */
    public function stepByStep(ProcessCase $case): array
    {
        // A hold nobody has is still on hold, so its row stands for the step.
        $done = $case->liveSteps->concat($case->holdsPutDown)->keyBy('sequence');
        $running = $case->state === ProcessCase::Open;

        // Which of its steps are somebody's turn right now. A step is not waiting merely
        // because somebody has started it — an approval nobody has opened yet is still
        // waiting — so this is asked of the engine rather than read off the rows, which
        // is what the rows cannot tell us. A case that has ended has none.
        $open = $this->openRightNow($case);

        // The furthest group a case that has ended actually got to. Rows are the right
        // evidence there and the only evidence: nothing is anybody's turn any more, and
        // this is what separates a step the ending cut short from one the process
        // deliberately skipped.
        $reached = (int) $case->template->steps
            ->filter(fn (ProcessStep $step): bool => $done->has($step->sequence))
            ->max('group_no');

        // Whether the case stopped early. A rejection ends the exit at the step that
        // rejected it and a withdrawal ends it wherever it had got to, so nothing from
        // there on was ever due — saying it never happened would blame the process for
        // doing exactly what it was told.
        $stopped = $case->state === ProcessCase::Cancelled
            || $done->contains(fn (CaseStep $row): bool => $row->outcome === 'rejected');

        return $case->template->steps
            ->map(function (ProcessStep $step) use ($case, $done, $open, $reached, $running, $stopped): array {
                $row = $done[$step->sequence] ?? null;

                // A link nobody answered, for a step a correction then made unneeded. Its row
                // stays behind, and the step was skipped like any other.
                if ($row?->acted_at === null && $row?->assignee_id === null && ! $stopped && ! in_array((int) $step->sequence, $open, true)) {
                    $row = null;
                }

                if ($row !== null) {
                    // A step that sent the case back is the one row that stops describing
                    // where the case is. Once the correction has come forward past it, it
                    // is somebody's turn again — and a line still reading "sent back" says
                    // the request is with the person who raised it when it is not.
                    $backWithThem = $row->outcome === 'sent_back'
                        && in_array((int) $step->sequence, $open, true);

                    return [
                        'sequence' => $step->sequence,
                        'name' => $step->name,
                        'said' => $this->whatWasDone($case, $row, $step)
                            .($backWithThem ? ' Waiting on somebody to answer it again.' : '')
                            .$this->whenItIsDue($case, $step),
                        'tone' => $row->acted_at === null || $backWithThem ? 'waiting' : 'done',
                        'earlier' => $this->earlierPassesAt($case, $step, $row->acted_at !== null),
                    ];
                }

                $why = $this->whyThereIsNoRow($case, $step, $open, $reached, $running, $stopped);

                return [
                    'sequence' => $step->sequence,
                    'name' => $step->name,
                    'said' => $why['said'].$this->whenItIsDue($case, $step),
                    'tone' => $why['tone'],
                    'earlier' => $this->earlierPassesAt($case, $step, false),
                ];
            })
            ->all();
    }

    /**
     * What an open case is waiting on, one line a step: the step, then what the case's own
     * page says about it (module 13).
     *
     * A step nobody has opened gets the people it is waiting on instead of the page's
     * "Waiting on somebody to answer it", because who is holding the exit up is the question
     * the "Exits by deadline" tab exists to answer. They are the people its Chase reaches.
     * A held step keeps the page's line, which carries who held it and why, and one nobody
     * has any more says who can end it now as well.
     *
     * ponytail: worked out a case at a time, a few reads per waiting step, on a page of
     * open exits. Read the page's cases together through AvailableSteps::forAll() the day
     * a client's tab is measured slow.
     *
     * @return list<string>
     */
    public function waitingOn(ProcessCase $case): array
    {
        $said = collect($this->stepByStep($case))->pluck('said', 'sequence');
        $chasing = new Chasing;
        $link = new StepLink;
        $resolver = new AssigneeResolver;

        return $this->waitingNow($case)
            ->map(function (AvailableStep $waiting) use ($said, $chasing, $link, $resolver, $case): string {
                $nobodyHasIt = $waiting->attempt === null && ! $link->waitsToBeFilledIn($case, $waiting->step);
                // The leaver's own step names the leaver, as Chase does, whose link was never sent.
                $names = match (true) {
                    ! $nobodyHasIt => collect(),
                    $resolver->isForSomebodyWithNoAccount($waiting->step) => collect([$case->personName()])->filter(),
                    default => $chasing->holdersToday($waiting)->pluck('name'),
                };

                $waitingOn = $names->isEmpty() ? '' : ' Waiting on '.$names->join(', ', ' and ').'.';

                return $waiting->step->name.': '.match (true) {
                    ! $nobodyHasIt || $waiting->isOnHold() => $said[$waiting->step->sequence].$waitingOn,
                    default => 'Not opened yet.'.$waitingOn.$this->whenItIsDue($case, $waiting->step),
                };
            })
            ->values()
            ->all();
    }

    /**
     * How many of this case's steps nobody was ever asked for.
     *
     * The one mark the list carries, because it is the whole reason the screen exists and
     * a client should not have to open two hundred cases to find the one that finished
     * without an approval.
     *
     * A case still running has none by definition — a step nobody has reached yet has not
     * been missed — and answering that before anything else is what keeps this affordable
     * on a page of rows: only a case that has ended reads its own steps at all, and it
     * reads them from what the list has already loaded.
     */
    public function stepsNobodyWasAskedFor(ProcessCase $case): int
    {
        if ($case->state === ProcessCase::Open) {
            return 0;
        }

        return count(array_filter(
            $this->stepByStep($case),
            fn (array $step): bool => $step['tone'] === 'missed',
        ));
    }

    /** What the case itself is, in one word. */
    public function stateOf(ProcessCase $case): string
    {
        return match ($case->state) {
            ProcessCase::Closed => 'Finished',
            ProcessCase::Cancelled => 'Cancelled',
            default => 'Running',
        };
    }

    /**
     * Whose case it is, or — where it is about nobody — what it asked for.
     *
     * A hiring request is about a vacancy, so there is no name to head it with and every
     * one of them read "Hiring request". On the screen of somebody who sees the whole
     * company that was eight identical headings with nothing to tell them apart.
     *
     * What it says instead is the first two things the client's own form asks, in the
     * client's own order, because whoever wrote the form put the question that identifies
     * a request at the top of it. Nothing here names a process or a question, which is
     * what keeps it true of a budget request or anything else a client builds about
     * nobody.
     *
     * The case's number is not in here any more: the list puts it in its own column and
     * the case's own page puts it in the title, so repeating it inside the heading printed
     * it twice on the same line.
     */
    public function whatItIsAbout(ProcessCase $case): string
    {
        $subject = $case->subject;

        if ($subject instanceof User) {
            return $subject->name."'s ".$case->template->name;
        }

        // A candidate has a name before they have an account, typed when it was started.
        $candidate = $case->candidateName();

        if ($candidate !== null) {
            return $candidate."'s ".$case->template->name;
        }

        $asked = collect((new SubjectPanel)->of($case)['facts'])
            ->filter(fn (string $answer): bool => mb_strlen($answer) <= self::HeadingRoom)
            ->take(2);

        return $asked->isEmpty() ? $case->template->name : $asked->implode(' · ');
    }

    /**
     * The handover settled inside this case, if one was — what moved, to whom, and when.
     *
     * Only ever on an exit, because a handover is settled inside the case about the person
     * leaving. Read off the case's own trail rather than from the handover record, so the
     * page says what was done on the day rather than what is true now.
     *
     * @return array{to: string, on: string, moved: array{approvals: int, roles: int, reporting_lines: int, stand_in: bool}}|null
     */
    public function handoverSettled(ProcessCase $case): ?array
    {
        $key = (int) $case->getKey();

        if (array_key_exists($key, $this->handovers)) {
            return $this->handovers[$key];
        }

        $settled = $case->events->last(
            fn (CaseEvent $event): bool => $event->type === Succession::HandoverSettledEvent
        );

        if ($settled === null) {
            return $this->handovers[$key] = null;
        }

        $said = (array) $settled->payload;

        return $this->handovers[$key] = [
            'to' => (string) (((array) ($said['to'] ?? []))['name'] ?? 'somebody'),
            'on' => (string) ($said['effective_at'] ?? ''),
            'moved' => [
                'approvals' => (int) (((array) ($said['moved'] ?? []))['approvals'] ?? 0),
                'handed_back' => (int) (((array) ($said['moved'] ?? []))['handed_back'] ?? 0),
                'roles' => (int) (((array) ($said['moved'] ?? []))['roles'] ?? 0),
                'reporting_lines' => (int) (((array) ($said['moved'] ?? []))['reporting_lines'] ?? 0),
                'stand_in' => (bool) (((array) ($said['moved'] ?? []))['stand_in'] ?? false),
            ],
        ];
    }

    /**
     * When the leaver's sign-in goes off, or went off, for the exit's page (module 07 step
     * 5). Nothing on a withdrawn exit or one a colleague turned down, where nobody is
     * leaving, unless sign-in had already gone off.
     *
     * Read off the exit's own history rather than the account alone, because an account can
     * be off for other reasons and turned back on by hand. A last working day moved later
     * after it went off says so, since the pass never turns anybody back on.
     */
    public function signIn(ProcessCase $case): ?string
    {
        if ($case->statutory_from === null || $case->cancelled_at !== null || ! $case->subject instanceof User) {
            return null;
        }

        // Nothing to switch off for somebody with no work email (module 10.2, P1).
        if ($case->subject->work_email === null) {
            return 'Does not sign in';
        }

        $lastDay = $case->statutory_from->format('j F Y');
        $wentOff = $case->events->last(fn (CaseEvent $event): bool => $event->type === CaseEngine::SignInSwitchedOffEvent);
        $wentOffAfter = $wentOff === null ? null : (string) (((array) $wentOff->payload)['last_working_day'] ?? '');

        if ($wentOffAfter === $case->statutory_from->toDateString()) {
            return "Switched off at the end of {$lastDay}".($case->subject->active ? ', and turned back on since' : '');
        }

        if ($wentOffAfter !== null && $wentOffAfter < $case->statutory_from->toDateString() && ! $case->subject->active) {
            return 'Switched off at the end of '.CarbonImmutable::parse($wentOffAfter)->format('j F Y')
                .", before the last working day moved to {$lastDay}. Turn it back on from the people screen if they are still working.";
        }

        // Turned down by somebody signed in, so nobody is leaving and the pass never comes:
        // the rule in CaseEngine::exitsThatMayOweASwitchOff(), read off the loaded history.
        $turnedDown = $case->events->contains(fn (CaseEvent $event): bool => $event->type === 'case_closed'
            && (((array) $event->payload)['because'] ?? null) === 'rejected'
            && $event->actor_id !== null);

        if ($turnedDown) {
            return null;
        }

        // HR switched it off by hand before the day, so "switches off once" would be untrue.
        if (! $case->subject->active) {
            return 'Already switched off';
        }

        return "Switches off once {$lastDay} has ended";
    }

    /**
     * What was changed on the case itself rather than at one of its steps, oldest first: a
     * moved last working day, a corrected way of leaving, a withdrawal, each with who, when
     * and why, the leaver's sign-in going off after their last day, and a new employee's account
     * being created. Read off the case's own trail, so the page says what was done on the day.
     *
     * @return list<string>
     */
    public function changesSinceItOpened(ProcessCase $case): array
    {
        return $case->events
            ->whereIn('type', ['case_amended', 'case_cancelled', CaseEngine::JoiningDateChangedEvent, CaseEngine::SignInSwitchedOffEvent, NewEmployee::CreatedEvent])
            ->map(function (CaseEvent $event) use ($case): string {
                $said = (array) $event->payload;

                // The onboarding's last step (module 10 step 4): where the password link went,
                // since the email itself is never kept on the list of what was sent.
                if ($event->type === NewEmployee::CreatedEvent) {
                    return 'Account created for '.$said['name'].', employee code '.$said['employee_code'].', by '
                        .($event->actor?->name ?? 'somebody').' on '
                        .$event->created_at->timezone(FilamentTimezone::get())->format('j F Y')
                        .(($said['work_email'] ?? null) === null
                            ? '. No sign-in: no work email given.'
                            : '. A link to set their password went to '.$said['work_email'].'.');
                }

                if ($event->type === CaseEngine::SignInSwitchedOffEvent) {
                    $handedBack = (int) ($said['handed_back'] ?? 0);

                    return 'Sign-in switched off at the end of the last working day, '
                        .CarbonImmutable::parse((string) $said['last_working_day'])->format('j F Y').'.'
                        .match ($handedBack) {
                            0 => '',
                            1 => ' 1 step they had picked up while covering for somebody went back to whoever they covered for.',
                            default => " {$handedBack} steps they had picked up while covering for somebody went back to whoever they covered for.",
                        };
                }

                $byAndWhen = ' by '.($event->actor?->name ?? 'somebody').' on '
                    .$event->created_at->timezone(FilamentTimezone::get())->format('j F Y').'.';
                $why = trim((string) ($said['reason'] ?? '')) === '' ? '' : ' Why: '.$said['reason'];

                // An onboarding is cancelled, as its button says (P24); an exit is withdrawn.
                if ($event->type === 'case_cancelled') {
                    return ($case->template->key === Onboarding::Process ? 'Cancelled' : 'Withdrawn').$byAndWhen.$why;
                }

                $date = fn (?string $day): string => $day === null ? 'no date' : CarbonImmutable::parse($day)->format('j F Y');

                if ($event->type === CaseEngine::JoiningDateChangedEvent) {
                    return 'Joining date changed from '.$date($said['was']).' to '.$date($said['now']).$byAndWhen.$why;
                }

                $ending = fn (?string $way): string => ProcessCase::WaysEmploymentEnds[$way] ?? 'not recorded';
                $from = (array) ($said['counted_from'] ?? []);
                $endedBy = (array) ($said['employment_ended_by'] ?? []);

                $what = array_filter([
                    ($from['was'] ?? null) !== ($from['now'] ?? null)
                        ? 'last working day moved from '.$date($from['was'] ?? null).' to '.$date($from['now'] ?? null)
                        : null,
                    array_key_exists('now', $endedBy) && $endedBy['was'] !== $endedBy['now']
                        ? 'how their employment ends changed from '.$ending($endedBy['was']).' to '.$ending($endedBy['now'])
                        : null,
                ]);

                return ucfirst(implode(', and ', $what)).$byAndWhen.$why;
            })
            ->values()
            ->all();
    }

    /**
     * When a step waiting right now is due, as a sentence to end its line with, or nothing. Its
     * own time limit, which is not the case's legal deadline.
     */
    private function whenItIsDue(ProcessCase $case, ProcessStep $step): string
    {
        $waiting = $this->waitingNow($case)->first(fn (AvailableStep $waiting): bool => $waiting->step->is($step));

        return $waiting?->dueAt === null ? '' : ($waiting->escalationOwed ? ' It was due by ' : ' Due by ')
            .$waiting->dueAt->setTimezone(FilamentTimezone::get())->format('j F Y, g:i a').'.';
    }

    /** @return list<int> */
    private function openRightNow(ProcessCase $case): array
    {
        return $this->waitingNow($case)
            ->map(fn (AvailableStep $waiting): int => (int) $waiting->step->sequence)
            ->values()
            ->all();
    }

    /** @return Collection<int, AvailableStep> */
    private function waitingNow(ProcessCase $case): Collection
    {
        if ($case->state !== ProcessCase::Open) {
            return collect();
        }

        return $this->openNow[(int) $case->getKey()] ??= (new AvailableSteps)->for($case);
    }

    /**
     * Why a step has no row at all, which is the only place on this page a failure can
     * be read — and the only place it can be cried wrongly.
     *
     * Four different things leave a step with no row and they have to be told apart. It
     * has not come round yet. Somebody else in its own group is holding it up. The exit
     * was rejected or withdrawn before it was ever due. Or its own condition said no —
     * and that last one is the failure, but only sometimes, because a step that opens on
     * some exits and not others is very often exactly what the client meant.
     *
     * @param  list<int>  $open
     * @return array{said: string, tone: string}
     */
    private function whyThereIsNoRow(
        ProcessCase $case,
        ProcessStep $step,
        array $open,
        int $reached,
        bool $running,
        bool $stopped,
    ): array {
        if ($stopped && $step->group_no >= $reached) {
            return [
                'said' => 'The case ended before this came round.',
                'tone' => 'stopped',
            ];
        }

        // Somebody's turn this minute, and nobody has opened it yet. Said before anything
        // else, because a step waiting on a person is the one thing on this page somebody
        // can act on — and calling it "not yet" is what made a live approval read as a
        // case that had stalled.
        if ($running && in_array((int) $step->sequence, $open, true)) {
            return [
                // A candidate or leaver with no email answers at HR's desk (module 10.2, P4).
                'said' => (new StepLink)->waitsToBeFilledIn($case, $step)
                    ? 'Waiting to be filled in with '.$case->personName().', who has no personal email.'
                    : 'Waiting on somebody to answer it.',
                'tone' => 'later',
            ];
        }

        // Every step waiting now is in one group. One in it or before it that is neither waiting
        // nor answered has been skipped, and only one behind it is still to come.
        $now = $case->template->steps->whereIn('sequence', $open)->min('group_no');

        if ($running && ($now === null || $step->group_no > $now)) {
            return [
                'said' => 'Not yet. It opens when the steps in front of it are done.',
                'tone' => 'later',
            ];
        }

        // Its condition said no, so the engine never wanted it. Whether that is what the
        // client meant is not something one case can answer — the version it ran on is
        // what knows, and the check that runs when a process goes live is what reads it.
        return $this->versionIsFlawed($case->template)
            ? [
                'said' => 'Never happened. Nobody was ever asked, and the case carried on without it.',
                'tone' => 'missed',
            ]
            : [
                'said' => 'Not needed this time. It only opens in some cases, and this was not one.',
                'tone' => 'skipped',
            ];
    }

    /**
     * Whether the version this case runs on would be refused if it were made live today.
     *
     * This is what separates a step the client meant to skip from one nobody could ever
     * have been asked. A skipped step looks identical either way from the case: the
     * condition was not met, so the engine did not want the step. The difference is
     * whether that condition could ever have been met at all, and the check that runs
     * when a process goes live is the one thing that knows — so it is asked, rather than
     * a second copy of its rules being written here to drift away from it.
     */
    private function versionIsFlawed(ProcessTemplate $version): bool
    {
        return $this->versionIsFlawed[$version->getKey()]
            ??= (new PublishCheck($version))->problems() !== [];
    }

    /** Who did what, and when, in the words somebody reading the case a year later needs. */
    private function whatWasDone(ProcessCase $case, CaseStep $row, ProcessStep $step): string
    {
        $who = $row->assignee?->name
            ?? ((array) $row->external_assignee)['name']
            ?? 'somebody';

        if ($row->acted_at === null) {
            // A step nobody here answers is held by an address rather than by an account:
            // the leaver confirming their own handover has no login and answers through a
            // link. Saying it was "picked up" put the case on their desk, when in truth
            // nothing has happened since the link was sent.
            // One sent on WhatsApp says only that WhatsApp was opened to send it (module 10.2, P5).
            $held = (array) $row->external_assignee;
            $filledInBy = $held['filled_in_by'] ?? null;
            $sentOnWhatsAppBy = $held['sent_on_whatsapp_by'] ?? null;

            return match (true) {
                $row->assignee_id !== null => "Picked up by {$who}, not yet answered.",
                $filledInBy !== null => "Opened by {$filledInBy} to fill in with {$who}. Not answered yet.",
                $sentOnWhatsAppBy !== null => "{$sentOnWhatsAppBy} opened WhatsApp to send it to {$who} at {$held['phone']}. Not answered yet.",
                default => "Sent to {$who} to answer through a link. Not answered yet.",
            };
        }

        $said = $this->said($step, (string) $row->outcome);

        $acted = $case->events
            ->where('type', 'step_acted')
            ->last(fn (CaseEvent $event): bool => $this->isAbout($event, $row->sequence));

        $trail = $acted === null ? [] : (array) $acted->payload;

        // A helpdesk closing the ticket approves the row of whoever had picked the step up, and
        // the helpdesk is who answered (module 11 step 3).
        if (isset($trail['answered_by']['connection'])) {
            $who = (string) $trail['answered_by']['name'];
        }

        // An override is somebody else's act on the holder's row, so the row's name alone
        // read "Closed over the hold by Chandni Verma", as though finance had ended its own
        // hold. ServiceNow customers complain of exactly that log (module 07, finding 15).
        if ($row->outcome === 'force_closed') {
            $said = "Closed over {$who}'s hold";
            $who = $acted?->actor?->name ?? 'somebody';
        }

        return "{$said} by {$who} on ".$row->acted_at->timezone(FilamentTimezone::get())->format('j F Y')
            .$this->onWhoseBehalf($trail).'.'
            .($acted === null ? '' : $this->andWhy($case, $trail));
    }

    /**
     * How one outcome at one step reads. Approving a letters step is the letters going out, and
     * a link step answering a document accepts or declines it, such as a candidate's offer
     * (module 10 step 3). Approving the onboarding's last step creates the account (step 4).
     */
    private function said(ProcessStep $step, string $outcome): string
    {
        return match (true) {
            $outcome === 'approved' && $step->createsThePerson() => 'Account created',
            $outcome === 'approved' && $step->issues() !== [] => 'Issued',
            $outcome === 'approved' && $step->answers() !== null => 'Accepted',
            $outcome === 'sent_back' && $step->answers() !== null => 'Declined',
            default => self::Said[$outcome] ?? $outcome,
        };
    }

    /**
     * Every pass at a step the line above does not already describe, oldest first.
     *
     * Read from the trail rather than from the replaced rows, and that is the whole
     * design: a replaced row cannot be paired back to its own line in the trail by any
     * honest rule, because a step held and then cleared is one row with two lines against
     * it. Every line already carries who, when, the outcome, the reason and where a
     * send-back went, so nothing new is stored and nothing extra is read — the trail is
     * already loaded for this page.
     *
     * A step handed to somebody else because its holder left the company is one of these
     * lines too. Without it the row would simply start reading the successor's name, and
     * the difference between a handover and a forged history is that the change of hands
     * is said out loud.
     *
     * @return list<string>
     */
    private function earlierPassesAt(ProcessCase $case, ProcessStep $step, bool $theLineAboveTookTheLast): array
    {
        $passes = $case->events
            ->whereIn('type', ['step_acted', 'step_reopened', Succession::StepTransferredEvent])
            ->filter(fn (CaseEvent $event): bool => $this->isAbout($event, $step->sequence))
            ->values();

        if ($theLineAboveTookTheLast) {
            // Only an answer is what the line above described. A transfer sitting last in
            // the trail is not, so dropping it would lose the one line that says the step
            // changed hands.
            $last = $passes->last();

            if ($last instanceof CaseEvent && $last->type === 'step_acted') {
                $passes = $passes->slice(0, -1);
            }
        }

        return $passes
            ->map(fn (CaseEvent $event): string => $this->whatTheTrailSays($case, $event))
            ->all();
    }

    /** Whether a line in the trail is about one step of the process. */
    private function isAbout(CaseEvent $event, int $sequence): bool
    {
        return (int) (((array) $event->payload)['sequence'] ?? 0) === $sequence;
    }

    /**
     * One earlier pass, in the same words the line above the step uses.
     *
     * A step being sent back to is written into the trail as its own line, so it is said
     * here too — without it a step approved twice reads as approved twice for no reason,
     * and the explanation sits several steps further down the page.
     */
    private function whatTheTrailSays(ProcessCase $case, CaseEvent $event): string
    {
        $said = (array) $event->payload;

        if ($event->type === Succession::StepTransferredEvent) {
            $from = (string) (((array) ($said['from'] ?? []))['name'] ?? 'somebody');
            $to = (string) (((array) ($said['to'] ?? []))['name'] ?? 'somebody');
            $because = trim((string) ($said['because'] ?? ''));

            return "Moved from {$from} to {$to} on ".$event->created_at->timezone(FilamentTimezone::get())->format('j F Y').'.'
                .($because === '' ? '' : " Why: {$because}.");
        }

        $who = $event->actor?->name
            ?? ((array) ($said['answered_by'] ?? []))['name']
            ?? 'somebody';

        $step = $case->template->steps->firstWhere('sequence', (int) ($said['sequence'] ?? 0));

        $what = match (true) {
            $event->type === 'step_reopened' => 'Sent back to here',
            $step instanceof ProcessStep && isset($said['outcome']) => $this->said($step, (string) $said['outcome']),
            default => self::Said[$said['outcome'] ?? ''] ?? 'Answered',
        };

        return "{$what} by {$who} on ".$event->created_at->timezone(FilamentTimezone::get())->format('j F Y')
            .$this->onWhoseBehalf($said).'.'.$this->andWhy($case, $said);
    }

    /**
     * Whom an answer was given on behalf of, where it was given by somebody covering for
     * a colleague who was away.
     *
     * The engine has recorded this against every answer since cover existed and no screen
     * has ever read it, so an approval Priya gave on Rakesh's behalf has read on this page
     * as an approval Priya gave — which is the record a tribunal would be handed. The
     * queue card says it before she answers; this is the same fact read back a year later.
     * An answer given at HR's desk names who opened it there (module 10.2, P4), one through a
     * link sent on WhatsApp who sent it (step 4, D3), and a helpdesk's the ticket it closed
     * (module 11 step 3).
     *
     * @param  array<string, mixed>  $said  One line of the trail, as the engine wrote it.
     */
    private function onWhoseBehalf(array $said): string
    {
        $away = (string) (((array) ($said['covering_for'] ?? []))['name'] ?? '');
        $filledInBy = (string) (((array) ($said['answered_by'] ?? []))['filled_in_by'] ?? '');
        $sentOnWhatsAppBy = (string) (((array) ($said['answered_by'] ?? []))['sent_on_whatsapp_by'] ?? '');
        $ticket = (string) (((array) ($said['answered_by'] ?? []))['ticket'] ?? '');

        return match (true) {
            $away !== '' => ", on {$away}'s behalf while covering for them",
            $filledInBy !== '' => ", filled in with {$filledInBy}",
            $sentOnWhatsAppBy !== '' => ", through a link {$sentOnWhatsAppBy} sent on WhatsApp",
            $ticket !== '' => ", when ticket {$ticket} was closed",
            default => '',
        };
    }

    /**
     * Why somebody held a step or sent the case back, and where they sent it.
     *
     * Without this the page says "Put on hold" and stops, which reads as a case that
     * stalled for no reason — and the reason is the whole message. ServiceNow shows its
     * own hold reason on the ticket beside the state for the same reason, and a request
     * that came back with no words on it tells the person who has to correct it nothing.
     *
     * Read from the line the engine already writes rather than from a second column, so
     * what the screen says and what the history holds cannot come apart.
     *
     * @param  array<string, mixed>  $said  One line of the trail, as the engine wrote it.
     */
    private function andWhy(ProcessCase $case, array $said): string
    {
        $back = $said['sent_back_to'] ?? null;
        $step = $back === null ? null : $case->template->steps->firstWhere('sequence', $back)?->name;

        return ($step === null ? '' : " Back to {$step}.")
            .(trim((string) ($said['reason'] ?? '')) === '' ? '' : ' Why: '.$said['reason']);
    }
}

<?php

namespace App\Process;

use App\Models\CaseEvent;
use App\Models\CaseStep;
use App\Models\EmploymentRecord;
use App\Models\Office;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as CaseCollection;
use Illuminate\Support\Collection;

/**
 * Whose turn it is, worked out rather than looked up.
 *
 * Nothing is written when a step becomes somebody's turn. A step is available when
 * every step in every earlier group has either closed with a passing outcome or was
 * skipped because its conditions were not met — so there is no row for two people to
 * create at once, and no case that stalls silently because a row nobody wrote was never
 * waited on.
 *
 * **Everything that goes looking for work comes through here**: the queue screen, the
 * reminders, and the breach report. A department that never opens its clearance at all
 * is the exact case a reminder exists for, and it is the one case with no row to find —
 * so a reminder written against `case_steps` instead would leave the only step nobody
 * started as the only step nobody chases, and the first anyone would hear of it is a
 * statutory breach. Coming through one reader also means a step can never be chaseable
 * and ungateable, or the reverse.
 *
 * The price of deriving is that reading is where the cost sits, and it is processor time
 * rather than database time — Airflow derives task readiness the same way and its
 * measured wall hits exactly there. So {@see self::forAll()} reads its cases, their
 * frozen step definitions and their live rows in a fixed number of queries however many
 * cases there are, and the walk below stays plain array work with nothing in it that can
 * reach for the database.
 */
final class AvailableSteps
{
    /**
     * The default staged reminders, as fractions of a step's own target: a nudge halfway
     * through and another three-quarters of the way through, with the escalation above
     * the holder at the end. A step may name its own in `reminder_rule` and almost none
     * will.
     */
    public const NudgeAt = [0.5, 0.75];

    /**
     * @return Collection<int, AvailableStep>
     */
    public function for(ProcessCase $case): Collection
    {
        return $this->forAll(new CaseCollection([$case]));
    }

    /**
     * Every step across the client company that is this person's turn right now.
     *
     * The queue screen's whole answer.
     * Open cases are read, each one is asked which of its steps is waiting, and each of
     * those is put through the rule that works out who it belongs to — a step nobody has
     * touched has no row with anybody's name on it, so there is nothing to look up and
     * the only way to know is to work it out.
     *
     * A step somebody else has already picked up is not this person's turn even where
     * they could have taken it, which is what keeps a shared queue from showing five
     * people the same piece of work after one of them has started it.
     *
     * ponytail: who a waiting step belongs to is worked out one step at a time, so a
     * client with a great many open cases pays a handful of reads per waiting step.
     * Measured on a seeded company rather than guessed, and left alone: storing who each
     * step belongs to is the thing this whole module exists to avoid. Narrow the open
     * cases — by department, or by the processes this person's roles ever appear in —
     * the day a real client's list is slow.
     *
     * @param  ProcessCase|null  $only  ask about this one case, for a screen showing just it
     * @return Collection<int, AvailableStep>
     */
    public function waitingOn(User $person, ?AssigneeResolver $resolver = null, ?ProcessCase $only = null): Collection
    {
        $resolver ??= new AssigneeResolver;

        $open = ProcessCase::query()
            ->when($only, fn (Builder $query) => $query->whereKey($only->getKey()))
            ->whereNull('closed_at')
            ->whereNull('cancelled_at')
            ->get();

        return $this->forAll($open)
            ->filter(function (AvailableStep $available) use ($resolver, $person): bool {
                $takenBySomebodyElse = $available->isPickedUp()
                    && (int) $available->attempt->assignee_id !== (int) $person->getKey();

                if ($takenBySomebodyElse) {
                    return false;
                }

                // Past its own target the step widens to whoever it escalates to, and
                // widening is all it does — the people it already belonged to keep it.
                return $resolver->resolve($available->case, $available->step, $available->isWidened())
                    ->contains(fn (User $candidate) => (int) $candidate->getKey() === (int) $person->getKey());
            })
            ->values();
    }

    /**
     * @param  CaseCollection<int, ProcessCase>  $cases
     * @return Collection<int, AvailableStep>
     */
    public function forAll(CaseCollection $cases): Collection
    {
        // A fixed number of queries for any number of cases: the frozen versions, their
        // steps, the live rows, and the one calendar each case's clocks count against.
        // Loaded together rather than per case, which is the whole reason one person's
        // list can be answered while they watch the page load — and the holidays are
        // loaded with the office because {@see Office::closedDates()} reads through the
        // relation rather than querying, so an office without them costs a query for
        // every date asked about.
        $cases->loadMissing([
            'tenant',
            'template.steps',
            'liveSteps',
            'subjectEmploymentRecord.office.holidays',
            // An onboarding reads its hiring request's answers beneath its own (module 10).
            'hiringRequest.liveSteps',
        ]);

        // A request about nobody counts on the office of whoever raised it, and only a request
        // pays for reading that.
        $cases->filter(fn (ProcessCase $case): bool => $case->template->subject_kind === 'none')
            ->loadMissing('initiatedBy.currentEmployment.office.holidays');

        // Only where a step depends on how somebody is leaving can a correction open one, or drop
        // one on hold that nobody has, so no other list pays for these reads.
        $cases->filter(fn (ProcessCase $case): bool => $this->asksHowTheyAreLeaving($case))->loadMissing(['corrections', 'holdsPutDown']);

        return $this->withManagersToEscalateTo(
            $cases->flatMap(fn (ProcessCase $case) => $this->forOneCase($case))
        );
    }

    /**
     * Whether this case wants a step at all, whatever has happened to it since.
     *
     * A closed step and a skipped step read the same from the outside — neither is
     * anybody's turn — so a send-back needs this to tell them apart before it names one.
     */
    public function wants(ProcessCase $case, ProcessStep $step): bool
    {
        $case->loadMissing('liveSteps');

        return $this->conditionsAreMet($step, $case, $case->answersSoFar());
    }

    /**
     * @return list<AvailableStep>
     */
    private function forOneCase(ProcessCase $case): array
    {
        if ($case->state !== ProcessCase::Open) {
            return [];
        }

        $live = $case->liveSteps->keyBy('sequence');
        $answers = $case->answersSoFar();
        $calendar = $case->calendar();
        // When the case was last sent back. A step waits from then if that is later than the
        // group before it finished, so a step a send-back reopened is not late on arrival: an
        // offer the candidate declined comes back to HR with its full time (module 10 step 3).
        // The sending step's own row stays live, marked sent back, until its turn comes round
        // again, and any step waiting now is waiting on or after every send-back still live.
        $lastSentBack = $live->where('outcome', 'sent_back')
            ->map(fn (CaseStep $row): CarbonImmutable => CarbonImmutable::parse($row->acted_at))
            ->max();

        // When a correction to how they are leaving opened each step it opened. It waits from then,
        // for the same reason: the group before it may have finished weeks ago.
        $openedByACorrection = $case->relationLoaded('corrections')
            ? $case->corrections->mapWithKeys(fn (CaseEvent $event): array => array_fill_keys(
                (array) ($event->payload['opened'] ?? []),
                CarbonImmutable::parse($event->created_at),
            ))
            : collect();

        $available = [];

        // The moment the group being looked at became everybody's turn. It starts as the
        // case's own opening time and moves forward to whenever each group finished.
        $since = CarbonImmutable::parse($case->opened_at);

        foreach ($case->template->steps->groupBy('group_no')->sortKeys() as $group) {
            $groupClosedAt = $since;
            $groupPasses = true;

            foreach ($group as $step) {
                $attempt = $live->get($step->sequence);
                $begunOn = $attempt ?? ($case->relationLoaded('holdsPutDown') ? $case->holdsPutDown->firstWhere('sequence', $step->sequence) : null);

                // A step whose conditions are not met is skipped. It passes the gate and
                // contributes no waiting time, because nobody ever waited on it.
                if (! $this->conditionsAreMet($step, $case, $answers, $this->isBegun($begunOn))) {
                    continue;
                }

                if ($attempt !== null && in_array($attempt->outcome, CaseStep::PassingOutcomes, true)) {
                    $closedAt = CarbonImmutable::parse($attempt->acted_at);
                    $groupClosedAt = $closedAt->greaterThan($groupClosedAt) ? $closedAt : $groupClosedAt;

                    continue;
                }

                $groupPasses = false;
                $available[] = $this->withItsClock(
                    new AvailableStep($case, $step, collect([$since, $lastSentBack, $openedByACorrection->get($step->sequence)])->filter()->max(), $attempt),
                    $calendar
                );
            }

            // Everything after an unfinished group is blocked by it, including a group
            // whose own steps are all skipped.
            if (! $groupPasses) {
                break;
            }

            $since = $groupClosedAt;
        }

        return $available;
    }

    /**
     * The same step with its own service clock worked out: when it is due, how many
     * staged reminders have fallen due, and whether the chase is owed above the holder.
     *
     * A step with no target of its own, or a case with no calendar to count one against,
     * comes back untouched — nothing is due and nothing is ever chased. So does a step whose
     * target is set against a day the case does not have yet.
     *
     * **A target set against the joining day or the last working day runs out as that day, or
     * the working day so many before or after it, ends** on the company's own clock (module 12
     * step 5). It is the same whenever the step opens, so a send-back gives it no more time, and
     * a step that opens after it is late at once.
     *
     * **Nobody loses time they could not have used.** StartX itself keeps two steps shut until
     * that day, see {@see ProcessStep::waitsForTheDay()}, so their time starts with it however
     * early they open: HR is not chased in January for an account it may first create in March.
     *
     * **Nothing here pauses.** A held step is not a passing outcome, so it is still this
     * case's turn and its clock is still running; so is the clock of a step waiting on a
     * candidate who has stopped replying. Every service-desk product in evidence offers a
     * pause and we refuse one, because a paused step still burns the case's statutory
     * clock underneath and a step showing green on a case running red is a lie told by the
     * dashboard the client bought this product for.
     */
    private function withItsClock(AvailableStep $available, ?Office $calendar): AvailableStep
    {
        $step = $available->step;
        $hours = $step->sla_hours;
        $counted = $step->sla_from !== ProcessStep::FromOpening;
        $waits = $step->waitsForTheDay($available->case->template->subject_kind);
        $day = $counted || $waits ? $available->case->dayItsLimitsCountFrom() : null;

        if ($calendar === null || $hours === null || ($counted && $day === null)) {
            return $available;
        }

        // Counted on the client's own clock. The calendar works in whole days, and which
        // day a moment falls on depends on the clock it is read against: on UTC's, an
        // Indian office's Saturday would start at half past five in the morning and its
        // Monday would not start until then either.
        $since = $available->availableSince->setTimezone($available->case->tenant->timezone);

        if ($waits && $day !== null) {
            $since = $since->max(CarbonImmutable::parse($day->toDateString(), $since->timezone));
        }

        if (! $counted) {
            $dueAt = $calendar->addWorkingHours($since, $hours);
        } else {
            $dueAt = $this->endOfTheDayItIsDue($step, $calendar, $day, $since->timezone);
            // No reminders for a day more than two years off, only the late email. ponytail: the
            // calendar walks a day at a time, so a year typed wrong, 2927 for 2027, would hold up
            // every queue in the company. Count in whole weeks if a client ever plans that far.
            $hours = $dueAt->lessThan($since->addYears(2)) ? $calendar->workingHoursBetween($since, $dueAt) : 0;
        }

        $now = CarbonImmutable::now();

        [$nudgesOwed, $lastNudgeDueAt] = $this->nudgesOwedBy($step, $calendar, $since, $hours, $now, $dueAt);

        return new AvailableStep(
            case: $available->case,
            step: $step,
            availableSince: $available->availableSince,
            attempt: $available->attempt,
            dueAt: $dueAt,
            nudgesOwed: $nudgesOwed,
            escalationOwed: $now->greaterThanOrEqualTo($dueAt),
            lastNudgeDueAt: $lastNudgeDueAt,
        );
    }

    /** The last moment of the day a target set against another day runs out. None is that day itself. */
    private function endOfTheDayItIsDue(ProcessStep $step, Office $calendar, CarbonImmutable $day, DateTimeZone $clock): CarbonImmutable
    {
        $days = intdiv($step->sla_hours, 24);

        $due = match (true) {
            $days === 0 => $day,
            $step->sla_from === ProcessStep::BeforeTheDay => $calendar->subtractWorkingDays($day, $days),
            default => $calendar->addWorkingDays($day, $days),
        };

        return CarbonImmutable::parse($due->toDateString(), $clock)->endOfDay();
    }

    /**
     * How many staged reminders have fallen due by now.
     *
     * The shipped shape everywhere in evidence is a nudge at half the target and another
     * at three-quarters, and it replaced a rule shaped as "remind every N hours" — against
     * a two-working-day clock, a reminder that lands after the deadline is worth nothing,
     * so the stages have to be fractions of the target rather than a fixed interval. A step
     * may name its own fractions in `reminder_rule` and almost none will.
     *
     * **A fraction is a fraction of the working time allowed, not of the days between now
     * and the deadline, and the difference is a person chased on their day off.** A step
     * that opens at nine on Friday evening with eight hours to run is due at five on Monday
     * morning; half the ordinary time between those two moments is Sunday lunchtime, and
     * half the *work* is one hour into Monday. Dividing the calendar would have nudged
     * somebody at Sunday lunchtime for a step they had lost three hours of. So each stage
     * is worked out with the same calendar the deadline was, and compared against now.
     *
     * This is what is owed in total, not what is new. What has already gone out is the
     * notification log's answer to give, and it is the only thing that stops a reminder
     * repeating. Beside it comes the moment the most recent stage fell due, so that log
     * can be asked whether anything has gone since.
     *
     * None where there was no working time to be part of the way through: a step that opened
     * after its day, or inside the weekend its day ends. None for a day years off either.
     *
     * @return array{int, CarbonImmutable|null}
     */
    private function nudgesOwedBy(
        ProcessStep $step,
        Office $calendar,
        CarbonImmutable $since,
        int|float $hours,
        CarbonImmutable $now,
        CarbonImmutable $dueAt,
    ): array {
        $fractions = collect($step->reminder_rule['nudge_at'] ?? self::NudgeAt)
            ->map(fn (mixed $fraction) => (float) $fraction)
            ->sort()
            ->values();

        if ($fractions->isEmpty() || $hours <= 0) {
            return [0, null];
        }

        // Past the target, every stage before it has fallen due — publishing refuses a
        // fraction that is not short of the whole target. Worth its own line because the
        // scheduled pass that chases people reads mostly overdue steps.
        if ($now->greaterThanOrEqualTo($dueAt)) {
            return [$fractions->count(), $calendar->addWorkingHours($since, $hours * $fractions->last())];
        }

        $fallenDue = $fractions
            ->map(fn (float $fraction) => $calendar->addWorkingHours($since, $hours * $fraction))
            ->filter(fn (CarbonImmutable $at) => $now->greaterThanOrEqualTo($at))
            ->values();

        return [$fallenDue->count(), $fallenDue->last()];
    }

    /**
     * Fill in the manager each overdue step's chase goes above, in one query for the
     * whole list rather than one per step.
     *
     * Resolved here rather than when the step was built because it is asked at the moment
     * of sending — who is above somebody today, not who was above them when the case
     * opened. Usually nothing owes an escalation at all, and then nothing is read.
     *
     * @param  Collection<int, AvailableStep>  $available
     * @return Collection<int, AvailableStep>
     */
    private function withManagersToEscalateTo(Collection $available): Collection
    {
        $holders = $available
            ->filter(fn (AvailableStep $step) => $step->escalationOwed && $step->isPickedUp())
            ->map(fn (AvailableStep $step) => $step->attempt->assignee_id)
            ->unique();

        if ($holders->isEmpty()) {
            return $available;
        }

        $above = EmploymentRecord::query()
            ->whereIn('user_id', $holders->all())
            ->whereNull('effective_to')
            ->whereNotNull('reports_to_id')
            ->with('reportsTo')
            ->get()
            ->keyBy('user_id');

        return $available->map(function (AvailableStep $step) use ($above) {
            if (! $step->escalationOwed || ! $step->isPickedUp()) {
                return $step;
            }

            $manager = $above->get($step->attempt->assignee_id)?->reportsTo;

            return $manager === null ? $step : new AvailableStep(
                case: $step->case,
                step: $step->step,
                availableSince: $step->availableSince,
                attempt: $step->attempt,
                dueAt: $step->dueAt,
                nudgesOwed: $step->nudgesOwed,
                escalationOwed: true,
                escalateTo: $manager,
                lastNudgeDueAt: $step->lastNudgeDueAt,
            );
        });
    }

    /**
     * Whether this step is wanted on this case at all.
     *
     * A step carries a list of condition sets and is wanted when any one set is fully
     * true. No sets means the step is always wanted, which is the ordinary case.
     *
     * @param  array<string, mixed>  $answers
     * @param  bool  $begun  whether somebody has already started it, see {@see self::isBegun()}
     */
    private function conditionsAreMet(ProcessStep $step, ProcessCase $case, array $answers, bool $begun = false): bool
    {
        $sets = $step->open_conditions ?? [];

        if ($sets === []) {
            return true;
        }

        foreach ($sets as $set) {
            if ($this->setHolds((array) $set, $case, $answers, $begun)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether somebody has picked this step up, put it on hold or answered it. Correcting how the
     * person is leaving takes no such work away: the step stays with whoever has it, one left on
     * hold by somebody who has gone stays on hold, and one already answered still counts. A link
     * sent and not answered is not begun, and neither is a step that sent the case back, which is
     * asked for again as the case then stands.
     */
    private function isBegun(?CaseStep $attempt): bool
    {
        return $attempt !== null
            && $attempt->outcome !== 'sent_back'
            && ($attempt->assignee_id !== null || $attempt->outcome !== null);
    }

    private function asksHowTheyAreLeaving(ProcessCase $case): bool
    {
        return $case->template->steps
            ->contains(fn (ProcessStep $step): bool => collect($step->open_conditions)->flatten(1)->contains('source', 'case'));
    }

    /**
     * @param  array<mixed>  $set
     * @param  array<string, mixed>  $answers
     */
    private function setHolds(array $set, ProcessCase $case, array $answers, bool $begun): bool
    {
        foreach ($set as $condition) {
            if (! $this->conditionHolds((array) $condition, $case, $answers, $begun)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One `{source, field, operator, value}` comparison, and nothing beyond it. No
     * brackets, no nesting, no expressions, no eval.
     *
     * **Nothing about the person is read live.** A `subject` question is answered from the
     * snapshot taken when the case opened, and a client setting from the copy frozen
     * beside it. Rakesh managed three people when he resigned, so his exit needs a
     * handover step; on day two the exit's own succession moves those three onto
     * Chandni, and asking again would delete the handover step with nothing on the
     * record saying it was ever expected.
     *
     * How they are leaving (`case`, module 12 step 4) is the one thing read as it stands now,
     * because a wrong one is corrected while the exit runs: somebody recorded as resigning who
     * is retiring needs the retirement's steps from then on.
     *
     * An unanswered field makes every comparison false, so the step it guards is
     * skipped — and a skipped approval reads exactly like a given one. {@see PublishCheck}
     * refuses a question nothing could have answered by then.
     *
     * Only the two sides are worked out here. The comparison itself is {@see Comparison},
     * shared with the conditions on a question, so `is_set` cannot come to mean one thing
     * on a step and another on a question.
     *
     * @param  array<mixed>  $condition
     * @param  array<string, mixed>  $answers
     */
    private function conditionHolds(array $condition, ProcessCase $case, array $answers, bool $begun): bool
    {
        $field = $condition['field'] ?? null;
        $source = $condition['source'] ?? null;

        if ($source === 'case' && $begun) {
            return true;
        }

        $asked = match ($source) {
            'subject' => (array) ($case->subject_facts_snapshot ?? []),
            'case' => $case->only(array_keys(ProcessCase::ExitFacts)),
            default => $answers,
        };

        $right = array_key_exists('setting', $condition)
            ? ((array) ($case->settings_snapshot ?? []))[$condition['setting']] ?? null
            : $condition['value'] ?? null;

        return Comparison::holds(
            is_string($field) ? ($asked[$field] ?? null) : null,
            $condition['operator'] ?? null,
            $right,
        );
    }
}

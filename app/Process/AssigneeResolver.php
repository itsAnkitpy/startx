<?php

namespace App\Process;

use App\Authorization\PermissionResolver;
use App\Models\CaseEvent;
use App\Models\Delegation;
use App\Models\EmploymentRecord;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\Role;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Whose job a step is, worked out every time somebody asks.
 *
 * Nothing here is stored. A step's `assignee_rule` names one of seven ways to find its
 * people and this turns that into accounts, at the moment a queue is read and again at
 * the moment somebody acts. The alternative — writing the names down when the step opens
 * — needs a nightly job to repair itself every time somebody changes role, goes on leave
 * or leaves the company, which is precisely the population this class exists to handle.
 * Oracle Fusion ships that job and its documentation says it must run daily; Camunda
 * resolves on read as this does.
 *
 * **The answer is a set, not a person.** The whole IT team clearing an exit all see the
 * step and the first to act claims it; a single-approver step is a set of one and behaves
 * identically. Nothing here decides who *wins* a contested step — that is the claim, and
 * it belongs to the engine next door.
 *
 * **An empty set is a real answer and it is never a pass.** A step nobody holds stays
 * open, warns on the case's own record, and cannot complete, skip or approve itself. That
 * is a deliberate difference from the two largest workflow products: ServiceNow skips an
 * approval whose group is empty and its skipped state follows the *approved* path, and
 * Workday marks a step whose candidates are all excluded as not required and drops it
 * from the process. In an exit either behaviour is a settlement paid out against a
 * clearance no person ever performed.
 *
 * How the falling-back works, and it is the same shape for every kind: each way of
 * finding people produces candidates in levels, nearest first. A level is used when
 * anybody in it can actually act — their account is live, and they are not the person the
 * case is about. Otherwise the next level up is tried, which is what "escalate one level"
 * means for a vacant role and for a person who would otherwise approve their own exit.
 * When no level yields anybody the client's stand-in holds the step, and when there is no
 * usable stand-in either the step is held by nobody at all. Both of those last two are
 * warned about on the case.
 */
final class AssigneeResolver
{
    /**
     * The seven ways a step finds its people. Allow-listed rather than an expression
     * language, so a client's administrator can be shown a list of seven things in module
     * 12's screen instead of being handed a syntax.
     *
     * `initiator` is whoever opened the case, for a first step answered as the case opens:
     * an onboarding's start, whose permission is asked before it opens (module 10 step 2).
     * The raise screen never offers a process starting with one, so nobody raises it there,
     * and publishing refuses it on any later step and as where a late step goes, so nobody
     * approves their own case.
     */
    public const Kinds = [
        'reporting_manager',
        'initiator',
        'initiators_manager',
        'role_in_scope',
        'role_global',
        'specific_user',
        'external',
    ];

    /**
     * The account a step falls to when nobody holds the role it asked for. The first
     * switch in this product declared by a module that reads one — see
     * {@see AppServiceProvider::boot()}, which is where it is declared.
     *
     * It holds an account's id as a whole number because the declared kinds are a flag,
     * a whole number and text, and none of them is "an account". A number is honest about
     * what is stored, and every way it can go stale — the account deleted, deactivated,
     * belonging to another client, or being the very person the case is about — is
     * already handled by the same filter every other candidate passes through.
     */
    public const StandInSetting = 'vacant_role_standin';

    /** What the case's own record calls a step nobody holds. */
    public const NobodyHoldsItEvent = 'step_has_nobody';

    /**
     * How far up a reporting line the walk will climb. A line is a handful of people deep
     * in practice; this is a stop so a loop written straight into the database by hand
     * cannot make the walk run forever, the same limit and the same reason as the loop
     * check on a job row.
     */
    private const LongestReportingLine = 50;

    /**
     * Answers already worked out while this object has been alive.
     *
     * This does not store anything and does not contradict the paragraph above: one of
     * these objects is made fresh at each entry point and thrown away with the work, so
     * the longest it remembers anything is a single walk. What it stops is the same
     * question being asked over and over inside one walk. The navigation is what forced
     * it — deciding whether to draw the "raise a request" link means asking, of every live
     * process, who may start it, and a client's processes mostly point at the same handful
     * of roles. Twenty-one live processes asked the database eighty-five times to draw one
     * menu link; the questions below are now asked once each per distinct answer.
     *
     * **Every key carries the client company**, for the same reason
     * {@see PermissionResolver} puts it in its own: a remembered
     * answer is handed back without going near the database, so the wall that keeps one
     * client's rows away from another is never consulted. Nothing today holds one of these
     * across two companies — each entry point makes its own — but module 06's scheduled
     * pass loops over client companies inside one process, and with the company in the key
     * forgetting is impossible rather than merely unlikely.
     *
     * @var array<string, int|null>
     */
    private array $roleIds = [];

    /** @var array<string, list<int>> */
    private array $roleHolders = [];

    /** @var array<string, Collection<int, User>> */
    private array $peopleWhoCanAct = [];

    /** @var array<string, Collection<int, Delegation>> */
    private array $coversFor = [];

    /**
     * The people who may act on this step right now.
     *
     * Empty means nobody may, and the case's record says so. It never means the step is
     * finished, approved or skipped.
     *
     * `$itsTimeHasRunOut` is the only thing that widens the answer. A step past its own
     * target adds whoever its `escalate_to` rule names **beside** the people it already
     * belonged to, and takes nobody away — so an overdue clearance cannot be escaped by
     * escalating it, and the person who was always meant to do it is still the person the
     * record names as having been asked. Whoever reads the queue passes it in, because
     * whether a target has run out is a fact about the clock rather than about the rule,
     * and this class has never looked at a clock.
     *
     * @return Collection<int, User>
     */
    public function resolve(ProcessCase $case, ProcessStep $step, bool $itsTimeHasRunOut = false): Collection
    {
        // A step for somebody with no account has no resolved set at all, and that is the
        // point of it rather than a gap in it: permission to act is the signed link sent
        // to their address, checked on every submission, and nothing else. So it must not
        // fall to the stand-in — handing a candidate's own form to a client's HR manager
        // would record their answers against an employee who never typed them.
        if ($this->isForSomebodyWithNoAccount($step)) {
            return new Collection;
        }

        $passedOverId = $this->whoIsPassedOver($case, $step);

        $people = ($this->isTheirsToStart($case, $step) ? $this->whoeverRaisedIt($case, $step) : null)
            ?? $this->nearestLevelThatCanAct($case, (array) $step->assignee_rule, $passedOverId)
            ?? $this->theStandIn($case, $step, $passedOverId);

        if (! $itsTimeHasRunOut) {
            return $people;
        }

        return $people
            ->concat($this->whoItEscalatesTo($case, $step, $passedOverId))
            ->unique(fn (User $person) => (int) $person->getKey())
            ->values();
    }

    /**
     * The one person who may never act on this step, whatever they hold, or null.
     *
     * The person the case is about never acts on it. Nor does whoever started an onboarding or
     * raised a hiring request, which have nobody as their subject, at any step but the first,
     * which is theirs: nobody approves what they started, covers and late steps included
     * (Ankit, 7 and 23 December 2026; SAP SuccessFactors' four-eyes setting and Oracle APEX's
     * default refuse the same).
     */
    public function whoIsPassedOver(ProcessCase $case, ProcessStep $step): ?int
    {
        return match (true) {
            $case->subject_user_id !== null => (int) $case->subject_user_id,
            $case->template->subject_kind !== 'employee' && $case->initiated_by !== null && ! $this->isTheirsToStart($case, $step) => (int) $case->initiated_by,
            default => null,
        };
    }

    /** Whether this is the first step of a case about no employee, which belongs to whoever started it. */
    private function isTheirsToStart(ProcessCase $case, ProcessStep $step): bool
    {
        return $case->template->subject_kind !== 'employee'
            && $case->initiated_by !== null
            && $case->template->steps->first()?->is($step) === true;
    }

    /**
     * Whoever raised a request, where its first step belongs to everybody holding a role.
     *
     * Any manager may raise a hiring request, so its first step names all of them. Once Priya
     * has raised one it is hers: sent back for a wrong salary, it comes back to her, not to
     * every manager's queue. Null where the step names its people another way, or where she could
     * no longer raise it today: she has left, lost the role, or was covering for a manager who is
     * back. Then the role answers as usual.
     *
     * @return Collection<int, User>|null
     */
    private function whoeverRaisedIt(ProcessCase $case, ProcessStep $step): ?Collection
    {
        if (($step->assignee_rule['kind'] ?? null) !== 'role_global') {
            return null;
        }

        $raiserId = (int) $case->initiated_by;
        $raiser = $this->nearestLevelThatCanAct($case, (array) $step->assignee_rule, null)
            ?->first(fn (User $person): bool => (int) $person->getKey() === $raiserId);

        return match (true) {
            $raiser === null => null,
            // Covering for a manager: as the role found them, so the record names both, and
            // alone, because a cover does not travel on to whoever covers them.
            $raiser->relationLoaded('coveringFor') => new Collection([$raiser]),
            default => $this->firstLevelWithAnybody([[$raiserId]], (string) $case->template->key, null),
        };
    }

    /**
     * Whoever a step widens to once its own target has run out.
     *
     * The same seven ways of finding people, read from `escalate_to` instead of from
     * `assignee_rule`, which is why there is no further mechanism here and no second
     * vocabulary for a client to learn.
     *
     * **No stand-in at the end of it.** When the escalation rule finds nobody the step
     * simply does not widen — it is still held by the people it was always held by, and
     * handing an overdue clearance to the company's stand-in on top of them would put a
     * branch matter in front of head office for no reason other than lateness. The
     * stand-in exists for a step nobody holds, and this is not one.
     *
     * @return Collection<int, User>
     */
    private function whoItEscalatesTo(ProcessCase $case, ProcessStep $step, ?int $passedOverId): Collection
    {
        $rule = (array) ($step->escalate_to ?? []);

        if ($rule === [] || ($rule['kind'] ?? null) === 'external') {
            return new Collection;
        }

        return $this->nearestLevelThatCanAct($case, $rule, $passedOverId) ?? new Collection;
    }

    /**
     * The first level of candidates with anybody usable in it, for a rule read against a
     * case.
     *
     * @param  array<string, mixed>  $rule
     * @return Collection<int, User>|null
     */
    private function nearestLevelThatCanAct(ProcessCase $case, array $rule, ?int $passedOverId): ?Collection
    {
        return $this->firstLevelWithAnybody(
            $this->levelsFor($case, $rule),
            (string) $case->template->key,
            $passedOverId,
        );
    }

    /**
     * Walk levels nearest first and stop at the first one with somebody usable in it.
     *
     * The one walk, whether the candidates came from a case or from a first step with no
     * case behind it. It is written once because the order inside it is a rule rather
     * than a convenience — who may act is filtered first and cover is added to whoever
     * survived — and a rule stated once and written twice is a rule that gets changed
     * once.
     *
     * Null and an empty collection are different answers here and the difference is what
     * the stand-in hangs off: nothing found at any level is the vacancy the stand-in
     * exists for, and an escalation finding nothing is simply a step that does not widen.
     *
     * @param  iterable<int, list<int>>  $levels
     * @return Collection<int, User>|null
     */
    private function firstLevelWithAnybody(iterable $levels, string $processKey, ?int $passedOverId): ?Collection
    {
        foreach ($levels as $level) {
            $people = $this->withWhoeverIsCoveringThem(
                $this->whichOfThemCanAct($level, $passedOverId),
                $processKey,
                $passedOverId,
            );

            if ($people->isNotEmpty()) {
                return $people;
            }
        }

        return null;
    }

    /**
     * Who may raise a case of this process, asked before there is a case to ask about.
     *
     * The screen a request is raised from has to answer this, and every other question in
     * this class is asked of a case that already exists. So only the two ways of finding
     * people that do not read a case can answer it: the step naming a person, and the step
     * naming a role held anywhere in the company. The other four each need something a
     * case carries — who it is about, who raised it, or an answer that has not been typed
     * yet — so a first step written that way names nobody who could start it, and the
     * process simply is not offered.
     *
     * A step naming somebody whose account is gone climbs to their manager, because that
     * is who the engine would hand the step to a moment later — the right to raise and
     * the duty to answer stay the same person either way.
     *
     * That is the same shape ServiceNow and Jira Service Management use, and it is why
     * there is no separate action for raising: the right to start belongs to the thing
     * being started. A client who wants anybody to be able to ask writes that as the first
     * step's rule — whoever holds a role, anywhere — with a role every employee is given.
     *
     * **Deliberately narrower than what the engine will accept a moment later.** The stand-in
     * catches a step of a live case that nobody holds; there is no case here to warn on
     * and nothing has gone wrong yet, so a process nobody can start is simply not on the
     * list. Cover is read, because somebody standing in for Anjali while she is away must
     * be able to raise what Anjali raises.
     *
     * @return Collection<int, User>
     */
    public function whoCanRaiseIt(ProcessStep $first, string $processKey): Collection
    {
        $rule = (array) $first->assignee_rule;

        $levels = match ($rule['kind'] ?? null) {
            'specific_user' => $this->thePersonNamed((string) ($rule['email'] ?? '')),
            'role_global' => $this->everyHolderOfARole((string) ($rule['role'] ?? '')),
            default => [],
        };

        // The same walk every other question in this class takes, so a filter added to it
        // reaches the raise screen and the queue on the same day. There is no stand-in at
        // the end of it, exactly as an escalation has none.
        return $this->firstLevelWithAnybody($levels, $processKey, null) ?? new Collection;
    }

    /**
     * Everybody who holds a role anywhere and could act today, asked before a process goes live
     * (module 12, proposal 14). Empty for a role that does not exist.
     *
     * @return Collection<int, User>
     */
    public function whoHoldsTheRole(string $roleKey): Collection
    {
        foreach ($this->everyHolderOfARole($roleKey) as $holders) {
            return $this->whichOfThemCanAct($holders, null);
        }

        return new Collection;
    }

    /**
     * The parts of the company where a step for this role would find nobody, by the same walk a
     * case takes, so the warning and the queue cannot disagree.
     *
     * Asked from the top down. A part with somebody covers everything beneath it, since the walk
     * climbs, so nothing below it is asked about.
     *
     * ponytail: a few reads for each part with nobody, on a button press. Read every grant at
     * once if a company with hundreds of uncovered parts finds it slow.
     *
     * @return Collection<int, OrgUnit>
     */
    public function partsWhereNobodyHolds(string $roleKey): Collection
    {
        $roleId = $this->idOfTheRoleCalled($roleKey);
        $beneath = OrgUnit::query()->orderBy('name')->get()->groupBy(fn (OrgUnit $unit): int => (int) $unit->parent_id);
        $toAsk = $beneath->get(0, new Collection)->all();
        $uncovered = new Collection;

        while (($unit = array_shift($toAsk)) !== null) {
            if ($roleId !== null && $this->firstLevelWithAnybody($this->holdersOfARoleFrom($roleId, $unit), '', null) !== null) {
                continue;
            }

            if ($unit->active) {
                $uncovered->push($unit);
            }

            array_push($toAsk, ...$beneath->get((int) $unit->getKey(), new Collection)->all());
        }

        return $uncovered;
    }

    /** Whether the person with this work email is still here and can sign in. */
    public function canAct(string $workEmail): bool
    {
        $personId = User::query()->where('work_email', $workEmail)->value('id');

        return $personId !== null && $this->whichOfThemCanAct([(int) $personId], null)->isNotEmpty();
    }

    /** Who picks up a step nobody holds, or null when nobody is chosen or they can no longer act. */
    public function theFallbackPerson(): ?User
    {
        return $this->whoeverStandsIn(null)->first();
    }

    public function isForSomebodyWithNoAccount(ProcessStep $step): bool
    {
        return $step->participant_kind === 'external'
            || ($step->assignee_rule['kind'] ?? null) === 'external';
    }

    /**
     * Candidates in levels, nearest first, for whichever of the seven ways this step uses.
     *
     * Each level is a list of account ids and nothing more, and they are produced one at
     * a time rather than all at once — the ordinary case is that the first level has
     * somebody in it, and then nothing further is read at all.
     *
     * No default: a kind this code does not know is a mistake in the process rather than a
     * case to be quietly answered with nobody, and publishing refuses one before a case
     * can ever run on it.
     *
     * @param  array<string, mixed>  $rule  one of the seven, read from `assignee_rule` or from
     *                                      `escalate_to` — they are the same vocabulary
     * @return iterable<int, list<int>>
     */
    private function levelsFor(ProcessCase $case, array $rule): iterable
    {
        return match ($rule['kind'] ?? null) {
            'reporting_manager' => $case->subject_user_id === null && isset($rule['manager_from'])
                ? $this->theManagerTheCaseNamed($case, (string) $rule['manager_from'])
                : $this->reportingLineAbove($case->subject_user_id),
            'initiator' => $case->initiated_by === null ? [] : [[(int) $case->initiated_by]],
            'initiators_manager' => $this->reportingLineAbove($case->initiated_by),
            'role_in_scope' => $this->holdersOfARoleUpTheTree($case, $rule),
            'role_global' => $this->everyHolderOfARole((string) ($rule['role'] ?? '')),
            'specific_user' => $this->thePersonNamed((string) ($rule['email'] ?? '')),
        };
    }

    /**
     * The reporting line above somebody: their manager, then their manager's manager, one
     * level at a time.
     *
     * Each hop reads that person's most recent job row rather than only the row true
     * today, which is the same choice the loop check on a job row makes and for the same
     * reason: reading only current rows stops the walk dead at anybody who has left. With
     * Deepak gone and his team not yet moved onto his successor, his own manager is
     * exactly who an approval sitting on Deepak should climb to, and a walk that stopped
     * at him would send it to the client's stand-in instead.
     *
     * @return iterable<int, list<int>>
     */
    private function reportingLineAbove(int|string|null $personId): iterable
    {
        if ($personId === null) {
            return;
        }

        $personId = (int) $personId;

        for ($climbed = 0; $climbed < self::LongestReportingLine; $climbed++) {
            $managerId = EmploymentRecord::query()
                ->where('user_id', $personId)
                ->orderByDesc('effective_from')
                ->value('reports_to_id');

            if ($managerId === null) {
                return;
            }

            yield [(int) $managerId];

            $personId = (int) $managerId;
        }
    }

    /**
     * The named person, and then the reporting line above them.
     *
     * Named by work address because that is what a client types into a spreadsheet cell.
     * The line above them is there for the one case the plan insists on: a step naming the
     * very person the case is about can never be answered by that person, so it climbs,
     * and there is no version of it that skips.
     *
     * @return iterable<int, list<int>>
     */
    private function thePersonNamed(string $workEmail): iterable
    {
        $personId = User::query()->where('work_email', $workEmail)->value('id');

        if ($personId === null) {
            return;
        }

        yield [(int) $personId];

        yield from $this->reportingLineAbove($personId);
    }

    /**
     * Everybody holding a role anywhere in the client company, as one level. There is no
     * tree to climb, so a vacancy here goes straight to the stand-in.
     *
     * @return iterable<int, list<int>>
     */
    private function everyHolderOfARole(string $roleKey): iterable
    {
        $roleId = $this->idOfTheRoleCalled($roleKey);

        if ($roleId === null) {
            return;
        }

        yield $this->roleHolders[$this->forThisCompany($roleKey)] ??= RoleAssignment::query()
            ->where('role_id', $roleId)
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Holders of a role over the part of the structure the case's subject sits in, then
     * over the unit above that, and so on up to the top. "The director of *this* business
     * line" is this walk, and it replaces matching email addresses against an attribute,
     * which is fragile, unauditable, and already the cause of a live defect in the tool
     * this one replaces.
     *
     * Two directions matter here and they are different questions. The walk goes **up**:
     * a branch with no HR head of its own is answered by the region's. A grant reaches
     * **down** only when it says it does, which is `includes_descendants` — so a grant
     * held over the whole business line answers for the branch inside it, while "HR head,
     * Pune branch" never starts answering for the company. Getting that backwards is the
     * one mistake here a client would never see and could never forgive.
     *
     * The first level is therefore wider than the unit itself: the unit's own grants, plus
     * grants held above it that reach down into it, plus grants held over the whole client
     * company, which is what an unset unit means. Levels after it are one ancestor each.
     *
     * The department read is the one frozen onto the case when it opened, not the person's
     * department today. An exit that moves somebody out of a branch on day two must not
     * also move the clearance it was opened with into a different branch's queue.
     *
     * @param  array<string, mixed>  $rule
     * @return iterable<int, list<int>>
     */
    private function holdersOfARoleUpTheTree(ProcessCase $case, array $rule): iterable
    {
        $roleId = $this->idOfTheRoleCalled((string) ($rule['role'] ?? ''));
        $unit = $case->subjectEmploymentRecord?->orgUnit ?? $this->theDepartmentTheCaseNamed($case, $rule);

        // Nothing to scope to and nothing the step named to scope by. There is no sensible
        // narrowing left, so it resolves to nobody and warns rather than quietly widening
        // to the whole company; a process that wants everybody holding a role says so with
        // `role_global`.
        if ($roleId === null || $unit === null) {
            return;
        }

        yield from $this->holdersOfARoleFrom($roleId, $unit);
    }

    /**
     * The walk itself, from one part of the structure up.
     *
     * @return iterable<int, list<int>>
     */
    private function holdersOfARoleFrom(int $roleId, OrgUnit $unit): iterable
    {
        $ancestorIds = $unit->ancestorIds();

        yield RoleAssignment::query()
            ->where('role_id', $roleId)
            ->where(function (Builder $query) use ($unit, $ancestorIds): void {
                $query->whereNull('org_unit_id')
                    ->orWhere('org_unit_id', $unit->getKey())
                    ->orWhere(fn (Builder $reaching) => $reaching
                        ->whereIn('org_unit_id', $ancestorIds)
                        ->where('includes_descendants', true));
            })
            ->pluck('user_id')
            ->all();

        foreach ($ancestorIds as $ancestorId) {
            yield RoleAssignment::query()
                ->where('role_id', $roleId)
                ->where('org_unit_id', $ancestorId)
                ->pluck('user_id')
                ->all();
        }
    }

    /**
     * The department a case with no job row names in its own answers.
     *
     * A hiring request is about a vacancy, so there is no job row to read a department
     * from and the walk above has nothing to start from. Rather than sending the approval
     * to whoever holds the role anywhere in the company — which in a client with three
     * business lines puts one request in three inboxes and lets whoever clicks first take
     * it — the step may say **which answer on the case holds the department**, and the
     * walk starts there instead.
     *
     * It names no process, no role and no question: the step's own rule carries the name
     * of the answer, so a client writing a hiring request, a budget request or anything
     * else about nobody gets the same behaviour without a line of code.
     *
     * **The job row still wins where there is one.** An exit reads the department frozen
     * onto it on purpose, and an answer typed later must not move a clearance that was
     * opened against a branch. A vacancy has nothing frozen to read, so its department is
     * whatever the request currently says — and correcting the request after a send-back
     * moves the approval with it, which is right, because the vacancy really did move.
     *
     * A department nobody heads, or an answer naming nothing, leaves the step held by
     * nobody with a line on the case saying so. That is the existing behaviour of every
     * scoped step and it fails loudly rather than quietly.
     *
     * @param  array<string, mixed>  $rule
     */
    private function theDepartmentTheCaseNamed(ProcessCase $case, array $rule): ?OrgUnit
    {
        $question = $rule['department_from'] ?? null;

        if (! is_string($question) || $question === '') {
            return null;
        }

        $answer = $case->answersSoFar()[$question] ?? null;

        // The client's own departments and nothing else: row-level security is on the
        // table, so a number edited in a browser cannot reach another company's row.
        return is_numeric($answer) ? OrgUnit::query()->find((int) $answer) : null;
    }

    /**
     * The manager a case with nobody as its subject names in its own answers, then the line
     * above them: a candidate's "Reports to", picked when the onboarding started (module 10
     * step 3).
     *
     * The same shape as {@see self::theDepartmentTheCaseNamed()}: the step's rule carries the
     * name of the answer, so nothing here knows what an onboarding is.
     *
     * **Never the person who started the case**, at any level, on any process. A starter who
     * names themselves is passed over for their own manager. On an onboarding
     * {@see self::resolve()} passes them over at every later step as well; this keeps it true
     * on any other process that takes its manager from an answer.
     *
     * @return iterable<int, list<int>>
     */
    private function theManagerTheCaseNamed(ProcessCase $case, string $question): iterable
    {
        $answer = $case->answersSoFar()[$question] ?? null;

        // The client's own people and nothing else, as for a department: row-level security
        // is on the table.
        $managerId = is_numeric($answer) ? User::query()->whereKey((int) $answer)->value('id') : null;

        if ($managerId === null) {
            return;
        }

        $starter = [(int) $case->initiated_by];

        if ([(int) $managerId] !== $starter) {
            yield [(int) $managerId];
        }

        foreach ($this->reportingLineAbove($managerId) as $level) {
            if ($level !== $starter) {
                yield $level;
            }
        }
    }

    /**
     * A key for something remembered, stamped with the client company in scope.
     */
    private function forThisCompany(string $key): string
    {
        return (TenantContext::id() ?? '-').'|'.$key;
    }

    private function idOfTheRoleCalled(string $roleKey): ?int
    {
        $key = $this->forThisCompany($roleKey);

        if (array_key_exists($key, $this->roleIds)) {
            return $this->roleIds[$key];
        }

        $id = Role::query()->where('key', $roleKey)->value('id');

        return $this->roleIds[$key] = ($id === null ? null : (int) $id);
    }

    /**
     * Which of a level's candidates may actually act, and the only filter in this class.
     *
     * Two rules, both from the plan's own list of edge cases. A leaver's account is
     * treated as vacant, and needs no repairing anywhere: resolution runs on read, so a
     * dead account simply stops appearing. And the person a case is about is never one of
     * its approvers, however they were found — a clearance somebody grants themselves on
     * their own exit is the one signature this product cannot afford to record. Nor is
     * whoever started an onboarding or raised a hiring request: {@see self::resolve()} says
     * which person is passed over.
     *
     * @param  list<int>  $candidateIds
     * @return Collection<int, User>
     */
    private function whichOfThemCanAct(array $candidateIds, ?int $passedOverId): Collection
    {
        $candidateIds = array_values(array_unique(array_filter(
            array_map('intval', $candidateIds),
            fn (int $id) => $id !== $passedOverId,
        )));

        if ($candidateIds === []) {
            return new Collection;
        }

        sort($candidateIds);

        $answer = $this->peopleWhoCanAct[$this->forThisCompany(implode(',', $candidateIds).'|'.($passedOverId ?? '-'))] ??= User::query()
            ->whereIn('id', $candidateIds)
            ->where('active', true)
            // Somebody who never signs in is passed over like a switched-off account (module 10.2, P2).
            ->whereNotNull('work_email')
            ->orderBy('id')
            ->get();

        // Fresh copies, because a caller writes onto what it gets back — whoever a person
        // is covering for is hung on the person. Handing out the remembered copies would
        // carry one process's cover into the next one asked about.
        return $answer->map(fn (User $person): User => clone $person);
    }

    /**
     * Whoever is covering the people in this level, added beside them.
     *
     * Added rather than substituted. Rakesh being away does not mean Rakesh cannot act if
     * he looks at his mail, and it removes the question of what a cover naming somebody
     * unusable is supposed to fall back to — Priya passes the same filter everybody passes,
     * and if she fails it Rakesh is simply still there. Everything the plan asks of a cover
     * survives: the dates running out stops Priya being resolved, and Rakesh is then
     * resolved exactly as if there had never been a cover.
     *
     * **Cover is only read for people who survived the filter, and that ordering is the
     * rule rather than a convenience.** Somebody who has left the company does not resolve,
     * so nobody covers them either — an authority outliving the job it came from is the
     * thing this module refuses everywhere else, and SAP reverts an in-flight step to its
     * original holder for the same reason. The person a case is about does not resolve
     * either, so a cover cannot be used to clear their own exit on their behalf.
     *
     * **It looks one hop and stops.** A cover held by somebody who is themselves covered
     * does not travel: Chandni covering Priya, who is covering Rakesh, does not reach
     * Rakesh's steps. The model refuses writing that chain at all, and this is the half
     * that holds even for a row that arrived some other way.
     *
     * Each person added carries who they are covering, so an action taken under cover can
     * be recorded in both names without asking the question a second time.
     *
     * @param  Collection<int, User>  $people
     * @return Collection<int, User>
     */
    private function withWhoeverIsCoveringThem(Collection $people, string $processKey, ?int $passedOverId): Collection
    {
        if ($people->isEmpty()) {
            return $people;
        }

        // Every cover these people have running today, whatever it is a cover for, kept
        // and then narrowed to the one process being asked about. Asked per process it was
        // one query per process; a person is covered for a handful of processes at most, so
        // reading all of theirs at once and picking is the same rows and one query.
        $ids = $people->modelKeys();

        sort($ids);

        $covers = ($this->coversFor[$this->forThisCompany(implode(',', $ids))] ??= Delegation::query()
            ->whereIn('user_id', $ids)
            ->asOf(CarbonImmutable::now())
            ->orderBy('user_id')
            ->get())
            ->where('process_key', $processKey)
            ->values();

        if ($covers->isEmpty()) {
            return $people;
        }

        $away = $people->keyBy(fn (User $person) => (int) $person->getKey());

        $standingIn = $this->whichOfThemCanAct($covers->pluck('delegate_id')->all(), $passedOverId)
            ->reject(fn (User $delegate) => $away->has((int) $delegate->getKey()))
            ->each(function (User $delegate) use ($covers, $away): void {
                // Whose queue this is. Somebody covering two people at once is answered by
                // the first of them, which keeps the record definite; a second name in the
                // same breath would read as one approval given twice.
                $for = $covers->first(
                    fn (Delegation $cover) => (int) $cover->delegate_id === (int) $delegate->getKey()
                );

                $delegate->setRelation('coveringFor', $away->get((int) $for->user_id));
            });

        return $people->concat($standingIn)->values();
    }

    /**
     * The client's stand-in, and the warning that says the step got this far.
     *
     * The stand-in passes through the same filter as everybody else, which is what makes
     * the four ways the setting can go stale cost no code at all: an id whose account was
     * never created finds nothing, an id belonging to another client is invisible inside
     * this client's scope, a deactivated account is filtered, and the stand-in who happens
     * to be the person leaving is dropped. Any of those leaves the step held by nobody,
     * which is still a warned, open step and never a pass.
     *
     * @return Collection<int, User>
     */
    private function theStandIn(ProcessCase $case, ProcessStep $step, ?int $passedOverId): Collection
    {
        $standIn = $this->whoeverStandsIn($passedOverId);

        $this->warnOnce($case, $step, $standIn->first());

        return $standIn;
    }

    /** @return Collection<int, User> */
    private function whoeverStandsIn(?int $passedOverId): Collection
    {
        $configured = app(Settings::class)->get(self::StandInSetting);

        return $this->whichOfThemCanAct(
            $configured === null ? [] : [(int) $configured],
            $passedOverId,
        );
    }

    /**
     * Put one line on the case's own record saying this step has nobody holding it, and
     * put it there once.
     *
     * Once, because resolution runs every time a queue is read: a client who has left a
     * role vacant for a fortnight would otherwise have thousands of identical lines in the
     * one record this product asks a tribunal to read. The check costs a read of this
     * case's warnings, and it is only ever paid on the path where something is already
     * wrong — a step whose people were found never comes here at all.
     */
    private function warnOnce(ProcessCase $case, ProcessStep $step, ?User $standIn): void
    {
        $alreadySaid = CaseEvent::query()
            ->where('case_id', $case->getKey())
            ->where('type', self::NobodyHoldsItEvent)
            ->pluck('payload')
            ->contains(fn (mixed $payload) => (((array) $payload)['sequence'] ?? null) === $step->sequence);

        if ($alreadySaid) {
            return;
        }

        CaseEvent::create([
            'case_id' => $case->getKey(),
            'actor_id' => null,
            'type' => self::NobodyHoldsItEvent,
            'payload' => [
                'step' => $step->name,
                'sequence' => $step->sequence,
                'looked_for' => (array) $step->assignee_rule,
                'held_by_the_stand_in' => $standIn !== null,
                'stand_in_id' => $standIn?->getKey(),
            ],
        ]);
    }
}

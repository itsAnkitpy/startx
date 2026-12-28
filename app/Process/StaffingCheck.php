<?php

namespace App\Process;

use App\Models\OrgUnit;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;

/**
 * Whether anybody is there to do a process's steps, asked as somebody makes it live
 * (module 12, proposal 14).
 *
 * Apart from {@see PublishCheck} because it is about today's people and not about what was
 * written: the same version can pass in March and fail in June. So it is asked on the screen's
 * "Make live" only. Our own command and the demo seeders make a process live before the people
 * are in, and a role that empties later is caught at run time by the fallback person.
 *
 * It asks who holds a job through {@see AssigneeResolver}, the way a case does.
 */
final readonly class StaffingCheck
{
    /** How many parts of the company one warning names before it says how many more there are. */
    private const PartsNamed = 10;

    private AssigneeResolver $people;

    public function __construct(private ProcessTemplate $template)
    {
        $this->people = new AssigneeResolver;
    }

    /**
     * The jobs nobody in the whole company can do today, each with its steps. These stop it
     * going live. Keyed by the job itself, which is all the list of processes has room for.
     *
     * A late step's extra person is one of them: with nobody there the step would reach nobody
     * new, and the only sign of it would be a step sitting late.
     *
     * @return array<string, string>
     */
    public function jobsNobodyHolds(): array
    {
        $names = $this->roleNames();
        $problems = [];

        // Two roles may carry the same name, and one role may do a step and pick up another
        // when it is late. Everything about one name is said under it.
        $say = function (string $name, string $problem) use (&$problems): void {
            $problems[$name] = (isset($problems[$name]) ? $problems[$name].' ' : '').$problem;
        };

        foreach (['assignee_rule' => 'which does %s', 'escalate_to' => 'which gets %s when it is late'] as $rule => $words) {
            foreach ($this->stepsByRole($rule, 'role_in_scope', 'role_global') as $role => $steps) {
                if ($this->people->whoHoldsTheRole((string) $role)->isNotEmpty()) {
                    continue;
                }

                $does = sprintf($words, $this->listed($steps));

                $say($names[$role] ?? (string) $role, isset($names[$role])
                    ? "Nobody who can sign in holds the role \"{$names[$role]}\", {$does}. Give it to somebody first."
                    : "There is no role called \"{$role}\", {$does}.");
            }
        }

        foreach (['assignee_rule' => '%s does %s', 'escalate_to' => '%s gets %s when it is late'] as $rule => $words) {
            foreach ($this->template->steps as $step) {
                $email = (string) ($step->{$rule}['email'] ?? '');

                if (($step->{$rule}['kind'] ?? null) === 'specific_user' && ! $this->people->canAct($email)) {
                    $say($email, sprintf($words, $email, $this->listed([$step])).' and cannot sign in. Choose somebody else.');
                }
            }
        }

        return $problems;
    }

    /**
     * The parts of the company with nobody of their own in a job and nobody above them, so its
     * steps there go to the fallback person. Worth knowing, and no reason to stop: one vacancy
     * at one of twenty branches would otherwise hold up the whole company.
     *
     * @return list<string>
     */
    public function gaps(): array
    {
        $names = $this->roleNames();
        $gaps = [];

        foreach ($this->stepsByRole('assignee_rule', 'role_in_scope') as $role => $steps) {
            $parts = $this->people->partsWhereNobodyHolds((string) $role)->map(fn (OrgUnit $unit): string => $unit->name);

            // A job nobody holds anywhere is a reason to stop, and is said there.
            if ($parts->isEmpty() || $this->people->whoHoldsTheRole((string) $role)->isEmpty()) {
                continue;
            }

            $more = $parts->count() - self::PartsNamed;
            $where = $more > 0
                ? $parts->take(self::PartsNamed)->join(', ')." and {$more} more"
                : $parts->join(', ', ' and ');

            $gaps[] = "Nobody is \"{$names[$role]}\" for {$where}. There, {$this->listed($steps)} will go to "
                .($this->people->theFallbackPerson()?->name ?? 'the person who picks up steps nobody holds').'.';
        }

        return $gaps;
    }

    public function hasAFallbackPerson(): bool
    {
        return $this->people->theFallbackPerson() !== null;
    }

    /** @return array<string, list<ProcessStep>> the steps each role is named on by this rule, in order */
    private function stepsByRole(string $rule, string ...$kinds): array
    {
        $byRole = [];

        foreach ($this->template->steps as $step) {
            if (in_array($step->{$rule}['kind'] ?? null, $kinds, true)) {
                $byRole[(string) ($step->{$rule}['role'] ?? '')][] = $step;
            }
        }

        return $byRole;
    }

    /** @return array<string, string> */
    private function roleNames(): array
    {
        return Role::query()->pluck('name', 'key')->all();
    }

    /** @param  list<ProcessStep>  $steps */
    private function listed(array $steps): string
    {
        return collect($steps)->map(fn (ProcessStep $step): string => "\"{$step->name}\"")->join(', ', ' and ');
    }
}

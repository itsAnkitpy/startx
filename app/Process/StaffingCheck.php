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
     * @return array<string, string>
     */
    public function jobsNobodyHolds(): array
    {
        $names = $this->roleNames();
        $problems = [];

        foreach ($this->stepsByRole() as $role => $steps) {
            if ($this->people->whoHoldsTheRole((string) $role)->isNotEmpty()) {
                continue;
            }

            // Two roles may carry the same name, and then both are said under it.
            $name = $names[$role] ?? $role;
            $problems[$name] = (isset($problems[$name]) ? $problems[$name].' ' : '').(isset($names[$role])
                ? "Nobody who can sign in holds the role \"{$names[$role]}\", which does {$this->listed($steps)}. Give it to somebody first."
                : "There is no role called \"{$role}\", which does {$this->listed($steps)}.");
        }

        foreach ($this->template->steps as $step) {
            $email = $step->assignee_rule['email'] ?? null;

            if (($step->assignee_rule['kind'] ?? null) === 'specific_user' && ! $this->people->canAct((string) $email)) {
                $problems[$email] = "{$email} does {$this->listed([$step])} and cannot sign in. Choose somebody else.";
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

        foreach ($this->stepsByRole('role_in_scope') as $role => $steps) {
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

    /** @return array<string, list<ProcessStep>> the steps each role does, in order */
    private function stepsByRole(string ...$kinds): array
    {
        $kinds = $kinds ?: ['role_in_scope', 'role_global'];
        $byRole = [];

        foreach ($this->template->steps as $step) {
            if (in_array($step->assignee_rule['kind'] ?? null, $kinds, true)) {
                $byRole[(string) ($step->assignee_rule['role'] ?? '')][] = $step;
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

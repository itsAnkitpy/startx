<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\FormField;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The steps of a draft as the screen that edits them holds them, and the one way they are written
 * back (module 12 step 2).
 *
 * What no box covers yet, a step's questions, conditions, letters, posts and tickets, is carried
 * from the stored step and saved as it was.
 *
 * Steps are told apart by their own row while somebody moves them about, because other steps
 * refer to them by number: "send it back to step 3" has to follow step 3 to wherever it goes.
 */
final class DraftSteps
{
    /** The actions that name another step by its number. */
    private const NamesAStep = ['send_back_to', 'opened_by_step'];

    /** @var Collection<int, ProcessStep> by their own id, in order */
    private Collection $stored;

    public function __construct(private readonly ProcessTemplate $draft)
    {
        $this->read();
    }

    /** A step as it is stored, or null for one added on the screen and not saved yet. */
    public function stored(int|string|null $id): ?ProcessStep
    {
        return $this->stored->get((int) $id);
    }

    /**
     * What the boxes open with, one row for each step in order.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $above = null;
        $rows = [];

        foreach ($this->stored as $step) {
            $hours = $step->sla_hours;
            $inDays = $hours === null || $hours % 24 === 0;

            $rows[] = [
                'id' => $step->getKey(),
                'name' => $step->name,
                'beside' => $above?->group_no === $step->group_no,
                ...$this->whoIsIn('', (array) $step->assignee_rule),
                'besides' => array_values(array_diff((array) $step->allowed_outcomes, ['approved'])),
                // The clock counts a working day as twenty-four hours.
                'limit' => $hours === null ? null : ($inDays ? intdiv($hours, 24) : $hours),
                'limit_in' => $inDays ? 'days' : 'hours',
                'chased' => $this->percentages($step),
                ...$this->whoIsIn('late_', (array) $step->escalate_to),
            ];

            $above = $step;
        }

        return $rows;
    }

    /** What the draft held, so that a save can tell whether anybody has saved it since. */
    public function mark(): string
    {
        return md5((string) json_encode($this->stored->map(fn (ProcessStep $step): array => $step->getAttributes())->values()));
    }

    /**
     * When a step is chased, as whole percentages of its time limit. The standard ones where it
     * names none of its own.
     *
     * @return list<string>
     */
    public function percentages(?ProcessStep $step): array
    {
        return array_map(
            fn (mixed $part): string => (string) round((float) $part * 100),
            array_values((array) ($step?->reminder_rule['nudge_at'] ?? AvailableSteps::NudgeAt)),
        );
    }

    /**
     * Whether who does it is not the company's to change: the start of an onboarding belongs to
     * whoever starts it, and only the candidate answers their own offer.
     */
    public function itsPersonIsFixed(?ProcessStep $step): bool
    {
        return $step !== null && (($step->assignee_rule['kind'] ?? null) === 'initiator' || $step->answers() !== null);
    }

    /**
     * Whether what may be answered is not theirs to change: a document is accepted or declined,
     * and the step a request or an onboarding opens with is answered by raising it.
     */
    public function itsAnswersAreFixed(?ProcessStep $step): bool
    {
        return $step !== null && ($step->answers() !== null || $this->startsIt($step));
    }

    /** Whether this step is answered as the case opens. An exit has none: raising it answers nothing. */
    public function startsIt(?ProcessStep $step): bool
    {
        return $step !== null && $this->draft->subject_kind !== 'employee' && $step->is($this->stored->first());
    }

    /**
     * What a step may offer besides approving, for whoever does it.
     *
     * A link offers no hold and no sending back, which the engine refuses there, and a leaver is
     * not offered a rejection, because it would end their own exit. One a step already offers to
     * the same people is kept on the list, so opening the screen never takes it away.
     *
     * @return list<string>
     */
    public function mayAlsoOffer(?ProcessStep $stored, ?string $kind): array
    {
        $offers = match (true) {
            // An exit's hold can be closed without approving, and then no letter would go out.
            $kind !== 'external' && $this->draft->subject_kind === 'employee' && filled($stored?->issues()) => ['rejected', 'sent_back'],
            $kind !== 'external' => ['rejected', 'held', 'sent_back'],
            $this->draft->subject_kind === 'candidate' => ['rejected'],
            default => [],
        };

        if (($stored?->assignee_rule['kind'] ?? null) === $kind) {
            array_push($offers, ...array_diff((array) $stored?->allowed_outcomes, ['approved']));
        }

        return array_values(array_intersect(ProcessStep::ChoosableOutcomes, $offers));
    }

    /**
     * Why a stored step cannot be deleted, with the others as they stand on the screen. Empty
     * when it can.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return list<string>
     */
    public function whyItStays(ProcessStep $step, array $rows): array
    {
        return $this->whatNeeds($step, $this->stepsFrom($rows));
    }

    /**
     * Refuse whoever read this draft before a colleague saved, reset or made it live, and hold
     * it still for the rest of the transaction.
     */
    public function refuseIfChangedSince(string $openedOn): void
    {
        $this->draft->holdAsADraft();
        $this->read();

        if ($this->mark() === $openedOn) {
            return;
        }

        $this->draft->refresh();

        throw ProcessRefused::somebodySavedItFirst(
            $this->draft->savedBy?->name ?? 'Somebody',
            $this->draft->updated_at->setTimezone($this->draft->tenant->timezone)->format('H:i \o\n j F'),
        );
    }

    /**
     * Write the steps back in the order they are in, numbered afresh.
     *
     * All of it or none of it, and only onto the draft this person opened. The rows are written
     * again rather than changed one by one: a number is unique within a version, so two steps
     * could not otherwise change places, and nothing points at a draft's rows.
     *
     * @param  array<array<string, mixed>>  $rows
     */
    public function save(array $rows, string $openedOn, User $by): void
    {
        DB::transaction(function () use ($rows, $openedOn, $by): void {
            $this->refuseIfChangedSince($openedOn);

            // The screen never sends one stored step twice. A browser could, and would copy its letters.
            $rows = collect($rows)->values()
                ->unique(fn (array $row, int $at): int|string => $this->stored($row['id'] ?? null)?->getKey() ?? "new {$at}")
                ->values()->all();
            $steps = $this->stepsFrom($rows);

            // Asked on the screen as somebody presses delete, and again here, because a browser
            // can leave a row out without pressing it.
            foreach ($this->stored->except($steps->map->getKey()->filter()->all()) as $gone) {
                $why = $this->whatNeeds($gone, $steps);

                if ($why !== []) {
                    throw ProcessRefused::thatStepStays($gone->name, $why);
                }
            }

            $this->number($steps, $rows);

            $asked = $this->stored->pluck('form_definition_id')->filter()->all();
            $this->draft->steps()->delete();

            $steps->each(function (ProcessStep $step): void {
                $row = $step->replicate(['tenant_id']);
                $row->template_id = $this->draft->getKey();
                $row->save();
            });

            ProcessTemplate::dropTheUnasked($asked);
            $this->draft->wasSavedBy($by);
        });
    }

    private function read(): void
    {
        $this->stored = $this->draft->steps()->with('form.fields')->get()->keyBy('id')->toBase();
    }

    /**
     * @param  array<array<string, mixed>>  $rows
     * @return Collection<int, ProcessStep> not saved, in the order of the rows
     */
    private function stepsFrom(array $rows): Collection
    {
        return collect($rows)->values()->map($this->stepFrom(...));
    }

    /**
     * One row put onto a copy of its stored step. A box the screen did not offer is not in the
     * row, and what it covers stays as stored.
     *
     * @param  array<string, mixed>  $row
     */
    private function stepFrom(array $row): ProcessStep
    {
        $stored = $this->stored($row['id'] ?? null);
        $step = $stored === null ? new ProcessStep([
            'participant_kind' => 'internal', 'assignee_rule' => [], 'allowed_outcomes' => ['approved'],
            'open_conditions' => [], 'on_open' => [], 'on_complete' => [],
        ]) : clone $stored;

        $step->name = trim((string) ($row['name'] ?? ''));

        if (filled($row['kind'] ?? null) && ! $this->itsPersonIsFixed($stored)) {
            $step->assignee_rule = $this->rule('', $row, (array) $step->assignee_rule);
            $step->participant_kind = $row['kind'] === 'external' ? 'external' : 'internal';
        }

        if (! $this->itsAnswersAreFixed($stored)) {
            $may = $this->mayAlsoOffer($stored, $step->assignee_rule['kind'] ?? null);

            $step->allowed_outcomes = array_values(array_intersect(
                ProcessStep::ChoosableOutcomes,
                ['approved', ...array_intersect($may, (array) ($row['besides'] ?? []))],
            ));
        }

        // Nothing is sent back from a step that no longer offers it, so it stops needing the
        // step it named.
        if (! in_array('sent_back', $step->allowed_outcomes, true)) {
            $step->on_complete = array_values(array_filter(
                (array) $step->on_complete,
                fn (mixed $action): bool => ! isset($action['send_back_to']),
            ));
        }

        // A request about nobody has no working days to count, so its limits are not offered
        // on the screen and stay as they are.
        if ($this->draft->subject_kind !== 'none') {
            $this->timeIt($step, $stored, $row);
        }

        return $step;
    }

    /** @param  array<string, mixed>  $row */
    private function timeIt(ProcessStep $step, ?ProcessStep $stored, array $row): void
    {
        $step->sla_hours = filled($row['limit'] ?? null)
            ? (int) $row['limit'] * (($row['limit_in'] ?? 'days') === 'hours' ? 1 : 24)
            : null;

        $chased = array_map(intval(...), array_values((array) ($row['chased'] ?? [])));
        $asStored = array_map(intval(...), $this->percentages($stored));
        sort($chased);
        sort($asStored);

        // Neither means anything without a limit, and "Make live" refuses both.
        $step->reminder_rule = match (true) {
            $step->sla_hours === null => null,
            $chased === $asStored => $stored?->reminder_rule,
            default => ['nudge_at' => array_map(fn (int $part): float => $part / 100, $chased)],
        };

        // Nobody else can answer a link, however late it is.
        $step->escalate_to = $step->sla_hours !== null && $step->participant_kind === 'internal' && filled($row['late_kind'] ?? null)
            ? $this->rule('late_', $row, (array) $stored?->escalate_to)
            : null;
    }

    /**
     * Who a step goes to, as the boxes say it.
     *
     * With nobody on record yet, the department is the one the hiring request asked for and the
     * manager is the one picked as the onboarding started, both questions that are always asked.
     * A rule already naming another question keeps it.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $was
     * @return array<string, string>
     */
    private function rule(string $box, array $row, array $was): array
    {
        $kind = (string) $row["{$box}kind"];
        $was = ($was['kind'] ?? null) === $kind ? $was : [];
        $nobodyOnRecord = $this->draft->subject_kind !== 'employee';

        return array_filter([
            ...$was,
            'kind' => $kind,
            'role' => in_array($kind, ['role_in_scope', 'role_global'], true) ? (string) ($row["{$box}role"] ?? '') : null,
            'email' => $kind === 'specific_user' ? (string) ($row["{$box}email"] ?? '') : null,
            'department_from' => $was['department_from'] ?? ($kind === 'role_in_scope' && $nobodyOnRecord ? 'department' : null),
            'manager_from' => $was['manager_from'] ?? ($kind === 'reporting_manager' && $nobodyOnRecord ? 'reports_to' : null),
        ], fn (mixed $part): bool => $part !== null);
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, string|null>
     */
    private function whoIsIn(string $box, array $rule): array
    {
        return [
            "{$box}kind" => $rule['kind'] ?? null,
            "{$box}role" => $rule['role'] ?? null,
            "{$box}email" => $rule['email'] ?? null,
        ];
    }

    /**
     * Number the steps in the order they are in, and move every number that names one of them.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @param  list<array<string, mixed>>  $rows
     */
    private function number(Collection $steps, array $rows): void
    {
        $nowAt = [];
        $group = 0;

        foreach ($steps as $position => $step) {
            $group += $position > 0 && ($rows[$position]['beside'] ?? false) ? 0 : 1;

            if ($step->exists) {
                $nowAt[$step->sequence] = $position + 1;
            }

            $step->sequence = $position + 1;
            $step->group_no = $group;
        }

        $renumbered = function (mixed $action) use ($nowAt): mixed {
            foreach (self::NamesAStep as $name) {
                if (isset($action[$name])) {
                    $action[$name] = $nowAt[(int) $action[$name]] ?? $action[$name];
                }
            }

            return $action;
        };

        foreach ($steps as $step) {
            $step->on_open = array_map($renumbered, (array) $step->on_open);
            $step->on_complete = array_map($renumbered, (array) $step->on_complete);
        }
    }

    /**
     * What would break without this step: StartX itself, or another step still on the list.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string> one sentence each
     */
    private function whatNeeds(ProcessStep $step, Collection $steps): array
    {
        if ($this->draft->key === Onboarding::Process && $step->createsThePerson()) {
            return ['It adds the employee and their account, so without it an onboarding would finish with nobody added.'];
        }

        $locked = Onboarding::AskedOnTheFirstStep[$this->draft->key] ?? [];

        if ($locked !== [] && array_diff_key($locked, $this->asks($step)) === []) {
            return ['StartX uses its answers later: '.collect($locked)->map(fn (string $question): string => "\"{$question}\"")->join(', ', ' and ').'.'];
        }

        $rest = $steps->reject(fn (ProcessStep $other): bool => $other->is($step));
        $onlyAskedHere = array_diff_key($this->asks($step), ...$rest->map($this->asks(...))->all());
        $why = [];

        foreach ($rest as $other) {
            $named = "\"{$other->name}\"";

            if ($other->sendsBackTo() === $step->sequence) {
                $why[] = "{$named} sends cases back to it. Untick \"Send it back\" on that step first.";
            }

            if (in_array($step->sequence, $this->ticketsClosedBy($other), true)) {
                $why[] = "{$named} closes the ticket it opens.";
            }

            if ($other->answers() !== null && in_array($other->answers(), $step->issues(), true)
                && ! $rest->contains(fn (ProcessStep $one): bool => in_array($other->answers(), $one->issues(), true))) {
                $why[] = "{$named} answers the letter it issues. Delete that step first.";
            }

            foreach (array_intersect_key($onlyAskedHere, array_flip($this->answersReadBy($other))) as $question) {
                $why[] = "{$named} uses the answer to \"{$question}\", which only this step asks.";
            }
        }

        return $why;
    }

    /** @return array<string, string> each question's words by its key */
    private function asks(ProcessStep $step): array
    {
        return ($step->form?->fields ?? collect())
            ->mapWithKeys(fn (FormField $field): array => [$field->key => $field->label])
            ->all();
    }

    /** @return list<int> the steps whose tickets this one closes, by number */
    private function ticketsClosedBy(ProcessStep $step): array
    {
        return array_map('intval', array_column([...(array) $step->on_open, ...(array) $step->on_complete], 'opened_by_step'));
    }

    /** @return list<string> the questions this step reads to know whether to open and whose it is, by key */
    private function answersReadBy(ProcessStep $step): array
    {
        $conditions = collect((array) $step->open_conditions)
            ->flatMap(fn (mixed $set): array => array_filter((array) $set, 'is_array'))
            ->where('source', 'payload')
            ->pluck('field');

        return collect([(array) $step->assignee_rule, (array) $step->escalate_to])
            ->flatMap(fn (array $rule): array => [$rule['department_from'] ?? null, $rule['manager_from'] ?? null])
            ->merge($conditions)
            ->filter(fn (mixed $key): bool => is_string($key))
            ->unique()
            ->values()
            ->all();
    }
}

<?php

namespace App\Process;

use App\Models\Designation;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\Office;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\SettlementLine;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * One version of a process, said in plain words for the administrator reading it (module 12
 * step 1): who does each step, what they may answer, when it opens, what it asks and what it
 * does by itself.
 *
 * Everything a step can hold is said, including what no screen can change yet, because what is
 * not said here is what somebody makes live without knowing. A rule nothing here knows how to
 * say is said to be unknown rather than left out.
 */
final class ProcessInWords
{
    /** @var array<string, string> each role's name by its key */
    private array $roles;

    /** @var array<string, string> each question's words by its key, across the whole process */
    private array $questions;

    public function __construct(private readonly ProcessTemplate $process)
    {
        $process->loadMissing('steps.form.fields');

        $this->roles = Role::query()->pluck('name', 'key')->all();
        $this->questions = $this->fields()->pluck('label', 'key')->all();
    }

    /**
     * @return list<array{step: string, who: string, may: string, opens: string, only_if: string|null, limit: string, asks: list<string>, does: list<string>}>
     */
    public function steps(): array
    {
        return $this->process->steps->map(fn (ProcessStep $step): array => [
            'step' => "{$step->sequence}. {$step->name}",
            'who' => ucfirst($this->who((array) $step->assignee_rule)),
            'may' => $this->mayAnswer($step),
            'opens' => $this->opens($step),
            'only_if' => ($onlyIf = $this->onlyIf($step)) === null ? null : ucfirst($onlyIf),
            'limit' => $this->limit($step),
            'asks' => ($step->form?->fields ?? collect())->map($this->asks(...))->values()->all(),
            'does' => $this->does($step),
        ])->values()->all();
    }

    /** What has to be answered for a question to be asked at all, or null when it always is. */
    public function askedOnlyIf(FormField $field): ?string
    {
        $sets = array_filter((array) $field->visible_if);

        return $sets === [] ? null : 'only if '.$this->either($sets);
    }

    /** What this process is about, for the top of its page. */
    public function about(): string
    {
        return match ($this->process->subject_kind) {
            'employee' => 'Somebody leaving the company',
            'candidate' => 'Somebody joining the company',
            default => 'A request, not a person',
        };
    }

    /** @param  array<string, mixed>  $rule */
    private function who(array $rule): string
    {
        $role = '"'.($this->roles[$rule['role'] ?? ''] ?? $rule['role'] ?? '').'"';
        $them = $this->them();

        return match ($rule['kind'] ?? null) {
            'reporting_manager' => isset($rule['manager_from'])
                ? "the person chosen in {$this->question($rule['manager_from'])}"
                : "the manager of {$them}",
            'initiator' => 'whoever starts it',
            'initiators_manager' => 'the manager of whoever started it',
            'role_in_scope' => isset($rule['department_from'])
                ? "{$role} for the department chosen in {$this->question($rule['department_from'])}"
                : "{$role} for the department of {$them}",
            'role_global' => "anybody with the role {$role}",
            'specific_user' => $this->person((string) ($rule['email'] ?? '')),
            'external' => "{$them}, through a link with no sign-in",
            default => 'nobody this page can name',
        };
    }

    private function them(): string
    {
        return match ($this->process->subject_kind) {
            'employee' => 'the person leaving',
            'candidate' => 'the candidate',
            default => 'the person outside the company',
        };
    }

    private function person(string $email): string
    {
        $person = User::query()->where('work_email', $email)->first();

        return $person === null ? $email : "{$person->name} ({$email})";
    }

    private function mayAnswer(ProcessStep $step): string
    {
        $document = $step->answers() === null ? null : strtolower(IssuedDocument::nameOf($step->answers()));

        return collect((array) $step->allowed_outcomes)
            ->map(fn (string $outcome): string => match ($outcome) {
                'approved' => $document === null ? 'Approve' : "Accept the {$document}",
                'rejected' => 'Reject, which ends it',
                'held' => 'Put on hold',
                'sent_back' => match (true) {
                    $document !== null => "Decline the {$document}",
                    $step->sendsBackTo() !== null => "Send back to {$this->theStepAt($step->sendsBackTo())}",
                    default => 'Send back to an earlier step',
                },
                default => $outcome,
            })
            ->join('. ').'.';
    }

    private function opens(ProcessStep $step): string
    {
        $steps = $this->process->steps;
        $beside = $steps->where('group_no', $step->group_no)->reject(fn (ProcessStep $other): bool => $other->is($step));

        $when = $steps->min('group_no') === $step->group_no
            ? 'As soon as it starts'
            : 'When every step before it is done';

        if ($beside->isNotEmpty()) {
            $when .= ', at the same time as '.($beside->count() === 1 ? 'step ' : 'steps ').$beside->pluck('sequence')->join(', ', ' and ');
        }

        $onlyIf = $this->onlyIf($step);

        return $onlyIf === null ? $when.'.' : "{$when}, and {$onlyIf}";
    }

    /** What has to be true for this step to be asked for at all, or null when it always is. */
    private function onlyIf(ProcessStep $step): ?string
    {
        $sets = array_filter((array) $step->open_conditions);

        return $sets === [] ? null : 'only if '.$this->either($sets).'. Otherwise it is skipped.';
    }

    /** Another step by its name, because its number changes as steps are moved. */
    private function theStepAt(int $sequence): string
    {
        $named = $this->process->steps->firstWhere('sequence', $sequence)?->name;

        return $named === null ? "step {$sequence}, which is not here" : "\"{$named}\"";
    }

    private function limit(ProcessStep $step): string
    {
        if ($step->sla_hours === null) {
            return 'None.';
        }

        // The clock counts a working day as twenty-four hours, so whole days read as days.
        $said = $step->sla_hours % 24 === 0
            ? $this->counted(intdiv($step->sla_hours, 24), 'working day')
            : $this->counted($step->sla_hours, 'hour').' of working days';

        $counted = $step->sla_from !== ProcessStep::FromOpening;
        $onARequest = $this->process->subject_kind === 'none';

        if ($counted) {
            $day = $this->process->subject_kind === 'candidate' ? 'the joining day' : 'the last working day';
            $said = $step->sla_hours === 0 ? "On {$day}" : "{$said} {$step->sla_from} {$day}";
        }

        // The working days counted are those {@see ProcessCase::calendar()} names.
        if ($onARequest) {
            $said .= ' at the office of whoever raised it';
        }

        $chased = (array) ($step->reminder_rule['nudge_at'] ?? AvailableSteps::NudgeAt);

        if ($chased !== []) {
            $said .= ', chased '.collect($chased)->map(fn (mixed $part): string => round((float) $part * 100).'%')->join(', ', ' and ').' of the way '.($counted ? 'there' : 'through');
        }

        return $said.'.'
            .(($step->escalate_to ?? []) === [] ? '' : ' When it is late, '.$this->who((array) $step->escalate_to).' can do it too.')
            .($onARequest ? ' No limit if they have no office.' : '');
    }

    private function counted(int $count, string $what): string
    {
        return $count.' '.$what.($count === 1 ? '' : 's');
    }

    private function asks(FormField $field): string
    {
        $onlyIf = $this->askedOnlyIf($field);

        $notes = array_filter([
            $field->required ? 'must be answered' : null,
            $this->choices($field),
            $this->limits($field),
            match ($field->settles_as) {
                SettlementLine::Recovery => 'taken from their settlement',
                SettlementLine::Payable => 'added to their settlement',
                default => null,
            },
            $onlyIf === null ? null : "asked {$onlyIf}",
        ]);

        return $field->label.($notes === [] ? '' : ' ('.implode(', ', $notes).')');
    }

    /** What may be picked, or null for a question nobody picks from a list the company wrote. */
    private function choices(FormField $field): ?string
    {
        if (! in_array($field->type, FormField::TypesWithChoices, true)) {
            return null;
        }

        $choices = collect($field->choices())->map(fn (string $choice): string => "\"{$this->value($choice, null, $field)}\"");

        return $choices->isEmpty()
            ? 'no choices yet'
            : ($field->type === FormField::Select ? 'one of ' : 'any of ').$choices->join(', ', ' or ');
    }

    /** The limits written on a question, and only those {@see StepForm} holds an answer to. */
    private function limits(FormField $field): ?string
    {
        $limits = array_filter(Arr::only((array) $field->validation, DraftSteps::Limits[$field->type] ?? []), is_numeric(...));
        $said = array_map(fn (mixed $limit): string => $this->value($limit, null, $field), $limits);

        return match (true) {
            (int) ($limits['max_length'] ?? 0) > 0 => 'at most '.$this->counted((int) $limits['max_length'], 'letter'),
            isset($said['min'], $said['max']) => "from {$said['min']} to {$said['max']}",
            isset($said['min']) => "at least {$said['min']}",
            isset($said['max']) => "at most {$said['max']}",
            default => null,
        };
    }

    /** @return list<string> */
    private function does(ProcessStep $step): array
    {
        $said = [];

        foreach (['as it opens' => $step->on_open, 'once it is done' => $step->on_complete] as $when => $actions) {
            foreach ((array) $actions as $action) {
                $said[] = $this->action((array) $action, $when);
            }
        }

        return array_values(array_filter($said));
    }

    /** @param  array<string, mixed>  $action */
    private function action(array $action, string $when): ?string
    {
        $connection = '"'.($action['connection'] ?? '').'"';

        return match (true) {
            // Both are said under what may be answered.
            isset($action['answer']), isset($action['send_back_to']) => null,
            isset($action['issue']) => 'Issues the '.strtolower(IssuedDocument::nameOf((string) $action['issue'])).'.',
            ($action['create'] ?? null) === 'person' => 'Adds the employee and their account.',
            ($action['action'] ?? null) === Outbox::Post => "Posts a message through the connection {$connection} {$when}: \"".($action['message'] ?? '').'"',
            ($action['action'] ?? null) === Outbox::OpenATicket => "Opens a ticket through the connection {$connection} {$when}: \"".($action['title'] ?? '').'"'
                .(blank($action['details'] ?? null) ? '.' : ", with the details \"{$action['details']}\".")
                .(($action[Outbox::ApprovesWhenClosed] ?? false) ? ' The step is approved when that ticket is closed.' : ''),
            ($action['action'] ?? null) === Outbox::CloseATicket => 'Closes the ticket '.(isset($action['opened_by_step']) ? $this->theStepAt((int) $action['opened_by_step']) : 'this step').' opened, '.$when.'.',
            default => 'Does something this page cannot describe yet, '.$when.'.',
        };
    }

    /**
     * Any one of the sets, each of them whole.
     *
     * @param  array<mixed>  $sets
     */
    private function either(array $sets): string
    {
        return collect($sets)
            ->map(fn (mixed $set): string => collect((array) $set)
                ->map(fn (mixed $condition): string => $this->condition((array) $condition))
                ->join(' and '))
            ->join(', or ');
    }

    /** @param  array<string, mixed>  $condition */
    private function condition(array $condition): string
    {
        $name = (string) ($condition['field'] ?? '');
        $facts = match ($condition['source'] ?? null) {
            'subject' => ProcessCase::SubjectFacts,
            'case' => ProcessCase::ExitFacts,
            default => null,
        };
        $said = ($facts === null ? $this->question($name).$this->askedOn($condition) : ($facts[$name] ?? "\"{$name}\""))
            .' '.(Comparison::Words[$condition['operator'] ?? ''] ?? 'compares in an unknown way with');

        if (($condition['operator'] ?? null) === 'is_set') {
            return $said;
        }

        if (isset($condition['setting'])) {
            return $said.' '.$this->setting((string) $condition['setting']);
        }

        $field = $facts === null ? $this->fields()->firstWhere('key', $name) : null;

        return $said.' '.collect(Arr::wrap($condition['value'] ?? null))
            ->map(fn (mixed $value): string => $this->value($value, $facts === null ? null : $name, $field))
            ->join(', ', ' or ');
    }

    /**
     * Which step asks for the answer a step waits on, said only where several ask it in the same
     * words. A question's own condition has no source, and looks at its own step.
     *
     * @param  array<string, mixed>  $condition
     */
    private function askedOn(array $condition): string
    {
        $label = $this->questions[$condition['field'] ?? ''] ?? null;

        if (! isset($condition['source']) || count(array_keys($this->questions, $label, true)) < 2) {
            return '';
        }

        $asks = $this->process->steps->first(fn (ProcessStep $step): bool => (bool) $step->form?->fields->contains('key', $condition['field']));

        return " on \"{$asks?->name}\"";
    }

    /** A setting as the figure it stands at today, and what the Settings screen calls it. */
    private function setting(string $key): string
    {
        if (! Settings::isDeclared($key)) {
            return "\"{$key}\"";
        }

        $declaration = Settings::declarationOf($key);
        $value = app(Settings::class)->get($key);

        return ($declaration->type === 'money' ? $this->money($value) : $this->value($value, null, null))
            ." (\"{$declaration->label}\" in Settings)";
    }

    private function value(mixed $value, ?string $fact, ?FormField $field): string
    {
        $unit = match (true) {
            $fact === 'org_unit_id', $field?->type === FormField::OrgUnitPicker => OrgUnit::class,
            $fact === 'designation_id', $field?->type === FormField::DesignationPicker => Designation::class,
            $fact === 'office_id', $field?->type === FormField::OfficePicker => Office::class,
            $field?->type === FormField::UserPicker => User::class,
            default => null,
        };

        return match (true) {
            is_bool($value) => $value ? 'yes' : 'no',
            $value === null => 'nothing',
            $unit !== null && is_numeric($value) => $unit::query()->find((int) $value)?->name ?? "one no longer here ({$value})",
            $field?->type === FormField::Money && is_numeric($value) => $this->money($value),
            $fact === 'employment_ended_by' && isset(ProcessCase::WaysEmploymentEnds[$value]) => lcfirst(ProcessCase::WaysEmploymentEnds[$value]),
            is_scalar($value) => (string) (collect((array) $field?->options)->firstWhere('value', $value)['label'] ?? $value),
            default => 'something this page cannot describe',
        };
    }

    /** Whole rupees, and the paise only where there are any. */
    private function money(mixed $rupees): string
    {
        return Number::currency((float) $rupees, 'INR', 'en_IN', fmod((float) $rupees, 1) === 0.0 ? 0 : 2);
    }

    /**
     * A question by its own words. An onboarding also reads its hiring request's answers, so
     * one it does not ask itself is said to be there.
     */
    private function question(string $key): string
    {
        return match (true) {
            isset($this->questions[$key]) => "\"{$this->questions[$key]}\"",
            $this->process->subject_kind === 'candidate' => '"'.(Onboarding::AskedOnTheFirstStep[Onboarding::HiringRequest][$key] ?? $key).'" on the hiring request',
            default => "\"{$key}\"",
        };
    }

    /** @return Collection<int, FormField> */
    private function fields(): Collection
    {
        return $this->process->steps->flatMap(fn (ProcessStep $step) => $step->form?->fields ?? []);
    }
}

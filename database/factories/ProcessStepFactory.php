<?php

namespace Database\Factories;

use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProcessStep>
 */
class ProcessStepFactory extends Factory
{
    protected $model = ProcessStep::class;

    /**
     * The minimal step the adoption rule promises: a name and who it belongs to, with
     * everything else defaulted.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'template_id' => ProcessTemplate::factory(),
            'sequence' => 1,
            'group_no' => 1,
            'name' => 'Manager approval',
            'participant_kind' => 'internal',
            'assignee_rule' => ['kind' => 'reporting_manager'],
            'open_conditions' => [],
            'allowed_outcomes' => ['approved', 'rejected'],
            'sla_hours' => null,
            'reminder_rule' => null,
            'on_open' => [],
            'on_complete' => [],
        ];
    }

    public function of(ProcessTemplate $template): static
    {
        return $this->state(['template_id' => $template->getKey()]);
    }

    /** Where the step sits, and which steps it runs alongside. */
    public function at(int $sequence, int $groupNo): static
    {
        return $this->state(['sequence' => $sequence, 'group_no' => $groupNo]);
    }

    public function named(string $name): static
    {
        return $this->state(['name' => $name]);
    }

    /** What the step asks. A step with no form asks nothing, which is the default. */
    public function asking(FormDefinition $form): static
    {
        return $this->state(['form_definition_id' => $form->getKey()]);
    }

    /**
     * A step that asks one question, built and made live on the spot.
     *
     * For the shape that comes up over and over: a step whose whole purpose is the figure
     * a later step branches on. A condition can only read an answer some step actually
     * collects, so the form has to exist before the condition means anything. Marked as a
     * recovery or a payable, its answer becomes a line of the settlement when the step passes.
     */
    public function collecting(string $key, string $type = FormField::Money, ?string $settlesAs = null): static
    {
        return $this->state(function () use ($key, $type, $settlesAs): array {
            $form = FormDefinition::factory()->create(['name' => ucfirst(str_replace('_', ' ', $key))]);

            FormField::factory()->on($form)
                ->asking($key, ucfirst(str_replace('_', ' ', $key)), $type)
                ->create(['settles_as' => $settlesAs]);

            $form->publish();

            return ['form_definition_id' => $form->getKey()];
        });
    }

    /** A clearance: approve or hold with a reason, and no authority to reject. */
    public function clearance(): static
    {
        return $this->state(['allowed_outcomes' => ['approved', 'held']]);
    }

    /** This step's own service target, in hours. Blank means it is never chased. */
    public function dueIn(int $hours): static
    {
        return $this->state(['sla_hours' => $hours]);
    }

    /** Due so many working days before or after the joining day or the last working day. */
    public function dueAgainstTheDay(int $days, string $from = ProcessStep::BeforeTheDay): static
    {
        return $this->state(['sla_hours' => $days * 24, 'sla_from' => $from]);
    }

    /**
     * Fractions of this step's own target at which whoever holds it gets a nudge,
     * replacing the usual half and three-quarters.
     */
    public function nudgingAt(float ...$fractions): static
    {
        return $this->state(['reminder_rule' => ['nudge_at' => $fractions]]);
    }

    /** The documents the step issues when it is approved, each one of IssuedDocument's kinds. */
    public function issuing(string ...$kinds): static
    {
        return $this->state(['on_complete' => array_map(fn (string $kind): array => ['issue' => $kind], $kinds)]);
    }

    /**
     * A link step showing the latest document of this kind and answering it: approving accepts
     * it, sending back declines it to the step that issued it.
     */
    public function answering(string $kind): static
    {
        return $this->state(['on_complete' => [['answer' => $kind]]]);
    }

    /** A step whose approval creates the person an onboarding is about (module 10 step 4). */
    public function creatingThePerson(): static
    {
        return $this->state(['on_complete' => [['create' => 'person']]]);
    }

    /** A step that sends a case back only to this earlier step, as HR verification does to the manager's review. */
    public function sendingBackTo(int $sequence): static
    {
        return $this->state(['on_complete' => [['send_back_to' => $sequence]]]);
    }

    /** What this step's actor may choose. */
    public function offering(string ...$outcomes): static
    {
        return $this->state(['allowed_outcomes' => $outcomes]);
    }

    /**
     * The step happens only when any one of these groups is fully true. Each argument is
     * one group.
     *
     * @param  array<int, array<string, mixed>>  ...$sets
     */
    public function happensWhen(array ...$sets): static
    {
        return $this->state(['open_conditions' => $sets]);
    }

    /**
     * Somebody with no account, acting through a signed link. Both fields together,
     * because publishing refuses a step that disagrees with itself about whether its
     * actor has an account.
     */
    public function external(): static
    {
        return $this->state([
            'participant_kind' => 'external',
            'assignee_rule' => ['kind' => 'external'],
        ]);
    }

    /**
     * Who this step widens to once its own target has run out, written in the same shape
     * as who it belongs to — they are the same six ways of finding people.
     *
     * @param  array<string, mixed>  $rule
     */
    public function escalatingTo(array $rule): static
    {
        return $this->state(['escalate_to' => $rule]);
    }

    /**
     * Holders of a role in the subject's own department, or above it.
     *
     * `$departmentAnsweredIn` is for a case that has no department of its own — a hiring
     * request is about a vacancy, so the department comes from the question the request
     * itself answered. Left out, the step behaves exactly as it always has.
     */
    public function heldByTheRole(string $roleKey, ?string $departmentAnsweredIn = null): static
    {
        $rule = ['kind' => 'role_in_scope', 'role' => $roleKey];

        if ($departmentAnsweredIn !== null) {
            $rule['department_from'] = $departmentAnsweredIn;
        }

        return $this->state(['assignee_rule' => $rule]);
    }

    /**
     * The manager a case with nobody as its subject names in its own answers, then the line
     * above them: a candidate's "Reports to" (module 10 step 3).
     */
    public function heldByTheManagerNamedIn(string $question): static
    {
        return $this->state(['assignee_rule' => ['kind' => 'reporting_manager', 'manager_from' => $question]]);
    }

    /** Holders of a role anywhere in the client company. */
    public function heldByTheRoleAnywhere(string $roleKey): static
    {
        return $this->state(['assignee_rule' => ['kind' => 'role_global', 'role' => $roleKey]]);
    }

    /** Whoever opened the case, for a first step answered as it opens: an onboarding's start. */
    public function heldByWhoeverStartedIt(): static
    {
        return $this->state(['assignee_rule' => ['kind' => 'initiator']]);
    }

    /** The manager of whoever opened the case, rather than of the person it is about. */
    public function heldByTheInitiatorsManager(): static
    {
        return $this->state(['assignee_rule' => ['kind' => 'initiators_manager']]);
    }

    /** One named person, by work address — the escape hatch, discouraged in templates. */
    public function heldBy(string $workEmail): static
    {
        return $this->state(['assignee_rule' => ['kind' => 'specific_user', 'email' => $workEmail]]);
    }
}

<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Database\Factories\ProcessStepFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of one version of a process.
 *
 * The whole shape of a process is here and it is one sentence long: a numbered list of
 * steps, where steps sharing a group number happen at the same time. There is no graph,
 * no edge table and no diagram to draw — Workday's business process framework orders
 * steps the same way and puts a condition on each step rather than a branch between
 * them.
 *
 * A minimal step is a name and who it belongs to. Every other field here has a safe
 * default, because the number of decisions a client has to make before their process
 * runs is itself what decides whether they adopt it.
 */
#[Fillable([
    'template_id', 'sequence', 'group_no', 'name', 'form_definition_id', 'participant_kind', 'assignee_rule',
    'open_conditions', 'allowed_outcomes', 'sla_hours', 'sla_from', 'reminder_rule', 'escalate_to',
    'on_open', 'on_complete',
])]
class ProcessStep extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProcessStepFactory> */
    use HasFactory;

    /**
     * Internal is an account holder, resolved by module 03. External is somebody with no
     * account acting through a signed link — a candidate filling in their own details.
     * Gating, deadlines, chasing and the trail are identical for both; only who may act
     * and where the address comes from differ.
     */
    public const ParticipantKinds = ['internal', 'external'];

    /**
     * What a step may offer its actor, and the list a step's `allowed_outcomes` is a
     * subset of. A clearance step offers approve and hold only, because a department
     * cannot reject a resignation it has no authority to stop, and a button that should
     * not exist gets pressed eventually.
     *
     * The two hold resolutions — `closed_disputed` and `force_closed` — are deliberately
     * not here. They are produced by the two ways a hold ends, never chosen from a form.
     */
    public const ChoosableOutcomes = ['approved', 'rejected', 'held', 'sent_back'];

    /**
     * What a time limit counts from (module 12 step 5): the step opening, or so many working days
     * before or after the day the case is about, see {@see ProcessCase::dayItsLimitsCountFrom()}.
     * Against a day, a limit of nothing is that day itself.
     */
    public const FromOpening = 'opening';

    public const BeforeTheDay = 'before';

    public const AfterTheDay = 'after';

    /** @var array<string, mixed> */
    protected $attributes = ['sla_from' => self::FromOpening];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'group_no' => 'integer',
            'sla_hours' => 'integer',
            'assignee_rule' => 'array',
            'open_conditions' => 'array',
            'allowed_outcomes' => 'array',
            'reminder_rule' => 'array',
            'escalate_to' => 'array',
            'on_open' => 'array',
            'on_complete' => 'array',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ProcessTemplate::class, 'template_id');
    }

    /**
     * The documents this step issues when it is approved, as its completion actions list
     * them: `[{"issue": "relieving_letter"}, …]`. Empty on every step but an exit's letters.
     *
     * @return list<string> each one of {@see IssuedDocument}'s kinds
     */
    public function issues(): array
    {
        return array_values(array_filter(array_column((array) $this->on_complete, 'issue')));
    }

    /**
     * The document a link step shows and answers, as its completion actions name it:
     * `[{"answer": "offer_letter"}]` (module 10 step 3, P6). Approving it accepts the latest one
     * of that kind on the case, and sending it back declines it, to the step that issued it.
     *
     * @return string|null one of {@see IssuedDocument}'s kinds
     */
    public function answers(): ?string
    {
        return array_column((array) $this->on_complete, 'answer')[0] ?? null;
    }

    /**
     * The step as the person answering it through their link reads it: their document, as
     * "Your offer letter", where the step answers one, rather than a name written for the
     * company's own staff, such as "Candidate answers the offer" (module 10 step 3).
     */
    public function nameForTheirLink(): string
    {
        $kind = $this->answers();

        return $kind === null ? $this->name : 'Your '.strtolower(IssuedDocument::nameOf($kind));
    }

    /**
     * Whether approving this step creates the person an onboarding is about, as its completion
     * actions say: `[{"create": "person"}]` (module 10 step 4, P8).
     */
    public function createsThePerson(): bool
    {
        return in_array('person', array_column((array) $this->on_complete, 'create'), true);
    }

    /**
     * Whether StartX lets nobody answer this step before the day its case is about: the account
     * waits for the joining day, and an exit's letters for the last working day.
     */
    public function waitsForTheDay(string $about): bool
    {
        return $this->createsThePerson() || ($about === 'employee' && $this->issues() !== []);
    }

    /**
     * The one earlier step this step sends a case back to, as its completion actions name it:
     * `[{"send_back_to": 3}]`, HR verification sending a dispute to the manager's review (module
     * 10 step 3). Null lets it go back to any earlier step the case needed.
     */
    public function sendsBackTo(): ?int
    {
        $sequence = array_column((array) $this->on_complete, 'send_back_to')[0] ?? null;

        return $sequence === null ? null : (int) $sequence;
    }

    /**
     * What this step asks. Null is the default and means it asks nothing — a manager
     * sign-off that is only a decision needs no form.
     */
    public function form(): BelongsTo
    {
        return $this->belongsTo(FormDefinition::class, 'form_definition_id');
    }
}

<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Database\Factories\ProcessCaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * One run of one process — Rakesh's exit, Priya's onboarding, a hiring request for a
 * vacancy nobody has filled yet.
 *
 * Called `ProcessCase` and not `Case` only because `case` is a reserved word in PHP; the
 * table is `cases` and the product's word for it is a case.
 *
 * It points at the frozen process version it opened on, at the person it is about, and
 * at the dated job row that was true for them at that moment. That last pointer is what
 * makes the trail honest: a case read a year later renders the department, designation
 * and manager the person had at the time, not the ones they have now.
 */
#[Fillable([
    'number', 'template_id', 'subject_user_id', 'subject_employment_record_id', 'initiated_by',
    'opened_at', 'statutory_from', 'employment_ended_by', 'statutory_due_at', 'gratuity_due_at',
    'settings_snapshot', 'subject_facts_snapshot',
])]
class ProcessCase extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProcessCaseFactory> */
    use HasFactory;

    protected $table = 'cases';

    /**
     * How a case ends, and how it is still running. Read from the two timestamps rather
     * than stored, which is the point: the old tool kept a status number beside the
     * facts and the two drifted apart, so an exit could read as finished with three
     * clearances still open. There is no column here to disagree with anything.
     */
    public const Open = 'open';

    public const Closed = 'closed';

    public const Cancelled = 'cancelled';

    /**
     * The questions a condition may ask about the person the case is about, answered
     * once when the case opens and read from `subject_facts_snapshot` for ever after.
     *
     * The list is here rather than with the code that answers it because two places need
     * it: the engine, which answers only the ones a process actually asks, and the check
     * that runs when a process goes live, which refuses a question this list does not
     * have. Without that refusal a client could branch on a grade — which nothing in this
     * product holds — and the step behind it would silently never happen.
     *
     * Each is paired with how it reads in a refusal, so the sentence a client is shown
     * when they ask about something else is written from this list rather than from our
     * column names.
     *
     * `manages_anyone` and `equipment_issued` are the two the exit itself changes while
     * it runs, which is the whole reason these answers are frozen.
     */
    public const SubjectFacts = [
        'org_unit_id' => 'their department',
        'designation_id' => 'their designation',
        'office_id' => 'their office',
        'manages_anyone' => 'whether they manage anybody',
        'equipment_issued' => 'whether they hold any equipment',
    ];

    /**
     * What a condition may ask about the exit itself (module 12 step 4), by its column here. Not
     * one of the facts above, because it is read as it stands rather than as it stood at open: HR
     * may correct it while the exit runs, and the steps follow.
     */
    public const ExitFacts = ['employment_ended_by' => 'how they are leaving'];

    /**
     * The candidate's contact details, by the names the person's record keeps them under
     * (P15). Every link to a candidate goes to the latest answer to the first, and a link
     * step asking either shows the latest answer back to be corrected (P4).
     */
    public const PersonalEmail = 'personal_email';

    public const PersonalPhone = 'personal_phone';

    public const ContactDetails = [self::PersonalEmail, self::PersonalPhone];

    /**
     * Where a candidate will work, picked when their onboarding starts (module 10 step 3): the
     * office whose calendar the onboarding's deadlines count against, and the one its offer
     * names.
     */
    public const CandidateOffice = 'office';

    /**
     * How somebody's employment ended, in the words a client reads. A fixed list rather
     * than the client's own reasons for leaving, because the gratuity rule reads these
     * words and the law has no others; the database refuses anything else.
     *
     * Death is deliberately not here. It needs a flow that writes to nobody and asks
     * nothing of the person, and half of one would email a grieving family.
     */
    public const WaysEmploymentEnds = [
        'resignation' => 'Resignation',
        'fixed_term_ended' => 'End of a fixed-term contract',
        'retirement' => 'Retirement',
        'dismissal' => 'Dismissal',
        'disablement' => 'Disablement',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'statutory_from' => 'immutable_date',
            'statutory_due_at' => 'immutable_date',
            'gratuity_due_at' => 'immutable_date',
            'joining_date_moved_to' => 'immutable_date',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'settings_snapshot' => 'array',
            'subject_facts_snapshot' => 'array',
        ];
    }

    /**
     * Number each case from one inside its own client company, as it is saved.
     *
     * **Counted rather than kept in a counter column**, because a counter is a second copy
     * of what the rows already say. The client's own rows are the only ones this read can
     * see, so the highest number here is the highest number they have.
     *
     * **Here rather than in the engine, because it has to happen once per case saved.** A
     * value worked out where a case is built instead is worked out once for a whole batch —
     * a test creating five hundred cases handed all five hundred the same number, which the
     * unique index refused.
     *
     * **The lock is what makes two people raising a request in the same second safe.** It
     * is held on the client's own id until the surrounding transaction ends, so the second
     * one waits rather than reading the same highest number and colliding — and a refused
     * insert in Postgres abandons the whole transaction, which would lose the case rather
     * than merely renumber it. The engine opens every case inside a transaction, which is
     * what gives the lock something to be held for.
     *
     * **Both the lock and the count read the case's own client, not the one in scope.**
     * The audited path that lets a migration reach every client at once switches the
     * narrowing off, so a case opened inside it would have been given the highest number
     * on the platform — the very number this exists to stop a client seeing. Nothing opens
     * a case that way today; asking the row which client it belongs to costs nothing and
     * cannot come apart from it. The company is stamped on by the trait above, whose own
     * hook runs before this one.
     *
     * ponytail: nothing else in the product takes this lock, so nothing else ever waits on
     * it. If a client ever opens cases fast enough for the wait to matter, the answer is a
     * counter row per client rather than a wider lock.
     */
    protected static function booted(): void
    {
        static::creating(function (self $case): void {
            if ($case->number !== null) {
                return;
            }

            $client = (int) $case->tenant_id;

            DB::statement('select pg_advisory_xact_lock(?)', [$client]);

            $case->number = (int) static::query()
                ->withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $client)
                ->max('number') + 1;
        });
    }

    /**
     * Derived, never assigned. A withdrawn resignation is the case that shows why: nobody
     * approved and nobody rejected, the person simply stopped, so there is no step
     * outcome to read a status off — but there is a cancellation timestamp, and that is
     * the answer.
     *
     * There is no setter and there must never be one.
     */
    protected function state(): Attribute
    {
        return Attribute::get(fn (): string => match (true) {
            $this->cancelled_at !== null => self::Cancelled,
            $this->closed_at !== null => self::Closed,
            default => self::Open,
        });
    }

    /** The frozen version this case runs on, and reads its steps from. */
    public function template(): BelongsTo
    {
        return $this->belongsTo(ProcessTemplate::class, 'template_id');
    }

    public function subject(): BelongsTo
    {
        return $this->belongsTo(User::class, 'subject_user_id');
    }

    /**
     * The dated job row that was true for the subject when the case opened. Everything
     * that has to answer "as of when" reads through this — the case trail, the settlement
     * statement, and any letter naming a designation or a manager.
     */
    public function subjectEmploymentRecord(): BelongsTo
    {
        return $this->belongsTo(EmploymentRecord::class, 'subject_employment_record_id');
    }

    /** The approved hiring request an onboarding was started from (module 10 step 2). */
    public function hiringRequest(): BelongsTo
    {
        return $this->belongsTo(self::class, 'hiring_request_id');
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    /**
     * The cases somebody raised that are theirs to read: every one, except one about
     * themselves. Deepak raising his own resignation does not make it his to read, because
     * the person a case is about is told how it starts and how it ends and nothing about the
     * approvals in between, and the case's page would tell him all of it.
     */
    public function scopeRaisedBy(Builder $query, User $person): void
    {
        $query->where('initiated_by', $person->getKey())
            ->where(fn (Builder $about) => $about
                ->whereNull('subject_user_id')
                ->orWhere('subject_user_id', '!=', $person->getKey()));
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * The job rows this case caused — the reporting lines a succession moved when the
     * person this exit is about left. Empty on every case that moved nobody.
     */
    public function reportingLinesMoved(): HasMany
    {
        return $this->hasMany(EmploymentRecord::class, 'caused_by_case_id');
    }

    /**
     * Everything the case's own forms have collected so far, later answers winning.
     *
     * These are the one thing that is meant to decide anything while a case runs, because
     * they arrive during it — everything else a condition or a rule can ask about was
     * frozen when the case opened. Held steps are in here too: the relation keeps every
     * attempt a send-back has not replaced, so step one's answers are still readable when
     * step two is being worked out.
     *
     * On the case rather than on whichever class wanted it first, because two now do —
     * the engine deciding which steps a case still wants, and the rule that sends a
     * hiring approval to the department the request itself named.
     *
     * **An onboarding reads the hiring request it was started from beneath its own answers**
     * (module 10 step 3): its department, designation and budget are the request's, so its
     * approvals go to the department the request named, and an answer of its own with the
     * same name, such as the pay HR types on the offer, wins. The request has closed, so
     * what is read from it no longer changes.
     *
     * @return array<string, mixed>
     */
    public function answersSoFar(): array
    {
        $own = [...$this->liveSteps->sortBy('sequence')->pluck('payload')->collapse()->all(), ...$this->joiningDateMoved()];

        return $this->hiring_request_id === null ? $own : [...$this->hiringRequest->answersSoFar(), ...$own];
    }

    /**
     * The joining date HR moved the candidate to, as an answer over the one on the forms, which
     * stay as they were given. Empty until HR moves it. From then on it is the latest date given,
     * so a newer one answered, such as on a revised offer, takes its place.
     *
     * @return array{joining_date?: string}
     */
    public function joiningDateMoved(): array
    {
        return $this->joining_date_moved_to === null ? [] : ['joining_date' => $this->joining_date_moved_to->toDateString()];
    }

    /** Whoever the case is about, by name: the person, or the candidate before there is one. */
    public function personName(): ?string
    {
        return $this->subject?->name ?? $this->candidateName();
    }

    /**
     * The calendar every clock on this case counts against: the office the person it is about
     * worked in, read through the job row the case is pinned to, or the office a candidate was
     * picked for (module 10 step 3).
     *
     * The subject's office and not the office of whoever holds a step. A step counted against
     * its holder's calendar is due one date while nobody has claimed it and another the moment
     * somebody does, so a step's target is the same date whoever is holding it.
     *
     * A request about nobody counts on the office of whoever raised it, as it is today (Ankit,
     * 28 December 2026): a request asks for a department, and a department has no office.
     *
     * Null where that person, or a candidate, has no office picked. Those get no step
     * targets at all, and inventing a fallback calendar would be answering module 05's question
     * for them.
     */
    public function calendar(): ?Office
    {
        $record = $this->subjectEmploymentRecord;

        if ($record instanceof EmploymentRecord) {
            return $record->office;
        }

        if ($this->template->subject_kind === 'none') {
            return $this->initiatedBy?->currentEmployment?->office;
        }

        // With its holidays, which the clocks read through the relation for every date they
        // ask about. ponytail: two reads per onboarding outside the list's own loading; load
        // the offices with the list when a queue of many onboardings is measured slow.
        $office = $this->template->subject_kind === 'candidate' ? ($this->answersSoFar()[self::CandidateOffice] ?? null) : null;

        return is_numeric($office) ? Office::query()->with('holidays')->find((int) $office) : null;
    }

    /**
     * The candidate's name, from the case's own answers, on a case about somebody with no
     * account yet: the questions named as the person's record names them (P15).
     */
    public function candidateName(): ?string
    {
        if ($this->template->subject_kind !== 'candidate') {
            return null;
        }

        $answers = $this->answersSoFar();
        $name = trim(implode(' ', array_filter(
            [$answers['first_name'] ?? null, $answers['middle_name'] ?? null, $answers['last_name'] ?? null],
            fn (mixed $part): bool => is_string($part) && trim($part) !== '',
        )));

        return $name === '' ? null : $name;
    }

    /**
     * Who a link on this case goes to, and where, read in this one place by every link (P4):
     * the person the case is about at their personal address once there is a person, the
     * candidate's latest answer before that, so a correction moves every later link. Null
     * when there is no address to write to, as on a case about nobody.
     *
     * @return array{name: string, email: string}|null
     */
    public function whereToReachThem(): ?array
    {
        $person = $this->subject;

        [$name, $email] = match (true) {
            $person instanceof User => [$person->name, $person->personal_email],
            $this->template->subject_kind === 'candidate' => [$this->candidateName(), $this->answersSoFar()[self::PersonalEmail] ?? null],
            default => [null, null],
        };

        $email = trim((string) $email);

        return $email === '' ? null : ['name' => (string) $name, 'email' => $email];
    }

    /**
     * Their phone as WhatsApp's click-to-chat address takes it, the full international number in
     * digits, read where {@see self::whereToReachThem()} reads the email (module 10.2 step 4). One
     * with "+" is used as written; one without is read as Indian at a company in India, as Google's
     * libphonenumber reads a number against its default region (D2). Null when there is none we
     * can read, so nothing opens a chat with a guess.
     *
     * ponytail: India's 91 only. Add a company country's calling code when a client outside India
     * keeps numbers without "+".
     */
    public function whatsAppNumber(): ?string
    {
        $phone = trim((string) match (true) {
            $this->subject instanceof User => $this->subject->personal_phone,
            $this->template->subject_kind === 'candidate' => $this->answersSoFar()[self::PersonalPhone] ?? null,
            default => null,
        });

        $digits = (string) preg_replace('/\D/', '', $phone);

        if (str_starts_with($phone, '+')) {
            return $digits === '' ? null : $digits;
        }

        $national = ltrim($digits, '0');

        return match (true) {
            strtoupper((string) $this->tenant->country) !== 'IN' => null,
            strlen($national) === 10 => '91'.$national,
            strlen($national) === 12 && str_starts_with($national, '91') => $national,
            default => null,
        };
    }

    /** What has been done on this case. A step nobody has touched has no row here. */
    public function steps(): HasMany
    {
        return $this->hasMany(CaseStep::class, 'case_id');
    }

    /**
     * The attempt that counts at each step — one per step at most, with any attempt a
     * send-back replaced left behind.
     *
     * Its own relation rather than a filter on the one above, so a set of cases can be
     * loaded with exactly these rows in one query. That is what lets one person's list
     * be answered across five hundred open cases without a query per case.
     */
    public function liveSteps(): HasMany
    {
        return $this->steps()->whereNull('superseded_at');
    }

    /**
     * The holds nobody has: put down as their holder left, for whoever else the step belongs to
     * {@see Succession}, and not picked up since. The step is still on hold.
     */
    public function holdsPutDown(): HasMany
    {
        return $this->steps()
            ->where('outcome', 'held')
            ->whereNotNull('superseded_at')
            ->whereNotExists(fn (QueryBuilder $newer): QueryBuilder => $newer->from('case_steps as newer')
                ->whereColumn('newer.case_id', 'case_steps.case_id')
                ->whereColumn('newer.sequence', 'case_steps.sequence')
                ->whereColumn('newer.id', '>', 'case_steps.id'));
    }

    /**
     * What happened on this case, oldest first.
     *
     * Ordered here rather than by whoever reads it, because every reader wants the same
     * thing from it: the last line about a step is the one that stands. A step held and
     * then answered has two, and a screen that took the wrong one would put the words
     * somebody typed to hold a clearance against the day they cleared it.
     */
    public function events(): HasMany
    {
        return $this->hasMany(CaseEvent::class, 'case_id')->orderBy('id');
    }

    /** Each time HR corrected this exit's last day or how it ends, oldest first. */
    public function corrections(): HasMany
    {
        return $this->events()->where('type', 'case_amended');
    }

    /**
     * Every amount a clearance filed on this case (module 08), oldest first, replaced attempts'
     * included: the statement counts only those of attempts nothing has replaced.
     */
    public function settlementLines(): HasMany
    {
        return $this->hasMany(SettlementLine::class, 'case_id')->with('enteredBy')->orderBy('id');
    }

    /**
     * Every message this product has sent about this case, newest first.
     *
     * Newest first because of what somebody actually opens this list for: a case that has
     * been sitting on one department for a day, and the question of whether they were
     * chased this morning. The oldest message is the one nobody is asking about.
     *
     * Ordered here rather than by whoever reads it, for the reason next door — a relation
     * with no order is not ordered, and a screen that assumed one was already caught doing
     * it once in this file.
     */
    public function messagesSent(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class, 'case_id')->with('recipient', 'triggeredBy')->latest('id');
    }

    /** Every call to one of the company's other tools about this case (module 11), newest first. */
    public function callsMade(): HasMany
    {
        return $this->hasMany(IntegrationAttempt::class, 'case_id')->chaperone('case')->with('connection', 'closes')->latest('id');
    }

    /** Every document issued on this case (module 09), in the order it was issued. */
    public function issuedDocuments(): HasMany
    {
        return $this->hasMany(IssuedDocument::class, 'case_id')->with('issuedBy')->orderBy('id');
    }

    /**
     * The documents the documents link lists and answers: every one issued, but an offer,
     * which is answered on its own step (module 10 step 4).
     */
    public function documentsOnTheirLink(): HasMany
    {
        return $this->issuedDocuments()->whereIn('kind', IssuedDocument::kindsAnsweredThroughTheirLink());
    }

    /** The day a candidate joins: the latest answer, or where HR has moved it since. */
    public function joiningDate(): ?CarbonImmutable
    {
        $joining = $this->answersSoFar()['joining_date'] ?? null;

        return is_string($joining) && $joining !== '' ? CarbonImmutable::parse($joining) : null;
    }

    /**
     * The joining date while it is still ahead on the company's own calendar, when the
     * onboarding's account step may not be answered yet (module 10 step 4, P8).
     */
    public function joiningDateStillAhead(): ?CarbonImmutable
    {
        $day = $this->joiningDate();

        return $day !== null && CarbonImmutable::now($this->tenant->timezone)->toDateString() < $day->toDateString() ? $day : null;
    }

    /**
     * The day a step's time limit may be set against (module 12 step 5): the last working day on
     * an exit and the joining day on an onboarding, as each stands now, so moving it moves the
     * limit. Null on a request, and where the day is not known yet.
     */
    public function dayItsLimitsCountFrom(): ?CarbonImmutable
    {
        return match ($this->template->subject_kind) {
            'employee' => $this->statutory_from,
            'candidate' => $this->joiningDate(),
            default => null,
        };
    }

    /**
     * The last working day while it is still ahead on the company's own calendar, when the
     * leaver's letters may not be issued yet: a relieving letter handed over before the day
     * it relieves them from closes the exit, and a closed exit's day can no longer be moved.
     */
    public function lastWorkingDayStillAhead(): ?CarbonImmutable
    {
        return $this->statutory_from !== null
            && CarbonImmutable::now($this->tenant->timezone)->toDateString() < $this->statutory_from->toDateString()
                ? $this->statutory_from
                : null;
    }
}

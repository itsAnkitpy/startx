<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\EmployeeStatutoryId;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The steps of a draft and the questions under them, as the screen that edits them holds them, and
 * the one way they are written back (module 12 steps 2 to 4).
 *
 * What no box covers yet, a step's letters, posts and tickets, is carried from the stored row and
 * saved as it was. When a step opens and a question is asked is turned into boxes and back by
 * {@see ConditionBoxes}.
 *
 * Steps are told apart by their own row while somebody moves them about, because other steps
 * refer to them by number: "send it back to step 3" has to follow step 3 to wherever it goes.
 * A question is told apart the same way, and keeps the key its answers are read under whatever
 * it is reworded to.
 */
final class DraftSteps
{
    /** The actions that name another step by its number. */
    private const NamesAStep = ['send_back_to', 'opened_by_step'];

    /** The limits each kind of question can have. */
    public const Limits = [
        FormField::Text => ['max_length'],
        FormField::Textarea => ['max_length'],
        FormField::Number => ['min', 'max'],
        FormField::Money => ['min', 'max'],
    ];

    /** The question a candidate's letters print as their pay. */
    private const Pay = 'annual_ctc';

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

    /** A question as its step stores it, or null for one added on the screen and not saved yet. */
    public function storedQuestion(?ProcessStep $step, int|string|null $id): ?FormField
    {
        return $step?->form?->fields->first(fn (FormField $question): bool => $question->getKey() === (int) $id);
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
        $types = $this->types([]);

        foreach ($this->stored as $step) {
            [$opens, $opensIf] = ConditionBoxes::open($step->open_conditions, $types, true);
            $hours = $step->sla_hours;
            $inDays = $hours === null || $hours % 24 === 0;
            $fromOpening = $step->sla_from === ProcessStep::FromOpening;

            $rows[] = [
                'id' => $step->getKey(),
                'name' => $step->name,
                'beside' => $above?->group_no === $step->group_no,
                'opens' => $opens,
                'opens_if' => $opensIf,
                ...$this->whoIsIn('', (array) $step->assignee_rule),
                'besides' => array_values(array_diff((array) $step->allowed_outcomes, ['approved'])),
                // The clock counts a working day as twenty-four hours.
                'limit' => $hours === null ? null : ($inDays ? intdiv($hours, 24) : $hours),
                'limit_in' => $fromOpening ? ($inDays ? 'days' : 'hours') : $step->sla_from,
                'chased' => $this->percentages($step),
                ...$this->whoIsIn('late_', (array) $step->escalate_to),
                'questions' => array_map($this->questionRow(...), $step->form?->fields->all() ?? []),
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

    /** Why a step has to open every time, whatever a condition says, or null where that is the company's to choose. */
    public function whyItAlwaysOpens(?ProcessStep $step): ?string
    {
        return match (true) {
            $step === null => null,
            $this->startsIt($step), $this->asksWhatStartXReads($step) => 'It has to open every time, because StartX uses its answers later.',
            $this->draft->key === Onboarding::Process && $step->createsThePerson() => 'It has to open every time, because it adds the employee.',
            default => null,
        };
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
     * Why a stored question cannot be deleted from its step, with the others as they stand on
     * the screen. Empty when it can.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return list<string>
     */
    public function whyTheQuestionStays(FormField $question, ProcessStep $step, array $rows): array
    {
        return $this->whatNeedsTheQuestion($question, $step, $this->stepsFrom($rows));
    }

    /**
     * The same for one choice of a stored question.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return list<string>
     */
    public function whyTheChoiceStays(string $choice, FormField $question, ProcessStep $step, array $rows): array
    {
        return $this->whatNeedsTheChoice($choice, $question, $step, $this->stepsFrom($rows));
    }

    /**
     * What StartX itself uses a question's answer for, so that it can be reworded and moved but
     * neither deleted nor left unanswered (proposal 13). Null for any other question.
     */
    public function whatStartXUsesItFor(ProcessStep $step, FormField $question): ?string
    {
        return match (true) {
            ($this->startsIt($step) || $this->asksWhatStartXReads($step)) && isset(Onboarding::AskedOnTheFirstStep[$this->draft->key][$question->key]) => 'StartX uses its answer later.',
            $this->draft->key === Onboarding::Process && $step->createsThePerson() && $question->key === NewEmployee::WorkEmail => 'The new employee signs in with it.',
            // Without it the letter prints the hiring request's figure, or none, and says nothing.
            $this->draft->subject_kind === 'candidate' && $step->issues() !== [] && $question->key === self::Pay => 'The letter this step issues prints it.',
            default => null,
        };
    }

    /**
     * What else goes when a question is deleted, for the box that asks. Null when nothing does.
     *
     * @param  array<array<string, mixed>>  $rows
     */
    public function whatGoesWithIt(FormField $question, ProcessStep $step, array $rows): ?string
    {
        $steps = $this->stepsFrom($rows);
        $said = $this->besideIt($question, $step, $steps)
            ->where('reason_from', $question->key)
            ->map(fn (FormField $amount): string => "\"{$amount->label}\" will then go on the settlement with no reason.");

        // Asked of the candidate as well, but the link that asks them goes to what is typed here.
        if ($this->draft->key === Onboarding::Process && $this->asksWhatStartXReads($step) && $question->key === ProcessCase::PersonalEmail) {
            $said->push('Nobody will then be emailed the link to check their details. HR has to fill them in with each candidate, or send the link on WhatsApp.');
        }

        if ($this->onlyItFillsTheRecord($question, $step, $steps)) {
            $said->push('It will then be empty on the employee\'s record. A question you add yourself cannot fill it.');
        }

        if ($this->draft->key === Onboarding::HiringRequest && $question->key === NewEmployee::EmploymentType && ! $this->isAskedElsewhere($question, $step, $steps)) {
            $said->push('Everybody hired will then be recorded as permanent.');
        }

        return $said->implode(' ') ?: null;
    }

    /**
     * The same when a whole step is deleted, with its questions.
     *
     * @param  array<array<string, mixed>>  $rows
     */
    public function whatGoesWithTheStep(ProcessStep $step, array $rows): ?string
    {
        $steps = $this->stepsFrom($rows);
        $empty = collect($step->form?->fields)
            ->filter(fn (FormField $question): bool => $this->onlyItFillsTheRecord($question, $step, $steps))
            ->map(fn (FormField $question): string => "\"{$question->label}\"");

        return $empty->isEmpty() ? null : $empty->join(', ', ' and ').' will then be empty on the employee\'s record. A question you add yourself cannot fill '.($empty->count() === 1 ? 'it.' : 'them.');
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
            $this->refuseLosingWhatIsNeeded($rows);
            $steps = $this->stepsFrom($rows);
            $this->number($steps, $rows);

            $asked = $this->stored->pluck('form_definition_id')->filter()->all();
            $this->draft->steps()->delete();

            $steps->each(function (ProcessStep $step): void {
                $row = $step->replicate(['tenant_id']);
                $row->template_id = $this->draft->getKey();
                $row->form_definition_id = $this->writtenQuestions($step)?->getKey();
                $row->save();
            });

            ProcessTemplate::dropTheUnasked($asked);
            $this->draft->wasSavedBy($by);
        });
    }

    /**
     * Asked on the screen as somebody presses delete, and again here, because a browser can leave
     * a row out without pressing it.
     *
     * @param  array<array<string, mixed>>  $rows
     */
    public function refuseLosingWhatIsNeeded(array $rows): void
    {
        $steps = $this->stepsFrom($rows);

        $refuse = function (string $named, array $why): void {
            if ($why !== []) {
                throw ProcessRefused::thatStays($named, $why);
            }
        };

        foreach ($this->stored as $stored) {
            $step = $steps->first(fn (ProcessStep $step): bool => $step->is($stored));

            if ($step === null) {
                $refuse($stored->name, $this->whatNeeds($stored, $steps));

                continue;
            }

            foreach ($stored->form?->fields ?? [] as $question) {
                $still = $this->storedQuestion($step, $question->getKey());

                if ($still === null) {
                    $refuse($question->label, $this->whatNeedsTheQuestion($question, $stored, $steps));

                    continue;
                }

                foreach (array_diff($question->choices(), $still->choices()) as $choice) {
                    $refuse($this->choiceInWords($question, $choice), $this->whatNeedsTheChoice($choice, $question, $stored, $steps));
                }
            }
        }
    }

    /**
     * The questions a step asks, written as a new set where anything about them changed. The
     * stored set is never touched: a live process may ask it, and the database freezes it then.
     *
     * The new set is the next version of the old one, which "Make live" retires in its favour. So
     * where another process or another step asks the same set, this step's gets a name of its own.
     */
    private function writtenQuestions(ProcessStep $step): ?FormDefinition
    {
        $form = $step->form;

        if ($form === null || $form->exists) {
            return $form;
        }

        $was = $this->stored($step->getKey())?->form;
        $isShared = $was !== null && (
            $this->stored->contains(fn (ProcessStep $other): bool => ! $other->is($step) && $other->form?->key === $was->key)
            || ProcessStep::query()
                ->whereRelation('form', 'key', $was->key)
                ->whereHas('template', fn (Builder $process): Builder => $process
                    ->where('key', '!=', $this->draft->key)
                    ->where('status', '!=', ProcessTemplate::Archived))
                ->exists()
        );

        return FormDefinition::nextVersion(
            $was === null || $isShared ? self::madeUpKey($this->draft->key.'_') : $was->key,
            $was->name ?? $step->name,
            $form->fields->map(fn (FormField $question): array => $question->only($question->getFillable()))->all(),
        );
    }

    /**
     * A name nothing reads by itself, for what the company adds: letters and digits only. Given as
     * a question or a choice is added, so that a condition can name it before the first save.
     */
    public static function madeUpKey(string $starting = ''): string
    {
        return $starting.Str::lower(Str::random(12));
    }

    /** The name a row was given as it was added. Anything else a browser sends is not taken. */
    private function newKey(mixed $given, string $starting = ''): string
    {
        return is_string($given) && preg_match("/^{$starting}[a-z0-9]{12}$/D", $given) === 1 ? $given : self::madeUpKey($starting);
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
        $rows = array_values($rows);
        $steps = collect($rows)->map($this->stepFrom(...));

        // After every question has been read, because a step may wait for an answer on another.
        $types = $this->types($steps);

        return $steps->each(fn (ProcessStep $step, int $at): mixed => $step->open_conditions = ConditionBoxes::close(
            $rows[$at]['opens'] ?? null,
            (array) ($rows[$at]['opens_if'] ?? []),
            $step->open_conditions,
            $types,
            true,
        ));
    }

    /**
     * What kind of answer each question takes, by the key it is read under. One taken off the
     * screen is still here by what is stored, so that what depends on it is found.
     *
     * @param  iterable<ProcessStep>  $steps
     * @return array<string, string>
     */
    private function types(iterable $steps): array
    {
        return $this->stored->concat($steps)->flatMap(fn (ProcessStep $step): iterable => $step->form?->fields ?? [])->pluck('type', 'key')->all();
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

        $this->timeIt($step, $stored, $row);

        if (isset($row['questions'])) {
            $this->ask($step, $stored, $row['questions']);
        }

        return $step;
    }

    /**
     * Put the questions in the boxes onto a step. Where nothing about them changed it keeps the
     * stored set itself, and otherwise holds a set not written yet.
     *
     * @param  array<array<string, mixed>>  $rows
     */
    private function ask(ProcessStep $step, ?ProcessStep $stored, array $rows): void
    {
        $was = $stored?->form?->fields ?? collect();

        // A browser could send one question twice, and two answers cannot be kept under one key.
        $questions = collect($rows)
            ->map(fn (array $row): FormField => $this->questionFrom($row, $stored))
            ->unique('key', true);

        $types = [...$was->pluck('type', 'key'), ...$questions->pluck('type', 'key')];
        $questions = $questions
            ->each(fn (FormField $question, int|string $at): mixed => $question->visible_if = ConditionBoxes::close(
                $rows[$at]['asked'] ?? null,
                (array) ($rows[$at]['asked_if'] ?? []),
                $question->visible_if,
                $types,
                false,
            ))
            ->values();

        $isAsItWas = $questions->map->getKey()->all() === $was->map->getKey()->all()
            && ! $questions->contains(fn (FormField $question): bool => $question->isDirty());

        if ($isAsItWas) {
            return;
        }

        // An amount whose reason is no longer asked has none, rather than naming a question gone.
        $questions
            ->reject(fn (FormField $question): bool => $question->reason_from === null || $questions->contains('key', $question->reason_from))
            ->each(fn (FormField $question): mixed => $question->reason_from = null);

        // Taken off the settlement and put back, one has its reason again: what is asked only once it is answered.
        $questions
            ->filter(fn (FormField $question): bool => $question->settles_as !== null && $question->reason_from === null && $question->isDirty('settles_as'))
            ->each(fn (FormField $question): mixed => $question->reason_from = $questions->first(
                fn (FormField $other): bool => $this->conditions($other->visible_if)->where('operator', 'is_set')->contains('field', $question->key)
            )?->key);

        $step->setRelation('form', $questions->isEmpty() ? null : (new FormDefinition)->setRelation('fields', $questions));
    }

    /**
     * One row put onto a copy of its stored question. Its kind and the key its answers are kept
     * under are read from a row only when it is new: a step reading a manager out of "Reports to"
     * could do nothing with typed words.
     *
     * @param  array<string, mixed>  $row
     */
    private function questionFrom(array $row, ?ProcessStep $step): FormField
    {
        $stored = $this->storedQuestion($step, $row['id'] ?? null);
        $question = $stored === null ? new FormField([
            'key' => $this->newKey($row['key'] ?? null, 'q_'), 'type' => (string) ($row['type'] ?? ''), 'required' => false, 'options' => [], 'validation' => [],
        ]) : clone $stored;

        $question->label = trim((string) ($row['label'] ?? ''));
        $question->required = $row['required'] ?? $question->required;

        $limits = $was = (array) $question->validation;

        foreach (array_intersect(self::Limits[$question->type] ?? [], array_keys($row)) as $limit) {
            $limits[$limit] = is_numeric($row[$limit]) ? $row[$limit] + 0 : null;
        }

        $limits = array_filter($limits, fn (mixed $limit): bool => $limit !== null);

        if ($limits != $was) {
            $question->validation = $limits;
        }

        if ($question->type === FormField::Money && array_key_exists('settles_as', $row)) {
            $question->settles_as = $row['settles_as'] ?: null;
            $question->reason_from = $question->settles_as === null ? null : $question->reason_from;
        }

        if (in_array($question->type, FormField::TypesWithChoices, true) && isset($row['choices'])) {
            $question->options = $this->choicesFrom($row['choices'], $question);
        }

        return $question;
    }

    /**
     * The choices as the boxes have them. A reworded one keeps what is stored for whoever chose
     * it, and one added gets something new to be stored as.
     *
     * @param  array<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function choicesFrom(array $rows, FormField $question): array
    {
        $stored = collect((array) $question->options)->keyBy('value');

        return collect($rows)
            // The person's job record knows only these, so one made up here would be kept on it as nonsense.
            ->filter(fn (array $row): bool => $question->key !== NewEmployee::EmploymentType || $stored->has($row['value'] ?? ''))
            ->map(fn (array $row): array => [
                ...$stored->get($row['value'] ?? '') ?? ['value' => $this->newKey($row['value'] ?? null)],
                'label' => trim((string) ($row['label'] ?? '')),
            ])
            ->unique('value', true)
            ->values()
            ->all();
    }

    /** @return array<string, mixed> what the boxes of one question open with */
    private function questionRow(FormField $question): array
    {
        [$asked, $askedIf] = ConditionBoxes::open($question->visible_if, $this->types([]), false);

        return [
            'id' => $question->getKey(),
            'key' => $question->key,
            'label' => $question->label,
            'type' => $question->type,
            'required' => $question->required,
            'max_length' => $question->validation['max_length'] ?? null,
            'min' => $question->validation['min'] ?? null,
            'max' => $question->validation['max'] ?? null,
            'settles_as' => $question->settles_as,
            'choices' => array_map(
                fn (array $option): array => ['value' => $option['value'], 'label' => $option['label'] ?? $option['value']],
                (array) $question->options,
            ),
            'asked' => $asked,
            'asked_if' => $askedIf,
        ];
    }

    /** @param  array<string, mixed>  $row */
    private function timeIt(ProcessStep $step, ?ProcessStep $stored, array $row): void
    {
        $in = $row['limit_in'] ?? 'days';

        $step->sla_hours = filled($row['limit'] ?? null) ? (int) $row['limit'] * ($in === 'hours' ? 1 : 24) : null;
        // Not sent with an empty limit, whose "Counted in" box is hidden.
        $step->sla_from = in_array($in, [ProcessStep::BeforeTheDay, ProcessStep::AfterTheDay], true) ? $in : ProcessStep::FromOpening;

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

        if ($this->asksWhatStartXReads($step)) {
            return ['StartX uses its answers later: '.collect(Onboarding::AskedOnTheFirstStep[$this->draft->key])->map(fn (string $question): string => "\"{$question}\"")->join(', ', ' and ').'.'];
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

    /**
     * What would break without this question: StartX itself, another question on its step, or a
     * step that finds its answer nowhere else.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string> one sentence each
     */
    private function whatNeedsTheQuestion(FormField $question, ProcessStep $step, Collection $steps): array
    {
        $startX = $this->whatStartXUsesItFor($step, $question);

        if ($startX !== null) {
            return ["{$startX} You can reword it."];
        }

        $why = $this->besideIt($question, $step, $steps)
            ->filter(fn (FormField $other): bool => $this->conditions($other->visible_if)->contains('field', $question->key))
            ->map(fn (FormField $other): string => "Whether \"{$other->label}\" is asked depends on it. Change when that one is asked, or delete it, first.")
            ->values();

        if (! $this->isAskedElsewhere($question, $step, $steps)) {
            $why->push(...$steps
                ->filter(fn (ProcessStep $other): bool => in_array($question->key, $this->answersReadBy($other), true))
                ->map(fn (ProcessStep $other): string => "\"{$other->name}\" uses its answer."));
        }

        return $why->all();
    }

    /**
     * What is asked, or opens, only by comparing an answer with this choice.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string> one sentence each
     */
    private function whatNeedsTheChoice(string $choice, FormField $question, ProcessStep $step, Collection $steps): array
    {
        $comparesWithIt = fn (Collection $conditions): bool => $conditions
            ->where('field', $question->key)
            ->contains(fn (array $condition): bool => in_array($choice, array_map(strval(...), array_filter(Arr::wrap($condition['value'] ?? null), is_scalar(...))), true));

        return [
            ...$this->besideIt($question, $step, $steps)
                ->filter(fn (FormField $other): bool => $comparesWithIt($this->conditions($other->visible_if)))
                ->map(fn (FormField $other): string => "Whether \"{$other->label}\" is asked depends on it."),
            ...$steps
                ->filter(fn (ProcessStep $other): bool => $comparesWithIt($this->conditions($other->open_conditions)->where('source', 'payload')))
                ->map(fn (ProcessStep $other): string => "Whether \"{$other->name}\" opens depends on it."),
        ];
    }

    private function choiceInWords(FormField $question, string $choice): string
    {
        return (string) (collect((array) $question->options)->firstWhere('value', $choice)['label'] ?? $choice);
    }

    /**
     * The other questions on the same step.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return Collection<int, FormField>
     */
    private function besideIt(FormField $question, ProcessStep $step, Collection $steps): Collection
    {
        return collect($steps->first(fn (ProcessStep $one): bool => $one->is($step))?->form?->fields)
            ->reject(fn (FormField $other): bool => $other->key === $question->key);
    }

    /** Whether this is the step StartX reads by name, known by what it asks wherever it has been moved to. */
    private function asksWhatStartXReads(ProcessStep $step): bool
    {
        $locked = Onboarding::AskedOnTheFirstStep[$this->draft->key] ?? [];

        return $locked !== [] && array_diff_key($locked, $this->asks($step)) === [];
    }

    /**
     * Whether part of the employee's record is filled by this question and by no other.
     *
     * @param  Collection<int, ProcessStep>  $steps
     */
    private function onlyItFillsTheRecord(FormField $question, ProcessStep $step, Collection $steps): bool
    {
        return $this->draft->subject_kind === 'candidate'
            && in_array($question->key, [...NewEmployee::CopiedIfAsked, ...EmployeeStatutoryId::Types], true)
            && ! $this->isAskedElsewhere($question, $step, $steps);
    }

    /** @param  Collection<int, ProcessStep>  $steps */
    private function isAskedElsewhere(FormField $question, ProcessStep $step, Collection $steps): bool
    {
        return $steps->contains(fn (ProcessStep $other): bool => ! $other->is($step) && isset($this->asks($other)[$question->key]));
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
        $conditions = $this->conditions($step->open_conditions)->where('source', 'payload')->pluck('field');

        return collect([(array) $step->assignee_rule, (array) $step->escalate_to])
            ->flatMap(fn (array $rule): array => [$rule['department_from'] ?? null, $rule['manager_from'] ?? null])
            ->merge($conditions)
            ->filter(fn (mixed $key): bool => is_string($key))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Every comparison in a stored condition, whichever set it is in.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function conditions(mixed $sets): Collection
    {
        return collect((array) $sets)->flatMap(fn (mixed $set): array => array_filter((array) $set, 'is_array'));
    }
}

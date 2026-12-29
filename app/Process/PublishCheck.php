<?php

namespace App\Process;

use App\Exceptions\ProcessRefused;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\SettlementLine;
use App\Settings\SettingDeclaration;
use App\Settings\Settings;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Everything wrong with a process version, in plain sentences, checked at the moment
 * somebody makes it live. An empty list means it is fit to run.
 *
 * Publishing is the only place these can be caught. Before it, a client is still
 * writing and half-finished is normal; after it, the version is frozen and cases are
 * already running on it. And the failures this catches are the invisible kind — a
 * condition that is quietly false at run time skips a step, and a skipped approval
 * leaves no error, no missing screen and nothing for anyone to notice.
 *
 * Every problem is reported together rather than the first one found, for the reason
 * given on {@see ProcessRefused::cannotPublish}.
 *
 * Written for the HR administrator reading them on the Processes screen (module 12 step 1),
 * so no sentence here names a group number or an operator of ours. A key is named only where
 * the question or setting it stood for is gone, because nothing else is left to call it by.
 */
final readonly class PublishCheck
{
    /** What a condition may ask about: an earlier answer, the person, or the exit itself. */
    private const Sources = ['payload', 'subject', 'case'];

    /*
     * The operators, the four that need a number and the two that need a list all live on
     * {@see Comparison} with the code that runs them, so this cannot come to allow an
     * operator the engine does not understand.
     */
    private const Operators = Comparison::Operators;

    private const OrderingOperators = Comparison::Ordering;

    private const ListOperators = Comparison::AgainstAList;

    /**
     * How each declared kind of company setting reads in a refusal. Only the kinds that
     * hold no number are here, because the one refusal that names a kind is the one for a
     * setting a "greater than" cannot be written against.
     */
    private const SettingKinds = [
        'boolean' => 'true or false',
        'text' => 'text',
        'person' => 'a person',
    ];

    /**
     * How a question's kind reads in a refusal, for the kinds no ordering comparison can
     * fit. A figure, a date and a chosen option are all left alone — a client's options
     * are their own and may well be numbers.
     *
     * A document is not here because it is refused against every operator but `is_set`,
     * exactly as it already is when it hides a question further down its own form.
     */
    private const KindsWithNoOrder = [
        FormField::Text => 'words',
        FormField::Textarea => 'words',
        FormField::Boolean => 'a yes or a no',
        FormField::Multiselect => 'a list of choices',
        FormField::Equipment => 'a list of equipment',
    ];

    public function __construct(private ProcessTemplate $template) {}

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        // Read fresh rather than trusting whatever is already loaded. A screen that
        // lists the steps and then publishes in the same click would otherwise be
        // checked against the list as it stood before its last edit — and a step that
        // slipped through is then frozen into a live version for good. The mirror case
        // bites as well: a relation loaded while the process was still empty makes
        // publishing refuse a process that does have steps.
        // The questions come with the steps in the same read, because every step's
        // conditions are checked against every other step's questions and asking for them
        // one step at a time is a query per step on a screen a client publishes from.
        $steps = $this->template->load('steps.form.fields')->steps;

        if ($steps->isEmpty()) {
            return ['This process has no steps, so a case opened on it would have nothing for anybody to do.'];
        }

        $asked = $this->questionsThisProcessAsks($steps);

        return array_merge(
            $this->problemsWithWhatCannotBeLeftOut($steps),
            $this->problemsWithTheOrderTheyRunIn($steps),
            $this->problemsWithLettersAndFigures($steps),
            $steps->flatMap(fn (ProcessStep $step) => $this->problemsWithStep($step, $asked))->all(),
        );
    }

    /**
     * The few steps and questions this product reads by name, which a company may reword and
     * never leave out (module 12, proposal 13). An onboarding without "Create the employee"
     * would finish with nobody created and nothing saying so. Nothing on an exit is locked.
     *
     * Only asked of a draft. {@see CaseHistory} asks this check about versions already live, to
     * tell a step skipped on purpose from one nobody could reach, and this says neither.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string>
     */
    private function problemsWithWhatCannotBeLeftOut(Collection $steps): array
    {
        $locked = Onboarding::AskedOnTheFirstStep[$this->template->key] ?? [];

        if ($this->template->status !== ProcessTemplate::Draft || $locked === []) {
            return [];
        }

        $problems = [];
        $first = $steps->first();
        $asksThem = $steps->first(fn (ProcessStep $step): bool => array_diff_key($locked, ($step->form?->fields ?? collect())->keyBy('key')->all()) === []);

        // Told to ask them on the step now at the top, somebody would write questions nothing reads.
        if ($asksThem !== null && $asksThem->isNot($first)) {
            $problems[] = $this->at($asksThem).' has to be the first step, because StartX uses its answers later. Move it back to the top.';
            $first = $asksThem;
        }

        $alwaysAsked = ($first->form?->fields ?? collect())
            ->filter(fn (FormField $field): bool => $field->required && ($field->visible_if ?? []) === [])
            ->pluck('key')
            ->all();

        // Skipped on some cases, the first step asks nothing on them.
        if (array_filter((array) $first->open_conditions) !== []) {
            $problems[] = $this->at($first).' has to open on every case, because StartX uses its answers later.';
        }

        foreach (array_diff_key($locked, array_flip($alwaysAsked)) as $question) {
            $problems[] = $this->at($first)." has to ask \"{$question}\" on every case and need an answer, because StartX "
                .'uses it later. You can reword the question.';
        }

        // Who may raise a request is asked before there is one, so only these two can answer it.
        if ($this->template->key === Onboarding::HiringRequest
            && ! in_array($first->assignee_rule['kind'] ?? null, ['role_global', 'specific_user'], true)) {
            $problems[] = $this->at($first).' has to go to anybody with a role, or to one person. Otherwise '
                .'nobody could raise a request.';
        }

        if ($this->template->key !== Onboarding::Process) {
            return $problems;
        }

        if (($first->assignee_rule['kind'] ?? null) !== 'initiator') {
            $problems[] = $this->at($first).' has to be done by whoever starts the onboarding.';
        }

        $creates = $steps->first(fn (ProcessStep $step): bool => $step->createsThePerson());

        if ($creates !== null && array_filter((array) $creates->open_conditions) !== []) {
            $problems[] = $this->at($creates).' creates the employee, so it has to open on every onboarding. Skipped, '
                .'the onboarding would finish with nobody added.';
        }

        if ($creates === null) {
            $problems[] = 'An onboarding has to end with a step that creates the employee. Without it, it would '
                .'finish with nobody added.';
        }

        return $problems;
    }

    /**
     * Every question the forms on this process ask, under the short name a condition
     * names it by, with the step that asks it.
     *
     * A step's answers are pooled with every other step's when the engine works out
     * which steps a case still wants, so a condition can name a question asked anywhere
     * on the process — not only on the step's own form. That is what makes the whole
     * process, rather than one form, the right thing to check against.
     *
     * A step pointing at a replaced form still counts its questions. That pointer is
     * refused on its own elsewhere, and leaving the questions out would add a
     * second refusal saying the question does not exist when it plainly does.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return array<string, list<array{field: FormField, step: ProcessStep}>>
     */
    private function questionsThisProcessAsks(Collection $steps): array
    {
        $asked = [];

        foreach ($steps as $step) {
            foreach ($step->form?->fields ?? [] as $field) {
                $asked[$field->key][] = ['field' => $field, 'step' => $step];
            }
        }

        return $asked;
    }

    /**
     * Whether the list runs in the order it is written in.
     *
     * Two numbers describe a step's place: its position in the list, and the group it
     * shares with whatever runs beside it. The engine runs the groups in order, so a
     * step further down the list carrying an earlier group number runs *before* the one
     * above it — and this is exactly the typo a spreadsheet produces. Anjali writes the
     * manager's approval on row 1 and HR's close on row 2, types the group numbers the
     * other way round, and the exit goes live happily and then asks HR to close it
     * before the manager has seen it.
     *
     * Invisible in the same way everything else here is: nothing errors, no screen is
     * missing, and the only sign is an approval arriving after the thing it was meant to
     * approve.
     *
     * A step keeping the group before it is the ordinary parallel case and is fine. Only
     * going backwards is refused.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string>
     */
    private function problemsWithTheOrderTheyRunIn(Collection $steps): array
    {
        $problems = [];
        $previous = null;

        // Read in the order the client wrote them, which is what the relation orders by.
        foreach ($steps as $step) {
            if ($previous !== null && $step->group_no < $previous->group_no) {
                $problems[] = $this->at($step).' would run before '.$this->at($previous).', which is listed above it. '
                    .'Steps run in the order they are listed, or at the same time as the step above.';
            }

            $previous = $step;
        }

        return $problems;
    }

    /**
     * Letters that would never be sent, and settlement figures that would be wrong, with nothing
     * saying so. The engine issues a step's letters only as somebody signed in approves it, so a
     * link, or an exit's hold closed as disputed, passes the step and sends none. The settlement
     * statement counts only what is filed by the time it goes out. And a leaver may own up to
     * what they owe, never say what they are owed.
     *
     * Only asked of a draft, for the reason {@see self::problemsWithWhatCannotBeLeftOut()} gives.
     *
     * @param  Collection<int, ProcessStep>  $steps
     * @return list<string>
     */
    private function problemsWithLettersAndFigures(Collection $steps): array
    {
        if ($this->template->status !== ProcessTemplate::Draft) {
            return [];
        }

        $statement = $steps->first(fn (ProcessStep $step): bool => in_array(IssuedDocument::SettlementStatement, $step->issues(), true));
        $problems = [];

        foreach ($steps as $step) {
            $at = $this->at($step);
            $byLink = $step->participant_kind === 'external';
            $figures = ($step->form?->fields ?? collect())->whereNotNull('settles_as');

            if ($byLink && $step->issues() !== []) {
                $problems[] = "{$at} sends a letter, so somebody who signs in has to do it. Through a link the letter would never be sent.";
            }

            if ($step->issues() !== [] && $this->template->subject_kind === 'employee' && in_array('held', (array) $step->allowed_outcomes, true)) {
                $problems[] = "{$at} sends a letter and may be put on hold. A hold can be closed without approving, and then "
                    .'the letter would never be sent. Untick "Put it on hold" on that step.';
            }

            if ($byLink && $figures->contains('settles_as', SettlementLine::Payable)) {
                $problems[] = "{$at} asks what the company owes the person leaving, so somebody who signs in has to do it. "
                    .'Through a link, they would say it themselves.';
            }

            if ($statement !== null && $step->isNot($statement) && $step->group_no >= $statement->group_no && $figures->isNotEmpty()) {
                $problems[] = "{$at} asks for an amount for the settlement, and does not run before {$this->at($statement)}, "
                    .'which sends the settlement statement. The amount would be missing from it.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, list<array{field: FormField, step: ProcessStep}>>  $asked
     * @return list<string>
     */
    private function problemsWithStep(ProcessStep $step, array $asked): array
    {
        $problems = array_merge(
            $this->problemsWithWhoItBelongsTo($step),
            $this->problemsWithWhatItsLimitCountsFrom($step),
            $this->problemsWithItsChasing($step),
            $this->problemsWithWhereItEscalates($step),
            $this->problemsWithWhatItAsks($step),
            $this->problemsWithWhatItAnswers($step),
            $this->problemsWithWhereItSendsBack($step),
            $this->problemsWithThePersonItCreates($step),
            $this->problemsWithTheEquipmentItAsks($step),
        );

        foreach ($step->open_conditions ?? [] as $set) {
            // A step carries a list of condition sets and opens when any one set is
            // fully true. An empty set is fully true by definition, so the step is not
            // actually conditional at all — reported as its own sentence rather than as
            // a malformed group, which is what it was told until 22 August 2026 and
            // which reads as nonsense to whoever wrote it.
            if ($set === []) {
                $problems[] = $this->at($step).' has an empty group of conditions, which is always '
                    .'true, so this step would open on every case.';

                continue;
            }

            // A set that is not a list of conditions has no meaning to evaluate, and at
            // run time would simply never be satisfied.
            if (! is_array($set) || ! array_is_list($set)) {
                $problems[] = $this->at($step).' has a group of conditions that is not a list of conditions.';

                continue;
            }

            foreach ($set as $condition) {
                array_push($problems, ...$this->problemsWithCondition($step, $condition, $asked));
            }
        }

        return $problems;
    }

    /**
     * A link step that accepts or declines a document, such as a candidate's offer (module 10
     * step 3, P6), built so that it can never be answered: the engine would refuse the answer
     * on the page somebody outside the company is looking at, and the case would wait for ever.
     *
     * @return list<string>
     */
    private function problemsWithWhatItAnswers(ProcessStep $step): array
    {
        $kind = $step->answers();
        $byLink = $step->participant_kind === 'external';

        if ($kind === null) {
            return $byLink && in_array('sent_back', (array) $step->allowed_outcomes, true)
                ? [$this->at($step).' is answered through a link and offers sending back, which a link can do only '
                    .'by declining a document it shows.']
                : [];
        }

        // Only the offer is answered on a step of its own: the database takes an accept or a
        // decline on no other kind, and a name it does not know at all has nothing to show.
        if ($kind !== IssuedDocument::OfferLetter) {
            return [$this->at($step).' answers a document other than the offer letter, and the offer letter is the only document a step can answer.'];
        }

        $problems = [];
        $name = strtolower(IssuedDocument::nameOf($kind));

        if (! $byLink) {
            $problems[] = $this->at($step)." answers the {$name}, which only a step answered through a link can do.";
        }

        $issuedBy = $this->template->steps->filter(fn (ProcessStep $earlier): bool => $earlier->group_no < $step->group_no
            && in_array($kind, $earlier->issues(), true));

        if ($issuedBy->isEmpty()) {
            $problems[] = $this->at($step)." answers the {$name}, and no step before it issues one.";
        }

        // Skipped while its answer is still asked for, there is nothing to answer and the case waits
        // for ever. Where several steps issue it, they may share the cases out between them.
        $issues = $issuedBy->count() === 1 ? $issuedBy->first() : null;

        if (array_filter((array) $issues?->open_conditions) !== [] && $issues->open_conditions != $step->open_conditions) {
            $problems[] = "{$this->at($issues)} issues the {$name} and opens only in some cases, and {$this->at($step)} does not open "
                .'in the same ones. Somebody could be asked to answer a letter nobody sent, and the case would never finish. '
                .'Choose the same under "When it opens" on both.';
        }

        if (array_diff((array) $step->allowed_outcomes, ['approved', 'sent_back']) !== []) {
            $problems[] = $this->at($step)." answers the {$name}, so it offers only accepting it "
                .'and declining it.';
        }

        return $problems;
    }

    /**
     * A step creating the person (module 10 step 4) built so that it would create somebody
     * twice, at the wrong moment, or with no address to sign in with: only on an onboarding,
     * answered by an employee, asking for the work email, and last and alone. Last, so the
     * onboarding closes as the person is created, and nothing still running on it reads the
     * new employee as an exit's leaver.
     *
     * @return list<string>
     */
    private function problemsWithThePersonItCreates(ProcessStep $step): array
    {
        if (! $step->createsThePerson()) {
            return [];
        }

        $at = $this->at($step).' creates the person, ';

        return array_values(array_filter([
            $this->template->subject_kind !== 'candidate' ? $at.'which only an onboarding can do.' : null,
            // Either way a step goes to somebody with no account: an answer through a link
            // never creates the person, so the onboarding would close with nobody created.
            (new AssigneeResolver)->isForSomebodyWithNoAccount($step) ? $at.'which only an employee can answer, not a link.' : null,
            ! ($step->form?->fields ?? collect())->contains('key', NewEmployee::WorkEmail)
                ? $at.'so it has to ask for their work email, the address they will sign in with.' : null,
            $this->template->steps->contains(fn (ProcessStep $other): bool => $other->isNot($step) && $other->group_no >= $step->group_no)
                ? $at.'so it runs last and on its own.' : null,
        ]));
    }

    /**
     * A step asking for equipment (module 10 step 6) built so that its ticks would never work:
     * on anything but an onboarding, whose account creation is what assigns them; on a step no
     * role holds, which has no team's equipment to offer; or beside an earlier step held by the
     * same role, where answering one frees what the other set aside.
     *
     * @return list<string>
     */
    private function problemsWithTheEquipmentItAsks(ProcessStep $step): array
    {
        $asksForEquipment = fn (ProcessStep $one): bool => ($one->form?->fields ?? collect())->contains('type', FormField::Equipment);

        if (! $asksForEquipment($step)) {
            return [];
        }

        $at = $this->at($step).' asks for equipment, ';
        $role = $step->assignee_rule['role'] ?? null;
        $sameRole = is_string($role) ? $this->template->steps->first(fn (ProcessStep $earlier): bool => $earlier->sequence < $step->sequence
            && ($earlier->assignee_rule['role'] ?? null) === $role
            && $asksForEquipment($earlier)) : null;

        return array_values(array_filter([
            $this->template->subject_kind !== 'candidate' ? $at.'which only an onboarding can do.' : null,
            ! is_string($role) ? $at.'so a role holds it: the step offers the free equipment that role keeps.' : null,
            $sameRole !== null ? $at.'as '.$this->at($sameRole).' does, and the same role holds both. '
                .'Ask for it on one of them: answering one would free what the other set aside.' : null,
        ]));
    }

    /**
     * Steps that may send a case back with no step before them, so that whoever does one is
     * shown a button that is refused every time.
     *
     * Asked by "Make live" on the screen and not among {@see problems()}: such a process runs,
     * and a case's history reads those to say that an old version was broken.
     *
     * @return list<string>
     */
    public function sendsBackToNowhere(): array
    {
        $steps = $this->template->steps;

        return $steps->where('group_no', $steps->min('group_no'))
            ->filter(fn (ProcessStep $step): bool => $step->answers() === null
                && $step->sendsBackTo() === null
                && in_array('sent_back', (array) $step->allowed_outcomes, true))
            ->map(fn (ProcessStep $step): string => $this->at($step).' may send the case back, and no step runs before it.')
            ->values()
            ->all();
    }

    /**
     * A step naming the one step it sends a case back to, which must run before it, or the
     * step could never be sent back at all (module 10 step 3). Not a step answering a
     * document, whose decline always goes to the step that issued it: naming any other would
     * refuse every decline.
     *
     * @return list<string>
     */
    private function problemsWithWhereItSendsBack(ProcessStep $step): array
    {
        $sequence = $step->sendsBackTo();

        if ($sequence === null) {
            return [];
        }

        if ($step->answers() !== null) {
            return [$this->at($step).' answers a document and names a step to send it back to, but a decline '
                .'always goes back to the step that issued the document.'];
        }

        $target = $this->template->steps->firstWhere('sequence', $sequence);

        return $target === null || $target->group_no >= $step->group_no
            ? [$this->at($step)." sends a case back to step {$sequence}, which does not run before it."]
            : [];
    }

    /**
     * A step asking questions that could not go live, or have been replaced since.
     *
     * The only protection a closed step has is that the questions it asked cannot change,
     * and that protection *is* the form being live: the database refuses a change to a
     * live form's questions, and lets a draft be edited freely, which is the whole point
     * of a draft. So a live process whose step points at a draft has no protection at
     * all — Chandni answers the finance clearance in March, Anjali renames and removes
     * questions on the draft in April, and the answers on Anjali's closed exit are now
     * filed against questions nobody was ever asked. So a draft form is made live in the same
     * act as the process, and is checked here for whatever would stop it.
     *
     * @return list<string>
     */
    private function problemsWithWhatItAsks(ProcessStep $step): array
    {
        if ($step->form_definition_id === null) {
            return [];
        }

        $form = $step->form;

        if ($form === null) {
            return [];
        }

        $problems = match (true) {
            // A draft form goes live with the process (module 12, proposal 12), so what is asked
            // of it is whether it could.
            $form->status === FormDefinition::Draft => ($why = $form->whyItsQuestionsCannotGoLive()) === null
                ? []
                : [$this->at($step).': '.$why->getMessage()],
            // Only a draft can still be pointed at the newer questions. A version already live
            // keeps the ones it was made live with, which is right and not a fault in it.
            $form->status === FormDefinition::Archived && $this->template->status === ProcessTemplate::Draft => [
                $this->at($step)." asks the questions in \"{$form->name}\", which have been replaced by a newer version.",
            ],
            default => [],
        };

        return array_merge(
            $problems,
            $this->problemsWithWhatALinkWouldList($step, $form),
            $this->problemsWithWhenItAsksThem($step, $form),
        );
    }

    /**
     * A question that would show the company's own lists to somebody with no account.
     *
     * Rakesh, asked through his link who he handed over to, would be shown everybody who
     * works at Meridian — and so would anybody his email was forwarded to.
     *
     * @return list<string>
     */
    private function problemsWithWhatALinkWouldList(ProcessStep $step, FormDefinition $form): array
    {
        if ($step->participant_kind !== 'external') {
            return [];
        }

        $lists = [
            FormField::UserPicker => 'employees',
            FormField::OrgUnitPicker => 'departments',
            FormField::DesignationPicker => 'designations',
            FormField::OfficePicker => 'offices',
        ];

        return $form->fields
            ->filter(fn (FormField $field): bool => isset($lists[$field->type]))
            ->map(fn (FormField $field): string => $this->at($step)." is answered through a link, with no sign-in, and its question \"{$field->label}\" "
                ."shows the company's list of {$lists[$field->type]}. Anybody holding the link could read it. Ask for "
                .'it in words instead.')
            ->values()
            ->all();
    }

    /**
     * A question that can never be asked, because of what hides it.
     *
     * The same invisible kind as everything else here, and the sharpest of them. A
     * question hidden by a condition that can never be true is simply not on the screen:
     * nothing errors, nobody is refused, and the finance clearance quietly stops
     * collecting the recovery figure. If a later step opens on that figure, the director's
     * approval never appears either, and the exit closes as though it had been given.
     *
     * Three ways a client gets there. A condition naming a question this form does not
     * ask — the usual cause is renaming a question on the new version and forgetting what
     * pointed at it. A condition naming a question *below* it, which cannot be answered
     * in time to decide anything, including a question naming itself. And a condition
     * with nothing usable on the right-hand side, checked the same way a step's is.
     *
     * A question may be hidden only by one above it, so the client's own order is the
     * rule, and it is also what stops two questions hiding each other for ever.
     *
     * @return list<string>
     */
    private function problemsWithWhenItAsksThem(ProcessStep $step, FormDefinition $form): array
    {
        $problems = [];
        $above = [];

        foreach ($form->fields as $field) {
            $at = $this->at($step)."'s question \"{$field->label}\"";

            foreach ((array) ($field->visible_if ?? []) as $set) {
                if (! is_array($set) || ! array_is_list($set) || $set === []) {
                    $problems[] = "{$at} is asked only in certain cases, and one of those cases says "
                        .'nothing, so it is asked on every case. Take it out or say what it depends on.';

                    continue;
                }

                foreach ($set as $condition) {
                    array_push($problems, ...$this->problemsWithWhatHidesIt($at, $condition, $above, $form));
                }
            }

            $above[$field->key] = $field;
        }

        return $problems;
    }

    /**
     * @param  array<string, FormField>  $above  the questions asked before this one, by key
     * @return list<string>
     */
    private function problemsWithWhatHidesIt(string $at, mixed $condition, array $above, FormDefinition $form): array
    {
        if (! is_array($condition)) {
            return ["{$at} is asked only in certain cases, and one of them is not written as a condition."];
        }

        $problems = [];
        $named = $condition['field'] ?? null;
        $operator = $condition['operator'] ?? null;

        if (! is_string($named) || ! array_key_exists($named, $above)) {
            // One moved below the question it decides is still named by its words, never by its key.
            $words = $form->fields->firstWhere('key', $named)->label ?? $this->readable($named);

            $problems[] = "{$at} depends on the answer to \"{$words}\", which is not one "
                .'of the questions asked before it on this step. A question can only depend on an answer '
                .'already given, so this one would never be asked at all. '
                .($above === []
                    ? 'It is the first question on the step, so there is no earlier answer to depend on.'
                    : 'The questions before it are: '
                        .implode(', ', array_map(fn (FormField $earlier): string => $earlier->label, $above)).'.');
        }

        $hides = is_string($named) ? ($above[$named] ?? null) : null;

        // A document is either attached or it is not. Comparing one against a figure or a
        // word is never true, so the question underneath it is simply never asked — the
        // same silent nothing every other refusal here exists to catch.
        if ($hides?->type === FormField::File && $operator !== 'is_set') {
            $problems[] = "{$at} depends on the document attached to \"{$hides->label}\", compared "
                .'with something. A document can only be depended on by whether it was '
                .'attached at all, so this question would never be asked.';
        }

        // The same objection a step's own condition gets, arriving here as well: asking
        // whether a paragraph is over fifty thousand is not a question with an answer, so
        // the question underneath it is never asked, and a step waiting on that answer
        // never opens either.
        if ($hides !== null && in_array($operator, self::OrderingOperators, true)
            && array_key_exists($hides->type, self::KindsWithNoOrder)) {
            $problems[] = "{$at} asks whether the answer to \"{$hides->label}\" ".$this->inWords($operator).' something, and '
                .'that question is answered with '.self::KindsWithNoOrder[$hides->type].' rather than a figure. '
                .'There is no larger or smaller to compare, so this question would never be asked.';
        }

        if (! in_array($operator, self::Operators, true)) {
            $problems[] = "{$at} compares an earlier answer in a way this product does not have: \"".$this->readable($operator).'".';
        }

        // Exactly as a step's own condition is read: whether a question was answered at
        // all is the one comparison with no other side, and every other one needs a value.
        if ($operator === 'is_set') {
            return array_key_exists('value', $condition)
                ? [...$problems, "{$at} depends on whether an earlier question was answered at all, and "
                    .'gives something to compare it against as well. It takes one or the other.']
                : $problems;
        }

        if (! array_key_exists('value', $condition)) {
            return [...$problems, "{$at} depends on an earlier answer with nothing to compare it against."];
        }

        return [...$problems, ...$this->problemsWithTheValueTyped($at, $operator, $condition['value'])];
    }

    /**
     * Everything wrong with who this step belongs to.
     *
     * Invisible in the same way everything else here is. A step naming a way of finding
     * people that this product does not have would resolve to nobody for ever, and a step
     * that disagrees with itself about whether its actor has an account at all is worse:
     * one of the two fields is read when the link is sent and the other when somebody
     * submits, so a candidate's form could be handed to an employee, or an employee's
     * approval sent to an outside address as a link.
     *
     * @return list<string>
     */
    private function problemsWithWhoItBelongsTo(ProcessStep $step): array
    {
        $rule = (array) $step->assignee_rule;
        $kind = $rule['kind'] ?? null;

        if (! in_array($kind, AssigneeResolver::Kinds, true)) {
            return [
                $this->at($step).' does not say who does it in a way this product knows.',
            ];
        }

        // Whoever started the case answers the step that opens it and no other, or they
        // would approve their own case: the control Workday calls a restricted role
        // combination, initiator and approver on the same process.
        if ($kind === 'initiator' && ! $step->is($this->template->steps->first())) {
            return [
                $this->at($step).' is done by whoever started the case. Only the first step can be, the one '
                    .'answered as the case opens: on a later step they would approve their own case.',
            ];
        }

        $hasNoAccount = $step->participant_kind === 'external';

        if (($kind === 'external') !== $hasNoAccount) {
            return [
                $this->at($step).' is set to be done by an employee who signs in, and also through a link by '
                    .'somebody who does not. It has to be one or the other.',
            ];
        }

        return [];
    }

    /**
     * Everything wrong with who a late step widens to.
     *
     * The same invisible kind as everything else here. An escalation naming a way of
     * finding people this product does not have would widen to nobody for ever, and the
     * only sign of it would be a clearance sitting overdue with the one person who was
     * always going to be too busy to do it.
     *
     * An escalation on a step with no target of its own can never fire, because there is
     * no moment at which the step becomes late. And a step cannot escalate to somebody
     * with no account: permission there is the link sent to their address, so widening to
     * `external` would be widening to nobody at all while reading as though somebody had
     * been brought in.
     *
     * @return list<string>
     */
    private function problemsWithWhereItEscalates(ProcessStep $step): array
    {
        $rule = (array) ($step->escalate_to ?? []);

        if ($rule === []) {
            return [];
        }

        $kind = $rule['kind'] ?? null;

        if (! in_array($kind, AssigneeResolver::Kinds, true)) {
            return [
                $this->at($step).' does not say who it goes to when it runs late in a way this product knows.',
            ];
        }

        if ($kind === 'initiator') {
            return [
                $this->at($step).' goes to whoever started the case when it runs late, so '
                    .'they would approve their own case.',
            ];
        }

        if ($kind === 'external') {
            return [
                $this->at($step).' goes to somebody with no account when it runs late. A late step '
                    .'widens to people who can sign in and act on it; somebody with no account acts '
                    .'only through the link sent to their own address.',
            ];
        }

        // The other direction, and the same reason read backwards. Permission on a step
        // answered by somebody with no account is the link sent to them and nothing else,
        // so naming employees for it to widen to when it runs late would name people the
        // engine then refuses — a chase that reads as configured and does nothing.
        if ($step->participant_kind === 'external' || ($step->assignee_rule['kind'] ?? null) === 'external') {
            return [
                $this->at($step).' is answered by somebody with no account, and says it goes to '
                    .'somebody else when it runs late. Only the person the link was sent to can answer '
                    .'it, however long it takes, so it cannot go to anybody else.',
            ];
        }

        if ($step->sla_hours === null) {
            return [
                $this->at($step).' says who it goes to when it runs late, but has no time limit of its '
                    .'own, so there is no moment at which it is late and it would never go to them.',
            ];
        }

        return [];
    }

    /**
     * A time limit set against a day a request does not have, so it would never run out. Only a
     * file can write one: the screen does not offer it. And one that runs out before the day
     * StartX first lets anybody answer the step ({@see ProcessStep::waitsForTheDay()}), so it
     * would be late every time.
     *
     * Only asked of a draft, for the reason {@see self::problemsWithWhatCannotBeLeftOut()} gives.
     *
     * @return list<string>
     */
    private function problemsWithWhatItsLimitCountsFrom(ProcessStep $step): array
    {
        $about = $this->template->subject_kind;

        return match (true) {
            $this->template->status !== ProcessTemplate::Draft || $step->sla_from === ProcessStep::FromOpening => [],
            $about === 'none' => [$this->at($step).' counts its time limit from a joining day or a last working day, and a request has neither. Count it from when the step opens.'],
            $step->sla_from === ProcessStep::BeforeTheDay && $step->sla_hours > 0 && $step->waitsForTheDay($about) => [
                $this->at($step).' is due before '.($about === 'candidate' ? 'the joining day' : 'the last working day')
                    .', and nobody can answer it until that day, so it would be late every time. Make it due on the day or after it.',
            ],
            default => [],
        };
    }

    /**
     * Everything wrong with when this step's holder gets chased.
     *
     * Both refusals here are the invisible kind this whole check exists for: a reminder
     * that can never fire looks exactly like a reminder nobody has needed yet, and the
     * first anybody would hear of it is a statutory breach on a step nobody was chased
     * about.
     *
     * @return list<string>
     */
    private function problemsWithItsChasing(ProcessStep $step): array
    {
        $rule = $step->reminder_rule;

        if ($rule === null || $rule === []) {
            return [];
        }

        // Reminders are fractions of the step's own target, so with no target there is
        // nothing for them to be a fraction of and not one of them would ever be sent.
        if ($step->sla_hours === null) {
            return [
                $this->at($step).' is set to chase whoever holds it, but has no time limit of its own, '
                    .'so there is nothing for a reminder to be part of the way through and none would ever be sent.',
            ];
        }

        $fractions = $rule['nudge_at'] ?? null;

        if (! is_array($fractions) || ! array_is_list($fractions) || $fractions === []) {
            return [
                $this->at($step).' does not say how far through its time limit whoever holds it should be chased.',
            ];
        }

        $problems = [];

        foreach ($fractions as $fraction) {
            if (! is_numeric($fraction) || (float) $fraction <= 0 || (float) $fraction >= 1) {
                $problems[] = $this->at($step).' chases whoever holds it at a moment that is not part of the way '
                    .'through its time limit. A reminder has to go after the step opens and before its time runs out, because the chase at '
                    .'the end already goes to the holder\'s manager.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, list<array{field: FormField, step: ProcessStep}>>  $asked
     * @return list<string>
     */
    private function problemsWithCondition(ProcessStep $step, mixed $condition, array $asked): array
    {
        if (! is_array($condition)) {
            return [$this->at($step).' has a condition that is not written as a condition.'];
        }

        $problems = [];
        $at = $this->at($step);
        $source = $condition['source'] ?? null;
        $field = $condition['field'] ?? null;
        $operator = $condition['operator'] ?? null;

        if (! in_array($source, self::Sources, true)) {
            $problems[] = "{$at} has a condition about \"".$this->readable($source).'". A condition can only ask about an '
                .'earlier answer or about the person the case is for, or about how they are leaving.';
        }

        if (! is_string($field) || trim($field) === '') {
            $problems[] = "{$at} has a condition that does not say what it is about.";
        }

        if (! in_array($operator, self::Operators, true)) {
            $problems[] = "{$at} has a condition that compares in a way this product does not have: \"".$this->readable($operator).'".';
        }

        // Named in the plan on 19 August 2026, when `subject_kind` was added: a hiring
        // request is about a vacant position and about nobody, so a condition on the
        // person's location has no person to read. At run time the snapshot is empty,
        // the condition is false, and the step it guards silently never happens.
        //
        // A candidate fails the same way and was being let through until 22 August 2026:
        // every one of these questions is read off a dated job row, and somebody who has
        // not joined yet has none. An onboarding branching on the office would publish
        // clean and then quietly skip the desk-setup step on every candidate.
        if ($source === 'subject' && $this->template->subject_kind !== 'employee') {
            $problems[] = $this->template->subject_kind === 'candidate'
                ? "{$at} asks about the person this process is about, and a candidate has not joined yet, "
                    .'so there is nothing on record about their department, designation or office.'
                : "{$at} asks about the person this process is about, and this process is about nobody.";
        }

        // The same objection module 01 makes to a permission with no code behind it, and
        // the same failure as a threshold typed as words: a question nothing can answer
        // is quietly false on every case, so the step it guards silently never happens.
        // A grade is the one a client will reach for first, and nothing in this product
        // holds one.
        if ($source === 'subject' && is_string($field) && ! array_key_exists($field, ProcessCase::SubjectFacts)) {
            $problems[] = "{$at} asks \"".$this->readable($field).'" about the person, which is not something '
                .'this system knows about anybody. It knows '.implode(', ', ProcessCase::SubjectFacts).'.';
        }

        if ($source === 'case') {
            array_push($problems, ...$this->problemsWithHowTheyAreLeaving($at, $condition));
        }

        if ($source === 'payload' && is_string($field) && trim($field) !== '') {
            array_push($problems, ...$this->problemsWithTheAnswerItWaitsFor($step, $field, $operator, $asked));
        }

        array_push($problems, ...$this->problemsWithWhatItComparesAgainst($step, $condition));

        return $problems;
    }

    /**
     * A condition on how somebody is leaving that could never be true (module 12 step 4).
     *
     * @param  array<mixed>  $condition
     * @return list<string>
     */
    private function problemsWithHowTheyAreLeaving(string $at, array $condition): array
    {
        if ($this->template->subject_kind !== 'employee') {
            return ["{$at} asks how somebody is leaving, and nobody is leaving on this process."];
        }

        $field = $condition['field'] ?? null;
        $operator = $condition['operator'] ?? null;

        if (is_string($field) && trim($field) !== '' && ! array_key_exists($field, ProcessCase::ExitFacts)) {
            return ["{$at} asks \"".$this->readable($field).'" about the exit, which is not something this system knows '
                .'about an exit. It knows '.implode(', ', ProcessCase::ExitFacts).'.'];
        }

        if (array_key_exists('setting', $condition)) {
            return ["{$at} compares how they are leaving with a company setting, and no setting holds a way of leaving."];
        }

        if (in_array($operator, self::OrderingOperators, true)) {
            return ["{$at} asks whether how they are leaving ".$this->inWords($operator).' something. There is no larger or smaller way of leaving.'];
        }

        return collect(Arr::wrap($condition['value'] ?? []))
            ->reject(fn (mixed $way): bool => is_string($way) && array_key_exists($way, ProcessCase::WaysEmploymentEnds))
            ->map(fn (mixed $way): string => "{$at} asks whether how they are leaving is \"".$this->readable($way).'", which is not one '
                .'of the ways there are: '.strtolower(implode(', ', ProcessCase::WaysEmploymentEnds)).'.')
            ->values()
            ->all();
    }

    /**
     * A step waiting on an answer that can never arrive in time to open it.
     *
     * The sharpest failure this class exists for, and the one module 02 wrote down and
     * could not build: it needs to know which step asks which question, and that is a
     * form, which is this module's. Anjali points the Finance Director's sign-off at a
     * figure. The figure is never collected, or is collected beside his step rather than
     * before it, so when the engine asks whether his step is wanted there is no answer
     * there — his step is skipped, and the exit closes as though he had approved it.
     * Nothing errors and no screen is missing.
     *
     * The case that must survive: a question asked only in certain cases, because an
     * answer above it on its own form hides it. That answer is sometimes there and
     * sometimes not, so the step opens on some cases and not others — which is very
     * likely what the client meant, and is not refused here.
     *
     * @param  array<string, list<array{field: FormField, step: ProcessStep}>>  $asked
     * @return list<string>
     */
    private function problemsWithTheAnswerItWaitsFor(ProcessStep $step, string $field, mixed $operator, array $asked): array
    {
        $at = $this->at($step);
        $occurrences = $asked[$field] ?? [];

        if ($occurrences === []) {
            return ["{$at} opens on the answer to \"{$field}\", which no step in this process asks. "
                .'It would never be answered, so this step would never open and a case would close without it. '
                .$this->whatIsAskedBefore($step, $asked)];
        }

        $problems = [];

        // Every step's answers are pooled under their short names, later steps winning,
        // so two steps asking the same question leave only the last answer standing. The
        // step reads whichever was answered last rather than the one the client had in
        // mind, and which that is depends on the order people happen to act in.
        if (count($occurrences) > 1) {
            $problems[] = "{$at} opens on the answer to \"".$occurrences[0]['field']->label.'", and more than '
                .'one step asks that question: '.$this->listOf($occurrences).'. Only the last answer given is '
                .'kept, so which one decides this step depends on the order people answer in. Give the question '
                .'a different name on all but one of them.';
        }

        // Steps run in groups, and a group opens all at once. A question asked in this
        // step's own group is unanswered at the moment the engine decides whether to open
        // this step, and one asked later is not there at all. The same rule a question on
        // a form already lives by — it may only be hidden by one above it — read across
        // steps instead of down a form.
        $earlier = array_values(array_filter(
            $occurrences,
            fn (array $occurrence): bool => $occurrence['step']->group_no < $step->group_no,
        ));

        if ($earlier === []) {
            $label = $occurrences[0]['field']->label;

            // The likeliest version of this mistake by far: the condition is put on the
            // very step that collects the answer. Said as its own sentence, because
            // "step 2 opens on an answer asked by step 2" is a riddle rather than a
            // refusal.
            $elsewhere = array_filter($occurrences, fn (array $occurrence): bool => ! $occurrence['step']->is($step));

            return [...$problems, $elsewhere === []
                ? "{$at} opens on the answer to \"{$label}\", which is one of the questions this same step "
                    .'asks. Nobody has answered it at the moment this product works out whether to open the '
                    .'step, so the step would never open and nobody would ever be asked. Move the question '
                    .'to a step that runs earlier.'
                : "{$at} opens on the answer to \"{$label}\", which is asked "
                    .'by '.$this->listOf($occurrences).'. Nobody has answered it when this product works out '
                    .'whether to open this step, so the step would never open. Move the question to an '
                    .'earlier step, or move this step after it.'];
        }

        return [...$problems, ...$this->problemsWithTheKindOfAnswer($at, $operator, $earlier[0]['field'])];
    }

    /**
     * Whether the comparison fits what that question actually holds.
     *
     * The same objection as a threshold typed as words, arriving from the left-hand side:
     * asking whether a paragraph is over fifty thousand is not a question with an answer,
     * so the step it guards opens or fails to open on nothing anybody meant.
     *
     * @return list<string>
     */
    private function problemsWithTheKindOfAnswer(string $at, mixed $operator, FormField $field): array
    {
        if ($field->type === FormField::File) {
            return $operator === 'is_set' ? [] : ["{$at} opens on the document attached to \"{$field->label}\", "
                .'compared with something. A document can only be depended on by whether '
                .'it was attached at all, so this step would never open.'];
        }

        if (in_array($operator, self::OrderingOperators, true) && array_key_exists($field->type, self::KindsWithNoOrder)) {
            return ["{$at} opens when the answer to \"{$field->label}\" ".$this->inWords($operator).' something, and that '
                .'question is answered with '.self::KindsWithNoOrder[$field->type].' rather than a figure. '
                .'There is no larger or smaller to compare, so this step would open on cases nobody meant it to.'];
        }

        return [];
    }

    /**
     * @param  list<array{field: FormField, step: ProcessStep}>  $occurrences
     */
    private function listOf(array $occurrences): string
    {
        return implode(', ', array_map(
            fn (array $occurrence): string => $this->at($occurrence['step']),
            $occurrences,
        ));
    }

    /**
     * The questions a client can actually point this step at, so a mistyped name comes
     * back with the list to correct it from rather than only the news that it is wrong.
     *
     * @param  array<string, list<array{field: FormField, step: ProcessStep}>>  $asked
     */
    private function whatIsAskedBefore(ProcessStep $step, array $asked): string
    {
        $before = [];

        foreach ($asked as $occurrences) {
            foreach ($occurrences as $occurrence) {
                if ($occurrence['step']->group_no < $step->group_no) {
                    $before[] = $occurrence;
                }
            }
        }

        // In the order somebody actually answers them, rather than the order the questions
        // happen to be held in here — two steps asking a question of the same name hold
        // both answers together, which otherwise puts finance's remarks among HR's.
        usort($before, fn (array $a, array $b): int => [$a['step']->sequence, $a['field']->sort_order]
            <=> [$b['step']->sequence, $b['field']->sort_order]);

        $labels = array_map(fn (array $occurrence): string => $occurrence['field']->label, $before);

        return $labels === []
            ? 'No step before this one asks anything, so there is no earlier answer to open it on.'
            : 'The questions answered before this step are: '.implode(', ', $labels).'.';
    }

    /**
     * The right-hand side is either a fixed value or the name of a client setting, and
     * a setting's declared kind is checked here rather than at run time — the reason
     * module 01's settings registry keeps a kind at all.
     *
     * @param  array<mixed>  $condition
     * @return list<string>
     */
    private function problemsWithWhatItComparesAgainst(ProcessStep $step, array $condition): array
    {
        $at = $this->at($step);
        $operator = $condition['operator'] ?? null;
        $hasFixedValue = array_key_exists('value', $condition);
        $namesASetting = array_key_exists('setting', $condition);

        // Whether a field was answered at all is the one question with no other side.
        if ($operator === 'is_set') {
            return $hasFixedValue || $namesASetting
                ? ["{$at} has a condition asking only whether a question was answered, and something to compare it against as well."]
                : [];
        }

        if ($hasFixedValue === $namesASetting) {
            return [$hasFixedValue
                ? "{$at} has a condition comparing against both a fixed value and a company setting, and it takes one or the other."
                : "{$at} has a condition with nothing to compare against."];
        }

        if (! $namesASetting) {
            return $this->problemsWithTheValueTyped($at, $operator, $condition['value']);
        }

        $key = $condition['setting'];

        if (! is_string($key) || ! Settings::isDeclared($key)) {
            return ["{$at} compares against a company setting called \"".$this->readable($key).'", '
                .'which is not a setting this system has.'];
        }

        $setting = Settings::declarationOf($key);

        // A setting holds one value of one declared kind and there is no kind that is a
        // list, so asking whether a field is one of a setting can never be true.
        if (in_array($operator, self::ListOperators, true)) {
            return ["{$at} asks whether something ".$this->inWords($operator)." the setting \"{$setting->label}\", which holds "
                .'a single value rather than a list of them.'];
        }

        $kind = $setting->type;

        if (in_array($operator, self::OrderingOperators, true)
            && ! in_array($kind, SettingDeclaration::NumericTypes, true)) {
            return ["{$at} asks whether something ".$this->inWords($operator)." the setting \"{$setting->label}\", which holds "
                .(self::SettingKinds[$kind] ?? $kind).' rather than a number.'];
        }

        return [];
    }

    /**
     * The same shape check the setting side gets, applied to a value somebody typed
     * straight into the condition.
     *
     * Added 22 August 2026 on reviewing this step, where only the setting side was
     * checked. Anjali typing the salary threshold as "fifteen lakh" published clean and
     * was then quietly false on every case afterwards, so the director's approval never
     * appeared and the case closed approved with nobody having approved it — the exact
     * failure this class exists to catch, arriving through the other door.
     *
     * @return list<string>
     */
    private function problemsWithTheValueTyped(string $at, mixed $operator, mixed $value): array
    {
        if (in_array($operator, self::OrderingOperators, true) && ! is_int($value) && ! is_float($value)) {
            return ["{$at} asks whether something ".$this->inWords($operator).' "'.$this->readable($value).'", '
                .'which is not a number.'];
        }

        if (in_array($operator, self::ListOperators, true) && ! is_array($value)) {
            return ["{$at} asks whether something ".$this->inWords($operator).' "'.$this->readable($value).'", '
                .'which is not a list of values.'];
        }

        return [];
    }

    /** Where the problem is, in the words the client gave the step. */
    private function at(ProcessStep $step): string
    {
        return "Step {$step->sequence} \"{$step->name}\"";
    }

    /** A comparison as it reads in a sentence, for one already known to exist. */
    private function inWords(string $operator): string
    {
        return Comparison::Words[$operator];
    }

    private function readable(mixed $value): string
    {
        return match (true) {
            $value === null => 'nothing',
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => get_debug_type($value),
        };
    }
}

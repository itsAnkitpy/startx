<?php

use App\Authorization\StarterRoles;
use App\Filament\Resources\Processes\Pages\ViewProcess;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\OrgUnit;
use App\Models\ProcessTemplate;
use App\Models\SettlementLine;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\Onboarding;
use App\Process\ProcessInWords;
use App\Process\PublishCheck;
use App\Process\StarterProcesses;
use App\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Collection;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Module 12 step 3: the questions under a step, edited on the same screen as the steps. Nilgiri
| Tea's administrator Anjali does it, on the ready-made processes a new company is given.
*/

beforeEach(function () {
    $this->company = Tenant::factory()->create(['name' => 'Nilgiri Tea', 'slug' => 'nilgiri']);

    TenantContext::run($this->company, function () {
        StarterRoles::seed();
        StarterProcesses::seed();
        $this->anjali = nilgiriIsStaffed();
    });

    $this->actingAs($this->anjali);
});

/** The path to a question's boxes: `data.steps.<its step>.questions.<its key>`. One just added has no words. */
function theQuestion(Testable $page, string $step, ?string $words): string
{
    $path = theBoxOf($page, $step).'.questions';
    $key = collect($page->get($path))->search(fn (array $row): bool => $row['label'] === $words);

    expect($key)->not->toBeFalse("\"{$step}\" has no question \"{$words}\" on the page.");

    return "{$path}.{$key}";
}

/** One of the buttons on the row at this path: `delete`, `moveUp` or `moveDown`. */
function onTheRowAt(string $path, string $button): TestAction
{
    return TestAction::make($button)
        ->schemaComponent(str($path)->after('data.')->beforeLast('.')->toString())
        ->arguments(['item' => str($path)->afterLast('.')->toString()]);
}

/** Press "Add a question" on a step and fill it in. */
function addAQuestion(Testable $page, string $step, string $words, string $type, array $boxes = []): string
{
    $page->callAction(TestAction::make('add')->schemaComponent(str(theBoxOf($page, $step))->after('data.').'.questions'));
    $path = theQuestion($page, $step, null);
    $page->set("{$path}.type", $type);

    foreach (['label' => $words, ...$boxes] as $box => $value) {
        $page->set("{$path}.{$box}", $value);
    }

    return $path;
}

/** @return Collection<string, FormField> what a step asks as it is stored, by its words */
function questionsOf(ProcessTemplate $process, string $step): Collection
{
    return collect($process->steps()->where('name', $step)->sole()->form?->fields)->keyBy('label');
}

/*
| Changing them
*/

it('adds, rewords, moves and deletes questions, and a running exit keeps the ones it started with', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $live = starter('exit');
        $leaver = atNilgiri('Rohit', in: OrgUnit::factory()->ofType('company')->create());
        $running = (new CaseEngine)->open($live, $leaver, $this->anjali, now()->addMonth()->toDateString(), 'resignation');
        $asked = questionsOf($live, 'IT clearance');

        $draft = $live->draftToEdit();
        $page = editingTheDraft($draft);
        $page->set(theQuestion($page, 'IT clearance', 'Laptop and other IT equipment returned').'.label', 'Laptop, charger and phone returned');
        $page->callAction(onTheRowAt(theQuestion($page, 'IT clearance', 'Email and other accounts switched off'), 'moveUp'));
        $page->callAction(onTheRowAt(theQuestion($page, 'IT clearance', 'Anything IT wants on the record'), 'delete'));
        addAQuestion($page, 'IT clearance', 'Which laptop was it', FormField::Select, [
            'required' => true,
            'choices' => [['label' => 'Dell'], ['label' => 'Lenovo']],
        ]);
        $page->call('save')->assertHasNoFormErrors()->assertNotified('Draft saved. It is not live yet.');

        $now = questionsOf($draft, 'IT clearance');
        $laptop = $now['Which laptop was it'];

        expect($now->keys()->all())->toBe([
            'Laptop, charger and phone returned', 'Email and other accounts switched off', 'What did not come back, and why',
            'Which are still open, and why', 'Amount to recover from them', 'What the recovery is for', 'Which laptop was it',
        ])
            // The words are the company's; what the answers are kept under is not.
            ->and($now['Laptop, charger and phone returned']->key)->toBe('it_equipment_returned')
            ->and($laptop->required)->toBeTrue()
            ->and(array_column($laptop->options, 'label'))->toBe(['Dell', 'Lenovo'])
            ->and(array_unique($laptop->choices()))->toHaveCount(2)
            ->and($now['Amount to recover from them']->only(['settles_as', 'reason_from']))->toBe(['settles_as' => SettlementLine::Recovery, 'reason_from' => 'it_recovery_reason'])
            // What is live asks exactly what it asked.
            ->and(questionsOf($live->fresh(), 'IT clearance')->map->getAttributes()->all())->toEqual($asked->map->getAttributes()->all())
            // Nothing else was written again.
            ->and($draft->steps()->where('name', 'Admin clearance')->value('form_definition_id'))->toBe($live->steps()->where('name', 'Admin clearance')->value('form_definition_id'))
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);

        $draft->fresh()->publish($this->anjali);
        $imran = User::query()->where('first_name', 'Imran')->sole();
        (new CaseEngine)->decide($running->fresh(), 3, 'approved', $imran, ['it_equipment_returned' => true, 'accounts_switched_off' => true]);

        expect($running->fresh()->liveSteps()->where('sequence', 3)->sole()->outcome)->toBe('approved');

        $next = (new CaseEngine)->open(starter('exit'), atNilgiri('Kavya', in: OrgUnit::query()->first()), $this->anjali, now()->addMonth()->toDateString(), 'resignation');
        (new CaseEngine)->decide($next, 3, 'approved', $imran, ['it_equipment_returned' => true, 'accounts_switched_off' => true, $laptop->key => $laptop->choices()[1]]);

        expect($next->fresh()->answersSoFar()[$laptop->key])->toBe($laptop->choices()[1]);
    });
});

it('saves every kind of question with its limits, and keeps what each choice is stored as when it is reworded', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);
        $kinds = array_diff(FormField::Types, FormField::TypesWithChoices);

        foreach ($kinds as $kind) {
            addAQuestion($page, 'IT gets ready', "A new {$kind}", $kind, match ($kind) {
                FormField::Text => ['max_length' => 40],
                FormField::Number => ['min' => 0, 'max' => 2.5],
                default => [],
            });
        }

        addAQuestion($page, 'IT gets ready', 'Seat', FormField::Multiselect, ['choices' => [['label' => 'Window'], ['label' => 'Aisle']]]);
        $page->call('save')->assertHasNoFormErrors();
        $first = questionsOf($draft, 'IT gets ready');

        foreach ($kinds as $kind) {
            expect($first["A new {$kind}"]->type)->toBe($kind);
        }

        expect($first['A new text']->validation)->toBe(['max_length' => 40])
            ->and($first['A new number']->validation)->toEqual(['min' => 0, 'max' => 2.5])
            ->and($first['A new money']->settles_as)->toBeNull();

        $page = editingTheDraft($draft);
        $seat = theQuestion($page, 'IT gets ready', 'Seat');
        $window = array_key_first($page->get("{$seat}.choices"));
        $page->callAction(onTheRowAt("{$seat}.choices.{$window}", 'moveDown'));
        $page->set("{$seat}.choices.{$window}.label", 'By the window')
            ->set(theQuestion($page, 'IT gets ready', 'A new text').'.max_length', '')
            ->call('save')->assertHasNoFormErrors();
        $second = questionsOf($draft, 'IT gets ready');

        expect($second['Seat']->options)->toEqual([$first['Seat']->options[1], [...$first['Seat']->options[0], 'label' => 'By the window']])
            ->and($second['A new text']->validation)->toBe([])
            // The set it replaced was never live, so it goes.
            ->and(FormDefinition::query()->where('key', 'it_ready')->count())->toBe(1);
    });
});

it('says the choices and the limits of each question on the process\'s page, so somebody can see one is gone before it goes live', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $asks = fn (): Collection => collect((new ProcessInWords($draft->fresh()))->steps()[0]['asks']);

        expect($asks())->toContain('Employment type (must be answered, one of "Permanent", "Fixed-term contract" or "Intern")')
            ->toContain('How many positions (must be answered, from 1 to 50)');

        $page = editingTheDraft($draft);
        $types = theQuestion($page, 'Raise the request', 'Employment type').'.choices';
        $contract = collect($page->get($types))->search(fn (array $choice): bool => $choice['label'] === 'Fixed-term contract');
        $page->callAction(onTheRowAt("{$types}.{$contract}", 'delete'));

        foreach ([
            ['Shifts', FormField::Multiselect, ['choices' => [['label' => 'Day'], ['label' => 'Night, with a cab']]]],
            ['Team', FormField::Select, []],
            ['Code', FormField::Text, ['max_length' => 1]],
            ['Reason', FormField::Textarea, ['max_length' => 300]],
            ['Hours', FormField::Number, ['min' => 0, 'max' => 7.5]],
            ['Floor', FormField::Number, ['min' => -2]],
            ['Joining bonus', FormField::Money, ['max' => 150000]],
            ['Cab fare', FormField::Money, ['min' => 99.5]],
            ['Anything else', FormField::Text, []],
        ] as [$words, $kind, $boxes]) {
            addAQuestion($page, 'Raise the request', $words, $kind, $boxes);
        }

        $page->call('save')->assertHasNoFormErrors();

        expect($asks())->toContain('Employment type (must be answered, one of "Permanent" or "Intern")')
            ->and($asks()->take(-9)->values()->all())->toBe([
                'Shifts (any of "Day" or "Night, with a cab")',
                'Team (no choices yet)',
                'Code (at most 1 letter)',
                'Reason (at most 300 letters)',
                'Hours (from 0 to 7.5)',
                'Floor (at least -2)',
                'Joining bonus (at most ₹1,50,000)',
                'Cab fare (at least ₹99.50)',
                'Anything else',
            ]);

        Livewire::test(ViewProcess::class, ['record' => $draft->getKey()])
            ->assertSee('one of "Permanent" or "Intern"')->assertDontSee('Fixed-term contract');
    });
});

it('says no limit that is never applied to an answer', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $asked = $draft->steps()->first()->form->fields;
        // What an import could leave: a limit its kind of answer does not have, and ones that are not limits.
        $asked->firstWhere('key', 'positions')->update(['validation' => ['min' => 'one', 'max_length' => 3]]);
        $asked->firstWhere('key', 'justification')->update(['validation' => ['max_length' => 0, 'max' => 9]]);

        expect((new ProcessInWords($draft->fresh()))->steps()[0]['asks'])
            ->toContain('How many positions (must be answered)')->toContain('Why the role is needed (must be answered)');
    });
});

it('asks something on a step that asked nothing, and asks nothing once its last question goes', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        addAQuestion($page, 'HR final check', 'Exit papers filed', FormField::Boolean, ['required' => true]);
        $page->call('save')->assertHasNoFormErrors();

        $form = $draft->steps()->where('name', 'HR final check')->sole()->form;
        expect($form->name)->toBe('HR final check')
            ->and($form->fields->pluck('label')->all())->toBe(['Exit papers filed'])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);

        $page = editingTheDraft($draft);
        $page->callAction(onTheRowAt(theQuestion($page, 'HR final check', 'Exit papers filed'), 'delete'));
        $page->call('save')->assertHasNoFormErrors();

        expect($draft->steps()->where('name', 'HR final check')->value('form_definition_id'))->toBeNull()
            ->and(FormDefinition::query()->find($form->getKey()))->toBeNull();
    });
});

it('says which way an amount goes on an exit\'s settlement, and drops its reason with it', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        addAQuestion($page, 'IT clearance', 'Phone bill', FormField::Money, ['settles_as' => SettlementLine::Recovery, 'max' => 5000]);
        $page->set(theQuestion($page, 'Admin clearance', 'Amount to recover from them').'.settles_as', '')
            ->call('save')->assertHasNoFormErrors();

        expect(questionsOf($draft, 'IT clearance')['Phone bill']->only(['settles_as', 'validation']))->toEqual(['settles_as' => SettlementLine::Recovery, 'validation' => ['max' => 5000]])
            ->and(questionsOf($draft, 'Admin clearance')['Amount to recover from them']->only(['settles_as', 'reason_from']))->toBe(['settles_as' => null, 'reason_from' => null]);
    });
});

/*
| One company's sets of questions stay apart
*/

it('gives a step its own questions once they are edited, where another process or another step asks the same ones', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $draft->publish($this->anjali);
        $shared = $draft->steps()->where('name', 'Finance clearance')->sole()->form;
        $other = new ProcessTemplate(['key' => 'exit_abroad', 'name' => 'Exit abroad', 'subject_kind' => 'employee']);
        $other->forceFill(['version' => 1, 'status' => ProcessTemplate::Draft])->save();
        $draft->steps()->where('name', 'Finance clearance')->sole()->replicate()->fill(['template_id' => $other->getKey(), 'sequence' => 1])->save();

        $next = $draft->draftToEdit();
        // Two of its own steps share one as well.
        $next->steps()->where('name', 'HR final check')->sole()->update(['form_definition_id' => $next->steps()->where('name', 'Admin clearance')->value('form_definition_id')]);
        $adminsOwn = $next->steps()->where('name', 'Admin clearance')->value('form_definition_id');

        $page = editingTheDraft($next);
        $page->set(theQuestion($page, 'Finance clearance', 'Advances and expenses settled').'.label', 'Nothing left to settle')
            ->set(theQuestion($page, 'Admin clearance', 'ID card and keys returned').'.label', 'ID card returned')
            ->call('save')->assertHasNoFormErrors();
        $next->fresh()->publish($this->anjali);

        expect($shared->fresh()->status)->toBe(FormDefinition::Published)
            ->and($next->steps()->where('name', 'Finance clearance')->sole()->form->only(['status', 'version']))->toBe(['status' => FormDefinition::Published, 'version' => 1])
            ->and($next->steps()->where('name', 'Finance clearance')->sole()->form->key)->not->toBe($shared->key)
            ->and($next->steps()->where('name', 'HR final check')->value('form_definition_id'))->toBe($adminsOwn)
            ->and(FormDefinition::query()->find($adminsOwn)->status)->toBe(FormDefinition::Published);
    });
});

/*
| What cannot be deleted
*/

it('refuses to delete a question something needs, saying what, on the screen and in the save', function (string $process, string $step, string $question, string $why, ?Closure $first = null) {
    TenantContext::run($this->company, function () use ($process, $step, $question, $why, $first) {
        $draft = starter($process);
        $first !== null && $first($draft);
        $before = questionsOf($draft, $step)->map->getAttributes()->all();

        $page = editingTheDraft($draft);
        $path = theQuestion($page, $step, $question);
        $page->mountAction(onTheRowAt($path, 'delete'))
            ->assertMountedActionModalSee(["\"{$question}\" cannot be deleted", $why])
            ->callMountedAction();

        expect($page->get("{$path}.label"))->toBe($question);

        // A browser leaving the row out without pressing the button is refused as well.
        $page->set(theBoxOf($page, $step).'.questions', collect($page->get(theBoxOf($page, $step).'.questions'))->reject(fn (array $row): bool => $row['label'] === $question)->all())
            ->call('save')
            ->assertNotified('The draft was not saved');

        expect(questionsOf($draft, $step)->map->getAttributes()->all())->toEqual($before);
    });
})->with([
    'one StartX starts an onboarding with' => ['onboarding', 'Start the onboarding', 'Reports to', 'StartX uses its answer later. You can reword it.'],
    'one StartX starts a hiring request with' => ['hiring_request', 'Raise the request', 'How many positions', 'StartX uses its answer later.'],
    'the new employee\'s work email' => ['onboarding', 'Create the employee', 'Work email', 'The new employee signs in with it.'],
    'the pay the offer letter prints' => ['onboarding', 'Issue the offer', 'Annual pay offered', 'The letter this step issues prints it.'],
    'one another question depends on' => ['exit', 'IT clearance', 'Laptop and other IT equipment returned', 'Whether "What did not come back, and why" is asked depends on it.'],
    'one a step opens on' => ['hiring_request', 'Raise the request', 'Annual pay', '"Director approval" uses its answer.',
        fn (ProcessTemplate $hiring) => $hiring->steps()->first()->form->fields->firstWhere('key', 'annual_ctc')->update(['label' => 'Annual pay'])],
    'one saying which department has a step' => ['exit', 'Finance clearance', 'Anything finance wants on the record', '"HR final check" uses its answer.',
        fn (ProcessTemplate $exit) => $exit->steps()->where('name', 'HR final check')->sole()->update(['escalate_to' => ['kind' => 'role_in_scope', 'role' => 'hr_head', 'department_from' => 'finance_remarks'], 'sla_hours' => 24])],
]);

it('still protects what StartX reads once another step is moved above the one asking it', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $page = editingTheDraft($draft);
        $page->set('data.steps', ['new' => ['name' => 'HR checks the vacancy', 'kind' => 'role_global', 'role' => 'hr_head'], ...$page->get('data.steps')])
            ->call('save')->assertHasNoFormErrors();

        $page = editingTheDraft($draft);
        $page->mountAction(onTheRowAt(theQuestion($page, 'Raise the request', 'Designation'), 'delete'))
            ->assertMountedActionModalSee(['"Designation" cannot be deleted', 'StartX uses its answer later.']);

        expect((new PublishCheck($draft->fresh()))->problems())
            ->toBe(['Step 2 "Raise the request" has to be the first step, because StartX uses its answers later. Move it back to the top.']);
    });
});

it('refuses to delete a choice a question or a step depends on, and lets the others go', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $first = $draft->steps()->first()->form;
        $first->fields->firstWhere('key', 'justification')->update(['visible_if' => [[['field' => 'employment_type', 'operator' => '=', 'value' => 'permanent']]]]);
        $draft->steps()->where('name', 'Director approval')->sole()->update(['open_conditions' => [[['source' => 'payload', 'field' => 'employment_type', 'operator' => 'in', 'value' => ['intern']]]]]);

        $page = editingTheDraft($draft);
        $path = theQuestion($page, 'Raise the request', 'Employment type').'.choices';
        $row = fn (string $label): string => $path.'.'.collect($page->get($path))->search(fn (array $choice): bool => $choice['label'] === $label);

        $page->mountAction(onTheRowAt($row('Permanent'), 'delete'))
            ->assertMountedActionModalSee(['"Permanent" cannot be deleted', 'Whether "Why the role is needed" is asked depends on it.'])
            ->callMountedAction()->unmountAction();
        $page->mountAction(onTheRowAt($row('Intern'), 'delete'))
            ->assertMountedActionModalSee(['"Intern" cannot be deleted', 'Whether "Director approval" opens depends on it.'])
            ->callMountedAction()->unmountAction();
        $page->callAction(onTheRowAt($row('Fixed-term contract'), 'delete'));

        expect(collect($page->get($path))->pluck('label')->all())->toBe(['Permanent', 'Intern']);

        $kept = $page->get($path);
        $page->set($path, collect($kept)->where('label', 'Intern')->all())->call('save')->assertNotified('The draft was not saved');
        $page->set($path, $kept)->call('save')->assertHasNoFormErrors();

        expect(questionsOf($draft, 'Raise the request')['Employment type']->choices())->toBe(['permanent', 'intern']);
    });
});

it('says what else goes with a question, and lets an amount go once its reason has', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $page = editingTheDraft($exit);
        $page->mountAction(onTheRowAt(theQuestion($page, 'IT clearance', 'What the recovery is for'), 'delete'))
            ->assertMountedActionModalSee('"Amount to recover from them" will then go on the settlement with no reason. Nothing is deleted until you save the draft.')
            ->callMountedAction();
        $page->call('save')->assertHasNoFormErrors();

        expect(questionsOf($exit, 'IT clearance')['Amount to recover from them']->reason_from)->toBeNull();

        $page = editingTheDraft($exit);
        $page->callAction(onTheRowAt(theQuestion($page, 'IT clearance', 'Amount to recover from them'), 'delete'));
        $page->call('save')->assertHasNoFormErrors();

        expect(questionsOf($exit, 'IT clearance'))->not->toHaveKey('Amount to recover from them')
            ->and((new PublishCheck($exit->fresh()))->problems())->toBe([]);

        $onboarding = editingTheDraft(starter('onboarding'));
        $onboarding->mountAction(onTheRowAt(theQuestion($onboarding, 'Candidate checks their details', 'PAN, if you have one'), 'delete'))
            ->assertMountedActionModalSee('It will then be empty on the employee')
            ->unmountAction();
        // Asked as the onboarding starts as well, so nothing is lost.
        $onboarding->mountAction(onTheRowAt(theQuestion($onboarding, 'Candidate checks their details', 'Personal email'), 'delete'))
            ->assertMountedActionModalDontSee('It will then be empty')
            ->unmountAction();

        // But the first link goes to what was typed at the start, before the candidate is asked.
        $onboarding->mountAction(onTheRowAt(theQuestion($onboarding, 'Start the onboarding', 'Personal email'), 'delete'))
            ->assertMountedActionModalSee('Nobody will then be emailed the link to check their details.')
            ->unmountAction();

        $hiring = editingTheDraft(starter('hiring_request'));
        $hiring->mountAction(onTheRowAt(theQuestion($hiring, 'Raise the request', 'Employment type'), 'delete'))
            ->assertMountedActionModalSee('Everybody hired will then be recorded as permanent.')
            ->unmountAction();
        $kinds = theQuestion($hiring, 'Raise the request', 'Employment type').'.choices';
        $hiring->mountAction(onTheRowAt($kinds.'.'.array_key_first($hiring->get($kinds)), 'delete'))
            ->assertMountedActionModalSee('Once this is live, only "Reset" brings it back.');
    });
});

it('says what a whole step takes with it, by the names of its questions', function () {
    TenantContext::run($this->company, function () {
        $page = editingTheDraft(starter('onboarding'));

        // Not the email and the phone, which the start asks as well.
        $page->mountAction(onTheRowAt(theBoxOf($page, 'Candidate checks their details'), 'delete'))
            ->assertMountedActionModalSee('"Date of birth", "PAN, if you have one", "Bank account number", "IFSC of your bank branch" and "UAN (provident fund), if you have one" will then be empty on the employee')
            ->unmountAction()
            ->mountAction(onTheRowAt(theBoxOf($page, 'HR check before the offer'), 'delete'))
            ->assertMountedActionModalDontSee('will then be empty');
    });
});

it('gives an amount its reason again when it is put back on the settlement', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');

        foreach (['' => null, SettlementLine::Recovery => 'it_recovery_reason'] as $goes => $reason) {
            $page = editingTheDraft($draft);
            $page->set(theQuestion($page, 'IT clearance', 'Amount to recover from them').'.settles_as', $goes)->call('save')->assertHasNoFormErrors();

            expect(questionsOf($draft, 'IT clearance')['Amount to recover from them']->reason_from)->toBe($reason);
        }
    });
});

it('lets the work email be made optional again, for somebody who never signs in', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');

        foreach ([true, false] as $required) {
            $page = editingTheDraft($draft);
            $page->set(theQuestion($page, 'Create the employee', 'Work email').'.required', $required)->call('save')->assertHasNoFormErrors();

            expect(questionsOf($draft, 'Create the employee')['Work email']->required)->toBe($required);
        }
    });
});

/*
| What a browser may not do
*/

it('keeps the kind and the key of a stored question, and what StartX needs answered, whatever a browser sends', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);
        $path = theQuestion($page, 'Start the onboarding', 'Reports to');

        $page->set("{$path}.type", FormField::Text)
            ->set("{$path}.key", 'annual_ctc')
            ->set("{$path}.required", false)
            ->set("{$path}.label", 'Who they report to')
            ->call('save');

        $stored = questionsOf($draft, 'Start the onboarding')['Who they report to'];
        expect($stored->only(['key', 'type', 'required']))->toBe(['key' => 'reports_to', 'type' => FormField::UserPicker, 'required' => true])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);
    });
});

it('says which questions must be answered and why, and never to delete one StartX needs', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $draft->steps()->first()->form->fields->where('key', '!=', 'positions')->each->delete();

        editingTheDraft($draft)
            ->assertSee('How many positions (must be answered)')
            ->assertSee('StartX uses its answer later.')
            ->assertDontSee('To change this, delete the question');
    });
});

it('saves a question once when a browser sends it twice, and never lends one step another\'s', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $path = theBoxOf($page, 'IT clearance').'.questions';
        $rows = $page->get($path);
        $admins = $page->get(theQuestion($page, 'Admin clearance', 'ID card and keys returned'));

        $page->set($path, [...$rows, 'twice' => [...reset($rows), 'label' => 'The same one again'], 'theirs' => $admins])
            ->call('save')->assertHasNoFormErrors();
        $keys = questionsOf($draft, 'IT clearance')->pluck('key');

        expect($keys)->toHaveCount(count($rows) + 1)
            ->and($keys)->not->toContain('id_card_returned');
    });
});

it('adds no kind of employment the employee\'s record does not know', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $page = editingTheDraft($draft)->assertSee('you can reword or delete these but not add to them');
        $path = theQuestion($page, 'Raise the request', 'Employment type').'.choices';
        $page->set($path, [...$page->get($path), 'new' => ['value' => null, 'label' => 'Consultant']])->call('save')->assertHasNoFormErrors();

        expect(questionsOf($draft, 'Raise the request')['Employment type']->choices())->toBe(['permanent', 'contract', 'intern']);
    });
});

it('refuses a second save when only a question changed since the page was opened', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $hers = editingTheDraft($draft);
        $theirs = editingTheDraft($draft);

        $theirs->set(theQuestion($theirs, 'IT clearance', 'What the recovery is for').'.label', 'Why')->call('save')->assertHasNoFormErrors();
        $hers->set(theQuestion($hers, 'IT clearance', 'What the recovery is for').'.label', 'The reason')->call('save')->assertNotified('The draft was not saved');

        expect(questionsOf($draft, 'IT clearance'))->toHaveKey('Why')->not->toHaveKey('The reason');
    });
});

/*
| What the boxes say and refuse
*/

it('refuses a question with no words, no kind, the words of another, a formula, or limits that cross', function () {
    TenantContext::run($this->company, function () {
        $page = editingTheDraft(starter('exit'));
        $empty = addAQuestion($page, 'HR final check', '', '');
        $same = addAQuestion($page, 'HR clearance', 'Anything HR wants on the record', FormField::Text, ['max_length' => 256]);
        $crossed = addAQuestion($page, 'IT clearance', 'Laptops', FormField::Number, ['min' => 5, 'max' => 2]);
        $formula = addAQuestion($page, 'IT clearance', ' =1+1', FormField::Date);
        $choice = addAQuestion($page, 'IT clearance', 'Which', FormField::Select, ['choices' => ['a' => ['label' => 'One'], 'b' => ['label' => 'One'], 'c' => ['label' => '']]]);

        $page->call('save')->assertHasErrors(["{$formula}.label", "{$empty}.label", "{$empty}.type", "{$same}.label", "{$same}.max_length", "{$crossed}.max", "{$choice}.choices.a.label", "{$choice}.choices.c.label"])
            ->assertSee('Write the question.')
            ->assertSee('This cannot be less than the smallest allowed.');
    });
});

it('takes words differing only by a capital or a space at the end as the same', function () {
    TenantContext::run($this->company, function () {
        $page = editingTheDraft(starter('onboarding'));
        $phone = theQuestion($page, 'Start the onboarding', 'Phone');
        $again = addAQuestion($page, 'Start the onboarding', 'phone ', FormField::Text);
        $shift = addAQuestion($page, 'IT gets ready', 'Shift', FormField::Select, ['choices' => ['a' => ['label' => 'Day'], 'b' => ['label' => 'DAY']]]);

        $page->call('save')->assertHasErrors(["{$phone}.label", "{$again}.label", "{$shift}.choices.a.label", "{$shift}.choices.b.label"])
            ->assertSee('Two questions on one step cannot have the same words.')
            ->assertSee('Two choices cannot have the same words.');
    });
});

it('offers what each process and each step can use, and warns about a list shown through a link', function () {
    TenantContext::run($this->company, function () {
        $exit = editingTheDraft(starter('exit'));
        $path = addAQuestion($exit, 'Leaver confirms the handover', 'Who takes over from you', FormField::UserPicker);
        $exit->assertSee('Anybody holding the link could read your whole list of employees.')
            ->set("{$path}.type", FormField::Money)
            ->assertDontSee('Anybody holding the link could read')
            ->set("{$path}.settles_as", SettlementLine::Payable)
            ->call('save')->assertHasErrors("{$path}.settles_as")
            ->assertSee('The person leaving cannot say what they are owed.')
            ->set("{$path}.type", FormField::Equipment)
            ->call('save')->assertHasErrors("{$path}.type");

        // The same list is fine for somebody who signs in.
        $inside = editingTheDraft(starter('exit'));
        addAQuestion($inside, 'IT clearance', 'Who takes over', FormField::UserPicker);
        $inside->assertDontSee('Anybody holding the link could read');
    });
});

it('says who can read the answers of each step', function (string $process, string $step, string $said) {
    TenantContext::run($this->company, function () use ($process, $step, $said) {
        $draft = starter($process);
        $only = $draft->steps()->where('name', $step)->sole();
        $draft->steps()->where('sequence', '>', $only->sequence)->update(['form_definition_id' => null]);

        editingTheDraft($draft)->assertSee($said);
    });
})->with([
    'the start of an onboarding' => ['onboarding', 'Start the onboarding', 'Everybody who does a later step of the onboarding can read these answers.'],
    'the start of a hiring request' => ['hiring_request', 'Raise the request', 'or of an onboarding started from it, can read these answers. The first two short ones name it in lists, emails and posts to your channels.'],
    'a candidate\'s own step' => ['onboarding', 'Candidate checks their details', 'such as in a letter or on the employee\'s record. Anybody with a step on the same onboarding can open the files.'],
    'a clearance' => ['exit', 'Manager clearance', 'Whoever answers this step sees these answers until it is done.'],
]);

it('says in words when a question is asked, and saves that back untouched', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $was = questionsOf($draft, 'Admin clearance')['What did not come back, and why']->visible_if;
        $page = editingTheDraft($draft)->assertSee('Only if "ID card and keys returned" is no.');
        $page->set(theQuestion($page, 'Admin clearance', 'What did not come back, and why').'.label', 'What is missing')->call('save')->assertHasNoFormErrors();

        expect(questionsOf($draft, 'Admin clearance')['What is missing']->visible_if)->toEqual($was);
    });
});

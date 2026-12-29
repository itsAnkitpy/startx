<?php

use App\Authorization\Permission;
use App\Authorization\StarterRoles;
use App\Exceptions\ProcessRefused;
use App\Filament\Resources\Processes\Pages\EditProcess;
use App\Filament\Resources\Processes\Pages\ListProcesses;
use App\Filament\Resources\Processes\Pages\ViewProcess;
use App\Models\FormDefinition;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\DraftSteps;
use App\Process\ProcessInWords;
use App\Process\PublishCheck;
use App\Process\StaffingCheck;
use App\Process\StarterProcesses;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Actions\Testing\TestAction;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Module 12 step 2: the steps of a draft, edited on a screen. Nilgiri Tea's administrator
| Anjali does it, on the ready-made processes a new company is given.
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

/** One of the buttons on a step's own row: `delete`, `moveUp` or `moveDown`. */
function onTheRowOf(Testable $page, string $step, string $button): TestAction
{
    return TestAction::make($button)->schemaComponent('steps')->arguments(['item' => str(theBoxOf($page, $step))->afterLast('.')->toString()]);
}

/** @return array<string, int> each step's group by its name, in order */
function whoRunsWhen(ProcessTemplate $process): array
{
    return $process->steps()->pluck('group_no', 'name')->all();
}

/** @return list<array<string, mixed>> everything stored on its steps but the rows' own ids and times */
function stepsAsStored(ProcessTemplate $process): array
{
    return $process->steps()->get()
        ->map(fn (ProcessStep $step): array => collect($step->getAttributes())->except(['id', 'template_id', 'created_at', 'updated_at'])->all())
        ->all();
}

/*
| Nothing changes that nobody changed
*/

it('saves every process back exactly as it was when nothing is touched', function () {
    // Nobody from Nilgiri is signed in while the other two companies are made.
    auth()->logout();
    $this->seed([MeridianSeeder::class, VertexSeeder::class]);
    $checked = 0;

    foreach (Tenant::query()->get() as $company) {
        TenantContext::run($company, function () use (&$checked) {
            $this->actingAs(User::query()->whereHas('roleAssignments.role', fn ($role) => $role->where('key', Role::AdministratorKey))->firstOrFail());

            foreach (ProcessTemplate::query()->where('status', '!=', ProcessTemplate::Archived)->get()->unique('key') as $process) {
                $draft = $process->draftToEdit();
                $before = stepsAsStored($draft);

                editingTheDraft($draft)->call('save')->assertHasNoFormErrors()->assertNotified('Draft saved. It is not live yet.');

                expect(stepsAsStored($draft))->toEqual($before);
                $checked++;
            }
        });
    }

    // Nilgiri's three, Meridian's four and Vertex's one.
    expect($checked)->toBe(8);
});

it('keeps a reminder, a limit in hours, a role and a person that no choice covers any more', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $draft->steps()->where('sequence', 2)->sole()->update([
            'sla_hours' => 30,
            'reminder_rule' => ['nudge_at' => [0.333, 0.6]],
            'assignee_rule' => ['kind' => 'role_global', 'role' => 'gone_role'],
            'escalate_to' => ['kind' => 'specific_user', 'email' => 'gone@nilgiri.test'],
        ]);
        $before = stepsAsStored($draft);

        editingTheDraft($draft)->assertSee('60% of the way')->call('save')->assertHasNoFormErrors();

        expect(stepsAsStored($draft))->toEqual($before);
    });
});

/*
| Adding, renaming and moving
*/

it('lets an administrator reorder the clearances and add a department to them, and runs the new version', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $live = starter('exit');
        $leaver = atNilgiri('Rohit', in: OrgUnit::factory()->ofType('company')->create());
        $running = (new CaseEngine)->open($live, $leaver, $this->anjali, now()->addMonth()->toDateString(), 'resignation');
        $before = stepsAsStored($live);

        $draft = $live->draftToEdit();
        $page = editingTheDraft($draft);
        $page->callAction(onTheRowOf($page, 'IT clearance', 'moveUp'));
        $page->callAction(TestAction::make('addBetween')->schemaComponent('steps')->arguments(['afterItem' => str(theBoxOf($page, 'Finance clearance'))->afterLast('.')->toString()]));

        $added = theBoxOf($page, null);
        $page->set("{$added}.name", '  Security clearance ')
            ->set("{$added}.beside", true)
            ->set("{$added}.kind", 'role_global')
            ->set("{$added}.role", 'admin')
            ->assertSee('Today: Imran Rao.')
            ->set("{$added}.besides", ['held'])
            ->set("{$added}.limit", 3)
            ->set("{$added}.chased", ['50'])
            ->set(theBoxOf($page, 'Manager clearance').'.name', 'Their manager')
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertRedirect();

        expect(whoRunsWhen($draft))->toBe([
            'Their manager' => 1, 'IT clearance' => 1, 'Admin clearance' => 1, 'Finance clearance' => 1, 'Security clearance' => 1,
            'HR clearance' => 1, 'Leaver confirms the handover' => 1, 'HR final check' => 2, "Issue the leaver's letters" => 3,
        ]);

        $security = $draft->steps()->where('name', 'Security clearance')->sole();

        expect($security->only(['sequence', 'participant_kind', 'assignee_rule', 'allowed_outcomes', 'sla_hours', 'reminder_rule', 'escalate_to', 'form_definition_id']))->toEqual([
            'sequence' => 5, 'participant_kind' => 'internal', 'assignee_rule' => ['kind' => 'role_global', 'role' => 'admin'],
            'allowed_outcomes' => ['approved', 'held'], 'sla_hours' => 72, 'reminder_rule' => ['nudge_at' => [0.5]],
            'escalate_to' => null, 'form_definition_id' => null,
        ])->and($draft->fresh()->savedBy->is($this->anjali))->toBeTrue();

        $draft->fresh()->publish($this->anjali);

        // Rohit's exit was running already, and its steps are the ones it opened with.
        expect(stepsAsStored($live->fresh()))->toEqual($before)
            ->and($running->fresh()->template_id)->toBe($live->getKey());
    });
});

it('keeps side-by-side steps together when one is moved to the top of them', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $page->callAction(onTheRowOf($page, 'Admin clearance', 'moveUp'))->call('save');

        expect(array_slice(whoRunsWhen($draft), 0, 3))->toBe(['Admin clearance' => 1, 'Manager clearance' => 1, 'IT clearance' => 1]);

        // Dragged, the final check goes in front of all six and runs on its own.
        $page = editingTheDraft($draft);
        $keys = array_keys($page->get('data.steps'));
        $last = str(theBoxOf($page, 'HR final check'))->afterLast('.')->toString();
        $page->callAction(TestAction::make('reorder')->schemaComponent('steps')->arguments(['items' => [$last, ...array_diff($keys, [$last])]]))->call('save');

        expect(array_values(array_unique(whoRunsWhen($draft))))->toBe([1, 2, 3])
            ->and(array_slice(whoRunsWhen($draft), 0, 3))->toBe(['HR final check' => 1, 'Admin clearance' => 2, 'Manager clearance' => 2]);
    });
});

it('leaves side-by-side steps side by side when another is moved past them one press at a time', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);

        foreach (range(1, 3) as $press) {
            $page->callAction(onTheRowOf($page, 'HR final check', 'moveUp'));
        }

        // Halfway through, it stands between two halves, each still together.
        expect(collect($page->get('data.steps'))->pluck('beside', 'name')->all())->toBe([
            'Manager clearance' => false, 'Admin clearance' => true, 'IT clearance' => true, 'HR final check' => false,
            'Finance clearance' => false, 'HR clearance' => true, 'Leaver confirms the handover' => true, "Issue the leaver's letters" => false,
        ]);

        foreach (range(1, 3) as $press) {
            $page->callAction(onTheRowOf($page, 'HR final check', 'moveUp'));
        }

        $page->call('save')->assertHasNoFormErrors();

        expect(whoRunsWhen($draft))->toBe([
            'HR final check' => 1, 'Manager clearance' => 2, 'Admin clearance' => 2, 'IT clearance' => 2, 'Finance clearance' => 2,
            'HR clearance' => 2, 'Leaver confirms the handover' => 2, "Issue the leaver's letters" => 3,
        ]);

        // A tick taken off by hand between two moves is kept, not put back from before.
        $page = editingTheDraft($draft);
        $page->callAction(onTheRowOf($page, 'HR final check', 'moveDown'));
        $page->callAction(onTheRowOf($page, 'HR final check', 'moveUp'));
        $page->set(theBoxOf($page, 'IT clearance').'.beside', false);
        $page->callAction(onTheRowOf($page, "Issue the leaver's letters", 'moveUp'))->call('save');

        expect(array_slice(whoRunsWhen($draft), 0, 5))->toBe([
            'HR final check' => 1, 'Manager clearance' => 2, 'Admin clearance' => 2, 'IT clearance' => 3, 'Finance clearance' => 3,
        ]);
    });
});

it('adds a step between two side-by-side ones beside them, and one anywhere else on its own', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);

        foreach (['Admin clearance' => 'Security clearance', 'HR final check' => 'Director signs off'] as $above => $name) {
            $page->callAction(TestAction::make('addBetween')->schemaComponent('steps')->arguments(['afterItem' => str(theBoxOf($page, $above))->afterLast('.')->toString()]));
            $added = theBoxOf($page, null);
            $page->set("{$added}.name", $name)->set("{$added}.kind", 'role_global')->set("{$added}.role", 'admin');
        }

        $page->call('save')->assertHasNoFormErrors();

        expect(whoRunsWhen($draft))->toBe([
            'Manager clearance' => 1, 'Admin clearance' => 1, 'Security clearance' => 1, 'IT clearance' => 1, 'Finance clearance' => 1,
            'HR clearance' => 1, 'Leaver confirms the handover' => 1, 'HR final check' => 2, 'Director signs off' => 3, "Issue the leaver's letters" => 4,
        ]);
    });
});

it('leaves the steps under a deleted one running as they did, and not beside the step above', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);

        $page->callAction(onTheRowOf($page, 'IT gets ready', 'delete'))->call('save')->assertHasNoFormErrors();

        expect(array_slice(whoRunsWhen($draft), -3))->toBe(['Issue the appointment letter' => 8, 'Admin gets ready' => 9, 'Create the employee' => 10]);
    });
});

it('moves every number naming a step along with the step', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $exit->steps()->where('name', 'IT clearance')->sole()->update(['on_open' => [['action' => 'ticket.create', 'connection' => 'helpdesk', 'title' => 'Laptop']]]);
        $exit->steps()->where('name', 'HR final check')->sole()->update(['on_complete' => [['action' => 'ticket.close', 'opened_by_step' => 3]]]);

        $page = editingTheDraft($exit);
        $page->callAction(onTheRowOf($page, 'IT clearance', 'moveUp'));
        $page->callAction(onTheRowOf($page, 'IT clearance', 'moveUp'))->call('save');

        expect($exit->steps()->where('name', 'HR final check')->sole()->on_complete)->toEqual([['action' => 'ticket.close', 'opened_by_step' => 1]]);

        $onboarding = starter('onboarding');
        $page = editingTheDraft($onboarding);
        $page->callAction(onTheRowOf($page, 'Department head approval', 'moveUp'))->call('save');
        $check = $onboarding->steps()->where('name', 'HR check before the offer')->sole();

        expect($check->sendsBackTo())->toBe(4)
            ->and($onboarding->steps()->where('sequence', 4)->sole()->name)->toBe('Manager review')
            ->and((new ProcessInWords($onboarding->fresh()))->steps()[4]['may'])->toBe('Approve. Reject, which ends it. Send back to "Manager review".');
    });
});

/*
| Deleting
*/

it('refuses to delete what StartX or another step needs, saying which, on the screen and in the save', function (string $process, string $step, string $why, ?Closure $first = null) {
    TenantContext::run($this->company, function () use ($process, $step, $why, $first) {
        $draft = starter($process);
        $first !== null && $first($draft);
        $before = stepsAsStored($draft);

        $page = editingTheDraft($draft);
        $page->mountAction(onTheRowOf($page, $step, 'delete'))
            ->assertMountedActionModalSee(['cannot be deleted', $why])
            ->callMountedAction();

        expect(collect($page->get('data.steps'))->pluck('name'))->toContain($step);

        // A browser leaving the row out without pressing the button is refused as well.
        $page->set('data.steps', collect($page->get('data.steps'))->reject(fn (array $row): bool => $row['name'] === $step)->all())
            ->call('save')
            ->assertNotified('The draft was not saved');

        expect(stepsAsStored($draft))->toEqual($before);
    });
})->with([
    'the start of an onboarding' => ['onboarding', 'Start the onboarding', 'StartX uses its answers later: "First name"'],
    'the step adding the employee' => ['onboarding', 'Create the employee', 'It adds the employee and their account'],
    'the start of a hiring request' => ['hiring_request', 'Raise the request', 'StartX uses its answers later: "Which part of the company"'],
    'one a case is sent back to' => ['onboarding', 'Manager review', '"HR check before the offer" sends cases back to it.'],
    'one issuing the letter answered later' => ['onboarding', 'Issue the offer', '"Candidate answers the offer" answers the letter it issues.'],
    'one whose ticket is closed later' => ['exit', 'IT clearance', '"HR final check" closes the ticket it opens.',
        fn (ProcessTemplate $exit) => $exit->steps()->where('name', 'HR final check')->sole()->update(['on_complete' => [['action' => 'ticket.close', 'opened_by_step' => 3]]])],
    'one whose answer opens another' => ['exit', 'Finance clearance', '"HR final check" uses the answer to "Advances and expenses settled"',
        fn (ProcessTemplate $exit) => $exit->steps()->where('name', 'HR final check')->sole()->update(['open_conditions' => [[['source' => 'payload', 'field' => 'advances_settled', 'operator' => '=', 'value' => false]]]])],
]);

it('lets a step go once nothing needs it any more', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);

        $page->set(theBoxOf($page, 'HR check before the offer').'.besides', ['rejected']);
        $page->callAction(onTheRowOf($page, 'Manager review', 'delete'));
        $page->callAction(onTheRowOf($page, 'Candidate answers the offer', 'delete'));
        $page->callAction(onTheRowOf($page, 'Issue the offer', 'delete'));
        $page->call('save')->assertHasNoFormErrors()->assertNotified('Draft saved. It is not live yet.');

        expect(array_keys(whoRunsWhen($draft)))->not->toContain('Manager review')->not->toContain('Issue the offer')
            ->and($draft->steps()->where('name', 'HR check before the offer')->sole()->on_complete)->toBe([])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([])
            // Their questions were written for them and never live, so they go as well.
            ->and(FormDefinition::query()->whereNotIn('id', ProcessStep::query()->whereNotNull('form_definition_id')->select('form_definition_id'))->count())->toBe(0);
    });
});

/*
| What each step offers
*/

it('never lets a leaver end or hold their own exit when a step is given to them', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $draft->steps()->where('name', 'Manager clearance')->sole()->update(['allowed_outcomes' => ['approved', 'rejected', 'held']]);
        $page = editingTheDraft($draft);
        $box = theBoxOf($page, 'Manager clearance');

        $page->set("{$box}.late_kind", 'role_global')->set("{$box}.late_role", 'hr_head')
            ->set("{$box}.kind", 'external')
            ->assertSet("{$box}.besides", [])
            // Put back by hand, as a browser could.
            ->set("{$box}.besides", ['rejected', 'held'])
            ->call('save');

        $manager = $draft->steps()->where('name', 'Manager clearance')->sole();

        expect($manager->allowed_outcomes)->toBe(['approved'])
            ->and($manager->participant_kind)->toBe('external')
            ->and($manager->escalate_to)->toBeNull();
    });
});

it('offers neither a link nor a hold on the step sending the leaver\'s letters, and "Make live" refuses both', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $letters = theBoxOf($page, "Issue the leaver's letters");

        $page->set("{$letters}.kind", 'external')->call('save')->assertHasErrors("{$letters}.kind")
            ->set("{$letters}.kind", 'role_in_scope')->set("{$letters}.besides", ['held'])->call('save')->assertHasErrors("{$letters}.besides.0");

        // A file can still write either.
        $step = $draft->steps()->where('name', "Issue the leaver's letters")->sole();
        $step->update(['allowed_outcomes' => ['approved', 'held']]);
        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 8 "Issue the leaver\'s letters" sends a letter and may be put on hold. A hold can be closed without approving, and then '
                .'the letter would never be sent. Untick "Put it on hold" on that step.',
        ]);

        $step->update(['allowed_outcomes' => ['approved'], 'participant_kind' => 'external', 'assignee_rule' => ['kind' => 'external']]);
        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 8 "Issue the leaver\'s letters" sends a letter, so somebody who signs in has to do it. Through a link the letter would never be sent.',
        ]);
    });
});

it('stops an exit going live when its settlement statement would miss an amount, or the leaver would say what they are owed', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $page->callAction(onTheRowOf($page, 'Finance clearance', 'moveDown'));

        foreach (range(1, 3) as $press) {
            $page->callAction(onTheRowOf($page, 'Finance clearance', 'moveDown'));
        }

        $page->call('save')->assertHasNoFormErrors();

        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 8 "Finance clearance" asks for an amount for the settlement, and does not run before Step 7 "Issue the leaver\'s letters", '
                .'which sends the settlement statement. The amount would be missing from it.',
        ]);

        $draft->resetToReadyMade($this->anjali);
        $page = editingTheDraft($draft);
        $page->set(theBoxOf($page, 'Finance clearance').'.kind', 'external')->call('save')->assertHasNoFormErrors();

        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 4 "Finance clearance" asks what the company owes the person leaving, so somebody who signs in has to do it. Through a link, they would say it themselves.',
        ]);
    });
});

it('takes the department and the manager of somebody not here yet from what was answered', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);
        $page->set(theBoxOf($page, 'IT gets ready').'.kind', 'role_in_scope');
        $page->set(theBoxOf($page, 'Admin gets ready').'.kind', 'reporting_manager')->call('save')->assertHasNoFormErrors();

        expect($draft->steps()->where('name', 'IT gets ready')->sole()->assignee_rule)->toEqual(['kind' => 'role_in_scope', 'role' => 'it', 'department_from' => 'department'])
            ->and($draft->steps()->where('name', 'Admin gets ready')->sole()->assignee_rule)->toEqual(['kind' => 'reporting_manager', 'manager_from' => 'reports_to']);
    });
});

it('clears the reminders and the late person with the time limit they hang on', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $draft->steps()->where('name', 'IT clearance')->sole()->update(['reminder_rule' => ['nudge_at' => [0.25]], 'escalate_to' => ['kind' => 'role_global', 'role' => 'hr_head']]);

        $page = editingTheDraft($draft);
        $page->set(theBoxOf($page, 'IT clearance').'.limit', null)->call('save')->assertHasNoFormErrors();

        expect($draft->steps()->where('name', 'IT clearance')->sole()->only(['sla_hours', 'reminder_rule', 'escalate_to']))
            ->toBe(['sla_hours' => null, 'reminder_rule' => null, 'escalate_to' => null])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);
    });
});

it('asks who does it, and offers a request\'s first step only to people who could raise one', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $page = editingTheDraft($draft);
        $first = theBoxOf($page, 'Raise the request');

        $page->set("{$first}.kind", null)->call('save')->assertSee('Choose who does it.')
            ->set("{$first}.kind", 'role_in_scope')->call('save')->assertHasErrors("{$first}.kind")
            ->set("{$first}.kind", 'specific_user')->call('save')->assertSee('Choose a person.')
            ->set("{$first}.email", 'meera@nilgiri.test')->call('save')->assertHasNoErrors();

        // A file can still write it, so "Make live" refuses it too.
        $draft->steps()->where('sequence', 1)->sole()->update(['assignee_rule' => ['kind' => 'role_in_scope', 'role' => 'manager']]);

        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 1 "Raise the request" has to go to anybody with a role, or to one person. Otherwise nobody could raise a request.',
        ]);
    });
});

it('says whose working days a hiring request is counted on, and leaves the stored limits alone', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');

        editingTheDraft($draft)->assertSee('Counted on the working days of the office of whoever raises it.')->assertSee('When it is late, also give it to')->call('save');

        expect($draft->steps()->pluck('sla_hours')->all())->toBe([null, 48, 48]);
    });
});

it('stops a process going live when its first steps offer to send it back', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $page = editingTheDraft($exit);
        $page->set(theBoxOf($page, 'IT clearance').'.besides', ['held', 'sent_back'])
            ->set(theBoxOf($page, 'HR final check').'.besides', ['held', 'sent_back'])
            ->call('save');

        // Said on the screen only: a process like it runs, and is not called broken in a case's history.
        expect((new PublishCheck($exit->fresh()))->problems())->toBe([]);

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])
            ->mountAction('makeLive')
            ->assertMountedActionModalSee('Step 3 "IT clearance" may send the case back, and no step runs before it.')
            ->assertMountedActionModalDontSee('HR final check')
            ->callMountedAction();

        expect($exit->fresh()->status)->toBe(ProcessTemplate::Draft);
    });
});

it('stops a process going live when a late step would go to nobody', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        Role::factory()->keyed('hr_director', 'HR Director')->create();
        $exit->steps()->where('name', 'IT clearance')->sole()->update(['escalate_to' => ['kind' => 'role_global', 'role' => 'hr_director']]);
        $exit->steps()->where('name', 'HR clearance')->sole()->update(['escalate_to' => ['kind' => 'specific_user', 'email' => 'gone@nilgiri.test']]);

        expect((new StaffingCheck($exit->fresh()))->jobsNobodyHolds())->toBe([
            'HR Director' => 'Nobody who can sign in holds the role "HR Director", which gets "IT clearance" when it is late. Give it to somebody first.',
            'gone@nilgiri.test' => 'gone@nilgiri.test gets "HR clearance" when it is late and cannot sign in. Choose somebody else.',
        ]);
    });
});

/*
| Two people, one draft
*/

it('opens the same draft for two people, and refuses the second save, naming who saved first', function () {
    $this->travelTo('2026-12-28 09:30:00');

    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $live = starter('exit');
        $farhan = atNilgiri('Farhan', [Role::AdministratorKey]);

        Livewire::test(ViewProcess::class, ['record' => $live->getKey()])->callAction('edit')->assertRedirect();
        $draft = $live->unfinishedDraft();
        $anjalis = editingTheDraft($draft);

        $this->actingAs($farhan);
        Livewire::test(ViewProcess::class, ['record' => $live->getKey()])->assertSee('Edit the draft')->callAction('edit');
        expect(ProcessTemplate::query()->where('key', 'exit')->count())->toBe(2);

        $farhans = editingTheDraft($draft);
        $farhans->set(theBoxOf($farhans, 'IT clearance').'.name', 'Systems clearance')->call('save');

        $this->actingAs($this->anjali);
        $anjalis->set(theBoxOf($anjalis, 'IT clearance').'.name', 'Computers')->call('save')->assertNoRedirect();

        expect(fn () => (new DraftSteps($draft))->save([], $anjalis->get('openedOn'), $this->anjali))
            ->toThrow(ProcessRefused::class, 'Farhan Rao saved this draft at 15:00 on 28 December, after you opened it.')
            ->and(array_keys(whoRunsWhen($draft)))->toContain('Systems clearance')->not->toContain('Computers');
    });
});

it('says who saved first on an onboarding too, whose fixed boxes the second page can no longer check', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $anjalis = editingTheDraft($draft);

        $this->actingAs(atNilgiri('Farhan', [Role::AdministratorKey]));
        $farhans = editingTheDraft($draft);
        $farhans->set(theBoxOf($farhans, 'IT gets ready').'.name', 'Systems gets ready')->call('save')->assertHasNoFormErrors();

        $this->actingAs($this->anjali);
        $anjalis->call('save')->assertHasNoErrors()->assertNotified('The draft was not saved');

        expect(array_keys(whoRunsWhen($draft)))->toContain('Systems gets ready');
    });
});

it('never makes live what a colleague saved after the page was opened', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $anjalis = Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])->mountAction('makeLive');

        $this->actingAs(atNilgiri('Farhan', [Role::AdministratorKey]));
        $farhans = editingTheDraft($exit);
        $farhans->callAction(onTheRowOf($farhans, 'Finance clearance', 'delete'))->call('save')->assertHasNoFormErrors();

        $this->actingAs($this->anjali);
        $anjalis->callMountedAction()->assertNotified('It did not go live');
        expect($exit->fresh()->status)->toBe(ProcessTemplate::Draft);

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])->callAction('makeLive')->assertNotified('Exit is live.');
    });
});

it('saves a step once when a browser sends it twice', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $rows = $page->get('data.steps');
        $letters = collect($rows)->firstWhere('name', "Issue the leaver's letters");

        $page->set('data.steps', [...$rows, 'copy' => $letters, 'another' => [...$letters, 'id' => "{$letters['id']} "]])->call('save');

        expect($draft->steps()->where('name', "Issue the leaver's letters")->count())->toBe(1)->and($draft->steps()->count())->toBe(8);
    });
});

it('starts from what is live now when a newer version went live while the page was open', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $opened = Livewire::test(ViewProcess::class, ['record' => starter('exit')->getKey()]);

        $farhans = starter('exit')->draftToEdit();
        $farhans->steps()->where('name', 'IT clearance')->sole()->update(['name' => 'Systems clearance']);
        $farhans->publish(atNilgiri('Farhan', [Role::AdministratorKey]));

        $opened->callAction('edit');

        expect(array_keys(whoRunsWhen(starter('exit'))))->toContain('Systems clearance')
            ->and(starter('exit')->only(['version', 'status']))->toBe(['version' => 3, 'status' => ProcessTemplate::Draft]);
    });
});

it('refuses a save onto a draft made live, or reset, since it was opened', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $page = editingTheDraft($exit);
        $exit->resetToReadyMade(atNilgiri('Farhan', [Role::AdministratorKey]));
        $page->call('save')->assertNotified('The draft was not saved');

        $page = editingTheDraft($exit);
        $exit->fresh()->publish($this->anjali);
        $before = stepsAsStored($exit);
        $page->set(theBoxOf($page, 'IT clearance').'.name', 'Computers')->call('save')->assertNotified('The draft was not saved');

        expect(stepsAsStored($exit))->toEqual($before);
    });
});

/*
| Throwing a draft away, and starting again
*/

it('discards a draft and nothing the live version uses', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $live = starter('exit');
        $questions = FormDefinition::query()->pluck('id')->sort()->values()->all();

        // One made by editing asks the live version's questions; one made by a reset has its own.
        foreach ([fn () => $live->draftToEdit(), fn () => $live->resetToReadyMade($this->anjali)] as $draft) {
            Livewire::test(ViewProcess::class, ['record' => $draft()->getKey()])
                ->callAction('discard')
                ->assertNotified('Draft discarded.')
                ->assertRedirect(ViewProcess::getUrl(['record' => $live]));

            expect($live->fresh()->unfinishedDraft())->toBeNull()
                ->and($live->fresh()->steps)->toHaveCount(8)
                ->and(FormDefinition::query()->pluck('id')->sort()->values()->all())->toBe($questions);
        }

        Livewire::test(ViewProcess::class, ['record' => $live->getKey()])->assertActionHidden('discard');
    });
});

it('never discards what a colleague saved after the page was opened', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $draft = starter('exit')->draftToEdit();
        $anjalis = Livewire::test(ViewProcess::class, ['record' => $draft->getKey()])->mountAction('discard');

        $this->actingAs(atNilgiri('Farhan', [Role::AdministratorKey]));
        $farhans = editingTheDraft($draft);
        $farhans->set(theBoxOf($farhans, 'IT clearance').'.name', 'Systems clearance')->call('save')->assertHasNoFormErrors();

        $this->actingAs($this->anjali);
        $anjalis->callMountedAction()->assertNotified('Nothing was changed')->assertNoRedirect();
        expect(array_keys(whoRunsWhen($draft->fresh())))->toContain('Systems clearance');

        // Opened again, with Farhan's change on the page, it is hers to discard.
        Livewire::test(ViewProcess::class, ['record' => $draft->getKey()])->callAction('discard')->assertNotified('Draft discarded.');
        expect($draft->fresh())->toBeNull();
    });
});

it('never discards the only version a company has', function () {
    TenantContext::run($this->company, function () {
        Livewire::test(ViewProcess::class, ['record' => starter('exit')->getKey()])->assertActionHidden('discard')->assertActionVisible('reset');

        expect(fn () => starter('exit')->discard())->toThrow(ProcessRefused::class, 'Reset it instead')
            ->and(starter('exit')->steps)->toHaveCount(8);
    });
});

it('resets a first draft in place, with its questions and no copies left behind', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $ready = stepsAsStored($exit);
        $questions = FormDefinition::query()->count();
        $page = editingTheDraft($exit);
        $page->callAction(onTheRowOf($page, 'IT clearance', 'delete'))->call('save');
        expect($exit->steps()->count())->toBe(7);

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])->callAction('reset')->assertRedirect();

        $withoutTheirIds = fn (array $steps): array => array_map(fn (array $step): array => collect($step)->except('form_definition_id')->all(), $steps);

        expect($withoutTheirIds(stepsAsStored($exit)))->toEqual($withoutTheirIds($ready))
            ->and(starter('exit')->getKey())->toBe($exit->getKey())
            ->and(starter('exit')->version)->toBe(1)
            ->and((new PublishCheck(starter('exit')))->problems())->toBe([])
            ->and(FormDefinition::query()->count())->toBe($questions);
    });
});

it('says whose unfinished changes a reset throws away, and leaves a running exit able to finish', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $exit->publish($this->anjali);
        $leaver = atNilgiri('Rohit', in: OrgUnit::factory()->ofType('company')->create());
        $running = (new CaseEngine)->open(starter('exit'), $leaver, $this->anjali, now()->addMonth()->toDateString(), 'resignation');

        $draft = $exit->draftToEdit();
        editingTheDraft($draft)->call('save');

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])
            ->mountAction('reset')
            ->assertMountedActionModalSee(['last saved by Anjali Rao', 'What is live now stays as it is'])
            ->callMountedAction();

        $draft->fresh()->publish($this->anjali);

        // The questions Rohit's exit asks were replaced by the reset's, and are still his.
        (new CaseEngine)->decide($running->fresh(), 3, 'approved', User::query()->where('first_name', 'Imran')->sole(), [
            'it_equipment_returned' => true, 'accounts_switched_off' => true,
        ]);

        expect($running->fresh()->liveSteps()->where('sequence', 3)->sole()->outcome)->toBe('approved');
    });
});

/*
| Who may, and what the list says
*/

it('opens the editor only to somebody who may change processes, and only on a draft', function () {
    $draft = TenantContext::run($this->company, function () {
        starter('hiring_request')->publish($this->anjali);
        Livewire::test(EditProcess::class, ['record' => starter('hiring_request')->getKey()])->assertNotFound();

        $this->actingAs(User::query()->where('first_name', 'Priya')->sole());
        Livewire::test(EditProcess::class, ['record' => starter('exit')->getKey()])->assertForbidden();

        $branch = OrgUnit::factory()->ofType('company')->create();
        Role::factory()->keyed('branch_admin', 'Branch admin')->withPermissions([Permission::ChangeProcesses])->create();
        $this->actingAs(atNilgiri('Farhan', ['branch_admin'], over: $branch));
        Livewire::test(EditProcess::class, ['record' => starter('exit')->getKey()])->assertForbidden();

        return starter('exit');
    });

    $other = Tenant::factory()->create(['slug' => 'coorg']);
    $theirs = TenantContext::run($other, function () {
        StarterProcesses::seed();

        return starter('exit');
    });

    $this->actingAs($this->anjali)->get('http://nilgiri.localhost/admin/processes/'.$draft->getKey().'/edit')->assertOk();
    $this->get('http://nilgiri.localhost/admin/processes/'.$theirs->getKey().'/edit')->assertNotFound();
});

it('stops a save by somebody who lost the permission while the page was open', function () {
    TenantContext::run($this->company, function () {
        atNilgiri('Farhan', [Role::AdministratorKey]);
        $page = editingTheDraft(starter('exit'));
        $this->anjali->roleAssignments()->delete();
        app()->forgetScopedInstances();

        $page->call('save')->assertForbidden();
    });
});

it('counts the cases still running on an older version, and none that finished or were withdrawn', function () {
    TenantContext::run($this->company, function () {
        starter('exit')->publish($this->anjali);
        $in = OrgUnit::factory()->ofType('company')->create();
        $cases = collect(['Rohit', 'Deepak', 'Neha'])->map(fn (string $name): ProcessCase => (new CaseEngine)
            ->open(starter('exit'), atNilgiri($name, in: $in), $this->anjali, now()->addMonth()->toDateString(), 'resignation'));
        $cases[1]->forceFill(['closed_at' => now()])->save();
        $cases[2]->forceFill(['cancelled_at' => now(), 'cancelled_by' => $this->anjali->getKey(), 'cancellation_reason' => 'She is staying.'])->save();

        $live = starter('exit');
        Livewire::test(ListProcesses::class)->assertTableColumnStateSet('on_older_versions', null, $live);

        $live->draftToEdit()->publish($this->anjali);
        $draft = starter('exit')->draftToEdit();

        Livewire::test(ListProcesses::class)
            ->assertTableColumnStateSet('on_older_versions', 1, ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole())
            ->assertTableColumnStateSet('on_older_versions', null, $draft);
    });
});

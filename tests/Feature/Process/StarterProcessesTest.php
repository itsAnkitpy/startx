<?php

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Authorization\StarterRoles;
use App\Exceptions\ProcessRefused;
use App\Filament\Pages\RaiseARequest;
use App\Filament\Platform\Resources\Tenants\Pages\CreateTenant;
use App\Filament\Resources\Processes\Pages\ListProcesses;
use App\Filament\Resources\Processes\Pages\ViewProcess;
use App\Filament\Resources\Processes\ProcessResource;
use App\Models\Delegation;
use App\Models\Designation;
use App\Models\EmploymentRecord;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\Office;
use App\Models\OrgUnit;
use App\Models\PlatformUser;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AssigneeResolver;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\ProcessInWords;
use App\Process\PublishCheck;
use App\Process\StaffingCheck;
use App\Process\StarterProcesses;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
| Module 12 step 1: a new company's three ready-made processes, switched off, and what has to
| be true before each goes live.
|
| Built the way a company made through the platform is built, with models and none of the demo
| seeders, because both demo companies keep processes of their own.
*/

beforeEach(function () {
    $this->company = Tenant::factory()->create(['name' => 'Nilgiri Tea', 'slug' => 'nilgiri']);

    TenantContext::run($this->company, function () {
        StarterRoles::seed();
        StarterProcesses::seed();
    });
});

function starter(string $key): ProcessTemplate
{
    return ProcessTemplate::query()->where('key', $key)->where('status', '!=', ProcessTemplate::Archived)->latest('version')->first();
}

/** Somebody at Nilgiri, holding these roles over one part of the company, or over all of it. */
function atNilgiri(string $first, array $roles = [], ?OrgUnit $over = null, ?OrgUnit $in = null): User
{
    $person = User::factory()->named($first.' Rao')->create(['work_email' => strtolower($first).'@nilgiri.test']);

    if ($in !== null) {
        EmploymentRecord::factory()->forPerson($person)->in($in)->basedAt(Office::factory()->create())->create();
    }

    foreach ($roles as $role) {
        Role::query()->where('key', $role)->sole()->assignments()->create([
            'user_id' => $person->getKey(),
            'org_unit_id' => $over?->getKey(),
            'includes_descendants' => true,
        ]);
    }

    return $person;
}

/** Everybody the three processes wait on, over the whole company, and Anjali to run it. */
function nilgiriIsStaffed(): User
{
    $anjali = atNilgiri('Anjali', [Role::AdministratorKey]);
    atNilgiri('Priya', ['hr_head', 'finance_approver']);
    atNilgiri('Imran', ['it', 'admin']);
    atNilgiri('Meera', ['manager']);
    atNilgiri('Chandni', ['director']);

    app(Settings::class)->set(AssigneeResolver::StandInSetting, $anjali->getKey());

    return $anjali;
}

/** A hiring request raised by this person, for one post in this part of the company. */
function askedFor(User $by, OrgUnit $department, array $over = []): ProcessCase
{
    $engine = new CaseEngine;
    $request = $engine->open(starter('hiring_request'), by: $by);

    $engine->decide($request, 1, 'approved', $by, [
        'department' => $department->getKey(),
        'designation' => Designation::factory()->create()->getKey(),
        'replaces_a_leaver' => 'new_headcount',
        'positions' => 1,
        'in_the_budget' => true,
        'annual_ctc' => 600000,
        'employment_type' => 'permanent',
        'justification' => 'The second shift has nobody to run it.',
        ...$over,
    ]);

    return $request->fresh();
}

/** @return list<string> who the one step a request waits on belongs to, by first name */
function whoItWaitsOn(ProcessCase $case): array
{
    $waiting = (new AvailableSteps)->for($case->fresh())->sole();

    return (new AssigneeResolver)->resolve($waiting->case, $waiting->step)->pluck('first_name')->sort()->values()->all();
}

/*
| What a new company is given
*/

it('gives a company made on our side its three processes, switched off, and its three added roles', function () {
    Filament::setCurrentPanel('platform');

    $this->actingAs(PlatformUser::create(['name' => 'Ankit Sharma', 'email' => 'ankit@summerhill.test', 'password' => 'password']), 'platform');

    Livewire::test(CreateTenant::class)->fillForm([
        'name' => 'Coorg Coffee',
        'slug' => 'coorg',
        'administrators' => [
            ['first_name' => 'Anjali', 'last_name' => 'Verma', 'work_email' => 'anjali@coorg.test', 'password' => 'password'],
            ['first_name' => 'Chandni', 'last_name' => 'Rao', 'work_email' => 'chandni@coorg.test', 'password' => 'password'],
        ],
    ])->call('create')->assertHasNoFormErrors();

    TenantContext::run(Tenant::query()->where('slug', 'coorg')->sole(), function () {
        expect(ProcessTemplate::query()->orderBy('key')->pluck('status', 'key')->all())
            ->toBe(['exit' => 'draft', 'hiring_request' => 'draft', 'onboarding' => 'draft'])
            ->and(FormDefinition::query()->where('status', '!=', FormDefinition::Draft)->count())->toBe(0)
            ->and(Role::query()->whereIn('key', ['it', 'admin', 'director'])->withCount('permissions')->pluck('permissions_count')->all())
            ->toBe([0, 0, 0]);
    });
});

it('writes all three so that nothing but the people is missing', function () {
    TenantContext::run($this->company, function () {
        foreach (['exit', 'onboarding', 'hiring_request'] as $key) {
            expect((new PublishCheck(starter($key)))->problems())->toBe([]);
        }

        // An answer is pooled under its question's name, so the same name twice in one exit
        // would leave only the last department's figure.
        $asked = starter('exit')->steps->flatMap(fn (ProcessStep $step) => $step->form?->fields->pluck('key') ?? []);

        expect($asked->duplicates()->all())->toBe([]);
    });
});

it('offers none of them to raise until it is live', function () {
    TenantContext::run($this->company, function () {
        $anjali = nilgiriIsStaffed();
        $meera = User::query()->where('first_name', 'Meera')->sole();

        $this->actingAs($meera);
        expect(RaiseARequest::canAccess())->toBeFalse();

        starter('hiring_request')->publish($anjali);
        expect(RaiseARequest::canAccess())->toBeTrue();
    });
});

/*
| What stops one going live: the jobs and the fallback person
*/

it('names every job nobody in the company can do, with the steps waiting on it', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        User::query()->where('first_name', 'Imran')->sole()->update(['active' => false]);
        User::query()->where('first_name', 'Priya')->sole()->update(['work_email' => null]);

        expect(array_values((new StaffingCheck(starter('exit')))->jobsNobodyHolds()))->toBe([
            'Nobody who can sign in holds the role "Admin", which does "Admin clearance". Give it to somebody first.',
            'Nobody who can sign in holds the role "IT", which does "IT clearance". Give it to somebody first.',
            'Nobody who can sign in holds the role "Finance Approver", which does "Finance clearance". Give it to somebody first.',
            'Nobody who can sign in holds the role "HR Head", which does "HR clearance", "HR final check" and "Issue the leaver\'s letters". Give it to somebody first.',
        ]);
    });
});

it('names both of two empty jobs a company has given the same name', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        Role::query()->where('key', 'it')->sole()->update(['name' => 'Admin']);
        User::query()->where('first_name', 'Imran')->sole()->update(['active' => false]);

        expect((new StaffingCheck(starter('exit')))->jobsNobodyHolds())->toBe([
            'Admin' => 'Nobody who can sign in holds the role "Admin", which does "Admin clearance". Give it to somebody first. '
                .'Nobody who can sign in holds the role "Admin", which does "IT clearance". Give it to somebody first.',
        ]);
    });
});

it('stops a step held by a role that does not exist, or by somebody named who has left', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        $hiring = starter('hiring_request');
        $hiring->steps()->where('sequence', 2)->sole()->update(['assignee_rule' => ['kind' => 'role_global', 'role' => 'lob_head']]);
        $hiring->steps()->where('sequence', 3)->sole()->update(['assignee_rule' => ['kind' => 'specific_user', 'email' => 'gone@nilgiri.test']]);

        expect(array_values((new StaffingCheck($hiring->fresh()))->jobsNobodyHolds()))->toBe([
            'There is no role called "lob_head", which does "Department head approval".',
            'gone@nilgiri.test does "Director approval" and cannot sign in. Choose somebody else.',
        ]);
    });
});

it('only warns about a branch with nobody, naming who gets its steps, and says nothing where somebody above covers it', function () {
    TenantContext::run($this->company, function () {
        $company = OrgUnit::factory()->ofType('company')->create(['name' => 'Nilgiri Tea']);
        $north = OrgUnit::factory()->under($company, 'region')->create(['name' => 'North']);
        $shimla = OrgUnit::factory()->under($north, 'branch')->create(['name' => 'Shimla']);
        OrgUnit::factory()->under($company, 'branch')->create(['name' => 'Pune']);
        OrgUnit::factory()->under($company, 'branch')->create(['name' => 'Closed branch', 'active' => false]);

        $anjali = atNilgiri('Anjali', [Role::AdministratorKey, 'it', 'admin', 'finance_approver']);
        atNilgiri('Priya', ['hr_head'], over: $north);
        app(Settings::class)->set(AssigneeResolver::StandInSetting, $anjali->getKey());

        $check = new StaffingCheck(starter('exit'));

        // Priya covers Shimla from the region above it. The company itself and Pune have nobody.
        expect($check->jobsNobodyHolds())->toBe([])
            ->and($check->gaps())->toBe([
                'Nobody is "HR Head" for Nilgiri Tea and Pune. There, "HR clearance", "HR final check" and "Issue the leaver\'s letters" will go to Anjali Rao.',
            ]);

        // And the warning tells the truth: a leaver at each goes where it says.
        starter('exit')->publish($anjali);
        $whoClears = function (OrgUnit $unit, string $leaver): string {
            $exit = (new CaseEngine)->open(starter('exit'), atNilgiri($leaver, in: $unit), User::query()->where('first_name', 'Anjali')->sole(), now()->addMonth()->toDateString(), 'resignation');

            return (new AssigneeResolver)->resolve($exit, $exit->template->steps->firstWhere('name', 'HR clearance'))->sole()->first_name;
        };

        expect($whoClears($shimla, 'Rohit'))->toBe('Priya')
            ->and($whoClears(OrgUnit::query()->where('name', 'Pune')->sole(), 'Deepak'))->toBe('Anjali');
    });
});

/*
| What stops one going live: the steps and questions StartX reads
*/

it('refuses an onboarding or a hiring request without what this product reads later', function (string $key, Closure $breakIt, string $said) {
    TenantContext::run($this->company, function () use ($key, $breakIt, $said) {
        $breakIt(starter($key));

        expect(fn () => starter($key)->publish())->toThrow(ProcessRefused::class, $said)
            ->and(starter($key)->status)->toBe(ProcessTemplate::Draft);
    });
})->with([
    'a question taken out' => ['onboarding', fn (ProcessTemplate $process) => $process->steps->first()->form->fields()->where('key', 'office')->delete(),
        'has to ask "Office" on every case'],
    'a question that may be left empty' => ['hiring_request', fn (ProcessTemplate $process) => $process->steps->first()->form->fields()->where('key', 'positions')->update(['required' => false]),
        'has to ask "How many positions" on every case'],
    'a question asked only sometimes' => ['hiring_request', fn (ProcessTemplate $process) => $process->steps->first()->form->fields()->where('key', 'designation')->sole()
        ->update(['visible_if' => [[['field' => 'department', 'operator' => 'is_set']]]]),
        'has to ask "Designation" on every case'],
    'no questions on the first step' => ['hiring_request', fn (ProcessTemplate $process) => $process->steps->first()->update(['form_definition_id' => null]),
        'has to ask "Which part of the company" on every case'],
    'started by somebody else' => ['onboarding', fn (ProcessTemplate $process) => $process->steps->first()->update(['assignee_rule' => ['kind' => 'role_global', 'role' => 'hr_head']]),
        'has to be done by whoever starts the onboarding'],
    'a first step skipped on some' => ['hiring_request', fn (ProcessTemplate $process) => $process->steps->first()->update(['open_conditions' => [[['source' => 'payload', 'field' => 'positions', 'operator' => 'is_set']]]]),
        'Step 1 "Raise the request" has to open on every case'],
    'the employee created on some' => ['onboarding', fn (ProcessTemplate $process) => $process->steps->last()->update(['open_conditions' => [[['source' => 'payload', 'field' => 'last_name', 'operator' => 'is_set']]]]),
        'creates the employee, so it has to open on every onboarding'],
    'nobody created' => ['onboarding', fn (ProcessTemplate $process) => $process->steps->last()->delete(),
        'An onboarding has to end with a step that creates the employee'],
]);

it('lets a locked question be reworded, and locks nothing on an exit', function () {
    TenantContext::run($this->company, function () {
        starter('hiring_request')->steps->first()->form->fields()->where('key', 'positions')->update(['label' => 'Headcount']);
        starter('hiring_request')->publish();

        starter('exit')->steps()->where('sequence', '!=', 1)->delete();
        starter('exit')->publish();

        expect(starter('hiring_request')->status)->toBe(ProcessTemplate::Published)
            ->and(starter('exit')->status)->toBe(ProcessTemplate::Published);
    });
});

/*
| Going live
*/

it('makes the process and its questions live together, and keeps who did it and when', function () {
    $this->travelTo('2026-12-23 09:30:00');

    TenantContext::run($this->company, function () {
        $anjali = nilgiriIsStaffed();
        $seenByBoth = starter('exit');
        starter('exit')->publish($anjali);

        $live = starter('exit');

        expect($live->status)->toBe(ProcessTemplate::Published)
            ->and($live->made_live_by)->toBe($anjali->getKey())
            ->and($live->made_live_at->toDateTimeString())->toBe('2026-12-23 09:30:00')
            ->and($live->steps->pluck('form')->filter()->pluck('status')->unique()->all())->toBe([FormDefinition::Published])
            // The other two processes' questions are still theirs to change.
            ->and(starter('onboarding')->steps->first()->form->status)->toBe(FormDefinition::Draft);

        // Chandni had the same page open and presses a moment later.
        $chandni = User::query()->where('first_name', 'Chandni')->sole();

        expect(fn () => $seenByBoth->publish($chandni))->toThrow(ProcessRefused::class, 'only a draft can be made live')
            ->and(starter('exit')->made_live_by)->toBe($anjali->getKey());

        // The next version has been made live by nobody yet.
        $next = $live->draftNextVersion();

        expect([$next->made_live_at, $next->made_live_by])->toBe([null, null]);
    });
});

it('refuses a draft whose questions could not go live, and leaves all of it a draft', function () {
    TenantContext::run($this->company, function () {
        $exit = starter('exit');
        $exit->steps->firstWhere('name', 'IT clearance')->form->fields()->delete();

        expect(fn () => $exit->publish())->toThrow(ProcessRefused::class, 'Step 3 "IT clearance": The form "IT clearance" has no questions on it yet')
            ->and(FormDefinition::query()->where('status', FormDefinition::Published)->count())->toBe(0);
    });
});

it('finds nothing wrong with a version live from before the locked questions were asked for', function () {
    TenantContext::run($this->company, function () {
        $hiring = starter('hiring_request');
        $hiring->steps->first()->form->fields()->where('key', 'positions')->delete();
        $hiring->steps->first()->form->publish();
        liveSinceBeforeTheLockedList($hiring);

        // The case history reads this check to tell a step skipped on purpose from one nobody
        // could ever have been asked, and a missing question says nothing about that.
        expect((new PublishCheck(starter('hiring_request')))->problems())->toBe([]);
    });
});

it('does not call a version flawed because its questions have been replaced since', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        $unit = OrgUnit::factory()->ofType('company')->create();
        starter('hiring_request')->publish();
        $request = askedFor(User::query()->where('first_name', 'Meera')->sole(), $unit);
        (new CaseEngine)->decide($request, 2, 'approved', User::query()->where('first_name', 'Anjali')->sole());

        // The hiring request's questions are changed and made live, which retires the ones
        // this finished request was raised on.
        $form = FormDefinition::factory()->named('hiring_request', 'Hiring request')->version(2)->create();
        FormField::factory()->on($form)->asking('department', 'Which part of the company')->create();
        $form->publish();

        $director = collect((new CaseHistory)->stepByStep($request->fresh()))->last();

        expect(json_encode($director))->toContain('Not needed this time')->not->toContain('Never happened');
    });
});

/*
| Nobody approves a hiring request they raised
*/

it('never lets whoever raised a hiring request approve it, whatever else they hold', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        starter('hiring_request')->publish();
        $company = OrgUnit::factory()->ofType('company')->create();
        $shimla = OrgUnit::factory()->under($company, 'branch')->create();

        // Meera heads the whole company. Rakesh heads Shimla, is a director too, and raises it.
        $rakesh = atNilgiri('Rakesh', ['manager', 'director'], over: $shimla);
        $request = askedFor($rakesh, $shimla, ['in_the_budget' => false]);

        expect(whoItWaitsOn($request))->toBe(['Meera'])
            ->and(fn () => (new CaseEngine)->decide($request, 2, 'approved', $rakesh))->toThrow(ProcessRefused::class);

        (new CaseEngine)->decide($request, 2, 'approved', User::query()->where('first_name', 'Meera')->sole());

        // Six lakh is under the limit. Nobody budgeted for it, so the director is asked.
        expect(whoItWaitsOn($request))->toBe(['Chandni'])
            ->and(fn () => (new CaseEngine)->decide($request->fresh(), 3, 'approved', $rakesh))->toThrow(ProcessRefused::class);
    });
});

it('asks the director for a dear post and not for a budgeted, cheaper one', function (int $pay, bool $budgeted, string $state) {
    TenantContext::run($this->company, function () use ($pay, $budgeted, $state) {
        nilgiriIsStaffed();
        starter('hiring_request')->publish();
        $request = askedFor(User::query()->where('first_name', 'Meera')->sole(), OrgUnit::factory()->ofType('company')->create(), ['annual_ctc' => $pay, 'in_the_budget' => $budgeted]);
        (new CaseEngine)->decide($request, 2, 'approved', User::query()->where('first_name', 'Anjali')->sole());

        expect($request->fresh()->state)->toBe($state);
    });
})->with([
    'budgeted, under the limit' => [600000, true, ProcessCase::Closed],
    'budgeted, over the limit' => [1600000, true, ProcessCase::Open],
    'not budgeted, under the limit' => [600000, false, ProcessCase::Open],
]);

it('sends a request back to whoever raised it and not to every manager', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        starter('hiring_request')->publish();
        $company = OrgUnit::factory()->ofType('company')->create();
        $shimla = OrgUnit::factory()->under($company, 'branch')->create();
        $rakesh = atNilgiri('Rakesh', ['manager'], over: $shimla);
        $meera = User::query()->where('first_name', 'Meera')->sole();

        $request = askedFor($rakesh, $shimla);
        (new CaseEngine)->decide($request, 2, 'sent_back', $meera, reason: 'The pay is wrong.', sendBackTo: 1);

        expect(whoItWaitsOn($request))->toBe(['Rakesh'])
            ->and(fn () => (new CaseEngine)->decide($request->fresh(), 1, 'approved', $meera))->toThrow(ProcessRefused::class);

        // He leaves before he corrects it, so it goes to whoever else may raise one.
        $rakesh->update(['active' => false]);

        expect(whoItWaitsOn($request))->toBe(['Meera']);
    });
});

it('gives a request sent back to every manager once whoever raised it could no longer raise one', function (Closure $raisedBy, Closure $laterOn) {
    TenantContext::run($this->company, function () use ($raisedBy, $laterOn) {
        nilgiriIsStaffed();
        starter('hiring_request')->publish();
        $company = OrgUnit::factory()->ofType('company')->create();
        $rohit = atNilgiri('Rohit');
        $raisedBy($rohit, User::query()->where('first_name', 'Meera')->sole());
        $request = askedFor($rohit, $company);
        (new CaseEngine)->decide($request, 2, 'sent_back', User::query()->where('first_name', 'Meera')->sole(), reason: 'The pay is wrong.', sendBackTo: 1);

        expect(whoItWaitsOn($request))->toBe(['Rohit']);

        $laterOn($rohit);

        expect(whoItWaitsOn($request))->toBe(['Meera'])
            ->and(fn () => (new CaseEngine)->decide($request->fresh(), 1, 'approved', $rohit))->toThrow(ProcessRefused::class);
    });
})->with([
    'the manager he covered is back' => [
        fn (User $rohit, User $meera) => Delegation::factory()->covering($meera, $rohit)->create(['process_key' => 'hiring_request']),
        fn (User $rohit) => Delegation::query()->where('delegate_id', $rohit->getKey())->delete(),
    ],
    'he is no longer a manager' => [
        fn (User $rohit) => Role::query()->where('key', 'manager')->sole()->assignments()->create(['user_id' => $rohit->getKey(), 'includes_descendants' => true]),
        fn (User $rohit) => $rohit->roleAssignments()->delete(),
    ],
]);

it('still says whom somebody was covering when they raise a request on their behalf', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        starter('hiring_request')->publish();
        $company = OrgUnit::factory()->ofType('company')->create();
        $meera = User::query()->where('first_name', 'Meera')->sole();
        $rohit = atNilgiri('Rohit');
        Delegation::factory()->covering($meera, $rohit)->create(['process_key' => 'hiring_request']);

        $raised = askedFor($rohit, $company)->liveSteps()->where('sequence', 1)->sole();

        expect(collect($raised->candidates_at_claim)->firstWhere('id', $rohit->getKey())['covering_for']['name'] ?? null)->toBe('Meera Rao');
    });
});

/*
| The screens
*/

it('shows an administrator the three, and refuses HR and anybody trusted with only one branch', function () {
    TenantContext::run($this->company, function () {
        $anjali = nilgiriIsStaffed();
        $this->actingAs($anjali);

        Livewire::test(ListProcesses::class)->assertOk()
            ->assertCanSeeTableRecords(ProcessTemplate::query()->get())
            ->assertSee('Switched off')
            ->assertSee('None');

        User::query()->where('first_name', 'Imran')->sole()->update(['active' => false]);
        Livewire::test(ListProcesses::class)->assertSee('Admin, IT');

        // HR runs every case and changes no process.
        $this->actingAs(User::query()->where('first_name', 'Priya')->sole());
        expect(ProcessResource::canAccess())->toBeFalse();
        Livewire::test(ListProcesses::class)->assertForbidden();
        Livewire::test(ViewProcess::class, ['record' => starter('exit')->getKey()])->assertForbidden();

        // One exit serves every branch, so the action over one branch is not enough.
        $branch = OrgUnit::factory()->ofType('company')->create();
        Role::factory()->keyed('branch_admin', 'Branch admin')->withPermissions([Permission::ChangeProcesses])->create();
        $this->actingAs(atNilgiri('Farhan', ['branch_admin'], over: $branch));
        expect(ProcessResource::canAccess())->toBeFalse();
    });
});

it('lists everything missing with no button to go on, and makes it live once it is put right', function () {
    TenantContext::run($this->company, function () {
        $anjali = atNilgiri('Anjali', [Role::AdministratorKey]);
        $this->actingAs($anjali);
        $exit = starter('exit');

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])
            ->mountAction('makeLive')
            ->assertMountedActionModalSee(['cannot go live yet', 'holds the role "IT"', 'holds the role "HR Head"'])
            ->callMountedAction();

        expect($exit->fresh()->status)->toBe(ProcessTemplate::Draft);

        atNilgiri('Priya', ['hr_head', 'finance_approver', 'it', 'admin']);

        // Nobody is chosen for a step nobody holds, so the box asks and will not go on without.
        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])
            ->callAction('makeLive')
            ->assertHasActionErrors(['fallback' => 'Choose who picks up a step nobody holds.']);

        expect($exit->fresh()->status)->toBe(ProcessTemplate::Draft);

        Livewire::test(ViewProcess::class, ['record' => $exit->getKey()])
            ->callAction('makeLive', ['fallback' => $anjali->getKey()])
            ->assertHasNoActionErrors()
            ->assertNotified('Exit is live.')
            ->assertActionHidden('makeLive')
            ->assertSee('by Anjali Rao');

        expect($exit->fresh()->status)->toBe(ProcessTemplate::Published)
            ->and($exit->fresh()->made_live_by)->toBe($anjali->getKey())
            ->and(app(Settings::class)->get(AssigneeResolver::StandInSetting))->toBe($anjali->getKey());
    });
});

it('tells somebody who may not change the settings that a fallback person is missing, and takes none from them', function () {
    TenantContext::run($this->company, function () {
        nilgiriIsStaffed();
        app(Settings::class)->set(AssigneeResolver::StandInSetting, null);
        Role::factory()->keyed('process_owner', 'Process owner')->withPermissions([Permission::ChangeProcesses])->create();
        $farhan = atNilgiri('Farhan', ['process_owner']);
        $this->actingAs($farhan);

        Livewire::test(ViewProcess::class, ['record' => starter('exit')->getKey()])
            ->mountAction('makeLive')
            ->assertMountedActionModalSee('Nobody is chosen to pick up a step nobody holds')
            ->set('mountedActions.0.data.fallback', $farhan->getKey())
            ->callMountedAction();

        expect(starter('exit')->status)->toBe(ProcessTemplate::Draft)
            ->and(app(Settings::class)->get(AssigneeResolver::StandInSetting))->toBeNull();
    });
});

it('refuses the press when somebody has left since the box was opened', function () {
    TenantContext::run($this->company, function () {
        $this->actingAs(nilgiriIsStaffed());

        $box = Livewire::test(ViewProcess::class, ['record' => starter('exit')->getKey()])->mountAction('makeLive');
        User::query()->where('first_name', 'Imran')->sole()->update(['active' => false]);
        $box->callMountedAction()->assertNotified('It did not go live');

        expect(starter('exit')->status)->toBe(ProcessTemplate::Draft);
    });
});

it('hides a replaced version, and every process of another company', function () {
    $theirs = TenantContext::run($this->company, function () {
        $anjali = nilgiriIsStaffed();
        starter('exit')->publish($anjali);
        $first = starter('exit');
        $first->draftNextVersion()->publish($anjali);

        $this->actingAs($anjali);
        Livewire::test(ListProcesses::class)->assertCanNotSeeTableRecords([$first->fresh()]);

        return [$anjali, $first];
    });

    $this->get('http://nilgiri.localhost/admin/processes/'.$theirs[1]->getKey())->assertNotFound();

    $other = Tenant::factory()->create(['slug' => 'coorg']);
    $theirExit = TenantContext::run($other, function () {
        StarterProcesses::seed();

        return starter('exit');
    });

    $this->actingAs($theirs[0])->get('http://nilgiri.localhost/admin/processes/'.$theirExit->getKey())->assertNotFound();
});

it('says every step of both demo companies and all three ready-made ones in plain words', function () {
    $this->seed([MeridianSeeder::class, VertexSeeder::class]);

    $said = Tenant::query()->get()->flatMap(fn (Tenant $company): array => TenantContext::run($company, fn (): array => ProcessTemplate::query()->get()
        ->flatMap(fn (ProcessTemplate $process): array => (new ProcessInWords($process))->steps())->all()));

    $all = $said->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    // Nothing left to our own names for things, and nothing met that has no words.
    expect($all)->not->toContain('cannot describe')->not->toContain('nobody this page can name')->not->toContain('unknown')
        ->not->toContain('role_')->not->toContain('payload')->not->toContain('_threshold')->not->toContain('org_unit')
        ->and($said->pluck('step')->all())->toContain('2. Department head approval')
        // What a step sends is read before it is made live, words and all.
        ->and($said->pluck('does')->flatten()->implode(' '))->toContain(MeridianSeeder::AskItForTheLaptop['title'])
        ->toContain(MeridianSeeder::AskItForTheLaptop['details'])->toContain('has started. Last working day');
});

it('says a condition, a hold and the people of a step the way HR would', function () {
    TenantContext::run($this->company, function () {
        $director = (new ProcessInWords(starter('hiring_request')))->steps()[2];

        expect($director['who'])->toBe('"Director" for the department chosen in "Which part of the company"')
            ->and($director['opens'])->toBe('When every step before it is done, and only if "Annual pay offered" is more than ₹15,00,000 '
                .'("Salary above which a hire needs the director" in Settings), or "In this year\'s budget?" is no. Otherwise it is skipped.')
            // A request has no office, so nothing ever counts its limit.
            ->and($director['limit'])->toBe('2 working days, but not counted: a request has no office whose working days to count, so it is never late and nobody is reminded.');

        // Its own form never asks for the department: the hiring request it came from did.
        expect((new ProcessInWords(starter('onboarding')))->steps()[3]['who'])
            ->toBe('"Manager" for the department chosen in "Which part of the company" on the hiring request');

        $finance = (new ProcessInWords(starter('exit')))->steps()[3];

        expect($finance['who'])->toBe('Anybody with the role "Finance Approver"')
            ->and($finance['may'])->toBe('Approve. Put on hold.')
            // The step names no reminders of its own, and is sent the standard ones.
            ->and($finance['limit'])->toBe('2 working days, chased 50% and 75% of the way through.')
            ->and($finance['opens'])->toBe('As soon as it starts, at the same time as steps 1, 2, 3, 5 and 6.')
            ->and($finance['asks'][1])->toBe('Amount to recover from them (taken from their settlement)');
    });
});

/*
| Companies already here
*/

it('puts changing processes on an existing administrator role and on no other', function () {
    TenantContext::run($this->company, fn () => Role::query()->where('key', Role::AdministratorKey)->sole()
        ->permissions()->where('permission', Permission::ChangeProcesses)->delete());

    $anjali = TenantContext::run($this->company, fn () => atNilgiri('Anjali', [Role::AdministratorKey]));
    $priya = TenantContext::run($this->company, fn () => atNilgiri('Priya', ['hr_head']));

    (require database_path('migrations/2026_12_23_114448_grant_changing_processes_to_existing_administrators.php'))->up();

    TenantContext::run($this->company, fn () => expect(app(PermissionResolver::class)->allows($anjali, Permission::ChangeProcesses))->toBeTrue()
        ->and(app(PermissionResolver::class)->allows($priya, Permission::ChangeProcesses))->toBeFalse());
});

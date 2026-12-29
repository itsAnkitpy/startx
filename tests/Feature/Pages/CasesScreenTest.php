<?php

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Authorization\StarterRoles;
use App\Exceptions\ProcessRefused;
use App\Filament\Pages\MyQueue;
use App\Filament\Pages\RaiseARequest;
use App\Filament\Resources\Cases\Pages\ListCases;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\FormField;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Succession;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| The Cases screen as a client uses it: a list they narrow, and a case they open.
|
| The file next door owns what the history says. This one owns the screen around it — the
| number a client quotes, the two filters, the search, and the one thing that can be done
| from a case: settling who takes on the work of somebody who has left.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** Somebody from the demo company, by first name. */
function whoUsesTheCasesScreen(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** Rakesh's own exit, which is where his work is handed on from. */
function theSeededExitOf(string $first): ProcessCase
{
    return ProcessCase::query()
        ->whereRelation('subject', 'work_email', $first.'@meridian.test')
        ->whereRelation('template', 'key', 'exit')
        ->sole();
}

/*
| The number a client quotes on the phone
*/

it('numbers a client cases from one, whatever the platform has run for anybody else', function () {
    // Meridian is set up first and runs six cases, so Vertex's rows get keys well past
    // one. What a client used to be shown was that key: their first four cases could read
    // #7, #11, #12 and #26, and the gaps say roughly how busy every other client is.
    $this->seed(VertexSeeder::class);

    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    $numbersAt = fn (Tenant $client): array => TenantContext::run($client, fn (): array => ProcessCase::query()
        ->orderBy('number')->pluck('number')->all());

    $meridians = $numbersAt($this->meridian);
    $vertexs = $numbersAt($vertex);

    expect($meridians)->toBe(range(1, count($meridians)))
        ->and($vertexs)->toBe(range(1, count($vertexs)));

    // And Vertex's own first case is genuinely not its row's key, which is the whole
    // point: two clients both count from one, on one table.
    TenantContext::run($vertex, function () use ($meridians) {
        $theirFirst = ProcessCase::query()->where('number', 1)->sole();

        expect((int) $theirFirst->getKey())->toBeGreaterThan(count($meridians));
    });
});

it('renumbers the cases a client already had when the number arrives', function () {
    // The half that only runs on a database with rows already in it: Ankit's own, and every
    // client already using the product. Proved by taking the column away and putting it
    // back, which is exactly what the migration does on a live database.
    $this->seed(VertexSeeder::class);

    $migration = require database_path('migrations/2026_09_03_140000_number_each_client_cases_from_one.php');

    $migration->down();
    $migration->up();

    $numbersInOpeningOrder = fn (string $slug): array => TenantContext::run(
        Tenant::query()->where('slug', $slug)->sole(),
        fn (): array => ProcessCase::query()->orderBy('id')->pluck('number')->all(),
    );

    $meridians = $numbersInOpeningOrder(MeridianSeeder::Slug);
    $vertexs = $numbersInOpeningOrder(VertexSeeder::Slug);

    // Each client counted from one in the order their own cases opened, rather than one
    // run of numbering shared across the platform.
    expect($meridians)->toBe(range(1, count($meridians)))
        ->and($vertexs)->toBe(range(1, count($vertexs)))
        ->and(count($meridians))->toBeGreaterThan(0)
        ->and(count($vertexs))->toBeGreaterThan(0);
});

it('numbers a case from its own client, even where the client narrowing is switched off', function () {
    $this->seed(VertexSeeder::class);

    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    [$theirProcess, $theirHighest] = TenantContext::run($vertex, fn (): array => [
        ProcessTemplate::query()->where('status', ProcessTemplate::Published)->firstOrFail(),
        (int) ProcessCase::query()->max('number'),
    ]);

    // Meridian in scope, and the audited path that reaches every client at once switched
    // on — which is exactly how both of this step's migrations run. A case belonging to
    // Vertex opened there must still count from Vertex's own highest, not from the highest
    // on the platform, or the number hands one client a measure of everybody else's work.
    $opened = TenantContext::run($this->meridian, fn (): ProcessCase => TenantContext::cross(
        function () use ($vertex, $theirProcess): ProcessCase {
            $case = new ProcessCase([
                'template_id' => $theirProcess->getKey(),
                'opened_at' => CarbonImmutable::now(),
            ]);

            $case->tenant_id = $vertex->getKey();
            $case->save();

            return $case;
        },
        'opening a case belonging to a client who is not the one in scope',
    ));

    expect((int) $opened->number)->toBe($theirHighest + 1);
});

it('carries on counting from the client own highest number when a new case opens', function () {
    TenantContext::run($this->meridian, function () {
        $anjali = whoUsesTheCasesScreen('anjali');
        $highest = (int) ProcessCase::query()->max('number');

        Livewire::actingAs($anjali)->test(RaiseARequest::class)
            ->assertOk();

        $opened = (new CaseEngine)->open(
            ProcessTemplate::query()->where('key', 'hiring_request')
                ->where('status', ProcessTemplate::Published)->sole(),
            by: $anjali,
        );

        expect((int) $opened->number)->toBe($highest + 1);
    });
});

it('puts the number in front of the case on the list and at the top of its own page', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $exit = theSeededExitOf('rakesh');

        $list = Livewire::actingAs($chandni)->test(ListCases::class)
            ->assertOk()
            ->assertSee('#'.$exit->number);

        // The row goes to the case's own page rather than opening a pop-up over the list:
        // the whole story of a case does not belong in a modal.
        expect($list->instance()->getTable()->getRecordUrl($exit))
            ->toEndWith('/admin/cases/'.$exit->getKey());

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $exit->getKey()])
            ->assertOk()
            ->assertSee('#'.$exit->number.' · Rakesh Menon');
    });
});

it('opens both addresses in the panel itself, not only as a component', function () {
    [$chandni, $exit] = TenantContext::run($this->meridian, fn (): array => [
        whoUsesTheCasesScreen('chandni'),
        theSeededExitOf('rakesh'),
    ]);

    // Through the front door, with the client resolved off the address and the panel's own
    // middleware in the way, because a component that renders in a test is not yet a page
    // somebody can open.
    $this->actingAs($chandni)
        ->get('http://meridian.localhost/admin/cases')
        ->assertOk()
        ->assertSee('Cases');

    $this->actingAs($chandni)
        ->get('http://meridian.localhost/admin/cases/'.$exit->getKey())
        ->assertOk()
        ->assertSee('Step by step');
});

it('shuts a case at its own address to somebody the list kept it from', function () {
    [$anjali, $somebodyElsesExit] = TenantContext::run($this->meridian, fn (): array => [
        whoUsesTheCasesScreen('anjali'),
        theSeededExitOf('deepak'),
    ]);

    // Anjali holds no role at all and raises every hiring request, so her own requests are
    // the whole of what she is shown. Typing somebody else's case straight into the address
    // bar is how a list gets walked round, and this is what shuts it: the address is
    // resolved through the same narrowing the list uses, so a case kept off her list cannot
    // be found by its number either. The record's own check refuses it a second time, and
    // that half cannot be proved from here — take it out and this still passes — because
    // the narrowing has already turned the address away before it is asked.
    $this->actingAs($anjali)
        ->get('http://meridian.localhost/admin/cases/'.$somebodyElsesExit->getKey())
        ->assertNotFound();
});

it('takes somebody we wrote to about a case they may not open to their queue', function () {
    $linkSentTo = fn (User $person, ProcessCase $case): string => Str::match(
        '~http\S+/admin/cases/\d+~',
        $case->messagesSent()->where('recipient_user_id', $person->getKey())->firstOrFail()->body,
    );

    // Rohit is IT at Meridian: his steps reach him and nothing lets him open a case's page.
    [$rohit, $chandni, $exit, $yourTurn] = TenantContext::run($this->meridian, function () use ($linkSentTo): array {
        [$rohit, $chandni] = [whoUsesTheCasesScreen('rohit'), whoUsesTheCasesScreen('chandni')];
        $rohit->roleAssignments()->create(['role_id' => Role::query()->where('key', 'it_head')->sole()->getKey(), 'org_unit_id' => null]);

        $process = ProcessTemplate::factory()->named('laptop_return', 'Laptop return')->about('employee')->create();
        ProcessStep::factory()->of($process)->at(1, 1)->named('Collect the laptop')->heldByTheRoleAnywhere('it_head')->offering('approved')->create();
        $process->publish();

        $exit = (new CaseEngine)->open($process, whoUsesTheCasesScreen('deepak'), $chandni);

        return [$rohit, $chandni, $exit, $linkSentTo($rohit, $exit)];
    });

    $this->actingAs($rohit)->get($yourTurn)->assertRedirect($this->meridian->addressFor('/admin/my-queue'));
    $this->followingRedirects()->get($yourTurn)->assertOk()
        ->assertSee('Collect the laptop')
        ->assertSee('You cannot open that case');

    // The news that it is off carries the same link, with nothing left waiting on him.
    $itIsOff = TenantContext::run($this->meridian, function () use ($exit, $chandni, $rohit, $linkSentTo): string {
        (new CaseEngine)->cancel($exit->fresh(), $chandni, 'Raised by mistake');

        return $linkSentTo($rohit, $exit);
    });

    $this->actingAs($rohit)->get($itIsOff)->assertRedirect($this->meridian->addressFor('/admin/my-queue'));
});

it('points whoever a step is waiting on from the case to their queue, and nobody else', function () {
    TenantContext::run($this->meridian, function () {
        [$rakesh, $priya] = [whoUsesTheCasesScreen('rakesh'), whoUsesTheCasesScreen('priya')];
        $exit = theSeededExitOf('deepak');
        $theCaseAs = fn (User $person) => Livewire::actingAs($person)->test(ViewCase::class, ['record' => $exit->getKey()]);

        // Both are HR head over Shimla, so either may answer it.
        $theCaseAs($priya)->assertActionVisible('answerInMyQueue');
        $theCaseAs($rakesh)->assertActionVisible('answerInMyQueue')
            ->assertActionHasUrl('answerInMyQueue', MyQueue::getUrl());

        (new CaseEngine)->claim($exit, 2, $rakesh);

        $theCaseAs($rakesh)->assertActionVisible('answerInMyQueue');
        $theCaseAs($priya)->assertActionHidden('answerInMyQueue');
    });
});

it('says a step waiting on somebody with no login was sent to them, not picked up by them', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');

        // Rakesh confirms his own handover at his personal address, through a link, because
        // a leaver's sign-in is switched off. Nobody has picked that step up — there is no
        // account holding it at all — and saying somebody had put the case on their desk.
        $step = collect((new CaseHistory)->stepByStep(theSeededExitOf('rakesh')))
            ->firstWhere('sequence', 4);

        expect($step['said'])->toStartWith('Sent to Rakesh Menon to answer through a link. Not answered yet. Due by ');

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => theSeededExitOf('rakesh')->getKey()])
            ->assertOk()
            ->assertSee('Sent to Rakesh Menon to answer through a link.')
            ->assertDontSee('Picked up by Rakesh Menon');
    });
});

/*
| Narrowing the list
*/

it('narrows the list to one process, and to one state', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');

        $exits = ProcessCase::query()->whereRelation('template', 'key', 'exit')->get();
        $requests = ProcessCase::query()->whereRelation('template', 'key', 'hiring_request')->get();

        // Four exits and two hiring requests in one scroll until now, with nothing to
        // separate them.
        Livewire::actingAs($chandni)->test(ListCases::class)
            ->filterTable('process', 'exit')
            ->assertCanSeeTableRecords($exits)
            ->assertCanNotSeeTableRecords($requests);

        // Nothing at Meridian has finished, so asking for the finished ones asks for
        // nothing — which is a real answer and used to be impossible to ask for.
        Livewire::actingAs($chandni)->test(ListCases::class)
            ->filterTable('state', 'running')
            ->assertCanSeeTableRecords($exits)
            ->filterTable('state', 'finished')
            ->assertCanNotSeeTableRecords($exits)
            // None is cancelled, and "No cases yet" would be untrue with the others there.
            ->filterTable('state', 'cancelled')
            ->assertSee('No case matches the filter')
            ->assertDontSee('No cases yet')
            ->resetTableFilters()
            ->searchTable('nobody by this name')
            ->assertSee('No case matches the filter');
    });
});

it('says a company that has run nothing yet has no cases', function () {
    $nilgiri = Tenant::factory()->create(['name' => 'Nilgiri Tea', 'slug' => 'nilgiri']);

    TenantContext::run($nilgiri, function () {
        StarterRoles::seed();

        Livewire::actingAs(atNilgiri('Anjali', [Role::AdministratorKey]))->test(ListCases::class)
            ->assertSee('No cases yet')
            ->assertDontSee('No case matches the filter');
    });
});

it('finds a case by the number a client was given', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $wanted = theSeededExitOf('rakesh');

        $others = ProcessCase::query()->whereKeyNot($wanted->getKey())
            ->where('number', '!=', $wanted->number)->get();

        Livewire::actingAs($chandni)->test(ListCases::class)
            ->searchTable((string) $wanted->number)
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords($others);

        // And typed back exactly as the screen gives it to them. The hash is painted on
        // rather than stored, so a client quoting "#4" down the phone and typing it in
        // found nothing at all.
        Livewire::actingAs($chandni)->test(ListCases::class)
            ->searchTable('#'.$wanted->number)
            ->assertCanSeeTableRecords([$wanted])
            ->assertCanNotSeeTableRecords($others);
    });
});

it('finds a case by the name of the person it is about', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');

        Livewire::actingAs($chandni)->test(ListCases::class)
            ->searchTable('Rohit')
            ->assertCanSeeTableRecords([theSeededExitOf('rohit')])
            ->assertCanNotSeeTableRecords([theSeededExitOf('anjali')]);
    });
});

/*
| An approval somebody gave while covering for a colleague
|
| The engine has recorded whose approval it was since cover existed, and no screen read it
| back — so an approval Priya gave on Rakesh's behalf read on the case a year later as an
| approval Priya gave. The queue card says it before she answers; this is the other half.
*/

it('says on the case that an approval was given by somebody covering for a colleague', function () {
    TenantContext::run($this->meridian, function () {
        $priya = whoUsesTheCasesScreen('priya');

        // The demo seeds Priya covering Rakesh's hiring approvals for a fortnight round
        // today, so both requests waiting on him reach her marked as his.
        $request = ProcessCase::query()
            ->whereRelation('template', 'key', 'hiring_request')
            ->whereNull('closed_at')
            ->firstOrFail();

        Livewire::actingAs($priya)->test(MyQueue::class)
            ->call('decide', $request->getKey(), 2, 'approved')
            ->assertHasNoErrors();

        $approval = collect((new CaseHistory)->stepByStep($request->fresh()))->firstWhere('sequence', 2);

        expect($approval['said'])->toContain('Approved by Priya Nair')
            ->toContain('behalf while covering for them');

        Livewire::actingAs($priya)->test(ViewCase::class, ['record' => $request->getKey()])
            ->assertOk()
            ->assertSee('behalf while covering for them');
    });
});

/*
| Settling who takes on a leaver's work
*/

it('shows what the successor inherits before anybody confirms anything', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakeshsExit = theSeededExitOf('rakesh');

        // Four approvals wait on him and he has started none of them, so none moves as a step:
        // they follow his two roles over the Shimla branch, and the dialog says so in words
        // rather than counting them. Two people report to him.
        expect(Succession::whatWouldMove(whoUsesTheCasesScreen('rakesh')))
            ->toMatchArray(['steps_picked_up' => 0, 'direct_reports' => 2]);

        $page = Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshsExit->getKey()])
            ->assertOk()
            ->assertActionVisible('handOverTheirWork')
            ->mountAction('handOverTheirWork')
            ->assertActionMounted('handOverTheirWork');

        // The words above the confirm button, read off the control once it is open rather
        // than out of the rendered HTML: a modal's own content is drawn in the browser and
        // is not in the page's first response, and this sentence is the whole safeguard.
        // Read this way rather than by asking the page, because a method a page offers in
        // public is one the browser may call by name — which would hand the roles somebody
        // holds to anybody able to open their exit.
        expect($page->instance()->getMountedAction()->getModalDescription())
            ->toContain('0 steps Rakesh Menon picked up or put on hold')
            ->toContain('2 people reporting to them')
            ->toContain('Approvals nobody has started yet go with the roles and the team, and any that name Rakesh Menon personally go to their manager once they can no longer sign in.')
            ->toContain('HR head')
            ->toContain('no undo');
    });
});

it('counts the steps the handover moves the same before and after the leaver is switched off', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = whoUsesTheCasesScreen('rakesh');
        $request = ProcessCase::query()
            ->whereRelation('template', 'key', 'hiring_request')
            ->whereNull('closed_at')
            ->firstOrFail();

        // He picks up one of his two hiring approvals. That one moves; the rest follow his roles.
        (new CaseEngine)->claim($request, 2, $rakesh);

        expect(Succession::whatWouldMove($rakesh)['steps_picked_up'])->toBe(1);

        // The day after his last working day, the usual day to hand over, his sign-in is off.
        // Counted from his queue, the dialog read 0 then (the review of 22 November 2026).
        $rakesh->forceFill(['active' => false])->save();

        expect(Succession::whatWouldMove($rakesh->fresh())['steps_picked_up'])->toBe(1);
    });
});

it('gives a step the leaver sent back to whoever takes on their role, once it comes round again, without what he typed on it', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = whoUsesTheCasesScreen('rakesh');
        $chandni = whoUsesTheCasesScreen('chandni');
        $priya = whoUsesTheCasesScreen('priya');

        $review = ProcessTemplate::factory()->named('branch_review', 'Branch review')->about('employee')->create();
        ProcessStep::factory()->of($review)->at(1, 1)->named('Draft')
            ->heldBy('chandni@meridian.test')->offering('approved')->create();
        ProcessStep::factory()->of($review)->at(2, 2)->named('Branch sign-off')
            ->heldByTheRole('lob_head')->collecting('recovery', FormField::Number)->offering('approved', 'sent_back')->create();
        $review->publish();

        // Rakesh sends it back for a correction, and the correction comes forward again.
        $engine = new CaseEngine;
        $case = $engine->open($review, whoUsesTheCasesScreen('anjali'), $chandni);
        $engine->decide($case, 1, 'approved', $chandni);
        $engine->decide($case->fresh(), 2, 'sent_back', $rakesh, ['recovery' => 40000], 'The figure is wrong', 1);
        $engine->decide($case->fresh(), 1, 'approved', $chandni);

        // His own figure is in the box for him, as anybody's is on a step that comes back to them.
        expect(Livewire::actingAs($rakesh)->test(MyQueue::class)->get('answers')[$case->getKey()][2]['recovery'] ?? null)
            ->toEqual(40000);

        Succession::handOver(theSeededExitOf('rakesh'), $priya, $chandni);

        // Priya now holds his role. The step kept his name from the send-back, and was read as
        // his alone: it sat in nobody's queue once his role moved (the review of 22 November 2026).
        expect((new AvailableSteps)->waitingOn($priya)->contains(
            fn ($waiting): bool => (int) $waiting->case->getKey() === (int) $case->getKey()
        ))->toBeTrue();

        // And her card opens empty. Filled with his figure, one press of approve filed it as hers
        // (the code review of 22 November 2026).
        expect(Livewire::actingAs($priya)->test(MyQueue::class)->get('answers')[$case->getKey()] ?? [])
            ->not->toHaveKey(2);

        $engine->decide($case->fresh(), 2, 'approved', $priya, ['recovery' => 35000]);

        expect($case->fresh()->closed_at)->not->toBeNull();
    });
});

it('hands the work on, and says so on the exit and on every case whose step moved', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakesh = whoUsesTheCasesScreen('rakesh');
        $priya = whoUsesTheCasesScreen('priya');
        $rakeshsExit = theSeededExitOf('rakesh');

        // A step of his that somebody has actually opened, so there is a row to move and a
        // case for the move to be written into. Rakesh picks up one of the two requests
        // waiting on him and does not answer it.
        $request = ProcessCase::query()
            ->whereRelation('template', 'key', 'hiring_request')
            ->whereNull('closed_at')
            ->firstOrFail();

        (new CaseEngine)->claim($request, 2, $rakesh);

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshsExit->getKey()])
            ->callAction('handOverTheirWork', [
                'successor' => $priya->getKey(),
                'effective_at' => CarbonImmutable::now()->toDateString(),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        // The exit itself says what moved, because it is where somebody reading Rakesh's
        // departure next year would look first.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshsExit->getKey()])
            ->assertOk()
            ->assertSee('Priya Nair')
            // Above the step-by-step list rather than under it: a case can have forty steps
            // and nobody scrolls past them to find out that the work changed hands.
            ->assertSeeInOrder(['The handover settled here', 'Step by step'])
            // And the control is gone, because a second attempt can only be refused.
            ->assertActionHidden('handOverTheirWork');

        // And the request whose approval changed hands says so on its own history, rather
        // than quietly starting to read Priya's name.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $request->getKey()])
            ->assertOk()
            ->assertSee('Moved from Rakesh Menon to Priya Nair');

        expect(implode(' ', collect((new CaseHistory)->stepByStep($request->fresh()))
            ->firstWhere('sequence', 2)['earlier']))
            ->toContain('Moved from Rakesh Menon to Priya Nair')
            ->toContain('left the company');
    });
});

it('says in a sentence why a handover was refused, rather than showing an error page', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakeshsExit = theSeededExitOf('rakesh');

        // Nobody confirms that the work passes to themselves. The plan has the leaver's
        // manager nominating and somebody else confirming, and one person taking a branch's
        // roles, approvals and reporting lines on their own say-so is the signature this
        // product exists to make impossible.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshsExit->getKey()])
            ->callAction('handOverTheirWork', [
                'successor' => $chandni->getKey(),
                'effective_at' => CarbonImmutable::now()->toDateString(),
            ])
            ->assertActionHalted('handOverTheirWork')
            ->assertNotified('This work cannot be handed over');

        expect(Succession::query()->count())->toBe(0);
    });
});

it('sends whoever is correcting a wrong successor to the person who holds the work now', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakeshsExit = theSeededExitOf('rakesh');

        Succession::handOver(
            $rakeshsExit,
            whoUsesTheCasesScreen('priya'),
            $chandni,
            CarbonImmutable::now()->toDateString(),
        );

        // The control is not offered a second time, and the record refuses it anyway with
        // a sentence naming who to hand it on from instead.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshsExit->getKey()])
            ->assertOk()
            ->assertActionHidden('handOverTheirWork');

        expect(fn () => Succession::handOver($rakeshsExit, whoUsesTheCasesScreen('deepak'), $chandni))
            ->toThrow(ProcessRefused::class, 'hand it on from Priya Nair');
    });
});

it('keeps the handover off a case about nobody, and off somebody who covers one branch', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakesh = whoUsesTheCasesScreen('rakesh');

        // A hiring request is about a vacancy, so there is nobody whose work could move.
        $request = ProcessCase::query()->whereRelation('template', 'key', 'hiring_request')->firstOrFail();

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $request->getKey()])
            ->assertOk()
            ->assertActionHidden('handOverTheirWork');

        // And a client who ticks settling a handover onto their own HR head role, which
        // Rakesh holds over the Shimla branch alone. A handover moves grants that can cover
        // the whole company, so holding the action in a corner of the company is not enough
        // — this is the same conclusion the roles screen reached about changing what a role
        // can do.
        Role::query()->where('key', 'hr_head')->sole()
            ->permissions()->create(['permission' => Permission::SettleHandover]);

        app(PermissionResolver::class)->forget();

        expect(app(PermissionResolver::class)
            ->allows($rakesh, Permission::SettleHandover))->toBeTrue();

        Livewire::actingAs($rakesh)->test(ViewCase::class, ['record' => theSeededExitOf('anjali')->getKey()])
            ->assertOk()
            ->assertActionHidden('handOverTheirWork');
    });
});

/*
| What we sent about this case
*/

it('lists on a case every message sent about it, and what became of each one', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');
        $rakeshs = theSeededExitOf('rakesh');

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rakeshs->getKey()])
            ->assertOk()
            ->assertSee('What we sent about this case')
            // What the step's own list asks for: who it went to, why, and whether it went.
            ->assertSee('A link to answer one step')
            ->assertSee('A step is waiting on somebody who cannot sign in')
            ->assertSee('Sent')
            // And the one claim this screen is careful about. Our mail server taking a
            // message is not proof anybody read it, and every provider that documents its
            // own events keeps the two apart.
            ->assertSee('it is not proof that anybody read it', escape: false)
            ->assertDontSee('Delivered');
    });
});

it('names the leaver on the link they were sent, rather than calling them somebody with no account', function () {
    TenantContext::run($this->meridian, function () {
        // Rakesh answers his own handover through a link and signs in every day for
        // everything else, so the link reads like every other message to him.
        Livewire::actingAs(whoUsesTheCasesScreen('chandni'))
            ->test(ViewCase::class, ['record' => theSeededExitOf('rakesh')->getKey()])
            ->assertOk()
            ->assertSee('Rakesh Menon · rakesh@personal.example')
            ->assertDontSee('(no account here)');
    });
});

it('says plainly on a case that nothing has been sent about it', function () {
    TenantContext::run($this->meridian, function () {
        $anjalis = theSeededExitOf('anjali');

        NotificationDelivery::query()->where('case_id', $anjalis->getKey())->delete();

        // A heading over blank space reads as a screen that failed to load. Reachable on
        // any case the demo seeded before this list existed.
        Livewire::actingAs(whoUsesTheCasesScreen('chandni'))
            ->test(ViewCase::class, ['record' => $anjalis->getKey()])
            ->assertOk()
            ->assertSee('Nothing has been sent about this case.');
    });
});

it('shows on an exit how the employment ended beside both deadlines, on the right day for a company behind UTC', function () {
    // New York is behind UTC, so a plain date shown on the reader's clock reads as the day
    // before — a legal deadline a day early.
    $this->meridian->update(['timezone' => 'America/New_York']);

    TenantContext::run($this->meridian, function () {
        $chandni = whoUsesTheCasesScreen('chandni');

        // Rohit's fixed-term contract is ending, so his is owed a gratuity deadline.
        $rohits = theSeededExitOf('rohit');

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $rohits->getKey()])
            ->assertOk()
            ->assertSee('Last working day')
            ->assertSee($rohits->statutory_from->format('j F Y'))
            // One way of writing a date on the page, the one its sentences already use.
            ->assertDontSee($rohits->statutory_from->format('M j, Y'))
            ->assertSee('End of a fixed-term contract')
            ->assertSee('Settlement due by')
            ->assertSee($rohits->statutory_due_at->format('j F Y'))
            ->assertSee('Gratuity due by')
            ->assertSee($rohits->gratuity_due_at->format('j F Y'))
            ->assertDontSee($rohits->statutory_due_at->subDay()->format('j F Y'));

        // Anjali is resigning short of five years, and that reads as owing none.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => theSeededExitOf('anjali')->getKey()])
            ->assertSee('Resignation')
            ->assertSee('Not owed');
    });
});

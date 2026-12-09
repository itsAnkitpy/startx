<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\EquipmentItems\Pages\ManageEquipmentItems;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\EquipmentRelationManager;
use App\Models\EmployeeAsset;
use App\Models\EquipmentItem;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\Equipment;
use App\Process\Letter;
use App\Process\Onboarding;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Equipment (module 10 step 6).
|
| Chandni holds IT head and Admin head at Meridian, so she keeps both teams' equipment. She
| ticks a laptop on Asha's IT get-ready step, which sets it aside; when Priya creates Asha's
| account the laptop is Asha's from her joining day, and Asha marks the Equipment receipt
| received. A laptop Rakesh already has is assigned from his Equipment tab, and marked
| returned with a note.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

function keptBy(string $role, string $type, string $tag): EquipmentItem
{
    return EquipmentItem::create([
        'role_id' => Role::query()->where('key', $role)->value('id'),
        'asset_type' => $type,
        'tag' => $tag,
    ]);
}

function itsGetReadyStep(int $sequence): ProcessStep
{
    return ashasOnboarding()->template->steps->firstWhere('sequence', $sequence);
}

function meridiansToday(): string
{
    return CarbonImmutable::now(Tenant::query()->where('slug', MeridianSeeder::Slug)->value('timezone'))->toDateString();
}

function equipmentTab(User $as, User $whose)
{
    return Livewire::actingAs($as)->test(EquipmentRelationManager::class, [
        'ownerRecord' => $whose,
        'pageClass' => EditUser::class,
    ]);
}

it('sets aside what IT ticks, and makes it hers on her joining day with a receipt she marks received', function () {
    [$token, $receipt] = TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-014');
        $card = EquipmentItem::query()->where('tag', 'ID-101')->sole();
        $phone = EquipmentItem::query()->where('tag', 'PH-201')->sole();
        $joining = now()->addDays(10)->format('Y-m-d');

        ashaIsAppointed($joining);
        $case = ashasOnboarding();

        // IT's step offers IT's free items and nothing of Admin's.
        expect((new Equipment)->tickable(itsGetReadyStep(9), $case))->toBe([
            $laptop->getKey() => 'Laptop LAP-014',
            $phone->getKey() => 'Phone PH-201',
        ]);

        $engine = new CaseEngine;
        $engine->decide($case, 9, 'approved', whoMayHire('chandni'), ['equipment' => [(string) $laptop->getKey()]]);
        $engine->decide(ashasOnboarding(), 10, 'approved', whoMayHire('chandni'), ['equipment' => [(string) $card->getKey()]]);

        // Set aside for her: still offered on her own step, offered to nobody else.
        expect($laptop->fresh()->set_aside_for)->toBe($case->getKey())
            ->and((new Equipment)->tickable(itsGetReadyStep(9), $case))->toHaveKey($laptop->getKey())
            ->and((new Equipment)->tickable(itsGetReadyStep(9), null))->toBe([$phone->getKey() => 'Phone PH-201']);

        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        priyaCreatesAsha();

        $asha = User::query()->where('work_email', 'asha@meridian.test')->sole();
        $theirs = $asha->assets()->orderBy('identifier')->get();

        expect($theirs->map(fn (EmployeeAsset $one): array => [$one->asset_type, $one->identifier, $one->issued_at->toDateString(), $one->item_id])->all())
            ->toBe([
                ['ID card', 'ID-101', $joining, $card->getKey()],
                ['Laptop', 'LAP-014', $joining, $laptop->getKey()],
            ])
            ->and($theirs->every(fn (EmployeeAsset $one): bool => $one->returned_at === null))->toBeTrue();

        $receipt = IssuedDocument::query()->where('kind', IssuedDocument::EquipmentReceipt)->sole();
        $page = (new Letter)->receiptPage(ashasOnboarding()->fresh(), $theirs);

        expect(Storage::disk(config('startx.documents_disk'))->exists($receipt->path))->toBeTrue()
            ->and($receipt->openedBy())->toBe('view')
            ->and($page)->toContain('Equipment receipt')->toContain('LAP-014')->toContain('ID-101')->toContain('Asha Verma');

        $sent = collect(mailsTo('asha@personal.example'))->first(fn (string $mail): bool => str_contains($mail, 'has issued your equipment receipt.'));

        return [preg_match('~/documents/([A-Za-z0-9]{48})~', $sent, $found) ? $found[1] : null, $receipt];
    });

    $this->get(onMeridiansSite('documents/'.$token))
        ->assertSuccessful()
        ->assertSee('Equipment receipt');

    $this->post(onMeridiansSite('documents/'.$token.'/'.$receipt->getKey()), ['answer' => 'received'])->assertSuccessful();

    TenantContext::run($this->meridian, function () {
        expect(IssuedDocument::query()->where('kind', IssuedDocument::EquipmentReceipt)->sole()->answer)->toBe('received');
    });
});

it('draws the ticks on her IT card in the queue, and sets aside what is ticked there', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-014');
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $id = ashasOnboarding()->getKey();

        Livewire::actingAs(whoMayHire('chandni'))->test(MyQueue::class)
            ->assertSee('Equipment for them')
            ->assertSee('Laptop LAP-014')
            ->assertSee('Phone PH-201')
            // A list from the start, or the browser ticks every box at once and sends a yes.
            ->assertSet("answers.{$id}.9.equipment", [])
            ->set("answers.{$id}.9.equipment", [(string) $laptop->getKey()])
            ->call('decide', $id, 9, 'approved')
            ->assertHasNoErrors()
            // Admin's card still shows Admin's own, and never the laptop now set aside.
            ->assertSee('ID card ID-101')
            ->assertDontSee('Laptop LAP-014');

        expect($laptop->fresh()->set_aside_for)->toBe($id);
    });
});

it('issues no receipt when nothing was set aside', function () {
    TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');

        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        priyaCreatesAsha();

        expect(EmployeeAsset::query()->count())->toBe(0)
            ->and(IssuedDocument::query()->where('kind', IssuedDocument::EquipmentReceipt)->exists())->toBeFalse();
    });
});

it('refuses a tick on something not free or not the team\'s, and records nothing', function (Closure $item) {
    TenantContext::run($this->meridian, function () use ($item) {
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $id = $item();

        expect(fn () => (new CaseEngine)->decide(ashasOnboarding(), 9, 'approved', whoMayHire('chandni'), ['equipment' => [(string) $id]]))
            ->toThrow(ProcessRefused::class, 'Something ticked on [IT gets ready] is no longer free');

        expect(whatAshaWaitsOn())->toContain('IT gets ready')
            ->and(EquipmentItem::query()->where('set_aside_for', ashasOnboarding()->getKey())->exists())->toBeFalse();
    });
})->with([
    'with somebody' => [fn () => tap(keptBy('it_head', 'Laptop', 'LAP-1'), fn (EquipmentItem $laptop) => (new Equipment)
        ->assign(whoMayHire('rakesh'), $laptop->getKey(), meridiansToday(), whoMayHire('chandni')))->getKey()],
    'set aside for another case still open' => [fn () => tap(keptBy('it_head', 'Laptop', 'LAP-1'), fn (EquipmentItem $laptop) => $laptop
        ->forceFill(['set_aside_for' => ProcessCase::query()->whereNull('closed_at')->whereNull('cancelled_at')
            ->whereKeyNot(ashasOnboarding()->getKey())->value('id')])->save())->getKey()],
    'kept by Admin' => [fn () => EquipmentItem::query()->where('tag', 'ID-101')->value('id')],
    'not in this company' => [fn () => TenantContext::run(Tenant::factory()->create(), fn () => EquipmentItem::create([
        'role_id' => Role::factory()->keyed('it_head', 'IT head')->create()->getKey(),
        'asset_type' => 'Laptop',
        'tag' => 'LAP-1',
    ])->getKey())],
]);

it('frees what a cancelled onboarding set aside without writing to the item, and keeps what an untick lets go', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-014');
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $case = ashasOnboarding();

        // Ticked on a step answered again, the second answer frees what the first set aside.
        (new Equipment)->setAside($case, itsGetReadyStep(9), ['equipment' => [(string) $laptop->getKey()]]);
        (new Equipment)->setAside($case, itsGetReadyStep(9), []);

        expect($laptop->fresh()->set_aside_for)->toBeNull();

        (new CaseEngine)->decide($case, 9, 'approved', whoMayHire('chandni'), ['equipment' => [(string) $laptop->getKey()]]);
        (new CaseEngine)->cancel(ashasOnboarding(), whoMayHire('chandni'), 'The candidate took another offer.');

        expect($laptop->fresh()->set_aside_for)->toBe($case->getKey())
            ->and((new Equipment)->tickable(itsGetReadyStep(9), null))->toHaveKey($laptop->getKey());
    });
});

it('assigns from their tab only what the assigner\'s role keeps, free, on a day already come', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $spare = keptBy('it_head', 'Laptop', 'LAP-021');
        $rakesh = whoMayHire('rakesh');
        $chandni = whoMayHire('chandni');
        $lastMonth = CarbonImmutable::parse(meridiansToday())->subMonth()->toDateString();

        equipmentTab($chandni, $rakesh)
            ->callAction(TestAction::make('assignEquipment')->table(), ['item' => $laptop->getKey(), 'assigned_on' => $lastMonth])
            ->assertHasNoFormErrors()
            ->assertNotified('Assigned.');

        $assigned = $rakesh->assets()->sole();

        expect([$assigned->asset_type, $assigned->identifier, $assigned->item_id, $assigned->issued_at->toDateString(), $assigned->issued_by])
            ->toBe(['Laptop', 'LAP-020', $laptop->getKey(), $lastMonth, $chandni->getKey()]);

        expect(fn () => (new Equipment)->assign(whoMayHire('priya'), $laptop->getKey(), meridiansToday(), $chandni))
            ->toThrow(ProcessRefused::class, 'LAP-020 is not free')
            ->and(fn () => (new Equipment)->assign($rakesh, $spare->getKey(), CarbonImmutable::parse(meridiansToday())->addDay()->toDateString(), $chandni))
            ->toThrow(ProcessRefused::class, 'assigned on a day already come')
            ->and(fn () => (new Equipment)->assign($rakesh, $spare->getKey(), meridiansToday(), $rakesh))
            ->toThrow(ProcessRefused::class, 'looked after by a role you do not hold');

        // Rakesh keeps none of IT's equipment: no button, and the pop-up written straight into
        // the page assigns nothing.
        equipmentTab($rakesh, $rakesh)->assertActionHidden(TestAction::make('assignEquipment')->table());

        equipmentTab($rakesh, $rakesh)
            ->set('mountedActions', [[
                'name' => 'assignEquipment',
                'arguments' => [],
                'context' => ['table' => true],
                'data' => ['item' => $spare->getKey(), 'assigned_on' => meridiansToday()],
            ]])
            ->call('callMountedAction');

        expect($rakesh->assets()->count())->toBe(1);
    });
});

it('marks returned once, today, with the note, and the item is free again', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $rakesh = whoMayHire('rakesh');
        $chandni = whoMayHire('chandni');
        $assigned = (new Equipment)->assign($rakesh, $laptop->getKey(), CarbonImmutable::parse(meridiansToday())->subMonth()->toDateString(), $chandni);

        equipmentTab(whoMayHire('priya'), $rakesh)->assertActionHidden(TestAction::make('markReturned')->table($assigned));

        expect(fn () => (new Equipment)->markReturned($assigned, null, whoMayHire('priya')))->toThrow(ProcessRefused::class, 'a role you do not hold');

        equipmentTab($chandni, $rakesh)
            ->callAction(TestAction::make('markReturned')->table($assigned), ['note' => 'Screen cracked.'])
            ->assertNotified('Marked returned.');

        $returned = $assigned->fresh();

        expect([$returned->returned_at->toDateString(), $returned->returned_to, $returned->return_condition_note])
            ->toBe([meridiansToday(), $chandni->getKey(), 'Screen cracked.'])
            ->and(EquipmentItem::query()->whereKey($laptop->getKey())->free()->exists())->toBeTrue()
            ->and(fn () => (new Equipment)->markReturned($assigned, null, $chandni))->toThrow(ProcessRefused::class, 'Laptop LAP-020 is already marked returned');
    });
});

it('is what an exit reads as held, until it is marked returned', function () {
    TenantContext::run($this->meridian, function () {
        $exit = ProcessTemplate::factory()->named('leaving_with_a_laptop', 'Exit')->about('employee')->create();
        ProcessStep::factory()->heldByTheRoleAnywhere('it_head')->of($exit)->at(1, 1)->named('Return the laptop')
            ->happensWhen([['source' => 'subject', 'field' => 'equipment_issued', 'operator' => '=', 'value' => true]])
            ->offering('approved')->create();
        ProcessStep::factory()->heldByTheRoleAnywhere('hr_director')->of($exit)->at(2, 2)->named('Close')->offering('approved')->create();
        $exit->publish();

        $rakesh = whoMayHire('rakesh');
        $chandni = whoMayHire('chandni');
        $assigned = (new Equipment)->assign($rakesh, keptBy('it_head', 'Laptop', 'LAP-020')->getKey(), meridiansToday(), $chandni);

        $holding = (new CaseEngine)->open($exit, $rakesh, $chandni);

        expect($holding->fresh()->subject_facts_snapshot['equipment_issued'])->toBeTrue()
            ->and((new AvailableSteps)->for($holding->fresh())->map(fn (AvailableStep $step) => $step->step->name)->all())->toBe(['Return the laptop']);

        (new CaseEngine)->cancel($holding->fresh(), $chandni, 'Opened to read what he holds.');
        (new Equipment)->markReturned($assigned, null, $chandni);

        expect((new CaseEngine)->open($exit, $rakesh, $chandni)->fresh()->subject_facts_snapshot['equipment_issued'])->toBeFalse();
    });
});

it('lets whoever may change the person mark returned what was recorded with no item', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = whoMayHire('rakesh');
        $card = $rakesh->assets()->create(['asset_type' => 'Access card', 'issued_at' => '2025-01-06']);
        $nobody = User::factory()->create();

        expect((new Equipment)->mayLookAfter($card, whoMayHire('chandni')))->toBeTrue()
            ->and((new Equipment)->mayLookAfter($card, $nobody))->toBeFalse();

        (new Equipment)->markReturned($card, '', whoMayHire('chandni'));

        expect($card->fresh()->returned_at)->not->toBeNull()
            ->and($card->fresh()->return_condition_note)->toBeNull();
    });
});

it('lists the items kept by the roles somebody holds, with where each one is', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $ids = EquipmentItem::query()->whereIn('tag', ['ID-101', 'ID-102'])->get();
        (new Equipment)->assign(whoMayHire('rakesh'), $laptop->getKey(), meridiansToday(), whoMayHire('chandni'));

        Livewire::actingAs(whoMayHire('chandni'))->test(ManageEquipmentItems::class)
            ->assertCanSeeTableRecords([$laptop, ...$ids])
            ->assertTableColumnStateSet('where', 'With Rakesh Menon', $laptop)
            ->assertTableColumnStateSet('where', 'Free', $ids->first());

        // Rakesh holds roles, none of which keeps these.
        Livewire::actingAs(whoMayHire('rakesh'))->test(ManageEquipmentItems::class)
            ->assertCanNotSeeTableRecords([$laptop, ...$ids]);

        // Somebody holding only the starter role every employee is given may not open it.
        $employee = User::factory()->create();
        $employee->roleAssignments()->create(['role_id' => Role::query()->where('key', Role::EmployeeKey)->value('id')]);

        $this->actingAs($employee)
            ->get(onMeridiansSite('admin/equipment-items'))
            ->assertForbidden();
    });
});

it('adds an item with a tag of its own, kept by one of their own roles', function () {
    TenantContext::run($this->meridian, function () {
        $itHead = Role::query()->where('key', 'it_head')->value('id');
        $hrHead = Role::query()->where('key', 'hr_head')->value('id');

        $add = fn (array $item) => Livewire::actingAs(whoMayHire('chandni'))->test(ManageEquipmentItems::class)
            ->callAction('create', $item);

        $add(['role_id' => $itHead, 'asset_type' => ' Laptop ', 'tag' => 'LAP-014'])->assertHasNoFormErrors();
        $add(['role_id' => $itHead, 'asset_type' => 'Laptop', 'tag' => 'lap-014'])->assertHasFormErrors(['tag']);
        $add(['role_id' => $hrHead, 'asset_type' => 'Laptop', 'tag' => 'LAP-015'])->assertHasFormErrors(['role_id']);

        expect(EquipmentItem::query()->where('tag', 'LAP-014')->sole()->asset_type)->toBe('Laptop')
            ->and(fn () => keptBy('it_head', 'Laptop', 'Lap-014'))->toThrow(QueryException::class, 'equipment_items_one_tag_per_company');
    });
});

it('removes an item only while free, and whoever had it keeps its type and tag', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoMayHire('chandni');
        $rakesh = whoMayHire('rakesh');
        $returned = keptBy('it_head', 'Laptop', 'LAP-020');
        $out = keptBy('it_head', 'Laptop', 'LAP-021');
        $hadIt = (new Equipment)->assign($rakesh, $returned->getKey(), meridiansToday(), $chandni);
        (new Equipment)->markReturned($hadIt, null, $chandni);
        (new Equipment)->assign($rakesh, $out->getKey(), meridiansToday(), $chandni);

        Livewire::actingAs($chandni)->test(ManageEquipmentItems::class)
            ->assertActionHidden(TestAction::make('delete')->table($out))
            ->callAction(TestAction::make('delete')->table($returned))
            ->assertNotified('Removed');

        expect(EquipmentItem::query()->whereKey($returned->getKey())->exists())->toBeFalse()
            ->and([$hadIt->fresh()->item_id, $hadIt->fresh()->asset_type, $hadIt->fresh()->identifier])->toBe([null, 'Laptop', 'LAP-020'])
            ->and(fn () => (new Equipment)->remove($out, $chandni))->toThrow(ProcessRefused::class, 'LAP-021 is not free');
    });
});

it('has the database refuse a second open assignment of one item', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $open = fn (string $first) => whoMayHire($first)->assets()->create([
            'item_id' => $laptop->getKey(),
            'asset_type' => 'Laptop',
            'identifier' => 'LAP-020',
            'issued_at' => '2026-12-01',
        ]);

        $open('rakesh');

        expect(fn () => $open('priya'))->toThrow(QueryException::class, 'employee_assets_one_open_assignment_per_item');
    });
});

it('refuses to publish an equipment question whose ticks would never work', function (Closure $breakIt, string $said) {
    TenantContext::run($this->meridian, function () use ($breakIt, $said) {
        $draft = $breakIt();

        expect(fn () => $draft->fresh()->publish())->toThrow(ProcessRefused::class, $said);
    });
})->with([
    'on a step no role holds' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 9)->sole()->update(['assignee_rule' => ['kind' => 'initiators_manager']])),
        'Step 9 "IT gets ready" asks for equipment, so a role holds it',
    ],
    'on two steps held by the same role' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 10)->sole()->update(['assignee_rule' => ['kind' => 'role_global', 'role' => 'it_head']])),
        'Step 10 "Admin gets ready" asks for equipment, as Step 9 "IT gets ready" does, and both are held by the role "it_head"',
    ],
    'on an exit' => [
        fn () => tap(ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->draftNextVersion(),
            fn (ProcessTemplate $draft) => $draft->steps()->orderByDesc('sequence')->first()->update([
                'form_definition_id' => (new Onboarding)->process()->steps->firstWhere('sequence', 9)->form_definition_id,
            ])),
        'asks for equipment, which only an onboarding can do',
    ],
]);

it('keeps an item with its role while it is set aside, so the step that ticked it can still untick it', function () {
    TenantContext::run($this->meridian, function () {
        $adminHead = Role::query()->where('key', 'admin_head')->value('id');
        $phone = EquipmentItem::query()->where('tag', 'PH-201')->sole();
        $spare = keptBy('it_head', 'Phone', 'PH-202');
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        (new Equipment)->setAside(ashasOnboarding(), itsGetReadyStep(9), ['equipment' => [(string) $phone->getKey()]]);

        $edit = fn (EquipmentItem $item) => Livewire::actingAs(whoMayHire('chandni'))->test(ManageEquipmentItems::class)
            ->callAction(TestAction::make('edit')->table($item), ['role_id' => $adminHead])
            ->assertHasNoFormErrors();

        $edit($phone);
        $edit($spare);

        expect($phone->fresh()->role->key)->toBe('it_head')
            ->and($spare->fresh()->role->key)->toBe('admin_head');
    });
});

it('says why an item ticked in the moment before Remove was pressed stays on the list', function () {
    TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $case = ashasOnboarding()->getKey();

        // Chandni ticks it on Asha's IT step after the button was checked, as the removal
        // takes its lock.
        DB::listen(function (QueryExecuted $query) use ($laptop, $case): void {
            if (str_contains($query->sql, 'for update')) {
                DB::table('equipment_items')->where('id', $laptop->getKey())->update(['set_aside_for' => $case]);
            }
        });

        Livewire::actingAs(whoMayHire('chandni'))->test(ManageEquipmentItems::class)
            ->callAction(TestAction::make('delete')->table($laptop))
            ->assertNotified('It was not removed');

        expect($laptop->fresh())->not->toBeNull();
    });
});

it('lets a keeper who holds only the role, and cannot open people\'s pages, assign and mark returned from the list', function () {
    [$ravi, $rakesh] = TenantContext::run($this->meridian, function () {
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $rakesh = whoMayHire('rakesh');
        $ravi = User::factory()->create();
        $ravi->roleAssignments()->create(['role_id' => Role::query()->where('key', 'it_head')->value('id')]);

        $list = fn () => Livewire::actingAs($ravi)->test(ManageEquipmentItems::class);

        $list()
            ->assertActionHidden(TestAction::make('markReturned')->table($laptop))
            ->callAction(TestAction::make('assign')->table($laptop), ['person' => $rakesh->getKey(), 'assigned_on' => meridiansToday()])
            ->assertHasNoFormErrors()
            ->assertNotified('Assigned.');

        $assigned = $rakesh->assets()->sole();

        expect([$assigned->item_id, $assigned->issued_by])->toBe([$laptop->getKey(), $ravi->getKey()]);

        $list()
            ->assertActionHidden(TestAction::make('assign')->table($laptop))
            ->assertTableColumnStateSet('where', 'With Rakesh Menon', $laptop)
            ->callAction(TestAction::make('markReturned')->table($laptop), ['note' => 'Charger missing.'])
            ->assertNotified('Marked returned.');

        expect([$assigned->fresh()->returned_to, $assigned->fresh()->return_condition_note])->toBe([$ravi->getKey(), 'Charger missing.'])
            ->and(EquipmentItem::query()->whereKey($laptop->getKey())->free()->exists())->toBeTrue();

        return [$ravi, $rakesh];
    });

    // Rakesh's page is hidden from him, as is everybody he may not see; the list opens.
    $this->actingAs($ravi)->get(onMeridiansSite('admin/users/'.$rakesh->getKey().'/edit'))->assertNotFound();
    $this->actingAs($ravi)->get(onMeridiansSite('admin/equipment-items'))->assertSuccessful();
});

it('never lets somebody mark their own equipment returned, which their exit would read as holding nothing', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = whoMayHire('chandni');
        $ravi = User::factory()->create();
        $ravi->roleAssignments()->create(['role_id' => Role::query()->where('key', 'it_head')->value('id')]);
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $hers = (new Equipment)->assign($chandni, $laptop->getKey(), meridiansToday(), $ravi);

        Livewire::actingAs($chandni)->test(ManageEquipmentItems::class)
            ->assertActionHidden(TestAction::make('markReturned')->table($laptop));

        equipmentTab($chandni, $chandni)->assertActionHidden(TestAction::make('markReturned')->table($hers));

        expect(fn () => (new Equipment)->markReturned($hers, null, $chandni))
            ->toThrow(ProcessRefused::class, 'Laptop LAP-020 is yours, so somebody else who looks after it marks it returned.')
            ->and($hers->fresh()->returned_at)->toBeNull();

        // Anybody else holding IT head still can.
        Livewire::actingAs($ravi)->test(ManageEquipmentItems::class)
            ->callAction(TestAction::make('markReturned')->table($laptop))
            ->assertNotified('Marked returned.');

        expect($hers->fresh()->returned_to)->toBe($ravi->getKey());
    });
});

it('marks returned only the assignment its window named, though another keeper returned the item and assigned it again meanwhile', function () {
    TenantContext::run($this->meridian, function () {
        $ravi = User::factory()->create();
        $ravi->roleAssignments()->create(['role_id' => Role::query()->where('key', 'it_head')->value('id')]);
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $rakeshs = (new Equipment)->assign(whoMayHire('rakesh'), $laptop->getKey(), meridiansToday(), $ravi);

        $window = Livewire::actingAs(whoMayHire('chandni'))->test(ManageEquipmentItems::class)
            ->mountAction(TestAction::make('markReturned')->table($laptop))
            ->fillForm(['note' => 'Screen cracked.']);

        // Ravi takes it back from Rakesh and gives it to Priya before Chandni presses.
        (new Equipment)->markReturned($rakeshs, null, $ravi);
        $priyas = (new Equipment)->assign(whoMayHire('priya'), $laptop->getKey(), meridiansToday(), $ravi);

        $window->callMountedAction()->assertNotified('It was not marked returned');

        expect($priyas->fresh()->returned_at)->toBeNull()
            ->and([$rakeshs->fresh()->returned_to, $rakeshs->fresh()->return_condition_note])->toBe([$ravi->getKey(), null]);
    });
});

it('dates an assignment on the company\'s own day, which runs ahead of the server\'s after midnight in India', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-09 20:00', 'UTC'));

    TenantContext::run($this->meridian, function () {
        $chandni = whoMayHire('chandni');
        $laptop = keptBy('it_head', 'Laptop', 'LAP-020');
        $phone = keptBy('it_head', 'Phone', 'PH-020');

        expect(meridiansToday())->toBe('2026-12-10');

        Livewire::actingAs($chandni)->test(ManageEquipmentItems::class)
            ->callAction(TestAction::make('assign')->table($laptop), ['person' => whoMayHire('priya')->getKey()])
            ->assertHasNoFormErrors();

        equipmentTab($chandni, whoMayHire('rakesh'))
            ->callAction(TestAction::make('assignEquipment')->table(), ['item' => $phone->getKey()])
            ->assertHasNoFormErrors();

        expect(EmployeeAsset::query()->whereIn('item_id', [$laptop->getKey(), $phone->getKey()])->get()->map(fn (EmployeeAsset $one): string => $one->issued_at->toDateString())->all())
            ->toBe(['2026-12-10', '2026-12-10']);
    });
});

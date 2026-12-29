<?php

use App\Authorization\Permission;
use App\Authorization\PermissionResolver;
use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\MyQueue;
use App\Filament\Pages\RaiseARequest;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\DocumentLink;
use App\Models\EquipmentItem;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\DocumentLinks;
use App\Process\Onboarding;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Their documents and their exit (module 10.2 step 3): somebody with no personal email has their
| letters, appointment letter and equipment receipt issued, and goes through them at HR's desk on
| one page opened by somebody who may open every document on it; their own step on an exit waits
| to be filled in with them, told to whoever raised it; and HR raises their exit with the box left
| empty.
|
| At Vertex, Meera raised Neha's exit and issues her letters, and Farhan clears IT. At Meridian, Priya and Rakesh are HR heads over Shimla, Rakesh is
| Deepak's manager, and Anjali raised the approved hiring request and holds no role.
*/

beforeEach(function () {
    Storage::fake(config('startx.documents_disk'));
});

/** Neha with no personal email, every clearance answered, and Meera issues her letters on her last working day. */
function nehasLettersAreIssuedWithNoEmail(): void
{
    vertexsOwn('neha')->forceFill(['personal_email' => null])->save();
    everyDepartmentClearsNeha();
    test()->travelTo(onNehasLastWorkingDay());

    (new CaseEngine)->decide(nehasExitAtVertex(), 8, 'approved', vertexsOwn('meera'));
}

/** The token on the address of a documents page opened at HR's desk. */
function theDeskDocumentsToken(string $address): string
{
    return Str::afterLast($address, '/documents/');
}

function giveVertexPersonARoleCarrying(User $person, array $actions): void
{
    $role = Role::query()->create(['key' => 'records_only', 'name' => 'Records only']);

    foreach ($actions as $action) {
        $role->permissions()->create(['permission' => $action]);
    }

    $role->assignments()->create(['user_id' => $person->getKey(), 'org_unit_id' => null, 'includes_descendants' => false]);

    app(PermissionResolver::class)->forget();
}

/** Priya raises Deepak's exit with the personal email box emptied, and Rakesh, his manager, accepts it. */
function deepaksExitRaisedByPriyaWithNoEmail(): ProcessCase
{
    $deepak = whoMayHire('deepak');
    $seeded = ProcessCase::query()->where('subject_user_id', $deepak->getKey())->whereNull('cancelled_at')->sole();
    (new CaseEngine)->cancel($seeded, whoMayHire('chandni'), 'Withdrew the resignation');

    Livewire::actingAs(whoMayHire('priya'))->test(RaiseARequest::class)
        ->set('processId', ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->value('id'))
        ->set('leaverId', $deepak->getKey())
        ->assertSee('Leave it empty if they have none')
        ->set('lastWorkingDay', now()->addDays(10)->toDateString())
        ->set('employmentEndedBy', 'resignation')
        ->set('personalEmail', '')
        ->call('raise')
        ->assertHasNoErrors();

    $exit = ProcessCase::query()->where('subject_user_id', $deepak->getKey())->whereNull('cancelled_at')->sole();
    (new CaseEngine)->decide($exit, 1, 'approved', whoMayHire('rakesh'));

    return $exit->fresh();
}

/** Asha with only a phone, filled in and offered at the desk, and Priya issues her appointment letter. */
function ashaIsAppointedWithOnlyAPhone(string $startedBy, string $joining = '2027-01-04'): void
{
    (new Onboarding)->start(theApprovedRequest(), whoMayHire($startedBy), aCandidate(['personal_email' => null]));
    $links = new StepLink;

    Livewire::test(AnswerThroughALink::class, ['token' => Str::afterLast($links->fillInWithThem(ashasOnboarding(), 2, whoMayHire('anjali')), '/step/')])
        ->set('answers.date_of_birth', '1998-05-14')
        ->set('answers.bank_account', '50100234567890')
        ->set('answers.ifsc', 'HDFC0001234')
        ->call('answer', 'approved')
        ->assertHasNoErrors();

    ashaIsApproved();
    priyaOffersAsha(joining: $joining);

    Livewire::test(AnswerThroughALink::class, ['token' => Str::afterLast($links->fillInWithThem(ashasOnboarding(), 7, whoMayHire('priya')), '/step/')])
        ->call('answer', 'approved')
        ->assertHasNoErrors();

    (new CaseEngine)->decide(ashasOnboarding(), 8, 'approved', whoMayHire('priya'));
}

it('tells whoever issued the letters, in the queue, to go through them with the leaver at the desk', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        vertexsOwn('neha')->forceFill(['personal_email' => null])->save();
        everyDepartmentClearsNeha();
        $this->travelTo(onNehasLastWorkingDay());

        Livewire::actingAs(vertexsOwn('meera'))->test(MyQueue::class)
            ->call('decide', nehasExitAtVertex()->getKey(), 8, 'approved')
            ->assertNotified("Neha Deshpande's letters were issued. They have no personal email: go through their documents with them from the case page. Any earlier link to their documents has stopped.");
    });
});

it('opens their documents at HR desk, sends nothing, and records each answer as given with whoever opened it', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    [$address, $letter] = TenantContext::run($vertex, function () {
        nehasLettersAreIssuedWithNoEmail();

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertActionHidden('sendAFreshLink')
            ->assertActionVisible('goThroughTheirDocuments')
            ->callAction('goThroughTheirDocuments')
            ->assertNotified("Neha Deshpande's documents are ready");

        $first = DocumentLink::query()->sole();
        $opened = CaseEvent::query()->where('case_id', nehasExitAtVertex()->getKey())->where('type', DocumentLinks::SentEvent)->sole();

        expect($first->sent_to)->toBeNull()
            ->and($first->filled_in_by)->toBe(vertexsOwn('meera')->getKey())
            ->and($opened->actor_id)->toBe(vertexsOwn('meera')->getKey())
            ->and($opened->payload)->toEqual([
                'documents' => [IssuedDocument::RelievingLetter, IssuedDocument::ExperienceLetter, IssuedDocument::SettlementStatement],
                'filled_in_by' => 'Meera Joshi',
            ]);

        // Pressed again, as when she comes back another day: the first page stops opening.
        $address = (new DocumentLinks)->goThroughWithThem(nehasExitAtVertex(), vertexsOwn('meera'));

        expect($first->fresh()->superseded_at)->not->toBeNull();

        return [$address, issuedOnNehasExit(IssuedDocument::RelievingLetter)];
    });

    $this->get($address)
        ->assertOk()
        ->assertSee('Settlement statement')
        ->assertSee("ask HR at {$vertex->name} for a new one.");

    $this->post($address.'/'.$letter->getKey(), ['answer' => 'received'])->assertOk();

    TenantContext::run($vertex, function () {
        $answered = CaseEvent::query()->where('case_id', nehasExitAtVertex()->getKey())->where('type', DocumentLinks::AnsweredEvent)->sole();

        expect($answered->payload['answered_by'])->toEqual(['name' => 'Neha Deshpande', 'email' => null, 'filled_in_by' => 'Meera Joshi'])
            ->and(issuedOnNehasExit(IssuedDocument::RelievingLetter)->answer)->toBe('received')
            ->and(NotificationDelivery::query()->where('template_key', TemplateCatalogue::LinkToTheirDocuments)->exists())->toBeFalse();

        // And the case page says so beside the answer, as a step filled in with them does.
        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertSee(', filled in with Meera Joshi');
    });
});

it('tells somebody whose documents page stopped working to ask HR, and sends no new link', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    $address = TenantContext::run($vertex, function () {
        nehasLettersAreIssuedWithNoEmail();

        expect(fn () => (new DocumentLinks)->sendByHand(nehasExitAtVertex(), vertexsOwn('meera')))
            ->toThrow(ProcessRefused::class, 'There is no personal email address recorded for Neha Deshpande to send the link to.');

        $address = (new DocumentLinks)->goThroughWithThem(nehasExitAtVertex(), vertexsOwn('meera'));
        DocumentLink::query()->sole()->forceFill(['expires_at' => now()->subMinute()])->save();

        return $address;
    });

    $this->get($address)
        ->assertForbidden()
        ->assertSee("Ask HR at {$vertex->name} for a new one.")
        ->assertDontSee('Send me a new link');

    $this->post($address.'/again')
        ->assertForbidden()
        ->assertSee("Ask HR at {$vertex->name} for a new one.");

    TenantContext::run($vertex, function () {
        expect(DocumentLink::query()->count())->toBe(1);
    });
});

it('opens them only for whoever could have raised the exit and may open every document on the page', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithNoEmail();
        $exit = nehasExitAtVertex();

        $refused = fn () => expect(fn () => (new DocumentLinks)->goThroughWithThem($exit, vertexsOwn('farhan')))
            ->toThrow(ProcessRefused::class, "Neha Deshpande's documents are not waiting to be gone through with them by you.");

        // Farhan clears IT and could not have raised her exit.
        expect(vertexsOwn('farhan')->can('fillInWithThem', $exit))->toBeFalse();
        $refused();

        // Given changing people's records and nothing about money, he could have raised it,
        // but may not open the statement on the page.
        giveVertexPersonARoleCarrying(vertexsOwn('farhan'), [Permission::ViewPerson, Permission::UpdatePerson]);

        expect(vertexsOwn('farhan')->can('fillInWithThem', $exit))->toBeTrue()
            ->and(vertexsOwn('farhan')->can('viewSettlement', $exit))->toBeFalse();
        $refused();

        Livewire::actingAs(vertexsOwn('farhan'))->test(ViewCase::class, ['record' => $exit->getKey()])
            ->assertActionHidden('goThroughTheirDocuments');

        // Nor anybody once there is an address to send them to.
        vertexsOwn('neha')->forceFill(['personal_email' => 'neha@personal.example'])->save();

        expect(fn () => (new DocumentLinks)->goThroughWithThem(nehasExitAtVertex(), vertexsOwn('meera')))
            ->toThrow(ProcessRefused::class, 'are not waiting to be gone through');

        expect(DocumentLink::query()->exists())->toBeFalse();
    });
});

it('issues a document after the exit closes with no personal email, and says to go through it at the desk', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithNoEmail();

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->callAction('issueADocument', data: ['kind' => IssuedDocument::RelievingLetter])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()
                ->success()
                ->title('The relieving letter was issued to Neha Deshpande')
                ->body('They have no personal email: go through it with them from "Their documents" above. Any earlier link to their documents has stopped.'));

        expect(IssuedDocument::query()->where('case_id', nehasExitAtVertex()->getKey())->where('kind', IssuedDocument::RelievingLetter)->count())->toBe(2)
            ->and(DocumentLink::query()->exists())->toBeFalse();
    });
});

it('tells somebody who may issue a document but not open all of them to ask somebody who may', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithNoEmail();

        // Farhan may issue a relieving letter after the exit, but may not see the settlement.
        giveVertexPersonARoleCarrying(vertexsOwn('farhan'), [Permission::ViewPerson, Permission::IssueAfterClose]);

        Livewire::actingAs(vertexsOwn('farhan'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->callAction('issueADocument', data: ['kind' => IssuedDocument::RelievingLetter])
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()
                ->success()
                ->title('The relieving letter was issued to Neha Deshpande')
                ->body('They have no personal email, and you may not open all their documents: ask somebody who may to go through them at the desk. Any earlier link to their documents has stopped.'));
    });
});

it('stops a link already emailed when a document is issued after their address is removed', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        // Emailed to an address HR later finds is not hers, and removes.
        everyDepartmentClearsNeha();
        $this->travelTo(onNehasLastWorkingDay());
        (new CaseEngine)->decide(nehasExitAtVertex(), 8, 'approved', vertexsOwn('meera'));
        $emailed = DocumentLink::query()->sole();
        vertexsOwn('neha')->forceFill(['personal_email' => null])->save();

        (new DocumentLinks)->issueAfterClose(nehasExitAtVertex(), IssuedDocument::RelievingLetter, null, vertexsOwn('meera'));

        expect($emailed->fresh()->superseded_at)->not->toBeNull();
    });
});

it('never lets a leaver go through their own documents or steps as if HR sat with them', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithNoEmail();
        giveVertexPersonARoleCarrying(vertexsOwn('neha'), [Permission::ViewPerson, Permission::UpdatePerson, Permission::ViewSettlement]);

        expect(vertexsOwn('neha')->can('fillInWithThem', nehasExitAtVertex()))->toBeFalse()
            ->and((new DocumentLinks)->mayGoThroughWithThem(nehasExitAtVertex(), vertexsOwn('neha')))->toBeFalse();
    });
});

it('raises the exit of somebody with no personal email, and their own step waits to be filled in with them, told to whoever raised it', function () {
    $this->seed(MeridianSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () {
        $exit = deepaksExitRaisedByPriyaWithNoEmail();
        $said = fn (): string => collect((new CaseHistory)->stepByStep($exit->fresh()))->firstWhere('sequence', 4)['said'];

        // Emptied in the box, so off his record: links no longer go to an address HR called dead.
        expect(whoMayHire('deepak')->personal_email)->toBeNull()
            ->and($said())->toStartWith('Waiting to be filled in with Deepak Iyer, who has no personal email. Due by ')
            ->and(NotificationDelivery::query()->where('case_id', $exit->getKey())->where('step_sequence', 4)->get()
                ->map(fn (NotificationDelivery $row): string => $row->template_key.' '.$row->recipient?->first_name)->all())
            ->toBe([TemplateCatalogue::StepAvailableHolder.' Priya']);

        expect(fn () => (new StepLink)->fillInWithThem($exit, 4, whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, '[Leaver confirms the handover] is not waiting to be filled in with them by you.');

        // Rakesh shares HR head over Shimla with Priya, so could have raised it too.
        Livewire::actingAs(whoMayHire('rakesh'))->test(ViewCase::class, ['record' => $exit->getKey()])
            ->assertActionVisible('fillInWithThem');

        $address = (new StepLink)->fillInWithThem($exit, 4, whoMayHire('rakesh'));

        Livewire::test(AnswerThroughALink::class, ['token' => Str::afterLast($address, '/step/')])
            ->set('answers.note', 'Handed the route sheets to Anjali.')
            ->set('answers.still_holds_something', false)
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        $answered = CaseEvent::query()->where('case_id', $exit->getKey())->where('type', 'step_acted')->latest('id')->first();

        expect($answered->payload['answered_by'])->toEqual(['name' => 'Deepak Iyer', 'email' => null, 'filled_in_by' => 'Rakesh Menon'])
            ->and($said())->toEndWith(', filled in with Rakesh Menon.');
    });
});

it('issues the appointment letter to a candidate with only a phone, and only somebody who may see its pay goes through it with them', function () {
    $this->seed(MeridianSeeder::class);

    [$address, $appointment, $offer] = TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () {
        // Started by Chandni: Anjali raised the request, so may fill in Asha's steps with her,
        // but may not see the pay on her appointment letter.
        ashaIsAppointedWithOnlyAPhone('chandni');

        expect(IssuedDocument::query()->where('case_id', ashasOnboarding()->getKey())->where('kind', IssuedDocument::AppointmentLetter)->exists())->toBeTrue()
            ->and(DocumentLink::query()->exists())->toBeFalse()
            ->and(whoMayHire('anjali')->can('fillInWithThem', ashasOnboarding()))->toBeTrue()
            ->and(whoMayHire('anjali')->can('viewOffer', ashasOnboarding()))->toBeFalse()
            ->and(fn () => (new DocumentLinks)->goThroughWithThem(ashasOnboarding(), whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, "Asha Verma's documents are not waiting to be gone through with them by you.");

        $document = fn (string $kind): IssuedDocument => IssuedDocument::query()->where('case_id', ashasOnboarding()->getKey())->where('kind', $kind)->latest('id')->first();

        return [(new DocumentLinks)->goThroughWithThem(ashasOnboarding(), whoMayHire('priya')), $document(IssuedDocument::AppointmentLetter), $document(IssuedDocument::OfferLetter)];
    });

    // The page's address downloads only what the page shows: never the offer, which nobody
    // opening it was checked for (security review).
    $this->get($address.'/'.$appointment->getKey())->assertOk();
    $this->get($address.'/'.$offer->getKey())->assertNotFound();
});

it('creates the account of a candidate with only a phone, and their equipment receipt waits to be gone through at the desk', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    TenantContext::run($meridian, function () use ($meridian) {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointedWithOnlyAPhone('anjali', $joining);

        $laptop = EquipmentItem::create(['role_id' => Role::query()->where('key', 'it_head')->value('id'), 'asset_type' => 'Laptop', 'tag' => 'LAP-077']);
        (new CaseEngine)->decide(ashasOnboarding(), 9, 'approved', whoMayHire('chandni'), ['equipment' => [(string) $laptop->getKey()]]);
        (new CaseEngine)->decide(ashasOnboarding(), 10, 'approved', whoMayHire('chandni'));
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $meridian->timezone));
        $id = ashasOnboarding()->getKey();

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->set("answers.{$id}.11.work_email", 'asha@meridian.test')
            ->call('decide', $id, 11, 'approved')
            ->assertNotified("Asha Verma's account was created. A link to set their password went to their work email. They have no personal email: go through their documents with them from the case page. Any earlier link to their documents has stopped.");

        expect(IssuedDocument::query()->where('case_id', $id)->where('kind', IssuedDocument::EquipmentReceipt)->exists())->toBeTrue()
            ->and(DocumentLink::query()->exists())->toBeFalse();

        // Anjali started it, so may open both the appointment letter and the receipt.
        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => $id])
            ->assertActionVisible('goThroughTheirDocuments');
    });
});

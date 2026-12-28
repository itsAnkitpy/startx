<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\RaiseARequest;
use App\Filament\Pages\StartOnboarding;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\Onboarding;
use App\Process\PublishCheck;
use App\Process\StepLink;
use App\Process\SubjectPanel;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Starting an onboarding from an approved hiring request, and the candidate checking their
| details through a link (module 10 step 2).
|
| Against the demo company as seeded: one hiring request already approved for one position,
| Anjali its raiser, Rakesh and Priya HR heads over Shimla, the branch it names.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** One of the two seeded hiring requests still waiting on an approval. */
function aRequestStillWaiting(): ProcessCase
{
    return ProcessCase::query()->whereRelation('template', 'key', Onboarding::HiringRequest)
        ->whereNull('closed_at')->orderBy('id')->firstOrFail();
}

/** The start page for a request, as this person opens it. */
function theStartPage(User $person, ProcessCase $request): Testable
{
    return Livewire::withQueryParams(['request' => $request->getKey()])->actingAs($person)->test(StartOnboarding::class);
}

/** Makes a link that still works run out of time. */
function letItRunOut(string $token): void
{
    $link = (new StepLink)->find($token);
    $held = $link->external_assignee;
    $held['expires_at'] = now()->subMinute()->toIso8601String();
    $link->forceFill(['external_assignee' => $held])->save();
}

function onboardingsStarted(): int
{
    return ProcessCase::query()->whereNotNull('hiring_request_id')->count();
}

it('starts one from an approved request, and sends the candidate their link at the email typed', function () {
    $onboarding = TenantContext::run($this->meridian, function () {
        theStartPage(whoMayHire('anjali'), theApprovedRequest())
            ->assertSee('is for 1 position')
            ->set('answers', aCandidate())
            ->call('start')
            ->assertHasNoErrors()
            ->assertRedirect();

        $onboarding = ProcessCase::query()->whereNotNull('hiring_request_id')->sole();

        expect($onboarding->hiring_request_id)->toBe(theApprovedRequest()->getKey())
            ->and($onboarding->initiated_by)->toBe(whoMayHire('anjali')->getKey())
            ->and($onboarding->subject_user_id)->toBeNull()
            ->and((new CaseHistory)->whatItIsAbout($onboarding))->toBe("Asha Verma's Onboarding")
            ->and((new SubjectPanel)->of($onboarding)['heading'])->toBe('Who this is about')
            ->and($onboarding->steps()->where('sequence', 1)->sole()->outcome)->toBe('approved');

        $link = $onboarding->steps()->where('sequence', 2)->whereNull('superseded_at')->sole();

        expect($link->external_assignee['email'])->toBe('asha@personal.example')
            ->and($link->external_assignee['name'])->toBe('Asha Verma');

        return $onboarding;
    });

    expect(theLastLinkSentTo('asha@personal.example'))->not->toBeNull();

    // Anjali started it, so its page is hers to read.
    TenantContext::run($this->meridian, fn () => $this->actingAs(whoMayHire('anjali'))
        ->get(onMeridiansSite('admin/cases/'.$onboarding->getKey()))
        ->assertOk()
        ->assertSee('Asha Verma'));
});

it('shows both answers where the onboarding and its hiring request ask something in the same words', function () {
    TenantContext::run($this->meridian, function () {
        $draft = (new Onboarding)->process()->draftToEdit();
        $first = $draft->steps()->first();
        $asked = $first->form->fields->map(fn (FormField $field): array => $field->only($field->getFillable()))
            ->map(fn (array $field): array => $field['key'] === 'last_name' ? [...$field, 'label' => 'Designation'] : $field);
        $first->update(['form_definition_id' => FormDefinition::nextVersion('onboarding_start_reworded', 'Starting an onboarding', $asked->all())->getKey()]);
        $draft->fresh()->publish();

        $onboarding = (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());
        $facts = (new SubjectPanel)->of($onboarding->fresh())['facts'];

        expect($facts['Designation'])->toBe('Verma')
            ->and($facts['Designation, on the hiring request'])->toBe((new SubjectPanel)->of(theApprovedRequest())['facts']['Designation']);
    });
});

it('refuses a start past the request positions, and counts no cancelled one', function () {
    TenantContext::run($this->meridian, function () {
        $onboarding = new Onboarding;
        $first = $onboarding->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());

        expect(fn () => $onboarding->start(theApprovedRequest(), whoMayHire('priya'), aCandidate(['first_name' => 'Ravi', 'personal_email' => 'ravi@personal.example'])))
            ->toThrow(ProcessRefused::class, 'This hiring request is for 1 position, and 1 onboarding has already been started from it.');

        // The page says so too, and starts nothing.
        theStartPage(whoMayHire('anjali'), theApprovedRequest())
            ->set('answers', aCandidate(['first_name' => 'Ravi', 'personal_email' => 'ravi@personal.example']))
            ->call('start')
            ->assertNotified('This hiring request is for 1 position, and 1 onboarding has already been started from it.')
            ->assertNoRedirect();

        expect(onboardingsStarted())->toBe(1);

        // Cancelled, the position is free again.
        (new CaseEngine)->cancel($first, whoMayHire('chandni'), 'The candidate took another offer.');

        $onboarding->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => 'ravi@personal.example']));

        expect(onboardingsStarted())->toBe(2);
    });
});

it('lets whoever may start one cancel it from its page, and tells those on it but not the candidate', function () {
    TenantContext::run($this->meridian, function () {
        // Rohit is made HR head over Pune, so he may add people there and not in Shimla.
        Role::query()->where('key', 'hr_head')->sole()->assignments()->create([
            'user_id' => whoMayHire('rohit')->getKey(),
            'org_unit_id' => OrgUnit::query()->where('name', 'Pune branch')->sole()->getKey(),
            'includes_descendants' => false,
        ]);

        $case = (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());
        $toTheCandidate = count(mailsTo('asha@personal.example'));

        foreach (['rohit', 'deepak'] as $neither) {
            expect(fn () => (new CaseEngine)->cancel($case->fresh(), whoMayHire($neither), 'Not theirs to cancel'))
                ->toThrow(ProcessRefused::class, 'Only whoever raised its hiring request or may add people to its department can cancel this onboarding.');
        }

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => $case->getKey()])
            ->assertActionVisible('cancelOnboarding')
            ->callAction('cancelOnboarding', ['reason' => 'The candidate took another offer.'])
            ->assertNotified('Onboarding cancelled')
            ->assertActionHidden('cancelOnboarding');

        $case->refresh();

        expect($case->state)->toBe(ProcessCase::Cancelled)
            ->and(implode("\n", (new CaseHistory)->changesSinceItOpened($case)))
            ->toContain('Cancelled by Priya Nair')->toContain('Why: The candidate took another offer.')
            // Anjali started it, so she is told; HR tells the candidate (P24).
            ->and(collect(mailsTo('anjali@meridian.test'))->contains(fn (string $mail): bool => str_contains($mail, 'Priya Nair has withdrawn')))->toBeTrue()
            ->and(mailsTo('asha@personal.example'))->toHaveCount($toTheCandidate);
    });
});

it('lets whoever raised the request or holds HR over its department start one, and nobody else', function () {
    TenantContext::run($this->meridian, function () {
        // Rohit is made HR head over Pune, so he may add people there and not in Shimla.
        Role::query()->where('key', 'hr_head')->sole()->assignments()->create([
            'user_id' => whoMayHire('rohit')->getKey(),
            'org_unit_id' => OrgUnit::query()->where('name', 'Pune branch')->sole()->getKey(),
            'includes_descendants' => false,
        ]);

        $onboarding = new Onboarding;
        $request = theApprovedRequest();

        expect($onboarding->mayStart(whoMayHire('anjali'), $request))->toBeTrue()
            ->and($onboarding->mayStart(whoMayHire('priya'), $request))->toBeTrue()
            ->and($onboarding->mayStart(whoMayHire('chandni'), $request))->toBeTrue()
            ->and($onboarding->mayStart(whoMayHire('rohit'), $request))->toBeFalse()
            ->and($onboarding->mayStart(whoMayHire('deepak'), $request))->toBeFalse();

        expect(fn () => $onboarding->start($request, whoMayHire('rohit'), aCandidate()))
            ->toThrow(ProcessRefused::class, 'Only an approved hiring request starts an onboarding');

        theStartPage(whoMayHire('rohit'), $request)->assertForbidden();
        theStartPage(whoMayHire('deepak'), $request)->assertForbidden();

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => $request->getKey()])
            ->assertActionVisible('startOnboarding');
        Livewire::actingAs(whoMayHire('rohit'))->test(ViewCase::class, ['record' => $request->getKey()])
            ->assertActionHidden('startOnboarding');

        expect(onboardingsStarted())->toBe(0);
    });
});

it('starts nothing from a request still waiting, turned down, or at another company', function () {
    $this->seed(VertexSeeder::class);

    $vertexCase = TenantContext::run(
        Tenant::query()->where('slug', VertexSeeder::Slug)->sole(),
        fn () => ProcessCase::query()->firstOrFail(),
    );

    TenantContext::run($this->meridian, function () use ($vertexCase) {
        $waiting = aRequestStillWaiting();

        expect(fn () => (new Onboarding)->start($waiting, whoMayHire('anjali'), aCandidate()))
            ->toThrow(ProcessRefused::class, 'Only an approved hiring request starts an onboarding');
        theStartPage(whoMayHire('anjali'), $waiting)->assertForbidden();
        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => $waiting->getKey()])
            ->assertActionHidden('startOnboarding');

        // Turned down at the branch, so it closed without being approved.
        (new CaseEngine)->decide($waiting, 2, 'rejected', whoMayHire('rakesh'), [], 'Not this quarter.');

        expect(fn () => (new Onboarding)->start($waiting->fresh(), whoMayHire('anjali'), aCandidate()))
            ->toThrow(ProcessRefused::class, 'Only an approved hiring request starts an onboarding');
        theStartPage(whoMayHire('anjali'), $waiting)->assertForbidden();

        // Another company's case is not found at all, from code or from the page.
        expect(fn () => (new Onboarding)->start($vertexCase, whoMayHire('anjali'), aCandidate()))
            ->toThrow(ModelNotFoundException::class);

        expect(onboardingsStarted())->toBe(0);
    });

    $anjali = TenantContext::run($this->meridian, fn () => whoMayHire('anjali'));

    $this->actingAs($anjali)
        ->get(onMeridiansSite('admin/start-onboarding?request='.$vertexCase->getKey()))
        ->assertNotFound();
});

it('does not let the browser swap the request once the page is open', function () {
    TenantContext::run($this->meridian, function () {
        expect(fn () => theStartPage(whoMayHire('anjali'), theApprovedRequest())
            ->set('requestId', aRequestStillWaiting()->getKey()))
            ->toThrow(CannotUpdateLockedPropertyException::class);
    });
});

it('cannot start one without the candidate phone, though the email may be left empty', function () {
    TenantContext::run($this->meridian, function () {
        theStartPage(whoMayHire('anjali'), theApprovedRequest())
            ->set('answers', aCandidate(['personal_email' => '', 'personal_phone' => '']))
            ->call('start')
            ->assertHasErrors(['answers.personal_phone' => 'required'])
            ->assertHasNoErrors('answers.personal_email');

        theStartPage(whoMayHire('anjali'), theApprovedRequest())
            ->set('answers', aCandidate(['personal_email' => 'not an address']))
            ->call('start')
            ->assertHasErrors(['answers.personal_email' => 'email']);

        expect(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_phone' => null])))
            ->toThrow(ProcessRefused::class, '[Start the onboarding] cannot be recorded yet');

        expect(onboardingsStarted())->toBe(0);
    });
});

it('refuses a start the company own form lets through without the phone', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('onboarding_start_short', 'Starting an onboarding')->create();
        FormField::factory()->on($form)->at(1)->required()->asking('first_name', 'First name')->create();
        FormField::factory()->on($form)->at(2)->required()->asking('personal_email', 'Personal email')->create();
        $form->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->update(['form_definition_id' => $form->getKey()]);
        liveSinceBeforeTheLockedList($draft);

        expect(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), [
            'first_name' => 'Asha', 'personal_email' => 'asha@personal.example',
        ]))->toThrow(ProcessRefused::class, "An onboarding needs the candidate's phone");

        expect(onboardingsStarted())->toBe(0);
    });
});

it('never offers the onboarding on the raise screen, since it starts only from a request', function () {
    TenantContext::run($this->meridian, function () {
        foreach (['anjali', 'chandni', 'priya'] as $first) {
            expect(RaiseARequest::whatTheyCanRaise(whoMayHire($first))->pluck('subject_kind'))->not->toContain('candidate');
        }

        // Nor once its first step belongs to a role Priya holds, which the screen offers on any other process.
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->sole()->update(['assignee_rule' => ['kind' => 'role_global', 'role' => 'hr_head']]);
        liveSinceBeforeTheLockedList($draft);

        expect(RaiseARequest::whatTheyCanRaise(whoMayHire('priya'))->pluck('subject_kind'))->not->toContain('candidate');
    });
});

it('offers no start while the onboarding first step belongs to anybody but whoever starts it', function () {
    TenantContext::run($this->meridian, function () {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->sole()->update(['assignee_rule' => ['kind' => 'role_global', 'role' => 'hr_head']]);
        liveSinceBeforeTheLockedList($draft);

        expect((new Onboarding)->process())->toBeNull();

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => theApprovedRequest()->getKey()])
            ->assertActionHidden('startOnboarding');

        expect(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate()))
            ->toThrow(ProcessRefused::class, 'Your company has no onboarding switched on');
    });
});

it('starts only the process called onboarding, never another process about a candidate', function () {
    TenantContext::run($this->meridian, function () {
        ProcessTemplate::query()->where('key', Onboarding::Process)->update(['status' => ProcessTemplate::Archived]);

        $check = ProcessTemplate::factory()->named('background_check', 'Background check')->about('candidate')->create();
        ProcessStep::factory()->of($check)->at(1, 1)->named('Ask for consent')
            ->heldByWhoeverStartedIt()->offering('approved')->create();
        $check->publish();

        expect((new Onboarding)->process())->toBeNull();
    });
});

it('refuses to publish whoever started a case on any step but its first, or as where a late step goes', function () {
    TenantContext::run($this->meridian, function () {
        $draft = ProcessTemplate::factory()->named('self_approved', 'Self-approved')->about('none')->create();

        ProcessStep::factory()->of($draft)->at(1, 1)->named('Raise')->heldByWhoeverStartedIt()->offering('approved')->create();
        ProcessStep::factory()->of($draft)->at(2, 2)->named('Approval')->heldByWhoeverStartedIt()->create();
        ProcessStep::factory()->of($draft)->at(3, 3)->named('Sign-off')
            ->heldByTheRoleAnywhere('hr_head')->dueIn(24)->escalatingTo(['kind' => 'initiator'])->create();

        $problems = (new PublishCheck($draft->fresh()))->problems();

        expect($problems)->toHaveCount(2)
            ->and($problems[0])->toContain('Step 2 "Approval" is done by whoever started the case')
            ->and($problems[1])->toContain('Step 3 "Sign-off" goes to whoever started the case when it runs late');
    });
});

it('frees a position once its onboarding is turned down', function () {
    $token = TenantContext::run($this->meridian, function () {
        // Rakesh, whom she will report to, reviews her after her details.
        (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());

        return theLastLinkSentTo('asha@personal.example');
    });

    TenantContext::run($this->meridian, function () use ($token) {
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'HDFC0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        $asha = ProcessCase::query()->whereNotNull('hiring_request_id')->sole();
        (new CaseEngine)->decide($asha, 3, 'rejected', whoMayHire('rakesh'), [], 'Not the right fit for nights.');

        $onboarding = new Onboarding;

        expect($onboarding->startedFrom(theApprovedRequest()))->toBe(0);

        $onboarding->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => 'ravi@personal.example']));

        expect(onboardingsStarted())->toBe(2);
    });
});

it('reaches nobody through a case about nobody, whatever its answers say', function () {
    TenantContext::run($this->meridian, function () {
        $request = theApprovedRequest();
        $first = $request->liveSteps->firstWhere('sequence', 1);
        $first->payload = [...$first->payload, 'personal_email' => 'someone@personal.example'];

        expect($request->answersSoFar()['personal_email'])->toBe('someone@personal.example')
            ->and($request->whereToReachThem())->toBeNull();
    });
});

it('shows the candidate their email and phone back, and later links go to the corrected email', function () {
    TenantContext::run($this->meridian, function () {
        // The step after her details answered through a link instead, so a link after the
        // correction can be watched without walking every approval.
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 3)->sole()->update([
            'participant_kind' => 'external',
            'assignee_rule' => ['kind' => 'external'],
            'escalate_to' => null,
        ]);
        $draft->publish();

        (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());
    });

    $token = theLastLinkSentTo('asha@personal.example');

    $this->get(onMeridiansSite('step/'.$token))->assertOk()->assertSee('Candidate checks their details');

    TenantContext::run($this->meridian, function () use ($token) {
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->assertSet('answers.personal_email', 'asha@personal.example')
            ->assertSet('answers.personal_phone', '+91 98100 00001')
            ->assertSeeHtml('>Send</button>')
            ->set('answers.personal_email', 'asha.verma@personal.example')
            ->set('answers.personal_phone', '+91 98100 00002')
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'HDFC0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors()
            ->assertSee('your answer is recorded');

        $onboarding = ProcessCase::query()->whereNotNull('hiring_request_id')->sole();

        expect($onboarding->whereToReachThem())->toBe(['name' => 'Asha Verma', 'email' => 'asha.verma@personal.example'])
            ->and($onboarding->answersSoFar()['personal_phone'])->toBe('+91 98100 00002')
            ->and((new SubjectPanel)->of($onboarding)['facts'])->toMatchArray([
                'Personal email' => 'asha.verma@personal.example',
                'Phone' => '+91 98100 00002',
            ])
            ->and($onboarding->steps()->where('sequence', 3)->whereNull('superseded_at')->sole()->external_assignee['email'])
            ->toBe('asha.verma@personal.example');
    });

    expect(theLastLinkSentTo('asha.verma@personal.example'))->not->toBeNull();
});

it('refuses to break the email the candidate is reached at, and an emptied box leaves it as it was', function () {
    TenantContext::run($this->meridian, fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate()));

    $token = theLastLinkSentTo('asha@personal.example');

    TenantContext::run($this->meridian, function () use ($token) {
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->set('answers.personal_email', 'asha at home')
            ->call('answer', 'approved')
            ->assertHasErrors(['answers.personal_email' => 'email']);

        expect(ProcessCase::query()->whereNotNull('hiring_request_id')->sole()->whereToReachThem()['email'])
            ->toBe('asha@personal.example');

        // Meridian's form leaves the email optional for a candidate with only a phone (module
        // 10.2, D5). An empty box is no answer, so the address typed at the start still stands.
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->set('answers.personal_email', '')
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'HDFC0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        expect(ProcessCase::query()->whereNotNull('hiring_request_id')->sole()->whereToReachThem()['email'])
            ->toBe('asha@personal.example');
    });
});

it('refuses an expired candidate link and sends a new one to the address on the case', function () {
    $token = TenantContext::run($this->meridian, function () {
        (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());

        return theLastLinkSentTo('asha@personal.example');
    });

    TenantContext::run($this->meridian, fn () => letItRunOut($token));

    $this->get(onMeridiansSite('step/'.$token))
        ->assertForbidden()
        ->assertSee('This link no longer opens')
        ->assertSee('Send me a new link');

    $this->post(onMeridiansSite('step/'.$token.'/again'))->assertOk()->assertSee('A new link is on its way');

    $fresh = theLastLinkSentTo('asha@personal.example');

    expect($fresh)->not->toBe($token);
    $this->get(onMeridiansSite('step/'.$fresh))->assertOk();
});

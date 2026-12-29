<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\StartOnboarding;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\Office;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Notifications\Chasing;
use App\Notifications\TemplateCatalogue;
use App\Process\AvailableSteps;
use App\Process\CaseHistory;
use App\Process\Onboarding;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| A candidate with only a phone (module 10.2 step 2): started with no email, every link of
| theirs filled in with them at HR's desk with the history naming who opened it, whoever started
| the onboarding told and reminded, and one open onboarding a candidate matched on the phone and
| first name.
|
| Against the demo company as seeded: one hiring request approved for one position, Anjali its
| raiser, Rakesh and Priya HR heads over Shimla, Rohit and Deepak with no say over it.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** Anjali starts Asha's onboarding with no email. */
function ashaWithOnlyAPhone(): ProcessCase
{
    return (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => null]));
}

/** The token on the address of a page opened at HR's desk. */
function theTokenOpenedAt(string $address): string
{
    return Str::afterLast($address, '/step/');
}

/** This person opens Asha's waiting step at their desk, and she gives her details there. */
function ashaFillsInHerDetailsWith(string $first): void
{
    $address = (new StepLink)->fillInWithThem(ashasOnboarding(), 2, whoMayHire($first));

    Livewire::test(AnswerThroughALink::class, ['token' => theTokenOpenedAt($address)])
        ->set('answers.date_of_birth', '1998-05-14')
        ->set('answers.bank_account', '50100234567890')
        ->set('answers.ifsc', 'HDFC0001234')
        ->call('answer', 'approved')
        ->assertHasNoErrors();
}

/** @return list<string> what was sent about her onboarding, as message and who it went to */
function sentAboutAsha(): array
{
    return NotificationDelivery::query()->where('case_id', ashasOnboarding()->getKey())->orderBy('id')->get()
        ->map(fn (NotificationDelivery $row): string => $row->template_key.' '.$row->step_sequence.' '.($row->recipient?->first_name ?? $row->recipient_address))
        ->all();
}

/** One step's line on the case page. */
function whatAshasStepSays(int $sequence): string
{
    return collect((new CaseHistory)->stepByStep(ashasOnboarding()->fresh()))->firstWhere('sequence', $sequence)['said'];
}

it('starts one with only a phone, sends nothing, and the case says it waits to be filled in with them', function () {
    TenantContext::run($this->meridian, function () {
        Livewire::withQueryParams(['request' => theApprovedRequest()->getKey()])->actingAs(whoMayHire('anjali'))
            ->test(StartOnboarding::class)
            ->set('answers', aCandidate(['personal_email' => '']))
            ->call('start')
            ->assertHasNoErrors()
            ->assertNotified('Onboarding started for Asha Verma.')
            ->assertRedirect();

        // Nothing to her, no "not delivered" row, and nothing to Anjali, whose press it was.
        expect(ashasOnboarding()->steps()->where('sequence', 2)->exists())->toBeFalse()
            ->and(sentAboutAsha())->toBe([])
            ->and(whatAshasStepSays(2))->toStartWith('Waiting to be filled in with Asha Verma, who has no personal email. Due by ');
    });
});

it('opens her page at HR desk, sends nothing, and the history names who opened it and who she answered with', function () {
    $address = TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionVisible('fillInWithThem')
            ->callAction('fillInWithThem')
            ->assertNotified("Asha Verma's page is ready");

        $first = ashasOnboarding()->liveSteps()->where('sequence', 2)->sole();

        expect($first->external_assignee)->toMatchArray(['name' => 'Asha Verma', 'filled_in_by' => 'Anjali Rao'])
            ->and($first->external_assignee)->not->toHaveKey('email')
            ->and(whatAshasStepSays(2))->toStartWith('Opened by Anjali Rao to fill in with Asha Verma. Not answered yet. Due by ')
            ->and(sentAboutAsha())->toBe([]);

        $opened = CaseEvent::query()->where('case_id', ashasOnboarding()->getKey())->where('type', StepLink::IssuedEvent)->sole();

        expect($opened->actor_id)->toBe(whoMayHire('anjali')->getKey())
            ->and($opened->payload)->toEqual(['step' => 'Candidate checks their details', 'sequence' => 2, 'filled_in_by' => 'Anjali Rao']);

        // Pressed again, as when she comes back another day: the first page stops opening.
        $address = (new StepLink)->fillInWithThem(ashasOnboarding(), 2, whoMayHire('anjali'));

        expect($first->fresh()->superseded_at)->not->toBeNull();

        return $address;
    });

    $this->get($address)
        ->assertOk()
        ->assertSee('ask HR at Meridian Logistics for a new one.');

    TenantContext::run($this->meridian, function () use ($address) {
        Livewire::test(AnswerThroughALink::class, ['token' => theTokenOpenedAt($address)])
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'HDFC0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        $answered = CaseEvent::query()->where('case_id', ashasOnboarding()->getKey())->where('type', 'step_acted')->latest('id')->first();

        expect($answered->payload['answered_by'])->toEqual(['name' => 'Asha Verma', 'email' => null, 'filled_in_by' => 'Anjali Rao'])
            ->and(whatAshasStepSays(2))->toEndWith(', filled in with Anjali Rao.');
    });
});

it('tells somebody whose page stopped working to ask HR, and offers no new link', function () {
    TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();

        $address = (new StepLink)->fillInWithThem(ashasOnboarding(), 2, whoMayHire('anjali'));
        $link = (new StepLink)->find(theTokenOpenedAt($address));
        $link->forceFill(['external_assignee' => [...$link->external_assignee, 'expires_at' => now()->subMinute()->toIso8601String()]])->save();

        $this->get($address)
            ->assertForbidden()
            ->assertSee('Ask HR at Meridian Logistics for a new one.')
            ->assertDontSee('Send me a new link');
    });
});

it('lets only whoever may cancel the onboarding fill it in, and only while there is no email', function () {
    TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionVisible('fillInWithThem');

        foreach (['rohit', 'deepak'] as $first) {
            expect(fn () => (new StepLink)->fillInWithThem(ashasOnboarding(), 2, whoMayHire($first)))
                ->toThrow(ProcessRefused::class, '[Candidate checks their details] is not waiting to be filled in with them by you.');
        }

        // Nor a step that is not hers, nor any step once she has an email to send it to.
        expect(fn () => (new StepLink)->fillInWithThem(ashasOnboarding(), 3, whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, 'is not waiting to be filled in');

        $start = ashasOnboarding()->liveSteps()->where('sequence', 1)->sole();
        $start->forceFill(['payload' => [...$start->payload, 'personal_email' => 'asha@personal.example']])->save();

        expect(fn () => (new StepLink)->fillInWithThem(ashasOnboarding(), 2, whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, 'is not waiting to be filled in');

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionHidden('fillInWithThem');
    });
});

it('leaves the step out of the chase, and reminds whoever started it as it runs late', function () {
    TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();

        $waiting = (new AvailableSteps)->for(ashasOnboarding())->sole();

        expect((new Chasing)->namesToChase($waiting, whoMayHire('priya')))->toBe([]);

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionHidden('chase');

        // An hour at a time, for at most a month, so a reminder that never falls due fails here.
        for ($hours = 0; (new AvailableSteps)->for(ashasOnboarding())->sole()->nudgesOwed < 1 && $hours < 24 * 30; $hours++) {
            $this->travel(1)->hour();
        }

        collect((new Chasing)->owed())->each(fn (Closure $send) => $send());

        expect(sentAboutAsha())->toBe([TemplateCatalogue::StepReminderHolder.' 2 Anjali']);
    });
});

it('issues her offer with no email, tells whoever started it, and she answers it at HR desk', function () {
    TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();
        ashaFillsInHerDetailsWith('anjali');
        ashaIsApproved();
        priyaOffersAsha();

        expect(IssuedDocument::query()->where('case_id', ashasOnboarding()->getKey())->where('kind', IssuedDocument::OfferLetter)->exists())->toBeTrue()
            // Her answer to it is told to Anjali alone: no link to her, and no "not delivered" row.
            ->and(collect(sentAboutAsha())->filter(fn (string $sent): bool => str_contains($sent, ' 7 '))->values()->all())
            ->toBe([TemplateCatalogue::StepAvailableHolder.' 7 Anjali']);

        $address = (new StepLink)->fillInWithThem(ashasOnboarding(), 7, whoMayHire('priya'));

        Livewire::test(AnswerThroughALink::class, ['token' => theTokenOpenedAt($address)])
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        expect(IssuedDocument::query()->where('case_id', ashasOnboarding()->getKey())->where('kind', IssuedDocument::OfferLetter)->sole()->answer)->toBe('accepted')
            ->and(whatAshasStepSays(7))->toStartWith('Accepted')
            ->and(whatAshasStepSays(7))->toEndWith(', filled in with Priya Nair.');
    });
});

it('opens her offer at HR desk only for somebody the case page lets open it, since it shows her pay', function () {
    TenantContext::run($this->meridian, function () {
        // Started by Chandni: Anjali raised the request, so she may cancel it and fill in her
        // details with her, but may not see the pay on her offer.
        (new Onboarding)->start(theApprovedRequest(), whoMayHire('chandni'), aCandidate(['personal_email' => null]));
        ashaFillsInHerDetailsWith('anjali');
        ashaIsApproved();
        priyaOffersAsha();

        expect(whoMayHire('anjali')->can('viewOffer', ashasOnboarding()))->toBeFalse()
            ->and(fn () => (new StepLink)->fillInWithThem(ashasOnboarding(), 7, whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, 'is not waiting to be filled in with them by you.');

        (new StepLink)->fillInWithThem(ashasOnboarding(), 7, whoMayHire('priya'));
    });
});

it('refuses a second open onboarding on the same phone and first name, spaces and capitals ignored', function () {
    TenantContext::run($this->meridian, function () {
        ashaWithOnlyAPhone();
        $number = theApprovedRequest()->number;

        expect(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate([
            'personal_email' => null, 'first_name' => ' ASHA ', 'personal_phone' => '+9198100 00001',
        ])))->toThrow(ProcessRefused::class, "ASHA on +9198100 00001 is already being onboarded, from hiring request #{$number}.");

        // Nor once HR has her email.
        expect(fn () => (new Onboarding)->refuseIfAlreadyBeingOnboarded(aCandidate(['personal_email' => 'asha@found-later.example'])))
            ->toThrow(ProcessRefused::class, "Asha on +91 98100 00001 is already being onboarded, from hiring request #{$number}.");

        // Her brother on the family phone, and another Asha on her own, are somebody else.
        foreach ([['first_name' => 'Ravi'], ['personal_phone' => '+91 98100 00099']] as $somebodyElse) {
            (new Onboarding)->refuseIfAlreadyBeingOnboarded(aCandidate(['personal_email' => null, ...$somebodyElse]));
        }

        expect(ProcessCase::query()->whereNotNull('hiring_request_id')->count())->toBe(1);
    });
});

it('starts lines of a file with only a phone, and turns back one with the same phone and first name as another', function () {
    TenantContext::run($this->meridian, function () {
        $request = theApprovedRequest();
        $step = $request->liveSteps()->get()->first(fn ($step): bool => array_key_exists('positions', $step->payload));
        $step->forceFill(['payload' => [...$step->payload, 'positions' => 3]])->save();
        $joining = now()->addMonth()->format('d-m-Y');

        Livewire::withQueryParams(['request' => $request->getKey()])->actingAs(whoMayHire('anjali'))->test(StartOnboarding::class)
            ->set('forTheFile', [
                'office' => Office::query()->where('name', 'Shimla office')->value('id'),
                'reports_to' => whoMayHire('rakesh')->getKey(),
            ])
            ->set('candidates', UploadedFile::fake()->createWithContent('candidates.csv', implode("\r\n", [
                'First name,Last name,Personal email,Phone,Joining date',
                "Sunil,Kumar,,+91 98100 11111,{$joining}",
                "sunil,Kumar,,+9198100 11111,{$joining}",
                "Ravi,Kumar,,+91 98100 11111,{$joining}",
                // With an email, after the line without one: the same person, whichever came first.
                "SUNIL,Kumar,sunil@home.example,+91 98100 11111,{$joining}",
            ])."\r\n"))
            ->call('startFromTheFile')
            ->assertNotified('2 onboardings started.')
            ->assertSet('problems', [
                3 => ['The same phone and first name as row 2.'],
                5 => ['The same phone and first name as row 2.'],
            ]);
    });
});

<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\DocumentLink;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Notifications\TemplateCatalogue;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\DocumentLinks;
use App\Process\Onboarding;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Send on WhatsApp (module 10.2 step 4): beside each desk button, the same fresh link written into a
| WhatsApp message to the person's own phone, for HR to send from their own device. The product
| sends nothing; the history says who opened WhatsApp to send it and to which number, and the
| answer stays the person's own.
|
| At Meridian, Anjali raised the approved hiring request; Rohit and Deepak have no say over it. At
| Vertex, Meera raised Neha's exit and issues her letters, and Farhan clears IT.
*/

beforeEach(function () {
    Storage::fake(config('startx.documents_disk'));
});

/** Anjali starts Asha's onboarding with no email and her phone as typed. */
function ashaStartedWithThePhone(string $typed): ProcessCase
{
    return (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => null, 'personal_phone' => $typed]));
}

/** Change the phone on Asha's start, as a correction to it would. */
function ashasPhoneBecomes(?string $typed): void
{
    $start = ashasOnboarding()->liveSteps()->where('sequence', 1)->sole();
    $start->forceFill(['payload' => [...$start->payload, 'personal_phone' => $typed]])->save();
}

/**
 * The number and the message a click-to-chat address opens WhatsApp with.
 *
 * @return array{0: string, 1: string}
 */
function whatWhatsAppOpensWith(string $address): array
{
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

    return [Str::between($address, 'https://wa.me/', '?'), (string) $query['text']];
}

/** Neha with no personal email and the phone given, every clearance answered, and her letters issued. */
function nehasLettersAreIssuedWithThePhone(?string $phone): void
{
    vertexsOwn('neha')->forceFill(['personal_email' => null, 'personal_phone' => $phone])->save();
    everyDepartmentClearsNeha();
    test()->travelTo(onNehasLastWorkingDay());

    (new CaseEngine)->decide(nehasExitAtVertex(), 8, 'approved', vertexsOwn('meera'));
}

it('reads the phone as WhatsApp needs it, adding 91 at a company in India', function (string $typed, ?string $number) {
    $this->seed(MeridianSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () use ($typed, $number) {
        expect(ashaStartedWithThePhone($typed)->whatsAppNumber())->toBe($number);
    });
})->with([
    'written with +91' => ['+91 98100 00001', '919810000001'],
    'ten digits' => ['9876543210', '919876543210'],
    'a leading zero' => ['09876543210', '919876543210'],
    '91 without the +' => ['91 98765 43210', '919876543210'],
    'India dialled from abroad' => ['0091-98765-43210', '919876543210'],
    'another country, with +' => ['+977 984-1234567', '9779841234567'],
    'too short' => ['12345', null],
    'eleven digits' => ['98765432101', null],
]);

it('reads a number without + only at a company in India', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
    $meridian->forceFill(['country' => 'GB'])->save();

    TenantContext::run($meridian, function () {
        expect(ashaStartedWithThePhone('07700 900123')->whatsAppNumber())->toBeNull();

        ashasPhoneBecomes('+44 7700 900123');

        expect(ashasOnboarding()->whatsAppNumber())->toBe('447700900123');
    });
});

it('writes a fresh link into WhatsApp, sends nothing, and the history says who opened WhatsApp and to which number', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    $address = TenantContext::run($meridian, function () {
        ashaStartedWithThePhone('+91 98100 00001');

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionVisible('sendOnWhatsApp')
            ->callAction('sendOnWhatsApp')
            ->assertNotified('A link for Asha Verma is ready to send');

        $first = ashasOnboarding()->liveSteps()->where('sequence', 2)->sole();
        $issued = CaseEvent::query()->where('case_id', ashasOnboarding()->getKey())->where('type', StepLink::IssuedEvent)->sole();

        expect($first->external_assignee)->toMatchArray(['name' => 'Asha Verma', 'sent_on_whatsapp_by' => 'Anjali Rao', 'phone' => '+919810000001'])
            ->and($first->external_assignee)->not->toHaveKeys(['filled_in_by', 'email'])
            ->and($issued->actor_id)->toBe(whoMayHire('anjali')->getKey())
            ->and($issued->payload)->toEqual([
                'step' => 'Candidate checks their details',
                'sequence' => 2,
                'sent_on_whatsapp_by' => 'Anjali Rao',
                'phone' => '+919810000001',
            ])
            ->and(collect((new CaseHistory)->stepByStep(ashasOnboarding()->fresh()))->firstWhere('sequence', 2)['said'])
            ->toStartWith('Anjali Rao opened WhatsApp to send it to Asha Verma at +919810000001. Not answered yet. Due by ')
            ->and(NotificationDelivery::query()->where('case_id', ashasOnboarding()->getKey())->exists())->toBeFalse();

        // Pressed again, as when the first message was never sent: the first link stops opening.
        [$number, $message] = whatWhatsAppOpensWith((new StepLink)->sendOnWhatsApp(ashasOnboarding(), 2, whoMayHire('anjali')));

        expect($first->fresh()->superseded_at)->not->toBeNull()
            ->and($number)->toBe('919810000001')
            ->and($message)->toStartWith("Asha Verma,\n\nMeridian Logistics needs you to answer one step: Candidate checks their details.\n\nhttp")
            ->and($message)->toEndWith("If it stops working, ask HR at Meridian Logistics for a new one.\n");

        return Str::of($message)->match('#\S+/step/\S+#')->toString();
    });

    $this->get($address)
        ->assertOk()
        ->assertSee('ask HR at Meridian Logistics for a new one.');

    TenantContext::run($meridian, function () use ($address) {
        Livewire::test(AnswerThroughALink::class, ['token' => Str::afterLast($address, '/step/')])
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'HDFC0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        $answered = CaseEvent::query()->where('case_id', ashasOnboarding()->getKey())->where('type', 'step_acted')->latest('id')->first();
        $said = collect((new CaseHistory)->stepByStep(ashasOnboarding()->fresh()))->firstWhere('sequence', 2)['said'];

        expect($answered->payload['answered_by'])->toEqual([
            'name' => 'Asha Verma',
            'email' => null,
            'sent_on_whatsapp_by' => 'Anjali Rao',
            'phone' => '+919810000001',
        ])
            ->and($said)->toEndWith(', through a link Anjali Rao sent on WhatsApp.')
            ->and($said)->not->toContain('filled in with');
    });
});

it('offers a step on WhatsApp only to whoever may fill it in with them, and only with a number WhatsApp can open', function () {
    $this->seed(MeridianSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () {
        ashaStartedWithThePhone('12345');

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionVisible('fillInWithThem')
            ->assertActionHidden('sendOnWhatsApp');

        expect(fn () => (new StepLink)->sendOnWhatsApp(ashasOnboarding(), 2, whoMayHire('anjali')))
            ->toThrow(ProcessRefused::class, 'There is no phone recorded for Asha Verma that WhatsApp can open.');

        ashasPhoneBecomes('98100 00001');

        foreach (['rohit', 'deepak'] as $first) {
            expect(fn () => (new StepLink)->sendOnWhatsApp(ashasOnboarding(), 2, whoMayHire($first)))
                ->toThrow(ProcessRefused::class, '[Candidate checks their details] is not waiting to be filled in with them by you.');
        }

        expect(ashasOnboarding()->steps()->where('sequence', 2)->exists())->toBeFalse();

        Livewire::actingAs(whoMayHire('anjali'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionVisible('sendOnWhatsApp');
    });
});

it('writes their documents link into WhatsApp, and records each answer as given through a link HR sent', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    [$address, $letter] = TenantContext::run($vertex, function () {
        nehasLettersAreIssuedWithThePhone('98220 00012');

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertActionVisible('sendTheirDocumentsOnWhatsApp')
            ->callAction('sendTheirDocumentsOnWhatsApp')
            ->assertNotified('A link for Neha Deshpande is ready to send')
            // While it opens, the page says it is out, so nobody presses again and stops it.
            ->assertSee('Waiting for Neha Deshpande. Meera Joshi opened WhatsApp to send it to +919822000012');

        $first = DocumentLink::query()->sole();
        $sent = CaseEvent::query()->where('case_id', nehasExitAtVertex()->getKey())->where('type', DocumentLinks::SentEvent)->sole();

        expect($first->sent_to)->toBe('+919822000012')
            ->and($first->filled_in_by)->toBe(vertexsOwn('meera')->getKey())
            ->and($sent->actor_id)->toBe(vertexsOwn('meera')->getKey())
            ->and($sent->payload)->toEqual([
                'documents' => [IssuedDocument::RelievingLetter, IssuedDocument::ExperienceLetter, IssuedDocument::SettlementStatement],
                'sent_to' => '+919822000012',
                'sent_on_whatsapp_by' => 'Meera Joshi',
            ]);

        // Pressed again: the first link stops opening.
        [$number, $message] = whatWhatsAppOpensWith((new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('meera')));

        expect($first->fresh()->superseded_at)->not->toBeNull()
            ->and($number)->toBe('919822000012')
            ->and($message)->toStartWith("Neha Deshpande,\n\nVertex Foods has issued your relieving letter, experience letter and settlement statement.")
            ->and($message)->toContain('You can accept the settlement statement, or refuse it and say why.')
            ->and($message)->toEndWith("If it stops working, ask HR at Vertex Foods for a new one.\n");

        return [Str::of($message)->match('#\S+/documents/\S+#')->toString(), issuedOnNehasExit(IssuedDocument::RelievingLetter)];
    });

    $this->get($address)
        ->assertOk()
        ->assertSee("ask HR at {$vertex->name} for a new one.");

    $this->post($address.'/'.$letter->getKey(), ['answer' => 'received'])->assertOk();

    TenantContext::run($vertex, function () {
        $answered = CaseEvent::query()->where('case_id', nehasExitAtVertex()->getKey())->where('type', DocumentLinks::AnsweredEvent)->sole();

        expect($answered->payload['answered_by'])->toEqual([
            'name' => 'Neha Deshpande',
            'phone' => '+919822000012',
            'sent_on_whatsapp_by' => 'Meera Joshi',
        ])
            ->and(NotificationDelivery::query()->where('template_key', TemplateCatalogue::LinkToTheirDocuments)->exists())->toBeFalse();

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertSee(', through a link Meera Joshi sent on WhatsApp')
            ->assertDontSee(', filled in with');

        // Pressed again once one is answered, the message names only what still waits.
        [, $message] = whatWhatsAppOpensWith((new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('meera')));

        expect($message)->toStartWith("Neha Deshpande,\n\nVertex Foods has issued your experience letter and settlement statement.");
    });
});

it('stops saying their documents are out on WhatsApp once that link no longer opens', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithThePhone('98220 00012');
        $nehasExitPage = fn () => Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()]);

        // Issuing another document stops it, as every issue does.
        (new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('meera'));
        (new DocumentLinks)->send(nehasExitAtVertex());

        $nehasExitPage()->assertSee('Waiting for Neha Deshpande')->assertDontSee('opened WhatsApp to send it');

        // So does running out of time.
        (new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('meera'));
        $nehasExitPage()->assertSee('opened WhatsApp to send it');
        $this->travel(StepLink::LastsHours + 1)->hours();

        $nehasExitPage()->assertSee('Waiting for Neha Deshpande')->assertDontSee('opened WhatsApp to send it');
    });
});

it('offers their documents on WhatsApp only to whoever may go through them at the desk, and only with a number', function () {
    $this->seed(VertexSeeder::class);

    TenantContext::run(Tenant::query()->where('slug', VertexSeeder::Slug)->sole(), function () {
        nehasLettersAreIssuedWithThePhone(null);

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertActionVisible('goThroughTheirDocuments')
            ->assertActionHidden('sendTheirDocumentsOnWhatsApp');

        expect(fn () => (new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('meera')))
            ->toThrow(ProcessRefused::class, 'There is no phone recorded for Neha Deshpande that WhatsApp can open.');

        vertexsOwn('neha')->forceFill(['personal_phone' => '+91 98220 00012'])->save();

        // Farhan clears IT and could not have raised her exit.
        expect(fn () => (new DocumentLinks)->sendOnWhatsApp(nehasExitAtVertex(), vertexsOwn('farhan')))
            ->toThrow(ProcessRefused::class, "Neha Deshpande's documents are not waiting to be gone through with them by you.");

        expect(DocumentLink::query()->exists())->toBeFalse();

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertActionVisible('sendTheirDocumentsOnWhatsApp');
    });
});

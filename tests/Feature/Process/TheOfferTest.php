<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseStep;
use App\Models\DocumentLink;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\Office;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\Chasing;
use App\Notifications\TemplateCatalogue;
use App\Notifications\TryingAgain;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\Letter;
use App\Process\Onboarding;
use App\Process\SubjectPanel;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The approvals and the offer (module 10 step 3).
|
| Anjali starts Asha's onboarding from Meridian's approved hiring request, picking the Shimla
| office and Rakesh as the manager she will report to, and Asha checks her details through her
| link. Rakesh reviews her as her manager and approves her as the branch's line-of-business
| head, Priya verifies her as HR and issues the offer, and Asha accepts or declines it through
| a link of its own.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

it('has the manager named at the start review her, the branch head approve her, and HR verify her', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted(['reports_to' => whoMayHire('deepak')->getKey()]);
        $engine = new CaseEngine;

        expect(fn () => $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh')))->toThrow(ProcessRefused::class);

        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('deepak'));

        expect(fn () => $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('priya')))->toThrow(ProcessRefused::class);

        $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 5, 'approved', whoMayHire('priya'));

        expect(whatAshaWaitsOn())->toBe(['Issue the offer']);
    });
});

it('keeps whoever started her onboarding off every later step, sending the review up to their own manager', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted(['reports_to' => whoMayHire('rakesh')->getKey()], by: 'rakesh');
        $engine = new CaseEngine;

        expect(fn () => $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh')))
            ->toThrow(ProcessRefused::class);

        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('chandni'));

        // Rakesh is Meridian's only line-of-business head, so the approval falls to the stand-in,
        // whose card does not tell her the role is empty.
        Livewire::actingAs(whoMayHire('chandni'))->test(MyQueue::class)
            ->assertSee('one this case is about or whoever started it');

        expect(fn () => $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('rakesh')))
            ->toThrow(ProcessRefused::class);

        $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('chandni'));

        expect(fn () => $engine->decide(ashasOnboarding(), 5, 'approved', whoMayHire('rakesh')))
            ->toThrow(ProcessRefused::class);

        $engine->decide(ashasOnboarding(), 5, 'approved', whoMayHire('priya'));

        expect(fn () => $engine->decide(ashasOnboarding(), 6, 'approved', whoMayHire('rakesh'), ['annual_ctc' => 650000, 'joining_date' => '2027-01-04']))
            ->toThrow(ProcessRefused::class)
            ->and(whatAshaWaitsOn())->toBe(['Issue the offer']);
    });
});

it('lets HR send her back only to the manager, keeping the manager first answer on record and telling him why', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        $engine = new CaseEngine;
        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('rakesh'));
        $id = ashasOnboarding()->getKey();

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->call('askFor', $id, 5, 'sent_back')
            ->assertSet("sendBackTo.{$id}.5", 3);

        expect(fn () => $engine->decide(ashasOnboarding(), 5, 'sent_back', whoMayHire('priya'), [], 'The office is wrong.', 1))
            ->toThrow(ProcessRefused::class, 'sends the case back only to [Manager review]');

        $engine->decide(ashasOnboarding(), 5, 'sent_back', whoMayHire('priya'), [], 'Did you check her notice period with her last employer?', 3);

        expect(whatAshaWaitsOn())->toBe(['Manager review'])
            ->and(CaseStep::query()->where('case_id', $id)->where('sequence', 3)->pluck('outcome')->all())
            ->toBe(['approved'])
            ->and(implode("\n", mailsTo('rakesh@meridian.test')))
            ->toContain('Priya Nair sent this back: Did you check her notice period with her last employer?')
            ->not->toContain('employer?.');
    });
});

it('starts a step clock again when it comes back, so neither a disputed review nor a declined offer is late on arrival', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        $engine = new CaseEngine;
        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('rakesh'));
        $this->travel(14)->days();

        $engine->decide(ashasOnboarding(), 5, 'sent_back', whoMayHire('priya'), [], 'Check her notice period with her last employer.', 3);
        $review = (new AvailableSteps)->for(ashasOnboarding())->sole();

        expect($review->escalationOwed)->toBeFalse()
            ->and($review->availableSince->isSameMinute(now()))->toBeTrue();

        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 5, 'approved', whoMayHire('priya'));
        $this->travel(14)->days();
        priyaOffersAsha();
        ashaDeclines();
        $offer = (new AvailableSteps)->for(ashasOnboarding())->sole();

        expect($offer->step->name)->toBe('Issue the offer')
            ->and($offer->escalationOwed)->toBeFalse()
            ->and($offer->availableSince->isSameMinute(now()))->toBeTrue();
    });
});

it('counts her deadlines against the office picked, and refuses an office or a manager of another company', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();
    [$theirOffice, $theirPerson] = TenantContext::run($vertex, fn (): array => [Office::query()->value('id'), User::query()->value('id')]);

    TenantContext::run($this->meridian, function () use ($theirOffice, $theirPerson) {
        expect(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['office' => $theirOffice])))
            ->toThrow(ProcessRefused::class, 'The selected Office is invalid.')
            ->and(fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['reports_to' => $theirPerson])))
            ->toThrow(ProcessRefused::class, 'The selected Reports to is invalid.');

        (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate());

        expect(ashasOnboarding()->calendar()?->name)->toBe('Shimla office')
            ->and((new AvailableSteps)->for(ashasOnboarding())->sole()->dueAt)->not->toBeNull();
    });
});

it('issues the offer from the queue with the pay and joining date HR typed, and sends Asha a link to answer it', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        $detailsLink = theLastLinkSentTo('asha@personal.example');

        $onboarding = ashasOnboarding()->getKey();

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->assertSee('Issue the offer letter')
            ->set("answers.{$onboarding}.6", ['annual_ctc' => 700000, 'joining_date' => '2027-01-04'])
            ->call('decide', $onboarding, 6, 'approved')
            ->assertNotified("Asha Verma's offer letter was issued.");

        [$offer] = ashasOffers();
        $letter = new Letter;
        $printed = html_entity_decode(strip_tags($letter->page(
            $letter->tokensFor(ashasOnboarding()),
            Letter::starterWording(IssuedDocument::OfferLetter),
        )), ENT_QUOTES | ENT_HTML5);

        expect($offer->kind)->toBe(IssuedDocument::OfferLetter)
            ->and($offer->issued_by)->toBe(whoMayHire('priya')->getKey())
            ->and(Storage::disk($offer->disk)->get($offer->path))->toStartWith('%PDF-')
            ->and(DocumentLink::query()->count())->toBe(0)
            ->and(theLastLinkSentTo('asha@personal.example'))->not->toBe($detailsLink)
            ->and(whatAshaWaitsOn())->toBe(['Candidate answers the offer'])
            ->and($printed)
            ->toContain('Dear Asha Verma,')
            ->toContain('the position of Operations Officer')
            ->toContain('based at our Shimla office and will report to Rakesh Menon.')
            ->toContain('Your annual pay will be ₹7,00,000.')
            ->toContain('join us on 4 January 2027.');
    });
});

it('shows her onboarding page with the request facts and her offer waiting on her, and no documents link to send', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        [$priya, $deepak, $anjali, $puneHead] = [whoMayHire('priya'), whoMayHire('deepak'), whoMayHire('anjali'), whoMayHire('rohit')];
        $offer = onMeridiansSite('issued-documents/'.ashasOffers()[0]->getKey());

        expect((new SubjectPanel)->of(ashasOnboarding())['facts'])
            ->toHaveKeys(['Personal email', 'Which part of the company', 'How many positions', 'Annual CTC offered']);

        Livewire::actingAs($priya)->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertSee('Waiting for Asha Verma')
            ->assertActionHidden('sendAFreshLink')
            ->assertActionVisible('chase');

        // An HR head over Pune may open the onboarding's page, and see the money in Pune, but not
        // the Shimla candidate's pay, which only whoever started it or may see the money over
        // Shimla opens.
        Role::query()->where('key', 'hr_head')->sole()
            ->assignments()->create([
                'user_id' => $puneHead->getKey(),
                'org_unit_id' => OrgUnit::query()->where('name', 'Pune branch')->sole()->getKey(),
                'includes_descendants' => false,
            ]);

        expect($puneHead->can('view', ashasOnboarding()))->toBeTrue();

        expect($this->actingAs($priya)->get($offer)->assertOk()->headers->get('content-disposition'))
            ->toContain('Offer letter, Asha Verma.pdf');

        $this->actingAs($deepak)->get($offer)->assertNotFound();
        $this->actingAs($puneHead)->get($offer)->assertNotFound();
        $this->actingAs($anjali)->get($offer)->assertOk();
    });
});

it('opens her offer only through her own link, for no open, and nothing through her finished one', function () {
    [$finished, $token] = TenantContext::run($this->meridian, function (): array {
        ashaIsStarted();
        $finished = theLastLinkSentTo('asha@personal.example');
        ashaIsApproved();
        priyaOffersAsha();

        return [$finished, theLastLinkSentTo('asha@personal.example')];
    });

    $offer = TenantContext::run($this->meridian, fn (): IssuedDocument => ashasOffers()[0]);
    $opened = $this->get(onMeridiansSite("step/{$token}/document"))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($opened->streamedContent())->toBe(Storage::disk($offer->disk)->get($offer->path));

    TenantContext::run($this->meridian, fn () => expect(
        CaseStep::query()->where('sequence', 7)->whereNull('superseded_at')->sole()->external_assignee['opens'] ?? 0
    )->toBe(0));

    $this->get(onMeridiansSite("step/{$finished}/document"))->assertForbidden();
    $this->get(onMeridiansSite('step/'.str_repeat('a', 48).'/document'))->assertForbidden();

    $this->get(onMeridiansSite("step/{$token}"))->assertOk()
        ->assertSee('Open your offer letter (PDF)')
        ->assertSeeHtml('>Accept</button>')
        ->assertSeeHtml('>Decline</button>');
});

it('takes a decline only with a reason of ten characters, back to HR, keeping the position and the offer declined', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        $token = theLastLinkSentTo('asha@personal.example');

        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->set('reason', '  Too low.   ')
            ->call('answer', 'sent_back')
            ->assertHasErrors('reason');

        expect(fn () => (new CaseEngine)->decideThroughALink($token, 'sent_back', [], '  Too low.   '))
            ->toThrow(ProcessRefused::class, 'at least 10 characters')
            ->and(fn () => (new CaseEngine)->decideThroughALink($token, 'held', [], 'Waiting on another offer.'))
            ->toThrow(ProcessRefused::class)
            ->and(whatAshaWaitsOn())->toBe(['Candidate answers the offer']);

        ashaDeclines('I was hoping for seven lakh a year.');

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->assertSee('about Asha Verma')
            ->assertSee('Asha Verma declined: I was hoping for seven lakh a year.');

        [$offer] = ashasOffers();

        expect($offer->answer)->toBe('declined')
            ->and($offer->reason)->toBe('I was hoping for seven lakh a year.')
            ->and((new Onboarding)->startedFrom(theApprovedRequest()))->toBe(1)
            ->and(whatAshaWaitsOn())->toBe(['Issue the offer']);
    });
});

it('tells Asha her offer letter is ready, and tells HR and whoever started it that she declined it and why', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();

        expect(last(mailsTo('asha@personal.example')))
            ->toContain('Meridian Logistics — Your offer letter')
            ->toContain('Meridian Logistics has sent you your offer letter to accept or decline.');

        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])
            ->assertSee('Your offer letter')
            ->assertDontSee('Candidate answers the offer');

        // A link that could not go is listed under the subject it would have gone out with.
        (new TryingAgain)->couldNotSendTheLink((new AvailableSteps)->for(ashasOnboarding())->sole(), 'No address.');

        expect(NotificationDelivery::query()->where('template_key', TemplateCatalogue::LinkToAnswerAStep)
            ->where('status', NotificationDelivery::Undelivered)->sole()->subject)->toBe('Meridian Logistics — Your offer letter');

        ashaDeclines('I was hoping for seven lakh a year.');

        expect(last(mailsTo('anjali@meridian.test')))
            ->toContain('The offer letter was declined ("I was hoping for seven lakh a year.")')
            ->toContain('was declined ("I was hoping for seven lakh a year.") by Asha Verma.')
            ->and(last(mailsTo('priya@meridian.test')))
            ->toContain('Issue the offer is waiting on you')
            ->toContain('Asha Verma declined the offer letter: I was hoping for seven lakh a year.');
    });
});

it('issues a revised offer beside the declined one, sends a fresh link to it, and Asha accepts it', function () {
    [$declinedThrough, $token] = TenantContext::run($this->meridian, function (): array {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        $declinedThrough = theLastLinkSentTo('asha@personal.example');
        ashaDeclines();

        priyaOffersAsha(700000, '2027-01-11');

        return [$declinedThrough, theLastLinkSentTo('asha@personal.example')];
    });

    $revised = TenantContext::run($this->meridian, fn (): IssuedDocument => ashasOffers()[1]);

    expect($token)->not->toBe($declinedThrough)
        ->and($this->get(onMeridiansSite("step/{$token}/document"))->assertOk()->streamedContent())
        ->toBe(Storage::disk($revised->disk)->get($revised->path));

    TenantContext::run($this->meridian, function () use ($token) {
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->call('answer', 'approved')
            ->assertHasNoErrors();

        $onboarding = ashasOnboarding();
        $answered = collect((new CaseHistory)->stepByStep($onboarding))->firstWhere('sequence', 7);

        expect(collect(ashasOffers())->pluck('answer')->all())->toBe(['declined', 'accepted'])
            ->and($onboarding->answersSoFar())->toMatchArray(['annual_ctc' => 700000, 'joining_date' => '2027-01-11'])
            ->and($answered['said'])->toStartWith('Accepted')
            ->and(implode(' ', $answered['earlier']))->toContain('Declined');
    });
});

it('frees the position when HR turns her down after she declines', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        ashaDeclines();

        (new CaseEngine)->decide(ashasOnboarding(), 6, 'rejected', whoMayHire('priya'), [], 'She has taken another offer.');

        expect((new Onboarding)->startedFrom(theApprovedRequest()))->toBe(0)
            ->and(ashasOnboarding()->state)->not->toBe(ProcessCase::Open);
    });
});

it('refuses at the database an offer declined in under ten characters, or answered as a letter is', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        $offer = ashasOffers()[0];

        expect(fn () => DB::transaction(fn () => $offer->fresh()->forceFill(['answer' => 'declined', 'reason' => 'Too low.', 'answered_at' => now()])->save()))
            ->toThrow(QueryException::class, 'issued_documents_answer_fits_the_kind')
            ->and(fn () => DB::transaction(fn () => $offer->fresh()->forceFill(['answer' => 'received', 'answered_at' => now()])->save()))
            ->toThrow(QueryException::class, 'issued_documents_answer_fits_the_kind');
    });
});

it('sends Asha a fresh link as her answer runs late, once at each reminder', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();

        $linksSent = fn (): int => NotificationDelivery::query()->where('step_sequence', 7)
            ->where('template_key', TemplateCatalogue::LinkToAnswerAStep)->count();
        $reminders = fn (): int => (new AvailableSteps)->for(ashasOnboarding())->sole()->nudgesOwed;
        $chase = fn () => collect((new Chasing)->owed())->each(fn (Closure $send) => $send());

        $chase();
        expect($linksSent())->toBe(1);

        // An hour at a time, for at most a month, so a step that never falls due fails here.
        $untilReminder = function (int $owed) use ($reminders): void {
            for ($hours = 0; $reminders() < $owed && $hours < 24 * 30; $hours++) {
                $this->travel(1)->hour();
            }

            expect($reminders())->toBe($owed);
        };

        $untilReminder(1);

        $before = theLastLinkSentTo('asha@personal.example');
        $chase();
        $chase();

        expect($linksSent())->toBe(2)
            ->and(theLastLinkSentTo('asha@personal.example'))->not->toBe($before);

        $untilReminder(2);

        $chase();

        expect($linksSent())->toBe(3);
    });
});

it('lets HR chase Asha by name with a fresh link, once a day', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        $before = theLastLinkSentTo('asha@personal.example');
        $chasing = new Chasing;

        expect($chasing->namesToChase((new AvailableSteps)->for(ashasOnboarding())->sole(), whoMayHire('priya')))->toBe(['Asha Verma'])
            ->and($chasing->byHand(ashasOnboarding(), 7, whoMayHire('priya')))->toBe(['Asha Verma'])
            ->and(theLastLinkSentTo('asha@personal.example'))->not->toBe($before)
            ->and(fn () => $chasing->byHand(ashasOnboarding(), 7, whoMayHire('rakesh')))->toThrow(ProcessRefused::class);
    });
});

it('asks her again when an accepted offer goes back to be corrected, and never sends the case back to her answer', function () {
    TenantContext::run($this->meridian, function () {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 8)->sole()->update(['allowed_outcomes' => ['approved', 'sent_back']]);
        $draft->fresh()->publish();

        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();
        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();

        $engine = new CaseEngine;
        $waiting = (new AvailableSteps)->for(ashasOnboarding())->sole();

        expect($engine->whereItCanGoBackTo($waiting)->pluck('sequence')->all())->toBe([1, 2, 3, 4, 5, 6])
            ->and(fn () => $engine->decide(ashasOnboarding(), 8, 'sent_back', whoMayHire('priya'), reason: 'The pay is wrong.', sendBackTo: 7))
            ->toThrow(ProcessRefused::class, 'has no offer letter waiting for an answer');

        $engine->decide(ashasOnboarding(), 8, 'sent_back', whoMayHire('priya'), reason: 'The pay is wrong.', sendBackTo: 6);
        expect(whatAshaWaitsOn())->toBe(['Issue the offer']);

        // The corrected offer waits on Asha, and what she accepted before stays on record.
        priyaOffersAsha(pay: 700000);
        expect(whatAshaWaitsOn())->toBe(['Candidate answers the offer']);

        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();

        expect(array_map(fn (IssuedDocument $offer): ?string => $offer->answer, ashasOffers()))->toBe(['accepted', 'accepted'])
            ->and(whatAshaWaitsOn())->toBe(['Issue the appointment letter']);
    });
});

it('tells her she may only accept an offer whose step offers no decline', function () {
    TenantContext::run($this->meridian, function () {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 7)->sole()->update(['allowed_outcomes' => ['approved']]);
        $draft->fresh()->publish();

        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha();

        expect(last(mailsTo('asha@personal.example')))->toContain('has sent you your offer letter to accept.');
    });
});

it('refuses to publish an offer step that could never be answered, or a send-back that could never go', function (Closure $breakIt, string $said) {
    TenantContext::run($this->meridian, function () use ($breakIt, $said) {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $breakIt($draft);

        expect(fn () => $draft->fresh()->publish())->toThrow(ProcessRefused::class, $said);
    });
})->with([
    'answered by an employee' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 7)->sole()
            ->update(['participant_kind' => 'internal', 'assignee_rule' => ['kind' => 'role_global', 'role' => 'hr_head']]),
        'which only a step answered through a link can do',
    ],
    'with no offer issued before it' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 6)->sole()->update(['on_complete' => []]),
        'no step before it issues one',
    ],
    'issued only in some cases, and asked about in all' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 6)->sole()
            ->update(['open_conditions' => [[['source' => 'payload', 'field' => 'last_name', 'operator' => 'is_set']]]]),
        'opens only in some cases',
    ],
    'offering to turn it down' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 7)->sole()
            ->update(['allowed_outcomes' => ['approved', 'sent_back', 'rejected']]),
        'offers only accepting it',
    ],
    'a link sending back with nothing to decline' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 2)->sole()
            ->update(['allowed_outcomes' => ['approved', 'sent_back']]),
        'only by declining a document it shows',
    ],
    'answering a letter only the documents link answers' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 7)->sole()
            ->update(['on_complete' => [['answer' => IssuedDocument::RelievingLetter]]]),
        'the offer letter is the only document a step can answer',
    ],
    'answering a document nobody knows' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 7)->sole()
            ->update(['on_complete' => [['answer' => 'offer']]]),
        'answers a document other than the offer letter',
    ],
    'HR sending back to a step after it' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 5)->sole()
            ->update(['on_complete' => [['send_back_to' => 6]]]),
        'sends a case back to step 6, which does not run before it',
    ],
    'the offer answer naming its own step to send a decline to' => [
        fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 7)->sole()
            ->update(['on_complete' => [['answer' => IssuedDocument::OfferLetter], ['send_back_to' => 5]]]),
        'a decline always goes back to the step that issued the document',
    ],
]);

it('publishes an offer issued only in some cases, where it can still always be answered', function (Closure $change) {
    TenantContext::run($this->meridian, function () use ($change) {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $onlyIf = ['open_conditions' => [[['source' => 'payload', 'field' => 'last_name', 'operator' => 'is_set']]]];
        $draft->steps()->where('sequence', 6)->sole()->update($onlyIf);
        $change($draft, $onlyIf);
        $draft->fresh()->publish();

        expect($draft->fresh()->status)->toBe(ProcessTemplate::Published);
    });
})->with([
    'its answer asked for in the same ones' => [fn (ProcessTemplate $draft, array $onlyIf) => $draft->steps()->where('sequence', 7)->sole()->update($onlyIf)],
    'another step issuing it too' => [fn (ProcessTemplate $draft) => $draft->steps()->where('sequence', 5)->sole()
        ->update(['on_complete' => [['send_back_to' => 3], ['issue' => IssuedDocument::OfferLetter]]])],
]);

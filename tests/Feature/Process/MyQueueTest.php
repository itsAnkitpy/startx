<?php

use App\Filament\Pages\MyQueue;
use App\Models\CaseStep;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Livewire\Livewire;

/*
| The first screen: what is waiting on the person signed in.
|
| These run against the demo company exactly as it is seeded, so they check the thing
| Ankit will actually open rather than a fixture built to suit them. If the seeder stops
| producing a company worth looking at, these fail.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** Somebody from the demo company, by first name. */
function atMeridianCalled(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/**
 * The names of the steps waiting on somebody, as the screen would list them.
 *
 * A hiring request is about a vacancy rather than a person, so it is listed by the
 * process it runs on.
 */
function waitingOnThem(User $person): array
{
    return (new AvailableSteps)->waitingOn($person)
        ->map(fn ($waiting) => $waiting->step->name.' — '
            .($waiting->case->subject?->name ?? $waiting->case->template->name))
        ->sort()->values()->all();
}

/**
 * One of the demo's two hiring requests, told apart by the salary on it — one under the
 * client's threshold and one over it.
 */
function theHiringRequestCosting(int $annualCtc): ProcessCase
{
    return ProcessCase::query()
        ->whereRelation('template', 'key', 'hiring_request')
        ->get()
        ->sole(fn (ProcessCase $case): bool => (int) ($case->answersSoFar()['annual_ctc'] ?? 0) === $annualCtc);
}

/**
 * Whether one named step of one named case is waiting on somebody.
 *
 * The demo seeds two hiring requests and both sit at the branch approval, so looking for
 * that step's name in a person's list passes on the other request whatever happened to
 * this one — a check that cannot fail.
 */
function isWaitingOnThemAt(ProcessCase $case, int $sequence, User $person): bool
{
    return (new AvailableSteps)->waitingOn($person)
        ->contains(fn ($waiting): bool => (int) $waiting->case->getKey() === (int) $case->getKey()
            && (int) $waiting->step->sequence === $sequence);
}

it('seeds a company worth looking at', function () {
    TenantContext::run($this->meridian, function () {
        expect(User::query()->count())->toBe(6)
            // Three exits their managers have accepted and nobody has cleared; Rakesh's,
            // which everybody who works here has already cleared and which now waits on
            // Rakesh himself through a link; Priya's, which runs on the process built with
            // the mistake publishing now refuses; and the two hiring requests, one under
            // the salary threshold and one over it.
            ->and(ProcessCase::query()->whereNull('closed_at')->count())->toBe(7);

        // Only the managers' approvals have been given on those, so not one of their waiting
        // clearances has a row anywhere — bar the link each leaver was sent, which is a row
        // because it is a link. That is the whole point of the lists below.
        $untouched = ProcessCase::query()
            ->whereRelation('subject', 'first_name', '!=', 'Rakesh')
            ->pluck('id');

        expect(CaseStep::query()->whereIn('case_id', $untouched)
            ->where('sequence', '!=', 1)->whereNull('external_assignee')->count())->toBe(0);
    });
});

it('shows each person only the steps that are theirs', function () {
    TenantContext::run($this->meridian, function () {
        // Rakesh holds HR head over Shimla, so the two Shimla exits are his. Rohit's is
        // in Pune and his grant does not reach it. He also holds line-of-business head
        // over Shimla, which is where both hiring requests say the vacancy is — and those
        // two reached him from their own answers rather than from anybody's job row.
        expect(waitingOnThem(atMeridianCalled('rakesh')))
            ->toBe([
                'HR clearance — Anjali Rao',
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
                'Line-of-business approval — Hiring request',
            ]);

        // Priya shares that role over the same branch, so she sees the same two — and both
        // hiring approvals as well, which are not hers at all: the demo seeds Rakesh away
        // for a fortnight with Priya holding his hiring approvals, and a cover adds her to
        // the people a step belongs to without taking him off it. Remove that cover and
        // the last two lines go.
        expect(waitingOnThem(atMeridianCalled('priya')))
            ->toBe([
                'HR clearance — Anjali Rao',
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
                'Line-of-business approval — Hiring request',
            ]);

        // Nobody holds HR head over Pune, so Rohit's clearance falls to the stand-in the
        // client named. Anjali's is there for a different reason — it is five days past a
        // two-day deadline, and a late step widens to the HR director without ever leaving
        // the two people it already belonged to. Every finance clearance is genuinely
        // hers, and runs beside HR's rather than after it; Priya's is on the exit built
        // with the mistake.
        expect(waitingOnThem(atMeridianCalled('chandni')))
            ->toBe([
                'Finance clearance — Anjali Rao',
                'Finance clearance — Deepak Iyer',
                'Finance clearance — Priya Nair',
                'Finance clearance — Rohit Menon',
                'HR clearance — Anjali Rao',
                'HR clearance — Rohit Menon',
            ]);

        // Deepak holds nothing, and his own exit can never be his own to clear.
        expect(waitingOnThem(atMeridianCalled('deepak')))->toBe([]);
    });
});

it('takes a shared step out of the other person\'s list once somebody picks it up', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $priya = atMeridianCalled('priya');
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('pickUp', $anjalisExit->getKey(), 2)
            ->assertOk();

        expect(waitingOnThem($rakesh))
            ->toBe([
                'HR clearance — Anjali Rao',
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
                'Line-of-business approval — Hiring request',
            ])
            // The two hiring approvals stay with Priya throughout, because she is covering
            // Rakesh on them rather than sharing them with him.
            ->and(waitingOnThem($priya))->toBe([
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
                'Line-of-business approval — Hiring request',
            ]);
    });
});

it('lets the holder decide a step, and takes it off everybody else it was waiting on', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $chandni = atMeridianCalled('chandni');
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        // HR's clearance asks whether the ID card came back, and it is a required
        // question, so a decision without it is refused on the server.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->set("answers.{$anjalisExit->getKey()}.2.id_card_returned", '1')
            ->call('decide', $anjalisExit->getKey(), 2, 'approved')
            ->assertHasNoErrors()
            ->assertOk();

        // Gone from Rakesh's list, and from Chandni's, where it had arrived because it was
        // late. Her finance clearance on the same exit stays: it runs beside HR's, and HR's
        // final check waits for both.
        expect(waitingOnThem($rakesh))
            ->toBe([
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
                'Line-of-business approval — Hiring request',
            ])
            ->and(waitingOnThem($chandni))
            ->toBe([
                'Finance clearance — Anjali Rao',
                'Finance clearance — Deepak Iyer',
                'Finance clearance — Priya Nair',
                'Finance clearance — Rohit Menon',
                'HR clearance — Rohit Menon',
            ]);
    });
});

it('refuses a step that is not yours, in words', function () {
    TenantContext::run($this->meridian, function () {
        $deepak = atMeridianCalled('deepak');
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        // Deepak can reach the page but the clearance is not his, and the engine says so
        // rather than the screen quietly doing nothing.
        //
        // Nothing is asserted about the form on purpose: a step that is not his is never
        // checked against its questions at all, because somebody with no business at a
        // step has no business being told what it asks. So this refusal is the ownership
        // one and not a required question he was never shown.
        Livewire::actingAs($deepak)->test(MyQueue::class)
            ->call('decide', $anjalisExit->getKey(), 2, 'approved')
            ->assertHasNoErrors()
            ->assertOk();

        expect(CaseStep::query()->where('case_id', $anjalisExit->getKey())->where('sequence', 2)->count())->toBe(0);
    });
});

it('loads for somebody with nothing waiting on them', function () {
    TenantContext::run($this->meridian, function () {
        Livewire::actingAs(atMeridianCalled('deepak'))->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Nothing is waiting on you.');
    });
});

it('says on the card whose approval it is when somebody is covering', function () {
    TenantContext::run($this->meridian, function () {
        // The demo seeds Rakesh away for a fortnight with Priya holding his hiring
        // approvals. Both of them look exactly like her own work on the card, and
        // approving one believing it was hers is the decision nobody can unpick.
        Livewire::actingAs(atMeridianCalled('priya'))->test(MyQueue::class)
            ->assertOk()
            // Without the apostrophe: Livewire escapes what it is given and the words
            // sitting in the template are not escaped, so the two never match on one.
            ->assertSee('This is Rakesh Menon')
            ->assertSee('covering for Rakesh Menon while they are away');
    });
});

it('leaves a card unmarked when the step is genuinely that person\'s own', function () {
    TenantContext::run($this->meridian, function () {
        // Rakesh sees the same two hiring approvals, because a cover adds Priya without
        // taking him off them. They are his, so nothing on his cards says otherwise.
        Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Line-of-business approval')
            ->assertDontSee('covering for');
    });
});

it('marks a step that has blown its deadline', function () {
    TenantContext::run($this->meridian, function () {
        // Anjali's exit was opened five days ago against a two-day target, so its
        // clearance is past due and the screen has to say so.
        $overdue = (new AvailableSteps)->waitingOn(atMeridianCalled('rakesh'))
            ->firstWhere(fn ($waiting) => $waiting->case->subject?->first_name === 'Anjali');

        expect($overdue->escalationOwed)->toBeTrue();

        Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Past its deadline');
    });
});

it('says on the card when a step arrived only because it is overdue', function () {
    TenantContext::run($this->meridian, function () {
        // Anjali's clearance is five days past a two-day target, so it widens to Chandni
        // as HR director. Her card has to say it arrived that way, or it reads as work
        // that has been moved onto her and off the two people who still hold it.
        Livewire::actingAs(atMeridianCalled('chandni'))->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Anjali Rao')
            ->assertSee('This came to you because it is past its deadline');

        // Rakesh holds the same overdue clearance in his own right, and his card carries
        // no such line. A marker on every card would be worth nothing.
        Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Anjali Rao')
            ->assertDontSee('This came to you because it is past its deadline');
    });
});

it('opens at its own address for a signed-in employee', function () {
    // The whole way in, exactly as Ankit will: the client company's own subdomain puts
    // Meridian in scope, and the panel serves the page rather than a wrong-address or a
    // refused screen.
    $rakesh = TenantContext::run($this->meridian, fn () => atMeridianCalled('rakesh'));

    $this->actingAs($rakesh)
        ->get('http://'.MeridianSeeder::Slug.'.'.config('tenancy.central_domain').'/admin/my-queue')
        ->assertOk()
        ->assertSee('HR clearance')
        ->assertSee('Anjali Rao')
        // And the hiring approvals beside them, drawn through the whole page rather than
        // through the component on its own.
        ->assertSee('Line-of-business approval')
        ->assertSee('What this request is for')
        ->assertSee('Shimla branch');
});

it('says on the card when a step only reached somebody because nobody holds the role', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $chandni = atMeridianCalled('chandni');
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        // The finance clearances in her list are genuinely Chandni's job, beside Rohit's HR
        // clearance, which only reached her because Pune has no HR head.
        Livewire::actingAs($chandni)->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Finance clearance')
            ->assertSee('Rohit Menon')
            ->assertSee('Nobody holds the role this step asked for');

        // Rakesh's two clearances are genuinely his, so his page carries no warning at
        // all. A marker that showed on every card would be worth nothing.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->assertOk()
            ->assertSee('HR clearance')
            ->assertDontSee('Nobody holds the role this step asked for');

        $rohitsExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Rohit')->sole();
        $anjalis = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        // The warning is on Rohit's clearance and not on the finance one. A marker that
        // appeared on every card would say nothing at all.
        expect((new MyQueue)->heldByNobody((new AvailableSteps)->waitingOn($chandni)))
            ->toBe([$rohitsExit->getKey().':2'])
            ->not->toContain($anjalis->getKey().':3');
    });
});

it('leaves the card unmarked once somebody actually holds the role', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atMeridianCalled('chandni');

        // Rohit's clearance is warned while Pune has no HR head.
        expect((new MyQueue)->heldByNobody((new AvailableSteps)->waitingOn($chandni)))->toHaveCount(1);

        // Appointing Priya over Pune is the real fix, and it takes the step off Chandni
        // entirely rather than merely removing the warning.
        Role::query()->where('key', 'hr_head')->sole()->assignments()->create([
            'user_id' => atMeridianCalled('priya')->getKey(),
            'org_unit_id' => OrgUnit::query()->where('name', 'Pune branch')->sole()->getKey(),
            'includes_descendants' => false,
        ]);

        // Rohit's clearance leaves her list the moment Pune has its own HR head. Anjali's
        // stays, for the unrelated reason that it is overdue and escalates to her.
        expect(waitingOnThem($chandni))
            ->toBe([
                'Finance clearance — Anjali Rao',
                'Finance clearance — Deepak Iyer',
                'Finance clearance — Priya Nair',
                'Finance clearance — Rohit Menon',
                'HR clearance — Anjali Rao',
            ])
            ->and(waitingOnThem(atMeridianCalled('priya')))
            ->toContain('HR clearance — Rohit Menon');
    });
});

/*
| Sending a request back, and holding a step — the two outcomes the engine has always had
| and no screen could reach, because both need words typed into a box that did not exist.
*/

it('sends a request back to the person who raised it, with their answers still in the boxes', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $anjali = atMeridianCalled('anjali');
        $expensive = theHiringRequestCosting(2400000);

        // Nobody reads a list here: the branch approval has exactly one place to send it,
        // which is back to Anjali, so Rakesh types why and presses the button.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('askFor', $expensive->getKey(), 2, 'sent_back')
            ->assertDontSee('Which step it goes back to')
            ->set("reasons.{$expensive->getKey()}.2", 'Above the band for a branch manager.')
            ->call('decide', $expensive->getKey(), 2, 'sent_back')
            ->assertHasNoErrors()
            ->assertOk();

        // Off his list, and back on hers at the step she filled in.
        expect(waitingOnThem($rakesh))
            ->toBe([
                'HR clearance — Anjali Rao',
                'HR clearance — Deepak Iyer',
                'Line-of-business approval — Hiring request',
            ])
            ->and(waitingOnThem($anjali))->toBe(['Raise request — Hiring request']);

        // Her answers are in the boxes rather than an empty form, which is the whole
        // difference between sending a request back and rejecting it.
        // And Rakesh's words are on the card she has to correct, not only in the case's
        // history — which is the whole reason he was made to type them.
        $hers = Livewire::actingAs($anjali)->test(MyQueue::class)
            ->assertOk()
            ->assertSee('Rakesh Menon sent this back: Above the band for a branch manager.');

        expect($hers->get('answers')[$expensive->getKey()][1]['annual_ctc'])->toEqual(2400000);

        // She corrects the figure and sends it on. Under the threshold now, so the
        // director is never asked and it is Rakesh's again.
        $hers->set("answers.{$expensive->getKey()}.1.annual_ctc", 900000)
            ->call('decide', $expensive->getKey(), 1, 'approved')
            ->assertHasNoErrors();

        // Named by the case rather than by the step's name: the demo seeds two hiring
        // requests and both sit at this approval, so a check that only looks for the name
        // passes on the other one and cannot fail.
        expect(waitingOnThem($anjali))->toBe([])
            ->and(isWaitingOnThemAt($expensive, 2, $rakesh))->toBeTrue();
    });
});

it('keeps the answers in the boxes once a step sent back is picked up and the page opened again', function () {
    TenantContext::run($this->meridian, function () {
        $anjali = atMeridianCalled('anjali');
        $expensive = theHiringRequestCosting(2400000);

        (new CaseEngine)->decide($expensive, 2, 'sent_back', atMeridianCalled('rakesh'), [], 'Above the band for a branch manager.', 1);

        Livewire::actingAs($anjali)->test(MyQueue::class)
            ->call('pickUp', $expensive->getKey(), 1)
            ->assertHasNoErrors();

        // Picking it up adds an empty row for the step. Read from that, her request came back
        // blank and she typed it all again (the code review of 22 November 2026).
        expect(Livewire::actingAs($anjali)->test(MyQueue::class)->get('answers')[$expensive->getKey()][1]['annual_ctc'] ?? null)
            ->toEqual(2400000);
    });
});

it('shows a step that comes round again after a send-back as nobody\'s yet, on the card and in the filters', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $expensive = theHiringRequestCosting(2400000);
        $herFirstAnswers = (array) $expensive->liveSteps()->where('sequence', 1)->sole()->payload;

        $engine = new CaseEngine;
        $engine->decide($expensive, 2, 'sent_back', $rakesh, [], 'Above the band for a branch manager.', 1);
        $engine->decide($expensive->fresh(), 1, 'approved', atMeridianCalled('anjali'), ['annual_ctc' => 900000] + $herFirstAnswers);

        // His name stays on the row he sent it back from, but nobody has it now, so anybody it
        // belongs to may pick it up, him included. Read as his, his card said he had picked it
        // up while the filter for that left it out (the code review of 22 November 2026).
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->assertDontSee('You picked this up')
            ->assertSee("pickUp({$expensive->getKey()}, 2)", escape: false)
            ->filterTable('state', 'untouched')
            ->assertSee("pickUp({$expensive->getKey()}, 2)", escape: false)
            ->filterTable('state', 'yours')
            ->assertDontSee("pickUp({$expensive->getKey()}, 2)", escape: false);
    });
});

it('will not send a request back with nothing typed in the box', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $expensive = theHiringRequestCosting(2400000);

        // Refused under the box it belongs to rather than as a sentence across the top of
        // the page, and the request has not moved.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('askFor', $expensive->getKey(), 2, 'sent_back')
            ->call('decide', $expensive->getKey(), 2, 'sent_back')
            ->assertHasErrors("reasons.{$expensive->getKey()}.2");

        expect(CaseStep::query()->where('case_id', $expensive->getKey())->where('sequence', 2)->count())->toBe(0)
            ->and(isWaitingOnThemAt($expensive, 2, $rakesh))->toBeTrue();
    });
});

it('asks which step a request goes back to only where there is a choice', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $chandni = atMeridianCalled('chandni');
        $expensive = theHiringRequestCosting(2400000);

        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('decide', $expensive->getKey(), 2, 'approved')
            ->assertHasNoErrors();

        // The director's approval has two places it could go — back to Anjali, or back to
        // the branch approval underneath it — so she is asked, and Rakesh never was.
        Livewire::actingAs($chandni)->test(MyQueue::class)
            ->call('askFor', $expensive->getKey(), 3, 'sent_back')
            ->assertSee('Which step it goes back to')
            ->assertSee('Raise request')
            ->assertSee('Line-of-business approval');
    });
});

it('holds a clearance with a reason, and drops a figure the later answer hides', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atMeridianCalled('chandni');
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        // The clearance cannot be answered honestly yet: the imprest card is missing and
        // twelve thousand rupees are being argued about.
        Livewire::actingAs($chandni)->test(MyQueue::class)
            ->set("answers.{$anjalisExit->getKey()}.3.imprest_card_returned", '0')
            ->set("answers.{$anjalisExit->getKey()}.3.recover_from_them", 12000)
            ->set("answers.{$anjalisExit->getKey()}.3.recovery_reason", 'imprest')
            ->call('askFor', $anjalisExit->getKey(), 3, 'held')
            ->set("reasons.{$anjalisExit->getKey()}.3", 'Waiting on the imprest card before anything is recovered.')
            ->call('decide', $anjalisExit->getKey(), 3, 'held')
            ->assertHasNoErrors()
            ->assertOk()
            // Still on her card straight after, not only once she reloads: the hold keeps the
            // step hers, and the boxes went blank under it (the walk of 22 November 2026).
            ->assertSet("answers.{$anjalisExit->getKey()}.3.recover_from_them", 12000);

        // Her own card says so when she comes back to it. A held step is still open and
        // still hers, so without this it reads as a clearance nobody has got round to —
        // and it stops offering her the state it is already in.
        Livewire::actingAs($chandni)->test(MyQueue::class)
            ->assertOk()
            ->assertSee('On hold')
            ->assertSee('Chandni Verma put this on hold: Waiting on the imprest card before anything is recovered.')
            // Read against the raw page rather than an escaped copy of it: the quotes in
            // the button's own instruction are written as they stand, so a check that
            // escaped them would look for something no page ever contains and pass
            // whether the button is there or not.
            ->assertDontSee("askFor({$anjalisExit->getKey()}, 3, 'held')", escape: false);

        $held = CaseStep::query()->where('case_id', $anjalisExit->getKey())->where('sequence', 3)->sole();

        // A hold is not a decision: it is still hers to answer, and the figure is on it.
        expect($held->outcome)->toBe('held')
            ->and($held->payload['recover_from_them'])->toEqual(12000)
            ->and(waitingOnThem($chandni))->toContain('Finance clearance — Anjali Rao');

        // The card turns up and she clears it. The figure has to go with the question that
        // asked for it — the answers on a step are what a later step's condition reads,
        // and the recovery question is not even on the form any more.
        Livewire::actingAs($chandni)->test(MyQueue::class)
            ->set("answers.{$anjalisExit->getKey()}.3.imprest_card_returned", '1')
            ->call('decide', $anjalisExit->getKey(), 3, 'approved')
            ->assertHasNoErrors();

        expect($held->fresh()->outcome)->toBe('approved')
            ->and(array_keys($held->fresh()->payload))->toBe(['imprest_card_returned']);
    });
});

it('warns whoever turns down an exit that the leaver is emailed the reason, and nobody else', function () {
    TenantContext::run($this->meridian, function () {
        $rakesh = atMeridianCalled('rakesh');
        $deepaksExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Deepak')->sole();
        $request = ProcessCase::query()->whereRelation('template', 'key', 'hiring_request')->first();

        // Deepak is sent whatever Rakesh types here, so the box says so.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('askFor', $deepaksExit->getKey(), 2, 'rejected')
            ->assertSee('Why is this being rejected?')
            ->assertSee('The person leaving is emailed this reason.');

        // A hiring request is about nobody, so there is no leaver to warn about.
        Livewire::actingAs($rakesh)->test(MyQueue::class)
            ->call('askFor', $request->getKey(), 2, 'rejected')
            ->assertSee('Why is this being rejected?')
            ->assertDontSee('The person leaving is emailed this reason.');
    });
});

/*
| Narrowing the list, and the order it comes in.
|
| Four cards is what Ankit saw when he asked for this: two exit clearances and two hiring
| approvals in one scroll with nothing to tell them apart by. These three check that the
| list can now be cut down to one kind of work, cut down to one state, and that whatever
| has blown its deadline is read first.
*/

it('narrows the queue to one kind of work', function () {
    TenantContext::run($this->meridian, function () {
        // The two still waiting on an approval; the demo's third is already approved.
        $hiringRequests = ProcessCase::query()
            ->whereRelation('template', 'key', 'hiring_request')
            ->whereNull('closed_at')
            ->pluck('id')
            ->sort()
            ->values()
            ->all();

        $screen = Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class);

        // The mixture Ankit was shown: two exits and two hiring approvals together.
        expect($screen->instance()->getTableRecords())->toHaveCount(4);

        $screen->filterTable('process', 'hiring_request');

        // Named by the case each card is for rather than by the step's name, because both
        // hiring requests sit at the same approval and a check on that name alone would
        // pass on the wrong one.
        expect(
            collect($screen->instance()->getTableRecords()->keys())
                ->map(fn (string $card): int => (int) explode(':', $card)[0])
                ->sort()
                ->values()
                ->all()
        )->toBe($hiringRequests);

        // And the exit clearances have actually gone off the screen, not merely out of
        // the list behind it. On the clearance's own name rather than on whose exit it is:
        // a hiring request asks who the new person will report to, so every colleague's
        // name is on the page whichever cards are showing.
        $screen->assertSee('Line-of-business approval')->assertDontSee('HR clearance');
    });
});

it('narrows the queue to what is past its deadline', function () {
    TenantContext::run($this->meridian, function () {
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();

        $screen = Livewire::actingAs(atMeridianCalled('chandni'))->test(MyQueue::class);

        // Six clearances. Two of them, on Anjali's exit, blew a two-working-day deadline
        // five days ago — HR's, which reached Chandni for that reason alone, and her own.
        expect($screen->instance()->getTableRecords())->toHaveCount(6);

        $screen->filterTable('state', 'late');

        expect($screen->instance()->getTableRecords()->keys()->all())
            ->toEqualCanonicalizing([$anjalisExit->getKey().':2', $anjalisExit->getKey().':3']);

        $screen->assertSee('Anjali Rao')->assertDontSee('Rohit Menon');
    });
});

it('reads the ones past their deadline first, most overdue at the top', function () {
    TenantContext::run($this->meridian, function () {
        $anjalisExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Anjali')->sole();
        $deepaksExit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Deepak')->sole();

        // Deepak's clearance is second in the list as the demo seeds it and is not late.
        // Accepted by his manager two months ago it is the worse of the two breaches, so it
        // has to lead — which is a different answer from the order the list arrives in.
        $deepaksExit->update(['opened_at' => now()->subDays(60)]);
        $deepaksExit->steps()->where('sequence', 1)->sole()->update(['acted_at' => now()->subDays(60)]);

        $shown = Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class)
            ->instance()->getTableRecords()->keys()->all();

        expect($shown[0])->toBe($deepaksExit->getKey().':2')
            ->and($shown[1])->toBe($anjalisExit->getKey().':2');

        // And the two hiring approvals, which run no clock at all because a hiring request
        // is about nobody and there is no office calendar to count one against, sit at the
        // back rather than in front of a breach on a missing date.
        expect(
            collect($shown)->skip(2)
                ->map(fn (string $card): int => (int) explode(':', $card)[0])
                ->sort()
                ->values()
                ->all()
        )->toBe(
            ProcessCase::query()->whereRelation('template', 'key', 'hiring_request')->whereNull('closed_at')
                ->pluck('id')->sort()->values()->all()
        );
    });
});

it('says a filter is hiding things rather than that nothing is waiting', function () {
    TenantContext::run($this->meridian, function () {
        $screen = Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class);

        // Four things are waiting on Rakesh and not one of them is on hold.
        expect($screen->instance()->getTableRecords())->toHaveCount(4);

        $screen->filterTable('state', 'on_hold');

        expect($screen->instance()->getTableRecords())->toHaveCount(0);

        // Telling him nothing is waiting on him is untrue while four things are, and it
        // is the sentence that sends somebody away from their own queue believing it is
        // empty. The list is empty because of what he asked for, and it has to say so.
        $screen->assertDontSee('Nothing is waiting on you.')
            ->assertSee('Nothing waiting on you matches the filter.');
    });
});

it('gives each card its step name as a heading', function () {
    TenantContext::run($this->meridian, function () {
        // Four cards, and until now the only thing telling one from the next was bold
        // text. Somebody reading this screen aloud had to listen through every question
        // on every card in order to reach the fourth. A heading is what a screen reader
        // jumps between, so this asks for the name to be one rather than to merely look
        // like one.
        $html = Livewire::actingAs(atMeridianCalled('rakesh'))->test(MyQueue::class)
            ->assertOk()
            ->html();

        expect($html)->toMatch('/<h2[^>]*>\s*Line-of-business approval\s*<\/h2>/');
    });
});

it('draws a card\'s warning as a warning rather than as another line of the card', function () {
    TenantContext::run($this->meridian, function () {
        // The sentence saying an approval is Rakesh's and Priya only has it while she
        // covers for him is the one sentence on this screen that must not be skimmed
        // past. It used to be written in an amber that sat at about three to one against
        // the white card behind it, where anything carrying text is meant to reach four
        // and a half — so the four sentences somebody most needs were the four hardest to
        // read. Filament's own callout draws them in the colour the rest of the card uses,
        // on a tint, with the sentence as its heading.
        $html = Livewire::actingAs(atMeridianCalled('priya'))->test(MyQueue::class)
            ->assertOk()
            ->html();

        expect($html)->toMatch('/fi-callout(?:(?!fi-callout).)*covering for Rakesh Menon/s');
    });
});

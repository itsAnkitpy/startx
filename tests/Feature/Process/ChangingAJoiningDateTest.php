<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\Onboarding;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| HR moving a joining date (module 12, after step 5).
|
| Asha has accepted Meridian's offer to join on Monday 1 March 2027 and holds the appointment
| letter saying so, when Priya moves her to Monday the 15th. IT and Admin, both Chandni's, have
| until two working days before she joins.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-02-01 09:00', 'Asia/Kolkata'));
    $this->seed(MeridianSeeder::class);
    Storage::fake(config('startx.documents_disk'));

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

function movesAsha(string $to, string $by = 'priya'): bool
{
    return (new CaseEngine)->changeJoiningDate(ashasOnboarding(), $to, whoMayHire($by), 'Her notice runs longer.');
}

it('moves the joining date, tells the candidate and everybody on it, and everything that reads it follows', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsAppointed('2027-03-01');
        $lettersBefore = ashasOnboarding()->issuedDocuments()->pluck('id')->all();
        Mail::mailer()->getSymfonyTransport()->flush();

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->mountAction('changeJoiningDate')
            ->assertActionDataSet(['joining_date' => '2027-03-01'])
            ->assertMountedActionModalSee(['The candidate is emailed', 'offer letter and appointment letter they already have stay as they are, so check the date on them', 'the candidate included'])
            ->setActionData(['joining_date' => '2027-03-15', 'reason' => 'Her notice runs longer.'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified(Notification::make()->success()->title('Joining date changed')
                ->body('Everybody working on it and Asha Verma have been emailed.'))
            ->assertSee('Joining date changed from 1 March 2027 to 15 March 2027 by Priya Nair on 1 February 2027.')
            ->assertSee('Why: Her notice runs longer.');

        expect(mailsTo('asha@personal.example'))->toHaveCount(1)
            ->and(mailsTo('asha@personal.example')[0])
            ->toContain('Your joining date at Meridian Logistics is now 15 March 2027')
            ->toContain('Priya Nair has changed your joining date from 1 March 2027 to 15 March 2027')
            ->toContain('Her notice runs longer.')
            // True of one sent after an earlier move too, and of one whose date HR has gone back to.
            ->toContain('Any letter we have already sent you stays as it is, so the date on it may be different.')
            ->and(mailsTo('chandni@meridian.test')[0])
            ->toContain('joining date is now 15 March 2027')
            // Two working days before Monday the 15th is the Thursday, on her own clock.
            ->toContain('"IT gets ready" is now due by 11 March 2027')
            ->and(mailsTo('anjali@meridian.test'))->toHaveCount(1)
            ->and(mailsTo('priya@meridian.test'))->toBe([])
            ->and((new AvailableSteps)->for(ashasOnboarding())->map(fn (AvailableStep $step): string => $step->dueAt->setTimezone('Asia/Kolkata')->toDateString())->all())
            ->toBe(['2027-03-11', '2027-03-11'])
            ->and(ashasOnboarding()->issuedDocuments()->pluck('id')->all())->toBe($lettersBefore);

        itAndAdminAreReady();

        $this->travelTo(CarbonImmutable::parse('2027-03-01 09:00', 'Asia/Kolkata'));
        expect(fn () => priyaCreatesAsha())->toThrow(ProcessRefused::class, "Asha Verma's account can be created from 15 March 2027");

        $this->travelTo(CarbonImmutable::parse('2027-03-15 09:00', 'Asia/Kolkata'));
        priyaCreatesAsha();

        expect(User::query()->where('work_email', 'asha@meridian.test')->sole()->currentEmployment->joining_date->toDateString())->toBe('2027-03-15')
            ->and(fn () => movesAsha('2027-03-22'))->toThrow(ProcessRefused::class);

        Livewire::test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])->assertActionHidden('changeJoiningDate');
    });
});

it('lets a newer offer win over the date HR moved, with the moved date waiting in its box', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha(joining: '2027-03-01');
        movesAsha('2027-03-15');
        ashaDeclines();

        $at = ashasOnboarding()->getKey();

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)->assertSet("answers.{$at}.6.joining_date", '2027-03-15');

        priyaOffersAsha(joining: '2027-03-22');
        expect(ashasOnboarding()->joiningDate()->toDateString())->toBe('2027-03-22');

        // And HR may move it again after that.
        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();
        movesAsha('2027-03-29');
        expect(ashasOnboarding()->joiningDate()->toDateString())->toBe('2027-03-29');
    });
});

it('keeps the moved date when a later step sends the onboarding back to its start', function () {
    TenantContext::run($this->meridian, function () {
        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 8)->sole()->update(['allowed_outcomes' => ['approved', 'sent_back']]);
        $draft->fresh()->publish();

        ashaIsStarted(['joining_date' => '2027-03-01']);
        ashaIsApproved();
        priyaOffersAsha(joining: '2027-03-01');
        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();
        movesAsha('2027-03-15');
        (new CaseEngine)->decide(ashasOnboarding(), 8, 'sent_back', whoMayHire('priya'), reason: 'Her surname is spelt wrong.', sendBackTo: 1);

        // The offer's 1 March is on a later step than the one Anjali corrects.
        $at = ashasOnboarding()->getKey();
        Livewire::actingAs(whoMayHire('anjali'))->test(MyQueue::class)
            ->assertSet("answers.{$at}.1.joining_date", '2027-03-15')
            ->set("answers.{$at}.1.last_name", 'Varma')
            ->call('decide', $at, 1, 'approved')
            ->assertHasNoErrors();

        expect(ashasOnboarding()->candidateName())->toBe('Asha Varma')
            ->and(ashasOnboarding()->joiningDate()->toDateString())->toBe('2027-03-15');
    });
});

it('asks again before an offer goes out from a queue opened before the date moved', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsStarted();
        ashaIsApproved();
        priyaOffersAsha(joining: '2027-03-01');
        ashaDeclines();

        $at = ashasOnboarding()->getKey();
        $box = "answers.{$at}.6.joining_date";
        $queue = Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)->assertSet($box, '2027-03-01');
        movesAsha('2027-03-15', by: 'anjali');

        $queue->call('decide', $at, 6, 'approved')
            ->assertHasErrors([$box => 'The joining date was changed to 15 March 2027 after you opened this page, so that is now in the box. Check it, then press again.'])
            ->assertSet($box, '2027-03-15');
        expect(ashasOffers())->toHaveCount(1);

        // Pressed again it goes out, with that date or with another Priya means.
        $queue->set($box, '2027-03-01')->call('decide', $at, 6, 'approved')->assertHasNoErrors();
        expect(ashasOffers())->toHaveCount(2)
            ->and(ashasOnboarding()->joiningDate()->toDateString())->toBe('2027-03-01');
    });
});

it('keeps it to whoever may start an onboarding, and to one with no employee yet', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsAppointed('2027-03-01');

        expect(fn () => movesAsha('2027-03-15', by: 'deepak'))
            ->toThrow(ProcessRefused::class, 'Only whoever raised its hiring request or may add people to its department can change its joining date.');

        // A company's own process may go on after its step that creates the employee.
        ashasOnboarding()->forceFill(['subject_user_id' => whoMayHire('deepak')->getKey()])->save();

        expect(fn () => movesAsha('2027-03-15'))->toThrow(ProcessRefused::class, 'already has an employee record')
            ->and(CaseEvent::query()->where('type', CaseEngine::JoiningDateChangedEvent)->exists())->toBeFalse();

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionHidden('changeJoiningDate');
    });
});

it('refuses a mistyped year, says so when nothing changed, and asks HR to tell a candidate with no email', function () {
    TenantContext::run($this->meridian, function () {
        (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => null, 'joining_date' => '2027-03-01']));

        $page = Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()]);

        $page->mountAction('changeJoiningDate')->assertMountedActionModalDontSee('the candidate included')->unmountAction();
        $page->callAction('changeJoiningDate', ['joining_date' => '9927-03-15', 'reason' => 'A slip.'])->assertHasActionErrors(['joining_date']);
        $page->setActionData(['joining_date' => '2027-03-01'])->callMountedAction()->assertNotified('Nothing changed');
        $page->callAction('changeJoiningDate', ['joining_date' => '2027-03-15', 'reason' => 'Her notice runs longer.'])
            ->assertNotified(Notification::make()->success()->title('Joining date changed')
                ->body('Everybody working on it has been emailed. Asha Verma has no personal email, so tell them the new date yourself.'));

        expect(NotificationDelivery::query()->where('template_key', TemplateCatalogue::JoiningDateMovedSubject)->exists())->toBeFalse();
    });
});

it('gives existing companies the two messages', function () {
    TenantContext::run($this->meridian, function () {
        $both = NotificationTemplate::query()->whereIn('key', [TemplateCatalogue::JoiningDateMovedSubject, TemplateCatalogue::JoiningDateMovedWorkingOnIt]);
        (clone $both)->delete();

        $migration = require database_path('migrations/2026_12_29_180000_keep_a_moved_joining_day_and_reword_the_late_email.php');
        $migration->down();
        $migration->up();

        expect($both->count())->toBe(2);
    });
});

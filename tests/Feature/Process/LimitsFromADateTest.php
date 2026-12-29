<?php

use App\Authorization\Permission;
use App\Authorization\StarterRoles;
use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\EmploymentRecord;
use App\Models\IssuedDocument;
use App\Models\NotificationDelivery;
use App\Models\NotificationTemplate;
use App\Models\Office;
use App\Models\OfficeHoliday;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\AssigneeResolver;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\DraftSteps;
use App\Process\FlatFile;
use App\Process\ProcessInWords;
use App\Process\PublishCheck;
use App\Process\StarterProcesses;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Module 12 step 5: a step's time limit counted from the joining day or the last working day.
|
| Neha leaves Nilgiri Tea, whose Coonoor office is shut at weekends and on Wednesday 25 November
| 2026. Her exit opens at nine on Monday the 16th, India's clock. Her manager approves it, and
| then IT has a limit counted from her last working day. A hiring request, which is about nobody,
| counts the working days of the office of whoever raised it.
*/

beforeEach(function () {
    $this->travelTo(atNine('2026-11-16'));

    $this->nilgiri = Tenant::factory()->create(['name' => 'Nilgiri Tea', 'slug' => 'nilgiri', 'timezone' => 'Asia/Kolkata']);

    TenantContext::run($this->nilgiri, function () {
        StarterRoles::seed();
        TemplateCatalogue::seed();
        Role::factory()->keyed('exit_team')->withPermissions([Permission::ChangeExit])->create();
        $this->coonoor = Office::factory()->named('Coonoor')->create();
        OfficeHoliday::factory()->at($this->coonoor)->on('2026-11-25', 'A Coonoor holiday')->create();
        $this->lakshmi = worksAtNilgiri('Lakshmi', 'exit_team', $this->coonoor);
    });
});

function atNine(string $day): CarbonImmutable
{
    return CarbonImmutable::parse("{$day} 09:00", 'Asia/Kolkata');
}

function worksAtNilgiri(string $first, string $role, ?Office $office, ?User $manager = null): User
{
    $person = User::factory()->holdingTheRole($role)->named("{$first} Rao")->create([
        'work_email' => strtolower($first).'@nilgiri.test', 'personal_email' => strtolower($first).'@personal.test',
    ]);
    $job = EmploymentRecord::factory()->forPerson($person);

    if ($manager !== null) {
        $job = $job->reportingTo($manager);
    }

    $office === null ? $job->create(['office_id' => null]) : $job->basedAt($office)->create();

    return $person;
}

/** An exit whose manager approves it, and whose IT clearance is due against the last working day. */
function exitDueAgainstTheLastDay(int $days, string $from = ProcessStep::BeforeTheDay): ProcessTemplate
{
    $exit = ProcessTemplate::factory()->named('exit', 'Exit')->about('employee')->create();

    ProcessStep::factory()->of($exit)->at(1, 1)->named('Manager approval')->heldByTheRoleAnywhere('exit_team')->offering('approved')->create();
    ProcessStep::factory()->of($exit)->at(2, 2)->named('IT clearance')->heldByTheRoleAnywhere('exit_team')->offering('approved', 'held', 'sent_back')
        ->dueAgainstTheDay($days, $from)->escalatingTo(['kind' => 'role_global', 'role' => 'director'])->create();
    ProcessStep::factory()->of($exit)->at(3, 3)->named('Letters')->heldByTheRoleAnywhere('exit_team')->offering('approved')->create();

    $exit->publish();

    return $exit;
}

/** Neha's exit, past her manager, so that IT's clearance is what is waiting. */
function nehaLeavesNilgiri(ProcessTemplate $exit, ?string $lastDay, ?string $approvedOn = null): ProcessCase
{
    $neha = User::query()->where('work_email', 'neha@nilgiri.test')->first() ?? worksAtNilgiri('Neha', 'employee', test()->coonoor);
    $case = (new CaseEngine)->open($exit, $neha, test()->lakshmi, $lastDay);

    if ($approvedOn !== null) {
        test()->travelTo(atNine($approvedOn));
    }

    (new CaseEngine)->decide($case, 1, 'approved', test()->lakshmi);

    return $case->fresh();
}

/** The one step this case is waiting on, as the queue and the reminders read it. */
function whatIsDue(ProcessCase $case): AvailableStep
{
    return (new AvailableSteps)->for($case->fresh())->sole();
}

/** When it falls due, on the company's own clock. */
function dueAtNilgiri(ProcessCase $case): ?string
{
    return whatIsDue($case)->dueAt?->setTimezone('Asia/Kolkata')->format('D j M Y H:i');
}

/** @return list<string> the subjects of what one person was sent, oldest first */
function subjectsTo(string $first): array
{
    return array_map(fn (string $mail): string => strtok($mail, "\n"), mailsTo("{$first}@nilgiri.test"));
}

/** A request about nobody, as a hiring request is, with one approval and raised by this person. */
function askedForAtNilgiri(User $by, array $over = []): ProcessCase
{
    $asking = ProcessTemplate::query()->where('key', 'equipment_request')->first();

    if ($asking === null) {
        $asking = ProcessTemplate::factory()->named('equipment_request', 'Equipment request')->about('none')->create();
        ProcessStep::factory()->of($asking)->at(1, 1)->named('Raise the request')->heldByTheRoleAnywhere('manager')->offering('approved')->create();
        ProcessStep::factory()->of($asking)->at(2, 2)->named('Director approval')->heldByTheRoleAnywhere('exit_team')->offering('approved', 'rejected')->dueIn(48)->create($over);
        $asking->publish();
    }

    $request = (new CaseEngine)->open($asking, by: $by);
    (new CaseEngine)->decide($request, 1, 'approved', $by);

    return $request->fresh();
}

/*
| When it is due
*/

it('is due at the end of a day counted from the last working day', function (int $days, string $from, string $lastDay, string $due) {
    TenantContext::run($this->nilgiri, function () use ($days, $from, $lastDay, $due) {
        expect(dueAtNilgiri(nehaLeavesNilgiri(exitDueAgainstTheLastDay($days, $from), $lastDay)))->toBe($due);
    });
})->with([
    'two before a Friday, past the holiday' => [2, 'before', '2026-11-27', 'Tue 24 Nov 2026 23:59'],
    'one before a Monday, past the weekend' => [1, 'before', '2026-11-30', 'Fri 27 Nov 2026 23:59'],
    'on the day itself' => [0, 'before', '2026-11-27', 'Fri 27 Nov 2026 23:59'],
    'on the day itself, a Sunday' => [0, 'before', '2026-11-29', 'Sun 29 Nov 2026 23:59'],
    'two after a Friday, past the weekend' => [2, 'after', '2026-11-27', 'Tue 1 Dec 2026 23:59'],
]);

it('has nothing due while an exit has no last working day', function () {
    TenantContext::run($this->nilgiri, function () {
        $step = whatIsDue(nehaLeavesNilgiri(exitDueAgainstTheLastDay(2), null));

        expect($step->dueAt)->toBeNull()
            ->and($step->nudgesOwed)->toBe(0)
            ->and($step->escalationOwed)->toBeFalse();
    });
});

it('reminds at a share of the working time there was from its opening to its day', function () {
    TenantContext::run($this->nilgiri, function () {
        // Fifteen hours of Monday and twenty-four of each day to Friday: 111, and half is 55 and a half.
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(0), '2026-11-20');

        foreach (['2026-11-18 16:29' => 0, '2026-11-18 16:31' => 1, '2026-11-19 20:14' => 1, '2026-11-19 20:16' => 2] as $when => $owed) {
            $this->travelTo(CarbonImmutable::parse($when, 'Asia/Kolkata'));

            expect(whatIsDue($case))->nudgesOwed->toBe($owed)->escalationOwed->toBeFalse();
        }

        $this->travelTo(atNine('2026-11-21'));
        expect(whatIsDue($case)->escalationOwed)->toBeTrue();
    });
});

it('gives a step sent back to no more time, because its day has not moved', function () {
    TenantContext::run($this->nilgiri, function () {
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(2), '2026-11-27');

        $this->travelTo(atNine('2026-11-23'));
        (new CaseEngine)->decide($case, 2, 'sent_back', $this->lakshmi, reason: 'The wrong office is on it.', sendBackTo: 1);
        (new CaseEngine)->decide($case->fresh(), 1, 'approved', $this->lakshmi);

        expect(dueAtNilgiri($case))->toBe('Tue 24 Nov 2026 23:59');
    });
});

it('tells whoever is above again when a late step was answered, sent back, and is late once more', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Chandni', 'director', $this->coonoor);
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(4), '2026-11-27');

        $this->travelTo(atNine('2026-11-23'));
        Artisan::call('steps:chase');
        (new CaseEngine)->decide($case, 2, 'sent_back', $this->lakshmi, reason: 'The wrong office is on it.', sendBackTo: 1);

        $this->travelTo(atNine('2026-11-24'));
        (new CaseEngine)->decide($case->fresh(), 1, 'approved', $this->lakshmi);
        Artisan::call('steps:chase');
        Artisan::call('steps:chase');

        expect(subjectsTo('chandni'))->toBe(array_fill(0, 2, "Out of time — IT clearance on #{$case->number}"));
    });
});

it('works out no reminders for a day years off, as a year typed wrong is, because counting there holds up every queue', function () {
    TenantContext::run($this->nilgiri, function () {
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(0), '2036-11-27');

        // Most of the way there, so both reminders would have fallen due.
        $this->travelTo(atNine('2036-06-02'));
        expect(whatIsDue($case))->nudgesOwed->toBe(0)->escalationOwed->toBeFalse()
            ->and(dueAtNilgiri($case))->toBe('Thu 27 Nov 2036 23:59');

        $this->travelTo(atNine('2036-11-28'));
        expect(whatIsDue($case)->escalationOwed)->toBeTrue();
    });
});

/*
| Opening after its day has gone
*/

it('is late at once when it opens after its day, says so in its first email, and is chased once', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Chandni', 'director', $this->coonoor);
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor);

        // Due on Friday the 20th, and her manager only gets to it on the Tuesday after.
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(4), '2026-11-27', approvedOn: '2026-11-24');
        $step = whatIsDue($case);

        expect(dueAtNilgiri($case))->toBe('Fri 20 Nov 2026 23:59')
            ->and($step->escalationOwed)->toBeTrue()
            ->and($step->nudgesOwed)->toBe(0);

        expect(mailsTo('imran@nilgiri.test'))->toHaveCount(2)
            ->and(mailsTo('imran@nilgiri.test')[1])->toContain('IT clearance')
            ->toContain('It was due by 20 November 2026, 11:59 pm, so it is already late.')
            ->not->toContain('It is due by');

        Artisan::call('steps:chase');
        Artisan::call('steps:chase');

        expect(subjectsTo('chandni'))->toBe(["Out of time — IT clearance on #{$case->number}"])
            ->and(mailsTo('imran@nilgiri.test'))->toHaveCount(2);

        // The director may answer it from now on, and one late step stops nobody's queue.
        Livewire::actingAs(User::query()->where('work_email', 'chandni@nilgiri.test')->sole())->test(MyQueue::class)
            ->assertOk()->assertSee('IT clearance')->assertSee('Past its deadline');
    });
});

it('opens inside a weekend that ends on its day with no reminder to work out', function () {
    TenantContext::run($this->nilgiri, function () {
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(0), '2026-11-22', approvedOn: '2026-11-21');

        expect(whatIsDue($case))->nudgesOwed->toBe(0)->escalationOwed->toBeFalse()
            ->and(dueAtNilgiri($case))->toBe('Sun 22 Nov 2026 23:59');

        $this->travelTo(atNine('2026-11-23'));
        expect(whatIsDue($case)->escalationOwed)->toBeTrue();
    });
});

/*
| The day moving
*/

it('moves with the last working day, and says the new day in the email, leaving the legal deadlines as they were counted', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor);
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(1), '2026-11-27');

        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, '2026-12-04', $this->lakshmi, 'She is staying a week more.');

        expect(dueAtNilgiri($case))->toBe('Thu 3 Dec 2026 23:59')
            ->and($case->fresh()->statutory_due_at->toDateString())->toBe('2026-12-08')
            ->and(last(mailsTo('imran@nilgiri.test')))
            ->toContain('Everything owed to them is now due by 8 December 2026.')
            ->toContain('"IT clearance" is now due by 3 December 2026, 11:59 pm.');
    });
});

it('says the new day in that email on the clock of whoever reads it, as every other email does', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor)->update(['timezone' => 'Europe/London']);
        worksAtNilgiri('Kiran', 'exit_team', $this->coonoor);
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(1), '2026-11-27');

        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, '2026-12-04', $this->lakshmi, 'She is staying a week more.');

        expect(last(mailsTo('imran@nilgiri.test')))->toContain('"IT clearance" is now due by 3 December 2026, 6:29 pm.')
            ->and(last(mailsTo('kiran@nilgiri.test')))->toContain('"IT clearance" is now due by 3 December 2026, 11:59 pm.');
    });
});

it('says nothing of a step in that email where its limit counts from when it opened', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor);
        $exit = ProcessTemplate::factory()->named('exit', 'Exit')->about('employee')->create();
        ProcessStep::factory()->of($exit)->at(1, 1)->named('Manager approval')->heldByTheRoleAnywhere('exit_team')->offering('approved')->create();
        ProcessStep::factory()->of($exit)->at(2, 2)->named('IT clearance')->heldByTheRoleAnywhere('exit_team')->offering('approved')->dueIn(48)->create();
        $exit->publish();
        $case = nehaLeavesNilgiri($exit, '2026-11-27');

        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, '2026-12-04', $this->lakshmi, 'She is staying a week more.');

        expect(last(mailsTo('imran@nilgiri.test')))->toContain('is now due by 8 December 2026.')->not->toContain('"IT clearance"');
    });
});

it('leaves a step with whoever above picked it up late, when the day then moves later', function () {
    TenantContext::run($this->nilgiri, function () {
        $chandni = worksAtNilgiri('Chandni', 'director', $this->coonoor);
        $uma = worksAtNilgiri('Uma', 'director', $this->coonoor);
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(0), '2026-11-20');

        $this->travelTo(atNine('2026-11-23'));
        (new CaseEngine)->claim($case, 2, $chandni);
        (new CaseEngine)->amendTheDateTheClocksCountFrom($case->fresh(), '2026-12-11', $this->lakshmi, 'She is staying three weeks more.');

        $sees = fn (User $person): int => (new AvailableSteps)->waitingOn($person)->count();
        expect(whatIsDue($case)->escalationOwed)->toBeFalse()
            ->and([$sees($chandni), $sees($uma), $sees($this->lakshmi)])->toBe([1, 0, 0])
            ->and(fn () => (new CaseEngine)->decide($case->fresh(), 2, 'approved', $uma))->toThrow(ProcessRefused::class);

        // Not a director any more, so no longer hers, as with any step.
        DB::transaction(function () use ($chandni, $case, $sees) {
            $chandni->roleAssignments()->delete();
            expect($sees($chandni->fresh()))->toBe(0)
                ->and(fn () => (new CaseEngine)->decide($case->fresh(), 2, 'approved', $chandni->fresh()))->toThrow(ProcessRefused::class);
            DB::rollBack();
            DB::beginTransaction();
        });

        (new CaseEngine)->decide($case->fresh(), 2, 'approved', $chandni->fresh());
        expect(whatIsDue($case)->step->name)->toBe('Letters');
    });
});

it('gives that sentence to a company already here, and leaves alone an email it has reworded', function (bool $reworded) {
    TenantContext::run($this->nilgiri, function () use ($reworded) {
        $email = NotificationTemplate::query()->where('key', TemplateCatalogue::LastDayMovedWorkingOnIt);
        (clone $email)->toBase()->update(['body' => 'As it was.', 'reworded' => $reworded]);

        $migration = require database_path('migrations/2026_12_28_161331_say_what_a_steps_time_limit_counts_from.php');
        $migration->down();
        $migration->up();

        expect(str_contains($email->sole()->body, '{{ case.steps_due }}'))->toBe(! $reworded);
    });
})->with(['still in our words' => false, 'reworded' => true]);

it('chases afresh for the new day after a late email or a reminder has gone, and never twice for the same one', function () {
    TenantContext::run($this->nilgiri, function () {
        worksAtNilgiri('Chandni', 'director', $this->coonoor);
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor);
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(0), '2026-11-20');
        $sent = fn (string $key): int => NotificationDelivery::query()->where('case_id', $case->getKey())->where('template_key', $key)
            ->whereRelation('recipient', 'work_email', $key === TemplateCatalogue::StepReminderHolder ? 'imran@nilgiri.test' : 'chandni@nilgiri.test')->count();
        $passOn = function (string $day): void {
            $this->travelTo(atNine($day));
            Artisan::call('steps:chase');
            Artisan::call('steps:chase');
        };

        $passOn('2026-11-20');
        expect($sent(TemplateCatalogue::StepReminderHolder))->toBe(1);
        $passOn('2026-11-21');
        expect($sent(TemplateCatalogue::StepEscalationManager))->toBe(1);

        // Moved later: not late any more, and nobody is told anything until its own reminder comes round.
        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, '2026-12-11', $this->lakshmi, 'She is staying three weeks more.');
        $passOn('2026-11-23');
        expect(whatIsDue($case)->escalationOwed)->toBeFalse()
            ->and($sent(TemplateCatalogue::StepReminderHolder))->toBe(1)
            ->and($sent(TemplateCatalogue::StepEscalationManager))->toBe(1);

        $passOn('2026-12-08');
        expect($sent(TemplateCatalogue::StepReminderHolder))->toBe(2);

        // Moved earlier, to a day already gone: late at once, and told once more.
        (new CaseEngine)->amendTheDateTheClocksCountFrom($case->fresh(), '2026-12-07', $this->lakshmi, 'She left on Monday.');
        $passOn('2026-12-08');
        $passOn('2026-12-09');
        expect($sent(TemplateCatalogue::StepReminderHolder))->toBe(2)
            ->and($sent(TemplateCatalogue::StepEscalationManager))->toBe(2);
    });
});

/*
| An onboarding, on Meridian's own
*/

it('counts IT and Admin from the joining day on the latest offer, and never sends a late candidate link again and again', function () {
    $this->seed(MeridianSeeder::class);
    Storage::fake(config('startx.documents_disk'));

    TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () {
        ashaIsStarted(['joining_date' => '2027-01-04']);
        ashaIsApproved();
        priyaOffersAsha(joining: '2027-01-11');
        ashaDeclines();
        priyaOffersAsha(joining: '2027-01-18');
        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();
        (new CaseEngine)->decide(ashasOnboarding(), 8, 'approved', whoMayHire('priya'));

        // Two working days before Monday the 18th is the Thursday.
        expect((new AvailableSteps)->for(ashasOnboarding())->map(fn (AvailableStep $step): string => $step->step->name.' '
            .$step->dueAt->setTimezone('Asia/Kolkata')->format('D j M Y'))->all())
            ->toBe(['IT gets ready Thu 14 Jan 2027', 'Admin gets ready Thu 14 Jan 2027']);
    });
});

it('gives a step nobody may answer before the day no time to lose until then', function () {
    TenantContext::run($this->nilgiri, function () {
        // The letters open on the 16th and nobody may issue them before her last day, Friday the 27th.
        $exit = ProcessTemplate::factory()->named('exit', 'Exit')->about('employee')->create();
        ProcessStep::factory()->of($exit)->at(1, 1)->named('Manager approval')->heldByTheRoleAnywhere('exit_team')->offering('approved')->create();
        ProcessStep::factory()->of($exit)->at(2, 2)->named('Letters')->heldByTheRoleAnywhere('exit_team')->offering('approved')->dueIn(48)
            ->create(['on_complete' => [['issue' => IssuedDocument::RelievingLetter]]]);
        $exit->publish();
        $case = nehaLeavesNilgiri($exit, '2026-11-27');

        expect(dueAtNilgiri($case))->toBe('Tue 1 Dec 2026 00:00');

        $this->travelTo(atNine('2026-11-26'));
        expect(whatIsDue($case))->nudgesOwed->toBe(0)->escalationOwed->toBeFalse();

        $this->travelTo(atNine('2026-11-30'));
        expect(whatIsDue($case))->nudgesOwed->toBe(1)->escalationOwed->toBeFalse();

        // So it moves with the day, and the email about the day says so.
        worksAtNilgiri('Imran', 'exit_team', $this->coonoor);
        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, '2026-12-04', $this->lakshmi, 'She is staying a week more.');
        expect(last(mailsTo('imran@nilgiri.test')))->toContain('"Letters" is now due by 8 December 2026, 12:00 am.');
    });
});

it('gives HR its two days to create the employee from the joining day, however early everything else was done', function () {
    $this->seed(MeridianSeeder::class);
    Storage::fake(config('startx.documents_disk'));

    TenantContext::run(Tenant::query()->where('slug', MeridianSeeder::Slug)->sole(), function () {
        ashaIsStarted(['joining_date' => '2027-03-01']);
        ashaIsApproved();
        priyaOffersAsha(joining: '2027-03-01');
        Livewire::test(AnswerThroughALink::class, ['token' => theLastLinkSentTo('asha@personal.example')])->call('answer', 'approved')->assertHasNoErrors();
        (new CaseEngine)->decide(ashasOnboarding(), 8, 'approved', whoMayHire('priya'));

        foreach ([9, 10] as $sequence) {
            $waiting = (new AvailableSteps)->for(ashasOnboarding())->first(fn (AvailableStep $step): bool => $step->step->sequence === $sequence);
            (new CaseEngine)->decide(ashasOnboarding(), $sequence, 'approved', (new AssigneeResolver)->resolve($waiting->case, $waiting->step)->first());
        }

        // Monday the 1st is the first day anybody may, so two working days end as Tuesday does.
        $step = (new AvailableSteps)->for(ashasOnboarding())->sole();
        expect($step->step->name)->toBe('Create the employee')
            ->and($step->dueAt->setTimezone('Asia/Kolkata')->format('D j M Y H:i'))->toBe('Wed 3 Mar 2027 00:00');
    });
});

it('sends a link step that is late as it opens one link, not one every minute', function () {
    TenantContext::run($this->nilgiri, function () {
        $exit = ProcessTemplate::factory()->named('exit', 'Exit')->about('employee')->create();
        ProcessStep::factory()->of($exit)->at(1, 1)->named('Manager approval')->heldByTheRoleAnywhere('exit_team')->offering('approved')->create();
        ProcessStep::factory()->of($exit)->at(2, 2)->named('Leaver confirms')->external()->offering('approved')->dueAgainstTheDay(4)->create();
        $exit->publish();

        $case = nehaLeavesNilgiri($exit, '2026-11-27', approvedOn: '2026-11-24');
        $links = fn (): int => NotificationDelivery::query()->where('case_id', $case->getKey())->where('template_key', TemplateCatalogue::LinkToAnswerAStep)->count();

        expect(whatIsDue($case)->escalationOwed)->toBeTrue()->and($links())->toBe(1);

        $this->travel(1)->hours();
        Artisan::call('steps:chase');
        Artisan::call('steps:chase');
        expect($links())->toBe(1);
    });
});

/*
| A hiring request, about nobody
*/

it('counts a hiring request on the working days of the office of whoever raised it', function () {
    TenantContext::run($this->nilgiri, function () {
        $kochi = Office::factory()->named('Kochi')->create();
        OfficeHoliday::factory()->at($kochi)->on('2026-11-17', 'A Kochi holiday')->create();

        expect(dueAtNilgiri(askedForAtNilgiri(worksAtNilgiri('Meera', 'manager', $this->coonoor))))->toBe('Wed 18 Nov 2026 09:00')
            ->and(dueAtNilgiri(askedForAtNilgiri(worksAtNilgiri('Kiran', 'manager', $kochi))))->toBe('Thu 19 Nov 2026 09:00')
            ->and(last(mailsTo('lakshmi@nilgiri.test')))->toContain('is now waiting on you. It is due by 19 November 2026, 9:00 am.')
            // Nobody's calendar to count on, so no limit, as before, and nothing said of one.
            ->and(dueAtNilgiri(askedForAtNilgiri(worksAtNilgiri('Tara', 'manager', null))))->toBeNull()
            ->and(last(mailsTo('lakshmi@nilgiri.test')))->toContain('is now waiting on you.')->not->toContain('due by');
    });
});

it('reminds whoever approves a request and tells their manager when it is late, even one who raised it', function () {
    TenantContext::run($this->nilgiri, function () {
        $meera = worksAtNilgiri('Meera', 'manager', $this->coonoor);
        // Imran approves, and reports to Meera, who raised it and may not approve it herself.
        $imran = worksAtNilgiri('Imran', 'exit_team', $this->coonoor, $meera);
        worksAtNilgiri('Chandni', 'director', $this->coonoor);
        $request = askedForAtNilgiri($meera, ['escalate_to' => ['kind' => 'role_global', 'role' => 'director']]);
        (new CaseEngine)->claim($request, 2, $imran);

        $this->travelTo(CarbonImmutable::parse('2026-11-17 09:01', 'Asia/Kolkata'));
        Artisan::call('steps:chase');
        expect(last(mailsTo('imran@nilgiri.test')))->toContain('Still waiting on you')->toContain('It is due by 18 November 2026, 9:00 am.');

        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:01', 'Asia/Kolkata'));
        Artisan::call('steps:chase');
        expect(subjectsTo('chandni'))->toBe(["Out of time — Director approval on #{$request->number}"])
            ->and(subjectsTo('meera'))->toBe(["Out of time — Director approval on #{$request->number}"]);

        // Told, and still not somebody who may approve what she raised.
        expect(fn () => (new CaseEngine)->decide($request->fresh(), 2, 'approved', $meera))->toThrow(ProcessRefused::class);
    });
});

it('reads any number of requests in the same number of queries', function () {
    TenantContext::run($this->nilgiri, function () {
        $count = function (): int {
            $open = ProcessCase::query()->get();
            DB::flushQueryLog();
            DB::enableQueryLog();
            (new AvailableSteps)->forAll($open);
            DB::disableQueryLog();

            return count(DB::getRawQueryLog());
        };

        askedForAtNilgiri(worksAtNilgiri('Meera', 'manager', $this->coonoor));
        $forOne = $count();

        foreach (['Kiran', 'Tara', 'Uma'] as $first) {
            askedForAtNilgiri(worksAtNilgiri($first, 'manager', $this->coonoor));
        }

        expect($count())->toBe($forOne);
    });
});

/*
| What the pages say
*/

it('says when a waiting step is due on the case page, and that it was once it is late', function () {
    TenantContext::run($this->nilgiri, function () {
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(2), '2026-11-27');
        $said = fn (): array => collect((new CaseHistory)->stepByStep($case->fresh()))->pluck('said', 'name')->all();
        $this->actingAs($this->lakshmi);

        expect($said()['IT clearance'])->toBe('Waiting on somebody to answer it. Due by 24 November 2026, 11:59 pm.')
            ->and($said()['Manager approval'])->not->toContain('ue by')
            ->and($said()['Letters'])->not->toContain('ue by')
            ->and((new CaseHistory)->waitingOn($case->fresh()))->toBe(['IT clearance: Not opened yet. Waiting on Lakshmi Rao. Due by 24 November 2026, 11:59 pm.']);

        (new CaseEngine)->decide($case, 2, 'held', $this->lakshmi, reason: 'The laptop is not back.');
        $this->travelTo(atNine('2026-11-26'));

        expect($said()['IT clearance'])->toContain('The laptop is not back.')->toEndWith('It was due by 24 November 2026, 11:59 pm.')
            ->and((new CaseHistory)->waitingOn($case->fresh())[0])->toEndWith('The laptop is not back. It was due by 24 November 2026, 11:59 pm.');
    });
});

it('says on the box that moves the last working day that a step can move with it', function () {
    TenantContext::run($this->nilgiri, function () {
        $case = nehaLeavesNilgiri(exitDueAgainstTheLastDay(2), '2026-11-27');

        Livewire::actingAs($this->lakshmi)->test(ViewCase::class, ['record' => $case->getKey()])
            ->mountAction('changeLastWorkingDay')
            ->assertMountedActionModalSee('A time limit counted from the last working day moves with it.');
    });
});

it('says a limit in words, on the day, before it, after it, and on a request', function () {
    TenantContext::run($this->nilgiri, function () {
        $limit = function (string $about, int $hours, string $from): string {
            $process = ProcessTemplate::factory()->named("{$about}_{$hours}_{$from}", 'A process')->about($about)->create();
            ProcessStep::factory()->of($process)->at(1, 1)->create(['sla_hours' => $hours, 'sla_from' => $from]);

            return (new ProcessInWords($process->fresh()))->steps()[0]['limit'];
        };

        expect($limit('candidate', 48, 'before'))->toBe('2 working days before the joining day, chased 50% and 75% of the way there.')
            ->and($limit('employee', 24, 'after'))->toBe('1 working day after the last working day, chased 50% and 75% of the way there.')
            ->and($limit('employee', 0, 'before'))->toBe('On the last working day, chased 50% and 75% of the way there.')
            ->and($limit('employee', 48, 'opening'))->toBe('2 working days, chased 50% and 75% of the way through.')
            ->and($limit('none', 48, 'opening'))->toBe('2 working days at the office of whoever raised it, chased 50% and 75% of the way through. No limit if they have no office.');
    });
});

/*
| Setting one
*/

it('sets a limit against the joining day in the editor, reads it back, and carries it to the next version', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        $this->actingAs(nilgiriIsStaffed());
        $draft = starter('onboarding');
        $stored = fn (ProcessTemplate $of): array => $of->steps()->where('name', 'Issue the appointment letter')->sole()->only(['sla_hours', 'sla_from']);

        $page = editingTheDraft($draft);
        $box = theBoxOf($page, 'Issue the appointment letter');
        $page->assertSet("{$box}.limit_in", 'days')
            ->set("{$box}.limit", 5)->set("{$box}.limit_in", 'before')
            ->assertSee('Working days before the joining day')
            ->assertSee('0 is the day itself. If the step opens after that day, it is late at once.')
            ->call('save')->assertHasNoFormErrors();

        expect($stored($draft))->toBe(['sla_hours' => 120, 'sla_from' => 'before']);

        $page = editingTheDraft($draft->fresh());
        $box = theBoxOf($page, 'Issue the appointment letter');
        $page->assertSet("{$box}.limit", 5)->assertSet("{$box}.limit_in", 'before')
            ->set("{$box}.limit", 0)->call('save')->assertHasNoFormErrors();
        expect($stored($draft))->toBe(['sla_hours' => 0, 'sla_from' => 'before']);

        $draft->fresh()->publish();
        expect($stored($draft->fresh()->draftNextVersion()))->toBe(['sla_hours' => 0, 'sla_from' => 'before']);
    });
});

it('refuses a limit of nothing from when a step opens, and clears what it counted from with the limit', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        $this->actingAs(nilgiriIsStaffed());
        $draft = starter('onboarding');

        $page = editingTheDraft($draft);
        $box = theBoxOf($page, 'IT gets ready');
        $page->assertSet("{$box}.limit_in", 'before')
            ->set("{$box}.limit", 0)->set("{$box}.limit_in", 'days')->call('save')->assertHasFormErrors([str($box)->after('data.')->append('.limit')->toString()]);

        // Emptied while it still counts from the joining day.
        $page->set("{$box}.limit_in", 'before')->set("{$box}.limit", null)->call('save')->assertHasNoFormErrors();

        expect($draft->steps()->where('name', 'IT gets ready')->sole()->only(['sla_hours', 'sla_from']))->toBe(['sla_hours' => null, 'sla_from' => 'opening']);
    });
});

it('refuses a second save when only what a limit counts from has changed since', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        $draft = starter('onboarding');
        $mark = (new DraftSteps($draft))->mark();

        $draft->steps()->where('name', 'IT gets ready')->sole()->update(['sla_from' => 'after']);

        expect((new DraftSteps($draft->fresh()))->mark())->not->toBe($mark);
    });
});

it('gives a hiring request its own time limit boxes, with no day to count from', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        $this->actingAs(nilgiriIsStaffed());
        $draft = starter('hiring_request');

        $page = editingTheDraft($draft);
        $box = theBoxOf($page, 'Director approval');
        $page->assertSee('Counted on the working days of the office of whoever raises it. With no office on record for them, there is no limit.')
            ->assertDontSee('Working days before')
            ->set("{$box}.limit", 3)->call('save')->assertHasNoFormErrors();

        expect($draft->steps()->pluck('sla_hours')->all())->toBe([null, 48, 72]);

        // One a browser sends anyway is refused.
        $page = editingTheDraft($draft->fresh());
        $page->set(theBoxOf($page, 'Director approval').'.limit_in', 'before')->call('save')->assertHasFormErrors();
    });
});

it('stops a request going live with a limit counted from a day it does not have, and says so of drafts only', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        nilgiriIsStaffed();
        $draft = starter('hiring_request');
        $draft->steps()->where('sequence', 2)->sole()->update(['sla_from' => 'before']);

        expect((new PublishCheck($draft->fresh()))->problems())->toBe([
            'Step 2 "Department head approval" counts its time limit from a joining day or a last working day, and a request has neither. Count it from when the step opens.',
        ]);

        // A case's history asks the same check of what is live, and must not call it broken.
        expect((new PublishCheck(liveAsItStands($draft)))->problems())->toBe([]);
    });
});

it('stops a step going live due before the day StartX first lets anybody answer it', function (string $process, string $name, string $day) {
    TenantContext::run($this->nilgiri, function () use ($process, $name, $day) {
        StarterProcesses::seed();
        nilgiriIsStaffed();
        $draft = starter($process);
        $step = $draft->steps()->where('name', $name)->sole();
        $problems = function (int $days, string $from) use ($step, $draft): array {
            $step->update(['sla_hours' => $days * 24, 'sla_from' => $from]);

            return (new PublishCheck($draft->fresh()))->problems();
        };

        expect($problems(2, 'before'))->toBe([
            "Step {$step->sequence} \"{$name}\" is due before {$day}, and nobody can answer it until that day, so it would be late every time. Make it due on the day or after it.",
        ])
            ->and($problems(0, 'before'))->toBe([])
            ->and($problems(1, 'after'))->toBe([]);
    });
})->with([
    'the account' => ['onboarding', 'Create the employee', 'the joining day'],
    'the letters' => ['exit', "Issue the leaver's letters", 'the last working day'],
]);

/** Live with whatever it holds, as a version from before a check was added is. */
function liveAsItStands(ProcessTemplate $draft): ProcessTemplate
{
    ProcessTemplate::query()->whereKey($draft->getKey())->update(['status' => ProcessTemplate::Published]);

    return $draft->fresh();
}

it('starts a new company off with IT and Admin due two working days before the joining day', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();

        expect(starter('onboarding')->steps->where('sla_from', '!=', 'opening')->map->only(['name', 'sla_hours', 'sla_from'])->values()->all())->toBe([
            ['name' => 'IT gets ready', 'sla_hours' => 48, 'sla_from' => 'before'],
            ['name' => 'Admin gets ready', 'sla_hours' => 48, 'sla_from' => 'before'],
        ]);
    });
});

it('refuses in the database a day nobody has heard of, and part of a day against one', function (array $limit) {
    TenantContext::run($this->nilgiri, fn () => ProcessStep::factory()->create($limit));
})->with([
    'an unknown day' => [['sla_hours' => 24, 'sla_from' => 'birthday']],
    'part of a day' => [['sla_hours' => 30, 'sla_from' => 'before']],
    'a day and no limit' => [['sla_hours' => null, 'sla_from' => 'before']],
    'nothing from its opening' => [['sla_hours' => 0, 'sla_from' => 'opening']],
])->throws(QueryException::class, 'process_steps_target');

/*
| The server's export and import
*/

it('writes what a limit counts from to a file and reads it back', function () {
    TenantContext::run($this->nilgiri, function () {
        StarterProcesses::seed();
        $path = tempnam(sys_get_temp_dir(), 'startx-limits-');
        file_put_contents($path, (new FlatFile)->write(starter('onboarding')));
        $read = collect((new FlatFile)->read($path));
        unlink($path);

        expect($read->map(fn (array $step): array => [$step['sla_hours'], $step['sla_from']])->all())
            ->toBe(starter('onboarding')->steps->map(fn (ProcessStep $step): array => [$step->sla_hours, $step->sla_from])->all())
            ->and($read->firstWhere('name', 'IT gets ready')['sla_from'])->toBe('before');
    });
});

it('reads a file from before limits could count from a day, and names a line that counts one wrongly', function () {
    $read = function (string $csv): array {
        $path = tempnam(sys_get_temp_dir(), 'startx-limits-');
        file_put_contents($path, $csv);

        try {
            return (new FlatFile)->read($path);
        } finally {
            unlink($path);
        }
    };

    expect($read("sequence,group,step_name,assignee,sla_hours\n1,1,IT clearance,role_global:it,48\n")[0])->toMatchArray(['sla_hours' => 48, 'sla_from' => 'opening'])
        ->and($read("sequence,group,step_name,assignee,sla_hours,sla_from\n1,1,IT clearance,role_global:it,0,before\n")[0])->toMatchArray(['sla_hours' => 0, 'sla_from' => 'before']);

    foreach (['48,birthday' => '[birthday] is not what a time limit counts from', '30,before' => 'whole working days', ',after' => 'whole working days', '0,' => 'counting from one'] as $cells => $why) {
        expect(fn () => $read("sequence,group,step_name,assignee,sla_hours,sla_from\n1,1,IT clearance,role_global:it,{$cells}\n"))->toThrow(ProcessRefused::class, $why);
    }
});

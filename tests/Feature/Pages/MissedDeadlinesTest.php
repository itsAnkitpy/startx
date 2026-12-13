<?php

use App\Filament\Pages\MissedDeadlines;
use App\Models\CaseStep;
use App\Models\DeadlineBreach;
use App\Models\OfficeHoliday;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
| Missed deadlines, saved and reported (module 13, step 2): the every-minute pass saves each
| exit past its legal deadline for paying, one row for each step still waiting, and the list
| groups them and downloads them as a CSV.
|
| Run at nine on Friday 20 November 2026, India's clock, against the demo company. Anjali
| and Deepak work at Shimla, Rohit at Pune. Rakesh is HR head over Shimla alone. Every exit
| starts with its deadline well ahead, and each test moves only the ones it is about.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Kolkata'));

    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    TenantContext::run($this->meridian, fn () => ProcessCase::query()
        ->whereNotNull('statutory_due_at')
        ->update(['statutory_due_at' => '2026-12-31']));

    Mail::mailer()->getSymfonyTransport()->flush();
});

function atMeridianToday(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** One person's demo exit, with its deadline for paying moved to a date. */
function exitThatMissed(string $first, string $date): ProcessCase
{
    $exit = ProcessCase::query()
        ->whereRelation('subject', 'work_email', $first.'@meridian.test')
        ->whereRelation('template', 'key', 'exit')
        ->sole();

    ProcessCase::query()->whereKey($exit->getKey())->update(['statutory_due_at' => $date]);

    return $exit->fresh();
}

/** The every-minute pass, run once, and what it printed for Meridian. */
function theEveryMinutePassSaves(): string
{
    Artisan::call('steps:chase');

    return (string) collect(explode("\n", Artisan::output()))->first(fn (string $line): bool => str_starts_with($line, 'Meridian'));
}

/** @return list<string> each saved row of one exit, as its deadline, step and who had picked it up */
function missesSavedFor(ProcessCase $exit): array
{
    return DeadlineBreach::query()
        ->where('case_id', $exit->getKey())
        ->with('step', 'holder')
        ->orderBy('due_at')->orderBy('id')
        ->get()
        ->map(fn (DeadlineBreach $miss): string => $miss->due_at->toDateString().' '.($miss->step?->name ?? 'nothing').' / '.($miss->holder?->name ?? 'nobody'))
        ->all();
}

it('saves a missed deadline once, one row for each step still waiting, with whoever had picked it up', function () {
    TenantContext::run($this->meridian, function () {
        Exceptions::fake();

        $chandni = atMeridianToday('chandni');
        $deepaks = exitThatMissed('deepak', '2026-11-19');

        // Due today is not missed yet.
        $anjalis = exitThatMissed('anjali', '2026-11-20');

        (new CaseEngine)->decide($deepaks, 3, 'held', $chandni, ['imprest_card_returned' => false], 'The imprest card has not come back.');

        expect(theEveryMinutePassSaves())->toContain('missed deadline saved for 1')
            ->and(missesSavedFor($deepaks))->toBe([
                '2026-11-19 HR clearance / nobody',
                '2026-11-19 Finance clearance / Chandni Verma',
                '2026-11-19 Leaver confirms the handover / nobody',
            ])
            ->and(DeadlineBreach::query()->where('case_id', $deepaks->getKey())->first()->detected_at->toIso8601String())
            ->toBe(CarbonImmutable::now()->toIso8601String())
            ->and(missesSavedFor($anjalis))->toBe([]);

        expect(theEveryMinutePassSaves())->not->toContain('missed deadline saved')
            ->and(missesSavedFor($deepaks))->toHaveCount(3);

        Exceptions::assertNothingReported();

        // And the database will not take the same miss twice, whatever writes it.
        $first = DeadlineBreach::query()->where('case_id', $deepaks->getKey())->first();
        expect(fn () => DeadlineBreach::query()->create($first->only('case_id', 'step_id', 'due_at', 'holder_user_id')))
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

it('saves an exit that missed with nothing waiting as one row with no step, so it still counts', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atMeridianToday('chandni');

        // Every step after the manager's answered, with the exit left open: Deepak's at
        // Shimla and Rohit's at Pune.
        $exits = collect(['deepak' => '2026-11-19', 'rohit' => '2026-11-18'])->map(function (string $date, string $first) use ($chandni): ProcessCase {
            $exit = exitThatMissed($first, $date);
            CaseStep::query()->where('case_id', $exit->getKey())->where('sequence', '>', 1)->delete();

            foreach ([2, 3, 4, 5, 6] as $sequence) {
                CaseStep::query()->create([
                    'case_id' => $exit->getKey(),
                    'sequence' => $sequence,
                    'assignee_id' => $chandni->getKey(),
                    'acted_at' => now(),
                    'outcome' => 'approved',
                ]);
            }

            return $exit;
        });

        theEveryMinutePassSaves();

        expect(missesSavedFor($exits['deepak']))->toBe(['2026-11-19 nothing / nobody']);

        Livewire::actingAs($chandni)->test(MissedDeadlines::class)
            ->assertSee('Nothing was waiting')
            ->assertTableColumnSummarySet('leaver', 'exits', 2);

        // Rakesh sees Shimla alone, and the group of exits with nothing waiting counts only his.
        $list = Livewire::actingAs(atMeridianToday('rakesh'))->test(MissedDeadlines::class);

        expect($list->instance()->getTable()->getGroup('step.name')
            ->scopeQueryByKey($list->instance()->getAllTableSummaryQuery(), null)
            ->distinct()->count('case_id'))->toBe(1);
    });
});

it('keeps a saved miss when the last working day moves, and saves the new deadline when that is missed too', function () {
    TenantContext::run($this->meridian, function () {
        $deepaks = exitThatMissed('deepak', '2026-11-19');
        theEveryMinutePassSaves();

        // Two working days from Tuesday 24 November is Thursday 26 November.
        (new CaseEngine)->amendTheDateTheClocksCountFrom($deepaks, '2026-11-24', atMeridianToday('chandni'), 'He is staying on to hand over.');
        expect($deepaks->fresh()->statutory_due_at->toDateString())->toBe('2026-11-26');

        theEveryMinutePassSaves();
        expect(missesSavedFor($deepaks))->toBe([
            '2026-11-19 HR clearance / nobody',
            '2026-11-19 Finance clearance / nobody',
            '2026-11-19 Leaver confirms the handover / nobody',
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-11-27 09:00', 'Asia/Kolkata'));
        theEveryMinutePassSaves();

        expect(missesSavedFor($deepaks))->toBe([
            '2026-11-19 HR clearance / nobody',
            '2026-11-19 Finance clearance / nobody',
            '2026-11-19 Leaver confirms the handover / nobody',
            '2026-11-26 HR clearance / nobody',
            '2026-11-26 Finance clearance / nobody',
            '2026-11-26 Leaver confirms the handover / nobody',
        ]);
    });
});

it('keeps a saved miss in its own month, with its deadline, after a holiday edit and after the exit ends, and saves none for an exit already ended', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atMeridianToday('chandni');
        $deepaks = exitThatMissed('deepak', '2026-10-30');
        $anjalis = exitThatMissed('anjali', '2026-11-19');

        (new CaseEngine)->cancel($anjalis, $chandni, 'She is staying after all.');
        theEveryMinutePassSaves();

        // A holiday on the deadline's own day would have moved it, had it been worked out again.
        OfficeHoliday::query()->create([
            'office_id' => atMeridianToday('deepak')->employmentRecords()->sole()->office_id,
            'date' => '2026-10-30',
            'name' => 'Added late',
        ]);
        (new CaseEngine)->cancel($deepaks, $chandni, 'Handled outside the product.');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00', 'Asia/Kolkata'));
        theEveryMinutePassSaves();

        expect(DeadlineBreach::query()->where('case_id', $anjalis->getKey())->exists())->toBeFalse();

        $saved = DeadlineBreach::query()->where('case_id', $deepaks->getKey())->get();

        Livewire::actingAs($chandni)->test(MissedDeadlines::class)
            ->set('tableGrouping', 'month')
            ->assertCanSeeTableRecords($saved)
            ->assertSee('October 2026')
            ->assertTableColumnFormattedStateSet('due_at', '30 October 2026', $saved->first())
            ->assertTableColumnStateSet('exit_now', 'Cancelled', $saved->first());
    });
});

it('groups by month and by department, counting an exit once however many steps it waited on', function () {
    TenantContext::run($this->meridian, function () {
        exitThatMissed('deepak', '2026-10-30');
        exitThatMissed('anjali', '2026-11-19');
        exitThatMissed('rohit', '2026-11-18');
        theEveryMinutePassSaves();

        // Two departments with one name, under different ones, are still two departments.
        $shimla = OrgUnit::query()->where('name', 'Shimla branch')->sole();
        $pune = OrgUnit::query()->where('name', 'Pune branch')->sole();
        $pune->update(['name' => 'Shimla branch', 'parent_id' => OrgUnit::query()->where('name', 'Meridian Logistics')->sole()->getKey()]);

        $list = Livewire::actingAs(atMeridianToday('chandni'))->test(MissedDeadlines::class)
            ->assertTableColumnSummarySet('leaver', 'exits', 3);

        $exitsIn = fn (string $group, string $key): int => $list->instance()->getTable()->getGroup($group)
            ->scopeQueryByKey($list->instance()->getAllTableSummaryQuery(), $key)
            ->distinct()->count('case_id');

        expect($exitsIn('month', '2026-10'))->toBe(1)
            ->and($exitsIn('month', '2026-11'))->toBe(2)
            ->and($exitsIn('department', (string) $shimla->getKey()))->toBe(2)
            ->and($exitsIn('department', (string) $pune->getKey()))->toBe(1);

        $list->set('tableGrouping', 'department')
            ->assertSeeInOrder(['Shimla branch (North Logistics)', 'Anjali Rao', 'Shimla branch (Meridian Logistics)', 'Rohit Menon'])
            ->set('tableGrouping', 'step.name')
            ->assertSee('Finance clearance');
    });
});

it('shows only exits the cases screen shows the same person, and nothing of another company', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    $theirs = TenantContext::run($vertex, function () {
        ProcessCase::query()->whereNotNull('statutory_due_at')->update(['statutory_due_at' => '2026-11-18']);
        theEveryMinutePassSaves();

        return DeadlineBreach::query()->get();
    });

    expect($theirs)->not->toBeEmpty();

    TenantContext::run($this->meridian, function () use ($theirs) {
        $anjalis = exitThatMissed('anjali', '2026-11-19');
        $rohits = exitThatMissed('rohit', '2026-11-18');
        theEveryMinutePassSaves();

        $atShimla = DeadlineBreach::query()->where('case_id', $anjalis->getKey())->get();
        $atPune = DeadlineBreach::query()->where('case_id', $rohits->getKey())->get();

        Livewire::actingAs(atMeridianToday('rakesh'))->test(MissedDeadlines::class)
            ->assertCanSeeTableRecords($atShimla)
            ->assertCanNotSeeTableRecords($atPune)
            ->assertTableColumnSummarySet('leaver', 'exits', 1);

        Livewire::actingAs(atMeridianToday('chandni'))->test(MissedDeadlines::class)
            ->assertCanSeeTableRecords([...$atShimla, ...$atPune])
            ->assertCanNotSeeTableRecords($theirs);

        // Nobody who cannot open the cases screen opens this one.
        $this->actingAs(atMeridianToday('deepak'));
        expect(MissedDeadlines::canAccess())->toBeFalse();
    });
});

it('downloads the list as a CSV of only what the person may see, with a cell that would run as a formula written as text', function () {
    TenantContext::run($this->meridian, function () {
        $anjalis = exitThatMissed('anjali', '2026-11-19');
        exitThatMissed('rohit', '2026-11-18');
        theEveryMinutePassSaves();

        OrgUnit::query()->where('name', 'Shimla branch')->update(['name' => '=HYPERLINK("http://example.test","Shimla")']);

        $download = Livewire::actingAs(atMeridianToday('rakesh'))->test(MissedDeadlines::class)
            ->callTableAction('downloadCsv')
            ->assertFileDownloaded('missed-deadlines.csv');

        $lines = explode("\n", trim(base64_decode(data_get($download->effects, 'download.content'))));

        expect($lines[0])->toBe("\xEF\xBB\xBF".'Exit,Leaver,Department,Deadline,"Waiting on","Picked up by","Exit now",Saved')
            ->and($lines)->toHaveCount(4)
            // One exit's steps in the order they were saved, as on the screen.
            ->and($lines[1])->toContain('"HR clearance"')
            ->and($lines[3])->toContain('"Leaver confirms the handover"')
            ->and($lines)->toContain('#'.$anjalis->number.',"Anjali Rao","\'=HYPERLINK(""http://example.test"",""Shimla"")",2026-11-19,"HR clearance",,Running,"2026-11-20 09:00"')
            ->and(implode("\n", $lines))->not->toContain('Rohit');
    });
});

<?php

use App\Filament\Resources\Cases\Pages\ListCases;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseStep;
use App\Models\NotificationDelivery;
use App\Models\OfficeHoliday;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\CaseEngine;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/*
| The "Exits by deadline" tab on the cases screen (module 13, step 1): open exits ranked by
| their legal deadline for paying, what each is waiting on, and Chase on each row.
|
| Run at nine on Friday 20 November 2026, India's clock, against the demo company. Its four
| exits are given deadlines on either side of that Friday. Offices close at weekends, and the
| Shimla office is also closed on Monday 23 November, which the Pune office is not.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Kolkata'));

    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    Mail::mailer()->getSymfonyTransport()->flush();
});

/** Somebody at the demo company, by first name. */
function atTheDeadlineTab(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** The demo exit of one person, with its deadline for paying moved to a date. */
function exitDueOn(string $first, string $date): ProcessCase
{
    $exit = ProcessCase::query()
        ->whereRelation('subject', 'work_email', $first.'@meridian.test')
        ->whereRelation('template', 'key', 'exit')
        ->sole();

    ProcessCase::query()->whereKey($exit->getKey())->update(['statutory_due_at' => $date]);

    return $exit->fresh();
}

/** Shimla's office shut on Monday 23 November. */
function shimlaClosedOnMonday(): void
{
    OfficeHoliday::query()->create([
        'office_id' => atTheDeadlineTab('deepak')->employmentRecords()->sole()->office_id,
        'date' => '2026-11-23',
        'name' => 'A local holiday',
    ]);
}

it('ranks open exits by their deadline for paying, and labels each against the leaver own office calendar', function () {
    TenantContext::run($this->meridian, function () {
        shimlaClosedOnMonday();

        // Out of the order the exits opened in (Anjali, Deepak, Rohit, Rakesh), so the list
        // can only come out right by its deadline.
        $rakeshs = exitDueOn('rakesh', '2026-11-19');
        $deepaks = exitDueOn('deepak', '2026-11-20');

        // Both due on the Wednesday. Two working days after Friday is the Tuesday, past the
        // weekend, and the Wednesday at Shimla, where the Monday is shut too. The same date
        // falls back to the order the exits opened in, and Anjali's opened first.
        $anjalis = exitDueOn('anjali', '2026-11-25');
        $rohits = exitDueOn('rohit', '2026-11-25');

        Livewire::actingAs(atTheDeadlineTab('chandni'))->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertCanSeeTableRecords([$rakeshs, $deepaks, $anjalis, $rohits], inOrder: true)
            ->assertTableColumnStateSet('deadline', 'Missed', $rakeshs)
            ->assertTableColumnStateSet('deadline', 'Due today', $deepaks)
            ->assertTableColumnStateSet('deadline', 'Due within 2 working days', $anjalis)
            ->assertTableColumnStateSet('deadline', 'On track', $rohits)
            ->assertTableColumnFormattedStateSet('statutory_due_at', '19 November 2026', $rakeshs)
            // Rohit's fixed term ended, so he is owed gratuity; the others resigned short of five years.
            ->assertTableColumnFormattedStateSet('gratuity_due_at', $rohits->gratuity_due_at->format('j F Y'), $rohits)
            ->assertSee('Not owed');
    });
});

it('leaves finished and cancelled exits, and every case that is not an exit, off the tab', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atTheDeadlineTab('chandni');
        $anjalis = exitDueOn('anjali', '2026-11-19');
        $deepaks = exitDueOn('deepak', '2026-11-19');

        (new CaseEngine)->cancel($anjalis, $chandni, 'She is staying after all.');

        $notExits = ProcessCase::query()->whereNull('statutory_due_at')->get();
        expect($notExits)->not->toBeEmpty();

        Livewire::actingAs($chandni)->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertCanSeeTableRecords([$deepaks])
            ->assertCanNotSeeTableRecords([$anjalis, ...$notExits]);
    });
});

it('says there are no open exits, not that there are no cases, when every exit has ended', function () {
    TenantContext::run($this->meridian, function () {
        ProcessCase::query()->whereNotNull('statutory_due_at')->update(['closed_at' => now()]);

        Livewire::actingAs(atTheDeadlineTab('chandni'))->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertSee('No open exits')
            ->assertDontSee('No cases yet')
            ->searchTable('nobody by this name')
            ->assertSee('No case matches the filter');
    });
});

it('counts the missed exits on the tab, over only the exits this person may see', function () {
    TenantContext::run($this->meridian, function () {
        // Anjali's is at Shimla and Rohit's at Pune. Rakesh is HR head over Shimla alone.
        $anjalis = exitDueOn('anjali', '2026-11-19');
        $rohits = exitDueOn('rohit', '2026-11-19');

        Livewire::actingAs(atTheDeadlineTab('chandni'))->test(ListCases::class)
            ->assertSee('2 missed');

        Livewire::actingAs(atTheDeadlineTab('rakesh'))->test(ListCases::class)
            ->assertSee('1 missed')
            ->assertDontSee('2 missed')
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertCanSeeTableRecords([$anjalis])
            ->assertCanNotSeeTableRecords([$rohits]);
    });
});

it('says what an exit waits on: a held clearance with why, and a clearance nobody has opened with who holds it', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atTheDeadlineTab('chandni');
        $deepaks = exitDueOn('deepak', '2026-11-19');

        (new CaseEngine)->decide($deepaks, 3, 'held', $chandni, ['imprest_card_returned' => false], 'The imprest card has not come back.');

        // HR's clearance has never been touched, so it has no row at all.
        expect(CaseStep::query()->where('case_id', $deepaks->getKey())->where('sequence', 2)->exists())->toBeFalse();

        Livewire::actingAs($chandni)->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertTableColumnStateSet('waiting_on', [
                'HR clearance: Not opened yet. Waiting on Rakesh Menon and Priya Nair. Due by 24 November 2026, 9:00 am.',
                'Finance clearance: Put on hold by Chandni Verma on 20 November 2026. Why: The imprest card has not come back. Due by 24 November 2026, 9:00 am.',
                'Leaver confirms the handover: Sent to Deepak Iyer to answer through a link. Not answered yet. Due by 25 November 2026, 9:00 am.',
            ], $deepaks);

        // A leaver's own step whose link never went out is waiting on the leaver, whom Chase offers.
        $handover = $deepaks->template->steps->firstWhere('name', 'Leaver confirms the handover')->sequence;
        CaseStep::query()->where('case_id', $deepaks->getKey())->where('sequence', $handover)->delete();

        Livewire::actingAs($chandni)->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertTableColumnStateSet('waiting_on', [
                'HR clearance: Not opened yet. Waiting on Rakesh Menon and Priya Nair. Due by 24 November 2026, 9:00 am.',
                'Finance clearance: Put on hold by Chandni Verma on 20 November 2026. Why: The imprest card has not come back. Due by 24 November 2026, 9:00 am.',
                'Leaver confirms the handover: Not opened yet. Waiting on Deepak Iyer. Due by 25 November 2026, 9:00 am.',
            ], $deepaks);
    });
});

it('chases from the row with the case page own chase: at once for somebody on a daily summary, once a day, with the name of who pressed it', function () {
    TenantContext::run($this->meridian, function () {
        $chandni = atTheDeadlineTab('chandni');
        $deepaks = exitDueOn('deepak', '2026-11-19');

        // Priya takes her messages in one summary at six in the evening. A chase does not wait for it.
        atTheDeadlineTab('priya')->forceFill(['daily_summary_hour' => 18])->save();
        NotificationDelivery::query()->delete();

        $tab = fn () => Livewire::actingAs($chandni)->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline);

        $tab()->mountTableAction('chase', $deepaks)
            ->assertMountedActionModalSee('Chase whoever is holding up #'.$deepaks->number.', Deepak Iyer');

        $tab()->callTableAction('chase', $deepaks, ['sequence' => 2])
            ->assertHasNoTableActionErrors()
            ->assertNotified('Chased Rakesh Menon and Priya Nair');

        $sent = NotificationDelivery::query()
            ->where('case_id', $deepaks->getKey())
            ->where('template_key', TemplateCatalogue::StepNudgeHolder)
            ->get();

        expect($sent->pluck('triggered_by')->unique()->all())->toBe([$chandni->getKey()])
            ->and(Mail::mailer()->getSymfonyTransport()->messages()
                ->map(fn ($message) => $message->getEnvelope()->getRecipients()[0]->getAddress())
                ->sort()->values()->all())
            ->toBe(['priya@meridian.test', 'rakesh@meridian.test']);

        $tab()->callTableAction('chase', $deepaks, ['sequence' => 2])
            ->assertNotified('Nobody was chased');

        // The case page shows the chase under what was sent, as one pressed there would.
        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Chandni Verma pressed the chase button');
    });
});

it('offers chase on a row only on the deadlines tab', function () {
    TenantContext::run($this->meridian, function () {
        $deepaks = exitDueOn('deepak', '2026-11-19');

        Livewire::actingAs(atTheDeadlineTab('chandni'))->test(ListCases::class)
            ->assertTableActionHidden('chase', $deepaks)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertTableActionVisible('chase', $deepaks);
    });
});

it('shows the deadline on its own date for a company behind UTC', function () {
    $this->meridian->update(['timezone' => 'America/New_York']);

    TenantContext::run($this->meridian, function () {
        $deepaks = exitDueOn('deepak', '2026-11-25');

        Livewire::actingAs(atTheDeadlineTab('chandni'))->test(ListCases::class)
            ->set('activeTab', ListCases::ExitsByDeadline)
            ->assertTableColumnFormattedStateSet('statutory_due_at', '25 November 2026', $deepaks);
    });
});

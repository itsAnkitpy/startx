<?php

use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Module 11 step 4: "Download for payroll", an exit's settlement as a CSV, from the case's page.
|
| Run against Neha's exit at Vertex, finished, with the money module 08 worked out by hand:
| ₹2,520.09 claimed and ₹16,235.31 owed. Her office is Nashik, IN-MH.
*/

beforeEach(function () {
    $this->seed(VertexSeeder::class);

    $this->vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

/** Neha's exit, cleared by every department and finished by her letters going out, as of the day the money was filed. */
function nehasExitFinishedForPayroll(): array
{
    test()->freezeTime();
    $filedOn = now()->timezone(test()->vertex->timezone)->toDateString();

    everyDepartmentClearsNeha();
    test()->travelTo(onNehasLastWorkingDay());
    (new CaseEngine)->decide(nehasExitAtVertex(), 8, 'approved', vertexsOwn('meera'));

    return [nehasExitAtVertex(), $filedOn];
}

/** The lines of the CSV somebody downloads for payroll. */
function theFileForPayroll(ProcessCase $case, User $reader): array
{
    $download = Livewire::actingAs($reader)->test(ViewCase::class, ['record' => $case->getKey()])
        ->callAction('downloadForPayroll')
        ->assertFileDownloaded('settlement-'.$case->number.'.csv');

    return explode("\n", trim(base64_decode(data_get($download->effects, 'download.content'))));
}

it('gives Meera every amount on Neha\'s statement, one row each, claimed then owed, to the paisa', function () {
    TenantContext::run($this->vertex, function () {
        [$nehas, $filedOn] = nehasExitFinishedForPayroll();
        $job = $nehas->subjectEmploymentRecord;
        $who = $job->employee_code.',"Neha Deshpande",#'.$nehas->number.','.$nehas->statutory_from->toDateString().',IN-MH';

        // No total or net row, which a payroll's import would read as one more amount.
        expect(theFileForPayroll($nehas, vertexsOwn('meera')))->toBe([
            "\xEF\xBB\xBF".'"Employee code",Name,Exit,"Last working day","State code",Clearance,"Asked as",Reason,"Claimed or owed","Amount in rupees",Disputed,"Filed on"',
            $who.',"Finance clearance","Amount to recover from them","Salary advance",Claimed,2000.10,No,'.$filedOn,
            $who.',"HR clearance","Notice period shortfall to recover",,Claimed,500.00,No,'.$filedOn,
            $who.',"HR clearance","Anything else to recover",Uniform,Claimed,19.99,No,'.$filedOn,
            $who.',"Finance clearance","Amount payable to them",Bonus,Owed,15000.75,No,'.$filedOn,
            $who.',"HR clearance","Leave encashment payable to them",,Owed,1234.56,No,'.$filedOn,
        ]);
    });
});

it('offers the file only to whoever may see Neha\'s money, and refuses it to anybody else who asks', function () {
    TenantContext::run($this->vertex, function () {
        [$nehas] = nehasExitFinishedForPayroll();

        // Farhan clears IT on her exit, so her page opens for him, but not her money. Asking for
        // the file by name, as a request sent by hand would, is refused as well.
        Livewire::actingAs(vertexsOwn('farhan'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->assertActionHidden('downloadForPayroll')
            ->call('mountAction', 'downloadForPayroll')
            ->assertNoFileDownloaded();

        Livewire::actingAs(vertexsOwn('sanjay'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->assertActionVisible('downloadForPayroll')
            ->call('mountAction', 'downloadForPayroll')
            ->assertFileDownloaded('settlement-'.$nehas->number.'.csv');
    });
});

it('does not offer the file while Neha\'s exit is still running', function () {
    TenantContext::run($this->vertex, function () {
        everyDepartmentClearsNeha();

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => nehasExitAtVertex()->getKey()])
            ->assertActionHidden('downloadForPayroll');
    });
});

it('does not offer the file on a finished case that is nobody\'s exit', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    TenantContext::run($meridian, function () {
        $chandni = User::query()->where('work_email', 'chandni@meridian.test')->sole();
        $approved = ProcessCase::query()->whereNotNull('closed_at')->whereNull('statutory_from')->firstOrFail();

        expect($chandni->can('viewSettlement', $approved))->toBeTrue();

        Livewire::actingAs($chandni)->test(ViewCase::class, ['record' => $approved->getKey()])
            ->assertActionHidden('downloadForPayroll');
    });
});

it('refuses the file, naming the code, while Neha\'s office has no real Indian state code', function (string $country, ?string $code, string $said) {
    TenantContext::run($this->vertex, function () use ($country, $code, $said) {
        [$nehas] = nehasExitFinishedForPayroll();
        $nehas->subjectEmploymentRecord->office->update(['country' => $country, 'state_code' => $code]);

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->callAction('downloadForPayroll')
            ->assertNoFileDownloaded()
            ->assertNotified(Notification::make()
                ->danger()
                ->title('Not downloaded')
                ->body('The state code of Nashik office is '.$said.', which is not one of India\'s 36. Payroll needs it for professional tax. Correct it under Offices, then download again.'));
    });
})->with([
    'made up' => ['IN', 'IN-ZZ', 'IN-ZZ'],
    'Odisha before November 2023' => ['IN', 'IN-OR', 'IN-OR'],
    'left empty' => ['IN', null, 'empty'],
    'not in India' => ['GB', 'GB-LND', 'GB-LND'],
]);

it('refuses the file while Neha\'s job row names no office', function () {
    TenantContext::run($this->vertex, function () {
        [$nehas] = nehasExitFinishedForPayroll();
        DB::table('employment_records')->where('id', $nehas->subject_employment_record_id)
            ->update(['office_id' => null, 'recorded_office_country' => null, 'recorded_office_state_code' => null]);

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->callAction('downloadForPayroll')
            ->assertNoFileDownloaded()
            ->assertNotified(Notification::make()
                ->danger()
                ->title('Not downloaded')
                ->body('Neha Deshpande\'s job row names no office, so payroll cannot be told which state\'s professional tax applies.'));
    });
});

it('refuses the file while Neha\'s job row has no employee code', function () {
    TenantContext::run($this->vertex, function () {
        [$nehas] = nehasExitFinishedForPayroll();
        DB::table('employment_records')->where('id', $nehas->subject_employment_record_id)->update(['employee_code' => null]);

        Livewire::actingAs(vertexsOwn('meera'))->test(ViewCase::class, ['record' => $nehas->getKey()])
            ->callAction('downloadForPayroll')
            ->assertNoFileDownloaded()
            ->assertNotified(Notification::make()
                ->danger()
                ->title('Not downloaded')
                ->body('Neha Deshpande\'s job row has no employee code, so payroll cannot tell whose amounts these are.'));
    });
});

it('writes a name typed as a formula as words', function () {
    TenantContext::run($this->vertex, function () {
        [$nehas] = nehasExitFinishedForPayroll();
        vertexsOwn('neha')->update(['first_name' => '=HYPERLINK("http://example.test","Neha")']);

        expect(theFileForPayroll($nehas, vertexsOwn('meera'))[1])
            ->toContain(',"\'=HYPERLINK(""http://example.test"",""Neha"") Deshpande",');
    });
});

it('draws no file of an exit at another company', function () {
    $this->seed(MeridianSeeder::class);
    $meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    $deepaks = TenantContext::run($meridian, fn (): ProcessCase => ProcessCase::query()->whereRelation('subject', 'work_email', 'deepak@meridian.test')->sole());

    // Meera is Vertex's head of people.
    TenantContext::run($this->vertex, fn () => expect(fn () => Livewire::actingAs(vertexsOwn('meera'))
        ->test(ViewCase::class, ['record' => $deepaks->getKey()])
        ->callAction('downloadForPayroll'))->toThrow(ModelNotFoundException::class));
});

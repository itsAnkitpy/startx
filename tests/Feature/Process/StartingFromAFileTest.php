<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\StartOnboarding;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\Office;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CandidateSheet;
use App\Process\CaseEngine;
use App\Process\Onboarding;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Notifications\Notification;
use Illuminate\Http\UploadedFile;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Starting onboardings for a file of candidates from an approved hiring request (module 10
| step 7). Against the demo company as seeded: one hiring request already approved, raised by
| Anjali for the Shimla branch, given here as many positions as each test needs.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** The approved request, raised for this many positions. */
function theRequestFor(int $positions): ProcessCase
{
    $request = theApprovedRequest();
    $step = $request->liveSteps()->get()->first(fn ($step): bool => array_key_exists('positions', $step->payload));
    $step->forceFill(['payload' => [...$step->payload, 'positions' => $positions]])->save();

    return $request->fresh();
}

/** One candidate's line, under the example file's headings. */
function aLine(int $number, array $over = []): array
{
    return [
        'First name' => 'Candidate'.$number,
        'Last name' => 'Rao',
        'Personal email' => "candidate{$number}@personal.example",
        'Phone' => '+91 98100 '.str_pad((string) $number, 5, '0', STR_PAD_LEFT),
        'Joining date' => now()->addMonth()->format('d-m-Y'),
        ...$over,
    ];
}

/** A file as Excel saves one: the heading line, then a line a candidate. */
function aFileOf(array $lines): string
{
    $heading = array_keys(aLine(0));

    return collect([$heading, ...array_map(fn (array $line): array => array_values($line), $lines)])
        ->map(fn (array $cells): string => implode(',', $cells))
        ->implode("\r\n")."\r\n";
}

/** Anjali uploads a file on the request's page, for the Shimla office under Rakesh. */
function uploadedBy(User $person, ProcessCase $request, string $text, string $name = 'candidates.csv'): Testable
{
    return Livewire::withQueryParams(['request' => $request->getKey()])->actingAs($person)->test(StartOnboarding::class)
        ->set('forTheFile', [
            'office' => Office::query()->where('name', 'Shimla office')->value('id'),
            'reports_to' => whoMayHire('rakesh')->getKey(),
        ])
        ->set('candidates', UploadedFile::fake()->createWithContent($name, $text))
        ->call('startFromTheFile');
}

function onboardingsFromFiles(): int
{
    return ProcessCase::query()->whereNotNull('hiring_request_id')->count();
}

it('starts the good lines of fifty and lists the three bad ones by their row in Excel', function () {
    $lines = array_map(fn (int $n): array => aLine($n), range(1, 50));
    $lines[4] = aLine(5, ['Phone' => '']);
    $lines[19] = aLine(20, ['Personal email' => 'not an address']);
    $lines[29] = aLine(30, ['Joining date' => '31-02-2027']);

    TenantContext::run($this->meridian, function () use ($lines) {
        uploadedBy(whoMayHire('anjali'), theRequestFor(47), aFileOf($lines))
            ->assertHasNoErrors()
            ->assertNotified('47 onboardings started.')
            ->assertSet('problems', [
                6 => ['The Phone field is required.'],
                21 => ['The Personal email field must be a valid email address.'],
                31 => ['Joining date "31-02-2027" is not a date written like 15-01-2027.'],
            ])
            ->assertSee('Row 6:')
            ->assertSee('is not a date written like 15-01-2027.');

        $first = ProcessCase::query()->whereNotNull('hiring_request_id')->orderBy('id')->firstOrFail();

        expect(onboardingsFromFiles())->toBe(47)
            ->and($first->candidateName())->toBe('Candidate1 Rao')
            ->and($first->answersSoFar())->toMatchArray([
                'office' => Office::query()->where('name', 'Shimla office')->value('id'),
                'reports_to' => whoMayHire('rakesh')->getKey(),
                'joining_date' => now()->addMonth()->format('Y-m-d'),
            ]);
    });

    expect(theLastLinkSentTo('candidate1@personal.example'))->not->toBeNull()
        ->and(theLastLinkSentTo('candidate50@personal.example'))->not->toBeNull()
        ->and(mailsTo('candidate5@personal.example'))->toBe([]);
});

it('starts nothing from a file whose good lines would pass the positions, and still lists its bad ones', function () {
    TenantContext::run($this->meridian, function () {
        $request = theRequestFor(3);
        (new Onboarding)->start($request, whoMayHire('anjali'), aCandidate());

        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1), aLine(2), aLine(3), aLine(4, ['Phone' => ''])]))
            ->assertNotified('3 candidates in the file could be started, and this hiring request has 2 positions left, so none were started.')
            ->assertSet('problems', [5 => ['The Phone field is required.']]);

        expect(onboardingsFromFiles())->toBe(1)
            ->and(mailsTo('candidate1@personal.example'))->toBe([]);

        // Exactly the room left is not past it.
        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1), aLine(2)]))
            ->assertNotified('2 onboardings started.');

        expect(onboardingsFromFiles())->toBe(3);

        // Nobody already being onboarded, or already on the staff, is counted against the room.
        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1), aLine(2), aLine(9), aLine(10, ['Personal email' => 'rakesh@personal.example'])]))
            ->assertNotified('1 candidate in the file could be started, and this hiring request has 0 positions left, so none were started.');
    });
});

it('starts only the corrected lines when the whole file is uploaded again, and never one candidate twice', function () {
    TenantContext::run($this->meridian, function () {
        $request = theRequestFor(10);

        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1), aLine(2, ['Phone' => '']), aLine(3)]))
            ->assertNotified('2 onboardings started.');

        uploadedBy(whoMayHire('anjali'), $request, aFileOf([
            aLine(1),
            aLine(2),
            aLine(3),
            aLine(4, ['Personal email' => 'CANDIDATE4@personal.example']),
            aLine(5, ['Personal email' => 'candidate4@personal.example']),
            aLine(6, ['Personal email' => 'rakesh@personal.example']),
            aLine(7, ['Phone' => '']),
            aLine(8, ['Personal email' => 'candidate7@personal.example']),
        ]))
            ->assertNotified('3 onboardings started.')
            ->assertSet('problems', [
                2 => ['candidate1@personal.example is already being onboarded, from hiring request #'.$request->number.'.'],
                4 => ['candidate3@personal.example is already being onboarded, from hiring request #'.$request->number.'.'],
                6 => ['The same personal email as row 5.'],
                7 => [ProcessRefused::theyAlreadyWorkHere(whoMayHire('rakesh')->name)->getMessage()],
                8 => ['The Phone field is required.'],
            ]);

        // Row 9 repeats only a line that was turned back, so it is the one started.
        expect(onboardingsFromFiles())->toBe(5)
            ->and(theLastLinkSentTo('candidate7@personal.example'))->not->toBeNull();

        // Every line turned back is said in amber, not with a green tick.
        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1)]))
            ->assertNotified(Notification::make()->warning()->title('0 onboardings started.')->body('1 line was not, as listed under the upload.'));

        // The same rule holds for one typed by hand, whatever the case of the address.
        $onboarding = new Onboarding;

        expect(fn () => $onboarding->start($request, whoMayHire('anjali'), aCandidate(['personal_email' => 'Candidate2@Personal.example'])))
            ->toThrow(ProcessRefused::class, 'candidate2@personal.example is already being onboarded, from hiring request #'.$request->number.'.');

        // Cancelled, the candidate may be started again.
        $theirs = ProcessCase::query()->whereNotNull('hiring_request_id')->orderBy('id')->firstOrFail();
        (new CaseEngine)->cancel($theirs, whoMayHire('anjali'), 'Started by mistake.');

        $onboarding->start($request, whoMayHire('anjali'), aCandidate(['personal_email' => 'candidate1@personal.example']));

        expect(onboardingsFromFiles())->toBe(6);
    });
});

it('reads a file as Excel saves it on Indian Windows: either encoding, any heading case, dates day first', function () {
    // "CSV UTF-8" puts three bytes in front; plain "CSV" writes José in Windows-1252.
    // Excel also writes an empty heading for a column with something below it.
    $text = "\xEF\xBB\xBF".str_replace(['First name', 'Joining date'], ['FIRST NAME ', 'Joining date,'], aFileOf([
        aLine(1, ['Joining date' => '01/04/2027']),
        aLine(2, ['Joining date' => '15-Jan-2027']),
        aLine(3, ['Joining date' => '2027-01-15']),
        aLine(4, ['Joining date' => '04/15/2027']),
        aLine(5, ['Joining date' => '15-01-27']),
        aLine(7, ['Joining date' => '15-01-9927']),
    ]))."\r\n,,,,\r\n";
    $ansi = mb_convert_encoding(aFileOf([aLine(6, ['First name' => 'José'])]), 'Windows-1252', 'UTF-8');

    TenantContext::run($this->meridian, function () use ($text, $ansi) {
        $request = theRequestFor(10);

        uploadedBy(whoMayHire('anjali'), $request, $text)
            ->assertNotified('3 onboardings started.')
            ->assertSet('problems', [
                5 => ['Joining date "04/15/2027" is not a date written like 15-01-2027.'],
                6 => ['Joining date "15-01-27" is not a date written like 15-01-2027.'],
                7 => ['Check the year of "Joining date". It must be from 1900 to '.(now()->year + 50).'.'],
            ]);

        uploadedBy(whoMayHire('anjali'), $request, $ansi)->assertNotified('1 onboarding started.');

        $started = ProcessCase::query()->whereNotNull('hiring_request_id')->orderBy('id')->get();

        expect($started->map(fn (ProcessCase $case): string => $case->answersSoFar()['joining_date'])->all())
            ->toBe(['2027-04-01', '2027-01-15', '2027-01-15', now()->addMonth()->format('Y-m-d')])
            ->and($started->last()->candidateName())->toBe('José Rao');
    });
});

it('refuses a file that is not a CSV of candidates, and the office and manager left unchosen', function () {
    TenantContext::run($this->meridian, function () {
        $request = theRequestFor(10);

        uploadedBy(whoMayHire('anjali'), $request, '%PDF-1.4 not a sheet', 'candidates.pdf')
            ->assertHasErrors(['candidates' => 'mimes']);

        uploadedBy(whoMayHire('anjali'), $request, "First name,Personal email\r\nAsha,asha@personal.example\r\n")
            ->assertNotified('The file has no column for Phone or Joining date. Download the example file for the columns.');

        uploadedBy(whoMayHire('anjali'), $request, aFileOf([]))
            ->assertNotified('The file has no candidates in it. Download the example file for the columns.');

        uploadedBy(whoMayHire('anjali'), $request, str_replace('Last name', 'Surname', aFileOf([aLine(1)])))
            ->assertNotified('The file has a column this page does not read: "Surname". Rename or remove it. Download the example file for the columns.');

        uploadedBy(whoMayHire('anjali'), $request, aFileOf(array_map(fn (int $n): array => aLine($n), range(1, 101))))
            ->assertNotified('The file has 101 candidates, and one file starts at most 100. Split it into smaller files.');

        // A press the page turns back also clears the last file's list, so it is not read as this one's.
        uploadedBy(whoMayHire('anjali'), $request, aFileOf([aLine(1, ['Phone' => ''])]))
            ->assertSet('problems', [2 => ['The Phone field is required.']])
            ->set('forTheFile', [])
            ->set('candidates', UploadedFile::fake()->createWithContent('candidates.csv', aFileOf([aLine(1)])))
            ->call('startFromTheFile')
            ->assertHasErrors(['forTheFile.office' => 'required', 'forTheFile.reports_to' => 'required'])
            ->assertSet('problems', []);

        expect(onboardingsFromFiles())->toBe(0);
    });
});

it('reads Yes or No, leaves out what a cell cannot answer, and counts only the lines a start would take', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('onboarding_start_moving', 'Starting an onboarding')->create();
        FormField::factory()->on($form)->at(1)->required()->asking('first_name', 'First name')->create();
        FormField::factory()->on($form)->at(2)->required()->asking('personal_email', 'Personal email')->create();
        FormField::factory()->on($form)->at(3)->asking('personal_phone', 'Phone')->create();
        FormField::factory()->on($form)->at(4)->required()->asking('relocating', 'Relocating?', FormField::Boolean)->create();
        FormField::factory()->on($form)->at(5)->required()->asking('previous_city', 'Previous city')->askedWhen('relocating', '=', true)->create();
        FormField::factory()->on($form)->at(6)->asking('resume', 'Resume', FormField::File)->create();
        $form->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->update(['form_definition_id' => $form->getKey()]);
        liveSinceBeforeTheLockedList($draft);

        expect((new CandidateSheet)->columns((new Onboarding)->process()->steps->first())->pluck('label')->all())
            ->toBe(['First name', 'Personal email', 'Phone', 'Relocating?', 'Previous city']);

        // No column for the city, which only a line moving is asked. Two positions, and the
        // line with no phone, which this form lets through, is not counted against them.
        $request = theRequestFor(2);

        uploadedBy(whoMayHire('anjali'), $request, implode("\r\n", [
            'First name,Personal email,Phone,Relocating?',
            'Asha,asha@personal.example,+91 98100 00001,No',
            'Bina,bina@personal.example,+91 98100 00002,yes',
            'Chitra,chitra@personal.example,+91 98100 00003,Maybe',
            'Devi,devi@personal.example,,No',
            'Esha,esha@personal.example,+91 98100 00005,NO',
        ]))
            ->assertNotified('2 onboardings started.')
            ->assertSet('problems', [
                3 => ['The Previous city field is required.'],
                4 => ['The Relocating? field must be Yes or No.', 'The Previous city field is required.'],
                5 => [ProcessRefused::aCandidateNeedsAPhone()->getMessage()],
            ]);

        expect(ProcessCase::query()->whereNotNull('hiring_request_id')->get()->map(fn (ProcessCase $case): mixed => $case->answersSoFar()['relocating'])->all())
            ->toBe([false, false]);

        // A document every candidate must give cannot come in a file, so none is read.
        $withResume = FormDefinition::factory()->named('onboarding_start_resume', 'Starting an onboarding')->create();
        FormField::factory()->on($withResume)->at(1)->required()->asking('first_name', 'First name')->create();
        FormField::factory()->on($withResume)->at(2)->required()->asking('resume', 'Resume', FormField::File)->create();
        $withResume->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->update(['form_definition_id' => $withResume->getKey()]);
        liveSinceBeforeTheLockedList($draft);

        uploadedBy(whoMayHire('anjali'), $request, "First name\r\nFarah")
            ->assertNotified("The onboarding's first step asks for Resume, which a file cannot carry, so start these candidates one at a time.");

        expect(onboardingsFromFiles())->toBe(2);
    });
});

it('reads a choice by its words, whatever it is stored as', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('onboarding_start_shift', 'Starting an onboarding')->create();
        FormField::factory()->on($form)->at(1)->required()->asking('first_name', 'First name')->create();
        FormField::factory()->on($form)->at(2)->required()->asking('personal_phone', 'Phone')->create();
        // As the process's own page writes one: the words are the company's, the rest is made up.
        FormField::factory()->on($form)->at(3)->required()->asking('q_k3x9', 'Shift', FormField::Select)
            ->choosing(['a7f2' => 'Day', 'b1c8' => 'Night, with a cab'])->create();
        $form->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 1)->update(['form_definition_id' => $form->getKey()]);
        liveSinceBeforeTheLockedList($draft);

        uploadedBy(whoMayHire('anjali'), theRequestFor(3), implode("\r\n", [
            'First name,Phone,Shift',
            'Asha,+91 98100 00001,day',
            'Bina,+91 98100 00002,"Night, with a cab"',
            'Chitra,+91 98100 00003,Evening',
        ]))
            ->assertNotified('2 onboardings started.')
            ->assertSet('problems', [4 => ['The selected Shift is invalid.']]);

        expect(ProcessCase::query()->whereNotNull('hiring_request_id')->orderBy('id')->get()->map(fn (ProcessCase $case): mixed => $case->answersSoFar()['q_k3x9'])->all())
            ->toBe(['a7f2', 'b1c8']);
    });
});

it('starts nothing for somebody who may not start one, nor with another company office or person', function () {
    $this->seed(VertexSeeder::class);

    [$theirOffice, $theirPerson] = TenantContext::run(
        Tenant::query()->where('slug', VertexSeeder::Slug)->sole(),
        fn () => [Office::query()->value('id'), User::query()->value('id')],
    );

    TenantContext::run($this->meridian, function () use ($theirOffice, $theirPerson) {
        $request = theRequestFor(10);

        expect(fn () => (new CandidateSheet)->start($request, whoMayHire('deepak'), aFileOf([aLine(1)]), []))
            ->toThrow(ProcessRefused::class, 'Only an approved hiring request starts an onboarding');

        Livewire::withQueryParams(['request' => $request->getKey()])->actingAs(whoMayHire('anjali'))->test(StartOnboarding::class)
            ->set('forTheFile', ['office' => $theirOffice, 'reports_to' => $theirPerson])
            ->set('candidates', UploadedFile::fake()->createWithContent('candidates.csv', aFileOf([aLine(1)])))
            ->call('startFromTheFile')
            ->assertHasErrors(['forTheFile.office' => 'exists', 'forTheFile.reports_to' => 'exists']);

        // Past the page, every line is checked against the company's own rows again.
        $done = (new CandidateSheet)->start($request, whoMayHire('anjali'), aFileOf([aLine(1)]), ['office' => $theirOffice, 'reports_to' => whoMayHire('rakesh')->getKey()]);

        expect($done['started'])->toBe(0)
            ->and($done['problems'])->toBe([2 => ['The selected Office is invalid.']])
            ->and(onboardingsFromFiles())->toBe(0);
    });
});

it('offers an example file with a column for each question the file answers', function () {
    TenantContext::run($this->meridian, function () {
        $first = (new Onboarding)->process()->steps->first();

        expect((new CandidateSheet)->example($first))
            ->toBe("\xEF\xBB\xBF\"First name\",\"Last name\",\"Personal email\",Phone,\"Joining date\"\n");

        Livewire::withQueryParams(['request' => theApprovedRequest()->getKey()])->actingAs(whoMayHire('anjali'))->test(StartOnboarding::class)
            ->assertSee('First name, Last name, Personal email, Phone, Joining date')
            ->call('exampleFile')
            ->assertFileDownloaded('candidates.csv');
    });
});

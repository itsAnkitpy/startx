<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\Onboarding;
use App\Process\SubjectPanel;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| Tax and bank numbers from the candidate (module 10 step 5).
|
| Asha types her PAN, bank account and IFSC on her link, and no UAN since she has none. Each
| is checked under its own box. They are kept encrypted and shown on no onboarding screen or
| email, to anybody, until Priya creates her account, which puts them on her tax and bank tab.
*/

/** The start of every encrypted value Laravel writes: `{"iv":` in base64. */
const ENCRYPTED = 'eyJpdiI6';

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

it('checks her numbers on her link, each under its own box, and lets her leave out a PAN or UAN she does not have', function () {
    TenantContext::run($this->meridian, fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate()));

    $token = theLastLinkSentTo('asha@personal.example');

    TenantContext::run($this->meridian, function () use ($token) {
        // An Aadhaar number in the PAN box, and every other box wrong or empty. Not a real
        // Aadhaar number and obviously nobody's: it passes the check digit.
        Livewire::test(AnswerThroughALink::class, ['token' => $token])
            ->set('answers.date_of_birth', '1998-05-14')
            ->set('answers.pan', '222233334444')
            ->set('answers.ifsc', 'HDFC1001234')
            ->set('answers.universal_account_number', '10012345')
            ->call('answer', 'approved')
            ->assertHasErrors(['answers.pan', 'answers.bank_account' => 'required', 'answers.ifsc', 'answers.universal_account_number'])
            ->assertSee('That looks like an Aadhaar number, which is never stored here.')
            ->assertSee('An IFSC is eleven letters and digits, the fifth a zero, like HDFC0001234.')
            ->assertSee('A UAN is twelve digits.')
            ->set('answers.pan', 'ABCPV12345')
            ->call('answer', 'approved')
            ->assertHasErrors(['answers.pan'])
            ->assertSee('A PAN is five letters, four digits and a letter, like ABCDE1234F.')
            // No PAN and no UAN, and the IFSC typed in small letters on a phone.
            ->set('answers.pan', '')
            ->set('answers.universal_account_number', '')
            ->set('answers.bank_account', '50100234567890')
            ->set('answers.ifsc', 'hdfc0001234')
            ->call('answer', 'approved')
            ->assertHasNoErrors()
            ->assertSee('your answer is recorded');

        expect(whatAshaWaitsOn())->toBe(['Manager review']);
    });
});

it('refuses a wrong number answered without a screen, and keeps the numbers encrypted', function () {
    TenantContext::run($this->meridian, fn () => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate()));

    $token = theLastLinkSentTo('asha@personal.example');
    $details = [
        'personal_email' => 'asha@personal.example',
        'personal_phone' => '+91 98100 00001',
        'date_of_birth' => '1998-05-14',
        'bank_account' => '50100234567890',
        'ifsc' => 'HDFC0001234',
    ];

    TenantContext::run($this->meridian, function () use ($token, $details) {
        expect(fn () => (new CaseEngine)->decideThroughALink($token, 'approved', [...$details, 'pan' => '222233334444']))
            ->toThrow(ProcessRefused::class, 'That looks like an Aadhaar number');

        (new CaseEngine)->decideThroughALink($token, 'approved', [...$details, 'pan' => 'ABCPV1234K']);

        $stored = ashasOnboarding()->liveSteps()->where('sequence', 2)->sole()->payload;
        $raw = (string) DB::table('case_steps')->where('case_id', ashasOnboarding()->getKey())->where('sequence', 2)->value('payload');

        expect($raw)->not->toContain('ABCPV1234K')->not->toContain('50100234567890')->not->toContain('HDFC0001234')
            ->and($stored['pan'])->toStartWith(ENCRYPTED)
            ->and(Crypt::decryptString($stored['pan']))->toBe('ABCPV1234K')
            ->and(Crypt::decryptString($stored['bank_account']))->toBe('50100234567890')
            ->and(Crypt::decryptString($stored['ifsc']))->toBe('HDFC0001234')
            ->and($stored)->not->toHaveKey('universal_account_number')
            // Everything else she answered is kept as it was, for the readers that need it.
            ->and($stored['date_of_birth'])->toBe('1998-05-14');
    });
});

it('shows her numbers on no onboarding screen or email, to anybody', function () {
    TenantContext::run($this->meridian, function () {
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        itAndAdminAreReady();
        $id = ashasOnboarding()->getKey();

        // Priya, who verifies and creates her; Chandni, who holds IT, Admin and reading tax
        // and bank numbers; and Rakesh, her manager.
        // Each page whole, with what Livewire keeps in it between clicks.
        $pages = collect(['priya', 'chandni', 'rakesh'])
            ->map(fn (string $first): string => Livewire::actingAs(whoMayHire($first))
                ->test(ViewCase::class, ['record' => $id])->assertOk()->html(false));

        // Her account step's card, with the panel of who she is above it.
        $pages->push(Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)->assertSee('Create the employee')->html(false));

        foreach ($pages as $page) {
            expect($page)->toContain('Asha Verma')
                ->not->toContain('ABCPV1234K')->not->toContain('50100234567890')->not->toContain('HDFC0001234')
                ->not->toContain(ENCRYPTED);
        }

        $everyEmail = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn ($sent) => $sent->getOriginalMessage()->getTextBody().$sent->getOriginalMessage()->getHtmlBody())
            ->implode("\n");

        expect($everyEmail)->not->toBeEmpty()
            ->not->toContain('ABCPV1234K')->not->toContain('50100234567890')->not->toContain('HDFC0001234')
            ->not->toContain(ENCRYPTED);
    });
});

it('leaves a number out of the boxes a step fills back, so it is typed again rather than filed twice', function () {
    TenantContext::run($this->meridian, function () {
        // HR verification checks the bank account too.
        $form = FormDefinition::factory()->named('hr_check', 'HR check')->create();
        FormField::factory()->on($form)->at(1)->asking('bank_account', 'Bank account number')->create();
        $form->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 5)->sole()->update(['form_definition_id' => $form->getKey()]);
        $draft->publish();

        ashaIsStarted();

        $engine = new CaseEngine;
        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 4, 'approved', whoMayHire('rakesh'));
        $engine->decide(ashasOnboarding(), 5, 'sent_back', whoMayHire('priya'), ['bank_account' => '50100999988887'], 'Check her start date with her.', 3);
        $engine->decide(ashasOnboarding(), 3, 'approved', whoMayHire('rakesh'));

        $id = ashasOnboarding()->getKey();

        // What Priya typed before sending it back is filled in for her, but not the number,
        // which went back encrypted and would be filed again as the number itself.
        $queue = Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class);

        expect($queue->get("answers.{$id}.5"))->toBe([])
            ->and($queue->html(false))->not->toContain(ENCRYPTED);
    });
});

it('leaves a number off the panel of what a request asked for', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('advance', 'Salary advance')->create();
        FormField::factory()->on($form)->at(1)->asking('reason', 'What it is for')->create();
        FormField::factory()->on($form)->at(2)->asking('bank_account', 'Pay it into')->create();
        $form->publish();

        $advance = ProcessTemplate::factory()->named('advance', 'Salary advance')->about('none')->create();
        ProcessStep::factory()->of($advance)->at(1, 1)->named('Ask')->asking($form)
            ->heldByWhoeverStartedIt()->offering('approved')->create();
        ProcessStep::factory()->of($advance)->at(2, 2)->named('Approve')
            ->heldByTheRoleAnywhere('hr_head')->offering('approved')->create();
        $advance->publish();

        $engine = new CaseEngine;
        $case = $engine->open($advance, by: whoMayHire('priya'));
        $engine->decide($case, 1, 'approved', whoMayHire('priya'), ['reason' => 'School fees', 'bank_account' => '50100234567890']);

        expect((new SubjectPanel)->of($case->fresh())['facts'])->toBe(['What it is for' => 'School fees']);
    });
});

it('keeps a document asked for under one of those names as a document', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('travel', 'Travel advance')->create();
        FormField::factory()->on($form)->at(1)->asking('passport', 'Passport, scanned', FormField::File)->create();
        $form->publish();

        $travel = ProcessTemplate::factory()->named('travel', 'Travel advance')->about('none')->create();
        ProcessStep::factory()->of($travel)->at(1, 1)->named('Ask')->asking($form)
            ->heldByWhoeverStartedIt()->offering('approved')->create();
        ProcessStep::factory()->of($travel)->at(2, 2)->named('Approve')
            ->heldByTheRoleAnywhere('hr_head')->offering('approved')->create();
        $travel->publish();

        $engine = new CaseEngine;
        $case = $engine->open($travel, by: whoMayHire('priya'));
        $engine->decide($case, 1, 'approved', whoMayHire('priya'), [
            'passport' => UploadedFile::fake()->create('passport.pdf', 120, 'application/pdf'),
        ]);

        expect($case->liveSteps()->where('sequence', 1)->sole()->payload['passport']['name'])->toBe('passport.pdf');
    });
});

it('puts her numbers on her tax and bank tab when her account is created, and no row for a UAN she did not give', function () {
    TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');

        ashaIsAppointed($joining);
        itAndAdminAreReady();

        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));

        priyaCreatesAsha();

        $asha = User::query()->where('work_email', 'asha@meridian.test')->sole();

        expect($asha->statutoryIds()->orderBy('type')->get()->mapWithKeys(fn ($number) => [$number->type => $number->value])->all())
            ->toBe([
                'bank_account' => '50100234567890',
                'ifsc' => 'HDFC0001234',
                'pan' => 'ABCPV1234K',
            ])
            ->and($asha->statutoryIds()->pluck('country')->unique()->all())->toBe(['IN']);
    });
});

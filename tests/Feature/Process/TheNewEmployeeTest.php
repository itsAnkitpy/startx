<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\ResetPassword;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\DocumentLink;
use App\Models\EmploymentRecord;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\PasswordLink;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\NewEmployee;
use App\Process\Onboarding;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Filament\Auth\Notifications\ResetPassword as FilamentResetPassword;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
| The appointment letter and the new employee (module 10 step 4).
|
| Asha accepts her offer. Priya issues her appointment letter, which Asha marks received
| through the documents link at her personal address. IT and Admin, both Chandni here, get
| ready side by side. From her joining date Priya creates her account: the code comes from
| Meridian's pattern, everything Asha typed is in her record, and her work address gets a link
| to set her own password. "Forgot password" gives a fresh one.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    Storage::fake(config('startx.documents_disk'));
});

/** The last link to her documents sent to this address. */
function theDocumentsTokenSentTo(string $address): ?string
{
    return collect(mailsTo($address))
        ->map(fn (string $mail): ?string => preg_match('~/documents/([A-Za-z0-9]{48})~', $mail, $found) ? $found[1] : null)
        ->filter()->last();
}

/** The last link to set a password sent to this address, as the whole address. */
function thePasswordLinkSentTo(string $address): ?string
{
    return collect(Mail::mailer()->getSymfonyTransport()->messages())
        ->filter(fn ($sent) => $sent->getEnvelope()->getRecipients()[0]->getAddress() === $address)
        ->map(fn ($sent): ?string => preg_match(
            '~https?://[^\s"<>\]]+/admin/password-reset/reset\?[^\s"<>\]]+~',
            html_entity_decode((string) $sent->getOriginalMessage()->getHtmlBody()),
            $found,
        ) ? $found[0] : null)
        ->filter()->last();
}

it('issues her appointment letter after she accepts, for her to mark received through the documents link', function () {
    [$token, $id, $letter] = TenantContext::run($this->meridian, function () {
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));

        $letter = IssuedDocument::query()->where('kind', IssuedDocument::AppointmentLetter)->sole();
        $mail = collect(mailsTo('asha@personal.example'))->last();

        expect(Storage::disk(config('startx.documents_disk'))->exists($letter->path))->toBeTrue()
            ->and($letter->openedBy())->toBe('viewOffer')
            ->and($mail)->toContain('has issued your appointment letter.')
            ->not->toContain('offer letter')
            ->and(whatAshaWaitsOn())->toBe(['IT gets ready', 'Admin gets ready']);

        // HR may send her a fresh one while it waits, as for a leaver's documents.
        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->callAction('sendAFreshLink')
            ->assertNotified('A fresh link is on its way to Asha Verma');

        expect(collect(mailsTo('asha@personal.example'))->last())
            ->toContain('has issued your appointment letter.')
            ->not->toContain('offer letter');

        return [theDocumentsTokenSentTo('asha@personal.example'), $letter->case_id, $letter];
    });

    $this->get(onMeridiansSite('documents/'.$token))
        ->assertSuccessful()
        ->assertSee('as part of your')
        ->assertSee('joining')
        ->assertSee('Appointment letter')
        ->assertDontSee('Offer letter');

    $this->post(onMeridiansSite('documents/'.$token.'/'.$letter->getKey()), ['answer' => 'received'])->assertSuccessful();

    TenantContext::run($this->meridian, function () use ($id) {
        $answered = IssuedDocument::query()->where('kind', IssuedDocument::AppointmentLetter)->sole();
        $event = ProcessCase::query()->find($id)->events()->where('type', 'document_answered')->sole();

        expect($answered->answer)->toBe('received')
            ->and($event->payload['answered_by']['name'])->toBe('Asha Verma')
            ->and(implode("\n", mailsTo('priya@meridian.test')))->toContain('Appointment letter: received on')
            ->not->toContain('Offer letter:');
    });
});

it('closes her documents link, and sends no fresh one, once her onboarding is cancelled', function () {
    [$token, $letter, $links] = TenantContext::run($this->meridian, function () {
        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $token = theDocumentsTokenSentTo('asha@personal.example');

        (new CaseEngine)->cancel(ashasOnboarding(), whoMayHire('priya'), 'She took another offer.');

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => ashasOnboarding()->getKey()])
            ->assertActionHidden('sendAFreshLink');

        return [$token, IssuedDocument::query()->where('kind', IssuedDocument::AppointmentLetter)->sole(), DocumentLink::query()->count()];
    });

    $this->get(onMeridiansSite('documents/'.$token))->assertForbidden()->assertDontSee('Appointment letter');
    $this->get(onMeridiansSite('documents/'.$token.'/'.$letter->getKey()))->assertForbidden();
    $this->post(onMeridiansSite('documents/'.$token.'/'.$letter->getKey()), ['answer' => 'received'])->assertForbidden();
    $this->post(onMeridiansSite('documents/'.$token.'/again'))->assertForbidden();

    TenantContext::run($this->meridian, function () use ($links) {
        expect(IssuedDocument::query()->where('kind', IssuedDocument::AppointmentLetter)->sole()->answer)->toBeNull()
            ->and(DocumentLink::query()->count())->toBe($links);
    });
});

it('creates her account only from her joining date, with the code from the pattern and nothing typed twice', function () {
    TenantContext::run($this->meridian, function () {
        app(Settings::class)->set(NewEmployee::CodePrefix, 'MER-');
        $joining = now()->addDays(10)->format('Y-m-d');

        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $id = ashasOnboarding()->getKey();
        $day = CarbonImmutable::parse($joining)->format('j F Y');

        expect(fn () => priyaCreatesAsha())->toThrow(ProcessRefused::class, "Asha Verma's account can be created from {$day}, the joining date.");

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->assertSee("Asha Verma's account can be created from {$day}")
            ->assertDontSee('Create the account')
            ->assertSet("answers.{$id}.11.employee_code", 'MER-0001');

        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->assertDontSee("Asha Verma's account can be created from")
            ->assertSee('Create the account')
            ->set("answers.{$id}.11.work_email", 'Asha@Meridian.test')
            ->set("answers.{$id}.11.employee_code", '')
            ->call('decide', $id, 11, 'approved')
            ->assertNotified("Asha Verma's account was created. A link to set their password went to their work email.");

        $asha = User::query()->where('work_email', 'asha@meridian.test')->sole();
        $job = EmploymentRecord::currentFor($asha);
        $case = ashasOnboarding();

        expect($asha->name)->toBe('Asha Verma')
            ->and($asha->date_of_birth->format('Y-m-d'))->toBe('1998-05-14')
            ->and($asha->personal_email)->toBe('asha@personal.example')
            ->and($asha->personal_phone)->toBe('+91 98100 00001')
            ->and($asha->active)->toBeTrue()
            ->and($asha->roleAssignments()->with('role')->get()->pluck('role.key')->all())->toBe(['employee'])
            ->and($job->employee_code)->toBe('MER-0001')
            ->and($job->joining_date->format('Y-m-d'))->toBe($joining)
            ->and($job->orgUnit->name)->toBe('Shimla branch')
            ->and($job->designation->name)->toBe('Operations Officer')
            ->and($job->office->name)->toBe('Shimla office')
            ->and($job->reports_to_id)->toBe(whoMayHire('rakesh')->getKey())
            ->and($job->employment_status)->toBe('probation')
            ->and($job->recorded_by)->toBe(whoMayHire('priya')->getKey())
            ->and($case->subject_user_id)->toBe($asha->getKey())
            ->and($case->subject_employment_record_id)->toBe($job->getKey())
            ->and($case->state)->toBe(ProcessCase::Closed)
            ->and($case->liveSteps()->where('sequence', 11)->sole()->payload['employee_code'])->toBe('MER-0001')
            ->and((new CaseHistory)->changesSinceItOpened($case)[0])
            ->toContain('Account created for Asha Verma, employee code MER-0001, by Priya Nair')
            ->toContain('A link to set their password went to asha@meridian.test.')
            ->and((new NewEmployee)->nextCode())->toBe('MER-0002')
            ->and(thePasswordLinkSentTo('asha@meridian.test'))->toStartWith(onMeridiansSite('admin/password-reset/reset?'))
            ->and(collect(mailsTo('asha@meridian.test'))->last())->toContain('Meridian Logistics — set your password');

        Livewire::actingAs(whoMayHire('priya'))->test(ViewCase::class, ['record' => $case->getKey()])
            ->assertSee('Account created by Priya Nair on');

        // The case is now about her, so it no longer offers what an exit's leaver is owed.
        expect(whoMayHire('chandni')->can('settleHandover', $case))->toBeFalse()
            ->and(whoMayHire('chandni')->can('issueAfterClose', $case))->toBeFalse();
    });
});

it('creates her with no sign-in and no password link when the work email is left empty', function () {
    TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $id = ashasOnboarding()->getKey();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));

        // Asha joins the packing floor and never signs in (module 10.2, P1).
        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->set("answers.{$id}.11.work_email", '')
            ->call('decide', $id, 11, 'approved')
            ->assertNotified("Asha Verma's account was created. No sign-in: no work email given.");

        $asha = User::query()->where('personal_email', 'asha@personal.example')->sole();
        $sent = Mail::mailer()->getSymfonyTransport()->messages()
            ->map(fn ($message) => $message->getOriginalMessage()->getSubject());

        expect($asha->work_email)->toBeNull()
            ->and(ashasOnboarding()->state)->toBe(ProcessCase::Closed)
            ->and((new CaseHistory)->changesSinceItOpened(ashasOnboarding())[0])
            ->toContain('Account created for Asha Verma')
            ->toEndWith('No sign-in: no work email given.')
            ->and($sent->filter(fn (string $subject): bool => str_contains($subject, 'set your password'))->all())->toBe([]);
    });
});

it('gives the code after the highest on the company\'s pattern, padded to its digits', function () {
    TenantContext::run($this->meridian, function () {
        $settings = app(Settings::class);
        $settings->set(NewEmployee::CodePrefix, 'MER-');
        $settings->set(NewEmployee::CodeDigits, 3);
        EmploymentRecord::query()->whereKey(EmploymentRecord::currentFor(whoMayHire('deepak'))->getKey())->update(['employee_code' => 'MER-041']);
        EmploymentRecord::query()->whereKey(EmploymentRecord::currentFor(whoMayHire('rohit'))->getKey())->update(['employee_code' => 'MER-9X']);

        expect((new NewEmployee)->nextCode())->toBe('MER-042');
    });
});

it('creates her once however often the button is pressed', function () {
    TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));

        priyaCreatesAsha();

        expect(fn () => priyaCreatesAsha())->toThrow(ProcessRefused::class)
            ->and(User::query()->where('work_email', 'asha@meridian.test')->count())->toBe(1);
    });
});

it('creates her account from the queue when the company\'s form asks no code, giving the next one', function () {
    TenantContext::run($this->meridian, function () {
        $form = FormDefinition::factory()->named('new_employee_no_code', 'The new employee')->create();
        FormField::factory()->on($form)->at(1)->required()->asking(NewEmployee::WorkEmail, 'Work email')->create();
        $form->publish();

        $draft = (new Onboarding)->process()->draftNextVersion();
        $draft->steps()->where('sequence', 11)->sole()->update(['form_definition_id' => $form->getKey()]);
        $draft->fresh()->publish();

        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        $id = ashasOnboarding()->getKey();
        $next = (new NewEmployee)->nextCode();

        Livewire::actingAs(whoMayHire('priya'))->test(MyQueue::class)
            ->set("answers.{$id}.11.work_email", 'asha@meridian.test')
            ->call('decide', $id, 11, 'approved')
            ->assertNotified("Asha Verma's account was created. A link to set their password went to their work email.");

        expect(EmploymentRecord::currentFor(User::query()->where('work_email', 'asha@meridian.test')->sole())->employee_code)
            ->toBe($next);
    });
});

it('refuses a work email or a code somebody here already has, naming them, and creates nothing', function (Closure $answers, string $said) {
    TenantContext::run($this->meridian, function () use ($answers, $said) {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        $people = User::query()->count();

        expect(fn () => priyaCreatesAsha($answers()))->toThrow(ProcessRefused::class, $said)
            ->and(User::query()->count())->toBe($people)
            ->and(ashasOnboarding()->subject_user_id)->toBeNull()
            ->and(ashasOnboarding()->state)->toBe(ProcessCase::Open);
    });
})->with([
    'a work email' => [fn () => ['work_email' => 'Deepak@meridian.test'], "deepak@meridian.test is already Deepak Iyer's work email."],
    'a code' => [fn () => ['employee_code' => EmploymentRecord::currentFor(whoMayHire('deepak'))->employee_code], "is already Deepak Iyer's employee code."],
    'not an address' => [fn () => ['work_email' => 'asha at meridian'], '"asha at meridian" is not an email address.'],
]);

it('has the database refuse a code somebody holds, and an appointment letter answered any way but received', function () {
    TenantContext::run($this->meridian, function () {
        $deepaks = EmploymentRecord::currentFor(whoMayHire('deepak'))->employee_code;

        // Each in a transaction of its own, so the refusal leaves the test's open.
        expect(fn () => DB::transaction(fn () => EmploymentRecord::query()->whereKey(EmploymentRecord::currentFor(whoMayHire('rohit'))->getKey())
            ->update(['employee_code' => $deepaks])))
            ->toThrow(QueryException::class, 'employment_records_one_person_per_code');

        ashaIsAppointed(now()->addDays(10)->format('Y-m-d'));
        $letter = IssuedDocument::query()->where('kind', IssuedDocument::AppointmentLetter)->sole();

        expect(fn () => DB::transaction(fn () => DB::table('issued_documents')->where('id', $letter->getKey())
            ->update(['answer' => 'accepted', 'answered_at' => now()])))
            ->toThrow(QueryException::class, 'issued_documents_answer_fits_the_kind');
    });
});

it('refuses to start an onboarding for somebody already here, or who was, by their personal email', function () {
    TenantContext::run($this->meridian, function () {
        $rohit = whoMayHire('rohit');
        EmploymentRecord::query()->whereKey(EmploymentRecord::currentFor($rohit)->getKey())->update(['last_working_day' => '2026-11-30']);
        $rohit->forceFill(['active' => false])->save();
        $start = fn (string $email) => (new Onboarding)->start(theApprovedRequest(), whoMayHire('anjali'), aCandidate(['personal_email' => $email]));

        expect(fn () => $start('Deepak@personal.example'))->toThrow(ProcessRefused::class, 'Deepak Iyer already works here')
            ->and(fn () => $start('rohit@personal.example'))
            ->toThrow(ProcessRefused::class, 'Rohit Menon worked here before, until 30 November 2026')
            ->and(ProcessCase::query()->whereNotNull('hiring_request_id')->exists())->toBeFalse();
    });
});

it('refuses her account when somebody who left had her name and date of birth', function () {
    TenantContext::run($this->meridian, function () {
        User::factory()->named('Asha Verma')->create([
            'date_of_birth' => '1998-05-14',
            'personal_email' => 'asha.verma.old@personal.example',
            'active' => false,
        ]);
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));

        expect(fn () => priyaCreatesAsha())->toThrow(ProcessRefused::class, 'Asha Verma worked here before')
            ->and(User::query()->where('work_email', 'asha@meridian.test')->exists())->toBeFalse();
    });
});

it('lets her set her own password once from the link, which then lapses, and sign in with it', function () {
    [$link, $email] = TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        priyaCreatesAsha();

        return [thePasswordLinkSentTo('asha@meridian.test'), 'asha@meridian.test'];
    });

    // Headed for a first password as much as a forgotten one.
    $this->get($link)->assertSuccessful()->assertSee('Set your password')->assertDontSee('Reset your password');
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    TenantContext::run($this->meridian, function () use ($query, $email) {
        $reset = fn (string $password) => Livewire::test(ResetPassword::class, ['email' => $query['email'], 'token' => $query['token']])
            ->set('password', $password)
            ->set('passwordConfirmation', $password)
            ->call('resetPassword');

        $reset('a-long-new-password-1');

        expect(Auth::guard('web')->validate(['work_email' => $email, 'password' => 'a-long-new-password-1']))->toBeTrue();

        // Used once: the same link again changes nothing, and says so in plain words.
        $reset('somebody-elses-password-2')
            ->assertNotified('This link has already been used, or has run out. Press "Forgot password" on the sign-in page for a new one.');

        expect(Auth::guard('web')->validate(['work_email' => $email, 'password' => 'somebody-elses-password-2']))->toBeFalse();
    });
});

it('keeps the first link working for a day, and no longer', function () {
    [$query, $email] = TenantContext::run($this->meridian, function () {
        $joining = now()->addDays(10)->format('Y-m-d');
        ashaIsAppointed($joining);
        itAndAdminAreReady();
        $this->travelTo(CarbonImmutable::parse($joining.' 09:00', $this->meridian->timezone));
        priyaCreatesAsha();
        parse_str((string) parse_url(thePasswordLinkSentTo('asha@meridian.test'), PHP_URL_QUERY), $query);

        return [$query, 'asha@meridian.test'];
    });

    $this->travel(23)->hours();

    TenantContext::run($this->meridian, function () use ($query, $email) {
        expect(Password::broker()->tokenExists(User::query()->where('work_email', $email)->sole(), $query['token']))->toBeTrue();
    });

    $this->travel(2)->hours();

    TenantContext::run($this->meridian, function () use ($query, $email) {
        Livewire::test(ResetPassword::class, ['email' => $query['email'], 'token' => $query['token']])
            ->set('password', 'a-long-new-password-1')
            ->set('passwordConfirmation', 'a-long-new-password-1')
            ->call('resetPassword');

        expect(Auth::guard('web')->validate(['work_email' => $email, 'password' => 'a-long-new-password-1']))->toBeFalse();
    });
});

it('says the same on "Forgot password" whether or not an address has an account here', function (string $typed) {
    TenantContext::run($this->meridian, function () use ($typed) {
        Livewire::test(RequestPasswordReset::class)
            ->set('data.email', $typed)
            ->call('request')
            ->assertNotified(__('passwords.sent'))
            ->assertSet('data.email', null);
    });
})->with([
    'an account' => 'rakesh@meridian.test',
    'no account' => 'nobody@meridian.test',
    'an account switched off' => 'rohit@meridian.test',
]);

it('sends a fresh link on "Forgot password" to an account, at once, and nothing for a stranger', function () {
    // Sent while the request runs, never queued: a queued job runs with no company in scope,
    // and the reset table refuses to work without one.
    expect(app(FilamentResetPassword::class, ['token' => 'x']))->toBeInstanceOf(PasswordLink::class)
        ->not->toBeInstanceOf(ShouldQueue::class);

    TenantContext::run($this->meridian, function () {
        Livewire::test(RequestPasswordReset::class)->set('data.email', 'rakesh@meridian.test')->call('request');

        expect(thePasswordLinkSentTo('rakesh@meridian.test'))->toContain('/admin/password-reset/reset?email=rakesh%40meridian.test')
            ->and(collect(mailsTo('rakesh@meridian.test'))->last())
            ->toStartWith('Set a new password')
            ->toContain('The link works once, for the next 24 hours.')
            ->not->toContain('minutes');

        // A second ask in the same minute is refused by the reset table, and still reads as sent.
        Livewire::test(RequestPasswordReset::class)->set('data.email', 'rakesh@meridian.test')->call('request')
            ->assertNotified(__('passwords.sent'));

        Livewire::test(RequestPasswordReset::class)->set('data.email', 'nobody@meridian.test')->call('request');

        expect(mailsTo('nobody@meridian.test'))->toBe([]);
    });
});

it('refuses to publish a step creating the person that would run at the wrong moment or with nothing to sign in with', function (Closure $breakIt, string $said) {
    TenantContext::run($this->meridian, function () use ($breakIt, $said) {
        $draft = $breakIt();

        expect(fn () => $draft->fresh()->publish())->toThrow(ProcessRefused::class, $said);
    });
})->with([
    'before another step' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 8)->sole()->update(['on_complete' => [['create' => 'person']]])),
        'creates the person, so it runs last and on its own',
    ],
    'answered through a link' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 11)->sole()->update(['participant_kind' => 'external'])),
        'creates the person, which only an employee can answer, not a link',
    ],
    'held by somebody with no account' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 11)->sole()->update(['assignee_rule' => ['kind' => 'external']])),
        'creates the person, which only an employee can answer, not a link',
    ],
    'asking no work email' => [
        fn () => tap((new Onboarding)->process()->draftNextVersion(), fn (ProcessTemplate $draft) => $draft->steps()
            ->where('sequence', 11)->sole()->update(['form_definition_id' => null])),
        'creates the person, so it has to ask for their work email',
    ],
    'on an exit' => [
        fn () => tap(ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->draftNextVersion(),
            fn (ProcessTemplate $draft) => $draft->steps()->orderByDesc('sequence')->first()->update(['on_complete' => [['create' => 'person']]])),
        'creates the person, which only an onboarding can do',
    ],
]);

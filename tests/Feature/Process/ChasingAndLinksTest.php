<?php

use App\Exceptions\ProcessRefused;
use App\Filament\Pages\AnswerThroughALink;
use App\Models\CaseEvent;
use App\Models\CaseStep;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\RoleAssignment;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AssigneeResolver;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\FlatFile;
use App\Process\PublishCheck;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| What happens when a step blows its deadline, and how somebody with no login answers one.
|
| Run against the demo company as it is seeded, like the queue screen's own tests, so what
| is checked here is the thing Ankit can open rather than a fixture built to agree with it.
| Anjali's exit is five days old against a two-day clearance, and Rakesh's is cleared by
| everybody who works there and waiting on Rakesh himself through a link.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();
});

/** Somebody from the demo company, by first name. */
function whoWorksAtMeridian(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** An exit by the first name of whoever it is about. */
function theExitOf(string $first): ProcessCase
{
    return ProcessCase::query()->whereRelation('subject', 'first_name', $first)->sole();
}

/**
 * The names of the steps waiting on somebody. A hiring request is about a vacancy rather
 * than a person, so it is listed by the process it runs on.
 */
function stepsWaitingOn(User $person): array
{
    return (new AvailableSteps)->waitingOn($person)
        ->map(fn ($waiting) => $waiting->step->name.' — '
            .($waiting->case->subject?->name ?? $waiting->case->template->name))
        ->sort()->values()->all();
}

/** A fresh link for a step, reduced to the token in its address. */
function tokenForStep(ProcessCase $case, int $sequence): string
{
    return basename((new StepLink)->issue($case, $sequence));
}

/**
 * Every address a link was actually sent to.
 *
 * Read off the mailer the test environment already uses rather than through `Mail::fake()`,
 * which only collects messages built as their own class.
 *
 * **Narrowed to the messages carrying a link**, and it was not always: from module 06
 * opening a case also writes to the person it is about and closing one writes to whoever
 * raised it, so counting every message the application sent stopped being a statement about
 * links. Filtered on the link's own path rather than on its wording, because the wording is
 * the one thing about a message that can change.
 *
 * @return list<string>
 */
function addressesSentALink(): array
{
    return Mail::mailer()->getSymfonyTransport()->messages()
        ->filter(fn ($sent) => str_contains((string) $sent->getOriginalMessage()->getTextBody(), '/step/'))
        ->map(fn ($sent) => $sent->getEnvelope()->getRecipients()[0]->getAddress())
        ->values()->all();
}

/** That client company's own address, with a path on it. */
function atMeridiansAddress(string $path): string
{
    return 'http://'.MeridianSeeder::Slug.'.'.config('tenancy.central_domain').'/'.ltrim($path, '/');
}

/** The form on the page a link opens, as whoever holds the link meets it. */
function theFormOn(string $token): Testable
{
    return Livewire::test(AnswerThroughALink::class, ['token' => $token]);
}

/** What the page a link opens holds of its form, which its every later request sends back. */
function theFormAsSent(TestResponse $page): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $found);

    return html_entity_decode($found[1], ENT_QUOTES);
}

/**
 * A request from that form to Livewire's own address at a company, the way the browser
 * sends one.
 *
 * @param  array<string, mixed>  $updates
 * @param  list<array{method: string, params: list<mixed>}>  $calls
 * @return array{0: string, 1: array<string, mixed>, 2: array<string, string>}
 */
function aRequestFromTheForm(string $form, string $company, array $updates = [], array $calls = []): array
{
    return [
        'http://'.$company.'.'.config('tenancy.central_domain').Livewire::getUpdateUri(),
        ['components' => [['snapshot' => $form, 'updates' => $updates, 'calls' => $calls]]],
        ['X-Livewire' => 'true'],
    ];
}

/** Makes a link that still works run out of time. */
function runsOutOfTime(string $token): void
{
    $link = (new StepLink)->find($token);
    $held = $link->external_assignee;
    $held['expires_at'] = now()->subMinute()->toIso8601String();
    $link->forceFill(['external_assignee' => $held])->save();
}

/**
 * A second process of Meridian's whose one step is answered through a link and whose form
 * insists on an answer, started about Rakesh. Their exit's own questions are optional until
 * one of them is answered, so it cannot show this.
 */
function anAssetReturn(): ProcessCase
{
    $form = FormDefinition::factory()->named('return_confirmation', 'Return confirmation')->create();

    FormField::factory()->on($form)->at(1)->required()
        ->asking('everything_returned', 'Everything returned', FormField::Boolean)->create();

    $form->publish();

    $template = ProcessTemplate::factory()->named('asset_return', 'Asset return')->about('employee')->create();

    ProcessStep::factory()->of($template)->at(1, 1)->named('Leaver confirms what came back')
        ->asking($form)->external()->offering('approved', 'rejected')->create();

    $template->publish();

    return (new CaseEngine)->open(
        $template->fresh(), whoWorksAtMeridian('rakesh'), whoWorksAtMeridian('chandni')
    );
}

it('adds the escalation target to an overdue step and takes it from nobody', function () {
    TenantContext::run($this->meridian, function () {
        // Anjali's clearance is five days past a two-day target, so it widens to the HR
        // director over the whole company.
        expect(stepsWaitingOn(whoWorksAtMeridian('chandni')))
            ->toContain('HR clearance — Anjali Rao');

        // And the two people it belonged to still have it. Nobody escapes an overdue step
        // by escalating it, which is the whole rule.
        expect(stepsWaitingOn(whoWorksAtMeridian('rakesh')))
            ->toContain('HR clearance — Anjali Rao')
            ->and(stepsWaitingOn(whoWorksAtMeridian('priya')))
            ->toContain('HR clearance — Anjali Rao');

        // Widening the list is not a decoration: the engine lets her act on it, asked the
        // same question again at the moment of acting.
        $decided = (new CaseEngine)->decide(
            theExitOf('Anjali'), 2, 'approved', whoWorksAtMeridian('chandni'),
            ['id_card_returned' => true]
        );

        expect($decided->outcome)->toBe('approved');
    });
});

it('leaves a step alone until its deadline has actually passed', function () {
    TenantContext::run($this->meridian, function () {
        // Deepak's exit was accepted just now, so its clearance is nobody's but the two who
        // hold HR head in Shimla. A widening that happened on every step would prove
        // nothing at all about the widening above.
        expect(stepsWaitingOn(whoWorksAtMeridian('chandni')))
            ->not->toContain('HR clearance — Deepak Iyer');

        expect(fn () => (new CaseEngine)->decide(
            theExitOf('Deepak'), 2, 'approved', whoWorksAtMeridian('chandni')
        ))->toThrow(ProcessRefused::class, 'is not yours to act on');
    });
});

it('does not fall to the company stand-in when the escalation finds nobody', function () {
    TenantContext::run($this->meridian, function () {
        // Nobody is HR director any more, so Anjali's overdue clearance has nowhere to
        // widen to. Chandni is the company's stand-in, and an overdue step must not reach
        // her that way — the stand-in is for a step nobody holds, and two people hold this.
        RoleAssignment::query()->whereRelation('role', 'key', 'hr_director')->delete();

        expect(stepsWaitingOn(whoWorksAtMeridian('chandni')))
            ->not->toContain('HR clearance — Anjali Rao')
            ->and(stepsWaitingOn(whoWorksAtMeridian('rakesh')))
            ->toContain('HR clearance — Anjali Rao');
    });
});

it('refuses to publish a step that goes nowhere real when it runs late', function () {
    TenantContext::run($this->meridian, function () {
        $draft = ProcessTemplate::factory()->named('nonsense', 'Nonsense')->about('employee')->create();

        ProcessStep::factory()->of($draft)->at(1, 1)->named('Clearance')
            ->heldByTheRole('hr_head')->dueIn(24)
            ->escalatingTo(['kind' => 'whoever_is_around'])->create();

        // And a second one whose escalation could never fire, because the step has no time
        // limit for it to be late against.
        ProcessStep::factory()->of($draft)->at(2, 2)->named('Sign-off')
            ->heldByTheRole('hr_head')
            ->escalatingTo(['kind' => 'role_global', 'role' => 'hr_director'])->create();

        $problems = (new PublishCheck($draft->fresh()))->problems();

        expect($problems)->toHaveCount(2)
            ->and($problems[0])->toContain('does not say who it goes to when it runs late in a way this product knows')
            ->and($problems[1])->toContain('has no time limit of its own');
    });
});

it('refuses to publish a step that both waits on a link and escalates to an employee', function () {
    TenantContext::run($this->meridian, function () {
        $draft = ProcessTemplate::factory()->named('nonsense', 'Nonsense')->about('employee')->create();

        ProcessStep::factory()->of($draft)->at(1, 1)->named('Candidate confirms')
            ->external()->dueIn(24)
            ->escalatingTo(['kind' => 'role_global', 'role' => 'hr_director'])->create();

        expect((new PublishCheck($draft->fresh()))->problems()[0])
            ->toContain('Only the person the link was sent to can answer it');
    });
});

it('registers no scheduled pass of its own beside module 06 own', function () {
    // The one scheduled pass in the whole system belongs to module 06, and two passes
    // walking the same overdue work means either two chase-ups or each assuming the other
    // is doing it. Read from the source rather than from a list that only fills in once
    // something has registered.
    $written = [];

    foreach (['app', 'routes', 'bootstrap', 'database'] as $where) {
        exec('grep -rlE "Schedule::|->schedule\(|withSchedule" '.base_path($where).' 2>/dev/null', $written, $ignored);
    }

    expect($written)->toBeEmpty();

    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('steps:chase')
        ->and(app(Schedule::class)->events())->toHaveCount(1);
});

it('sends a link to the leaver personal address and lets them answer once', function () {
    $sent = TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');

        // Everybody who works there has already cleared it, and what is left of the
        // clearances is his own.
        expect(stepsWaitingOn(whoWorksAtMeridian('chandni')))
            ->not->toContain('Leaver confirms the handover — Rakesh Menon');

        return [tokenForStep($rakeshs, 4), $rakeshs->getKey()];
    });

    // Seeding sent every leaver whose clearances are open one, Rakesh included, and this
    // is his second — every one to the person's own address, none needing anybody to type it.
    expect(addressesSentALink())->toBe([
        'anjali@personal.example', 'deepak@personal.example', 'rohit@personal.example',
        'rakesh@personal.example', 'rakesh@personal.example',
    ]);

    $this->get(atMeridiansAddress('step/'.$sent[0]))
        ->assertOk()
        ->assertSee('Leaver confirms the handover')
        ->assertSee('Anything you want on the record');

    TenantContext::run($this->meridian, function () use ($sent) {
        theFormOn($sent[0])
            ->set('answers.note', 'All handed over.')
            ->call('answer', 'approved')
            ->assertHasNoErrors()
            ->assertSee('your answer is recorded')
            ->assertDontSee('Anything you want on the record');

        $answered = CaseStep::query()->where('case_id', $sent[1])->where('sequence', 4)
            ->whereNull('superseded_at')->sole();

        // Recorded against the address and never against an employee, which is what the
        // history has to be able to say a year later.
        expect($answered->outcome)->toBe('approved')
            ->and($answered->assignee_id)->toBeNull()
            ->and($answered->external_assignee['email'])->toBe('rakesh@personal.example')
            ->and($answered->payload['note'])->toBe('All handed over.');

        // The last thing recorded against the case, which is his answer — the steps
        // answered before it were recorded against the employees who gave them.
        $line = CaseEvent::query()->where('case_id', $sent[1])->where('type', 'step_acted')
            ->latest('id')->first();

        expect($line->actor_id)->toBeNull()
            ->and($line->payload['answered_by']['email'])->toBe('rakesh@personal.example');

        // His was the last clearance, so the exit now waits on HR's final check.
        expect(ProcessCase::query()->whereKey($sent[1])->sole()->closed_at)->toBeNull()
            ->and(stepsWaitingOn(whoWorksAtMeridian('priya')))->toContain('HR final check — Rakesh Menon');
    });

    // The second try, whoever is holding the address by then.
    $this->get(atMeridiansAddress('step/'.$sent[0]))
        ->assertForbidden()
        ->assertSee('This link no longer opens');
});

it('stops opening once it has been opened its permitted number of times, and the last can still be answered from', function () {
    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));

    for ($opened = 0; $opened < StepLink::Opens; $opened++) {
        $this->get(atMeridiansAddress('step/'.$token))->assertOk();
    }

    $this->get(atMeridiansAddress('step/'.$token))
        ->assertForbidden()
        ->assertSee('This link no longer opens');

    // Out of opens and still inside its time limit, so it is the count that stopped it, and
    // the page his fifth open drew still takes his answer.
    TenantContext::run($this->meridian, function () use ($token) {
        theFormOn($token)->set('answers.note', 'All handed over.')->call('answer', 'approved')
            ->assertSee('your answer is recorded');
    });
});

it('stops working once its time is up', function () {
    $token = TenantContext::run($this->meridian, function () {
        $token = tokenForStep(theExitOf('Rakesh'), 4);

        $link = theExitOf('Rakesh')->steps()->where('sequence', 4)->whereNull('superseded_at')->sole();
        $held = $link->external_assignee;
        $held['expires_at'] = now()->subMinute()->toIso8601String();
        $link->forceFill(['external_assignee' => $held])->save();

        return $token;
    });

    // Never opened, so it is the clock that stopped it and not the count.
    $this->get(atMeridiansAddress('step/'.$token))
        ->assertForbidden()
        ->assertSee('This link no longer opens')
        ->assertSee('Send me a new link');
});

it('issues a fresh link to the same address without an employee touching the case', function () {
    $dead = TenantContext::run($this->meridian, function () {
        $token = tokenForStep(theExitOf('Rakesh'), 4);

        $link = theExitOf('Rakesh')->steps()->where('sequence', 4)->whereNull('superseded_at')->sole();
        $held = $link->external_assignee;
        $held['expires_at'] = now()->subMinute()->toIso8601String();
        $link->forceFill(['external_assignee' => $held])->save();

        return $token;
    });

    $this->post(atMeridiansAddress('step/'.$dead.'/again'))
        ->assertOk()
        ->assertSee('A new link is on its way');

    // Every message so far to the address already on the record — the seeded one, the one
    // this test sent, and the one asked for from a dead link — beside the other leavers'
    // seeded ones. Nobody typed an address and no employee opened the case to change
    // anything.
    expect(array_values(array_filter(addressesSentALink(), fn (string $to) => $to === 'rakesh@personal.example')))
        ->toBe(array_fill(0, 3, 'rakesh@personal.example'));

    TenantContext::run($this->meridian, function () {
        $live = theExitOf('Rakesh')->steps()->where('sequence', 4)->whereNull('superseded_at')->sole();

        expect($live->external_assignee['email'])->toBe('rakesh@personal.example')
            ->and(theExitOf('Rakesh')->steps()->where('sequence', 4)->whereNotNull('superseded_at')->count())->toBe(2);
    });

    // The dead one stays dead, so asking again never leaves two working links for one
    // answer.
    $this->get(atMeridiansAddress('step/'.$dead))->assertForbidden();
});

it('lets only the newest link ask for another one', function () {
    // Two have gone out since the seeded one, so the middle token is a copy that has been
    // replaced — the shape an old message forwarded on, or left in an archive, arrives in.
    $replaced = TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');
        $replaced = tokenForStep($rakeshs, 4);
        tokenForStep($rakeshs, 4);

        return $replaced;
    });

    // It opens nothing, and it cannot post another one to Rakesh's inbox either. Left
    // open, whoever held it could replace his working link as fast as they could press
    // the button, and the one person the exit is waiting on could never answer it.
    $this->get(atMeridiansAddress('step/'.$replaced))->assertForbidden();

    $this->post(atMeridiansAddress('step/'.$replaced.'/again'))
        ->assertForbidden()
        ->assertSee('A newer link for this step has already been sent');

    // Three to Rakesh: the seeded one and the two this test asked for. Nothing further was
    // sent.
    expect(array_filter(addressesSentALink(), fn (string $to) => $to === 'rakesh@personal.example'))->toHaveCount(3);

    TenantContext::run($this->meridian, function () {
        // And his live link is still live, which is the whole point of refusing.
        $live = theExitOf('Rakesh')->steps()->where('sequence', 4)->whereNull('superseded_at')->sole();

        expect(fn () => (new StepLink)->refuseUnlessItStillWorks($live))->not->toThrow(ProcessRefused::class);
    });
});

it('never lets an employee answer a step that waits on a link', function () {
    TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');
        $step = $rakeshs->template->steps->firstWhere('sequence', 4);

        // No way of finding people returns anybody for it, so it appears in no queue —
        // including when it is overdue, because there is nothing for it to widen to.
        expect((new AssigneeResolver)->resolve($rakeshs, $step))->toBeEmpty()
            ->and((new AssigneeResolver)->resolve($rakeshs, $step, true))->toBeEmpty();

        // And the door is shut in words rather than by the step being absent from a screen.
        expect(fn () => (new CaseEngine)->decide($rakeshs, 4, 'approved', whoWorksAtMeridian('priya')))
            ->toThrow(ProcessRefused::class, 'Nobody signed in can answer it for them.');
    });
});

it('carries where a step goes when it runs late through the client spreadsheet', function () {
    TenantContext::run($this->meridian, function () {
        $exit = ProcessTemplate::query()->where('key', 'exit')->latest('version')->first();

        $file = tempnam(sys_get_temp_dir(), 'exit').'.csv';
        file_put_contents($file, (new FlatFile)->write($exit));

        $typed = (new FlatFile)->read($file);
        unlink($file);

        // A client types it in the same shorthand they type who a step belongs to, and it
        // comes back as the same rule — otherwise exporting a process and importing it
        // again would quietly drop every chase-up the client had set up.
        expect($typed[0]['escalate_to'])->toBe(['kind' => 'role_global', 'role' => 'hr_director'])
            ->and($typed[3]['escalate_to'])->toBeNull();
    });
});

it('opens nothing on the platform own address', function () {
    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));

    // The same address without the company on the front of it. Somebody whose mail client
    // mangled the link is owed the refusal page, not a server error.
    $this->get('http://'.config('tenancy.central_domain').'/step/'.$token)
        ->assertForbidden()
        ->assertSee('This link no longer opens');
});

it('refuses to send a link where there is no address to send it to', function () {
    TenantContext::run($this->meridian, function () {
        whoWorksAtMeridian('rakesh')->forceFill(['personal_email' => null])->save();

        expect(fn () => (new StepLink)->issue(theExitOf('Rakesh'), 4))
            ->toThrow(ProcessRefused::class, 'no personal email address recorded');
    });
});

it('holds an answer sent through a link to the form the client wrote', function () {
    TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');
        $token = tokenForStep($rakeshs, 4);

        // Meridian allows two thousand characters on the one question the leaver is asked.
        // Nothing on this path had ever been checked against it: the queue screen was the
        // only thing in the product reading a form's rules, and there is no queue screen
        // behind a link, so this door recorded whatever it was handed. This is the writer
        // underneath the page, which is the half every other door also goes through.
        expect(fn () => (new CaseEngine)->decideThroughALink($token, 'approved', [
            'note' => str_repeat('a', 2001),
        ]))->toThrow(ProcessRefused::class, 'Anything you want on the record');

        // Rakesh's exit is still waiting on him and has not closed on an answer that was
        // refused.
        expect(CaseStep::query()->where('case_id', $rakeshs->getKey())->where('sequence', 4)
            ->whereNull('superseded_at')->sole()->outcome)->toBeNull()
            ->and($rakeshs->fresh()->closed_at)->toBeNull();

        // The same link, an answer that fits, and it goes through — so this is the client's
        // own limit and not a door that has stopped opening.
        (new CaseEngine)->decideThroughALink($token, 'approved', ['note' => 'All handed over.']);

        expect(CaseStep::query()->where('case_id', $rakeshs->getKey())->where('sequence', 4)
            ->whereNull('superseded_at')->sole()->outcome)->toBe('approved');
    });
});

it('refuses a required question left empty under its own box, and keeps the page and the link', function () {
    TenantContext::run($this->meridian, function () {
        $token = tokenForStep(anAssetReturn(), 1);

        theFormOn($token)
            ->assertSee('Everything returned')
            ->set('answers.everything_returned', '')
            ->call('answer', 'approved')
            ->assertHasErrors('answers.everything_returned')
            ->assertSee('The Everything returned field must be present.')
            ->assertDontSee('your answer is recorded')
            // The same page, corrected, goes through: the refusal spent nothing.
            ->set('answers.everything_returned', '1')
            ->call('answer', 'approved')
            ->assertHasNoErrors()
            ->assertSee('your answer is recorded');
    });
});

it('asks a question only once an earlier answer calls for it, and demands it then', function () {
    TenantContext::run($this->meridian, function () {
        theFormOn(tokenForStep(theExitOf('Rakesh'), 4))
            ->assertDontSee('What is it, and when will you return it?')
            ->set('answers.still_holds_something', '1')
            ->assertSee('What is it, and when will you return it?')
            ->assertSee('A photo of it, if you have one')
            ->call('answer', 'approved')
            ->assertHasErrors('answers.what_is_held')
            ->set('answers.what_is_held', 'The branch keys, on Monday.')
            ->call('answer', 'approved')
            ->assertSee('your answer is recorded');
    });
});

it('puts a file the leaver attached with the company documents, and nowhere until then', function () {
    Storage::fake('local');

    TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');
        $form = theFormOn(tokenForStep($rakeshs, 4))
            ->set('answers.still_holds_something', '1')
            ->set('answers.what_is_held', 'The branch keys.')
            ->set('answers.photo_of_it', UploadedFile::fake()->image('keys.jpg'))
            ->assertSee('keys.jpg');

        expect(Storage::disk('local')->allFiles('case-documents'))->toBe([]);

        $form->call('answer', 'approved')->assertSee('your answer is recorded');

        $stored = CaseStep::query()->where('case_id', $rakeshs->getKey())->where('sequence', 4)
            ->whereNull('superseded_at')->sole()->payload['photo_of_it'];

        expect($stored['name'])->toBe('keys.jpg')
            ->and($stored['path'])->toStartWith('case-documents/'.$this->meridian->getKey().'/');

        Storage::disk('local')->assertExists($stored['path']);
    });
});

it('refuses a file of a kind no document question takes, under its own box', function () {
    TenantContext::run($this->meridian, function () {
        theFormOn(tokenForStep(theExitOf('Rakesh'), 4))
            ->set('answers.still_holds_something', '1')
            ->set('answers.photo_of_it', UploadedFile::fake()->create('keys.exe', 10, 'application/x-msdownload'))
            ->assertHasErrors('answers.photo_of_it');
    });
});

it('keeps the engine refusal on the page, and an answer the step does not offer records nothing', function () {
    TenantContext::run($this->meridian, function () {
        $rakeshs = theExitOf('Rakesh');

        theFormOn(tokenForStep($rakeshs, 4))
            ->call('answer', 'held')
            ->assertHasErrors('refused')
            ->assertSee('Leaver confirms the handover')
            ->assertDontSee('your answer is recorded');

        expect(CaseStep::query()->where('case_id', $rakeshs->getKey())->where('sequence', 4)
            ->whereNull('superseded_at')->sole()->outcome)->toBeNull();
    });
});

it('checks the link on every request the page makes, and not only on opening', function (Closure $stops) {
    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));

    $form = theFormAsSent($this->get(atMeridiansAddress('step/'.$token))->assertOk());

    $asks = [
        'typing' => [['answers.note' => 'All handed over.'], []],
        'asking where to upload' => [[], [['method' => '_startUpload', 'params' => ['answers.photo_of_it', [['name' => 'keys.jpg', 'size' => 10, 'type' => 'image/jpeg']], false]]]],
        'answering' => [[], [['method' => 'answer', 'params' => ['approved']]]],
    ];

    // While the link works, its page is answered and handed somewhere to upload to.
    [$to, $sent, $headers] = aRequestFromTheForm($form, MeridianSeeder::Slug, ...$asks['typing']);
    $this->postJson($to, $sent, $headers)->assertOk();
    [$to, $sent, $headers] = aRequestFromTheForm($form, MeridianSeeder::Slug, ...$asks['asking where to upload']);
    expect($this->postJson($to, $sent, $headers)->assertOk()->getContent())->toContain('upload:generatedSignedUrl');

    TenantContext::run($this->meridian, fn () => $stops($token));

    // Afterwards nothing is answered, and the browser is sent to the page that says so.
    foreach ($asks as $ask) {
        [$to, $sent, $headers] = aRequestFromTheForm($form, MeridianSeeder::Slug, ...$ask);

        $answer = $this->postJson($to, $sent, $headers)->assertRedirect(atMeridiansAddress('step/'.$token));
        expect($answer->getContent())->not->toContain('signature=');
    }

    $this->get(atMeridiansAddress('step/'.$token))->assertForbidden()->assertSee('This link no longer opens');
})->with([
    'its time is up' => [fn (string $token) => runsOutOfTime($token)],
    'a newer link replaced it' => [fn (string $token) => tokenForStep(theExitOf('Rakesh'), 4)],
    'it has been answered' => [fn (string $token) => (new CaseEngine)->decideThroughALink($token, 'approved')],
    'the exit was withdrawn' => [fn (string $token) => (new CaseEngine)->cancel(theExitOf('Rakesh'), whoWorksAtMeridian('chandni'), 'Staying on')],
]);

it('answers nothing from its page at another company address', function () {
    $this->seed(VertexSeeder::class);

    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));
    $form = theFormAsSent($this->get(atMeridiansAddress('step/'.$token))->assertOk());

    [$to, $sent, $headers] = aRequestFromTheForm($form, VertexSeeder::Slug, [], [['method' => 'answer', 'params' => ['approved']]]);
    $this->postJson($to, $sent, $headers)->assertRedirect();

    TenantContext::run($this->meridian, fn () => expect(theExitOf('Rakesh')->steps()->where('sequence', 4)
        ->whereNull('superseded_at')->sole()->outcome)->toBeNull());
});

it('does not let the browser swap the link its page was opened with', function () {
    TenantContext::run($this->meridian, function () {
        theFormOn(tokenForStep(theExitOf('Rakesh'), 4))->set('token', 'somebody-elses');
    });
})->throws(CannotUpdateLockedPropertyException::class);

it('hands the browser none of the company own lists, whatever question it names', function () {
    TenantContext::run($this->meridian, function () {
        $departments = FormField::query()->where('type', FormField::OrgUnitPicker)->firstOrFail();

        theFormOn(tokenForStep(theExitOf('Rakesh'), 4))->call('optionsFor', $departments->getKey());
    });
})->throws(MethodNotFoundException::class);

it('opens nothing on the platform own address once the page has been drawn either', function () {
    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));
    $form = theFormAsSent($this->get(atMeridiansAddress('step/'.$token))->assertOk());

    [, $sent, $headers] = aRequestFromTheForm($form, MeridianSeeder::Slug, ['answers.note' => 'x']);

    $this->postJson('http://'.config('tenancy.central_domain').Livewire::getUpdateUri(), $sent, $headers)
        ->assertRedirect();
});

it('links the stylesheet Filament ships, so the page needs no build', function () {
    $token = TenantContext::run($this->meridian, fn () => tokenForStep(theExitOf('Rakesh'), 4));

    $this->get(atMeridiansAddress('step/'.$token))
        ->assertOk()
        ->assertSee('css/filament/filament/app.css', escape: false)
        ->assertDontSee('build/assets', escape: false);

    expect(public_path('css/filament/filament/app.css'))->toBeFile();
});

it('refuses to make live a link step that would list the company own people, departments, job titles or offices', function (string $type, string $named) {
    TenantContext::run($this->meridian, function () use ($type, $named) {
        $form = FormDefinition::factory()->named('handed_over_to', 'Handed over to')->create();
        FormField::factory()->on($form)->at(1)->asking('handed_to', 'Who you handed over to', $type)->create();
        $form->publish();

        $link = ProcessTemplate::factory()->named('handover', 'Handover')->about('employee')->create();
        ProcessStep::factory()->of($link)->at(1, 1)->named('Leaver says who')->asking($form)->external()->create();

        expect(fn () => $link->publish())->toThrow(ProcessRefused::class, "list of {$named}");

        // The same question is fine on a step an employee answers.
        $queue = ProcessTemplate::factory()->named('handover_in', 'Handover in')->about('employee')->create();
        ProcessStep::factory()->of($queue)->at(1, 1)->named('Manager says who')->asking($form)->heldByTheRole('hr_head')->create();

        expect((new PublishCheck($queue))->problems())->toBe([]);
    });
})->with([
    'employees' => [FormField::UserPicker, 'employees'],
    'departments' => [FormField::OrgUnitPicker, 'departments'],
    'designations' => [FormField::DesignationPicker, 'designations'],
    'offices' => [FormField::OfficePicker, 'offices'],
]);

<?php

use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Models\CaseEvent;
use App\Models\CaseStep;
use App\Models\IntegrationAttempt;
use App\Models\IntegrationConnection;
use App\Models\IssuedDocument;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\Outbox;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
| Hearing back: a company's helpdesk says a ticket is closed, and the step waiting on it is
| approved (module 11 step 3).
|
| Meridian adds an IT step to its exit, "Laptop returned", which asks its helpdesk for the
| laptop as it opens and waits for the ticket to close. At ten on Tuesday 15 December 2026,
| India's clock, Chandni withdraws Deepak's seeded exit and raises a fresh one; Rakesh accepts it.
|
| No real helpdesk is called or calls: Laravel's pretend HTTP server opens the tickets, and each
| "closed" is sent here as Freshservice would send it, to Meridian's own address.
*/

const ClosedFreshservicesKey = 'fs-api-key-never-written-down';

const AskForTheLaptopAndWait = [
    'action' => Outbox::OpenATicket,
    'connection' => 'helpdesk',
    'title' => "Collect {{ case.person_name }}'s laptop",
    'details' => 'Last day {{ case.last_working_day }}',
    Outbox::ApprovesWhenClosed => true,
];

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Kolkata'));

    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    // The helpdesk gives every new ticket the number it is told to.
    $this->nextNumber = 4512;

    Http::fake(fn (Request $request) => $request->method() === 'POST'
        ? Http::response(['ticket' => ['id' => $this->nextNumber++]], 201)
        : Http::response(['ticket' => ['status' => 5]], 200));
});

/** Meridian's helpdesk, set up as step 2 left it, and the key it calls back with. */
function closedTheHelpdesk(): string
{
    return IntegrationConnection::create([
        'key' => 'helpdesk',
        'name' => 'Freshservice',
        'adapter' => 'helpdesk',
        'address' => 'https://8.8.8.8/api/v2/tickets',
        'credentials' => ['by' => 'user', 'user' => ClosedFreshservicesKey, 'secret' => 'X'],
        'ticket_settings' => [
            'open' => '{"subject": "{{ ticket.title }}", "description": "{{ ticket.details }}"}',
            'number_at' => 'ticket.id',
            'close_method' => 'PUT',
            'close_address' => 'https://8.8.8.8/api/v2/tickets/{{ ticket.number }}',
            'close' => '{"status": 5}',
        ],
    ])->makeAKey();
}

/**
 * The next version of Meridian's exit, with "Laptop returned" beside the clearances, its IT
 * person Chandni, opening these actions.
 *
 * @param  list<array<string, mixed>>  $laptopOpens
 * @param  list<array<string, mixed>>  $hrClearanceOpens
 * @param  list<string>  $laptopOffers
 * @param  array<string, mixed>  $laptopShape
 */
function closedTheExit(array $laptopOpens = [AskForTheLaptopAndWait], array $hrClearanceOpens = [], array $laptopOffers = ['approved'], array $laptopShape = []): void
{
    $next = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->draftNextVersion();
    $next->steps()->where('sequence', 2)->sole()->update(['on_open' => $hrClearanceOpens]);

    // Beside the clearances, so HR's final check and the letters move down one.
    $next->steps()->where('sequence', 6)->sole()->update(['sequence' => 7]);
    $next->steps()->where('sequence', 5)->sole()->update(['sequence' => 6]);

    ProcessStep::factory()->of($next)->at(5, 2)->named('Laptop returned')
        ->heldByTheRoleAnywhere('it_head')->offering(...$laptopOffers)->dueIn(48)
        ->escalatingTo(['kind' => 'role_global', 'role' => 'hr_director'])
        ->state(['on_open' => $laptopOpens, ...$laptopShape])->create();

    $next->publish();
}

function closedColleague(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** Deepak's exit, raised afresh, accepted by Rakesh, and its tickets opened by the next pass. */
function closedDeepaksExitAccepted(): ProcessCase
{
    $engine = new CaseEngine;
    $chandni = closedColleague('chandni');

    $open = ProcessCase::query()
        ->whereRelation('subject', 'work_email', 'deepak@meridian.test')
        ->whereRelation('template', 'key', 'exit')
        ->whereNull('cancelled_at')->whereNull('closed_at')
        ->first();

    if ($open instanceof ProcessCase) {
        $engine->cancel($open, $chandni, 'Withdrew the resignation');
    }

    $deepaks = $engine->open(
        ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole(),
        closedColleague('deepak'), $chandni, '2026-12-31', 'resignation',
    );

    $engine->decide($deepaks, 1, 'approved', closedColleague('rakesh'));

    test()->travel(1)->minutes();
    Artisan::call('steps:chase');

    return $deepaks;
}

/** A helpdesk saying this ticket is closed, at this company's address, signed in as Freshservice signs in. */
function closedSay(string $number, ?string $key, string $company = MeridianSeeder::Slug): TestResponse
{
    return test()->postJson(
        'http://'.$company.'.'.config('tenancy.central_domain').'/api/tickets/'.$number.'/closed',
        [],
        $key === null ? [] : ['Authorization' => 'Basic '.base64_encode($key.':X')],
    );
}

/** The live row of this step on the case. */
function closedStep(ProcessCase $case, int $sequence): ?CaseStep
{
    return CaseStep::query()->where('case_id', $case->getKey())->where('sequence', $sequence)->whereNull('superseded_at')->first();
}

it('approves the laptop step when the helpdesk says its ticket is closed, and the history names the helpdesk and the ticket', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    TenantContext::run($this->meridian, fn () => expect(IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->sole()->ticket_number)->toBe('4512'));

    closedSay('4512', $key)->assertOk()->assertExactJson(['message' => "Approved Laptop returned on #{$deepaks->number}."]);

    TenantContext::run($this->meridian, function () use ($deepaks) {
        $row = closedStep($deepaks, 5);
        $said = CaseEvent::query()->where('case_id', $deepaks->getKey())->where('type', 'step_acted')->latest('id')->first();

        expect($row->outcome)->toBe('approved')
            ->and($row->assignee_id)->toBeNull()
            ->and($row->external_assignee)->toBe(['name' => 'Freshservice', 'connection' => IntegrationConnection::query()->sole()->getKey()])
            ->and($said->actor_id)->toBeNull()
            ->and($said->payload['answered_by'])->toMatchArray(['name' => 'Freshservice', 'ticket' => '4512']);

        Livewire::actingAs(closedColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Approved by Freshservice on 15 December 2026, when ticket 4512 was closed.');
    });
});

it('takes the key as a bearer token too', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    $this->postJson('http://'.MeridianSeeder::Slug.'.'.config('tenancy.central_domain').'/api/tickets/4512/closed', [], ['Authorization' => 'Bearer '.$key])
        ->assertOk();

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5)->outcome)->toBe('approved'));
});

it('approves the row of whoever picked the step up, and still names the helpdesk as who answered', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();
        $deepaks = closedDeepaksExitAccepted();

        (new CaseEngine)->claim($deepaks, 5, closedColleague('chandni'));

        return [$key, $deepaks];
    });

    closedSay('4512', $key)->assertOk();

    TenantContext::run($this->meridian, function () use ($deepaks) {
        expect(closedStep($deepaks, 5)->outcome)->toBe('approved')
            ->and(closedStep($deepaks, 5)->assignee_id)->toBe(closedColleague('chandni')->getKey());

        Livewire::actingAs(closedColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Approved by Freshservice on 15 December 2026, when ticket 4512 was closed.')
            ->assertDontSee('Approved by Chandni');
    });
});

it('does nothing, and says so as a success, when the step is already answered, the case has ended, or the call comes again', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    // Freshservice sends a call again when the first got no success, so the repeat finds the step answered.
    closedSay('4512', $key)->assertOk();
    closedSay('4512', $key)->assertOk()->assertExactJson(['message' => 'Nothing to do: no step is waiting on ticket 4512.']);

    // A withdrawn exit: its ticket is closed by us, and the helpdesk calling back changes nothing.
    $withdrawn = TenantContext::run($this->meridian, function () {
        $withdrawn = closedDeepaksExitAccepted();
        (new CaseEngine)->cancel($withdrawn, closedColleague('chandni'), 'Withdrew the resignation');

        return $withdrawn;
    });

    closedSay('4513', $key)->assertOk()->assertExactJson(['message' => 'Nothing to do: no step is waiting on ticket 4513.']);

    TenantContext::run($this->meridian, function () use ($deepaks, $withdrawn) {
        expect($withdrawn->fresh()->state)->toBe(ProcessCase::Cancelled)
            ->and(closedStep($withdrawn, 5))->toBeNull()
            ->and(CaseEvent::query()->where('case_id', $deepaks->getKey())->where('type', 'step_acted')->where('payload->sequence', 5)->count())->toBe(1);
    });
});

it('holds the case before reading whether its step waits on the ticket', function () {
    [$key] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    DB::flushQueryLog();
    DB::enableQueryLog();
    closedSay('4512', $key)->assertOk();
    $queries = collect(DB::getRawQueryLog())->pluck('raw_query');
    DB::disableQueryLog();

    // A send-back raising a newer ticket, or the helpdesk sending the same close twice at once,
    // needs two database connections to show, which a test inside one transaction does not
    // have. So what is asserted is that the case is taken before its tickets are read.
    $tookTheCase = $queries->search(fn (string $query) => str_contains($query, 'from "cases"') && str_contains($query, 'for update'));
    $readANewerTicket = $queries->search(fn (string $query) => str_contains($query, 'from "integration_attempts"') && str_contains($query, '"id" >'));

    expect($tookTheCase)->not->toBeFalse()
        ->and($tookTheCase)->toBeLessThan($readANewerTicket);
});

it('sends no close of its own for a ticket the helpdesk closed, even when the exit is then withdrawn', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    closedSay('4512', $key)->assertOk();

    TenantContext::run($this->meridian, function () use ($deepaks) {
        (new CaseEngine)->cancel($deepaks, closedColleague('chandni'), 'Withdrew the resignation');

        expect(IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->pluck('verb')->all())->toBe([Outbox::OpenATicket]);
    });
});

it('waits only on the ticket raised to wait, not a heads-up the step raised after it in the same helpdesk', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit(laptopOpens: [AskForTheLaptopAndWait, MeridianSeeder::AskItForTheLaptop]);

        return [$key, closedDeepaksExitAccepted()];
    });

    // 4512 is the one the step waits on; 4513, raised after it, only tells IT.
    closedSay('4513', $key)->assertOk()->assertExactJson(['message' => 'Nothing to do: no step is waiting on ticket 4513.']);

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5))->toBeNull());

    closedSay('4512', $key)->assertOk();

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5)->outcome)->toBe('approved'));
});

it('never marks a ticket raised as the step finishes as one it waits on, and the database marks nothing but a new ticket', function () {
    TenantContext::run($this->meridian, function () {
        closedTheHelpdesk();
        closedTheExit(laptopOpens: [], laptopShape: ['on_complete' => [AskForTheLaptopAndWait]]);
        $deepaks = closedDeepaksExitAccepted();

        (new CaseEngine)->decide($deepaks, 5, 'approved', closedColleague('chandni'));
        $ticket = IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->sole();

        // Only a send-back reopening the step could find it waiting again, so the ticket's own row is read.
        expect($ticket->approves_when_closed)->toBeFalse()
            ->and(fn () => DB::transaction(fn () => DB::table('integration_attempts')->where('id', $ticket->getKey())->update(['verb' => Outbox::Post, 'approves_when_closed' => true])))
            ->toThrow(QueryException::class);
    });
});

it('leaves a heads-up ticket\'s step alone', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        // HR clearance tells IT and does not wait; the laptop step waits on its own ticket.
        closedTheExit(hrClearanceOpens: [MeridianSeeder::AskItForTheLaptop]);

        return [$key, closedDeepaksExitAccepted()];
    });

    $numbers = TenantContext::run($this->meridian, fn () => IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->orderBy('id')->pluck('ticket_number', 'step_sequence')->all());

    expect($numbers)->toBe([2 => '4512', 5 => '4513']);

    closedSay('4512', $key)->assertOk()->assertExactJson(['message' => 'Nothing to do: no step is waiting on ticket 4512.']);

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 2))->toBeNull()->and(closedStep($deepaks, 5))->toBeNull());

    closedSay('4513', $key)->assertOk();

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5)->outcome)->toBe('approved'));
});

it('answers a step sent back and come round again only through its newest ticket, and keeps its old answer on record', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit(laptopOffers: ['approved', 'sent_back']);
        $deepaks = closedDeepaksExitAccepted();

        // IT sends it back to Rakesh, who accepts it again: the laptop step opens again and raises a second ticket.
        $engine = new CaseEngine;
        $engine->decide($deepaks, 5, 'sent_back', closedColleague('chandni'), reason: 'This is the wrong leaver', sendBackTo: 1);
        $engine->decide($deepaks, 1, 'approved', closedColleague('rakesh'));
        test()->travel(1)->minutes();
        Artisan::call('steps:chase');

        return [$key, $deepaks];
    });

    TenantContext::run($this->meridian, fn () => expect(IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->orderBy('id')->pluck('ticket_number')->all())->toBe(['4512', '4513']));

    // The first ticket, closed late, does nothing; the second approves the step.
    closedSay('4512', $key)->assertOk()->assertExactJson(['message' => 'Nothing to do: no step is waiting on ticket 4512.']);
    closedSay('4513', $key)->assertOk();

    TenantContext::run($this->meridian, function () use ($deepaks) {
        $rows = CaseStep::query()->where('case_id', $deepaks->getKey())->where('sequence', 5)->orderBy('id')->get();

        expect($rows)->toHaveCount(2)
            ->and($rows[0]->outcome)->toBe('sent_back')
            ->and($rows[0]->superseded_at)->not->toBeNull()
            ->and($rows[1]->outcome)->toBe('approved')
            ->and($rows[1]->external_assignee['name'])->toBe('Freshservice');
    });
});

it('refuses, with the reason and changing nothing, a number it never raised, one on two waiting steps, a step on hold, and a step with questions to answer', function () {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        // HR clearance waits on its ticket too, and asks a required question a ticket cannot answer.
        closedTheExit(hrClearanceOpens: [AskForTheLaptopAndWait], laptopOffers: ['approved', 'held']);

        return [$key, closedDeepaksExitAccepted()];
    });

    closedSay('INC-4512', $key)->assertUnprocessable()
        ->assertExactJson(['message' => 'No ticket INC-4512 was raised through Freshservice. Send the ticket\'s number as Freshservice gave it when the ticket was raised, such as 4512 rather than INC-4512.']);

    closedSay('4512', $key)->assertUnprocessable()
        ->assertExactJson(['message' => 'A closed ticket cannot approve [HR clearance]. Its people answer it in StartX.']);

    TenantContext::run($this->meridian, fn () => (new CaseEngine)->decide($deepaks, 5, 'held', closedColleague('chandni'), reason: 'The charger is missing'));

    closedSay('4513', $key)->assertUnprocessable()
        ->assertExactJson(['message' => '[Laptop returned] is on hold, so the closed ticket did not approve it. Its people answer it in StartX.']);

    // Two waiting steps given the same number by the helpdesk: neither is approved.
    TenantContext::run($this->meridian, fn () => IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->update(['ticket_number' => '4512']));

    closedSay('4512', $key)->assertUnprocessable()
        ->assertExactJson(['message' => 'Ticket 4512 is on more than one step still waiting, so nothing was approved. Answer them in StartX.']);

    TenantContext::run($this->meridian, function () use ($deepaks) {
        expect(closedStep($deepaks, 2))->toBeNull()
            ->and(closedStep($deepaks, 5)->outcome)->toBe('held');

        // Put down as whoever held it left, it is on hold still.
        IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->where('step_sequence', 5)->update(['ticket_number' => '4513']);
        closedStep($deepaks, 5)->forceFill(['superseded_at' => now()])->save();
    });

    closedSay('4513', $key)->assertUnprocessable()
        ->assertExactJson(['message' => '[Laptop returned] is on hold, so the closed ticket did not approve it. Its people answer it in StartX.']);
});

it('refuses a closed ticket on a step that is not a helpdesk\'s to finish', function (array $shape) {
    [$key, $deepaks] = TenantContext::run($this->meridian, function () use ($shape) {
        $key = closedTheHelpdesk();
        closedTheExit(laptopShape: $shape);

        return [$key, closedDeepaksExitAccepted()];
    });

    closedSay('4512', $key)->assertUnprocessable()
        ->assertExactJson(['message' => 'A closed ticket cannot approve [Laptop returned]. Its people answer it in StartX.']);

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5)?->outcome)->toBeNull());
})->with([
    'one answered through a link' => [['participant_kind' => 'external', 'assignee_rule' => ['kind' => 'external'], 'escalate_to' => null]],
    'one issuing letters' => [['on_complete' => [['issue' => IssuedDocument::RelievingLetter]]]],
    'one not offering approval' => [['allowed_outcomes' => ['rejected']]],
]);

it('takes only a ticket number in the address', function () {
    $key = TenantContext::run($this->meridian, fn () => closedTheHelpdesk());

    closedSay('4512.json', $key)->assertNotFound();
    closedSay(str_repeat('9', 65), $key)->assertNotFound();
});

it('keeps each company\'s key to its own address, helpdesk and cases', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    [$meridiansKey, $deepaks] = TenantContext::run($this->meridian, function () {
        $key = closedTheHelpdesk();
        closedTheExit();

        return [$key, closedDeepaksExitAccepted()];
    });

    $vertexsKey = TenantContext::run($vertex, fn () => closedTheHelpdesk());

    // Vertex's key at Meridian's address finds nothing, nor does Meridian's at Vertex's.
    closedSay('4512', $vertexsKey)->assertUnauthorized();
    closedSay('4512', $meridiansKey, VertexSeeder::Slug)->assertUnauthorized();

    // At its own address, Vertex's key finds only Vertex's tickets, and Meridian's 4512 is none of them.
    closedSay('4512', $vertexsKey, VertexSeeder::Slug)->assertUnprocessable();

    // No key, a wrong key, and the platform's own address, which names no company.
    closedSay('4512', null)->assertUnauthorized();
    closedSay('4512', 'a-guess')->assertUnauthorized();
    $this->postJson('http://'.config('tenancy.central_domain').'/api/tickets/4512/closed', [], ['Authorization' => 'Bearer '.$meridiansKey])
        ->assertUnauthorized();

    TenantContext::run($this->meridian, fn () => expect(closedStep($deepaks, 5))->toBeNull());
});

it('holds each key to 60 calls a minute', function () {
    $key = TenantContext::run($this->meridian, fn () => closedTheHelpdesk());

    foreach (range(1, 60) as $call) {
        closedSay('9999', $key)->assertUnprocessable();
    }

    closedSay('9999', $key)->assertTooManyRequests();

    // A minute later it is let through again.
    $this->travel(61)->seconds();

    closedSay('9999', $key)->assertUnprocessable();
});

it('makes a key on a helpdesk, shows it once, keeps only its hash, and a new one stops the old', function () {
    TenantContext::run($this->meridian, function () {
        $oldKey = closedTheHelpdesk();
        $helpdesk = IntegrationConnection::query()->sole();
        $channel = IntegrationConnection::create(['key' => 'hr-channel', 'name' => 'HR channel', 'adapter' => 'slack', 'address' => 'https://8.8.8.8/services/T0/B0/x']);
        $old = $helpdesk->inbound_key_hash;

        $screen = Livewire::actingAs(closedColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->assertActionHidden(TestAction::make('makeAKey')->table($channel))
            ->assertActionVisible(TestAction::make('makeAKey')->table($helpdesk))
            ->callAction(TestAction::make('makeAKey')->table($helpdesk));

        $helpdesk->refresh();
        // The notice the screen shows, as Filament hands it over at the end of the request.
        $shown = collect(session('filament.claimed_notifications') ?? session('filament.notifications'))->last()['body'] ?? null;
        preg_match('/<code>([A-Za-z0-9]{48})<\/code>/', (string) $shown, $key);

        expect($helpdesk->inbound_key_hash)->not->toBe($old)
            ->and($helpdesk->inbound_key_hash)->toBe(hash('sha256', $key[1]))
            ->and($shown)->toContain('/api/tickets/&lt;ticket number&gt;/closed')
            ->and(IntegrationConnection::calling($key[1])?->is($helpdesk))->toBeTrue()
            ->and(IntegrationConnection::calling($oldKey))->toBeNull();

        // A key only a helpdesk has: changed to a channel, it is dropped, and the database refuses one on a channel.
        $helpdesk->update(['adapter' => 'webhook']);

        expect($helpdesk->fresh()->inbound_key_hash)->toBeNull()
            ->and(fn () => DB::transaction(fn () => DB::table('integration_connections')->where('id', $channel->getKey())->update(['inbound_key_hash' => str_repeat('a', 64)])))
            ->toThrow(QueryException::class);
    });
});

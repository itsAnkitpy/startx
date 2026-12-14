<?php

use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Filament\Resources\Cases\Schemas\WhatHappenedOnIt;
use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Models\IntegrationAttempt;
use App\Models\IntegrationConnection;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Process\CaseEngine;
use App\Process\Outbox;
use App\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DrawnPdf;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
| Asking a tool to act: opening a ticket in a helpdesk and closing it (module 11 step 2).
|
| Meridian asks IT for the leaver's laptop as HR clearance opens. At ten on Monday 14 December
| 2026, India's clock, Chandni withdraws Deepak's seeded exit and raises a fresh one with a last
| working day of 31 December. Rakesh, his manager, holds its first step.
|
| No real helpdesk is called: Laravel's pretend HTTP server answers, as Freshservice or Jira
| would. The addresses are public IPs written as numbers, so no test looks a name up.
*/

/** Meridian's helpdesk API key, which Freshservice takes as the user, with "X" as the password. */
const TicketApiKey = 'fs-api-key-never-written-down';

const TicketAddress = 'https://8.8.8.8/api/v2/tickets';

beforeEach(function () {
    $this->travelTo(ticketOnClock('10:00'));

    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    // What the pretend helpdesk answers, changed by a test as it goes, and every call it was sent.
    $this->toolSays = fn (Request $request) => $request->method() === 'POST'
        ? Http::response(['ticket' => ['id' => 4512, 'subject' => $request->data()['subject'] ?? '']], 201)
        : Http::response(['ticket' => ['id' => 4512, 'status' => 5]], 200);
    $this->calls = new ArrayObject;

    Http::fake(function (Request $request, array $options) {
        $this->calls[] = ['request' => $request, 'options' => $options];

        return ($this->toolSays)($request);
    });
});

function ticketOnClock(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-12-14 '.$time, 'Asia/Kolkata');
}

function ticketColleague(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** The every-minute pass, at this time on Meridian's clock. */
function ticketPassAt(string $time): void
{
    test()->travelTo(ticketOnClock($time));

    Artisan::call('steps:chase');
}

/**
 * Meridian's helpdesk, laid out as Freshservice takes a ticket, set up as the Connections
 * screen saves it.
 *
 * @param  array<string, string>  $signIn
 */
function ticketTheHelpdesk(array $signIn = ['by' => 'user', 'user' => TicketApiKey, 'secret' => 'X']): IntegrationConnection
{
    return IntegrationConnection::create([
        'key' => 'helpdesk',
        'name' => 'Freshservice',
        'adapter' => 'helpdesk',
        'address' => TicketAddress,
        'credentials' => $signIn,
        'ticket_settings' => [
            'open' => '{"subject": "{{ ticket.title }}", "description": "{{ ticket.details }}", "email": "it@meridian.test", "priority": 1, "status": 2}',
            'number_at' => 'ticket.id',
            'close_method' => 'PUT',
            'close_address' => TicketAddress.'/{{ ticket.number }}',
            'close' => '{"status": 5}',
        ],
    ]);
}

/** How Jira takes a ticket and closes one, through a token in a header. */
function ticketJirasWay(): array
{
    return [
        'address' => 'https://8.8.4.4/rest/api/2/issue',
        'credentials' => ['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer jira-token-never-written-down'],
        'ticket_settings' => [
            'open' => '{"fields": {"project": {"key": "IT"}, "summary": "{{ ticket.title }}", "issuetype": {"name": "Task"}}}',
            'number_at' => 'key',
            'close_method' => 'POST',
            'close_address' => 'https://8.8.4.4/rest/api/2/issue/{{ ticket.number }}/transitions',
            'close' => '{"transition": {"id": "31"}}',
        ],
    ];
}

/**
 * The next version of Meridian's exit, with these actions on its manager's step and on HR
 * clearance, as a client's would get them: a live version's steps are frozen.
 *
 * @param  list<array<string, mixed>>  $managerOpens
 * @param  list<array<string, mixed>>  $managerFinishes
 * @param  list<array<string, mixed>>  $hrClearanceOpens
 */
function ticketTheExit(array $managerOpens, array $managerFinishes = [], array $hrClearanceOpens = []): void
{
    $next = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->draftNextVersion();
    $next->steps()->where('sequence', 1)->sole()->update(['on_open' => $managerOpens, 'on_complete' => $managerFinishes]);
    $next->steps()->where('sequence', 2)->sole()->update(['on_open' => $hrClearanceOpens]);
    $next->publish();
}

/** Deepak's exit, raised afresh by Chandni after his seeded one is withdrawn. */
function ticketRaiseDeepaksExit(): ProcessCase
{
    $engine = new CaseEngine;
    $chandni = ticketColleague('chandni');

    $open = ProcessCase::query()
        ->whereRelation('subject', 'work_email', 'deepak@meridian.test')
        ->whereRelation('template', 'key', 'exit')
        ->whereNull('cancelled_at')->whereNull('closed_at')
        ->first();

    if ($open instanceof ProcessCase) {
        $engine->cancel($open, $chandni, 'Withdrew the resignation');
    }

    return $engine->open(
        ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole(),
        ticketColleague('deepak'), $chandni, '2026-12-31', 'resignation',
    );
}

/** The call of this kind on the case. */
function ticketCall(ProcessCase $case, string $verb): IntegrationAttempt
{
    return IntegrationAttempt::query()->where('case_id', $case->getKey())->where('verb', $verb)->sole();
}

const AskForTheLaptop = ['action' => Outbox::OpenATicket, 'connection' => 'helpdesk', 'title' => "Collect {{ case.person_name }}'s laptop", 'details' => 'Last day {{ case.last_working_day }}'];

it('asks IT for the laptop as HR clearance opens, in the helpdesk\'s own layout, signed in, and keeps the ticket\'s number', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();

        // Meridian's exit as seeded: HR clearance opens once Rakesh accepts it.
        $deepaks = ticketRaiseDeepaksExit();
        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));

        $ticket = ticketCall($deepaks, Outbox::OpenATicket);

        // Saved with the answer, and nobody waited on the helpdesk to give it.
        expect($ticket->status)->toBe(IntegrationAttempt::Waiting)
            ->and($ticket->step_sequence)->toBe(2)
            ->and($ticket->message)->toBe("Collect Deepak Iyer's laptop")
            ->and($this->calls)->toHaveCount(0);

        ticketPassAt('10:01');

        $ticket->refresh();
        ['request' => $request, 'options' => $options] = $this->calls[0];

        expect($ticket->status)->toBe(IntegrationAttempt::Sent)
            ->and($ticket->ticket_number)->toBe('4512')
            ->and($request->method())->toBe('POST')
            ->and($request->url())->toBe(TicketAddress)
            // The words in their blanks, and the helpdesk's own numbers still numbers.
            ->and($request->data())->toBe([
                'subject' => "Collect Deepak Iyer's laptop",
                'description' => "Last working day: 31 December 2026. #{$deepaks->number}: ".$deepaks->tenant->addressFor('/admin/cases/'.$deepaks->getKey()),
                'email' => 'it@meridian.test',
                'priority' => 1,
                'status' => 2,
            ])
            ->and($request->header('Authorization'))->toBe(['Basic '.base64_encode(TicketApiKey.':X')])
            ->and($request->header('Idempotency-Key'))->toBe([$ticket->idempotency_key])
            ->and($request->header('webhook-id'))->toBe([$ticket->idempotency_key])
            ->and($options['allow_redirects'])->toBeFalse()
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['8.8.8.8:443:8.8.8.8']);

        Livewire::actingAs(ticketColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Sent to your other tools')
            ->assertSee("New ticket 4512: Collect Deepak Iyer's laptop")
            ->assertSee('Freshservice')
            ->assertSee('HR clearance');

        $this->actingAs(ticketColleague('chandni'));

        $page = '';
        $drawn = Mockery::mock(DrawnPdf::class);
        $drawn->shouldReceive('output')->andReturn('%PDF');
        Pdf::shouldReceive('loadHTML')->once()->andReturnUsing(function (string $html) use (&$page, $drawn): DrawnPdf {
            $page = $html;

            return $drawn;
        });

        WhatHappenedOnIt::asPdf($deepaks, 'Deepak');

        expect($page)->toContain('Sent to your other tools')
            ->and($page)->toContain('New ticket 4512: Collect Deepak Iyer&#039;s laptop');
    });
});

it('closes the ticket a named step opened, at the close address with its number, when a later step opens', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop], hrClearanceOpens: [['action' => Outbox::CloseATicket, 'opened_by_step' => 1]]);

        $deepaks = ticketRaiseDeepaksExit();
        ticketPassAt('10:01');

        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));

        $close = ticketCall($deepaks, Outbox::CloseATicket);

        expect($close->closes_attempt_id)->toBe(ticketCall($deepaks, Outbox::OpenATicket)->getKey())
            ->and($close->step_sequence)->toBe(2)
            ->and($close->message)->toBe("Collect Deepak Iyer's laptop");

        ticketPassAt('10:02');

        ['request' => $request] = $this->calls[1];

        expect($close->fresh()->status)->toBe(IntegrationAttempt::Sent)
            ->and($request->method())->toBe('PUT')
            ->and($request->url())->toBe(TicketAddress.'/4512')
            ->and($request->data())->toBe(['status' => 5])
            ->and($request->header('Authorization'))->toBe(['Basic '.base64_encode(TicketApiKey.':X')])
            ->and($request->header('Idempotency-Key'))->toBe([$close->idempotency_key]);

        Livewire::actingAs(ticketColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee("Close ticket 4512: Collect Deepak Iyer's laptop");
    });
});

it('lays a ticket out as Jira takes it, signs in with a token, and closes its own step\'s ticket once', function () {
    TenantContext::run($this->meridian, function () {
        IntegrationConnection::create(['key' => 'helpdesk', 'name' => 'Jira', 'adapter' => 'helpdesk', ...ticketJirasWay()]);
        ticketTheExit([AskForTheLaptop], [['action' => Outbox::CloseATicket]]);

        $this->toolSays = fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/issue')
            ? Http::response(['id' => '10000', 'key' => 'IT-24', 'self' => 'https://8.8.4.4/rest/api/2/issue/10000'], 201)
            : Http::response('', 204);

        $deepaks = ticketRaiseDeepaksExit();
        ticketPassAt('10:01');

        $engine = new CaseEngine;
        $engine->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));

        // Finished a second time, as a send-back and a second answer would: one close, still.
        (new Outbox)->owe($deepaks, $deepaks->template->steps()->where('sequence', 1)->sole(), opened: false);

        ticketPassAt('10:02');

        [$opened, $closed] = [$this->calls[0]['request'], $this->calls[1]['request']];

        expect(ticketCall($deepaks, Outbox::OpenATicket)->ticket_number)->toBe('IT-24')
            ->and($opened->url())->toBe('https://8.8.4.4/rest/api/2/issue')
            ->and($opened->data())->toBe(['fields' => ['project' => ['key' => 'IT'], 'summary' => "Collect Deepak Iyer's laptop", 'issuetype' => ['name' => 'Task']]])
            ->and($opened->header('Authorization'))->toBe(['Bearer jira-token-never-written-down'])
            ->and($closed->method())->toBe('POST')
            ->and($closed->url())->toBe('https://8.8.4.4/rest/api/2/issue/IT-24/transitions')
            ->and($closed->data())->toBe(['transition' => ['id' => '31']])
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Sent)
            ->and($this->calls)->toHaveCount(2);
    });
});

it('holds a close until its ticket is opened, gives it up beside the ticket, and sends both in order on Send again', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop], [['action' => Outbox::CloseATicket]]);

        $healthy = $this->toolSays;
        $this->toolSays = fn () => Http::response('Service Unavailable', 503);

        // Accepted at once, so the close is owed before the ticket has a number.
        $deepaks = ticketRaiseDeepaksExit();
        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));

        // Each try of the ticket, and the close waiting without a try of its own.
        foreach (['10:01' => 1, '10:06' => 2, '10:36' => 3] as $time => $tries) {
            ticketPassAt($time);

            expect(ticketCall($deepaks, Outbox::OpenATicket)->attempt_no)->toBe($tries)
                ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Waiting)
                ->and(ticketCall($deepaks, Outbox::CloseATicket)->attempt_no)->toBe(0);
        }

        // The ticket's last try, and the close given up beside it in the same pass, never sent.
        ticketPassAt('12:36');

        $close = ticketCall($deepaks, Outbox::CloseATicket);

        expect(ticketCall($deepaks, Outbox::OpenATicket)->status)->toBe(IntegrationAttempt::Undelivered)
            ->and($close->status)->toBe(IntegrationAttempt::Undelivered)
            ->and($close->whatCameBack())->toBe('Not sent, because the ticket it closes could not be opened.')
            ->and($this->calls)->toHaveCount(4);

        // The helpdesk is back, and Chandni sends both again from the case.
        $this->toolSays = $healthy;

        Livewire::actingAs(ticketColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Not sent, because the ticket it closes could not be opened.')
            ->callAction('sendThePostsAgain')
            ->assertHasNoActionErrors();

        ticketPassAt('12:37');

        expect(ticketCall($deepaks, Outbox::OpenATicket)->ticket_number)->toBe('4512')
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Sent)
            ->and($this->calls)->toHaveCount(6)
            ->and($this->calls[4]['request']->method())->toBe('POST')
            ->and($this->calls[5]['request']->url())->toBe(TicketAddress.'/4512')
            ->and($this->calls[5]['request']->header('Idempotency-Key'))->toBe([$close->idempotency_key]);
    });
});

it('gives a close up at once when its ticket was opened with no number we can read', function (Closure $reply) {
    TenantContext::run($this->meridian, function () use ($reply) {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop], [['action' => Outbox::CloseATicket]]);
        $this->toolSays = $reply;

        $deepaks = ticketRaiseDeepaksExit();
        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));
        ticketPassAt('10:01');

        expect(ticketCall($deepaks, Outbox::OpenATicket)->status)->toBe(IntegrationAttempt::Sent)
            ->and(ticketCall($deepaks, Outbox::OpenATicket)->ticket_number)->toBeNull()
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Undelivered)
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->whatCameBack())
            ->toBe('The helpdesk gave back no ticket number we could read when the ticket was opened, so it cannot be closed from here. Close it in the helpdesk.')
            ->and($this->calls)->toHaveCount(1);

        // No try can name the ticket, so Send again neither offers nor takes the close.
        Livewire::actingAs(ticketColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('so it cannot be closed from here. Close it in the helpdesk.')
            ->assertActionHidden('sendThePostsAgain');

        expect((new Outbox)->sendAgain($deepaks))->toBe(0)
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Undelivered);
    });
})->with([
    'not JSON' => [fn () => Http::response('Created', 201)],
    'no number where it was said to be' => [fn () => Http::response(['ticket' => ['subject' => 'Collect']], 201)],
    // It would move the close, signed in, to another address on the helpdesk.
    'a number that is a path' => [fn () => Http::response(['ticket' => ['id' => '../agents']], 201)],
]);

it('closes the tickets an exit opened when it ends early, as IT has nothing left to do', function (Closure $endIt) {
    TenantContext::run($this->meridian, function () use ($endIt) {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop]);

        $deepaks = ticketRaiseDeepaksExit();
        ticketPassAt('10:01');

        $endIt($deepaks);
        ticketPassAt('10:02');

        $close = ticketCall($deepaks, Outbox::CloseATicket);

        expect($close->status)->toBe(IntegrationAttempt::Sent)
            ->and($close->closes_attempt_id)->toBe(ticketCall($deepaks, Outbox::OpenATicket)->getKey())
            ->and($close->step_sequence)->toBe(1)
            ->and($close->request_payload['type'])->toBe('case.ended')
            ->and($this->calls)->toHaveCount(2)
            ->and($this->calls[1]['request']->method())->toBe('PUT')
            ->and($this->calls[1]['request']->url())->toBe(TicketAddress.'/4512');
    });
})->with([
    'withdrawn' => [fn (ProcessCase $case) => (new CaseEngine)->cancel($case, ticketColleague('chandni'), 'He is staying')],
    'turned down' => [fn (ProcessCase $case) => (new CaseEngine)->decide($case, 1, 'rejected', ticketColleague('rakesh'), reason: 'He is staying')],
]);

it('leaves a ticket still open when its case finishes, for IT to close by hand', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();

        $quick = ProcessTemplate::factory()->named('quick_exit', 'Quick exit')->about('employee')->create();
        ProcessStep::factory()->of($quick)->at(1, 1)->named('Handover')
            ->heldBy('chandni@meridian.test')->offering('approved')->state(['on_open' => [AskForTheLaptop]])->create();
        $quick->publish();

        $case = (new CaseEngine)->open($quick, ticketColleague('deepak'), ticketColleague('chandni'));
        (new CaseEngine)->decide($case, 1, 'approved', ticketColleague('chandni'));

        expect($case->fresh()->closed_at)->not->toBeNull()
            ->and(IntegrationAttempt::query()->where('case_id', $case->getKey())->pluck('verb')->all())->toBe([Outbox::OpenATicket]);
    });
});

it('sends no close, signed in, to an address read as one server and called at another', function () {
    TenantContext::run($this->meridian, function () {
        $helpdesk = ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop], [['action' => Outbox::CloseATicket]]);

        $deepaks = ticketRaiseDeepaksExit();
        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));

        // As if saved before the screen refused it: read as 8.8.8.8, called at 1.1.1.1.
        $helpdesk->forceFill(['ticket_settings' => [
            ...$helpdesk->ticket_settings,
            'close_address' => 'https://1.1.1.1{@8.8.8.8#}/api/v2/tickets/{{ ticket.number }}',
        ]])->save();

        ticketPassAt('10:01');

        expect($this->calls)->toHaveCount(1)
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->status)->toBe(IntegrationAttempt::Failed)
            ->and(ticketCall($deepaks, Outbox::CloseATicket)->response_body)
            ->toBe('Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.');
    });
});

it('sends the same key on every try, so a helpdesk that checks it opens one ticket after a timeout', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop]);

        // A helpdesk that checks the key: the first call opens the ticket but its answer is
        // lost, and the second, with the same key, is given the same ticket.
        $tickets = new ArrayObject;
        $this->toolSays = function (Request $request) use ($tickets) {
            $key = $request->header('Idempotency-Key')[0];
            $isNew = ! isset($tickets[$key]);
            $tickets[$key] ??= 4512 + count($tickets);

            if ($isNew) {
                throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds');
            }

            return Http::response(['ticket' => ['id' => $tickets[$key]]], 200);
        };

        $deepaks = ticketRaiseDeepaksExit();
        ticketPassAt('10:01');

        expect(ticketCall($deepaks, Outbox::OpenATicket)->status)->toBe(IntegrationAttempt::Failed);

        ticketPassAt('10:06');

        expect(ticketCall($deepaks, Outbox::OpenATicket)->ticket_number)->toBe('4512')
            ->and($tickets)->toHaveCount(1)
            ->and($this->calls)->toHaveCount(2)
            ->and($this->calls[1]['request']->header('Idempotency-Key'))->toBe($this->calls[0]['request']->header('Idempotency-Key'));
    });
});

it('sends the next ticket to a helpdesk renamed and moved in settings, with no change to the process', function () {
    TenantContext::run($this->meridian, function () {
        $helpdesk = ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop]);
        $process = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole();

        ticketRaiseDeepaksExit();
        ticketPassAt('10:01');

        expect($this->calls[0]['request']->url())->toBe(TicketAddress);

        // Meridian moves to Jira, on the Connections screen.
        $jira = ticketJirasWay();
        Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($helpdesk), data: [
                'name' => 'Jira',
                'address' => $jira['address'],
                'credentials' => $jira['credentials'],
                'ticket_settings' => $jira['ticket_settings'],
            ])
            ->assertHasNoActionErrors();

        $this->toolSays = fn () => Http::response(['id' => '10001', 'key' => 'IT-25'], 201);

        $again = ticketRaiseDeepaksExit();
        ticketPassAt('10:02');

        // Raising it again withdrew the first exit, whose ticket is closed first, at the
        // helpdesk as it is set up now.
        expect($again->template->is($process))->toBeTrue()
            ->and($this->calls[1]['request']->url())->toBe('https://8.8.4.4/rest/api/2/issue/4512/transitions')
            ->and($this->calls[2]['request']->url())->toBe('https://8.8.4.4/rest/api/2/issue')
            ->and($this->calls[2]['request']->data()['fields']['summary'])->toBe("Collect Deepak Iyer's laptop")
            ->and($this->calls[2]['request']->header('Authorization'))->toBe(['Bearer jira-token-never-written-down'])
            ->and(ticketCall($again, Outbox::OpenATicket)->ticket_number)->toBe('IT-25');

        Livewire::actingAs(ticketColleague('chandni'))->test(ViewCase::class, ['record' => $again->getKey()])
            ->assertSee('Jira');
    });
});

it('never writes the helpdesk\'s sign-in down, though the helpdesk repeats back all it was sent', function (array $signIn, array $secrets) {
    TenantContext::run($this->meridian, function () use ($signIn, $secrets) {
        ticketTheHelpdesk($signIn);
        ticketTheExit([AskForTheLaptop], [['action' => Outbox::CloseATicket]]);

        // An echo, as webhook.site shows a request: every header, and the body.
        $this->toolSays = fn (Request $request) => Http::response([
            'ticket' => ['id' => 4512],
            'echo' => ['headers' => $request->headers(), 'body' => $request->body()],
        ], $request->method() === 'POST' ? 201 : 400);

        $deepaks = ticketRaiseDeepaksExit();
        (new CaseEngine)->decide($deepaks, 1, 'approved', ticketColleague('rakesh'));
        ticketPassAt('10:01');

        // And a try that got no answer, worded with what was sent.
        $this->toolSays = fn () => throw new ConnectionException('Could not resolve, sent '.implode(' ', $secrets));
        ticketPassAt('10:06');

        expect(ticketCall($deepaks, Outbox::CloseATicket)->response_body)->toContain('[the sign-in]');

        // Every column of every call, and the connection's own row, as stored.
        $stored = DB::table('integration_attempts')->get()->concat(DB::table('integration_connections')->get())
            ->map(fn (object $row): string => implode(' ', (array) $row))
            ->join(' ');

        // Each as sent, and as the echo's JSON writes it back.
        foreach ($secrets as $secret) {
            expect($stored)->not->toContain($secret)
                ->and($stored)->not->toContain(str_replace('/', '\/', $secret));
        }
    });
})->with([
    'a user and a key' => [
        ['by' => 'user', 'user' => 'it-desk@meridian.test', 'secret' => 'fs-password-never-written-down'],
        ['it-desk@meridian.test', 'fs-password-never-written-down', base64_encode('it-desk@meridian.test:fs-password-never-written-down')],
    ],
    'an API key as the user' => [
        ['by' => 'user', 'user' => TicketApiKey, 'secret' => 'X'],
        [TicketApiKey, base64_encode(TicketApiKey.':X')],
    ],
    'a token in a header' => [
        ['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer jira-token-never-written-down'],
        ['jira-token-never-written-down'],
    ],
    // As many tokens and encoded sign-ins do, a "/" that the echo's JSON writes as "\/".
    'a token with slashes in it' => [
        ['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer jira/token+never/written=='],
        ['jira/token+never/written=='],
    ],
]);

it('saves a helpdesk\'s sign-in encrypted, never sends its secret to the browser, and keeps it when its box is left empty', function () {
    TenantContext::run($this->meridian, function () {
        $settings = ticketJirasWay()['ticket_settings'];

        Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction('create', data: [
                'name' => 'Jira',
                'key' => 'helpdesk',
                'adapter' => 'helpdesk',
                'address' => 'https://8.8.4.4/rest/api/2/issue',
                'credentials' => ['by' => 'user', 'user' => 'it-desk@meridian.test', 'secret' => ' jira-password-never-written-down '],
                'ticket_settings' => $settings,
            ])
            ->assertHasNoActionErrors();

        $helpdesk = IntegrationConnection::query()->sole();

        expect($helpdesk->credentials)->toBe(['by' => 'user', 'user' => 'it-desk@meridian.test', 'secret' => 'jira-password-never-written-down'])
            // As the database keeps it, in its own order.
            ->and($helpdesk->ticket_settings)->toEqual($settings)
            ->and(DB::table('integration_connections')->value('credentials'))->not->toContain('jira-password');

        Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->mountAction(TestAction::make('edit')->table($helpdesk))
            // The user too: Freshservice takes its API key as the user.
            ->assertActionDataSet(['credentials.by' => 'user', 'credentials.user' => null, 'credentials.secret' => null])
            ->assertDontSee('it-desk@meridian.test')
            ->assertDontSee('jira-password');

        Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($helpdesk), data: ['name' => 'IT helpdesk'])
            ->assertHasNoActionErrors();

        expect($helpdesk->fresh()->name)->toBe('IT helpdesk')
            ->and($helpdesk->fresh()->credentials)->toBe(['by' => 'user', 'user' => 'it-desk@meridian.test', 'secret' => 'jira-password-never-written-down']);

        // Either address moved to another server needs the sign-in typed again, or whoever edits
        // it could have the sign-in nobody is shown sent to a server of their own.
        foreach ([
            ['address' => 'https://1.1.1.1/rest/api/2/issue'],
            ['ticket_settings' => [...$settings, 'close_address' => 'https://1.1.1.1/{{ ticket.number }}']],
        ] as $elsewhere) {
            $screen = Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
                ->callAction(TestAction::make('edit')->table($helpdesk), data: $elsewhere);

            expect($screen->errors()->has('mountedActions.0.data.credentials.user'))->toBeTrue()
                ->and($screen->errors()->has('mountedActions.0.data.credentials.secret'))->toBeTrue()
                ->and($helpdesk->fresh()->goesTo())->toBe('8.8.4.4')
                ->and($helpdesk->fresh()->ticket_settings['close_address'])->toBe($settings['close_address']);
        }

        // Nor through a close address read here as the same server and called at another:
        // the call drops the curly brackets, and would go to 1.1.1.1 with the sign-in.
        $screen = Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($helpdesk), data: [
                'ticket_settings' => [...$settings, 'close_address' => 'https://1.1.1.1{@8.8.4.4#}/{{ ticket.number }}'],
            ]);

        expect($screen->errors()->first('mountedActions.0.data.ticket_settings.close_address'))
            ->toBe('Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.')
            ->and($helpdesk->fresh()->ticket_settings['close_address'])->toBe($settings['close_address']);

        // A new way of signing in needs a token of its own, and never takes the old password as one.
        $screen = Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($helpdesk), data: ['credentials' => ['by' => 'header', 'header' => 'Authorization']]);

        expect($screen->errors()->has('mountedActions.0.data.credentials.secret'))->toBeTrue()
            ->and($helpdesk->fresh()->credentials['by'])->toBe('user');

        Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($helpdesk), data: ['credentials' => ['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer t0ken']])
            ->assertHasNoActionErrors();

        expect($helpdesk->fresh()->credentials)->toBe(['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer t0ken']);

        // Made a channel by mistake: the sign-in and the layout go, and are never posted with.
        $helpdesk->update(['adapter' => 'slack']);

        expect($helpdesk->fresh()->credentials)->toBeNull()
            ->and($helpdesk->fresh()->ticket_settings)->toBeNull();
    });
});

it('refuses ticket settings a helpdesk could not take, on the screen', function (string $field, string $value, string $why) {
    TenantContext::run($this->meridian, function () use ($field, $value, $why) {
        $settings = [...ticketJirasWay()['ticket_settings'], $field => $value];

        $screen = Livewire::actingAs(ticketColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction('create', data: [
                'name' => 'Jira',
                'key' => 'helpdesk',
                'adapter' => 'helpdesk',
                'address' => 'https://8.8.4.4/rest/api/2/issue',
                'credentials' => ['by' => 'header', 'header' => 'Authorization', 'secret' => 'Bearer t0ken'],
                'ticket_settings' => $settings,
            ]);

        expect($screen->errors()->first('mountedActions.0.data.ticket_settings.'.$field))->toBe($why)
            ->and(IntegrationConnection::query()->count())->toBe(0);
    });
})->with([
    'a layout that is not JSON' => ['open', 'summary: {{ ticket.title }}', 'This must be JSON with at least one field, in curly brackets, as your helpdesk\'s API pages show it.'],
    'a layout that is a list' => ['open', '["{{ ticket.title }}"]', 'This must be JSON with at least one field, in curly brackets, as your helpdesk\'s API pages show it.'],
    'an empty close' => ['close', '{}', 'This must be JSON with at least one field, in curly brackets, as your helpdesk\'s API pages show it.'],
    'a close address with no ticket in it' => ['close_address', 'https://8.8.4.4/rest/api/2/issue/transitions', 'Put {{ ticket.number }} where the ticket goes in the address.'],
    'a close address inside our network' => ['close_address', 'https://127.0.0.1/issue/{{ ticket.number }}', 'This address points inside a private network, which we never call.'],
    'a close address that is not https' => ['close_address', 'http://8.8.4.4/issue/{{ ticket.number }}', 'Only a web address starting with https:// can be used.'],
    'a number that is not a path' => ['number_at', 'ticket id', 'Use names joined by dots, such as ticket.id.'],
]);

it('owes no ticket to a channel and no post to a helpdesk', function () {
    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();
        IntegrationConnection::create(['key' => 'hr-channel', 'name' => 'HR channel', 'adapter' => 'slack', 'address' => 'https://8.8.8.8/services/T0/B0/x']);

        ticketTheExit([
            [...AskForTheLaptop, 'connection' => 'hr-channel'],
            ['action' => Outbox::Post, 'connection' => 'helpdesk', 'message' => 'An exit has started'],
        ]);

        $deepaks = ticketRaiseDeepaksExit();

        expect(IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->count())->toBe(0);
    });
});

it('keeps each company\'s helpdesk and tickets to itself', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    TenantContext::run($this->meridian, function () {
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop]);
        ticketRaiseDeepaksExit();
        ticketPassAt('10:01');
    });

    TenantContext::run($vertex, function () {
        expect(DB::table('integration_connections')->count())->toBe(0)
            ->and(DB::table('integration_attempts')->count())->toBe(0);

        // A Vertex step naming Meridian's helpdesk, or closing what step 1 opened, reaches nothing.
        $nehas = nehasExitAtVertex();
        $step = $nehas->template->steps()->where('sequence', 1)->sole();
        $step->on_open = [MeridianSeeder::AskItForTheLaptop, ['action' => Outbox::CloseATicket, 'opened_by_step' => 1]];

        (new Outbox)->owe($nehas, $step, opened: true);

        expect(DB::table('integration_attempts')->count())->toBe(0);
    });

    TenantContext::run($this->meridian, fn () => expect(IntegrationAttempt::query()->count())->toBe(1));
});

it('refuses in the database a sign-in on a channel, a close that names no ticket, and a number on a post', function () {
    TenantContext::run($this->meridian, function () {
        $channel = IntegrationConnection::create(['key' => 'hr-channel', 'name' => 'HR channel', 'adapter' => 'slack', 'address' => 'https://8.8.8.8/services/T0/B0/x']);
        ticketTheHelpdesk();
        ticketTheExit([AskForTheLaptop]);
        $ticket = ticketCall(ticketRaiseDeepaksExit(), Outbox::OpenATicket);

        // Each in a savepoint of its own, as a refused write ends the transaction around it.
        $refused = fn (Closure $write) => fn () => DB::transaction($write);

        expect($refused(fn () => DB::table('integration_connections')->where('id', $channel->getKey())->update(['credentials' => 'x'])))->toThrow(QueryException::class)
            ->and($refused(fn () => DB::table('integration_connections')->where('key', 'helpdesk')->update(['ticket_settings' => null])))->toThrow(QueryException::class)
            ->and($refused(fn () => DB::table('integration_attempts')->where('id', $ticket->getKey())->update(['verb' => Outbox::CloseATicket])))->toThrow(QueryException::class)
            ->and($refused(fn () => DB::table('integration_attempts')->where('id', $ticket->getKey())->update(['verb' => Outbox::Post, 'ticket_number' => '4512'])))->toThrow(QueryException::class);
    });
});

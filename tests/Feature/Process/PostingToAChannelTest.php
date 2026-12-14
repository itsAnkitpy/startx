<?php

use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Filament\Resources\Cases\Schemas\WhatHappenedOnIt;
use App\Filament\Resources\IntegrationConnections\IntegrationConnectionResource;
use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Models\IntegrationAttempt;
use App\Models\IntegrationConnection;
use App\Models\ProcessCase;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\Outbox;
use App\Tenancy\TenantContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DrawnPdf;
use Carbon\CarbonImmutable;
use Database\Seeders\MeridianSeeder;
use Database\Seeders\VertexSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/*
| Telling somebody: a post to a Slack or Teams channel (module 11 step 1).
|
| Meridian's exit posts to its HR channel as it is raised. At ten on Monday 14 December 2026,
| India's clock, Chandni withdraws Deepak's seeded exit and raises a fresh one with a last
| working day of 31 December. Rakesh, his manager, holds its first step.
|
| No real Slack or Teams is called: Laravel's pretend HTTP server answers, as each test says.
| The addresses are public IPs written as numbers, so no test looks a name up.
*/

/** The secret part of the address Meridian pasted, which must never reach a record. */
const PostSecretPath = '/services/T0MERIDIAN/B0HRCHANNEL/s3cr3t-never-written-down';

const PostAddress = 'https://8.8.8.8'.PostSecretPath;

beforeEach(function () {
    $this->travelTo(postOnClock('10:00'));

    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    // What the pretend tool answers, changed by a test as it goes, and every call it was sent.
    $this->toolSays = fn () => Http::response('ok', 200);
    $this->calls = new ArrayObject;

    Http::fake(function (Request $request, array $options) {
        $this->calls[] = ['request' => $request, 'options' => $options];

        return ($this->toolSays)($request);
    });
});

function postOnClock(string $time, string $day = '2026-12-14'): CarbonImmutable
{
    return CarbonImmutable::parse($day.' '.$time, 'Asia/Kolkata');
}

function postColleague(string $first): User
{
    return User::query()->where('work_email', $first.'@meridian.test')->sole();
}

/** The every-minute pass, at this time on Meridian's clock. */
function postPassAt(string $time, string $day = '2026-12-14'): void
{
    test()->travelTo(postOnClock($time, $day));

    Artisan::call('steps:chase');
}

/** Meridian's HR channel, set up as the Connections screen saves it. */
function postTheHrChannel(string $adapter = 'slack'): IntegrationConnection
{
    return IntegrationConnection::create([
        'key' => 'hr-channel',
        'name' => 'HR channel',
        'adapter' => $adapter,
        'address' => PostAddress,
    ]);
}

/** Deepak's exit, raised afresh by Chandni after his seeded one is withdrawn. */
function postRaiseDeepaksExit(): ProcessCase
{
    $engine = new CaseEngine;
    $chandni = postColleague('chandni');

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
        postColleague('deepak'), $chandni, '2026-12-31', 'resignation',
    );
}

function postsOn(ProcessCase $case): IntegrationAttempt
{
    return IntegrationAttempt::query()->where('case_id', $case->getKey())->sole();
}

it('posts to the HR channel within a minute of an exit being raised, owed in the same write and sent once with its key, to the IP it checked', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();

        $deepaks = postRaiseDeepaksExit();
        $post = postsOn($deepaks);

        // Saved with the exit, and nobody waited on the tool to raise it.
        expect($post->status)->toBe(IntegrationAttempt::Waiting)
            ->and($post->step_sequence)->toBe(1)
            ->and($post->message)->toBe("Deepak Iyer's Exit has started. Last working day: 31 December 2026. #{$deepaks->number}: "
                .$deepaks->tenant->addressFor('/admin/cases/'.$deepaks->getKey()))
            ->and($this->calls)->toHaveCount(0);

        postPassAt('10:01');

        $post->refresh();
        ['request' => $request, 'options' => $options] = $this->calls[0];

        expect($post->status)->toBe(IntegrationAttempt::Sent)
            ->and($post->http_status)->toBe(200)
            ->and($post->response_body)->toBe('ok')
            ->and($post->attempt_no)->toBe(1)
            ->and($request->url())->toBe(PostAddress)
            ->and($request->data())->toBe(['text' => $post->message])
            ->and($request->header('webhook-id'))->toBe([$post->idempotency_key])
            ->and($options['allow_redirects'])->toBeFalse()
            ->and($options['timeout'])->toBe(15)
            ->and($options['curl'][CURLOPT_RESOLVE])->toBe(['8.8.8.8:443:8.8.8.8']);

        // Sent once: the next pass leaves it alone.
        postPassAt('10:02');
        expect($this->calls)->toHaveCount(1);

        Livewire::actingAs(postColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Sent to your other tools')
            ->assertSee('HR channel')
            ->assertSee("Deepak Iyer's Exit has started")
            ->assertSee('Manager approval')
            ->assertActionHidden('sendThePostsAgain');
    });
});

it('tries a refused post again after 5, 30 and 120 minutes with the same key, never holds the step, then shows it Not sent until Send again sends it to the mended address', function () {
    TenantContext::run($this->meridian, function () {
        $channel = postTheHrChannel();
        $this->toolSays = fn () => Http::response('rollup_error', 500);

        $deepaks = postRaiseDeepaksExit();

        // Each time, a minute early and then on the minute.
        $tries = ['10:01' => 1, '10:05' => 1, '10:06' => 2, '10:35' => 2, '10:36' => 3, '12:35' => 3];

        foreach ($tries as $time => $count) {
            postPassAt($time);
            expect(postsOn($deepaks)->attempt_no)->toBe($count, "by {$time}")
                ->and(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Failed);
        }

        // The failing post holds nothing: Rakesh accepts the exit while it is still being tried.
        $engine = new CaseEngine;
        expect((new AvailableSteps)->for($deepaks)->map(fn (AvailableStep $step) => $step->step->sequence)->all())->toBe([1]);
        $engine->decide($deepaks, 1, 'approved', postColleague('rakesh'));

        postPassAt('12:36');

        $post = postsOn($deepaks);

        expect($post->status)->toBe(IntegrationAttempt::Undelivered)
            ->and($post->attempt_no)->toBe(4)
            ->and($post->whatCameBack())->toBe('500 rollup_error')
            ->and(collect($this->calls)->map(fn (array $call) => $call['request']->header('webhook-id')[0])->unique()->all())
            ->toBe([$post->idempotency_key]);

        postPassAt('15:00');
        expect($this->calls)->toHaveCount(4);

        // Chandni mends the address, and sends it again from the case.
        $channel->update(['address' => 'https://8.8.4.4/services/T0MERIDIAN/B0NEW/mended']);
        $this->toolSays = fn () => Http::response('ok', 200);

        Livewire::actingAs(postColleague('chandni'))->test(ViewCase::class, ['record' => $deepaks->getKey()])
            ->assertSee('Not sent')
            ->assertSee('500 rollup_error')
            ->callAction('sendThePostsAgain')
            ->assertHasNoActionErrors();

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Waiting);

        postPassAt('15:01');

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Sent)
            ->and($this->calls)->toHaveCount(5)
            ->and($this->calls[4]['request']->url())->toBe('https://8.8.4.4/services/T0MERIDIAN/B0NEW/mended')
            ->and($this->calls[4]['request']->header('webhook-id'))->toBe([$post->idempotency_key]);
    });
});

it('escapes the three characters Slack reads as its own markup, and keeps the words as written on the case', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();

        // A process named with an ampersand, as a client might.
        ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()
            ->forceFill(['name' => 'Exit & <clearance>'])->save();

        $deepaks = postRaiseDeepaksExit();
        postPassAt('10:01');

        expect(postsOn($deepaks)->message)->toStartWith("Deepak Iyer's Exit & <clearance> has started")
            ->and($this->calls[0]['request']->data()['text'])->toStartWith("Deepak Iyer's Exit &amp; &lt;clearance&gt; has started");
    });
});

it('stops at once when the tool says the address is gone', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();
        $this->toolSays = fn () => Http::response('channel_is_archived', 410);

        $deepaks = postRaiseDeepaksExit();

        postPassAt('10:01');
        postPassAt('10:06');

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Undelivered)
            ->and(postsOn($deepaks)->attempt_no)->toBe(1)
            ->and($this->calls)->toHaveCount(1);
    });
});

it('sends a post given up on in the shape of the kind corrected since, on Send again', function () {
    TenantContext::run($this->meridian, function () {
        // Saved as another tool by mistake: Slack refuses the envelope on every try.
        $channel = postTheHrChannel('webhook');
        $this->toolSays = fn () => Http::response('no_text', 400);

        $deepaks = postRaiseDeepaksExit();

        foreach (['10:01', '10:06', '10:36', '12:36'] as $time) {
            postPassAt($time);
        }

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Undelivered);

        // Chandni corrects the kind, and sends it again.
        $channel->update(['adapter' => 'slack']);
        $this->toolSays = fn () => Http::response('ok', 200);
        (new Outbox)->sendAgain($deepaks);

        postPassAt('12:37');

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Sent)
            ->and($this->calls[4]['request']->data())->toBe(['text' => postsOn($deepaks)->message]);
    });
});

it('keeps a post the tool took as sent, though its answer is not in UTF-8', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();

        // "Danke schön" with a Latin-1 ö, as an older tool might answer.
        $this->toolSays = fn () => Http::response("Danke sch\xF6n", 200);

        $deepaks = postRaiseDeepaksExit();
        postPassAt('10:01');
        postPassAt('10:06');

        expect(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Sent)
            ->and($this->calls)->toHaveCount(1);
    });
});

it('tries a post that got no answer again, and never writes the address down anywhere', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();

        // As Guzzle words it, which names the whole address.
        $this->toolSays = fn () => throw new ConnectionException(
            'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.PostAddress,
        );

        $deepaks = postRaiseDeepaksExit();
        postPassAt('10:01');

        $post = postsOn($deepaks);

        expect($post->status)->toBe(IntegrationAttempt::Failed)
            ->and($post->http_status)->toBeNull()
            ->and($post->response_body)->toContain('cURL error 28')
            ->and($post->response_body)->toContain('for [the address]');

        // And a tool that answers with a web page naming the address it was called at, path alone,
        // as webhook.site does.
        $this->toolSays = fn () => Http::response('<p>No such hook: '.PostSecretPath."</p>\n<a href=\"https://8.8.8.8/#!/edit".PostSecretPath.'">Change it</a>', 404);
        postPassAt('10:06');

        expect(postsOn($deepaks)->response_body)->toBe('No such hook: [the address] Change it');

        // Every column of every call, and the connection's own row as stored.
        $stored = json_encode([
            DB::table('integration_attempts')->get(),
            DB::table('integration_connections')->get(),
        ], JSON_UNESCAPED_SLASHES);

        expect($stored)->not->toContain('s3cr3t-never-written-down')
            ->and(IntegrationConnection::query()->sole()->address)->toBe(PostAddress);
    });
});

it('refuses an address that is not https or that points inside a private network, on the screen', function (string $address, string $why) {
    TenantContext::run($this->meridian, function () use ($address, $why) {
        $screen = Livewire::actingAs(postColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction('create', data: ['name' => 'HR channel', 'key' => 'hr-channel', 'adapter' => 'slack', 'address' => $address]);

        // Read off the error bag, because Livewire reads a colon in an expected message as a rule's parameters.
        expect($screen->errors()->first('mountedActions.0.data.address'))->toBe($why)
            ->and(IntegrationConnection::query()->count())->toBe(0);
    });
})->with([
    'plain http' => ['http://8.8.8.8/hook', 'Only a web address starting with https:// can be used.'],
    'not an address' => ['hooks.slack.com/services/x', 'Only a web address starting with https:// can be used.'],
    // Some lookups answer for it, but the call's pin to the checked IP would be dropped.
    'a name starting with a dash' => ['https://-x.localhost/hook', 'We could not find this address. Check it was pasted whole.'],
    'our own machine' => ['https://127.0.0.1/hook', 'This address points inside a private network, which we never call.'],
    'our own machine by name' => ['https://localhost/hook', 'This address points inside a private network, which we never call.'],
    'our own machine in hex' => ['https://0x7f000001/hook', 'This address points inside a private network, which we never call.'],
    'a private network' => ['https://10.0.0.5/hook', 'This address points inside a private network, which we never call.'],
    'a home network' => ['https://192.168.1.10/hook', 'This address points inside a private network, which we never call.'],
    'the cloud metadata address' => ['https://169.254.169.254/latest/meta-data/', 'This address points inside a private network, which we never call.'],
    'a carrier network' => ['https://100.100.100.200/hook', 'This address points inside a private network, which we never call.'],
    // Read here as 8.8.8.8, and called at 10.0.0.5 once the call drops the curly brackets.
    'an address read two ways' => ['https://10.0.0.5{@8.8.8.8#}/hook', 'Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.'],
    'curly brackets the call would drop' => ['https://8.8.8.8/hook{x}', 'Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.'],
    'a name before the server' => ['https://someone@8.8.8.8/hook', 'Paste the address as your tool gives it, with no curly brackets and no name and @ before the server.'],
]);

it('saves a public address encrypted, shows only where it goes, and never sends it back to the browser', function () {
    TenantContext::run($this->meridian, function () {
        $screen = Livewire::actingAs(postColleague('chandni'))->test(ManageIntegrationConnections::class)
            // Pasted with a space either side, as a copy from a chat often is.
            ->callAction('create', data: ['name' => 'HR channel', 'key' => 'hr-channel', 'adapter' => 'teams', 'address' => ' '.PostAddress.' '])
            ->assertHasNoActionErrors();

        $channel = IntegrationConnection::query()->sole();

        expect($channel->address)->toBe(PostAddress)
            ->and(DB::table('integration_connections')->value('address'))->not->toContain('s3cr3t');

        $screen->assertCanSeeTableRecords([$channel])
            ->assertSee('8.8.8.8')
            ->assertDontSee('s3cr3t');

        Livewire::actingAs(postColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->mountAction(TestAction::make('edit')->table($channel))
            ->assertActionDataSet(['address' => null, 'key' => 'hr-channel'])
            ->assertDontSee('s3cr3t');

        // Renamed, with the address box left empty: the saved address stays.
        Livewire::actingAs(postColleague('chandni'))->test(ManageIntegrationConnections::class)
            ->callAction(TestAction::make('edit')->table($channel), data: ['name' => 'People team'])
            ->assertHasNoActionErrors();

        expect($channel->fresh()->name)->toBe('People team')
            ->and($channel->fresh()->address)->toBe(PostAddress)
            ->and($channel->fresh()->key)->toBe('hr-channel');
    });
});

it('checks the address again at the call, and sends nothing to one that has come to point inside', function () {
    TenantContext::run($this->meridian, function () {
        $channel = postTheHrChannel();

        $deepaks = postRaiseDeepaksExit();

        // As if the name had been pointed at our own machine after it was saved.
        $channel->forceFill(['address' => 'https://127.0.0.1/services/T0/B0/x'])->save();

        postPassAt('10:01');

        expect($this->calls)->toHaveCount(0)
            ->and(postsOn($deepaks)->status)->toBe(IntegrationAttempt::Failed)
            ->and(postsOn($deepaks)->response_body)->toBe('This address points inside a private network, which we never call.');
    });
});

it('posts in the shape the connection takes: a card to Teams, the Standard Webhooks envelope to any other tool', function (string $adapter, Closure $expected) {
    TenantContext::run($this->meridian, function () use ($adapter, $expected) {
        postTheHrChannel($adapter);

        $deepaks = postRaiseDeepaksExit();
        postPassAt('10:01');

        expect($this->calls[0]['request']->data())->toEqual($expected(postsOn($deepaks), $deepaks));
    });
})->with([
    'teams' => ['teams', fn (IntegrationAttempt $post) => [
        'type' => 'message',
        'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'contentUrl' => null,
            'content' => [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                'type' => 'AdaptiveCard',
                'version' => '1.2',
                'body' => [['type' => 'TextBlock', 'text' => $post->message, 'wrap' => true]],
            ],
        ]],
    ]],
    'plain json' => ['webhook', fn (IntegrationAttempt $post, ProcessCase $case) => [
        'type' => 'step.opened',
        'timestamp' => postOnClock('10:00')->utc()->toIso8601String(),
        'data' => ['case' => '#'.$case->number, 'step' => 'Manager approval', 'text' => $post->message],
    ]],
]);

it('posts as a step is finished, and not as it is turned down', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();

        // A live version's steps are frozen, so the post goes on in the next version, as it would
        // at a client.
        $next = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->draftNextVersion();
        $next->steps()->where('sequence', 1)->sole()->update(['on_open' => [], 'on_complete' => [[
            'action' => Outbox::Post,
            'connection' => 'hr-channel',
            'message' => '{{ step.name }} given on {{ case.number }}',
        ]]]);
        $next->publish();

        $engine = new CaseEngine;

        $turnedDown = postRaiseDeepaksExit();
        $engine->decide($turnedDown, 1, 'rejected', postColleague('rakesh'), reason: 'Counter-offer accepted');

        expect(IntegrationAttempt::query()->where('case_id', $turnedDown->getKey())->count())->toBe(0);

        $accepted = postRaiseDeepaksExit();
        $engine->decide($accepted, 1, 'approved', postColleague('rakesh'));

        expect(postsOn($accepted)->message)->toBe('Manager approval given on #'.$accepted->number)
            ->and(postsOn($accepted)->step_sequence)->toBe(1);
    });
});

it('owes nothing to a connection the company has not set up', function () {
    TenantContext::run($this->meridian, function () {
        $deepaks = postRaiseDeepaksExit();

        expect(IntegrationAttempt::query()->where('case_id', $deepaks->getKey())->count())->toBe(0);
    });
});

it('keeps each company\'s connections and posts to itself', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', VertexSeeder::Slug)->sole();

    TenantContext::run($this->meridian, function () {
        postTheHrChannel();
        postRaiseDeepaksExit();
    });

    TenantContext::run($vertex, function () {
        expect(IntegrationConnection::query()->count())->toBe(0)
            ->and(IntegrationAttempt::query()->count())->toBe(0)
            ->and(DB::table('integration_connections')->count())->toBe(0)
            ->and(DB::table('integration_attempts')->count())->toBe(0);

        // A Vertex step naming Meridian's channel reaches nothing.
        $nehas = nehasExitAtVertex();
        $step = $nehas->template->steps()->where('sequence', 1)->sole();
        $step->on_open = [MeridianSeeder::PostToTheHrChannel];

        (new Outbox)->owe($nehas, $step, opened: true);

        expect(DB::table('integration_attempts')->count())->toBe(0);
    });

    TenantContext::run($this->meridian, fn () => expect(IntegrationAttempt::query()->count())->toBe(1));
});

it('opens the connections only to somebody who may set them up over the whole company', function () {
    TenantContext::run($this->meridian, function () {
        $this->actingAs(postColleague('rakesh'));
        expect(IntegrationConnectionResource::canViewAny())->toBeFalse();

        $this->actingAs(postColleague('chandni'));
        expect(IntegrationConnectionResource::canViewAny())->toBeTrue()
            ->and(IntegrationConnectionResource::canDelete(postTheHrChannel()))->toBeFalse();
    });

    $rakesh = TenantContext::run($this->meridian, fn () => postColleague('rakesh'));

    $this->actingAs($rakesh)->get(onMeridiansSite('admin/integration-connections'))->assertForbidden();
});

it('puts each post in the case\'s PDF as the page shows it', function () {
    TenantContext::run($this->meridian, function () {
        postTheHrChannel();
        $deepaks = postRaiseDeepaksExit();
        postPassAt('10:01');

        $this->actingAs(postColleague('chandni'));

        $page = '';
        $drawn = Mockery::mock(DrawnPdf::class);
        $drawn->shouldReceive('output')->andReturn('%PDF');
        Pdf::shouldReceive('loadHTML')->once()->andReturnUsing(function (string $html) use (&$page, $drawn): DrawnPdf {
            $page = $html;

            return $drawn;
        });

        WhatHappenedOnIt::asPdf($deepaks, 'Deepak');

        expect($page)->toContain('Sent to your other tools')
            ->and($page)->toContain('HR channel')
            ->and($page)->toContain('Deepak Iyer&#039;s Exit has started')
            ->and($page)->toContain('200 ok');
    });
});

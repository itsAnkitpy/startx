<?php

use App\Authorization\StarterRoles;
use App\Exceptions\ProcessRefused;
use App\Filament\Pages\MyQueue;
use App\Filament\Resources\Cases\Pages\ViewCase;
use App\Models\CaseEvent;
use App\Models\Designation;
use App\Models\EmploymentRecord;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\IntegrationAttempt;
use App\Models\IntegrationConnection;
use App\Models\NotificationDelivery;
use App\Models\OrgUnit;
use App\Models\ProcessCase;
use App\Models\ProcessStep;
use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\TemplateCatalogue;
use App\Process\AvailableStep;
use App\Process\AvailableSteps;
use App\Process\CaseEngine;
use App\Process\CaseHistory;
use App\Process\FlatFile;
use App\Process\Outbox;
use App\Process\ProcessInWords;
use App\Process\PublishCheck;
use App\Process\StarterProcesses;
use App\Process\StepForm;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| Module 12 step 4: when a step opens and when a question is asked.
|
| The first half is a step depending on how somebody is leaving, which HR may correct while the
| exit runs. The second half is the boxes an administrator sets all of it in.
*/

beforeEach(function () {
    $this->company = Tenant::factory()->create(['name' => 'Nilgiri Tea', 'slug' => 'nilgiri']);

    TenantContext::run($this->company, function () {
        StarterRoles::seed();
        StarterProcesses::seed();
        TemplateCatalogue::seed();
        $this->anjali = nilgiriIsStaffed();
    });

    $this->actingAs($this->anjali);
});

/** One line asking how they are leaving. */
function leavingBy(string $operator, mixed $way): array
{
    return ['source' => 'case', 'field' => 'employment_ended_by', 'operator' => $operator, 'value' => $way];
}

/**
 * A live exit: HR's clearance, and beside it the pension papers only somebody retiring needs, then
 * HR's final check.
 */
function anExitWithPensionPapers(?callable $changed = null): ProcessTemplate
{
    $exit = ProcessTemplate::factory()->named('pension_exit', 'Exit')->create();
    $step = fn (int $sequence, int $group, string $name, string $role) => ProcessStep::factory()->of($exit)
        ->at($sequence, $group)->named($name)->heldByTheRoleAnywhere($role)->offering('approved', 'held')->dueIn(48);

    $step(1, 1, 'HR clearance', 'hr_head')->create();
    $step(2, 1, 'Pension papers', 'it')->happensWhen([leavingBy('=', 'retirement')])->create();
    $step(3, 2, 'HR final check', 'hr_head')->create();

    $changed !== null && $changed($exit);
    $exit->publish();

    return $exit;
}

/** Rohit's exit from Nilgiri, leaving this way. */
function rohitLeaves(ProcessTemplate $exit, ?string $by): ProcessCase
{
    $rohit = atNilgiri('Rohit', in: OrgUnit::factory()->ofType('company')->create());
    $rohit->update(['personal_email' => 'rohit@home.test']);

    return (new CaseEngine)->open($exit, $rohit, User::query()->where('first_name', 'Anjali')->sole(), now()->addMonth()->toDateString(), $by);
}

/** HR corrects how they are leaving, and nothing else. */
function correctedTo(ProcessCase $case, string $way): ProcessCase
{
    (new CaseEngine)->amendTheDateTheClocksCountFrom($case, $case->statutory_from->toDateString(), User::query()->where('first_name', 'Anjali')->sole(), 'Typed in wrong', $way);

    return $case->fresh();
}

/** @return list<string> */
function whatWaitsOn(ProcessCase $case): array
{
    return (new AvailableSteps)->for($case->fresh())->map(fn (AvailableStep $step): string => $step->step->name)->all();
}

function answeredAt(ProcessCase $case, int $sequence, string $by, string $outcome = 'approved', ?string $why = null): void
{
    (new CaseEngine)->decide($case->fresh(), $sequence, $outcome, User::query()->where('first_name', $by)->sole(), reason: $why);
}

/** @return list<string> who was told a step is waiting on them, by first name */
function toldItIsTheirTurn(ProcessCase $case, int $sequence): array
{
    return NotificationDelivery::query()->where('case_id', $case->getKey())->where('step_sequence', $sequence)
        ->where('template_key', TemplateCatalogue::StepAvailableHolder)->with('recipient')->get()
        ->map(fn (NotificationDelivery $sent): string => $sent->recipient->first_name)->all();
}

/** @return array<string, string> what the exit's page says of each step */
function saidOf(ProcessCase $case): array
{
    return collect((new CaseHistory)->stepByStep($case->fresh()))->pluck('said', 'name')->all();
}

/*
| How they are leaving
*/

it('opens a step only for the ways of leaving it names', function (array $line, array $opensFor) {
    TenantContext::run($this->company, function () use ($line, $opensFor) {
        $exit = anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 2)->update(['open_conditions' => json_encode([[$line]])]));
        $case = rohitLeaves($exit, 'resignation');

        // Written onto the row, because this is about reading it.
        foreach ([...array_keys(ProcessCase::WaysEmploymentEnds), null] as $way) {
            $case->forceFill(['employment_ended_by' => $way])->save();

            expect(in_array('Pension papers', whatWaitsOn($case), true))->toBe(in_array($way, $opensFor, true), "for {$way}");
        }
    });
})->with([
    'is one' => [leavingBy('=', 'retirement'), ['retirement']],
    'is one of' => [leavingBy('in', ['retirement', 'disablement']), ['retirement', 'disablement']],
    // Not recorded is not an answer, so it opens nothing, "is not" included.
    'is not' => [leavingBy('!=', 'dismissal'), ['resignation', 'fixed_term_ended', 'retirement', 'disablement']],
    'is not one of' => [leavingBy('not_in', ['dismissal', 'resignation']), ['fixed_term_ended', 'retirement', 'disablement']],
]);

it('opens a step when HR corrects how they are leaving, tells whose turn it is, and gives them the full time', function () {
    TenantContext::run($this->company, function () {
        $this->travelTo('2026-12-01 10:00:00');
        IntegrationConnection::create(['key' => 'team-channel', 'name' => 'Team channel', 'adapter' => 'slack', 'address' => 'https://8.8.8.8/services/T0/B0/x']);
        $exit = anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 2)->sole()
            ->update(['on_open' => [['action' => Outbox::Post, 'connection' => 'team-channel', 'message' => 'Pension papers wanted']]]));
        $case = rohitLeaves($exit, 'resignation');

        expect(whatWaitsOn($case))->toBe(['HR clearance'])
            ->and(saidOf($case)['Pension papers'])->toStartWith('Not needed this time.');

        $this->travelTo('2026-12-21 10:00:00');
        correctedTo($case, 'retirement');

        $waiting = (new AvailableSteps)->for($case->fresh())->keyBy('step.name');

        expect($waiting->keys()->all())->toBe(['HR clearance', 'Pension papers'])
            ->and(toldItIsTheirTurn($case, 2))->toBe(['Imran'])
            // Only of what has just opened: Priya was told about hers on the 1st.
            ->and(toldItIsTheirTurn($case, 1))->toBe(['Priya'])
            ->and(IntegrationAttempt::query()->where('case_id', $case->getKey())->pluck('message')->all())->toBe(['Pension papers wanted'])
            // It opened on the 21st, not when the exit did. HR's own clearance is as late as it was.
            ->and($waiting['Pension papers']->availableSince->toDateString())->toBe('2026-12-21')
            ->and($waiting['Pension papers']->escalationOwed)->toBeFalse()
            ->and($waiting['HR clearance']->availableSince->toDateString())->toBe('2026-12-01')
            ->and($waiting['HR clearance']->escalationOwed)->toBeTrue();
    });
});

it('drops a step nobody has begun when a correction means it is not needed, and opens what was behind it', function () {
    TenantContext::run($this->company, function () {
        $this->travelTo('2026-12-01 10:00:00');
        $case = rohitLeaves(anExitWithPensionPapers(), 'retirement');
        answeredAt($case, 1, 'Priya');

        expect(whatWaitsOn($case))->toBe(['Pension papers']);

        $this->travelTo('2026-12-21 10:00:00');
        correctedTo($case, 'resignation');
        $check = (new AvailableSteps)->for($case->fresh())->sole();

        expect($check->step->name)->toBe('HR final check')
            ->and($check->availableSince->toDateString())->toBe('2026-12-21')
            ->and($check->escalationOwed)->toBeFalse()
            ->and(toldItIsTheirTurn($case, 3))->toBe(['Priya'])
            ->and(saidOf($case)['Pension papers'])->toBe('Not needed this time. It only opens in some cases, and this was not one.');
    });
});

it('leaves a step with whoever has picked it up or put it on hold, and keeps one already done', function (string $begun) {
    TenantContext::run($this->company, function () use ($begun) {
        $case = rohitLeaves(anExitWithPensionPapers(), 'retirement');
        $imran = User::query()->where('first_name', 'Imran')->sole();

        match ($begun) {
            'picked up' => (new CaseEngine)->claim($case->fresh(), 2, $imran),
            'on hold', 'on hold with nobody' => answeredAt($case, 2, 'Imran', 'held', 'Waiting on the trust'),
            'done' => answeredAt($case, 2, 'Imran'),
        };

        // As a handover leaves a hold whoever takes on the work may not answer.
        $begun === 'on hold with nobody' && $case->liveSteps()->where('sequence', 2)->update(['superseded_at' => now()]);

        correctedTo($case, 'resignation');

        expect(whatWaitsOn($case))->toBe($begun === 'done' ? ['HR clearance'] : ['HR clearance', 'Pension papers']);

        answeredAt($case, 1, 'Priya');
        $begun !== 'done' && answeredAt($case, 2, 'Imran');

        expect(whatWaitsOn($case))->toBe(['HR final check'])
            ->and(saidOf($case)['Pension papers'])->toStartWith('Approved by Imran Rao')
            // Asked for again, it would open for nobody.
            ->and((new CaseEngine)->whereItCanGoBackTo((new AvailableSteps)->for($case->fresh())->sole())->pluck('name')->all())->toBe(['HR clearance']);
    });
})->with(['picked up', 'on hold', 'on hold with nobody', 'done']);

it('takes back a link nobody has answered once its step is not needed, and sends a new one if it is again', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 2)->sole()
            ->update(['participant_kind' => 'external', 'assignee_rule' => ['kind' => 'external'], 'allowed_outcomes' => ['approved']])), 'retirement');
        $link = $case->liveSteps()->where('sequence', 2)->sole();

        correctedTo($case, 'resignation');

        expect(whatWaitsOn($case))->toBe(['HR clearance'])
            ->and(saidOf($case)['Pension papers'])->toStartWith('Not needed this time.')
            ->and(fn () => (new StepLink)->stepItAnswers($link->fresh()))->toThrow(ProcessRefused::class);

        correctedTo($case, 'retirement');

        expect($case->liveSteps()->where('sequence', 2)->sole()->getKey())->not->toBe($link->getKey())
            ->and(whatWaitsOn($case))->toBe(['HR clearance', 'Pension papers']);
    });
});

it('finishes the exit when a correction leaves nothing to do', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 3)->delete()), 'retirement');
        answeredAt($case, 1, 'Priya');

        expect(correctedTo($case, 'resignation')->state)->toBe(ProcessCase::Closed)
            ->and(NotificationDelivery::query()->where('case_id', $case->getKey())->where('template_key', TemplateCatalogue::CaseClosedSubject)->count())->toBe(1)
            ->and(CaseEvent::query()->where('case_id', $case->getKey())->latest('id')->first()->type)->toBe('case_closed');
    });
});

it('says on the exit\'s page that a correction finished it', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 3)->delete()), 'retirement');
        answeredAt($case, 1, 'Priya');

        Livewire::test(ViewCase::class, ['record' => $case->getKey()])
            ->mountAction('changeLastWorkingDay')
            ->assertMountedActionModalSee('steps that only open for some ways of leaving can open or be skipped')
            ->setActionData(['employment_ended_by' => 'resignation', 'reason' => 'Typed in wrong'])
            ->callMountedAction()
            ->assertNotified(Notification::make()->success()->title('Last working day changed')
                ->body('Settlement is now due by '.$case->fresh()->statutory_due_at->format('j F Y').'. Nothing is left to do on the exit, so it has finished.'));
    });
});

it('opens a step in front of one already picked up, which waits for it and keeps its holder', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(), 'resignation');
        answeredAt($case, 1, 'Priya');
        (new CaseEngine)->claim($case->fresh(), 3, User::query()->where('first_name', 'Priya')->sole());
        correctedTo($case, 'retirement');

        expect(whatWaitsOn($case))->toBe(['Pension papers'])
            ->and(saidOf($case)['HR final check'])->toBe('Picked up by Priya Rao, not yet answered.');

        answeredAt($case, 2, 'Imran');

        expect(whatWaitsOn($case))->toBe(['HR final check'])
            ->and((new AvailableSteps)->for($case->fresh())->sole()->attempt->assignee->first_name)->toBe('Priya');
    });
});

it('tells whoever has picked a step up the new last day, though the same correction opened a step in front of it', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(), 'resignation');
        $priya = User::query()->where('first_name', 'Priya')->sole();
        answeredAt($case, 1, 'Priya');
        (new CaseEngine)->claim($case->fresh(), 3, $priya);
        (new CaseEngine)->amendTheDateTheClocksCountFrom($case, now()->addWeeks(2)->toDateString(), $this->anjali, 'Both typed in wrong', 'retirement');

        expect(whatWaitsOn($case))->toBe(['Pension papers'])
            ->and(NotificationDelivery::query()->where('case_id', $case->getKey())->where('template_key', TemplateCatalogue::LastDayMovedWorkingOnIt)
                ->with('recipient')->get()->map(fn (NotificationDelivery $sent): string => $sent->recipient->first_name)->all())->toBe(['Priya']);
    });
});

it('offers no "Send it back" where the one step it goes back to was skipped', function (string $way, bool $isOffered) {
    TenantContext::run($this->company, function () use ($way, $isOffered) {
        $case = rohitLeaves(anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 3)->sole()
            ->update(['allowed_outcomes' => ['approved', 'sent_back'], 'on_complete' => [['send_back_to' => 2]]])), $way);
        answeredAt($case, 1, 'Priya');
        $way === 'retirement' && answeredAt($case, 2, 'Imran');
        $this->actingAs(User::query()->where('first_name', 'Priya')->sole());
        $queue = Livewire::test(MyQueue::class)->assertSee('HR final check');

        $isOffered ? $queue->assertSee('Send it back') : $queue->assertDontSee('Send it back');
    });
})->with(['skipped' => ['resignation', false], 'done' => ['retirement', true]]);

it('refuses a correction that would finish the exit while people still report to them', function () {
    TenantContext::run($this->company, function () {
        $case = rohitLeaves(anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 3)->delete()), 'retirement');
        $kavya = atNilgiri('Kavya', in: OrgUnit::query()->first());
        EmploymentRecord::query()->where('user_id', $kavya->getKey())->update(['reports_to_id' => $case->subject_user_id]);
        answeredAt($case, 1, 'Priya');

        expect(fn () => correctedTo($case, 'resignation'))->toThrow(ProcessRefused::class)
            ->and($case->fresh()->state)->toBe(ProcessCase::Open);
    });
});

it('refuses, at "Make live", a step asking how they are leaving that could never be answered', function (string $about, array $line, string $why) {
    TenantContext::run($this->company, function () use ($about, $line, $why) {
        $process = ProcessTemplate::factory()->named('another', 'Another')->about($about)->create();
        ProcessStep::factory()->of($process)->at(1, 1)->named('HR clearance')->happensWhen([$line])->create();

        expect(implode(' ', (new PublishCheck($process))->problems()))->toContain($why);
    });
})->with([
    'an onboarding' => ['candidate', leavingBy('=', 'retirement'), 'asks how somebody is leaving, and nobody is leaving on this process'],
    'a request' => ['none', leavingBy('=', 'retirement'), 'asks how somebody is leaving, and nobody is leaving on this process'],
    'a way there is not' => ['employee', leavingBy('=', 'absconder'), 'asks whether how they are leaving is "absconder"'],
    'one way there is not among several' => ['employee', leavingBy('in', ['retirement', 'absconder']), 'asks whether how they are leaving is "absconder"'],
    'more than' => ['employee', leavingBy('>', 'retirement'), 'There is no larger or smaller way of leaving'],
    'something else about the exit' => ['employee', ['source' => 'case', 'field' => 'opened_at', 'operator' => '=', 'value' => 1], 'which is not something this system knows about an exit'],
    'a setting' => ['employee', ['source' => 'case', 'field' => 'employment_ended_by', 'operator' => '=', 'setting' => 'hiring_director_threshold'], 'compares how they are leaving with a company setting'],
]);

it('says how they are leaving in words, and carries it through the server\'s export and import', function () {
    TenantContext::run($this->company, function () {
        $exit = anExitWithPensionPapers(fn (ProcessTemplate $exit) => $exit->steps()->where('sequence', 3)->update(['open_conditions' => json_encode([
            [leavingBy('not_in', ['dismissal', 'fixed_term_ended']), ['source' => 'subject', 'field' => 'manages_anyone', 'operator' => '=', 'value' => true]],
        ])]));
        $said = collect((new ProcessInWords($exit->fresh()))->steps())->pluck('only_if', 'step');
        $file = tempnam(sys_get_temp_dir(), 'startx-process-');
        file_put_contents($file, (new FlatFile)->write($exit->fresh()));
        $read = collect((new FlatFile)->read($file))->pluck('open_conditions', 'sequence');
        unlink($file);

        expect($said['2. Pension papers'])->toBe('Only if how they are leaving is retirement. Otherwise it is skipped.')
            ->and($said['3. HR final check'])->toBe('Only if how they are leaving is not one of dismissal or end of a fixed-term contract and whether they manage anybody is yes. Otherwise it is skipped.')
            ->and($read->all())->toEqual($exit->steps()->pluck('open_conditions', 'sequence')->all());
    });
});

/*
| The boxes
*/

/**
 * Choose when a step opens (`opens`) or a question is asked (`asked`), and fill in its lines box by
 * box as somebody does. The first line is already there.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function chooseWhen(Testable $page, string $path, string $choice, array $lines = [], string $box = 'opens'): void
{
    $page->set("{$path}.{$box}", $choice);

    foreach ($lines as $at => $line) {
        $at > 0 && $page->callAction(TestAction::make('add')->schemaComponent(str("{$path}.{$box}_if")->after('data.')->toString()));
        $key = array_key_last($page->get("{$path}.{$box}_if"));

        foreach ($line as $name => $value) {
            $page->set("{$path}.{$box}_if.{$key}.{$name}", $value);
        }
    }
}

/** The path to the first line of a step's or a question's boxes. */
function theFirstLine(Testable $page, string $path, string $box = 'opens'): string
{
    return "{$path}.{$box}_if.".array_key_first($page->get("{$path}.{$box}_if"));
}

function theBoxAt(Testable $page, string $path): Component
{
    return $page->instance()->getSchema('form')->getComponentByStatePath($path, withHidden: true, withAbsoluteStatePath: true);
}

/** @return list<string> everything one drop-down offers, whichever heading it is under */
function offeredIn(Testable $page, string $path): array
{
    return collect(theBoxAt($page, $path)->getOptions())->flatMap(fn (array|string $option): array => (array) $option)->values()->all();
}

/** What is stored on the step of this name, as when it opens. */
function opensWhen(ProcessTemplate $process, string $step): mixed
{
    return $process->steps()->where('name', $step)->sole()->open_conditions;
}

function addedStep(Testable $page, string $name, array $boxes = []): string
{
    $page->callAction(TestAction::make('add')->schemaComponent('steps'));
    $path = theBoxOf($page, null);

    foreach (['name' => $name, 'kind' => 'role_global', 'role' => 'hr_head', ...$boxes] as $box => $value) {
        $page->set("{$path}.{$box}", $value);
    }

    return $path;
}

it('lets an administrator say when a step opens, by an earlier answer, the person and how they are leaving', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $path = theBoxOf($page, "Issue the leaver's letters");

        expect(offeredIn($page, theFirstLine($page, $path).'.about'))
            ->toContain('Handover completed', 'Notice period short by (days)', 'Do you still have anything that belongs to the company?')
            ->toContain('Their department', 'Their designation', 'Their office', 'Whether they manage anybody', 'Whether they hold any equipment', 'How they are leaving');

        chooseWhen($page, $path, 'all', [
            ['about' => 'case.employment_ended_by', 'how' => 'not_in', 'several' => ['dismissal', 'disablement']],
            ['about' => 'payload.notice_shortfall_days', 'how' => '<=', 'number' => '30'],
            ['about' => 'subject.manages_anyone', 'how' => 'yes'],
        ]);
        chooseWhen($page, theBoxOf($page, 'HR final check'), 'any', [
            ['about' => 'payload.handover_completed', 'how' => 'no'],
            ['about' => 'payload.handover_note'],
        ]);
        $page->call('save')->assertHasNoErrors()->assertNotified('Draft saved. It is not live yet.');

        expect(opensWhen($draft, "Issue the leaver's letters"))->toEqual([[
            ['source' => 'case', 'field' => 'employment_ended_by', 'operator' => 'not_in', 'value' => ['dismissal', 'disablement']],
            ['source' => 'payload', 'field' => 'notice_shortfall_days', 'operator' => '<=', 'value' => 30],
            ['source' => 'subject', 'field' => 'manages_anyone', 'operator' => '=', 'value' => true],
        ]])
            ->and(opensWhen($draft, 'HR final check'))->toEqual([
                [['source' => 'payload', 'field' => 'handover_completed', 'operator' => '=', 'value' => false]],
                // Written words can only be answered or not, so that is what was chosen for them.
                [['source' => 'payload', 'field' => 'handover_note', 'operator' => 'is_set']],
            ])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);

        // Back to every time, which leaves nothing behind.
        $page = editingTheDraft($draft->fresh());
        chooseWhen($page, theBoxOf($page, 'HR final check'), 'always');
        $page->call('save')->assertHasNoErrors();

        expect(opensWhen($draft, 'HR final check'))->toBe([])
            ->and(opensWhen($draft, "Issue the leaver's letters"))->toHaveCount(1);
    });
});

it('stores each kind of answer as what the engine compares it with', function (string $process, string $question, array $line, callable|array $stored) {
    TenantContext::run($this->company, function () use ($process, $question, $line, $stored) {
        $department = OrgUnit::factory()->ofType('company')->create();
        $designation = Designation::factory()->create(['name' => 'Taster']);
        $fill = fn (array $boxes): array => array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value($department, $designation) : $value, $boxes);
        $draft = starter($process);
        $page = editingTheDraft($draft);
        $path = addedStep($page, 'Only in some cases');
        chooseWhen($page, $path, 'all', [['about' => $question, ...$fill($line)]]);
        $page->call('save')->assertHasNoErrors();
        [$source, $field] = explode('.', $question);

        // As JSON, because "5" and 5 compare as the same here and mean different things to "Make live".
        expect(json_encode(collect(opensWhen($draft, 'Only in some cases')[0][0])->sortKeys()))
            ->toBe(json_encode(collect(['source' => $source, 'field' => $field, ...$fill($stored)])->sortKeys()))
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);
    });
})->with([
    'a number' => ['hiring_request', 'payload.positions', ['how' => '>=', 'number' => '5'], ['operator' => '>=', 'value' => 5]],
    'an amount typed' => ['hiring_request', 'payload.annual_ctc', ['how' => '>', 'number' => '900000.50'], ['operator' => '>', 'value' => 900000.5]],
    'an amount in Settings' => ['hiring_request', 'payload.annual_ctc', ['how' => '<=', 'against' => 'hiring_director_threshold'], ['operator' => '<=', 'setting' => 'hiring_director_threshold']],
    'a choice' => ['hiring_request', 'payload.employment_type', ['how' => '=', 'one' => 'intern'], ['operator' => '=', 'value' => 'intern']],
    'several choices' => ['hiring_request', 'payload.employment_type', ['how' => 'in', 'several' => ['intern', 'contract']], ['operator' => 'in', 'value' => ['intern', 'contract']]],
    'a department answered' => ['hiring_request', 'payload.department', ['how' => '!=', 'one' => fn (OrgUnit $unit): string => (string) $unit->getKey()], ['operator' => '!=', 'value' => fn (OrgUnit $unit): int => $unit->getKey()]],
    'a date' => ['hiring_request', 'payload.target_start_date', [], ['operator' => 'is_set']],
    'their designation' => ['exit', 'subject.designation_id', ['how' => 'not_in', 'several' => fn (OrgUnit $unit, Designation $job): array => [(string) $job->getKey()]], ['operator' => 'not_in', 'value' => fn (OrgUnit $unit, Designation $job): array => [$job->getKey()]]],
    'equipment they hold' => ['exit', 'subject.equipment_issued', ['how' => 'no'], ['operator' => '=', 'value' => false]],
    'how they are leaving' => ['exit', 'case.employment_ended_by', ['how' => '=', 'one' => 'fixed_term_ended'], ['operator' => '=', 'value' => 'fixed_term_ended']],
]);

it('offers only the comparisons that make sense for each kind of answer', function (string $process, string $about, array $ways) {
    TenantContext::run($this->company, function () use ($process, $about, $ways) {
        $page = editingTheDraft(starter($process));
        $path = addedStep($page, 'Only in some cases');
        chooseWhen($page, $path, 'all', [['about' => $about]]);

        expect(offeredIn($page, theFirstLine($page, $path).'.how'))->toBe($ways);
    });
})->with([
    // Compared letter by letter, one typed differently would skip the step with nothing saying so.
    'written words' => ['hiring_request', 'payload.justification', ['is answered']],
    'a file' => ['onboarding', 'payload.background_report', ['is answered']],
    'a yes or no' => ['hiring_request', 'payload.in_the_budget', ['is yes', 'is no', 'is answered']],
    'a yes or no about the person' => ['exit', 'subject.manages_anyone', ['is yes', 'is no']],
    'a number' => ['hiring_request', 'payload.positions', ['is', 'is not', 'is more than', 'is at least', 'is less than', 'is at most', 'is answered']],
    'a choice' => ['hiring_request', 'payload.employment_type', ['is', 'is not', 'is one of', 'is not one of', 'is answered']],
    'how they are leaving' => ['exit', 'case.employment_ended_by', ['is', 'is not', 'is one of', 'is not one of']],
]);

it('offers a step only the answers given before it, and nothing about a person where there is none', function () {
    TenantContext::run($this->company, function () {
        $exit = editingTheDraft(starter('exit'));
        $first = offeredIn($exit, theFirstLine($exit, theBoxOf($exit, 'HR clearance')).'.about');
        $hiring = editingTheDraft(starter('hiring_request'));
        $onboarding = editingTheDraft(starter('onboarding'));
        $offer = offeredIn($onboarding, theFirstLine($onboarding, theBoxOf($onboarding, 'Issue the offer')).'.about');

        // It runs beside the other clearances, so nobody has answered any of them.
        expect($first)->toBe(['Their department', 'Their designation', 'Their office', 'Whether they manage anybody', 'Whether they hold any equipment', 'How they are leaving'])
            ->and(offeredIn($hiring, theFirstLine($hiring, theBoxOf($hiring, 'Department head approval')).'.about'))->toBe([
                'Which part of the company', 'Designation', 'Replacement or new headcount', 'How many positions', "In this year's budget?",
                'Annual pay offered', 'Employment type', 'Wanted by', 'Why the role is needed',
            ])
            ->and($offer)->toContain('Office', 'PAN, if you have one', 'Anything HR wants on the record')
            // Asked by the offer itself, and asked on two steps so nobody could say which counts.
            ->not->toContain('Annual pay offered', 'Joining date', 'Personal email', 'Their department', 'How they are leaving');
    });
});

it('has no box for when, where there is nothing to look at yet', function () {
    TenantContext::run($this->company, function () {
        $exit = editingTheDraft(starter('exit'));
        $hiring = editingTheDraft(starter('hiring_request'));

        expect(theBoxAt($exit, theQuestion($exit, 'IT clearance', 'Laptop and other IT equipment returned').'.asked')->isVisible())->toBeFalse()
            ->and(theBoxAt($exit, theQuestion($exit, 'IT clearance', 'Email and other accounts switched off').'.asked')->isVisible())->toBeTrue()
            ->and(theBoxAt($hiring, theBoxOf($hiring, 'Raise the request').'.opens')->isVisible())->toBeFalse()
            ->and(theBoxAt($hiring, theBoxOf($hiring, 'Department head approval').'.opens')->isVisible())->toBeTrue();
    });
});

it('asks a question only after answers above it on its step, and a new question and its choices can be used at once', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $laptop = addAQuestion($page, 'HR final check', 'Which laptop', FormField::Select);
        $kept = addAQuestion($page, 'HR final check', 'Why was it kept', FormField::Textarea);

        foreach (['Dell', 'Lenovo'] as $choice) {
            $page->callAction(TestAction::make('add')->schemaComponent(str($laptop)->after('data.').'.choices'));
            $page->set("{$laptop}.choices.".array_key_last($page->get("{$laptop}.choices")).'.label', $choice);
        }

        $key = $page->get("{$laptop}.key");
        $dell = array_values($page->get("{$laptop}.choices"))[0]['value'];
        chooseWhen($page, $kept, 'all', [['about' => "payload.{$key}", 'how' => '=', 'one' => $dell]], 'asked');

        expect(offeredIn($page, theFirstLine($page, $kept, 'asked').'.about'))->toBe(['Which laptop'])
            ->and(offeredIn($page, theFirstLine($page, $kept, 'asked').'.one'))->toBe(['Dell', 'Lenovo']);

        $page->call('save')->assertHasNoErrors();
        $asked = questionsOf($draft, 'HR final check');

        expect($asked['Which laptop']->key)->toBe($key)
            ->and($asked['Which laptop']->choices()[0])->toBe($dell)
            ->and($asked['Why was it kept']->visible_if)->toEqual([[['field' => $key, 'operator' => '=', 'value' => $dell]]])
            ->and((new PublishCheck($draft->fresh()))->problems())->toBe([]);

        // And the exit asks it only then.
        $step = $draft->steps()->where('name', 'HR final check')->sole();
        expect((new StepForm)->asking($step, [$key => $dell])->pluck('label')->all())->toBe(['Which laptop', 'Why was it kept'])
            ->and((new StepForm)->asking($step, [$key => 'other'])->pluck('label')->all())->toBe(['Which laptop']);
    });
});

it('takes no name for a new question but the one it was given', function (string $sent) {
    TenantContext::run($this->company, function () use ($sent) {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        $page->set(addAQuestion($page, 'HR final check', 'Pay', FormField::Money).'.key', $sent)->call('save')->assertHasNoErrors();

        expect(questionsOf($draft, 'HR final check')['Pay']->key)->not->toBe($sent)->toMatch('/^q_[a-z0-9]{12}$/D');
    });
})->with(['annual_ctc', 'id_card_returned', "q_abcdefghijkl\n", 'q_ABCDEFGHIJKL']);

it('keeps a line whose question has moved out of reach, says so, and "Make live" refuses it', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $page = editingTheDraft($draft);
        chooseWhen($page, theBoxOf($page, 'Department head approval'), 'all', [['about' => 'payload.positions', 'how' => '>', 'number' => 3]]);
        $reason = theQuestion($page, 'Raise the request', 'Why the role is needed');
        chooseWhen($page, $reason, 'all', [['about' => 'payload.target_start_date']], 'asked');
        $page->call('save')->assertHasNoErrors();

        // The approval now runs beside the step that asks, and the date is asked after the reason.
        $page = editingTheDraft($draft->fresh());
        $page->set(theBoxOf($page, 'Department head approval').'.beside', true);
        $page->callAction(onTheRowAt(theQuestion($page, 'Raise the request', 'Why the role is needed'), 'moveUp'));

        expect(offeredIn($page, theFirstLine($page, theBoxOf($page, 'Department head approval')).'.about'))->toBe(['How many positions'])
            ->and(offeredIn($page, theFirstLine($page, theQuestion($page, 'Raise the request', 'Why the role is needed'), 'asked').'.about'))
            ->toContain('Wanted by');

        // Under the box, because a closed drop-down cuts a long line short.
        $page->call('$refresh')->assertSee('Not asked before this step any more.')->assertSee('Not above this question any more.');

        $page->call('save')->assertHasNoErrors();

        expect(implode(' ', (new PublishCheck($draft->fresh()))->problems()))
            ->toContain('"Department head approval" opens on the answer to "How many positions"')
            ->toContain('depends on the answer to "Wanted by"');
    });
});

it('clears the boxes beside a line when the page sends every line that changed as one change', function () {
    TenantContext::run($this->company, function () {
        $page = editingTheDraft(starter('exit'));
        $path = theBoxOf($page, 'HR final check');
        chooseWhen($page, $path, 'all', [['about' => 'case.employment_ended_by', 'one' => 'retirement'], ['about' => 'subject.designation_id', 'one' => 1]]);
        [$first, $second] = array_keys($page->get("{$path}.opens_if"));

        // As Livewire does where a list has two lines or more, and all of them changed.
        $lines = $page->get("{$path}.opens_if");
        $lines[$first]['one'] = 'dismissal';
        $lines[$second]['about'] = 'subject.manages_anyone';
        $page->set("{$path}.opens_if", $lines);

        expect($page->get("{$path}.opens_if.{$first}"))->toMatchArray(['about' => 'case.employment_ended_by', 'how' => '=', 'one' => 'dismissal'])
            ->and($page->get("{$path}.opens_if.{$second}"))->toMatchArray(['about' => 'subject.manages_anyone', 'how' => 'yes', 'one' => null]);
    });
});

it('says which step asks for the answer a line looks at, where several ask it in the same words', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        $page = editingTheDraft($draft);
        chooseWhen($page, theBoxOf($page, 'HR final check'), 'any', [
            ['about' => 'payload.admin_recovery_amount', 'how' => '>', 'number' => 5000],
            ['about' => 'payload.notice_shortfall_days', 'how' => '>', 'number' => 30],
        ]);
        $page->assertSee('Asked on "Admin clearance".')->call('save')->assertHasNoErrors();

        expect(collect((new ProcessInWords($draft->fresh()))->steps())->firstWhere('step', '7. HR final check')['only_if'])
            ->toBe('Only if "Amount to recover from them" on "Admin clearance" is more than ₹5,000, or "Notice period short by (days)" is more than 30. Otherwise it is skipped.');
    });
});

it('needs every box of a line filled in, and clears them when it looks at something else', function () {
    TenantContext::run($this->company, function () {
        $page = editingTheDraft(starter('hiring_request'));
        $path = theBoxOf($page, 'Department head approval');
        $page->set("{$path}.opens", 'all');
        $line = theFirstLine($page, $path);

        $page->call('save')->assertHasErrors(["{$line}.about"])->assertSee('Choose what to look at.');
        $page->set("{$line}.about", 'payload.employment_type')->set("{$line}.one", 'intern');

        expect($page->get("{$line}.how"))->toBe('=');

        $page->set("{$line}.about", 'payload.positions');

        expect($page->get($line))->toMatchArray(['how' => '=', 'one' => null, 'number' => null]);

        $page->call('save')->assertHasErrors(["{$line}.number"]);
        // Nothing the drop-downs do not offer is taken from a browser either.
        $page->set("{$line}.how", 'in')->call('save')->assertHasErrors(["{$line}.how"]);
        $page->set("{$line}.about", 'subject.office_id')->call('save')->assertHasErrors(["{$line}.about"]);
        $page->set("{$path}.opens_if", [])->call('save')->assertHasErrors(["{$path}.opens_if"]);
    });
});

it('keeps open every time the steps and questions StartX cannot do without', function (string $process, string $step, ?string $why) {
    TenantContext::run($this->company, function () use ($process, $step, $why) {
        $draft = starter($process);
        $page = editingTheDraft($draft);
        $path = theBoxOf($page, $step);

        expect(theBoxAt($page, "{$path}.opens")->isDisabled())->toBeTrue();
        $why !== null && $page->assertSee($why);

        // Sent by a browser anyway, it is not taken.
        chooseWhen($page, $path, 'all');
        $page->call('save');

        expect(opensWhen($draft, $step))->toBe([]);
    });
})->with([
    'the start of a request' => ['hiring_request', 'Raise the request', null],
    'the start of an onboarding' => ['onboarding', 'Start the onboarding', null],
    'the step that adds the employee' => ['onboarding', 'Create the employee', 'It has to open every time, because it adds the employee.'],
]);

it('will not let a locked question depend on another', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('onboarding');
        $page = editingTheDraft($draft);
        $path = theQuestion($page, 'Start the onboarding', 'Reports to');
        $page->assertSee('It has to be asked every time. StartX uses its answer later.');

        expect(theBoxAt($page, "{$path}.asked")->isDisabled())->toBeTrue();

        chooseWhen($page, $path, 'all', [['about' => 'payload.last_name']], 'asked');
        $page->call('save');

        expect(questionsOf($draft, 'Start the onboarding')['Reports to']->visible_if)->toBeEmpty();
    });
});

it('says a condition only an import can write in words, keeps it, and lets it be taken off', function (array $sets, string $said) {
    TenantContext::run($this->company, function () use ($sets, $said) {
        $draft = starter('hiring_request');
        $draft->steps()->where('sequence', 3)->sole()->update(['open_conditions' => $sets]);
        $page = editingTheDraft($draft)->assertSee($said);

        expect($page->get(theBoxOf($page, 'Director approval').'.opens'))->toBe('as_it_is');

        $page->set(theBoxOf($page, 'Director approval').'.name', 'Director')->call('save')->assertHasNoErrors();

        expect(opensWhen($draft, 'Director'))->toEqual($sets);

        $page = editingTheDraft($draft->fresh());
        chooseWhen($page, theBoxOf($page, 'Director'), 'always');
        $page->call('save')->assertHasNoErrors();

        expect(opensWhen($draft, 'Director'))->toBe([]);
    });
})->with([
    'both and either at once' => [[
        [['source' => 'payload', 'field' => 'positions', 'operator' => '>', 'value' => 5], ['source' => 'payload', 'field' => 'in_the_budget', 'operator' => '=', 'value' => true]],
        [['source' => 'payload', 'field' => 'employment_type', 'operator' => '=', 'value' => 'intern']],
    ], 'is more than 5 and'],
    'words compared letter by letter' => [[[['source' => 'payload', 'field' => 'justification', 'operator' => '=', 'value' => 'Growth']]], 'is Growth'],
    'a number from a list' => [[[['source' => 'payload', 'field' => 'positions', 'operator' => 'in', 'value' => [1, 2]]]], 'is one of 1 or 2'],
    'a question nobody asks' => [[[['source' => 'payload', 'field' => 'no_such_thing', 'operator' => 'is_set']]], 'no_such_thing'],
]);

it('saves a choice changed for one that would read as the same number', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('exit');
        // Only an import gives a choice a name like these.
        $draft->steps()->where('name', 'HR clearance')->sole()->update(['form_definition_id' => FormDefinition::nextVersion('pay_band', 'Pay band', [
            ['key' => 'band', 'label' => 'Pay band', 'type' => FormField::Select, 'options' => [['value' => '1.1', 'label' => 'Band 1.1'], ['value' => '1.10', 'label' => 'Band 1.10']]],
        ])->getKey()]);
        $draft->steps()->where('name', 'HR final check')->sole()->update(['open_conditions' => [[['source' => 'payload', 'field' => 'band', 'operator' => '=', 'value' => '1.1']]]]);
        $page = editingTheDraft($draft);
        $page->set(theFirstLine($page, theBoxOf($page, 'HR final check')).'.one', '1.10')->call('save')->assertHasNoErrors();

        expect(opensWhen($draft, 'HR final check')[0][0]['value'])->toBe('1.10');
    });
});

it('refuses to delete what the boxes now depend on, before any of it is saved', function () {
    TenantContext::run($this->company, function () {
        $draft = starter('hiring_request');
        $page = editingTheDraft($draft);
        chooseWhen($page, theBoxOf($page, 'Department head approval'), 'all', [['about' => 'payload.employment_type', 'how' => 'in', 'several' => ['intern']]]);
        chooseWhen($page, theQuestion($page, 'Raise the request', 'Why the role is needed'), 'any', [['about' => 'payload.target_start_date']], 'asked');
        $type = theQuestion($page, 'Raise the request', 'Employment type');
        $intern = collect($page->get("{$type}.choices"))->search(fn (array $choice): bool => $choice['value'] === 'intern');

        $page->mountAction(onTheRowAt($type, 'delete'))->assertMountedActionModalSee('"Department head approval" uses its answer.')->unmountAction()
            ->mountAction(onTheRowAt("{$type}.choices.{$intern}", 'delete'))->assertMountedActionModalSee('Whether "Department head approval" opens depends on it.')->unmountAction()
            ->mountAction(onTheRowAt(theQuestion($page, 'Raise the request', 'Wanted by'), 'delete'))
            ->assertMountedActionModalSee('Whether "Why the role is needed" is asked depends on it. Change when that one is asked, or delete it, first.')->unmountAction();

        // Set back to always, nothing needs them.
        chooseWhen($page, theQuestion($page, 'Raise the request', 'Why the role is needed'), 'always', [], 'asked');
        $page->callAction(onTheRowAt(theQuestion($page, 'Raise the request', 'Wanted by'), 'delete'))->call('save')->assertHasNoErrors();

        expect(questionsOf($draft, 'Raise the request')->has('Wanted by'))->toBeFalse();
    });
});

it('refuses the second of two saves when all the first changed was when a step opens or a question is asked', function (string $what) {
    TenantContext::run($this->company, function () use ($what) {
        $draft = starter('hiring_request');
        $first = editingTheDraft($draft);
        $second = editingTheDraft($draft);
        [$path, $box] = $what === 'a step' ? [theBoxOf($first, 'Department head approval'), 'opens'] : [theQuestion($first, 'Raise the request', 'Why the role is needed'), 'asked'];
        chooseWhen($first, $path, 'all', [['about' => 'payload.in_the_budget', 'how' => 'no']], $box);
        $first->call('save')->assertHasNoErrors();
        $second->call('save')->assertNotified('The draft was not saved');
    });
})->with(['a step', 'a question']);

it('keeps a designation retired since on the list, by name', function () {
    TenantContext::run($this->company, function () {
        $job = Designation::factory()->create(['name' => 'Tea taster']);
        $draft = starter('exit');
        $draft->steps()->where('sequence', 7)->sole()->update(['open_conditions' => [[['source' => 'subject', 'field' => 'designation_id', 'operator' => '=', 'value' => $job->getKey()]]]]);
        $job->update(['active' => false]);
        $page = editingTheDraft($draft);
        $path = theBoxOf($page, 'HR final check');

        expect(offeredIn($page, theFirstLine($page, $path).'.one'))->toContain('Tea taster (not in use any more)');

        $page->set("{$path}.name", 'Final check')->call('save')->assertHasNoErrors();

        expect(opensWhen($draft, 'Final check')[0][0]['value'])->toBe($job->getKey());
    });
});

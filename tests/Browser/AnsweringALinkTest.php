<?php

use App\Models\CaseStep;
use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\ProcessCase;
use App\Models\Tenant;
use App\Process\CaseEngine;
use App\Process\StepLink;
use App\Tenancy\TenantContext;
use Database\Seeders\MeridianSeeder;

/*
| Module 10 step 1 in a real browser: Rakesh opens the link emailed to him, with no account,
| and answers his own exit's questions on it. Attaching a file is not here, because this
| browser does not send uploads; it is walked by hand.
*/

beforeEach(function () {
    $this->seed(MeridianSeeder::class);

    $this->meridian = Tenant::query()->where('slug', MeridianSeeder::Slug)->sole();

    [$this->rakeshs, $this->token] = TenantContext::run($this->meridian, function (): array {
        $exit = ProcessCase::query()->whereRelation('subject', 'first_name', 'Rakesh')->sole();

        return [$exit, basename((new StepLink)->issue($exit, 4))];
    });

    pest()->browser()->withHost(MeridianSeeder::Slug.'.'.config('tenancy.central_domain'));
});

it('draws Rakesh\'s questions, refuses the one he must answer and left empty, and takes his answer', function () {
    visit('/step/'.$this->token)
        ->assertSee('Leaver confirms the handover')
        ->assertSee('Anything you want on the record')
        ->assertDontSee('What is it, and when will you return it?')
        ->fill('#q-answers-note', 'Files are in the cabinet.')->wait(0.5)
        ->select('#q-answers-still_holds_something', 'Yes')->wait(0.5)
        ->assertSee('What is it, and when will you return it?')
        ->assertSee('Choose a file')
        ->press('Approved')
        ->assertSee('field is required')
        ->assertValue('#q-answers-note', 'Files are in the cabinet.')
        ->fill('#q-answers-what_is_held', 'The branch keys, on Monday.')
        // Pressed straight from the box, as a person does, so leaving it and pressing the
        // button happen together.
        ->press('Approved')
        ->assertSee('Thank you — your answer is recorded')
        ->assertNoSmoke();

    TenantContext::run($this->meridian, fn () => expect(CaseStep::query()->where('case_id', $this->rakeshs->getKey())
        ->where('sequence', 4)->whereNull('superseded_at')->sole()->payload)->toEqual([
            'note' => 'Files are in the cabinet.',
            'still_holds_something' => '1',
            'what_is_held' => 'The branch keys, on Monday.',
        ]));
});

it('sends Rakesh to the page that says his link is finished when it stops working under him', function () {
    $page = visit('/step/'.$this->token)->assertSee('Leaver confirms the handover');

    TenantContext::run($this->meridian, fn () => (new CaseEngine)->decideThroughALink($this->token, 'approved'));

    $page->press('Approved')
        ->assertSee('This link no longer opens')
        ->assertSee('Send me a new link')
        // The page itself, and not a box over the form.
        ->assertDontSee('Leaver confirms the handover')
        ->assertPathIs('/step/'.$this->token);
});

it('keeps each tick to its own choice where a question takes several, and records them', function () {
    [$exit, $token] = TenantContext::run($this->meridian, function (): array {
        $this->rakeshs->template->draftNextVersion();
        $draft = $this->rakeshs->template->unfinishedDraft();
        $step = $draft->steps()->where('sequence', 4)->sole();
        $form = FormDefinition::nextVersion('what_they_hold', 'What they hold', [[
            'key' => 'q_held', 'label' => 'What do you still have', 'type' => FormField::Multiselect, 'required' => true,
            'options' => [['value' => 'a7f2', 'label' => 'A laptop'], ['value' => 'b1c8', 'label' => 'Office keys'], ['value' => 'c9d3', 'label' => 'ID card']],
        ]]);
        $step->update(['form_definition_id' => $form->getKey()]);
        // Rakesh's exit is put on it, as one raised after it went live would be.
        $this->rakeshs->forceFill(['template_id' => $draft->getKey()])->save();

        return [$this->rakeshs, basename((new StepLink)->issue($this->rakeshs->fresh(), 4))];
    });

    visit('/step/'.$token)
        ->press('Approved')
        ->assertSee('field is required')
        ->click('A laptop')->wait(0.5)
        ->click('ID card')->wait(0.5)
        ->press('Approved')
        ->assertSee('Thank you — your answer is recorded')
        ->assertNoSmoke();

    TenantContext::run($this->meridian, fn () => expect(CaseStep::query()->where('case_id', $exit->getKey())
        ->where('sequence', 4)->whereNull('superseded_at')->sole()->payload)->toBe(['q_held' => ['a7f2', 'c9d3']]));
});

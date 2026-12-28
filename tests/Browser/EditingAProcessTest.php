<?php

use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Database\Seeders\VertexSeeder;

/*
| Module 12 step 2 in a real browser: moving, adding and deleting a step. The buttons and the
| box that opens over them are Filament's, and live only in the page.
*/

/**
 * The row whose own heading holds these words. A question's row sits inside its step's row, with
 * buttons that look the same, so each is looked for in the heading of its own row.
 */
function theRowHeaded(string $words): string
{
    return ".fi-fo-repeater-item:has(> .fi-fo-repeater-item-header .fi-fo-repeater-item-header-label:has-text(\"{$words}\"))";
}

it('moves, renames and deletes steps, and reads them back on the process page', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', 'vertex')->sole();
    [$live, $first, $second, $third] = TenantContext::run($vertex, function (): array {
        $live = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole();

        return [$live->getKey(), ...$live->steps->take(3)->pluck('name')->all()];
    });

    browseAs(personAt('vertex', 'meera'), "/admin/processes/{$live}")
        ->click('Edit')
        ->assertSee('Steps, in the order they run')
        // Up past the first, and still beside it.
        ->click(theRowHeaded($second).' > .fi-fo-repeater-item-header button[title="Move up"]')
        ->assertSee("1. {$second}")
        ->assertSee("2. {$first}, at the same time as the step above")
        ->click(theRowHeaded($second).' > .fi-fo-repeater-item-header')
        ->fill(theRowHeaded($second).' [id$=".name"]', 'Office clearance')
        ->click(theRowHeaded($third).' > .fi-fo-repeater-item-header button[title="Delete"]')
        ->assertSee("Delete \"{$third}\"")
        ->click('.fi-modal-window button:has-text("Delete it")')
        ->assertDontSee("{$third}, at the same time")
        ->click('Save changes')
        ->assertSee('Draft saved. It is not live yet.')
        ->assertSee('Office clearance')
        ->assertDontSee($third)
        ->assertSee('Discard draft')
        ->assertNoSmoke();
});

it('adds, moves and deletes questions inside a step, and reads them back on the process page', function () {
    $this->seed(VertexSeeder::class);
    $live = TenantContext::run(
        Tenant::query()->where('slug', 'vertex')->sole(),
        fn (): int => ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->getKey(),
    );

    $it = theRowHeaded('. IT clearance');
    $laptop = theRowHeaded('Which laptop was it');

    browseAs(personAt('vertex', 'meera'), "/admin/processes/{$live}")
        ->click('Edit')
        ->click("{$it} > .fi-fo-repeater-item-header")
        ->assertSee('Work mailbox switched off (must be answered)')
        ->click("{$it} button:has-text(\"Add a question\")")
        // Open as it is added, with its boxes ready.
        ->fill(theRowHeaded('New question').' [id$=".label"]', 'Which laptop was it')
        ->select(theRowHeaded('New question').' select[id$=".type"]', 'One choice from a list')
        ->click("{$laptop} button:has-text(\"Add a choice\")")
        ->fill("{$laptop} tbody [id$=\".label\"]", 'Dell')
        ->click("{$laptop} > .fi-fo-repeater-item-header button[title=\"Move up\"]")
        ->click(theRowHeaded('Anything IT wants on the record').' > .fi-fo-repeater-item-header button[title="Delete"]')
        ->assertSee('Delete "Anything IT wants on the record"')
        ->click('.fi-modal-window button:has-text("Delete it")')
        ->assertDontSee('Anything IT wants on the record')
        ->click('Save changes')
        ->assertSee('Draft saved. It is not live yet.')
        ->assertSee('Which laptop was it')
        ->assertDontSee('Anything IT wants on the record')
        ->assertNoSmoke();
});

it('chooses when a step opens, line by line, and reads it back on the process page', function () {
    $this->seed(VertexSeeder::class);
    $live = TenantContext::run(
        Tenant::query()->where('slug', 'vertex')->sole(),
        fn (): int => ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole()->getKey(),
    );

    $it = theRowHeaded('. IT clearance');
    $line = fn (int $at, string $box): string => "{$it} tr:nth-child({$at}) select[id*=\"opens_if\"][id$=\".{$box}\"]";

    browseAs(personAt('vertex', 'meera'), "/admin/processes/{$live}")
        ->click('Edit')
        ->click("{$it} > .fi-fo-repeater-item-header")
        ->select("{$it} select[id$=\".opens\"]", 'Only if any of these is true')
        ->select($line(1, 'about'), 'How they are leaving')
        ->click("{$it} button[wire\\:click*=\"opens_if\"]")
        // One line right after the other: the page sends them as one change if it can, and the second is not heard.
        ->select($line(1, 'one'), 'Dismissal')
        ->select($line(2, 'about'), 'Whether they hold any equipment')
        ->assertSee('As it stood when the exit started.')
        ->click('Save changes')
        ->assertSee('Draft saved. It is not live yet.')
        ->assertSee('Only if how they are leaving is dismissal, or whether they hold any equipment is yes. Otherwise it is skipped.')
        ->assertNoSmoke();
});

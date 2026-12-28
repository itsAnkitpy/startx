<?php

use App\Models\ProcessTemplate;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Database\Seeders\VertexSeeder;

/*
| Module 12 step 2 in a real browser: moving, adding and deleting a step. The buttons and the
| box that opens over them are Filament's, and live only in the page.
*/

it('moves, renames and deletes steps, and reads them back on the process page', function () {
    $this->seed(VertexSeeder::class);
    $vertex = Tenant::query()->where('slug', 'vertex')->sole();
    [$live, $first, $second, $third] = TenantContext::run($vertex, function (): array {
        $live = ProcessTemplate::query()->where('key', 'exit')->where('status', ProcessTemplate::Published)->sole();

        return [$live->getKey(), ...$live->steps->take(3)->pluck('name')->all()];
    });

    $row = fn (string $name): string => ".fi-fo-repeater-item:has(.fi-fo-repeater-item-header-label:has-text(\"{$name}\"))";

    browseAs(personAt('vertex', 'meera'), "/admin/processes/{$live}")
        ->click('Edit')
        ->assertSee('Steps, in the order they run')
        // Up past the first, and still beside it.
        ->click($row($second).' .fi-fo-repeater-item-header-start-actions li:nth-child(2) button')
        ->assertSee("1. {$second}")
        ->assertSee("2. {$first}, at the same time as the step above")
        ->click($row($second).' .fi-fo-repeater-item-header')
        ->fill($row($second).' [id$=".name"]', 'Office clearance')
        ->click($row($third).'  button[title="Delete"]')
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

<?php

use App\Filament\Auth\Login;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

/*
| The address column is `work_email`, not `email`, so the sign-in page maps its own field
| onto it. That mapping is one line and would break silently — the page would simply
| refuse every correct password — so it gets a test through the real page rather than
| through the guard.
|
| A leaver is refused here too, and Filament refuses before creating any session at all,
| so no cookie is ever issued for an account that has ended.
*/

it('signs a person in through the panel page on their work address', function () {
    $meridian = Tenant::factory()->create(['name' => 'Meridian Logistics', 'slug' => 'meridian']);

    TenantContext::run($meridian, function () {
        $anjali = User::factory()->create(['work_email' => 'anjali@example.test']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'anjali@example.test', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        expect(auth()->id())->toBe($anjali->getKey());
    });
});

it('refuses a leaver at the panel page, with no session created', function () {
    $meridian = Tenant::factory()->create(['name' => 'Meridian Logistics', 'slug' => 'meridian']);

    TenantContext::run($meridian, function () {
        User::factory()->inactive()->create(['work_email' => 'rakesh@example.test']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'rakesh@example.test', 'password' => 'password'])
            ->call('authenticate')
            ->assertHasFormErrors();

        expect(auth()->check())->toBeFalse();
    });
});

it('tells a switched-off person so once they type their own password, and tells a guesser nothing', function () {
    $meridian = Tenant::factory()->create(['name' => 'Meridian Logistics', 'slug' => 'meridian']);

    TenantContext::run($meridian, function () {
        User::factory()->inactive()->create(['work_email' => 'priya@example.test']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'priya@example.test', 'password' => 'not-her-password'])
            ->call('authenticate')
            ->assertSee(__('filament-panels::auth/pages/login.messages.failed'))
            ->assertDontSee('switched off');

        Livewire::test(Login::class)
            ->fillForm(['email' => 'priya@example.test', 'password' => 'password'])
            ->call('authenticate')
            ->assertSee('Your account is switched off, so you cannot sign in.')
            ->assertDontSee(__('filament-panels::auth/pages/login.messages.failed'));

        expect(auth()->check())->toBeFalse();
    });
});

it('signs nobody in and resets nobody on an empty address, whatever password they have', function () {
    // Ramesh packs boxes and never signs in (module 10.2, P1). The framework reads an empty
    // address as "is null", which would find exactly him, so the sign-in lookup leaves out
    // anybody with no work email, and the password on his account does not matter.
    $meridian = Tenant::factory()->create(['name' => 'Meridian Logistics', 'slug' => 'meridian']);

    TenantContext::run($meridian, function () {
        User::factory()->named('Ramesh Kumar')->create(['work_email' => null]);

        foreach (['', '   '] as $typed) {
            Livewire::test(Login::class)
                ->fillForm(['email' => $typed, 'password' => 'password'])
                ->call('authenticate')
                ->assertHasFormErrors(['email']);
        }

        expect(Auth::attempt(['work_email' => null, 'password' => 'password']))->toBeFalse()
            ->and(Auth::attempt(['work_email' => '', 'password' => 'password']))->toBeFalse()
            ->and(Password::broker()->sendResetLink(['work_email' => null]))->toBe(Password::INVALID_USER)
            ->and(Password::broker()->sendResetLink(['work_email' => '']))->toBe(Password::INVALID_USER)
            ->and(auth()->check())->toBeFalse();
    });
});

it('ends the session of somebody whose work email is taken off', function () {
    $meridian = Tenant::factory()->create(['name' => 'Meridian Logistics', 'slug' => 'meridian']);

    TenantContext::run($meridian, function () {
        $anjali = User::factory()->create(['work_email' => 'anjali@example.test']);
        $sessions = Auth::guard()->getProvider();

        expect($sessions->retrieveById($anjali->getKey()))->not->toBeNull();

        // Emptied on the People screen. Every request reads the account back through this.
        $anjali->update(['work_email' => '']);

        expect($anjali->fresh()->work_email)->toBeNull()
            ->and($sessions->retrieveById($anjali->getKey()))->toBeNull();
    });
});

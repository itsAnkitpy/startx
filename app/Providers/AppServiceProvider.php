<?php

namespace App\Providers;

use App\Authorization\PermissionResolver;
use App\Authorization\TenantPasswordBrokers;
use App\Models\User;
use App\Notifications\PasswordLink;
use App\Process\AssigneeResolver;
use App\Process\NewEmployee;
use App\Process\StepForm;
use App\Settings\SettingDeclaration;
use App\Settings\Settings;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped, not a singleton: Laravel discards a scoped instance between requests
        // and between queued jobs, which is exactly how long a permission answer should
        // be remembered. The client company is in every cache key as well, so even a
        // leak across that boundary could not answer one client's question from
        // another's rows.
        $this->app->scoped(PermissionResolver::class);

        // Scoped for the same reason, and the client company is likewise in every cache
        // key: a value read here decides who has to approve a hire, so a stale answer
        // held past the end of a request is not a cheap mistake.
        $this->app->scoped(Settings::class);

        // Laravel's password reset store looks a person up by email address alone, with
        // no client company, so a link issued at one client resets an account at
        // another. `extend` rather than `bind` because the framework registers
        // `auth.password` from a deferred provider that would otherwise load after us
        // and overwrite the binding; an extender is applied after that provider has had
        // its say.
        $this->app->extend(
            'auth.password',
            fn () => new TenantPasswordBrokers($this->app),
        );

        // Filament's password email is queued, and a queued job runs with no client company
        // in scope to find the person by. Filament asks the container for it, so ours, sent at
        // once, takes its place.
        $this->app->bind(ResetPassword::class, PasswordLink::class);
    }

    public function boot(): void
    {
        $this->declareTheSwitchesClientsCanChange();
        $this->holdUploadsToWhatAClearanceDocumentMayBe();

        // A helpdesk calling to say a ticket is closed (module 11 step 3), held to 60 calls a
        // minute for each key rather than each IP: Freshservice calls every company it serves
        // from the same few addresses. Calls with no key share one count.
        RateLimiter::for('helpdesk', fn (Request $request): Limit => Limit::perMinute(60)
            ->by('helpdesk:'.hash('sha256', (string) ($request->bearerToken() ?? $request->getUser()))));

        // No account survives its last working day, and that has to be true of
        // authentication itself rather than only of the panel's own door.
        //
        // All three ways the framework finds an account — signing in, rehydrating a
        // session on the next request, and the remember-me cookie — run through this one
        // query, so the condition is written once. The effect worth knowing: an account
        // deactivated while somebody is signed in stops working on their very next
        // request, which is exactly what an exit on a last working day should do.
        //
        // Nor does an account with no work email sign in (module 10.2, P1), and a work email
        // taken off somebody signed in ends their session the same way. Asked here as well
        // as by the address typed, because the framework reads an empty one as "is null".
        //
        // What a leaver is still owed after that date — the relieving letter, the
        // settlement statement, the yearly salary tax certificate, a disputed settlement
        // line — travels on signed links to a personal address and needs no account at all.
        // Named model rather than every table this driver serves: a last working day is
        // something a client's employee has, and SummerHill's own accounts are not
        // employed by any client. Left unnamed, this asked a table with no such column
        // for it and refused every sign-in to our own area with a database error.
        Auth::provider('eloquent', function (Application $app, array $config): EloquentUserProvider {
            $provider = new EloquentUserProvider($app['hash'], $config['model']);

            return $config['model'] === User::class
                ? $provider->withQuery(fn (Builder $query) => $query->where('active', true)->whereNotNull('work_email'))
                : $provider;
        });

        // Every moment on a client's screens in the reader's own time zone, else their
        // company's. Stored times stay UTC; this only changes how they are shown.
        //
        // A closure, so it is read when a time is shown rather than when the app boots —
        // by then the person is signed in, on a first page load and on Livewire's own
        // update requests alike, with no middleware to order. Our own area signs in a
        // different kind of account and gets UTC, as does anything with nobody signed in.
        // Filament never applies it to a date with no time of day, so those cannot shift.
        FilamentTimezone::set(fn (): ?string => ($person = Auth::user()) instanceof User
            ? $person->timezone ?? $person->tenant->timezone
            : null);
    }

    /**
     * The same cap and the same list of kinds a step's own form applies, handed to
     * Livewire so it refuses a file at the moment it is chosen rather than after.
     *
     * Not a nicety. Livewire checks every upload against its own rule before ours is ever
     * reached, and left alone that rule stops at twelve megabytes — under the twenty a
     * clearance document may be — so the person would be refused by a limit nothing in
     * the product admits to, in words that read as ours. Doing it here also means a file
     * of a kind we do not take is never held on our disk at all, even for the day
     * Livewire keeps an abandoned upload.
     *
     * Set rather than published: this is the one value we change out of Livewire's whole
     * configuration, and a copy of the rest of that file would drift from the package.
     *
     * Plus a CSV or plain text, for the file of candidates an onboarding is started from
     * (module 10 step 7). A step's document question still refuses one when it is answered.
     */
    private function holdUploadsToWhatAClearanceDocumentMayBe(): void
    {
        config(['livewire.temporary_file_upload.rules' => [
            'required',
            'file',
            'max:'.StepForm::DocumentKilobytes,
            'mimes:'.implode(',', [...StepForm::DocumentTypes, 'csv', 'txt']),
        ]]);
    }

    /**
     * The switches a client company can change, assembled from code every time the
     * process starts.
     *
     * Declared here rather than in a list of their own because each belongs to whichever
     * module reads it, and a switch declared for a module that has not arrived is a
     * control a client can change to no effect.
     */
    private function declareTheSwitchesClientsCanChange(): void
    {
        // ponytail: this one names a person and is declared as a whole number, so the
        // settings screen draws it as a number box asking for an internal id. A person
        // kind, drawing the same picker a form's people question already draws, is the fix
        // and is a small one — left out here because step 3 was asked for a money kind and
        // the screen that renders the declared list, and adding a second kind on the way
        // past is how a step stops being one step.
        Settings::declare(new SettingDeclaration(
            key: AssigneeResolver::StandInSetting,
            label: 'Who picks up a step nobody holds',
            type: 'person',
            default: null,
            rule: 'nullable|integer|min:1',
            help: 'Who holds a step when nobody holds the role it asked for. Left unset, such a step '
                .'stays open with nobody on it and says so on the case, which is safer than it looks: '
                .'it can never approve or complete itself.',
        ));

        // Module 05's salary threshold. Nothing in PHP reads this name — a client's own
        // step writes it into a condition and the engine looks it up — which is what keeps
        // the hiring flow out of application code entirely.
        Settings::declare(new SettingDeclaration(
            key: 'hiring_director_threshold',
            label: 'Salary above which a hire needs the director',
            type: 'money',
            default: 1500000,
            rule: 'required|integer|min:0',
            help: 'A hiring request offering more than this a year needs the director to approve it as '
                .'well as the usual chain. A request already under way keeps the figure that was true '
                .'when it was raised, so changing this affects the next one rather than the ones in '
                .'flight.',
        ));

        // Module 10 step 4's employee code pattern (P16): the account step fills in the next
        // code, and HR may change it.
        Settings::declare(new SettingDeclaration(
            key: NewEmployee::CodePrefix,
            label: 'Employee code prefix',
            type: 'text',
            default: null,
            rule: 'nullable|string|max:20',
            help: 'What every employee code starts with, such as MER-. A new employee is offered the prefix '
                .'and the next number after the highest code already starting with it.',
        ));

        Settings::declare(new SettingDeclaration(
            key: NewEmployee::CodeDigits,
            label: 'Digits in an employee code',
            type: 'integer',
            default: 4,
            rule: 'required|integer|min:1|max:10',
            help: 'How many digits follow the prefix, with zeros in front: 4 makes the 42nd code MER-0042.',
        ));
    }
}

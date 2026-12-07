<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Password;

/**
 * "Forgot password" (module 10 step 4, P12), changed in two places: the address column is
 * `work_email`, as on the sign-in page, and the page says and does the same thing whatever was
 * typed.
 *
 * Filament's own tells a stranger "We can't find a user with that email address", and an
 * address asked for twice in a minute "Please wait before retrying", which only an address
 * with an account can earn. Either tells them who has an account here.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        return ['work_email' => $data['email']];
    }

    /**
     * The box emptied whatever was typed. Filament's own empties it only when a link went, so
     * an address left in the box says there is no account behind it.
     */
    public function request(): void
    {
        parent::request();

        $this->form->fill();
    }

    protected function getFailureNotification(string $status): ?Notification
    {
        return $this->getSentNotification(Password::RESET_LINK_SENT);
    }
}

<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The email carrying a link to the panel's own page for setting a password: a new employee's
 * first one (module 10 step 4, P12), or one asked for with "Forgot password".
 *
 * **In our words and never on a case's list of what was sent** (Ankit, 7 December 2026): that
 * list keeps every email's text, and a working password link kept there would undo the
 * reset table keeping only a hash of it. A company rewording it could also drop the link.
 *
 * **Sent at once, not queued** as Filament's own is. A queued job here runs with no client
 * company in scope, so it could not find the person it is for; Filament asks the container for
 * its notification, which is how this one takes its place.
 *
 * ponytail: "Forgot password" takes a moment longer for an address that has an account, the
 * time the mail server takes; send after the response if a review ever measures it.
 */
class PasswordLink extends ResetPassword
{
    /** The panel's signed address for the link, which Filament sets once it has the token. */
    public string $url;

    /** The company's name, on a new employee's first email, which welcomes them rather than resetting. */
    public ?string $welcomeTo = null;

    protected function resetUrl($notifiable): string
    {
        return $this->url;
    }

    protected function buildMailMessage($url): MailMessage
    {
        $hours = intdiv((int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire'), 60);

        // "Forgot password", in our words rather than Laravel's, which counts the day in
        // minutes (Ankit, 7 December 2026).
        if ($this->welcomeTo === null) {
            return (new MailMessage)
                ->subject('Set a new password')
                ->line('Somebody asked for a new password for the account with this email address.')
                ->action('Set a new password', $url)
                ->line("The link works once, for the next {$hours} hours. If you did not ask for it, ignore this email: your password stays as it is.");
        }

        return (new MailMessage)
            ->subject($this->welcomeTo.' — set your password')
            ->greeting('Welcome to '.$this->welcomeTo)
            ->line('Your account is ready. You sign in with this email address, once you have set a password.')
            ->action('Set your password', $url)
            ->line("The link works once, for the next {$hours} hours. If it stops working, press \"Forgot password\" on the sign-in page for a new one.");
    }
}

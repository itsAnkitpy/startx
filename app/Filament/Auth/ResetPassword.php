<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\PasswordReset\ResetPassword as BaseResetPassword;
use SensitiveParameter;

/**
 * The page a password link opens (module 10 step 4, P12), changed in two places: the address
 * column is `work_email`, as on the sign-in page, and it is headed for a new employee's first
 * password as much as a forgotten one. The token stays Filament's and Laravel's: checked
 * against the hash this client company's table keeps, used once, lapsing.
 */
class ResetPassword extends BaseResetPassword
{
    public function getTitle(): string
    {
        return 'Set your password';
    }

    public function getHeading(): string
    {
        return 'Set your password';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return [
            'work_email' => $data['email'],
            'password' => $data['password'],
            'token' => $data['token'],
        ];
    }
}

<?php

namespace App\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * Makes an action ask for the current password before it runs (§7.2): a
 * destructive one, or one that saves a command the server runs. It sets the
 * action's form: any $fields the action needs, then the password.
 */
final class ConfirmsPassword
{
    /** Wrong passwords a user may enter in a minute before every attempt is refused for the rest of it (R07-D15). */
    public const MAX_ATTEMPTS = 5;

    /** @param  list<Component>  $fields */
    public static function apply(Action $action, array $fields = []): Action
    {
        return $action->schema([...$fields, self::field()->required()]);
    }

    /**
     * The password field and its check, for a form that asks for it itself
     * (the IP allowlist, R07-D15). Wrong passwords are throttled per user.
     */
    public static function field(): TextInput
    {
        return TextInput::make('current_password')
            ->label(__('zimam.confirm_password.label'))
            ->password()
            ->revealable()
            ->autocomplete('current-password')
            ->dehydrated(false)
            ->rule(fn (): Closure => function (string $attribute, #[SensitiveParameter] mixed $value, Closure $fail): void {
                $error = self::error($value);
                if ($error !== null) {
                    $fail($error);
                }
            });
    }

    /** Why $value isn't accepted as the user's password, or null: the same check for a page without a Filament form. */
    public static function error(#[SensitiveParameter] mixed $value): ?string
    {
        $key = 'confirm-password:'.auth()->id();
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return __('zimam.confirm_password.throttled', ['seconds' => RateLimiter::availableIn($key)]);
        }
        $password = auth()->user()?->getAuthPassword();
        if (! is_string($value) || ! is_string($password) || ! Hash::check($value, $password)) {
            RateLimiter::hit($key, 60);

            return __('zimam.confirm_password.wrong');
        }

        return null;
    }
}

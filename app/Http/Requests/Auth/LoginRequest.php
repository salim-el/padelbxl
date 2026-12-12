<?php

namespace App\Http\Requests\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /** @throws ValidationException */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt($this->only('email', 'password'), $this->boolean('remember'))) {
            // T16 : 5 échecs bloquent le couple e-mail + IP 15 minutes ; 20 échecs bloquent le compte, quelle que soit l'IP.
            RateLimiter::hit($this->throttleKey(), 900);
            RateLimiter::hit(self::accountKey((string) $this->string('email')), 900);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        RateLimiter::clear(self::accountKey((string) $this->string('email')));
    }

    /**
     * Compteur par compte, commun au site et à l'API (TokenController). Sans lui, changer d'adresse IP redonnait 5 essais.
     * Seuil plus haut que celui par IP : un tiers ne bloque pas facilement le compte d'un joueur (déni de service).
     */
    public const ACCOUNT_MAX_ATTEMPTS = 20;

    public static function accountKey(string $email): string
    {
        return 'login-account|' . Str::transliterate(Str::lower($email));
    }

    /** @throws ValidationException */
    public function ensureIsNotRateLimited(): void
    {
        $account = self::accountKey((string) $this->string('email'));
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5) && ! RateLimiter::tooManyAttempts($account, self::ACCOUNT_MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout($this));

        $seconds = max(RateLimiter::availableIn($this->throttleKey()), RateLimiter::availableIn($account));

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')) . '|' . $this->ip());
    }
}

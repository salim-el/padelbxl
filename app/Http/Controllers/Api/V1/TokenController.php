<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;

class TokenController extends Controller
{
    public const PLAYER_TOKEN_DAYS = 30;

    // Durée minimale d'un échec, comme la connexion web (SessionGuard) : 400 ms couvrent une vérification bcrypt.
    private const TIMEBOX_MICROSECONDS = 400_000;

    /** Connexion d'une application : échange l'e-mail et le mot de passe contre un jeton de joueur. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
        // T16 : même compteur que le formulaire web. Cinq échecs bloquent le couple e-mail et IP quinze minutes.
        $key = Str::transliterate(Str::lower($data['email']) . '|' . $request->ip());
        // Même compteur par compte que le site (LoginRequest) : changer d'adresse IP ne redonne pas d'essais.
        $account = LoginRequest::accountKey($data['email']);
        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($account, LoginRequest::ACCOUNT_MAX_ATTEMPTS)) {
            $seconds = max(RateLimiter::availableIn($key), RateLimiter::availableIn($account));
            throw ValidationException::withMessages(['email' => __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)])]);
        }
        // Même message et même durée pour un e-mail inconnu et un mauvais mot de passe : l'API ne révèle pas qui est inscrit.
        // Sans la durée fixe, un e-mail inconnu répondait plus vite (pas de vérification du mot de passe).
        $user = (new Timebox())->call(function (Timebox $timebox) use ($data) {
            $user = User::where('email', $data['email'])->first();
            if ($user !== null && Hash::check($data['password'], $user->password)) {
                $timebox->returnEarly();

                return $user;
            }

            return null;
        }, self::TIMEBOX_MICROSECONDS);
        if ($user === null) {
            RateLimiter::hit($key, 900);
            RateLimiter::hit($account, 900);
            throw ValidationException::withMessages(['email' => 'Identifiants incorrects.']);
        }
        RateLimiter::clear($key);
        RateLimiter::clear($account);
        if ($user->status !== 'active' || $user->email_verified_at === null) {
            return response()->json(['message' => 'Votre compte doit être actif et votre e-mail confirmé.'], 403);
        }
        // L'API ne sait pas demander le code de double authentification : le personnel passe par l'application web.
        if ($user->isStaff()) {
            return response()->json(['message' => 'Le personnel se connecte par l’application web, avec la double authentification.'], 403);
        }
        $expires = now()->addDays(self::PLAYER_TOKEN_DAYS);
        $token = $user->createToken($data['device_name'], ['bookings'], $expires);
        activity('api')->causedBy($user)->performedOn($token->accessToken)->event('token-created')->log('Jeton API créé');

        return response()->json(['token' => $token->plainTextToken, 'abilities' => ['bookings'], 'expires_at' => $expires->toIso8601String()], 201);
    }

    public function destroy(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();
        $token->delete();
        activity('api')->causedBy($request->user())->performedOn($token)->event('token-revoked')->log('Jeton API révoqué');

        return response()->noContent();
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\Translation;
use App\Services\StripePayments;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /** @see https://inertiajs.com/asset-versioning */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'locale' => app()->getLocale(),
            // F35 : traductions corrigées par l'administrateur, prioritaires sur resources/js/i18n.
            'translations' => Translation::overrides(app()->getLocale()),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'flash' => ['success' => fn () => $request->session()->get('success'), 'error' => fn () => $request->session()->get('error')],
            // F9 : vrai quand le paiement passe par Stripe (mode test) ; les écrans de paiement le disent au joueur.
            'stripe' => app(StripePayments::class)->enabled(),
            'auth' => [
                // Minimisation (RGPD art. 5) : chaque page n'emporte que ce que l'en-tête et les menus affichent.
                // Téléphone et niveau ne vont qu'à la page du profil (ProfileController::edit).
                'user' => $request->user()?->only(['id', 'name', 'email', 'email_verified_at', 'role', 'locale']),
            ],
        ]);
    }
}

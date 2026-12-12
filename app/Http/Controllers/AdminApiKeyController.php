<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * F35 : clés d'API des appareils du club (borne, écran de terrain), gérées par l'administrateur.
 * Même jeton que la commande api:partner-token : droit « terminal », valable un an.
 */
class AdminApiKeyController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('administer-platform'), 403);

        return Inertia::render('admin/api-keys', [
            'keys' => PersonalAccessToken::where('tokenable_type', User::class)->whereJsonContains('abilities', 'terminal')
                ->with('tokenable:id,name')->latest()->get()
                ->map(fn (PersonalAccessToken $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'owner' => $t->tokenable?->getAttribute('name'),
                    'created_at' => $t->created_at,
                    'last_used_at' => $t->last_used_at,
                    'expires_at' => $t->expires_at,
                ]),
            // Le jeton en clair ne s'affiche qu'une fois, juste après sa création : la base n'en garde que l'empreinte.
            'created' => $request->session()->get('api_key'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $token = $request->user()->createToken($data['name'], ['terminal'], now()->addYear());
        activity('api')->causedBy($request->user())->performedOn($token->accessToken)->event('device-token-created')->log('Jeton d’appareil créé');

        return back()->with('api_key', $token->plainTextToken);
    }

    public function destroy(Request $request, PersonalAccessToken $token): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        // Seules les clés d'appareil se gèrent ici ; les jetons des joueurs restent à leur propriétaire.
        abort_unless($token->can('terminal'), 404);
        $token->delete();
        activity('api')->causedBy($request->user())->performedOn($token)->event('token-revoked')->log('Jeton API révoqué');

        return back()->with('success', __('Clé révoquée. L’appareil n’a plus accès.'));
    }
}

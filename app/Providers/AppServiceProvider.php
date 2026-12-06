<?php

namespace App\Providers;

use App\Models\ClubSetting;
use App\Models\User;
use App\Support\TranslationLoader;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // F24 : réglages du club lus une fois par requête.
        $this->app->scoped(ClubSetting::class, fn () => ClubSetting::query()->firstOrFail());
        // F35 : les traductions corrigées par l'administrateur s'ajoutent à celles des fichiers lang/*.json.
        $this->app->extend('translation.loader', fn ($files) => new TranslationLoader($files));
    }

    public function boot(): void
    {
        // Cahier des charges : 15 caractères minimum, sans règle de composition imposée.
        // Refus des mots de passe déjà fuités (Have I Been Pwned, k-anonymat : seuls 5 caractères de l'empreinte SHA-1 partent).
        Password::defaults(fn () => Password::min(15)->max(128)->uncompromised());

        // Politique d'accès (T07) : le droit de gérer le club est défini ici, une seule fois.
        Gate::define('manage-club', fn (User $user) => $user->isStaff());
        Gate::define('administer-platform', fn (User $user) => $user->isAdmin());
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public const LOCALES = ['fr', 'nl', 'en'];

    // Langue de l'adresse (/fr/, /nl/, /en/), sinon celle de la session, sinon celle du compte, sinon le français du club (APP_LOCALE).
    public function handle(Request $request, Closure $next): Response
    {
        $fromUrl = $request->route()?->parameter('locale');
        if ($fromUrl !== null) {
            // Les contrôleurs reçoivent leurs paramètres par position : la langue ne doit pas prendre la place du slug.
            $request->route()->forgetParameter('locale');
            $request->session()->put('locale', $fromUrl);
            // Le reste de l'adresse, pour les balises hreflang de app.blade.php : « » pour l'accueil, « /contact »…
            $request->attributes->set('localized_path', Str::after($request->path(), $fromUrl));
        }

        $locale = $request->session()->get('locale', $request->user()?->locale);
        if (in_array($locale, self::LOCALES, true)) {
            App::setLocale($locale);
        }
        // route('contact') donne /nl/contact au visiteur néerlandophone, côté Laravel comme côté React (Ziggy).
        URL::defaults(['locale' => App::getLocale()]);

        return $next($request);
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class LocaleController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $locale = $request->validate(['locale' => ['required', Rule::in(SetLocale::LOCALES)]])['locale'];
        $request->session()->put('locale', $locale);
        $request->user()?->forceFill(['locale' => $locale])->save();

        // Sur une page publique, la même page dans la nouvelle langue (/fr/contact devient /nl/contact).
        // Rechargement complet : les liens déjà calculés dans le navigateur (Ziggy) prennent la nouvelle langue.
        // shortcut: le paramètre de recherche de la page (?date=) est perdu ; à garder si un joueur s'en plaint.
        return Inertia::location(url(preg_replace('#^/(fr|nl|en)(?=/|$)#', '/' . $locale, url()->previousPath())));
    }
}

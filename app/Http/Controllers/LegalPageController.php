<?php

namespace App\Http\Controllers;

use App\Models\LegalDocument;
use Inertia\Response;
use Inertia\Inertia;

/**
 * CGV et politique de confidentialité : le texte publié par l'administrateur, sinon la page livrée avec l'application.
 * Un contrôleur et non une closure : en production, le cache des routes (php artisan optimize) doit pouvoir les sérialiser.
 */
class LegalPageController extends Controller
{
    public function terms(): Response
    {
        return $this->show('terms', 'Conditions générales', 'legal/terms');
    }

    public function privacy(): Response
    {
        return $this->show('privacy', 'Politique de confidentialité', 'legal/privacy');
    }

    private function show(string $type, string $title, string $component): Response
    {
        $doc = LegalDocument::publishedByAdmin($type, app()->getLocale());

        return $doc === null
            ? Inertia::render($component, ['club' => config('invoicing.seller')])
            : Inertia::render('page', ['page' => ['slug' => $type, 'title' => __($title), 'body' => $doc->content, 'version' => $doc->published_at->format('d/m/Y')]]);
    }
}

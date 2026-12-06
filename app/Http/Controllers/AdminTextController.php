<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Models\Page;
use App\Models\Translation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** F35 : textes des pages publiques et traductions de l'interface, réservés à l'administrateur. */
class AdminTextController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('administer-platform'), 403);

        return Inertia::render('admin/texts', [
            'pages' => Page::orderBy('slug')->orderBy('locale')->get(['id', 'slug', 'locale', 'title', 'body', 'updated_at']),
            'overrides' => Translation::orderBy('locale')->orderBy('key')->get(['id', 'locale', 'key', 'value']),
        ]);
    }

    public function savePage(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'locale' => ['required', Rule::in(SetLocale::LOCALES)],
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        Page::updateOrCreate(
            ['slug' => $data['slug'], 'locale' => $data['locale']],
            ['title' => $data['title'], 'body' => $data['body'], 'updated_by' => $request->user()->id],
        );

        return back()->with('success', __('Page enregistrée.'));
    }

    public function destroyPage(Request $request, Page $page): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $page->delete();

        return back()->with('success', __('Page supprimée.'));
    }

    public function saveTranslation(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $data = $request->validate([
            'locale' => ['required', Rule::in(SetLocale::LOCALES)],
            'key' => ['required', 'string', 'max:150'],
            'value' => ['required', 'string', 'max:1000'],
        ]);
        Translation::updateOrCreate(['locale' => $data['locale'], 'key' => $data['key']], ['value' => $data['value']]);

        return back()->with('success', __('Traduction enregistrée.'));
    }

    public function destroyTranslation(Request $request, Translation $translation): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $translation->delete();

        return back()->with('success', __('Traduction supprimée. Le texte d’origine revient.'));
    }
}

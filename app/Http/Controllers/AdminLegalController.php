<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use App\Models\LegalDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * F35 : l'administrateur publie une nouvelle version des documents légaux, dans les trois langues.
 * Une version publiée ne change plus. Chaque joueur accepte la nouvelle avant sa prochaine réservation (F7).
 */
class AdminLegalController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->can('administer-platform'), 403);

        return Inertia::render('admin/legal', [
            'versions' => LegalDocument::query()
                ->select('type', 'version', DB::raw('min(published_at) as published_at'))
                ->selectSub(fn ($q) => $q->from('consents')->join('legal_documents as d', 'd.id', '=', 'consents.legal_document_id')
                    ->whereColumn('d.type', 'legal_documents.type')->whereColumn('d.version', 'legal_documents.version')
                    ->selectRaw('count(distinct consents.user_id)'), 'consents')
                ->groupBy('type', 'version')->orderBy('type')->orderByDesc('published_at')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('administer-platform'), 403);
        $data = $request->validate([
            'type' => ['required', Rule::in(LegalDocument::REQUIRED)],
            'version' => ['required', 'regex:/^\d{4}\.\d{1,3}$/',
                Rule::unique('legal_documents', 'version')->where('type', $request->input('type'))],
            'published_at' => ['required', 'date', 'after_or_equal:today'],
            'content' => ['required', 'array:' . implode(',', SetLocale::LOCALES)],
            ...collect(SetLocale::LOCALES)->mapWithKeys(fn ($l) => ["content.{$l}" => ['required', 'string', 'max:50000']])->all(),
        ]);
        DB::transaction(function () use ($data, $request) {
            foreach (SetLocale::LOCALES as $locale) {
                LegalDocument::create(['type' => $data['type'], 'version' => $data['version'], 'locale' => $locale,
                    'content' => trim($data['content'][$locale]), 'published_at' => $data['published_at']]);
            }
            activity('staff')->causedBy($request->user())->event('legal-published')
                ->withProperties(['type' => $data['type'], 'version' => $data['version'], 'published_at' => $data['published_at']])
                ->log('Nouvelle version d’un document légal');
        });

        return back()->with('success', __('Version publiée. Chaque joueur l’acceptera avant sa prochaine réservation.'));
    }
}

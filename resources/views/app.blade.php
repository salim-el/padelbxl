<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">

        <title data-inertia>{{ config('app.name', 'Laravel') }}</title>

        {{-- Pages publiques : chaque version cite les trois langues, elle-même comprise, sinon Google ignore les balises. --}}
        {{-- « be » seul serait le biélorusse : la Belgique s'écrit en région (fr-BE, nl-BE). --}}
        @php($localized = request()->attributes->get('localized_path', request()->routeIs('language') ? '' : null))
        @if ($localized !== null)
            @foreach (['fr' => 'fr-BE', 'nl' => 'nl-BE', 'en' => 'en'] as $code => $hreflang)
                <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ url($code . $localized) }}">
            @endforeach
            <link rel="alternate" hreflang="x-default" href="{{ url('/') }}">
            {{-- Adresse canonique dans la même langue : la version néerlandaise ne renvoie jamais vers la française. --}}
            <link rel="canonical" href="{{ url()->current() }}">
        @endif

        {{-- Charte T10 : police système, aucune police téléchargée chez un tiers. --}}

        {{-- Le nonce est créé ici, avant @vite, pour que Vite le pose aussi sur ses balises. --}}
        @routes(nonce: app('csp-nonce'))
        @viteReactRefresh
        @vite(['resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>

<?php

use App\Http\Controllers\AdminAccountingController;
use App\Http\Controllers\AdminApiKeyController;
use App\Http\Controllers\AdminAppealController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminDisputeController;
use App\Http\Controllers\AdminLegalController;
use App\Http\Controllers\AdminStaffController;
use App\Http\Controllers\AdminTextController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CounterController;
use App\Http\Controllers\DisputeController;
use App\Http\Controllers\KioskController;
use App\Http\Controllers\LegalAcceptanceController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\OpenMatchController;
use App\Http\Controllers\PassController;
use App\Http\Controllers\PlanningController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\SuspensionAppealController;
use App\Http\Middleware\SetLocale;
use App\Models\Court;
use App\Models\LegalDocument;
use App\Models\Page;
use App\Models\PricingRule;
use App\Services\Clock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// x-default de Google : sans langue connue, le visiteur choisit la sienne ; sinon il va droit à sa version.
Route::get('/', function (Request $request) {
    $known = $request->session()->get('locale', $request->user()?->locale);

    return in_array($known, SetLocale::LOCALES, true) ? to_route('home') : Inertia::render('language');
})->name('language');

// Pages publiques : le joueur lit les conditions avant de les accepter, sans devoir créer un compte.
// F35 : une version publiée par l'administrateur s'affiche telle qu'il l'a écrite.
$legalPage = fn (string $type, string $title, string $component) => function () use ($type, $title, $component) {
    $doc = LegalDocument::publishedByAdmin($type, app()->getLocale());

    return $doc === null
        ? Inertia::render($component, ['club' => config('invoicing.seller')])
        : Inertia::render('page', ['page' => ['slug' => $type, 'title' => __($title), 'body' => $doc->content, 'version' => $doc->published_at->format('d/m/Y')]]);
};
// Une adresse par langue (/fr/, /nl/, /en/) : Google indexe chaque version. SetLocale lit la langue dans l'adresse.
Route::prefix('{locale}')->where(['locale' => 'fr|nl|en'])->group(function () use ($legalPage) {
    Route::get('/', fn () => Inertia::render('home', [
        'prices' => PricingRule::query()
            ->whereDate('valid_from', '<=', today())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()))
            ->orderBy('start_time')
            ->get()
            ->map(fn (PricingRule $r) => [
                'name' => $r->name,
                'start' => substr($r->start_time, 0, 5),
                'end' => substr($r->end_time, 0, 5),
                'price_cents' => $r->price_cents,
                'sport' => $r->sport,
                // Prix par joueur et durée de chaque tarif : 4 joueurs au padel, 10 au foot à 5, une heure de foot.
                'players' => Court::PLAYERS[$r->sport],
                'minutes' => Clock::slotMinutes($r->sport),
            ]),
    ]))->name('home');
    Route::get('conditions-generales', $legalPage('terms', 'Conditions générales', 'legal/terms'))->name('legal.terms');
    Route::get('confidentialite', $legalPage('privacy', 'Politique de confidentialité', 'legal/privacy'))->name('legal.privacy');
    // F35 : page publique dont l'administrateur écrit le texte, dans la langue du visiteur ou en français.
    Route::get('pages/{slug}', function (string $slug) {
        $page = Page::forLocale($slug, app()->getLocale()) ?? abort(404);

        return Inertia::render('page', ['page' => $page->only(['slug', 'title', 'body', 'updated_at'])]);
    })->where('slug', '[a-z0-9-]+')->name('pages.show');
    Route::get('contact', [ContactController::class, 'create'])->name('contact');
});
// Anciennes adresses sans langue, déjà envoyées ou indexées : redirection définitive vers la langue du visiteur.
foreach (['conditions-generales' => 'legal.terms', 'confidentialite' => 'legal.privacy', 'contact' => 'contact'] as $old => $name) {
    Route::get($old, fn () => to_route($name, status: 301));
}
Route::get('pages/{slug}', fn (string $slug) => to_route('pages.show', ['slug' => $slug], 301))->where('slug', '[a-z0-9-]+');
// Plan du site : chaque page publique dans ses trois langues, sans priority ni changefreq que Google ignore.
Route::get('sitemap.xml', function () {
    $paths = collect(['', '/conditions-generales', '/confidentialite', '/contact'])
        ->merge(Page::query()->distinct()->orderBy('slug')->pluck('slug')->map(fn (string $slug) => "/pages/{$slug}"));
    $urls = $paths->crossJoin(SetLocale::LOCALES)->map(fn (array $p) => '<url><loc>' . e(url($p[1] . $p[0])) . '</loc></url>');

    return response('<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $urls->implode('') . '</urlset>')
        ->header('Content-Type', 'application/xml');
})->name('sitemap');

// Le tableau de bord du kit mène au planning, cœur du produit.

Route::get('planning', PlanningController::class)->name('planning');
Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:3,1')->name('contact.store');
Route::post('locale', LocaleController::class)->middleware('throttle:20,1')->name('locale.update');
// F9 et F30 : notifications signées de Stripe. Seule route exclue du CSRF (bootstrap/app.php) : la signature la remplace.
Route::post('stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');
// F18 et F25 : QR code d'un joueur sans compte, par son lien signé valable jusqu'à la fin du créneau.
Route::get('pass/{player}', [PassController::class, 'show'])->middleware(['signed', 'throttle:30,1'])->name('pass.show');
// F29 : le joueur suspendu ne se connecte plus ; il conteste par le lien signé reçu avec le motif.
Route::get('account/appeal/{suspension}', [SuspensionAppealController::class, 'create'])->middleware('signed')->name('account.appeal');
Route::post('account/appeal/{suspension}', [SuspensionAppealController::class, 'store'])->middleware(['signed', 'throttle:5,1'])->name('account.appeal.store');

// F7 : la nouvelle version des documents est acceptée avant toute réservation.
Route::middleware('auth')->group(function () {
    Route::get('legal/accept', [LegalAcceptanceController::class, 'show'])->name('legal.accept');
    Route::post('legal/accept', [LegalAcceptanceController::class, 'store'])->middleware('throttle:10,1')->name('legal.accept.store');
});

Route::middleware(['auth', 'verified', 'consented'])->group(function () {
    Route::get('bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::post('bookings', [BookingController::class, 'store'])->middleware('throttle:10,1')->name('bookings.store');
    Route::get('bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
    Route::get('bookings/{booking}/checkout', [BookingController::class, 'checkout'])->name('bookings.checkout');
    // Limité : le paiement peut envoyer jusqu'à trois invitations par e-mail.
    Route::post('bookings/{booking}/pay', [BookingController::class, 'pay'])->middleware('throttle:10,1')->name('bookings.pay');
    // F9 : retour de la page de paiement de Stripe ; la session est relue chez Stripe.
    Route::get('bookings/{booking}/paid', [BookingController::class, 'paid'])->middleware('throttle:10,1')->name('bookings.paid');
    Route::post('bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');
    // Limité : un déplacement peut encaisser un supplément.
    Route::post('bookings/{booking}/move', [BookingController::class, 'move'])->middleware('throttle:10,1')->name('bookings.move');
    Route::get('bookings/{booking}/share', [BookingController::class, 'share'])->name('bookings.share');
    Route::post('bookings/{booking}/share', [BookingController::class, 'payShare'])->middleware('throttle:10,1')->name('bookings.share.pay');
    Route::post('bookings/{booking}/share/decline', [BookingController::class, 'declineShare'])->middleware('throttle:10,1')->name('bookings.share.decline');
    Route::post('bookings/{booking}/cover/{player}', [BookingController::class, 'cover'])->scopeBindings()->middleware('throttle:10,1')->name('bookings.cover');
    Route::get('open-matches', [OpenMatchController::class, 'index'])->name('open-matches.index');
    Route::post('open-matches/{booking}/join', [OpenMatchController::class, 'join'])->middleware('throttle:10,1')->name('open-matches.join');
    Route::post('open-matches/{booking}/waitlist', [OpenMatchController::class, 'wait'])->middleware('throttle:10,1')->name('open-matches.wait');
    Route::delete('open-matches/{booking}/waitlist', [OpenMatchController::class, 'leave'])->name('open-matches.leave');
    Route::get('bookings/{booking}/invoices/{invoice:number}/ubl', [BookingController::class, 'ubl'])->scopeBindings()->name('bookings.invoices.ubl');
    Route::get('bookings/{booking}/invoices/{invoice:number}/pdf', [BookingController::class, 'pdf'])->scopeBindings()->name('bookings.invoices.pdf');
    Route::get('bookings/{booking}/invoices/{invoice:number}/credit-notes/{creditNote:number}/pdf', [BookingController::class, 'creditNotePdf'])->scopeBindings()->name('bookings.invoices.credit-notes.pdf');
    Route::post('bookings/{booking}/rematch', [BookingController::class, 'rematch'])->middleware('throttle:10,1')->name('bookings.rematch');
    Route::get('kiosk', [KioskController::class, 'show'])->name('kiosk');
    Route::post('kiosk', [KioskController::class, 'validateToken'])->middleware('throttle:30,1')->name('kiosk.validate');
    Route::get('admin', [AdminController::class, 'index'])->name('admin');
    Route::get('admin/journal', [AdminController::class, 'journal'])->name('admin.journal');
    Route::get('admin/accounting-export', [AdminAccountingController::class, 'export'])->middleware('throttle:10,1')->name('admin.accounting.export');
    Route::get('admin/staff', [AdminStaffController::class, 'index'])->name('admin.staff.index');
    Route::post('admin/staff', [AdminStaffController::class, 'store'])->middleware('throttle:10,1')->name('admin.staff.store');
    Route::patch('admin/staff/{user}', [AdminStaffController::class, 'update'])->name('admin.staff.update');
    Route::post('admin/staff/{user}/resend', [AdminStaffController::class, 'resend'])->middleware('throttle:6,1')->name('admin.staff.resend');
    Route::get('admin/api-keys', [AdminApiKeyController::class, 'index'])->name('admin.api-keys.index');
    Route::post('admin/api-keys', [AdminApiKeyController::class, 'store'])->middleware('throttle:10,1')->name('admin.api-keys.store');
    Route::delete('admin/api-keys/{token}', [AdminApiKeyController::class, 'destroy'])->name('admin.api-keys.destroy');
    Route::get('admin/legal', [AdminLegalController::class, 'index'])->name('admin.legal.index');
    Route::post('admin/legal', [AdminLegalController::class, 'store'])->middleware('throttle:10,1')->name('admin.legal.store');
    Route::get('admin/texts', [AdminTextController::class, 'index'])->name('admin.texts.index');
    Route::put('admin/texts/pages', [AdminTextController::class, 'savePage'])->name('admin.texts.pages.save');
    Route::delete('admin/texts/pages/{page}', [AdminTextController::class, 'destroyPage'])->name('admin.texts.pages.destroy');
    Route::put('admin/texts/translations', [AdminTextController::class, 'saveTranslation'])->name('admin.texts.translations.save');
    Route::delete('admin/texts/translations/{translation}', [AdminTextController::class, 'destroyTranslation'])->name('admin.texts.translations.destroy');
    Route::get('admin/counter', [CounterController::class, 'create'])->name('admin.counter');
    Route::post('admin/counter', [CounterController::class, 'store'])->middleware('throttle:30,1')->name('admin.counter.store');
    Route::get('admin/counter/{booking}', [CounterController::class, 'show'])->name('admin.counter.show');
    Route::post('admin/counter/{booking}/cancel', [CounterController::class, 'cancel'])->name('admin.counter.cancel');
    Route::post('admin/bookings/{booking}/cancel', [AdminController::class, 'cancelBooking'])->middleware('throttle:20,1')->name('admin.bookings.cancel');
    Route::post('admin/users/{user}/suspend', [AdminController::class, 'suspend'])->name('admin.users.suspend');
    Route::post('admin/users/{user}/reactivate', [AdminController::class, 'reactivate'])->name('admin.users.reactivate');
    Route::post('admin/bookings/{booking}/emergency-code', [AdminController::class, 'emergencyCode'])->middleware('throttle:10,1')->name('admin.bookings.emergency-code');
    Route::post('admin/users/{user}/revoke', [AdminController::class, 'revoke'])->name('admin.users.revoke');
    Route::post('admin/users/{user}/credits', [AdminController::class, 'grantCredit'])->name('admin.users.credits');
    Route::post('admin/flags/{flag}/review', [AdminController::class, 'reviewFlag'])->name('admin.flags.review');
    Route::get('admin/appeals', [AdminAppealController::class, 'index'])->name('admin.appeals.index');
    Route::post('admin/appeals/{appeal}/decision', [AdminAppealController::class, 'decide'])->name('admin.appeals.decide');
    Route::patch('admin/pricing-rules/{rule}', [AdminController::class, 'updatePrice'])->name('admin.pricing-rules.update');
    Route::post('admin/pricing-rules', [AdminController::class, 'storePricingRule'])->name('admin.pricing-rules.store');
    Route::put('admin/settings', [AdminController::class, 'updateSettings'])->name('admin.settings.update');
    Route::post('admin/pricing-rules/{rule}/close', [AdminController::class, 'closePricingRule'])->name('admin.pricing-rules.close');
    Route::post('admin/closures', [AdminController::class, 'storeClosure'])->name('admin.closures.store');
    // F17 et F27 : demandes exceptionnelles et décisions.
    Route::get('disputes', [DisputeController::class, 'index'])->name('disputes.index');
    Route::get('bookings/{booking}/dispute', [DisputeController::class, 'create'])->name('disputes.create');
    Route::post('bookings/{booking}/dispute', [DisputeController::class, 'store'])->middleware('throttle:5,1')->name('disputes.store');
    Route::post('disputes/{dispute}/appeal', [DisputeController::class, 'appeal'])->middleware('throttle:5,1')->name('disputes.appeal');
    Route::get('admin/disputes', [AdminDisputeController::class, 'index'])->name('admin.disputes.index');
    Route::get('admin/disputes/{dispute}', [AdminDisputeController::class, 'show'])->name('admin.disputes.show');
    Route::post('admin/disputes/{dispute}/decision', [AdminDisputeController::class, 'decide'])->name('admin.disputes.decide');
    Route::get('admin/disputes/{dispute}/attachment', [AdminDisputeController::class, 'attachment'])->name('admin.disputes.attachment');
    Route::delete('admin/closures/{closure}', [AdminController::class, 'destroyClosure'])->name('admin.closures.destroy');
});

Route::middleware(['auth'])->group(function () {
    Route::redirect('dashboard', '/planning')->name('dashboard');
});

require __DIR__ . '/settings.php';
require __DIR__ . '/auth.php';

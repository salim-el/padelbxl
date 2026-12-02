<?php

use App\Models\LegalDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    // Conditions 2026.3 : plus de blocage automatique après des paiements abandonnés (5.5 : le système signale, une personne
    // décide), et le numéro d'entreprise du club. Une base déjà en service les reçoit ici ; une base neuve, par DatabaseSeeder.
    public function up(): void
    {
        if (! DB::table('legal_documents')->exists()) {
            return;
        }
        // En vigueur au déploiement : chaque joueur l'accepte avant sa prochaine réservation (F7).
        foreach (['fr', 'nl', 'en'] as $locale) {
            DB::table('legal_documents')->insertOrIgnore(['type' => 'terms', 'version' => '2026.3', 'locale' => $locale,
                'content' => LegalDocument::fullText('terms', '2026.3', $locale), 'published_at' => now()]);
        }
    }

    // Une version déjà acceptée reste : la clé étrangère des consentements arrête le retour en arrière sans rien effacer.
    public function down(): void
    {
        DB::table('legal_documents')->where('type', 'terms')->where('version', '2026.3')->delete();
    }
};

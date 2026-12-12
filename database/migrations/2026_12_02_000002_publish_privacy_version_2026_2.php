<?php

use App\Models\LegalDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    // Vie privée 2026.2 : le logiciel s'appelle ArenaBxl, plus PadelBxl. Une base déjà en service la reçoit ici ; une base
    // neuve, par DatabaseSeeder.
    public function up(): void
    {
        if (! DB::table('legal_documents')->exists()) {
            return;
        }
        // En vigueur au déploiement : chaque joueur l'accepte avant sa prochaine réservation (F7).
        foreach (['fr', 'nl', 'en'] as $locale) {
            DB::table('legal_documents')->insertOrIgnore(['type' => 'privacy', 'version' => '2026.2', 'locale' => $locale,
                'content' => LegalDocument::fullText('privacy', '2026.2', $locale), 'published_at' => now()]);
        }
    }

    // Une version déjà acceptée reste : la clé étrangère des consentements arrête le retour en arrière sans rien effacer.
    public function down(): void
    {
        DB::table('legal_documents')->where('type', 'privacy')->where('version', '2026.2')->delete();
    }
};

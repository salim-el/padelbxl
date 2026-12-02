<?php

use App\Models\LegalDocument;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    // T09 : legal_documents.content garde le texte complet de chaque version. Une base déjà en service (Render) n'avait
    // qu'une phrase de renvoi vers la page : elle reçoit ici le texte, tiré de resources/legal.
    public function up(): void
    {
        foreach (DB::table('legal_documents')->get(['id', 'type', 'version', 'locale']) as $doc) {
            if (is_file(resource_path("legal/{$doc->type}-{$doc->version}.{$doc->locale}.txt"))) {
                DB::table('legal_documents')->where('id', $doc->id)->update(['content' => LegalDocument::fullText($doc->type, $doc->version, $doc->locale)]);
            }
        }
    }

    // Le texte complet reste : la phrase de renvoi ne disait rien de plus.
    public function down(): void
    {
    }
};

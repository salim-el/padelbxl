<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Tarif propre à un jour de la semaine (1 = lundi). Vide : tous les jours, comme les tarifs existants.
    public function up(): void
    {
        Schema::table('pricing_rules', function (Blueprint $table) {
            $table->smallInteger('day_of_week')->nullable()->after('name');
        });
        DB::statement('ALTER TABLE pricing_rules ADD CONSTRAINT pricing_rules_day_of_week_check CHECK (day_of_week BETWEEN 1 AND 7)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pricing_rules DROP CONSTRAINT pricing_rules_day_of_week_check');
        Schema::table('pricing_rules', fn (Blueprint $table) => $table->dropColumn('day_of_week'));
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F16 et F21 : le joueur choisit ses rappels ; la date du rappel du match évite de l'envoyer deux fois.
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('remind_match')->default(true);
            $table->boolean('remind_share')->default(true);
        });
        Schema::table('booking_players', function (Blueprint $table) {
            $table->timestamp('match_reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_players', function (Blueprint $table) {
            $table->dropColumn('match_reminded_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['remind_match', 'remind_share']);
        });
    }
};

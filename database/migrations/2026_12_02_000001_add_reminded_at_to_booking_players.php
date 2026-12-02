<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F10 : rappel à 48 h d'une part impayée. La date évite d'envoyer deux fois le même rappel.
    public function up(): void
    {
        Schema::table('booking_players', function (Blueprint $table) {
            $table->timestamp('reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_players', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
    }
};

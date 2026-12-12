<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F15 : le joueur est prévenu une seule fois qu'un avoir arrive à sa fin.
    public function up(): void
    {
        Schema::table('store_credits', function (Blueprint $table) {
            $table->timestampTz('reminded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_credits', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
    }
};

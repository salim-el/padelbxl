<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F30 : empreinte de la carte donnée par Stripe, jamais son numéro. Elle repère une même carte sur plusieurs comptes.
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('card_fingerprint', 64)->nullable();
            $table->index('card_fingerprint');
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn('card_fingerprint'));
    }
};

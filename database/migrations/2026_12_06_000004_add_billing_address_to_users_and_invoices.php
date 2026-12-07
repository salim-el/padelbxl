<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // Adresse de facturation d'une entreprise, recopiée sur chaque facture (mention obligatoire entre assujettis).
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('billing_address', 255)->nullable()->after('vat_number');
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('customer_address', 255)->nullable()->after('customer_vat');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('customer_address'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('billing_address'));
    }
};

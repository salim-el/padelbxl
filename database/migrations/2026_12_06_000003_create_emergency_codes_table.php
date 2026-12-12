<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F19 : code de secours donné par le gérant quand la borne est en panne. Seule l'empreinte est gardée.
    public function up(): void
    {
        Schema::create('emergency_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->index()->constrained()->restrictOnDelete();
            $table->char('code_hash', 64);
            $table->foreignId('issued_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::table('access_logs', function (Blueprint $table) {
            $table->foreignId('emergency_code_id')->nullable()->after('access_pass_id')->index()->constrained()->restrictOnDelete();
        });
        DB::statement("ALTER TABLE access_logs ADD CONSTRAINT access_logs_result_check CHECK (result IN ('granted', 'refused', 'emergency'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE access_logs DROP CONSTRAINT access_logs_result_check');
        Schema::table('access_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('emergency_code_id');
        });
        Schema::dropIfExists('emergency_codes');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    // F35 : textes des pages publiques et traductions de l'interface, modifiables par l'administrateur (T08).
    public function up(): void
    {
        Schema::create('pages', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 60);
            $table->char('locale', 2);
            $table->string('title', 120);
            $table->text('body');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['slug', 'locale']);
        });
        DB::statement("ALTER TABLE pages ADD CONSTRAINT pages_locale_check CHECK (locale IN ('fr', 'nl', 'en'))");

        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->char('locale', 2);
            $table->string('key', 150);
            $table->text('value');
            $table->unique(['locale', 'key']);
        });
        DB::statement("ALTER TABLE translations ADD CONSTRAINT translations_locale_check CHECK (locale IN ('fr', 'nl', 'en'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('translations');
        Schema::dropIfExists('pages');
    }
};

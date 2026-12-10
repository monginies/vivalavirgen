<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->foreignId('office_photo_id')->nullable()->after('photo_path')
                ->constrained('article_photos')->nullOnDelete()
                ->comment('Foto destacada del backoffice; vacía = la principal (la de la web)');
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('office_photo_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->boolean('shared_qr')->default(false)->after('is_bundle')
                ->comment('Un solo QR para todas las unidades (velas, cristalería): salida y entrada por cantidad');
            $table->uuid('qr_token')->nullable()->unique()->after('shared_qr')
                ->comment('Token del QR del artículo cuando shared_qr');
        });
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->dropUnique(['qr_token']);
            $table->dropColumn(['shared_qr', 'qr_token']);
        });
    }
};

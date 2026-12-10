<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->boolean('sold')->default(false)->after('shared_qr')
                ->comment('Se vende, no vuelve (velas, caligrafía): al salir las unidades pasan a «Vendida»');
        });
    }

    public function down(): void
    {
        Schema::table('articles', fn (Blueprint $t) => $t->dropColumn('sold'));
    }
};

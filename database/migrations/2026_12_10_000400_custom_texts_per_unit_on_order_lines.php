<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Un texto por unidad (cada cartel lleva su frase) en lugar de un único texto por línea. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->json('custom_texts')->nullable()->after('unit_price')->comment('Texto de cada unidad de un artículo personalizable (posición = unidad)');
        });
        foreach (DB::table('order_lines')->whereNotNull('custom_text')->get(['id', 'custom_text']) as $row) {
            DB::table('order_lines')->where('id', $row->id)->update(['custom_texts' => json_encode([$row->custom_text], JSON_UNESCAPED_UNICODE)]);
        }
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('custom_text'));
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->text('custom_text')->nullable()->after('unit_price');
        });
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('custom_texts'));
    }
};

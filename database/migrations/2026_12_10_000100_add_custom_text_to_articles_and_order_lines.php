<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $table->boolean('customizable')->default(false)->after('shared_qr')
                ->comment('Personalizable: el cliente indica un texto (carteles pintados a mano, caligrafía)');
            $table->string('custom_prompt', 150)->nullable()->after('customizable')
                ->comment('Pregunta que ve el cliente; vacía = «Texto que quieres que pintemos»');
        });
        Schema::table('order_lines', function (Blueprint $table) {
            $table->text('custom_text')->nullable()->after('unit_price')->comment('Texto que pide el cliente para un artículo personalizable');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', fn (Blueprint $t) => $t->dropColumn('custom_text'));
        Schema::table('articles', fn (Blueprint $t) => $t->dropColumn(['customizable', 'custom_prompt']));
    }
};

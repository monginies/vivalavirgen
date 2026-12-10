<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('settlement_vat')->default(true)->after('deposit_amount')->comment('La liquidación de daños lleva IVA');
            $table->timestamp('settlement_sent_at')->nullable()->after('settlement_vat');
            $table->string('settlement_sent_to')->nullable()->after('settlement_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['settlement_vat', 'settlement_sent_at', 'settlement_sent_to']));
    }
};

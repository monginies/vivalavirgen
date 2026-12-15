<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('deposit_manual')->default(false)->after('deposit_amount')->comment('Fianza fijada a mano en vez del % del material');
            $table->timestamp('deposit_paid_at')->nullable()->after('paid_by')->comment('Reserva/fianza cobrada');
            $table->timestamp('payment_alerted_at')->nullable()->after('deposit_paid_at')->comment('Aviso push de proforma sin pagar en plazo');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['deposit_manual', 'deposit_paid_at', 'payment_alerted_at']);
        });
    }
};

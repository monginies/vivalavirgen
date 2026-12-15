<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('end_client_pays')->default(false)->after('client_id')
                ->comment('Pedido de un profesional que paga su cliente: a tarifa, sin retención, factura a nombre del cliente final');
            $table->string('end_client_name', 150)->nullable()->after('end_client_pays');
            $table->string('end_client_email')->nullable()->after('end_client_name');
            $table->string('end_client_tax_id', 20)->nullable()->after('end_client_email');
            $table->string('end_client_address')->nullable()->after('end_client_tax_id');
            $table->timestamp('commission_settled_at')->nullable()->after('payment_alerted_at')->comment('Comisión del profesional liquidada');
            $table->string('commission_method', 20)->nullable()->after('commission_settled_at')->comment('invoice = nos hace factura, deducted = descontada de un pago');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['end_client_pays', 'end_client_name', 'end_client_email', 'end_client_tax_id', 'end_client_address', 'commission_settled_at', 'commission_method']);
        });
    }
};

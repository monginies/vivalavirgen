<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_units', function (Blueprint $table) {
            $table->decimal('charge', 10, 2)->nullable()->after('return_status')
                ->comment('Lo que se cobra al cliente por esta unidad: coste del arreglo (rota que se repara) o reposición (si se cambia)');
            $table->timestamp('repaired_at')->nullable()->after('charge')->comment('Cuándo se terminó de reparar');
        });
    }

    public function down(): void
    {
        Schema::table('order_units', fn (Blueprint $t) => $t->dropColumn(['charge', 'repaired_at']));
    }
};

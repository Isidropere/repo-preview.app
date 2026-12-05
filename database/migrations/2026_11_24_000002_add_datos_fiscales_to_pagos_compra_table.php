<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega campos fiscales (e-CF / DGII) a la tabla pagos_compra.
     */
    public function up(): void
    {
        Schema::table('pagos_compra', function (Blueprint $table) {
            if (!Schema::hasColumn('pagos_compra', 'tipo_comprobante')) {
                $table->string('tipo_comprobante', 10)->default('E32')->after('autorizacion_pago');
            }
            if (!Schema::hasColumn('pagos_compra', 'rnc_cliente')) {
                $table->string('rnc_cliente', 20)->nullable()->after('tipo_comprobante')->index();
            }
            if (!Schema::hasColumn('pagos_compra', 'razon_social')) {
                $table->string('razon_social', 255)->nullable()->after('rnc_cliente');
            }
            if (!Schema::hasColumn('pagos_compra', 'ncf')) {
                $table->string('ncf', 30)->nullable()->after('razon_social')->index();
            }
            if (!Schema::hasColumn('pagos_compra', 'ncf_emitido_at')) {
                $table->timestamp('ncf_emitido_at')->nullable()->after('ncf');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pagos_compra', function (Blueprint $table) {
            $cols = ['tipo_comprobante', 'rnc_cliente', 'razon_social', 'ncf', 'ncf_emitido_at'];
            $toDrop = array_filter($cols, fn($c) => Schema::hasColumn('pagos_compra', $c));
            if (!empty($toDrop)) {
                $table->dropColumn($toDrop);
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega campos fiscales (ITBIS y e-CF / DGII) a pagos_registro_talento.
     */
    public function up(): void
    {
        Schema::table('pagos_registro_talento', function (Blueprint $table) {
            if (!Schema::hasColumn('pagos_registro_talento', 'subtotal')) {
                $table->decimal('subtotal', 10, 2)->default(0)->after('monto_pagado');
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'impuestos')) {
                $table->decimal('impuestos', 10, 2)->default(0)->after('subtotal');
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'itbis_pct')) {
                $table->decimal('itbis_pct', 5, 2)->default(18.00)->after('impuestos');
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'tipo_comprobante')) {
                $table->string('tipo_comprobante', 10)->default('E32')->after('itbis_pct');
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'rnc_cliente')) {
                $table->string('rnc_cliente', 20)->nullable()->after('tipo_comprobante')->index();
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'razon_social')) {
                $table->string('razon_social', 255)->nullable()->after('rnc_cliente');
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'ncf')) {
                $table->string('ncf', 30)->nullable()->after('razon_social')->index();
            }
            if (!Schema::hasColumn('pagos_registro_talento', 'ncf_emitido_at')) {
                $table->timestamp('ncf_emitido_at')->nullable()->after('ncf');
            }
        });

        // Registros históricos previos a cobrar ITBIS en publicaciones:
        // preservar exactitud contable donde subtotal = monto_pagado e impuestos = 0.00
        if (Schema::hasTable('pagos_registro_talento')) {
            DB::table('pagos_registro_talento')
                ->where('subtotal', 0)
                ->where('monto_pagado', '>', 0)
                ->update([
                    'subtotal'         => DB::raw('monto_pagado'),
                    'impuestos'        => 0.00,
                    'itbis_pct'        => 0.00,
                    'tipo_comprobante' => 'E32',
                ]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pagos_registro_talento', function (Blueprint $table) {
            $cols = [
                'subtotal',
                'impuestos',
                'itbis_pct',
                'tipo_comprobante',
                'rnc_cliente',
                'razon_social',
                'ncf',
                'ncf_emitido_at',
            ];
            $toDrop = array_filter($cols, fn($c) => Schema::hasColumn('pagos_registro_talento', $c));
            if (!empty($toDrop)) {
                $table->dropColumn($toDrop);
            }
        });
    }
};

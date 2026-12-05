<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pago_envio_intercambio')) {
            Schema::table('pago_envio_intercambio', function (Blueprint $table) {
                if (!Schema::hasColumn('pago_envio_intercambio', 'monto_envio')) {
                    $table->decimal('monto_envio', 10, 2)->default(0.00)->after('monto');
                }
                if (!Schema::hasColumn('pago_envio_intercambio', 'impuestos')) {
                    $table->decimal('impuestos', 10, 2)->default(0.00)->after('monto_envio');
                }
            });

            // Preservar los montos históricos ya cobrados/asentados en caja como base sin impuesto retroactivo.
            DB::table('pago_envio_intercambio')
                ->where('monto_envio', 0)
                ->where('monto', '>', 0)
                ->update([
                    'monto_envio' => DB::raw('monto'),
                    'impuestos'   => 0.00,
                ]);
        }

        if (Schema::hasTable('solicitudes_transporte')) {
            Schema::table('solicitudes_transporte', function (Blueprint $table) {
                if (!Schema::hasColumn('solicitudes_transporte', 'subtotal_estimado')) {
                    $table->decimal('subtotal_estimado', 12, 2)->default(0.00)->after('precio_estimado_total');
                }
                if (!Schema::hasColumn('solicitudes_transporte', 'itbis_pct')) {
                    $table->decimal('itbis_pct', 5, 2)->default(18.00)->after('subtotal_estimado');
                }
                if (!Schema::hasColumn('solicitudes_transporte', 'impuestos_estimados')) {
                    $table->decimal('impuestos_estimados', 12, 2)->default(0.00)->after('itbis_pct');
                }
            });

            // Inicializar subtotal_estimado en registros históricos previos sin alterar su total.
            DB::table('solicitudes_transporte')
                ->where('subtotal_estimado', 0)
                ->whereNotNull('precio_estimado_total')
                ->where('precio_estimado_total', '>', 0)
                ->update([
                    'subtotal_estimado'   => DB::raw('precio_estimado_total'),
                    'itbis_pct'           => 0.00,
                    'impuestos_estimados' => 0.00,
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pago_envio_intercambio')) {
            Schema::table('pago_envio_intercambio', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['monto_envio', 'impuestos'],
                    fn ($col) => Schema::hasColumn('pago_envio_intercambio', $col)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('solicitudes_transporte')) {
            Schema::table('solicitudes_transporte', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['subtotal_estimado', 'itbis_pct', 'impuestos_estimados'],
                    fn ($col) => Schema::hasColumn('solicitudes_transporte', $col)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};

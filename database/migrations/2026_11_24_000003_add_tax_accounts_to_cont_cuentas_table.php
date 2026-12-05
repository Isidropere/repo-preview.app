<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega cuentas contables de impuestos por pagar (ITBIS e ISR) y envíos al catálogo ERP.
     */
    public function up(): void
    {
        if (!Schema::hasTable('cont_cuentas')) {
            return;
        }

        $idPasivosCorrientes = DB::table('cont_cuentas')->where('codigo', '2.1')->value('id');
        $idIngresos = DB::table('cont_cuentas')->where('codigo', '4')->value('id');

        $cuentas = [
            [
                'codigo'             => '2.1.02',
                'nombre'             => 'ITBIS POR PAGAR (DGII)',
                'tipo'               => 'pasivo',
                'nivel'              => 3,
                'id_padre'           => $idPasivosCorrientes,
                'permite_movimiento' => 1,
            ],
            [
                'codigo'             => '2.1.03',
                'nombre'             => 'ISR RETENIDO POR PAGAR (DGII)',
                'tipo'               => 'pasivo',
                'nivel'              => 3,
                'id_padre'           => $idPasivosCorrientes,
                'permite_movimiento' => 1,
            ],
            [
                'codigo'             => '4.3',
                'nombre'             => 'INGRESOS POR ENVÍOS',
                'tipo'               => 'ingreso',
                'nivel'              => 2,
                'id_padre'           => $idIngresos,
                'permite_movimiento' => 1,
            ],
        ];

        foreach ($cuentas as $cuenta) {
            $exists = DB::table('cont_cuentas')->where('codigo', $cuenta['codigo'])->exists();
            if (!$exists) {
                DB::table('cont_cuentas')->insert(array_merge($cuenta, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('cont_cuentas') || !Schema::hasTable('cont_diario_detalles')) {
            return;
        }

        foreach (['2.1.02', '2.1.03'] as $codigo) {
            $id = DB::table('cont_cuentas')->where('codigo', $codigo)->value('id');
            if ($id && !DB::table('cont_diario_detalles')->where('id_cuenta', $id)->exists()) {
                DB::table('cont_cuentas')->where('id', $id)->delete();
            }
        }
    }
};

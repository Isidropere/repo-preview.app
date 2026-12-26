<?php

namespace Database\Seeders;

use App\Models\DgiiSecuenciaEncf;
use Illuminate\Database\Seeder;

/**
 * Carga en ambiente PRODUCCIÓN ('ecf') las 8 secuencias oficiales autorizadas por la DGII
 * para CAMBIALORD COM SRL (RNC 132968808) — Solicitud 6010223896 (07/12/2026).
 *
 * Es idempotente (firstOrCreate): si una secuencia ya existe NO sobrescribe secuencia_actual.
 *
 * Uso al pasar a producción en cambialord.com:
 *   php artisan db:seed --class=DgiiProduccionSecuenciasSeeder
 */
class DgiiProduccionSecuenciasSeeder extends Seeder
{
    public function run(): void
    {
        $rangos = [
            [
                'tipo_ecf'           => '31',
                'desde'              => 1,
                'hasta'              => 150,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880041 (Crédito Fiscal E31)',
            ],
            [
                'tipo_ecf'           => '32',
                'desde'              => 1,
                'hasta'              => 2000,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => null,
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880042 (Consumo E32)',
            ],
            [
                'tipo_ecf'           => '33',
                'desde'              => 1,
                'hasta'              => 100,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880045 (Nota de Débito E33)',
            ],
            [
                'tipo_ecf'           => '34',
                'desde'              => 1,
                'hasta'              => 1000,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => null,
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880046 (Nota de Crédito E34)',
            ],
            [
                'tipo_ecf'           => '41',
                'desde'              => 1,
                'hasta'              => 100,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880047 (Compras Proveedor Informal E41)',
            ],
            [
                'tipo_ecf'           => '43',
                'desde'              => 1,
                'hasta'              => 100,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880048 (Gastos Menores E43)',
            ],
            [
                'tipo_ecf'           => '44',
                'desde'              => 1,
                'hasta'              => 150,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880049 (Regímenes Especiales E44)',
            ],
            [
                'tipo_ecf'           => '45',
                'desde'              => 1,
                'hasta'              => 450,
                'fecha_autorizacion' => '2026-12-07',
                'fecha_vencimiento'  => '2027-12-31',
                'notas'              => 'Solicitud DGII 6010223896 | Autorización 6005880051 (Gubernamental E45)',
            ],
        ];

        $creados = 0;
        foreach ($rangos as $r) {
            $sec = DgiiSecuenciaEncf::firstOrCreate(
                [
                    'ambiente' => 'ecf',
                    'tipo_ecf' => $r['tipo_ecf'],
                    'prefijo'  => 'E',
                    'desde'    => $r['desde'],
                    'hasta'    => $r['hasta'],
                ],
                [
                    'secuencia_actual'   => 0,
                    'fecha_autorizacion' => $r['fecha_autorizacion'],
                    'fecha_vencimiento'  => $r['fecha_vencimiento'],
                    'activo'             => true,
                    'notas'              => $r['notas'],
                ]
            );
            if ($sec->wasRecentlyCreated) {
                $creados++;
            }
        }

        $this->command?->info("Secuencias DGII Producción (ecf) procesadas: {$creados} nuevas creadas (total 8 tipos: E31, E32, E33, E34, E41, E43, E44, E45).");
    }
}

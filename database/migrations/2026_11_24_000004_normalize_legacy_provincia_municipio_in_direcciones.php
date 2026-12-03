<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Normaliza códigos legacy sin cero a la izquierda (ej. '1' → '01' y '1' → '01-01')
     * en la tabla direcciones para que coincidan con provincias y municipios.
     */
    public function up(): void
    {
        if (!Schema::hasTable('direcciones') || !Schema::hasTable('provincias') || !Schema::hasTable('municipios')) {
            return;
        }

        $provinciasValidas = DB::table('provincias')->pluck('id_provincia')->all();
        $municipiosValidos = DB::table('municipios')->pluck('id_municipio')->all();

        $direcciones = DB::table('direcciones')
            ->whereNotIn('id_provincia', $provinciasValidas)
            ->orWhereNotIn('id_municipio', $municipiosValidos)
            ->get(['id_direccion', 'id_provincia', 'id_municipio']);

        foreach ($direcciones as $dir) {
            $updates = [];

            $provRaw = trim((string) $dir->id_provincia);
            $provResuelta = $provRaw;
            if (!in_array($provRaw, $provinciasValidas, true) && ctype_digit($provRaw)) {
                $paddedProv = str_pad($provRaw, 2, '0', STR_PAD_LEFT);
                if (in_array($paddedProv, $provinciasValidas, true)) {
                    $provResuelta = $paddedProv;
                    $updates['id_provincia'] = $paddedProv;
                }
            }

            $munRaw = trim((string) ($dir->id_municipio ?? ''));
            if ($munRaw !== '' && !in_array($munRaw, $municipiosValidos, true) && ctype_digit($munRaw)) {
                $candMunicipio = str_pad($munRaw, 2, '0', STR_PAD_LEFT) . '-' . $provResuelta;
                if (in_array($candMunicipio, $municipiosValidos, true)) {
                    $updates['id_municipio'] = $candMunicipio;
                } elseif (in_array($provResuelta . '-' . str_pad($munRaw, 2, '0', STR_PAD_LEFT), $municipiosValidos, true)) {
                    $updates['id_municipio'] = $provResuelta . '-' . str_pad($munRaw, 2, '0', STR_PAD_LEFT);
                } else {
                    $primero = DB::table('municipios')
                        ->where('id_provincia', $provResuelta)
                        ->orderBy('id_municipio')
                        ->value('id_municipio');
                    if ($primero) {
                        $updates['id_municipio'] = $primero;
                    }
                }
            }

            if (!empty($updates)) {
                DB::table('direcciones')
                    ->where('id_direccion', $dir->id_direccion)
                    ->update($updates);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Normalización de datos huérfanos; no se revierte a IDs rotos.
    }
};

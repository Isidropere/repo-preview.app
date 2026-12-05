<?php

namespace App\Services;

use App\Models\DeliveryZona;
use Illuminate\Support\Facades\DB;

/**
 * ============================================================
 * DeliveryService — Cálculo de costos de envío
 * ============================================================
 *
 * Gestiona zonas de delivery y calcula costos de envío basado en:
 * - Municipio de origen y destino
 * - Peso y dimensiones del artículo
 * - Tipo de zona (corta, larga, especial)
 * - Porcentajes por ruta (cortas/largas/especiales) sobre precio base proveedor
 *
 * Los servicios (talentos, categoría 29) están excluidos del
 * cálculo de delivery — solo aplica a artículos físicos.
 *
 * Configuración en tabla: delivery_config
 * Zonas en tabla: delivery_zonas
 * ============================================================
 */
class DeliveryService
{
    /**
     * Lista zonas activas.
     */
    public function listarZonas(): array
    {
        $zonas = DeliveryZona::where('activo', true)
            ->orderBy('tipo')
            ->get(['id', 'zona', 'tipo', 'pueblos', 'precio_empresa', 'precio_persona', 'dias_entrega']);

        return ['success' => true, 'data' => $zonas];
    }

    /**
     * Calcula costo de envío para un pueblo.
     */
    public function calcular(
        string $pueblo,
        string $tipoDestinatario,
        float $valorArticulo,
        float $peso = 0,
        float $alto = 0,
        float $ancho = 0,
        float $profundo = 0
    ): array
    {
        $pueblo = strtolower(trim($pueblo));

        if (empty($pueblo)) {
            return ['success' => false, 'message' => 'El campo pueblo es requerido.'];
        }

        $zonaEncontrada = $this->buscarZonaPorPueblo($pueblo);
        
        // Buscar el municipio en la base de datos usando coincidencias (como hace buscarZonaPorPueblo)
        $municipiosDb = \App\Models\Municipio::with('provincia')->get();
        $municipioModel = null;
        foreach ($municipiosDb as $mun) {
            $munName = strtolower(trim($mun->municipio));
            if (str_contains($munName, $pueblo) || str_contains($pueblo, $munName)) {
                $municipioModel = $mun;
                break;
            }
        }

        // Verificamos estatus activo
        $isMunicipioInactivo = false;
        if ($municipioModel) {
            // Si lo encuentra, verificar que tanto el municipio como la provincia estén activos
            if (!$municipioModel->activo_entrega || ($municipioModel->provincia && !$municipioModel->provincia->activo_entrega)) {
                $isMunicipioInactivo = true;
            }
        } else {
            // Si el pueblo no existe en la tabla de municipios, se considera inactivo por seguridad
            $isMunicipioInactivo = true;
        }

        if (!$zonaEncontrada || $isMunicipioInactivo) {
            $user = auth()->user() ?? auth('sanctum')->user();
            if ($user) {
                $userName = trim(($user->nombres ?? '') . ' ' . ($user->apellidos ?? ''));
                if (empty($userName)) {
                    $userName = $user->email ?? 'Usuario';
                }

                $notifMensaje = "El usuario comprador {$userName} (ID: {$user->id}) tiene registrada la dirección '{$pueblo}', pero no se pudo calcular el costo de envío porque no está registrada en los cálculos de Análisis de costos de envío. Por favor, regístrela.";

                $admins = \App\Models\User::where('isAdmin', 1)
                    ->orWhere('isSuperAdmin', 1)
                    ->get();

                foreach ($admins as $admin) {
                    $alreadyNotified = \App\Models\Message::where('id_receptor', $admin->id)
                        ->where('mensaje', 'like', "%la dirección '{$pueblo}'%")
                        ->where('mensaje', 'like', "%(ID: {$user->id})%")
                        ->where('leido', false)
                        ->exists();

                    if (!$alreadyNotified) {
                        \App\Models\Message::create([
                            'id_emisor'   => null,
                            'id_receptor' => $admin->id,
                            'mensaje'     => $notifMensaje,
                            'leido'       => false,
                        ]);

                        try {
                            \Illuminate\Support\Facades\DB::table('notificaciones')->insert([
                                'id_usuario'  => $admin->id,
                                'mensaje'     => $notifMensaje,
                                'leida'       => 0,
                                'fecha_envio' => now()
                            ]);
                        } catch (\Throwable $e) {
                            // Si la tabla no existe o falla la consulta, ignorar
                        }

                        event(new \App\Events\NuevaNotificacion($notifMensaje, $admin->id));
                    }
                }
                
                // Guardar el registro de zona no contemplada
                try {
                    \App\Models\ZonaNoContempladaRequest::create([
                        'user_id' => $user->id,
                        'pueblo'  => $pueblo,
                    ]);
                } catch (\Throwable $e) {
                    // Ignorar si falla la inserción
                }
            } else {
                // Si no hay usuario autenticado (guest?), igual lo guardamos
                try {
                    \App\Models\ZonaNoContempladaRequest::create([
                        'user_id' => null,
                        'pueblo'  => $pueblo,
                    ]);
                } catch (\Throwable $e) {
                    // Ignorar
                }
            }

            return [
                'success' => false,
                'error_code' => 'ZONA_NO_CONTEMPLADA',
                'message' => 'Actualmente no está contemplado viajar a esa zona del país.'
            ];
        }

        return array_merge(
            ['success' => true, 'pueblo_buscado' => $pueblo],
            $this->calcularPorZona($zonaEncontrada, $tipoDestinatario, $valorArticulo, $peso, $alto, $ancho, $profundo)
        );
    }

    /**
     * Calcula costo de envío para una zona concreta (misma lógica que calcular()).
     */
    public function calcularPorZona(
        DeliveryZona $zona,
        string $tipoDestinatario = 'persona',
        float $valorArticulo = 0,
        float $peso = 0,
        float $alto = 0,
        float $ancho = 0,
        float $profundo = 0
    ): array
    {
        $precioBase = $tipoDestinatario === 'empresa'
            ? (float) $zona->precio_empresa
            : (float) $zona->precio_persona;

        $config = $this->obtenerConfigZona($zona->tipo);

        $pctGanancia   = $config ? (float) $config->porcentaje            : 0;
        $pctPlataforma = $config ? (float) $config->porcentaje_plataforma : 0;
        $pctSeguro     = $config ? (float) $config->porcentaje_seguro     : 0;
        $pctManejo     = $config ? (float) $config->porcentaje_manejo     : 0;

        $costoFlete      = round($precioBase * (1 + $pctGanancia / 100), 2);
        $costoPlataforma = round($precioBase * ($pctPlataforma / 100), 2);
        $costoSeguro     = round($precioBase * ($pctSeguro / 100), 2);
        $costoManejo     = round($precioBase * ($pctManejo / 100), 2);
        $costoTotal      = round($costoFlete + $costoPlataforma + $costoSeguro + $costoManejo, 2);

        // Calcular recargo por sobredimensionado / sobrepeso
        $recargo = 0.00;
        $recargoAplicado = false;
        $sobredimensionado = DB::table('delivery_config')->where('clave', 'sobredimensionado')->first();
        if ($sobredimensionado) {
            $minPeso = (float) ($sobredimensionado->min_peso_lbs ?? 0);
            $intervaloPeso = (float) ($sobredimensionado->intervalo_peso_lbs ?? 0);
            $minAlto = (float) ($sobredimensionado->min_alto_cm ?? 0);
            $minAncho = (float) ($sobredimensionado->min_ancho_cm ?? 0);
            $minProfundo = (float) ($sobredimensionado->min_profundo_cm ?? 0);
            $montoRecargo = (float) ($sobredimensionado->recargo_monto ?? 0);

            // Calcular recargo por sobrepeso escalonado
            if ($minPeso > 0 && $peso > $minPeso) {
                if ($intervaloPeso > 0) {
                    $exceso = $peso - $minPeso;
                    $intervalos = ceil($exceso / $intervaloPeso);
                    $recargo += $intervalos * $montoRecargo;
                } else {
                    $recargo += $montoRecargo;
                }
                $recargoAplicado = true;
            }

            // Calcular recargo fijo por sobredimensionado
            if (
                ($minAlto > 0 && $alto > $minAlto) ||
                ($minAncho > 0 && $ancho > $minAncho) ||
                ($minProfundo > 0 && $profundo > $minProfundo)
            ) {
                $recargo += $montoRecargo;
                $recargoAplicado = true;
            }

            if ($recargoAplicado) {
                $costoTotal = round($costoTotal + $recargo, 2);
            }
        }

        $diasHabiles = match ($zona->tipo) {
            'corta' => 5, 'larga' => 7, 'especial' => 10, default => 7,
        };

        $desgloseFiscal = $this->desglosarItbisEnvio($costoTotal);

        return [
            'zona'              => $zona->zona,
            'tipo'              => $zona->tipo,
            'dias_entrega'      => $zona->dias_entrega,
            'dias_habiles'      => $diasHabiles,
            'tipo_destinatario' => $tipoDestinatario,
            'valor_articulo'    => $valorArticulo,
            'desglose' => [
                'precio_base_proveedor' => $precioBase,
                'ganancia_negocio_pct'  => $pctGanancia,
                'costo_flete'           => $costoFlete,
                'plataforma_pct'        => $pctPlataforma,
                'costo_plataforma'      => $costoPlataforma,
                'seguro_pct'            => $pctSeguro,
                'costo_seguro'          => $costoSeguro,
                'manejo_pct'            => $pctManejo,
                'costo_manejo'          => $costoManejo,
                'recargo_sobredimensionado' => $recargo,
                'sobredimensionado_aplicado' => $recargoAplicado,
            ],
            'costo_envio_total'     => $costoTotal,
            'itbis_pct'             => $desgloseFiscal['itbis_pct'],
            'itbis_envio'           => $desgloseFiscal['itbis_envio'],
            'costo_envio_con_itbis' => $desgloseFiscal['costo_envio_con_itbis'],
        ];
    }

    /**
     * Calcula el ITBIS vigente aplicado sobre un costo base de envío.
     *
     * @return array{costo_envio_total: float, itbis_pct: float, itbis_envio: float, costo_envio_con_itbis: float}
     */
    public function desglosarItbisEnvio(float $costoBase, ?float $itbisPct = null): array
    {
        $costoBase = max(0.0, round($costoBase, 2));
        $pct = $itbisPct ?? (float) (CheckoutService::obtenerTasasImpuestos()['itbis'] ?? 18.00);
        $itbisEnvio = $costoBase > 0 ? round($costoBase * ($pct / 100), 2) : 0.0;

        return [
            'costo_envio_total'     => $costoBase,
            'itbis_pct'             => $pct,
            'itbis_envio'           => $itbisEnvio,
            'costo_envio_con_itbis' => round($costoBase + $itbisEnvio, 2),
        ];
    }

    /**
     * Obtiene toda la configuración de delivery.
     */
    public function obtenerConfig(): array
    {
        $config = DB::table('delivery_config')->get();
        return ['success' => true, 'data' => $config];
    }

    /**
     * Actualiza porcentajes de una clave de configuración.
     */
    public function actualizarConfig(string $clave, array $datos): array
    {
        $allowed = ['cortas', 'largas', 'especiales', 'chequeados', 'sobredimensionado', 'itbis', 'isr'];
        if (!in_array($clave, $allowed)) {
            return ['success' => false, 'message' => 'Clave inválida.'];
        }

        DB::table('delivery_config')->where('clave', $clave)->update(array_merge($datos, [
            'updated_at' => now(),
        ]));

        $updated = DB::table('delivery_config')->where('clave', $clave)->first();
        return ['success' => true, 'data' => $updated];
    }

    // ───────────────────────────────────────────────────────
    // Helpers privados
    // ───────────────────────────────────────────────────────

    private function buscarZonaPorPueblo(string $pueblo): ?DeliveryZona
    {
        foreach (DeliveryZona::where('activo', true)->get() as $zona) {
            foreach ($zona->pueblos as $p) {
                if (str_contains(strtolower($p), $pueblo) || str_contains($pueblo, strtolower($p))) {
                    return $zona;
                }
            }
        }
        return null;
    }

    private function obtenerConfigZona(string $tipo): ?object
    {
        $clave = match ($tipo) {
            'corta'     => 'cortas',
            'larga'     => 'largas',
            'especial'  => 'especiales',
            'chequeado' => 'chequeados',
            default     => $tipo,
        };

        return DB::table('delivery_config')->where('clave', $clave)->first();
    }
}

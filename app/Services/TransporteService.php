<?php

namespace App\Services;

use App\Models\SolicitudTransporte;
use App\Models\TransporteCamion;
use App\Models\TransporteConfiguracion;

/**
 * Lógica compartida de tarifas, cálculo de ruta e ITBIS para Solicitudes de Transporte y Mudanza.
 */
class TransporteService
{
    /**
     * Reglas de validación comunes entre Web y API móvil.
     */
    public function validationRules(): array
    {
        return [
            'tipo_servicio'                 => 'required|in:transporte,mudanza',
            'nombre'                        => 'required|string|max:255',
            'apellido'                      => 'required|string|max:255',
            'cedula'                        => 'required|string|max:20',
            'telefono'                      => 'required|string|max:20',
            'correo'                        => 'required|email|max:255',
            'fecha_servicio'                => 'required|date',
            'punto_recogida'                => 'nullable|string|max:255',
            'punto_recogida_address'        => 'nullable|string|max:500',
            'piso_origen'                   => 'nullable|string|max:50',
            'punto_entrega'                 => 'nullable|string|max:255',
            'punto_entrega_address'         => 'nullable|string|max:500',
            'piso_destino'                  => 'nullable|string|max:50',
            'distancia_km'                  => 'nullable|numeric',
            'precio_estimado_total'         => 'nullable|numeric',
            'dimensiones_carga'             => 'nullable|string|max:1000',
            'camion_tamano'                 => 'nullable|string|max:150',
            'cantidad_personas'             => 'nullable|integer|min:1',
            'cantidad_productos_transporte' => 'nullable|integer|min:1',
            'peso_carga'                    => 'nullable|numeric|min:0',
        ];
    }

    /**
     * Configuraciones globales de transporte junto con la tasa vigente de ITBIS.
     */
    public function obtenerConfiguracion(): array
    {
        $tasas = CheckoutService::obtenerTasasImpuestos();

        return [
            'precio_km_transporte'     => (float) TransporteConfiguracion::get('precio_km_transporte', 50),
            'precio_km_mudanza'        => (float) TransporteConfiguracion::get('precio_km_mudanza', 100),
            'limite_articulos_mudanza' => (int) TransporteConfiguracion::get('limite_articulos_mudanza', 5),
            'latitud_base'             => (float) TransporteConfiguracion::get('latitud_base', 18.4861),
            'longitud_base'            => (float) TransporteConfiguracion::get('longitud_base', -69.9312),
            'precio_camion_pequeno'    => (float) TransporteConfiguracion::get('precio_camion_pequeno', 1500),
            'precio_camion_mediano'    => (float) TransporteConfiguracion::get('precio_camion_mediano', 3000),
            'precio_camion_grande'     => (float) TransporteConfiguracion::get('precio_camion_grande', 5000),
            'precio_por_persona'       => (float) TransporteConfiguracion::get('precio_por_persona', 500),
            'precio_km_operacion'      => (float) TransporteConfiguracion::get('precio_km_operacion', 50),
            'peso_base_maximo'         => (float) TransporteConfiguracion::get('peso_base_maximo', 40),
            'intervalo_peso_extra'     => (float) TransporteConfiguracion::get('intervalo_peso_extra', 20),
            'precio_peso_extra'        => (float) TransporteConfiguracion::get('precio_peso_extra', 50),
            'itbis_pct'                => (float) ($tasas['itbis'] ?? 18.00),
        ];
    }

    /**
     * Calcula distancias, subtotal, ITBIS y persiste una SolicitudTransporte.
     */
    public function crearSolicitud(array $validated, ?int $userId = null): SolicitudTransporte
    {
        if ($userId !== null) {
            $validated['id_usuario'] = $userId;
        }

        $validated['direccion'] = $validated['punto_recogida_address'] ?? 'No especificada';
        $validated['dimensiones_carga'] = $validated['dimensiones_carga'] ?? 'No especificadas';

        $cfg = $this->obtenerConfiguracion();

        $distanciaAB = (float) ($validated['distancia_km'] ?? 0);
        if ($distanciaAB <= 0 && !empty($validated['punto_recogida']) && !empty($validated['punto_entrega'])) {
            $coordsA = explode(',', $validated['punto_recogida']);
            $coordsB = explode(',', $validated['punto_entrega']);
            if (count($coordsA) === 2 && count($coordsB) === 2) {
                $distanciaAB = $this->calcCrow(
                    (float) trim($coordsA[0]),
                    (float) trim($coordsA[1]),
                    (float) trim($coordsB[0]),
                    (float) trim($coordsB[1])
                );
                $validated['distancia_km'] = round($distanciaAB, 2);
            }
        }

        $distanciaBaseA = 0.0;
        if (!empty($validated['punto_recogida'])) {
            $coordsA = explode(',', $validated['punto_recogida']);
            if (count($coordsA) === 2) {
                $distanciaBaseA = $this->calcCrow(
                    $cfg['latitud_base'],
                    $cfg['longitud_base'],
                    (float) trim($coordsA[0]),
                    (float) trim($coordsA[1])
                );
            }
        }
        $validated['distancia_base_a_origen'] = round($distanciaBaseA, 2);

        if ($validated['tipo_servicio'] === 'transporte') {
            $cantProductos = (int) ($validated['cantidad_productos_transporte'] ?? 0);
            if ($cantProductos > $cfg['limite_articulos_mudanza']) {
                $validated['tipo_servicio'] = 'mudanza';
                $camionMediano = TransporteCamion::where('activo', true)
                    ->where('nombre', 'like', '%Mediano%')
                    ->first()
                    ?? TransporteCamion::where('activo', true)->orderBy('medida_pies', 'asc')->first();
                $validated['camion_tamano'] = $camionMediano?->nombre ?? 'mediano';
                $validated['cantidad_personas'] = $validated['cantidad_personas'] ?? 2;
            }
        }

        if ($validated['tipo_servicio'] === 'mudanza') {
            $camionPrice = $this->resolverPrecioCamion($validated['camion_tamano'] ?? null, $cfg);
            $personas = (int) ($validated['cantidad_personas'] ?? 2);
            $personasPrice = $personas * $cfg['precio_por_persona'];
            $costoBaseA = $distanciaBaseA * $cfg['precio_km_operacion'];
            $costoAB = $distanciaAB * $cfg['precio_km_mudanza'];

            $subtotalEstimado = round($camionPrice + $personasPrice + $costoBaseA + $costoAB, 2);
        } else {
            $subtotalEstimado = $distanciaAB * $cfg['precio_km_transporte'];
            $pesoCarga = (float) ($validated['peso_carga'] ?? 0);

            if ($pesoCarga > $cfg['peso_base_maximo'] && $cfg['intervalo_peso_extra'] > 0) {
                $pesoExcedente = $pesoCarga - $cfg['peso_base_maximo'];
                $intervalosAdicionales = ceil($pesoExcedente / $cfg['intervalo_peso_extra']);
                $subtotalEstimado += $intervalosAdicionales * $cfg['precio_peso_extra'];
            }

            $subtotalEstimado = round($subtotalEstimado, 2);
        }

        $itbisPct = $cfg['itbis_pct'];
        $impuestosEstimados = round($subtotalEstimado * ($itbisPct / 100), 2);
        $totalEstimado = round($subtotalEstimado + $impuestosEstimados, 2);

        $validated['subtotal_estimado'] = $subtotalEstimado;
        $validated['itbis_pct'] = $itbisPct;
        $validated['impuestos_estimados'] = $impuestosEstimados;
        $validated['precio_estimado_total'] = $totalEstimado;
        $validated['estado'] = 'pendiente';

        return SolicitudTransporte::create($validated);
    }

    /**
     * Resuelve el precio base del camión consultando primero la tabla transporte_camiones.
     */
    private function resolverPrecioCamion(?string $camionTamano, array $cfg): float
    {
        if (empty($camionTamano)) {
            return 0.0;
        }

        $camion = TransporteCamion::where('activo', true)
            ->where('nombre', $camionTamano)
            ->first();
        if ($camion) {
            return (float) $camion->precio_base;
        }

        $normalizado = mb_strtolower($camionTamano);
        if (str_contains($normalizado, 'peque') || $normalizado === 'pequeno') {
            return $cfg['precio_camion_pequeno'];
        }
        if (str_contains($normalizado, 'median') || $normalizado === 'mediano') {
            return $cfg['precio_camion_mediano'];
        }
        if (str_contains($normalizado, 'grand') || $normalizado === 'grande') {
            return $cfg['precio_camion_grande'];
        }

        return 0.0;
    }

    private function calcCrow(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $lat1Rad = deg2rad($lat1);
        $lat2Rad = deg2rad($lat2);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + sin($dLon / 2) * sin($dLon / 2) * cos($lat1Rad) * cos($lat2Rad);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $r * $c;
    }
}

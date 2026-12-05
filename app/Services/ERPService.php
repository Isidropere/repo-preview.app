<?php

namespace App\Services;

use App\Models\ContCuenta;
use App\Models\ContDiario;
use App\Models\ContDiarioDetalle;
use App\Models\InventarioMovimiento;
use App\Models\Almacen;
use App\Models\PagoCompra;
use App\Models\PagoItem;
use App\Models\CajaSesion;
use App\Models\CajaTransaccion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ERPService
{
    /**
     * Registra automáticamente la contabilidad y el inventario para una venta aprobada.
     */
    public function procesarVentaAprobada(PagoCompra $pagoCompra)
    {
        try {
            DB::transaction(function () use ($pagoCompra) {
                $this->generarAsientoContable($pagoCompra);
                $this->registrarMovimientosInventario($pagoCompra);
                $this->registrarTransaccionCaja($pagoCompra);
            });
        } catch (\Exception $e) {
            Log::error('Error en ERPService al procesar venta: ' . $e->getMessage());
        }
    }

    /**
     * Registra la contabilidad, inventario y caja en reversa para una venta cancelada/devuelta.
     */
    public function procesarVentaCancelada(PagoCompra $pagoCompra)
    {
        try {
            DB::transaction(function () use ($pagoCompra) {
                $this->revertirAsientoContable($pagoCompra);
                $this->registrarMovimientosInventarioCancelacion($pagoCompra);
                $this->registrarReversionCaja($pagoCompra);
            });
        } catch (\Exception $e) {
            Log::error('Error en ERPService al procesar cancelación de venta: ' . $e->getMessage());
        }
    }

    /**
     * Reversa el asiento contable de la venta separando ingresos, envío e impuestos.
     */
    private function revertirAsientoContable(PagoCompra $pagoCompra)
    {
        $this->registrarAsientoVenta($pagoCompra, true);
    }

    /**
     * Registra movimientos de entrada en inventario (devolución al almacén).
     */
    private function registrarMovimientosInventarioCancelacion(PagoCompra $pagoCompra)
    {
        $almacen = Almacen::first();
        if (!$almacen) return;

        foreach ($pagoCompra->pagoItems as $pagoItem) {
            $item = $pagoItem->item;
            if ($item) {
                InventarioMovimiento::create([
                    'id_item'         => $item->id_item,
                    'id_almacen'      => $almacen->id,
                    'tipo'            => 'entrada',
                    'cantidad'        => $pagoItem->cantidad,
                    'costo_unitario'  => $pagoItem->precio_unitario,
                    'motivo'          => "Entrada por devolución/cancelación de venta - Orden #{$pagoCompra->id_pago_compra}",
                    'referencia_tipo' => 'pago_compra',
                    'referencia_id'   => $pagoCompra->id_pago_compra,
                ]);
            }
        }
    }

    /**
     * Reversa la entrada de efectivo en caja.
     */
    private function registrarReversionCaja(PagoCompra $pagoCompra)
    {
        $sesion = CajaSesion::where('estado', 'abierta')->first();
        if (!$sesion) return;

        CajaTransaccion::create([
            'id_sesion'       => $sesion->id,
            'tipo'            => 'egreso',
            'monto'           => $pagoCompra->total,
            'concepto'        => "Devolución/cancelación de venta - Orden #{$pagoCompra->id_pago_compra}",
            'referencia_tipo' => 'pago_compra',
            'referencia_id'   => $pagoCompra->id_pago_compra,
        ]);

        $sesion->decrement('monto_final_esperado', $pagoCompra->total);
    }


    /**
     * Crea o re-sincroniza el asiento contable de una venta existente sin alterar sesiones de caja históricas.
     */
    public function sincronizarAsientoVenta(PagoCompra $pagoCompra, bool $incluirReversion = false): void
    {
        DB::transaction(function () use ($pagoCompra, $incluirReversion) {
            ContDiario::where('referencia_tipo', 'pago_compra')
                ->where('referencia_id', $pagoCompra->id_pago_compra)
                ->delete();

            $fecha = $pagoCompra->fecha ?? now();
            $this->registrarAsientoVenta($pagoCompra, false, $fecha);

            if ($incluirReversion) {
                $this->registrarAsientoVenta($pagoCompra, true, $fecha);
            }
        });
    }

    /**
     * Genera el asiento contable de la venta (Partida Doble), separando:
     * - Ingresos netos por ventas/servicios (4.1 / 4.2)
     * - Ingresos por envíos (4.3)
     * - Pasivos fiscales DGII: ITBIS por pagar (2.1.02) / ISR retenido por pagar (2.1.03)
     */
    private function generarAsientoContable(PagoCompra $pagoCompra)
    {
        $this->registrarAsientoVenta($pagoCompra, false);
    }

    /**
     * Registra un asiento de venta o su reversión con partida doble cuadrada al centavo.
     */
    private function registrarAsientoVenta(PagoCompra $pagoCompra, bool $esReversion, $fechaAsiento = null): void
    {
        $total = round((float) ($pagoCompra->total ?? 0), 2);
        if ($total <= 0) {
            return;
        }

        $ctaBanco = ContCuenta::where('codigo', '1.1.01.02')->first();
        if (!$ctaBanco) {
            return;
        }

        $pagoCompra->load(['pagoItems.item.categoria', 'carrito']);

        $impuestosTotal = min($total, max(0.0, round((float) ($pagoCompra->impuestos ?? 0), 2)));
        $envio = min(max(0.0, round($total - $impuestosTotal, 2)), max(0.0, round((float) ($pagoCompra->costo_envio ?? 0), 2)));
        $ingresoNeto = round($total - $impuestosTotal - $envio, 2);

        $esSoloServicios = $pagoCompra->esSoloServicios();
        $ctaVenta = $esSoloServicios
            ? (ContCuenta::where('codigo', '4.2')->first() ?? ContCuenta::where('codigo', '4.1')->first())
            : ContCuenta::where('codigo', '4.1')->first();

        if (!$ctaVenta) {
            return;
        }

        $ctaEnvio = $envio > 0
            ? ($this->obtenerOCrearCuentaContable('4.3', 'INGRESOS POR ENVÍOS', 'ingreso', '4', 2) ?? $ctaVenta)
            : null;

        $impuestosDesglose = $this->desglosarImpuestosOrden($pagoCompra, $impuestosTotal);
        $lineasPorCuenta = [];

        $acumular = static function (array &$mapa, ContCuenta $cuenta, float $monto): void {
            if ($monto <= 0) {
                return;
            }
            if (!isset($mapa[$cuenta->id])) {
                $mapa[$cuenta->id] = ['cuenta' => $cuenta, 'monto' => 0.0];
            }
            $mapa[$cuenta->id]['monto'] = round($mapa[$cuenta->id]['monto'] + $monto, 2);
        };

        $acumular($lineasPorCuenta, $ctaVenta, $ingresoNeto);
        if ($envio > 0 && $ctaEnvio) {
            $acumular($lineasPorCuenta, $ctaEnvio, $envio);
        }
        if ($impuestosDesglose['itbis'] > 0) {
            $ctaItbis = $this->obtenerOCrearCuentaContable('2.1.02', 'ITBIS POR PAGAR (DGII)', 'pasivo', '2.1', 3) ?? $ctaVenta;
            $acumular($lineasPorCuenta, $ctaItbis, $impuestosDesglose['itbis']);
        }
        if ($impuestosDesglose['isr'] > 0) {
            $ctaIsr = $this->obtenerOCrearCuentaContable('2.1.03', 'ISR RETENIDO POR PAGAR (DGII)', 'pasivo', '2.1', 3) ?? $ctaVenta;
            $acumular($lineasPorCuenta, $ctaIsr, $impuestosDesglose['isr']);
        }

        $concepto = $esReversion
            ? "Reversión por cancelación de venta - Orden #{$pagoCompra->id_pago_compra}"
            : "Venta de productos/servicios - Orden #{$pagoCompra->id_pago_compra}";

        $asiento = ContDiario::create([
            'fecha'           => $fechaAsiento ?? now(),
            'concepto'        => $concepto,
            'total_debe'      => $total,
            'total_haber'     => $total,
            'referencia_tipo' => 'pago_compra',
            'referencia_id'   => $pagoCompra->id_pago_compra,
            'estado'          => 'asentado',
            'id_usuario_crea' => $this->resolverUsuarioCreaId($pagoCompra->carrito?->id_user),
        ]);

        ContDiarioDetalle::create([
            'id_diario' => $asiento->id,
            'id_cuenta' => $ctaBanco->id,
            'debe'      => $esReversion ? 0 : $total,
            'haber'     => $esReversion ? $total : 0,
        ]);

        foreach ($lineasPorCuenta as $linea) {
            ContDiarioDetalle::create([
                'id_diario' => $asiento->id,
                'id_cuenta' => $linea['cuenta']->id,
                'debe'      => $esReversion ? $linea['monto'] : 0,
                'haber'     => $esReversion ? 0 : $linea['monto'],
            ]);
        }
    }

    /**
     * Asigna los impuestos cobrados a ITBIS (sin retención ISR).
     *
     * @return array{itbis: float, isr: float}
     */
    private function desglosarImpuestosOrden(PagoCompra $pagoCompra, float $impuestosTotal): array
    {
        if ($impuestosTotal <= 0) {
            return ['itbis' => 0.0, 'isr' => 0.0];
        }

        return ['itbis' => $impuestosTotal, 'isr' => 0.0];
    }

    /**
     * Obtiene o crea una subcuenta necesaria para la automatización contable.
     */
    private function obtenerOCrearCuentaContable(string $codigo, string $nombre, string $tipo, string $codigoPadre, int $nivel): ?ContCuenta
    {
        return ContCuenta::firstOrCreate(
            ['codigo' => $codigo],
            [
                'nombre'             => $nombre,
                'tipo'               => $tipo,
                'nivel'              => $nivel,
                'id_padre'           => ContCuenta::where('codigo', $codigoPadre)->value('id'),
                'permite_movimiento' => true,
            ]
        );
    }

    /**
     * Resuelve un ID de usuario válido existente en la tabla users para cumplir FK en CLI / IPN.
     */
    private function resolverUsuarioCreaId(?int $fallbackUserId = null): int
    {
        if (auth()->id()) {
            return (int) auth()->id();
        }
        if ($fallbackUserId && User::where('id', $fallbackUserId)->exists()) {
            return $fallbackUserId;
        }

        return (int) (User::where('isAdmin', 1)->value('id') ?? User::value('id') ?? 1);
    }

    /**
     * Registra los movimientos de salida en el Kardex.
     */
    private function registrarMovimientosInventario(PagoCompra $pagoCompra)
    {
        $almacen = Almacen::first(); // Almacén central por defecto
        if (!$almacen) return;

        foreach ($pagoCompra->pagoItems as $pagoItem) {
            $item = $pagoItem->item;
            if ($item) {
                InventarioMovimiento::create([
                    'id_item'         => $item->id_item,
                    'id_almacen'      => $almacen->id,
                    'tipo'            => 'salida',
                    'cantidad'        => $pagoItem->cantidad,
                    'costo_unitario'  => 0,
                    'motivo'          => "Salida por venta - Orden #{$pagoCompra->id_pago_compra}",
                    'referencia_tipo' => 'pago_compra',
                    'referencia_id'   => $pagoCompra->id_pago_compra,
                ]);
            }
        }
    }

    /**
     * Registra el ingreso inicial al almacén cuando se publica un producto o servicio.
     */
    public function registrarEntradaRegistroItem(\App\Models\Item $item, int $cantidad)
    {
        try {
            $almacen = Almacen::first();
            if (!$almacen) return;

            InventarioMovimiento::create([
                'id_item'         => $item->id_item,
                'id_almacen'      => $almacen->id,
                'tipo'            => 'entrada',
                'cantidad'        => $cantidad,
                'costo_unitario'  => $item->valor ?? 0,
                'motivo'          => "Entrada por registro inicial de " . ($item->id_categoria_item == 29 ? 'servicio' : 'producto'),
                'referencia_tipo' => 'item',
                'referencia_id'   => $item->id_item,
            ]);
        } catch (\Exception $e) {
            Log::error('Error en ERPService al registrar entrada: ' . $e->getMessage());
        }
    }

    /**
     * Registra las salidas del almacén por concepto de intercambio (trueque).
     * Se debitan tanto el item solicitado como los items ofrecidos.
     */
    public function registrarSalidaIntercambio(\App\Models\Negociacion $neg)
    {
        try {
            DB::transaction(function () use ($neg) {
                $almacen = Almacen::first();
                if (!$almacen) return;

                // 1. Salida del item solicitado (el del receptor)
                InventarioMovimiento::create([
                    'id_item'         => $neg->receptor_item_id,
                    'id_almacen'      => $almacen->id,
                    'tipo'            => 'salida',
                    'cantidad'        => 1,
                    'motivo'          => "Salida por intercambio (Trueque) #{$neg->id_negociacion}",
                    'referencia_tipo' => 'negociacion',
                    'referencia_id'   => $neg->id_negociacion,
                ]);

                // 2. Salida de los items ofrecidos (los del emisor)
                $itemsADebitar = [];
                if (!empty($neg->items_ofrecidos)) {
                    foreach ($neg->items_ofrecidos as $idItem) {
                        $itemsADebitar[] = $idItem;
                    }
                }
                if (!empty($neg->emisor_paquete_id)) {
                    $itemsPaquete = \App\Models\ItemOferta::where('id_paquete', $neg->emisor_paquete_id)->pluck('id_item')->toArray();
                    foreach ($itemsPaquete as $idItem) {
                        if (!in_array($idItem, $itemsADebitar)) {
                            $itemsADebitar[] = $idItem;
                        }
                    }
                }

                foreach ($itemsADebitar as $idItem) {
                    $cantOfrecida = $neg->getCantidadOfrecida($idItem);
                    
                    InventarioMovimiento::create([
                        'id_item'         => $idItem,
                        'id_almacen'      => $almacen->id,
                        'tipo'            => 'salida',
                        'cantidad'        => $cantOfrecida,
                        'motivo'          => "Salida por intercambio (Trueque) #{$neg->id_negociacion}",
                        'referencia_tipo' => 'negociacion',
                        'referencia_id'   => $neg->id_negociacion,
                    ]);
                    
                    // También debemos debitar el Inventario real de estos items ofrecidos
                    $inv = \App\Models\Inventario::where('id_item', $idItem)->first();
                    if ($inv) {
                        $nuevaCantidad = max(0, $inv->cantidad - $cantOfrecida);
                        $inv->update(['cantidad' => $nuevaCantidad]);
                    }
                }
            });
        } catch (\Exception $e) {
            Log::error('Error en ERPService al registrar salida intercambio: ' . $e->getMessage());
        }
    }

    /**
     * Registra el ingreso en la sesión de caja abierta para Ventas.
     */
    private function registrarTransaccionCaja(PagoCompra $pagoCompra)
    {
        $sesion = CajaSesion::where('estado', 'abierta')->first();
        if (!$sesion) return;

        CajaTransaccion::create([
            'id_sesion'       => $sesion->id,
            'tipo'            => 'ingreso',
            'monto'           => $pagoCompra->total,
            'concepto'        => "Venta de productos/servicios - Orden #{$pagoCompra->id_pago_compra}",
            'referencia_tipo' => 'pago_compra',
            'referencia_id'   => $pagoCompra->id_pago_compra,
        ]);

        // Actualizar el monto esperado en la sesión
        $sesion->increment('monto_final_esperado', $pagoCompra->total);
    }

    /**
     * Procesa la contabilidad de un registro de talento aprobado.
     */
    public function procesarRegistroTalentoAprobado(\App\Models\PagoRegistroTalento $pagoTalento)
    {
        try {
            DB::transaction(function () use ($pagoTalento) {
                $total = round((float) $pagoTalento->monto_pagado, 2);
                if ($total <= 0) {
                    return;
                }

                $impuestos = round(min($total, max(0.0, (float) ($pagoTalento->impuestos ?? 0))), 2);
                $subtotal = (float) ($pagoTalento->subtotal ?? 0) > 0
                    ? round((float) $pagoTalento->subtotal, 2)
                    : round($total - $impuestos, 2);

                // Garantizar cuadre exacto Debe = Haber
                if (round($subtotal + $impuestos, 2) !== $total) {
                    $subtotal = round($total - $impuestos, 2);
                }

                // Asiento Contable
                $asiento = ContDiario::create([
                    'fecha'           => now(),
                    'concepto'        => "Cobro por registro de Talento - Transacción #{$pagoTalento->transaction_id}",
                    'total_debe'      => $total,
                    'total_haber'     => $total,
                    'referencia_tipo' => 'pago_registro_talento',
                    'referencia_id'   => $pagoTalento->id,
                    'estado'          => 'asentado',
                    'id_usuario_crea' => $this->resolverUsuarioCreaId($pagoTalento->id_user),
                ]);

                $ctaBanco   = ContCuenta::where('codigo', '1.1.01.02')->first(); // Banco
                $ctaIngreso = $this->obtenerOCrearCuentaContable('4.2', 'INGRESOS POR SERVICIOS', 'ingreso', '4', 2);

                if ($ctaBanco && $ctaIngreso) {
                    ContDiarioDetalle::create([
                        'id_diario' => $asiento->id, 'id_cuenta' => $ctaBanco->id,
                        'debe' => $total, 'haber' => 0,
                    ]);
                    if ($subtotal > 0) {
                        ContDiarioDetalle::create([
                            'id_diario' => $asiento->id, 'id_cuenta' => $ctaIngreso->id,
                            'debe' => 0, 'haber' => $subtotal,
                        ]);
                    }
                    if ($impuestos > 0) {
                        $ctaItbis = $this->obtenerOCrearCuentaContable('2.1.02', 'ITBIS POR PAGAR (DGII)', 'pasivo', '2.1', 3) ?? $ctaIngreso;
                        ContDiarioDetalle::create([
                            'id_diario' => $asiento->id, 'id_cuenta' => $ctaItbis->id,
                            'debe' => 0, 'haber' => $impuestos,
                        ]);
                    }
                }

                // Caja
                $sesion = CajaSesion::where('estado', 'abierta')->first();
                if ($sesion) {
                    CajaTransaccion::create([
                        'id_sesion'       => $sesion->id,
                        'tipo'            => 'ingreso',
                        'monto'           => $pagoTalento->monto_pagado,
                        'concepto'        => "Registro de Talento - Tx #{$pagoTalento->transaction_id}",
                        'referencia_tipo' => 'pago_registro_talento',
                        'referencia_id'   => $pagoTalento->id,
                    ]);
                    $sesion->increment('monto_final_esperado', $pagoTalento->monto_pagado);
                }
            });
        } catch (\Exception $e) {
            Log::error('Error ERPService procesarRegistroTalentoAprobado: ' . $e->getMessage());
        }
    }

    /**
     * Procesa la contabilidad de un pago de envío aprobado.
     */
    public function procesarPagoEnvioAprobado(\App\Models\PagoEnvioIntercambio $pagoEnvio)
    {
        try {
            // El pago mediante Pull (descuento) no mueve dinero
            if ($pagoEnvio->tipo_pago !== 'tarjeta' || $pagoEnvio->monto <= 0) return;

            DB::transaction(function () use ($pagoEnvio) {
                $total = round((float) $pagoEnvio->monto, 2);
                $impuestos = min($total, max(0.0, round((float) ($pagoEnvio->impuestos ?? 0), 2)));
                $ingresoEnvio = round($total - $impuestos, 2);

                // Asiento Contable (separando ingreso neto por envío e ITBIS por pagar DGII)
                $asiento = ContDiario::create([
                    'fecha'           => now(),
                    'concepto'        => "Cobro por envío de intercambio #{$pagoEnvio->id_negociacion}",
                    'total_debe'      => $total,
                    'total_haber'     => $total,
                    'referencia_tipo' => 'pago_envio_intercambio',
                    'referencia_id'   => $pagoEnvio->id,
                    'estado'          => 'asentado',
                    'id_usuario_crea' => $this->resolverUsuarioCreaId($pagoEnvio->id_user),
                ]);

                $ctaBanco   = ContCuenta::where('codigo', '1.1.01.02')->first();
                $ctaIngreso = $this->obtenerOCrearCuentaContable('4.3', 'INGRESOS POR ENVÍOS', 'ingreso', '4', 2);

                if ($ctaBanco && $ctaIngreso) {
                    ContDiarioDetalle::create([
                        'id_diario' => $asiento->id, 'id_cuenta' => $ctaBanco->id,
                        'debe' => $total, 'haber' => 0,
                    ]);
                    if ($ingresoEnvio > 0) {
                        ContDiarioDetalle::create([
                            'id_diario' => $asiento->id, 'id_cuenta' => $ctaIngreso->id,
                            'debe' => 0, 'haber' => $ingresoEnvio,
                        ]);
                    }
                    if ($impuestos > 0) {
                        $ctaItbis = $this->obtenerOCrearCuentaContable('2.1.02', 'ITBIS POR PAGAR (DGII)', 'pasivo', '2.1', 3) ?? $ctaIngreso;
                        ContDiarioDetalle::create([
                            'id_diario' => $asiento->id, 'id_cuenta' => $ctaItbis->id,
                            'debe' => 0, 'haber' => $impuestos,
                        ]);
                    }
                }

                // Caja
                $sesion = CajaSesion::where('estado', 'abierta')->first();
                if ($sesion) {
                    CajaTransaccion::create([
                        'id_sesion'       => $sesion->id,
                        'tipo'            => 'ingreso',
                        'monto'           => $total,
                        'concepto'        => "Envío de Intercambio #{$pagoEnvio->id_negociacion}",
                        'referencia_tipo' => 'pago_envio_intercambio',
                        'referencia_id'   => $pagoEnvio->id,
                    ]);
                    $sesion->increment('monto_final_esperado', $total);
                }
            });
        } catch (\Exception $e) {
            Log::error('Error ERPService procesarPagoEnvioAprobado: ' . $e->getMessage());
        }
    }
}


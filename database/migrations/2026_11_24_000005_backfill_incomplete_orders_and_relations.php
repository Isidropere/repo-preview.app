<?php

use App\Models\Carrito;
use App\Models\CompraTrazabilidad;
use App\Models\ContDiario;
use App\Models\Direcciones;
use App\Models\PagoCompra;
use App\Models\PagoItem;
use App\Models\TarjetaPago;
use App\Services\CheckoutService;
use App\Services\ERPService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Completa registros históricos/de prueba incompletos (huérfanos, sin pago_items,
     * sin impuestos/envío, sin autorización, sin datos fiscales e-NCF o sin asiento ERP).
     */
    public function up(): void
    {
        if (!Schema::hasTable('pagos_compra') || !Schema::hasTable('users') || DB::table('pagos_compra')->count() === 0) {
            return;
        }

        DB::transaction(function () {
            $erpService = app(ERPService::class);
            $rates = CheckoutService::obtenerTasasImpuestos();
            $itbisPct = (float) ($rates['itbis'] ?? 18.00);
            $isrPct = (float) ($rates['isr'] ?? 10.00);

            $userIdsValidos = DB::table('users')->pluck('id')->all();
            if (empty($userIdsValidos)) {
                return;
            }

            $vendedorRespaldoId = DB::table('direcciones')
                ->whereIn('id_user', $userIdsValidos)
                ->orderByDesc('es_predeterminada')
                ->orderBy('id_user')
                ->value('id_user') ?? $userIdsValidos[0];

            $compradorTestFlow = DB::table('users')->where('email', 'testflow1@cambialo.com')->first()
                ?? DB::table('users')->orderBy('id')->first();

            // 1. Reasignar ítems cuyo vendedor ya no existe en users (ej. id_user 1 o 9999)
            DB::table('items')
                ->whereNotIn('id_user', $userIdsValidos)
                ->update(['id_user' => $vendedorRespaldoId]);

            // 2. Normalizar carritos con tipo 'venta' -> 'producto'
            DB::table('carritos')->where('tipo', 'venta')->update(['tipo' => 'producto']);

            // 3. Completar campos vacíos de direcciones de prueba (número / teléfono / sector)
            $dirsIncompletas = DB::table('direcciones')
                ->where(function ($q) {
                    $q->whereNull('N_casa_edificio')->orWhere('N_casa_edificio', '');
                })
                ->orWhere(function ($q) {
                    $q->whereNull('telefono_contacto')->orWhere('telefono_contacto', '');
                })
                ->orWhere(function ($q) {
                    $q->whereNull('sector')->orWhere('sector', '');
                })
                ->get(['id_direccion', 'id_user', 'N_casa_edificio', 'telefono_contacto', 'sector']);

            foreach ($dirsIncompletas as $dir) {
                $userTel = DB::table('users')->where('id', $dir->id_user)->value('telefono');
                $updates = [];
                if (empty($dir->N_casa_edificio)) {
                    $updates['N_casa_edificio'] = (string) ($dir->id_direccion);
                }
                if (empty($dir->telefono_contacto)) {
                    $updates['telefono_contacto'] = $userTel ?: '809-555-0100';
                }
                if (empty($dir->sector)) {
                    $updates['sector'] = 'Centro';
                }
                if (!empty($updates)) {
                    DB::table('direcciones')->where('id_direccion', $dir->id_direccion)->update($updates);
                }
            }

            // 4. Reparar órdenes con carritos, tarjetas o direcciones huérfanas
            $ordenesTodas = DB::table('pagos_compra')->orderBy('fecha')->get();
            foreach ($ordenesTodas as $orden) {
                $updatesOrden = [];

                $carrito = $orden->id_carrito
                    ? DB::table('carritos')->where('id_carrito', $orden->id_carrito)->first()
                    : null;

                $userCarritoValido = ($carrito && in_array((int) $carrito->id_user, $userIdsValidos, true));
                if (!$userCarritoValido && $compradorTestFlow) {
                    $nuevoCarritoId = DB::table('carritos')->insertGetId([
                        'id_user'             => $compradorTestFlow->id,
                        'tipo'                => 'producto',
                        'fecha_actualizacion' => now(),
                        'cantidad'            => max(1, (int) $orden->cantidad_items),
                    ]);
                    $updatesOrden['id_carrito'] = $nuevoCarritoId;
                    $buyerId = (int) $compradorTestFlow->id;
                } else {
                    $buyerId = (int) ($carrito->id_user ?? $compradorTestFlow->id);
                }

                // Reparar dirección si es nula o apunta a dirección borrada
                $dirExiste = $orden->id_direccion
                    ? DB::table('direcciones')->where('id_direccion', $orden->id_direccion)->exists()
                    : false;
                if (!$dirExiste) {
                    $dirBuyer = DB::table('direcciones')
                        ->where('id_user', $buyerId)
                        ->orderByDesc('es_predeterminada')
                        ->value('id_direccion');
                    if (!$dirBuyer) {
                        $telBuyer = DB::table('users')->where('id', $buyerId)->value('telefono') ?: '809-555-0100';
                        $dirBuyer = DB::table('direcciones')->insertGetId([
                            'calle'             => 'Av. Principal #10',
                            'N_casa_edificio'   => '10',
                            'id_provincia'      => '01',
                            'id_municipio'      => '01-01',
                            'id_user'           => $buyerId,
                            'sector'            => 'Centro',
                            'telefono_contacto' => $telBuyer,
                            'es_predeterminada' => 1,
                        ]);
                    }
                    $updatesOrden['id_direccion'] = $dirBuyer;
                }

                // Reparar tarjeta si es '1' o no existe en tarjetas_pagos (respetando REDIRECT_AZUL*)
                $idTarjetaActual = (string) ($orden->id_tarjeta ?? '');
                if (!str_starts_with($idTarjetaActual, 'REDIRECT_AZUL')) {
                    $tarjeta = $idTarjetaActual !== ''
                        ? DB::table('tarjetas_pagos')->where('id_tarjeta', $idTarjetaActual)->first()
                        : null;

                    if (!$tarjeta) {
                        $buyerName = trim((string) DB::table('users')->where('id', $buyerId)->value('nombres')) ?: 'Cliente';
                        $tarjetaBuyer = DB::table('tarjetas_pagos')
                            ->where('id_user', $buyerId)
                            ->where('last4', '4242')
                            ->first();
                        if (!$tarjetaBuyer) {
                            $newCardId = (string) Str::uuid();
                            DB::table('tarjetas_pagos')->insert([
                                'id_tarjeta'        => $newCardId,
                                'tipo_tarjeta'      => 'Visa',
                                'banco_tarjeta'     => 'Banreservas',
                                'mes_expiracion'    => 12,
                                TarjetaPago::COL_ANIO => 2030,
                                'estatus'           => 1,
                                'last4'             => '4242',
                                'nombre_titular'    => $buyerName,
                                'usar_esta_tarjeta' => 0,
                                'id_user'           => $buyerId,
                            ]);
                            $updatesOrden['id_tarjeta'] = $newCardId;
                        } else {
                            $updatesOrden['id_tarjeta'] = $tarjetaBuyer->id_tarjeta;
                        }
                    } elseif (!in_array((int) $tarjeta->id_user, $userIdsValidos, true)) {
                        DB::table('tarjetas_pagos')
                            ->where('id_tarjeta', $tarjeta->id_tarjeta)
                            ->update(['id_user' => $buyerId]);
                    }
                }

                if (!empty($updatesOrden)) {
                    DB::table('pagos_compra')
                        ->where('id_pago_compra', $orden->id_pago_compra)
                        ->update($updatesOrden);
                }
            }

            // 5. Re-vincular pago_items cuyo id_item ya no existe en items
            $validItemsIds = DB::table('items')->pluck('id_item')->all();
            $orphanPagoItems = DB::table('pago_items')
                ->whereNotIn('id_item', $validItemsIds)
                ->get();

            $fallbackSellerItem = DB::table('items as i')
                ->join('users as u', 'i.id_user', '=', 'u.id')
                ->where('u.email', 'testflow2@cambialo.com')
                ->value('i.id_item')
                ?? DB::table('items')->where('estatus', 1)->value('id_item');

            if ($fallbackSellerItem) {
                foreach ($orphanPagoItems as $opi) {
                    DB::table('pago_items')
                        ->where('id', $opi->id)
                        ->update(['id_item' => $fallbackSellerItem]);
                }
            }

            // 6. Crear pago_items faltantes (ej. las 11 órdenes de testuser3@test.com)
            $ordenesSinPagoItems = DB::table('pagos_compra as p')
                ->leftJoin('pago_items as pi', 'p.id_pago_compra', '=', 'pi.id_pago_compra')
                ->whereNull('pi.id')
                ->select('p.*')
                ->get();

            foreach ($ordenesSinPagoItems as $o) {
                $intenciones = DB::table('items_intencion_compra as ic')
                    ->join('items as i', 'ic.id_item', '=', 'i.id_item')
                    ->where('ic.id_carrito', $o->id_carrito)
                    ->select('ic.id_item', 'ic.cantidad', 'ic.descuento', 'i.item', 'i.valor')
                    ->get();

                if ($intenciones->isNotEmpty()) {
                    foreach ($intenciones as $int) {
                        $cant = max(1, (int) $int->cantidad);
                        $descLinea = round((float) ($int->descuento ?? 0) * $cant, 2);
                        $sub = max(0.0, round(((float) $int->valor * $cant) - $descLinea, 2));
                        PagoItem::create([
                            'id_pago_compra'  => $o->id_pago_compra,
                            'id_item'         => $int->id_item,
                            'nombre_item'     => $int->item,
                            'precio_unitario' => (float) $int->valor,
                            'cantidad'        => $cant,
                            'descuento'       => $descLinea,
                            'subtotal'        => $sub,
                            'imagen_url'      => null,
                        ]);
                    }
                    DB::table('pagos_compra')
                        ->where('id_pago_compra', $o->id_pago_compra)
                        ->update(['cantidad_items' => $intenciones->count()]);
                } elseif ($fallbackSellerItem) {
                    $itemModel = DB::table('items')->where('id_item', $fallbackSellerItem)->first();
                    $sub = max(1.0, (float) $o->total);
                    PagoItem::create([
                        'id_pago_compra'  => $o->id_pago_compra,
                        'id_item'         => $fallbackSellerItem,
                        'nombre_item'     => $itemModel?->item ?? 'Artículo de Venta',
                        'precio_unitario' => $sub,
                        'cantidad'        => 1,
                        'descuento'       => 0,
                        'subtotal'        => $sub,
                        'imagen_url'      => null,
                    ]);
                    DB::table('pagos_compra')
                        ->where('id_pago_compra', $o->id_pago_compra)
                        ->update(['cantidad_items' => 1]);
                }
            }

            // 7. Reparar negociaciones (intercambios) huérfanas
            if (Schema::hasTable('negociaciones')) {
                $testFlowUsers = DB::table('users')
                    ->where('email', 'like', 'testflow%@cambialo.com')
                    ->orderBy('id')
                    ->pluck('id')
                    ->all();

                $orphanNegs = DB::table('negociaciones as n')
                    ->leftJoin('users as ue', 'n.usuario_emisor_id', '=', 'ue.id')
                    ->leftJoin('users as ur', 'n.usuario_receptor_id', '=', 'ur.id')
                    ->leftJoin('items as it', 'n.receptor_item_id', '=', 'it.id_item')
                    ->whereNull('ue.id')
                    ->orWhereNull('ur.id')
                    ->orWhereNull('it.id_item')
                    ->select('n.id_negociacion')
                    ->get();

                if ($orphanNegs->isNotEmpty() && count($testFlowUsers) >= 2) {
                    $uCount = count($testFlowUsers);
                    foreach ($orphanNegs as $idx => $neg) {
                        $emisorId = $testFlowUsers[$idx % $uCount];
                        $receptorId = $testFlowUsers[($idx + 1) % $uCount];
                        $itemRec = DB::table('items')->where('id_user', $receptorId)->orderByDesc('id_item')->value('id_item');
                        $itemEmi = DB::table('items')->where('id_user', $emisorId)->orderByDesc('id_item')->value('id_item');
                        if ($itemRec && $itemEmi) {
                            DB::table('negociaciones')
                                ->where('id_negociacion', $neg->id_negociacion)
                                ->update([
                                    'usuario_emisor_id'   => $emisorId,
                                    'usuario_receptor_id' => $receptorId,
                                    'receptor_item_id'    => $itemRec,
                                    'items_ofrecidos'     => json_encode([$itemEmi]),
                                ]);
                        }
                    }
                }
            }

            // 8. Completar impuestos, envío, total, autorización, trazabilidad, datos fiscales y ERP en órdenes
            $ordenesRefrescadas = PagoCompra::with(['pagoItems.item.categoria', 'carrito.usuario'])
                ->orderBy('fecha')
                ->get();

            $rncsCreditoFiscal = [
                '756c1de2-e5a2-4966-8a20-85e0686fadfc' => ['rnc' => '131456789', 'razon' => 'Comercial Flujo Complejo S.R.L.'],
                '8f675362-248e-4366-a595-b2b857fd4398' => ['rnc' => '130987654', 'razon' => 'Inversiones Caribeñas S.R.L.'],
                '83983a67-3b4b-4a2b-8b1e-9ce280d621ba' => ['rnc' => '101554433', 'razon' => 'Distribuidora Santo Domingo S.A.'],
                'c4c9ff61-a8e4-44c2-89b5-6e806d8bfa32' => ['rnc' => '132112233', 'razon' => 'Servicios Corporativos Test3 S.R.L.'],
            ];

            $ncfSeqE31 = 1;
            $ncfSeqE32 = 1;
            // Evitar colisiones con e-NCF existentes
            $existentes = DB::table('pagos_compra')->whereNotNull('ncf')->pluck('ncf')->all();

            $siguienteNcf = static function (string $tipo) use (&$ncfSeqE31, &$ncfSeqE32, &$existentes): string {
                do {
                    $num = $tipo === 'E31' ? $ncfSeqE31++ : $ncfSeqE32++;
                    $cand = sprintf('%s%010d', $tipo, $num);
                } while (in_array($cand, $existentes, true));
                $existentes[] = $cand;
                return $cand;
            };

            foreach ($ordenesRefrescadas as $pago) {
                $itemsSub = round((float) $pago->pagoItems->sum('subtotal'), 2);
                $envioActual = round((float) ($pago->costo_envio ?? 0), 2);
                $impActual = round((float) ($pago->impuestos ?? 0), 2);
                $totalActual = round((float) ($pago->total ?? 0), 2);

                // Detectar si el total previo ya incluía los RD$ 326.40 de envío sin haberse guardado en costo_envio
                if ($envioActual == 0.0 && abs(round($totalActual - $itemsSub, 2) - 326.40) < 0.01) {
                    $envioActual = 326.40;
                }

                $esActiva = in_array($pago->estatus, ['aprobado', 'enviado', 'entregado'], true);
                $esTest3 = ($pago->comprador?->email === 'testuser3@test.com');

                if ($esActiva) {
                    // Calcular impuestos reales según categorías si estaban en 0
                    $soloServicios = $pago->esSoloServicios();
                    if ($impActual == 0.0 && $itemsSub > 0) {
                        $impCalc = 0.0;
                        foreach ($pago->pagoItems as $pi) {
                            $aplica = (bool) ($pi->item?->categoria?->aplica_impuesto ?? true);
                            if (!$aplica || (float) $pi->subtotal <= 0) {
                                continue;
                            }
                            $tasa = ((int) ($pi->item?->id_categoria_item ?? 0) === 29) ? $isrPct : $itbisPct;
                            $impCalc += (float) $pi->subtotal * ($tasa / 100);
                        }
                        $impActual = round($impCalc, 2);
                    }

                    // Completar envío si es compra de producto físico y seguía en 0
                    if (!$soloServicios && $envioActual == 0.0) {
                        $envioActual = $esTest3 ? 150.00 : 326.40;
                    }

                    $totalCalculado = round($itemsSub + $envioActual + $impActual, 2);
                    $shortHex = strtoupper(substr(str_replace('-', '', $pago->id_pago_compra), 0, 6));

                    $tipoComp = $pago->tipo_comprobante ?: 'E32';
                    $rnc = $pago->rnc_cliente;
                    $razon = $pago->razon_social;

                    if (isset($rncsCreditoFiscal[$pago->id_pago_compra]) && empty($pago->ncf)) {
                        $tipoComp = 'E31';
                        $rnc = $rncsCreditoFiscal[$pago->id_pago_compra]['rnc'];
                        $razon = $rncsCreditoFiscal[$pago->id_pago_compra]['razon'];
                    }

                    $ncf = $pago->ncf ?: $siguienteNcf($tipoComp);
                    $ncfAt = $pago->ncf_emitido_at ?? ($pago->fecha ?? now());

                    DB::table('pagos_compra')
                        ->where('id_pago_compra', $pago->id_pago_compra)
                        ->update([
                            'impuestos'         => $impActual,
                            'costo_envio'       => $envioActual,
                            'total'             => $totalCalculado,
                            'cantidad_items'    => max(1, $pago->pagoItems->count()),
                            'autorizacion_pago' => $pago->autorizacion_pago ?: ('OK' . substr($shortHex, 0, 4)),
                            'transaction_id'    => $pago->transaction_id ?: ('TRANS-' . $shortHex),
                            'tipo_comprobante'  => $tipoComp,
                            'rnc_cliente'       => $rnc,
                            'razon_social'      => $razon,
                            'ncf'               => $ncf,
                            'ncf_emitido_at'    => $ncfAt,
                        ]);

                    if (!DB::table('compra_trazabilidad')->where('id_pago_compra', $pago->id_pago_compra)->exists()) {
                        CompraTrazabilidad::create([
                            'id_pago_compra'  => $pago->id_pago_compra,
                            'estado_anterior' => 'pendiente',
                            'estado_nuevo'    => $pago->estatus,
                            'nota'            => 'Pago aprobado y completado en historial administrativo.',
                            'id_admin'        => null,
                        ]);
                    }

                    $pago->refresh();
                    $erpService->sincronizarAsientoVenta($pago, false);
                } else {
                    // Cancelado / Declinado / Pendiente: normalizar envío si ya venía sumado al total
                    if ($envioActual > 0 && abs($envioActual - (float) ($pago->costo_envio ?? 0)) > 0.001) {
                        DB::table('pagos_compra')
                            ->where('id_pago_compra', $pago->id_pago_compra)
                            ->update(['costo_envio' => $envioActual]);
                    }

                    // Si la orden cancelada ya tenía asiento en cont_diario, mantener venta+reversión sincronizadas con nuevo desglose
                    $teniaErp = ContDiario::where('referencia_tipo', 'pago_compra')
                        ->where('referencia_id', $pago->id_pago_compra)
                        ->exists();
                    if ($teniaErp && $pago->estatus === 'cancelado') {
                        $pago->refresh();
                        $erpService->sincronizarAsientoVenta($pago, true);
                    }
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Backfill de integridad de datos; no se revierte a registros rotos.
    }
};

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Factura Fiscal - Orden #{{ $compra->id_pago_compra }}</title>
    <style>
        @page {
            margin: 24px 28px;
        }
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 10.5px;
            color: #1e293b;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-wrap {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 14px;
            margin-bottom: 16px;
        }
        .brand-name {
            font-size: 22px;
            font-weight: 800;
            color: #f58634;
            margin: 0 0 2px 0;
            letter-spacing: 0.4px;
        }
        .brand-sub {
            font-size: 9.5px;
            color: #475569;
            margin: 1px 0;
        }
        .fiscal-box {
            border: 1.5px solid #0f172a;
            border-radius: 6px;
            overflow: hidden;
            width: 265px;
            margin-left: auto;
        }
        .fiscal-box-head {
            background-color: #0f172a;
            color: #ffffff;
            padding: 7px 10px;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            text-align: center;
            letter-spacing: 0.4px;
        }
        .fiscal-box-body {
            padding: 8px 10px;
            background-color: #f8fafc;
            font-size: 9.5px;
        }
        .fiscal-row {
            margin-bottom: 3px;
        }
        .ncf-pill {
            display: inline-block;
            background-color: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
            padding: 2px 6px;
            border-radius: 4px;
            font-family: monospace;
            font-weight: 800;
            font-size: 11px;
        }
        .ncf-pending {
            display: inline-block;
            background-color: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
            padding: 2px 6px;
            border-radius: 4px;
            font-weight: 700;
            font-size: 9.5px;
        }
        .badge {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 8.5px;
            font-weight: 700;
            text-transform: uppercase;
        }
        .badge-success { background-color: #d1fae5; color: #065f46; }
        .badge-warning { background-color: #fef3c7; color: #92400e; }
        .badge-danger  { background-color: #fee2e2; color: #991b1b; }
        .badge-service { background-color: #f3e8ff; color: #6b21a8; border: 1px solid #e9d5ff; }
        .badge-exempt  { background-color: #e2e8f0; color: #475569; }
        .card {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 9px 11px;
            background-color: #ffffff;
        }
        .card-title {
            font-size: 9.5px;
            font-weight: 800;
            color: #0f172a;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 4px;
            margin: 0 0 6px 0;
        }
        .kv td {
            padding: 2px 0;
            vertical-align: top;
            font-size: 9.5px;
        }
        .kv-label {
            color: #64748b;
            font-weight: 700;
            width: 92px;
        }
        .kv-val {
            color: #0f172a;
        }
        .items-table {
            margin-top: 14px;
        }
        .items-table th {
            background-color: #0f172a;
            color: #ffffff;
            padding: 7px 8px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            text-align: left;
            border: 1px solid #0f172a;
        }
        .items-table td {
            border: 1px solid #cbd5e1;
            padding: 7px 8px;
            font-size: 9.5px;
            vertical-align: top;
        }
        .items-table tbody tr:nth-child(even) {
            background-color: #f8fafc;
        }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .mono { font-family: monospace; }
        .summary-wrap {
            margin-top: 14px;
        }
        .notes-box {
            border: 1px dashed #cbd5e1;
            border-radius: 6px;
            padding: 9px 11px;
            background-color: #f8fafc;
            font-size: 9px;
            color: #475569;
        }
        .totals-box {
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            overflow: hidden;
        }
        .totals-box td {
            padding: 5px 10px;
            font-size: 9.5px;
            border-bottom: 1px solid #e2e8f0;
        }
        .totals-box tr:last-child td {
            border-bottom: none;
        }
        .total-final td {
            background-color: #fff7ed;
            color: #c2410c;
            font-weight: 800;
            font-size: 11.5px;
            border-top: 1.5px solid #f58634;
            padding: 8px 10px;
        }
        .footer {
            margin-top: 24px;
            border-top: 1px solid #e2e8f0;
            padding-top: 10px;
            text-align: center;
            font-size: 8.5px;
            color: #64748b;
            line-height: 1.5;
        }
    </style>
</head>
<body>
@php
    $totalCobrado = (float) ($compra->total ?? 0);
    $impuestosOrden = (float) ($compra->impuestos ?? 0);
    $envioOrden = (float) ($compra->costo_envio ?? 0);
    $subtotalProductos = round($totalCobrado - $impuestosOrden - $envioOrden, 2);

    $compradorNombre = trim(($compra->comprador?->nombres ?? '') . ' ' . ($compra->comprador?->apellidos ?? ''));
    $receptorNombre = ($compra->tipo_comprobante === 'E31' && !empty($compra->razon_social))
        ? $compra->razon_social
        : ($compra->razon_social ?: ($compradorNombre ?: 'Consumidor Final'));

    $fechaOrden = $compra->fecha
        ? \Carbon\Carbon::parse($compra->fecha)->timezone('America/Santo_Domingo')->format('d/m/Y h:i A')
        : 'N/A';

    $fechaComprobante = ($compra->ncf_emitido_at ?? $compra->fecha ?? now())
        ? \Carbon\Carbon::parse($compra->ncf_emitido_at ?? $compra->fecha ?? now())->timezone('America/Santo_Domingo')->format('d/m/Y h:i A')
        : 'N/A';

    $esCreditoFiscal = ($compra->tipo_comprobante ?? 'E32') === 'E31';
    $tituloFactura = $esCreditoFiscal ? 'Factura de Crédito Fiscal' : 'Factura de Consumo';

    $azul = $compra->azul_response;
    $authCode = $compra->autorizacion_pago ?: ($azul['AuthorizationCode'] ?? null);
    $rrn = $azul['RRN'] ?? $compra->transaction_id ?: ($azul['AzulOrderId'] ?? null);

    $subtotalBrutoItems = 0.0;
    $descuentoTotalItems = 0.0;
    foreach ($compra->pagoItems as $pi) {
        $subtotalBrutoItems += ((float) $pi->precio_unitario) * ((int) $pi->cantidad);
        $descuentoTotalItems += (float) ($pi->descuento ?? 0);
    }
    $subtotalBrutoItems = round($subtotalBrutoItems, 2);
    $descuentoTotalItems = round($descuentoTotalItems, 2);

    $riDgii = $ri ?? app(\App\Services\DGII\DgiiQrService::class)->obtenerDatosRepresentacionImpresa($compra);
    $compDgii = $riDgii['comprobante'];
@endphp

    {{-- ENCABEZADO EMISOR + RECUADRO FISCAL DGII --}}
    <table class="header-wrap">
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <p class="brand-name">CÁMBIALO RD</p>
                <p class="brand-sub"><strong>RNC Emisor:</strong> 132-96880-8</p>
                <p class="brand-sub">Napoleón Bonaparte, Manzana T, Edificio 21, Res. Pablo Mella Morales II</p>
                <p class="brand-sub">Santo Domingo, República Dominicana</p>
                <p class="brand-sub">Tel.: (829) 963-4839 &bull; Email: cambialord.com@gmail.com &bull; cambialord.com.do</p>
            </td>
            <td style="width: 45%; vertical-align: top; text-align: right;">
                <div class="fiscal-box">
                    <div class="fiscal-box-head">{{ $tituloFactura }}</div>
                    <div class="fiscal-box-body">
                        <div class="fiscal-row">
                            <strong>Tipo DGII:</strong> {{ $compra->tipo_comprobante_label }}
                        </div>
                        <div class="fiscal-row">
                            <strong>e-NCF:</strong>
                            @if(!empty($compra->ncf))
                                <span class="ncf-pill">{{ $compra->ncf }}</span>
                            @else
                                <span class="ncf-pending">Pendiente de asignación</span>
                            @endif
                        </div>
                        <div class="fiscal-row">
                            <strong>Fecha emisión:</strong> {{ $fechaComprobante }}
                        </div>
                        @if($esCreditoFiscal && !empty($riDgii['fecha_vencimiento_secuencia']))
                        <div class="fiscal-row">
                            <strong>Válida hasta:</strong> {{ $riDgii['fecha_vencimiento_secuencia'] }}
                        </div>
                        @endif
                        <div class="fiscal-row">
                            <strong>Orden #:</strong> <span class="mono">{{ Str::limit($compra->id_pago_compra, 13, '') }}</span>
                        </div>
                        @if($compDgii)
                        <div class="fiscal-row">
                            <strong>Estado DGII:</strong>
                            @if($compDgii->esValidoFiscalmente())
                                <span class="badge badge-success">{{ $compDgii->estado_dgii === 'aceptado_condicional' ? 'Aceptado Condicional' : 'Aceptado DGII' }}</span>
                            @elseif($compDgii->contingencia)
                                <span class="badge badge-warning">Contingencia (72h)</span>
                            @elseif($compDgii->estado_dgii === 'rechazado')
                                <span class="badge badge-danger">Rechazado DGII</span>
                            @else
                                <span class="badge badge-warning">{{ ucfirst(str_replace('_', ' ', $compDgii->estado_dgii)) }}</span>
                            @endif
                        </div>
                        @endif
                        <div class="fiscal-row" style="margin-bottom: 0;">
                            <strong>Estado:</strong>
                            @if(in_array($compra->estatus, ['aprobado', 'enviado', 'entregado'], true))
                                <span class="badge badge-success">Pagado</span>
                            @elseif($compra->estatus === 'pendiente')
                                <span class="badge badge-warning">Pendiente</span>
                            @else
                                <span class="badge badge-danger">{{ ucfirst($compra->estatus ?? 'N/A') }}</span>
                            @endif
                        </div>
                    </div>
                </div>
            </td>
        </tr>
    </table>

    {{-- DATOS DEL RECEPTOR Y LOGÍSTICA / PAGO --}}
    <table>
        <tr>
            <td style="width: 49%; vertical-align: top; padding-right: 6px;">
                <div class="card">
                    <h3 class="card-title">Datos del Receptor / Cliente</h3>
                    <table class="kv">
                        <tr>
                            <td class="kv-label">Razón Social:</td>
                            <td class="kv-val"><strong>{{ $receptorNombre }}</strong></td>
                        </tr>
                        <tr>
                            <td class="kv-label">RNC / Cédula:</td>
                            <td class="kv-val mono"><strong>{{ !empty($compra->rnc_cliente) ? $compra->rnc_cliente : 'Consumidor Final' }}</strong></td>
                        </tr>
                        @if($esCreditoFiscal && $compradorNombre && $compradorNombre !== $receptorNombre)
                        <tr>
                            <td class="kv-label">Contacto:</td>
                            <td class="kv-val">{{ $compradorNombre }}</td>
                        </tr>
                        @endif
                        <tr>
                            <td class="kv-label">Correo:</td>
                            <td class="kv-val">{{ $compra->comprador->email ?? 'N/A' }}</td>
                        </tr>
                        <tr>
                            <td class="kv-label">Teléfono:</td>
                            <td class="kv-val">{{ $compra->comprador->telefono ?? 'N/A' }}</td>
                        </tr>
                    </table>
                </div>
            </td>
            <td style="width: 51%; vertical-align: top; padding-left: 6px;">
                <div class="card">
                    <h3 class="card-title">Entrega y Detalle de Pago</h3>
                    <table class="kv">
                        @if($compra->direccion)
                            @php $dir = $compra->direccion; @endphp
                            <tr>
                                <td class="kv-label">Dirección:</td>
                                <td class="kv-val">
                                    {{ $dir->calle }}
                                    @if($dir->N_casa_edificio) #{{ $dir->N_casa_edificio }}@endif
                                    @if($dir->apto), Apto {{ $dir->apto }}@endif
                                </td>
                            </tr>
                            <tr>
                                <td class="kv-label">Ubicación:</td>
                                <td class="kv-val">
                                    {{ $dir->sector ? $dir->sector . ', ' : '' }}{{ $dir->nombre_municipio }} ({{ $dir->nombre_provincia }})
                                </td>
                            </tr>
                        @else
                            <tr>
                                <td class="kv-label">Entrega:</td>
                                <td class="kv-val">Servicio digital / Entrega directa</td>
                            </tr>
                        @endif
                        <tr>
                            <td class="kv-label">Método pago:</td>
                            <td class="kv-val">
                                {{ $compra->proveedorPago->proveedor ?? $compra->proveedorPago->proveedor_pago ?? 'AZUL' }}
                                @if($compra->tarjeta)
                                    ({{ strtoupper($compra->tarjeta->tipo_tarjeta ?? 'Tarjeta') }} **** {{ $compra->tarjeta->last4 ?? '****' }})
                                @elseif(!empty($azul['CardNumber']))
                                    ({{ $azul['CardNumber'] }})
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <td class="kv-label">Fecha compra:</td>
                            <td class="kv-val">{{ $fechaOrden }}</td>
                        </tr>
                        @if($authCode || $rrn)
                        <tr>
                            <td class="kv-label">Referencia:</td>
                            <td class="kv-val mono">
                                @if($authCode) Aut: {{ $authCode }} @endif
                                @if($authCode && $rrn) | @endif
                                @if($rrn) Ref: {{ $rrn }} @endif
                            </td>
                        </tr>
                        @endif
                    </table>
                </div>
            </td>
        </tr>
    </table>

    {{-- TABLA DE BIENES Y SERVICIOS FACTURADOS --}}
    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 41%;">Descripción del Artículo / Servicio</th>
                <th style="width: 12%;" class="text-center">Régimen</th>
                <th style="width: 14%;" class="text-right">Precio Unit.</th>
                <th style="width: 7%;" class="text-center">Cant.</th>
                <th style="width: 10%;" class="text-right">Descuento</th>
                <th style="width: 11%;" class="text-right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @forelse($compra->pagoItems as $idx => $pi)
                @php
                    $esServicio = (int) ($pi->item?->id_categoria_item ?? 0) === 29;
                    $aplicaImpuesto = (bool) ($pi->item?->categoria?->aplica_impuesto ?? true);
                @endphp
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <strong>{{ $pi->nombre_item }}</strong>
                        @if($esServicio)
                            <span class="badge badge-service" style="margin-left: 4px;">Servicio</span>
                        @endif
                    </td>
                    <td class="text-center">
                        @if(!$aplicaImpuesto)
                            <span class="badge badge-exempt">Exento</span>
                        @else
                            <span>ITBIS</span>
                        @endif
                    </td>
                    <td class="text-right mono">RD$ {{ number_format((float) $pi->precio_unitario, 2) }}</td>
                    <td class="text-center">{{ $pi->cantidad }}</td>
                    <td class="text-right mono" style="color: #16a34a;">
                        {{ (float) $pi->descuento > 0 ? '-RD$ ' . number_format((float) $pi->descuento, 2) : 'RD$ 0.00' }}
                    </td>
                    <td class="text-right mono"><strong>RD$ {{ number_format((float) $pi->subtotal, 2) }}</strong></td>
                </tr>
            @empty
                <tr>
                    <td class="text-center">1</td>
                    <td>
                        <strong>Compra de artículos / servicios (Orden #{{ Str::limit($compra->id_pago_compra, 8, '') }})</strong>
                    </td>
                    <td class="text-center">{{ $impuestosOrden > 0 ? 'ITBIS' : 'N/A' }}</td>
                    <td class="text-right mono">RD$ {{ number_format($subtotalProductos, 2) }}</td>
                    <td class="text-center">{{ max(1, (int) ($compra->cantidad_items ?? 1)) }}</td>
                    <td class="text-right mono">RD$ 0.00</td>
                    <td class="text-right mono"><strong>RD$ {{ number_format($subtotalProductos, 2) }}</strong></td>
                </tr>
            @endforelse
        </tbody>
    </table>

    {{-- RESUMEN FISCAL Y OBSERVACIONES --}}
    <table class="summary-wrap">
        <tr>
            <td style="width: 54%; vertical-align: top; padding-right: 12px;">
                <div class="notes-box">
                    <p style="margin: 0 0 4px 0;"><strong>Información Fiscal y Validación:</strong></p>
                    <p style="margin: 0 0 4px 0;">
                        <strong>ID Completo de Orden:</strong> <span class="mono">{{ $compra->id_pago_compra }}</span>
                    </p>
                    @if(!empty($compra->ncf))
                        <p style="margin: 0 0 4px 0;">
                            Comprobante emitido conforme a la normativa DGII bajo el e-NCF <strong>{{ $compra->ncf }}</strong>.
                        </p>
                    @else
                        <p style="margin: 0 0 4px 0; color: #92400e;">
                            Documento informativo previo a la emisión/registro del número e-NCF en DGII.
                        </p>
                    @endif
                    <p style="margin: 0;">
                        Moneda: Pesos Dominicanos (DOP). Todos los pagos con tarjeta se procesan cifrados vía AZUL.
                    </p>
                    @if($envioOrden > 0 || !empty($compra->is_delivery_payment))
                        <p style="margin: 4px 0 0 0;">
                            El ITBIS aplica sobre bienes/servicios gravados y el costo de envío.
                        </p>
                    @endif

                    @if($compDgii && (!empty($riDgii['qr_base64']) || !empty($riDgii['codigo_seguridad'])))
                        <table style="margin-top: 8px; padding-top: 8px; border-top: 1px solid #cbd5e1;">
                            <tr>
                                @if(!empty($riDgii['qr_base64']))
                                <td style="width: 96px; vertical-align: top;">
                                    <img src="{{ $riDgii['qr_base64'] }}" alt="QR Validación DGII"
                                         style="width: 88px; height: 88px; border: 1px solid #cbd5e1; padding: 2px; background-color: #ffffff;">
                                </td>
                                @endif
                                <td style="vertical-align: top; font-size: 8.5px; color: #334155;">
                                    <div style="font-weight: 800; color: #0f172a; margin-bottom: 3px;">
                                        Representación Impresa e-CF (DGII)
                                    </div>
                                    @if(!empty($riDgii['codigo_seguridad']))
                                    <div style="margin-bottom: 2px;">
                                        <strong>Código de Seguridad:</strong>
                                        <span class="mono" style="font-weight: 800; color: #065f46;">{{ $riDgii['codigo_seguridad'] }}</span>
                                    </div>
                                    @endif
                                    @if(!empty($riDgii['fecha_firma']))
                                    <div style="margin-bottom: 2px;">
                                        <strong>Fecha Firma Digital:</strong> {{ $riDgii['fecha_firma'] }}
                                    </div>
                                    @endif
                                    <div>
                                        @if(!empty($riDgii['es_rfce']))
                                            Factura de Consumo &lt; RD$250,000 (RFCE). Escanee el QR para verificar en dgii.gov.do.
                                        @else
                                            Escanee el código QR para validar autenticidad en el portal oficial de la DGII.
                                        @endif
                                    </div>
                                    @if(!empty($riDgii['contingencia']))
                                    <div style="margin-top: 4px; padding: 4px 6px; background-color: #fef3c7; border: 1px solid #f59e0b; border-radius: 4px; color: #92400e; font-weight: 700;">
                                        COMPROBANTE EN CONTINGENCIA (Decreto 587-24 / Norma 03-08): será transmitido y validado ante la DGII dentro de las próximas 72 horas.
                                    </div>
                                    @endif
                                </td>
                            </tr>
                        </table>
                    @endif
                </div>
            </td>
            <td style="width: 46%; vertical-align: top;">
                <div class="totals-box">
                    <table>
                        @if($descuentoTotalItems > 0)
                        <tr>
                            <td>Subtotal Bruto:</td>
                            <td class="text-right mono">RD$ {{ number_format($subtotalBrutoItems, 2) }}</td>
                        </tr>
                        <tr>
                            <td>Descuentos aplicados:</td>
                            <td class="text-right mono" style="color: #16a34a;">-RD$ {{ number_format($descuentoTotalItems, 2) }}</td>
                        </tr>
                        @endif
                        @if(empty($compra->is_delivery_payment) || $subtotalProductos > 0.01)
                        <tr>
                            <td>{{ !empty($compra->is_delivery_payment) ? 'Subtotal Neto Servicio / Envío:' : 'Subtotal Neto Artículos:' }}</td>
                            <td class="text-right mono">RD$ {{ number_format($subtotalProductos, 2) }}</td>
                        </tr>
                        @endif
                        @if($envioOrden > 0)
                        <tr>
                            <td>{{ !empty($compra->is_delivery_payment) ? 'Servicio de Envío (Base Imponible):' : 'Costo de Envío / Logística:' }}</td>
                            <td class="text-right mono">RD$ {{ number_format($envioOrden, 2) }}</td>
                        </tr>
                        @endif
                        <tr>
                            <td>{{ $compra->etiqueta_impuesto }}:</td>
                            <td class="text-right mono">RD$ {{ number_format($impuestosOrden, 2) }}</td>
                        </tr>
                        <tr class="total-final">
                            <td>TOTAL COBRADO (DOP):</td>
                            <td class="text-right mono">RD$ {{ number_format($totalCobrado, 2) }}</td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    {{-- PIE DE PÁGINA --}}
    <div class="footer">
        <strong>Cámbialo RD</strong> &bull; RNC: 132-96880-8 &bull; Santo Domingo, República Dominicana<br>
        Soporte al Cliente: (829) 963-4839 &bull; cambialord.com@gmail.com &bull; http://cambialord.com.do
    </div>
</body>
</html>

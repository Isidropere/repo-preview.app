<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Factura Fiscal - Cámbialo RD</title>
</head>
<body style="margin:0;padding:0;background-color:#f1f5f9;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;color:#1e293b;">
@php
    $total = (float) ($compra->total ?? 0);
    $impuestos = (float) ($compra->impuestos ?? 0);
    $envio = (float) ($compra->costo_envio ?? 0);
    $subtotal = round($total - $impuestos - $envio, 2);
    $compradorNombre = trim(($compra->comprador?->nombres ?? '') . ' ' . ($compra->comprador?->apellidos ?? ''));
    $receptorNombre = ($compra->tipo_comprobante === 'E31' && !empty($compra->razon_social))
        ? $compra->razon_social
        : ($compradorNombre ?: 'Cliente');
    $fechaEmision = ($compra->ncf_emitido_at ?? $compra->fecha ?? now())
        ->copy()
        ->timezone('America/Santo_Domingo')
        ->format('d/m/Y h:i A');
    $riDgii = app(\App\Services\DGII\DgiiQrService::class)->obtenerDatosRepresentacionImpresa($compra);
@endphp
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#f1f5f9;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="620" cellspacing="0" cellpadding="0" style="max-width:620px;width:100%;background-color:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #e2e8f0;">
                {{-- Header --}}
                <tr>
                    <td style="background-color:#0f172a;padding:24px 28px;color:#ffffff;">
                        <table width="100%" cellspacing="0" cellpadding="0">
                            <tr>
                                <td>
                                    <div style="font-size:22px;font-weight:800;letter-spacing:0.5px;color:#f58634;">CÁMBIALO RD</div>
                                    <div style="font-size:12px;color:#cbd5e1;margin-top:4px;">RNC: 132-96880-8 &bull; Santo Domingo, República Dominicana</div>
                                </td>
                                <td align="right" style="vertical-align:top;">
                                    <span style="display:inline-block;background-color:#1e293b;border:1px solid #334155;border-radius:6px;padding:6px 10px;font-size:11px;font-weight:700;color:#f8fafc;">
                                        {{ ($compra->tipo_comprobante ?? 'E32') === 'E31' ? 'CRÉDITO FISCAL (E31)' : 'CONSUMO (E32)' }}
                                    </span>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                {{-- Body --}}
                <tr>
                    <td style="padding:26px 28px;">
                        <p style="margin:0 0 12px;font-size:15px;font-weight:700;color:#0f172a;">
                            Hola, {{ $receptorNombre }}:
                        </p>
                        <p style="margin:0 0 18px;font-size:13px;line-height:1.6;color:#475569;">
                            Adjuntamos tu factura en formato PDF correspondiente a tu compra en <strong>Cámbialo RD</strong>.
                        </p>

                        @if(!empty($notaCorreo))
                        <div style="background-color:#eff6ff;border-left:4px solid #2563eb;padding:12px 14px;border-radius:6px;margin-bottom:18px;font-size:13px;color:#1e3a8a;">
                            <strong>Mensaje:</strong> {{ $notaCorreo }}
                        </div>
                        @endif

                        {{-- Caja de Datos Fiscales --}}
                        <table width="100%" cellspacing="0" cellpadding="0" style="background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:18px;">
                            <tr>
                                <td style="padding:14px 16px;">
                                    <table width="100%" cellspacing="0" cellpadding="4" style="font-size:12px;color:#334155;">
                                        <tr>
                                            <td style="color:#64748b;width:42%;">Tipo de comprobante:</td>
                                            <td align="right" style="font-weight:700;color:#0f172a;">{{ $compra->tipo_comprobante_label }}</td>
                                        </tr>
                                        <tr>
                                            <td style="color:#64748b;">Número e-NCF (DGII):</td>
                                            <td align="right" style="font-family:monospace;font-weight:700;color:{{ $compra->ncf ? '#047857' : '#b45309' }};">
                                                {{ $compra->ncf ?: 'Pendiente de asignación DGII' }}
                                            </td>
                                        </tr>
                                        @if(($compra->tipo_comprobante ?? 'E32') === 'E31' || !empty($compra->rnc_cliente))
                                        <tr>
                                            <td style="color:#64748b;">RNC / Cédula receptor:</td>
                                            <td align="right" style="font-family:monospace;font-weight:700;color:#0f172a;">{{ $compra->rnc_cliente ?: 'N/A' }}</td>
                                        </tr>
                                        <tr>
                                            <td style="color:#64748b;">Razón Social:</td>
                                            <td align="right" style="font-weight:600;color:#0f172a;">{{ $compra->razon_social ?: $receptorNombre }}</td>
                                        </tr>
                                        @endif
                                        <tr>
                                            <td style="color:#64748b;">Orden #:</td>
                                            <td align="right" style="font-family:monospace;color:#0f172a;">{{ $compra->id_pago_compra }}</td>
                                        </tr>
                                        <tr>
                                            <td style="color:#64748b;">Fecha de emisión:</td>
                                            <td align="right" style="color:#0f172a;">{{ $fechaEmision }}</td>
                                        </tr>
                                        @if(!empty($riDgii['codigo_seguridad']))
                                        <tr>
                                            <td style="color:#64748b;">Código de seguridad DGII:</td>
                                            <td align="right" style="font-family:monospace;font-weight:700;color:#0f172a;">{{ $riDgii['codigo_seguridad'] }}</td>
                                        </tr>
                                        @endif
                                        @if(!empty($riDgii['url_qr']))
                                        <tr>
                                            <td colspan="2" align="right" style="padding-top:6px;">
                                                <a href="{{ $riDgii['url_qr'] }}" target="_blank" style="color:#2563eb;font-weight:700;text-decoration:underline;">
                                                    Validar comprobante e-CF en portal DGII &rarr;
                                                </a>
                                            </td>
                                        </tr>
                                        @endif
                                    </table>
                                </td>
                            </tr>
                        </table>

                        {{-- Resumen de Montos --}}
                        <table width="100%" cellspacing="0" cellpadding="6" style="border-top:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0;font-size:13px;margin-bottom:20px;">
                            <tr>
                                <td style="color:#64748b;">Subtotal artículos / base imponible:</td>
                                <td align="right" style="font-family:monospace;color:#0f172a;">RD$ {{ number_format($subtotal, 2) }}</td>
                            </tr>
                            @if($envio > 0)
                            <tr>
                                <td style="color:#64748b;">Costo de envío:</td>
                                <td align="right" style="font-family:monospace;color:#0f172a;">RD$ {{ number_format($envio, 2) }}</td>
                            </tr>
                            @endif
                            <tr>
                                <td style="color:#64748b;">{{ $compra->etiqueta_impuesto }}:</td>
                                <td align="right" style="font-family:monospace;color:#0f172a;">RD$ {{ number_format($impuestos, 2) }}</td>
                            </tr>
                            <tr style="background-color:#fff7ed;">
                                <td style="font-weight:800;color:#0f172a;padding-top:10px;padding-bottom:10px;">TOTAL FACTURADO (DOP):</td>
                                <td align="right" style="font-family:monospace;font-size:15px;font-weight:800;color:#ea580c;padding-top:10px;padding-bottom:10px;">
                                    RD$ {{ number_format($total, 2) }}
                                </td>
                            </tr>
                        </table>

                        <p style="margin:0;font-size:12px;line-height:1.6;color:#64748b;">
                            El documento completo con el detalle de los artículos, datos fiscales y comprobante de pago se encuentra adjunto en el archivo PDF.
                        </p>
                    </td>
                </tr>

                {{-- Footer --}}
                <tr>
                    <td style="background-color:#f8fafc;padding:18px 28px;border-top:1px solid #e2e8f0;font-size:11px;color:#64748b;text-align:center;line-height:1.6;">
                        <strong>Cámbialo RD</strong> &bull; RNC: 132-96880-8<br>
                        Napoleón Bonaparte, Manzana T, Edificio 21, Res. Pablo Mella Morales II, Santo Domingo, R.D.<br>
                        Tel.: (829) 963-4839 &bull; cambialord.com@gmail.com &bull; cambialord.com.do
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>

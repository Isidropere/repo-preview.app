<?php

namespace App\Services\DGII;

use App\Jobs\ConsultarEstadoEcfJob;
use App\Jobs\EmitirEcfJob;
use App\Jobs\EmitirNotaCreditoEcfJob;
use App\Models\DgiiComprobanteEcf;
use App\Models\DgiiSecuenciaEncf;
use App\Models\PagoCompra;
use App\Models\PagoEnvioIntercambio;
use App\Models\PagoRegistroTalento;
use App\Models\SolicitudTransporte;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Orquestador del ciclo de vida completo de un Comprobante Fiscal Electrónico (e-CF) ante DGII:
 *   1. Despacho seguro en cola tras pagos aprobados (sin bloquear checkout).
 *   2. Reserva atómica de secuencia e-NCF + construcción, firma XMLDSig y validación XSD.
 *   3. Almacenamiento seguro en disco privado (10 años) + actualización de `ncf` en entidad origen.
 *   4. Envío HTTP a Recepción e-CF o RFCE (< RD$250k), seguimiento por TrackId, reintento/contingencia y E34.
 */
class DgiiEmissionService
{
    public function __construct(
        private readonly DgiiXmlBuilderService $builder,
        private readonly DgiiEcfClientService $client,
    ) {}

    /**
     * Programa en cola la emisión del e-CF después del commit de BD sin interrumpir ni abortar la venta ante fallos.
     */
    public function despacharEmisionSiAplica(
        string $referenciaTipo,
        string|int $referenciaId,
        ?string $env = null,
    ): void {
        try {
            if (!config('dgii.auto_emit', true)) {
                return;
            }

            $ambiente = $env ?: (string) config('dgii.env', 'testecf');
            $refIdStr = (string) $referenciaId;

            if (!$this->tieneSecuenciaActivaDisponible($referenciaTipo, $refIdStr, $ambiente)) {
                Log::info('[DGII AutoEmit] Sin secuencia activa e-NCF; emisión automática omitida.', [
                    'referencia_tipo' => $referenciaTipo,
                    'referencia_id'   => $refIdStr,
                    'ambiente'        => $ambiente,
                ]);
                return;
            }

            EmitirEcfJob::dispatch($referenciaTipo, $refIdStr, $ambiente)->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('[DGII AutoEmit] No se pudo encolar emisión e-CF', [
                'referencia_tipo' => $referenciaTipo,
                'referencia_id'   => (string) $referenciaId,
                'error'           => $e->getMessage(),
            ]);
        }
    }

    /**
     * Emite de forma idempotente (o reintenta) el e-CF para una entidad pagada/aprobada de la plataforma.
     */
    public function emitirParaReferencia(
        string $referenciaTipo,
        string $referenciaId,
        ?string $env = null,
        bool $despacharConsultaTrackId = true,
    ): DgiiComprobanteEcf {
        $ambiente = $env ?: (string) config('dgii.env', 'testecf');

        // 1. Verificar idempotencia: si ya existe un comprobante válido o en proceso, no duplicar
        $existente = DgiiComprobanteEcf::query()
            ->where('ambiente', $ambiente)
            ->where('referencia_tipo', $referenciaTipo)
            ->where('referencia_id', $referenciaId)
            ->latest('id')
            ->first();

        if ($existente) {
            if ($existente->esValidoFiscalmente() || $existente->estado_dgii === DgiiComprobanteEcf::ESTADO_EN_PROCESO) {
                return $existente;
            }

            // Si quedó en contingencia / pendiente_envio / error_tecnico con XML firmado guardado, reenviar el mismo XML
            if (in_array($existente->estado_dgii, [
                DgiiComprobanteEcf::ESTADO_CONTINGENCIA,
                DgiiComprobanteEcf::ESTADO_PENDIENTE,
                DgiiComprobanteEcf::ESTADO_ERROR_TECNICO,
            ], true) && !empty($existente->xml_path)) {
                return $this->reintentarEnvio($existente, $despacharConsultaTrackId);
            }
        }

        // 2. Resolver entidad origen y verificar elegibilidad tributaria
        [$modelo, $tipoComprobante, $builderCall] = $this->resolverEntidadOrigen($referenciaTipo, $referenciaId);
        $tipoNum = DgiiSecuenciaEncf::normalizarTipoEcf($tipoComprobante);

        // 3. Reservar e-NCF atómicamente (o reutilizar secuencia no usada si un intento previo fue rechazado con secuenciaUtilizada=false)
        if ($existente
            && $existente->estado_dgii === DgiiComprobanteEcf::ESTADO_RECHAZADO
            && $existente->secuencia_utilizada === false
            && $existente->tipo_ecf === $tipoNum
        ) {
            $reserva = [
                'encf'              => $existente->encf,
                'fecha_vencimiento' => $existente->fecha_vencimiento_secuencia?->format('Y-m-d'),
            ];
        } else {
            $reserva = DgiiSecuenciaEncf::reservarSiguienteEncf($tipoNum, $ambiente);
            $existente = null;
        }

        $fechaVencStr = $reserva['fecha_vencimiento']
            ? Carbon::parse($reserva['fecha_vencimiento'])->format('d-m-Y')
            : ($tipoNum === '31' && $ambiente === 'testecf' ? '31-12-2028' : null);

        $datosXml = $builderCall($reserva['encf'], $fechaVencStr);
        $datosXml['ambiente'] = $ambiente;

        $paquete = $this->builder->generarPaqueteFirmado($datosXml);
        [$xmlPath, $xmlRfcePath] = $this->guardarXmlEnDisco($ambiente, $paquete);

        $comprobante = $existente ?? new DgiiComprobanteEcf();
        $comprobante->fill([
            'ambiente'                    => $ambiente,
            'referencia_tipo'             => $referenciaTipo,
            'referencia_id'               => $referenciaId,
            'encf'                        => $paquete['encf'],
            'tipo_ecf'                    => $paquete['tipo_ecf'],
            'rnc_emisor'                  => $paquete['rnc_emisor'],
            'rnc_receptor'                => $paquete['rnc_receptor'],
            'razon_social_receptor'       => $paquete['razon_social'],
            'monto_total'                 => $paquete['monto_total'],
            'total_itbis'                 => $paquete['total_itbis'],
            'codigo_seguridad'            => $paquete['codigo_seguridad'],
            'fecha_emision'               => Carbon::createFromFormat('d-m-Y', $paquete['fecha_emision'])->toDateString(),
            'fecha_firma'                 => Carbon::createFromFormat('d-m-Y H:i:s', $paquete['fecha_firma']),
            'fecha_vencimiento_secuencia' => $fechaVencStr ? Carbon::createFromFormat('d-m-Y', $fechaVencStr)->toDateString() : null,
            'es_rfce'                     => $paquete['es_rfce'],
            'estado_dgii'                 => DgiiComprobanteEcf::ESTADO_PENDIENTE,
            'contingencia'                => false,
            'motivo_contingencia'         => null,
            'url_qr'                      => $paquete['url_qr'],
            'xml_path'                    => $xmlPath,
            'xml_rfce_path'               => $xmlRfcePath,
            'ultimo_error'                => null,
        ]);
        $comprobante->save();

        // Sincronizar inmediatamente e-NCF en el modelo de negocio origen (para historial/PDF/CSV)
        $this->sincronizarNcfEnEntidad($modelo, $comprobante->encf, $comprobante->fecha_firma ?? now());

        return $this->transmitirComprobante($comprobante, $paquete['xml_ecf'], $paquete['xml_rfce'], $paquete['file_name'], $despacharConsultaTrackId);
    }

    /**
     * Despacha asíncronamente una Nota de Crédito (E34) tras commit de una devolución/reembolso,
     * si existe un e-CF fiscalmente válido asociado y no hay una E34 activa previa.
     */
    public function despacharNotaCreditoSiAplica(
        string $referenciaTipo,
        string|int $referenciaId,
        string $razonModificacion = 'Devolución / Anulación procesada',
        int $codigoModificacion = 1,
    ): void {
        if (!config('dgii.auto_emit', true)) {
            return;
        }

        $refIdStr = (string) $referenciaId;

        $origen = DgiiComprobanteEcf::where('referencia_tipo', $referenciaTipo)
            ->where('referencia_id', $refIdStr)
            ->where('tipo_ecf', '!=', '34')
            ->whereIn('estado_dgii', [
                DgiiComprobanteEcf::ESTADO_ACEPTADO,
                DgiiComprobanteEcf::ESTADO_ACEPTADO_CONDICIONAL,
            ])
            ->latest('id')
            ->first();

        if (!$origen) {
            return;
        }

        $yaExisteNc = DgiiComprobanteEcf::where('tipo_ecf', '34')
            ->where('ncf_modificado', $origen->encf)
            ->where('estado_dgii', '!=', DgiiComprobanteEcf::ESTADO_RECHAZADO)
            ->exists();

        if ($yaExisteNc) {
            return;
        }

        EmitirNotaCreditoEcfJob::dispatch(
            $origen->id,
            mb_substr(trim($razonModificacion) ?: 'Devolución procesada', 0, 90),
            $codigoModificacion
        )->afterCommit();
    }

    /**
     * Emite una Nota de Crédito (E34) o Nota de Débito (E33 si el nuevo monto es mayor en código 3)
     * anulando o corrigiendo un comprobante previo.
     */
    public function emitirNotaCredito(DgiiComprobanteEcf $origen, array $opciones = []): DgiiComprobanteEcf
    {
        if (in_array($origen->tipo_ecf, ['33', '34'], true)) {
            throw new InvalidArgumentException('No se puede emitir una Nota de Crédito/Débito sobre otro comprobante tipo E33 o E34.');
        }

        $codigoMod = (int) ($opciones['codigo_modificacion'] ?? 1);
        $tipoNota = '34';
        if ($codigoMod === 3 && isset($opciones['nuevo_monto']) && is_numeric($opciones['nuevo_monto'])) {
            $nuevoMonto = round((float) $opciones['nuevo_monto'], 2);
            $montoOrigen = round((float) $origen->monto_total, 2);
            if (abs($nuevoMonto - $montoOrigen) < 0.01) {
                throw new InvalidArgumentException('El nuevo monto debe ser mayor o menor al monto original (RD$ ' . number_format($montoOrigen, 2) . ').');
            }
            $tipoNota = $nuevoMonto > $montoOrigen ? '33' : '34';
        }

        if ($codigoMod === 1 && empty($opciones['forzar'])) {
            $existente = DgiiComprobanteEcf::where('tipo_ecf', '34')
                ->where('ncf_modificado', $origen->encf)
                ->where('estado_dgii', '!=', DgiiComprobanteEcf::ESTADO_RECHAZADO)
                ->latest('id')
                ->first();

            if ($existente) {
                if ($existente->esValidoFiscalmente()) {
                    return $existente;
                }
                if ($existente->estado_dgii === DgiiComprobanteEcf::ESTADO_EN_PROCESO && !empty($existente->track_id)) {
                    return $this->sincronizarEstado($existente);
                }
                return $this->reintentarEnvio($existente, true);
            }
        }

        $ambiente = $opciones['ambiente'] ?? $origen->ambiente ?: (string) config('dgii.env', 'testecf');
        $reserva = DgiiSecuenciaEncf::reservarSiguienteEncf($tipoNota, $ambiente);

        $opciones['tipo_ecf'] = $tipoNota;
        if ($tipoNota === '33' && !empty($reserva['fecha_vencimiento'])) {
            $opciones['fecha_vencimiento_secuencia'] = $reserva['fecha_vencimiento'];
        }

        $datosNc = $this->builder->mapearNotaCreditoDesdeComprobante($origen, $reserva['encf'], $opciones);
        $datosNc['ambiente'] = $ambiente;

        $paquete = $this->builder->generarPaqueteFirmado($datosNc);
        [$xmlPath, $xmlRfcePath] = $this->guardarXmlEnDisco($ambiente, $paquete);

        $nc = DgiiComprobanteEcf::create([
            'ambiente'              => $ambiente,
            'referencia_tipo'       => DgiiComprobanteEcf::REF_NOTA_CREDITO,
            'referencia_id'         => (string) $origen->id,
            'encf'                  => $paquete['encf'],
            'tipo_ecf'              => $tipoNota,
            'ncf_modificado'        => $origen->encf,
            'rnc_emisor'            => $paquete['rnc_emisor'],
            'rnc_receptor'          => $paquete['rnc_receptor'],
            'razon_social_receptor' => $paquete['razon_social'],
            'monto_total'           => $paquete['monto_total'],
            'total_itbis'           => $paquete['total_itbis'],
            'codigo_seguridad'      => $paquete['codigo_seguridad'],
            'fecha_emision'         => Carbon::createFromFormat('d-m-Y', $paquete['fecha_emision'])->toDateString(),
            'fecha_firma'           => Carbon::createFromFormat('d-m-Y H:i:s', $paquete['fecha_firma']),
            'fecha_vencimiento_secuencia' => $reserva['fecha_vencimiento'] ?? null,
            'es_rfce'               => false,
            'estado_dgii'           => DgiiComprobanteEcf::ESTADO_PENDIENTE,
            'url_qr'                => $paquete['url_qr'],
            'xml_path'              => $xmlPath,
            'xml_rfce_path'         => $xmlRfcePath,
        ]);

        return $this->transmitirComprobante($nc, $paquete['xml_ecf'], null, $paquete['file_name'], true);
    }

    /**
     * Emite manualmente un comprobante electrónico especial/interno (E41, E43, E44 o E45)
     * desde el panel contable /admin/dgii.
     */
    public function emitirManualTipoEspecial(array $datos): DgiiComprobanteEcf
    {
        $tipoEcf = DgiiSecuenciaEncf::normalizarTipoEcf((string) ($datos['tipo_ecf'] ?? ''));
        if (!in_array($tipoEcf, ['41', '43', '44', '45'], true)) {
            throw new InvalidArgumentException("Tipo especial no soportado: E{$tipoEcf}. Use E41, E43, E44 o E45.");
        }

        $ambiente = (string) ($datos['ambiente'] ?? config('dgii.env', 'testecf'));
        $reserva = DgiiSecuenciaEncf::reservarSiguienteEncf($tipoEcf, $ambiente);

        $gravado = in_array($tipoEcf, ['41', '45'], true) && (bool) ($datos['aplica_itbis'] ?? true);
        $montoNeto = round((float) $datos['monto_neto'], 2);
        if ($montoNeto <= 0) {
            throw new InvalidArgumentException('El monto neto debe ser mayor a 0.');
        }

        $payload = [
            'ambiente'                    => $ambiente,
            'tipo_ecf'                    => $tipoEcf,
            'encf'                        => $reserva['encf'],
            'fecha_emision'               => now(),
            'fecha_vencimiento_secuencia' => $reserva['fecha_vencimiento'] ?? null,
            'tipo_ingresos'               => '01',
            'tipo_pago'                   => 1,
            'comprador'                   => $tipoEcf === '43' ? [] : array_filter([
                'rnc'          => $datos['rnc_receptor'] ?? null,
                'razon_social' => $datos['razon_social_receptor'] ?? null,
            ]),
            'items' => [[
                'nombre'                  => trim((string) ($datos['concepto'] ?? 'Operación fiscal E' . $tipoEcf)),
                'indicador_facturacion'   => $gravado ? 1 : 4,
                'indicador_bien_servicio' => (int) ($datos['indicador_bien_servicio'] ?? 2),
                'cantidad'                => 1,
                'unidad_medida'           => 43,
                'precio_unitario'         => $montoNeto,
            ]],
        ];

        $paquete = $this->builder->generarPaqueteFirmado($payload);
        [$xmlPath, $xmlRfcePath] = $this->guardarXmlEnDisco($ambiente, $paquete);

        $comprobante = DgiiComprobanteEcf::create([
            'ambiente'                    => $ambiente,
            'referencia_tipo'             => DgiiComprobanteEcf::REF_MANUAL,
            'referencia_id'               => 'ESP-' . $tipoEcf . '-' . now()->format('YmdHis'),
            'encf'                        => $paquete['encf'],
            'tipo_ecf'                    => $tipoEcf,
            'rnc_emisor'                  => $paquete['rnc_emisor'],
            'rnc_receptor'                => $paquete['rnc_receptor'],
            'razon_social_receptor'       => $paquete['razon_social'],
            'monto_total'                 => $paquete['monto_total'],
            'total_itbis'                 => $paquete['total_itbis'],
            'codigo_seguridad'            => $paquete['codigo_seguridad'],
            'fecha_emision'               => Carbon::createFromFormat('d-m-Y', $paquete['fecha_emision'])->toDateString(),
            'fecha_firma'                 => Carbon::createFromFormat('d-m-Y H:i:s', $paquete['fecha_firma']),
            'fecha_vencimiento_secuencia' => $reserva['fecha_vencimiento'] ?? null,
            'es_rfce'                     => false,
            'estado_dgii'                 => DgiiComprobanteEcf::ESTADO_PENDIENTE,
            'url_qr'                      => $paquete['url_qr'],
            'xml_path'                    => $xmlPath,
            'xml_rfce_path'               => $xmlRfcePath,
        ]);

        return $this->transmitirComprobante($comprobante, $paquete['xml_ecf'], null, $paquete['file_name'], true);
    }

    /**
     * Reintenta transmitir a la DGII un comprobante pendiente, en contingencia o con error técnico usando su XML guardado.
     */
    public function reintentarEnvio(
        DgiiComprobanteEcf $comprobante,
        bool $despacharConsultaTrackId = true,
    ): DgiiComprobanteEcf {
        if ($comprobante->esValidoFiscalmente()) {
            return $comprobante;
        }

        if ($comprobante->estado_dgii === DgiiComprobanteEcf::ESTADO_EN_PROCESO && !empty($comprobante->track_id)) {
            return $this->sincronizarEstado($comprobante);
        }

        $disk = Storage::disk((string) config('dgii.xml_storage_disk', 'local'));
        $xmlEcf = $comprobante->xml_path && $disk->exists($comprobante->xml_path)
            ? $disk->get($comprobante->xml_path)
            : null;
        $xmlRfce = $comprobante->es_rfce && $comprobante->xml_rfce_path && $disk->exists($comprobante->xml_rfce_path)
            ? $disk->get($comprobante->xml_rfce_path)
            : null;

        if ($xmlEcf === null || ($comprobante->es_rfce && $xmlRfce === null)) {
            throw new RuntimeException("No se encontró el archivo XML firmado en disco para el comprobante {$comprobante->encf}.");
        }

        $fileName = $comprobante->rnc_emisor . $comprobante->encf . '.xml';

        return $this->transmitirComprobante($comprobante, $xmlEcf, $xmlRfce, $fileName, $despacharConsultaTrackId);
    }

    /**
     * Consulta y actualiza en BD el estado real de un comprobante ante los servicios DGII.
     */
    public function sincronizarEstado(DgiiComprobanteEcf $comprobante): DgiiComprobanteEcf
    {
        $env = $comprobante->ambiente ?: (string) config('dgii.env', 'testecf');

        if (!empty($comprobante->track_id)) {
            $res = $this->client->consultarResultado($comprobante->track_id, $env);

            $estadoNorm = $res['estado_normalizado'] ?? $comprobante->estado_dgii;
            $mensajesTxt = $this->formatearMensajesDgii($res['mensajes'] ?? []);

            $comprobante->update([
                'estado_dgii'         => $estadoNorm,
                'secuencia_utilizada' => $res['secuencia_utilizada'] ?? $comprobante->secuencia_utilizada,
                'dgii_response_json'  => $res['body'] ?? $comprobante->dgii_response_json,
                'contingencia'        => false,
                'motivo_contingencia' => null,
                'ultimo_error'        => $estadoNorm === DgiiComprobanteEcf::ESTADO_RECHAZADO ? $mensajesTxt : null,
            ]);

            return $comprobante->fresh();
        }

        if ($comprobante->es_rfce && !empty($comprobante->codigo_seguridad)) {
            $res = $this->client->consultarRfce(
                $comprobante->rnc_emisor,
                $comprobante->encf,
                $comprobante->codigo_seguridad,
                $env
            );

            $estadoNorm = $res['estado_normalizado'] ?? $comprobante->estado_dgii;
            $mensajesTxt = $this->formatearMensajesDgii($res['mensajes'] ?? []);

            $comprobante->update([
                'estado_dgii'         => $estadoNorm,
                'secuencia_utilizada' => $res['secuencia_utilizada'] ?? $comprobante->secuencia_utilizada,
                'dgii_response_json'  => $res['body'] ?? $comprobante->dgii_response_json,
                'contingencia'        => false,
                'motivo_contingencia' => null,
                'ultimo_error'        => $estadoNorm === DgiiComprobanteEcf::ESTADO_RECHAZADO ? $mensajesTxt : null,
            ]);

            return $comprobante->fresh();
        }

        return $this->reintentarEnvio($comprobante, false);
    }

    /**
     * Anula ante DGII secuencias no enviadas/utilizadas mediante formato ANECF firmado y validado.
     */
    public function anularSecuenciaNoEnviada(
        string $tipoEcf,
        string $desdeEncf,
        string $hastaEncf,
        ?string $env = null,
    ): array {
        $ambiente = $env ?: (string) config('dgii.env', 'testecf');
        $tipoNum = DgiiSecuenciaEncf::normalizarTipoEcf($tipoEcf);

        $anecfSinFirma = $this->builder->construirAnecfXml([
            'rnc_emisor'           => config('dgii.rnc_emisor'),
            'fecha_hora_anulacion' => now(),
            'anulaciones'          => [
                [
                    'tipo_ecf'   => $tipoNum,
                    'secuencias' => [
                        ['desde' => strtoupper(trim($desdeEncf)), 'hasta' => strtoupper(trim($hastaEncf))],
                    ],
                ],
            ],
        ]);

        $signer = app(DgiiXmlSignerService::class);
        $anecfFirmado = $signer->firmarXml($anecfSinFirma);
        $val = $this->builder->validarContraXsd($anecfFirmado, 'anecf');
        if (!$val['valid']) {
            throw new RuntimeException('XML ANECF inválido contra XSD: ' . implode(' | ', $val['errors']));
        }

        $rnc = preg_replace('/\D/', '', (string) config('dgii.rnc_emisor'));
        $fileName = $rnc . strtoupper(trim($desdeEncf)) . '_ANECF.xml';

        return $this->client->anularEncf($anecfFirmado, $fileName, $ambiente);
    }

    /**
     * Transmite el XML (RFCE o e-CF completo) a DGII y actualiza estado / contingencia.
     */
    private function transmitirComprobante(
        DgiiComprobanteEcf $comprobante,
        string $xmlEcf,
        ?string $xmlRfce,
        string $fileName,
        bool $despacharConsultaTrackId,
    ): DgiiComprobanteEcf {
        $ambiente = $comprobante->ambiente ?: (string) config('dgii.env', 'testecf');
        $comprobante->increment('intentos');

        try {
            if ($comprobante->es_rfce) {
                $res = $this->client->enviarRfce((string) $xmlRfce, $fileName, $ambiente);

                if (($res['http_status'] ?? 0) >= 500) {
                    return $this->marcarContingencia($comprobante, 'HTTP ' . $res['http_status'] . ' desde Recepción RFCE DGII', $res['body'] ?? null);
                }

                $estadoNorm = $res['estado_normalizado'] ?? DgiiComprobanteEcf::ESTADO_PENDIENTE;
                $mensajesTxt = $this->formatearMensajesDgii($res['mensajes'] ?? []);

                $comprobante->update([
                    'estado_dgii'         => $estadoNorm,
                    'secuencia_utilizada' => $res['secuencia_utilizada'],
                    'dgii_response_json'  => $res['body'],
                    'contingencia'        => false,
                    'motivo_contingencia' => null,
                    'ultimo_error'        => $estadoNorm === DgiiComprobanteEcf::ESTADO_RECHAZADO ? ($mensajesTxt ?: 'RFCE rechazado por DGII') : null,
                ]);

                return $comprobante->fresh();
            }

            // Envío asíncrono Recepción e-CF (E31, E34 o E32 >= 250k)
            $res = $this->client->enviarEcf($xmlEcf, $fileName, $ambiente);

            if (($res['http_status'] ?? 0) >= 500) {
                return $this->marcarContingencia($comprobante, 'HTTP ' . $res['http_status'] . ' desde Recepción e-CF DGII', $res['body'] ?? null);
            }

            if (!empty($res['track_id'])) {
                $comprobante->update([
                    'track_id'            => $res['track_id'],
                    'estado_dgii'         => DgiiComprobanteEcf::ESTADO_EN_PROCESO,
                    'dgii_response_json'  => $res['body'],
                    'contingencia'        => false,
                    'motivo_contingencia' => null,
                    'ultimo_error'        => null,
                ]);

                if ($despacharConsultaTrackId) {
                    ConsultarEstadoEcfJob::dispatch($comprobante->id)->delay(now()->addSeconds(5));
                }

                return $comprobante->fresh();
            }

            $errorTxt = trim((string) (($res['error'] ?? '') . ' ' . ($res['mensaje'] ?? '')));
            $comprobante->update([
                'estado_dgii'        => DgiiComprobanteEcf::ESTADO_RECHAZADO,
                'dgii_response_json' => $res['body'],
                'ultimo_error'       => $errorTxt ?: 'Recepción e-CF DGII no retornó TrackId (HTTP ' . ($res['http_status'] ?? 'N/A') . ')',
            ]);

            return $comprobante->fresh();
        } catch (\Throwable $e) {
            return $this->marcarContingencia($comprobante, $e->getMessage(), null);
        }
    }

    private function marcarContingencia(DgiiComprobanteEcf $comprobante, string $motivo, mixed $body): DgiiComprobanteEcf
    {
        $comprobante->update([
            'estado_dgii'         => DgiiComprobanteEcf::ESTADO_CONTINGENCIA,
            'contingencia'        => true,
            'motivo_contingencia' => mb_substr($motivo, 0, 250, 'UTF-8'),
            'dgii_response_json'  => $body ?? $comprobante->dgii_response_json,
            'ultimo_error'        => $motivo,
        ]);

        Log::warning('[DGII Contingencia] Comprobante marcado en contingencia para reenvío dentro de 72h', [
            'encf'   => $comprobante->encf,
            'motivo' => $motivo,
        ]);

        return $comprobante->fresh();
    }

    /**
     * Resuelve el modelo de negocio origen y su constructor de arreglo e-CF.
     *
     * @return array{0: Model, 1: string, 2: callable}
     */
    private function resolverEntidadOrigen(string $referenciaTipo, string $referenciaId): array
    {
        return match ($referenciaTipo) {
            DgiiComprobanteEcf::REF_PAGO_COMPRA => $this->resolverPagoCompra($referenciaId),
            DgiiComprobanteEcf::REF_PAGO_TALENTO => $this->resolverPagoTalento($referenciaId),
            DgiiComprobanteEcf::REF_PAGO_ENVIO => $this->resolverPagoEnvio($referenciaId),
            DgiiComprobanteEcf::REF_SOLICITUD_TRANSPORTE => $this->resolverSolicitudTransporte($referenciaId),
            default => throw new InvalidArgumentException("Referencia DGII no soportada para emisión: '{$referenciaTipo}'."),
        };
    }

    private function resolverPagoCompra(string $referenciaId): array
    {
        if (str_starts_with($referenciaId, 'TAL-')) {
            $talento = PagoRegistroTalento::findFromVirtualOrderId($referenciaId);
            if (!$talento) {
                throw new RuntimeException("PagoRegistroTalento '{$referenciaId}' no encontrado.");
            }
            return $this->resolverPagoTalento((string) $talento->id);
        }

        $pago = PagoCompra::with(['pagoItems.item.categoria', 'carrito.usuario'])->findOrFail($referenciaId);
        if (!in_array($pago->estatus, ['aprobado', 'enviado', 'entregado'], true)) {
            throw new RuntimeException("La orden {$pago->id_pago_compra} está en estatus '{$pago->estatus}', no elegible para emitir e-CF.");
        }
        if ((float) $pago->total <= 0) {
            throw new RuntimeException("La orden {$pago->id_pago_compra} tiene monto total 0; no emite e-CF.");
        }

        $tipo = $pago->tipo_comprobante ?: 'E32';

        return [
            $pago,
            $tipo,
            fn (string $encf, ?string $venc) => $this->builder->mapearDesdePagoCompra($pago, $encf, $venc),
        ];
    }

    private function resolverPagoTalento(string $referenciaId): array
    {
        $talento = PagoRegistroTalento::with(['item.categoria', 'user'])->findOrFail((int) $referenciaId);
        if ($talento->estatus !== 'aprobado' || (float) $talento->monto_pagado <= 0) {
            throw new RuntimeException("PagoRegistroTalento #{$talento->id} no está aprobado o es gratuito.");
        }

        $virtual = $talento->toVirtualPagoCompra(false);
        $tipo = $talento->tipo_comprobante ?: 'E32';

        return [
            $talento,
            $tipo,
            fn (string $encf, ?string $venc) => $this->builder->mapearDesdePagoCompra($virtual, $encf, $venc),
        ];
    }

    private function resolverPagoEnvio(string $referenciaId): array
    {
        $envio = PagoEnvioIntercambio::with('usuario')->findOrFail((int) $referenciaId);
        if ($envio->estado !== 'pagado' || $envio->tipo_pago !== 'tarjeta' || (float) $envio->monto <= 0) {
            throw new RuntimeException("PagoEnvioIntercambio #{$envio->id} no corresponde a cobro con tarjeta aprobado.");
        }

        $tipo = $envio->tipo_comprobante ?: 'E32';

        return [
            $envio,
            $tipo,
            fn (string $encf, ?string $venc) => $this->builder->mapearDesdePagoEnvio($envio, $encf, $venc),
        ];
    }

    private function resolverSolicitudTransporte(string $referenciaId): array
    {
        $transporte = SolicitudTransporte::findOrFail((int) $referenciaId);
        if ((float) $transporte->precio_estimado_total <= 0) {
            throw new RuntimeException("SolicitudTransporte #{$transporte->id} tiene monto total 0.");
        }

        $tipo = $transporte->tipo_comprobante ?: 'E32';

        return [
            $transporte,
            $tipo,
            fn (string $encf, ?string $venc) => $this->builder->mapearDesdeSolicitudTransporte($transporte, $encf, $venc),
        ];
    }

    private function sincronizarNcfEnEntidad(Model $modelo, string $encf, Carbon|\DateTimeInterface $fechaFirma): void
    {
        $modelo->forceFill([
            'ncf'            => $encf,
            'ncf_emitido_at' => $modelo->getAttribute('ncf_emitido_at') ?? $fechaFirma,
        ])->save();
    }

    private function tieneSecuenciaActivaDisponible(string $referenciaTipo, string $referenciaId, string $ambiente): bool
    {
        $tipoComp = match ($referenciaTipo) {
            DgiiComprobanteEcf::REF_PAGO_COMPRA => PagoCompra::where('id_pago_compra', $referenciaId)->value('tipo_comprobante') ?: 'E32',
            DgiiComprobanteEcf::REF_PAGO_TALENTO => PagoRegistroTalento::where('id', (int) $referenciaId)->value('tipo_comprobante') ?: 'E32',
            DgiiComprobanteEcf::REF_PAGO_ENVIO => PagoEnvioIntercambio::where('id', (int) $referenciaId)->value('tipo_comprobante') ?: 'E32',
            DgiiComprobanteEcf::REF_SOLICITUD_TRANSPORTE => SolicitudTransporte::where('id', (int) $referenciaId)->value('tipo_comprobante') ?: 'E32',
            default => 'E32',
        };

        $tipoNum = DgiiSecuenciaEncf::normalizarTipoEcf($tipoComp);
        $hoy = now()->toDateString();

        return DgiiSecuenciaEncf::query()
            ->where('ambiente', $ambiente)
            ->where('tipo_ecf', $tipoNum)
            ->where('activo', true)
            ->where(function ($q) use ($hoy) {
                $q->whereNull('fecha_vencimiento')->orWhereDate('fecha_vencimiento', '>=', $hoy);
            })
            ->whereColumn('secuencia_actual', '<', 'hasta')
            ->exists();
    }

    /**
     * Almacena XML firmado completo y RFCE (si aplica) en el disco privado configurado.
     *
     * @return array{0: string, 1: ?string}
     */
    private function guardarXmlEnDisco(string $ambiente, array $paquete): array
    {
        $disk = Storage::disk((string) config('dgii.xml_storage_disk', 'local'));
        $xmlPath = "dgii/xml/{$ambiente}/{$paquete['file_name']}";
        $disk->put($xmlPath, $paquete['xml_ecf']);

        $xmlRfcePath = null;
        if (!empty($paquete['es_rfce']) && !empty($paquete['xml_rfce'])) {
            $xmlRfcePath = "dgii/rfce/{$ambiente}/{$paquete['file_name']}";
            $disk->put($xmlRfcePath, $paquete['xml_rfce']);
        }

        return [$xmlPath, $xmlRfcePath];
    }

    private function formatearMensajesDgii(array $mensajes): string
    {
        $partes = [];
        foreach ($mensajes as $m) {
            if (is_array($m)) {
                $cod = $m['codigo'] ?? '';
                $val = $m['valor'] ?? '';
                $partes[] = trim(($cod !== '' ? "[{$cod}] " : '') . $val);
            } elseif (is_string($m) && $m !== '') {
                $partes[] = $m;
            }
        }

        return implode(' | ', array_filter($partes));
    }
}

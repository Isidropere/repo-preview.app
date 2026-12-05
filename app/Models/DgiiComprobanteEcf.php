<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Registro fiscal de un Comprobante Fiscal Electrónico (e-CF) emitido y su estado ante la DGII.
 */
class DgiiComprobanteEcf extends Model
{
    protected $table = 'dgii_comprobantes_ecf';

    protected $fillable = [
        'ambiente',
        'referencia_tipo',
        'referencia_id',
        'encf',
        'tipo_ecf',
        'ncf_modificado',
        'rnc_emisor',
        'rnc_receptor',
        'razon_social_receptor',
        'monto_total',
        'total_itbis',
        'codigo_seguridad',
        'fecha_emision',
        'fecha_firma',
        'fecha_vencimiento_secuencia',
        'track_id',
        'estado_dgii',
        'secuencia_utilizada',
        'es_rfce',
        'contingencia',
        'motivo_contingencia',
        'url_qr',
        'xml_path',
        'xml_rfce_path',
        'dgii_response_json',
        'intentos',
        'ultimo_error',
    ];

    protected $casts = [
        'monto_total'                 => 'decimal:2',
        'total_itbis'                 => 'decimal:2',
        'fecha_emision'               => 'date',
        'fecha_firma'                 => 'datetime',
        'fecha_vencimiento_secuencia' => 'date',
        'secuencia_utilizada'         => 'boolean',
        'es_rfce'                     => 'boolean',
        'contingencia'                => 'boolean',
        'dgii_response_json'          => 'array',
        'intentos'                    => 'integer',
    ];

    public const ESTADO_PENDIENTE            = 'pendiente_envio';
    public const ESTADO_EN_PROCESO           = 'en_proceso';
    public const ESTADO_ACEPTADO             = 'aceptado';
    public const ESTADO_ACEPTADO_CONDICIONAL = 'aceptado_condicional';
    public const ESTADO_RECHAZADO            = 'rechazado';
    public const ESTADO_CONTINGENCIA         = 'contingencia';
    public const ESTADO_ANULADO              = 'anulado';
    public const ESTADO_ERROR_TECNICO        = 'error_tecnico';

    public const REF_PAGO_COMPRA          = 'pago_compra';
    public const REF_PAGO_TALENTO         = 'pago_registro_talento';
    public const REF_PAGO_ENVIO           = 'pago_envio_intercambio';
    public const REF_SOLICITUD_TRANSPORTE = 'solicitud_transporte';
    public const REF_NOTA_CREDITO         = 'nota_credito';
    public const REF_MANUAL               = 'manual';

    /**
     * Traduce el código numérico o texto retornado por la DGII al estado interno normalizado.
     *
     * Códigos oficiales DGII:
     *   0 = No encontrado, 1 = Aceptado, 2 = Rechazado, 3 = En Proceso, 4 = Aceptado Condicional
     */
    public static function mapearCodigoDgiiAEstado(?int $codigo, ?string $estadoTexto = null): string
    {
        if ($codigo !== null) {
            return match ($codigo) {
                1       => self::ESTADO_ACEPTADO,
                4       => self::ESTADO_ACEPTADO_CONDICIONAL,
                2       => self::ESTADO_RECHAZADO,
                3       => self::ESTADO_EN_PROCESO,
                default => self::ESTADO_PENDIENTE,
            };
        }

        $txt = mb_strtolower(trim((string) $estadoTexto), 'UTF-8');

        return match (true) {
            str_contains($txt, 'condicional') => self::ESTADO_ACEPTADO_CONDICIONAL,
            str_contains($txt, 'aceptado')    => self::ESTADO_ACEPTADO,
            str_contains($txt, 'rechazado')   => self::ESTADO_RECHAZADO,
            str_contains($txt, 'proceso')     => self::ESTADO_EN_PROCESO,
            default                           => self::ESTADO_PENDIENTE,
        };
    }

    /**
     * Indica si el comprobante tiene validez tributaria aceptada por la DGII.
     */
    public function esValidoFiscalmente(): bool
    {
        return in_array($this->estado_dgii, [
            self::ESTADO_ACEPTADO,
            self::ESTADO_ACEPTADO_CONDICIONAL,
        ], true);
    }
}

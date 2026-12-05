<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DgiiRecepcionEcf extends Model
{
    protected $table = 'dgii_recepciones_ecf';

    public const TIPO_ECF = 'ecf';
    public const TIPO_ACECF = 'acecf';

    public const ACUSE_RECIBIDO = 0;
    public const ACUSE_NO_RECIBIDO = 1;

    public const MOTIVO_ERROR_ESPECIFICACION = 1;
    public const MOTIVO_ERROR_FIRMA = 2;
    public const MOTIVO_ENVIO_DUPLICADO = 3;
    public const MOTIVO_RNC_NO_CORRESPONDE = 4;

    public const APROBACION_ACEPTADO = 1;
    public const APROBACION_RECHAZADO = 2;

    protected $fillable = [
        'tipo_mensaje',
        'rnc_emisor',
        'rnc_comprador',
        'encf',
        'tipo_ecf',
        'monto_total',
        'fecha_emision',
        'estado_acuse',
        'codigo_motivo_no_recibido',
        'estado_aprobacion',
        'detalle_motivo_rechazo',
        'xml_recibido_path',
        'xml_arecf_path',
        'xml_acecf_path',
        'ip_origen',
    ];

    protected $casts = [
        'monto_total'               => 'decimal:2',
        'estado_acuse'              => 'integer',
        'codigo_motivo_no_recibido' => 'integer',
        'estado_aprobacion'         => 'integer',
    ];
}

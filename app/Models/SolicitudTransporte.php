<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SolicitudTransporte extends Model
{
    use HasFactory;

    protected $table = 'solicitudes_transporte';

    protected $fillable = [
        'id_usuario',
        'tipo_servicio',
        'nombre',
        'apellido',
        'cedula',
        'direccion',
        'telefono',
        'correo',
        'fecha_servicio',
        'ubicacion_geologica',
        'punto_recogida',
        'piso_origen',
        'punto_entrega',
        'piso_destino',
        'distancia_km',
        'precio_estimado_total',
        'subtotal_estimado',
        'itbis_pct',
        'impuestos_estimados',
        'dimensiones_carga',
        'estado',
        'camion_tamano',
        'cantidad_personas',
        'distancia_base_a_origen',
        'cantidad_productos_transporte',
        'peso_carga',
        'tipo_comprobante',
        'rnc_cliente',
        'razon_social',
        'ncf',
        'ncf_emitido_at',
    ];

    protected $casts = [
        'fecha_servicio'        => 'date',
        'precio_estimado_total' => 'decimal:2',
        'subtotal_estimado'     => 'decimal:2',
        'itbis_pct'             => 'decimal:2',
        'impuestos_estimados'   => 'decimal:2',
        'ncf_emitido_at'        => 'datetime',
    ];

    /**
     * Relación con los artículos seleccionados en esta solicitud
     */
    public function articulos()
    {
        return $this->belongsToMany(TransporteArticulo::class, 'solicitud_transporte_articulo', 'solicitud_transporte_id', 'articulo_id')
                    ->withPivot('cantidad', 'dimensiones', 'peso', 'precio_unitario', 'subtotal')
                    ->withTimestamps();
    }

    /**
     * Relación opcional con el usuario
     */
    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

}

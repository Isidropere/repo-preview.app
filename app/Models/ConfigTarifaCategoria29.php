<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConfigTarifaCategoria29 extends Model
{
    protected $table = 'config_tarifa_categoria29';

    protected $fillable = [
        'monto_registro',
        'descuento_venta_masiva',
        'cantidad_minima_descuento',
    ];

    protected $casts = [
        'monto_registro'            => 'decimal:2',
        'descuento_venta_masiva'    => 'decimal:2',
        'cantidad_minima_descuento' => 'integer',
    ];

    /**
     * Retorna el único registro o un objeto con defaults si la tabla está vacía.
     */
    public static function vigente(): self
    {
        return cache()->remember('config_tarifa_cat29', 3600, function () {
            return static::first() ?? new static([
                'monto_registro'            => 0,
                'descuento_venta_masiva'    => 0,
                'cantidad_minima_descuento' => 1,
            ]);
        });
    }

    /**
     * Calcula el desglose fiscal (subtotal + ITBIS) para publicar o recargar derechos en Cat. 29.
     *
     * @return array{tarifa_unitaria: float, cantidad: int, subtotal: float, itbis_pct: float, impuestos: float, total: float}
     */
    public function calcularDesglosePublicacion(int $cantidad = 1): array
    {
        $cantidadSegura = max(1, $cantidad);
        $tarifaUnitaria = max(0.0, round((float) $this->monto_registro, 2));
        $tasas = \App\Services\CheckoutService::obtenerTasasImpuestos();
        $itbisPct = max(0.0, (float) ($tasas['itbis'] ?? 18.00));

        $subtotal = round($tarifaUnitaria * $cantidadSegura, 2);
        $impuestos = $subtotal > 0 ? round($subtotal * ($itbisPct / 100), 2) : 0.00;
        $total = round($subtotal + $impuestos, 2);

        return [
            'tarifa_unitaria' => $tarifaUnitaria,
            'cantidad'        => $cantidadSegura,
            'subtotal'        => $subtotal,
            'itbis_pct'       => $itbisPct,
            'impuestos'       => $impuestos,
            'total'           => $total,
        ];
    }
}

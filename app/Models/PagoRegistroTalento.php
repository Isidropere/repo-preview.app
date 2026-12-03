<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PagoRegistroTalento extends Model
{
    protected $table = 'pagos_registro_talento';

    protected $fillable = [
        'id_item',
        'id_user',
        'transaction_id',
        'monto_pagado',
        'subtotal',
        'impuestos',
        'itbis_pct',
        'tipo_comprobante',
        'rnc_cliente',
        'razon_social',
        'ncf',
        'ncf_emitido_at',
        'estatus',
        'notas',
    ];

    protected $casts = [
        'monto_pagado'   => 'decimal:2',
        'subtotal'       => 'decimal:2',
        'impuestos'      => 'decimal:2',
        'itbis_pct'      => 'decimal:2',
        'ncf_emitido_at' => 'datetime',
    ];

    public function getTipoComprobanteLabelAttribute(): string
    {
        return ($this->tipo_comprobante ?? 'E32') === 'E31'
            ? 'Crédito Fiscal (E31)'
            : 'Consumidor Final (E32)';
    }

    public function getEtiquetaImpuestoAttribute(): string
    {
        $pct = (float) ($this->itbis_pct ?? 18.00);
        $fmt = fmod($pct, 1.0) === 0.0 ? number_format($pct, 0) : number_format($pct, 2);

        return "ITBIS ({$fmt}%)";
    }

    /**
     * Persiste temporalmente en DB (+ cache) la preferencia fiscal DGII (E31/E32) de un ítem
     * antes de enviarlo a la pasarela externa AZUL, evitando pérdida por caché o sesión entre tabs.
     */
    public static function guardarBorradorFiscalItem(int $itemId, int $userId, array $datosFiscales): void
    {
        $payload = \App\Services\CheckoutService::normalizarDatosFiscales(
            $datosFiscales['tipo_comprobante'] ?? 'E32',
            $datosFiscales['rnc_cliente'] ?? null,
            $datosFiscales['razon_social'] ?? null,
        );

        \Illuminate\Support\Facades\Cache::put("talento_fiscal_item_{$itemId}", $payload, now()->addHours(2));

        \Illuminate\Support\Facades\DB::table('logs_pagos')->insert([
            'id_user'          => $userId,
            'custom_order_id'  => "TAL-FISCAL-{$itemId}",
            'provider'         => 'talento_fiscal_draft',
            'transaction_type' => 'talento_fiscal_draft',
            'amount'           => 0,
            'request_payload'  => json_encode($payload),
            'response_payload' => json_encode([]),
            'is_success'       => true,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }

    /**
     * Recupera el borrador fiscal DGII (E31/E32) de un ítem desde caché o logs_pagos.
     */
    public static function obtenerBorradorFiscalItem(int $itemId): ?array
    {
        $cached = \Illuminate\Support\Facades\Cache::get("talento_fiscal_item_{$itemId}");
        if (is_array($cached) && !empty($cached['tipo_comprobante'])) {
            return $cached;
        }

        $draft = \Illuminate\Support\Facades\DB::table('logs_pagos')
            ->where('custom_order_id', "TAL-FISCAL-{$itemId}")
            ->where('transaction_type', 'talento_fiscal_draft')
            ->orderByDesc('id')
            ->first();

        if ($draft && !empty($draft->request_payload)) {
            $decoded = json_decode($draft->request_payload, true);
            if (is_array($decoded) && !empty($decoded['tipo_comprobante'])) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Resuelve un PagoRegistroTalento a partir del ID virtual 'TAL-{id_item}-{id}'.
     */
    public static function findFromVirtualOrderId(string $orderId, ?int $userId = null): ?self
    {
        if (!str_starts_with($orderId, 'TAL-')) {
            return null;
        }

        $parts = explode('-', $orderId);
        $talentoId = $parts[2] ?? null;
        if (!$talentoId || !is_numeric($talentoId)) {
            return null;
        }

        $query = static::with(['item.categoria', 'item.usuario', 'user'])
            ->where('id', (int) $talentoId);

        if ($userId !== null) {
            $query->where('id_user', $userId);
        }

        return $query->first();
    }

    /**
     * Convierte este pago de publicación/recarga de talento en una instancia virtual de PagoCompra
     * para reutilizar vistas de factura PDF, correo fiscal, admin e historial sin duplicar mapeos.
     */
    public function toVirtualPagoCompra(bool $withAzulLog = true): PagoCompra
    {
        $total = (float) $this->monto_pagado;
        $impuestos = (float) ($this->impuestos ?? 0);
        $subtotal = (float) ($this->subtotal ?? 0);
        if ($subtotal <= 0 && $total > 0) {
            $subtotal = round(max(0, $total - $impuestos), 2);
        }

        $virtualPago = new PagoCompra();
        $virtualPago->id_pago_compra = 'TAL-' . $this->id_item . '-' . $this->id;
        $virtualPago->estatus = $this->estatus ?: 'aprobado';
        $virtualPago->total = $total;
        $virtualPago->impuestos = $impuestos;
        $virtualPago->costo_envio = 0.00;
        $virtualPago->tipo_comprobante = $this->tipo_comprobante ?: 'E32';
        $virtualPago->rnc_cliente = $this->rnc_cliente;
        $virtualPago->razon_social = $this->razon_social;
        $virtualPago->ncf = $this->ncf;
        $virtualPago->ncf_emitido_at = $this->ncf_emitido_at;
        $virtualPago->fecha = $this->created_at;
        $virtualPago->transaction_id = $this->transaction_id;
        $virtualPago->is_talent_registration = true;
        $virtualPago->talent_name = $this->item?->item ?? 'Talento-Servicio';
        $virtualPago->talent_id = $this->id_item;
        $virtualPago->user = $this->user;

        $carrito = new Carrito();
        $carrito->setRelation('usuario', $this->user);
        $virtualPago->setRelation('carrito', $carrito);

        $pagoItem = new PagoItem();
        $pagoItem->id_item = $this->id_item;
        $pagoItem->nombre_item = 'Publicación de Talento-Servicio: ' . ($this->item?->item ?? 'Talento');
        $pagoItem->cantidad = 1;
        $pagoItem->precio_unitario = $subtotal;
        $pagoItem->subtotal = $subtotal;
        if ($this->item) {
            $pagoItem->setRelation('item', $this->item);
        }
        $virtualPago->setRelation('pagoItems', collect([$pagoItem]));
        $virtualPago->setRelation('trazabilidad', collect());

        $tarjeta = new TarjetaPago();
        $tarjeta->nombre_titular = $this->user?->nombres ?? 'Cliente';
        $tarjeta->tipo_tarjeta = 'Tarjeta';
        $tarjeta->last4 = 'AZUL';

        $authCode = null;
        if (!empty($this->notas) && preg_match('/Código Autorización:\s*([A-Za-z0-9]+)/i', $this->notas, $matches)) {
            $authCode = $matches[1];
        }

        if ($withAzulLog) {
            $log = \Illuminate\Support\Facades\DB::table('logs_pagos')
                ->where('transaction_type', 'talento_approved')
                ->where('is_success', true)
                ->where(function ($q) {
                    $q->where('custom_order_id', 'like', 'TAL-' . $this->id_item . '-%')
                        ->orWhere('custom_order_id', 'like', '%' . $this->transaction_id . '%')
                        ->orWhere('response_payload', 'like', '%' . $this->transaction_id . '%');
                })
                ->first();

            if ($log && !empty($log->response_payload)) {
                $payload = json_decode($log->response_payload, true);
                if (is_array($payload)) {
                    $virtualPago->azul_response_data = $payload;
                    $virtualPago->id_tarjeta = 'REDIRECT_AZUL';
                    $virtualPago->autorizacion_pago = $payload['AuthorizationCode'] ?? $authCode;
                    $cardNum = $payload['CardNumber'] ?? '';
                    if ($cardNum) {
                        $tarjeta->last4 = substr($cardNum, -4);
                    }
                    if (!empty($payload['DataVaultBrand'])) {
                        $tarjeta->tipo_tarjeta = $payload['DataVaultBrand'];
                    }
                }
            }
        }

        if (empty($virtualPago->azul_response_data) && $authCode) {
            $virtualPago->azul_response_data = [
                'CardNumber'        => 'xxxx-xxxx-xxxx-xxxx',
                'DataVaultBrand'    => 'Tarjeta',
                'AuthorizationCode' => $authCode,
                'RRN'               => $this->transaction_id,
            ];
            $virtualPago->id_tarjeta = 'REDIRECT_AZUL';
            $virtualPago->autorizacion_pago = $authCode;
        }

        $virtualPago->setRelation('tarjeta', $tarjeta);

        $proveedor = new ProveedorPago();
        $proveedor->proveedor = 'AZUL';
        $virtualPago->setRelation('proveedorPago', $proveedor);

        return $virtualPago;
    }

    public function item()
    {
        return $this->belongsTo(Item::class, 'id_item', 'id_item');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'id_user');
    }
}

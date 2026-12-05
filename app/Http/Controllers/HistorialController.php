<?php

namespace App\Http\Controllers;

use App\Models\ItemIntencionCompra;
use App\Models\Negociacion;
use App\Models\PagoCompra;
use Illuminate\Http\Request;

class HistorialController extends Controller
{
    public function __construct(
        private \App\Services\DevolucionService $devolucionService
    ) {}

    public function index(Request $request)
    {
        $userId = auth()->id();

        $compras = PagoCompra::whereHas('carrito', fn($q) => $q->where('id_user', $userId))
            ->with(['trazabilidad', 'tarjeta', 'pagoItems.item.imagenes', 'carrito.itemsIntencionCompra'])
            ->get();

        $compraCompletada = null;
        if ($orderId = session('order_completed_id')) {
            if (str_starts_with($orderId, 'TAL-')) {
                $compraCompletada = $this->obtenerCompraVirtualTalento($orderId, $userId);
            } elseif (str_starts_with($orderId, 'ENV-')) {
                $compraCompletada = $this->obtenerCompraVirtualEnvio($orderId, $userId);
            } else {
                $compraCompletada = PagoCompra::where('id_pago_compra', $orderId)
                    ->whereHas('carrito', fn($q) => $q->where('id_user', $userId))
                    ->with([
                        'pagoItems.item.imagenes',
                        'carrito.usuario',
                        'direccion.provincia',
                        'direccion.municipio',
                        'tarjeta',
                        'proveedorPago'
                    ])->first();
            }
        }

        $talentoCol = \App\Models\PagoRegistroTalento::where('id_user', $userId)
            ->where('estatus', 'aprobado')
            ->with(['item.imagenes', 'item.categoria', 'user'])
            ->get();

        $mappedTalentos = $talentoCol->map(fn(\App\Models\PagoRegistroTalento $talento) => $talento->toVirtualPagoCompra(true));

        $enviosCol = \App\Models\PagoEnvioIntercambio::where('id_user', $userId)
            ->whereIn('estado', ['pagado', 'pagado_pull'])
            ->with(['negociacion.item.imagenes', 'usuario', 'tarjeta'])
            ->get();

        $mappedEnvios = $enviosCol->map(function ($envio) {
            $virtualPago = new PagoCompra();
            $virtualPago->id_pago_compra = 'ENV-' . $envio->id;
            $virtualPago->estatus = 'aprobado';
            $virtualPago->total = (float) $envio->monto;
            $virtualPago->fecha = $envio->created_at;
            $virtualPago->is_delivery_payment = true;
            $virtualPago->delivery_negociacion_id = $envio->id_negociacion;
            $virtualPago->user = $envio->usuario;

            $carrito = new \App\Models\Carrito();
            $carrito->setRelation('usuario', $envio->usuario);
            $virtualPago->setRelation('carrito', $carrito);

            $impuestosEnvio = (float) ($envio->impuestos ?? 0);
            $baseEnvio = round((float) $envio->monto - $impuestosEnvio, 2);

            $pagoItem = new \App\Models\PagoItem();
            $pagoItem->nombre_item = 'Costo de Envío Intercambio #' . $envio->id_negociacion . ': ' . ($envio->negociacion?->item?->item ?? 'Artículo');
            $pagoItem->cantidad = 1;
            $pagoItem->precio_unitario = $baseEnvio;
            $pagoItem->descuento = 0;
            $pagoItem->subtotal = $baseEnvio;
            if ($envio->negociacion?->item) {
                $pagoItem->setRelation('item', $envio->negociacion->item);
            }
            $virtualPago->setRelation('pagoItems', collect([$pagoItem]));
            $virtualPago->setRelation('trazabilidad', collect());

            $virtualPago->impuestos = $impuestosEnvio;
            $virtualPago->costo_envio = $baseEnvio;

            // Tarjeta / Azul response
            if ($envio->estado === 'pagado_pull') {
                $virtualPago->autorizacion_pago = 'PULL';
                $virtualPago->transaction_id = 'PULL_' . $envio->id_pago_registro_talento;
            } else {
                $virtualPago->autorizacion_pago = $envio->approval_code;
                $virtualPago->transaction_id = $envio->transaction_id;

                $azulResponse = $envio->azul_response;
                if ($azulResponse) {
                    $virtualPago->azul_response_data = $azulResponse;
                    $tarjeta = new \App\Models\TarjetaPago();
                    $tarjeta->tipo_tarjeta = $azulResponse['DataVaultBrand'] ?? $azulResponse['Brand'] ?? 'Tarjeta';
                    $tarjeta->last4 = isset($azulResponse['CardNumber']) ? substr($azulResponse['CardNumber'], -4) : 'xxxx';
                    $tarjeta->nombre_titular = $envio->usuario->nombres ?? 'Cliente';
                    $virtualPago->setRelation('tarjeta', $tarjeta);
                } else if ($envio->tarjeta) {
                    $virtualPago->setRelation('tarjeta', $envio->tarjeta);
                }
            }

            $proveedor = new \App\Models\ProveedorPago();
            $proveedor->proveedor = $envio->estado === 'pagado_pull' ? 'PULL_POINTS' : 'AZUL';
            $virtualPago->setRelation('proveedorPago', $proveedor);

            return $virtualPago;
        });

        $compras = $compras->concat($mappedTalentos)->concat($mappedEnvios)->sortByDesc(function ($item) {
            return $item->fecha ? $item->fecha->timestamp : 0;
        });

        $ventas = ItemIntencionCompra::whereHas('item', fn($q) => $q->where('id_user', $userId))
            ->with([
                'item.imagenes',
                'item.usuario',
                'carrito.pagosCompra.trazabilidad',
                'carrito.usuario',
            ])
            ->orderByDesc('id_item_intencion_compra')
            ->get();

        $negociaciones = Negociacion::where('usuario_emisor_id', $userId)
            ->orWhere('usuario_receptor_id', $userId)
            ->with([
                'item.imagenes',
                'usuario',
                'usuarioReceptor',
                'pagoEnvios' => fn($q) => $q->where('id_user', $userId)->with('tarjeta')
            ])
            ->orderByDesc('id_negociacion')
            ->get();

        $motivos = \App\Models\MotivoDevolucion::where('activo', true)->get();

        return view('historial.historial', compact('compras', 'ventas', 'negociaciones', 'motivos', 'compraCompletada'));
    }

    public function procesarDevolucion(Request $request, $id)
    {
        try {
            $userId = auth()->id();
            $resultado = $this->devolucionService->procesarDevolucion(
                $id, 
                $userId, 
                $request->input('id_motivo_devolucion'), 
                $request->input('comentario_devolucion')
            );

            if ($resultado['success']) {
                return back()->with('success', $resultado['message']);
            }

            return back()->with('error', 'Ocurrió un error inesperado al procesar la devolución.');
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function procesarDevolucionApi(Request $request, $id)
    {
        try {
            $userId = auth()->id();
            $resultado = $this->devolucionService->procesarDevolucion(
                $id, 
                $userId, 
                $request->input('id_motivo_devolucion'), 
                $request->input('comentario_devolucion')
            );

            return response()->json([
                'success' => true,
                'message' => $resultado['message'] ?? 'Devolución procesada exitosamente.'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 400);
        }
    }

    public function descargarFactura($id)
    {
        $userId = auth()->id();
        if (str_starts_with($id, 'TAL-')) {
            $compra = $this->obtenerCompraVirtualTalento($id, $userId);
            if (!$compra) {
                abort(404);
            }
        } elseif (str_starts_with($id, 'ENV-')) {
            $compra = $this->obtenerCompraVirtualEnvio($id, $userId);
            if (!$compra) {
                abort(404);
            }
        } else {
            $compra = PagoCompra::where('id_pago_compra', $id)
                ->whereHas('carrito', fn($q) => $q->where('id_user', $userId))
                ->with([
                    'pagoItems.item.categoria',
                    'carrito.usuario',
                    'direccion.provincia',
                    'direccion.municipio',
                    'tarjeta',
                    'proveedorPago'
                ])->firstOrFail();
        }

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('historial.factura_pdf', compact('compra'));
        
        return $pdf->download("factura-compra-{$id}.pdf");
    }

    private function obtenerCompraVirtualTalento(string $orderId, int $userId): ?PagoCompra
    {
        $talento = \App\Models\PagoRegistroTalento::findFromVirtualOrderId($orderId, $userId);
        return $talento?->toVirtualPagoCompra(true);
    }

    private function obtenerCompraVirtualEnvio(string $orderId, int $userId): ?PagoCompra
    {
        $parts = explode('-', $orderId);
        $envioId = $parts[1] ?? null;
        if (!$envioId) return null;

        $envio = \App\Models\PagoEnvioIntercambio::where('id', $envioId)
            ->where('id_user', $userId)
            ->with(['negociacion.item.imagenes', 'usuario', 'tarjeta'])
            ->first();

        if (!$envio) return null;

        $virtualPago = new PagoCompra();
        $virtualPago->id_pago_compra = $orderId;
        $virtualPago->estatus = 'aprobado';
        $virtualPago->total = (float) $envio->monto;
        $virtualPago->tipo_comprobante = $envio->tipo_comprobante ?: 'E32';
        $virtualPago->rnc_cliente = $envio->rnc_cliente;
        $virtualPago->razon_social = $envio->razon_social;
        $virtualPago->ncf = $envio->ncf;
        $virtualPago->ncf_emitido_at = $envio->ncf_emitido_at;
        $virtualPago->fecha = $envio->created_at;
        $virtualPago->is_delivery_payment = true;
        $virtualPago->delivery_negociacion_id = $envio->id_negociacion;
        $virtualPago->user = $envio->usuario;

        $carrito = new \App\Models\Carrito();
        $carrito->id_user = $userId;
        $carrito->setRelation('usuario', $envio->usuario);
        $virtualPago->setRelation('carrito', $carrito);

        $impuestosEnvio = (float) ($envio->impuestos ?? 0);
        $baseEnvio = round((float) $envio->monto - $impuestosEnvio, 2);

        $pagoItem = new \App\Models\PagoItem();
        $pagoItem->nombre_item = 'Costo de Envío Intercambio #' . $envio->id_negociacion . ': ' . ($envio->negociacion?->item?->item ?? 'Artículo');
        $pagoItem->cantidad = 1;
        $pagoItem->precio_unitario = $baseEnvio;
        $pagoItem->descuento = 0;
        $pagoItem->subtotal = $baseEnvio;
        if ($envio->negociacion?->item) {
            $pagoItem->setRelation('item', $envio->negociacion->item);
        }
        $virtualPago->setRelation('pagoItems', collect([$pagoItem]));
        $virtualPago->setRelation('trazabilidad', collect());

        $virtualPago->impuestos = $impuestosEnvio;
        $virtualPago->costo_envio = 0.00;

        // Tarjeta / Azul response
        if ($envio->estado === 'pagado_pull') {
            $virtualPago->autorizacion_pago = 'PULL';
            $virtualPago->transaction_id = 'PULL_' . $envio->id_pago_registro_talento;
        } else {
            $virtualPago->autorizacion_pago = $envio->approval_code;
            $virtualPago->transaction_id = $envio->transaction_id;

            $azulResponse = $envio->azul_response;
            if ($azulResponse) {
                $virtualPago->azul_response_data = $azulResponse;
                $tarjeta = new \App\Models\TarjetaPago();
                $tarjeta->tipo_tarjeta = $azulResponse['DataVaultBrand'] ?? $azulResponse['Brand'] ?? 'Tarjeta';
                $tarjeta->last4 = isset($azulResponse['CardNumber']) ? substr($azulResponse['CardNumber'], -4) : 'xxxx';
                $tarjeta->nombre_titular = $envio->usuario->nombres ?? 'Cliente';
                $virtualPago->setRelation('tarjeta', $tarjeta);
            } else if ($envio->tarjeta) {
                $virtualPago->setRelation('tarjeta', $envio->tarjeta);
            }
        }

        $proveedor = new \App\Models\ProveedorPago();
        $proveedor->proveedor = $envio->estado === 'pagado_pull' ? 'PULL_POINTS' : 'AZUL';
        $virtualPago->setRelation('proveedorPago', $proveedor);

        return $virtualPago;
    }
}

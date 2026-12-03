<?php

namespace App\Services;

use App\Events\NuevaNotificacion;
use App\Models\Carrito;
use App\Models\Inventario;
use App\Models\Item;
use App\Models\ItemIntencionCompra;
use App\Models\Message;
use App\Models\SolicitudServicio;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SolicitudServicioService
{
    /**
     * Crea solicitudes para cada item seleccionado del carrito servicio.
     */
    public function crearDesdeCarrito(int $compradorId, Carrito $carrito): array
    {
        $items = $carrito->itemsIntencionCompra->where('es_seleccionado', true);

        if ($items->isEmpty()) {
            return ['success' => false, 'message' => 'No hay items seleccionados.'];
        }

        $creadas = 0;

        foreach ($items as $itemIntencion) {
            $item = $itemIntencion->item;

            // No permitir auto-compra
            if ($item->id_user === $compradorId) {
                continue;
            }

            // Verificar si ya existe solicitud pendiente para este comprador+item
            $existe = SolicitudServicio::where('id_comprador', $compradorId)
                ->where('id_item', $item->id_item)
                ->where('estado', 'pendiente_aprobacion')
                ->exists();

            if ($existe) {
                continue;
            }

            SolicitudServicio::create([
                'id_comprador'   => $compradorId,
                'id_proveedor'   => $item->id_user,
                'id_item'        => $item->id_item,
                'id_carrito'     => $carrito->id_carrito,
                'cantidad'       => $itemIntencion->cantidad,
                'monto_total'    => 0.00, // No se cobra monto al solicitante
                'estado'         => 'pendiente_aprobacion',
                'fecha_creacion' => now(),
                'fecha_servicio' => $itemIntencion->fecha_servicio,
            ]);

            $creadas++;

            // Notificar al proveedor
            $this->notificar(
                $item->id_user,
                "[Servicio] Nueva solicitud para \"{$item->item}\" (sin cobro en plataforma). Revisa en Mis Ventas de Talentos para aprobar y descontar un derecho de publicación."
            );
        }

        if ($creadas === 0) {
            return ['success' => false, 'message' => 'Ya tienes solicitudes pendientes para estos servicios.'];
        }

        return [
            'success' => true,
            'message' => "Solicitud enviada sin costo en plataforma. El prestador debe aprobarla en Mis Ventas de Talentos. ({$creadas} solicitud(es) creada(s))",
        ];
    }

    /**
     * Proveedor aprueba una solicitud.
     */
    public function aprobar(int $proveedorId, int $solicitudId): array
    {
        $solicitud = SolicitudServicio::find($solicitudId);

        if (!$solicitud) {
            return ['success' => false, 'message' => 'Solicitud no encontrada.'];
        }

        if ($solicitud->id_proveedor != $proveedorId) {
            return ['success' => false, 'message' => 'No autorizado.', 'code' => 403];
        }

        if ($solicitud->estado !== 'pendiente_aprobacion') {
            return ['success' => false, 'message' => 'Esta solicitud ya fue procesada.'];
        }

        $resultado = DB::transaction(function () use ($solicitud) {
            $solLocked = SolicitudServicio::where('id_solicitud', $solicitud->id_solicitud)
                ->lockForUpdate()
                ->first();

            if (!$solLocked || $solLocked->estado !== 'pendiente_aprobacion') {
                return ['success' => false, 'message' => 'Esta solicitud ya fue procesada.'];
            }

            $item = Item::where('id_item', $solLocked->id_item)->lockForUpdate()->first();
            $inventario = Inventario::where('id_item', $solLocked->id_item)->lockForUpdate()->first();

            $nuevaCantidad = null;
            if ($inventario) {
                if ((int) $inventario->cantidad <= 0) {
                    if ($item && (int) $item->estatus !== 0) {
                        $item->update(['estatus' => 0]);
                    }
                    return ['success' => false, 'message' => 'Este servicio ya no tiene publicaciones disponibles restantes.'];
                }

                $nuevaCantidad = max(0, (int) $inventario->cantidad - 1);
                $inventario->update(['cantidad' => $nuevaCantidad]);

                if ($nuevaCantidad <= 0 && $item) {
                    $item->update(['estatus' => 0]);
                }
            } elseif ($item) {
                // Sin inventario múltiple: al procesarse se desactiva la publicación única
                $nuevaCantidad = 0;
                $item->update(['estatus' => 0]);
            }

            $solLocked->update([
                'estado'              => 'aprobada',
                'fecha_actualizacion' => now(),
            ]);

            // Limpiar el item del carrito 'servicio' del solicitante ya que no hay cobro en plataforma
            if ($solLocked->id_carrito) {
                ItemIntencionCompra::where('id_carrito', $solLocked->id_carrito)
                    ->where('id_item', $solLocked->id_item)
                    ->delete();
            }

            return [
                'success'        => true,
                'nueva_cantidad' => $nuevaCantidad,
            ];
        });

        if (!$resultado['success']) {
            return $resultado;
        }

        Cache::forget('home_intercambio');
        Cache::forget('home_venta');

        $itemNombre = $solicitud->item?->item ?? 'servicio';
        $this->notificar(
            $solicitud->id_comprador,
            "[Servicio] Tu solicitud para \"{$itemNombre}\" fue aprobada por el prestador (sin cobro en plataforma)."
        );

        $restantes = $resultado['nueva_cantidad'];
        $msgProveedor = ($restantes !== null && $restantes <= 0)
            ? 'Solicitud aprobada. Se consumió tu último derecho y la publicación fue desactivada.'
            : "Solicitud aprobada. Se descontó 1 derecho de publicación (disponibles: {$restantes}).";

        return [
            'success'        => true,
            'message'        => $msgProveedor,
            'nueva_cantidad' => $restantes,
        ];
    }

    /**
     * Proveedor rechaza una solicitud.
     */
    public function rechazar(int $proveedorId, int $solicitudId): array
    {
        $solicitud = SolicitudServicio::with('item')->find($solicitudId);

        if (!$solicitud) {
            return ['success' => false, 'message' => 'Solicitud no encontrada.'];
        }

        if ($solicitud->id_proveedor != $proveedorId) {
            return ['success' => false, 'message' => 'No autorizado.', 'code' => 403];
        }

        if ($solicitud->estado !== 'pendiente_aprobacion') {
            return ['success' => false, 'message' => 'Esta solicitud ya fue procesada.'];
        }

        $solicitud->update([
            'estado' => 'rechazada',
            'fecha_actualizacion' => now(),
        ]);

        // Eliminar item del carrito del comprador
        ItemIntencionCompra::where('id_carrito', $solicitud->id_carrito)
            ->where('id_item', $solicitud->id_item)
            ->delete();

        $itemNombre = $solicitud->item?->item ?? 'servicio';
        $this->notificar(
            $solicitud->id_comprador,
            "[Servicio] Tu solicitud para \"{$itemNombre}\" fue rechazada por el proveedor."
        );

        return ['success' => true, 'message' => 'Solicitud rechazada.'];
    }

    /**
     * Marca solicitud como pagada tras pago exitoso.
     */
    public function marcarPagada(int $solicitudId): void
    {
        $solicitud = SolicitudServicio::find($solicitudId);
        if (!$solicitud) return;

        $solicitud->update([
            'estado' => 'pagada',
            'fecha_actualizacion' => now(),
        ]);

        $itemNombre = $solicitud->item?->item ?? 'servicio';
        $this->notificar(
            $solicitud->id_proveedor,
            "[Servicio] El comprador completo el pago para \"{$itemNombre}\". Monto: RD$ " . number_format($solicitud->monto_total, 2)
        );
    }

    /**
     * Verifica si un item tiene solicitud aprobada para el comprador.
     */
    public function tieneAprobacion(int $compradorId, int $itemId): bool
    {
        return SolicitudServicio::where('id_comprador', $compradorId)
            ->where('id_item', $itemId)
            ->where('estado', 'aprobada')
            ->exists();
    }

    /**
     * Obtiene la solicitud aprobada para un comprador+item.
     */
    public function obtenerAprobada(int $compradorId, int $itemId): ?SolicitudServicio
    {
        return SolicitudServicio::where('id_comprador', $compradorId)
            ->where('id_item', $itemId)
            ->where('estado', 'aprobada')
            ->first();
    }

    private function notificar(int $userId, string $mensaje): void
    {
        try {
            Message::create([
                'id_emisor'   => null,
                'id_receptor' => $userId,
                'mensaje'     => $mensaje,
                'leido'       => false,
            ]);
            event(new NuevaNotificacion($mensaje, $userId));
        } catch (\Throwable $e) {
            Log::warning('Error al notificar solicitud servicio', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
}

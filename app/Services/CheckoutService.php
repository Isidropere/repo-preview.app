<?php

namespace App\Services;

use App\Models\Carrito;
use App\Models\CompraTrazabilidad;
use App\Models\Direcciones;
use App\Models\PagoCompra;
use App\Models\PagoItem;
use App\Models\TarjetaPago;
use App\Services\PagoService;
use App\Services\SolicitudServicioService;
use App\Services\ERPService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ============================================================
 * CheckoutService — Flujo completo de checkout y pago
 * ============================================================
 *
 * Orquesta todo el proceso de pago:
 * 1. Carga carrito con items seleccionados
 * 2. Valida dirección predeterminada
 * 3. Verifica stock de cada item
 * 4. Calcula monto total (valor × cantidad − descuento)
 * 5. Valida tarjeta del usuario
 * 6. Ejecuta cobro vía PagoService (CardNet/Stripe)
 * 7. Registra PagoCompra, PagoItems, trazabilidad y descuenta inventario
 * 8. Si falla el registro en BD post-cobro, intenta reembolso automático
 *
 * Moneda: RD$ (código ISO 214)
 * ============================================================
 */
class CheckoutService
{
    public function __construct(
        private PagoService $pagoService,
        private SolicitudServicioService $solicitudService,
        private ERPService $erpService,
    ) {}

    /**
     * Ejecuta el flujo completo de checkout.
     *
     * @return array{success: bool, message: string, approval_code: string|null}
     */
    public function procesar(int $userId, string $idTarjeta, ?string $cvv, string $clientIp): array
    {
        // 1. Cargar carrito con items seleccionados
        $carrito = $this->obtenerCarrito($userId);
        $itemsSeleccionados = $carrito->itemsIntencionCompra->where('es_seleccionado', true);

        if ($itemsSeleccionados->isEmpty()) {
            return $this->error('No hay ítems seleccionados para pagar.');
        }

        // 2. Validar que no se compre a sí mismo
        $itemsPropios = $itemsSeleccionados->filter(fn($i) => $i->item->id_user === $userId);
        if ($itemsPropios->isNotEmpty()) {
            return $this->error('No puedes comprar tus propios artículos.');
        }

        // 3. Determinar si es carrito de servicios (no requiere envío)
        $esServicio = $carrito->tipo === 'servicio';

        // 3b. Para servicios: verificar si necesitan solicitud de aprobación
        if ($esServicio) {
            // Solicitudes de servicio no se cobran al solicitante; solo se envían al prestador
            return $this->solicitudService->crearDesdeCarrito($userId, $carrito);
        }

        // 4. Validar dirección predeterminada (solo para productos)
        $direccion = null;
        if (!$esServicio) {
            $direccion = $this->obtenerDireccionPredeterminada($userId);
            if (!$direccion) {
                return $this->error('Debes registrar una dirección de envío antes de realizar un pago. Ve a tu perfil → Direcciones.');
            }
        }

        // 4. Verificar stock (con precios actualizados)
        $errorStock = $this->verificarStock($itemsSeleccionados);
        if ($errorStock) {
            return $this->error($errorStock);
        }

        // 5. Calcular monto total (usa precios actuales del item, no del carrito)
        $montoTotal = $this->calcularTotal($itemsSeleccionados);
        if ($montoTotal <= 0) {
            return $this->error('El monto total no puede ser cero o negativo.');
        }

        $costoEnvio = 0.0;

        // Calcular costo de envío primero (solo para productos físicos), pues su 18% ITBIS forma parte del impuesto total
        if (!$esServicio && $direccion) {
            $dims = self::calcularDimensionesCarrito($itemsSeleccionados);
            $deliveryService = app(\App\Services\DeliveryService::class);
            $pueblo = $direccion->municipio->municipio ?? '';
            $resultadoDelivery = $deliveryService->calcular(
                $pueblo,
                'persona',
                $montoTotal,
                $dims['peso'],
                $dims['alto'],
                $dims['ancho'],
                $dims['profundo']
            );
            
            if (!$resultadoDelivery['success'] && (($resultadoDelivery['error_code'] ?? null) === 'MISSING_DELIVERY_TARIFF' || ($resultadoDelivery['error_code'] ?? null) === 'ZONA_NO_CONTEMPLADA')) {
                return $this->error($resultadoDelivery['message'] ?? 'Actualmente no está contemplado viajar a esa zona del país.');
            }
            
            $costoEnvio = $resultadoDelivery['success'] ? (float) ($resultadoDelivery['costo_envio_total'] ?? 0) : 0.0;
        }

        // Calcular impuestos (ITBIS artículos + ITBIS envío 18% / ISR servicios)
        $totalImpuestos = $this->calcularImpuestos($itemsSeleccionados, $costoEnvio);
        $montoTotal = round($montoTotal + $costoEnvio + $totalImpuestos, 2);

        // 6. Validar tarjeta del usuario
        $tarjeta = $this->obtenerTarjetaUsuario($idTarjeta, $userId);
        if (!$tarjeta) {
            return $this->error('Tarjeta no válida o no pertenece a tu cuenta.');
        }

        // 6. Preparar datos de cobro
        $datosTarjeta = $this->prepararDatosTarjeta($tarjeta, $cvv);
        $opciones = $this->prepararOpciones($carrito, $clientIp);
        $opciones['tax'] = $totalImpuestos;

        // 7. Cobrar
        $resultadoPago = $this->pagoService->cobrarTarjeta($montoTotal, '214', $datosTarjeta, $opciones);

        Log::info('Resultado del cobro', [
            'success' => $resultadoPago['success'],
            'status'  => $resultadoPago['status'] ?? null,
        ]);

        if (!$resultadoPago['success']) {
            Log::error('Pago rechazado', ['error' => $resultadoPago['error']]);
            return $this->error('Pago rechazado: ' . ($resultadoPago['error'] ?? 'Error desconocido'));
        }

        // 8. Registrar en BD (con reembolso automático si falla)
        return $this->registrarCompra(
            $itemsSeleccionados, $carrito, $tarjeta,
            $resultadoPago, $montoTotal, $direccion, $userId,
            $totalImpuestos, $costoEnvio ?? 0
        );
    }

    // ---------------------------------------------------------------
    // Métodos privados — lógica de negocio
    // ---------------------------------------------------------------

    private function obtenerCarrito(int $userId): Carrito
    {
        return Carrito::with(['itemsIntencionCompra.item.inventarios', 'itemsIntencionCompra.item.categoria'])
            ->where('id_user', $userId)
            ->firstOrFail();
    }

    private function obtenerDireccionPredeterminada(int $userId): ?Direcciones
    {
        return Direcciones::with(['municipio', 'provincia'])->where('id_user', $userId)
            ->where('es_predeterminada', 1)
            ->first();
    }

    private function verificarStock(Collection $items): ?string
    {
        foreach ($items as $item) {
            // Verificar que el item siga activo
            if ($item->item->estatus != 1) {
                return "El artículo \"{$item->item->item}\" ya no está disponible.";
            }

            // Servicios (categoría 29) no requieren verificación de stock
            if ((int) ($item->item->id_categoria_item ?? 0) === 29) {
                continue;
            }

            $inventario = $item->item->inventarios;
            if (!$inventario || $inventario->cantidad < $item->cantidad) {
                $disponible = $inventario->cantidad ?? 0;
                return "Stock insuficiente para: {$item->item->item}. Disponible: {$disponible}";
            }
        }
        return null;
    }

    private function calcularTotal(Collection $items): float
    {
        return self::calcularSubtotalArticulos($items);
    }

    private function obtenerTarjetaUsuario(string $idTarjeta, int $userId): ?TarjetaPago
    {
        $tarjeta = TarjetaPago::where('id_tarjeta', $idTarjeta)
            ->where('id_user', $userId)
            ->first();

        if (!$tarjeta) {
            Log::warning('Tarjeta no encontrada o no pertenece al usuario', [
                'id_tarjeta' => $idTarjeta,
                'user_id'    => $userId,
            ]);
        }

        return $tarjeta;
    }

    private function prepararDatosTarjeta(TarjetaPago $tarjeta, ?string $cvv): array
    {
        return $tarjeta->datosDriver($cvv);
    }

    private function prepararOpciones(Carrito $carrito, string $clientIp): array
    {
        $invoiceNumber = substr((string) $carrito->id_carrito, 0, 15);
        return [
            'invoice_number'   => $invoiceNumber,
            'reference_number' => $invoiceNumber,
            'client_ip'        => $clientIp,
        ];
    }

    /**
     * Registra la compra en BD. Si falla, intenta reembolso automático.
     */
    private function registrarCompra(
        Collection $itemsSeleccionados,
        Carrito $carrito,
        TarjetaPago $tarjeta,
        array $resultadoPago,
        float $montoTotal,
        ?Direcciones $direccion,
        int $userId,
        float $totalImpuestos = 0,
        float $costoEnvio = 0,
    ): array {
        try {
            $pagoCompra = DB::transaction(function () use ($itemsSeleccionados, $carrito, $tarjeta, $resultadoPago, $montoTotal, $direccion, $totalImpuestos, $costoEnvio) {
                // Bloqueo pesimista: evita pedidos duplicados por doble submit (ventana de 2 minutos)
                $carritoLocked = Carrito::where('id_carrito', $carrito->id_carrito)->lockForUpdate()->first();
                $yaExiste = PagoCompra::where('id_carrito', $carritoLocked->id_carrito)
                    ->where('estatus', 'aprobado')
                    ->where('fecha', '>=', now()->subMinutes(2))
                    ->exists();
                if ($yaExiste) {
                    throw new \RuntimeException('duplicate_order');
                }

                $pagoCompra = PagoCompra::create([
                    'id_pago_compra'    => Str::uuid()->toString(),
                    'id_carrito'        => $carrito->id_carrito,
                    'estatus'           => 'aprobado',
                    'id_tarjeta'        => $tarjeta->id_tarjeta,
                    'autorizacion_pago' => $resultadoPago['approval_code'] ?? null,
                    'id_proveedor_pago' => 1,
                    'transaction_id'    => $resultadoPago['transaction_id'] ?? null,
                    'total'             => $montoTotal,
                    'impuestos'         => $totalImpuestos,
                    'costo_envio'       => $costoEnvio,
                    'cantidad_items'    => $itemsSeleccionados->count(),
                    'id_direccion'      => $direccion?->id_direccion,
                ]);

                CompraTrazabilidad::create([
                    'id_pago_compra'  => $pagoCompra->id_pago_compra,
                    'estado_anterior' => null,
                    'estado_nuevo'    => 'aprobado',
                    'nota'            => 'Pago procesado correctamente. Autorización: ' . ($resultadoPago['approval_code'] ?? 'N/A') .
                                        ' | Dirección: ' . ($direccion ? "{$direccion->calle}" . ($direccion->N_casa_edificio ? ", #{$direccion->N_casa_edificio}" : "") . ($direccion->municipio?->municipio ? ", {$direccion->municipio->municipio}" : "") . ($direccion->provincia?->provincia ? ", {$direccion->provincia->provincia}" : "") : 'N/A (servicio)'),
                    'id_admin'        => null,
                ]);

                foreach ($itemsSeleccionados as $itemIntencion) {
                    $this->registrarPagoItem($pagoCompra, $itemIntencion);
                }

                // --- AUTOMATIZACIÓN ERP ---
                $this->erpService->procesarVentaAprobada($pagoCompra);

                return $pagoCompra;
            });

            Log::info('Pago completado', ['user_id' => $userId, 'carrito' => $carrito->id_carrito]);

            // Programar emisión automática del Comprobante Fiscal Electrónico (e-CF / RFCE) ante DGII
            app(\App\Services\DGII\DgiiEmissionService::class)->despacharEmisionSiAplica(
                \App\Models\DgiiComprobanteEcf::REF_PAGO_COMPRA,
                $pagoCompra->id_pago_compra
            );

            // Marcar solicitudes de servicio como pagadas (si aplica)
            if ($carrito->tipo === 'servicio') {
                foreach ($itemsSeleccionados as $itemIntencion) {
                    $solicitud = $this->solicitudService->obtenerAprobada($userId, $itemIntencion->item->id_item);
                    if ($solicitud) {
                        $this->solicitudService->marcarPagada($solicitud->id_solicitud);
                    }
                }
            }

            // Enviar recibo por correo al cliente (Requisito AZUL)
            try {
                $user = \App\Models\User::find($userId);
                if ($user && $user->email) {
                    $fecha = now()->format('d/m/Y H:i A');
                    $itemsText = "";
                    foreach ($itemsSeleccionados as $itemSel) {
                        $nombre = $itemSel->item->item ?? 'Artículo';
                        $cant = $itemSel->cantidad;
                        $sub = number_format(self::calcularNetoItem($itemSel), 2);
                        $itemsText .= "- {$nombre} x{$cant}: RD\$ {$sub}\n";
                    }
                    
                    $totalFormatted = number_format($montoTotal, 2);
                    
                    $dirTexto = "N/A (Servicio)";
                    if ($direccion) {
                        $dirTexto = "{$direccion->calle}";
                        if ($direccion->N_casa_edificio) $dirTexto .= ", #{$direccion->N_casa_edificio}";
                        if ($direccion->nombre_municipio !== 'N/A') $dirTexto .= ", {$direccion->nombre_municipio}";
                        if ($direccion->nombre_provincia !== 'N/A') $dirTexto .= ", {$direccion->nombre_provincia}";
                        $dirTexto .= ", República Dominicana";
                    }

                    $subtotalItems = $pagoCompra->total - $pagoCompra->impuestos - $pagoCompra->costo_envio;
                    $costoEnvio = (float) ($pagoCompra->costo_envio ?? 0);
                    $totalImpuestos = (float) ($pagoCompra->impuestos ?? 0);

                    $breakdownText = "Subtotal de la Compra: RD\$ " . number_format($subtotalItems, 2) . "\n";
                    if ($costoEnvio > 0) {
                        $breakdownText .= "Costo de Envío: RD\$ " . number_format($costoEnvio, 2) . "\n";
                    }
                    if ($totalImpuestos > 0) {
                        $breakdownText .= "{$pagoCompra->etiqueta_impuesto}: RD\$ " . number_format($totalImpuestos, 2) . "\n";
                    }

                    $emailContent = "Hola, {$user->nombres} {$user->apellidos}:\n\n" .
                        "¡Gracias por tu compra en Cámbialo RD! A continuación, te presentamos el detalle de tu recibo:\n\n" .
                        "Número de Orden: {$pagoCompra->id_pago_compra}\n" .
                        "Fecha: {$fecha}\n" .
                        "Estatus de Transacción: Aprobado\n" .
                        "Código de Autorización: " . ($resultadoPago['approval_code'] ?? 'N/A') . "\n\n" .
                        "Detalle de la Compra:\n" .
                        $itemsText . "\n" .
                        $breakdownText . "\n" .
                        "Total Procesado: RD\$ {$totalFormatted} (DOP)\n\n" .
                        "Dirección de Entrega: {$dirTexto}\n\n" .
                        "----------------------------------------\n" .
                        "Cámbialo RD\n" .
                        "RNC: 132-96880-8\n" .
                        "Dirección permanente: Napoleón Bonaparte, Manzana T, Edificio 21, Res. Pablo Mella Morales II, Santo Domingo, República Dominicana\n" .
                        "Soporte al Cliente: Teléfono: (829) 963-4839 | Email: cambialord.com@gmail.com\n" .
                        "http://cambialord.com.do\n\n" .
                        "Nota de seguridad: Cámbialo RD no almacena la información completa de tu tarjeta de crédito o débito ni tu CVV. Toda la información de pago es transmitida de forma segura y encriptada (cifrado TLS 1.2) a través del procesador de pagos AZUL.";

                    \Illuminate\Support\Facades\Mail::raw($emailContent, function ($message) use ($user) {
                        $message->to($user->email)
                                ->subject('Recibo de compra - Cámbialo RD');
                    });
                }
            } catch (\Throwable $e) {
                Log::error('Error al enviar el recibo de compra por email', ['error' => $e->getMessage()]);
            }

            return [
                'success' => true,
                'message' => '¡Pago procesado correctamente! Tu pedido está en camino.',
                'order_completed_id' => $pagoCompra->id_pago_compra
            ];

        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'duplicate_order') {
                Log::warning('Pedido duplicado bloqueado', ['user_id' => $userId, 'carrito' => $carrito->id_carrito]);
                return $this->intentarReembolso($resultadoPago, $montoTotal, $userId);
            }
            Log::error('Error post-cobro al guardar en BD', ['error' => $e->getMessage()]);
            return $this->intentarReembolso($resultadoPago, $montoTotal, $userId);
        } catch (\Throwable $e) {
            Log::error('Error post-cobro al guardar en BD', ['error' => $e->getMessage()]);
            return $this->intentarReembolso($resultadoPago, $montoTotal, $userId);
        }
    }

    /**
     * Registra un item del pago, descuenta inventario y limpia el carrito.
     */
    private function registrarPagoItem(PagoCompra $pagoCompra, $itemIntencion): void
    {
        $itemModel  = $itemIntencion->item;
        $inventario = $itemModel->inventarios;

        $imagen    = $itemModel->imagenes()->first();
        $imagenUrl = null;
        if ($imagen) {
            $ruta = trim($imagen->ruta ?? '', '/');
            $directPath = $ruta . '/' . $imagen->nombre;
            // Guardar la ruta que realmente existe en el servidor
            if (file_exists(public_path($directPath))) {
                $imagenUrl = $directPath;
            } elseif (file_exists(public_path('storage/' . $directPath))) {
                $imagenUrl = 'storage/' . $directPath;
            } else {
                $imagenUrl = $directPath;
            }
        }

        $descuentoLinea = self::calcularDescuentoLinea($itemIntencion);

        PagoItem::create([
            'id_pago_compra'  => $pagoCompra->id_pago_compra,
            'id_item'         => $itemModel->id_item,
            'nombre_item'     => $itemModel->item,
            'precio_unitario' => $itemModel->valor,
            'cantidad'        => $itemIntencion->cantidad,
            'descuento'       => $descuentoLinea,
            'subtotal'        => self::calcularNetoItem($itemIntencion),
            'imagen_url'      => $imagenUrl,
        ]);

        // Descontar inventario (solo si existe registro de inventario)
        if ($inventario) {
            $inventario->cantidad -= $itemIntencion->cantidad;
            $inventario->save();
        }

        $itemIntencion->delete();
    }

    /**
     * Intenta reembolso automático tras fallo de BD post-cobro.
     */
    private function intentarReembolso(array $resultadoPago, float $montoTotal, int $userId): array
    {
        $txId         = $resultadoPago['transaction_id'] ?? null;
        $approvalCode = $resultadoPago['approval_code'] ?? 'N/A';

        if (!$txId) {
            Log::critical("COBRO_SIN_TRANSACTION_ID: no se puede reembolsar | approval_code: {$approvalCode} | user_id: {$userId}");
            return $this->error("Tu pago fue procesado pero ocurrió un error al registrarlo. Contacta soporte con tu código: {$approvalCode}");
        }

        try {
            $reembolso = $this->pagoService->reembolsar($txId, $montoTotal);

            if ($reembolso['success'] ?? false) {
                Log::info('Reembolso automático exitoso tras fallo de BD', ['transaction_id' => $txId]);
                return $this->error('Ocurrió un error al registrar tu pago. El cargo fue revertido automáticamente. Intenta de nuevo.');
            }

            Log::critical("REEMBOLSO_FALLIDO_TRAS_ERROR_BD: " . ($reembolso['error'] ?? 'sin detalle') . " | transaction_id: {$txId} | approval_code: {$approvalCode} | user_id: {$userId}");
        } catch (\Throwable $e) {
            Log::critical("EXCEPCION_EN_REEMBOLSO: {$e->getMessage()} | transaction_id: {$txId} | approval_code: {$approvalCode} | user_id: {$userId}");
        }

        return $this->error("Tu pago fue procesado pero ocurrió un error al registrarlo. Contacta soporte con tu código: {$approvalCode}");
    }

    // ---------------------------------------------------------------
    // Helpers de respuesta
    // ---------------------------------------------------------------

    private function exito(string $message): array
    {
        return ['success' => true, 'message' => $message];
    }

    private function error(string $message): array
    {
        return ['success' => false, 'message' => $message];
    }

    /**
     * Obtiene la tasa vigente de ITBIS desde delivery_config (ISR desactivado = 0.00).
     *
     * @return array{itbis: float, isr: float}
     */
    public static function obtenerTasasImpuestos(): array
    {
        $rates = DB::table('delivery_config')
            ->whereIn('clave', ['itbis'])
            ->pluck('porcentaje', 'clave');

        return [
            'itbis' => isset($rates['itbis']) ? (float) $rates['itbis'] : 18.00,
            'isr'   => 0.00,
        ];
    }

    /**
     * Calcula el descuento total de una línea del carrito (descuento unitario × cantidad).
     */
    public static function calcularDescuentoLinea($itemIntencion): float
    {
        $cantidad = max(0, (int) ($itemIntencion->cantidad ?? 0));
        $descuentoUnitario = max(0.0, (float) ($itemIntencion->descuento ?? 0));

        return round($descuentoUnitario * $cantidad, 2);
    }

    /**
     * Calcula el monto neto de una línea del carrito: (valor × cantidad) − (descuento × cantidad).
     */
    public static function calcularNetoItem($itemIntencion): float
    {
        if (!$itemIntencion?->item) {
            return 0.0;
        }

        $valorUnitario = (float) ($itemIntencion->item->valor ?? 0);
        $cantidad = max(0, (int) ($itemIntencion->cantidad ?? 0));
        $subtotalBruto = $valorUnitario * $cantidad;
        $descuentoLinea = self::calcularDescuentoLinea($itemIntencion);

        return max(0.0, round($subtotalBruto - $descuentoLinea, 2));
    }

    /**
     * Calcula el subtotal neto de los artículos seleccionados del carrito.
     */
    public static function calcularSubtotalArticulos(Collection $items): float
    {
        return round((float) $items->sum(fn($i) => self::calcularNetoItem($i)), 2);
    }

    /**
     * Reglas y mensajes de validación para datos de comprobante fiscal DGII (E31/E32).
     */
    public static function reglasValidacionFiscal(): array
    {
        return [
            'rules' => [
                'tipo_comprobante' => 'nullable|in:E31,E32',
                'rnc_cliente'      => [
                    'nullable',
                    'required_if:tipo_comprobante,E31',
                    'string',
                    'max:20',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        if (request()->input('tipo_comprobante') === 'E31') {
                            $digits = preg_replace('/[^0-9]/', '', (string) $value);
                            if (!in_array(strlen($digits), [9, 11], true)) {
                                $fail('El RNC debe tener 9 dígitos o la Cédula 11 dígitos.');
                            }
                        }
                    },
                ],
                'razon_social'     => 'nullable|required_if:tipo_comprobante,E31|string|max:255',
            ],
            'messages' => [
                'rnc_cliente.required_if'  => 'El RNC o Cédula es obligatorio cuando solicitas Crédito Fiscal (E31).',
                'razon_social.required_if' => 'La Razón Social es obligatoria cuando solicitas Crédito Fiscal (E31).',
            ],
        ];
    }

    /**
     * Normaliza y valida la longitud del RNC/Cédula para E31/E32.
     *
     * @return array{tipo_comprobante: string, rnc_cliente: ?string, razon_social: ?string}
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizarDatosFiscales(?string $tipoComprobante, ?string $rncCliente = null, ?string $razonSocial = null): array
    {
        $tipo = in_array($tipoComprobante, ['E31', 'E32'], true) ? $tipoComprobante : 'E32';
        if ($tipo !== 'E31') {
            return [
                'tipo_comprobante' => 'E32',
                'rnc_cliente'      => null,
                'razon_social'     => null,
            ];
        }

        $rncLimpio = preg_replace('/[^0-9]/', '', (string) $rncCliente);
        if (!in_array(strlen($rncLimpio), [9, 11], true)) {
            throw new \InvalidArgumentException('El RNC debe tener 9 dígitos o la Cédula 11 dígitos.');
        }

        $razonLimpia = trim((string) $razonSocial);
        if ($razonLimpia === '') {
            throw new \InvalidArgumentException('La Razón Social es obligatoria cuando solicitas Crédito Fiscal (E31).');
        }

        return [
            'tipo_comprobante' => 'E31',
            'rnc_cliente'      => $rncLimpio,
            'razon_social'     => $razonLimpia,
        ];
    }

    /**
     * Calcula peso y dimensiones máximas agregadas de los ítems seleccionados para DeliveryService.
     *
     * @return array{peso: float, alto: float, ancho: float, profundo: float}
     */
    public static function calcularDimensionesCarrito(Collection $items): array
    {
        $maxPeso = 0.0;
        $maxAlto = 0.0;
        $maxAncho = 0.0;
        $maxProfundo = 0.0;

        foreach ($items as $i) {
            if (!$i->item) {
                continue;
            }
            $cantidad = max(1, (int) ($i->cantidad ?? 1));
            $maxPeso += (float) ($i->item->peso_lbs ?? 0) * $cantidad;
            $maxAlto = max($maxAlto, (float) ($i->item->alto_cm ?? 0) * $cantidad);
            $maxAncho = max($maxAncho, (float) ($i->item->ancho_cm ?? 0));
            $maxProfundo = max($maxProfundo, (float) ($i->item->profundo_cm ?? 0));
        }

        return [
            'peso'     => $maxPeso,
            'alto'     => $maxAlto,
            'ancho'    => $maxAncho,
            'profundo' => $maxProfundo,
        ];
    }

    /**
     * Desglosa los impuestos (ITBIS para productos y envío, ISR para servicios cat. 29).
     *
     * @return array{total: float, itbis: float, itbis_articulos: float, itbis_envio: float, isr: float, itbis_pct: float, isr_pct: float}
     */
    public function desglosarImpuestos(Collection $items, ?array $tasas = null, float $costoEnvio = 0.0): array
    {
        $tasas = $tasas ?? self::obtenerTasasImpuestos();
        $itbisPct = $tasas['itbis'];
        $isrPct = $tasas['isr'];

        $totalItbis = 0.0;
        $totalIsr = 0.0;

        foreach ($items as $i) {
            if (!$i->item) {
                continue;
            }

            $aplicaImpuesto = (bool) ($i->item->categoria?->aplica_impuesto ?? true);
            if (!$aplicaImpuesto) {
                continue;
            }

            $netoItem = self::calcularNetoItem($i);
            if ($netoItem <= 0) {
                continue;
            }

            $isServicio = (int) ($i->item->id_categoria_item ?? 0) === 29;
            if (!$isServicio) {
                $totalItbis += $netoItem * ($itbisPct / 100);
            }
        }

        $itbisArticulos = round($totalItbis, 2);
        $itbisEnvio = $costoEnvio > 0 ? round($costoEnvio * ($itbisPct / 100), 2) : 0.0;
        $itbisRedondeado = round($itbisArticulos + $itbisEnvio, 2);
        $isrRedondeado = round($totalIsr, 2);

        return [
            'total'           => round($itbisRedondeado + $isrRedondeado, 2),
            'itbis'           => $itbisRedondeado,
            'itbis_articulos' => $itbisArticulos,
            'itbis_envio'     => $itbisEnvio,
            'isr'             => $isrRedondeado,
            'itbis_pct'       => $itbisPct,
            'isr_pct'         => $isrPct,
        ];
    }

    public function calcularImpuestos(Collection $items, float $costoEnvio = 0.0): float
    {
        return $this->desglosarImpuestos($items, null, $costoEnvio)['total'];
    }
}

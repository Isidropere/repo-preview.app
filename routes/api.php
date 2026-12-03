<?php

use Illuminate\Support\Facades\Route;
use App\API\DeliveryZonaController;
use App\Http\Controllers\API\AuthApiController;
use App\Http\Controllers\API\ItemApiController;
use App\Http\Controllers\API\CarritoApiController;
use App\Http\Controllers\API\DireccionApiController;
use App\Http\Controllers\API\NegociacionApiController;
use App\Http\Controllers\API\HojaVidaApiController;
use App\Http\Controllers\API\PagoApiController;
use App\Http\Controllers\TarjetaPagoController;
use App\Http\Controllers\API\BilleteraApiController;
use App\Http\Controllers\API\AnalyticsApiController;
use App\Http\Controllers\API\CarruselApiController;

// Analytics event tracking
Route::post('/analytics/track-event', [AnalyticsApiController::class, 'trackEvent']);

// Carrusel de la pantalla de inicio (público)
Route::get('/carrusel', [CarruselApiController::class, 'index']);


/*
|--------------------------------------------------------------------------
| API Routes — CambialóRD Mobile App
|--------------------------------------------------------------------------
|
| Base URL (emulador Android): http://10.0.2.2:8000/api
| Base URL (producción):       https://tudominio.com/api
|
| Auth: Laravel Sanctum (Bearer token)
|
|--------------------------------------------------------------------------
*/

// ── Estado / Health Check ─────────────────────────────────────────────
Route::get('/', function () {
    return response()->json([
        'status'  => 'online',
        'message' => 'API de CambialóRD en funcionamiento',
        'version' => '1.0.0'
    ]);
});

// ── Auth ──────────────────────────────────────────────────────────────
Route::prefix('auth')->group(function () {
    Route::post('/login',    [AuthApiController::class, 'login']);
    Route::post('/register', [AuthApiController::class, 'register']);
    Route::post('/google',   [AuthApiController::class, 'loginGoogle']);
    Route::post('/apple',    [AuthApiController::class, 'loginApple']);
    Route::post('/password/email', [\App\Http\Controllers\Auth\PasswordResetController::class, 'email']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout',             [AuthApiController::class, 'logout']);
        Route::get('/me',                  [AuthApiController::class, 'me']);
        Route::get('/badges',              [AuthApiController::class, 'getBadges']);
        Route::post('/cambiar-contrasena', [AuthApiController::class, 'cambiarContrasena']);
        Route::post('/profile',            [AuthApiController::class, 'updateProfile']);
        Route::post('/adultos/verificar',  [AuthApiController::class, 'verificarCredencialesAdultos']);
        Route::post('/delete_account',     [AuthApiController::class, 'deleteAccount']);
    });
});

// ── Productos (públicos) ───────────────────────────────────────────────
Route::get('/items',          [ItemApiController::class, 'index']);
Route::get('/items/buscar',   [ItemApiController::class, 'buscar']);
Route::get('/items/{id}',     [ItemApiController::class, 'show'])->where('id', '[0-9]+');
Route::get('/categorias',     [ItemApiController::class, 'categorias']);
Route::get('/colors',         [ItemApiController::class, 'colors']);
Route::post('/images', [\App\Http\Controllers\ImageController::class, 'store'])->middleware('auth:sanctum');

// ── Ubicación (públicos) ───────────────────────────────────────────────
Route::get('/ubicacion/provincias',              [DireccionApiController::class, 'provincias']);
Route::get('/ubicacion/municipios/{id_provincia}', [DireccionApiController::class, 'municipios']);

// ── Empleos y Ayuda (públicos) ──────────────────────────────────────────
Route::get('/empleos', function () {
    return response()->json(\App\Models\Empleo::where('activo', true)->orderBy('created_at', 'desc')->get());
});
Route::get('/ayuda/{slug}', function ($slug) {
    $pagina = \App\Models\AyudaPagina::with('pasos')->where('slug', $slug)->first();
    if (!$pagina) {
        return response()->json(['message' => 'Página no encontrada'], 404);
    }
    return response()->json($pagina);
});

// ── Calculo de Envío ────────────────────────────────────────────────────
Route::get('/delivery/calcular', [\App\API\DeliveryZonaController::class, 'calcular']);

// ── Rutas protegidas ──────────────────────────────────────────────────
Route::middleware('auth:sanctum')->group(function () {

    // Carrito
    Route::prefix('carrito')->group(function () {
        Route::get('/',              [CarritoApiController::class, 'index']);
        Route::post('/agregar',      [CarritoApiController::class, 'agregar']);
        Route::delete('/vaciar',     [CarritoApiController::class, 'vaciar']);
        Route::delete('/{id_item}',  [CarritoApiController::class, 'eliminar']);
        Route::put('/{itemIntencionId}/cantidad', [CarritoApiController::class, 'actualizarCantidad']);
        Route::put('/{itemIntencionId}/seleccion', [CarritoApiController::class, 'marcarSeleccionado']);
        
        // Rutas para negociaciones y paquetes en carrito
        Route::get('/getnegociaciones/{itemId}', [\App\Http\Controllers\NegociacionController::class, 'getNegociaciones']);
        Route::post('/savenegociaciones', [\App\Http\Controllers\NegociacionController::class, 'store']);
        Route::get('/items-usuario', [\App\Http\Controllers\ItemController::class, 'getItemsUsuario']);
        Route::post('/crearPaquete', [\App\Http\Controllers\PaqueteController::class, 'crearPaquete']);
        Route::put('/editarPaquete/{id}', [\App\Http\Controllers\PaqueteController::class, 'editarPaquete']);
    });

    // Mis artículos (CRUD)
    Route::get('/mis-items',    [ItemApiController::class, 'userItems']);
    Route::get('/mis-items/{id}', [ItemApiController::class, 'userItemDetail'])->where('id', '[0-9]+');
    Route::post('/items/{id}/update', [ItemApiController::class, 'update'])->where('id', '[0-9]+');
    Route::post('/items',       [ItemApiController::class, 'store']);
    Route::delete('/items/{id}', [ItemApiController::class, 'destroy'])->where('id', '[0-9]+');

    // Negociaciones (intercambios)
    Route::prefix('negociaciones')->group(function () {
        Route::get('/',                     [NegociacionApiController::class, 'index']);
        Route::post('/',                    [NegociacionApiController::class, 'store']);
        Route::get('/{id}',                 [NegociacionApiController::class, 'show']);
        Route::post('/{id}/aceptar',        [NegociacionApiController::class, 'aceptar']);
        Route::post('/{id}/rechazar',       [NegociacionApiController::class, 'rechazar']);
        Route::post('/{id}/contraoferta',   [NegociacionApiController::class, 'contraoferta']);
        Route::post('/{id}/cancelar',       [NegociacionApiController::class, 'cancelar']);
        Route::post('/{id}/confirmar-emisor', [NegociacionApiController::class, 'confirmarEmisor']);
        Route::post('/{id}/confirmar-receptor', [NegociacionApiController::class, 'confirmarReceptor']);
        Route::post('/{id}/aceptar-como-emisor', [NegociacionApiController::class, 'aceptarComoEmisor']);
        Route::post('/{id}/aceptar-contraoferta', [NegociacionApiController::class, 'aceptarComoEmisor']);
        Route::post('/{id}/modo-entrega',   [NegociacionApiController::class, 'seleccionarModoEntrega']);
        Route::post('/{id}/confirmar-entrega', [NegociacionApiController::class, 'confirmarEntrega']);
        Route::post('/{id}/completar',      [NegociacionApiController::class, 'completar']);
        Route::get('/{id}/mensajes',        [NegociacionApiController::class, 'mensajes']);
        Route::post('/{id}/mensajes',       [NegociacionApiController::class, 'enviarMensaje']);
        Route::post('/{id}/pago',           [\App\Http\Controllers\NegociacionController::class, 'procesarPago']);
    });


    // Direcciones
    Route::prefix('direcciones')->group(function () {
        Route::get('/',       [DireccionApiController::class, 'index']);
        Route::post('/',      [DireccionApiController::class, 'store']);
        Route::put('/{id}',   [DireccionApiController::class, 'update']);
        Route::delete('/{id}', [DireccionApiController::class, 'destroy']);
    });

    // Hoja de Vida
    Route::get('/hoja-vida',  [HojaVidaApiController::class, 'show']);
    Route::post('/hoja-vida', [HojaVidaApiController::class, 'store']);

    // Billetera del Vendedor
    Route::prefix('billetera')->group(function () {
        Route::get('/resumen', [BilleteraApiController::class, 'resumen']);
        Route::get('/', [BilleteraApiController::class, 'resumen']);
        Route::get('/cuentas-bancarias', [BilleteraApiController::class, 'cuentasBancarias']);
        Route::post('/cuentas-bancarias', [BilleteraApiController::class, 'agregarCuentaBancaria']);
        Route::delete('/cuentas-bancarias/{id}', [BilleteraApiController::class, 'eliminarCuentaBancaria']);
        Route::get('/retiros', [BilleteraApiController::class, 'historialRetiros']);
        Route::post('/retiros', [BilleteraApiController::class, 'solicitarRetiro']);
    });

    // Rutas alias para compatibilidad mi-billetera
    Route::prefix('mi-billetera')->group(function () {
        Route::get('/resumen', [BilleteraApiController::class, 'resumen']);
        Route::get('/', [BilleteraApiController::class, 'resumen']);
        Route::get('/cuentas', [BilleteraApiController::class, 'cuentasBancarias']);
        Route::post('/cuentas', [BilleteraApiController::class, 'agregarCuentaBancaria']);
        Route::delete('/cuentas/{id}', [BilleteraApiController::class, 'eliminarCuentaBancaria']);
        Route::get('/retiros', [BilleteraApiController::class, 'historialRetiros']);
        Route::post('/retiros', [BilleteraApiController::class, 'solicitarRetiro']);
    });

    // Transporte y Mudanza
    Route::get('/transporte/articulos', [\App\Http\Controllers\API\TransporteApiController::class, 'articulos']);
    Route::post('/transporte/solicitar', [\App\Http\Controllers\API\TransporteApiController::class, 'solicitar']);

    // Talentos
    Route::get('/talentos/config', function (Illuminate\Http\Request $request) {
        $tasas = \App\Services\CheckoutService::obtenerTasasImpuestos();
        $user = $request->user();

        return response()->json([
            'monto_registro' => (float) \App\Models\ConfigTarifaCategoria29::vigente()->monto_registro,
            'itbis_pct'      => (float) ($tasas['itbis'] ?? 18.00),
            'datos_fiscales' => $user ? \App\Models\PagoCompra::ultimosDatosFiscalesUsuario($user->id) : [
                'tipo_comprobante' => 'E32',
                'rnc_cliente'      => '',
                'razon_social'     => '',
                'tiene_historial'  => false,
            ],
        ]);
    });
    Route::post('/talentos', [ItemApiController::class, 'storeTalento']);

    // Notificaciones
    Route::prefix('notificaciones')->group(function () {
        Route::get('/',             [\App\Http\Controllers\NotificationController::class, 'listar']);
        Route::get('/todas',        [\App\Http\Controllers\NotificationController::class, 'listarTodasApi']);
        Route::post('/leer-todas',  [\App\Http\Controllers\NotificationController::class, 'marcarTodasLeidasApi']);
        Route::post('/{id}/leido',  [\App\Http\Controllers\NotificationController::class, 'marcarLeido']);
    });

    // Historial

    // Rating de intercambios
    Route::post('/rating', function (\Illuminate\Http\Request $request) {
        $request->validate(['id_miembro' => 'required|integer|exists:users,id', 'rating' => 'required|integer|min:1|max:5']);
        \App\Models\Rating::create(['id_usuario' => auth()->id(), 'id_miembro' => $request->id_miembro, 'rating' => $request->rating]);
        return response()->json(['success' => true, 'message' => '¡Gracias por tu calificación!']);
    });
    Route::get('/historial', function () {
        $userId = auth()->id();

        $compras = \App\Models\PagoCompra::whereHas('carrito', fn($q) => $q->where('id_user', $userId))
            ->with(['pagoItems', 'trazabilidad', 'tarjeta'])
            ->orderByDesc('fecha')
            ->get();

        $talentoCol = \App\Models\PagoRegistroTalento::where('id_user', $userId)
            ->where('estatus', 'aprobado')
            ->with(['item'])
            ->get();

        $mappedTalentos = $talentoCol->map(function ($talento) {
            $authCode = null;
            $cardNumber = null;
            $brand = null;

            // Fetch logs_pagos payload
            $log = \Illuminate\Support\Facades\DB::table('logs_pagos')
                ->where('transaction_type', 'talento_approved')
                ->where('is_success', true)
                ->where(function($q) use ($talento) {
                    $q->where('custom_order_id', 'like', 'TAL-' . $talento->id_item . '-%')
                      ->orWhere('custom_order_id', 'like', '%' . $talento->transaction_id . '%')
                      ->orWhere('response_payload', 'like', '%' . $talento->transaction_id . '%');
                })
                ->first();

            if ($log && !empty($log->response_payload)) {
                $payload = json_decode($log->response_payload, true);
                if (is_array($payload)) {
                    $cardNumber = $payload['CardNumber'] ?? null;
                    $brand = $payload['DataVaultBrand'] ?? null;
                    $authCode = $payload['AuthorizationCode'] ?? null;
                }
            } else {
                if (!empty($talento->notas) && preg_match('/Código Autorización:\s*([A-Za-z0-9]+)/i', $talento->notas, $matches)) {
                    $authCode = $matches[1];
                    $cardNumber = 'xxxx';
                    $brand = 'Tarjeta';
                }
            }

            $tarjeta = null;
            if ($brand || $cardNumber) {
                $tarjeta = [
                    'tipo_tarjeta' => $brand ?? 'Tarjeta',
                    'last4'        => $cardNumber ? substr($cardNumber, -4) : 'xxxx',
                    'nombre_titular' => auth()->user()->nombres ?? 'Cliente',
                ];
            }

            $impuestosTal = (float) ($talento->impuestos ?? 0);
            $subtotalTal = (float) ($talento->subtotal ?? 0) > 0
                ? (float) $talento->subtotal
                : round(max(0, (float) $talento->monto_pagado - $impuestosTal), 2);

            return [
                'id_pago_compra'         => 'TAL-' . $talento->id_item . '-' . $talento->id,
                'estatus'                => 'aprobado',
                'total'                  => (float) $talento->monto_pagado,
                'subtotal'               => $subtotalTal,
                'impuestos'              => $impuestosTal,
                'itbis_pct'              => (float) ($talento->itbis_pct ?? 18.00),
                'etiqueta_impuesto'      => $talento->etiqueta_impuesto,
                'costo_envio'            => 0.00,
                'tipo_comprobante'       => $talento->tipo_comprobante ?? 'E32',
                'tipo_comprobante_label' => $talento->tipo_comprobante_label,
                'rnc_cliente'            => $talento->rnc_cliente,
                'razon_social'           => $talento->razon_social,
                'ncf'                    => $talento->ncf,
                'fecha'                  => $talento->created_at ? $talento->created_at->toDateTimeString() : null,
                'is_talent_registration' => true,
                'pago_items'             => [
                    [
                        'nombre_item'     => 'Publicación de Talento-Servicio: ' . ($talento->item?->item ?? 'Talento'),
                        'cantidad'        => 1,
                        'precio_unitario' => $subtotalTal,
                        'subtotal'        => $subtotalTal,
                    ]
                ],
                'tarjeta'                => $tarjeta,
                'autorizacion_pago'      => $authCode,
                'transaction_id'         => $talento->transaction_id,
                'trazabilidad'           => [],
            ];
        });

        $enviosCol = \App\Models\PagoEnvioIntercambio::where('id_user', $userId)
            ->whereIn('estado', ['pagado', 'pagado_pull'])
            ->with(['negociacion.item', 'tarjeta'])
            ->get();

        $mappedEnvios = $enviosCol->map(function ($envio) {
            $authCode = null;
            $cardNumber = null;
            $brand = null;

            if ($envio->estado === 'pagado_pull') {
                $authCode = 'PULL';
                $cardNumber = 'xxxx';
                $brand = 'Pull Points';
            } else {
                $authCode = $envio->approval_code;
                $azulResponse = $envio->azul_response;
                if ($azulResponse) {
                    $cardNumber = $azulResponse['CardNumber'] ?? null;
                    $brand = $azulResponse['DataVaultBrand'] ?? $azulResponse['Brand'] ?? 'Tarjeta';
                } elseif ($envio->tarjeta) {
                    $cardNumber = $envio->tarjeta->last4;
                    $brand = $envio->tarjeta->tipo_tarjeta;
                }
            }

            $tarjeta = null;
            if ($brand || $cardNumber) {
                $tarjeta = [
                    'tipo_tarjeta' => $brand ?? 'Tarjeta',
                    'last4'        => $cardNumber ? substr($cardNumber, -4) : 'xxxx',
                    'nombre_titular' => auth()->user()->nombres ?? 'Cliente',
                ];
            }

            $impuestosEnvio = (float) ($envio->impuestos ?? 0);
            $baseEnvio = round((float) $envio->monto - $impuestosEnvio, 2);
            $tasas = \App\Services\CheckoutService::obtenerTasasImpuestos();
            $fmtPct = static fn(float $p): string => rtrim(rtrim(number_format($p, 2, '.', ''), '0'), '.');

            return [
                'id_pago_compra'          => 'ENV-' . $envio->id,
                'estatus'                 => 'aprobado',
                'total'                   => (float) $envio->monto,
                'fecha'                   => $envio->created_at ? $envio->created_at->toDateTimeString() : null,
                'is_delivery_payment'     => true,
                'delivery_negociacion_id' => $envio->id_negociacion,
                'pago_items'              => [
                    [
                        'nombre_item' => 'Costo de Envío Intercambio #' . $envio->id_negociacion . ': ' . ($envio->negociacion?->item?->item ?? 'Artículo'),
                        'cantidad'    => 1,
                        'precio_unitario' => $baseEnvio,
                        'descuento'   => 0.00,
                        'subtotal'    => $baseEnvio,
                    ]
                ],
                'tarjeta'                 => $tarjeta,
                'autorizacion_pago'       => $authCode,
                'transaction_id'          => $envio->transaction_id,
                'trazabilidad'            => [],
                'impuestos'               => $impuestosEnvio,
                'costo_envio'             => $baseEnvio,
                'etiqueta_impuesto'       => 'ITBIS (' . $fmtPct((float) ($tasas['itbis'] ?? 18.00)) . '%)',
            ];
        });

        // Convert $compras to arrays to merge with mapped arrays
        $comprasArr = $compras->map(function ($compra) {
            $arr = $compra->toArray();
            $arr['fecha'] = $compra->fecha ? $compra->fecha->toDateTimeString() : null;
            $arr['etiqueta_impuesto'] = $compra->etiqueta_impuesto;
            if ($compra->id_tarjeta === 'REDIRECT_AZUL' || $compra->id_tarjeta === 'REDIRECT_AZUL_MOVIL') {
                $azulResponse = $compra->azul_response;
                $cardNumber = $azulResponse['CardNumber'] ?? null;
                $brand = $azulResponse['DataVaultBrand'] ?? $azulResponse['Brand'] ?? 'Tarjeta';
                $last4 = $cardNumber ? substr($cardNumber, -4) : 'xxxx';
                
                $arr['tarjeta'] = [
                    'tipo_tarjeta' => $brand,
                    'last4'        => $last4,
                    'nombre_titular' => 'Procesado vía AZUL',
                ];
            }
            return $arr;
        });

        $mergedCompras = $comprasArr->concat($mappedTalentos)->concat($mappedEnvios)->sortByDesc(function ($item) {
            return $item['fecha'] ? strtotime($item['fecha']) : 0;
        })->values()->all();

        $ventas = \App\Models\ItemIntencionCompra::whereHas('item', fn($q) => $q->where('id_user', $userId))
            ->with(['item'])
            ->orderByDesc('id_item_intencion_compra')
            ->get();

        $intercambios = \App\Models\Negociacion::where('usuario_emisor_id', $userId)
            ->orWhere('usuario_receptor_id', $userId)
            ->with(['pagoEnvios' => fn($q) => $q->where('id_user', $userId)->with('tarjeta')])
            ->orderByDesc('id_negociacion')
            ->get();

        $motivos = \App\Models\MotivoDevolucion::where('activo', true)->get();

        return response()->json([
            'compras'      => $mergedCompras,
            'ventas'       => $ventas,
            'intercambios' => $intercambios,
            'motivos'      => $motivos,
        ]);
    });
    Route::post('/historial/devolucion/{id}', [\App\Http\Controllers\HistorialController::class, 'procesarDevolucionApi']);
    Route::get('/historial/compra/{id}/invoice', [\App\Http\Controllers\HistorialController::class, 'descargarFactura']);

    // Checkout y pagos
    Route::get('/pago/datos-fiscales', [PagoApiController::class, 'datosFiscales']);
    Route::post('/pago/checkout', [PagoApiController::class, 'checkout']);

    // Solicitudes de servicio (aprobación previa al pago de talentos)
    Route::post('/solicitudes-servicio/enviar', [\App\Http\Controllers\SolicitudServicioController::class, 'enviarDesdeCarrito']);
    Route::get('/solicitudes-servicio/estado/{idItem}', [\App\Http\Controllers\SolicitudServicioController::class, 'estadoItem']);
    Route::get('/solicitudes-servicio/mis-ventas-talentos', [\App\Http\Controllers\SolicitudServicioController::class, 'misVentasTalentosJson']);
    Route::post('/solicitudes-servicio/{id}/aprobar-json', [\App\Http\Controllers\SolicitudServicioController::class, 'aprobarJson']);
    Route::post('/solicitudes-servicio/{id}/rechazar-json', [\App\Http\Controllers\SolicitudServicioController::class, 'rechazarJson']);

    // Tarjetas de pago
    Route::prefix('tarjetas')->group(function () {
        Route::get('/',            [TarjetaPagoController::class, 'index']);
        Route::post('/',           [TarjetaPagoController::class, 'store']);
        Route::post('/usar',       [TarjetaPagoController::class, 'usarEstaTarjeta']);
        Route::delete('/{id}',     [TarjetaPagoController::class, 'destroy']);
    });
});


// ── Delivery (público + config protegida) ─────────────────────────────
Route::prefix('delivery')->group(function () {
    Route::get('/zonas',    [DeliveryZonaController::class, 'index']);
    Route::get('/calcular', [DeliveryZonaController::class, 'calcular']);
    Route::get('/config',   [DeliveryZonaController::class, 'config']);

    Route::middleware(['auth:sanctum', 'superadmin'])->group(function () {
        Route::post('/config/{clave}', [DeliveryZonaController::class, 'updateConfig']);
    });
});

// Ruta temporal para indexación de Elasticsearch (Laravel Scout) desde el móvil / API
Route::get('/scout-import-items', function () {
    try {
        \Artisan::call('scout:import', [
            'model' => 'App\Models\Item'
        ]);
        return response()->json([
            'success' => true,
            'output' => \Artisan::output()
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'error' => $e->getMessage()
        ], 500);
    }
});



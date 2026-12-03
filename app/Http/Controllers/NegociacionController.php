<?php

namespace App\Http\Controllers;

use App\Models\Negociacion;
use App\Services\NegociacionService;
use Illuminate\Http\Request;

/**
 * ============================================================
 * NEGOCIACIONES (INTERCAMBIOS)
 * ============================================================
 *
 * ACTORES:
 *   Emisor   → usuario que QUIERE el artículo ajeno y propone el intercambio
 *   Receptor → usuario DUEÑO del artículo solicitado
 *
 * ESTADOS:
 *   Inicial → aceptado → completado
 *           → contraoferta → aceptado / rechazado
 *           → rechazado
 *           → cancelado (por el emisor)
 * ============================================================
 */
class NegociacionController extends Controller
{
    public function __construct(
        private NegociacionService $negociacionService,
    ) {}

    public function store(Request $request)
    {
        $validated = $request->validate([
            'item_id'         => 'required|exists:items,id_item',
            'id_color'        => 'nullable|integer|exists:colors,id_color',
            'mensaje'         => 'required|string|max:500',
            'paquete_id'      => 'nullable|integer|exists:paquetes,id_paquete',
            'monto_oferta'    => 'nullable|numeric|min:0',
            'items_ofrecidos' => 'nullable|array',
            'items_ofrecidos.*' => 'integer|exists:items,id_item',
            'cantidades_ofrecidas' => 'nullable|array',
        ]);

        $resultado = $this->negociacionService->crear(auth()->id(), $validated);

        $status = $resultado['success'] ? 200 : 422;
        return response()->json([
            'status'  => $resultado['success'] ? 'ok' : 'error',
            'message' => $resultado['message'],
        ], $status);
    }

    public function enviarMensaje(Request $request, $id)
    {
        $validated = $request->validate([
            'mensaje'     => 'required|string|max:500',
            'tipo_accion' => 'nullable|string',
        ]);

        $negociacion = Negociacion::findOrFail($id);
        $userId = auth()->id();

        // Verify user is either emisor or receptor
        if ($userId != $negociacion->usuario_emisor_id && $userId != $negociacion->usuario_receptor_id) {
            return response()->json([
                'success' => false,
                'message' => 'No tienes permiso para enviar mensajes en esta negociación.',
            ], 403);
        }

        // Verify negociacion is in an active state
        $estadosActivos = ['Inicial', 'aceptado', 'contraoferta'];
        if (!in_array($negociacion->estado, $estadosActivos)) {
            return response()->json([
                'success' => false,
                'message' => 'No se pueden enviar mensajes en una negociación en estado "' . $negociacion->estado . '".',
            ], 422);
        }

        // Determine the receptor of the message (the other party)
        $receptorId = $userId == $negociacion->usuario_emisor_id
            ? $negociacion->usuario_receptor_id
            : $negociacion->usuario_emisor_id;

        $this->negociacionService->crearMensaje(
            $userId,
            $receptorId,
            $negociacion->receptor_item_id,
            $negociacion->emisor_paquete_id,
            $validated['mensaje']
        );

        return response()->json([
            'success' => true,
            'message' => 'Mensaje enviado correctamente.',
        ]);
    }

    public function getNegociaciones($itemId)
    {
        $data = $this->negociacionService->obtenerNegociaciones(auth()->id(), $itemId);
        return response()->json($data);
    }

    public function obtenerMensajes($id_emisor, $id_receptor)
    {
        if (!auth()->id()) {
            return response()->json(['error' => 'Usuario no autenticado'], 401);
        }

        $data = $this->negociacionService->obtenerMensajes(auth()->id(), $id_emisor, $id_receptor);
        return response()->json($data);
    }

    public function aceptar($id)
    {
        $resultado = $this->negociacionService->aceptar(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function rechazar(Request $request, $id)
    {
        $resultado = $this->negociacionService->rechazar(auth()->id(), $id);
        if ($request->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function cancelar($id)
    {
        $resultado = $this->negociacionService->cancelar(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function completar($id)
    {
        $resultado = $this->negociacionService->completar(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function confirmarEmisor($id)
    {
        $resultado = $this->negociacionService->confirmarEmisor(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function confirmarReceptor($id)
    {
        $resultado = $this->negociacionService->confirmarReceptor(auth()->id(), $id);
        if (($resultado['code'] ?? null) === 403) {
            $msg = ['success' => false, 'message' => $resultado['message']];
            return request()->wantsJson() ? response()->json($msg, 403) : back()->with('error', $msg['message']);
        }
        $msg = $resultado;
        return request()->wantsJson() ? response()->json($msg, $msg['success'] ? 200 : 422) : back()->with($msg['success'] ? 'success' : 'error', $msg['message']);
    }

    public function aceptarComoEmisor($id)
    {
        $resultado = $this->negociacionService->aceptarComoEmisor(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function seleccionarModoEntrega(Request $request, $id)
    {
        $request->validate(['modo' => 'required|in:envio,retiro']);
        $resultado = $this->negociacionService->seleccionarModoEntrega(auth()->id(), $id, $request->modo);
        if ($request->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        if ($resultado['success'] && $request->input('redirect_to_payment')) {
            return redirect()->route('negociaciones.pago.iniciar', $id);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function confirmarEntrega($id)
    {
        $resultado = $this->negociacionService->confirmarEntrega(auth()->id(), $id);
        if (request()->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function index($item)
    {
        try {
            // El slug tiene formato: nombre-HASH — extraer el hash del final
            $parts = explode('-', $item);
            $hash  = end($parts);
            $id    = \App\Helpers\HashIdHelper::decode($hash);

            $itemModel = \App\Models\Item::with([
                'imagenes',
                'usuario',
                'direccionPredeterminada.municipio',
                'direccionPredeterminada.provincia',
            ])->findOrFail($id);

            $userId = auth()->id();
            $mensajesPredefinidos = \App\Models\PredefinedMessage::all();
            $accion = \App\Models\PredefinedMessage::select('tipo')->distinct()->get();
            $todoLosPaquetes = \App\Models\Paquete::where('id_user', $userId)->get();

            // Dirección del emisor (usuario autenticado) para mostrar al receptor si aplica
            $direccionEmisor = \App\Models\Direcciones::where('id_user', $userId)
                ->where('es_predeterminada', 1)
                ->with(['municipio', 'provincia'])
                ->first()
                ?? \App\Models\Direcciones::where('id_user', $userId)->with(['municipio', 'provincia'])->first();

            return view('negociaciones.index', compact('itemModel', 'mensajesPredefinidos', 'accion', 'todoLosPaquetes', 'direccionEmisor'));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[NegociacionController::index] ERROR: ' . $e->getMessage());
            abort(500, $e->getMessage());
        }
    }

    public function misIntercambios()
    {
        $userId = auth()->id();

        $comoEmisor = \App\Models\Negociacion::where('usuario_emisor_id', $userId)
            ->whereNotIn('estado', ['cancelado'])
            ->with([
                'item.imagenes', 'item.categoria', 'item.inventarios',
                'usuarioReceptor.direcciones.municipio',
                'usuarioReceptor.direcciones.provincia',
            ])
            ->orderByDesc('id_negociacion')
            ->get();

        $comoReceptor = \App\Models\Negociacion::where('usuario_receptor_id', $userId)
            ->whereNotIn('estado', ['cancelado'])
            ->with([
                'item.imagenes', 'item.categoria', 'item.inventarios',
                'usuario.direcciones.municipio',
                'usuario.direcciones.provincia',
            ])
            ->orderByDesc('id_negociacion')
            ->get();

        $tarjetas = \App\Models\TarjetaPago::where('id_user', $userId)->where('estatus', 1)->get();

        // Calcular costo de envío para cada negociación que lo requiera
        $direccion = \App\Models\Direcciones::where('id_user', $userId)
            ->where('es_predeterminada', 1)
            ->with('municipio')
            ->first()
            ?? \App\Models\Direcciones::where('id_user', $userId)->with('municipio')->first();

        $municipioUsuario = $direccion?->municipio?->municipio ?? '';
        $costoEnvioPorNeg = ['_municipio' => $municipioUsuario];
        $desgloseEnvioPorNeg = [];

        if ($municipioUsuario) {
            $deliveryService = app(\App\Services\DeliveryService::class);
            $todasNegs = $comoEmisor->merge($comoReceptor);
            foreach ($todasNegs as $neg) {
                if ($neg->item) {
                    $resultado = $deliveryService->calcular(
                        $municipioUsuario,
                        'persona',
                        0,
                        (float) ($neg->item->peso_lbs ?? 0),
                        (float) ($neg->item->alto_cm ?? 0),
                        (float) ($neg->item->ancho_cm ?? 0),
                        (float) ($neg->item->profundo_cm ?? 0)
                    );
                    if ($resultado['success']) {
                        $base = (float) ($resultado['costo_envio_total'] ?? 0);
                        $desgloseFiscal = isset($resultado['itbis_envio'])
                            ? $resultado
                            : $deliveryService->desglosarItbisEnvio($base);
                        $costoEnvioPorNeg[$neg->id_negociacion] = (float) ($desgloseFiscal['costo_envio_con_itbis'] ?? $base);
                        $desgloseEnvioPorNeg[$neg->id_negociacion] = [
                            'base'      => $base,
                            'itbis'     => (float) ($desgloseFiscal['itbis_envio'] ?? 0),
                            'itbis_pct' => (float) ($desgloseFiscal['itbis_pct'] ?? 18.00),
                            'total'     => $costoEnvioPorNeg[$neg->id_negociacion],
                        ];
                    } else {
                        $costoEnvioPorNeg[$neg->id_negociacion] = (($resultado['error_code'] ?? null) === 'MISSING_DELIVERY_TARIFF' || ($resultado['error_code'] ?? null) === 'ZONA_NO_CONTEMPLADA') ? 'MISSING_DELIVERY_TARIFF' : 0;
                    }
                } else {
                    $costoEnvioPorNeg[$neg->id_negociacion] = 0;
                }
            }
        }

        $mensajesPredefinidos = \App\Models\PredefinedMessage::where('activo', true)->get();
        $accionesPredefinidas = \App\Models\PredefinedMessage::where('activo', true)->select('tipo')->distinct()->pluck('tipo');

        return view('negociaciones.mis-intercambios', compact('comoEmisor', 'comoReceptor', 'tarjetas', 'costoEnvioPorNeg', 'desgloseEnvioPorNeg', 'mensajesPredefinidos', 'accionesPredefinidas'));
    }

    public function contarPendientes()
    {
        $userId = auth()->id();
        $count = \App\Models\Negociacion::where('usuario_receptor_id', $userId)
            ->whereIn('estado', ['Inicial', 'contraoferta'])
            ->count();

        return response()->json(['count' => $count]);
    }

    public function storeContraoferta(Request $request, $id)
    {
        $validated = $request->validate([
            'monto_contra_oferta' => 'nullable|numeric|min:0',
            'mensaje'             => 'nullable|string|max:500',
        ]);

        $resultado = $this->negociacionService->contraoferta(auth()->id(), $id, $validated);
        if ($request->wantsJson()) {
            return response()->json($resultado, $resultado['success'] ? 200 : 422);
        }
        return back()->with($resultado['success'] ? 'success' : 'error', $resultado['message']);
    }

    public function verChat($hash)
    {
        $id = \App\Helpers\HashIdHelper::decode($hash);
        if (!$id) {
            abort(404, 'Negociación no encontrada.');
        }
        $negociacion = Negociacion::with(['usuario', 'usuarioReceptor', 'item.imagenes'])->findOrFail($id);
        
        $userId = auth()->id();
        if ($userId != $negociacion->usuario_emisor_id && $userId != $negociacion->usuario_receptor_id) {
            abort(403, 'No tienes permiso para ver esta negociación.');
        }

        $rol = $userId == $negociacion->usuario_emisor_id ? 'emisor' : 'receptor';
        $otroUsuario = $rol === 'receptor' ? $negociacion->usuario : $negociacion->usuarioReceptor;

        // Cargar mensajes predefinidos
        $mensajesPredefinidos = \App\Models\PredefinedMessage::where('activo', true)->get();
        $accionesPredefinidas = \App\Models\PredefinedMessage::select('tipo')->distinct()->pluck('tipo');

        // Cargar mensajes existentes
        $negService = app(NegociacionService::class);
        $mensajesData = $negService->obtenerMensajes($userId, $negociacion->usuario_emisor_id, $negociacion->usuario_receptor_id);
        $mensajes = $mensajesData['mensajes'] ?? [];

        return view('negociaciones.chat', compact('negociacion', 'rol', 'otroUsuario', 'mensajesPredefinidos', 'accionesPredefinidas', 'mensajes'));
    }

    public function mostrarPago($id)
    {
        $realId = is_numeric($id) ? (int)$id : \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            abort(404, 'Negociación no encontrada.');
        }
        $neg = Negociacion::with(['item', 'usuario', 'usuarioReceptor'])->findOrFail($realId);
        $userId = auth()->id();

        if ($userId != $neg->usuario_emisor_id && $userId != $neg->usuario_receptor_id) {
            abort(403);
        }

        if ($neg->estado !== 'aceptado' || !$neg->emisor_confirmado) {
            return redirect()->route('negociaciones.mis')
                ->with('error', 'El intercambio no está listo para pago.');
        }

        $tarjetas = \App\Models\TarjetaPago::where('id_user', $userId)->where('estatus', 1)->get();
        $monto    = $neg->monto_oferta ?? 0;

        return view('negociaciones.pago', compact('neg', 'tarjetas', 'monto'));
    }

    public function procesarPago(\Illuminate\Http\Request $request, $id)
    {
        $realId = is_numeric($id) ? (int)$id : \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            if ($request->wantsJson()) return response()->json(['success' => false, 'message' => 'Negociación no encontrada.'], 404);
            abort(404, 'Negociación no encontrada.');
        }
        $neg    = Negociacion::findOrFail($realId);
        $userId = auth()->id();

        if ($userId != $neg->usuario_emisor_id && $userId != $neg->usuario_receptor_id) {
            if ($request->wantsJson()) return response()->json(['success' => false, 'message' => 'No autorizado.'], 403);
            abort(403);
        }

        if (!$neg->emisor_confirmado || !($neg->receptor_confirmado ?? false)) {
            $msg = 'Ambas partes deben aprobar antes de continuar.';
            if ($request->wantsJson()) return response()->json(['success' => false, 'message' => $msg], 422);
            return back()->with('error', $msg);
        }

        if ($neg->estado !== 'aceptado') {
            $msg = 'Este intercambio no está en estado válido para pago.';
            if ($request->wantsJson()) return response()->json(['success' => false, 'message' => $msg], 422);
            return back()->with('error', $msg);
        }

        $campo = $userId == $neg->usuario_emisor_id ? 'pago_emisor' : 'pago_receptor';

        // Sin pago: marcar como pagado sin cobrar (servicio o aprobación sin pago)
        if ($request->input('sin_pago')) {
            $neg->update([$campo => true]);

            \App\Models\PagoEnvioIntercambio::create([
                'id_negociacion' => $neg->id_negociacion,
                'id_user'        => $userId,
                'monto'          => 0,
                'tipo_pago'      => 'sin_pago',
                'estado'         => 'pagado',
            ]);

            $negFresh = $neg->fresh();
            
            // Lógica de transición de estado tras pago (o sin_pago)
            $esProductoServicio = $this->negociacionService->esProductoServicio($negFresh);
            
            if ($esProductoServicio) {
                // En Producto vs Servicio, si AL MENOS UNO paga (el que tiene el producto), ya puede ir a envío
                if ($negFresh->pago_emisor || $negFresh->pago_receptor) {
                    $neg->update(['estado' => 'en_envio']);
                    $this->negociacionService->notificarAdminsCompletado($neg);
                }
            } else {
                // Caso Producto vs Producto: ambos deben pagar
                if ($negFresh->pago_emisor && $negFresh->pago_receptor) {
                    $neg->update(['estado' => 'en_envio']);
                    $this->negociacionService->notificarAdminsCompletado($neg);
                }
            }

            $msg = 'Aprobado correctamente.';
            if ($request->wantsJson()) return response()->json(['success' => true, 'message' => $msg]);
            return redirect()->route('negociaciones.mis')->with('success', $msg);
        }

        // Con pago: verificar dirección
        $tieneDireccion = \App\Models\Direcciones::where('id_user', $userId)->exists();
        if (!$tieneDireccion) {
            $msg = 'Debes registrar una dirección de envío antes de pagar.';
            if ($request->wantsJson()) {
                $redirUrl = route('direcciones.index', ['return_url' => route('negociaciones.pago', \App\Helpers\HashIdHelper::encode($neg->id_negociacion))]);
                return response()->json(['success' => false, 'message' => $msg, 'redirect' => $redirUrl], 422);
            }
            return redirect()->to(route('direcciones.index') . '?return_url=' . urlencode(route('negociaciones.pago', \App\Helpers\HashIdHelper::encode($neg->id_negociacion))))
                ->with('error', $msg);
        }

        // Redirigir al flujo de pago seguro de AZUL
        if ($request->wantsJson()) {
            $isApi = $request->is('api/*');
            $url = $isApi
                ? route('negociaciones.pago.iniciar-movil', [
                    'id_negociacion' => \App\Helpers\HashIdHelper::encode($neg->id_negociacion),
                    'user_id' => $userId
                ])
                : route('negociaciones.pago.iniciar', [
                    'id_negociacion' => \App\Helpers\HashIdHelper::encode($neg->id_negociacion)
                ]);
            return response()->json([
                'success' => true,
                'redirect' => $url,
                'redirect_url' => $url
            ]);
        }
        return redirect()->route('negociaciones.pago.iniciar', \App\Helpers\HashIdHelper::encode($neg->id_negociacion));
    }
}

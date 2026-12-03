<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\FacturaFiscalMail;
use App\Models\CompraTrazabilidad;
use App\Models\Negociacion;
use App\Models\PagoCompra;
use App\Events\NuevaNotificacion;
use App\Services\AdminComprasService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use App\Models\Provincia;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * ============================================================
 * AdminComprasController — Panel de administración de compras
 * ============================================================
 *
 * Gestiona la vista y operaciones del panel admin:
 * - Panel principal con tabs (compras, ventas, intercambios)
 * - Detalle y cambio de estado de compras
 * - Detalle de ventas
 * - Detalle y cambio de estado de intercambios
 *
 * Toda la lógica de negocio está en AdminComprasService.
 *
 * Rutas: /admin/*
 * Middleware: auth, admin
 * ============================================================
 */
class AdminComprasController extends Controller
{
    public function __construct(
        private AdminComprasService $adminComprasService,
    ) {}

    public function index(Request $request)
    {
        $user = auth()->user();
        if ($user->isContableUser() && !$user->isAdmin && !$user->isSuperAdmin) {
            return redirect()->route('admin.erp.contabilidad');
        }

        $request->validate([
            'tab'         => 'nullable|string|in:compras,ventas,intercambios,envio,intercambios_confirmados',
            'estatus'     => 'nullable|string|max:50',
            'buscar'      => 'nullable|string|max:100',
            'fecha_desde' => 'nullable|date_format:Y-m-d',
            'fecha_hasta' => 'nullable|date_format:Y-m-d',
            'provincia'   => 'nullable|string',
            'municipio'   => 'nullable|string',
        ]);

        $data = $this->adminComprasService->obtenerDatosPanelPrincipal(
            $request->get('tab', 'compras'),
            $request->estatus,
            $request->buscar,
            $request->fecha_desde,
            $request->fecha_hasta,
            $request->provincia,
            $request->municipio
        );

        $data['provincias'] = Provincia::with('municipios')->orderBy('provincia')->get();

        return view('admin.index', $data);
    }

    public function indexCompras(Request $request)
    {
        $request->validate([
            'estatus' => 'nullable|string|in:' . implode(',', AdminComprasService::ESTADOS_COMPRA),
            'buscar'  => 'nullable|string|max:100',
        ]);

        $query = PagoCompra::with(['pagoItems', 'carrito.usuario'])
            ->orderByDesc('id_pago_compra');

        if ($request->filled('estatus')) {
            $query->where('estatus', $request->estatus);
        }
        if ($request->filled('buscar')) {
            $buscar = $request->buscar;
            $query->where(fn($q) => $q
                ->where('id_pago_compra', 'like', "%$buscar%")
                ->orWhereHas('carrito.usuario', fn($q2) => $q2
                    ->where('nombres', 'like', "%$buscar%")
                    ->orWhere('email', 'like', "%$buscar%")));
        }

        $compras = $query->paginate(20)->withQueryString();
        $estados = AdminComprasService::ESTADOS_COMPRA;

        return view('admin.compras.index', compact('compras', 'estados'));
    }

    public function showCompra($id)
    {
        if (str_starts_with((string) $id, 'TAL-')) {
            $talento = \App\Models\PagoRegistroTalento::findFromVirtualOrderId((string) $id);
            abort_if(!$talento, 404, 'Registro de talento no encontrado.');
            $compra = $talento->toVirtualPagoCompra(true);
            $estados = ['aprobado'];
            return view('admin.compras.show', compact('compra', 'estados'));
        }

        $compra = PagoCompra::with([
            'pagoItems.item.imagenes',
            'pagoItems.item.categoria',
            'pagoItems.item.usuario.direcciones.provincia',
            'pagoItems.item.usuario.direcciones.municipio',
            'carrito.usuario',
            'trazabilidad.admin',
            'tarjeta',
            'proveedorPago',
            'direccion.provincia',
            'direccion.municipio',
        ])->findOrFail($id);

        $estados = AdminComprasService::ESTADOS_COMPRA;

        return view('admin.compras.show', compact('compra', 'estados'));
    }

    public function actualizarEstado(Request $request, $id)
    {
        $request->validate([
            'estatus' => 'required|in:' . implode(',', AdminComprasService::ESTADOS_COMPRA),
            'nota'    => 'nullable|string|max:500',
        ]);

        $this->adminComprasService->actualizarEstadoCompra(
            $id, $request->estatus, $request->nota, auth()->id()
        );

        $redirect = redirect()->back();
        if ($request->estatus === 'enviado') {
            $redirect->with('download_pdf_url', route('admin.compras.pdf', $id));
        }

        return $redirect->with('success', 'Estado actualizado correctamente.');
    }

    public function enviarTracking(Request $request, $id)
    {
        $request->validate([
            'estatus'       => 'required|in:' . implode(',', AdminComprasService::ESTADOS_COMPRA),
            'tracking_code' => 'required|string|max:100',
        ]);

        if (str_starts_with((string) $id, 'TAL-')) {
            $talento = \App\Models\PagoRegistroTalento::findFromVirtualOrderId((string) $id);
            abort_if(!$talento, 404, 'Registro de talento no encontrado.');

            $ncf = strtoupper(trim($request->ncf));
            $updateData = [
                'ncf'            => $ncf,
                'ncf_emitido_at' => $talento->ncf_emitido_at ?? now(),
            ];

            if ($request->filled('tipo_comprobante')) {
                $updateData['tipo_comprobante'] = $request->tipo_comprobante;
                if ($request->tipo_comprobante === 'E31') {
                    $rncLimpio = preg_replace('/[^0-9]/', '', (string) $request->input('rnc_cliente', $talento->rnc_cliente));
                    $updateData['rnc_cliente'] = $rncLimpio ?: $talento->rnc_cliente;
                    $updateData['razon_social'] = trim((string) $request->input('razon_social', $talento->razon_social)) ?: $talento->razon_social;
                } else {
                    $updateData['rnc_cliente'] = null;
                    $updateData['razon_social'] = null;
                }
            }

            $talento->update($updateData);

            if ($talento->user) {
                $texto = "Tu Comprobante Fiscal ({$ncf}) para el registro de talento #{$id} ya está disponible en tu historial.";
                event(new NuevaNotificacion($texto, $talento->user->id));
            }

            return redirect()->back()
                ->with('success', "Comprobante fiscal {$ncf} guardado correctamente.");
        }

        $compra = PagoCompra::with(['carrito.usuario'])->findOrFail($id);

        // Construir URL de rastreo
        $baseUrl = rtrim(env('TRACKING_BASE_URL', 'https://tracking.transporteblanco.do/rastreo'), '/');
        $trackingUrl = $baseUrl . '/' . $request->tracking_code;

        // Actualizar estado + trazabilidad
        $this->adminComprasService->actualizarEstadoCompra(
            $compra->id_pago_compra,
            $request->estatus,
            'Tracking enviado: ' . $request->tracking_code,
            auth()->id()
        );

        // Guardar tracking en la orden
        $compra->update([
            'tracking_code' => $request->tracking_code,
            'tracking_url'  => $trackingUrl,
        ]);

        // Notificar al comprador vía evento (sin email, sin mensaje)
        $comprador = $compra->comprador;
        if ($comprador) {
            $texto = "Tu orden #{$compra->id_pago_compra} fue actualizada a \"" . ucfirst($request->estatus) . "\". Rastreo: {$trackingUrl}";
            event(new NuevaNotificacion($texto, $comprador->id));
        }

        return redirect()->back()
            ->with('success', 'Tracking enviado correctamente.');
    }

    /**
     * Registra o actualiza el e-NCF (y opcionalmente datos fiscales) de una orden.
     */
    public function actualizarNcf(Request $request, $id)
    {
        $request->validate([
            'ncf'              => ['required', 'string', 'min:8', 'max:30', 'regex:/^[A-Za-z0-9\-]+$/'],
            'tipo_comprobante' => 'nullable|in:E31,E32',
            'rnc_cliente'      => 'nullable|string|max:20',
            'razon_social'     => 'nullable|string|max:255',
        ], [
            'ncf.required' => 'Debes ingresar el número de comprobante fiscal (e-NCF).',
            'ncf.regex'    => 'El e-NCF solo debe contener letras y números (ej: E310000000001).',
        ]);

        if (str_starts_with((string) $id, 'TAL-')) {
            $talento = \App\Models\PagoRegistroTalento::findFromVirtualOrderId((string) $id);
            abort_if(!$talento, 404, 'Registro de talento no encontrado.');

            $ncf = strtoupper(trim($request->ncf));
            $updateData = [
                'ncf'            => $ncf,
                'ncf_emitido_at' => $talento->ncf_emitido_at ?? now(),
            ];

            if ($request->filled('tipo_comprobante')) {
                $updateData['tipo_comprobante'] = $request->tipo_comprobante;
                if ($request->tipo_comprobante === 'E31') {
                    $rncLimpio = preg_replace('/[^0-9]/', '', (string) $request->input('rnc_cliente', $talento->rnc_cliente));
                    $updateData['rnc_cliente'] = $rncLimpio ?: $talento->rnc_cliente;
                    $updateData['razon_social'] = trim((string) $request->input('razon_social', $talento->razon_social)) ?: $talento->razon_social;
                } else {
                    $updateData['rnc_cliente'] = null;
                    $updateData['razon_social'] = null;
                }
            }

            $talento->update($updateData);

            if ($talento->user) {
                $texto = "Tu Comprobante Fiscal ({$ncf}) para el registro de talento #{$id} ya está disponible en tu historial.";
                event(new NuevaNotificacion($texto, $talento->user->id));
            }

            return redirect()->back()
                ->with('success', "Comprobante fiscal {$ncf} guardado correctamente.");
        }

        $compra = PagoCompra::with(['carrito.usuario'])->findOrFail($id);
        $ncf = strtoupper(trim($request->ncf));
        $esNuevo = empty($compra->ncf);

        $updateData = [
            'ncf'            => $ncf,
            'ncf_emitido_at' => $compra->ncf_emitido_at ?? now(),
        ];

        if ($request->filled('tipo_comprobante')) {
            $updateData['tipo_comprobante'] = $request->tipo_comprobante;
            if ($request->tipo_comprobante === 'E31') {
                $rncLimpio = preg_replace('/[^0-9]/', '', (string) $request->input('rnc_cliente', $compra->rnc_cliente));
                $updateData['rnc_cliente'] = $rncLimpio ?: $compra->rnc_cliente;
                $updateData['razon_social'] = trim((string) $request->input('razon_social', $compra->razon_social)) ?: $compra->razon_social;
            } else {
                $updateData['rnc_cliente'] = null;
                $updateData['razon_social'] = null;
            }
        }

        $compra->update($updateData);

        \App\Models\CompraTrazabilidad::create([
            'id_pago_compra'  => $compra->id_pago_compra,
            'estado_anterior' => $compra->estatus,
            'estado_nuevo'    => $compra->estatus,
            'nota'            => ($esNuevo ? 'e-NCF asignado: ' : 'e-NCF actualizado: ') . $ncf,
            'id_admin'        => auth()->id(),
        ]);

        $comprador = $compra->comprador;
        if ($comprador) {
            $texto = "Tu Comprobante Fiscal ({$ncf}) para la orden #{$compra->id_pago_compra} ya está disponible en tu historial.";
            event(new NuevaNotificacion($texto, $comprador->id));
        }

        return redirect()->back()
            ->with('success', "Comprobante fiscal {$ncf} guardado correctamente.");
    }

    /**
     * Carga la orden con todas las relaciones requeridas para emitir su Factura Fiscal PDF / Email.
     */
    private function cargarCompraParaFactura(string $id): PagoCompra
    {
        if (str_starts_with($id, 'TAL-')) {
            $talento = \App\Models\PagoRegistroTalento::findFromVirtualOrderId($id);
            abort_if(!$talento, 404, 'Registro de talento no encontrado.');
            return $talento->toVirtualPagoCompra(true);
        }

        return PagoCompra::with([
            'pagoItems.item.categoria',
            'pagoItems.item.usuario',
            'carrito.usuario',
            'direccion.provincia',
            'direccion.municipio',
            'tarjeta',
            'proveedorPago',
        ])->findOrFail($id);
    }

    /**
     * Vista previa o descarga PDF de la Factura Fiscal oficial de la orden (Admin / Contable).
     */
    public function descargarFacturaPdf(Request $request, $id)
    {
        $compra = $this->cargarCompraParaFactura($id);

        if ($request->has('preview')) {
            return view('historial.factura_pdf', compact('compra'));
        }

        $pdf = Pdf::loadView('historial.factura_pdf', compact('compra'));
        $sufijo = $compra->ncf ?: Str::limit($compra->id_pago_compra, 8, '');
        $fileName = "factura-fiscal-{$sufijo}.pdf";

        if ($request->has('save_to_desktop')) {
            $desktopPath = 'C:\\Users\\iperez\\Desktop\\facturas fiscales';
            if (!file_exists($desktopPath)) {
                mkdir($desktopPath, 0777, true);
            }
            $pdf->save($desktopPath . '\\' . $fileName);

            return response()->json([
                'success' => true,
                'message' => 'Factura guardada correctamente en: ' . $desktopPath . '\\' . $fileName,
            ]);
        }

        return $pdf->download($fileName);
    }

    /**
     * Envía por correo al comprador (o correo especificado) la Factura Fiscal bien estructurada con su PDF adjunto.
     */
    public function enviarFacturaCorreo(Request $request, $id)
    {
        $validated = $request->validate([
            'email_destino' => 'nullable|email|max:255',
            'nota_correo'   => 'nullable|string|max:1000',
        ], [
            'email_destino.email' => 'Ingresa un correo electrónico válido para enviar la factura.',
            'nota_correo.max'     => 'La nota del correo no debe superar los 1000 caracteres.',
        ]);

        $compra = $this->cargarCompraParaFactura($id);
        $emailDestino = trim((string) ($validated['email_destino'] ?? '')) ?: ($compra->comprador?->email ?? '');

        if ($emailDestino === '') {
            return redirect()->back()
                ->with('error', 'No se encontró un correo electrónico para enviar la factura.');
        }

        try {
            $pdfBytes = Pdf::loadView('historial.factura_pdf', compact('compra'))->output();

            Mail::to($emailDestino)->send(
                new FacturaFiscalMail($compra, $pdfBytes, $validated['nota_correo'] ?? null)
            );

            $detalleNcf = $compra->ncf ? "e-NCF: {$compra->ncf}" : 'Pendiente e-NCF';
            if (!str_starts_with((string) $id, 'TAL-')) {
                CompraTrazabilidad::create([
                    'id_pago_compra'  => $compra->id_pago_compra,
                    'estado_anterior' => $compra->estatus,
                    'estado_nuevo'    => $compra->estatus,
                    'nota'            => "Factura fiscal ({$compra->tipo_comprobante_label} | {$detalleNcf}) enviada por correo a {$emailDestino}.",
                    'id_admin'        => auth()->id(),
                ]);
            }

            $comprador = $compra->comprador;
            if ($comprador) {
                $texto = $compra->ncf
                    ? "Hemos enviado tu factura fiscal ({$compra->ncf}) de la orden #{$compra->id_pago_compra} a {$emailDestino}."
                    : "Hemos enviado tu factura de la orden #{$compra->id_pago_compra} a {$emailDestino}.";
                event(new NuevaNotificacion($texto, $comprador->id));
            }

            return redirect()->back()
                ->with('success', "Factura fiscal enviada correctamente al correo {$emailDestino}.");
        } catch (\Throwable $e) {
            Log::error('Error al enviar factura fiscal por correo', [
                'id_pago_compra' => $compra->id_pago_compra,
                'email'          => $emailDestino,
                'error'          => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', 'No se pudo enviar la factura por correo: ' . $e->getMessage());
        }
    }

    public function showVenta($id)
    {
        $venta = PagoCompra::with([
            'pagoItems.item.imagenes',
            'pagoItems.item.usuario.direcciones.provincia',
            'pagoItems.item.usuario.direcciones.municipio',
            'pagoItems.item.categoria',
            'carrito.usuario',
            'trazabilidad.admin',
            'tarjeta',
            'proveedorPago',
            'direccion.provincia',
            'direccion.municipio',
        ])->findOrFail($id);

        $estados = AdminComprasService::ESTADOS_COMPRA;

        return view('admin.ventas.show', compact('venta', 'estados'));
    }

    public function showIntercambio($id)
    {
        if (is_numeric($id)) {
            $hashed = \App\Helpers\HashIdHelper::encode((int)$id);
            return redirect()->route('admin.intercambios.show', $hashed);
        }

        $realId = \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            abort(404);
        }

        $intercambio = Negociacion::with([
            'item.imagenes',
            'item.usuario',
            'usuario.direcciones.provincia',
            'usuario.direcciones.municipio',
            'usuarioReceptor.direcciones.provincia',
            'usuarioReceptor.direcciones.municipio',
            'trazabilidad.admin',
            'pagoEnvios.tarjeta',
            'pagoEnvios.usuario',
        ])->findOrFail($realId);

        $itemsOfrecidos = collect();
        if (!empty($intercambio->items_ofrecidos)) {
            $itemsOfrecidos = \App\Models\Item::whereIn('id_item', $intercambio->items_ofrecidos)
                ->with('imagenes')
                ->get();
        }

        $estados = AdminComprasService::ESTADOS_INTERCAMBIO;

        return view('admin.intercambios.show', compact('intercambio', 'itemsOfrecidos', 'estados'));
    }

    public function enviarTrackingIntercambio(Request $request, $id)
    {
        $request->validate([
            'estado'        => 'required|in:' . implode(',', AdminComprasService::ESTADOS_INTERCAMBIO),
            'tracking_code' => 'required|string|max:100',
        ]);

        $realId = is_numeric($id) ? (int)$id : \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            abort(404);
        }

        $intercambio = Negociacion::findOrFail($realId);

        // Construir URL de rastreo
        $baseUrl = rtrim(env('TRACKING_BASE_URL', 'https://tracking.transporteblanco.do/rastreo'), '/');
        $trackingUrl = $baseUrl . '/' . $request->tracking_code;

        // Actualizar estado + trazabilidad
        $this->adminComprasService->actualizarEstadoIntercambio(
            $intercambio->id_negociacion,
            $request->estado,
            'Tracking enviado: ' . $request->tracking_code,
            auth()->id()
        );

        // Guardar tracking en el intercambio
        $intercambio->update([
            'tracking_code' => $request->tracking_code,
            'tracking_url'  => $trackingUrl,
        ]);

        // Notificar a ambos usuarios (emisor y receptor) vía evento
        $emisor = $intercambio->usuario;
        $receptor = $intercambio->usuarioReceptor;
        
        $texto = "El envío de tu intercambio #{$intercambio->id_negociacion} fue actualizado a \"" . ucfirst($request->estado) . "\". Rastreo: {$trackingUrl}";
        
        if ($emisor) {
            event(new NuevaNotificacion($texto, $emisor->id));
        }
        if ($receptor) {
            event(new NuevaNotificacion($texto, $receptor->id));
        }

        return redirect()->route('admin.intercambios.show', \App\Helpers\HashIdHelper::encode($realId))
            ->with('success', 'Tracking del intercambio enviado correctamente.');
    }

    public function actualizarEstadoIntercambio(Request $request, $id)
    {
        $request->validate([
            'estado' => 'required|in:' . implode(',', AdminComprasService::ESTADOS_INTERCAMBIO),
            'nota'   => 'nullable|string|max:500',
        ]);

        $realId = is_numeric($id) ? (int)$id : \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            abort(404);
        }

        $this->adminComprasService->actualizarEstadoIntercambio(
            $realId, $request->estado, $request->nota, auth()->id()
        );

        $redirect = redirect()->back();
        if ($request->estado === 'en_envio') {
            $redirect->with('download_pdf_url', route('admin.intercambios.pdf', \App\Helpers\HashIdHelper::encode($realId)));
        }

        return $redirect->with('success', 'Estado del intercambio actualizado.');
    }

    public function descargarPdf($id)
    {
        $compra = PagoCompra::with([
            'pagoItems.item.usuario.direcciones.provincia',
            'pagoItems.item.usuario.direcciones.municipio',
            'pagoItems.item.categoria',
            'carrito.usuario',
            'direccion.provincia',
            'direccion.municipio',
        ])->findOrFail($id);

        if (request()->has('preview')) {
            return view('admin.compras.pdf', compact('compra'));
        }

        $pdf = Pdf::loadView('admin.compras.pdf', compact('compra'));
        
        if (request()->has('save_to_desktop')) {
            $desktopPath = 'C:\\Users\\iperez\\Desktop\\solicitudes transporte';
            if (!file_exists($desktopPath)) {
                mkdir($desktopPath, 0777, true);
            }
            $fileName = "envio-orden-{$id}.pdf";
            $pdf->save($desktopPath . '\\' . $fileName);
            return response()->json(['success' => true, 'message' => 'El PDF se ha guardado correctamente en: ' . $desktopPath . '\\' . $fileName]);
        }

        return $pdf->download("envio-orden-{$id}.pdf");
    }

    public function descargarIntercambioPdf($id)
    {
        $realId = is_numeric($id) ? (int)$id : \App\Helpers\HashIdHelper::decode($id);
        if (!$realId) {
            abort(404);
        }

        $intercambio = Negociacion::with([
            'item.imagenes',
            'item.usuario',
            'usuario.direcciones.provincia',
            'usuario.direcciones.municipio',
            'usuarioReceptor.direcciones.provincia',
            'usuarioReceptor.direcciones.municipio',
            'trazabilidad.admin',
            'pagoEnvios.tarjeta',
            'pagoEnvios.usuario',
        ])->findOrFail($realId);

        $itemsOfrecidos = collect();
        if (!empty($intercambio->items_ofrecidos)) {
            $itemsOfrecidos = \App\Models\Item::whereIn('id_item', $intercambio->items_ofrecidos)
                ->with('imagenes')
                ->get();
        }

        $hashedId = \App\Helpers\HashIdHelper::encode($realId);

        if (request()->has('preview')) {
            return view('admin.intercambios.pdf', compact('intercambio', 'itemsOfrecidos', 'hashedId'));
        }

        $pdf = Pdf::loadView('admin.intercambios.pdf', compact('intercambio', 'itemsOfrecidos', 'hashedId'));
        
        if (request()->has('save_to_desktop')) {
            $desktopPath = 'C:\\Users\\iperez\\Desktop\\solicitudes transporte';
            if (!file_exists($desktopPath)) {
                mkdir($desktopPath, 0777, true);
            }
            $fileName = "detalle-intercambio-{$hashedId}.pdf";
            $pdf->save($desktopPath . '\\' . $fileName);
            return response()->json(['success' => true, 'message' => 'El PDF se ha guardado correctamente en: ' . $desktopPath . '\\' . $fileName]);
        }

        return $pdf->download("detalle-intercambio-{$hashedId}.pdf");
    }
}

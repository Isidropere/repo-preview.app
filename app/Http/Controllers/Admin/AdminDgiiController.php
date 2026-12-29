<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DgiiComprobanteEcf;
use App\Models\DgiiSecuenciaEncf;
use App\Models\PagoCompra;
use App\Models\PagoRegistroTalento;
use App\Services\DGII\DgiiAuthService;
use App\Services\DGII\DgiiCertificadoService;
use App\Services\DGII\DgiiEcfClientService;
use App\Services\DGII\DgiiEmissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminDgiiController extends Controller
{
    public function index(Request $request, DgiiCertificadoService $certService)
    {
        $ambienteActual = (string) config('dgii.env', 'testecf');
        $envFiltro = $request->input('ambiente', $ambienteActual);

        $secuencias = DgiiSecuenciaEncf::query()
            ->when($envFiltro && $envFiltro !== 'todos', fn ($q) => $q->where('ambiente', $envFiltro))
            ->orderByDesc('activo')
            ->orderBy('tipo_ecf')
            ->orderBy('desde')
            ->get();

        $query = DgiiComprobanteEcf::query()->orderByDesc('id');
        if ($envFiltro && $envFiltro !== 'todos') {
            $query->where('ambiente', $envFiltro);
        }
        if ($request->filled('estado')) {
            $query->where('estado_dgii', $request->input('estado'));
        }
        if ($request->filled('tipo_ecf')) {
            $query->where('tipo_ecf', $request->input('tipo_ecf'));
        }
        if ($request->filled('buscar')) {
            $buscar = trim((string) $request->input('buscar'));
            $query->where(function ($q) use ($buscar) {
                $q->where('encf', 'like', "%{$buscar}%")
                    ->orWhere('track_id', 'like', "%{$buscar}%")
                    ->orWhere('rnc_receptor', 'like', "%{$buscar}%")
                    ->orWhere('referencia_id', 'like', "%{$buscar}%");
            });
        }

        $comprobantes = $query->paginate(20)->withQueryString();

        $baseStats = DgiiComprobanteEcf::query()
            ->when($envFiltro && $envFiltro !== 'todos', fn ($q) => $q->where('ambiente', $envFiltro));

        $stats = [
            'total'        => (clone $baseStats)->count(),
            'aceptados'    => (clone $baseStats)->whereIn('estado_dgii', [
                DgiiComprobanteEcf::ESTADO_ACEPTADO,
                DgiiComprobanteEcf::ESTADO_ACEPTADO_CONDICIONAL,
            ])->count(),
            'en_proceso'   => (clone $baseStats)->where('estado_dgii', DgiiComprobanteEcf::ESTADO_EN_PROCESO)->count(),
            'contingencia' => (clone $baseStats)->where('estado_dgii', DgiiComprobanteEcf::ESTADO_CONTINGENCIA)->count(),
            'rechazados'   => (clone $baseStats)->where('estado_dgii', DgiiComprobanteEcf::ESTADO_RECHAZADO)->count(),
        ];

        $certMeta = null;
        $certError = null;
        try {
            $certMeta = $certService->diagnosticar();
        } catch (\Throwable $e) {
            $certError = $e->getMessage();
        }

        // Pagos aprobados recientes pendientes de e-NCF para emisión rápida en 1 clic
        $comprasPendientes = PagoCompra::query()
            ->whereIn('estatus', ['aprobado', 'enviado', 'entregado'])
            ->where('total', '>', 0)
            ->whereNull('ncf')
            ->orderByDesc('fecha')
            ->limit(10)
            ->get();

        $talentosPendientes = PagoRegistroTalento::query()
            ->with('item')
            ->where('estatus', 'aprobado')
            ->where('monto_pagado', '>', 0)
            ->whereNull('ncf')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        return view('admin.dgii.index', compact(
            'ambienteActual',
            'envFiltro',
            'secuencias',
            'comprobantes',
            'stats',
            'certMeta',
            'certError',
            'comprasPendientes',
            'talentosPendientes'
        ));
    }

    public function storeSecuencia(Request $request)
    {
        $validated = $request->validate([
            'ambiente'           => 'required|in:testecf,certecf,ecf',
            'tipo_ecf'           => 'required|in:31,32,33,34,41,43,44,45',
            'desde'              => 'required|integer|min:1|max:9999999999',
            'hasta'              => 'required|integer|gte:desde|max:9999999999',
            'secuencia_actual'   => 'nullable|integer|min:0|lte:hasta',
            'fecha_autorizacion' => 'nullable|date',
            'fecha_vencimiento'  => 'nullable|date',
            'notas'              => 'nullable|string|max:255',
        ]);

        $solapado = DgiiSecuenciaEncf::query()
            ->where('ambiente', $validated['ambiente'])
            ->where('tipo_ecf', $validated['tipo_ecf'])
            ->where('prefijo', 'E')
            ->where(function ($q) use ($validated) {
                $q->where('desde', '<=', $validated['hasta'])
                    ->where('hasta', '>=', $validated['desde']);
            })
            ->exists();

        if ($solapado) {
            return back()
                ->withInput()
                ->with('error', 'El rango indicado se solapa con otra secuencia existente para ese ambiente y tipo de e-CF.');
        }

        DgiiSecuenciaEncf::create([
            'ambiente'           => $validated['ambiente'],
            'tipo_ecf'           => $validated['tipo_ecf'],
            'prefijo'            => 'E',
            'desde'              => (int) $validated['desde'],
            'hasta'              => (int) $validated['hasta'],
            'secuencia_actual'   => (int) ($validated['secuencia_actual'] ?? 0),
            'fecha_autorizacion' => $validated['fecha_autorizacion'] ?? null,
            'fecha_vencimiento'  => $validated['fecha_vencimiento'] ?? null,
            'activo'             => true,
            'notas'              => $validated['notas'] ?? null,
        ]);

        return back()->with('success', "Secuencia E{$validated['tipo_ecf']} ({$validated['desde']} - {$validated['hasta']}) registrada correctamente.");
    }

    public function toggleSecuencia(int $id)
    {
        $secuencia = DgiiSecuenciaEncf::findOrFail($id);
        $secuencia->activo = !$secuencia->activo;
        $secuencia->save();

        return back()->with('success', 'Estado de secuencia actualizado.');
    }

    public function anularRango(Request $request, int $id, DgiiEmissionService $emissionService)
    {
        $secuencia = DgiiSecuenciaEncf::findOrFail($id);
        $validated = $request->validate([
            'desde_num' => 'required|integer|min:1|max:9999999999',
            'hasta_num' => 'required|integer|gte:desde_num|max:9999999999',
        ]);

        $desdeEncf = DgiiSecuenciaEncf::formatearEncf($secuencia->prefijo, $secuencia->tipo_ecf, (int) $validated['desde_num']);
        $hastaEncf = DgiiSecuenciaEncf::formatearEncf($secuencia->prefijo, $secuencia->tipo_ecf, (int) $validated['hasta_num']);

        try {
            $res = $emissionService->anularSecuenciaNoEnviada(
                $secuencia->tipo_ecf,
                $desdeEncf,
                $hastaEncf,
                $secuencia->ambiente
            );

            $msg = "ANECF {$desdeEncf} - {$hastaEncf} enviado a DGII (HTTP {$res['http_status']}): "
                . json_encode($res['body'], JSON_UNESCAPED_UNICODE);

            return back()->with(!empty($res['success']) ? 'success' : 'error', $msg);
        } catch (\Throwable $e) {
            return back()->with('error', 'Error enviando ANECF a DGII: ' . $e->getMessage());
        }
    }

    public function emitir(Request $request, DgiiEmissionService $emissionService)
    {
        $validated = $request->validate([
            'referencia_tipo' => 'required|in:pago_compra,pago_registro_talento,pago_envio_intercambio,solicitud_transporte',
            'referencia_id'   => 'required|string|max:64',
            'ambiente'        => 'nullable|in:testecf,certecf,ecf',
        ]);

        try {
            $comprobante = $emissionService->emitirParaReferencia(
                $validated['referencia_tipo'],
                $validated['referencia_id'],
                $validated['ambiente'] ?? null,
                true
            );

            $resumen = "Comprobante {$comprobante->encf} procesado — estado DGII: "
                . strtoupper($comprobante->estado_dgii)
                . ($comprobante->track_id ? " (TrackId: {$comprobante->track_id})" : '');

            if ($comprobante->contingencia) {
                return back()->with('error', $resumen . '. En contingencia: ' . $comprobante->motivo_contingencia);
            }
            if ($comprobante->estado_dgii === DgiiComprobanteEcf::ESTADO_RECHAZADO) {
                return back()->with('error', $resumen . '. Motivo DGII: ' . $comprobante->ultimo_error);
            }

            return back()->with('success', $resumen);
        } catch (\Throwable $e) {
            return back()->with('error', 'No se pudo emitir el e-CF: ' . $e->getMessage());
        }
    }

    public function sincronizar(int $id, DgiiEmissionService $emissionService)
    {
        $comprobante = DgiiComprobanteEcf::findOrFail($id);

        try {
            $actualizado = $emissionService->sincronizarEstado($comprobante);
            $extra = $actualizado->estado_dgii === DgiiComprobanteEcf::ESTADO_PENDIENTE
                ? ' — La DGII aún no registra este e-NCF. Usa "Reintentar" para enviarlo.'
                : ($actualizado->ultimo_error ? " ({$actualizado->ultimo_error})" : '');

            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])->with(
                $actualizado->estado_dgii === DgiiComprobanteEcf::ESTADO_RECHAZADO ? 'error' : 'success',
                "Consulta DGII para {$actualizado->encf}: " . strtoupper(str_replace('_', ' ', $actualizado->estado_dgii)) . $extra
            );
        } catch (\Throwable $e) {
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])
                ->with('error', "Error consultando DGII para {$comprobante->encf}: " . $e->getMessage());
        }
    }

    public function reintentar(int $id, DgiiEmissionService $emissionService)
    {
        $comprobante = DgiiComprobanteEcf::findOrFail($id);

        try {
            $actualizado = $emissionService->reintentarEnvio($comprobante, true);
            $motivo = $actualizado->ultimo_error ? " ({$actualizado->ultimo_error})" : '';
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])->with(
                in_array($actualizado->estado_dgii, [DgiiComprobanteEcf::ESTADO_RECHAZADO, DgiiComprobanteEcf::ESTADO_CONTINGENCIA], true) ? 'error' : 'success',
                "Reintento completado para {$actualizado->encf}: " . strtoupper(str_replace('_', ' ', $actualizado->estado_dgii)) . $motivo
            );
        } catch (\Throwable $e) {
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])
                ->with('error', "Error reintentando {$comprobante->encf}: " . $e->getMessage());
        }
    }

    public function emitirEspecial(Request $request, DgiiEmissionService $emissionService)
    {
        $validated = $request->validate([
            'tipo_ecf'              => 'required|in:41,43,44,45',
            'ambiente'              => 'nullable|in:testecf,certecf,ecf',
            'rnc_receptor'          => 'nullable|string|max:15',
            'razon_social_receptor' => 'nullable|string|max:150',
            'concepto'              => 'required|string|max:80',
            'monto_neto'            => 'required|numeric|min:0.01',
            'aplica_itbis'          => 'nullable|boolean',
        ]);

        try {
            $comp = $emissionService->emitirManualTipoEspecial([
                'tipo_ecf'              => $validated['tipo_ecf'],
                'ambiente'              => $validated['ambiente'] ?: (string) config('dgii.env', 'testecf'),
                'rnc_receptor'          => $validated['rnc_receptor'] ?? null,
                'razon_social_receptor' => $validated['razon_social_receptor'] ?? null,
                'concepto'              => $validated['concepto'],
                'monto_neto'            => $validated['monto_neto'],
                'aplica_itbis'          => $request->boolean('aplica_itbis'),
            ]);

            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])->with(
                $comp->contingencia || $comp->estado_dgii === DgiiComprobanteEcf::ESTADO_RECHAZADO ? 'error' : 'success',
                "Comprobante {$comp->encf} emitido por RD$ " . number_format((float) $comp->monto_total, 2) . ' — estado: ' . strtoupper(str_replace('_', ' ', $comp->estado_dgii))
            );
        } catch (\Throwable $e) {
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])
                ->with('error', 'No se pudo emitir comprobante especial: ' . $e->getMessage());
        }
    }

    public function emitirNotaCredito(Request $request, int $id, DgiiEmissionService $emissionService)
    {
        $origen = DgiiComprobanteEcf::findOrFail($id);
        $validated = $request->validate([
            'codigo_modificacion' => 'required|integer|in:1,2,3',
            'razon_modificacion'  => 'required|string|max:90',
            'nuevo_monto'         => 'nullable|required_if:codigo_modificacion,3|numeric|min:0.01',
        ]);

        try {
            $nc = $emissionService->emitirNotaCredito($origen, $validated);
            $etiqueta = $nc->tipo_ecf === '33' ? 'Nota de Débito (E33)' : 'Nota de Crédito (E34)';
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])->with(
                $nc->contingencia || $nc->estado_dgii === DgiiComprobanteEcf::ESTADO_RECHAZADO ? 'error' : 'success',
                "{$etiqueta} {$nc->encf} (ref. {$origen->encf}) emitida por RD$ " . number_format((float) $nc->monto_total, 2) . " — estado: " . strtoupper(str_replace('_', ' ', $nc->estado_dgii))
            );
        } catch (\Throwable $e) {
            return redirect()->route('admin.dgii.index', ['#monitor-comprobantes'])
                ->with('error', 'No se pudo emitir la nota de ajuste: ' . $e->getMessage());
        }
    }

    public function descargarXml(int $id, string $formato = 'ecf')
    {
        $comprobante = DgiiComprobanteEcf::findOrFail($id);
        $path = $formato === 'rfce' && !empty($comprobante->xml_rfce_path)
            ? $comprobante->xml_rfce_path
            : $comprobante->xml_path;

        $disk = Storage::disk((string) config('dgii.xml_storage_disk', 'local'));
        abort_if(empty($path) || !$disk->exists($path), 404, 'Archivo XML DGII no encontrado en almacenamiento privado.');

        $sufijo = $formato === 'rfce' ? '_RFCE' : '';
        $fileName = "{$comprobante->rnc_emisor}{$comprobante->encf}{$sufijo}.xml";

        return response($disk->get($path), 200, [
            'Content-Type'        => 'application/xml; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ]);
    }

    public function diagnostico(Request $request, DgiiAuthService $authService, DgiiEcfClientService $client)
    {
        $env = $request->input('ambiente', config('dgii.env', 'testecf'));

        try {
            $auth = $authService->autenticar($env, true);
            if (empty($auth['success'])) {
                return back()->with('error', "Auth DGII ({$env}) falló (HTTP {$auth['http_status']}): " . json_encode($auth['body'], JSON_UNESCAPED_UNICODE));
            }

            $dir = $client->consultarDirectorio((string) config('dgii.rnc_emisor'), $env);
            $dirBody = json_encode($dir['body'], JSON_UNESCAPED_UNICODE);

            return back()->with(
                'success',
                "Conexión DGII ({$env}) OK: Token JWT emitido (expira: {$auth['expira']}). Directorio HTTP {$dir['http_status']}: {$dirBody}"
            );
        } catch (\Throwable $e) {
            return back()->with('error', "Error en diagnóstico DGII ({$env}): " . $e->getMessage());
        }
    }
}

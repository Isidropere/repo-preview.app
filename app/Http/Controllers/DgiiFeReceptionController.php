<?php

namespace App\Http\Controllers;

use App\Services\DGII\DgiiReceptionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Controlador público Emisor-Receptor conforme a la Especificación Técnica DGII:
 *   - GET  /fe/autenticacion/api/semilla
 *   - POST /fe/autenticacion/api/validacioncertificado
 *   - POST /fe/recepcion/api/ecf
 *   - POST /fe/aprobacioncomercial/api/aprobacioncomercial
 */
class DgiiFeReceptionController extends Controller
{
    public function __construct(
        private readonly DgiiReceptionService $receptionService,
    ) {}

    /**
     * GET /fe/autenticacion/api/semilla
     */
    public function semilla(): Response
    {
        $xml = $this->receptionService->generarSemillaXml();

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    /**
     * POST /fe/autenticacion/api/validacioncertificado
     */
    public function validarCertificado(Request $request)
    {
        $xml = $this->extraerXmlDePeticion($request);
        if ($xml === '') {
            return response()->json([
                'error'   => 'XML requerido',
                'mensaje' => 'Debe adjuntar el archivo XML de semilla firmado en el campo "xml".',
            ], 400);
        }

        try {
            $tokenData = $this->receptionService->validarSemillaFirmadaYGenerarToken($xml);
            return response()->json($tokenData, 200);
        } catch (\Throwable $e) {
            Log::warning('[DgiiFeReception] Error validando semilla firmada', [
                'ip'    => $request->ip(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error'   => 'Semilla inválida',
                'mensaje' => $e->getMessage(),
            ], 401);
        }
    }

    /**
     * POST /fe/recepcion/api/ecf
     * Recibe un e-CF firmado y responde con un Acuse de Recibo (ARECF) firmado en XML.
     */
    public function recepcionEcf(Request $request)
    {
        if (!$this->receptionService->validarTokenBearer($request->bearerToken())) {
            return response()->json([
                'error'   => 'No autorizado',
                'mensaje' => 'Token Bearer ausente, inválido o expirado.',
            ], 401);
        }

        $xml = $this->extraerXmlDePeticion($request);
        if ($xml === '') {
            return response()->json([
                'error'   => 'XML requerido',
                'mensaje' => 'Debe adjuntar el archivo e-CF XML en el campo "xml".',
            ], 400);
        }

        try {
            $res = $this->receptionService->procesarRecepcionEcf($xml, $request->ip());

            return response($res['arecf_xml'], 200, [
                'Content-Type'        => 'application/xml; charset=utf-8',
                'Content-Disposition' => 'inline; filename="' . $res['file_name'] . '"',
            ]);
        } catch (\Throwable $e) {
            Log::error('[DgiiFeReception] Error procesando recepción e-CF', [
                'ip'    => $request->ip(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error'   => 'Error interno procesando e-CF',
                'mensaje' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /fe/aprobacioncomercial/api/aprobacioncomercial
     * Recibe una Aprobación/Rechazo Comercial (ACECF) firmada.
     */
    public function aprobacionComercial(Request $request)
    {
        if (!$this->receptionService->validarTokenBearer($request->bearerToken())) {
            return response()->json([
                'error'   => 'No autorizado',
                'mensaje' => 'Token Bearer ausente, inválido o expirado.',
            ], 401);
        }

        $xml = $this->extraerXmlDePeticion($request);
        if ($xml === '') {
            return response()->json([
                'error'   => 'XML requerido',
                'mensaje' => 'Debe adjuntar el archivo ACECF XML en el campo "xml".',
            ], 400);
        }

        try {
            $res = $this->receptionService->procesarAprobacionComercialRecibida($xml, $request->ip());

            return response()->json([
                'codigo'  => $res['codigo'],
                'estado'  => $res['ok'] ? 'Aprobacion Comercial Recibida' : 'Rechazado',
                'mensaje' => $res['mensaje'],
            ], $res['ok'] ? 200 : 400);
        } catch (\Throwable $e) {
            Log::error('[DgiiFeReception] Error procesando ACECF', [
                'ip'    => $request->ip(),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error'   => 'Error interno procesando ACECF',
                'mensaje' => $e->getMessage(),
            ], 500);
        }
    }

    private function extraerXmlDePeticion(Request $request): string
    {
        if ($request->hasFile('xml') && $request->file('xml')->isValid()) {
            return (string) file_get_contents($request->file('xml')->getRealPath());
        }

        // Fallback si el emisor sube el archivo bajo cualquier otro nombre de campo multipart
        foreach ($request->allFiles() as $file) {
            if ($file && $file->isValid()) {
                return (string) file_get_contents($file->getRealPath());
            }
        }

        $field = $request->input('xml');
        if (is_string($field) && trim($field) !== '') {
            return $field;
        }

        $raw = (string) $request->getContent();
        return trim($raw) !== '' ? $raw : '';
    }
}

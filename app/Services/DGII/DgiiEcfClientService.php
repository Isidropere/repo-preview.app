<?php

namespace App\Services\DGII;

use App\Models\DgiiComprobanteEcf;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente HTTP oficial para los Web Services REST de Facturación Electrónica (e-CF) de la DGII.
 *
 * Basado en la Descripción Técnica de Servicios DGII:
 *   - Recepción e-CF (`POST /api/facturaselectronicas`) -> retorna `trackId`
 *   - Recepción RFCE < RD$250k (`POST /api/recepcion/ecf`) -> validación síncrona
 *   - Consulta Resultado (`GET /api/consultas/estado?trackid=...`)
 *   - Consulta Estado (`GET /api/consultas/estado?rncemisor=...`)
 *   - Consulta RFCE (`GET /api/Consultas/Consulta?...`)
 *   - Consulta TrackIds (`GET /api/trackids/consulta?...`)
 *   - Anulación e-NCF (`POST /api/operaciones/anularrango`)
 *   - Directorio (`GET /api/consultas/obtenerdirectorioporrnc` / `/listado`)
 *   - Estatus Servicios (`GET https://statusecf.dgii.gov.do/api/EstatusServicios/ObtenerEstatus`)
 */
class DgiiEcfClientService
{
    public function __construct(
        private readonly DgiiAuthService $authService,
    ) {}

    /**
     * Envía un e-CF completo firmado digitalmente (E31, E34 o E32 >= RD$250,000).
     */
    public function enviarEcf(string $xmlFirmado, string $fileName, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['recepcion_base'], '/') . '/api/facturaselectronicas';

        $res = $this->enviarMultipartXml($url, $xmlFirmado, $fileName, $env);
        $body = $res['body'];

        return [
            'success'     => $res['ok'] && !empty($body['trackId']),
            'http_status' => $res['http_status'],
            'ambiente'    => $cfg['key'],
            'track_id'    => $body['trackId'] ?? null,
            'error'       => $body['error'] ?? null,
            'mensaje'     => $body['mensaje'] ?? null,
            'body'        => $body,
        ];
    }

    /**
     * Envía un Resumen de Factura de Consumo Electrónica (< RD$250,000) firmado.
     */
    public function enviarRfce(string $rfceXmlFirmado, string $fileName, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['rfce_base'], '/') . '/api/recepcion/ecf';

        $res = $this->enviarMultipartXml($url, $rfceXmlFirmado, $fileName, $env);
        $body = $res['body'];

        $codigo = isset($body['codigo']) && is_numeric($body['codigo']) ? (int) $body['codigo'] : null;
        $estadoTxt = isset($body['estado']) ? (string) $body['estado'] : null;
        $estadoNorm = DgiiComprobanteEcf::mapearCodigoDgiiAEstado($codigo, $estadoTxt);

        return [
            'success'             => $res['ok'] && in_array($estadoNorm, [
                DgiiComprobanteEcf::ESTADO_ACEPTADO,
                DgiiComprobanteEcf::ESTADO_ACEPTADO_CONDICIONAL,
            ], true),
            'http_status'         => $res['http_status'],
            'ambiente'            => $cfg['key'],
            'codigo'              => $codigo,
            'estado'              => $estadoTxt,
            'estado_normalizado'  => $estadoNorm,
            'encf'                => $body['encf'] ?? null,
            'secuencia_utilizada' => isset($body['secuenciaUtilizada']) ? (bool) $body['secuenciaUtilizada'] : null,
            'mensajes'            => $body['mensajes'] ?? [],
            'body'                => $body,
        ];
    }

    /**
     * Consulta el estado de procesamiento de un e-CF enviado mediante su TrackId.
     */
    public function consultarResultado(string $trackId, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['consulta_res'], '/') . '/api/consultas/estado';

        $res = $this->consultarGet($url, ['trackid' => $trackId], $env);
        $body = $res['body'];

        $codigo = isset($body['codigo']) && is_numeric($body['codigo']) ? (int) $body['codigo'] : null;
        $estadoTxt = isset($body['estado']) ? (string) $body['estado'] : null;

        return [
            'success'             => $res['ok'],
            'http_status'         => $res['http_status'],
            'ambiente'            => $cfg['key'],
            'track_id'            => $body['trackId'] ?? $trackId,
            'codigo'              => $codigo,
            'estado'              => $estadoTxt,
            'estado_normalizado'  => DgiiComprobanteEcf::mapearCodigoDgiiAEstado($codigo, $estadoTxt),
            'encf'                => $body['eNCF'] ?? $body['encf'] ?? null,
            'secuencia_utilizada' => isset($body['secuenciaUtilizada']) ? (bool) $body['secuenciaUtilizada'] : null,
            'fecha_recepcion'     => $body['fechaRecepcion'] ?? null,
            'mensajes'            => $body['mensajes'] ?? [],
            'body'                => $body,
        ];
    }

    /**
     * Consulta la validez de un e-CF específico mediante RNC emisor, e-NCF y campos condicionales.
     */
    public function consultarEstado(
        string $rncEmisor,
        string $encf,
        ?string $rncComprador = null,
        ?string $codigoSeguridad = null,
        ?string $env = null,
    ): array {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['consulta_estado'], '/') . '/api/consultas/estado';

        $query = array_filter([
            'rncemisor'       => $rncEmisor,
            'ncfelectronico'  => $encf,
            'rnccomprador'    => $rncComprador,
            'codigoseguridad' => $codigoSeguridad,
        ], static fn ($v) => $v !== null && $v !== '');

        $res = $this->consultarGet($url, $query, $env);
        $body = $res['body'];
        $codigo = isset($body['codigo']) && is_numeric($body['codigo']) ? (int) $body['codigo'] : null;
        $estadoTxt = isset($body['estado']) ? (string) $body['estado'] : null;

        return [
            'success'            => $res['ok'],
            'http_status'        => $res['http_status'],
            'ambiente'           => $cfg['key'],
            'codigo'             => $codigo,
            'estado'             => $estadoTxt,
            'estado_normalizado' => DgiiComprobanteEcf::mapearCodigoDgiiAEstado($codigo, $estadoTxt),
            'body'               => $body,
        ];
    }

    /**
     * Consulta la validez de un RFCE (< RD$250k) mediante RNC emisor, e-NCF y código de seguridad.
     */
    public function consultarRfce(
        string $rncEmisor,
        string $encf,
        string $codigoSeguridad,
        ?string $env = null,
    ): array {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['consulta_rfce'], '/') . '/api/Consultas/Consulta';

        $res = $this->consultarGet($url, [
            'RNC_Emisor'        => $rncEmisor,
            'ENCF'              => $encf,
            'Cod_Seguridad_eCF' => $codigoSeguridad,
        ], $env);

        $body = $res['body'];
        $codigo = isset($body['codigo']) && is_numeric($body['codigo']) ? (int) $body['codigo'] : null;
        $estadoTxt = isset($body['estado']) ? (string) $body['estado'] : null;

        return [
            'success'             => $res['ok'],
            'http_status'         => $res['http_status'],
            'ambiente'            => $cfg['key'],
            'codigo'              => $codigo,
            'estado'              => $estadoTxt,
            'estado_normalizado'  => DgiiComprobanteEcf::mapearCodigoDgiiAEstado($codigo, $estadoTxt),
            'secuencia_utilizada' => isset($body['secuenciaUtilizada']) ? (bool) $body['secuenciaUtilizada'] : null,
            'mensajes'            => $body['mensajes'] ?? [],
            'body'                => $body,
        ];
    }

    /**
     * Obtiene todos los TrackIds asociados a un e-NCF del emisor.
     */
    public function consultarTrackIds(string $rncEmisor, string $encf, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['consulta_trackids'], '/') . '/api/trackids/consulta';

        return $this->consultarGet($url, [
            'rncemisor' => $rncEmisor,
            'encf'      => $encf,
        ], $env);
    }

    /**
     * Envía un XML ACECF (Aprobación Comercial) firmado ante la DGII.
     */
    public function enviarAprobacionComercial(string $acecfXmlFirmado, string $fileName, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['aprobacion_base'], '/') . '/api/aprobacioncomercial';

        $res = $this->enviarMultipartXml($url, $acecfXmlFirmado, $fileName, $env);
        $body = $res['body'];

        return [
            'success'     => $res['ok'],
            'http_status' => $res['http_status'],
            'ambiente'    => $cfg['key'],
            'codigo'      => isset($body['codigo']) && is_numeric($body['codigo']) ? (int) $body['codigo'] : null,
            'estado'      => isset($body['estado']) ? (string) $body['estado'] : null,
            'mensajes'    => $body['mensajes'] ?? [],
            'body'        => $body,
        ];
    }

    /**
     * Envía un XML ANECF firmado para anular rangos de secuencias no utilizadas.
     */
    public function anularEncf(string $anecfXmlFirmado, string $fileName, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $url = rtrim($cfg['anulacion_base'], '/') . '/api/operaciones/anularrango';

        $res = $this->enviarMultipartXml($url, $anecfXmlFirmado, $fileName, $env);

        return [
            'success'     => $res['ok'],
            'http_status' => $res['http_status'],
            'ambiente'    => $cfg['key'],
            'body'        => $res['body'],
        ];
    }

    /**
     * Consulta el Directorio de Contribuyentes Electrónicos de la DGII (por RNC o listado completo).
     */
    public function consultarDirectorio(?string $rnc = null, ?string $env = null): array
    {
        $cfg = $this->authService->configuracionAmbiente($env);
        $base = rtrim($cfg['directorio_base'], '/');

        if ($rnc !== null && trim($rnc) !== '') {
            return $this->consultarGet(
                $base . '/api/consultas/obtenerdirectorioporrnc',
                ['RNC' => preg_replace('/\D/', '', $rnc)],
                $env
            );
        }

        return $this->consultarGet($base . '/api/consultas/listado', [], $env);
    }

    /**
     * Consulta el servicio oficial de disponibilidad DGII (requiere DGII_STATUS_API_KEY si aplica).
     */
    public function consultarEstatusServicios(?string $apiKey = null): array
    {
        $base = rtrim((string) config('dgii.status_base', 'https://statusecf.dgii.gov.do'), '/');
        $key = $apiKey ?? (string) config('dgii.status_api_key', '');
        $timeout = (int) config('dgii.timeout', 25);

        $req = Http::acceptJson()->timeout($timeout);
        if ($key !== '') {
            $req = $req->withHeaders(['Authorization' => $key]);
        }

        $resp = $req->get($base . '/api/EstatusServicios/ObtenerEstatus');

        return [
            'ok'          => $resp->successful(),
            'http_status' => $resp->status(),
            'body'        => $this->decodificarRespuesta($resp),
        ];
    }

    private function enviarMultipartXml(string $url, string $xmlFirmado, string $fileName, ?string $env = null): array
    {
        return $this->ejecutarConToken(
            $env,
            function (string $token) use ($url, $xmlFirmado, $fileName): Response {
                return Http::withToken($token)
                    ->acceptJson()
                    ->timeout((int) config('dgii.timeout', 25))
                    ->attach('xml', $xmlFirmado, $fileName, ['Content-Type' => 'text/xml'])
                    ->post($url);
            }
        );
    }

    private function consultarGet(string $url, array $query = [], ?string $env = null): array
    {
        return $this->ejecutarConToken(
            $env,
            function (string $token) use ($url, $query): Response {
                return Http::withToken($token)
                    ->acceptJson()
                    ->timeout((int) config('dgii.timeout', 25))
                    ->get($url, $query);
            }
        );
    }

    /**
     * Ejecuta petición HTTP autenticada ante DGII, renovando JWT automáticamente ante HTTP 401.
     */
    private function ejecutarConToken(?string $env, callable $call): array
    {
        $auth = $this->authService->autenticar($env, false);
        if (empty($auth['success']) || empty($auth['token'])) {
            throw new RuntimeException(
                'No fue posible obtener token JWT DGII: ' . json_encode($auth['body'] ?? $auth, JSON_UNESCAPED_UNICODE)
            );
        }

        /** @var Response $resp */
        $resp = $call((string) $auth['token']);

        // Si el token expiró antes del margen en caché, renovamos forzando nueva Semilla una vez
        if ($resp->status() === 401) {
            $authRenovado = $this->authService->autenticar($env, true);
            if (!empty($authRenovado['success']) && !empty($authRenovado['token'])) {
                $resp = $call((string) $authRenovado['token']);
            }
        }

        return [
            'ok'          => $resp->successful(),
            'http_status' => $resp->status(),
            'body'        => $this->decodificarRespuesta($resp),
        ];
    }

    private function decodificarRespuesta(Response $resp): mixed
    {
        $json = $resp->json();

        return $json !== null ? $json : $resp->body();
    }
}

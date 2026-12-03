<?php

namespace App\Services\DGII;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente de autenticación DGII (Semilla XML -> Firma XMLDSig -> ValidarSemilla -> Bearer JWT).
 */
class DgiiAuthService
{
    public function __construct(
        private DgiiXmlSignerService $signer,
    ) {}

    /**
     * Obtiene configuración del ambiente DGII solicitado ('testecf', 'certecf', 'ecf').
     */
    public function configuracionAmbiente(?string $env = null): array
    {
        $envKey = $env ?: (string) config('dgii.env', 'testecf');
        $envs = config('dgii.environments', []);

        if (!isset($envs[$envKey])) {
            throw new RuntimeException("Ambiente DGII no soportado: {$envKey}");
        }

        return array_merge($envs[$envKey], ['key' => $envKey]);
    }

    /**
     * Descarga el XML de semilla desde DGII GET /api/Autenticacion/Semilla.
     */
    public function obtenerSemilla(?string $env = null): string
    {
        $cfg = $this->configuracionAmbiente($env);
        $url = rtrim($cfg['auth_base'], '/') . '/api/Autenticacion/Semilla';

        $response = Http::timeout((int) config('dgii.timeout', 25))
            ->accept('application/xml')
            ->get($url);

        if (!$response->successful()) {
            throw new RuntimeException(
                "Error al solicitar semilla DGII ({$response->status()}): " . $response->body()
            );
        }

        return $response->body();
    }

    /**
     * Envía la semilla firmada a POST /api/Autenticacion/ValidarSemilla y devuelve el resultado.
     */
    public function validarSemilla(string $xmlFirmado, ?string $env = null): array
    {
        $cfg = $this->configuracionAmbiente($env);
        $url = rtrim($cfg['auth_base'], '/') . '/api/Autenticacion/ValidarSemilla';

        $response = Http::timeout((int) config('dgii.timeout', 25))
            ->acceptJson()
            ->attach('xml', $xmlFirmado, 'semilla.xml', ['Content-Type' => 'text/xml'])
            ->post($url);

        $json = $response->json();

        return [
            'success'     => $response->successful() && !empty($json['token']),
            'ambiente'    => $cfg['key'],
            'http_status' => $response->status(),
            'token'       => $json['token'] ?? null,
            'expira'      => $json['expira'] ?? null,
            'expedido'    => $json['expedido'] ?? null,
            'body'        => $json ?? $response->body(),
        ];
    }

    /**
     * Orquesta el ciclo completo Semilla -> Firma -> Token JWT con caché automático.
     */
    public function autenticar(?string $env = null, bool $forzarRenovacion = false): array
    {
        $cfg = $this->configuracionAmbiente($env);
        $cacheKey = 'dgii_ecf_token_' . $cfg['key'];

        if (!$forzarRenovacion) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['token'])) {
                return array_merge($cached, ['from_cache' => true]);
            }
        }

        $semillaXml = $this->obtenerSemilla($cfg['key']);
        $semillaFirmada = $this->signer->firmarXml($semillaXml);
        $resultado = $this->validarSemilla($semillaFirmada, $cfg['key']);
        $resultado['from_cache'] = false;

        if ($resultado['success'] && !empty($resultado['token'])) {
            $ttlSegundos = 3000; // 50 minutos por defecto (el token suele durar 1h)
            if (!empty($resultado['expira'])) {
                try {
                    $segundosRestantes = Carbon::now('UTC')->diffInSeconds(Carbon::parse($resultado['expira'])->utc(), false);
                    if ($segundosRestantes > 120) {
                        $ttlSegundos = (int) ($segundosRestantes - 90);
                    }
                } catch (\Throwable) {
                    // Conservar TTL seguro de respaldo
                }
            }
            Cache::put($cacheKey, $resultado, $ttlSegundos);
        }

        return $resultado;
    }
}

<?php

namespace App\Console\Commands;

use App\Services\DGII\DgiiAuthService;
use App\Services\DGII\DgiiCertificadoService;
use Illuminate\Console\Command;

class DgiiProbarAuthCommand extends Command
{
    protected $signature = 'dgii:probar-auth {--env= : Ambiente DGII (testecf, certecf, ecf)} {--fresh : Ignorar token en caché}';
    protected $description = 'Verifica el certificado .p12 en PHP y prueba autenticación Semilla -> Token JWT ante la DGII';

    public function handle(
        DgiiCertificadoService $certService,
        DgiiAuthService $authService,
    ): int {
        $env = $this->option('env') ?: config('dgii.env', 'testecf');

        $this->info("=== Diagnóstico DGII e-CF ({$env}) ===");

        try {
            $meta = $certService->diagnosticar();
        } catch (\Throwable $e) {
            $this->error('Error leyendo certificado: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->line('Archivo .p12 : ' . $meta['archivo']);
        $this->line('OpenSSL PHP  : ' . $meta['openssl_php']);
        $this->line('Titular (CN) : ' . ($meta['cn'] ?? 'N/A'));
        $this->line('Identidad    : ' . ($meta['serial_identidad'] ?? 'N/A'));
        $this->line('Emisor       : ' . ($meta['emisor_cn'] ?? 'N/A'));
        $this->line('Vigente      : ' . ($meta['vigente'] ? 'SI' : 'NO') . " ({$meta['valido_desde_utc']} -> {$meta['valido_hasta_utc']})");

        $this->newLine();
        $this->info('Solicitando semilla, firmando XMLDSig y validando ante DGII...');

        try {
            $res = $authService->autenticar($env, (bool) $this->option('fresh'));
        } catch (\Throwable $e) {
            $this->error('Excepción en autenticación DGII: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->line('HTTP Status  : ' . ($res['http_status'] ?? 'N/A'));
        $this->line('Desde caché  : ' . (!empty($res['from_cache']) ? 'SI' : 'NO'));

        if (!empty($res['success'])) {
            $preview = substr((string) $res['token'], 0, 28) . '...';
            $this->info("Token JWT OK : {$preview}");
            $this->line('Expedido     : ' . ($res['expedido'] ?? 'N/A'));
            $this->line('Expira       : ' . ($res['expira'] ?? 'N/A'));
            return self::SUCCESS;
        }

        $this->warn('DGII rechazó la validación de semilla.');
        $this->line('Respuesta    : ' . json_encode($res['body'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return self::FAILURE;
    }
}

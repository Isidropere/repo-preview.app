<?php

namespace App\Console\Commands;

use App\Models\DgiiComprobanteEcf;
use App\Services\DGII\DgiiEmissionService;
use Illuminate\Console\Command;

class DgiiSincronizarPendientesCommand extends Command
{
    protected $signature = 'dgii:sincronizar-pendientes {--env= : Filtrar por ambiente DGII} {--limit=100 : Máximo de comprobantes por ejecución}';
    protected $description = 'Sincroniza TrackIds en proceso y reintenta comprobantes DGII en contingencia o pendientes de envío';

    public function handle(DgiiEmissionService $emissionService): int
    {
        $env = $this->option('env');
        $limit = max(1, (int) $this->option('limit'));

        $pendientes = DgiiComprobanteEcf::query()
            ->when($env, fn ($q) => $q->where('ambiente', $env))
            ->whereIn('estado_dgii', [
                DgiiComprobanteEcf::ESTADO_EN_PROCESO,
                DgiiComprobanteEcf::ESTADO_CONTINGENCIA,
                DgiiComprobanteEcf::ESTADO_PENDIENTE,
                DgiiComprobanteEcf::ESTADO_ERROR_TECNICO,
            ])
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($pendientes->isEmpty()) {
            $this->info('No hay comprobantes DGII pendientes de sincronización o reenvío.');
            return self::SUCCESS;
        }

        $ok = 0;
        $fail = 0;

        foreach ($pendientes as $comp) {
            try {
                $actualizado = $emissionService->sincronizarEstado($comp);
                $this->line("[{$actualizado->encf}] -> {$actualizado->estado_dgii}");
                $ok++;
            } catch (\Throwable $e) {
                $this->warn("[{$comp->encf}] Error: {$e->getMessage()}");
                $fail++;
            }
        }

        $this->info("Sincronización finalizada. Procesados: {$ok}, Errores: {$fail}.");

        return $fail > 0 ? self::FAILURE : self::SUCCESS;
    }
}

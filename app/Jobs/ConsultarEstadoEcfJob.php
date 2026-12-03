<?php

namespace App\Jobs;

use App\Models\DgiiComprobanteEcf;
use App\Services\DGII\DgiiEmissionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Job asíncrono que consulta el resultado de un TrackId ante DGII ConsultaResultado.
 */
class ConsultarEstadoEcfJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    /** @var int[] */
    public array $backoff = [5, 15, 30, 60, 120];

    public function __construct(
        public readonly int $comprobanteId,
    ) {}

    public function handle(DgiiEmissionService $emissionService): void
    {
        $comprobante = DgiiComprobanteEcf::find($this->comprobanteId);
        if (!$comprobante) {
            return;
        }

        if ($comprobante->esValidoFiscalmente()) {
            return;
        }

        $actualizado = $emissionService->sincronizarEstado($comprobante);

        if ($actualizado->estado_dgii === DgiiComprobanteEcf::ESTADO_EN_PROCESO && $this->attempts() < $this->tries) {
            $delay = $this->backoff[$this->attempts() - 1] ?? 30;
            $this->release($delay);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::warning('[ConsultarEstadoEcfJob] No se pudo completar consulta TrackId', [
            'comprobante_id' => $this->comprobanteId,
            'error'          => $exception->getMessage(),
        ]);
    }
}

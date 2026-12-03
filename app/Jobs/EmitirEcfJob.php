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
 * Job asíncrono que genera, firma y transmite el e-CF/RFCE a la DGII después del cobro aprobado.
 */
class EmitirEcfJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** @var int[] */
    public array $backoff = [15, 60, 300];

    public function __construct(
        public readonly string $referenciaTipo,
        public readonly string $referenciaId,
        public readonly ?string $ambiente = null,
    ) {}

    public function handle(DgiiEmissionService $emissionService): void
    {
        $comprobante = $emissionService->emitirParaReferencia(
            $this->referenciaTipo,
            $this->referenciaId,
            $this->ambiente,
            true
        );

        // Si quedó en contingencia por caída temporal de DGII, reprogramar con backoff mientras haya intentos
        if ($comprobante->estado_dgii === DgiiComprobanteEcf::ESTADO_CONTINGENCIA && $this->attempts() < $this->tries) {
            $delay = $this->backoff[$this->attempts() - 1] ?? 120;
            $this->release($delay);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('[EmitirEcfJob] Fallo definitivo al emitir comprobante DGII', [
            'referencia_tipo' => $this->referenciaTipo,
            'referencia_id'   => $this->referenciaId,
            'error'           => $exception->getMessage(),
        ]);
    }
}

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
 * Job asíncrono que genera, firma y transmite una Nota de Crédito Electrónica (E34)
 * ante la DGII tras procesarse una devolución o reembolso aprobado.
 */
class EmitirNotaCreditoEcfJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    /** @var int[] */
    public array $backoff = [15, 60, 300];

    public function __construct(
        public readonly int $comprobanteOrigenId,
        public readonly string $razonModificacion = 'Devolución / Anulación procesada',
        public readonly int $codigoModificacion = 1,
    ) {}

    public function handle(DgiiEmissionService $emissionService): void
    {
        $origen = DgiiComprobanteEcf::find($this->comprobanteOrigenId);
        if (!$origen || $origen->tipo_ecf === '34' || !$origen->esValidoFiscalmente()) {
            return;
        }

        $nc = $emissionService->emitirNotaCredito($origen, [
            'codigo_modificacion' => $this->codigoModificacion,
            'razon_modificacion'  => mb_substr(trim($this->razonModificacion) ?: 'Devolución procesada', 0, 90),
        ]);

        if ($nc->estado_dgii === DgiiComprobanteEcf::ESTADO_CONTINGENCIA && $this->attempts() < $this->tries) {
            $delay = $this->backoff[$this->attempts() - 1] ?? 120;
            $this->release($delay);
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('[EmitirNotaCreditoEcfJob] Fallo definitivo al emitir Nota de Crédito E34', [
            'comprobante_origen_id' => $this->comprobanteOrigenId,
            'codigo_modificacion'   => $this->codigoModificacion,
            'error'                 => $exception->getMessage(),
        ]);
    }
}

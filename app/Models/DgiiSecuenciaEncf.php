<?php

namespace App\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Secuencia autorizada de e-NCF por ambiente y tipo de comprobante DGII.
 *
 * Formato oficial e-NCF (13 caracteres):
 *   Prefijo (1 char, ej. 'E') + TipoeCF (2 dígitos, ej. '31') + Secuencial (10 dígitos con ceros a la izquierda).
 */
class DgiiSecuenciaEncf extends Model
{
    protected $table = 'dgii_secuencias_encf';

    protected $fillable = [
        'ambiente',
        'tipo_ecf',
        'prefijo',
        'desde',
        'hasta',
        'secuencia_actual',
        'fecha_autorizacion',
        'fecha_vencimiento',
        'activo',
        'notas',
    ];

    protected $casts = [
        'desde'              => 'integer',
        'hasta'              => 'integer',
        'secuencia_actual'   => 'integer',
        'fecha_autorizacion' => 'date',
        'fecha_vencimiento'  => 'date',
        'activo'             => 'boolean',
    ];

    public const TIPOS_VALIDOS = ['31', '32', '33', '34', '41', '43', '44', '45', '46', '47'];

    /**
     * Normaliza códigos tipo 'E31', 'e31', '31' al código numérico de 2 dígitos ('31').
     */
    public static function normalizarTipoEcf(string $tipo): string
    {
        $limpio = strtoupper(trim($tipo));
        if (str_starts_with($limpio, 'E') && strlen($limpio) === 3) {
            $limpio = substr($limpio, 1);
        }

        if (!in_array($limpio, self::TIPOS_VALIDOS, true)) {
            throw new InvalidArgumentException("Tipo de e-CF inválido para DGII: '{$tipo}'.");
        }

        return $limpio;
    }

    /**
     * Formatea un e-NCF oficial de 13 caracteres (ej. E310000000001).
     */
    public static function formatearEncf(string $prefijo, string $tipoEcf, int $numero): string
    {
        if ($numero <= 0 || $numero > 9999999999) {
            throw new InvalidArgumentException("Número de secuencia fuera de rango DGII (1..9999999999): {$numero}");
        }

        $pref = strtoupper(substr(trim($prefijo) ?: 'E', 0, 1));
        $tipo = self::normalizarTipoEcf($tipoEcf);

        return $pref . $tipo . str_pad((string) $numero, 10, '0', STR_PAD_LEFT);
    }

    /**
     * Próximo número entero disponible dentro de este rango o null si está agotado.
     */
    public function siguienteNumeroDisponible(): ?int
    {
        $siguiente = $this->secuencia_actual >= $this->desde
            ? $this->secuencia_actual + 1
            : $this->desde;

        return $siguiente <= $this->hasta ? $siguiente : null;
    }

    /**
     * Cantidad de comprobantes disponibles en esta secuencia.
     */
    public function cantidadDisponible(): int
    {
        $siguiente = $this->siguienteNumeroDisponible();
        if ($siguiente === null) {
            return 0;
        }

        return max(0, ($this->hasta - $siguiente) + 1);
    }

    /**
     * Indica si la secuencia está vigente respecto a la fecha dada.
     */
    public function estaVigente(?CarbonInterface $fecha = null): bool
    {
        if (!$this->activo) {
            return false;
        }

        if ($this->fecha_vencimiento === null) {
            return true;
        }

        $ref = ($fecha ? Carbon::instance($fecha) : now())->startOfDay();

        return $this->fecha_vencimiento->copy()->endOfDay()->gte($ref);
    }

    /**
     * Reserva atómicamente (SELECT ... FOR UPDATE) el siguiente e-NCF disponible.
     *
     * @return array{
     *     secuencia_id: int,
     *     ambiente: string,
     *     tipo_ecf: string,
     *     prefijo: string,
     *     numero: int,
     *     encf: string,
     *     fecha_vencimiento: ?string
     * }
     */
    public static function reservarSiguienteEncf(
        string $tipoEcf,
        ?string $ambiente = null,
        ?CarbonInterface $fechaReferencia = null,
    ): array {
        $tipo = self::normalizarTipoEcf($tipoEcf);
        $env = $ambiente ?: (string) config('dgii.env', 'testecf');
        $ref = ($fechaReferencia ? Carbon::instance($fechaReferencia) : now())->toDateString();

        return DB::transaction(function () use ($tipo, $env, $ref) {
            $rangos = static::query()
                ->where('ambiente', $env)
                ->where('tipo_ecf', $tipo)
                ->where('activo', true)
                ->where(function ($q) use ($ref) {
                    $q->whereNull('fecha_vencimiento')
                        ->orWhereDate('fecha_vencimiento', '>=', $ref);
                })
                ->orderByRaw('CASE WHEN fecha_vencimiento IS NULL THEN 1 ELSE 0 END')
                ->orderBy('fecha_vencimiento')
                ->orderBy('desde')
                ->lockForUpdate()
                ->get();

            foreach ($rangos as $rango) {
                $siguiente = $rango->siguienteNumeroDisponible();
                if ($siguiente === null) {
                    $rango->activo = false;
                    $rango->save();
                    continue;
                }

                $rango->secuencia_actual = $siguiente;
                if ($siguiente >= $rango->hasta) {
                    $rango->activo = false;
                }
                $rango->save();

                return [
                    'secuencia_id'      => (int) $rango->id,
                    'ambiente'          => $rango->ambiente,
                    'tipo_ecf'          => $rango->tipo_ecf,
                    'prefijo'           => $rango->prefijo,
                    'numero'            => $siguiente,
                    'encf'              => self::formatearEncf($rango->prefijo, $rango->tipo_ecf, $siguiente),
                    'fecha_vencimiento' => $rango->fecha_vencimiento?->format('Y-m-d'),
                ];
            }

            throw new RuntimeException(
                "No existe secuencia e-NCF activa y vigente en '{$env}' para el tipo E{$tipo}. Carga un rango autorizado en dgii_secuencias_encf."
            );
        });
    }
}

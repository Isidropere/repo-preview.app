<?php

namespace App\Services\DGII;

use App\Models\DgiiComprobanteEcf;
use App\Models\PagoCompra;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Common\Version;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Log;

/**
 * Generador de código QR PNG (Base64) y resolutor de datos de Representación Impresa (RI) DGII.
 */
class DgiiQrService
{
    /**
     * Genera un Data URI (`data:image/png;base64,...`) del código QR oficial DGII.
     */
    public function generarPngBase64(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        try {
            $options = new QROptions([
                'version'         => Version::AUTO,
                'eccLevel'        => EccLevel::M,
                'outputInterface' => QRGdImagePNG::class,
                'scale'           => 4,
                'quietzoneSize'   => 2,
                'outputBase64'    => true,
                'bgColor'         => [255, 255, 255],
            ]);

            $rendered = (new QRCode($options))->render($url);

            return is_string($rendered) && str_starts_with($rendered, 'data:image/')
                ? $rendered
                : null;
        } catch (\Throwable $e) {
            Log::warning('[DGII QR] No se pudo renderizar QR PNG', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Resuelve el comprobante DGII asociado a un PagoCompra (real o virtual) y genera su QR base64 para Blade/PDF.
     *
     * @return array{
     *     comprobante: ?DgiiComprobanteEcf,
     *     qr_base64: ?string,
     *     url_qr: ?string,
     *     codigo_seguridad: ?string,
     *     fecha_firma: ?string,
     *     es_rfce: bool,
     *     contingencia: bool,
     *     fecha_vencimiento_secuencia: ?string
     * }
     */
    public function obtenerDatosRepresentacionImpresa(PagoCompra $compra): array
    {
        $id = (string) ($compra->id_pago_compra ?? '');
        $env = (string) config('dgii.env', 'testecf');

        $comprobante = null;

        if (!empty($compra->ncf)) {
            $comprobante = DgiiComprobanteEcf::query()
                ->where('ambiente', $env)
                ->where('encf', $compra->ncf)
                ->first();
        }

        if ($comprobante === null && $id !== '') {
            if (str_starts_with($id, 'TAL-')) {
                $parts = explode('-', $id);
                $refId = $parts[2] ?? '';
                if ($refId !== '') {
                    $comprobante = DgiiComprobanteEcf::query()
                        ->where('ambiente', $env)
                        ->where('referencia_tipo', DgiiComprobanteEcf::REF_PAGO_TALENTO)
                        ->where('referencia_id', $refId)
                        ->latest('id')
                        ->first();
                }
            } elseif (str_starts_with($id, 'ENV-')) {
                $parts = explode('-', $id);
                $refId = $parts[1] ?? '';
                if ($refId !== '') {
                    $comprobante = DgiiComprobanteEcf::query()
                        ->where('ambiente', $env)
                        ->where('referencia_tipo', DgiiComprobanteEcf::REF_PAGO_ENVIO)
                        ->where('referencia_id', $refId)
                        ->latest('id')
                        ->first();
                }
            } elseif (str_starts_with($id, 'TRP-')) {
                $parts = explode('-', $id);
                $refId = $parts[1] ?? '';
                if ($refId !== '') {
                    $comprobante = DgiiComprobanteEcf::query()
                        ->where('ambiente', $env)
                        ->where('referencia_tipo', DgiiComprobanteEcf::REF_SOLICITUD_TRANSPORTE)
                        ->where('referencia_id', $refId)
                        ->latest('id')
                        ->first();
                }
            } else {
                $comprobante = DgiiComprobanteEcf::query()
                    ->where('ambiente', $env)
                    ->where('referencia_tipo', DgiiComprobanteEcf::REF_PAGO_COMPRA)
                    ->where('referencia_id', $id)
                    ->latest('id')
                    ->first();
            }
        }

        if ($comprobante === null) {
            return [
                'comprobante'                 => null,
                'qr_base64'                   => null,
                'url_qr'                      => null,
                'codigo_seguridad'            => null,
                'fecha_firma'                 => null,
                'es_rfce'                     => false,
                'contingencia'                => false,
                'fecha_vencimiento_secuencia' => null,
            ];
        }

        $qrBase64 = !empty($comprobante->url_qr)
            ? $this->generarPngBase64((string) $comprobante->url_qr)
            : null;

        return [
            'comprobante'                 => $comprobante,
            'qr_base64'                   => $qrBase64,
            'url_qr'                      => $comprobante->url_qr,
            'codigo_seguridad'            => $comprobante->codigo_seguridad,
            'fecha_firma'                 => $comprobante->fecha_firma?->format('d-m-Y H:i:s'),
            'es_rfce'                     => (bool) $comprobante->es_rfce,
            'contingencia'                => (bool) $comprobante->contingencia,
            'fecha_vencimiento_secuencia' => $comprobante->fecha_vencimiento_secuencia?->format('d-m-Y'),
        ];
    }
}

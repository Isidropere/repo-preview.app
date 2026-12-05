<?php

namespace App\Services\DGII;

use Carbon\Carbon;
use RuntimeException;

/**
 * Carga y diagnóstico del certificado digital tributario (.p12 / .pfx) para DGII e-CF.
 */
class DgiiCertificadoService
{
    /**
     * Resuelve la ruta absoluta del archivo .p12 sin alterar archivos fuera de storage.
     */
    public function resolverRutaCertificado(): string
    {
        $configured = (string) config('dgii.cert_path', 'dgii/certificado_php83.p12');

        if ($configured === '') {
            throw new RuntimeException('No se ha configurado DGII_CERT_PATH.');
        }

        // Soportar ruta absoluta Windows/Linux o ruta relativa a storage/app/private
        $esAbsoluta = preg_match('/^[A-Za-z]:[\\\\\\/]/', $configured) === 1
            || str_starts_with($configured, '/');

        return $esAbsoluta
            ? $configured
            : storage_path('app/private/' . ltrim($configured, '\\/'));
    }

    /**
     * Lee el contenedor PKCS#12 y extrae certificado hoja, llave privada y cadena.
     *
     * @return array{
     *     cert_pem: string,
     *     pkey_pem: string,
     *     x509_der_b64: string,
     *     extracerts: array<int, string>,
     *     metadata: array<string, mixed>
     * }
     */
    public function leerCertificado(): array
    {
        $ruta = $this->resolverRutaCertificado();
        if (!is_file($ruta)) {
            throw new RuntimeException("El archivo de certificado DGII no existe en: {$ruta}");
        }

        $raw = file_get_contents($ruta);
        if ($raw === false || $raw === '') {
            throw new RuntimeException("No se pudo leer el archivo de certificado DGII en: {$ruta}");
        }

        $password = (string) config('dgii.cert_password', '');
        $certs = [];

        if (!@openssl_pkcs12_read($raw, $certs, $password)) {
            $errors = [];
            while ($err = openssl_error_string()) {
                $errors[] = $err;
            }
            $detail = implode(' | ', $errors);
            throw new RuntimeException(
                'No se pudo abrir el certificado .p12 con OpenSSL (' . ($detail ?: 'error desconocido') . '). '
                . 'Verifica la contraseña DGII_CERT_PASSWORD o si el .p12 requiere re-empaquetado moderno AES-256.'
            );
        }

        if (empty($certs['cert']) || empty($certs['pkey'])) {
            throw new RuntimeException('El archivo .p12 no contiene ambos elementos obligatorios (certificado y llave privada).');
        }

        $x509DerB64 = trim(str_replace(
            ['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----', "\r", "\n"],
            '',
            $certs['cert']
        ));

        return [
            'cert_pem'     => $certs['cert'],
            'pkey_pem'     => $certs['pkey'],
            'x509_der_b64' => $x509DerB64,
            'extracerts'   => $certs['extracerts'] ?? [],
            'metadata'     => $this->extraerMetadata($certs['cert'], $certs['extracerts'] ?? [], $ruta),
        ];
    }

    /**
     * Retorna únicamente metadatos públicos/seguros del certificado (nunca expone llave privada ni contraseña).
     */
    public function diagnosticar(): array
    {
        $data = $this->leerCertificado();
        return $data['metadata'];
    }

    private function extraerMetadata(string $certPem, array $extracerts, string $ruta): array
    {
        $parsed = @openssl_x509_parse($certPem);
        if (!is_array($parsed)) {
            throw new RuntimeException('No se pudieron interpretar los atributos X.509 del certificado.');
        }

        $validFrom = isset($parsed['validFrom_time_t']) ? Carbon::createFromTimestampUTC($parsed['validFrom_time_t']) : null;
        $validTo = isset($parsed['validTo_time_t']) ? Carbon::createFromTimestampUTC($parsed['validTo_time_t']) : null;
        $now = Carbon::now('UTC');

        return [
            'archivo'             => $ruta,
            'openssl_php'         => OPENSSL_VERSION_TEXT,
            'cn'                  => $parsed['subject']['CN'] ?? null,
            'serial_identidad'    => $parsed['subject']['serialNumber'] ?? null,
            'dn_qualifier'        => $parsed['subject']['dnQualifier'] ?? null,
            'emisor_cn'           => $parsed['issuer']['CN'] ?? null,
            'emisor_org'          => $parsed['issuer']['O'] ?? null,
            'serial_hex'          => $parsed['serialNumberHex'] ?? null,
            'valido_desde_utc'    => $validFrom?->toIso8601String(),
            'valido_hasta_utc'    => $validTo?->toIso8601String(),
            'vigente'             => $validFrom && $validTo ? ($now->between($validFrom, $validTo)) : false,
            'cadena_extra_certs'  => count($extracerts),
        ];
    }
}

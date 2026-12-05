<?php

namespace App\Services\DGII;

use App\Models\DgiiRecepcionEcf;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Servicio oficial de Recepción Emisor-Receptor DGII (/fe/...):
 *   - Generación y validación criptográfica de Semilla XMLDSig -> Token Bearer
 *   - Recepción de e-CF de terceros y emisión de Acuse de Recibo firmado (ARECF v1.0)
 *   - Recepción y emisión de Aprobación Comercial firmada (ACECF v1.0)
 */
class DgiiReceptionService
{
    private const XMLDSIG_NS = 'http://www.w3.org/2000/09/xmldsig#';
    private const SEED_TTL_SECONDS = 300;
    private const TOKEN_TTL_SECONDS = 3600;

    public function __construct(
        private readonly DgiiXmlSignerService $signer,
    ) {}

    /**
     * Genera una semilla XML conforme a Semilla v.1.0.xsd para el endpoint GET /fe/autenticacion/api/semilla.
     */
    public function generarSemillaXml(): string
    {
        $valor = base64_encode(random_bytes(32));
        $fecha = now('UTC')->format('Y-m-d\TH:i:s.u\Z');

        Cache::put($this->seedCacheKey($valor), [
            'valor' => $valor,
            'fecha' => $fecha,
        ], self::SEED_TTL_SECONDS);

        $dom = new DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = false;
        $root = $dom->createElement('SemillaModel');
        $root->appendChild($dom->createElement('valor', $valor));
        $root->appendChild($dom->createElement('fecha', $fecha));
        $dom->appendChild($root);

        return $dom->saveXML() ?: '';
    }

    /**
     * Valida una SemillaModel firmada con XMLDSig y emite un token Bearer compatible con la especificación DGII.
     *
     * @return array{token: string, expira: string, expedido: string}
     */
    public function validarSemillaFirmadaYGenerarToken(string $xmlFirmado): array
    {
        $dom = $this->cargarXmlSeguro($xmlFirmado);
        if (!$dom || $dom->documentElement?->localName !== 'SemillaModel') {
            throw new RuntimeException('XML de semilla inválido o elemento raíz distinto de SemillaModel.');
        }

        $valor = trim((string) ($dom->getElementsByTagName('valor')->item(0)?->nodeValue ?? ''));
        if ($valor === '') {
            throw new RuntimeException('La semilla XML no contiene el elemento <valor>.');
        }

        $cacheKey = $this->seedCacheKey($valor);
        $cached = Cache::pull($cacheKey);
        if (!$cached) {
            throw new RuntimeException('La semilla no existe, ya fue utilizada o expiró.');
        }

        if (!$this->verificarFirmaXmlDsig($xmlFirmado)) {
            throw new RuntimeException('La firma digital XMLDSig de la semilla no es válida.');
        }

        $expedido = now('UTC');
        $expira = $expedido->copy()->addSeconds(self::TOKEN_TTL_SECONDS);
        $token = $this->construirTokenBearer($expedido->timestamp, $expira->timestamp);

        Cache::put($this->tokenCacheKey($token), [
            'expedido' => $expedido->toIso8601String(),
            'expira'   => $expira->toIso8601String(),
        ], self::TOKEN_TTL_SECONDS);

        return [
            'token'    => $token,
            'expira'   => $expira->format('Y-m-d\TH:i:s.v\Z'),
            'expedido' => $expedido->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /**
     * Verifica si un Bearer token emitido por este receptor está activo.
     */
    public function validarTokenBearer(?string $token): bool
    {
        if (!$token || trim($token) === '') {
            return false;
        }

        return Cache::has($this->tokenCacheKey(trim($token)));
    }

    /**
     * Procesa un e-CF recibido en POST /fe/recepcion/api/ecf y genera el Acuse de Recibo (ARECF) firmado.
     *
     * @return array{arecf_xml: string, estado: int, motivo: ?int, recepcion: DgiiRecepcionEcf, file_name: string}
     */
    public function procesarRecepcionEcf(string $xmlEcf, ?string $ipOrigen = null): array
    {
        $rncEsperado = preg_replace('/\D/', '', (string) config('dgii.rnc_emisor', '132968808'));
        $estado = DgiiRecepcionEcf::ACUSE_RECIBIDO;
        $motivo = null;

        $rncEmisor = '';
        $rncComprador = '';
        $encf = '';
        $tipoEcf = null;
        $montoTotal = null;
        $fechaEmision = null;

        $dom = $this->cargarXmlSeguro($xmlEcf);
        if (!$dom || $dom->documentElement?->localName !== 'ECF') {
            $estado = DgiiRecepcionEcf::ACUSE_NO_RECIBIDO;
            $motivo = DgiiRecepcionEcf::MOTIVO_ERROR_ESPECIFICACION;
        } else {
            $rncEmisor = preg_replace('/\D/', '', (string) ($dom->getElementsByTagName('RNCEmisor')->item(0)?->nodeValue ?? ''));
            $rncComprador = preg_replace('/\D/', '', (string) ($dom->getElementsByTagName('RNCComprador')->item(0)?->nodeValue ?? ''));
            $encf = strtoupper(trim((string) ($dom->getElementsByTagName('eNCF')->item(0)?->nodeValue ?? '')));
            $tipoEcf = trim((string) ($dom->getElementsByTagName('TipoeCF')->item(0)?->nodeValue ?? '')) ?: null;
            $montoStr = trim((string) ($dom->getElementsByTagName('MontoTotal')->item(0)?->nodeValue ?? ''));
            $montoTotal = is_numeric($montoStr) ? round((float) $montoStr, 2) : null;
            $fechaEmision = trim((string) ($dom->getElementsByTagName('FechaEmision')->item(0)?->nodeValue ?? '')) ?: null;

            if ($rncEmisor === '' || $encf === '' || !preg_match('/^[A-Za-z0-9]{9,13}$/', $encf)) {
                $estado = DgiiRecepcionEcf::ACUSE_NO_RECIBIDO;
                $motivo = DgiiRecepcionEcf::MOTIVO_ERROR_ESPECIFICACION;
            } elseif ($rncComprador !== $rncEsperado) {
                $estado = DgiiRecepcionEcf::ACUSE_NO_RECIBIDO;
                $motivo = DgiiRecepcionEcf::MOTIVO_RNC_NO_CORRESPONDE;
            } elseif (!$this->verificarFirmaXmlDsig($xmlEcf)) {
                $estado = DgiiRecepcionEcf::ACUSE_NO_RECIBIDO;
                $motivo = DgiiRecepcionEcf::MOTIVO_ERROR_FIRMA;
            } else {
                $duplicado = DgiiRecepcionEcf::where('tipo_mensaje', DgiiRecepcionEcf::TIPO_ECF)
                    ->where('rnc_emisor', $rncEmisor)
                    ->where('encf', $encf)
                    ->where('estado_acuse', DgiiRecepcionEcf::ACUSE_RECIBIDO)
                    ->exists();

                if ($duplicado) {
                    $estado = DgiiRecepcionEcf::ACUSE_NO_RECIBIDO;
                    $motivo = DgiiRecepcionEcf::MOTIVO_ENVIO_DUPLICADO;
                }
            }
        }

        // Fallbacks válidos para el XSD ARECF si el XML recibido estaba malformado
        $rncEmisorArecf = preg_match('/^\d{9}$|^\d{11}$/', $rncEmisor) ? $rncEmisor : $rncEsperado;
        $rncCompArecf = preg_match('/^\d{9}$|^\d{11}$/', $rncComprador) ? $rncComprador : $rncEsperado;
        $encfArecf = preg_match('/^[A-Za-z0-9]{9,13}$/', $encf) ? $encf : 'E310000000000';

        $arecfFirmado = $this->construirYFirmarArecf(
            $rncEmisorArecf,
            $rncCompArecf,
            $encfArecf,
            $estado,
            $motivo
        );

        $disk = Storage::disk((string) config('dgii.xml_storage_disk', 'local'));
        $stamp = now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));
        $baseName = "{$rncEmisorArecf}{$encfArecf}";
        $xmlRecPath = "dgii/recepcion/ecf/{$baseName}_{$stamp}.xml";
        $xmlArecfPath = "dgii/recepcion/arecf/{$baseName}_ARECF_{$stamp}.xml";

        $disk->put($xmlRecPath, $xmlEcf);
        $disk->put($xmlArecfPath, $arecfFirmado);

        $recepcion = DgiiRecepcionEcf::create([
            'tipo_mensaje'              => DgiiRecepcionEcf::TIPO_ECF,
            'rnc_emisor'                => $rncEmisor ?: null,
            'rnc_comprador'             => $rncComprador ?: null,
            'encf'                      => $encf ?: null,
            'tipo_ecf'                  => $tipoEcf,
            'monto_total'               => $montoTotal,
            'fecha_emision'             => $fechaEmision,
            'estado_acuse'              => $estado,
            'codigo_motivo_no_recibido' => $motivo,
            'xml_recibido_path'         => $xmlRecPath,
            'xml_arecf_path'            => $xmlArecfPath,
            'ip_origen'                 => $ipOrigen,
        ]);

        return [
            'arecf_xml' => $arecfFirmado,
            'estado'    => $estado,
            'motivo'    => $motivo,
            'recepcion' => $recepcion,
            'file_name' => "{$rncEmisorArecf}{$encfArecf}.xml",
        ];
    }

    /**
     * Procesa una Aprobación Comercial (ACECF) recibida en POST /fe/aprobacioncomercial/api/aprobacioncomercial.
     *
     * @return array{ok: bool, codigo: int, mensaje: string, recepcion: ?DgiiRecepcionEcf}
     */
    public function procesarAprobacionComercialRecibida(string $xmlAcecf, ?string $ipOrigen = null): array
    {
        $dom = $this->cargarXmlSeguro($xmlAcecf);
        if (!$dom || $dom->documentElement?->localName !== 'ACECF') {
            return [
                'ok'        => false,
                'codigo'    => 1,
                'mensaje'   => 'XML inválido: se esperaba raíz <ACECF>.',
                'recepcion' => null,
            ];
        }

        $xsdVal = $this->validarContraXsd($xmlAcecf, 'ACECF v.1.0.xsd');
        if (!$xsdVal['valid']) {
            return [
                'ok'        => false,
                'codigo'    => 1,
                'mensaje'   => 'XML ACECF no cumple XSD: ' . implode(' | ', $xsdVal['errors']),
                'recepcion' => null,
            ];
        }

        if (!$this->verificarFirmaXmlDsig($xmlAcecf)) {
            return [
                'ok'        => false,
                'codigo'    => 2,
                'mensaje'   => 'Firma digital XMLDSig inválida en ACECF.',
                'recepcion' => null,
            ];
        }

        $rncEmisor = preg_replace('/\D/', '', (string) ($dom->getElementsByTagName('RNCEmisor')->item(0)?->nodeValue ?? ''));
        $rncComprador = preg_replace('/\D/', '', (string) ($dom->getElementsByTagName('RNCComprador')->item(0)?->nodeValue ?? ''));
        $encf = strtoupper(trim((string) ($dom->getElementsByTagName('eNCF')->item(0)?->nodeValue ?? '')));
        $fechaEmision = trim((string) ($dom->getElementsByTagName('FechaEmision')->item(0)?->nodeValue ?? '')) ?: null;
        $montoStr = trim((string) ($dom->getElementsByTagName('MontoTotal')->item(0)?->nodeValue ?? ''));
        $estadoAprob = (int) ($dom->getElementsByTagName('Estado')->item(0)?->nodeValue ?? 0);
        $motivoRechazo = trim((string) ($dom->getElementsByTagName('DetalleMotivoRechazo')->item(0)?->nodeValue ?? '')) ?: null;

        $disk = Storage::disk((string) config('dgii.xml_storage_disk', 'local'));
        $stamp = now()->format('Ymd_His') . '_' . Str::lower(Str::random(6));
        $xmlPath = "dgii/recepcion/acecf/{$rncEmisor}{$encf}_ACECF_{$stamp}.xml";
        $disk->put($xmlPath, $xmlAcecf);

        $recepcion = DgiiRecepcionEcf::create([
            'tipo_mensaje'           => DgiiRecepcionEcf::TIPO_ACECF,
            'rnc_emisor'             => $rncEmisor ?: null,
            'rnc_comprador'          => $rncComprador ?: null,
            'encf'                   => $encf ?: null,
            'monto_total'            => is_numeric($montoStr) ? round((float) $montoStr, 2) : null,
            'fecha_emision'          => $fechaEmision,
            'estado_acuse'           => DgiiRecepcionEcf::ACUSE_RECIBIDO,
            'estado_aprobacion'      => $estadoAprob ?: null,
            'detalle_motivo_rechazo' => $motivoRechazo,
            'xml_acecf_path'         => $xmlPath,
            'ip_origen'              => $ipOrigen,
        ]);

        return [
            'ok'        => true,
            'codigo'    => 1,
            'mensaje'   => 'Aprobación comercial recibida correctamente.',
            'recepcion' => $recepcion,
        ];
    }

    /**
     * Construye y firma un Acuse de Recibo (ARECF v1.0) conforme a ARECF v1.0.xsd.
     */
    public function construirYFirmarArecf(
        string $rncEmisor,
        string $rncComprador,
        string $encf,
        int $estado = DgiiRecepcionEcf::ACUSE_RECIBIDO,
        ?int $codigoMotivoNoRecibido = null,
    ): string {
        $dom = new DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = false;

        $root = $dom->createElement('ARECF');
        $det = $dom->createElement('DetalleAcusedeRecibo');
        $det->appendChild($dom->createElement('Version', '1.0'));
        $det->appendChild($dom->createElement('RNCEmisor', $rncEmisor));
        $det->appendChild($dom->createElement('RNCComprador', $rncComprador));
        $det->appendChild($dom->createElement('eNCF', $encf));
        $det->appendChild($dom->createElement('Estado', (string) $estado));
        if ($estado === DgiiRecepcionEcf::ACUSE_NO_RECIBIDO && $codigoMotivoNoRecibido !== null) {
            $det->appendChild($dom->createElement('CodigoMotivoNoRecibido', (string) $codigoMotivoNoRecibido));
        }
        $det->appendChild($dom->createElement('FechaHoraAcuseRecibo', now('America/Santo_Domingo')->format('d-m-Y H:i:s')));

        $root->appendChild($det);
        $dom->appendChild($root);

        $xmlSinFirma = $dom->saveXML() ?: '';

        return $this->signer->firmarXml($xmlSinFirma);
    }

    /**
     * Construye y firma una Aprobación Comercial (ACECF v1.0) saliente conforme a ACECF v.1.0.xsd.
     */
    public function construirYFirmarAcecf(array $datos): string
    {
        $dom = new DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = false;

        $root = $dom->createElement('ACECF');
        $det = $dom->createElement('DetalleAprobacionComercial');
        $det->appendChild($dom->createElement('Version', '1.0'));
        $det->appendChild($dom->createElement('RNCEmisor', preg_replace('/\D/', '', (string) $datos['rnc_emisor'])));
        $det->appendChild($dom->createElement('eNCF', strtoupper(trim((string) $datos['encf']))));
        $det->appendChild($dom->createElement('FechaEmision', (string) $datos['fecha_emision']));
        $det->appendChild($dom->createElement('MontoTotal', number_format((float) $datos['monto_total'], 2, '.', '')));
        $det->appendChild($dom->createElement('RNCComprador', preg_replace('/\D/', '', (string) ($datos['rnc_comprador'] ?? config('dgii.rnc_emisor')))));
        $estado = (int) ($datos['estado'] ?? DgiiRecepcionEcf::APROBACION_ACEPTADO);
        $det->appendChild($dom->createElement('Estado', (string) $estado));

        if ($estado === DgiiRecepcionEcf::APROBACION_RECHAZADO && !empty($datos['detalle_motivo_rechazo'])) {
            $det->appendChild($dom->createElement(
                'DetalleMotivoRechazo',
                mb_substr(trim((string) $datos['detalle_motivo_rechazo']), 0, 250)
            ));
        }

        $det->appendChild($dom->createElement(
            'FechaHoraAprobacionComercial',
            (string) ($datos['fecha_hora'] ?? now('America/Santo_Domingo')->format('d-m-Y H:i:s'))
        ));

        $root->appendChild($det);
        $dom->appendChild($root);

        return $this->signer->firmarXml($dom->saveXML() ?: '');
    }

    /**
     * Verifica criptográficamente una firma XMLDSig enveloped (RSA-SHA256 + SHA-256 DigestValue).
     */
    public function verificarFirmaXmlDsig(string $xmlFirmado): bool
    {
        $dom = $this->cargarXmlSeguro($xmlFirmado);
        if (!$dom) {
            return false;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('ds', self::XMLDSIG_NS);

        $signatureNode = $xpath->query('//ds:Signature')->item(0);
        $signedInfoNode = $xpath->query('//ds:Signature/ds:SignedInfo')->item(0);
        $sigValueNode = $xpath->query('//ds:Signature/ds:SignatureValue')->item(0);
        $digestNode = $xpath->query('//ds:Signature/ds:SignedInfo/ds:Reference/ds:DigestValue')->item(0);
        $certNode = $xpath->query('//ds:Signature/ds:KeyInfo/ds:X509Data/ds:X509Certificate')->item(0);

        if (!$signatureNode || !$signedInfoNode || !$sigValueNode || !$digestNode || !$certNode) {
            return false;
        }

        $certBody = preg_replace('/\s+/', '', trim($certNode->nodeValue));
        if ($certBody === '') {
            return false;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split($certBody, 64, "\n") . "-----END CERTIFICATE-----\n";
        $pubKey = @openssl_pkey_get_public($pem);
        if (!$pubKey) {
            return false;
        }

        // 1. Verificar firma sobre C14N de <SignedInfo>
        $sigBin = base64_decode(preg_replace('/\s+/', '', trim($sigValueNode->nodeValue)), true);
        if ($sigBin === false) {
            return false;
        }
        $signedInfoC14n = $signedInfoNode->C14N(false, false);
        $sigOk = openssl_verify($signedInfoC14n, $sigBin, $pubKey, OPENSSL_ALGO_SHA256) === 1;
        if (!$sigOk) {
            return false;
        }

        // 2. Verificar DigestValue SHA-256 del documento sin <Signature>
        $domCopia = $this->cargarXmlSeguro($xmlFirmado);
        if (!$domCopia) {
            return false;
        }
        $xpCopia = new DOMXPath($domCopia);
        $xpCopia->registerNamespace('ds', self::XMLDSIG_NS);
        $sigCopia = $xpCopia->query('//ds:Signature')->item(0);
        if ($sigCopia && $sigCopia->parentNode) {
            $sigCopia->parentNode->removeChild($sigCopia);
        }

        $expectedDigest = preg_replace('/\s+/', '', trim($digestNode->nodeValue));
        $docC14n = $domCopia->C14N(false, false);
        $computedDigest = base64_encode(hash('sha256', $docC14n, true));

        return hash_equals($expectedDigest, $computedDigest);
    }

    /**
     * Valida un XML contra uno de los XSD oficiales ubicados en resources/dgii/xsd/.
     *
     * @return array{valid: bool, errors: string[]}
     */
    public function validarContraXsd(string $xml, string $xsdFileName): array
    {
        $xsdPath = rtrim((string) config('dgii.xsd_dir', resource_path('dgii/xsd')), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . $xsdFileName;

        if (!is_file($xsdPath)) {
            return ['valid' => false, 'errors' => ["No se encontró el archivo XSD: {$xsdFileName}"]];
        }

        $dom = $this->cargarXmlSeguro($xml);
        if (!$dom) {
            return ['valid' => false, 'errors' => ['XML malformado.']];
        }

        $xsdSource = (string) file_get_contents($xsdPath);
        // Compatibilidad libxml2: algunos XSD oficiales de DGII (.NET) usan grupos no capturantes (?:...)
        $xsdSource = str_replace('(?:', '(', $xsdSource);

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ok = @$dom->schemaValidateSource($xsdSource);
        $errs = array_map(
            static fn ($e) => trim($e->message) . " (línea {$e->line})",
            libxml_get_errors()
        );
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return ['valid' => (bool) $ok, 'errors' => $errs];
    }

    private function cargarXmlSeguro(string $xml): ?DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }
        $dom = new DOMDocument('1.0', 'utf-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $loaded = @$dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $loaded ? $dom : null;
    }

    private function construirTokenBearer(int $iat, int $exp): string
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $payload = rtrim(strtr(base64_encode(json_encode([
            'iss' => 'cambialord-fe',
            'rnc' => (string) config('dgii.rnc_emisor', '132968808'),
            'iat' => $iat,
            'exp' => $exp,
            'jti' => Str::uuid()->toString(),
        ])), '+/', '-_'), '=');
        $secret = (string) config('app.key', 'cambialord-dgii-fe');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", $secret, true)), '+/', '-_'), '=');

        return "{$header}.{$payload}.{$sig}";
    }

    private function seedCacheKey(string $valor): string
    {
        return 'dgii_fe_seed_' . hash('sha256', $valor);
    }

    private function tokenCacheKey(string $token): string
    {
        return 'dgii_fe_token_' . hash('sha256', $token);
    }
}

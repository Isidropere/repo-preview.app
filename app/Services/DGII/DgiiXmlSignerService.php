<?php

namespace App\Services\DGII;

use DOMDocument;
use DOMElement;
use RuntimeException;

/**
 * Firmador XMLDSig (Enveloped Signature + C14N + RSA-SHA256) conforme al estándar técnico DGII e-CF.
 */
class DgiiXmlSignerService
{
    public const XMLDSIG_NS = 'http://www.w3.org/2000/09/xmldsig#';
    public const C14N_ALG = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    public const RSA_SHA256_ALG = 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256';
    public const ENVELOPED_ALG = 'http://www.w3.org/2000/09/xmldsig#enveloped-signature';
    public const SHA256_DIGEST_ALG = 'http://www.w3.org/2001/04/xmlenc#sha256';

    public function __construct(
        private DgiiCertificadoService $certificadoService,
    ) {}

    /**
     * Firma un documento XML (ej. SemillaModel, ECF, RFCE, ARECF, ACECF) incrustando <Signature>.
     */
    public function firmarXml(string $xmlSinFirma): string
    {
        $certData = $this->certificadoService->leerCertificado();

        $doc = new DOMDocument('1.0', 'utf-8');
        // DGII (.NET SignedXml) procesa con PreserveWhitespace = false antes de calcular el digest
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;

        libxml_use_internal_errors(true);
        $cargado = $doc->loadXML($xmlSinFirma);
        if (!$cargado || !$doc->documentElement) {
            $errors = array_map(fn ($e) => trim($e->message), libxml_get_errors());
            libxml_clear_errors();
            throw new RuntimeException('XML inválido para firmar: ' . implode(' | ', $errors));
        }
        libxml_clear_errors();

        // Remover cualquier <Signature> previo antes de calcular el digest (enveloped-signature)
        $firmasPrevias = $doc->getElementsByTagNameNS(self::XMLDSIG_NS, 'Signature');
        for ($i = $firmasPrevias->length - 1; $i >= 0; $i--) {
            $node = $firmasPrevias->item($i);
            $node?->parentNode?->removeChild($node);
        }

        // Canonicalizar el documento base con C14N inclusivo y calcular DigestValue SHA-256
        $canonDoc = $doc->C14N(false, false);
        if ($canonDoc === false) {
            throw new RuntimeException('Falló la canonicalización C14N del documento XML.');
        }
        $digestValue = base64_encode(hash('sha256', $canonDoc, true));

        // Construir <Signature> adjuntándolo al nodo raíz antes de canonicalizar <SignedInfo>
        $signatureEl = $doc->createElementNS(self::XMLDSIG_NS, 'Signature');
        $doc->documentElement->appendChild($signatureEl);

        $signedInfoEl = $doc->createElementNS(self::XMLDSIG_NS, 'SignedInfo');
        $signatureEl->appendChild($signedInfoEl);

        $canonMethodEl = $this->crearElementoConAtributo($doc, 'CanonicalizationMethod', 'Algorithm', self::C14N_ALG);
        $signedInfoEl->appendChild($canonMethodEl);

        $sigMethodEl = $this->crearElementoConAtributo($doc, 'SignatureMethod', 'Algorithm', self::RSA_SHA256_ALG);
        $signedInfoEl->appendChild($sigMethodEl);

        $referenceEl = $this->crearElementoConAtributo($doc, 'Reference', 'URI', '');
        $signedInfoEl->appendChild($referenceEl);

        $transformsEl = $doc->createElementNS(self::XMLDSIG_NS, 'Transforms');
        $referenceEl->appendChild($transformsEl);
        $transformsEl->appendChild($this->crearElementoConAtributo($doc, 'Transform', 'Algorithm', self::ENVELOPED_ALG));

        $referenceEl->appendChild($this->crearElementoConAtributo($doc, 'DigestMethod', 'Algorithm', self::SHA256_DIGEST_ALG));
        $referenceEl->appendChild($doc->createElementNS(self::XMLDSIG_NS, 'DigestValue', $digestValue));

        // Canonicalizar <SignedInfo> en el contexto del DOM y firmar con llave privada RSA-SHA256
        $canonSignedInfo = $signedInfoEl->C14N(false, false);
        if ($canonSignedInfo === false) {
            throw new RuntimeException('Falló la canonicalización C14N de <SignedInfo>.');
        }

        $privateKey = openssl_pkey_get_private($certData['pkey_pem']);
        if ($privateKey === false) {
            throw new RuntimeException('No se pudo inicializar la llave privada para firmar.');
        }

        $signatureRaw = '';
        if (!openssl_sign($canonSignedInfo, $signatureRaw, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Falló openssl_sign con RSA-SHA256.');
        }

        $signatureEl->appendChild($doc->createElementNS(self::XMLDSIG_NS, 'SignatureValue', base64_encode($signatureRaw)));

        $keyInfoEl = $doc->createElementNS(self::XMLDSIG_NS, 'KeyInfo');
        $x509DataEl = $doc->createElementNS(self::XMLDSIG_NS, 'X509Data');
        $x509CertEl = $doc->createElementNS(self::XMLDSIG_NS, 'X509Certificate', $certData['x509_der_b64']);
        $x509DataEl->appendChild($x509CertEl);
        $keyInfoEl->appendChild($x509DataEl);
        $signatureEl->appendChild($keyInfoEl);

        $xmlFinal = $doc->saveXML();
        if ($xmlFinal === false) {
            throw new RuntimeException('No se pudo serializar el XML firmado.');
        }

        return $xmlFinal;
    }

    /**
     * Extrae los primeros 6 caracteres de <SignatureValue> (CodigoSeguridad para QR/RI DGII).
     */
    public function extraerCodigoSeguridad(string $xmlFirmado): ?string
    {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xmlFirmado)) {
            return null;
        }

        $nodes = $doc->getElementsByTagNameNS(self::XMLDSIG_NS, 'SignatureValue');
        $valor = trim($nodes->item(0)?->textContent ?? '');

        return strlen($valor) >= 6 ? substr($valor, 0, 6) : null;
    }

    private function crearElementoConAtributo(DOMDocument $doc, string $nombre, string $attr, string $valor): DOMElement
    {
        $el = $doc->createElementNS(self::XMLDSIG_NS, $nombre);
        $el->setAttribute($attr, $valor);
        return $el;
    }
}

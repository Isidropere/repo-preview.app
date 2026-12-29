<?php

namespace App\Services\DGII;

use App\Models\DgiiComprobanteEcf;
use App\Models\DgiiSecuenciaEncf;
use App\Models\PagoCompra;
use App\Models\PagoEnvioIntercambio;
use App\Models\PagoRegistroTalento;
use App\Models\SolicitudTransporte;
use App\Services\CheckoutService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;

/**
 * Constructor, mapeador y validador XSD de comprobantes XML DGII (e-CF v1.0).
 *
 * Soporta los formatos oficiales:
 *   - ECF tipos 31 (Crédito Fiscal), 32 (Consumo Electrónica) y 34 (Nota de Crédito)
 *   - RFCE tipo 32 (< RD$ 250,000.00) enlazado al Código de Seguridad del e-CF firmado
 *   - ANECF (Anulación de secuencias e-NCF no enviadas)
 */
class DgiiXmlBuilderService
{
    public const TIPOS_SOPORTADOS = ['31', '32', '33', '34', '41', '43', '44', '45'];

    private const XSD_MAP = [
        '31'      => 'e-CF 31 v.1.0.xsd',
        '32'      => 'e-CF 32 v.1.0.xsd',
        '33'      => 'e-CF 33 v.1.0.xsd',
        '34'      => 'e-CF 34 v.1.0.xsd',
        '41'      => 'e-CF 41 v.1.0.xsd',
        '43'      => 'e-CF 43 v.1.0.xsd',
        '44'      => 'e-CF 44 v.1.0.xsd',
        '45'      => 'e-CF 45 v.1.0.xsd',
        'rfce'    => 'RFCE 32 v.1.0.xsd',
        'anecf'   => 'ANECF v.1.0.xsd',
        'acecf'   => 'ACECF v.1.0.xsd',
        'arecf'   => 'ARECF v1.0.xsd',
        'semilla' => 'Semilla v.1.0.xsd',
    ];

    public function __construct(
        private readonly DgiiXmlSignerService $signer,
    ) {}

    /**
     * Orquesta construcción + firma XMLDSig + validación XSD + generación de RFCE (si E32 < 250k) + URL QR.
     *
     * @return array{
     *     tipo_ecf: string,
     *     encf: string,
     *     file_name: string,
     *     es_rfce: bool,
     *     codigo_seguridad: string,
     *     fecha_emision: string,
     *     fecha_firma: string,
     *     monto_total: float,
     *     total_itbis: float,
     *     xml_ecf: string,
     *     xml_rfce: ?string,
     *     url_qr: string,
     *     resumen_totales: array
     * }
     */
    public function generarPaqueteFirmado(array $datos): array
    {
        $preparado = $this->prepararDatosEcf($datos);
        $xmlEcfSinFirma = $this->construirEcfDesdePreparado($preparado);
        $xmlEcfFirmado = $this->signer->firmarXml($xmlEcfSinFirma);

        $validacionEcf = $this->validarContraXsd($xmlEcfFirmado, $preparado['tipo_ecf']);
        if (!$validacionEcf['valid']) {
            throw new RuntimeException(
                "El XML e-CF ({$preparado['encf']}) no pasó la validación XSD ({$validacionEcf['schema']}): "
                . implode(' | ', $validacionEcf['errors'])
            );
        }

        $codigoSeguridad = $this->signer->extraerCodigoSeguridad($xmlEcfFirmado);
        if ($codigoSeguridad === null || strlen($codigoSeguridad) !== 6) {
            throw new RuntimeException('No se pudo extraer el código de seguridad de 6 caracteres del e-CF firmado.');
        }

        $totales = $preparado['totales'];
        $umbralRfce = (float) config('dgii.rfce_umbral', 250000.00);
        $esRfce = $preparado['tipo_ecf'] === '32' && $totales['monto_total'] < $umbralRfce;

        $xmlRfceFirmado = null;
        if ($esRfce) {
            $xmlRfceSinFirma = $this->construirRfceDesdePreparado($preparado, $codigoSeguridad);
            $xmlRfceFirmado = $this->signer->firmarXml($xmlRfceSinFirma);

            $validacionRfce = $this->validarContraXsd($xmlRfceFirmado, 'rfce');
            if (!$validacionRfce['valid']) {
                throw new RuntimeException(
                    "El XML RFCE ({$preparado['encf']}) no pasó la validación XSD ({$validacionRfce['schema']}): "
                    . implode(' | ', $validacionRfce['errors'])
                );
            }
        }

        $urlQr = $this->construirUrlQr([
            'ambiente'         => $preparado['ambiente'],
            'es_rfce'          => $esRfce,
            'rnc_emisor'       => $preparado['emisor']['rnc'],
            'rnc_comprador'    => $preparado['comprador']['rnc'] ?? null,
            'encf'             => $preparado['encf'],
            'fecha_emision'    => $preparado['fecha_emision'],
            'monto_total'      => $totales['monto_total'],
            'fecha_firma'      => $preparado['fecha_hora_firma'],
            'codigo_seguridad' => $codigoSeguridad,
        ]);

        return [
            'tipo_ecf'         => $preparado['tipo_ecf'],
            'encf'             => $preparado['encf'],
            'file_name'        => $preparado['emisor']['rnc'] . $preparado['encf'] . '.xml',
            'es_rfce'          => $esRfce,
            'codigo_seguridad' => $codigoSeguridad,
            'fecha_emision'    => $preparado['fecha_emision'],
            'fecha_firma'      => $preparado['fecha_hora_firma'],
            'monto_total'      => $totales['monto_total'],
            'total_itbis'      => $totales['total_itbis'],
            'rnc_emisor'       => $preparado['emisor']['rnc'],
            'rnc_receptor'     => $preparado['comprador']['rnc'] ?? null,
            'razon_social'     => $preparado['comprador']['razon_social'] ?? null,
            'xml_ecf'          => $xmlEcfFirmado,
            'xml_rfce'         => $xmlRfceFirmado,
            'url_qr'           => $urlQr,
            'resumen_totales'  => $totales,
        ];
    }

    /**
     * Construye el XML <ECF> sin firma digital para tipos 31, 32 o 34.
     */
    public function construirEcfXml(array $datos): string
    {
        return $this->construirEcfDesdePreparado($this->prepararDatosEcf($datos));
    }

    /**
     * Construye el XML <RFCE> sin firma digital a partir de un e-CF tipo 32 (< RD$ 250,000) ya firmado.
     */
    public function construirRfceXml(string $ecfXmlFirmado, array $datos = []): string
    {
        $codigoSeguridad = $datos['codigo_seguridad'] ?? $this->signer->extraerCodigoSeguridad($ecfXmlFirmado);
        if (!$codigoSeguridad || strlen($codigoSeguridad) !== 6) {
            throw new InvalidArgumentException('Se requiere un e-CF firmado válido para extraer CodigoSeguridadeCF.');
        }

        if (!empty($datos['items'])) {
            $preparado = $this->prepararDatosEcf(array_merge($datos, ['tipo_ecf' => '32']));

            return $this->construirRfceDesdePreparado($preparado, $codigoSeguridad);
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        if (@$doc->loadXML($ecfXmlFirmado) === false || !$doc->documentElement) {
            throw new InvalidArgumentException('No se pudo parsear el XML del e-CF firmado para construir el RFCE.');
        }

        $tag = static fn (string $name): ?string => $doc->getElementsByTagName($name)->item(0)?->nodeValue;

        $tipo = trim((string) $tag('TipoeCF'));
        if ($tipo !== '32') {
            throw new InvalidArgumentException("Solo un e-CF tipo 32 genera RFCE; recibido tipo '{$tipo}'.");
        }

        $montoTotal = (float) ($tag('MontoTotal') ?? 0);
        $umbral = (float) config('dgii.rfce_umbral', 250000.00);
        if ($montoTotal >= $umbral) {
            throw new InvalidArgumentException("El monto ({$montoTotal}) es >= RD$ {$umbral}; debe enviarse como e-CF completo, no RFCE.");
        }

        $formasPago = [];
        foreach ($doc->getElementsByTagName('FormaDePago') as $fpNode) {
            $fp = $fpNode->getElementsByTagName('FormaPago')->item(0)?->nodeValue;
            $mp = $fpNode->getElementsByTagName('MontoPago')->item(0)?->nodeValue;
            if ($fp !== null && $mp !== null) {
                $formasPago[] = ['forma_pago' => (int) $fp, 'monto_pago' => (float) $mp];
            }
        }

        $preparado = [
            'tipo_ecf'      => '32',
            'encf'          => (string) $tag('eNCF'),
            'tipo_ingresos' => (string) ($tag('TipoIngresos') ?: '01'),
            'tipo_pago'     => (int) ($tag('TipoPago') ?: 1),
            'formas_pago'   => $formasPago,
            'fecha_emision' => (string) $tag('FechaEmision'),
            'emisor'        => [
                'rnc'          => (string) $tag('RNCEmisor'),
                'razon_social' => (string) $tag('RazonSocialEmisor'),
            ],
            'comprador' => [
                'rnc'                      => $tag('RNCComprador') ?: null,
                'identificador_extranjero' => $tag('IdentificadorExtranjero') ?: null,
                'razon_social'             => $tag('RazonSocialComprador') ?: 'Consumidor Final',
            ],
            'totales' => [
                'monto_gravado_total' => $tag('MontoGravadoTotal') !== null ? (float) $tag('MontoGravadoTotal') : null,
                'monto_gravado_i1'    => $tag('MontoGravadoI1') !== null ? (float) $tag('MontoGravadoI1') : null,
                'monto_gravado_i2'    => $tag('MontoGravadoI2') !== null ? (float) $tag('MontoGravadoI2') : null,
                'monto_gravado_i3'    => $tag('MontoGravadoI3') !== null ? (float) $tag('MontoGravadoI3') : null,
                'monto_exento'        => $tag('MontoExento') !== null ? (float) $tag('MontoExento') : null,
                'total_itbis'         => $tag('TotalITBIS') !== null ? (float) $tag('TotalITBIS') : null,
                'total_itbis_1'       => $tag('TotalITBIS1') !== null ? (float) $tag('TotalITBIS1') : null,
                'total_itbis_2'       => $tag('TotalITBIS2') !== null ? (float) $tag('TotalITBIS2') : null,
                'total_itbis_3'       => $tag('TotalITBIS3') !== null ? (float) $tag('TotalITBIS3') : null,
                'monto_total'         => $montoTotal,
                'monto_no_facturable' => $tag('MontoNoFacturable') !== null ? (float) $tag('MontoNoFacturable') : null,
            ],
        ];

        return $this->construirRfceDesdePreparado($preparado, $codigoSeguridad);
    }

    /**
     * Construye el XML <ANECF> sin firma digital para anular rangos de secuencias no utilizadas/enviadas.
     */
    public function construirAnecfXml(array $datos): string
    {
        $rncEmisor = $this->normalizarRnc($datos['rnc_emisor'] ?? config('dgii.rnc_emisor'));
        if ($rncEmisor === null) {
            throw new InvalidArgumentException('RNC Emisor inválido para ANECF.');
        }

        $anulaciones = $datos['anulaciones'] ?? [];
        if (!is_array($anulaciones) || empty($anulaciones)) {
            throw new InvalidArgumentException('Debe indicar al menos un bloque en anulaciones para ANECF.');
        }
        if (count($anulaciones) > 10) {
            throw new InvalidArgumentException('ANECF admite como máximo 10 bloques de anulación por archivo.');
        }

        $fechaHora = $this->formatearFechaHora($datos['fecha_hora_anulacion'] ?? now());
        $totalAnulados = 0;
        $bloquesPreparados = [];

        foreach (array_values($anulaciones) as $idx => $bloque) {
            $tipo = DgiiSecuenciaEncf::normalizarTipoEcf((string) ($bloque['tipo_ecf'] ?? ''));
            $secuencias = $bloque['secuencias'] ?? [];
            if (empty($secuencias)) {
                throw new InvalidArgumentException("El bloque de anulación #" . ($idx + 1) . ' debe incluir al menos un rango desde/hasta.');
            }

            $cantidadBloque = 0;
            $rangosNorm = [];
            foreach ($secuencias as $rango) {
                $desde = strtoupper(trim((string) ($rango['desde'] ?? '')));
                $hasta = strtoupper(trim((string) ($rango['hasta'] ?? $desde)));
                $numDesde = $this->extraerNumeroDeEncf($desde, $tipo);
                $numHasta = $this->extraerNumeroDeEncf($hasta, $tipo);

                if ($numHasta < $numDesde) {
                    throw new InvalidArgumentException("SecuenciaeNCFHasta ({$hasta}) no puede ser menor que SecuenciaeNCFDesde ({$desde}).");
                }

                $cantidadBloque += ($numHasta - $numDesde) + 1;
                $rangosNorm[] = ['desde' => $desde, 'hasta' => $hasta];
            }

            $totalAnulados += $cantidadBloque;
            $bloquesPreparados[] = [
                'no_linea'   => $idx + 1,
                'tipo_ecf'   => $tipo,
                'secuencias' => $rangosNorm,
                'cantidad'   => $cantidadBloque,
            ];
        }

        $doc = $this->crearDocumento();
        $root = $doc->createElement('ANECF');
        $doc->appendChild($root);

        $enc = $doc->createElement('Encabezado');
        $root->appendChild($enc);
        $this->appendText($doc, $enc, 'Version', '1.0');
        $this->appendText($doc, $enc, 'RncEmisor', $rncEmisor);
        $this->appendText($doc, $enc, 'CantidadeNCFAnulados', (string) $totalAnulados);
        $this->appendText($doc, $enc, 'FechaHoraAnulacioneNCF', $fechaHora);

        $detalle = $doc->createElement('DetalleAnulacion');
        $root->appendChild($detalle);

        foreach ($bloquesPreparados as $b) {
            $anulacionEl = $doc->createElement('Anulacion');
            $detalle->appendChild($anulacionEl);

            $this->appendText($doc, $anulacionEl, 'NoLinea', (string) $b['no_linea']);
            $this->appendText($doc, $anulacionEl, 'TipoeCF', $b['tipo_ecf']);

            $tabla = $doc->createElement('TablaRangoSecuenciasAnuladaseNCF');
            $anulacionEl->appendChild($tabla);

            foreach ($b['secuencias'] as $r) {
                $secEl = $doc->createElement('Secuencias');
                $tabla->appendChild($secEl);
                $this->appendText($doc, $secEl, 'SecuenciaeNCFDesde', $r['desde']);
                $this->appendText($doc, $secEl, 'SecuenciaeNCFHasta', $r['hasta']);
            }

            $this->appendText($doc, $anulacionEl, 'CantidadeNCFAnulados', (string) $b['cantidad']);
        }

        return $this->serializarDocumento($doc);
    }

    /**
     * Construye la URL oficial del código QR (ConsultaTimbre o ConsultaTimbreFC según corresponda).
     */
    public function construirUrlQr(array $params): string
    {
        $env = $params['ambiente'] ?: (string) config('dgii.env', 'testecf');
        $envConfig = config("dgii.environments.{$env}");
        if (!$envConfig) {
            throw new InvalidArgumentException("Ambiente DGII no configurado: {$env}");
        }

        $esRfce = (bool) ($params['es_rfce'] ?? false);
        $rncEmisor = $this->normalizarRnc($params['rnc_emisor'] ?? config('dgii.rnc_emisor')) ?? '';
        $encf = strtoupper(trim((string) ($params['encf'] ?? '')));
        $montoTotal = $this->formatearDecimal((float) ($params['monto_total'] ?? 0), 2);
        $codigoSeguridad = (string) ($params['codigo_seguridad'] ?? '');

        if ($esRfce) {
            $query = http_build_query([
                'rncemisor'       => $rncEmisor,
                'encf'            => $encf,
                'montototal'      => $montoTotal,
                'codigoseguridad' => $codigoSeguridad,
            ], '', '&', PHP_QUERY_RFC3986);

            return rtrim($envConfig['timbre_fc'], '?') . '?' . $query;
        }

        $queryParams = ['rncemisor' => $rncEmisor];
        $rncComprador = $this->normalizarRnc($params['rnc_comprador'] ?? null);
        if ($rncComprador !== null) {
            $queryParams['rnccomprador'] = $rncComprador;
        }
        $queryParams['encf'] = $encf;
        $queryParams['fechaemision'] = $this->formatearFecha($params['fecha_emision'] ?? now());
        $queryParams['montototal'] = $montoTotal;
        $queryParams['fechafirma'] = $this->formatearFechaHora($params['fecha_firma'] ?? now());
        $queryParams['codigoseguridad'] = $codigoSeguridad;

        return rtrim($envConfig['timbre_ecf'], '?')
            . '?'
            . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Valida cualquier XML contra los esquemas XSD oficiales DGII almacenados en resources/dgii/xsd.
     *
     * @return array{valid: bool, schema: string, errors: string[]}
     */
    public function validarContraXsd(string $xml, string $schemaKey): array
    {
        $key = strtolower(trim($schemaKey));
        if (str_starts_with($key, 'e')) {
            $posible = substr($key, 1);
            if (isset(self::XSD_MAP[$posible])) {
                $key = $posible;
            }
        }

        if (!isset(self::XSD_MAP[$key])) {
            throw new InvalidArgumentException("Esquema XSD DGII desconocido: '{$schemaKey}'.");
        }

        $xsdFilename = self::XSD_MAP[$key];
        $xsdPath = rtrim((string) config('dgii.xsd_dir', resource_path('dgii/xsd')), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR
            . $xsdFilename;

        if (!is_file($xsdPath)) {
            throw new RuntimeException("No se encontró el archivo XSD DGII en: {$xsdPath}");
        }

        $xsdSource = file_get_contents($xsdPath);
        if ($xsdSource === false) {
            throw new RuntimeException("No se pudo leer el archivo XSD DGII: {$xsdPath}");
        }
        $xsdNormalizado = $this->normalizarXsdParaLibxml($xsdSource);

        $prevUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $doc = new DOMDocument();
            $doc->preserveWhiteSpace = false;

            if (@$doc->loadXML($xml) === false) {
                $errores = $this->recolectarErroresLibxml();

                return [
                    'valid'  => false,
                    'schema' => $xsdFilename,
                    'errors' => $errores ?: ['XML mal formado o ilegible.'],
                ];
            }

            $esValido = @$doc->schemaValidateSource($xsdNormalizado);
            $errores = $esValido ? [] : $this->recolectarErroresLibxml();

            return [
                'valid'  => $esValido,
                'schema' => $xsdFilename,
                'errors' => $errores,
            ];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prevUseErrors);
        }
    }

    /**
     * Corrige en memoria peculiaridades de los XSD oficiales DGII (.NET) que libxml2 rechaza en W3C XSD 1.0:
     *   - Espacios iniciales en name=" IndicadorServicioTodoIncluidoType" (e-CF 31)
     *   - Grupos no capturantes `(?:...)`, `\s*` y typo `[$0-9]` dentro de `<xs:pattern>` (RFCE 32 / ACECF)
     */
    private function normalizarXsdParaLibxml(string $xsd): string
    {
        $xsd = (string) preg_replace('/name="\s*([^"]+?)\s*"/', 'name="$1"', $xsd);

        return (string) preg_replace_callback(
            '/<xs:pattern\s+([^>]*?)value=(["\'])(.*?)\2/s',
            static function (array $m): string {
                $val = str_replace(
                    ['(?:', '[12][$0-9]', '\s*'],
                    ['(', '[12][0-9]', '[ \t\r\n]*'],
                    $m[3]
                );

                return '<xs:pattern ' . $m[1] . 'value=' . $m[2] . $val . $m[2];
            },
            $xsd
        );
    }

    /**
     * Mapea un PagoCompra (real o virtual como PagoRegistroTalento::toVirtualPagoCompra(false)) al arreglo de entrada e-CF.
     */
    public function mapearDesdePagoCompra(
        PagoCompra $pago,
        string $encf,
        ?string $fechaVencimientoSecuencia = null,
        ?CarbonInterface $fechaEmision = null,
    ): array {
        $pago->loadMissing(['pagoItems.item.categoria', 'carrito.usuario']);

        $tipoEcf = DgiiSecuenciaEncf::normalizarTipoEcf($pago->tipo_comprobante ?: 'E32');
        $esTalento = (bool) ($pago->is_talent_registration ?? false);
        $tasas = CheckoutService::obtenerTasasImpuestos();
        $usuario = $pago->user ?? $pago->carrito?->usuario;

        $itemsXml = [];
        $netoItemsGravados = 0.0;
        $impuestosRegistrados = round(max(0.0, (float) ($pago->impuestos ?? 0)), 2);

        foreach ($pago->pagoItems as $pi) {
            $catId = (int) ($pi->item?->id_categoria_item ?? 0);
            $esServicio = $esTalento || $catId === 29;
            $aplicaImpuesto = $esTalento
                ? ($impuestosRegistrados > 0)
                : ($catId !== 29 && (bool) ($pi->item?->categoria?->aplica_impuesto ?? true));

            $cantidad = max(1.0, (float) ($pi->cantidad ?? 1));
            $descuento = round(max(0.0, (float) ($pi->descuento ?? 0)), 2);
            $netoLinea = round((float) ($pi->subtotal ?? 0), 2);
            $precioUnitario = (float) ($pi->precio_unitario ?? 0);

            // Garantizar exactitud lineal MontoItem = round(cantidad * precioUnitario - descuento, 2)
            if (abs(round(($cantidad * $precioUnitario) - $descuento, 2) - $netoLinea) > 0.005) {
                $precioUnitario = round(($netoLinea + $descuento) / $cantidad, 4);
            }

            if ($aplicaImpuesto) {
                $netoItemsGravados += $netoLinea;
            }

            $itemsXml[] = [
                'nombre'                  => $pi->nombre_item ?: ($pi->item?->item ?? 'Artículo'),
                'descripcion'             => $pi->item?->descripcion ?? null,
                'indicador_facturacion'   => $aplicaImpuesto ? 1 : 4,
                'indicador_bien_servicio' => $esServicio ? 2 : 1,
                'cantidad'                => $cantidad,
                'unidad_medida'           => 43,
                'precio_unitario'         => $precioUnitario,
                'descuento_monto'         => $descuento,
            ];
        }

        $costoEnvio = round((float) ($pago->costo_envio ?? 0), 2);
        if ($costoEnvio > 0) {
            $itbisPct = (float) ($tasas['itbis'] ?? 18.0);
            $itbisItems = round($netoItemsGravados * ($itbisPct / 100), 2);
            $itbisEnvio = round($costoEnvio * ($itbisPct / 100), 2);
            // Solo gravar envío si realmente se cobró ITBIS sobre el envío en la orden (evita descuadre en órdenes históricas)
            $envioGravado = $impuestosRegistrados >= round($itbisItems + $itbisEnvio - 0.05, 2);

            $itemsXml[] = [
                'nombre'                  => 'Servicio de envío y logística',
                'indicador_facturacion'   => $envioGravado ? 1 : 4,
                'indicador_bien_servicio' => 2,
                'cantidad'                => 1,
                'unidad_medida'           => 43,
                'precio_unitario'         => $costoEnvio,
            ];
        }

        if (empty($itemsXml)) {
            $impuestos = round(max(0.0, (float) ($pago->impuestos ?? 0)), 2);
            $netoFallback = round(max(0.01, (float) ($pago->total ?? 0) - $impuestos), 2);
            $itemsXml[] = [
                'nombre'                  => 'Consumo en plataforma Cámbialo RD',
                'indicador_facturacion'   => $impuestos > 0 ? 1 : 4,
                'indicador_bien_servicio' => 2,
                'cantidad'                => 1,
                'unidad_medida'           => 43,
                'precio_unitario'         => $netoFallback,
            ];
        }

        $montoTotalPago = round((float) ($pago->total ?? 0), 2);
        $rncCliente = $this->normalizarRnc($pago->rnc_cliente);
        $nombreUsuario = trim((string) (($usuario?->nombres ?? '') . ' ' . ($usuario?->apellidos ?? '')));

        $datos = [
            'tipo_ecf'                    => $tipoEcf,
            'encf'                        => $encf,
            'fecha_emision'               => $fechaEmision ?? $pago->fecha ?? now(),
            'fecha_vencimiento_secuencia' => $fechaVencimientoSecuencia,
            'tipo_ingresos'               => '01',
            'tipo_pago'                   => 1,
            'formas_pago'                 => [
                ['forma_pago' => 3, 'monto_pago' => $montoTotalPago],
            ],
            'numero_factura_interna'      => (string) $pago->id_pago_compra,
            'comprador'                   => [
                'rnc'          => $rncCliente,
                'razon_social' => $pago->razon_social ?: ($nombreUsuario ?: 'Consumidor Final'),
                'correo'       => $usuario?->correo ?? $usuario?->email ?? null,
            ],
            'items'                       => $itemsXml,
            'tasa_itbis_esperada'         => (float) ($tasas['itbis'] ?? 18.00),
        ];

        return $datos;
    }

    /**
     * Mapea un PagoEnvioIntercambio al arreglo de entrada e-CF (tipo 31 o 32).
     */
    public function mapearDesdePagoEnvio(
        PagoEnvioIntercambio $envio,
        string $encf,
        ?string $fechaVencimientoSecuencia = null,
        ?CarbonInterface $fechaEmision = null,
    ): array {
        $envio->loadMissing('usuario');
        $tipoEcf = DgiiSecuenciaEncf::normalizarTipoEcf($envio->tipo_comprobante ?: 'E32');

        $baseEnvio = round((float) ($envio->monto_envio ?? 0), 2);
        $impuestos = round((float) ($envio->impuestos ?? 0), 2);
        $total = round((float) ($envio->monto ?? 0), 2);

        if ($baseEnvio <= 0 && $total > 0) {
            $baseEnvio = $impuestos > 0
                ? round($total - $impuestos, 2)
                : round($total / 1.18, 2);
        }

        $nombreUsuario = trim((string) (($envio->usuario?->nombres ?? '') . ' ' . ($envio->usuario?->apellidos ?? '')));

        return [
            'tipo_ecf'                    => $tipoEcf,
            'encf'                        => $encf,
            'fecha_emision'               => $fechaEmision ?? $envio->created_at ?? now(),
            'fecha_vencimiento_secuencia' => $fechaVencimientoSecuencia,
            'tipo_ingresos'               => '01',
            'tipo_pago'                   => 1,
            'formas_pago'                 => [
                ['forma_pago' => 3, 'monto_pago' => round($baseEnvio + ($impuestos > 0 ? $impuestos : round($baseEnvio * 0.18, 2)), 2)],
            ],
            'numero_factura_interna'      => 'INT-' . $envio->id,
            'comprador'                   => [
                'rnc'          => $this->normalizarRnc($envio->rnc_cliente),
                'razon_social' => $envio->razon_social ?: ($nombreUsuario ?: 'Consumidor Final'),
                'correo'       => $envio->usuario?->correo ?? $envio->usuario?->email ?? null,
            ],
            'items' => [
                [
                    'nombre'                  => 'Servicio de envío para intercambio #' . $envio->id_negociacion,
                    'indicador_facturacion'   => 1,
                    'indicador_bien_servicio' => 2,
                    'cantidad'                => 1,
                    'unidad_medida'           => 43,
                    'precio_unitario'         => $baseEnvio,
                ],
            ],
        ];
    }

    /**
     * Mapea una SolicitudTransporte al arreglo de entrada e-CF (tipo 31 o 32).
     */
    public function mapearDesdeSolicitudTransporte(
        SolicitudTransporte $transporte,
        string $encf,
        ?string $fechaVencimientoSecuencia = null,
        ?CarbonInterface $fechaEmision = null,
    ): array {
        $tipoEcf = DgiiSecuenciaEncf::normalizarTipoEcf($transporte->tipo_comprobante ?: 'E32');
        $itbisPct = (float) ($transporte->itbis_pct ?? 18.00);
        $subtotal = round((float) ($transporte->subtotal_estimado ?? 0), 2);
        $totalBruto = round((float) ($transporte->precio_estimado_total ?? 0), 2);

        if ($subtotal <= 0 && $totalBruto > 0) {
            $imp = round((float) ($transporte->impuestos_estimados ?? 0), 2);
            $subtotal = $imp > 0
                ? round($totalBruto - $imp, 2)
                : round($totalBruto / (1 + ($itbisPct / 100)), 2);
        }

        $nombreCompleto = trim(($transporte->nombre ?? '') . ' ' . ($transporte->apellido ?? ''));
        $rnc = $this->normalizarRnc($transporte->rnc_cliente ?: $transporte->cedula);

        return [
            'tipo_ecf'                    => $tipoEcf,
            'encf'                        => $encf,
            'fecha_emision'               => $fechaEmision ?? $transporte->created_at ?? now(),
            'fecha_vencimiento_secuencia' => $fechaVencimientoSecuencia,
            'tipo_ingresos'               => '01',
            'tipo_pago'                   => 1,
            'formas_pago'                 => [
                ['forma_pago' => 3, 'monto_pago' => round($subtotal * (1 + ($itbisPct / 100)), 2)],
            ],
            'numero_factura_interna'      => 'TRP-' . $transporte->id,
            'comprador'                   => [
                'rnc'          => $rnc,
                'razon_social' => $transporte->razon_social ?: ($nombreCompleto ?: 'Consumidor Final'),
                'correo'       => $transporte->correo ?: null,
                'direccion'    => $transporte->direccion ?: null,
                'telefono'     => $transporte->telefono ?: null,
            ],
            'items' => [
                [
                    'nombre'                  => 'Servicio de transporte (' . ($transporte->tipo_servicio ?: 'Carga') . ')',
                    'indicador_facturacion'   => 1,
                    'indicador_bien_servicio' => 2,
                    'cantidad'                => 1,
                    'unidad_medida'           => 43,
                    'precio_unitario'         => $subtotal,
                ],
            ],
        ];
    }

    /**
     * Mapea una Nota de Crédito Electrónica (E34) a partir de un comprobante origen emitido.
     * Calcula automáticamente la regla DGII de >30 días para IndicadorNotaCredito (0 vs 1).
     */
    public function mapearNotaCreditoDesdeComprobante(
        DgiiComprobanteEcf $origen,
        string $encf,
        array $opciones = [],
    ): array {
        $fechaEmision = isset($opciones['fecha_emision'])
            ? Carbon::parse($opciones['fecha_emision'])
            : now();
        $fechaOrigen = $origen->fecha_emision ? Carbon::parse($origen->fecha_emision) : $fechaEmision;
        $diasTranscurridos = $fechaOrigen->startOfDay()->diffInDays($fechaEmision->copy()->startOfDay(), false);

        $indicadorNotaCredito = $opciones['indicador_nota_credito'] ?? ($diasTranscurridos > 30 ? 1 : 0);

        $tipoNota = ($opciones['tipo_ecf'] ?? '34') === '33' ? '33' : '34';
        $codigoMod = (int) ($opciones['codigo_modificacion'] ?? 1);

        $items = $opciones['items'] ?? null;
        if (empty($items)) {
            $itbisOrigen = round((float) $origen->total_itbis, 2);
            $montoOrigen = round((float) $origen->monto_total, 2);

            if ($codigoMod === 3 && isset($opciones['nuevo_monto']) && is_numeric($opciones['nuevo_monto'])) {
                $nuevoMonto = round((float) $opciones['nuevo_monto'], 2);
                $diferencia = round(abs($nuevoMonto - $montoOrigen), 2);
                if ($diferencia < 0.01) {
                    throw new InvalidArgumentException('El nuevo monto debe ser mayor o menor al monto original del comprobante.');
                }
                $neto = $itbisOrigen > 0
                    ? max(0.01, round($diferencia / 1.18, 2))
                    : max(0.01, $diferencia);
                $descDefault = ($tipoNota === '33' ? 'Ajuste / cargo adicional ref. ' : 'Ajuste / rebaja de monto ref. ') . $origen->encf;
            } else {
                $neto = max(0.01, round($montoOrigen - $itbisOrigen, 2));
                $descDefault = 'Devolución / anulación total ref. ' . $origen->encf;
            }

            $items = [
                [
                    'nombre'                  => $opciones['descripcion_item'] ?? $descDefault,
                    'indicador_facturacion'   => $itbisOrigen > 0 ? 1 : 4,
                    'indicador_bien_servicio' => 2,
                    'cantidad'                => 1,
                    'unidad_medida'           => 43,
                    'precio_unitario'         => $neto,
                ],
            ];
        }

        $datos = [
            'tipo_ecf'                    => $tipoNota,
            'encf'                        => $encf,
            'fecha_emision'               => $fechaEmision,
            'fecha_vencimiento_secuencia' => $opciones['fecha_vencimiento_secuencia'] ?? null,
            'indicador_nota_credito'      => (int) $indicadorNotaCredito,
            'tipo_ingresos'               => '01',
            'tipo_pago'                   => 1,
            'comprador'                   => array_filter([
                'rnc'          => $origen->rnc_receptor,
                'razon_social' => $origen->razon_social_receptor ?: ($origen->rnc_receptor ? 'Cliente' : null),
            ]),
            'items' => $items,
            'referencia' => [
                'ncf_modificado'         => $origen->encf,
                'fecha_ncf_modificado'   => $fechaOrigen,
                'codigo_modificacion'    => $codigoMod,
                'razon_modificacion'     => $opciones['razon_modificacion'] ?? 'Anulación o devolución de comprobante',
                'rnc_otro_contribuyente' => $opciones['rnc_otro_contribuyente'] ?? null,
            ],
        ];

        return $datos;
    }

    /**
     * Normaliza, calcula totales cuadratura DGII y prepara estructura homogénea antes de armar XML.
     */
    private function prepararDatosEcf(array $datos): array
    {
        $tipoEcf = DgiiSecuenciaEncf::normalizarTipoEcf((string) ($datos['tipo_ecf'] ?? ''));
        if (!in_array($tipoEcf, self::TIPOS_SOPORTADOS, true)) {
            throw new InvalidArgumentException("El constructor e-CF actualmente soporta tipos 31, 32 y 34; recibido '{$tipoEcf}'.");
        }

        $encf = strtoupper(trim((string) ($datos['encf'] ?? '')));
        if (!preg_match('/^E' . $tipoEcf . '\d{10}$/', $encf)) {
            throw new InvalidArgumentException("Formato e-NCF inválido para tipo {$tipoEcf}: '{$encf}' (esperado E{$tipoEcf} + 10 dígitos).");
        }

        $env = (string) ($datos['ambiente'] ?? config('dgii.env', 'testecf'));
        $fechaEmision = $this->formatearFecha($datos['fecha_emision'] ?? now());
        $fechaHoraFirma = $this->formatearFechaHora($datos['fecha_hora_firma'] ?? now());

        $fechaVenc = null;
        if (in_array($tipoEcf, ['31', '33', '41', '43', '44', '45'], true)) {
            if (!empty($datos['fecha_vencimiento_secuencia'])) {
                $fechaVenc = $this->formatearFecha($datos['fecha_vencimiento_secuencia']);
            } elseif ($env === 'testecf') {
                $fechaVenc = '31-12-2028';
            } else {
                throw new InvalidArgumentException("E{$tipoEcf} requiere fecha_vencimiento_secuencia (FechaVencimientoSecuencia).");
            }
        }

        $rncEmisor = $this->normalizarRnc($datos['emisor']['rnc'] ?? config('dgii.rnc_emisor'));
        if ($rncEmisor === null) {
            throw new InvalidArgumentException('El RNC Emisor configurado debe tener 9 u 11 dígitos numéricos.');
        }

        $razonEmisor = $this->limpiarTexto((string) ($datos['emisor']['razon_social'] ?? config('dgii.razon_social', 'CÁMBIALO RD')), 150);
        $direccionEmisor = $this->limpiarTexto((string) ($datos['emisor']['direccion'] ?? config('dgii.direccion')), 100);
        if ($razonEmisor === '' || $direccionEmisor === '') {
            throw new InvalidArgumentException('RazonSocialEmisor y DireccionEmisor son obligatorios en DGII.');
        }

        $emisor = [
            'rnc'                => $rncEmisor,
            'razon_social'       => $razonEmisor,
            'nombre_comercial'   => $this->limpiarTexto((string) ($datos['emisor']['nombre_comercial'] ?? config('dgii.nombre_comercial', '')), 150),
            'sucursal'           => $this->limpiarTexto((string) ($datos['emisor']['sucursal'] ?? config('dgii.sucursal', '')), 20),
            'direccion'          => $direccionEmisor,
            'municipio_codigo'   => $this->normalizarCodigoUbicacion($datos['emisor']['municipio_codigo'] ?? config('dgii.municipio_codigo')),
            'provincia_codigo'   => $this->normalizarCodigoUbicacion($datos['emisor']['provincia_codigo'] ?? config('dgii.provincia_codigo')),
            'telefono'           => $this->formatearTelefono($datos['emisor']['telefono'] ?? config('dgii.telefono')),
            'correo'             => $this->limpiarCorreo($datos['emisor']['correo'] ?? config('dgii.correo')),
            'web'                => $this->limpiarTexto((string) ($datos['emisor']['web'] ?? config('dgii.web', '')), 50),
            'actividad_economica' => $this->limpiarTexto((string) ($datos['emisor']['actividad_economica'] ?? config('dgii.actividad_economica', '')), 100),
            'numero_factura_interna' => $this->limpiarTexto((string) ($datos['numero_factura_interna'] ?? ''), 20),
        ];

        $compradorIn = $datos['comprador'] ?? [];
        $rncComprador = $this->normalizarRnc($compradorIn['rnc'] ?? null);
        $razonComprador = $this->limpiarTexto((string) ($compradorIn['razon_social'] ?? ''), 150);

        if (in_array($tipoEcf, ['31', '41', '45'], true)) {
            if ($rncComprador === null) {
                throw new InvalidArgumentException("El comprobante E{$tipoEcf} requiere RNCComprador de 9 u 11 dígitos.");
            }
            if ($razonComprador === '') {
                throw new InvalidArgumentException("El comprobante E{$tipoEcf} requiere RazonSocialComprador.");
            }
        } elseif ($tipoEcf === '44') {
            if ($razonComprador === '') {
                throw new InvalidArgumentException('El comprobante E44 (Regímenes Especiales) requiere RazonSocialComprador.');
            }
        } elseif ($tipoEcf === '32' && $razonComprador === '' && $rncComprador === null) {
            $razonComprador = 'Consumidor Final';
        }

        $comprador = [
            'rnc'                      => $rncComprador,
            'identificador_extranjero' => $rncComprador ? null : $this->limpiarTexto((string) ($compradorIn['identificador_extranjero'] ?? ''), 20),
            'razon_social'             => $razonComprador,
            'correo'                   => $this->limpiarCorreo($compradorIn['correo'] ?? null),
            'direccion'                => $this->limpiarTexto((string) ($compradorIn['direccion'] ?? ''), 100),
            'telefono'                 => $this->formatearTelefono($compradorIn['telefono'] ?? null),
        ];

        $rawItems = $datos['items'] ?? [];
        if (!is_array($rawItems) || empty($rawItems)) {
            throw new InvalidArgumentException('El e-CF requiere al menos una línea en DetallesItems.');
        }

        $items = [];
        $acum = [
            'g1' => 0.0, 'has1' => false,
            'g2' => 0.0, 'has2' => false,
            'g3' => 0.0, 'has3' => false,
            'ex' => 0.0, 'has_ex' => false,
            'nf' => 0.0, 'has_nf' => false,
        ];

        foreach (array_values($rawItems) as $idx => $itemIn) {
            // E43 (Gastos Menores) y E44 (Regímenes Especiales) son exentos por normativa DGII (IndicadorFacturacion = 4)
            $indicador = in_array($tipoEcf, ['43', '44'], true)
                ? 4
                : (int) ($itemIn['indicador_facturacion'] ?? 1);
            if (!in_array($indicador, [0, 1, 2, 3, 4], true)) {
                throw new InvalidArgumentException("IndicadorFacturacion inválido ({$indicador}) en línea #" . ($idx + 1));
            }

            $cantidad = round((float) ($itemIn['cantidad'] ?? 1), 2);
            if ($cantidad <= 0) {
                throw new InvalidArgumentException('CantidadItem debe ser mayor a 0 en línea #' . ($idx + 1));
            }

            $precioUnitario = round(max(0.0, (float) ($itemIn['precio_unitario'] ?? 0)), 4);
            $descuento = round(max(0.0, (float) ($itemIn['descuento_monto'] ?? 0)), 2);
            $recargo = round(max(0.0, (float) ($itemIn['recargo_monto'] ?? 0)), 2);

            $montoItem = round(($cantidad * $precioUnitario) - $descuento + $recargo, 2);
            if ($montoItem < 0) {
                throw new InvalidArgumentException('MontoItem no puede ser negativo en línea #' . ($idx + 1));
            }

            match ($indicador) {
                1 => [$acum['g1'] += $montoItem, $acum['has1'] = true],
                2 => [$acum['g2'] += $montoItem, $acum['has2'] = true],
                3 => [$acum['g3'] += $montoItem, $acum['has3'] = true],
                4 => [$acum['ex'] += $montoItem, $acum['has_ex'] = true],
                0 => [$acum['nf'] += $montoItem, $acum['has_nf'] = true],
            };

            $bienOServRaw = $itemIn['indicador_bien_servicio'] ?? 1;
            $bienOServ = in_array(strtolower((string) $bienOServRaw), ['2', 'servicio', 'servicios'], true) ? 2 : 1;

            $items[] = [
                'numero_linea'            => $idx + 1,
                'indicador_facturacion'   => $indicador,
                'nombre'                  => $this->limpiarTexto((string) ($itemIn['nombre'] ?? 'Ítem'), 80) ?: 'Ítem',
                'indicador_bien_servicio' => $bienOServ,
                'descripcion'             => $this->limpiarTexto((string) ($itemIn['descripcion'] ?? ''), 1000),
                'cantidad'                => $cantidad,
                'unidad_medida'           => (int) ($itemIn['unidad_medida'] ?? 43),
                'precio_unitario'         => $precioUnitario,
                'descuento_monto'         => $descuento,
                'recargo_monto'           => $recargo,
                'monto_item'              => $montoItem,
            ];
        }

        $g1 = round($acum['g1'], 2);
        $g2 = round($acum['g2'], 2);
        $g3 = round($acum['g3'], 2);
        $gravadoTotal = round($g1 + $g2 + $g3, 2);
        $exento = round($acum['ex'], 2);

        $itbis1 = $acum['has1'] ? round($g1 * 0.18, 2) : 0.0;
        $itbis2 = $acum['has2'] ? round($g2 * 0.16, 2) : 0.0;
        $itbis3 = 0.0;
        $totalItbis = round($itbis1 + $itbis2 + $itbis3, 2);
        $montoTotal = round($gravadoTotal + $exento + $totalItbis, 2);

        $referencia = null;
        if (in_array($tipoEcf, ['33', '34'], true)) {
            $refIn = $datos['referencia'] ?? [];
            $ncfMod = strtoupper(trim((string) ($refIn['ncf_modificado'] ?? '')));
            if ($ncfMod === '') {
                throw new InvalidArgumentException("E{$tipoEcf} requiere InformacionReferencia.ncf_modificado.");
            }
            $referencia = [
                'ncf_modificado'         => $ncfMod,
                'rnc_otro_contribuyente' => $this->normalizarRnc($refIn['rnc_otro_contribuyente'] ?? null),
                'fecha_ncf_modificado'   => $this->formatearFecha($refIn['fecha_ncf_modificado'] ?? now()),
                'codigo_modificacion'    => (int) ($refIn['codigo_modificacion'] ?? 1),
                'razon_modificacion'     => $this->limpiarTexto((string) ($refIn['razon_modificacion'] ?? ''), 90),
            ];
        }

        $formasPago = [];
        foreach (($datos['formas_pago'] ?? []) as $fp) {
            if (!empty($fp['forma_pago']) && isset($fp['monto_pago'])) {
                $formasPago[] = [
                    'forma_pago' => (int) $fp['forma_pago'],
                    'monto_pago' => round((float) $fp['monto_pago'], 2),
                ];
            }
        }
        if (count($formasPago) === 1 && abs($formasPago[0]['monto_pago'] - $montoTotal) <= 0.05) {
            $formasPago[0]['monto_pago'] = $montoTotal;
        }

        return [
            'ambiente'                    => $env,
            'tipo_ecf'                    => $tipoEcf,
            'encf'                        => $encf,
            'fecha_emision'               => $fechaEmision,
            'fecha_hora_firma'            => $fechaHoraFirma,
            'fecha_vencimiento_secuencia' => $fechaVenc,
            'indicador_nota_credito'      => $tipoEcf === '34' ? (int) ($datos['indicador_nota_credito'] ?? 0) : null,
            'indicador_monto_gravado'     => (int) ($datos['indicador_monto_gravado'] ?? 0),
            'tipo_ingresos'               => (string) ($datos['tipo_ingresos'] ?? '01'),
            'tipo_pago'                   => (int) ($datos['tipo_pago'] ?? 1),
            'fecha_limite_pago'           => !empty($datos['fecha_limite_pago']) ? $this->formatearFecha($datos['fecha_limite_pago']) : null,
            'termino_pago'                => $this->limpiarTexto((string) ($datos['termino_pago'] ?? ''), 15),
            'formas_pago'                 => $formasPago,
            'emisor'                      => $emisor,
            'comprador'                   => $comprador,
            'items'                       => $items,
            'referencia'                  => $referencia,
            'totales'                     => [
                'has_gravado'         => $acum['has1'] || $acum['has2'] || $acum['has3'],
                'has_i1'              => $acum['has1'],
                'has_i2'              => $acum['has2'],
                'has_i3'              => $acum['has3'],
                'has_exento'          => $acum['has_ex'],
                'has_no_facturable'   => $acum['has_nf'],
                'monto_gravado_total' => $gravadoTotal,
                'monto_gravado_i1'    => $g1,
                'monto_gravado_i2'    => $g2,
                'monto_gravado_i3'    => $g3,
                'monto_exento'        => $exento,
                'total_itbis'         => $totalItbis,
                'total_itbis_1'       => $itbis1,
                'total_itbis_2'       => $itbis2,
                'total_itbis_3'       => $itbis3,
                'monto_total'         => $montoTotal,
                'monto_no_facturable' => round($acum['nf'], 2),
            ],
        ];
    }

    private function construirEcfDesdePreparado(array $p): string
    {
        $doc = $this->crearDocumento();
        $root = $doc->createElement('ECF');
        $doc->appendChild($root);

        $enc = $doc->createElement('Encabezado');
        $root->appendChild($enc);
        $this->appendText($doc, $enc, 'Version', '1.0');

        // 1. IdDoc (orden estricto XSD según tipo)
        $this->agregarIdDocEcf($doc, $enc, $p);

        // 2. Emisor
        $this->agregarEmisorEcf($doc, $enc, $p);

        // 3. Comprador (requerido en 31 y 32; opcional en 34)
        $this->agregarCompradorEcf($doc, $enc, $p);

        // 4. Totales
        $this->agregarTotalesEcf($doc, $enc, $p['totales'], true, $p['tipo_ecf']);

        // 5. DetallesItems
        $this->agregarDetallesItems($doc, $root, $p['items'], $p['tipo_ecf']);

        // 6. InformacionReferencia (obligatoria en 33 y 34)
        if (in_array($p['tipo_ecf'], ['33', '34'], true) && $p['referencia'] !== null) {
            $refEl = $doc->createElement('InformacionReferencia');
            $root->appendChild($refEl);
            $this->appendText($doc, $refEl, 'NCFModificado', $p['referencia']['ncf_modificado']);
            if (!empty($p['referencia']['rnc_otro_contribuyente'])) {
                $this->appendText($doc, $refEl, 'RNCOtroContribuyente', $p['referencia']['rnc_otro_contribuyente']);
            }
            $this->appendText($doc, $refEl, 'FechaNCFModificado', $p['referencia']['fecha_ncf_modificado']);
            $this->appendText($doc, $refEl, 'CodigoModificacion', (string) $p['referencia']['codigo_modificacion']);
            if (!empty($p['referencia']['razon_modificacion'])) {
                $this->appendText($doc, $refEl, 'RazonModificacion', $p['referencia']['razon_modificacion']);
            }
        }

        // 7. FechaHoraFirma
        $this->appendText($doc, $root, 'FechaHoraFirma', $p['fecha_hora_firma']);

        return $this->serializarDocumento($doc);
    }

    private function agregarIdDocEcf(DOMDocument $doc, DOMElement $enc, array $p): void
    {
        $idDoc = $doc->createElement('IdDoc');
        $enc->appendChild($idDoc);

        $this->appendText($doc, $idDoc, 'TipoeCF', $p['tipo_ecf']);
        $this->appendText($doc, $idDoc, 'eNCF', $p['encf']);

        if (in_array($p['tipo_ecf'], ['31', '33', '41', '43', '44', '45'], true) && !empty($p['fecha_vencimiento_secuencia'])) {
            $this->appendText($doc, $idDoc, 'FechaVencimientoSecuencia', $p['fecha_vencimiento_secuencia']);
        }
        if ($p['tipo_ecf'] === '34') {
            $this->appendText($doc, $idDoc, 'IndicadorNotaCredito', (string) $p['indicador_nota_credito']);
        }
        if (!in_array($p['tipo_ecf'], ['43', '44'], true)) {
            $this->appendText($doc, $idDoc, 'IndicadorMontoGravado', (string) $p['indicador_monto_gravado']);
        }
        if (!in_array($p['tipo_ecf'], ['41', '43'], true)) {
            $this->appendText($doc, $idDoc, 'TipoIngresos', $p['tipo_ingresos']);
        }
        $this->appendText($doc, $idDoc, 'TipoPago', (string) $p['tipo_pago']);

        if ($p['tipo_ecf'] !== '43' && $p['tipo_pago'] === 2 && !empty($p['fecha_limite_pago'])) {
            $this->appendText($doc, $idDoc, 'FechaLimitePago', $p['fecha_limite_pago']);
        }
        if (!in_array($p['tipo_ecf'], ['34', '43'], true) && !empty($p['termino_pago'])) {
            $this->appendText($doc, $idDoc, 'TerminoPago', $p['termino_pago']);
        }
        if (!in_array($p['tipo_ecf'], ['34', '43'], true) && !empty($p['formas_pago'])) {
            $this->agregarTablaFormasPago($doc, $idDoc, $p['formas_pago']);
        }
    }

    private function agregarTablaFormasPago(DOMDocument $doc, DOMElement $idDoc, array $formasPago): void
    {
        $tabla = $doc->createElement('TablaFormasPago');
        $idDoc->appendChild($tabla);
        foreach (array_slice($formasPago, 0, 7) as $fp) {
            $formaEl = $doc->createElement('FormaDePago');
            $tabla->appendChild($formaEl);
            $this->appendText($doc, $formaEl, 'FormaPago', (string) $fp['forma_pago']);
            $this->appendText($doc, $formaEl, 'MontoPago', $this->formatearDecimal((float) $fp['monto_pago'], 2));
        }
    }

    private function agregarEmisorEcf(DOMDocument $doc, DOMElement $enc, array $p): void
    {
        $e = $p['emisor'];
        $emisorEl = $doc->createElement('Emisor');
        $enc->appendChild($emisorEl);

        $this->appendText($doc, $emisorEl, 'RNCEmisor', $e['rnc']);
        $this->appendText($doc, $emisorEl, 'RazonSocialEmisor', $e['razon_social']);
        if (!empty($e['nombre_comercial'])) {
            $this->appendText($doc, $emisorEl, 'NombreComercial', $e['nombre_comercial']);
        }
        if (!empty($e['sucursal'])) {
            $this->appendText($doc, $emisorEl, 'Sucursal', $e['sucursal']);
        }
        $this->appendText($doc, $emisorEl, 'DireccionEmisor', $e['direccion']);
        if (!empty($e['municipio_codigo'])) {
            $this->appendText($doc, $emisorEl, 'Municipio', $e['municipio_codigo']);
        }
        if (!empty($e['provincia_codigo'])) {
            $this->appendText($doc, $emisorEl, 'Provincia', $e['provincia_codigo']);
        }
        if (!empty($e['telefono'])) {
            $tablaTel = $doc->createElement('TablaTelefonoEmisor');
            $emisorEl->appendChild($tablaTel);
            $this->appendText($doc, $tablaTel, 'TelefonoEmisor', $e['telefono']);
        }
        if (!empty($e['correo'])) {
            $this->appendText($doc, $emisorEl, 'CorreoEmisor', $e['correo']);
        }
        if (!empty($e['web'])) {
            $this->appendText($doc, $emisorEl, 'WebSite', $e['web']);
        }
        if (!empty($e['actividad_economica'])) {
            $this->appendText($doc, $emisorEl, 'ActividadEconomica', $e['actividad_economica']);
        }
        if (!empty($e['numero_factura_interna'])) {
            $this->appendText($doc, $emisorEl, 'NumeroFacturaInterna', $e['numero_factura_interna']);
        }
        $this->appendText($doc, $emisorEl, 'FechaEmision', $p['fecha_emision']);
    }

    private function agregarCompradorEcf(DOMDocument $doc, DOMElement $enc, array $p): void
    {
        if ($p['tipo_ecf'] === '43') {
            return;
        }
        $c = $p['comprador'];
        $tieneDatos = !empty($c['rnc']) || !empty($c['identificador_extranjero']) || !empty($c['razon_social']);
        if ($p['tipo_ecf'] === '34' && !$tieneDatos) {
            return;
        }

        $compEl = $doc->createElement('Comprador');
        $enc->appendChild($compEl);

        if (!empty($c['rnc'])) {
            $this->appendText($doc, $compEl, 'RNCComprador', $c['rnc']);
        } elseif ($p['tipo_ecf'] !== '31' && !empty($c['identificador_extranjero'])) {
            $this->appendText($doc, $compEl, 'IdentificadorExtranjero', $c['identificador_extranjero']);
        }
        if (!empty($c['razon_social'])) {
            $this->appendText($doc, $compEl, 'RazonSocialComprador', $c['razon_social']);
        }
        if (!empty($c['correo'])) {
            $this->appendText($doc, $compEl, 'CorreoComprador', $c['correo']);
        }
        if (!empty($c['direccion'])) {
            $this->appendText($doc, $compEl, 'DireccionComprador', $c['direccion']);
        }
        if (!empty($c['telefono'])) {
            $this->appendText($doc, $compEl, 'TelefonoAdicional', $c['telefono']);
        }
    }

    private function agregarTotalesEcf(DOMDocument $doc, DOMElement $enc, array $t, bool $incluirTasasItbis = true, string $tipoEcf = '31'): void
    {
        $totEl = $doc->createElement('Totales');
        $enc->appendChild($totEl);

        if ($t['has_gravado']) {
            $this->appendText($doc, $totEl, 'MontoGravadoTotal', $this->formatearDecimal($t['monto_gravado_total']));
        }
        if ($t['has_i1']) {
            $this->appendText($doc, $totEl, 'MontoGravadoI1', $this->formatearDecimal($t['monto_gravado_i1']));
        }
        if ($t['has_i2']) {
            $this->appendText($doc, $totEl, 'MontoGravadoI2', $this->formatearDecimal($t['monto_gravado_i2']));
        }
        if ($t['has_i3']) {
            $this->appendText($doc, $totEl, 'MontoGravadoI3', $this->formatearDecimal($t['monto_gravado_i3']));
        }
        if ($t['has_exento']) {
            $this->appendText($doc, $totEl, 'MontoExento', $this->formatearDecimal($t['monto_exento']));
        }

        if ($incluirTasasItbis) {
            if ($t['has_i1']) {
                $this->appendText($doc, $totEl, 'ITBIS1', '18');
            }
            if ($t['has_i2']) {
                $this->appendText($doc, $totEl, 'ITBIS2', '16');
            }
            if ($t['has_i3']) {
                $this->appendText($doc, $totEl, 'ITBIS3', '0');
            }
        }

        if ($t['has_gravado']) {
            $this->appendText($doc, $totEl, 'TotalITBIS', $this->formatearDecimal($t['total_itbis']));
        }
        if ($t['has_i1']) {
            $this->appendText($doc, $totEl, 'TotalITBIS1', $this->formatearDecimal($t['total_itbis_1']));
        }
        if ($t['has_i2']) {
            $this->appendText($doc, $totEl, 'TotalITBIS2', $this->formatearDecimal($t['total_itbis_2']));
        }
        if ($t['has_i3']) {
            $this->appendText($doc, $totEl, 'TotalITBIS3', $this->formatearDecimal($t['total_itbis_3']));
        }

        $this->appendText($doc, $totEl, 'MontoTotal', $this->formatearDecimal($t['monto_total']));

        if (!empty($t['has_no_facturable'])) {
            $this->appendText($doc, $totEl, 'MontoNoFacturable', $this->formatearDecimal($t['monto_no_facturable']));
            $this->appendText($doc, $totEl, 'MontoPeriodo', $this->formatearDecimal($t['monto_total'] + $t['monto_no_facturable']));
        }

        if ($tipoEcf === '41' && $t['has_gravado'] && $t['total_itbis'] > 0) {
            $this->appendText($doc, $totEl, 'TotalITBISRetenido', $this->formatearDecimal($t['total_itbis']));
        }
    }

    private function agregarDetallesItems(DOMDocument $doc, DOMElement $root, array $items, string $tipoEcf = '31'): void
    {
        $detalles = $doc->createElement('DetallesItems');
        $root->appendChild($detalles);

        foreach ($items as $it) {
            $itemEl = $doc->createElement('Item');
            $detalles->appendChild($itemEl);

            $this->appendText($doc, $itemEl, 'NumeroLinea', (string) $it['numero_linea']);
            $this->appendText($doc, $itemEl, 'IndicadorFacturacion', (string) $it['indicador_facturacion']);

            // E41 (Compras a proveedor informal) requiere bloque <Retencion> obligatorio por línea
            if ($tipoEcf === '41') {
                $retEl = $doc->createElement('Retencion');
                $itemEl->appendChild($retEl);
                $this->appendText($doc, $retEl, 'IndicadorAgenteRetencionoPercepcion', '1');
                if ($it['indicador_facturacion'] === 1) {
                    $itbisRet = round($it['monto_item'] * 0.18, 2);
                    $this->appendText($doc, $retEl, 'MontoITBISRetenido', $this->formatearDecimal($itbisRet, 2));
                }
                if (!empty($it['monto_isr_retenido'])) {
                    $this->appendText($doc, $retEl, 'MontoISRRetenido', $this->formatearDecimal((float) $it['monto_isr_retenido'], 2));
                }
            }

            $this->appendText($doc, $itemEl, 'NombreItem', $it['nombre']);
            $this->appendText($doc, $itemEl, 'IndicadorBienoServicio', (string) $it['indicador_bien_servicio']);

            if (!empty($it['descripcion'])) {
                $this->appendText($doc, $itemEl, 'DescripcionItem', $it['descripcion']);
            }

            $this->appendText($doc, $itemEl, 'CantidadItem', $this->formatearDecimal($it['cantidad'], 2));
            $this->appendText($doc, $itemEl, 'UnidadMedida', (string) $it['unidad_medida']);

            $decPrecio = fmod($it['precio_unitario'] * 100, 1.0) !== 0.0 ? 4 : 2;
            $this->appendText($doc, $itemEl, 'PrecioUnitarioItem', $this->formatearDecimal($it['precio_unitario'], $decPrecio));

            if ($tipoEcf !== '43' && $it['descuento_monto'] > 0) {
                $descFmt = $this->formatearDecimal($it['descuento_monto'], 2);
                $this->appendText($doc, $itemEl, 'DescuentoMonto', $descFmt);

                $tablaSubDesc = $doc->createElement('TablaSubDescuento');
                $itemEl->appendChild($tablaSubDesc);
                $subDesc = $doc->createElement('SubDescuento');
                $tablaSubDesc->appendChild($subDesc);
                $this->appendText($doc, $subDesc, 'TipoSubDescuento', '$');
                $this->appendText($doc, $subDesc, 'MontoSubDescuento', $descFmt);
            }

            if ($tipoEcf !== '43' && $it['recargo_monto'] > 0) {
                $recFmt = $this->formatearDecimal($it['recargo_monto'], 2);
                $this->appendText($doc, $itemEl, 'RecargoMonto', $recFmt);

                $tablaSubRec = $doc->createElement('TablaSubRecargo');
                $itemEl->appendChild($tablaSubRec);
                $subRec = $doc->createElement('SubRecargo');
                $tablaSubRec->appendChild($subRec);
                $this->appendText($doc, $subRec, 'TipoSubRecargo', '$');
                $this->appendText($doc, $subRec, 'MontoSubRecargo', $recFmt);
            }

            $this->appendText($doc, $itemEl, 'MontoItem', $this->formatearDecimal($it['monto_item'], 2));
        }
    }

    private function construirRfceDesdePreparado(array $p, string $codigoSeguridad): string
    {
        $doc = $this->crearDocumento();
        $root = $doc->createElement('RFCE');
        $doc->appendChild($root);

        $enc = $doc->createElement('Encabezado');
        $root->appendChild($enc);
        $this->appendText($doc, $enc, 'Version', '1.0');

        $idDoc = $doc->createElement('IdDoc');
        $enc->appendChild($idDoc);
        $this->appendText($doc, $idDoc, 'TipoeCF', '32');
        $this->appendText($doc, $idDoc, 'eNCF', $p['encf']);
        $this->appendText($doc, $idDoc, 'TipoIngresos', $p['tipo_ingresos']);
        $this->appendText($doc, $idDoc, 'TipoPago', (string) $p['tipo_pago']);
        if (!empty($p['formas_pago'])) {
            $this->agregarTablaFormasPago($doc, $idDoc, $p['formas_pago']);
        }

        $emisorEl = $doc->createElement('Emisor');
        $enc->appendChild($emisorEl);
        $this->appendText($doc, $emisorEl, 'RNCEmisor', $p['emisor']['rnc']);
        $this->appendText($doc, $emisorEl, 'RazonSocialEmisor', $p['emisor']['razon_social']);
        $this->appendText($doc, $emisorEl, 'FechaEmision', $p['fecha_emision']);

        $compEl = $doc->createElement('Comprador');
        $enc->appendChild($compEl);
        $c = $p['comprador'];
        if (!empty($c['rnc'])) {
            $this->appendText($doc, $compEl, 'RNCComprador', $c['rnc']);
        } elseif (!empty($c['identificador_extranjero'])) {
            $this->appendText($doc, $compEl, 'IdentificadorExtranjero', $c['identificador_extranjero']);
        }
        if (!empty($c['razon_social'])) {
            $this->appendText($doc, $compEl, 'RazonSocialComprador', $c['razon_social']);
        }

        $t = $p['totales'];
        $tNormalizado = [
            'has_gravado'         => ($t['monto_gravado_total'] ?? 0) > 0 || ($t['has_gravado'] ?? false),
            'has_i1'              => ($t['monto_gravado_i1'] ?? 0) > 0 || ($t['has_i1'] ?? false),
            'has_i2'              => ($t['monto_gravado_i2'] ?? 0) > 0 || ($t['has_i2'] ?? false),
            'has_i3'              => ($t['monto_gravado_i3'] ?? 0) > 0 || ($t['has_i3'] ?? false),
            'has_exento'          => ($t['monto_exento'] ?? 0) > 0 || ($t['has_exento'] ?? false),
            'has_no_facturable'   => ($t['monto_no_facturable'] ?? 0) != 0 || ($t['has_no_facturable'] ?? false),
            'monto_gravado_total' => (float) ($t['monto_gravado_total'] ?? 0),
            'monto_gravado_i1'    => (float) ($t['monto_gravado_i1'] ?? 0),
            'monto_gravado_i2'    => (float) ($t['monto_gravado_i2'] ?? 0),
            'monto_gravado_i3'    => (float) ($t['monto_gravado_i3'] ?? 0),
            'monto_exento'        => (float) ($t['monto_exento'] ?? 0),
            'total_itbis'         => (float) ($t['total_itbis'] ?? 0),
            'total_itbis_1'       => (float) ($t['total_itbis_1'] ?? 0),
            'total_itbis_2'       => (float) ($t['total_itbis_2'] ?? 0),
            'total_itbis_3'       => (float) ($t['total_itbis_3'] ?? 0),
            'monto_total'         => (float) ($t['monto_total'] ?? 0),
            'monto_no_facturable' => (float) ($t['monto_no_facturable'] ?? 0),
        ];

        $this->agregarTotalesEcf($doc, $enc, $tNormalizado, false);
        $this->appendText($doc, $enc, 'CodigoSeguridadeCF', $codigoSeguridad);

        return $this->serializarDocumento($doc);
    }

    private function crearDocumento(): DOMDocument
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = false;

        return $doc;
    }

    private function appendText(DOMDocument $doc, DOMElement $parent, string $name, string $value): void
    {
        $el = $doc->createElement($name);
        $el->appendChild($doc->createTextNode($value));
        $parent->appendChild($el);
    }

    private function serializarDocumento(DOMDocument $doc): string
    {
        $xml = $doc->saveXML();
        if ($xml === false) {
            throw new RuntimeException('No se pudo serializar el XML DGII.');
        }

        return $xml;
    }

    private function limpiarTexto(string $texto, int $max): string
    {
        $limpio = trim((string) preg_replace('/\s+/u', ' ', $texto));
        if ($limpio === '') {
            return '';
        }

        return mb_substr($limpio, 0, $max, 'UTF-8');
    }

    private function limpiarCorreo(?string $correo): ?string
    {
        $val = trim((string) $correo);
        if ($val === '' || mb_strlen($val, 'UTF-8') > 80 || !filter_var($val, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        // En W3C XML Schema 1.0 (\w excluye "_"), el patrón CorreoValidationType rechaza guiones bajos
        if (!preg_match('/^[\p{L}\p{N}]+([-+.][\p{L}\p{N}]+)*@[\p{L}\p{N}]+([-.][\p{L}\p{N}]+)*\.[\p{L}\p{N}]+([-.][\p{L}\p{N}]+)*$/u', $val)) {
            return null;
        }

        return $val;
    }

    private function normalizarCodigoUbicacion(?string $codigo): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $codigo);

        return strlen((string) $digits) === 6 ? $digits : null;
    }

    private function normalizarRnc(?string $rnc): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $rnc);
        $len = strlen((string) $digits);

        return in_array($len, [9, 11], true) ? $digits : null;
    }

    private function formatearTelefono(?string $telefono): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $telefono);
        if (strlen((string) $digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }
        if (strlen((string) $digits) !== 10) {
            return null;
        }

        return substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 4);
    }

    private function formatearDecimal(float $valor, int $decimales = 2): string
    {
        return number_format($valor, $decimales, '.', '');
    }

    private function formatearFecha(CarbonInterface|\DateTimeInterface|string $fecha): string
    {
        if (is_string($fecha) && preg_match('/^\d{2}-\d{2}-\d{4}$/', trim($fecha))) {
            return trim($fecha);
        }

        return Carbon::parse($fecha)->format('d-m-Y');
    }

    private function formatearFechaHora(CarbonInterface|\DateTimeInterface|string $fechaHora): string
    {
        if (is_string($fechaHora) && preg_match('/^\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}$/', trim($fechaHora))) {
            return trim($fechaHora);
        }

        return Carbon::parse($fechaHora)->format('d-m-Y H:i:s');
    }

    private function extraerNumeroDeEncf(string $encf, string $tipoEsperado): int
    {
        if (!preg_match('/^E(\d{2})(\d{10})$/', $encf, $m)) {
            throw new InvalidArgumentException("e-NCF inválido en rango ANECF: '{$encf}'.");
        }
        if ($m[1] !== $tipoEsperado) {
            throw new InvalidArgumentException("El e-NCF '{$encf}' no coincide con TipoeCF '{$tipoEsperado}'.");
        }
        $num = (int) $m[2];
        if ($num <= 0) {
            throw new InvalidArgumentException("El secuencial del e-NCF '{$encf}' debe ser > 0.");
        }

        return $num;
    }

    /**
     * @return string[]
     */
    private function recolectarErroresLibxml(): array
    {
        $lista = [];
        foreach (libxml_get_errors() as $err) {
            $lista[] = sprintf('[Línea %d] %s', $err->line, trim($err->message));
        }

        return $lista;
    }
}

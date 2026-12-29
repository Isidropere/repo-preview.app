<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Ambiente DGII Facturación Electrónica (e-CF)
    |--------------------------------------------------------------------------
    | Valores válidos: 'testecf' (pre-certificación), 'certecf' (certificación), 'ecf' (producción)
    */
    'env' => env('DGII_ENV', 'testecf'),

    /*
    |--------------------------------------------------------------------------
    | Datos fiscales del emisor (Cámbialo RD)
    |--------------------------------------------------------------------------
    */
    'rnc_emisor'          => env('DGII_RNC_EMISOR', '132968808'),
    'razon_social'        => env('DGII_RAZON_SOCIAL', 'CAMBIALORD COM SRL'),
    'nombre_comercial'    => env('DGII_NOMBRE_COMERCIAL', 'CAMBIALO RD'),
    'sucursal'            => env('DGII_SUCURSAL', ''),
    'direccion'           => env('DGII_DIRECCION', 'Napoleón Bonaparte, Manzana T, Edificio 21, Res. Pablo Mella Morales II'),
    'municipio_codigo'    => env('DGII_MUNICIPIO_CODIGO', '320300'), // 320300 Santo Domingo Norte / 010100 Distrito Nacional
    'provincia_codigo'    => env('DGII_PROVINCIA_CODIGO', '320000'), // 320000 Provincia Santo Domingo / 010000 Distrito Nacional
    'telefono'            => env('DGII_TELEFONO', '829-963-4839'),
    'correo'              => env('DGII_CORREO', 'cambialord.com@gmail.com'),
    'web'                 => env('DGII_WEBSITE', 'cambialord.com.do'),
    'actividad_economica' => env('DGII_ACTIVIDAD_ECONOMICA', ''),

    /*
    |--------------------------------------------------------------------------
    | Esquemas XSD oficiales DGII y directorio de almacenamiento XML
    |--------------------------------------------------------------------------
    */
    'xsd_dir'          => resource_path('dgii/xsd'),
    'xml_storage_disk' => env('DGII_XML_DISK', 'local'),
    'rfce_umbral'      => 250000.00,
    'auto_emit'        => filter_var(env('DGII_AUTO_EMIT', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Certificado Digital Tributario (.p12 / .pfx compatible con PHP/OpenSSL 3)
    |--------------------------------------------------------------------------
    | Ruta relativa al disco 'local' (storage/app/private) o ruta absoluta.
    */
    'cert_path'     => env('DGII_CERT_PATH', 'dgii/certificado_php83.p12'),
    'cert_password' => env('DGII_CERT_PASSWORD', ''),

    /*
    |--------------------------------------------------------------------------
    | Endpoints base oficiales DGII por ambiente
    |--------------------------------------------------------------------------
    */
    'status_base'    => env('DGII_STATUS_BASE', 'https://statusecf.dgii.gov.do'),
    'status_api_key' => env('DGII_STATUS_API_KEY', ''),

    'environments' => [
        'testecf' => [
            'label'             => 'Pre-certificación (TestECF)',
            'auth_base'         => 'https://ecf.dgii.gov.do/testecf/autenticacion',
            'recepcion_base'    => 'https://ecf.dgii.gov.do/testecf/recepcion',
            'rfce_base'         => 'https://fc.dgii.gov.do/testecf/recepcionfc',
            'consulta_rfce'     => 'https://fc.dgii.gov.do/testecf/consultarfce',
            'consulta_estado'   => 'https://ecf.dgii.gov.do/testecf/consultaestado',
            'consulta_res'      => 'https://ecf.dgii.gov.do/testecf/consultaresultado',
            'consulta_trackids' => 'https://ecf.dgii.gov.do/testecf/consultatrackids',
            'aprobacion_base'   => 'https://ecf.dgii.gov.do/testecf/aprobacioncomercial',
            'anulacion_base'    => 'https://ecf.dgii.gov.do/testecf/anulacionrangos',
            'directorio_base'   => 'https://ecf.dgii.gov.do/testecf/consultadirectorio',
            'timbre_ecf'        => 'https://ecf.dgii.gov.do/testecf/consultatimbre',
            'timbre_fc'         => 'https://fc.dgii.gov.do/testecf/consultatimbrefc',
        ],
        'certecf' => [
            'label'             => 'Certificación (CerteCF)',
            'auth_base'         => 'https://ecf.dgii.gov.do/certecf/autenticacion',
            'recepcion_base'    => 'https://ecf.dgii.gov.do/certecf/recepcion',
            'rfce_base'         => 'https://fc.dgii.gov.do/certecf/recepcionfc',
            'consulta_rfce'     => 'https://fc.dgii.gov.do/certecf/consultarfce',
            'consulta_estado'   => 'https://ecf.dgii.gov.do/certecf/consultaestado',
            'consulta_res'      => 'https://ecf.dgii.gov.do/certecf/consultaresultado',
            'consulta_trackids' => 'https://ecf.dgii.gov.do/certecf/consultatrackids',
            'aprobacion_base'   => 'https://ecf.dgii.gov.do/certecf/aprobacioncomercial',
            'anulacion_base'    => 'https://ecf.dgii.gov.do/certecf/anulacionrangos',
            'directorio_base'   => 'https://ecf.dgii.gov.do/certecf/consultadirectorio',
            'timbre_ecf'        => 'https://ecf.dgii.gov.do/certecf/consultatimbre',
            'timbre_fc'         => 'https://fc.dgii.gov.do/certecf/consultatimbrefc',
        ],
        'ecf' => [
            'label'             => 'Producción (e-CF)',
            'auth_base'         => 'https://ecf.dgii.gov.do/ecf/autenticacion',
            'recepcion_base'    => 'https://ecf.dgii.gov.do/ecf/recepcion',
            'rfce_base'         => 'https://fc.dgii.gov.do/ecf/recepcionfc',
            'consulta_rfce'     => 'https://fc.dgii.gov.do/ecf/consultarfce',
            'consulta_estado'   => 'https://ecf.dgii.gov.do/ecf/consultaestado',
            'consulta_res'      => 'https://ecf.dgii.gov.do/ecf/consultaresultado',
            'consulta_trackids' => 'https://ecf.dgii.gov.do/ecf/consultatrackids',
            'aprobacion_base'   => 'https://ecf.dgii.gov.do/ecf/aprobacioncomercial',
            'anulacion_base'    => 'https://ecf.dgii.gov.do/ecf/anulacionrangos',
            'directorio_base'   => 'https://ecf.dgii.gov.do/ecf/consultadirectorio',
            'timbre_ecf'        => 'https://ecf.dgii.gov.do/ecf/consultatimbre',
            'timbre_fc'         => 'https://fc.dgii.gov.do/ecf/consultatimbrefc',
        ],
    ],

    'timeout' => (int) env('DGII_HTTP_TIMEOUT', 25),
];

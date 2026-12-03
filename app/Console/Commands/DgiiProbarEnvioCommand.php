<?php

namespace App\Console\Commands;

use App\Services\DGII\DgiiEcfClientService;
use App\Services\DGII\DgiiXmlBuilderService;
use Illuminate\Console\Command;

class DgiiProbarEnvioCommand extends Command
{
    protected $signature = 'dgii:probar-flujo
        {--tipo=32 : Tipo e-CF de muestra (31, 32, 34)}
        {--encf= : e-NCF de prueba (ej. E320000000001)}
        {--env= : Ambiente DGII (testecf, certecf, ecf)}
        {--directorio : Consultar Directorio de Servicios en el ambiente DGII}
        {--enviar : Enviar el XML firmado de muestra al ambiente DGII indicado (¡consumirá secuencia en testecf!)}';

    protected $description = 'Valida localmente XML e-CF + firma + XSD y opcionalmente consulta directorio o envía prueba a DGII TestECF';

    public function handle(
        DgiiXmlBuilderService $builder,
        DgiiEcfClientService $client,
    ): int {
        $env = $this->option('env') ?: config('dgii.env', 'testecf');
        $tipo = strtoupper(trim((string) $this->option('tipo')));
        $tipoNum = str_starts_with($tipo, 'E') ? substr($tipo, 1) : $tipo;

        if (!in_array($tipoNum, ['31', '32', '34'], true)) {
            $this->error("Tipo no soportado para muestra rápida: {$tipo}. Usa 31, 32 o 34.");
            return self::FAILURE;
        }

        $encf = strtoupper(trim((string) ($this->option('encf') ?: "E{$tipoNum}0000000001")));
        $this->info("=== Prueba de flujo DGII e-CF (tipo E{$tipoNum}, env={$env}) ===");

        $muestra = [
            'ambiente'                    => $env,
            'tipo_ecf'                    => $tipoNum,
            'encf'                        => $encf,
            'fecha_emision'               => now(),
            'fecha_vencimiento_secuencia' => '31-12-2028',
            'comprador' => $tipoNum === '31' ? [
                'rnc'          => config('dgii.rnc_emisor', '132968808'),
                'razon_social' => 'CONTRIBUYENTE DE PRUEBA SRL',
            ] : [
                'razon_social' => 'Consumidor Final',
            ],
            'items' => [
                [
                    'nombre'                  => 'Publicación de Talento-Servicio Cámbialo RD',
                    'indicador_facturacion'   => 1,
                    'indicador_bien_servicio' => 2,
                    'cantidad'                => 1,
                    'unidad_medida'           => 43,
                    'precio_unitario'         => 500.00,
                ],
            ],
        ];

        if ($tipoNum === '34') {
            $muestra['indicador_nota_credito'] = 0;
            $muestra['referencia'] = [
                'ncf_modificado'       => 'E310000000001',
                'fecha_ncf_modificado' => now(),
                'codigo_modificacion'  => 1,
                'razon_modificacion'   => 'Prueba de Nota de Crédito Electrónica',
            ];
        }

        try {
            $paquete = $builder->generarPaqueteFirmado($muestra);
        } catch (\Throwable $e) {
            $this->error('Error generando/validando paquete e-CF: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('XML e-CF firmado + XSD : OK (' . strlen($paquete['xml_ecf']) . ' bytes)');
        $this->line('Archivo estándar DGII  : ' . $paquete['file_name']);
        $this->line('Código Seguridad       : ' . $paquete['codigo_seguridad']);
        $this->line('Monto Total / ITBIS    : RD$ ' . number_format($paquete['monto_total'], 2) . ' / RD$ ' . number_format($paquete['total_itbis'], 2));
        $this->line('Requiere RFCE (<250k)  : ' . ($paquete['es_rfce'] ? 'SI (XML RFCE firmado + XSD OK)' : 'NO'));
        $this->line('URL QR DGII            : ' . $paquete['url_qr']);

        if ($this->option('directorio')) {
            $this->newLine();
            $this->info("Consultando Directorio DGII ({$env}) para RNC " . $paquete['rnc_emisor'] . '...');
            try {
                $dir = $client->consultarDirectorio($paquete['rnc_emisor'], $env);
                $this->line('HTTP Status : ' . $dir['http_status']);
                $this->line('Respuesta   : ' . json_encode($dir['body'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            } catch (\Throwable $e) {
                $this->warn('Error consultando Directorio: ' . $e->getMessage());
            }
        }

        if ($this->option('enviar')) {
            $this->newLine();
            $destino = $paquete['es_rfce'] ? 'RFCE (recepcionfc)' : 'Recepción e-CF';
            $this->info("Enviando {$paquete['file_name']} a {$destino} ({$env})...");

            try {
                $res = $paquete['es_rfce']
                    ? $client->enviarRfce((string) $paquete['xml_rfce'], $paquete['file_name'], $env)
                    : $client->enviarEcf($paquete['xml_ecf'], $paquete['file_name'], $env);

                $this->line('HTTP Status : ' . $res['http_status']);
                $this->line('Respuesta   : ' . json_encode($res['body'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            } catch (\Throwable $e) {
                $this->error('Error en envío a DGII: ' . $e->getMessage());
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}

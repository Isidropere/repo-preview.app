<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dgii_secuencias_encf')) {
            Schema::create('dgii_secuencias_encf', function (Blueprint $table) {
                $table->id();
                $table->string('ambiente', 20)->default('testecf')->comment('testecf, certecf o ecf');
                $table->string('tipo_ecf', 2)->comment('31=Crédito Fiscal, 32=Consumo, 33=Nota Débito, 34=Nota Crédito, etc.');
                $table->string('prefijo', 1)->default('E')->comment('Serie oficial DGII (E para e-CF)');
                $table->unsignedBigInteger('desde')->comment('Secuencia inicial autorizada por DGII');
                $table->unsignedBigInteger('hasta')->comment('Secuencia final autorizada por DGII');
                $table->unsignedBigInteger('secuencia_actual')->default(0)->comment('Último número secuencial reservado/emitido (0 si aún no inicia)');
                $table->date('fecha_autorizacion')->nullable();
                $table->date('fecha_vencimiento')->nullable()->comment('Fecha límite de vigencia para tipos sujetos a vencimiento (ej. E31)');
                $table->boolean('activo')->default(true);
                $table->string('notas', 255)->nullable();
                $table->timestamps();

                $table->unique(['ambiente', 'tipo_ecf', 'prefijo', 'desde'], 'dgii_secuencias_amb_tipo_pref_desde_uq');
                $table->index(['ambiente', 'tipo_ecf', 'activo'], 'dgii_secuencias_amb_tipo_act_idx');
            });
        }

        if (!Schema::hasTable('dgii_comprobantes_ecf')) {
            Schema::create('dgii_comprobantes_ecf', function (Blueprint $table) {
                $table->id();
                $table->string('ambiente', 20)->default('testecf');
                $table->string('referencia_tipo', 40)->comment('pago_compra, pago_registro_talento, pago_envio_intercambio, solicitud_transporte, nota_credito, manual');
                $table->string('referencia_id', 64)->comment('ID o UUID de la entidad origen');
                $table->string('encf', 13)->comment('Número de Comprobante Fiscal Electrónico (E + tipo 2 dígitos + secuencia 10 dígitos)');
                $table->string('tipo_ecf', 2)->comment('31, 32, 33, 34, etc.');
                $table->string('ncf_modificado', 19)->nullable()->comment('e-NCF o NCF referenciado en Notas de Crédito/Débito (E33/E34)');
                $table->string('rnc_emisor', 11);
                $table->string('rnc_receptor', 11)->nullable();
                $table->string('razon_social_receptor', 150)->nullable();
                $table->decimal('monto_total', 18, 2);
                $table->decimal('total_itbis', 18, 2)->default(0.00);
                $table->string('codigo_seguridad', 10)->nullable()->comment('Primeros 6 caracteres de SignatureValue');
                $table->date('fecha_emision');
                $table->dateTime('fecha_firma')->nullable();
                $table->date('fecha_vencimiento_secuencia')->nullable();
                $table->string('track_id', 120)->nullable();
                $table->string('estado_dgii', 32)->default('pendiente_envio')->comment('pendiente_envio, en_proceso, aceptado, aceptado_condicional, rechazado, contingencia, anulado, error_tecnico');
                $table->boolean('secuencia_utilizada')->nullable()->comment('true=secuencia consumida, false=reutilizable tras rechazo DGII');
                $table->boolean('es_rfce')->default(false)->comment('true si es Factura de Consumo < RD$250,000 enviada por Resumen RFCE');
                $table->boolean('contingencia')->default(false);
                $table->string('motivo_contingencia', 255)->nullable();
                $table->text('url_qr')->nullable();
                $table->string('xml_path', 255)->nullable()->comment('Ruta del XML e-CF completo firmado en storage privado');
                $table->string('xml_rfce_path', 255)->nullable()->comment('Ruta del XML RFCE firmado cuando es_rfce=true');
                $table->json('dgii_response_json')->nullable();
                $table->unsignedSmallInteger('intentos')->default(0);
                $table->text('ultimo_error')->nullable();
                $table->timestamps();

                $table->unique(['ambiente', 'encf'], 'dgii_comprobantes_amb_encf_uq');
                $table->index(['referencia_tipo', 'referencia_id'], 'dgii_comprobantes_ref_idx');
                $table->index('track_id', 'dgii_comprobantes_track_idx');
                $table->index('estado_dgii', 'dgii_comprobantes_estado_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dgii_comprobantes_ecf');
        Schema::dropIfExists('dgii_secuencias_encf');
    }
};

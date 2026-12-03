<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('dgii_recepciones_ecf')) {
            Schema::create('dgii_recepciones_ecf', function (Blueprint $table) {
                $table->id();
                $table->string('tipo_mensaje', 16)->default('ecf'); // ecf | acecf
                $table->string('rnc_emisor', 15)->nullable()->index();
                $table->string('rnc_comprador', 15)->nullable()->index();
                $table->string('encf', 15)->nullable()->index();
                $table->string('tipo_ecf', 4)->nullable();
                $table->decimal('monto_total', 14, 2)->nullable();
                $table->string('fecha_emision', 20)->nullable();
                $table->unsignedTinyInteger('estado_acuse')->default(0); // ARECF: 0=Recibido, 1=No recibido
                $table->unsignedTinyInteger('codigo_motivo_no_recibido')->nullable(); // 1..4
                $table->unsignedTinyInteger('estado_aprobacion')->nullable(); // ACECF: 1=Aprobado, 2=Rechazado
                $table->string('detalle_motivo_rechazo', 250)->nullable();
                $table->string('xml_recibido_path', 255)->nullable();
                $table->string('xml_arecf_path', 255)->nullable();
                $table->string('xml_acecf_path', 255)->nullable();
                $table->string('ip_origen', 64)->nullable();
                $table->timestamps();

                $table->index(['tipo_mensaje', 'rnc_emisor', 'encf'], 'idx_dgii_rec_emisor_encf');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dgii_recepciones_ecf');
    }
};

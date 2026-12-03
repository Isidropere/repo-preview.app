<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'pago_envio_intercambio',
        'solicitudes_transporte',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'tipo_comprobante')) {
                    $table->string('tipo_comprobante', 3)->default('E32')
                        ->comment('E32 = Consumidor Final, E31 = Crédito Fiscal');
                }
                if (!Schema::hasColumn($tableName, 'rnc_cliente')) {
                    $table->string('rnc_cliente', 11)->nullable()
                        ->comment('RNC (9 dígitos) o Cédula (11 dígitos) del receptor');
                }
                if (!Schema::hasColumn($tableName, 'razon_social')) {
                    $table->string('razon_social', 150)->nullable()
                        ->comment('Razón social o nombre registrado para E31');
                }
                if (!Schema::hasColumn($tableName, 'ncf')) {
                    $table->string('ncf', 20)->nullable()
                        ->comment('e-NCF emitido en DGII (ej: E310000000001)');
                }
                if (!Schema::hasColumn($tableName, 'ncf_emitido_at')) {
                    $table->timestamp('ncf_emitido_at')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            $cols = array_values(array_filter(
                ['tipo_comprobante', 'rnc_cliente', 'razon_social', 'ncf', 'ncf_emitido_at'],
                fn (string $col) => Schema::hasColumn($tableName, $col)
            ));

            if (!empty($cols)) {
                Schema::table($tableName, function (Blueprint $table) use ($cols) {
                    $table->dropColumn($cols);
                });
            }
        }
    }
};

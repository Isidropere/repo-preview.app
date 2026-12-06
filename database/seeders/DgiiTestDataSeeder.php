<?php

namespace Database\Seeders;

use App\Models\Carrito;
use App\Models\CategoriaItem;
use App\Models\DgiiSecuenciaEncf;
use App\Models\Item;
use App\Models\PagoCompra;
use App\Models\PagoItem;
use App\Models\PagoRegistroTalento;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Genera un set completo de pagos aprobados de prueba (sin e-NCF) para probar
 * desde /admin/dgii todos los tipos de comprobantes ante DGII (testecf / certecf):
 *   1. Compra E31 (Crédito Fiscal con RNC DGII 131880681 + envío + 18% ITBIS)
 *   2. Compra E32 RFCE (< RD$250k, con descuento + 18% ITBIS)
 *   3. Compra E32 Completo (>= RD$250k, sin RFCE, envía e-CF completo)
 *   4. Publicación de Talento E32 (subtotal + 18% ITBIS = RD$590.00)
 *   5. Publicación de Talento E31 (RNC 131880681 + 18% ITBIS = RD$2,360.00)
 *
 * Uso:
 *   php artisan db:seed --class=DgiiTestDataSeeder
 */
class DgiiTestDataSeeder extends Seeder
{
    public function run(): void
    {
        $env = (string) config('dgii.env', 'testecf');

        // 1. Asegurar fechas de vencimiento válidas DGII (31/12/2028 en testecf) para E31 y E33
        DgiiSecuenciaEncf::where('ambiente', $env)
            ->whereIn('tipo_ecf', ['31', '33'])
            ->update(['fecha_vencimiento' => '2028-12-31']);

        // 2. Usuario de prueba
        $user = User::where('email', 'isidro17pereza@gmail.com')->first()
            ?? User::where('email', 'pruebas.dgii@cambialord.com')->first();

        if (!$user) {
            $user = new User();
            $user->nombres = 'Cliente';
            $user->apellidos = 'Prueba DGII';
            $user->nombre_usuario = 'prueba_dgii_' . Str::lower(Str::random(4));
            $user->email = 'pruebas.dgii@cambialord.com';
            $user->email_verified_at = now();
            $user->password = Hash::make('PruebaDgii2026!');
            $user->id_tipo_usuario = 1;
            $user->active = 1;
            $user->password_defined = 1;
            $user->save();
        }

        // 3. Ítem de producto gravado y ítem de servicio/talento (categoría 29)
        $catProducto = CategoriaItem::where('id_categoria_item', '!=', 29)->first() ?? CategoriaItem::first();
        $itemProducto = Item::where('id_categoria_item', '!=', 29)->first() ?? Item::create([
            'id_user'           => $user->id,
            'id_categoria_item' => $catProducto?->id_categoria_item ?? 1,
            'id_tipo_item'      => 1,
            'item'              => 'Laptop Profesional Prueba DGII',
            'valor'             => 1000.00,
            'descuento'         => 0,
            'presentacion'      => 'Artículo de prueba para facturación electrónica DGII',
            'condicion'         => 1,
            'tipo_trans'        => 1,
            'estatus'           => 1,
            'estado_aprobacion' => 'aprobado',
        ]);

        $itemTalento = Item::where('id_categoria_item', 29)->first() ?? Item::create([
            'id_user'           => $user->id,
            'id_categoria_item' => 29,
            'id_tipo_item'      => 2,
            'item'              => 'Consultoría Técnica Prueba DGII',
            'valor'             => 500.00,
            'descuento'         => 0,
            'presentacion'      => 'Servicio de prueba para facturación electrónica DGII',
            'condicion'         => 1,
            'tipo_trans'        => 1,
            'estatus'           => 1,
            'estado_aprobacion' => 'aprobado',
        ]);

        // 4. Caso 1 — Compra E31 Crédito Fiscal (RNC 131880681 + envío + 18% ITBIS = RD$ 1,416.00)
        $this->crearCompraPrueba(
            $user,
            $itemProducto,
            'E31',
            '131880681',
            'DIRECCION GENERAL DE IMPUESTOS INTERNOS',
            'Producto Gravado E31 (Prueba DGII)',
            1000.00,
            0.00,
            200.00,
            216.00,
            1416.00
        );

        // 5. Caso 2 — Compra E32 RFCE (< RD$250,000) con descuento + 18% ITBIS = RD$ 2,124.00
        $this->crearCompraPrueba(
            $user,
            $itemProducto,
            'E32',
            null,
            'Consumidor Final',
            'Artículo Consumo RFCE con Descuento',
            2000.00,
            200.00,
            0.00,
            324.00,
            2124.00
        );

        // 6. Caso 3 — Compra E32 Completo (>= RD$250,000, sin RFCE) + 18% ITBIS = RD$ 295,000.00
        $this->crearCompraPrueba(
            $user,
            $itemProducto,
            'E32',
            null,
            'Consumidor Final',
            'Equipo Industrial >= 250k (E32 Completo)',
            250000.00,
            0.00,
            0.00,
            45000.00,
            295000.00
        );

        // 7. Caso 4 — Publicación de Talento E32 (500 + 90 ITBIS = RD$ 590.00)
        PagoRegistroTalento::create([
            'id_user'          => $user->id,
            'id_item'          => $itemTalento->id_item,
            'subtotal'         => 500.00,
            'itbis_pct'        => 18.00,
            'impuestos'        => 90.00,
            'monto_pagado'     => 590.00,
            'tipo_comprobante' => 'E32',
            'estatus'          => 'aprobado',
            'transaction_id'   => 'TEST_DGII_TAL_E32_' . Str::upper(Str::random(6)),
        ]);

        // 8. Caso 5 — Publicación de Talento E31 con RNC (2000 + 360 ITBIS = RD$ 2,360.00)
        PagoRegistroTalento::create([
            'id_user'          => $user->id,
            'id_item'          => $itemTalento->id_item,
            'subtotal'         => 2000.00,
            'itbis_pct'        => 18.00,
            'impuestos'        => 360.00,
            'monto_pagado'     => 2360.00,
            'tipo_comprobante' => 'E31',
            'rnc_cliente'      => '131880681',
            'razon_social'     => 'DIRECCION GENERAL DE IMPUESTOS INTERNOS',
            'estatus'          => 'aprobado',
            'transaction_id'   => 'TEST_DGII_TAL_E31_' . Str::upper(Str::random(6)),
        ]);

        $this->command?->info('Set de 5 registros de prueba DGII creado correctamente (E31, E32 RFCE, E32 >= 250k, Talento E32 y Talento E31).');
        $this->command?->info('Recarga /admin/dgii y verás los 5 casos en "Pendientes por Emitir".');
    }

    private function crearCompraPrueba(
        User $user,
        Item $item,
        string $tipoComp,
        ?string $rnc,
        string $razonSocial,
        string $nombreItem,
        float $precioUnitario,
        float $descuento,
        float $costoEnvio,
        float $impuestos,
        float $total,
    ): PagoCompra {
        $carrito = Carrito::create([
            'id_user' => $user->id,
            'tipo'    => 'producto',
        ]);

        $pago = PagoCompra::create([
            'id_carrito'        => $carrito->id_carrito,
            'id_tarjeta'        => 'TEST_DGII',
            'id_proveedor_pago' => 1,
            'estatus'           => 'aprobado',
            'tipo_comprobante'  => $tipoComp,
            'rnc_cliente'       => $rnc,
            'razon_social'      => $razonSocial,
            'total'             => $total,
            'impuestos'         => $impuestos,
            'costo_envio'       => $costoEnvio,
            'cantidad_items'    => 1,
            'transaction_id'    => 'TEST_DGII_ORD_' . Str::upper(Str::random(6)),
        ]);

        PagoItem::create([
            'id_pago_compra'  => $pago->id_pago_compra,
            'id_item'         => $item->id_item,
            'nombre_item'     => $nombreItem,
            'precio_unitario' => $precioUnitario,
            'cantidad'        => 1,
            'descuento'       => $descuento,
            'subtotal'        => round($precioUnitario - $descuento, 2),
        ]);

        return $pago;
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\TransporteArticulo;
use App\Models\TransporteCamion;
use App\Services\TransporteService;
use Illuminate\Http\Request;

class TransporteApiController extends Controller
{
    public function __construct(
        private TransporteService $transporteService,
    ) {}

    /**
     * Devuelve el catálogo de artículos activos y la configuración de tarifas (incluido itbis_pct).
     */
    public function articulos()
    {
        $articulos = TransporteArticulo::where('estatus', true)->orderBy('nombre')->get();
        $configuracion = $this->transporteService->obtenerConfiguracion();
        $camiones = TransporteCamion::where('activo', true)->orderBy('medida_pies', 'asc')->get();

        return response()->json([
            'articulos'     => $articulos,
            'camiones'      => $camiones,
            'configuracion' => $configuracion,
        ]);
    }

    /**
     * Procesa y guarda una nueva solicitud de transporte y mudanza aplicando el ITBIS configurado.
     */
    public function solicitar(Request $request)
    {
        $validated = $request->validate($this->transporteService->validationRules());

        $solicitud = $this->transporteService->crearSolicitud($validated, $request->user()?->id);

        return response()->json([
            'success'   => true,
            'message'   => '¡Tu solicitud de transporte y mudanza ha sido enviada con éxito! Nos pondremos en contacto contigo pronto.',
            'solicitud' => $solicitud,
        ]);
    }
}

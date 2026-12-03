<?php

namespace App\Http\Controllers;

use App\Models\TransporteArticulo;
use App\Models\TransporteCamion;
use App\Services\TransporteService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TransporteController extends Controller
{
    public function __construct(
        private TransporteService $transporteService,
    ) {}

    /**
     * Muestra el formulario para crear una solicitud de transporte/mudanza.
     */
    public function create()
    {
        $articulos = TransporteArticulo::where('estatus', true)->orderBy('nombre', 'asc')->get();
        $config = $this->transporteService->obtenerConfiguracion();
        $camiones = TransporteCamion::where('activo', true)->orderBy('medida_pies', 'asc')->get();

        return view('transporte.create', compact('articulos', 'config', 'camiones'));
    }

    /**
     * Guarda la solicitud de transporte/mudanza aplicando el ITBIS configurado.
     */
    public function store(Request $request)
    {
        $validated = $request->validate($this->transporteService->validationRules());

        $this->transporteService->crearSolicitud($validated, Auth::check() ? Auth::id() : null);

        return redirect()->route('home')->with('success', '¡Tu solicitud de transporte y mudanza ha sido enviada con éxito! Nos pondremos en contacto contigo pronto.');
    }
}


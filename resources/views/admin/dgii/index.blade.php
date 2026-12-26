@extends('layouts.admin')

@section('title', 'Facturación Electrónica e-CF (DGII)')

@push('head_styles')
<style>
    /* Estilos garantizados para el panel DGII (independientes del bundle _astro) */
    .dgii-kpi-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.75rem; }
    @media (min-width: 768px) { .dgii-kpi-grid { grid-template-columns: repeat(5, minmax(0, 1fr)); } }

    .dgii-seq-form { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.625rem; align-items: end; }
    @media (min-width: 768px) { .dgii-seq-form { grid-template-columns: repeat(6, minmax(0, 1fr)); } }

    .dgii-btn {
        display: inline-flex; align-items: center; justify-content: center; gap: 0.375rem;
        padding: 0.45rem 0.85rem; border-radius: 0.5rem; font-size: 0.75rem; font-weight: 600;
        cursor: pointer; border: 1px solid transparent; transition: background-color 0.15s ease, opacity 0.15s ease;
        text-decoration: none; white-space: nowrap;
    }
    .dgii-btn-sm { padding: 0.3rem 0.65rem; font-size: 0.7rem; border-radius: 0.375rem; }
    .dgii-btn-dark { background-color: #0f172a; color: #ffffff; }
    .dgii-btn-dark:hover { background-color: #1e293b; }
    .dgii-btn-emerald { background-color: #059669; color: #ffffff; width: 100%; }
    .dgii-btn-emerald:hover { background-color: #047857; }
    .dgii-btn-purple { background-color: #7e22ce; color: #ffffff; }
    .dgii-btn-purple:hover { background-color: #6b21a8; }
    .dgii-btn-red { background-color: #dc2626; color: #ffffff; width: 100%; }
    .dgii-btn-red:hover { background-color: #b91c1c; }
    .dgii-btn-orange { background-color: #ea580c; color: #ffffff; width: 100%; }
    .dgii-btn-orange:hover { background-color: #c2410c; }
    .dgii-btn-outline { background-color: #ffffff; color: #374151; border-color: #d1d5db; }
    .dgii-btn-outline:hover { background-color: #f9fafb; }

    .dgii-badge { display: inline-flex; align-items: center; padding: 0.15rem 0.5rem; border-radius: 9999px; font-size: 0.65rem; font-weight: 700; text-transform: uppercase; }
    .dgii-badge-indigo { background-color: #e0e7ff; color: #4338ca; }
    .dgii-badge-red { background-color: #fee2e2; color: #b91c1c; }
    .dgii-badge-emerald { background-color: #d1fae5; color: #065f46; }
    .dgii-badge-amber { background-color: #fef3c7; color: #92400e; }
    .dgii-badge-blue { background-color: #dbeafe; color: #1e40af; }

    .dgii-pend-card-compra { background-color: #f9fafb; border: 1px solid #e5e7eb; }
    .dgii-pend-card-talento { background-color: #faf5ff; border: 1px solid #e9d5ff; }
    .dgii-alert-success { background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; overflow-wrap: anywhere; word-break: break-word; }
    .dgii-alert-error { background-color: #fef2f2; border: 1px solid #fecaca; color: #991b1b; overflow-wrap: anywhere; word-break: break-word; }
</style>
@endpush

@section('content')
<div class="max-w-7xl mx-auto space-y-6">
    {{-- Encabezado + Acciones Globales --}}
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 bg-white p-5 rounded-xl border border-gray-200 shadow-sm">
        <div>
            <div class="flex items-center gap-2.5 flex-wrap">
                <h1 class="text-xl sm:text-2xl font-bold text-gray-900">Facturación Electrónica DGII (e-CF)</h1>
                <span class="dgii-badge {{ $ambienteActual === 'ecf' ? 'dgii-badge-red' : 'dgii-badge-indigo' }}">
                    Ambiente activo: {{ $ambienteActual }}
                </span>
            </div>
            <p class="text-sm text-gray-500 mt-1">
                Gestión de secuencias autorizadas e-NCF, monitoreo de transmisiones DGII, contingencia (Decreto 587-24) y Notas de Crédito (E34).
            </p>
            <div class="mt-2 text-xs text-gray-600 flex flex-wrap items-center gap-3">
                <span><strong>RNC Emisor:</strong> {{ config('dgii.rnc_emisor') }}</span>
                <span>&bull;</span>
                @if($certMeta)
                    <span class="text-emerald-700 font-medium">
                        Certificado OK: {{ $certMeta['cn'] ?? 'Válido' }} (vence {{ \Carbon\Carbon::parse($certMeta['valido_hasta_utc'])->format('d/m/Y') }})
                    </span>
                @else
                    <span class="text-red-600 font-medium">Certificado .p12: {{ $certError ?? 'No disponible' }}</span>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" action="{{ route('admin.dgii.diagnostico') }}">
                @csrf
                <input type="hidden" name="ambiente" value="{{ $envFiltro !== 'todos' ? $envFiltro : $ambienteActual }}">
                <button type="submit" class="dgii-btn dgii-btn-dark">
                    <i class="fas fa-plug" style="color:#34d399;"></i>
                    Probar Auth & Directorio DGII
                </button>
            </form>
            <a href="{{ route('admin.reporte_dgii.csv') }}" class="dgii-btn dgii-btn-outline">
                <i class="fas fa-file-csv" style="color:#059669;"></i>
                Exportar CSV 607/DGII
            </a>
        </div>
    </div>

    {{-- Alertas Flash --}}
    @if(session('success'))
        <div class="p-4 rounded-xl dgii-alert-success text-sm font-medium">
            {{ session('success') }}
        </div>
    @endif
    @if(session('error'))
        <div class="p-4 rounded-xl dgii-alert-error text-sm font-medium">
            {{ session('error') }}
        </div>
    @endif
    @if($errors->any())
        <div class="p-4 rounded-xl dgii-alert-error text-sm">
            <ul class="list-disc pl-5 space-y-1">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Tarjetas KPI --}}
    <div class="dgii-kpi-grid">
        <div class="bg-white p-4 rounded-xl border border-gray-200 shadow-sm">
            <div class="text-xs font-semibold text-gray-500 uppercase">Total e-CF</div>
            <div class="text-2xl font-bold text-gray-900 mt-1">{{ $stats['total'] }}</div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-emerald-200 shadow-sm">
            <div class="text-xs font-semibold text-emerald-700 uppercase">Aceptados</div>
            <div class="text-2xl font-bold text-emerald-700 mt-1">{{ $stats['aceptados'] }}</div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-blue-200 shadow-sm">
            <div class="text-xs font-semibold text-blue-700 uppercase">En Proceso</div>
            <div class="text-2xl font-bold text-blue-700 mt-1">{{ $stats['en_proceso'] }}</div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-amber-200 shadow-sm">
            <div class="text-xs font-semibold text-amber-700 uppercase">Contingencia</div>
            <div class="text-2xl font-bold text-amber-700 mt-1">{{ $stats['contingencia'] }}</div>
        </div>
        <div class="bg-white p-4 rounded-xl border border-red-200 shadow-sm">
            <div class="text-xs font-semibold text-red-700 uppercase">Rechazados</div>
            <div class="text-2xl font-bold text-red-700 mt-1">{{ $stats['rechazados'] }}</div>
        </div>
    </div>

    {{-- Grid superior: Secuencias e-NCF + Pendientes de Emisión --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Secuencias Autorizadas e-NCF --}}
        <div class="lg:col-span-2 bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-bold text-gray-900">Secuencias Autorizadas e-NCF</h2>
                <span class="text-xs text-gray-500">Prefijo oficial Serie E</span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left border-collapse">
                    <thead>
                        <tr class="border-b border-gray-200 text-gray-500 uppercase">
                            <th class="py-2 pr-3">Amb. / Tipo</th>
                            <th class="py-2 pr-3">Rango</th>
                            <th class="py-2 pr-3">Uso / Disponibles</th>
                            <th class="py-2 pr-3">Vence</th>
                            <th class="py-2 text-right">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($secuencias as $sec)
                            @php
                                $disp = $sec->cantidadDisponible();
                                $tot = max(1, ($sec->hasta - $sec->desde) + 1);
                                $usados = max(0, $tot - $disp);
                            @endphp
                            <tr>
                                <td class="py-2.5 pr-3">
                                    <span class="font-bold text-gray-900">E{{ $sec->tipo_ecf }}</span>
                                    <span class="ml-1 px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 text-[10px] uppercase">{{ $sec->ambiente }}</span>
                                    @if(!$sec->activo)
                                        <span class="ml-1 px-1.5 py-0.5 rounded bg-red-100 text-red-700 text-[10px] font-semibold">Inactiva</span>
                                    @endif
                                </td>
                                <td class="py-2.5 pr-3 font-mono text-gray-700">
                                    {{ $sec->desde }} - {{ $sec->hasta }}
                                    <div class="text-[10px] text-gray-400">Actual: {{ $sec->secuencia_actual ?: 'sin uso' }}</div>
                                </td>
                                <td class="py-2.5 pr-3">
                                    <span class="font-semibold text-gray-800">{{ number_format($disp) }} disp.</span>
                                    <span class="text-gray-400">/ {{ number_format($tot) }} ({{ number_format($usados) }} emitidos)</span>
                                </td>
                                <td class="py-2.5 pr-3 text-gray-600">
                                    {{ $sec->fecha_vencimiento ? $sec->fecha_vencimiento->format('d/m/Y') : 'No vence' }}
                                </td>
                                <td class="py-2.5 text-right space-y-1">
                                    <form method="POST" action="{{ route('admin.dgii.secuencias.toggle', $sec->id) }}" class="inline">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="px-2 py-1 rounded border text-[11px] font-medium {{ $sec->activo ? 'border-amber-300 text-amber-700 hover:bg-amber-50' : 'border-emerald-300 text-emerald-700 hover:bg-emerald-50' }}">
                                            {{ $sec->activo ? 'Pausar' : 'Activar' }}
                                        </button>
                                    </form>
                                    <details class="inline-block text-left">
                                        <summary class="cursor-pointer px-2 py-1 rounded border border-red-200 text-red-600 text-[11px] font-medium hover:bg-red-50">
                                            Anular ANECF
                                        </summary>
                                        <form method="POST" action="{{ route('admin.dgii.secuencias.anular', $sec->id) }}" class="mt-2 p-2.5 bg-red-50 border border-red-200 rounded-lg space-y-1.5 w-52">
                                            @csrf
                                            <div class="text-[10px] font-semibold text-red-800">Rango numérico no usado (E{{ $sec->tipo_ecf }})</div>
                                            <input type="number" name="desde_num" min="{{ $sec->desde }}" max="{{ $sec->hasta }}" placeholder="Desde #" required class="w-full border border-red-200 rounded px-2 py-1 text-xs">
                                            <input type="number" name="hasta_num" min="{{ $sec->desde }}" max="{{ $sec->hasta }}" placeholder="Hasta #" required class="w-full border border-red-200 rounded px-2 py-1 text-xs">
                                            <button type="submit" class="dgii-btn dgii-btn-sm dgii-btn-red">
                                                Enviar ANECF a DGII
                                            </button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="py-4 text-center text-gray-400">No hay secuencias cargadas para este filtro.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Formulario para agregar nueva secuencia autorizada --}}
            <form method="POST" action="{{ route('admin.dgii.secuencias.store') }}" class="pt-4 border-t border-gray-100 dgii-seq-form">
                @csrf
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 mb-1">Ambiente</label>
                    <select name="ambiente" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                        <option value="testecf" {{ $ambienteActual === 'testecf' ? 'selected' : '' }}>testecf</option>
                        <option value="certecf" {{ $ambienteActual === 'certecf' ? 'selected' : '' }}>certecf</option>
                        <option value="ecf" {{ $ambienteActual === 'ecf' ? 'selected' : '' }}>ecf (Prod)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 mb-1">Tipo e-CF</label>
                    <select name="tipo_ecf" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                        <option value="32">E32 Consumo</option>
                        <option value="31">E31 Crédito Fiscal</option>
                        <option value="34">E34 Nota Crédito</option>
                        <option value="33">E33 Nota Débito</option>
                        <option value="41">E41 Compras</option>
                        <option value="43">E43 Gastos Menores</option>
                        <option value="44">E44 Regímenes Esp.</option>
                        <option value="45">E45 Gubernamental</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 mb-1">Desde #</label>
                    <input type="number" name="desde" value="{{ old('desde', 1) }}" min="1" required class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 mb-1">Hasta #</label>
                    <input type="number" name="hasta" value="{{ old('hasta', 1000) }}" min="1" required class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 mb-1">Vence (E31)</label>
                    <input type="date" name="fecha_vencimiento" value="{{ old('fecha_vencimiento') }}" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                </div>
                <div>
                    <button type="submit" class="dgii-btn dgii-btn-emerald">
                        + Cargar Rango
                    </button>
                </div>
            </form>
        </div>

        {{-- Pagos aprobados pendientes de e-NCF --}}
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-3">
            <h2 class="text-base font-bold text-gray-900">Pendientes por Emitir</h2>
            <p class="text-xs text-gray-500">Órdenes o registros aprobados aún sin e-NCF asignado.</p>

            <div class="space-y-2 max-h-72 overflow-y-auto pr-1">
                @foreach($comprasPendientes as $cp)
                    <div class="p-2.5 rounded-lg dgii-pend-card-compra flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="font-bold text-gray-800 truncate">Compra #{{ Str::limit($cp->id_pago_compra, 8, '') }}</div>
                            <div class="text-[11px] text-gray-500">{{ $cp->tipo_comprobante ?? 'E32' }} &bull; RD$ {{ number_format((float) $cp->total, 2) }}</div>
                        </div>
                        <form method="POST" action="{{ route('admin.dgii.comprobantes.emitir') }}">
                            @csrf
                            <input type="hidden" name="referencia_tipo" value="pago_compra">
                            <input type="hidden" name="referencia_id" value="{{ $cp->id_pago_compra }}">
                            <button type="submit" class="dgii-btn dgii-btn-sm dgii-btn-dark">
                                Emitir
                            </button>
                        </form>
                    </div>
                @endforeach

                @foreach($talentosPendientes as $tp)
                    <div class="p-2.5 rounded-lg dgii-pend-card-talento flex items-center justify-between gap-2 text-xs">
                        <div class="min-w-0">
                            <div class="font-bold text-purple-900 truncate">Talento #{{ $tp->id }} ({{ Str::limit($tp->item?->item ?? 'Servicio', 18) }})</div>
                            <div class="text-[11px] text-purple-700">{{ $tp->tipo_comprobante ?? 'E32' }} &bull; RD$ {{ number_format((float) $tp->monto_pagado, 2) }}</div>
                        </div>
                        <form method="POST" action="{{ route('admin.dgii.comprobantes.emitir') }}">
                            @csrf
                            <input type="hidden" name="referencia_tipo" value="pago_registro_talento">
                            <input type="hidden" name="referencia_id" value="{{ $tp->id }}">
                            <button type="submit" class="dgii-btn dgii-btn-sm dgii-btn-purple">
                                Emitir
                            </button>
                        </form>
                    </div>
                @endforeach

                @if($comprasPendientes->isEmpty() && $talentosPendientes->isEmpty())
                    <div class="py-6 text-center text-xs text-gray-400">Todas las compras y talentos recientes tienen e-NCF emitido.</div>
                @endif
            </div>
        </div>
    </div>

    {{-- Emisión manual de Comprobantes Especiales / Internos (E41, E43, E44, E45) --}}
    <details class="bg-white rounded-xl border border-gray-200 shadow-sm p-4">
        <summary class="cursor-pointer text-sm font-bold text-gray-900 flex items-center justify-between">
            <span>+ Emitir Comprobante Especial / Contable (E41 Compras, E43 Gastos Menores, E44 Regímenes Especiales, E45 Gubernamental)</span>
            <span class="text-xs font-normal text-gray-500">Clic para desplegar</span>
        </summary>
        <form method="POST" action="{{ route('admin.dgii.comprobantes.emitir_especial') }}" class="mt-4 pt-3 border-t border-gray-100 dgii-seq-form">
            @csrf
            <input type="hidden" name="ambiente" value="{{ $ambienteActual }}">
            <div>
                <label class="block text-[11px] font-medium text-gray-600 mb-1">Tipo Especial</label>
                <select name="tipo_ecf" onchange="dgiiToggleEspecialCampos(this)" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                    <option value="41">E41 Compras (Prov. Informal)</option>
                    <option value="43">E43 Gastos Menores</option>
                    <option value="44">E44 Regímenes Especiales</option>
                    <option value="45">E45 Gubernamental</option>
                </select>
            </div>
            <div class="dgii-esp-rnc">
                <label class="block text-[11px] font-medium text-gray-600 mb-1">RNC / Cédula</label>
                <input type="text" name="rnc_receptor" placeholder="9 u 11 dígitos" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
            </div>
            <div class="dgii-esp-razon">
                <label class="block text-[11px] font-medium text-gray-600 mb-1">Nombre / Razón Social</label>
                <input type="text" name="razon_social_receptor" placeholder="Proveedor o Institución" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
            </div>
            <div>
                <label class="block text-[11px] font-medium text-gray-600 mb-1">Concepto</label>
                <input type="text" name="concepto" required maxlength="80" placeholder="Descripción del gasto/servicio" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
            </div>
            <div>
                <label class="block text-[11px] font-medium text-gray-600 mb-1">Monto Neto (RD$)</label>
                <input type="number" name="monto_neto" step="0.01" min="0.01" required placeholder="0.00" class="w-full border border-gray-300 rounded-lg px-2 py-1.5 text-xs">
                <label class="dgii-esp-itbis inline-flex items-center gap-1 text-[10px] text-gray-600 mt-1">
                    <input type="checkbox" name="aplica_itbis" value="1" checked> + 18% ITBIS
                </label>
            </div>
            <div>
                <button type="submit" class="dgii-btn dgii-btn-dark" style="width:100%;">
                    Emitir ante DGII
                </button>
            </div>
        </form>
    </details>

    {{-- Monitor de Comprobantes Electrónicos --}}
    <div id="monitor-comprobantes" class="bg-white rounded-xl border border-gray-200 shadow-sm p-5 space-y-4">
        @if(session('success'))
            <div class="p-3 rounded-lg dgii-alert-success text-xs font-semibold">
                {{ session('success') }}
            </div>
        @endif
        @if(session('error'))
            <div class="p-3 rounded-lg dgii-alert-error text-xs font-semibold">
                {{ session('error') }}
            </div>
        @endif
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <h2 class="text-base font-bold text-gray-900">Monitor de Comprobantes Electrónicos (e-CF)</h2>
            <form method="GET" action="{{ route('admin.dgii.index') }}" class="flex flex-wrap items-center gap-2 text-xs">
                <input type="text" name="buscar" value="{{ request('buscar') }}" placeholder="Buscar e-NCF, TrackId, RNC..."
                       class="border border-gray-300 rounded-lg px-2.5 py-1.5 w-48">
                <select name="ambiente" class="border border-gray-300 rounded-lg px-2 py-1.5">
                    <option value="todos" {{ $envFiltro === 'todos' ? 'selected' : '' }}>Todos amb.</option>
                    <option value="testecf" {{ $envFiltro === 'testecf' ? 'selected' : '' }}>testecf</option>
                    <option value="certecf" {{ $envFiltro === 'certecf' ? 'selected' : '' }}>certecf</option>
                    <option value="ecf" {{ $envFiltro === 'ecf' ? 'selected' : '' }}>ecf</option>
                </select>
                <select name="tipo_ecf" class="border border-gray-300 rounded-lg px-2 py-1.5">
                    <option value="">Todos tipos</option>
                    <option value="31" {{ request('tipo_ecf') === '31' ? 'selected' : '' }}>E31</option>
                    <option value="32" {{ request('tipo_ecf') === '32' ? 'selected' : '' }}>E32</option>
                    <option value="33" {{ request('tipo_ecf') === '33' ? 'selected' : '' }}>E33</option>
                    <option value="34" {{ request('tipo_ecf') === '34' ? 'selected' : '' }}>E34</option>
                    <option value="41" {{ request('tipo_ecf') === '41' ? 'selected' : '' }}>E41</option>
                    <option value="43" {{ request('tipo_ecf') === '43' ? 'selected' : '' }}>E43</option>
                    <option value="44" {{ request('tipo_ecf') === '44' ? 'selected' : '' }}>E44</option>
                    <option value="45" {{ request('tipo_ecf') === '45' ? 'selected' : '' }}>E45</option>
                </select>
                <select name="estado" class="border border-gray-300 rounded-lg px-2 py-1.5">
                    <option value="">Todos estados</option>
                    <option value="aceptado" {{ request('estado') === 'aceptado' ? 'selected' : '' }}>Aceptado</option>
                    <option value="en_proceso" {{ request('estado') === 'en_proceso' ? 'selected' : '' }}>En Proceso</option>
                    <option value="contingencia" {{ request('estado') === 'contingencia' ? 'selected' : '' }}>Contingencia</option>
                    <option value="rechazado" {{ request('estado') === 'rechazado' ? 'selected' : '' }}>Rechazado</option>
                </select>
                <button type="submit" class="dgii-btn dgii-btn-dark">Filtrar</button>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead>
                    <tr class="border-b border-gray-200 text-gray-500 uppercase">
                        <th class="py-2 pr-3">e-NCF</th>
                        <th class="py-2 pr-3">Origen / Receptor</th>
                        <th class="py-2 pr-3">Montos (DOP)</th>
                        <th class="py-2 pr-3">Estado DGII / TrackId</th>
                        <th class="py-2 text-right">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($comprobantes as $comp)
                        <tr>
                            <td class="py-3 pr-3 align-top">
                                <div class="font-mono font-bold text-gray-900">{{ $comp->encf }}</div>
                                <div class="text-[10px] text-gray-500 mt-0.5">
                                    E{{ $comp->tipo_ecf }}
                                    @if($comp->es_rfce) <span class="px-1 rounded bg-indigo-50 text-indigo-700 font-semibold">RFCE</span> @endif
                                    &bull; {{ $comp->ambiente }}
                                </div>
                                @if($comp->ncf_modificado)
                                    <div class="text-[10px] text-orange-700 font-mono">Modifica: {{ $comp->ncf_modificado }}</div>
                                @endif
                            </td>
                            <td class="py-3 pr-3 align-top">
                                <div class="font-medium text-gray-800">{{ $comp->referencia_tipo }} #{{ Str::limit($comp->referencia_id, 12) }}</div>
                                <div class="text-[11px] text-gray-500">
                                    {{ $comp->razon_social_receptor ?: 'Consumidor Final' }}
                                    @if($comp->rnc_receptor) ({{ $comp->rnc_receptor }}) @endif
                                </div>
                                <div class="text-[10px] text-gray-400">Cód. Seg: <span class="font-mono font-bold">{{ $comp->codigo_seguridad ?: 'N/A' }}</span></div>
                            </td>
                            <td class="py-3 pr-3 align-top font-mono">
                                <div class="font-bold text-gray-900">RD$ {{ number_format((float) $comp->monto_total, 2) }}</div>
                                <div class="text-[10px] text-gray-500">ITBIS: RD$ {{ number_format((float) $comp->total_itbis, 2) }}</div>
                            </td>
                            <td class="py-3 pr-3 align-top">
                                <span class="dgii-badge {{ $comp->esValidoFiscalmente() ? 'dgii-badge-emerald' : ($comp->contingencia ? 'dgii-badge-amber' : ($comp->estado_dgii === 'rechazado' ? 'dgii-badge-red' : 'dgii-badge-blue')) }}">
                                    {{ str_replace('_', ' ', $comp->estado_dgii) }}
                                </span>
                                @if($comp->track_id)
                                    <div class="text-[10px] font-mono text-gray-500 mt-1">Track: {{ Str::limit($comp->track_id, 22) }}</div>
                                @endif
                                @if($comp->ultimo_error)
                                    <div class="text-[10px] text-red-600 mt-1 max-w-xs">{{ Str::limit($comp->ultimo_error, 110) }}</div>
                                @endif
                            </td>
                            <td class="py-3 text-right align-top space-y-1">
                                <div class="inline-flex flex-wrap justify-end gap-1">
                                    <form method="POST" action="{{ route('admin.dgii.comprobantes.sincronizar', $comp->id) }}">
                                        @csrf
                                        <button type="submit" class="px-2 py-1 rounded border border-blue-200 text-blue-700 hover:bg-blue-50 text-[11px] font-medium">
                                            Consultar
                                        </button>
                                    </form>
                                    @if(!$comp->esValidoFiscalmente())
                                        <form method="POST" action="{{ route('admin.dgii.comprobantes.reintentar', $comp->id) }}">
                                            @csrf
                                            <button type="submit" class="px-2 py-1 rounded border border-amber-300 text-amber-800 hover:bg-amber-50 text-[11px] font-medium">
                                                Reintentar
                                            </button>
                                        </form>
                                    @endif
                                    @if($comp->xml_path)
                                        <a href="{{ route('admin.dgii.comprobantes.xml', [$comp->id, 'ecf']) }}" class="px-2 py-1 rounded border border-gray-200 text-gray-700 hover:bg-gray-50 text-[11px]">XML</a>
                                    @endif
                                    @if($comp->es_rfce && $comp->xml_rfce_path)
                                        <a href="{{ route('admin.dgii.comprobantes.xml', [$comp->id, 'rfce']) }}" class="px-2 py-1 rounded border border-indigo-200 text-indigo-700 hover:bg-indigo-50 text-[11px]">RFCE</a>
                                    @endif
                                    @if($comp->url_qr)
                                        <a href="{{ $comp->url_qr }}" target="_blank" rel="noopener noreferrer" class="px-2 py-1 rounded border border-emerald-200 text-emerald-700 hover:bg-emerald-50 text-[11px]">QR DGII</a>
                                    @endif
                                </div>
                                @if($comp->esValidoFiscalmente() && !in_array($comp->tipo_ecf, ['33', '34'], true))
                                    <details class="text-left inline-block">
                                        <summary class="cursor-pointer text-[10px] font-semibold text-orange-700 hover:underline">
                                            + Emitir Nota Crédito/Débito (E34/E33)
                                        </summary>
                                        <form method="POST" action="{{ route('admin.dgii.comprobantes.nota_credito', $comp->id) }}"
                                              class="mt-1.5 p-2.5 bg-orange-50 border border-orange-200 rounded-lg space-y-1.5 w-64"
                                              data-monto-original="{{ number_format((float) $comp->monto_total, 2, '.', '') }}">
                                            @csrf
                                            <select name="codigo_modificacion"
                                                    onchange="dgiiToggleNuevoMonto(this)"
                                                    class="w-full border border-orange-200 rounded px-2 py-1 text-xs">
                                                <option value="1">1 - Anula el NCF modificado</option>
                                                <option value="3">3 - Corrige montos del NCF</option>
                                                <option value="2">2 - Corrige texto del NCF</option>
                                            </select>
                                            <div class="dgii-nuevo-monto-wrap" style="display:none;">
                                                <label class="block text-[10px] font-semibold text-orange-900 mb-0.5">
                                                    Nuevo monto total RD$ (actual: {{ number_format((float) $comp->monto_total, 2) }})
                                                </label>
                                                <input type="number" step="0.01" min="0.01" name="nuevo_monto"
                                                       oninput="dgiiActualizarResumenMonto(this)"
                                                       placeholder="Ej: menor (E34) o mayor (E33)"
                                                       class="w-full border border-orange-300 rounded px-2 py-1 text-xs bg-white">
                                                <div class="dgii-monto-hint text-[10px] mt-0.5 font-medium text-gray-600"></div>
                                            </div>
                                            <input type="text" name="razon_modificacion" value="Devolución / Anulación solicitada" maxlength="90" required class="w-full border border-orange-200 rounded px-2 py-1 text-xs">
                                            <button type="submit" class="dgii-btn dgii-btn-sm dgii-btn-orange dgii-nota-submit">
                                                Emitir E34 ante DGII
                                            </button>
                                        </form>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-8 text-center text-gray-400">Aún no se han emitido comprobantes electrónicos para los filtros actuales.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($comprobantes->hasPages())
            <div class="pt-3 border-t border-gray-100">
                {{ $comprobantes->links() }}
            </div>
        @endif
    </div>
</div>

<script>
function dgiiToggleNuevoMonto(selectEl) {
    const form = selectEl.closest('form');
    if (!form) return;
    const wrap = form.querySelector('.dgii-nuevo-monto-wrap');
    const input = form.querySelector('input[name="nuevo_monto"]');
    const btn = form.querySelector('.dgii-nota-submit');
    const esCodigo3 = selectEl.value === '3';

    if (wrap) wrap.style.display = esCodigo3 ? 'block' : 'none';
    if (input) {
        input.required = esCodigo3;
        if (!esCodigo3) input.value = '';
    }
    if (!esCodigo3 && btn) {
        btn.textContent = 'Emitir E34 ante DGII';
    } else if (input) {
        dgiiActualizarResumenMonto(input);
    }
}

function dgiiActualizarResumenMonto(inputEl) {
    const form = inputEl.closest('form');
    if (!form) return;
    const orig = parseFloat(form.dataset.montoOriginal || '0');
    const nuevo = parseFloat(inputEl.value);
    const hint = form.querySelector('.dgii-monto-hint');
    const btn = form.querySelector('.dgii-nota-submit');
    if (!hint || !btn) return;

    if (isNaN(nuevo) || nuevo <= 0) {
        hint.textContent = 'Ingresa un monto menor (E34) o mayor (E33) a RD$ ' + orig.toFixed(2);
        hint.style.color = '#4b5563';
        btn.textContent = 'Emitir Nota ante DGII';
        return;
    }

    const diff = Math.abs(nuevo - orig);
    if (diff < 0.01) {
        hint.textContent = 'Debe ser distinto al monto actual (RD$ ' + orig.toFixed(2) + ')';
        hint.style.color = '#dc2626';
        btn.textContent = 'Emitir Nota ante DGII';
    } else if (nuevo < orig) {
        hint.textContent = '↓ Rebaja de RD$ ' + diff.toFixed(2) + ' → Emitirá Nota de Crédito (E34)';
        hint.style.color = '#047857';
        btn.textContent = 'Emitir E34 ante DGII';
    } else {
        hint.textContent = '↑ Cargo adicional de RD$ ' + diff.toFixed(2) + ' → Emitirá Nota de Débito (E33)';
        hint.style.color = '#1d4ed8';
        btn.textContent = 'Emitir E33 ante DGII';
    }
}

function dgiiToggleEspecialCampos(selectEl) {
    const form = selectEl.closest('form');
    if (!form) return;
    const t = selectEl.value;
    const rncWrap = form.querySelector('.dgii-esp-rnc');
    const razonWrap = form.querySelector('.dgii-esp-razon');
    const itbisWrap = form.querySelector('.dgii-esp-itbis');
    const sinComprador = (t === '43');
    const exento = (t === '43' || t === '44');

    if (rncWrap) rncWrap.style.visibility = sinComprador ? 'hidden' : 'visible';
    if (razonWrap) razonWrap.style.visibility = sinComprador ? 'hidden' : 'visible';
    if (itbisWrap) itbisWrap.style.visibility = exento ? 'hidden' : 'visible';
}
</script>
@endsection

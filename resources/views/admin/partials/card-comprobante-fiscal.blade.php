{{-- Tarjeta de Comprobante Fiscal (DGII) para detalle de Compra / Venta --}}
@php
    $totalOrden = (float) ($orden->total ?? 0);
    $itbisOrden = (float) ($orden->impuestos ?? 0);
    $envioOrden = (float) ($orden->costo_envio ?? 0);
    $subtotalOrden = round($totalOrden - $itbisOrden - $envioOrden, 2);

    $riDgii = app(\App\Services\DGII\DgiiQrService::class)->obtenerDatosRepresentacionImpresa($orden);
    $compDgii = $riDgii['comprobante'];

    $idOrdenStr = (string) ($orden->id_pago_compra ?? '');
    if (str_starts_with($idOrdenStr, 'TAL-')) {
        $refTipoDgii = \App\Models\DgiiComprobanteEcf::REF_PAGO_TALENTO;
        $refIdDgii = explode('-', $idOrdenStr)[2] ?? $idOrdenStr;
    } else {
        $refTipoDgii = \App\Models\DgiiComprobanteEcf::REF_PAGO_COMPRA;
        $refIdDgii = $idOrdenStr;
    }
@endphp

<div class="bg-white rounded-xl shadow-sm border border-gray-100 p-5">
    <div class="flex items-center justify-between gap-2 mb-4">
        <h2 class="font-semibold text-gray-800 flex items-center gap-2">
            <svg class="w-4 h-4 text-emerald-600 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
            </svg>
            Comprobante Fiscal (DGII)
        </h2>
        @if($orden->ncf)
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">
                e-NCF Asignado
            </span>
        @else
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-100 text-amber-800">
                Pendiente e-NCF
            </span>
        @endif
    </div>

    <div class="space-y-2.5 text-xs mb-4 bg-gray-50 rounded-lg p-3 border border-gray-100">
        <div class="flex justify-between gap-2">
            <span class="text-gray-500">Tipo solicitado:</span>
            <span class="font-bold {{ ($orden->tipo_comprobante ?? 'E32') === 'E31' ? 'text-blue-700' : 'text-gray-800' }}">
                {{ $orden->tipo_comprobante_label }}
            </span>
        </div>
        @if(($orden->tipo_comprobante ?? 'E32') === 'E31' || $orden->rnc_cliente)
            <div class="flex justify-between gap-2">
                <span class="text-gray-500">RNC / Cédula:</span>
                <span class="font-mono font-bold text-gray-800">{{ $orden->rnc_cliente ?? 'N/A' }}</span>
            </div>
            <div class="flex justify-between gap-2">
                <span class="text-gray-500">Razón Social:</span>
                <span class="font-semibold text-gray-800 text-right">{{ $orden->razon_social ?? 'N/A' }}</span>
            </div>
        @endif
        @if($orden->comprador?->email)
            <div class="flex justify-between gap-2">
                <span class="text-gray-500">Correo envío:</span>
                <span class="font-medium text-gray-700 truncate">{{ $orden->comprador->email }}</span>
            </div>
        @endif
        <div class="border-t border-gray-200 pt-2 mt-2 space-y-1">
            <div class="flex justify-between text-gray-600">
                <span>Subtotal artículos:</span>
                <span class="font-mono">RD$ {{ number_format($subtotalOrden, 2) }}</span>
            </div>
            <div class="flex justify-between text-gray-600">
                <span>{{ $orden->etiqueta_impuesto }}:</span>
                <span class="font-mono">RD$ {{ number_format($itbisOrden, 2) }}</span>
            </div>
            <div class="flex justify-between text-gray-600">
                <span>Costo envío:</span>
                <span class="font-mono">RD$ {{ number_format($envioOrden, 2) }}</span>
            </div>
            <div class="flex justify-between font-bold text-gray-900 pt-1 border-t border-gray-200">
                <span>Total cobrado:</span>
                <span class="font-mono">RD$ {{ number_format($totalOrden, 2) }}</span>
            </div>
        </div>
    </div>

    @if($orden->ncf)
        <div class="mb-4 p-2.5 bg-emerald-50 border border-emerald-200 rounded-lg text-xs">
            <div class="flex items-center justify-between gap-2">
                <p class="text-emerald-700 font-medium">e-NCF actual:</p>
                @if($compDgii)
                    <span class="px-1.5 py-0.5 rounded text-[10px] font-bold uppercase {{ $compDgii->esValidoFiscalmente() ? 'bg-emerald-600 text-white' : ($compDgii->contingencia ? 'bg-amber-500 text-white' : 'bg-blue-600 text-white') }}">
                        {{ str_replace('_', ' ', $compDgii->estado_dgii) }}
                    </span>
                @endif
            </div>
            <p class="font-mono font-bold text-emerald-900 text-sm mt-0.5">{{ $orden->ncf }}</p>
            @if($compDgii)
                <p class="text-[10px] text-emerald-700 mt-1 font-mono">
                    Cód. Seg: <strong>{{ $compDgii->codigo_seguridad ?: 'N/A' }}</strong>
                    @if($compDgii->track_id) &bull; TrackId: {{ Str::limit($compDgii->track_id, 18) }} @endif
                </p>
                <div class="mt-2 flex flex-wrap gap-1.5">
                    <form method="POST" action="{{ route('admin.dgii.comprobantes.sincronizar', $compDgii->id) }}">
                        @csrf
                        <button type="submit" class="px-2 py-1 rounded bg-white border border-emerald-300 text-emerald-800 text-[10px] font-semibold hover:bg-emerald-100">
                            Consultar estado DGII
                        </button>
                    </form>
                    <a href="{{ route('admin.dgii.comprobantes.xml', [$compDgii->id, 'ecf']) }}"
                       class="px-2 py-1 rounded bg-white border border-gray-300 text-gray-700 text-[10px] font-semibold hover:bg-gray-100">
                        XML e-CF
                    </a>
                    <a href="{{ route('admin.dgii.index', ['buscar' => $compDgii->encf]) }}"
                       class="px-2 py-1 rounded bg-white border border-blue-200 text-blue-700 text-[10px] font-semibold hover:bg-blue-50">
                        Monitor DGII
                    </a>
                </div>
            @endif
            @if($orden->ncf_emitido_at)
                <p class="text-[10px] text-emerald-600 mt-1">
                    Registrado el {{ $orden->ncf_emitido_at->copy()->timezone('America/Santo_Domingo')->format('d/m/Y h:i A') }}
                </p>
            @endif
        </div>
    @endif

    @if(!$compDgii || (!$compDgii->esValidoFiscalmente() && $compDgii->estado_dgii !== \App\Models\DgiiComprobanteEcf::ESTADO_EN_PROCESO))
        <form method="POST" action="{{ route('admin.dgii.comprobantes.emitir') }}" class="mb-3">
            @csrf
            <input type="hidden" name="referencia_tipo" value="{{ $refTipoDgii }}">
            <input type="hidden" name="referencia_id" value="{{ $refIdDgii }}">
            <button type="submit"
                class="w-full bg-slate-900 hover:bg-slate-800 text-white py-2 rounded-lg text-xs font-semibold transition-colors flex items-center justify-center gap-1.5">
                <svg class="w-4 h-4 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                </svg>
                {{ $compDgii ? 'Reintentar Emisión e-CF Automática (DGII)' : 'Emitir e-CF Automático ante DGII' }}
            </button>
        </form>
    @endif

    <form method="POST" action="{{ route('admin.compras.ncf', $orden->id_pago_compra) }}" class="space-y-3">
        @csrf
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">
                {{ $orden->ncf ? 'Actualizar e-NCF (DGII)' : 'Pegar e-NCF generado en DGII' }}
            </label>
            <input type="text" name="ncf" required maxlength="30"
                   value="{{ old('ncf', $orden->ncf) }}"
                   placeholder="Ej: E310000000001 o E320000000001"
                   class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm font-mono uppercase focus:outline-none focus:ring-2 focus:ring-emerald-500">
            @error('ncf')
                <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
            @enderror
        </div>

        <details class="text-xs text-gray-500">
            <summary class="cursor-pointer hover:text-gray-700 font-medium">Editar tipo / RNC (opcional)</summary>
            <div class="mt-2 space-y-2 pt-2 border-t border-gray-100">
                <select name="tipo_comprobante" class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs">
                    <option value="E32" {{ ($orden->tipo_comprobante ?? 'E32') === 'E32' ? 'selected' : '' }}>Consumidor Final (E32)</option>
                    <option value="E31" {{ ($orden->tipo_comprobante ?? 'E32') === 'E31' ? 'selected' : '' }}>Crédito Fiscal (E31)</option>
                </select>
                <input type="text" name="rnc_cliente" value="{{ $orden->rnc_cliente }}" maxlength="20"
                       placeholder="RNC o Cédula (si es E31)"
                       class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs font-mono">
                <input type="text" name="razon_social" value="{{ $orden->razon_social }}" maxlength="255"
                       placeholder="Razón Social (si es E31)"
                       class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs">
            </div>
        </details>

        <button type="submit"
            class="w-full bg-emerald-600 hover:bg-emerald-700 text-white py-2 rounded-lg text-sm font-medium transition-colors flex items-center justify-center gap-1.5">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
            </svg>
            {{ $orden->ncf ? 'Actualizar e-NCF' : 'Guardar e-NCF' }}
        </button>
    </form>

    {{-- Acciones de Factura Fiscal (Vista Previa, Descarga PDF y Envío por Correo al Comprador) --}}
    <div class="mt-4 pt-4 border-t border-gray-200 space-y-3">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-gray-700">Factura Fiscal Estructurada</span>
            <div class="flex items-center gap-1.5">
                <button type="button"
                        onclick="previewPdf('{{ route('admin.compras.factura_pdf', $orden->id_pago_compra) }}')"
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md border border-gray-200 bg-gray-50 hover:bg-gray-100 text-gray-700 text-[11px] font-medium transition-colors">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
                    </svg>
                    Ver
                </button>
                <a href="{{ route('admin.compras.factura_pdf', $orden->id_pago_compra) }}"
                   class="inline-flex items-center gap-1 px-2.5 py-1 rounded-md border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 text-[11px] font-medium transition-colors">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    PDF
                </a>
            </div>
        </div>

        @if(!$orden->ncf)
            <p class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200 rounded-md px-2.5 py-1.5 leading-snug">
                Aún sin e-NCF guardado. Si la envías ahora saldrá marcada como pendiente de asignación DGII.
            </p>
        @endif

        <form method="POST" action="{{ route('admin.compras.enviar_factura', $orden->id_pago_compra) }}" class="space-y-2">
            @csrf
            <div>
                <label class="block text-[11px] font-medium text-gray-600 mb-1">
                    Enviar factura PDF al correo del comprador
                </label>
                <input type="email" name="email_destino" required
                       value="{{ old('email_destino', $orden->comprador?->email) }}"
                       placeholder="correo@cliente.com"
                       class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-blue-500">
                @error('email_destino')
                    <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                @enderror
            </div>

            <details class="text-xs text-gray-500">
                <summary class="cursor-pointer hover:text-gray-700 font-medium">Agregar mensaje al correo (opcional)</summary>
                <div class="mt-1.5">
                    <textarea name="nota_correo" rows="2" maxlength="1000"
                              placeholder="Ej: Adjuntamos su factura con comprobante fiscal {{ $orden->tipo_comprobante ?? 'E32' }}."
                              class="w-full border border-gray-200 rounded-lg px-2.5 py-1.5 text-xs resize-none focus:outline-none focus:ring-2 focus:ring-blue-500">{{ old('nota_correo') }}</textarea>
                </div>
            </details>

            <button type="submit"
                class="w-full bg-blue-600 hover:bg-blue-700 text-white py-2 rounded-lg text-sm font-medium transition-colors flex items-center justify-center gap-1.5">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                </svg>
                Enviar Factura al Comprador
            </button>
        </form>
    </div>
</div>

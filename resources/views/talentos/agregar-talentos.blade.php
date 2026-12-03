@extends('layouts.app')

@section('title', 'Cambialord - Agregar talento')

@section('content')
@php
    $tarifaPub = (float) ($montoRegistro ?? \App\Models\ConfigTarifaCategoria29::vigente()->monto_registro);
    $itbisPubPct = (float) ($itbisPct ?? (\App\Services\CheckoutService::obtenerTasasImpuestos()['itbis'] ?? 18.00));
    $cantIni = max(1, (int) old('cantidad', 1));
    $subIni = round($tarifaPub * $cantIni, 2);
    $itbIni = $subIni > 0 ? round($subIni * ($itbisPubPct / 100), 2) : 0.00;
    $totIni = round($subIni + $itbIni, 2);
    $tipoFiscalIni = old('tipo_comprobante', $datosFiscales['tipo_comprobante'] ?? 'E32');
    $rncIni = old('rnc_cliente', $datosFiscales['rnc_cliente'] ?? '');
    $razonIni = old('razon_social', $datosFiscales['razon_social'] ?? '');
@endphp
<div class="min-h-screen bg-gray-50 py-5">
    <div class="max-w-xl mx-auto px-4">
        @include('components.btn-volver', ['backUrl' => route('items.admintalento')])

        <div class="text-center mb-5">
            <div class="inline-flex items-center justify-center w-12 h-12 rounded-full bg-primary/10 mb-3">
                <svg class="w-6 h-6 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/></svg>
            </div>
            <h1 class="text-2xl font-bold text-gray-800">Publicar Talento</h1>
            <p class="text-gray-500 mt-1">Ofrece tus habilidades y servicios</p>
        </div>

        <div class="flex items-center justify-center mb-5 gap-0">
            <div class="flex items-center">
                <div id="step-icon-1" class="w-9 h-9 rounded-full bg-primary text-white flex items-center justify-center text-sm font-bold shadow">1</div>
                <span class="ml-2 text-sm font-medium text-primary hidden sm:inline">Info</span>
            </div>
            <div class="w-12 sm:w-20 h-0.5 bg-gray-300 mx-2" id="step-line-1"></div>
            <div class="flex items-center">
                <div id="step-icon-2" class="w-9 h-9 rounded-full bg-gray-300 text-gray-500 flex items-center justify-center text-sm font-bold">2</div>
                <span class="ml-2 text-sm font-medium text-gray-400 hidden sm:inline">Multimedia</span>
            </div>
        </div>

        @if($errors->any())
        <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-4 rounded-lg mb-6">
            <div class="flex items-center mb-1"><svg class="w-5 h-5 mr-2" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/></svg><span class="font-semibold">Corrige los siguientes errores:</span></div>
            <ul class="list-disc list-inside text-sm">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
        @endif

        <form action="{{ route('items.AddTalento') }}" method="POST" enctype="multipart/form-data" id="productForm">
            @csrf
            <input type="hidden" name="condicion" value="1">
            <input type="hidden" name="id_tipo_item" value="2">
            <input type="hidden" name="peso_lbs" value="0">
            <input type="hidden" name="alto_cm" value="0">
            <input type="hidden" name="ancho_cm" value="0">
            <input type="hidden" name="profundo_cm" value="0">
            @foreach($categorias as $cat)
                @if($cat->id_categoria_item == 29)
                <input type="hidden" name="id_categoria_item" value="{{ $cat->id_categoria_item }}">
                @endif
            @endforeach

            {{-- PASO 1: Información --}}
            <div id="step-1" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 mb-4">
                <h2 class="text-lg font-semibold text-gray-800 flex items-center gap-2 mb-3">
                    <span class="w-7 h-7 rounded-full bg-primary/10 text-primary flex items-center justify-center text-xs font-bold">1</span>
                    Información del talento
                </h2>
                <div class="space-y-2.5">
                    <div>
                        <label for="item" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Nombre del talento <span class="text-red-500">*</span></label>
                        <input type="text" id="item" name="item" required value="{{ old('item') }}" placeholder="Ej: Clases de guitarra, Diseño gráfico"
                               class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary">
                        @error('item')<span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>@enderror
                    </div>
                    <div class="grid grid-cols-2 gap-3" style="align-items:end">
                        <div>
                            <label for="valor" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Precio (DOP) <span class="text-red-500">*</span></label>
                            <div class="relative">
                                <span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm pointer-events-none">RD$</span>
                                <input type="text" id="valor" name="valor" required value="{{ old('valor') }}" placeholder="0.00" inputmode="decimal" oninput="formatPrice(this)"
                                       class="w-full pr-3 py-1.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary" style="padding-left:3rem">
                            </div>
                            @error('valor')<span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>@enderror
                        </div>
                        <div>
                            <label for="tipo_trans" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Modalidad <span class="text-red-500">*</span></label>
                            <select id="tipo_trans" name="tipo_trans" required class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary bg-white">
                                <option value="3" {{ old('tipo_trans') == 3 ? 'selected' : '' }}>Venta o Intercambio</option>
                                <option value="2" {{ old('tipo_trans') == 2 ? 'selected' : '' }}>Intercambio</option>
                                <option value="1" {{ old('tipo_trans') == 1 ? 'selected' : '' }}>Venta</option>
                            </select>
                            @error('tipo_trans')<span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>@enderror
                        </div>
                    </div>
                    <div>
                        <label for="descuento" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Descuento <span class="text-gray-400">(opcional)</span></label>
                        <div class="relative">
                            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm pointer-events-none">%</span>
                            <input type="number" id="descuento" name="descuento" value="{{ old('descuento', 0) }}" min="0" max="100" placeholder="0"
                                   class="w-full pr-3 py-1.5 border border-gray-300 rounded-lg text-sm" style="padding-left:1.75rem">
                        </div>
                    </div>
                    <div>
                        <label for="cantidad" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Cantidad de servicios <span class="text-red-500">*</span></label>
                        <input type="number" id="cantidad" name="cantidad" value="{{ old('cantidad', 1) }}" min="1" max="999" required
                               oninput="recalcularResumenTalento()"
                               class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-primary/20 focus:border-primary">
                        <p class="text-[11px] text-gray-400 mt-0.5">Cuántas veces se puede contratar este servicio. Tarifa: <span class="font-semibold text-primary">RD$ {{ number_format($tarifaPub, 2) }}</span> × cantidad (+ {{ rtrim(rtrim(number_format($itbisPubPct, 2, '.', ''), '0'), '.') }}% ITBIS).</p>
                        @error('cantidad')<span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>@enderror
                    </div>
                    <div>
                        <label for="presentacion" class="flex items-center gap-1 text-xs font-medium text-gray-700 mb-0.5">Descripción del talento <span class="text-red-500">*</span></label>
                        <textarea id="presentacion" name="presentacion" rows="2" maxlength="250" required placeholder="Describe tu talento o servicio..."
                                  oninput="contarCaracteres(this,'contadorTalento')"
                                  class="w-full px-3 py-1.5 border border-gray-300 rounded-lg text-sm resize-none">{{ old('presentacion') }}</textarea>
                        <div class="flex justify-between items-center mt-0.5">
                            <span id="msgTalento" class="text-xs text-red-500 hidden">Máximo 250 caracteres</span>
                            <span id="contadorTalento" class="text-xs text-gray-400 ml-auto">0/250</span>
                        </div>
                        @error('presentacion')<span class="text-red-500 text-xs mt-1 block">{{ $message }}</span>@enderror
                    </div>
                </div>
                <div class="flex justify-end mt-4">
                    <button type="button" onclick="validarPaso1Talento()" class="px-5 py-2 bg-primary text-white rounded-lg hover:bg-hoverPrimary font-medium">
                        Siguiente <svg class="w-4 h-4 inline ml-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                    </button>
                </div>
            </div>

            {{-- PASO 2: Multimedia --}}
            <div id="step-2" class="bg-white rounded-2xl shadow-sm border border-gray-100 p-4 mb-4 hidden">
                <h2 class="text-lg font-semibold text-gray-800 flex items-center gap-2 mb-3">
                    <span class="w-7 h-7 rounded-full bg-primary/10 text-primary flex items-center justify-center text-xs font-bold">2</span>
                    Imágenes y video
                </h2>
                <div class="mb-6">
                    <label class="block text-xs font-medium text-gray-700 mb-1">Imagen o video principal <span class="text-red-500">* La imagen o video principal es obligatoria</span>
                  </label>
                    @error('imagen_principal')<span class="text-red-500 text-xs mb-2 block">{{ $message }}</span>@enderror
                    
                    <div id="imgPrincipalContenedor" class="relative w-full rounded-xl overflow-hidden border-2 border-dashed border-gray-300 bg-gray-50 hover:border-primary/50 hover:bg-primary/5 transition-all" style="min-height:180px;">
                        {{-- Placeholder cuando no hay imagen --}}
                        <div id="imgPrincipalPlaceholder" class="flex flex-col items-center justify-center py-10 text-center pointer-events-none">
                            <div class="w-14 h-14 rounded-full bg-primary/10 flex items-center justify-center mb-3">
                                <svg class="w-7 h-7 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            </div>
                            <p class="text-sm text-gray-600 font-medium">Arrastra o haz clic para subir</p>
                            <p class="text-xs text-gray-400 mt-1">JPEG, PNG, WebP o MP4 (Máx. 10MB)</p>
                        </div>
                        {{-- Preview imagen --}}
                        <img id="imagen_principal_preview" class="hidden w-full rounded-xl object-cover" style="max-height:320px;" alt="Vista previa"/>
                        {{-- Preview video --}}
                        <video id="video_principal_preview" class="hidden w-full rounded-xl" style="max-height:320px;" controls></video>
                        {{-- Botón eliminar + nombre archivo --}}
                        <div id="imgPrincipalActions" class="hidden flex items-center justify-between px-3 py-2 bg-white/90 border-t border-gray-200">
                            <span id="imagen_principal_filename" class="text-xs text-gray-600 truncate max-w-[70%]"></span>
                            <button type="button" id="btnRemoveImgPrincipal" class="text-red-500 hover:text-red-700 text-xs font-semibold flex items-center gap-1">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                Eliminar
                            </button>
                        </div>
                        {{-- Label clickeable sobre todo --}}
                        <label for="imagen_principal" class="absolute inset-0 cursor-pointer" id="labelImgPrincipal"></label>
                        <input id="imagen_principal" name="imagen_principal" type="file" class="hidden imagen-principal-input" accept="image/jpeg,image/png,image/webp,video/mp4" required>
                    </div>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-700 mb-1">Imágenes adicionales <span class="text-gray-400">(opcional)</span></label>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3" id="image-upload-container">
                        @for($i = 0; $i < 4; $i++)
                        <label class="block h-24 border-2 border-dashed rounded-xl cursor-pointer bg-gray-50 border-gray-300 hover:border-primary/50 hover:bg-primary/5 overflow-hidden relative group">
                            <span class="file-name text-xs text-gray-700 absolute bottom-1 left-1 bg-white/80 px-1 rounded max-w-[90%] truncate hidden"></span>
                            <input type="file" name="imagenes[]" accept="image/jpeg,image/png,image/webp" class="hidden imagen-input" data-index="{{ $i }}">
                            <div class="flex flex-col items-center justify-center h-full pointer-events-none text-center preview-default p-2">
                                <svg class="w-6 h-6 mb-1 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/></svg>
                                <p class="text-xs text-gray-400">Imagen {{ $i + 1 }}</p>
                            </div>
                            <img class="preview-image hidden absolute inset-0 w-full h-full object-cover rounded-xl" alt="Vista previa"/>
                            <div class="absolute inset-0 bg-black/40 flex items-center justify-center hidden preview-actions">
                                <button type="button" class="text-white bg-red-500 rounded-full p-1.5 hover:bg-red-600" data-action="remove">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                                </button>
                            </div>
                        </label>
                        @endfor
                    </div>
                </div>
                @if($tarifaPub > 0)
                <div class="mt-5 p-4 bg-gray-50 rounded-xl border border-gray-200 space-y-3">
                    <div class="space-y-1.5 text-xs">
                        <p class="text-xs font-bold text-gray-800 uppercase tracking-wide">Resumen de Publicación</p>
                        <div class="flex justify-between text-gray-600">
                            <span>Subtotal (<span id="resumenCantTalento">{{ $cantIni }}</span> × RD$ {{ number_format($tarifaPub, 2) }}):</span>
                            <span id="resumenSubtotalTalento" class="font-semibold">RD$ {{ number_format($subIni, 2) }}</span>
                        </div>
                        <div class="flex justify-between text-gray-600">
                            <span>ITBIS ({{ rtrim(rtrim(number_format($itbisPubPct, 2, '.', ''), '0'), '.') }}%):</span>
                            <span id="resumenItbisTalento" class="font-semibold">RD$ {{ number_format($itbIni, 2) }}</span>
                        </div>
                        <div class="flex justify-between text-sm font-bold text-gray-900 pt-1.5 border-t border-gray-200">
                            <span>Total a pagar (Azul):</span>
                            <span id="resumenTotalTalento" class="text-primary">RD$ {{ number_format($totIni, 2) }}</span>
                        </div>
                    </div>

                    <div class="pt-3 border-t border-gray-200">
                        <p class="text-xs font-bold text-gray-800 mb-2">Comprobante Fiscal (DGII)</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <label class="flex items-start gap-2 p-2.5 rounded-xl border border-gray-200 bg-white cursor-pointer hover:border-blue-400 transition">
                                <input type="radio" name="tipo_comprobante" value="E32"
                                       {{ $tipoFiscalIni !== 'E31' ? 'checked' : '' }}
                                       onchange="toggleCamposFiscalesTalento()"
                                       class="mt-0.5 h-4 w-4 text-primary border-gray-300">
                                <div>
                                    <span class="block text-xs font-semibold text-gray-800">Consumidor Final (E32)</span>
                                    <span class="block text-[11px] text-gray-500">Por defecto</span>
                                </div>
                            </label>
                            <label class="flex items-start gap-2 p-2.5 rounded-xl border border-gray-200 bg-white cursor-pointer hover:border-blue-400 transition">
                                <input type="radio" name="tipo_comprobante" value="E31"
                                       {{ $tipoFiscalIni === 'E31' ? 'checked' : '' }}
                                       onchange="toggleCamposFiscalesTalento()"
                                       class="mt-0.5 h-4 w-4 text-primary border-gray-300">
                                <div>
                                    <span class="block text-xs font-semibold text-gray-800">Crédito Fiscal (E31)</span>
                                    <span class="block text-[11px] text-gray-500">Empresas con RNC</span>
                                </div>
                            </label>
                        </div>

                        <div id="camposFiscalesTalentoE31" class="{{ $tipoFiscalIni === 'E31' ? '' : 'hidden' }} mt-3 grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                            <div>
                                <label for="talento_rnc_cliente" class="block text-[11px] font-semibold text-gray-700 mb-1">RNC o Cédula <span class="text-red-500">*</span></label>
                                <input type="text" id="talento_rnc_cliente" name="rnc_cliente" value="{{ $rncIni }}"
                                       maxlength="13" inputmode="numeric" placeholder="9 dígitos (RNC) u 11 (Cédula)"
                                       class="w-full bg-white border border-gray-300 rounded-lg px-3 py-1.5 text-xs font-mono">
                                @error('rnc_cliente')<span class="text-red-500 text-[11px] mt-0.5 block">{{ $message }}</span>@enderror
                            </div>
                            <div>
                                <label for="talento_razon_social" class="block text-[11px] font-semibold text-gray-700 mb-1">Razón Social <span class="text-red-500">*</span></label>
                                <input type="text" id="talento_razon_social" name="razon_social" value="{{ $razonIni }}"
                                       maxlength="255" placeholder="Ej: Empresa SRL"
                                       class="w-full bg-white border border-gray-300 rounded-lg px-3 py-1.5 text-xs">
                                @error('razon_social')<span class="text-red-500 text-[11px] mt-0.5 block">{{ $message }}</span>@enderror
                            </div>
                        </div>
                    </div>
                </div>
                @endif

                <div class="flex justify-between mt-4">
                    <button type="button" onclick="goToStep(1)" class="px-5 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 font-medium">
                        <svg class="w-4 h-4 inline mr-1" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg> Anterior
                    </button>
                    <button type="submit" id="submitBtn" class="px-6 py-2 bg-secondary text-white rounded-lg hover:bg-hoverSecondary font-medium shadow-sm flex items-center gap-2">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        {{ $tarifaPub > 0 ? 'Pagar y publicar talento' : 'Publicar talento' }}
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

@endsection

@push('scripts')
<script>
let currentStep = 1;
function goToStep(step) {
    document.getElementById('step-' + currentStep).classList.add('hidden');
    document.getElementById('step-' + step).classList.remove('hidden');
    for (let i = 1; i <= 2; i++) {
        const icon = document.getElementById('step-icon-' + i);
        icon.className = i <= step
            ? 'w-9 h-9 rounded-full bg-primary text-white flex items-center justify-center text-sm font-bold shadow'
            : 'w-9 h-9 rounded-full bg-gray-300 text-gray-500 flex items-center justify-center text-sm font-bold';
    }
    document.getElementById('step-line-1').className = step > 1 ? 'w-12 sm:w-20 h-0.5 bg-primary mx-2' : 'w-12 sm:w-20 h-0.5 bg-gray-300 mx-2';
    currentStep = step;
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
@if($errors->any()) document.querySelectorAll('[id^="step-"]').forEach(el => el.classList.remove('hidden')); @endif

function formatPrice(input) {
    let v = input.value.replace(/[^0-9.]/g, '');
    input.value = v.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function validarPaso1Talento() {
    const campos = [
        { id: 'item', label: 'Nombre del talento' },
        { id: 'valor', label: 'Precio' },
        { id: 'cantidad', label: 'Cantidad de servicios' },
        { id: 'presentacion', label: 'Descripción' },
    ];
    let valido = true;
    campos.forEach(c => {
        const el = document.getElementById(c.id);
        if (!el) return;
        const err = el.parentElement.querySelector('.campo-error') || el.closest('div').querySelector('.campo-error');
        if (!el.value.trim()) {
            valido = false;
            el.classList.add('border-red-400');
            // Mostrar mensaje si no existe
            let msg = el.parentElement.querySelector('.campo-error');
            if (!msg) {
                msg = document.createElement('span');
                msg.className = 'campo-error text-red-500 text-xs mt-1 block';
                el.parentElement.appendChild(msg);
            }
            msg.textContent = c.label + ' es obligatorio.';
        } else {
            el.classList.remove('border-red-400');
            const msg = el.parentElement.querySelector('.campo-error');
            if (msg) msg.remove();
        }
    });
    if (valido) goToStep(2);
}

function contarCaracteres(textarea, contadorId) {
    const max = 250;
    const len = textarea.value.length;
    const contador = document.getElementById(contadorId);
    const msg = document.getElementById(contadorId.replace('contador', 'msg'));
    if (contador) contador.textContent = len + '/' + max;
    if (len >= max) {
        if (contador) contador.classList.replace('text-gray-400', 'text-red-500');
        if (msg) msg.classList.remove('hidden');
    } else {
        if (contador) contador.classList.replace('text-red-500', 'text-gray-400');
        if (msg) msg.classList.add('hidden');
    }
}

const tarifaBaseTalento = {{ $tarifaPub }};
const itbisPctTalento = {{ $itbisPubPct }};

function recalcularResumenTalento() {
    if (tarifaBaseTalento <= 0) return;
    const cant = Math.max(1, parseInt(document.getElementById('cantidad')?.value || '1', 10) || 1);
    const subtotal = Math.round(tarifaBaseTalento * cant * 100) / 100;
    const itbis = subtotal > 0 ? Math.round(subtotal * (itbisPctTalento / 100) * 100) / 100 : 0;
    const total = Math.round((subtotal + itbis) * 100) / 100;
    const fmt = (n) => 'RD$ ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    const cEl = document.getElementById('resumenCantTalento');
    const sEl = document.getElementById('resumenSubtotalTalento');
    const iEl = document.getElementById('resumenItbisTalento');
    const tEl = document.getElementById('resumenTotalTalento');
    if (cEl) cEl.textContent = String(cant);
    if (sEl) sEl.textContent = fmt(subtotal);
    if (iEl) iEl.textContent = fmt(itbis);
    if (tEl) tEl.textContent = fmt(total);
}

function toggleCamposFiscalesTalento() {
    const tipo = document.querySelector('input[name="tipo_comprobante"]:checked')?.value || 'E32';
    const box = document.getElementById('camposFiscalesTalentoE31');
    if (box) {
        box.classList.toggle('hidden', tipo !== 'E31');
    }
}

document.addEventListener('DOMContentLoaded', function() {
    recalcularResumenTalento();
    toggleCamposFiscalesTalento();
    // -- Imagen principal --
    const inp = document.getElementById('imagen_principal');
    const placeholder = document.getElementById('imgPrincipalPlaceholder');
    const prevImg = document.getElementById('imagen_principal_preview');
    const prevVid = document.getElementById('video_principal_preview');
    const fname = document.getElementById('imagen_principal_filename');
    const actions = document.getElementById('imgPrincipalActions');
    const labelClick = document.getElementById('labelImgPrincipal');

    function mostrarPreviewPrincipal(file) {
        placeholder.classList.add('hidden');
        labelClick.style.pointerEvents = 'none';
        const msgErr = document.getElementById('error-imagen-talento');
        if (msgErr) msgErr.classList.add('hidden');
        const cont = document.getElementById('imgPrincipalContenedor');
        if (cont) cont.classList.remove('border-red-400');
        if (file.type.startsWith('image/')) {
            prevVid.classList.add('hidden');
            const r = new FileReader();
            r.onload = e => { prevImg.src = e.target.result; prevImg.classList.remove('hidden'); };
            r.readAsDataURL(file);
        } else {
            prevImg.classList.add('hidden');
            prevVid.src = URL.createObjectURL(file);
            prevVid.classList.remove('hidden');
        }
        fname.textContent = file.name;
        actions.classList.remove('hidden');
    }

    function limpiarPreviewPrincipal() {
        inp.value = '';
        prevImg.src = ''; prevImg.classList.add('hidden');
        prevVid.src = ''; prevVid.classList.add('hidden');
        placeholder.classList.remove('hidden');
        actions.classList.add('hidden');
        labelClick.style.pointerEvents = '';
    }

    inp.addEventListener('change', function(e) {
        const file = e.target.files[0]; if (!file) return;
        if (!['image/jpeg','image/png','image/webp','video/mp4'].includes(file.type)) { alert('Solo JPEG, PNG, WebP o MP4'); this.value=''; return; }
        if (file.size > 10*1024*1024) { alert('Máximo 10MB'); this.value=''; return; }
        mostrarPreviewPrincipal(file);
    });

    document.getElementById('btnRemoveImgPrincipal').addEventListener('click', function(e) {
        e.preventDefault(); e.stopPropagation();
        limpiarPreviewPrincipal();
    });

    // -- Imágenes adicionales --
    document.querySelectorAll('.imagen-input').forEach(input => {
        input.addEventListener('change', function(e) {
            const file = e.target.files[0]; const label = input.closest('label'); if (!label || !file) return;
            const pi = label.querySelector('.preview-image'), pd = label.querySelector('.preview-default'), fn = label.querySelector('.file-name'), pa = label.querySelector('.preview-actions');
            if (!['image/jpeg','image/png','image/webp'].includes(file.type)) { alert('Solo JPG, PNG o WebP'); this.value=''; return; }
            if (file.size > 2*1024*1024) { alert('Máximo 2MB'); this.value=''; return; }
            const r = new FileReader();
            r.onload = e => { pd.classList.add('hidden'); pi.src=e.target.result; pi.classList.remove('hidden'); fn.textContent=file.name; fn.classList.remove('hidden'); pa.classList.remove('hidden'); };
            r.readAsDataURL(file);
        });
    });
    document.querySelectorAll('#image-upload-container [data-action="remove"]').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault(); e.stopPropagation();
            const label = this.closest('label'); if (!label) return;
            const i2 = label.querySelector('.imagen-input'), pi = label.querySelector('.preview-image'), pd = label.querySelector('.preview-default'), fn = label.querySelector('.file-name'), pa = label.querySelector('.preview-actions');
            if (i2) i2.value=''; if (pi) { pi.src=''; pi.classList.add('hidden'); } if (pd) pd.classList.remove('hidden'); if (fn) fn.classList.add('hidden'); if (pa) pa.classList.add('hidden');
        });
    });

    // -- Submit: Enviar directamente --
    document.getElementById('productForm').addEventListener('submit', function(e) {
        // Validar imagen principal obligatoria
        const inp = document.getElementById('imagen_principal');
        const contenedor = document.getElementById('imgPrincipalContenedor');
        const msgImg = document.getElementById('error-imagen-talento');

        if (!inp || !inp.files || inp.files.length === 0) {
            e.preventDefault();
            if (msgImg) msgImg.classList.remove('hidden');
            if (contenedor) contenedor.classList.add('border-red-400');
            return;
        }
        if (msgImg) msgImg.classList.add('hidden');
        if (contenedor) contenedor.classList.remove('border-red-400');

        if (tarifaBaseTalento > 0) {
            const tipo = document.querySelector('input[name="tipo_comprobante"]:checked')?.value || 'E32';
            if (tipo === 'E31') {
                const rncRaw = (document.getElementById('talento_rnc_cliente')?.value || '').replace(/[^0-9]/g, '');
                const razon = (document.getElementById('talento_razon_social')?.value || '').trim();
                if (rncRaw.length !== 9 && rncRaw.length !== 11) {
                    e.preventDefault();
                    alert('Para Crédito Fiscal (E31), el RNC debe tener 9 dígitos o la Cédula 11 dígitos.');
                    document.getElementById('talento_rnc_cliente')?.focus();
                    return;
                }
                if (!razon) {
                    e.preventDefault();
                    alert('Para Crédito Fiscal (E31), debes ingresar la Razón Social.');
                    document.getElementById('talento_razon_social')?.focus();
                    return;
                }
            }
        }

        document.getElementById('valor').value = document.getElementById('valor').value.replace(/,/g, '');

        // Deshabilitar botón para evitar doble submit
        const submitBtn = document.getElementById('submitBtn');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<svg class="animate-spin h-5 w-5 mx-auto" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg> Procesando...';
    });
});
</script>
@endpush

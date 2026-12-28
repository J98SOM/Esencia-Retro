@extends('layouts.admin')

@section('title', 'Esencia Retro - Descuentos')

@php
    use App\Models\Promocion;
    use App\Support\Descuentos\PreciosPromocionales;
    use App\Support\Dinero;

    $pct = fn (Promocion $p) => PreciosPromocionales::porcentajeCorto(PreciosPromocionales::centesimasDesdeTexto($p->porcentajeTexto()));
    $cuando = function (Promocion $p) {
        if ($p->modalidad === Promocion::SEMANAL) {
            return 'Cada semana: '.$p->dias->pluck('dia_semana')->filter()->sort()->map(fn ($d) => Promocion::DIAS_SEMANA[(int) $d] ?? $d)->implode(', ');
        }
        if ($p->modalidad === Promocion::MENSUAL) {
            return 'Cada mes, días: '.$p->dias->pluck('dia_mes')->filter()->sort()->implode(', ');
        }
        return 'Fechas: '.$p->dias->pluck('fecha')->filter()->sort()->map(fn ($f) => \Carbon\Carbon::parse($f)->format('d/m/Y'))->implode(', ');
    };
    $aQue = function (Promocion $p) {
        if ($p->alcance === Promocion::TODOS) {
            return 'Todos los productos';
        }
        if ($p->alcance === Promocion::CATEGORIAS) {
            return 'Categorías: '.$p->alcances->pluck('categoria')->filter()->implode(', ');
        }
        return 'Productos: '.$p->alcances->map(fn ($a) => ($a->producto->nombre ?? '#'.$a->producto_id).($a->producto?->estaArchivado() ? ' (archivado)' : ''))->implode(', ');
    };
    // Controles con el dorado de la aplicación (en lugar del azul predeterminado del navegador)
    $claseMarca = 'h-4 w-4 shrink-0 border-white/20 bg-surface-container-highest text-primary focus:ring-2 focus:ring-primary focus:ring-offset-0 cursor-pointer';
    $claseCasilla = $claseMarca.' rounded';
    $claseOpcion = $claseMarca.' rounded-full';
    $claseCampo = 'bg-surface-container-highest border border-white/10 rounded-xl text-white placeholder:text-slate-500 focus:outline-none focus:border-primary focus:ring-1 focus:ring-primary [color-scheme:dark]';
    $claseChip = 'flex items-center gap-1.5 rounded-lg bg-surface-container-highest border border-transparent cursor-pointer transition-colors hover:border-white/10 has-[:checked]:border-primary/40 has-[:checked]:bg-primary/10 has-[:checked]:text-primary';
    $claseBotonSecundario = 'rounded-xl border border-white/10 font-bold hover:bg-white/5 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary';
    $datosEdicion = fn (Promocion $p) => [
        'id' => $p->id,
        'version' => $p->version,
        'nombre' => $p->nombre,
        'porcentaje' => $p->porcentajeTexto(),
        'modalidad' => $p->modalidad,
        'alcance' => $p->alcance,
        'activa' => $p->activa,
        'dias_semana' => $p->dias->pluck('dia_semana')->filter()->map(fn ($d) => (int) $d)->values(),
        'dias_mes' => $p->dias->pluck('dia_mes')->filter()->map(fn ($d) => (int) $d)->values(),
        'fechas' => $p->dias->pluck('fecha')->filter()->map(fn ($f) => substr((string) $f, 0, 10))->values(),
        // Productos ya asociados (incluidos los archivados después): se cargan en la tabla al editar
        'productos' => $p->alcances->filter(fn ($a) => $a->producto_id && $a->producto)->map(fn ($a) => \App\Http\Controllers\DescuentoController::productoJson($a->producto))->values(),
        'categorias' => $p->alcances->pluck('categoria')->filter()->values(),
    ];
@endphp

@push('styles')
    <style>
        /* Respaldo para navegadores que no aplican las clases de los controles: dorado de la marca */
        #modal-promocion, #descuentos-pagina { accent-color: #eabc4e; }
    </style>
@endpush

@section('content')
    <div id="descuentos-pagina">
    <header class="px-6 md:px-10 py-6 md:py-8 flex flex-col md:flex-row justify-between items-start md:items-end gap-6 md:gap-0">
        <div>
            <nav class="flex items-center space-x-2 text-xs text-on-surface-variant mb-2">
                <span>Gestión</span>
                <span class="material-symbols-outlined text-[14px]">chevron_right</span>
                <span class="text-primary">Descuentos</span>
            </nav>
            <h2 class="text-4xl font-black tracking-tight text-white">Descuentos y Promociones</h2>
            <p class="text-on-surface-variant mt-2">Porcentajes programados por día sobre el catálogo real. Hora de referencia:
                <span class="text-primary font-semibold" id="descuentos-ahora">{{ $ahora->format('d/m/Y H:i') }} (America/Bogota)</span>.</p>
        </div>
        <button type="button" id="btn-nueva-promocion"
            class="primary-gradient w-full md:w-auto px-6 py-3 md:px-8 md:py-4 rounded-xl text-on-primary font-bold shadow-lg shadow-primary/20 flex items-center justify-center space-x-2 transform transition-transform hover:scale-105 active:scale-95 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-black">
            <span class="material-symbols-outlined">add</span>
            <span>Nueva promoción</span>
        </button>
    </header>

    @if(session('success'))
        <div class="px-6 md:px-10 mb-4"><div class="p-3 rounded bg-emerald-700/10 text-emerald-300" role="status">{{ session('success') }}</div></div>
    @endif
    @if(session('error'))
        <div class="px-6 md:px-10 mb-4"><div class="p-3 rounded bg-error/20 text-error" role="alert">{{ session('error') }}</div></div>
    @endif
    @if($errors->any())
        <div class="px-6 md:px-10 mb-4"><div class="p-3 rounded bg-error/20 text-error" role="alert">{{ $errors->first() }}</div></div>
    @endif

    {{-- Vigentes ahora --}}
    <section class="px-6 md:px-10 mb-8">
        <div class="rounded-2xl bg-surface-container-low border border-white/5 p-5">
            <h3 class="text-sm font-bold uppercase tracking-widest text-slate-400 mb-3 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary text-base">bolt</span> Vigentes ahora
            </h3>
            <div id="promociones-vigentes" class="flex flex-wrap gap-2">
                @forelse($promociones->whereIn('id', $vigentesAhora) as $p)
                    <span class="px-3 py-1.5 rounded-full bg-primary/15 text-primary text-sm font-bold" data-vigente="{{ $p->id }}">−{{ $pct($p) }}% {{ $p->nombre }}</span>
                @empty
                    <span class="text-slate-500 text-sm">Ninguna promoción aplica hoy.</span>
                @endforelse
            </div>
            <p class="text-xs text-slate-500 mt-3">Si varias promociones coinciden sobre un producto se aplica solo la de mayor porcentaje (no se acumulan). El descuento unitario se trunca al peso entero.</p>
        </div>
    </section>

    {{-- Consulta por día con vista previa de precios --}}
    <section class="px-6 md:px-10 mb-8">
        <div class="rounded-2xl bg-surface-container-low border border-white/5 p-5">
            <form method="GET" action="{{ route('admin.descuentos') }}" class="flex flex-wrap items-end gap-3 mb-4">
                <div>
                    <label for="dia-consulta" class="block text-xs text-slate-400 font-bold uppercase tracking-widest mb-1">Consultar día</label>
                    <input type="date" id="dia-consulta" name="dia" value="{{ $dia->toDateString() }}" class="{{ $claseCampo }} px-4 py-2 text-sm">
                </div>
                <button type="submit" class="{{ $claseBotonSecundario }} px-4 py-2 text-sm">Ver</button>
                <span class="text-sm text-slate-400">{{ Promocion::DIAS_SEMANA[$dia->dayOfWeekIso] }} {{ $dia->format('d/m/Y') }}:
                    <span id="dia-consulta-resumen">{{ count($delDia) }} promoción(es), {{ count($preciosDelDia) }} producto(s) con descuento</span></span>
            </form>
            @if($preciosDelDia)
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm" id="tabla-precios-dia">
                        <thead><tr class="border-b border-white/10 text-slate-400 text-xs uppercase tracking-widest">
                            <th class="py-2">Producto</th><th class="py-2">Promoción</th><th class="py-2 text-right">Precio</th><th class="py-2 text-right">Con descuento</th>
                        </tr></thead>
                        <tbody>
                        @foreach($preciosDelDia as $fila)
                            <tr class="border-b border-white/5" data-producto="{{ $fila['producto']->id }}">
                                <td class="py-2 text-white font-bold">{{ $fila['producto']->nombre }} <span class="text-xs text-slate-500">{{ $fila['producto']->categoria }}</span></td>
                                <td class="py-2 text-slate-300">−{{ PreciosPromocionales::porcentajeCorto($fila['precio']->porcentajeCentesimas) }}% {{ $fila['precio']->promocionNombre }}</td>
                                <td class="py-2 text-right text-slate-500 line-through">{{ Dinero::formato($fila['precio']->originalCentavos) }}</td>
                                <td class="py-2 text-right text-primary font-bold">{{ Dinero::formato($fila['precio']->finalCentavos()) }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    {{-- Programación semanal --}}
    <section class="px-6 md:px-10 mb-8">
        <h3 class="text-sm font-bold uppercase tracking-widest text-slate-400 mb-3">Semana</h3>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-7 gap-3" id="agenda-semanal">
            @foreach(Promocion::DIAS_SEMANA as $num => $nombreDia)
                <div class="rounded-xl bg-surface-container-low border border-white/5 p-3 {{ $ahora->dayOfWeekIso === $num ? 'ring-1 ring-primary/50' : '' }}" data-dia-semana="{{ $num }}">
                    <p class="text-xs font-black uppercase tracking-widest {{ $ahora->dayOfWeekIso === $num ? 'text-primary' : 'text-slate-400' }}">{{ $nombreDia }}</p>
                    @foreach($promociones->where('modalidad', Promocion::SEMANAL)->filter(fn ($p) => $p->dias->contains('dia_semana', $num)) as $p)
                        <p class="text-xs mt-2 {{ $p->activa ? 'text-white' : 'text-slate-600 line-through' }}">−{{ $pct($p) }}% {{ $p->nombre }}</p>
                    @endforeach
                </div>
            @endforeach
        </div>
    </section>

    {{-- Promociones configuradas --}}
    <section class="px-6 md:px-10 mb-8">
        <h3 class="text-sm font-bold uppercase tracking-widest text-slate-400 mb-3">Promociones configuradas</h3>
        <div class="grid gap-4 lg:grid-cols-2" id="lista-promociones">
            @forelse($promociones as $p)
                <article class="rounded-2xl bg-surface-container-low border border-white/5 p-5 flex flex-col gap-3" data-promocion="{{ $p->id }}">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-lg font-black text-white">{{ $p->nombre }}</p>
                            <p class="text-3xl font-black text-primary">−{{ $pct($p) }}%</p>
                        </div>
                        <div class="flex flex-col items-end gap-1">
                            @if(in_array($p->id, $vigentesAhora, true))
                                <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-primary/20 text-primary" data-estado="vigente">Vigente ahora</span>
                            @endif
                            <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider {{ $p->activa ? 'bg-emerald-500/20 text-emerald-300' : 'bg-slate-500/20 text-slate-400' }}" data-estado="{{ $p->activa ? 'activa' : 'inactiva' }}">{{ $p->activa ? 'Activa' : 'Inactiva' }}</span>
                        </div>
                    </div>
                    <p class="text-sm text-slate-300"><span class="material-symbols-outlined text-sm align-middle">event</span> {{ $cuando($p) }}</p>
                    <p class="text-sm text-slate-300"><span class="material-symbols-outlined text-sm align-middle">category</span> {{ $aQue($p) }}</p>
                    <div class="flex flex-wrap gap-2 pt-2 border-t border-white/5">
                        <button type="button" class="btn-editar-promocion {{ $claseBotonSecundario }} px-3 py-1.5 text-xs"
                            data-promocion-json="{{ json_encode($datosEdicion($p)) }}">Editar</button>
                        <form method="POST" action="{{ route('admin.descuentos.estado', $p->id) }}" data-accion-promocion="estado" data-no-loader="true"
                            data-confirmar-tipo="aviso" data-confirmar-titulo="{{ $p->activa ? 'Desactivar promoción' : 'Activar promoción' }}" data-confirmar-boton="{{ $p->activa ? 'Desactivar' : 'Activar' }}"
                            data-confirmar="{{ $p->activa
                                ? '¿Desactivar «'.$p->nombre.'»? Dejará de aplicarse a las unidades nuevas; lo ya registrado conserva su precio.'
                                : '¿Activar «'.$p->nombre.'»? Se aplicará a las unidades nuevas en los días programados.' }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $p->version }}">
                            <input type="hidden" name="activa" value="{{ $p->activa ? 0 : 1 }}">
                            <button type="submit" class="{{ $claseBotonSecundario }} px-3 py-1.5 text-xs">{{ $p->activa ? 'Desactivar' : 'Activar' }}</button>
                        </form>
                        <form method="POST" action="{{ route('admin.descuentos.archivar', $p->id) }}" data-accion-promocion="archivar" data-no-loader="true"
                            data-confirmar-tipo="peligro" data-confirmar-titulo="Archivar promoción" data-confirmar-boton="Archivar"
                            data-confirmar="{{ '¿Archivar la promoción «'.$p->nombre.'»? Dejará de aplicarse y no se podrá reactivar; las ventas registradas conservan su descuento.' }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $p->version }}">
                            <button type="submit" class="px-3 py-1.5 rounded-xl border border-error/30 text-error text-xs font-bold hover:bg-error/10 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-error">Archivar</button>
                        </form>
                    </div>
                </article>
            @empty
                <p class="text-slate-500">Aún no hay promociones. Crea la primera con «Nueva promoción».</p>
            @endforelse
        </div>
    </section>

    @if($archivadas->isNotEmpty())
        <section class="px-6 md:px-10 mb-10">
            <h3 class="text-sm font-bold uppercase tracking-widest text-slate-400 mb-3">Archivadas (historial)</h3>
            <ul class="text-sm text-slate-500 space-y-1" id="lista-archivadas">
                @foreach($archivadas as $p)
                    <li>{{ $p->nombre }} (−{{ $pct($p) }}%) · archivada el {{ $p->archivado_at?->format('d/m/Y H:i') }}</li>
                @endforeach
            </ul>
        </section>
    @endif

    <script type="application/json" id="descuentos-config">{!! json_encode([
        'urlCrear' => route('admin.descuentos.store'),
        'urlActualizar' => url('/admin/descuentos'),
        'urlVistaPrevia' => route('admin.descuentos.vista_previa'),
        'urlBuscarProductos' => route('admin.descuentos.productos'),
        'maxProductos' => \App\Support\Descuentos\GestionPromociones::MAX_PRODUCTOS,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @vite('resources/js/pages/descuentos.js')
</div>
@endsection

@push('modals')
    <div id="modal-promocion" class="modal-content hidden bg-surface-container-low border border-white/10 p-5 md:p-8 rounded-2xl w-[calc(100%-1.5rem)] sm:w-full max-w-3xl shadow-2xl transform scale-95 transition-transform duration-300 max-h-[90vh] overflow-y-auto">
        <div class="flex justify-between items-center mb-6">
            <h3 class="text-2xl font-black text-white" id="modal-promocion-titulo">Nueva promoción</h3>
            <button type="button" onclick="closeModals()" class="text-outline hover:text-white rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="Cerrar"><span class="material-symbols-outlined">close</span></button>
        </div>
        <form id="form-promocion" method="POST" action="{{ route('admin.descuentos.store') }}" class="space-y-5" data-no-loader="true" novalidate>
            @csrf
            <input type="hidden" name="version" id="promo-version" value="">
            <input type="hidden" name="id" id="promo-id" value="">
            <div class="grid md:grid-cols-3 gap-4">
                <div class="md:col-span-2">
                    <label for="promo-nombre" class="block text-xs text-slate-400 font-bold uppercase tracking-widest mb-1">Nombre</label>
                    <input type="text" id="promo-nombre" name="nombre" maxlength="120" required class="w-full {{ $claseCampo }} px-4 py-2">
                </div>
                <div>
                    <label for="promo-porcentaje" class="block text-xs text-slate-400 font-bold uppercase tracking-widest mb-1">Porcentaje (%)</label>
                    <input type="text" inputmode="decimal" id="promo-porcentaje" name="porcentaje" required placeholder="5 o 12.5" class="w-full {{ $claseCampo }} px-4 py-2">
                </div>
            </div>

            <fieldset>
                <legend class="text-xs text-slate-400 font-bold uppercase tracking-widest mb-2">¿Cuándo aplica?</legend>
                <div class="flex flex-wrap gap-4 mb-3">
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="modalidad" value="semanal" checked class="{{ $claseOpcion }}"> Semanal recurrente</label>
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="modalidad" value="fechas" class="{{ $claseOpcion }}"> Fechas específicas</label>
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="modalidad" value="mensual" class="{{ $claseOpcion }}"> Mensual recurrente</label>
                </div>
                <div data-panel-modalidad="semanal" class="flex flex-wrap gap-3">
                    @foreach(Promocion::DIAS_SEMANA as $num => $nombreDia)
                        <label class="{{ $claseChip }} px-3 py-1.5 text-sm"><input type="checkbox" name="dias_semana[]" value="{{ $num }}" class="{{ $claseCasilla }}"> {{ $nombreDia }}</label>
                    @endforeach
                </div>
                <div data-panel-modalidad="fechas" class="hidden">
                    <div class="flex flex-wrap items-center gap-2">
                        <input type="date" id="promo-fecha-nueva" class="{{ $claseCampo }} px-3 py-2 text-sm">
                        <button type="button" id="promo-fecha-agregar" class="{{ $claseBotonSecundario }} px-3 py-2 text-sm">Agregar fecha</button>
                    </div>
                    <div id="promo-fechas" class="flex flex-wrap gap-2 mt-3"></div>
                    <p class="text-xs text-slate-500 mt-2">Aplica solo en las fechas elegidas (día, mes y año); no se repite en años posteriores.</p>
                </div>
                <div data-panel-modalidad="mensual" class="hidden">
                    <div class="grid grid-cols-7 sm:grid-cols-11 gap-2">
                        @for($d = 1; $d <= 31; $d++)
                            <label class="{{ $claseChip }} justify-center gap-1 px-2 py-1 text-xs"><input type="checkbox" name="dias_mes[]" value="{{ $d }}" class="{{ $claseCasilla }}"> {{ $d }}</label>
                        @endfor
                    </div>
                    <p class="text-xs text-slate-500 mt-2">Si un mes no tiene el día elegido (por ejemplo 31 de abril o 30 de febrero), ese mes no aplica.</p>
                </div>
            </fieldset>

            <fieldset>
                <legend class="text-xs text-slate-400 font-bold uppercase tracking-widest mb-2">¿A qué aplica?</legend>
                <div class="flex flex-wrap gap-4 mb-3">
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="alcance" value="todos" checked class="{{ $claseOpcion }}"> Todos los productos</label>
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="alcance" value="productos" class="{{ $claseOpcion }}"> Productos específicos</label>
                    <label class="flex items-center gap-2 cursor-pointer"><input type="radio" name="alcance" value="categorias" class="{{ $claseOpcion }}"> Categorías completas</label>
                </div>
                <div data-panel-alcance="productos" class="hidden space-y-3" id="promo-selector-productos">
                    <div class="relative" id="promo-combo-productos">
                        <label for="promo-buscar-producto" class="block text-xs font-bold uppercase tracking-widest text-slate-400 mb-1">Agregar productos</label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-3 flex items-center pointer-events-none" aria-hidden="true"><span class="material-symbols-outlined text-slate-500 text-lg leading-none">search</span></span>
                            <input type="text" id="promo-buscar-producto" autocomplete="off" spellcheck="false" maxlength="80" enterkeyhint="search"
                                role="combobox" aria-expanded="false" aria-controls="promo-resultados" aria-autocomplete="list" aria-haspopup="listbox"
                                placeholder="Elige del catálogo o escribe para filtrar..." class="w-full {{ $claseCampo }} pl-10 pr-12 py-2 text-sm">
                            <button type="button" id="promo-desplegar-productos" tabindex="-1" aria-label="Mostrar productos" aria-controls="promo-resultados" aria-expanded="false"
                                class="absolute inset-y-0 my-auto right-1 w-9 h-8 flex items-center justify-center rounded-lg text-slate-400 hover:text-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary">
                                <span class="material-symbols-outlined leading-none transition-transform duration-150" data-flecha aria-hidden="true">expand_more</span>
                            </button>
                        </div>
                        <div id="promo-desplegable" class="hidden absolute z-30 left-0 right-0 mt-1 rounded-xl bg-surface-container-high border border-primary/30 shadow-2xl shadow-black/60 overflow-hidden">
                            <div id="promo-resultados" role="listbox" aria-label="Productos disponibles" tabindex="-1"
                                class="max-h-[min(18rem,45vh)] overflow-y-auto overscroll-contain"></div>
                            <p id="promo-busqueda-estado" class="px-3 py-2 border-t border-white/10 bg-black/20 text-xs text-slate-400 flex flex-wrap items-center gap-2" aria-live="polite" data-estado="inicial"></p>
                        </div>
                    </div>
                    <p class="text-xs text-slate-500">Pulsa el campo para ver los productos activos en orden alfabético; escribe para filtrar por nombre. Los ya seleccionados no se repiten en la lista.</p>
                    <div class="rounded-xl border border-white/10 overflow-hidden">
                        <div class="flex items-center justify-between gap-2 px-3 py-2 bg-white/[0.03] border-b border-white/10">
                            <p class="text-xs font-bold uppercase tracking-widest text-slate-400">Productos seleccionados</p>
                            <span class="px-2 py-0.5 rounded-full bg-primary/15 text-primary text-xs font-black" id="promo-seleccionados-total" aria-live="polite">0</span>
                        </div>
                        <div class="overflow-x-auto max-h-72 overflow-y-auto">
                            <table class="w-full text-left text-sm" id="promo-tabla-productos">
                                <thead class="sticky top-0 bg-surface-container-low">
                                    <tr class="text-slate-400 text-[10px] uppercase tracking-widest border-b border-white/10">
                                        <th class="px-3 py-2 font-bold">Producto</th>
                                        <th class="px-3 py-2 font-bold hidden sm:table-cell">Categoría</th>
                                        <th class="px-3 py-2 font-bold text-right whitespace-nowrap">Precio</th>
                                        <th class="px-3 py-2 font-bold text-right whitespace-nowrap">Con descuento</th>
                                        <th class="px-3 py-2 font-bold text-right"><span class="sr-only">Acción</span></th>
                                    </tr>
                                </thead>
                                <tbody id="promo-productos-seleccionados"></tbody>
                            </table>
                            <p id="promo-sin-seleccion" class="px-3 py-6 text-sm text-slate-500 text-center">Aún no hay productos seleccionados. Ábrelos desde el campo «Agregar productos» y pulsa cada uno para agregarlo.</p>
                        </div>
                    </div>
                    <p class="text-xs text-slate-500">El precio con descuento es una referencia del porcentaje escrito; el servidor lo calcula y lo valida al guardar y en la vista previa.</p>
                </div>
                <div data-panel-alcance="categorias" class="hidden flex flex-wrap gap-3">
                    @foreach($categorias as $categoria)
                        <label class="{{ $claseChip }} px-3 py-1.5 text-sm"><input type="checkbox" name="categorias[]" value="{{ $categoria }}" class="{{ $claseCasilla }}"> {{ $categoria }}</label>
                    @endforeach
                    <p class="w-full text-xs text-slate-500">Los productos nuevos de estas categorías participan automáticamente.</p>
                </div>
            </fieldset>

            <label class="flex items-center gap-2 cursor-pointer w-fit">
                <input type="hidden" name="activa" value="0">
                <input type="checkbox" name="activa" value="1" id="promo-activa" checked class="{{ $claseCasilla }}"> Activa
            </label>

            <div id="promo-error" class="hidden p-3 rounded-xl bg-error/20 border border-error/30 text-error text-sm" role="alert"></div>
            <div id="promo-vista-previa" class="hidden rounded-xl border border-white/10 p-3 text-sm max-h-56 overflow-y-auto"></div>

            <div class="flex flex-col sm:flex-row sm:flex-wrap sm:justify-end gap-3 border-t border-white/5 pt-4">
                <button type="button" id="promo-btn-vista-previa" class="{{ $claseBotonSecundario }} py-3 px-6">Vista previa de precios</button>
                <button type="submit" class="py-3 px-6 rounded-xl bg-primary text-on-primary font-bold shadow-lg shadow-primary/20 hover:brightness-110 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-black">Guardar</button>
                <button type="button" onclick="closeModals()" class="{{ $claseBotonSecundario }} py-3 px-6">Cancelar</button>
            </div>
        </form>
    </div>
@endpush

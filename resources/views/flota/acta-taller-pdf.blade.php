<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Acta de Taller {{ $acta->numero_acta }}</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 2cm 2cm 2cm 2cm; }
        body { margin: 0; font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111827; }

        .encabezado { margin-bottom: 12px; padding: 14px 18px; border: 1px solid #d1d5db; border-radius: 10px; background: #fff; }
        .encabezado-tabla { width: 100%; border-collapse: collapse; }
        .encabezado-tabla td { vertical-align: top; }
        .encabezado-derecha { width: 28%; text-align: right; }
        .encabezado h1 { margin: 0; font-size: 16px; font-weight: bold; color: #111827; }
        .numero-acta { margin-top: 3px; font-size: 10px; color: #6b7280; }
        .meta-acta { margin-top: 7px; font-size: 8px; color: #6b7280; }
        .badge { display: inline-block; padding: 5px 10px; border-radius: 999px; font-size: 8px; font-weight: bold; }
        .badge-finalizada { background: #15803d; color: #fff; }
        .badge-pendiente { background: #fef3c7; color: #92400e; }
        .badge-cancelada { background: #f3f4f6; color: #6b7280; }
        .centro { margin-top: 8px; font-size: 8px; font-weight: bold; color: #374151; }

        .seccion { margin-bottom: 12px; overflow: hidden; border: 1px solid #d1d5db; border-radius: 10px; background: #fff; }
        .seccion-titulo { padding: 10px 14px; border-bottom: 1px solid #d1d5db; color: #111827; font-size: 10px; font-weight: bold; }
        .seccion-contenido { padding: 8px 10px 10px; }
        .form-grid { width: 100%; border-collapse: separate; border-spacing: 5px 4px; table-layout: fixed; }
        .form-grid td { width: 25%; vertical-align: top; }
        .form-grid-three td { width: 33.333%; }
        .campo-label { margin-bottom: 4px; color: #374151; font-size: 8px; font-weight: 600; }
        .campo-valor { min-height: 27px; padding: 6px 8px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; color: #111827; font-size: 8.5px; font-weight: 400; white-space: pre-line; overflow-wrap: anywhere; }
        .campo-amplio { padding: 1px 5px 5px; }

        .novedad + .novedad { margin-top: 12px; padding-top: 12px; border-top: 1px solid #d1d5db; }
        .checklist { width: 100%; border-collapse: separate; border-spacing: 5px 4px; table-layout: fixed; }
        .checklist td { width: 33.333%; vertical-align: top; }
        .check-card { min-height: 56px; padding: 8px; border: 1px solid #d1d5db; border-radius: 7px; }
        .check-opciones { margin: 5px 0; }
        .opcion { display: inline-block; margin-right: 4px; padding: 3px 7px; border: 1px solid #d1d5db; border-radius: 5px; color: #6b7280; font-size: 7.5px; }
        .opcion-activa { border-color: #16a34a; background: #f0fdf4; color: #166534; font-weight: bold; }
        .detalle-label { margin: 5px 0 3px; color: #374151; font-size: 7.5px; font-weight: 600; }
        .vacio { padding: 12px; border: 1px dashed #d1d5db; border-radius: 7px; color: #6b7280; text-align: center; }
        .evidencias { margin-top: 8px; padding: 8px 5px 2px; border-top: 1px solid #e5e7eb; }
        .evidencias-titulo { margin: 0 0 5px; color: #374151; font-size: 8px; font-weight: 600; }
        .evidencia-item { display: inline-block; margin: 0 5px 4px 0; padding: 5px 8px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; font-size: 7.5px; }
        .evidencia-item a { color: #166534; text-decoration: none; }
        .evidencia-foto { display: inline-block; width: 145px; margin: 0 8px 8px 0; vertical-align: top; text-align: center; }
        .evidencia-foto img { max-width: 140px; max-height: 105px; border: 1px solid #d1d5db; border-radius: 5px; }
        .evidencia-foto-nombre { margin-top: 3px; color: #374151; font-size: 7px; overflow-wrap: anywhere; }
        .footer { margin-top: 10px; padding-top: 6px; border-top: 1px solid #d1d5db; color: #6b7280; font-size: 7.5px; }
        .footer-derecha { float: right; }

        .firma-seccion { margin-bottom: 12px; overflow: hidden; border: 1px solid #d1d5db; border-radius: 10px; background: #fff; }
        .firma-titulo { padding: 10px 14px; border-bottom: 1px solid #d1d5db; color: #111827; font-size: 10px; font-weight: bold; }
        .firma-celdas { width: 100%; border-collapse: collapse; }
        .firma-celda { width: 50%; vertical-align: top; padding: 14px 20px; text-align: center; }
        .firma-celda + .firma-celda { border-left: 1px solid #e5e7eb; }
        .firma-etiqueta { font-size: 8px; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 8px; }
        .firma-box { width: 100%; height: 100px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; }
        .firma-img { max-height: 100px; max-width: 100%; object-fit: contain; }
        .firma-nombre { margin-top: 6px; font-size: 9px; font-weight: 600; color: #111827; border-top: 1px solid #d1d5db; padding-top: 5px; }
    </style>
</head>

@php
    $estadoLabel = match ($acta->estado_acta) {
        'cerrada' => 'Finalizada',
        'cancelada' => 'Cancelada',
        default => 'Pendiente',
    };
    $estadoClase = match ($acta->estado_acta) {
        'cerrada' => 'badge-finalizada',
        'cancelada' => 'badge-cancelada',
        default => 'badge-pendiente',
    };
    $imgUri = function (?string $path): ?string {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $path || ! $disk->exists($path)) {
            return null;
        }

        $mime = $disk->mimeType($path);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/bmp'], true)) {
            return null;
        }

        return "data:{$mime};base64,".base64_encode($disk->get($path));
    };
    $firmaEntregaUri = $imgUri($acta->firma_entrega);
    $firmaRecibeUri = $imgUri($acta->firma_recibe);
    $evidenciasGenerales = $acta->evidencias->whereNull('novedad_id');
    $nombreColaborador = $acta->colaborador
        ? trim("{$acta->colaborador->nombres} {$acta->colaborador->apellidos}")
        : null;
    $valorTexto = fn ($value) => $value === null || $value === '' ? '—' : (is_bool($value) ? ($value ? 'Sí' : 'No') : $value);
@endphp

<body>
    <div class="encabezado">
        <table class="encabezado-tabla">
            <tr>
                <td>
                    <h1>ACTA DE MANTENIMIENTO</h1>
                    <div class="numero-acta">N.º {{ $acta->numero_acta }}</div>
                    <div class="meta-acta">Generado el {{ now()->format('d/m/Y H:i') }}</div>
                </td>
                <td class="encabezado-derecha">
                    <span class="badge {{ $estadoClase }}">{{ $estadoLabel }}</span>
                    <div class="centro">Centro del vehículo: {{ $centro }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="seccion">
        <div class="seccion-titulo">Encargado</div>
        <div class="seccion-contenido">
            @php
                $camposEncargado = [
                    ['Usuario que ingresa', $acta->nombre_entrega],
                    ['Identificación', $acta->identificacion_entrega],
                    ['Cargo', $acta->cargo_entrega],
                    ['Teléfono / Celular', $acta->telefono_entrega],
                ];
            @endphp
            <table class="form-grid">
                <tr>
                    @foreach ($camposEncargado as [$label, $value])
                        <td>
                            <div class="campo-label">{{ $label }}</div>
                            <div class="campo-valor">{{ $valorTexto($value) }}</div>
                        </td>
                    @endforeach
                </tr>
            </table>
        </div>
    </div>

    <div class="seccion">
        <div class="seccion-titulo">Información del acta</div>
        <div class="seccion-contenido">
            @php
                $camposActa = [
                    ['Quien reporta', $nombreColaborador],
                    ['Cargo del colaborador', $acta->colaborador?->cargo],
                    ['Placa', $acta->placa],
                    ['Fecha de ingreso', $acta->fecha_entrega?->format('d/m/Y')],
                    ['Hora de ingreso', $acta->hora_entrega?->format('H:i')],
                    ['Kilometraje entrada', $acta->kilometraje_entrada !== null ? number_format($acta->kilometraje_entrada).' km' : null],
                    ['Combustible (%)', $acta->combustible !== null ? $acta->combustible.'%' : null],
                    ['Fecha estimada solución', $acta->fecha_estimada_solucion?->format('d/m/Y H:i')],
                    ['Fecha de cierre', $acta->fecha_cierre?->format('d/m/Y H:i')],
                    ['Taller', $acta->taller],
                    ['Motivo de ingreso', $acta->motivo_ingreso],
                    ['Contacto del taller', $acta->contacto_taller],
                ];
            @endphp
            <table class="form-grid">
                @foreach (array_chunk($camposActa, 4) as $fila)
                    <tr>
                        @foreach ($fila as [$label, $value])
                            <td>
                                <div class="campo-label">{{ $label }}</div>
                                <div class="campo-valor">{{ $valorTexto($value) }}</div>
                            </td>
                        @endforeach
                        @for ($i = count($fila); $i < 4; $i++)
                            <td></td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        </div>
    </div>

    <div class="seccion">
        <div class="seccion-titulo">Novedades Reportadas</div>
        <div class="seccion-contenido">
            @forelse ($acta->novedades as $nov)
                <div class="novedad">
                    @php
                        $camposNovedad = [
                            ['Lugar de intervención', $nov->lugar_intervencion],
                            ['Tipo de mantenimiento', $nov->categoria],
                            ['Prioridad', $nov->prioridad ? ucfirst($nov->prioridad) : null],
                            ['Fecha de reporte', $nov->fecha_reporte?->format('d/m/Y')],
                            ['Fecha de solución', $nov->fecha_solucion?->format('d/m/Y')],
                            ['Responsable', $nov->responsable],
                        ];
                        $checklist = [
                            ['¿Se realizó sustitución de componentes?', $nov->sustitucion_componentes, $nov->sustitucion_componentes_detalle],
                            ['¿Se realizaron ajustes o calibraciones?', $nov->ajustes_calibraciones, $nov->ajustes_calibraciones_detalle],
                            ['¿Se realizó prueba de funcionamiento?', $nov->prueba_funcionamiento, $nov->prueba_funcionamiento_detalle],
                        ];
                    @endphp
                    <table class="form-grid form-grid-three">
                        @foreach (array_chunk($camposNovedad, 3) as $fila)
                            <tr>
                                @foreach ($fila as [$label, $value])
                                    <td>
                                        <div class="campo-label">{{ $label }}</div>
                                        <div class="campo-valor">{{ $valorTexto($value) }}</div>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                        <tr>
                            <td colspan="3" class="campo-amplio">
                                <div class="campo-label">Descripción de la novedad</div>
                                <div class="campo-valor">{{ $valorTexto($nov->descripcion) }}</div>
                            </td>
                        </tr>
                        <tr>
                            <td colspan="3" class="campo-amplio">
                                <div class="campo-label">Sistemas que requieren intervención</div>
                                <div class="campo-valor">{{ $valorTexto($nov->sistemas_requieren_intervencion) }}</div>
                            </td>
                        </tr>
                    </table>

                    <table class="checklist">
                        <tr>
                            @foreach ($checklist as [$label, $resultado, $detalle])
                                <td>
                                    <div class="check-card">
                                        <div class="campo-label">{{ $label }}</div>
                                        <div class="check-opciones">
                                            <span class="opcion {{ $resultado === true ? 'opcion-activa' : '' }}">Sí</span>
                                            <span class="opcion {{ $resultado === false ? 'opcion-activa' : '' }}">No</span>
                                        </div>
                                        @if ($resultado === true)
                                            <div class="detalle-label">Detalle</div>
                                            <div class="campo-valor">{{ $valorTexto($detalle) }}</div>
                                        @endif
                                    </div>
                                </td>
                            @endforeach
                        </tr>
                    </table>

                    <div class="campo-amplio">
                        <div class="campo-label">Qué se realizó</div>
                        <div class="campo-valor">{{ $valorTexto($nov->observacion_solucion) }}</div>
                    </div>

                    @if ($loop->first && $evidenciasGenerales->isNotEmpty())
                        <div class="evidencias">
                            <div class="evidencias-titulo">Fotos generales del acta</div>
                            @foreach ($evidenciasGenerales as $evidencia)
                                @php($foto = $imgUri($evidencia->path))
                                @if ($foto)
                                    <div class="evidencia-foto">
                                        <img src="{{ $foto }}" alt="{{ $evidencia->etiqueta ?: basename($evidencia->path) }}" />
                                        <div class="evidencia-foto-nombre">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</div>
                                    </div>
                                @else
                                    <span class="evidencia-item">
                                        <a href="{{ $evidencia->url }}">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</a>
                                    </span>
                                @endif
                            @endforeach
                        </div>
                    @endif

                    @if ($nov->evidencias->isNotEmpty())
                        <div class="evidencias">
                            <div class="evidencias-titulo">Evidencias de la novedad</div>
                            @foreach ($nov->evidencias as $evidencia)
                                @php($foto = $imgUri($evidencia->path))
                                @if ($foto)
                                    <div class="evidencia-foto">
                                        <img src="{{ $foto }}" alt="{{ $evidencia->etiqueta ?: basename($evidencia->path) }}" />
                                        <div class="evidencia-foto-nombre">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</div>
                                    </div>
                                @else
                                    <span class="evidencia-item">
                                        <a href="{{ $evidencia->url }}">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</a>
                                    </span>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <div class="vacio">Sin novedades registradas.</div>
                @if ($evidenciasGenerales->isNotEmpty())
                    <div class="evidencias">
                        <div class="evidencias-titulo">Fotos generales del acta</div>
                        @foreach ($evidenciasGenerales as $evidencia)
                            @php($foto = $imgUri($evidencia->path))
                            @if ($foto)
                                <div class="evidencia-foto">
                                    <img src="{{ $foto }}" alt="{{ $evidencia->etiqueta ?: basename($evidencia->path) }}" />
                                    <div class="evidencia-foto-nombre">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</div>
                                </div>
                            @else
                                <span class="evidencia-item">
                                    <a href="{{ $evidencia->url }}">{{ $evidencia->etiqueta ?: basename($evidencia->path) }}</a>
                                </span>
                            @endif
                        @endforeach
                    </div>
                @endif
            @endforelse
        </div>
    </div>

    <div class="firma-seccion">
        <div class="firma-titulo">Firmas</div>
        <table class="firma-celdas">
            <tr>
                <td class="firma-celda">
                    <div class="firma-etiqueta">Firma de quien entrega</div>
                    @if ($firmaEntregaUri)
                        <img src="{{ $firmaEntregaUri }}" alt="Firma entrega" class="firma-img" />
                    @else
                        <div class="firma-box"></div>
                    @endif
                    <div class="firma-nombre">{{ $valorTexto($acta->nombre_entrega) }}</div>
                </td>
                <td class="firma-celda">
                    <div class="firma-etiqueta">Firma de quien recibe</div>
                    @if ($firmaRecibeUri)
                        <img src="{{ $firmaRecibeUri }}" alt="Firma recibe" class="firma-img" />
                    @else
                        <div class="firma-box"></div>
                    @endif
                    <div class="firma-nombre">{{ $valorTexto($acta->nombre_recibe) }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="footer">
        <span>Acta N.º {{ $acta->numero_acta }} — {{ $acta->placa }}</span>
        <span class="footer-derecha">{{ now()->format('d/m/Y H:i') }}</span>
    </div>
</body>
</html>

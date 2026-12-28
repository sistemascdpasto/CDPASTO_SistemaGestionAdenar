import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Check, FileSpreadsheet, FileText, Plus, XCircle } from 'lucide-react';
import { useRef } from 'react';

const CATEGORIAS = [
    { v: 'Preventiva', l: 'Preventiva' },
    { v: 'Correctiva', l: 'Correctiva' },
    { v: 'Reparación', l: 'Reparación' },
    { v: 'Ajuste mecánico', l: 'Ajuste mecánico' },
];

const PRIORIDADES = [
    { v: 'media', l: 'Media' },
    { v: 'baja', l: 'Baja' },
    { v: 'alta', l: 'Alta' },
];

export interface NovedadEvidencia { file: File; preview: string; etiqueta: string }
export interface NovedadEvidenciaGuardada { id: number; url: string; etiqueta?: string; nombre?: string }

function esImagen(url: string): boolean {
    return /\.(jpe?g|png|gif|webp|bmp)(?:[?#].*)?$/i.test(url);
}

function IconoArchivo({ nombre }: { nombre: string }) {
    return nombre.toLowerCase().endsWith('.pdf')
        ? <FileText className="size-4 shrink-0 text-red-500" />
        : <FileSpreadsheet className="size-4 shrink-0 text-emerald-600" />;
}

export interface NovedadLocal {
    id?: number | null;
    titulo: string;
    descripcion: string;
    categoria: string;
    lugar_intervencion: string;
    sistemas_requieren_intervencion: string;
    prioridad: string;
    estado: string;
    responsable: string;
    fecha_reporte: string;
    fecha_solucion: string;
    observacion_solucion: string;
    sustitucion_componentes: boolean | null;
    sustitucion_componentes_detalle: string;
    ajustes_calibraciones: boolean | null;
    ajustes_calibraciones_detalle: string;
    prueba_funcionamiento: boolean | null;
    prueba_funcionamiento_detalle: string;
    evidencias: NovedadEvidencia[];
    /** Archivos ya guardados en una edición previa — solo lectura, no se pueden quitar desde aquí. */
    evidenciasGuardadas: NovedadEvidenciaGuardada[];
}

export type CampoNovedadTexto =
    | 'descripcion'
    | 'categoria'
    | 'lugar_intervencion'
    | 'sistemas_requieren_intervencion'
    | 'prioridad'
    | 'estado'
    | 'responsable'
    | 'fecha_reporte'
    | 'fecha_solucion'
    | 'sustitucion_componentes_detalle'
    | 'ajustes_calibraciones_detalle'
    | 'prueba_funcionamiento_detalle';

export type CampoNovedadBooleano =
    | 'sustitucion_componentes'
    | 'ajustes_calibraciones'
    | 'prueba_funcionamiento';

interface Props {
    novedades: NovedadLocal[];
    readOnly?: boolean;
    onActualizar: (i: number, campo: CampoNovedadTexto, valor: string) => void;
    onActualizarBooleano: (i: number, campo: CampoNovedadBooleano, valor: boolean) => void;
    onActualizarObservacion: (i: number, valor: string) => void;
    onAgregarEvidencia: (i: number, file: File) => void;
    onAgregarNovedad?: () => void;
    onQuitarEvidencia: (i: number, ei: number) => void;
    onVerEvidencia?: (url: string) => void;
    evidenciaGeneral?: React.ReactNode;
    errors: Record<string, string>;
}

function CheckOption({ name, value, selected, label, onSelect, disabled = false }: {
    name: string;
    value: string;
    selected: boolean;
    label: string;
    onSelect: () => void;
    disabled?: boolean;
}) {
    return (
        <label className={`inline-flex ${disabled ? 'cursor-default' : 'cursor-pointer'} items-center gap-1.5 rounded-md border px-2 py-1 text-[10px] font-medium transition-colors ${
            selected
                ? 'border-green-600 bg-green-50 text-green-800 dark:border-green-500 dark:bg-green-900/20 dark:text-green-300'
                : `border-border bg-background text-muted-foreground ${disabled ? '' : 'hover:border-green-400'}`
        }`}>
            <input
                type="radio"
                name={name}
                value={value}
                checked={selected}
                onChange={onSelect}
                disabled={disabled}
                className="peer sr-only"
            />
            <span className={`flex size-4 items-center justify-center rounded border peer-focus-visible:ring-2 peer-focus-visible:ring-green-500 peer-focus-visible:ring-offset-1 ${
                selected ? 'border-green-700 bg-green-700 text-white' : 'border-muted-foreground/50'
            }`}>
                {selected && <Check className="size-3" />}
            </span>
            {label}
        </label>
    );
}

export default function NovedadesEditor({
    novedades, readOnly = false, onActualizar, onActualizarBooleano, onActualizarObservacion,
    onAgregarEvidencia, onAgregarNovedad, onQuitarEvidencia, onVerEvidencia, evidenciaGeneral, errors,
}: Props) {
    const fileRefs = useRef<(HTMLInputElement | null)[]>([]);

    return (
        <div className="grid gap-4">
            {novedades.length === 0 && (
                <div className="rounded-lg border border-dashed border-sidebar-border/70 px-4 py-8 text-center text-xs text-muted-foreground dark:border-sidebar-border">
                    Sin novedades registradas.
                </div>
            )}

            {novedades.map((nov, i) => (
                <article key={nov.id ?? i} className="grid gap-4 border-b border-sidebar-border/70 pb-5 last:border-b-0 last:pb-0 dark:border-sidebar-border">
                    <h3 className="text-sm font-semibold text-foreground">Novedad {i + 1}</h3>
                    <div className="grid gap-4">
                        <div className="grid content-start gap-4">
                            {readOnly && (
                                <div className="grid gap-4 md:grid-cols-3">
                                    <label className="grid gap-1.5">
                                        <span className="text-xs font-semibold text-foreground">Fecha de reporte</span>
                                        <input
                                            value={nov.fecha_reporte || '—'}
                                            readOnly
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground"
                                        />
                                    </label>
                                    <label className="grid gap-1.5">
                                        <span className="text-xs font-semibold text-foreground">Fecha de solución</span>
                                        <input
                                            value={nov.fecha_solucion || '—'}
                                            readOnly
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground"
                                        />
                                    </label>
                                    <label className="grid gap-1.5">
                                        <span className="text-xs font-semibold text-foreground">Responsable</span>
                                        <input
                                            value={nov.responsable || '—'}
                                            readOnly
                                            className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground"
                                        />
                                    </label>
                                </div>
                            )}
                            <div className="grid gap-4 md:grid-cols-3">
                                <label className="grid gap-1.5">
                                    <span className="text-xs font-semibold text-foreground">Lugar de intervención</span>
                                    <input
                                        value={nov.lugar_intervencion}
                                        onChange={e => onActualizar(i, 'lugar_intervencion', e.target.value)}
                                        readOnly={readOnly}
                                        maxLength={150}
                                        placeholder="Taller Interno o nombre del taller..."
                                        className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                    />
                                </label>
                                <fieldset className="grid content-start gap-2">
                                    <legend className="mb-1">
                                        <Label className="text-xs font-semibold text-foreground">Tipo de mantenimiento</Label>
                                    </legend>
                                    <div className="mt-2 flex flex-wrap gap-1.5">
                                        {CATEGORIAS.map(option => (
                                            <CheckOption
                                                key={option.v}
                                                name={`categoria-${i}`}
                                                value={option.v}
                                                selected={nov.categoria === option.v}
                                                label={option.l}
                                                onSelect={() => onActualizar(i, 'categoria', option.v)}
                                                disabled={readOnly}
                                            />
                                        ))}
                                    </div>
                                    {nov.categoria && !CATEGORIAS.some(option => option.v === nov.categoria) && (
                                        <p className="text-[10px] text-muted-foreground">Categoría anterior: {nov.categoria}</p>
                                    )}
                                </fieldset>
                                <fieldset className="grid content-start gap-2">
                                    <legend className="mb-1">
                                        <Label className="text-xs font-semibold text-foreground">Prioridad</Label>
                                    </legend>
                                    <div className="mt-2 flex flex-wrap gap-1.5">
                                        {PRIORIDADES.map(option => (
                                            <CheckOption
                                                key={option.v}
                                                name={`prioridad-${i}`}
                                                value={option.v}
                                                selected={nov.prioridad === option.v}
                                                label={option.l}
                                                onSelect={() => onActualizar(i, 'prioridad', option.v)}
                                                disabled={readOnly}
                                            />
                                        ))}
                                    </div>
                                </fieldset>
                            </div>

                            <div className="grid gap-4 md:grid-cols-2">
                                <label className="grid gap-1.5">
                                    <span className="text-xs font-semibold text-foreground">Descripción de la novedad</span>
                                    <textarea
                                        value={nov.descripcion}
                                        onChange={e => onActualizar(i, 'descripcion', e.target.value)}
                                        readOnly={readOnly}
                                        rows={2}
                                        placeholder="Describe la novedad..."
                                        className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                    />
                                    {!readOnly && errors[`novedades.${i}.titulo`] && (
                                        <span className="text-[10px] text-red-500">{errors[`novedades.${i}.titulo`]}</span>
                                    )}
                                </label>

                                <label className="grid gap-1.5">
                                    <span className="text-xs font-semibold text-foreground">Sistemas que requieren intervención</span>
                                    <textarea
                                        value={nov.sistemas_requieren_intervencion}
                                        onChange={e => onActualizar(i, 'sistemas_requieren_intervencion', e.target.value)}
                                        readOnly={readOnly}
                                        rows={2}
                                        placeholder="Indica los sistemas..."
                                        className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                    />
                                </label>
                            </div>

                            <div className="grid gap-3 md:grid-cols-3">
                                {([
                                    ['sustitucion_componentes', 'sustitucion_componentes_detalle', '¿Se realizó sustitución de componentes?', 'Describe los componentes sustituidos...'],
                                    ['ajustes_calibraciones', 'ajustes_calibraciones_detalle', '¿Se realizaron ajustes o calibraciones?', 'Describe los ajustes o calibraciones...'],
                                    ['prueba_funcionamiento', 'prueba_funcionamiento_detalle', '¿Se realizó prueba de funcionamiento?', 'Describe el resultado de la prueba...'],
                                ] as const).map(([field, detail, label, placeholder]) => (
                                    <fieldset key={field} className="grid content-start gap-2 rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border">
                                        <legend className="px-1 text-[11px] font-medium text-foreground">{label}</legend>
                                        <div className="flex flex-wrap gap-1.5">
                                            <CheckOption
                                                name={`${field}-${i}`}
                                                value="si"
                                                selected={nov[field] === true}
                                                label="Sí"
                                                onSelect={() => onActualizarBooleano(i, field, true)}
                                                disabled={readOnly}
                                            />
                                            <CheckOption
                                                name={`${field}-${i}`}
                                                value="no"
                                                selected={nov[field] === false}
                                                label="No"
                                                onSelect={() => onActualizarBooleano(i, field, false)}
                                                disabled={readOnly}
                                            />
                                        </div>
                                        {nov[field] === true && (
                                            <label className="grid gap-1">
                                                <span className="text-[10px] font-medium text-foreground">Detalle <span className="text-red-500">*</span></span>
                                                <textarea
                                                    value={nov[detail]}
                                                    onChange={event => onActualizar(i, detail, event.target.value)}
                                                    readOnly={readOnly}
                                                    rows={2}
                                                    maxLength={2000}
                                                    required={!readOnly}
                                                    placeholder={placeholder}
                                                    className="w-full resize-y rounded-md border border-input bg-background px-2.5 py-2 text-xs text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                                />
                                                {!readOnly && errors[`novedades.${i}.${detail}`] && (
                                                    <span className="text-[10px] text-red-500">{errors[`novedades.${i}.${detail}`]}</span>
                                                )}
                                            </label>
                                        )}
                                    </fieldset>
                                ))}
                            </div>

                            <label className="grid gap-1.5">
                                <span className="text-xs font-semibold text-foreground">Qué se realizó</span>
                                <textarea
                                    value={nov.observacion_solucion}
                                    onChange={e => onActualizarObservacion(i, e.target.value)}
                                    readOnly={readOnly}
                                    rows={2}
                                    placeholder="Describe el trabajo realizado..."
                                    className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                />
                            </label>

                        </div>

                        <aside className="grid content-start gap-2 rounded-lg border border-sidebar-border/70 bg-muted/20 p-3 dark:border-sidebar-border">
                            <h4 className="text-xs font-semibold text-foreground">Evidencias</h4>
                            {nov.evidenciasGuardadas.length > 0 && (
                                <div className="flex flex-wrap gap-2">
                                    {nov.evidenciasGuardadas.map(ev => {
                                        const nombre = ev.nombre ?? ev.url.split('/').pop() ?? 'Archivo';
                                        return esImagen(ev.url) ? (
                                            <button key={ev.id} type="button" onClick={() => onVerEvidencia?.(ev.url)}>
                                                <img src={ev.url} alt={ev.etiqueta || nombre} className="size-16 rounded-md object-cover" />
                                            </button>
                                        ) : (
                                            <a key={ev.id} href={ev.url} target="_blank" rel="noopener noreferrer"
                                                className="flex max-w-full items-center gap-2 rounded-md border border-sidebar-border/70 bg-background px-2.5 py-2 text-xs text-foreground hover:bg-muted">
                                                <IconoArchivo nombre={nombre} />
                                                <span className="max-w-56 truncate" title={nombre}>{nombre}</span>
                                            </a>
                                        );
                                    })}
                                </div>
                            )}
                            {nov.evidencias.length > 0 && (
                                <div className="grid gap-2">
                                    {nov.evidencias.map((ev, ei) => (
                                        <div key={ei} className="flex items-center justify-between gap-2 rounded-md border border-sidebar-border/70 bg-background px-2.5 py-2">
                                            <a href={ev.preview} target="_blank" rel="noopener noreferrer" download={ev.file.name}
                                                className="flex min-w-0 items-center gap-2 text-xs text-foreground hover:underline">
                                                <IconoArchivo nombre={ev.file.name} />
                                                <span className="truncate" title={ev.file.name}>{ev.file.name}</span>
                                            </a>
                                            {!readOnly && (
                                                <button type="button" onClick={() => onQuitarEvidencia(i, ei)}
                                                    aria-label={`Quitar evidencia ${ei + 1}`}
                                                    className="flex size-5 shrink-0 items-center justify-center rounded-full bg-red-500 text-white">
                                                    <XCircle className="size-4" />
                                                </button>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                            {!readOnly && (
                                <>
                                    <input
                                        ref={el => { fileRefs.current[i] = el; }}
                                        type="file"
                                        accept=".pdf,.xls,.xlsx,application/pdf,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                        multiple
                                        className="hidden"
                                        onChange={e => {
                                            Array.from(e.target.files ?? []).forEach(file => onAgregarEvidencia(i, file));
                                            e.target.value = '';
                                        }}
                                    />
                                    <Button type="button" variant="outline" size="sm" onClick={() => fileRefs.current[i]?.click()}
                                        className="w-fit gap-1.5">
                                        <Plus className="size-4" /> Agregar PDF o Excel
                                    </Button>
                                    {Object.entries(errors)
                                        .filter(([key]) => key.startsWith(`evidencias_novedad.${i}.`))
                                        .map(([key, error]) => (
                                            <span key={key} className="text-[10px] text-red-500">{error}</span>
                                        ))}
                                </>
                            )}
                        </aside>
                    </div>
                </article>
            ))}

            {evidenciaGeneral}

            {!readOnly && onAgregarNovedad && (
                <Button type="button" variant="outline" size="sm" onClick={onAgregarNovedad} className="w-fit gap-1.5">
                    <Plus className="size-4" />
                    Agregar otra novedad
                </Button>
            )}
        </div>
    );
}

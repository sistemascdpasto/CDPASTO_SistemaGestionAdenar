import { Button } from '@/components/ui/button';
import { Check, Plus, Trash2, XCircle } from 'lucide-react';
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
export interface NovedadEvidenciaGuardada { id: number; url: string; etiqueta?: string }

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
    realizada: boolean;
    observacion_solucion: string;
    sustitucion_componentes: boolean | null;
    ajustes_calibraciones: boolean | null;
    prueba_funcionamiento: boolean | null;
    evidencias: NovedadEvidencia[];
    /** Fotos ya guardadas en una edición previa — solo lectura, no se pueden quitar desde aquí. */
    evidenciasGuardadas: NovedadEvidenciaGuardada[];
}

export type CampoNovedadTexto =
    | 'titulo'
    | 'descripcion'
    | 'categoria'
    | 'lugar_intervencion'
    | 'sistemas_requieren_intervencion'
    | 'prioridad'
    | 'estado'
    | 'responsable'
    | 'fecha_reporte'
    | 'fecha_solucion';

export type CampoNovedadBooleano =
    | 'sustitucion_componentes'
    | 'ajustes_calibraciones'
    | 'prueba_funcionamiento';

interface Props {
    novedades: NovedadLocal[];
    onAgregar: () => void;
    onQuitar: (i: number) => void;
    onActualizar: (i: number, campo: CampoNovedadTexto, valor: string) => void;
    onActualizarBooleano: (i: number, campo: CampoNovedadBooleano, valor: boolean) => void;
    onToggleRealizada: (i: number) => void;
    onActualizarObservacion: (i: number, valor: string) => void;
    onAgregarEvidencia: (i: number, file: File) => void;
    onQuitarEvidencia: (i: number, ei: number) => void;
    onVerEvidencia?: (url: string) => void;
    errors: Record<string, string>;
}

function CheckOption({ name, value, selected, label, onSelect }: {
    name: string;
    value: string;
    selected: boolean;
    label: string;
    onSelect: () => void;
}) {
    return (
        <label className={`inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2 py-1 text-[10px] font-medium transition-colors ${
            selected
                ? 'border-green-600 bg-green-50 text-green-800 dark:border-green-500 dark:bg-green-900/20 dark:text-green-300'
                : 'border-border bg-background text-muted-foreground hover:border-green-400'
        }`}>
            <input
                type="radio"
                name={name}
                value={value}
                checked={selected}
                onChange={onSelect}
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
    novedades, onAgregar, onQuitar, onActualizar, onActualizarBooleano,
    onToggleRealizada, onActualizarObservacion,
    onAgregarEvidencia, onQuitarEvidencia, onVerEvidencia, errors,
}: Props) {
    const fileRefs = useRef<(HTMLInputElement | null)[]>([]);

    return (
        <>
            <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
                <table className="w-full border-collapse text-sm">
                    <thead>
                        <tr className="bg-muted dark:bg-muted">
                            <th className="w-10 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-center text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">#</th>
                            <th className="border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Datos de intervención</th>
                            <th className="w-44 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Evidencias</th>
                            <th className="w-40 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Estado</th>
                            <th className="w-8 border-b border-sidebar-border/70 dark:border-sidebar-border" />
                        </tr>
                    </thead>
                    <tbody>
                        {novedades.length === 0 && (
                            <tr>
                                <td colSpan={5} className="py-8 text-center text-xs text-muted-foreground">
                                    Sin novedades. Presiona "+ Agregar novedad" para comenzar.
                                </td>
                            </tr>
                        )}
                        {novedades.map((nov, i) => (
                            <tr key={i} className="align-top hover:bg-muted/50 transition-colors [&:not(:last-child)]:border-b [&:not(:last-child)]:border-sidebar-border/70 dark:[&:not(:last-child)]:border-sidebar-border">

                                {/* # */}
                                <td className="border-r border-sidebar-border/70 px-3 py-3 text-center align-middle dark:border-sidebar-border">
                                    <span className="text-xs font-bold text-muted-foreground">{String(i + 1).padStart(2, '0')}</span>
                                </td>

                                {/* Novedad */}
                                <td className="min-w-[420px] border-r border-sidebar-border/70 px-3 py-3 dark:border-sidebar-border">
                                    <div className="grid gap-3">
                                        <div className="grid gap-3 sm:grid-cols-2">
                                            <fieldset className="grid gap-1.5">
                                                <legend className="text-[10px] font-semibold text-foreground">Tipo de mantenimiento</legend>
                                                <div className="flex flex-wrap gap-1.5">
                                                    {CATEGORIAS.map(option => (
                                                        <CheckOption
                                                            key={option.v}
                                                            name={`categoria-${i}`}
                                                            value={option.v}
                                                            selected={nov.categoria === option.v}
                                                            label={option.l}
                                                            onSelect={() => onActualizar(i, 'categoria', option.v)}
                                                        />
                                                    ))}
                                                </div>
                                                {nov.categoria && !CATEGORIAS.some(option => option.v === nov.categoria) && (
                                                    <p className="text-[10px] text-muted-foreground">Categoría anterior: {nov.categoria}</p>
                                                )}
                                            </fieldset>
                                            <fieldset className="grid gap-1.5">
                                                <legend className="text-[10px] font-semibold text-foreground">Prioridad</legend>
                                                <div className="flex flex-wrap gap-1.5">
                                                    {PRIORIDADES.map(option => (
                                                        <CheckOption
                                                            key={option.v}
                                                            name={`prioridad-${i}`}
                                                            value={option.v}
                                                            selected={nov.prioridad === option.v}
                                                            label={option.l}
                                                            onSelect={() => onActualizar(i, 'prioridad', option.v)}
                                                        />
                                                    ))}
                                                </div>
                                            </fieldset>
                                        </div>

                                        <label className="grid gap-1">
                                            <span className="text-[10px] font-semibold text-foreground">Novedad</span>
                                            <textarea
                                                value={nov.descripcion}
                                                onChange={e => {
                                                    onActualizar(i, 'descripcion', e.target.value);
                                                    onActualizar(i, 'titulo', e.target.value.slice(0, 200));
                                                }}
                                                rows={2}
                                                placeholder="Describe la novedad..."
                                                className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                            />
                                            {errors[`novedades.${i}.titulo`] && (
                                                <span className="text-[10px] text-red-500">{errors[`novedades.${i}.titulo`]}</span>
                                            )}
                                        </label>
                                        <label className="grid gap-1">
                                            <span className="text-[10px] font-semibold text-foreground">Lugar de intervención</span>
                                            <input
                                                value={nov.lugar_intervencion}
                                                onChange={e => onActualizar(i, 'lugar_intervencion', e.target.value)}
                                                maxLength={150}
                                                placeholder="Taller Interno o nombre del taller..."
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                            />
                                        </label>
                                        <label className="grid gap-1">
                                            <span className="text-[10px] font-semibold text-foreground">Sistemas que requieren intervención</span>
                                            <textarea
                                                value={nov.sistemas_requieren_intervencion}
                                                onChange={e => onActualizar(i, 'sistemas_requieren_intervencion', e.target.value)}
                                                rows={2}
                                                placeholder="Indica los sistemas..."
                                                className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-xs text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                            />
                                        </label>
                                        <label className="grid gap-1">
                                            <span className="text-[10px] font-semibold text-foreground">Qué se realizó</span>
                                            <textarea
                                                value={nov.observacion_solucion}
                                                onChange={e => onActualizarObservacion(i, e.target.value)}
                                                rows={2}
                                                placeholder="Describe el trabajo realizado..."
                                                className="w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-xs text-foreground placeholder:text-muted-foreground focus:outline-none focus:ring-1 focus:ring-ring"
                                            />
                                        </label>
                                        <div className="grid gap-2 sm:grid-cols-3">
                                            {([
                                                ['sustitucion_componentes', '¿Se realizó sustitución de componentes?'],
                                                ['ajustes_calibraciones', '¿Se realizaron ajustes o calibraciones?'],
                                                ['prueba_funcionamiento', '¿Se realizó prueba de funcionamiento?'],
                                            ] as const).map(([field, label]) => (
                                                <fieldset key={field} className="grid content-start gap-1.5 rounded-lg border border-sidebar-border/70 p-2 dark:border-sidebar-border">
                                                    <legend className="px-1 text-[10px] font-medium text-foreground">{label}</legend>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        <CheckOption
                                                            name={`${field}-${i}`}
                                                            value="si"
                                                            selected={nov[field] === true}
                                                            label="Sí"
                                                            onSelect={() => onActualizarBooleano(i, field, true)}
                                                        />
                                                        <CheckOption
                                                            name={`${field}-${i}`}
                                                            value="no"
                                                            selected={nov[field] === false}
                                                            label="No"
                                                            onSelect={() => onActualizarBooleano(i, field, false)}
                                                        />
                                                    </div>
                                                </fieldset>
                                            ))}
                                        </div>
                                    </div>
                                </td>

                                {/* Evidencias */}
                                <td className="border-r border-sidebar-border/70 px-3 py-3 dark:border-sidebar-border">
                                    {nov.evidenciasGuardadas.length > 0 && (
                                        <div className="mb-1.5 flex flex-wrap gap-1">
                                            {nov.evidenciasGuardadas.map((ev) => (
                                                <button key={ev.id} type="button" onClick={() => onVerEvidencia?.(ev.url)}>
                                                    <img src={ev.url} alt={ev.etiqueta || 'Evidencia'} className="h-10 w-10 rounded object-cover" />
                                                </button>
                                            ))}
                                        </div>
                                    )}
                                    {nov.evidencias.length > 0 && (
                                        <div className="mb-1.5 flex flex-wrap gap-1">
                                            {nov.evidencias.map((ev, ei) => (
                                                <div key={ei} className="relative">
                                                    <img src={ev.preview} alt={ev.etiqueta || `F${ei + 1}`}
                                                        className="h-10 w-10 rounded object-cover" />
                                                    <button type="button" onClick={() => onQuitarEvidencia(i, ei)}
                                                        className="absolute -right-1 -top-1 flex size-3.5 items-center justify-center rounded-full bg-red-500 text-white">
                                                        <XCircle className="size-3" />
                                                    </button>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                    <input
                                        ref={el => { fileRefs.current[i] = el; }}
                                        type="file" accept="image/*" multiple className="hidden"
                                        onChange={e => { Array.from(e.target.files ?? []).forEach(f => onAgregarEvidencia(i, f)); e.target.value = ''; }}
                                    />
                                    <button type="button" onClick={() => fileRefs.current[i]?.click()}
                                        className="flex items-center gap-1 text-[10px] text-muted-foreground hover:text-green-600 transition-colors">
                                        <Plus className="size-3" /> Agregar fotos
                                    </button>
                                </td>

                                {/* Realizada */}
                                <td className="border-r border-sidebar-border/70 px-3 py-3 align-middle dark:border-sidebar-border">
                                    <label className={`inline-flex cursor-pointer items-center gap-2 rounded-md border px-2.5 py-2 text-xs font-medium transition-all ${
                                            nov.realizada
                                                ? 'border-green-600 bg-green-50 text-green-800 dark:bg-green-900/20 dark:text-green-300'
                                                : 'border-border bg-transparent text-muted-foreground hover:border-green-400'
                                        }`}>
                                        <input type="checkbox" checked={nov.realizada}
                                            onChange={() => onToggleRealizada(i)} className="size-4 accent-green-700" />
                                        {nov.realizada ? 'Realizada' : 'Pendiente'}
                                    </label>
                                </td>

                                {/* Eliminar */}
                                <td className="px-2 py-3 align-middle">
                                    <button type="button" onClick={() => onQuitar(i)}
                                        className="text-muted-foreground/60 hover:text-red-500 transition-colors">
                                        <Trash2 className="size-4" />
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div className="mt-3">
                <Button type="button" variant="outline" size="sm" onClick={onAgregar} className="gap-1.5 border-dashed">
                    <Plus className="size-4" /> Agregar novedad
                </Button>
            </div>
        </>
    );
}

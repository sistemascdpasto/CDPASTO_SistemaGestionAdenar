import { CheckCircle2, FileSpreadsheet, FileText } from 'lucide-react';

function esImagenEvidencia(url: string): boolean {
    return /\.(jpe?g|png|gif|webp|bmp)(?:[?#].*)?$/i.test(url);
}

const BADGE_PRIORIDAD: Record<string, string> = {
    alta:  'bg-red-500 text-white',
    media: 'bg-amber-500 text-white',
    baja:  'bg-blue-500 text-white',
};

export interface NovedadRow {
    titulo: string;
    descripcion?: string | null;
    categoria?: string | null;
    lugar_intervencion?: string | null;
    sistemas_requieren_intervencion?: string | null;
    prioridad: string;
    fecha_reporte?: string | null;
    fecha_solucion?: string | null;
    observacion_solucion?: string | null;
    sustitucion_componentes?: boolean | null;
    sustitucion_componentes_detalle?: string | null;
    ajustes_calibraciones?: boolean | null;
    ajustes_calibraciones_detalle?: string | null;
    prueba_funcionamiento?: boolean | null;
    prueba_funcionamiento_detalle?: string | null;
    evidencias?: { id: number; url: string; etiqueta?: string; nombre?: string }[];
}

export default function NovedadesTabla({ novedades, onVerEvidencia }: { novedades: NovedadRow[]; onVerEvidencia?: (url: string) => void }) {
    return (
        <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
            <table className="w-full border-collapse text-sm">
                <thead>
                    <tr className="bg-muted/50">
                        <th className="w-10 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-center text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">#</th>
                        <th className="border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Novedad</th>
                        <th className="w-28 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Prioridad</th>
                        <th className="w-32 border-b border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Reporte</th>
                    </tr>
                </thead>
                <tbody>
                    {novedades.length === 0 ? (
                        <tr>
                            <td colSpan={4} className="px-3 py-6 text-center text-sm text-muted-foreground">
                                Sin novedades registradas.
                            </td>
                        </tr>
                    ) : novedades.map((nov, i) => (
                        <tr key={i} className="align-top [&:not(:last-child)]:border-b [&:not(:last-child)]:border-sidebar-border/70 dark:[&:not(:last-child)]:border-sidebar-border">

                            <td className="border-r border-sidebar-border/70 px-3 py-3 text-center align-middle dark:border-sidebar-border">
                                <span className="text-xs font-bold text-muted-foreground">{String(i + 1).padStart(2, '0')}</span>
                            </td>

                            <td className="border-r border-sidebar-border/70 px-3 py-3 dark:border-sidebar-border">
                                <p className="text-sm font-medium text-foreground">{nov.titulo}</p>
                                {nov.descripcion && nov.descripcion !== nov.titulo && (
                                    <p className="mt-0.5 text-[11px] text-muted-foreground">{nov.descripcion}</p>
                                )}
                                {nov.categoria && (
                                    <p className="mt-1 text-[10px] font-semibold text-green-700 dark:text-green-400">{nov.categoria}</p>
                                )}
                                {nov.lugar_intervencion && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">Lugar: {nov.lugar_intervencion}</p>
                                )}
                                {nov.sistemas_requieren_intervencion && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        <span className="font-semibold">Sistemas:</span> {nov.sistemas_requieren_intervencion}
                                    </p>
                                )}
                                {nov.observacion_solucion && (
                                    <p className="mt-1 text-[10px] text-muted-foreground">
                                        <span className="font-semibold">Qué se realizó:</span> {nov.observacion_solucion}
                                    </p>
                                )}
                                {(nov.sustitucion_componentes !== null && nov.sustitucion_componentes !== undefined
                                    || nov.ajustes_calibraciones !== null && nov.ajustes_calibraciones !== undefined
                                    || nov.prueba_funcionamiento !== null && nov.prueba_funcionamiento !== undefined) && (
                                    <div className="mt-1 flex flex-wrap gap-1">
                                        {nov.sustitucion_componentes !== null && nov.sustitucion_componentes !== undefined && (
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[9px] text-muted-foreground">
                                                Sustitución: {nov.sustitucion_componentes ? 'Sí' : 'No'}
                                                {nov.sustitucion_componentes && nov.sustitucion_componentes_detalle && ` — ${nov.sustitucion_componentes_detalle}`}
                                            </span>
                                        )}
                                        {nov.ajustes_calibraciones !== null && nov.ajustes_calibraciones !== undefined && (
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[9px] text-muted-foreground">
                                                Ajustes/calibración: {nov.ajustes_calibraciones ? 'Sí' : 'No'}
                                                {nov.ajustes_calibraciones && nov.ajustes_calibraciones_detalle && ` — ${nov.ajustes_calibraciones_detalle}`}
                                            </span>
                                        )}
                                        {nov.prueba_funcionamiento !== null && nov.prueba_funcionamiento !== undefined && (
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[9px] text-muted-foreground">
                                                Prueba: {nov.prueba_funcionamiento ? 'Sí' : 'No'}
                                                {nov.prueba_funcionamiento && nov.prueba_funcionamiento_detalle && ` — ${nov.prueba_funcionamiento_detalle}`}
                                            </span>
                                        )}
                                    </div>
                                )}
                                {nov.evidencias && nov.evidencias.length > 0 && (
                                    <div className="mt-1.5 flex flex-wrap gap-1">
                                        {nov.evidencias.map((ev) => {
                                            const nombre = ev.nombre ?? ev.url.split('/').pop() ?? 'Archivo';
                                            return esImagenEvidencia(ev.url) ? (
                                                <button key={ev.id} type="button" onClick={() => onVerEvidencia?.(ev.url)}>
                                                    <img src={ev.url} alt={ev.etiqueta || nombre} className="h-10 w-10 rounded object-cover" />
                                                </button>
                                            ) : (
                                                <a key={ev.id} href={ev.url} target="_blank" rel="noopener noreferrer"
                                                    className="inline-flex max-w-full items-center gap-1 rounded border border-sidebar-border/70 px-2 py-1 text-[10px] text-foreground hover:bg-muted">
                                                    {nombre.toLowerCase().endsWith('.pdf')
                                                        ? <FileText className="size-3.5 shrink-0 text-red-500" />
                                                        : <FileSpreadsheet className="size-3.5 shrink-0 text-emerald-600" />}
                                                    <span className="max-w-40 truncate" title={nombre}>{nombre}</span>
                                                </a>
                                            );
                                        })}
                                    </div>
                                )}
                            </td>

                            <td className="border-r border-sidebar-border/70 px-3 py-3 align-middle dark:border-sidebar-border">
                                <span className={`inline-flex rounded-full px-2 py-0.5 text-[9px] font-bold ${BADGE_PRIORIDAD[nov.prioridad] ?? 'bg-muted text-muted-foreground'}`}>
                                    {nov.prioridad?.toUpperCase()}
                                </span>
                            </td>

                            <td className="px-3 py-3 align-middle">
                                <span className="text-[11px] text-muted-foreground">{nov.fecha_reporte ?? '—'}</span>
                                {nov.fecha_solucion && (
                                    <p className="flex items-center gap-1 text-[11px] text-green-700 dark:text-green-400">
                                        <CheckCircle2 className="size-3 shrink-0" />
                                        {nov.fecha_solucion}
                                    </p>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

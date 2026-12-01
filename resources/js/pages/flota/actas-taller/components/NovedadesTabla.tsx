import { CheckCircle2 } from 'lucide-react';

const BADGE_PRIORIDAD: Record<string, string> = {
    alta:  'bg-red-500 text-white',
    media: 'bg-amber-500 text-white',
    baja:  'bg-blue-500 text-white',
};

const BADGE_ESTADO: Record<string, string> = {
    pendiente:   'bg-amber-100 text-amber-700',
    en_revision: 'bg-blue-100 text-blue-700',
    solucionado: 'bg-green-700 text-white',
};

const ESTADO_LABEL: Record<string, string> = {
    pendiente:   'Pendiente',
    en_revision: 'En revisión',
    solucionado: 'Solucionado',
};

export interface NovedadRow {
    titulo: string;
    descripcion?: string | null;
    categoria?: string | null;
    lugar_intervencion?: string | null;
    sistemas_requieren_intervencion?: string | null;
    prioridad: string;
    estado: string;
    fecha_reporte?: string | null;
    fecha_solucion?: string | null;
    observacion_solucion?: string | null;
    sustitucion_componentes?: boolean | null;
    ajustes_calibraciones?: boolean | null;
    prueba_funcionamiento?: boolean | null;
    evidencias?: { id: number; url: string; etiqueta?: string }[];
}

export default function NovedadesTabla({ novedades, onVerEvidencia }: { novedades: NovedadRow[]; onVerEvidencia?: (url: string) => void }) {
    if (!novedades.length) return null;

    return (
        <div className="overflow-x-auto rounded-xl border border-sidebar-border/70 dark:border-sidebar-border">
            <table className="w-full border-collapse text-sm">
                <thead>
                    <tr className="bg-muted/50">
                        <th className="w-10 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-center text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">#</th>
                        <th className="border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Novedad</th>
                        <th className="w-28 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Prioridad</th>
                        <th className="w-32 border-b border-r border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Estado</th>
                        <th className="w-32 border-b border-sidebar-border/70 px-3 py-2.5 text-left text-[11px] font-semibold text-green-700 dark:border-sidebar-border dark:text-green-400">Reporte</th>
                    </tr>
                </thead>
                <tbody>
                    {novedades.map((nov, i) => (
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
                                            </span>
                                        )}
                                        {nov.ajustes_calibraciones !== null && nov.ajustes_calibraciones !== undefined && (
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[9px] text-muted-foreground">
                                                Ajustes/calibración: {nov.ajustes_calibraciones ? 'Sí' : 'No'}
                                            </span>
                                        )}
                                        {nov.prueba_funcionamiento !== null && nov.prueba_funcionamiento !== undefined && (
                                            <span className="rounded bg-muted px-1.5 py-0.5 text-[9px] text-muted-foreground">
                                                Prueba: {nov.prueba_funcionamiento ? 'Sí' : 'No'}
                                            </span>
                                        )}
                                    </div>
                                )}
                                {nov.evidencias && nov.evidencias.length > 0 && (
                                    <div className="mt-1.5 flex flex-wrap gap-1">
                                        {nov.evidencias.map((ev) => (
                                            <button key={ev.id} type="button" onClick={() => onVerEvidencia?.(ev.url)}>
                                                <img src={ev.url} alt={ev.etiqueta || 'Evidencia'} className="h-10 w-10 rounded object-cover" />
                                            </button>
                                        ))}
                                    </div>
                                )}
                            </td>

                            <td className="border-r border-sidebar-border/70 px-3 py-3 align-middle dark:border-sidebar-border">
                                <span className={`inline-flex rounded-full px-2 py-0.5 text-[9px] font-bold ${BADGE_PRIORIDAD[nov.prioridad] ?? 'bg-muted text-muted-foreground'}`}>
                                    {nov.prioridad?.toUpperCase()}
                                </span>
                            </td>

                            <td className="border-r border-sidebar-border/70 px-3 py-3 align-middle dark:border-sidebar-border">
                                <span className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[9px] font-semibold ${BADGE_ESTADO[nov.estado] ?? 'bg-muted text-muted-foreground'}`}>
                                    {nov.estado === 'solucionado' && <CheckCircle2 className="size-2.5" />}
                                    {ESTADO_LABEL[nov.estado] ?? nov.estado}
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

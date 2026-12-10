import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    CalendarDays,
    CheckCircle2,
    ClipboardCheck,
    ImageIcon,
    Truck,
    User,
    Users,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface CincoSItem {
    ok: boolean;
    observacion: string | null;
    label: string;
    descripcion: string;
}

interface CincoS {
    seiri: CincoSItem;
    seiton: CincoSItem;
    seiso: CincoSItem;
    seiketsu: CincoSItem;
    shitsuke: CincoSItem;
}

interface Tripulante {
    nombres: string;
    cedula: string;
    cargo: string;
}

interface InspeccionDetalle {
    id: number;
    placa: string;
    fecha: string;
    centro: string;
    colaborador_nombres: string;
    colaborador_cedula: string | null;
    cinco_s: CincoS;
    puntaje: number;
    porcentaje: number;
    observaciones_generales: string | null;
    evidencias: string[];
    tripulantes: Tripulante[];
    created_at: string | null;
}

interface Props {
    inspeccion: InspeccionDetalle;
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
    { title: 'Detalle', href: '#' },
];

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

function PuntajeColor(puntaje: number): string {
    if (puntaje >= 5) return 'text-green-600 dark:text-green-400';
    if (puntaje >= 3) return 'text-amber-600 dark:text-amber-400';
    return 'text-red-600 dark:text-red-400';
}

function BgPuntaje(puntaje: number): string {
    if (puntaje >= 5) return 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-900/20';
    if (puntaje >= 3) return 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-900/20';
    return 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-900/20';
}

function DotColor(puntaje: number): string {
    if (puntaje >= 5) return 'bg-green-500';
    if (puntaje >= 3) return 'bg-amber-500';
    return 'bg-red-500';
}

// ─── Componente ítem 5S ────────────────────────────────────────────────────────

function FilaS({ item }: { item: CincoSItem }) {
    return (
        <div
            className={`rounded-lg border p-4 ${
                item.ok
                    ? 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-900/20'
                    : 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-900/20'
            }`}
        >
            <div className="flex items-start gap-3">
                <div
                    className={`mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full ${
                        item.ok
                            ? 'bg-green-500 text-white dark:bg-green-600'
                            : 'bg-red-500 text-white dark:bg-red-600'
                    }`}
                >
                    {item.ok ? (
                        <CheckCircle2 className="h-3.5 w-3.5" />
                    ) : (
                        <XCircle className="h-3.5 w-3.5" />
                    )}
                </div>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-sm font-semibold text-foreground">{item.label}</p>
                        <span
                            className={`text-[10px] font-semibold uppercase tracking-wide ${
                                item.ok ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'
                            }`}
                        >
                            {item.ok ? 'Cumple' : 'No cumple'}
                        </span>
                    </div>
                    <p className="mt-0.5 text-xs text-muted-foreground">{item.descripcion}</p>
                    {!item.ok && item.observacion && (
                        <div className="mt-2 rounded-md border border-red-200 bg-white px-3 py-2 text-xs text-foreground dark:border-red-800 dark:bg-red-950/30">
                            <span className="font-medium text-red-700 dark:text-red-400">Hallazgo: </span>
                            {item.observacion}
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}

// ─── Lightbox sencillo ─────────────────────────────────────────────────────────

function Lightbox({ src, onClose }: { src: string; onClose: () => void }) {
    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4"
            onClick={onClose}
        >
            <img
                src={src}
                alt="Evidencia"
                className="max-h-[90vh] max-w-full rounded-lg object-contain"
                onClick={(e) => e.stopPropagation()}
            />
        </div>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sShow({ inspeccion }: Props) {
    const [lightboxSrc, setLightboxSrc] = useState<string | null>(null);

    const cincoSKeys = ['seiri', 'seiton', 'seiso', 'seiketsu', 'shitsuke'] as const;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Inspección 5S — ${inspeccion.placa} ${formatFecha(inspeccion.fecha)}`} />

            {lightboxSrc && <Lightbox src={lightboxSrc} onClose={() => setLightboxSrc(null)} />}

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Encabezado */}
                <div className="flex flex-wrap items-center gap-3">
                    <button
                        onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha: inspeccion.fecha }))}
                        className="flex h-8 w-8 items-center justify-center rounded-lg border border-sidebar-border/70 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    >
                        <ArrowLeft className="h-4 w-4" />
                    </button>
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-semibold text-foreground">
                            <ClipboardCheck className="h-5 w-5 text-primary" />
                            Inspección 5S completada
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Registrada el {inspeccion.created_at ?? '—'}
                        </p>
                    </div>
                </div>

                {/* Resumen */}
                <div className={`rounded-xl border p-5 ${BgPuntaje(inspeccion.puntaje)}`}>
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        {/* Vehículo */}
                        <div className="flex items-center gap-3">
                            <div className="flex h-11 w-11 items-center justify-center rounded-full bg-white/60 dark:bg-black/20">
                                <Truck className="h-5 w-5 text-foreground/70" />
                            </div>
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-mono text-lg font-semibold tracking-wide">{inspeccion.placa}</span>
                                    <Badge variant="outline" className="text-[10px] px-1.5 bg-white/50 dark:bg-black/20">
                                        {inspeccion.centro}
                                    </Badge>
                                </div>
                                <div className="flex items-center gap-1.5 text-xs text-muted-foreground">
                                    <CalendarDays className="h-3 w-3" />
                                    <span>{formatFecha(inspeccion.fecha)}</span>
                                </div>
                            </div>
                        </div>

                        {/* Puntaje */}
                        <div className="text-right">
                            <p className={`text-3xl font-bold ${PuntajeColor(inspeccion.puntaje)}`}>
                                {inspeccion.puntaje}/5
                            </p>
                            <p className="text-sm font-medium text-muted-foreground">{inspeccion.porcentaje}% de cumplimiento</p>
                            <div className="mt-1.5 flex justify-end gap-1.5">
                                {[1, 2, 3, 4, 5].map((n) => (
                                    <div
                                        key={n}
                                        className={`h-2.5 w-2.5 rounded-full ${n <= inspeccion.puntaje ? DotColor(inspeccion.puntaje) : 'bg-muted'}`}
                                    />
                                ))}
                            </div>
                        </div>
                    </div>
                </div>

                <div className="grid gap-5 lg:grid-cols-3">
                    {/* Columna principal — criterios 5S */}
                    <div className="space-y-5 lg:col-span-2">
                        <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                            <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                                <p className="text-sm font-semibold text-foreground">Criterios 5S</p>
                            </div>
                            <div className="space-y-3 p-5">
                                {cincoSKeys.map((key) => (
                                    <FilaS key={key} item={inspeccion.cinco_s[key]} />
                                ))}
                            </div>
                        </div>

                        {/* Observaciones generales */}
                        {inspeccion.observaciones_generales && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                                <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                                    <p className="text-sm font-semibold text-foreground">Observaciones generales</p>
                                </div>
                                <p className="px-5 py-4 text-sm text-foreground whitespace-pre-wrap">
                                    {inspeccion.observaciones_generales}
                                </p>
                            </div>
                        )}

                        {/* Evidencias */}
                        {inspeccion.evidencias.length > 0 && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                                <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                                    <p className="text-sm font-semibold text-foreground flex items-center gap-2">
                                        <ImageIcon className="h-4 w-4 text-muted-foreground" />
                                        Evidencias fotográficas ({inspeccion.evidencias.length})
                                    </p>
                                </div>
                                <div className="grid grid-cols-2 gap-2 p-5 sm:grid-cols-3">
                                    {inspeccion.evidencias.map((url, i) => (
                                        <button
                                            key={i}
                                            type="button"
                                            onClick={() => setLightboxSrc(url)}
                                            className="aspect-square overflow-hidden rounded-lg border border-sidebar-border/70 transition-opacity hover:opacity-80"
                                        >
                                            <img
                                                src={url}
                                                alt={`Evidencia ${i + 1}`}
                                                className="h-full w-full object-cover"
                                            />
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Columna lateral — quién y quiénes */}
                    <div className="space-y-5">
                        {/* Realizó la inspección */}
                        <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                            <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                                <p className="text-sm font-semibold text-foreground flex items-center gap-1.5">
                                    <User className="h-4 w-4 text-muted-foreground" />
                                    Realizó la inspección
                                </p>
                            </div>
                            <div className="px-5 py-4">
                                <p className="text-sm font-medium text-foreground">{inspeccion.colaborador_nombres}</p>
                                {inspeccion.colaborador_cedula && (
                                    <p className="mt-0.5 font-mono text-xs text-muted-foreground">
                                        CC {inspeccion.colaborador_cedula}
                                    </p>
                                )}
                            </div>
                        </div>

                        {/* Tripulación del vehículo */}
                        {inspeccion.tripulantes.length > 0 && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                                <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                                    <p className="text-sm font-semibold text-foreground flex items-center gap-1.5">
                                        <Users className="h-4 w-4 text-muted-foreground" />
                                        Tripulación
                                    </p>
                                </div>
                                <ul className="divide-y divide-sidebar-border/40 dark:divide-sidebar-border/30">
                                    {inspeccion.tripulantes.map((t, i) => (
                                        <li key={i} className="px-5 py-3">
                                            <p className="text-sm font-medium text-foreground">{t.nombres}</p>
                                            <div className="flex items-center gap-2 mt-0.5">
                                                {t.cargo && (
                                                    <span className="text-xs text-muted-foreground">{t.cargo}</span>
                                                )}
                                                {t.cedula && (
                                                    <span className="ml-auto font-mono text-[11px] text-muted-foreground">
                                                        {t.cedula}
                                                    </span>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {/* Acciones */}
                        <div className="flex flex-col gap-2">
                            <Link
                                href={route('flota.inspecciones-5s.index', { fecha: inspeccion.fecha })}
                                className="inline-flex items-center justify-center gap-2 rounded-lg border border-sidebar-border/70 px-4 py-2.5 text-sm font-medium text-foreground transition-colors hover:bg-muted"
                            >
                                <ArrowLeft className="h-4 w-4" />
                                Volver a mis vehículos
                            </Link>
                            <Link
                                href={route('flota.inspecciones-5s.historial')}
                                className="inline-flex items-center justify-center gap-2 rounded-lg border border-sidebar-border/70 px-4 py-2.5 text-sm font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            >
                                Ver historial completo
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}

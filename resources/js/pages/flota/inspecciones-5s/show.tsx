import { Badge } from '@/components/ui/badge';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, CalendarDays, CheckCircle2, ClipboardCheck, FileSpreadsheet, ImageIcon, Truck, User, Users, XCircle } from 'lucide-react';
import { useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface CincoSItem {
    ok: boolean;
    accion_correctiva: string | null;
    etapa: string;
    descripcion: string;
}

interface CincoS {
    s1_c1: CincoSItem;
    s1_c2: CincoSItem;
    s2_c1: CincoSItem;
    s2_c2: CincoSItem;
    s3_c1: CincoSItem;
    s3_c2: CincoSItem;
    s3_c3: CincoSItem;
    s4_c1: CincoSItem;
    s4_c2: CincoSItem;
    s5_c1: CincoSItem;
    s5_c2: CincoSItem;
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
    responsable_nombre: string;
    cinco_s: CincoS;
    puntaje: number;
    porcentaje: number;
    observaciones_generales: string | null;
    kilometraje_actual: number | null;
    firma_conductor_url: string | null;
    nombre_firma_conductor: string | null;
    firma_flota_url: string | null;
    nombre_firma_flota: string | null;
    evidencias: string[];
    tripulantes: Tripulante[];
    created_at: string | null;
}

interface Props {
    inspeccion: InspeccionDetalle;
    puede_editar: boolean;
    puede_ver_historial: boolean;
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
    if (puntaje >= 10) return 'text-green-600 dark:text-green-400';
    if (puntaje >= 7) return 'text-amber-600 dark:text-amber-400';
    return 'text-red-600 dark:text-red-400';
}

function BgPuntaje(puntaje: number): string {
    if (puntaje >= 10) return 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-900/20';
    if (puntaje >= 7) return 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-900/20';
    return 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-900/20';
}

function DotColor(puntaje: number): string {
    if (puntaje >= 10) return 'bg-green-500';
    if (puntaje >= 7) return 'bg-amber-500';
    return 'bg-red-500';
}

// ─── Componente ítem 5S ────────────────────────────────────────────────────────

function FilaS({ item, numero }: { item: CincoSItem; numero: number }) {
    return (
        <TableRow>
            <TableCell className="text-center tabular-nums">{numero}</TableCell>
            <TableCell className="font-semibold">{item.etapa}</TableCell>
            <TableCell className="text-muted-foreground min-w-72 text-sm">{item.descripcion}</TableCell>
            <TableCell>
                <span
                    className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${
                        item.ok
                            ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                            : 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
                    }`}
                >
                    {item.ok ? <CheckCircle2 className="h-3.5 w-3.5" /> : <XCircle className="h-3.5 w-3.5" />}
                    {item.ok ? 'Sí' : 'No'}
                </span>
            </TableCell>
            <TableCell className="min-w-60 text-sm whitespace-pre-wrap">{!item.ok ? item.accion_correctiva || '—' : 'No requiere acción'}</TableCell>
        </TableRow>
    );
}

// ─── Lightbox sencillo ─────────────────────────────────────────────────────────

function Lightbox({ src, onClose }: { src: string; onClose: () => void }) {
    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" onClick={onClose}>
            <img src={src} alt="Evidencia" className="max-h-[90vh] max-w-full rounded-lg object-contain" onClick={(e) => e.stopPropagation()} />
        </div>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sShow({ inspeccion, puede_editar, puede_ver_historial }: Props) {
    const [lightboxSrc, setLightboxSrc] = useState<string | null>(null);

    const cincoSKeys = ['s1_c1', 's1_c2', 's2_c1', 's2_c2', 's3_c1', 's3_c2', 's3_c3', 's4_c1', 's4_c2', 's5_c1', 's5_c2'] as const;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Inspección 5S — ${inspeccion.placa} ${formatFecha(inspeccion.fecha)}`} />

            {lightboxSrc && <Lightbox src={lightboxSrc} onClose={() => setLightboxSrc(null)} />}

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="page-title-card brand-green-gradient flex flex-wrap items-center gap-3 rounded-xl border-0 text-white shadow-sm">
                    <button
                        type="button"
                        aria-label="Volver a inspecciones"
                        onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha: inspeccion.fecha }))}
                        className="flex h-8 w-8 items-center justify-center rounded-lg border border-white/35 text-white transition-colors hover:bg-white/10"
                    >
                        <ArrowLeft className="h-4 w-4" />
                    </button>
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-semibold text-white">
                            <ClipboardCheck className="h-5 w-5 text-white" />
                            Inspección 5S completada
                        </h1>
                        <p className="text-xs text-white/85">Registrada el {inspeccion.created_at ?? '—'}</p>
                    </div>
                    <a
                        href={route('flota.inspecciones-5s.exportar-excel', inspeccion.id)}
                        className="brand-green-gradient ml-auto inline-flex items-center gap-1.5 rounded-md border border-white/35 px-3 py-1.5 text-xs font-medium text-white transition hover:brightness-110"
                    >
                        <FileSpreadsheet className="h-3.5 w-3.5" />
                        Descargar Excel
                    </a>
                </div>

                {/* Resumen */}
                <div className={`rounded-xl border p-5 ${BgPuntaje(inspeccion.puntaje)}`}>
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        {/* Vehículo */}
                        <div className="flex items-center gap-3">
                            <div className="flex h-11 w-11 items-center justify-center rounded-full bg-white/60 dark:bg-black/20">
                                <Truck className="text-foreground/70 h-5 w-5" />
                            </div>
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-mono text-lg font-semibold tracking-wide">{inspeccion.placa}</span>
                                    <Badge variant="outline" className="bg-white/50 px-1.5 text-[10px] dark:bg-black/20">
                                        {inspeccion.centro}
                                    </Badge>
                                </div>
                                <div className="text-muted-foreground flex items-center gap-1.5 text-xs">
                                    <CalendarDays className="h-3 w-3" />
                                    <span>{formatFecha(inspeccion.fecha)}</span>
                                </div>
                                <p className="text-muted-foreground mt-1 text-xs">
                                    Kilometraje: <span className="text-foreground font-medium">{inspeccion.kilometraje_actual ?? '—'} km</span>
                                </p>
                            </div>
                        </div>

                        {/* Puntaje */}
                        <div className="text-right">
                            <p className={`text-3xl font-bold ${PuntajeColor(inspeccion.puntaje)}`}>{inspeccion.puntaje}/11</p>
                            <p className="text-muted-foreground text-sm font-medium">{inspeccion.porcentaje}% de cumplimiento</p>
                            <div className="mt-1.5 flex justify-end gap-1.5">
                                {Array.from({ length: 11 }, (_, i) => i + 1).map((n) => (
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
                        <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                            <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                <p className="text-foreground text-sm font-semibold">Criterios 5S</p>
                            </div>
                            <div className="overflow-x-auto">
                                <Table className="min-w-[900px]">
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className="w-14 text-center">N.º</TableHead>
                                            <TableHead className="w-44">Etapa 5S</TableHead>
                                            <TableHead>Criterio de inspección</TableHead>
                                            <TableHead className="w-32">Resultado</TableHead>
                                            <TableHead className="min-w-60">Acción correctiva</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {cincoSKeys.map((key, index) => (
                                            <FilaS key={key} item={inspeccion.cinco_s[key]} numero={index + 1} />
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        </div>

                        {/* Observaciones generales */}
                        {inspeccion.observaciones_generales && (
                            <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                                <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                    <p className="text-foreground text-sm font-semibold">Observaciones generales</p>
                                </div>
                                <p className="text-foreground px-5 py-4 text-sm whitespace-pre-wrap">{inspeccion.observaciones_generales}</p>
                            </div>
                        )}

                        {/* Evidencias */}
                        {inspeccion.evidencias.length > 0 && (
                            <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                                <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                    <p className="text-foreground flex items-center gap-2 text-sm font-semibold">
                                        <ImageIcon className="text-muted-foreground h-4 w-4" />
                                        Evidencias fotográficas ({inspeccion.evidencias.length})
                                    </p>
                                </div>
                                <div className="grid grid-cols-2 gap-2 p-5 sm:grid-cols-3">
                                    {inspeccion.evidencias.map((url, i) => (
                                        <button
                                            key={i}
                                            type="button"
                                            onClick={() => setLightboxSrc(url)}
                                            className="border-sidebar-border/70 aspect-square overflow-hidden rounded-lg border transition-opacity hover:opacity-80"
                                        >
                                            <img src={url} alt={`Evidencia ${i + 1}`} className="h-full w-full object-cover" />
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Firmas */}
                        <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                            <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                <p className="text-foreground text-sm font-semibold">Firmas</p>
                            </div>
                            <div className="grid gap-6 p-5 md:grid-cols-2">
                                {[
                                    {
                                        titulo: 'Firma del conductor',
                                        firma: inspeccion.firma_conductor_url,
                                        nombre: inspeccion.nombre_firma_conductor,
                                    },
                                    {
                                        titulo: 'Firma de revisado por Flota',
                                        firma: inspeccion.firma_flota_url,
                                        nombre: inspeccion.nombre_firma_flota,
                                    },
                                ].map((item) => (
                                    <div key={item.titulo} className="grid content-start gap-3">
                                        <p className="text-foreground text-sm font-medium">{item.titulo}</p>
                                        {item.firma ? (
                                            <img
                                                src={item.firma}
                                                alt={item.titulo}
                                                className="border-input h-[150px] w-full rounded-md border bg-white object-contain"
                                            />
                                        ) : (
                                            <div className="border-input bg-muted/30 text-muted-foreground flex h-[150px] items-center justify-center rounded-md border border-dashed text-sm">
                                                Sin firma registrada
                                            </div>
                                        )}
                                        <p className="text-foreground text-center text-sm font-semibold">{item.nombre || '—'}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>

                    {/* Columna lateral — quién y quiénes */}
                    <div className="space-y-5">
                        {/* Realizó la inspección */}
                        <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                            <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                <p className="text-foreground flex items-center gap-1.5 text-sm font-semibold">
                                    <User className="text-muted-foreground h-4 w-4" />
                                    Realizó la inspección
                                </p>
                            </div>
                            <div className="px-5 py-4">
                                <p className="text-foreground text-sm font-medium">{inspeccion.responsable_nombre}</p>
                                {inspeccion.colaborador_cedula && (
                                    <p className="text-muted-foreground mt-0.5 font-mono text-xs">CC {inspeccion.colaborador_cedula}</p>
                                )}
                            </div>
                        </div>

                        {/* Tripulación del vehículo */}
                        {inspeccion.tripulantes.length > 0 && (
                            <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                                <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                                    <p className="text-foreground flex items-center gap-1.5 text-sm font-semibold">
                                        <Users className="text-muted-foreground h-4 w-4" />
                                        Tripulación
                                    </p>
                                </div>
                                <ul className="divide-sidebar-border/40 dark:divide-sidebar-border/30 divide-y">
                                    {inspeccion.tripulantes.map((t, i) => (
                                        <li key={i} className="px-5 py-3">
                                            <p className="text-foreground text-sm font-medium">{t.nombres}</p>
                                            <div className="mt-0.5 flex items-center gap-2">
                                                {t.cargo && <span className="text-muted-foreground text-xs">{t.cargo}</span>}
                                                {t.cedula && <span className="text-muted-foreground ml-auto font-mono text-[11px]">{t.cedula}</span>}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {/* Acciones */}
                        <div className="flex flex-col gap-2">
                            {puede_editar && (
                                <Link
                                    href={route('flota.inspecciones-5s.edit', inspeccion.id)}
                                    className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium transition-colors"
                                >
                                    Editar inspección
                                </Link>
                            )}
                            <Link
                                href={route('flota.inspecciones-5s.index', { fecha: inspeccion.fecha })}
                                className="border-sidebar-border/70 text-foreground hover:bg-muted inline-flex items-center justify-center gap-2 rounded-lg border px-4 py-2.5 text-sm font-medium transition-colors"
                            >
                                <ArrowLeft className="h-4 w-4" />
                                Volver a mis vehículos
                            </Link>
                            {puede_ver_historial && (
                                <Link
                                    href={route('flota.inspecciones-5s.historial')}
                                    className="border-sidebar-border/70 text-muted-foreground hover:bg-muted hover:text-foreground inline-flex items-center justify-center gap-2 rounded-lg border px-4 py-2.5 text-sm font-medium transition-colors"
                                >
                                    Ver historial completo
                                </Link>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}

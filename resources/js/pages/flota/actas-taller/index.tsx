import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { BarChart3, AlertCircle, CheckCircle2, ClipboardList, Eye, FileSpreadsheet, FileText, Pencil, Plus, Trash2, X, XCircle } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { useEffect, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Actas de Taller', href: '/modules/flota/actas-taller' },
];

// ─── Types ────────────────────────────────────────────────────────────────────

interface ActaResumen {
    id: number;
    numero_acta: string;
    placa: string;
    taller: string | null;
    fecha_entrega: string | null;
    fecha_cierre: string | null;
    estado_acta: string;
    estado_label: string;
    estado_color: string;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface Paginator {
    data: ActaResumen[];
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
}

type Centro = 'UD' | 'UC';

interface Props {
    actas: Paginator;
    vehiculos: string[];
    filters: { placa?: string; estado?: string; desde?: string; hasta?: string; centro: Centro };
}

// ─── Helpers ─────────────────────────────────────────────────────────────────

const ESTADO_COLOR: Record<string, string> = {
    en_taller: 'text-red-600 font-semibold',
    cerrada:   'text-foreground font-semibold',
    cancelada: 'text-muted-foreground',
};

function BadgeEstado({ estado, label }: { estado: string; label: string }) {
    return (
        <span className={`text-[11px] ${ESTADO_COLOR[estado] ?? 'text-muted-foreground'}`}>
            {label}
        </span>
    );
}

// ─── Página ───────────────────────────────────────────────────────────────────

export default function ActasTallerIndex({ actas, vehiculos, filters }: Props) {
    const [placa,  setPlaca]  = useState(filters.placa  ?? '');
    const [estado, setEstado] = useState(filters.estado ?? '');
    const [desde,  setDesde]  = useState(filters.desde  ?? '');
    const [hasta,  setHasta]  = useState(filters.hasta  ?? '');
    const [confirmId, setConfirmId] = useState<number | null>(null);

    // Flash de éxito tras crear o eliminar
    const { props } = usePage<{ flash?: { status?: string }; status?: string }>();
    const flashStatus = props.flash?.status ?? props.status ?? null;
    const [successMsg, setSuccessMsg] = useState<string | null>(null);
    useEffect(() => {
        if (flashStatus) setSuccessMsg(flashStatus);
    }, [flashStatus]);

    const aplicar = (overrides: Partial<typeof filters> = {}) => {
        router.get(route('flota.actas-taller.index'), {
            placa:  overrides.placa  ?? placa,
            estado: overrides.estado ?? estado,
            desde:  overrides.desde  ?? desde,
            hasta:  overrides.hasta  ?? hasta,
            centro: filters.centro,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };

    const limpiar = () => {
        setPlaca(''); setEstado(''); setDesde(''); setHasta('');
        router.get(route('flota.actas-taller.index'), { centro: filters.centro }, { preserveState: false });
    };

    const hayFiltros = placa || estado || desde || hasta;

    const exportUrl = (ruta: string) =>
        route(ruta, { placa, estado, desde, hasta, centro: filters.centro });

    const cambiarCentro = (centro: Centro) => {
        setPlaca('');
        router.get(route('flota.actas-taller.index'), {
            estado,
            desde,
            hasta,
            centro,
        }, { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Actas de Taller" />
            <div className="flex flex-col gap-5 px-4 pb-10 sm:px-6">

                {/* Banner éxito */}
                {successMsg && (
                    <div className="flex items-center gap-3 rounded-2xl border border-green-200 bg-green-50 px-5 py-3 dark:border-green-800/40 dark:bg-green-900/10">
                        <CheckCircle2 className="size-5 shrink-0 text-green-700" />
                        <p className="flex-1 text-sm font-semibold text-green-800 dark:text-green-300">{successMsg}</p>
                        <button type="button" onClick={() => setSuccessMsg(null)}
                            className="text-green-400 hover:text-green-600 transition-colors">
                            <XCircle className="size-4" />
                        </button>
                    </div>
                )}

                {/* Título */}
                <div className="flex flex-wrap items-start justify-between gap-3 shared-card page-title-card px-8 py-6">
                    <div>
                        <h1 className="text-2xl font-bold text-foreground sm:text-3xl">
                            Actas de Entrega a Taller
                        </h1>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Gestión de mantenimiento de vehículos · {actas.total} actas registradas
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <Link href={route('flota.actas-taller.dashboard', { centro: filters.centro })}>
                                <BarChart3 className="size-4" /> Dashboard
                            </Link>
                        </Button>
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <a href={exportUrl('flota.actas-taller.exportar-excel')}>
                                <FileSpreadsheet className="size-4" /> Excel
                            </a>
                        </Button>
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <a href={exportUrl('flota.actas-taller.exportar-pdf')}>
                                <FileText className="size-4" /> PDF lista
                            </a>
                        </Button>
                        <Button size="sm" asChild className="gap-1.5 bg-green-700 hover:bg-green-800 text-white">
                            <Link href={route('flota.actas-taller.create', { centro: filters.centro })}>
                                <Plus className="size-4" /> Nueva Acta
                            </Link>
                        </Button>
                    </div>
                </div>

                <div className="flex items-center gap-1 self-start rounded-lg border border-sidebar-border/70 bg-muted p-1 dark:border-sidebar-border">
                    {(['UD', 'UC'] as Centro[]).map((centro) => (
                        <button
                            key={centro}
                            type="button"
                            onClick={() => cambiarCentro(centro)}
                            className={`rounded-md px-4 py-1.5 text-sm font-medium transition-colors ${
                                filters.centro === centro
                                    ? 'bg-background text-foreground shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            {centro}
                        </button>
                    ))}
                </div>

                {/* Filtros */}
                <div className="rounded-2xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border p-4 shared-card">
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Placa</Label>
                            <select value={placa} onChange={e => { setPlaca(e.target.value); aplicar({ placa: e.target.value }); }}
                                className="h-8 rounded-lg border border-sidebar-border/70 dark:border-sidebar-border bg-card px-2 text-xs text-foreground focus:outline-none focus:ring-1 focus:ring-ring">
                                <option value="">Todas las placas</option>
                                {vehiculos.map(v => <option key={v} value={v}>{v}</option>)}
                            </select>
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Estado</Label>
                            <select value={estado} onChange={e => { setEstado(e.target.value); aplicar({ estado: e.target.value }); }}
                                className="h-8 rounded-lg border border-sidebar-border/70 dark:border-sidebar-border bg-card px-2 text-xs text-foreground focus:outline-none focus:ring-1 focus:ring-ring">
                                <option value="">Todos los estados</option>
                                <option value="en_taller">Pendiente</option>
                                <option value="cerrada">Finalizada</option>
                            </select>
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Desde</Label>
                            <Input type="date" value={desde} className="h-8 text-xs"
                                onChange={e => { setDesde(e.target.value); aplicar({ desde: e.target.value }); }} />
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Hasta</Label>
                            <Input type="date" value={hasta} className="h-8 text-xs"
                                onChange={e => { setHasta(e.target.value); aplicar({ hasta: e.target.value }); }} />
                        </div>
                    </div>
                    {hayFiltros && (
                        <div className="mt-2 flex justify-end">
                            <Button variant="ghost" size="sm" onClick={limpiar} className="h-7 text-xs text-muted-foreground gap-1">
                                <X className="size-3" /> Limpiar filtros
                            </Button>
                        </div>
                    )}
                </div>

                {/* Tabla */}
                <div className="rounded-2xl border border-emerald-200/80 dark:border-emerald-800/80 bg-card shadow-sm overflow-hidden shared-card">

                    {/* Encabezado estilo eventos-tripulacion */}
                    <div
                        className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-4 py-3 border-b border-emerald-200/80 dark:border-emerald-800/80"
                        style={{ background: 'linear-gradient(135deg, rgba(16,185,129,0.12) 0%, rgba(5,150,105,0.18) 100%)', backdropFilter: 'blur(8px)' }}
                    >
                        <div className="flex items-center gap-2">
                            <AlertCircle className="h-8 w-10 text-emerald-800 dark:text-emerald-300 shrink-0" />
                            <span className="text-sm font-extrabold text-emerald-950 dark:text-white tracking-wide">
                                Actas de taller
                            </span>
                            {actas.from !== null && (
                                <Badge className="ml-2 text-[10px] sm:text-xs whitespace-nowrap bg-emerald-500/20 text-emerald-900 dark:text-emerald-100 border border-emerald-400/40">
                                    {actas.from}–{actas.to} / {actas.total}
                                </Badge>
                            )}
                        </div>
                    </div>

                    <div className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow className="bg-muted dark:bg-muted">
                                    <TableHead className="text-[11px] font-semibold text-foreground w-10 text-center">#</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Nº Acta</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Placa</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Taller</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Fecha de ingreso</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Fecha de finalización</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground">Estado</TableHead>
                                    <TableHead className="text-[11px] font-semibold text-foreground text-right">Acciones</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {actas.data.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={8} className="py-10 text-center text-sm text-muted-foreground">
                                            <ClipboardList className="mx-auto mb-2 size-6 text-muted-foreground/60" />
                                            No hay actas registradas
                                        </TableCell>
                                    </TableRow>
                                )}
                                {actas.data.map((acta, idx) => (
                                    <TableRow key={acta.id} className="hover:bg-muted/50 transition-colors">
                                        <TableCell className="text-xs text-center text-foreground tabular-nums">
                                            {(actas.from ?? 1) + idx}
                                        </TableCell>
                                        <TableCell className="text-xs font-mono font-bold text-foreground">
                                            {acta.numero_acta}
                                        </TableCell>
                                        <TableCell className="text-xs font-mono font-semibold text-foreground">
                                            {acta.placa}
                                        </TableCell>
                                        <TableCell className="text-xs text-foreground max-w-[120px] truncate">
                                            {acta.taller ?? '—'}
                                        </TableCell>
                                        <TableCell className="text-xs text-foreground whitespace-nowrap">
                                            {acta.fecha_entrega ?? '—'}
                                        </TableCell>
                                        <TableCell className="text-xs text-foreground whitespace-nowrap">
                                            {acta.fecha_cierre ?? '—'}
                                        </TableCell>
                                        <TableCell>
                                            <BadgeEstado estado={acta.estado_acta} label={acta.estado_label} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <div className="flex items-center justify-end gap-1">
                                                {['en_taller', 'cerrada'].includes(acta.estado_acta) && (
                                                    <Button variant="ghost" size="sm" asChild className="h-7 w-7 p-0">
                                                        <Link href={route('flota.actas-taller.show', { actasTaller: acta.id, editar: true })}>
                                                            <Pencil className="size-4 text-green-600 hover:text-green-700 transition-colors" />
                                                        </Link>
                                                    </Button>
                                                )}
                                                <Button variant="ghost" size="sm" asChild className="h-7 w-7 p-0">
                                                    <Link href={route('flota.actas-taller.show', acta.id)}>
                                                        <Eye className="size-4 text-muted-foreground hover:text-muted-foreground/70" />
                                                    </Link>
                                                </Button>
                                                <Button variant="ghost" size="sm" asChild className="h-7 w-7 p-0">
                                                    <a href={route('flota.actas-taller.exportar-acta-pdf', acta.id)} aria-label={`Descargar PDF ${acta.numero_acta}`}>
                                                        <FileText className="size-4 text-muted-foreground hover:text-green-700" />
                                                    </a>
                                                </Button>
                                                <Button variant="ghost" size="sm" asChild className="h-7 w-7 p-0">
                                                    <a href={route('flota.actas-taller.exportar-acta-excel', acta.id)} aria-label={`Descargar Excel ${acta.numero_acta}`}>
                                                        <FileSpreadsheet className="size-4 text-green-600 hover:text-green-700" />
                                                    </a>
                                                </Button>
                                                {confirmId === acta.id ? (
                                                    <span className="flex items-center gap-1">
                                                        <button
                                                            type="button"
                                                            onClick={() => router.delete(route('flota.actas-taller.destroy', acta.id))}
                                                            className="rounded px-1.5 py-0.5 text-[10px] font-semibold bg-red-600 text-white hover:bg-red-700 transition-colors">
                                                            Confirmar
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => setConfirmId(null)}
                                                            className="text-muted-foreground hover:text-foreground transition-colors">
                                                            <X className="size-3.5" />
                                                        </button>
                                                    </span>
                                                ) : (
                                                    <Button variant="ghost" size="sm" className="h-7 w-7 p-0"
                                                        onClick={() => setConfirmId(acta.id)}>
                                                        <Trash2 className="size-4 text-red-500 hover:text-red-600 transition-colors" />
                                                    </Button>
                                                )}
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>

                    {/* Paginación con números de página */}
                    {actas.last_page > 1 && (
                        <div className="flex flex-col sm:flex-row items-center justify-between gap-2 border-t border-emerald-200/60 dark:border-emerald-800/60 px-4 py-3">
                            <p className="text-[11px] text-muted-foreground">
                                Página {actas.current_page} de {actas.last_page} · {actas.total} actas
                            </p>
                            <div className="flex flex-wrap gap-1">
                                {actas.links.map((link, i) => {
                                    const label = link.label.replace('&laquo;', '‹').replace('&raquo;', '›');
                                    return (
                                        <button
                                            key={i}
                                            disabled={!link.url}
                                            onClick={() => link.url && router.get(link.url, {}, { preserveScroll: true })}
                                            className={`h-7 min-w-[28px] rounded-md px-2 text-xs font-medium transition-colors ${
                                                link.active
                                                    ? 'bg-emerald-600 text-white shadow-sm'
                                                    : link.url
                                                        ? 'text-foreground hover:bg-muted border border-border'
                                                        : 'text-muted-foreground/50 cursor-not-allowed'
                                            }`}
                                        >
                                            <span dangerouslySetInnerHTML={{ __html: label }} />
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}

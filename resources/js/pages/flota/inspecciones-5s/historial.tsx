import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ClipboardCheck, Eye, Filter, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface InspeccionResumen {
    id: number;
    placa: string;
    fecha: string;
    centro: string;
    colaborador_nombres: string;
    puntaje: number;
    porcentaje: number;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface Paginator {
    data: InspeccionResumen[];
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
}

interface Filters {
    fechaDesde: string;
    fechaHasta: string;
    placa: string;
    centro: string;
}

interface Props {
    inspecciones: Paginator;
    filters: Filters;
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
    { title: 'Historial', href: '#' },
];

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

function PuntajeBadge({ puntaje, porcentaje }: { puntaje: number; porcentaje: number }) {
    const color =
        puntaje >= 5
            ? 'bg-green-100 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400 dark:border-green-800'
            : puntaje >= 3
              ? 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800'
              : 'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/20 dark:text-red-400 dark:border-red-800';

    return (
        <Badge variant="outline" className={`text-[11px] font-semibold ${color}`}>
            {puntaje}/5 · {porcentaje}%
        </Badge>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sHistorial({ inspecciones, filters }: Props) {
    const [fechaDesde, setFechaDesde] = useState(filters.fechaDesde ?? '');
    const [fechaHasta, setFechaHasta] = useState(filters.fechaHasta ?? '');
    const [placa, setPlaca] = useState(filters.placa ?? '');
    const [centro, setCentro] = useState(filters.centro ?? '');

    const isFirstRender = useRef(true);

    const applyFilters = (overrides: Partial<Filters> = {}) => {
        router.get(
            route('flota.inspecciones-5s.historial'),
            {
                fecha_desde: overrides.fechaDesde ?? fechaDesde,
                fecha_hasta: overrides.fechaHasta ?? fechaHasta,
                placa: overrides.placa ?? placa,
                centro: overrides.centro ?? centro,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    // No disparar en la primera carga
    useEffect(() => {
        if (isFirstRender.current) { isFirstRender.current = false; return; }
        const timeout = setTimeout(() => applyFilters(), 400);
        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fechaDesde, fechaHasta, placa, centro]);

    const handleClear = () => {
        setFechaDesde('');
        setFechaHasta('');
        setPlaca('');
        setCentro('');
        router.get(route('flota.inspecciones-5s.historial'), {}, { preserveState: false });
    };

    const hasFilters = Boolean(fechaDesde || fechaHasta || placa || centro);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Historial Inspecciones 5S" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Encabezado */}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-semibold text-foreground">
                            <ClipboardCheck className="h-5 w-5 text-primary" />
                            Historial de Inspecciones 5S
                        </h1>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            {inspecciones.total} registro{inspecciones.total !== 1 ? 's' : ''} encontrado{inspecciones.total !== 1 ? 's' : ''}
                        </p>
                    </div>
                    <Link
                        href={route('flota.inspecciones-5s.index')}
                        className="inline-flex items-center gap-1.5 text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        Ver mis vehículos
                    </Link>
                </div>

                {/* Filtros */}
                <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border">
                    <div className="flex items-center gap-2 border-b border-sidebar-border/70 px-5 py-3 dark:border-sidebar-border">
                        <Filter className="h-4 w-4 text-muted-foreground" />
                        <span className="text-sm font-medium text-foreground">Filtros</span>
                        {hasFilters && (
                            <button
                                onClick={handleClear}
                                className="ml-auto flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar
                            </button>
                        )}
                    </div>
                    <div className="grid grid-cols-2 gap-4 p-5 sm:grid-cols-4">
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Desde</Label>
                            <Input
                                type="date"
                                value={fechaDesde}
                                onChange={(e) => setFechaDesde(e.target.value)}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Hasta</Label>
                            <Input
                                type="date"
                                value={fechaHasta}
                                onChange={(e) => setFechaHasta(e.target.value)}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Placa</Label>
                            <Input
                                placeholder="ABC123"
                                value={placa}
                                onChange={(e) => setPlaca(e.target.value.toUpperCase())}
                                className="h-9 text-sm font-mono"
                                maxLength={8}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Centro</Label>
                            <div className="flex gap-1.5">
                                {['', 'UC', 'UD'].map((c) => (
                                    <button
                                        key={c}
                                        type="button"
                                        onClick={() => setCentro(c)}
                                        className={`flex-1 rounded-lg border px-2 py-1.5 text-xs font-medium transition-colors ${
                                            centro === c
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-input bg-background text-muted-foreground hover:border-primary/50 hover:text-foreground'
                                        }`}
                                    >
                                        {c === '' ? 'Todos' : c}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>

                {/* Tabla */}
                {inspecciones.data.length === 0 ? (
                    <div className="flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-sidebar-border/70 py-14 text-center dark:border-sidebar-border">
                        <ClipboardCheck className="h-10 w-10 text-muted-foreground/40" />
                        <div>
                            <p className="font-medium text-foreground">Sin resultados</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                No hay inspecciones que coincidan con los filtros seleccionados.
                            </p>
                        </div>
                    </div>
                ) : (
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="text-xs">Fecha</TableHead>
                                    <TableHead className="text-xs">Vehículo</TableHead>
                                    <TableHead className="text-xs">Centro</TableHead>
                                    <TableHead className="text-xs">Colaborador</TableHead>
                                    <TableHead className="text-xs text-center">Puntaje</TableHead>
                                    <TableHead className="w-16" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {inspecciones.data.map((insp) => (
                                    <TableRow key={insp.id} className="text-sm">
                                        <TableCell className="text-muted-foreground tabular-nums">
                                            {formatFecha(insp.fecha)}
                                        </TableCell>
                                        <TableCell className="font-mono font-semibold tracking-wide">
                                            {insp.placa}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant="outline" className="text-[10px] px-1.5 py-0">
                                                {insp.centro}
                                            </Badge>
                                        </TableCell>
                                        <TableCell>{insp.colaborador_nombres}</TableCell>
                                        <TableCell className="text-center">
                                            <PuntajeBadge puntaje={insp.puntaje} porcentaje={insp.porcentaje} />
                                        </TableCell>
                                        <TableCell>
                                            <Link
                                                href={route('flota.inspecciones-5s.show', insp.id)}
                                                className="flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                title="Ver detalle"
                                            >
                                                <Eye className="h-4 w-4" />
                                            </Link>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {/* Paginación */}
                {inspecciones.last_page > 1 && (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-xs text-muted-foreground">
                            Mostrando {inspecciones.from ?? 0}–{inspecciones.to ?? 0} de {inspecciones.total}
                        </p>
                        <div className="flex items-center gap-1">
                            {inspecciones.links.map((link, i) => {
                                const isFirst = i === 0;
                                const isLast = i === inspecciones.links.length - 1;
                                if (!link.url && !link.active) return null;

                                return (
                                    <button
                                        key={i}
                                        disabled={!link.url || link.active}
                                        onClick={() => link.url && router.visit(link.url, { preserveState: true })}
                                        className={`flex h-8 min-w-8 items-center justify-center rounded-lg border px-2 text-xs transition-colors ${
                                            link.active
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'border-input bg-background text-muted-foreground hover:border-primary/50 hover:text-foreground disabled:pointer-events-none disabled:opacity-40'
                                        }`}
                                        dangerouslySetInnerHTML={
                                            isFirst
                                                ? undefined
                                                : isLast
                                                  ? undefined
                                                  : { __html: link.label }
                                        }
                                    >
                                        {isFirst ? <ChevronLeft className="h-3.5 w-3.5" /> : isLast ? <ChevronRight className="h-3.5 w-3.5" /> : undefined}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

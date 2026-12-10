import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ClipboardCheck, Eye, Filter, Pencil, Search, Trash2, X } from 'lucide-react';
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
    colaborador: string;
}

interface Resumen {
    realizadas: number;
    faltantes: number;
}

interface Props {
    inspecciones: Paginator;
    resumen: Resumen;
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
        puntaje >= 10
            ? 'bg-green-100 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400 dark:border-green-800'
            : puntaje >= 7
              ? 'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800'
              : 'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/20 dark:text-red-400 dark:border-red-800';

    return (
        <Badge variant="outline" className={`text-[11px] font-semibold ${color}`}>
            {puntaje}/11 · {porcentaje}%
        </Badge>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sHistorial({ inspecciones, resumen, filters }: Props) {
    const { props } = usePage<{ flash?: { success?: string; error?: string } }>();
    const [fechaDesde, setFechaDesde] = useState(filters.fechaDesde ?? '');
    const [fechaHasta, setFechaHasta] = useState(filters.fechaHasta ?? '');
    const [placa, setPlaca] = useState(filters.placa ?? '');
    const [centro, setCentro] = useState(filters.centro ?? '');
    const [colaborador, setColaborador] = useState(filters.colaborador ?? '');
    const [inspeccionAEliminar, setInspeccionAEliminar] = useState<InspeccionResumen | null>(null);

    const isFirstRender = useRef(true);

    const applyFilters = (overrides: Partial<Filters> = {}) => {
        router.get(
            route('flota.inspecciones-5s.historial'),
            {
                fecha_desde: overrides.fechaDesde ?? fechaDesde,
                fecha_hasta: overrides.fechaHasta ?? fechaHasta,
                placa: overrides.placa ?? placa,
                centro: overrides.centro ?? centro,
                colaborador: overrides.colaborador ?? colaborador,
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
    }, [fechaDesde, fechaHasta, placa, centro, colaborador]);

    const handleClear = () => {
        setFechaDesde('');
        setFechaHasta('');
        setPlaca('');
        setCentro('');
        setColaborador('');
        router.get(route('flota.inspecciones-5s.historial'), {}, { preserveState: false });
    };

    const handleEliminar = () => {
        if (!inspeccionAEliminar) return;

        router.delete(route('flota.inspecciones-5s.destroy', inspeccionAEliminar.id), {
            preserveScroll: true,
            onSuccess: () => setInspeccionAEliminar(null),
        });
    };

    const hasFilters = Boolean(fechaDesde || fechaHasta || placa || centro || colaborador);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Historial Inspecciones 5S" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <Card className="page-title-card">
                    <CardHeader className="p-0">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex items-center gap-3">
                                <div
                                    className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                    style={{ background: 'var(--brand-green-gradient)' }}
                                >
                                    <ClipboardCheck className="h-7 w-7 text-white" />
                                </div>
                                <div>
                                    <h1 className="text-2xl font-bold tracking-tight text-foreground sm:text-3xl">
                                        Historial de Inspecciones 5S
                                    </h1>
                                    <p className="mt-1 text-xs text-black dark:text-white">
                                        {resumen.realizadas} inspecciones realizadas · {resumen.faltantes} faltantes
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-center">
                                <div className="flex gap-1.5">
                                    {['', 'UC', 'UD'].map((codigoCentro) => (
                                        <button
                                            key={codigoCentro || 'todos'}
                                            type="button"
                                            onClick={() => setCentro(codigoCentro)}
                                            aria-pressed={centro === codigoCentro}
                                            className={`flex-1 rounded-lg border px-2 py-1.5 text-xs font-medium transition-colors ${
                                                centro === codigoCentro
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-input bg-background text-muted-foreground hover:border-primary/50 hover:text-foreground'
                                            }`}
                                        >
                                            {codigoCentro || 'Todos'}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </CardHeader>
                </Card>

                {props.flash?.success && (
                    <div className="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300">
                        {props.flash.success}
                    </div>
                )}
                {props.flash?.error && (
                    <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300">
                        {props.flash.error}
                    </div>
                )}

                {/* Filtros */}
                <Card className="px-6 py-5">
                    <CardHeader className="flex-row items-center justify-between p-0 pb-3">
                        <span className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {hasFilters && (
                            <button
                                onClick={handleClear}
                                className="inline-flex items-center gap-1 text-xs font-medium text-red-600 transition-colors hover:text-red-700 hover:underline dark:text-red-400"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar filtros
                            </button>
                        )}
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-3 p-0 sm:grid-cols-2 lg:grid-cols-4">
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
                            <Label htmlFor="filtro-colaborador" className="text-xs">
                                Colaborador
                            </Label>
                            <div className="relative">
                                <Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
                                <Input
                                    id="filtro-colaborador"
                                    placeholder="Nombre o número de cédula..."
                                    value={colaborador}
                                    onChange={(event) => setColaborador(event.target.value)}
                                    className="h-9 pl-9 text-sm"
                                    maxLength={100}
                                />
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <Card className="shared-table-card">
                    <CardHeader className="shared-table-toolbar flex-row">
                        <div className="shared-table-heading">
                            <ClipboardCheck className="shared-table-title-icon h-4 w-4" />
                            <span className="shared-table-title">Inspecciones registradas</span>
                        </div>
                        <span className="rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-900 dark:text-emerald-100 sm:text-xs">
                            {inspecciones.total} registro{inspecciones.total !== 1 ? 's' : ''}
                        </span>
                    </CardHeader>
                    <CardContent className="p-0">
                        {inspecciones.data.length === 0 ? (
                            <div className="flex flex-col items-center justify-center gap-3 py-14 text-center">
                                <ClipboardCheck className="h-10 w-10 text-muted-foreground/40" />
                                <div>
                                    <p className="font-medium text-foreground">Sin resultados</p>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        No hay inspecciones que coincidan con los filtros seleccionados.
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow className="bg-muted">
                                            <TableHead className="text-xs">Fecha</TableHead>
                                            <TableHead className="text-xs">Vehículo</TableHead>
                                            <TableHead className="text-xs">Centro</TableHead>
                                            <TableHead className="text-xs">Colaborador</TableHead>
                                            <TableHead className="text-center text-xs">Puntaje</TableHead>
                                            <TableHead className="w-28 text-center text-xs">Acciones</TableHead>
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
                                                    <Badge variant="outline" className="px-1.5 py-0 text-[10px]">
                                                        {insp.centro}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>{insp.colaborador_nombres}</TableCell>
                                                <TableCell className="text-center">
                                                    <PuntajeBadge puntaje={insp.puntaje} porcentaje={insp.porcentaje} />
                                                </TableCell>
                                                <TableCell>
                                                    <div className="flex items-center justify-center gap-1">
                                                        <Link
                                                            href={route('flota.inspecciones-5s.show', insp.id)}
                                                            className="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                            title="Ver detalle"
                                                            aria-label={`Ver inspección ${insp.placa}`}
                                                        >
                                                            <Eye className="h-4 w-4" />
                                                        </Link>
                                                        <Link
                                                            href={route('flota.inspecciones-5s.edit', insp.id)}
                                                            className="flex h-8 w-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                                            title="Editar inspección"
                                                            aria-label={`Editar inspección ${insp.placa}`}
                                                        >
                                                            <Pencil className="h-4 w-4" />
                                                        </Link>
                                                        <button
                                                            type="button"
                                                            onClick={() => setInspeccionAEliminar(insp)}
                                                            className="flex h-8 w-8 items-center justify-center rounded-md text-destructive transition-colors hover:bg-destructive/10"
                                                            title="Eliminar inspección"
                                                            aria-label={`Eliminar inspección ${insp.placa}`}
                                                        >
                                                            <Trash2 className="h-4 w-4" />
                                                        </button>
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>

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

            <AlertDialog
                open={!!inspeccionAEliminar}
                onOpenChange={(open) => !open && setInspeccionAEliminar(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            ¿Eliminar la inspección de {inspeccionAEliminar?.placa}?
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            Esta acción eliminará permanentemente la inspección y sus criterios de la base de datos. También se eliminarán sus evidencias fotográficas y no se podrá deshacer.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancelar</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={handleEliminar}
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                        >
                            Eliminar permanentemente
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

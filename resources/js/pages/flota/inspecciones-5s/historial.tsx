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
    id: number | null;
    modulacion_item_id: number | null;
    placa: string;
    fecha: string;
    centro: string;
    colaborador_nombres: string;
    diligenciada_por: string | null;
    conductor_realizo: string | null;
    conductor_pendiente: string[];
    conductores?: ConductorInspeccion[];
    puntaje: number | null;
    porcentaje: number | null;
    estado: 'realizada' | 'pendiente';
    puede_editar?: boolean;
}

interface ConductorInspeccion {
    nombre: string;
    colaborador_id: number | null;
    diligenciada_por: string | null;
    asignacion_id: number | null;
    tiene_evaluacion: boolean;
    realizado_por?: string | null;
    tipo: 'original' | 'rescate';
    estado: string;
    reemplazado_por?: string | null;
    tiene_evidencia: boolean;
    puntaje: number | null;
    porcentaje: number | null;
    responsable_actual: boolean;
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
    estado: 'todos' | 'realizadas' | 'pendientes';
}

interface Resumen {
    realizadas: number;
    faltantes: number;
}

interface RescatePendiente {
    id: number;
    nombre: string;
    cedula: string | null;
    vehiculos: {
        modulacion_item_id: number;
        placa: string;
        fecha: string;
        centro: string;
    }[];
}

interface Props {
    inspecciones: Paginator;
    resumen: Resumen;
    filters: Filters;
    hoy: string;
    fechaMinima: string;
    puedeGestionar: boolean;
    colaborador_id_actual: number | null;
    rescates_pendientes: RescatePendiente[];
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

function PuntajeBadge({ puntaje, porcentaje }: { puntaje: number | null; porcentaje: number | null }) {
    if (puntaje === null || porcentaje === null) {
        return <span className="text-muted-foreground text-xs">—</span>;
    }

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

function EstadoConductorBadge({ estado, reemplazadoPor }: { estado: string; reemplazadoPor?: string | null }) {
    const texto =
        estado === 'realizada'
            ? 'Realizada'
            : estado === 'no_aplica'
              ? reemplazadoPor
                  ? `Reemplazado por ${reemplazadoPor}`
                  : 'Reemplazado'
              : 'Pendiente';
    const color =
        estado === 'realizada'
            ? 'border-green-200 bg-green-50 text-green-700 dark:border-green-800 dark:bg-green-900/20 dark:text-green-400'
            : estado === 'no_aplica'
              ? 'border-muted bg-muted text-muted-foreground'
              : 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-400';

    return (
        <Badge variant="outline" className={`shrink-0 text-[10px] ${color}`}>
            {texto}
        </Badge>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sHistorial({
    inspecciones,
    resumen,
    filters,
    hoy,
    fechaMinima,
    puedeGestionar,
    colaborador_id_actual,
    rescates_pendientes,
}: Props) {
    const { props } = usePage<{ flash?: { success?: string; error?: string } }>();
    const [fechaDesde, setFechaDesde] = useState(filters.fechaDesde ?? '');
    const [fechaHasta, setFechaHasta] = useState(filters.fechaHasta ?? '');
    const [placa, setPlaca] = useState(filters.placa ?? '');
    const [centro, setCentro] = useState(filters.centro ?? '');
    const [colaborador, setColaborador] = useState(filters.colaborador ?? '');
    const [estado, setEstado] = useState<Filters['estado']>(filters.estado ?? 'todos');
    const [rescateSeleccionadoId, setRescateSeleccionadoId] = useState('');
    const [vehiculoRescateSeleccionadoId, setVehiculoRescateSeleccionadoId] = useState('');
    const [placaRescateBusqueda, setPlacaRescateBusqueda] = useState('');
    const [conductorRescateBusqueda, setConductorRescateBusqueda] = useState('');
    const [asignacionAEliminar, setAsignacionAEliminar] = useState<{
        inspeccion: InspeccionResumen;
        conductor: ConductorInspeccion;
    } | null>(null);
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
                estado: overrides.estado ?? estado,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    // No disparar en la primera carga
    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        const timeout = setTimeout(() => applyFilters(), 400);
        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fechaDesde, fechaHasta, placa, centro, colaborador, estado]);

    const handleClear = () => {
        setFechaDesde('');
        setFechaHasta('');
        setPlaca('');
        setCentro('');
        setColaborador('');
        setEstado('todos');
        router.get(route('flota.inspecciones-5s.historial'), {}, { preserveState: false });
    };

    const handleEliminar = () => {
        if (asignacionAEliminar?.inspeccion.id == null || asignacionAEliminar.conductor.asignacion_id == null) return;

        router.delete(
            route('flota.inspecciones-5s.asignaciones.destroy', [
                asignacionAEliminar.inspeccion.id,
                asignacionAEliminar.conductor.asignacion_id,
            ]),
            {
                preserveScroll: true,
                onSuccess: () => setAsignacionAEliminar(null),
            },
        );
    };

    const hasFilters = Boolean(fechaDesde || fechaHasta || placa || centro || colaborador || estado !== 'todos');
    const filasBase = inspecciones.data.flatMap((inspeccion) =>
        inspeccion.conductores?.length
            ? inspeccion.conductores.map((conductor, conductorIndex) => ({ inspeccion, conductor, conductorIndex }))
            : [{ inspeccion, conductor: null, conductorIndex: 0 }],
    );
    const mismaPlacaMismoDia = (a: (typeof filasBase)[number], b: (typeof filasBase)[number]) =>
        a.inspeccion.fecha === b.inspeccion.fecha &&
        a.inspeccion.centro === b.inspeccion.centro &&
        a.inspeccion.placa.trim().toUpperCase() === b.inspeccion.placa.trim().toUpperCase();
    const filas = filasBase.map((fila, index) => {
        const filaAnterior = filasBase[index - 1];
        if (filaAnterior && mismaPlacaMismoDia(filaAnterior, fila)) {
            return { ...fila, mostrarPlaca: false, rowSpanPlaca: 0 };
        }

        let rowSpanPlaca = 1;
        while (index + rowSpanPlaca < filasBase.length) {
            const siguiente = filasBase[index + rowSpanPlaca];
            if (!siguiente || !mismaPlacaMismoDia(fila, siguiente)) break;
            rowSpanPlaca++;
        }

        return { ...fila, mostrarPlaca: true, rowSpanPlaca };
    });
    const placasRescate = Array.from(
        new Map(
            rescates_pendientes
                .flatMap((rescate) => rescate.vehiculos)
                .map((vehiculo) => [
                    String(vehiculo.modulacion_item_id),
                    vehiculo,
                ]),
        ).values(),
    ).sort((a, b) => a.placa.localeCompare(b.placa) || b.fecha.localeCompare(a.fecha));
    const rescatesDePlaca = rescates_pendientes.filter((rescate) =>
        rescate.vehiculos.some(({ modulacion_item_id }) =>
            String(modulacion_item_id) === vehiculoRescateSeleccionadoId,
        ),
    );
    const rescateSeleccionado = rescatesDePlaca.find(({ id }) => String(id) === rescateSeleccionadoId);
    const vehiculoRescateSeleccionado = placasRescate.find(
        ({ modulacion_item_id }) => String(modulacion_item_id) === vehiculoRescateSeleccionadoId,
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Historial Inspecciones 5S" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="border-border/70 bg-card shared-card page-title-card rounded-2xl border px-4 py-5 shadow-sm sm:px-8 sm:py-6">
                    <div className="mb-4 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex min-w-0 items-start gap-3 sm:items-center">
                            <div
                                className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                style={{ background: 'var(--brand-green-gradient)' }}
                            >
                                <ClipboardCheck className="h-7 w-7 text-white" />
                            </div>
                            <div className="min-w-0">
                                <h1 className="text-foreground text-xl leading-tight font-bold tracking-tight break-words sm:text-3xl">
                                    Historial de Inspecciones 5S
                                </h1>
                                <p className="text-muted-foreground mt-0.5 text-sm break-words">
                                    {resumen.realizadas} inspecciones realizadas · {resumen.faltantes} faltantes
                                </p>
                            </div>
                        </div>
                        <div className="flex shrink-0 items-center gap-2 self-start sm:self-auto">
                            <div className="flex gap-1.5">
                                {['', 'UC', 'UD'].map((codigoCentro) => (
                                    <button
                                        key={codigoCentro || 'todos'}
                                        type="button"
                                        onClick={() => setCentro(codigoCentro)}
                                        aria-pressed={centro === codigoCentro}
                                        className={`rounded-md px-3 py-1.5 text-xs font-bold transition-all ${
                                            centro === codigoCentro
                                                ? 'bg-emerald-600 text-white shadow-sm'
                                                : 'bg-background text-muted-foreground hover:bg-muted hover:text-foreground'
                                        }`}
                                    >
                                        {codigoCentro || 'Todos'}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>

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
                <Card className="min-w-0 px-4 py-5 sm:px-6">
                    <CardHeader className="flex-row flex-wrap items-center justify-between gap-2 p-0 pb-3">
                        <span className="text-foreground flex items-center gap-1.5 text-xs font-semibold">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {hasFilters && (
                            <button
                                onClick={handleClear}
                                className="inline-flex shrink-0 items-center gap-1 text-xs font-medium text-red-600 transition-colors hover:text-red-700 hover:underline dark:text-red-400"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar filtros
                            </button>
                        )}
                    </CardHeader>
                    <CardContent className="grid min-w-0 grid-cols-1 gap-3 p-0 sm:grid-cols-2 lg:grid-cols-5">
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Desde</Label>
                            <Input
                                type="date"
                                min={fechaMinima}
                                max={hoy}
                                value={fechaDesde}
                                onChange={(event) => {
                                    const valor = event.target.value;
                                    setFechaDesde(valor);
                                    if (valor && fechaHasta && valor > fechaHasta) setFechaHasta(valor);
                                }}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Hasta</Label>
                            <Input
                                type="date"
                                min={fechaDesde || fechaMinima}
                                max={hoy}
                                value={fechaHasta}
                                onChange={(event) => {
                                    const valor = event.target.value;
                                    setFechaHasta(valor);
                                    if (valor && fechaDesde && valor < fechaDesde) setFechaDesde(valor);
                                }}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label className="text-xs">Placa</Label>
                            <Input
                                placeholder="ABC123"
                                value={placa}
                                onChange={(e) => setPlaca(e.target.value.toUpperCase())}
                                className="h-9 font-mono text-sm"
                                maxLength={8}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="filtro-colaborador" className="text-xs">
                                Colaborador
                            </Label>
                            <div className="relative min-w-0">
                                <Search className="text-muted-foreground absolute top-2.5 left-2.5 h-4 w-4" />
                                <Input
                                    id="filtro-colaborador"
                                    placeholder="Nombre o número de cédula..."
                                    value={colaborador}
                                    onChange={(event) => setColaborador(event.target.value)}
                                    className="h-9 min-w-0 pl-9 text-sm"
                                    maxLength={100}
                                />
                            </div>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="filtro-estado" className="text-xs">
                                Estado
                            </Label>
                            <select
                                id="filtro-estado"
                                value={estado}
                                onChange={(event) => setEstado(event.currentTarget.value as Filters['estado'])}
                                className="border-input bg-background text-foreground h-9 w-full min-w-0 rounded-md border px-3 text-sm"
                            >
                                <option value="todos">Todos</option>
                                <option value="realizadas">Realizadas</option>
                                <option value="pendientes">Pendientes</option>
                            </select>
                        </div>
                    </CardContent>
                </Card>

                {puedeGestionar && rescates_pendientes.length > 0 && (
                    <Card className="border-emerald-200 dark:border-emerald-900">
                        <CardHeader>
                            <div>
                                <p className="text-foreground text-sm font-semibold">Asignar conductor de rescate</p>
                                <p className="text-muted-foreground mt-1 text-sm">
                                    Seleccione primero la placa pendiente y luego escriba el conductor manual.
                                </p>
                            </div>
                        </CardHeader>
                        <CardContent className="grid gap-4 p-4 pt-0 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            <div className="grid gap-1.5">
                                <Label htmlFor="vehiculo-rescate-historial">1. Placa pendiente</Label>
                                <Input
                                    id="vehiculo-rescate-historial"
                                    list="vehiculo-rescate-historial-opciones"
                                    value={placaRescateBusqueda}
                                    placeholder="Escriba placa"
                                    onChange={(event) => {
                                        const valor = event.currentTarget.value;
                                        setPlacaRescateBusqueda(valor);
                                        const coincidencia = placasRescate.find((vehiculo) =>
                                            `${vehiculo.placa} · ${formatFecha(vehiculo.fecha)} · ${vehiculo.centro}` === valor,
                                        );
                                        setVehiculoRescateSeleccionadoId(
                                            coincidencia ? String(coincidencia.modulacion_item_id) : '',
                                        );
                                        setRescateSeleccionadoId('');
                                        setConductorRescateBusqueda('');
                                    }}
                                    className="border-input bg-background text-foreground h-10 w-full rounded-md border px-3 text-sm"
                                />
                                <datalist id="vehiculo-rescate-historial-opciones">
                                    {placasRescate.map((vehiculo) => (
                                        <option
                                            key={vehiculo.modulacion_item_id}
                                            value={`${vehiculo.placa} · ${formatFecha(vehiculo.fecha)} · ${vehiculo.centro}`}
                                        />
                                    ))}
                                </datalist>
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="rescate-historial">2. Conductor de rescate</Label>
                                <Input
                                    id="rescate-historial"
                                    list="rescate-historial-opciones"
                                    value={conductorRescateBusqueda}
                                    disabled={!vehiculoRescateSeleccionado}
                                    placeholder="Escriba nombre o cédula"
                                    onChange={(event) => {
                                        const valor = event.currentTarget.value;
                                        setConductorRescateBusqueda(valor);
                                        const coincidencia = rescatesDePlaca.find((rescate) =>
                                            `${rescate.nombre} · ${rescate.cedula ?? 'Sin cédula'}` === valor,
                                        );
                                        setRescateSeleccionadoId(coincidencia ? String(coincidencia.id) : '');
                                    }}
                                    className="h-10 text-sm"
                                />
                                <datalist id="rescate-historial-opciones">
                                    {rescatesDePlaca.map((rescate) => (
                                        <option
                                            key={rescate.id}
                                            value={`${rescate.nombre} · ${rescate.cedula ?? 'Sin cédula'}`}
                                        />
                                    ))}
                                </datalist>
                            </div>
                            {vehiculoRescateSeleccionado && rescateSeleccionado && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        router.post(route('flota.inspecciones-5s.rescates.asignar'), {
                                            conductor_rescate_id: rescateSeleccionado.id,
                                            modulacion_item_id: vehiculoRescateSeleccionado.modulacion_item_id,
                                            fecha: vehiculoRescateSeleccionado.fecha,
                                        })
                                    }
                                    className="inline-flex h-10 items-center justify-center rounded-md bg-emerald-700 px-4 text-sm font-semibold text-white transition hover:bg-emerald-800 focus-visible:ring-2 focus-visible:ring-emerald-600 focus-visible:ring-offset-2 focus-visible:outline-none"
                                >
                                    Guardar
                                </button>
                            )}
                        </CardContent>
                    </Card>
                )}

                <Card className="shared-table-card min-w-0">
                    <CardHeader className="shared-table-toolbar flex-row flex-wrap gap-2">
                        <div className="shared-table-heading">
                            <ClipboardCheck className="shared-table-title-icon h-4 w-4" />
                            <span className="shared-table-title">Inspecciones diarias</span>
                        </div>
                        <span className="rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-900 sm:text-xs dark:text-emerald-100">
                            {inspecciones.total} registro{inspecciones.total !== 1 ? 's' : ''}
                        </span>
                    </CardHeader>
                    <CardContent className="min-w-0 p-0">
                        {inspecciones.data.length === 0 ? (
                            <div className="flex flex-col items-center justify-center gap-3 py-14 text-center">
                                <ClipboardCheck className="text-muted-foreground/40 h-10 w-10" />
                                <div>
                                    <p className="text-foreground font-medium">Sin resultados</p>
                                    <p className="text-muted-foreground mt-1 text-sm">
                                        No hay inspecciones que coincidan con los filtros seleccionados.
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <div className="max-w-full min-w-0 overflow-x-auto">
                                <Table className="min-w-[980px]">
                                    <TableHeader>
                                        <TableRow className="bg-muted">
                                            <TableHead className="text-xs">Fecha</TableHead>
                                            <TableHead className="text-xs">Vehículo</TableHead>
                                            <TableHead className="text-xs">Asignación manual / original</TableHead>
                                            <TableHead className="text-xs">Diligenciada por</TableHead>
                                            <TableHead className="text-xs">Conductor pendiente</TableHead>
                                            <TableHead className="text-xs">Estado del conductor</TableHead>
                                            <TableHead className="text-xs">Puntaje del conductor</TableHead>
                                            <TableHead className="w-28 text-center text-xs">Acciones</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {filas.map((fila) => {
                                            const { inspeccion: insp, conductor, conductorIndex, mostrarPlaca, rowSpanPlaca } = fila;
                                            const estadoConductor = conductor?.estado ?? insp.estado;
                                            const nombreConductor = conductor?.nombre ?? insp.colaborador_nombres;

                                            return (
                                                <TableRow
                                                    key={`${insp.id ?? `pendiente-${insp.modulacion_item_id}-${insp.fecha}`}-${conductor?.asignacion_id ?? conductor?.colaborador_id ?? 'sin-conductor'}-${conductorIndex}`}
                                                    className="text-sm"
                                                >
                                                    <TableCell className="text-muted-foreground tabular-nums">{formatFecha(insp.fecha)}</TableCell>
                                                    {mostrarPlaca && (
                                                        <TableCell
                                                            rowSpan={rowSpanPlaca}
                                                            className="align-middle font-mono font-semibold tracking-wide"
                                                        >
                                                            {insp.placa}
                                                        </TableCell>
                                                    )}
                                                    <TableCell>
                                                        <div className="text-xs">
                                                            <span className="font-medium">{nombreConductor}</span>
                                                            {conductor?.tipo === 'rescate' && (
                                                                <span className="text-muted-foreground ml-1">(RESCATE)</span>
                                                            )}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell>
                                                        {conductor
                                                            ? (conductor.diligenciada_por ?? '—')
                                                            : (insp.conductor_realizo ?? insp.diligenciada_por ?? '—')}
                                                    </TableCell>
                                                    <TableCell>{estadoConductor === 'pendiente' ? nombreConductor : '—'}</TableCell>
                                                    <TableCell>
                                                        <div className="text-center">
                                                            <EstadoConductorBadge
                                                                estado={estadoConductor}
                                                                reemplazadoPor={conductor?.reemplazado_por}
                                                            />
                                                        </div>
                                                    </TableCell>
                                                    <TableCell>
                                                        <PuntajeBadge
                                                            puntaje={conductor ? conductor.puntaje : insp.puntaje}
                                                            porcentaje={conductor ? conductor.porcentaje : insp.porcentaje}
                                                        />
                                                    </TableCell>
                                                    <TableCell>
                                                        <div className="flex items-center justify-center gap-1">
                                                            {insp.id !== null ? (
                                                                <>
                                                                    {conductor && conductor.asignacion_id !== null ? (
                                                                        conductor.tiene_evaluacion ? (
                                                                            <div className="flex items-center gap-1">
                                                                                <Link
                                                                                    href={route('flota.inspecciones-5s.asignaciones.show', [
                                                                                        insp.id,
                                                                                        conductor.asignacion_id,
                                                                                    ])}
                                                                                    className="text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                                    title={`Ver formulario de ${conductor.nombre}`}
                                                                                    aria-label={`Ver formulario 5S de ${conductor.nombre} para ${insp.placa}`}
                                                                                >
                                                                                    <Eye className="h-4 w-4" />
                                                                                </Link>
                                                                                {(puedeGestionar ||
                                                                                    (conductor.colaborador_id === colaborador_id_actual &&
                                                                                        insp.fecha === hoy)) && (
                                                                                    <Link
                                                                                        href={route('flota.inspecciones-5s.asignaciones.edit', [
                                                                                            insp.id,
                                                                                            conductor.asignacion_id,
                                                                                        ])}
                                                                                        className="text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                                        title={`Editar formulario de ${conductor.nombre}`}
                                                                                        aria-label={`Editar formulario 5S de ${conductor.nombre} para ${insp.placa}`}
                                                                                    >
                                                                                        <Pencil className="h-4 w-4" />
                                                                                    </Link>
                                                                                )}
                                                                            </div>
                                                                        ) : (
                                                                            <span className="text-muted-foreground text-xs">Sin evaluación</span>
                                                                        )
                                                                    ) : (
                                                                        <>
                                                                            <Link
                                                                                href={route('flota.inspecciones-5s.show', insp.id)}
                                                                                className="text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                                title="Ver detalle"
                                                                                aria-label={`Ver inspección ${insp.placa}`}
                                                                            >
                                                                                <Eye className="h-4 w-4" />
                                                                            </Link>
                                                                            {(puedeGestionar || (insp.puede_editar && insp.fecha === hoy)) && (
                                                                                <Link
                                                                                    href={route('flota.inspecciones-5s.edit', insp.id)}
                                                                                    className="text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                                    title="Editar inspección"
                                                                                    aria-label={`Editar inspección ${insp.placa}`}
                                                                                >
                                                                                    <Pencil className="h-4 w-4" />
                                                                                </Link>
                                                                            )}
                                                                        </>
                                                                    )}
                                                                    {puedeGestionar && conductor?.asignacion_id !== null && conductor?.asignacion_id !== undefined && (
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => setAsignacionAEliminar({ inspeccion: insp, conductor })}
                                                                            className="text-destructive hover:bg-destructive/10 flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                            title={`Eliminar evaluación de ${conductor.nombre}`}
                                                                            aria-label={`Eliminar evaluación de ${conductor.nombre} para ${insp.placa}`}
                                                                        >
                                                                            <Trash2 className="h-4 w-4" />
                                                                        </button>
                                                                    )}
                                                                </>
                                                            ) : estadoConductor === 'pendiente' && insp.modulacion_item_id !== null ? (
                                                                <>
                                                                    <Link
                                                                        href={route('flota.inspecciones-5s.pendiente.show', {
                                                                            modulacionItemId: insp.modulacion_item_id,
                                                                            fecha: insp.fecha,
                                                                        })}
                                                                        className="text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                        title="Ver jornada pendiente"
                                                                        aria-label={`Ver jornada pendiente ${insp.placa}`}
                                                                    >
                                                                        <Eye className="h-4 w-4" />
                                                                    </Link>
                                                                    {insp.fecha <= hoy && (
                                                                        <Link
                                                                            href={route('flota.inspecciones-5s.create', {
                                                                                modulacion_item_id: insp.modulacion_item_id,
                                                                                fecha: insp.fecha,
                                                                            })}
                                                                            className="flex h-8 w-8 items-center justify-center rounded-md text-emerald-700 transition-colors hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950"
                                                                            title="Registrar inspección pendiente"
                                                                            aria-label={`Registrar inspección pendiente ${insp.placa}`}
                                                                        >
                                                                            <Pencil className="h-4 w-4" />
                                                                        </Link>
                                                                    )}
                                                                </>
                                                            ) : (
                                                                <span className="text-muted-foreground text-xs">Sin diligenciar</span>
                                                            )}
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Paginación */}
                {inspecciones.last_page > 1 && (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-muted-foreground text-xs">
                            Mostrando {inspecciones.from ?? 0}–{inspecciones.to ?? 0} de {inspecciones.total}
                        </p>
                        <div className="flex flex-wrap items-center gap-1">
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
                                        dangerouslySetInnerHTML={isFirst ? undefined : isLast ? undefined : { __html: link.label }}
                                    >
                                        {isFirst ? (
                                            <ChevronLeft className="h-3.5 w-3.5" />
                                        ) : isLast ? (
                                            <ChevronRight className="h-3.5 w-3.5" />
                                        ) : undefined}
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>
            <AlertDialog open={asignacionAEliminar !== null} onOpenChange={(open) => !open && setAsignacionAEliminar(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            ¿Eliminar la evaluación de {asignacionAEliminar?.conductor.nombre}?
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            Se eliminarán únicamente los criterios, evidencias y firmas de este conductor. La inspección de la placa y las demás
                            evaluaciones se conservarán.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancelar</AlertDialogCancel>
                        <AlertDialogAction
                            type="button"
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

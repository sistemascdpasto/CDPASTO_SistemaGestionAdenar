import { IconActionButton } from '@/components/icon-action-button';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import {
    SharedTableCard,
    SharedTableFooter,
    SharedTableToolbar,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { ImportarAcisDialog } from '@/pages/seguridad/acis/importar-dialog';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { CircleAlert, Eye, Filter, LoaderCircle, Upload, Users, X } from 'lucide-react';
import { Bar, BarChart, CartesianGrid, Cell, LabelList, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useEffect, useRef, useState } from 'react';
import { useDebouncedValue } from '@/hooks/use-debounced-value';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Seguridad', href: '/modules/seguridad' },
    { title: 'ACIS', href: '/modules/seguridad/acis' },
    { title: 'Reportes ACI', href: '/modules/seguridad/acis' },
];

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

function formatearPeriodo(periodo: string): string {
    const [anio, mes] = periodo.split('-').map(Number);
    return `${MESES[mes - 1]} ${anio}`;
}

function formatearFecha(fecha: string | null): string {
    if (!fecha) return '—';

    const fechaLocal = new Date(`${fecha.slice(0, 10)}T00:00:00`);
    return Number.isNaN(fechaLocal.getTime()) ? fecha : fechaLocal.toLocaleDateString('es-CO');
}

interface AciRow {
    id: number;
    folio: string;
    fecha_incidente: string | null;
    area: string | null;
    clasificacion: string | null;
    estatus_asignacion: string | null;
    cantidad_mes_colaborador: number | string;
    colaborador: { id: number; nombres: string; apellidos: string; cedula: string; centro: string | null } | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface AcisPaginator {
    data: AciRow[];
    links: PaginationLink[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
}

interface CumplimientoRow {
    id: string;
    periodo: string;
    colaborador_id: number;
    colaborador: string;
    cedula: string;
    cantidad: number;
    faltantes: number;
    cumple: boolean;
}

interface CumplimientoPaginator {
    data: CumplimientoRow[];
    links: PaginationLink[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
}

interface HistorialAciRow {
    id: number;
    folio: string;
    fecha_incidente: string | null;
    area: string | null;
    clasificacion: string | null;
}

interface HistorialAciPaginator {
    data: HistorialAciRow[];
    current_page: number;
    last_page: number;
    total: number;
}

interface Filtros {
    [key: string]: string | undefined;
    folio?: string;
    fecha_desde?: string;
    fecha_hasta?: string;
    colaborador?: string;
    tipo_riesgo?: string;
}

export default function AcisIndex({
    acis,
    filters,
    aciPorArea,
    cumplimiento,
}: {
    acis: AcisPaginator;
    filters: Filtros;
    aciPorArea: { area: string; cantidad: number }[];
    cumplimiento: CumplimientoPaginator;
}) {
    const [form, setForm] = useState<Filtros>({
        folio: filters.folio ?? '',
        fecha_desde: filters.fecha_desde ?? '',
        fecha_hasta: filters.fecha_hasta ?? '',
        colaborador: filters.colaborador ?? '',
        tipo_riesgo: filters.tipo_riesgo ?? '',
    });
    const isFirst = useRef(true);
    const debouncedForm = useDebouncedValue(form, 400);
    const [historialOpen, setHistorialOpen] = useState(false);
    const [filaSeleccionada, setFilaSeleccionada] = useState<CumplimientoRow | null>(null);
    const [historial, setHistorial] = useState<HistorialAciPaginator | null>(null);
    const [historialCargando, setHistorialCargando] = useState(false);
    const [historialError, setHistorialError] = useState<string | null>(null);
    const historialRequest = useRef<AbortController | null>(null);
    const datosCumplimiento = cumplimiento.data.map((fila) => ({
        ...fila,
        etiqueta: `${fila.colaborador} — ${formatearPeriodo(fila.periodo)}`,
    }));
    const maximoAci = Math.max(5, ...datosCumplimiento.map((fila) => fila.cantidad + 1));

    useEffect(() => {
        if (isFirst.current) { isFirst.current = false; return; }
        router.get(route('seguridad.acis.index'), debouncedForm, { preserveState: true, replace: true });
    }, [debouncedForm]);

    const cargarHistorial = async (fila: CumplimientoRow, pagina = 1) => {
        historialRequest.current?.abort();
        const controller = new AbortController();
        historialRequest.current = controller;
        setHistorialCargando(true);
        setHistorialError(null);
        setHistorial(null);

        try {
            const url = route('seguridad.acis.colaborador.historial', {
                colaborador: fila.colaborador_id,
                periodo: fila.periodo,
                page: pagina,
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });

            if (!response.ok) {
                throw new Error('No fue posible cargar el historial ACI.');
            }

            const resultado = (await response.json()) as { historial: HistorialAciPaginator };
            setHistorial(resultado.historial);
        } catch (error) {
            if (error instanceof Error && error.name === 'AbortError') return;
            setHistorialError(error instanceof Error ? error.message : 'No fue posible cargar el historial ACI.');
        } finally {
            if (historialRequest.current === controller) {
                setHistorialCargando(false);
            }
        }
    };

    const abrirHistorial = (fila: CumplimientoRow) => {
        setFilaSeleccionada(fila);
        setHistorialOpen(true);
        void cargarHistorial(fila);
    };

    const abrirHistorialReporte = (aci: AciRow) => {
        if (!aci.colaborador || !aci.fecha_incidente) return;

        const cantidad = Number(aci.cantidad_mes_colaborador);
        const periodo = aci.fecha_incidente.slice(0, 7);
        abrirHistorial({
            id: `${periodo}:${aci.colaborador.id}`,
            periodo,
            colaborador_id: aci.colaborador.id,
            colaborador: `${aci.colaborador.apellidos} ${aci.colaborador.nombres}`,
            cedula: aci.colaborador.cedula,
            cantidad,
            faltantes: Math.max(0, 4 - cantidad),
            cumple: cantidad >= 4,
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Reportes ACI" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="border-border/70 bg-card rounded-2xl border px-8 pt-6 pb-4 shadow-sm shared-card page-title-card py-6">
                    <div className="mb-4 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex shrink-0 items-center gap-3">
                            <div
                                className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                style={{ background: 'var(--brand-green-gradient)' }}
                            >
                                <CircleAlert className="h-7 w-7 text-white" />
                            </div>
                            <div>
                                <h1 className="text-foreground text-2xl font-bold tracking-tight sm:text-3xl">Reportes ACI</h1>
                                <p className="text-muted-foreground mt-0.5 text-sm">
                                    Actos y condiciones inseguras importados desde el programa SKAP.
                                </p>
                            </div>
                        </div>
                        <ImportarAcisDialog
                            trigger={
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="h-8 border-green-300 text-xs text-green-700 hover:bg-green-50"
                                >
                                    <Upload className="mr-1.5 size-3.5" />
                                    <span className="hidden sm:inline">Importar Excel</span>
                                    <span className="sm:hidden">Importar</span>
                                </Button>
                            }
                        />
                    </div>

                    <div className="border-border/50 border-t" />
                    <div className="border-border/50 mt-4 border-t" />

                    <div className="flex flex-wrap items-center gap-x-6 gap-y-2 pt-3">
                        <div className="flex flex-col items-center">
                            <span className="text-foreground text-sm font-bold">{acis.total}</span>
                            <span className="text-muted-foreground text-[11px]">Reportes ACI</span>
                        </div>
                    </div>
                </div>

                <div className="border-border/70 bg-card rounded-2xl border px-6 py-5 shadow-sm shared-card">
                    <div className="mb-3 flex items-center justify-between">
                        <span className="text-foreground flex items-center gap-1.5 text-xs font-semibold">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {Object.values(form).some(Boolean) && (
                            <button
                                type="button"
                                onClick={() => setForm({ folio: '', fecha_desde: '', fecha_hasta: '', colaborador: '', tipo_riesgo: '' })}
                                className="inline-flex cursor-pointer items-center gap-1 text-xs font-medium text-red-600 transition-colors hover:text-red-700 hover:underline dark:text-red-400"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar filtros
                            </button>
                        )}
                    </div>
                    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-3 lg:grid-cols-4">
                        <div className="grid gap-1">
                            <Label className="text-muted-foreground text-[11px] font-medium">Folio</Label>
                            <Input
                                value={form.folio}
                                onChange={(e) => setForm({ ...form, folio: e.target.value })}
                                placeholder="Buscar folio..."
                                className="h-8 rounded-lg text-xs"
                            />
                        </div>
                        <div className="col-span-2 grid gap-1 sm:col-span-1">
                            <Label className="text-muted-foreground text-[11px] font-medium">Colaborador</Label>
                            <Input
                                value={form.colaborador}
                                onChange={(e) => setForm({ ...form, colaborador: e.target.value })}
                                placeholder="Nombre, cédula o SKAP..."
                                className="h-8 rounded-lg text-xs"
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-muted-foreground text-[11px] font-medium">Fecha desde</Label>
                            <Input
                                type="date"
                                value={form.fecha_desde}
                                onChange={(e) => setForm({ ...form, fecha_desde: e.target.value })}
                                className="h-8 rounded-lg text-xs"
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-muted-foreground text-[11px] font-medium">Fecha hasta</Label>
                            <Input
                                type="date"
                                value={form.fecha_hasta}
                                onChange={(e) => setForm({ ...form, fecha_hasta: e.target.value })}
                                className="h-8 rounded-lg text-xs"
                            />
                        </div>
                    </div>
                </div>

                <div className="grid gap-6 xl:grid-cols-3">
                    <Card className="shared-card border-border/70">
                        <CardHeader>
                            <CardTitle className="text-sm font-semibold">
                                ACI por área
                                <span className="text-muted-foreground ml-2 text-xs font-normal">
                                    {filters.fecha_desde || filters.fecha_hasta ? 'Según el rango de fechas' : 'Todos los períodos'}
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {aciPorArea.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">No hay reportes para mostrar por área.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={280}>
                                    <BarChart data={aciPorArea}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="area" tick={{ fontSize: 11 }} interval={0} angle={-20} textAnchor="end" height={65} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
                                        <Tooltip />
                                        <Bar dataKey="cantidad" name="Reportes ACI" fill="#3F7A22" radius={[4, 4, 0, 0]} />
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="shared-card border-border/70 xl:col-span-2">
                        <CardHeader className="flex flex-col items-start justify-between gap-3 sm:flex-row sm:items-center">
                            <div className="flex items-center gap-2">
                                <Users className="text-muted-foreground size-5" />
                                <CardTitle className="text-sm font-semibold">Cumplimiento por colaborador y mes</CardTitle>
                            </div>
                            <Badge className="border border-emerald-400/40 bg-emerald-500/20 text-[10px] whitespace-nowrap text-emerald-900 sm:text-xs dark:text-emerald-100">
                                Meta: 4 por mes
                            </Badge>
                        </CardHeader>
                        <CardContent>
                            <p className="text-muted-foreground mb-3 text-xs">
                                El rango selecciona los meses; el cumplimiento se calcula sobre cada mes calendario completo.
                            </p>
                            {datosCumplimiento.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">
                                    No hay colaboradores activos con QR SKAP en el período seleccionado.
                                </p>
                            ) : (
                                <div className="max-w-full overflow-x-auto">
                                    <ResponsiveContainer width="100%" height={Math.max(300, datosCumplimiento.length * 40)}>
                                        <BarChart
                                            data={datosCumplimiento}
                                            layout="vertical"
                                            margin={{ top: 8, right: 32, bottom: 8, left: 4 }}
                                            barCategoryGap="18%"
                                        >
                                            <CartesianGrid horizontal={false} strokeDasharray="3 3" className="stroke-muted" />
                                            <XAxis type="number" domain={[0, maximoAci]} allowDecimals={false} tick={{ fontSize: 11 }} />
                                            <YAxis
                                                type="category"
                                                dataKey="etiqueta"
                                                width={240}
                                                tick={{ fontSize: 10 }}
                                                interval={0}
                                            />
                                            <Tooltip />
                                            <ReferenceLine
                                                x={4}
                                                stroke="#dc2626"
                                                strokeDasharray="4 4"
                                                label={{ value: 'Meta 4', position: 'top', fontSize: 10 }}
                                            />
                                            <Bar
                                                dataKey="cantidad"
                                                name="ACI reportados"
                                                barSize={18}
                                                radius={[0, 4, 4, 0]}
                                            >
                                                {datosCumplimiento.map((fila) => (
                                                    <Cell
                                                        key={fila.id}
                                                        fill={fila.cumple ? '#3F7A22' : '#E3A11E'}
                                                    />
                                                ))}
                                                <LabelList dataKey="cantidad" position="right" fontSize={10} />
                                            </Bar>
                                        </BarChart>
                                    </ResponsiveContainer>
                                </div>
                            )}
                        </CardContent>
                        <SharedTableFooter>
                            <span>
                                Mostrando {cumplimiento.from ?? 0}–{cumplimiento.to ?? 0} de {cumplimiento.total} registros
                            </span>
                            {cumplimiento.links.length > 3 && (
                                <div className="flex items-center gap-2">
                                    {cumplimiento.links[0]?.url && (
                                        <Button asChild size="sm" variant="outline">
                                            <Link href={cumplimiento.links[0].url} preserveScroll>
                                                Anterior
                                            </Link>
                                        </Button>
                                    )}
                                    {cumplimiento.links[cumplimiento.links.length - 1]?.url && (
                                        <Button asChild size="sm" variant="outline">
                                            <Link href={cumplimiento.links[cumplimiento.links.length - 1].url!} preserveScroll>
                                                Siguiente
                                            </Link>
                                        </Button>
                                    )}
                                </div>
                            )}
                        </SharedTableFooter>
                    </Card>

                    <Sheet
                        open={historialOpen}
                        onOpenChange={(open) => {
                            setHistorialOpen(open);
                            if (!open) historialRequest.current?.abort();
                        }}
                    >
                        <SheetContent side="right" className="w-full overflow-y-auto sm:max-w-2xl">
                            <SheetHeader className="border-border/70 border-b pb-3 pr-8">
                                <SheetTitle>Historial de reportes ACI</SheetTitle>
                                <SheetDescription>
                                    {filaSeleccionada
                                        ? `${filaSeleccionada.colaborador} · ${filaSeleccionada.cedula} · ${formatearPeriodo(filaSeleccionada.periodo)}`
                                        : 'Reportes del colaborador para el mes seleccionado.'}
                                </SheetDescription>
                            </SheetHeader>
                            {filaSeleccionada && (
                                <div className="mt-4 space-y-4">
                                    <div className="grid grid-cols-2 gap-3">
                                        <div className="rounded-lg border p-3">
                                            <p className="text-muted-foreground text-xs">Reportes del mes</p>
                                            <p className="text-lg font-semibold">{filaSeleccionada.cantidad} / 4</p>
                                        </div>
                                        <div className="rounded-lg border p-3">
                                            <p className="text-muted-foreground text-xs">ACI faltantes</p>
                                            <p className="text-lg font-semibold">{filaSeleccionada.faltantes}</p>
                                        </div>
                                    </div>

                                    {historialCargando ? (
                                        <div className="text-muted-foreground flex items-center justify-center gap-2 py-10 text-sm">
                                            <LoaderCircle className="size-4 animate-spin" />
                                            Cargando historial...
                                        </div>
                                    ) : historialError ? (
                                        <div className="space-y-3 rounded-lg border border-destructive/40 p-4 text-sm">
                                            <p className="text-destructive">{historialError}</p>
                                            <Button type="button" size="sm" variant="outline" onClick={() => void cargarHistorial(filaSeleccionada)}>
                                                Reintentar
                                            </Button>
                                        </div>
                                    ) : (
                                        <>
                                            <div className="overflow-x-auto rounded-lg border">
                                                <Table>
                                                    <TableHeader>
                                                        <TableRow>
                                                            <TableHead>Folio</TableHead>
                                                            <TableHead>Fecha reportada</TableHead>
                                                            <TableHead>Área</TableHead>
                                                            <TableHead>Clasificación</TableHead>
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {!historial || historial.data.length === 0 ? (
                                                            <TableRow>
                                                                <TableCell colSpan={4} className="text-muted-foreground py-8 text-center">
                                                                    No hay reportes ACI para este colaborador en el mes seleccionado.
                                                                </TableCell>
                                                            </TableRow>
                                                        ) : (
                                                            historial.data.map((aci) => (
                                                                <TableRow key={aci.id}>
                                                                    <TableCell>
                                                                        <Link
                                                                            href={route('seguridad.acis.show', aci.id)}
                                                                            className="font-medium text-primary hover:underline"
                                                                        >
                                                                            {aci.folio}
                                                                        </Link>
                                                                    </TableCell>
                                                                    <TableCell>{formatearFecha(aci.fecha_incidente)}</TableCell>
                                                                    <TableCell>{aci.area ?? '—'}</TableCell>
                                                                    <TableCell>{aci.clasificacion ?? '—'}</TableCell>
                                                                </TableRow>
                                                            ))
                                                        )}
                                                    </TableBody>
                                                </Table>
                                            </div>
                                            {historial && historial.last_page > 1 && (
                                                <div className="flex items-center justify-between">
                                                    <span className="text-muted-foreground text-xs">
                                                        Página {historial.current_page} de {historial.last_page} · {historial.total} reportes
                                                    </span>
                                                    <div className="flex gap-2">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={historial.current_page <= 1}
                                                            onClick={() => void cargarHistorial(filaSeleccionada, historial.current_page - 1)}
                                                        >
                                                            Anterior
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={historial.current_page >= historial.last_page}
                                                            onClick={() => void cargarHistorial(filaSeleccionada, historial.current_page + 1)}
                                                        >
                                                            Siguiente
                                                        </Button>
                                                    </div>
                                                </div>
                                            )}
                                        </>
                                    )}
                                </div>
                            )}
                        </SheetContent>
                    </Sheet>
                </div>

                <SharedTableCard>
                    <SharedTableToolbar className="flex-col sm:flex-row">
                        <div className="shared-table-heading">
                            <CircleAlert className="shared-table-title-icon h-5 w-5" />
                            <h2 className="shared-table-title">Reportes ACI</h2>
                            <span className="ml-2 inline-flex items-center rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-emerald-900 sm:text-xs dark:text-emerald-100">
                                {acis.from ?? 0}–{acis.to ?? 0} / {acis.total}
                            </span>
                        </div>
                    </SharedTableToolbar>
                    <div className="max-w-full overflow-x-auto">
                        <Table className="w-full whitespace-nowrap">
                            <TableHeader>
                                <TableRow className="shared-table-head-row">
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Folio</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Fecha del incidente</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Colaborador</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Área</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Clasificación</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Estatus</TableHead>
                                    <TableHead className="shared-table-head-cell text-right whitespace-nowrap">Acciones</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {acis.data.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="text-muted-foreground py-6 text-center">
                                            No hay reportes ACI que coincidan con los filtros.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    acis.data.map((aci) => (
                                        <TableRow key={aci.id} className="divide-border/60 divide-x text-sm">
                                            <TableCell className="font-medium">{aci.folio}</TableCell>
                                            <TableCell>
                                                {aci.fecha_incidente ? new Date(aci.fecha_incidente).toLocaleDateString() : '—'}
                                            </TableCell>
                                            <TableCell>
                                                {aci.colaborador ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => abrirHistorialReporte(aci)}
                                                        className="inline-flex items-center gap-2 text-left font-medium hover:text-primary hover:underline focus-visible:rounded-sm focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-ring"
                                                    >
                                                        <Badge variant="outline" aria-label={`${Number(aci.cantidad_mes_colaborador)} ACI en el mes`}>
                                                            {Number(aci.cantidad_mes_colaborador)}
                                                        </Badge>
                                                        {aci.colaborador.apellidos} {aci.colaborador.nombres}
                                                    </button>
                                                ) : '—'}
                                            </TableCell>
                                            <TableCell>{aci.area ?? '—'}</TableCell>
                                            <TableCell>{aci.clasificacion ?? '—'}</TableCell>
                                            <TableCell>{aci.estatus_asignacion ?? '—'}</TableCell>
                                            <TableCell className="text-right">
                                                <div className="flex justify-end">
                                                    <IconActionButton icon={Eye} label="Ver detalle" href={route('seguridad.acis.show', aci.id)} />
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <SharedTableFooter>
                        <span>
                            Página {acis.current_page} de {acis.last_page} · {acis.total} reportes
                        </span>
                        {acis.links.length > 3 && (
                            <div className="flex flex-wrap gap-1">
                                {acis.links.map((link, index) => (
                                    <Button
                                        key={index}
                                        variant={link.active ? 'default' : 'outline'}
                                        size="sm"
                                        disabled={!link.url}
                                        asChild={!!link.url}
                                    >
                                        {link.url ? (
                                            <Link href={link.url} preserveScroll dangerouslySetInnerHTML={{ __html: link.label }} />
                                        ) : (
                                            <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                        )}
                                    </Button>
                                ))}
                            </div>
                        )}
                    </SharedTableFooter>
                </SharedTableCard>
            </div>
        </AppLayout>
    );
}

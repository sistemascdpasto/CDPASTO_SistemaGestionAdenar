import HeadingSmall from '@/components/heading-small';
import { IconActionButton } from '@/components/icon-action-button';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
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
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import AppLayout from '@/layouts/app-layout';
import { ImportarEvaluacionesOwdDialog } from '@/pages/seguridad/evaluaciones-owd/importar-dialog';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck, ClipboardList, Download, Eye, Filter, Upload, X } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Seguridad', href: '/modules/seguridad' },
    { title: 'Evaluaciones OWD', href: '/modules/seguridad/evaluaciones-owd' },
];

function fechaParaInput(fecha: Date): string {
    const mes = String(fecha.getMonth() + 1).padStart(2, '0');
    const dia = String(fecha.getDate()).padStart(2, '0');

    return `${fecha.getFullYear()}-${mes}-${dia}`;
}

interface EvaluacionResumen {
    id: number;
    pillar: string | null;
    preguntas_filtradas_count: number;
}

interface GrupoEvaluaciones {
    id: string;
    evaluado: string;
    evaluador: string;
    evaluaciones_count: number;
    ultima_fecha: string | null;
    evaluaciones: EvaluacionResumen[];
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface GruposPaginator {
    data: GrupoEvaluaciones[];
    links: PaginationLink[];
    from: number | null;
    to: number | null;
    total: number;
}

interface Filtros {
    [key: string]: string | undefined;
    colaborador?: string;
    evaluador?: string;
    fecha_desde?: string;
    fecha_hasta?: string;
    bu?: string;
    pais?: string;
    region?: string;
    uen?: string;
    agencia?: string;
    type?: string;
    pillar?: string;
    puntuacion?: string;
    plan_accion?: string;
}

interface Catalogos {
    bu: string[];
    pais: string[];
    region: string[];
    uen: string[];
    agencia: string[];
    type: string[];
    pillar: string[];
}

interface GrupoCumplimiento {
    grupo: string;
    total: number;
    porcentaje: number;
}

interface TareaIncumplimiento {
    grupo: string;
    total: number;
}

export default function EvaluacionesOwdIndex({
    grupos,
    filters,
    catalogos,
    cumplimientoPorPillar,
    cumplimientoPorProceso,
    tareasMasIncumplidas,
}: {
    grupos: GruposPaginator;
    filters: Filtros;
    catalogos: Catalogos;
    cumplimientoPorPillar: GrupoCumplimiento[];
    cumplimientoPorProceso: GrupoCumplimiento[];
    tareasMasIncumplidas: TareaIncumplimiento[];
}) {
    const ahora = new Date();
    const inicioMesActual = fechaParaInput(new Date(ahora.getFullYear(), ahora.getMonth(), 1));
    const finMesActual = fechaParaInput(new Date(ahora.getFullYear(), ahora.getMonth() + 1, 0));
    const vacio: Filtros = {
        colaborador: '',
        evaluador: '',
        fecha_desde: filters.fecha_desde ?? inicioMesActual,
        fecha_hasta: filters.fecha_hasta ?? finMesActual,
        bu: '',
        pais: '',
        region: '',
        uen: '',
        agencia: '',
        type: '',
        pillar: '',
        puntuacion: '',
        plan_accion: '',
    };
    const [form, setForm] = useState<Filtros>({ ...vacio, ...filters });
    const [grupoExpandido, setGrupoExpandido] = useState<string | null>(null);
    const isFirst = useRef(true);
    const debouncedForm = useDebouncedValue(form, 400);

    useEffect(() => {
        setForm((current) => {
            if (current.fecha_desde === filters.fecha_desde && current.fecha_hasta === filters.fecha_hasta) return current;

            return { ...current, fecha_desde: filters.fecha_desde, fecha_hasta: filters.fecha_hasta };
        });
    }, [filters.fecha_desde, filters.fecha_hasta]);

    useEffect(() => {
        if (isFirst.current) {
            isFirst.current = false;
            return;
        }
        router.get(route('seguridad.evaluaciones-owd.index'), debouncedForm, { preserveState: true, replace: true });
    }, [debouncedForm]);

    const limpiarFiltros = () => {
        setForm(vacio);
    };

    const set = (campo: keyof Filtros) => (v: string) => setForm((f) => ({ ...f, [campo]: v === 'todos' ? '' : v }));
    const setFechaDesde = (fechaDesde: string) =>
        setForm((current) => ({
            ...current,
            fecha_desde: fechaDesde,
            fecha_hasta: current.fecha_hasta && fechaDesde > current.fecha_hasta ? fechaDesde : current.fecha_hasta,
        }));
    const setFechaHasta = (fechaHasta: string) =>
        setForm((current) => ({
            ...current,
            fecha_desde: current.fecha_desde && fechaHasta < current.fecha_desde ? fechaHasta : current.fecha_desde,
            fecha_hasta: fechaHasta,
        }));

    const exportUrl = (ruta: string) => route(ruta, { ...form });
    const hayFiltrosActivos =
        Object.entries(form).some(([campo, valor]) => campo !== 'fecha_desde' && campo !== 'fecha_hasta' && Boolean(valor)) ||
        form.fecha_desde !== inicioMesActual ||
        form.fecha_hasta !== finMesActual;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Evaluaciones OWD" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <HeadingSmall
                    title="Evaluaciones OWD"
                    description="Evaluaciones agrupadas por pareja de evaluador y evaluado dentro del rango seleccionado."
                    icon={ClipboardCheck}
                    pageTitle
                    topRight={
                        <div className="flex gap-2">
                            <Button variant="outline" asChild>
                                <a href={exportUrl('seguridad.evaluaciones-owd.exportar')}>
                                    <Download />
                                    Exportar
                                </a>
                            </Button>
                            <ImportarEvaluacionesOwdDialog
                                trigger={
                                    <Button variant="outline">
                                        <Upload />
                                        Importar Excel
                                    </Button>
                                }
                            />
                        </div>
                    }
                />

                <div className="border-border/70 bg-card shared-card rounded-2xl border px-6 py-5 shadow-sm">
                    <div className="mb-3 flex items-center justify-between">
                        <span className="text-foreground flex items-center gap-1.5 text-xs font-semibold">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {hayFiltrosActivos && (
                            <button
                                type="button"
                                onClick={limpiarFiltros}
                                className="inline-flex cursor-pointer items-center gap-1 text-xs font-medium text-red-600 transition-colors hover:text-red-700 hover:underline dark:text-red-400"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar filtros
                            </button>
                        )}
                    </div>
                    <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-3 lg:grid-cols-4">
                        <div className="col-span-2 grid gap-1 sm:col-span-1">
                            <Label htmlFor="filtro-colaborador" className="text-muted-foreground text-[11px] font-medium">
                                Colaborador
                            </Label>
                            <Input
                                id="filtro-colaborador"
                                placeholder="Nombre o QR..."
                                className="h-8 rounded-lg text-xs"
                                value={form.colaborador}
                                onChange={(e) => setForm({ ...form, colaborador: e.target.value })}
                            />
                        </div>
                        <div className="col-span-2 grid gap-1 sm:col-span-1">
                            <Label htmlFor="filtro-evaluador" className="text-muted-foreground text-[11px] font-medium">
                                Evaluador
                            </Label>
                            <Input
                                id="filtro-evaluador"
                                placeholder="Nombre o QR..."
                                className="h-8 rounded-lg text-xs"
                                value={form.evaluador}
                                onChange={(e) => setForm({ ...form, evaluador: e.target.value })}
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="filtro-fecha-desde" className="text-muted-foreground text-[11px] font-medium">
                                Fecha desde
                            </Label>
                            <Input
                                id="filtro-fecha-desde"
                                type="date"
                                className="h-8 rounded-lg text-xs"
                                value={form.fecha_desde ?? ''}
                                onChange={(e) => setFechaDesde(e.target.value)}
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="filtro-fecha-hasta" className="text-muted-foreground text-[11px] font-medium">
                                Fecha hasta
                            </Label>
                            <Input
                                id="filtro-fecha-hasta"
                                type="date"
                                className="h-8 rounded-lg text-xs"
                                value={form.fecha_hasta ?? ''}
                                onChange={(e) => setFechaHasta(e.target.value)}
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="filtro-type" className="text-muted-foreground text-[11px] font-medium">
                                Type
                            </Label>
                            <Select value={form.type || 'todos'} onValueChange={set('type')}>
                                <SelectTrigger id="filtro-type" className="h-8 rounded-lg text-xs">
                                    <SelectValue placeholder="Type" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todos los tipos</SelectItem>
                                    {catalogos.type.map((v) => (
                                        <SelectItem key={v} value={v}>
                                            {v}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="filtro-pillar" className="text-muted-foreground text-[11px] font-medium">
                                Pillar
                            </Label>
                            <Select value={form.pillar || 'todos'} onValueChange={set('pillar')}>
                                <SelectTrigger id="filtro-pillar" className="h-8 rounded-lg text-xs">
                                    <SelectValue placeholder="Pillar" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todos los pilares</SelectItem>
                                    {catalogos.pillar.map((v) => (
                                        <SelectItem key={v} value={v}>
                                            {v}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="filtro-puntuacion" className="text-muted-foreground text-[11px] font-medium">
                                Puntuación
                            </Label>
                            <Select value={form.puntuacion || 'todos'} onValueChange={set('puntuacion')}>
                                <SelectTrigger id="filtro-puntuacion" className="h-8 rounded-lg text-xs">
                                    <SelectValue placeholder="Puntuación" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todas</SelectItem>
                                    <SelectItem value="OK">OK</SelectItem>
                                    <SelectItem value="No OK">No OK</SelectItem>
                                    <SelectItem value="Not Applicable">Not Applicable</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </div>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Cumplimiento por pilar</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {cumplimientoPorPillar.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">Sin datos para este período.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={260}>
                                    <BarChart data={cumplimientoPorPillar}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="grupo" tick={{ fontSize: 12 }} interval={0} angle={-20} textAnchor="end" height={60} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 12 }} unit="%" />
                                        <Tooltip formatter={(value) => [`${Number(value).toFixed(1)}%`, 'Cumplimiento']} />
                                        <Bar dataKey="porcentaje" fill="#3F7A22" radius={[4, 4, 0, 0]} />
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Cumplimiento por proceso</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {cumplimientoPorProceso.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">Sin datos para este período.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={260}>
                                    <BarChart data={cumplimientoPorProceso}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="grupo" tick={{ fontSize: 12 }} interval={0} angle={-20} textAnchor="end" height={60} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 12 }} unit="%" />
                                        <Tooltip formatter={(value) => [`${Number(value).toFixed(1)}%`, 'Cumplimiento']} />
                                        <Bar dataKey="porcentaje" fill="#B45309" radius={[4, 4, 0, 0]} />
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Tareas con más incumplimientos</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {tareasMasIncumplidas.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">Sin incumplimientos para este período.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={280}>
                                    <BarChart data={tareasMasIncumplidas}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="grupo" tick={{ fontSize: 11 }} interval={0} angle={-25} textAnchor="end" height={80} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 12 }} />
                                        <Tooltip />
                                        <Bar dataKey="total" name="Incumplimientos" fill="#B91C1C" radius={[4, 4, 0, 0]} />
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <SharedTableCard>
                    <SharedTableToolbar className="flex-col sm:flex-row">
                        <div className="shared-table-heading">
                            <ClipboardList className="shared-table-title-icon h-5 w-5" />
                            <h2 className="shared-table-title">Evaluaciones OWD</h2>
                            <span className="ml-2 inline-flex items-center rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-emerald-900 sm:text-xs dark:text-emerald-100">
                                {grupos.from ?? 0}–{grupos.to ?? 0} / {grupos.total}
                            </span>
                        </div>
                    </SharedTableToolbar>
                    <div className="max-w-full overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow className="shared-table-head-row">
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Evaluado</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Evaluador</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Evaluaciones</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Última fecha</TableHead>
                                    <TableHead className="shared-table-head-cell text-right whitespace-nowrap">Acciones</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {grupos.data.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-muted-foreground py-6 text-center">
                                            No hay evaluaciones que coincidan con los filtros.
                                        </TableCell>
                                    </TableRow>
                                )}
                                {grupos.data.map((grupo) => {
                                    const expandido = grupoExpandido === grupo.id;

                                    return (
                                        <Fragment key={grupo.id}>
                                            <TableRow className="divide-border/60 divide-x text-sm">
                                                <TableCell>{grupo.evaluado}</TableCell>
                                                <TableCell>{grupo.evaluador}</TableCell>
                                                <TableCell>{grupo.evaluaciones_count}</TableCell>
                                                <TableCell>{grupo.ultima_fecha ? new Date(grupo.ultima_fecha).toLocaleString() : '—'}</TableCell>
                                                <TableCell className="text-right">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => setGrupoExpandido(expandido ? null : grupo.id)}
                                                    >
                                                        <Eye />
                                                        {expandido ? 'Ocultar detalles' : 'Ver detalles'}
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                            {expandido && (
                                                <TableRow>
                                                    <TableCell colSpan={5} className="bg-muted/30 p-3">
                                                        <Table>
                                                            <TableHeader>
                                                                <TableRow>
                                                                    <TableHead>Pillar</TableHead>
                                                                    <TableHead>Preguntas coincidentes</TableHead>
                                                                    <TableHead className="text-right">Acciones</TableHead>
                                                                </TableRow>
                                                            </TableHeader>
                                                            <TableBody>
                                                                {grupo.evaluaciones.map((evaluacion) => (
                                                                    <TableRow key={evaluacion.id}>
                                                                        <TableCell>{evaluacion.pillar ?? '—'}</TableCell>
                                                                        <TableCell>{evaluacion.preguntas_filtradas_count}</TableCell>
                                                                        <TableCell className="text-right">
                                                                            <div className="flex justify-end">
                                                                                <IconActionButton
                                                                                    icon={Eye}
                                                                                    label="Ver detalles"
                                                                                    href={route('seguridad.evaluaciones-owd.show', evaluacion.id)}
                                                                                />
                                                                            </div>
                                                                        </TableCell>
                                                                    </TableRow>
                                                                ))}
                                                            </TableBody>
                                                        </Table>
                                                    </TableCell>
                                                </TableRow>
                                            )}
                                        </Fragment>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                    <SharedTableFooter>
                        <span>
                            Mostrando {grupos.from ?? 0}–{grupos.to ?? 0} de {grupos.total} parejas evaluador/evaluado
                        </span>
                        {grupos.links.length > 3 && (
                            <div className="flex flex-wrap gap-1">
                                {grupos.links.map((link, index) => (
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

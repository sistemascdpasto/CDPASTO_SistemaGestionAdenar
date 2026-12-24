import HeadingSmall from '@/components/heading-small';
import { KpiCard, KpiCardGrid } from '@/components/kpi-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, ChevronDown, ClipboardList, ListTodo, LoaderCircle, Target, Users } from 'lucide-react';
import { useRef, useState } from 'react';
import { Area, AreaChart, Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Seguridad', href: '/modules/seguridad' },
    { title: 'Evaluaciones OWD', href: '/modules/seguridad/evaluaciones-owd' },
    { title: 'Indicadores', href: '/modules/seguridad/evaluaciones-owd-indicadores' },
];

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
const MESES_ABREV = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

function formatearPeriodo(periodo: string): string {
    const [anio, mes] = periodo.split('-').map(Number);
    return `${MESES_ABREV[mes - 1]} ${anio}`;
}

interface Resumen {
    colaboradores_evaluados: number;
    cumplen_owd: number;
    no_cumplen_owd: number;
    porcentaje_cumplimiento: number;
    total_preguntas: number;
    total_preguntas_ok: number;
    total_preguntas_no_conformes: number;
    total_planes_accion: number;
    planes_vencidos: number;
}

interface UltimaEvaluacion {
    id: number;
    fecha_evaluacion: string | null;
    pillar: string | null;
    agencia: string | null;
    total_preguntas: number;
    preguntas_ok: number;
    preguntas_no_ok: number;
    colaborador: { nombres: string; apellidos: string } | null;
}

interface ColaboradorCumplimiento {
    id: number;
    nombres: string;
    apellidos: string;
    cedula: string;
    porcentaje: number;
    cumple: boolean;
    total_preguntas: number;
    preguntas_no_conformes: number;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface ColaboradoresCumplimientoPaginator {
    data: ColaboradorCumplimiento[];
    links: PaginationLink[];
    total: number;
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

interface HistorialOwdRow {
    id: number;
    proceso: string | null;
    actividad: string | null;
    tarea: string | null;
    puntuacion: string | null;
    evaluacion_owd: {
        id: number;
        fecha_evaluacion: string | null;
        pillar: string | null;
        agencia: string | null;
    };
}

interface HistorialOwdPaginator {
    data: HistorialOwdRow[];
    current_page: number;
    last_page: number;
    total: number;
}

function formatearFecha(fecha: string | null): string {
    if (!fecha) return '—';

    const fechaLocal = new Date(`${fecha.slice(0, 10)}T00:00:00`);

    return Number.isNaN(fechaLocal.getTime()) ? fecha : fechaLocal.toLocaleDateString('es-CO');
}

export default function EvaluacionesOwdIndicadores({
    filtros,
    resumen,
    ultimasEvaluaciones,
    colaboradoresCumplimiento,
    cumplimientoPorPillar,
    cumplimientoPorAgencia,
    cumplimientoPorProceso,
    tareasMasIncumplidas,
    evaluacionesPorMes,
}: {
    filtros: { mes: number; anio: number };
    resumen: Resumen;
    ultimasEvaluaciones: UltimaEvaluacion[];
    colaboradoresCumplimiento: ColaboradoresCumplimientoPaginator;
    cumplimientoPorPillar: GrupoCumplimiento[];
    cumplimientoPorAgencia: GrupoCumplimiento[];
    cumplimientoPorProceso: GrupoCumplimiento[];
    tareasMasIncumplidas: TareaIncumplimiento[];
    evaluacionesPorMes: { periodo: string; cantidad: number }[];
}) {
    const [historialOpen, setHistorialOpen] = useState(false);
    const [colaboradorSeleccionado, setColaboradorSeleccionado] = useState<ColaboradorCumplimiento | null>(null);
    const [historial, setHistorial] = useState<HistorialOwdPaginator | null>(null);
    const [historialCargando, setHistorialCargando] = useState(false);
    const [historialError, setHistorialError] = useState<string | null>(null);
    const historialRequest = useRef<AbortController | null>(null);

    const cambiarFiltro = (cambios: Partial<{ mes: number; anio: number }>) => {
        historialRequest.current?.abort();
        setHistorialOpen(false);
        setColaboradorSeleccionado(null);
        router.get(route('seguridad.evaluaciones-owd.indicadores'), { ...filtros, ...cambios, page: 1 }, { preserveState: true, replace: true });
    };

    const cargarHistorial = async (colaborador: ColaboradorCumplimiento, pagina = 1) => {
        historialRequest.current?.abort();
        const controller = new AbortController();
        historialRequest.current = controller;
        setHistorialCargando(true);
        setHistorialError(null);
        setHistorial(null);

        try {
            const url = route('seguridad.evaluaciones-owd.cumplimiento.historial', {
                colaborador: colaborador.id,
                mes: filtros.mes,
                anio: filtros.anio,
                page: pagina,
            });
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });

            if (!response.ok) {
                throw new Error('No fue posible cargar el historial OWD.');
            }

            const resultado = (await response.json()) as { historial: HistorialOwdPaginator };
            setHistorial(resultado.historial);
        } catch (error) {
            if (error instanceof Error && error.name === 'AbortError') return;
            setHistorialError(error instanceof Error ? error.message : 'No fue posible cargar el historial OWD.');
        } finally {
            if (historialRequest.current === controller) {
                setHistorialCargando(false);
            }
        }
    };

    const abrirHistorial = (colaborador: ColaboradorCumplimiento) => {
        setColaboradorSeleccionado(colaborador);
        setHistorialOpen(true);
        void cargarHistorial(colaborador);
    };

    const kpis = [
        { label: 'Colaboradores evaluados', valor: resumen.colaboradores_evaluados, icon: Users, color: '#3F7A22' },
        {
            label: 'Cumplen OWD (100%)',
            valor: `${resumen.porcentaje_cumplimiento}% (${resumen.cumplen_owd}/${resumen.colaboradores_evaluados})`,
            icon: Target,
            color: '#0369A1',
        },
        { label: 'Preguntas no conformes', valor: resumen.total_preguntas_no_conformes, icon: AlertTriangle, color: '#B91C1C' },
        { label: 'Planes de acción', valor: resumen.total_planes_accion, icon: ListTodo, color: '#B45309' },
    ];

    const datosTendencia = evaluacionesPorMes.map((fila) => ({ ...fila, etiqueta: formatearPeriodo(fila.periodo) }));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Indicadores OWD" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <HeadingSmall
                        title="Indicadores OWD"
                        description="Cumplimiento del programa de Observación de Trabajo Seguro (últimos 3 meses)."
                        pageTitle
                    />
                    <div className="flex gap-2">
                        <Select value={String(filtros.mes)} onValueChange={(v) => cambiarFiltro({ mes: Number(v) })}>
                            <SelectTrigger className="w-40">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {MESES.map((mes, index) => (
                                    <SelectItem key={mes} value={String(index + 1)}>
                                        {mes}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Select value={String(filtros.anio)} onValueChange={(v) => cambiarFiltro({ anio: Number(v) })}>
                            <SelectTrigger className="w-28">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {[filtros.anio - 1, filtros.anio, filtros.anio + 1].map((anio) => (
                                    <SelectItem key={anio} value={String(anio)}>
                                        {anio}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                <KpiCardGrid className="sm:grid-cols-2 lg:grid-cols-4">
                    {kpis.map((kpi) => (
                        <KpiCard key={kpi.label} label={kpi.label} value={kpi.valor} icon={kpi.icon} color={kpi.color} />
                    ))}
                </KpiCardGrid>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Cumplimiento por Pillar</CardTitle>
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
                                        <Tooltip />
                                        <Bar dataKey="porcentaje" fill="#3F7A22" radius={[4, 4, 0, 0]} />
                                    </BarChart>
                                </ResponsiveContainer>
                            )}
                        </CardContent>
                    </Card>

                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Evaluaciones — últimos 6 meses</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ResponsiveContainer width="100%" height={260}>
                                <AreaChart data={datosTendencia}>
                                    <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                    <XAxis dataKey="etiqueta" tick={{ fontSize: 12 }} />
                                    <YAxis allowDecimals={false} tick={{ fontSize: 12 }} />
                                    <Tooltip />
                                    <Area type="monotone" dataKey="cantidad" stroke="#0369A1" fill="#0369A1" fillOpacity={0.2} />
                                </AreaChart>
                            </ResponsiveContainer>
                        </CardContent>
                    </Card>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card className="border-sidebar-border/70 dark:border-sidebar-border">
                        <CardHeader>
                            <CardTitle className="text-muted-foreground text-sm font-medium">Cumplimiento por agencia</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {cumplimientoPorAgencia.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-sm">Sin datos para este período.</p>
                            ) : (
                                <ResponsiveContainer width="100%" height={220}>
                                    <BarChart data={cumplimientoPorAgencia}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="grupo" tick={{ fontSize: 12 }} interval={0} angle={-20} textAnchor="end" height={60} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 12 }} unit="%" />
                                        <Tooltip />
                                        <Bar dataKey="porcentaje" fill="#0369A1" radius={[4, 4, 0, 0]} />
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
                                <ResponsiveContainer width="100%" height={220}>
                                    <BarChart data={cumplimientoPorProceso}>
                                        <CartesianGrid strokeDasharray="3 3" className="stroke-muted" />
                                        <XAxis dataKey="grupo" tick={{ fontSize: 12 }} interval={0} angle={-20} textAnchor="end" height={60} />
                                        <YAxis allowDecimals={false} tick={{ fontSize: 12 }} unit="%" />
                                        <Tooltip />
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
                                <ResponsiveContainer width="100%" height={260}>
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

                <div>
                    <p className="text-foreground mb-2 text-sm font-medium">Últimas evaluaciones</p>
                    <div className="border-sidebar-border/70 dark:border-sidebar-border rounded-lg border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Fecha</TableHead>
                                    <TableHead>Colaborador</TableHead>
                                    <TableHead>Pillar</TableHead>
                                    <TableHead>Agencia</TableHead>
                                    <TableHead>Resultado</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {ultimasEvaluaciones.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={5} className="text-muted-foreground py-6 text-center">
                                            Sin evaluaciones en este período.
                                        </TableCell>
                                    </TableRow>
                                )}
                                {ultimasEvaluaciones.map((evaluacion) => (
                                    <TableRow key={evaluacion.id}>
                                        <TableCell className="font-medium">
                                            <Link
                                                href={route('seguridad.evaluaciones-owd.show', evaluacion.id)}
                                                className="text-primary hover:underline"
                                            >
                                                {evaluacion.fecha_evaluacion ? new Date(evaluacion.fecha_evaluacion).toLocaleDateString() : '—'}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            {evaluacion.colaborador ? `${evaluacion.colaborador.nombres} ${evaluacion.colaborador.apellidos}` : '—'}
                                        </TableCell>
                                        <TableCell>{evaluacion.pillar ?? '—'}</TableCell>
                                        <TableCell>{evaluacion.agencia ?? '—'}</TableCell>
                                        <TableCell>
                                            <CheckCircle2 className="mr-1 inline size-3.5 text-emerald-600" />
                                            {evaluacion.preguntas_ok}/{evaluacion.total_preguntas} OK
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </div>

                <div>
                    <p className="text-foreground mb-2 text-sm font-medium">
                        <ClipboardList className="mr-1 inline size-4" />
                        Cumplimiento OWD por colaborador
                        <span className="text-muted-foreground ml-1 text-xs font-normal">({colaboradoresCumplimiento.total} evaluados)</span>
                    </p>
                    <div className="border-sidebar-border/70 dark:border-sidebar-border rounded-lg border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Colaborador</TableHead>
                                    <TableHead>Cumplimiento</TableHead>
                                    <TableHead>No conformes</TableHead>
                                    <TableHead>Estado</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {colaboradoresCumplimiento.data.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={4} className="text-muted-foreground py-6 text-center">
                                            No hay colaboradores evaluados en este período.
                                        </TableCell>
                                    </TableRow>
                                )}
                                {colaboradoresCumplimiento.data.map((c) => (
                                    <TableRow key={c.id}>
                                        <TableCell>
                                            <button
                                                type="button"
                                                className="text-primary focus-visible:ring-ring flex items-center gap-2 text-left hover:underline focus-visible:rounded-sm focus-visible:ring-2 focus-visible:outline-hidden"
                                                aria-expanded={historialOpen && colaboradorSeleccionado?.id === c.id}
                                                onClick={() => abrirHistorial(c)}
                                            >
                                                <ChevronDown
                                                    className={`size-4 transition-transform ${historialOpen && colaboradorSeleccionado?.id === c.id ? 'rotate-180' : ''}`}
                                                />
                                                {c.nombres} {c.apellidos} — {c.cedula}
                                            </button>
                                        </TableCell>
                                        <TableCell>{c.porcentaje}%</TableCell>
                                        <TableCell>{c.preguntas_no_conformes}</TableCell>
                                        <TableCell>
                                            <Badge variant={c.cumple ? 'default' : 'destructive'}>{c.cumple ? 'Cumple' : 'No cumple'}</Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>

                    {colaboradoresCumplimiento.links.length > 3 && (
                        <div className="mt-2 flex flex-wrap gap-1">
                            {colaboradoresCumplimiento.links.map((link, index) => (
                                <Button key={index} variant={link.active ? 'default' : 'outline'} size="sm" disabled={!link.url} asChild={!!link.url}>
                                    {link.url ? (
                                        <Link href={link.url} preserveScroll dangerouslySetInnerHTML={{ __html: link.label }} />
                                    ) : (
                                        <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                    )}
                                </Button>
                            ))}
                        </div>
                    )}
                </div>

                <Sheet
                    open={historialOpen}
                    onOpenChange={(open) => {
                        setHistorialOpen(open);
                        if (!open) historialRequest.current?.abort();
                    }}
                >
                    <SheetContent side="right" className="w-full overflow-y-auto sm:max-w-3xl">
                        <SheetHeader className="border-border/70 border-b pr-8 pb-3">
                            <SheetTitle>Historial de evaluaciones OWD</SheetTitle>
                            <SheetDescription>
                                {colaboradorSeleccionado
                                    ? `${colaboradorSeleccionado.nombres} ${colaboradorSeleccionado.apellidos} · ${colaboradorSeleccionado.cedula} · ${MESES[filtros.mes - 1]} ${filtros.anio} (últimos 3 meses)`
                                    : 'Historial de evaluaciones del colaborador.'}
                            </SheetDescription>
                        </SheetHeader>
                        {colaboradorSeleccionado && (
                            <div className="mt-4 space-y-4">
                                {historialCargando ? (
                                    <div className="text-muted-foreground flex items-center justify-center gap-2 py-10 text-sm">
                                        <LoaderCircle className="size-4 animate-spin" />
                                        Cargando historial...
                                    </div>
                                ) : historialError ? (
                                    <div className="border-destructive/40 space-y-3 rounded-lg border p-4 text-sm">
                                        <p className="text-destructive">{historialError}</p>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => void cargarHistorial(colaboradorSeleccionado)}
                                        >
                                            Reintentar
                                        </Button>
                                    </div>
                                ) : (
                                    <>
                                        <div className="overflow-x-auto rounded-lg border">
                                            <Table>
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>Fecha</TableHead>
                                                        <TableHead>Pilar</TableHead>
                                                        <TableHead>Proceso</TableHead>
                                                        <TableHead>Tarea</TableHead>
                                                        <TableHead>Resultado</TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {!historial || historial.data.length === 0 ? (
                                                        <TableRow>
                                                            <TableCell colSpan={5} className="text-muted-foreground py-8 text-center">
                                                                No hay evaluaciones para este colaborador en el período seleccionado.
                                                            </TableCell>
                                                        </TableRow>
                                                    ) : (
                                                        historial.data.map((pregunta) => (
                                                            <TableRow key={pregunta.id}>
                                                                <TableCell>
                                                                    <Link
                                                                        href={route('seguridad.evaluaciones-owd.show', pregunta.evaluacion_owd.id)}
                                                                        className="text-primary font-medium hover:underline"
                                                                    >
                                                                        {formatearFecha(pregunta.evaluacion_owd.fecha_evaluacion)}
                                                                    </Link>
                                                                </TableCell>
                                                                <TableCell>{pregunta.evaluacion_owd.pillar ?? '—'}</TableCell>
                                                                <TableCell>{pregunta.proceso ?? '—'}</TableCell>
                                                                <TableCell className="max-w-xs truncate">{pregunta.tarea ?? '—'}</TableCell>
                                                                <TableCell>
                                                                    <Badge
                                                                        variant={
                                                                            pregunta.puntuacion === 'OK'
                                                                                ? 'default'
                                                                                : pregunta.puntuacion === 'Not Applicable'
                                                                                  ? 'secondary'
                                                                                  : 'destructive'
                                                                        }
                                                                    >
                                                                        {pregunta.puntuacion ?? '—'}
                                                                    </Badge>
                                                                </TableCell>
                                                            </TableRow>
                                                        ))
                                                    )}
                                                </TableBody>
                                            </Table>
                                        </div>
                                        {historial && historial.last_page > 1 && (
                                            <div className="flex items-center justify-between">
                                                <span className="text-muted-foreground text-xs">
                                                    Página {historial.current_page} de {historial.last_page} · {historial.total} preguntas
                                                </span>
                                                <div className="flex gap-2">
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={historial.current_page <= 1}
                                                        onClick={() => void cargarHistorial(colaboradorSeleccionado, historial.current_page - 1)}
                                                    >
                                                        Anterior
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={historial.current_page >= historial.last_page}
                                                        onClick={() => void cargarHistorial(colaboradorSeleccionado, historial.current_page + 1)}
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
        </AppLayout>
    );
}

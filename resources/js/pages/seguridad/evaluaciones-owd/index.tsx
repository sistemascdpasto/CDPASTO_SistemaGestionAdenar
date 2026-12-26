import HeadingSmall from '@/components/heading-small';
import { IconActionButton } from '@/components/icon-action-button';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import AppLayout from '@/layouts/app-layout';
import { ImportarEvaluacionesOwdDialog } from '@/pages/seguridad/evaluaciones-owd/importar-dialog';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Download, Eye, Upload } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Seguridad', href: '/modules/seguridad' },
    { title: 'Evaluaciones OWD', href: '/modules/seguridad/evaluaciones-owd' },
];

const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

interface EvaluacionResumen {
    id: number;
    fecha_evaluacion: string | null;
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
}

interface Filtros {
    [key: string]: string | undefined;
    colaborador?: string;
    evaluador?: string;
    mes?: string;
    anio?: string;
    bu?: string;
    pais?: string;
    region?: string;
    uen?: string;
    agencia?: string;
    type?: string;
    pillar?: string;
    proceso?: string;
    actividad?: string;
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
    const mesActual = String(new Date().getMonth() + 1);
    const anioActual = String(new Date().getFullYear());
    const vacio: Filtros = {
        colaborador: '',
        evaluador: '',
        mes: mesActual,
        anio: anioActual,
        bu: '',
        pais: '',
        region: '',
        uen: '',
        agencia: '',
        type: '',
        pillar: '',
        proceso: '',
        actividad: '',
        puntuacion: '',
        plan_accion: '',
    };
    const [form, setForm] = useState<Filtros>({ ...vacio, ...filters });
    const [grupoExpandido, setGrupoExpandido] = useState<string | null>(null);
    const isFirst = useRef(true);
    const debouncedForm = useDebouncedValue(form, 400);

    useEffect(() => {
        setForm((current) => {
            if (current.mes === filters.mes && current.anio === filters.anio) return current;

            return { ...current, mes: filters.mes, anio: filters.anio };
        });
    }, [filters.mes, filters.anio]);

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

    const exportUrl = (ruta: string) => route(ruta, { ...form });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Evaluaciones OWD" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <HeadingSmall
                        title="Evaluaciones OWD"
                        description="Observaciones de trabajo seguro importadas desde Excel, una fila por pregunta evaluada."
                        pageTitle
                    />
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
                </div>

                <form className="grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-6">
                    <Input
                        placeholder="Colaborador (nombre o QR)"
                        className="col-span-2"
                        value={form.colaborador}
                        onChange={(e) => setForm({ ...form, colaborador: e.target.value })}
                    />
                    <Input
                        placeholder="Evaluador (nombre o QR)"
                        className="col-span-2"
                        value={form.evaluador}
                        onChange={(e) => setForm({ ...form, evaluador: e.target.value })}
                    />
                    <Select value={form.mes || mesActual} onValueChange={set('mes')}>
                        <SelectTrigger>
                            <SelectValue placeholder="Mes" />
                        </SelectTrigger>
                        <SelectContent>
                            {MESES.map((mes, index) => (
                                <SelectItem key={mes} value={String(index + 1)}>
                                    {mes}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Input
                        type="number"
                        min={2000}
                        max={2100}
                        placeholder="Año"
                        value={form.anio}
                        onChange={(e) => setForm({ ...form, anio: e.target.value })}
                    />

                    <Select value={form.type || 'todos'} onValueChange={set('type')}>
                        <SelectTrigger>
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
                    <Select value={form.pillar || 'todos'} onValueChange={set('pillar')}>
                        <SelectTrigger>
                            <SelectValue placeholder="Pillar" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="todos">Todos los pillares</SelectItem>
                            {catalogos.pillar.map((v) => (
                                <SelectItem key={v} value={v}>
                                    {v}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Input placeholder="Proceso" value={form.proceso} onChange={(e) => setForm({ ...form, proceso: e.target.value })} />
                    <Input placeholder="Actividad" value={form.actividad} onChange={(e) => setForm({ ...form, actividad: e.target.value })} />
                    <Select value={form.puntuacion || 'todos'} onValueChange={set('puntuacion')}>
                        <SelectTrigger>
                            <SelectValue placeholder="Puntuación" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="todos">Todas</SelectItem>
                            <SelectItem value="OK">OK</SelectItem>
                            <SelectItem value="No OK">No OK</SelectItem>
                            <SelectItem value="Not Applicable">Not Applicable</SelectItem>
                        </SelectContent>
                    </Select>

                    <div className="col-span-2 flex gap-2 md:col-span-4 lg:col-span-6">
                        <Button type="button" variant="outline" onClick={limpiarFiltros}>
                            Limpiar
                        </Button>
                    </div>
                </form>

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

                <div className="border-sidebar-border/70 dark:border-sidebar-border overflow-x-auto rounded-lg border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Fecha</TableHead>
                                <TableHead>Evaluado</TableHead>
                                <TableHead>Evaluador</TableHead>
                                <TableHead>Pillar</TableHead>
                                <TableHead>Proceso / Tarea</TableHead>
                                <TableHead>Puntuación</TableHead>
                                <TableHead>Plan de acción</TableHead>
                                <TableHead className="text-right">Acciones</TableHead>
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
                                        <TableRow>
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
                                                                <TableHead>Fecha</TableHead>
                                                                <TableHead>Pillar</TableHead>
                                                                <TableHead>Preguntas coincidentes</TableHead>
                                                                <TableHead className="text-right">Acciones</TableHead>
                                                            </TableRow>
                                                        </TableHeader>
                                                        <TableBody>
                                                            {grupo.evaluaciones.map((evaluacion) => (
                                                                <TableRow key={evaluacion.id}>
                                                                    <TableCell>
                                                                        {evaluacion.fecha_evaluacion
                                                                            ? new Date(evaluacion.fecha_evaluacion).toLocaleString()
                                                                            : '—'}
                                                                    </TableCell>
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

                {grupos.links.length > 3 && (
                    <div className="flex flex-wrap gap-1">
                        {grupos.links.map((link, index) => (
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
        </AppLayout>
    );
}

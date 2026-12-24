import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import InputError from '@/components/input-error';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { CalendarDays, CheckCircle2, Clock3, Search, UserRound, XCircle } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Gente', href: '/modules/gente' },
    { title: 'Ausentismo UC', href: '/modules/gente/ausentismo' },
];

const MESES = [
    { value: 1, label: 'Enero' },
    { value: 2, label: 'Febrero' },
    { value: 3, label: 'Marzo' },
    { value: 4, label: 'Abril' },
    { value: 5, label: 'Mayo' },
    { value: 6, label: 'Junio' },
    { value: 7, label: 'Julio' },
    { value: 8, label: 'Agosto' },
    { value: 9, label: 'Septiembre' },
    { value: 10, label: 'Octubre' },
    { value: 11, label: 'Noviembre' },
    { value: 12, label: 'Diciembre' },
];

interface AusentismoRow {
    id: number;
    cedula: string | null;
    nombre_completo: string;
    cargo: string | null;
    fechas_programadas: string[];
    fechas_sin_entrada: string[];
    estado_ok: boolean;
    estado_label: string;
    es_manual: boolean;
    observacion: string | null;
}

interface Filters {
    mes: number;
    anio: number;
    search: string;
}

interface Props {
    colaboradores: AusentismoRow[];
    filters: Filters;
    puede_editar: boolean;
}

export default function AusentismoIndex({ colaboradores, filters, puede_editar }: Props) {
    const [mes, setMes] = useState(String(filters.mes));
    const [anio, setAnio] = useState(String(filters.anio));
    const [search, setSearch] = useState(filters.search);
    const [editando, setEditando] = useState<AusentismoRow | null>(null);
    const form = useForm({
        colaborador_id: 0,
        mes: filters.mes,
        anio: filters.anio,
        manual: true,
        ausentismo_ok: true,
        ausentismo_observacion: '',
    });

    const consultar = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        router.get(
            '/modules/gente/ausentismo',
            { mes, anio, search },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const abrirEdicion = (colaborador: AusentismoRow) => {
        form.clearErrors();
        form.setData({
            colaborador_id: colaborador.id,
            mes: filters.mes,
            anio: filters.anio,
            manual: true,
            ausentismo_ok: colaborador.estado_ok,
            ausentismo_observacion: colaborador.observacion ?? '',
        });
        setEditando(colaborador);
    };

    const guardar = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.post('/modules/gente/ausentismo/actualizar', {
            preserveScroll: true,
            onSuccess: () => setEditando(null),
        });
    };

    const restablecerAutomatico = (colaborador: AusentismoRow) => {
        router.post(
            '/modules/gente/ausentismo/actualizar',
            {
                colaborador_id: colaborador.id,
                mes: filters.mes,
                anio: filters.anio,
                manual: false,
            },
            { preserveScroll: true },
        );
        setEditando(null);
    };

    const cantidadManual = colaboradores.filter((colaborador) => colaborador.es_manual).length;
    const cantidadAusencias = colaboradores.filter((colaborador) => !colaborador.estado_ok).length;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Ausentismo UC - Módulo Gente" />

            <div className="space-y-6 p-6">
                <div className="rounded-xl border border-amber-200 bg-gradient-to-r from-amber-500/10 via-amber-500/5 to-transparent p-6 shadow-sm dark:border-amber-900/50 dark:from-amber-950/20">
                    <div className="flex items-start gap-3">
                        <CalendarDays className="mt-1 h-6 w-6 text-amber-600 dark:text-amber-400" />
                        <div>
                            <h1 className="text-2xl font-bold tracking-tight text-foreground">Ausentismo UC</h1>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Planeación identifica los días programados; GeoVictoria confirma la entrada.
                                Una fecha programada sin entrada da 0%, salvo que exista una captura manual.
                            </p>
                        </div>
                    </div>
                </div>

                <form onSubmit={consultar} className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div className="grid gap-2">
                        <label htmlFor="ausentismo-mes" className="text-sm font-medium">Mes</label>
                        <Select value={mes} onValueChange={setMes}>
                            <SelectTrigger id="ausentismo-mes" className="w-full sm:w-44">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {MESES.map((item) => (
                                    <SelectItem key={item.value} value={String(item.value)}>{item.label}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="grid gap-2">
                        <label htmlFor="ausentismo-anio" className="text-sm font-medium">Año</label>
                        <Input
                            id="ausentismo-anio"
                            type="number"
                            min={2000}
                            max={2100}
                            value={anio}
                            onChange={(event) => setAnio(event.target.value)}
                            className="w-full sm:w-32"
                        />
                    </div>
                    <div className="grid flex-1 gap-2">
                        <label htmlFor="ausentismo-buscar" className="text-sm font-medium">Buscar colaborador</label>
                        <div className="relative">
                            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                id="ausentismo-buscar"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Nombre, cédula o cargo"
                                className="pl-9"
                            />
                        </div>
                    </div>
                    <Button type="submit">Consultar</Button>
                </form>

                <div className="grid gap-4 sm:grid-cols-3">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-sm font-medium text-muted-foreground">Colaboradores UC</CardTitle>
                            <UserRound className="h-4 w-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent><div className="text-2xl font-bold">{colaboradores.length}</div></CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-sm font-medium text-muted-foreground">Con resultado 0%</CardTitle>
                            <XCircle className="h-4 w-4 text-red-500" />
                        </CardHeader>
                        <CardContent><div className="text-2xl font-bold">{cantidadAusencias}</div></CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-sm font-medium text-muted-foreground">Capturas manuales</CardTitle>
                            <Clock3 className="h-4 w-4 text-blue-500" />
                        </CardHeader>
                        <CardContent><div className="text-2xl font-bold">{cantidadManual}</div></CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Resultado mensual · {MESES[filters.mes - 1]?.label} {filters.anio}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Colaborador</TableHead>
                                        <TableHead>Programación UC</TableHead>
                                        <TableHead>Días sin Entrada</TableHead>
                                        <TableHead>Resultado</TableHead>
                                        <TableHead>Observación</TableHead>
                                        {puede_editar && <TableHead className="text-right">Acciones</TableHead>}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {colaboradores.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={puede_editar ? 6 : 5} className="h-24 text-center text-muted-foreground">
                                                No hay colaboradores para los filtros seleccionados.
                                            </TableCell>
                                        </TableRow>
                                    ) : colaboradores.map((colaborador) => (
                                        <TableRow key={colaborador.id}>
                                            <TableCell>
                                                <div className="font-medium">{colaborador.nombre_completo}</div>
                                                <div className="text-xs text-muted-foreground">
                                                    {colaborador.cedula || 'Sin cédula'} · {colaborador.cargo || 'Sin cargo'}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                {colaborador.fechas_programadas.length > 0
                                                    ? colaborador.fechas_programadas.map((fecha) => fecha.slice(5).split('-').reverse().join('/')).join(', ')
                                                    : <span className="text-muted-foreground">Sin programación</span>}
                                            </TableCell>
                                            <TableCell>
                                                {colaborador.fechas_sin_entrada.length > 0
                                                    ? <span className="text-red-600 dark:text-red-400">
                                                        {colaborador.fechas_sin_entrada.map((fecha) => fecha.slice(5).split('-').reverse().join('/')).join(', ')}
                                                    </span>
                                                    : colaborador.fechas_programadas.length > 0
                                                        ? <span className="inline-flex items-center gap-1 text-emerald-600 dark:text-emerald-400">
                                                            <CheckCircle2 className="h-4 w-4" /> Entrada registrada
                                                        </span>
                                                        : <span className="text-muted-foreground">N/A</span>}
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center gap-2">
                                                    <Badge variant={colaborador.estado_ok ? 'default' : 'destructive'}>
                                                        {colaborador.estado_label}
                                                    </Badge>
                                                    <Badge variant="outline">{colaborador.es_manual ? 'Manual' : 'Automático'}</Badge>
                                                </div>
                                            </TableCell>
                                            <TableCell className="max-w-xs whitespace-normal text-sm text-muted-foreground">
                                                {colaborador.observacion || '—'}
                                            </TableCell>
                                            {puede_editar && (
                                                <TableCell className="text-right">
                                                    <Button variant="outline" size="sm" onClick={() => abrirEdicion(colaborador)}>
                                                        {colaborador.es_manual ? 'Editar' : 'Capturar'}
                                                    </Button>
                                                    {colaborador.es_manual && (
                                                        <Button
                                                            variant="ghost"
                                                            size="sm"
                                                            className="ml-1"
                                                            onClick={() => restablecerAutomatico(colaborador)}
                                                        >
                                                            Automático
                                                        </Button>
                                                    )}
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <Dialog
                open={editando !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEditando(null);
                        form.clearErrors();
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Captura manual de Ausentismo</DialogTitle>
                        <DialogDescription>
                            {editando?.nombre_completo} · {MESES[filters.mes - 1]?.label} {filters.anio}.
                            Esta captura prevalece sobre Planeación y GeoVictoria hasta restablecer el cálculo automático.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={guardar} className="space-y-4">
                        <InputError message={form.errors.mes} />
                        <div className="grid gap-2">
                            <label htmlFor="ausentismo-estado" className="text-sm font-medium">Resultado manual</label>
                            <Select
                                value={form.data.ausentismo_ok ? '100' : '0'}
                                onValueChange={(value) => form.setData('ausentismo_ok', value === '100')}
                                disabled={form.processing}
                            >
                                <SelectTrigger id="ausentismo-estado"><SelectValue /></SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="100">100% — Cumple</SelectItem>
                                    <SelectItem value="0">0% — No cumple</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={form.errors.ausentismo_ok} />
                        </div>
                        <div className="grid gap-2">
                            <label htmlFor="ausentismo-observacion" className="text-sm font-medium">Observación (opcional)</label>
                            <Textarea
                                id="ausentismo-observacion"
                                value={form.data.ausentismo_observacion}
                                onChange={(event) => form.setData('ausentismo_observacion', event.target.value)}
                                maxLength={2000}
                                rows={4}
                                disabled={form.processing}
                            />
                            <InputError message={form.errors.ausentismo_observacion} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={form.processing}
                                onClick={() => setEditando(null)}
                            >
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Guardando...' : 'Guardar Ausentismo'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

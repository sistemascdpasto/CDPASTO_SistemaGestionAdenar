import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, ChevronRight, ClipboardCheck, Eye, Filter, Pencil, Truck, Users } from 'lucide-react';
import { useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface Tripulante {
    nombres: string;
    cedula: string;
    cargo: string;
}

interface VehiculoAsignado {
    modulacion_id: number;
    modulacion_item_id: number;
    placa: string;
    placa_adicional: string | null;
    centro: string;
    fecha: string;
    tripulantes: Tripulante[];
    inspeccion_id: number | null;
    inspeccion_asignacion_id: number | null;
    inspeccion_completada: boolean;
    inspeccion_realizada_por: string | null;
    jornada_vencida: boolean;
    puede_diligenciar: boolean;
    puede_editar: boolean;
}

interface Props {
    vehiculos_asignados: VehiculoAsignado[];
    fecha: string;
    hoy: string;
    sin_colaborador: boolean;
    colaborador_nombre?: string;
}

// ─── Helpers ──────────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
];

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

// ─── Configuración de estados ─────────────────────────────────────────────────

type Estado = 'completada' | 'pendiente' | 'vencida';

function estadoDeVehiculo(v: VehiculoAsignado): Estado {
    if (v.inspeccion_completada) return 'completada';
    if (v.jornada_vencida) return 'vencida';
    return 'pendiente';
}

const ESTADO_CONFIG = {
    completada: {
        label: 'Realizado',
    },
    pendiente: {
        label: 'Pendiente',
    },
    vencida: {
        label: 'No realizada',
    },
} as const;

// ─── Página ───────────────────────────────────────────────────────────────────

export default function Inspecciones5sIndex({ vehiculos_asignados, fecha, hoy, sin_colaborador, colaborador_nombre }: Props) {
    const { props } = usePage<{ flash?: { error?: string; success?: string } }>();
    const flashError = props.flash?.error;

    const [filtroConductor, setFiltroConductor] = useState('');
    const [filtroPlaca, setFiltroPlaca] = useState('');

    const completadas = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'completada');
    const pendientes = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'pendiente');
    const vencidas = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'vencida');
    const ordenEstados: Record<Estado, number> = { pendiente: 0, completada: 1, vencida: 2 };

    const vehiculosFiltrados = [...vehiculos_asignados]
        .filter((v) => {
            if (filtroPlaca && !v.placa.toUpperCase().includes(filtroPlaca.toUpperCase())) return false;
            if (filtroConductor) {
                const q = filtroConductor.trim().toLowerCase();
                if (!v.tripulantes.some((conductor) => conductor.nombres.toLowerCase().includes(q) || conductor.cedula.toLowerCase().includes(q))) {
                    return false;
                }
            }
            return true;
        })
        .sort((a, b) => b.fecha.localeCompare(a.fecha) || ordenEstados[estadoDeVehiculo(a)] - ordenEstados[estadoDeVehiculo(b)]);

    const ordenados = vehiculosFiltrados;

    const cambiarFecha = (nuevaFecha: string) => {
        router.get(route('flota.inspecciones-5s.index'), { fecha: nuevaFecha }, { preserveScroll: true, replace: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Inspección 5S de Vehículos" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="border-border/70 bg-card shared-card page-title-card rounded-2xl border px-8 py-6 pt-6 pb-4 shadow-sm">
                    <div className="mb-4 flex items-center justify-between gap-4">
                        <div className="flex shrink-0 items-center gap-3">
                            <div
                                className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                style={{ background: 'var(--brand-green-gradient)' }}
                            >
                                <ClipboardCheck className="h-7 w-7 text-white" />
                            </div>
                            <div>
                                <h1 className="text-foreground text-2xl font-bold tracking-tight sm:text-3xl">Inspección 5S de Vehículos</h1>
                                <p className="text-muted-foreground mt-0.5 text-sm">
                                    {colaborador_nombre ? `Hola, ${colaborador_nombre}.` : 'Consulta las inspecciones asignadas a tu usuario.'}
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Flash de error (ej. intentó abrir formulario de otra fecha) */}
                {flashError && (
                    <div className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                        {flashError}
                    </div>
                )}

                <Card className="px-6 py-5">
                    <CardHeader className="flex-row items-center justify-between p-0 pb-3">
                        <span className="text-foreground flex items-center gap-1.5 text-xs font-semibold">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        <button
                            type="button"
                            onClick={() => cambiarFecha(fecha ? '' : hoy)}
                            className="text-primary inline-flex items-center gap-1 text-xs font-medium transition-colors hover:underline"
                        >
                            {fecha ? 'Mostrar todas las jornadas' : 'Ver solo hoy'}
                        </button>
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-3 p-0 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label htmlFor="fecha-inspeccion" className="text-foreground mb-1 block text-[11px] font-medium">
                                Fecha de jornada
                            </label>
                            <Input
                                id="fecha-inspeccion"
                                type="date"
                                value={fecha}
                                max={hoy}
                                onChange={(event) => cambiarFecha(event.target.value)}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div>
                            <label htmlFor="filtro-conductor" className="text-foreground mb-1 block text-[11px] font-medium">
                                Conductor
                            </label>
                            <Input
                                id="filtro-conductor"
                                type="text"
                                placeholder="Nombre o cédula del conductor…"
                                value={filtroConductor}
                                onChange={(e) => setFiltroConductor(e.target.value)}
                                className="h-9 text-sm"
                            />
                        </div>
                        <div>
                            <label htmlFor="filtro-placa" className="text-foreground mb-1 block text-[11px] font-medium">
                                Placa
                            </label>
                            <Input
                                id="filtro-placa"
                                type="text"
                                placeholder="ABC123…"
                                value={filtroPlaca}
                                onChange={(e) => setFiltroPlaca(e.target.value.toUpperCase())}
                                className="h-9 font-mono text-sm uppercase"
                                maxLength={8}
                            />
                        </div>
                    </CardContent>
                </Card>

                {/* Sin colaborador vinculado */}
                {sin_colaborador && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        Tu usuario no tiene un colaborador vinculado. Contacta al administrador para configurar tu perfil.
                    </div>
                )}

                {/* Sin vehículos */}
                {!sin_colaborador && vehiculos_asignados.length === 0 && (
                    <Card className="border-dashed">
                        <CardContent className="flex flex-col items-center justify-center gap-3 py-14 text-center">
                            <Truck className="text-muted-foreground/40 h-10 w-10" />
                            <div>
                                <p className="text-foreground font-medium">Sin vehículos asignados</p>
                                <p className="text-muted-foreground mt-1 text-sm">
                                    {fecha
                                        ? `No tienes vehículos programados para el ${formatFecha(fecha)}.`
                                        : 'No tienes jornadas asignadas hasta la fecha.'}
                                </p>
                            </div>
                            <p className="text-muted-foreground text-xs">Si crees que es un error, verifica la planeación en el módulo Reparto.</p>
                        </CardContent>
                    </Card>
                )}

                {ordenados.length > 0 && (
                    <Card className="shared-table-card">
                        <CardHeader className="shared-table-toolbar flex-row">
                            <div className="shared-table-heading">
                                <Users className="shared-table-title-icon h-4 w-4" />
                                <span className="shared-table-title">Inspecciones programadas de la jornada</span>
                            </div>
                            <span className="text-foreground text-xs font-normal">
                                {ordenados.length} programada{ordenados.length !== 1 ? 's' : ''}
                            </span>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableRow className="bg-muted">
                                            <TableHead>Fecha</TableHead>
                                            <TableHead>Vehículo</TableHead>
                                            <TableHead>Centro</TableHead>
                                            <TableHead>Estado</TableHead>
                                            <TableHead className="text-right">Acciones</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {ordenados.map((vehiculo) => {
                                            const estado = estadoDeVehiculo(vehiculo);
                                            const config = ESTADO_CONFIG[estado];

                                            return (
                                                <TableRow key={vehiculo.modulacion_item_id}>
                                                    <TableCell className="text-foreground whitespace-nowrap">{formatFecha(vehiculo.fecha)}</TableCell>
                                                    <TableCell className="text-foreground font-mono">
                                                        {vehiculo.placa}
                                                        {vehiculo.placa_adicional && (
                                                            <span className="ml-1 text-xs font-normal">+ {vehiculo.placa_adicional}</span>
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-foreground font-normal">{vehiculo.centro}</TableCell>
                                                    <TableCell className="text-foreground font-normal">{config.label}</TableCell>
                                                    <TableCell className="text-right">
                                                        {vehiculo.inspeccion_id !== null && (
                                                            <div className="inline-flex items-center gap-1">
                                                                {vehiculo.inspeccion_completada && (
                                                                    <Link
                                                                        href={
                                                                            vehiculo.inspeccion_asignacion_id !== null
                                                                                ? route('flota.inspecciones-5s.asignaciones.show', [
                                                                                      vehiculo.inspeccion_id,
                                                                                      vehiculo.inspeccion_asignacion_id,
                                                                                  ])
                                                                                : route('flota.inspecciones-5s.show', vehiculo.inspeccion_id)
                                                                        }
                                                                        className="text-muted-foreground hover:bg-muted hover:text-foreground inline-flex h-8 w-8 items-center justify-center rounded-md transition-colors"
                                                                        title="Ver detalle"
                                                                        aria-label={`Ver inspección ${vehiculo.placa}`}
                                                                    >
                                                                        <Eye className="h-4 w-4" />
                                                                    </Link>
                                                                )}
                                                                {!vehiculo.inspeccion_completada &&
                                                                    vehiculo.puede_diligenciar &&
                                                                    vehiculo.inspeccion_asignacion_id !== null && (
                                                                        <Link
                                                                            href={route('flota.inspecciones-5s.asignaciones.edit', [
                                                                                vehiculo.inspeccion_id,
                                                                                vehiculo.inspeccion_asignacion_id,
                                                                            ])}
                                                                            className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-8 items-center gap-1.5 rounded-lg px-3 text-xs font-medium transition-colors"
                                                                        >
                                                                            Diligenciar
                                                                        </Link>
                                                                    )}
                                                                {vehiculo.inspeccion_completada && vehiculo.puede_editar && estado !== 'vencida' && (
                                                                    <Link
                                                                        href={
                                                                            vehiculo.inspeccion_asignacion_id !== null
                                                                                ? route('flota.inspecciones-5s.asignaciones.edit', [
                                                                                      vehiculo.inspeccion_id,
                                                                                      vehiculo.inspeccion_asignacion_id,
                                                                                  ])
                                                                                : route('flota.inspecciones-5s.edit', vehiculo.inspeccion_id)
                                                                        }
                                                                        className="inline-flex h-8 items-center gap-1.5 rounded-md px-2.5 text-xs font-medium text-emerald-700 transition-colors hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950"
                                                                        title="Editar inspección"
                                                                        aria-label={`Editar inspección ${vehiculo.placa}`}
                                                                    >
                                                                        <Pencil className="h-4 w-4" />
                                                                        Editar
                                                                    </Link>
                                                                )}
                                                            </div>
                                                        )}
                                                        {vehiculo.inspeccion_id === null && estado === 'pendiente' && vehiculo.puede_diligenciar && (
                                                            <Link
                                                                href={route('flota.inspecciones-5s.create', {
                                                                    modulacion_item_id: vehiculo.modulacion_item_id,
                                                                    fecha: vehiculo.fecha,
                                                                })}
                                                                className="bg-primary text-primary-foreground hover:bg-primary/90 inline-flex h-8 items-center gap-1.5 rounded-lg px-3 text-xs font-medium transition-colors"
                                                            >
                                                                Diligenciar
                                                                <ChevronRight className="h-3.5 w-3.5" />
                                                            </Link>
                                                        )}
                                                        {vehiculo.inspeccion_id === null && estado === 'pendiente' && !vehiculo.puede_diligenciar && (
                                                            <span className="text-muted-foreground text-xs">Solo el conductor diligencia</span>
                                                        )}
                                                        {estado === 'vencida' && <span className="text-muted-foreground text-xs">Plazo vencido</span>}
                                                    </TableCell>
                                                </TableRow>
                                            );
                                        })}
                                    </TableBody>
                                </Table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {!sin_colaborador && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        {[
                            {
                                label: 'Realizadas',
                                cantidad: completadas.length,
                                estilo: 'border-green-200 bg-green-50 text-green-700 dark:border-green-800 dark:bg-green-900/20 dark:text-green-400',
                            },
                            {
                                label: 'Pendientes',
                                cantidad: pendientes.length,
                                estilo: 'border-amber-200 bg-amber-50 text-amber-700 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-400',
                            },
                            {
                                label: 'No realizadas',
                                cantidad: vencidas.length,
                                estilo: 'border-red-200 bg-red-50 text-red-700 dark:border-red-800 dark:bg-red-900/20 dark:text-red-400',
                            },
                        ].map((estado) => (
                            <Card key={estado.label} className={estado.estilo}>
                                <CardContent className="flex flex-col gap-0.5 p-4">
                                    <span className="text-xl font-semibold">{estado.cantidad}</span>
                                    <span className="text-xs">{estado.label}</span>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

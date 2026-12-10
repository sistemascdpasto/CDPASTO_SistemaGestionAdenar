import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarDays,
    CheckCircle2,
    ChevronRight,
    ClipboardCheck,
    Filter,
    Users,
    Truck,
    XCircle,
} from 'lucide-react';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';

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
    inspeccion_completada: boolean;
    inspeccion_realizada_por: string | null;
    jornada_vencida: boolean;
    puede_diligenciar: boolean;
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

function getDiaSemana(fecha: string): string {
    return new Date(fecha + 'T12:00:00').toLocaleDateString('es-CO', { weekday: 'long' });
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
        icono: <CheckCircle2 className="h-5 w-5" />,
        badge: 'Realizado',
        badgeClass:
            'bg-green-100 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400 dark:border-green-800',
    },
    pendiente: {
        icono: <AlertTriangle className="h-5 w-5" />,
        badge: 'Pendiente',
        badgeClass:
            'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800',
    },
    vencida: {
        icono: <XCircle className="h-5 w-5" />,
        badge: 'No realizada',
        badgeClass:
            'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/20 dark:text-red-400 dark:border-red-800',
    },
} as const;

// ─── Página ───────────────────────────────────────────────────────────────────

export default function Inspecciones5sIndex({
    vehiculos_asignados,
    fecha,
    hoy,
    sin_colaborador,
    colaborador_nombre,
}: Props) {
    const { props } = usePage<{ flash?: { error?: string; success?: string } }>();
    const flashError = props.flash?.error;

    const completadas = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'completada');
    const pendientes = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'pendiente');
    const vencidas = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'vencida');
    const ordenados = [...pendientes, ...completadas, ...vencidas];

    const cambiarFecha = (nuevaFecha: string) => {
        router.get(
            route('flota.inspecciones-5s.index'),
            { fecha: nuevaFecha },
            { preserveScroll: true, replace: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Inspección 5S de Vehículos" />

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
                                        Inspección 5S de Vehículos
                                    </h1>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        {colaborador_nombre
                                            ? `Hola, ${colaborador_nombre}. Consulta tus jornadas asignadas.`
                                            : 'Consulta las inspecciones asignadas a tu usuario.'}
                                    </p>
                                </div>
                            </div>
                            <div className="inline-flex items-center gap-2 self-start rounded-full border border-emerald-300/60 bg-emerald-500/10 px-3 py-1.5 text-xs font-semibold text-emerald-900 dark:border-emerald-700 dark:text-emerald-100 sm:self-center">
                                <CalendarDays className="h-4 w-4" />
                                <span className="capitalize">{getDiaSemana(fecha)}</span>
                                <span>·</span>
                                <span>{formatFecha(fecha)}</span>
                            </div>
                        </div>
                    </CardHeader>
                </Card>

                {/* Flash de error (ej. intentó abrir formulario de otra fecha) */}
                {flashError && (
                    <div className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                        {flashError}
                    </div>
                )}

                <Card className="px-6 py-5">
                    <CardHeader className="flex-row items-center justify-between p-0 pb-3">
                        <span className="flex items-center gap-1.5 text-xs font-semibold text-foreground">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {fecha !== hoy && (
                            <button
                                type="button"
                                onClick={() => cambiarFecha(hoy)}
                                className="inline-flex items-center gap-1 text-xs font-medium text-red-600 transition-colors hover:text-red-700 hover:underline dark:text-red-400"
                            >
                                Volver a hoy
                            </button>
                        )}
                    </CardHeader>
                    <CardContent className="grid grid-cols-1 gap-3 p-0 sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <label htmlFor="fecha-inspeccion" className="mb-1 block text-[11px] font-medium text-foreground">
                                Fecha de jornada
                            </label>
                            <Input
                                id="fecha-inspeccion"
                                type="date"
                                value={fecha}
                                max={hoy}
                                onChange={(event) => event.target.value && cambiarFecha(event.target.value)}
                                className="h-9 text-sm"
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

                {/* Resumen de contadores */}
                {!sin_colaborador && vehiculos_asignados.length > 0 && (
                    <div className="grid grid-cols-3 gap-3">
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
                                    <span className="text-2xl font-bold">{estado.cantidad}</span>
                                    <span className="text-xs">{estado.label}</span>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                {/* Sin vehículos */}
                {!sin_colaborador && vehiculos_asignados.length === 0 && (
                    <Card className="border-dashed">
                        <CardContent className="flex flex-col items-center justify-center gap-3 py-14 text-center">
                            <Truck className="h-10 w-10 text-muted-foreground/40" />
                            <div>
                                <p className="font-medium text-foreground">Sin vehículos asignados</p>
                                <p className="mt-1 text-sm text-muted-foreground">
                                    No tienes vehículos programados para el {formatFecha(fecha)}.
                                </p>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Si crees que es un error, verifica la planeación en el módulo Reparto.
                            </p>
                        </CardContent>
                    </Card>
                )}

                {ordenados.length > 0 && (
                    <Card className="shared-table-card">
                        <CardHeader className="shared-table-toolbar flex-row">
                            <div className="shared-table-heading">
                                <Users className="shared-table-title-icon h-4 w-4" />
                                <span className="shared-table-title">Vehículos asignados</span>
                            </div>
                            <span className="rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-900 dark:text-emerald-100 sm:text-xs">
                                {ordenados.length} registro{ordenados.length !== 1 ? 's' : ''}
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
                                            <TableHead>Tripulación</TableHead>
                                            <TableHead>Estado</TableHead>
                                            <TableHead>Diligenciada por</TableHead>
                                            <TableHead className="text-right">Acciones</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {ordenados.map((vehiculo) => {
                                            const estado = estadoDeVehiculo(vehiculo);
                                            const config = ESTADO_CONFIG[estado];

                                            return (
                                                <TableRow key={vehiculo.modulacion_item_id}>
                                                    <TableCell className="whitespace-nowrap text-muted-foreground">
                                                        {formatFecha(vehiculo.fecha)}
                                                    </TableCell>
                                                    <TableCell className="font-mono font-semibold">
                                                        {vehiculo.placa}
                                                        {vehiculo.placa_adicional && (
                                                            <span className="ml-1 text-xs font-normal text-muted-foreground">
                                                                + {vehiculo.placa_adicional}
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline">{vehiculo.centro}</Badge>
                                                    </TableCell>
                                                    <TableCell className="min-w-48 text-sm">
                                                        {vehiculo.tripulantes.map((tripulante) => tripulante.nombres).join(', ') || '—'}
                                                    </TableCell>
                                                    <TableCell>
                                                        <Badge variant="outline" className={`gap-1.5 ${config.badgeClass}`}>
                                                            {config.icono}
                                                            {config.badge}
                                                        </Badge>
                                                    </TableCell>
                                                    <TableCell className="text-sm">
                                                        {vehiculo.inspeccion_realizada_por ?? '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        {estado === 'completada' && vehiculo.inspeccion_id && (
                                                            <Link
                                                                href={route('flota.inspecciones-5s.show', vehiculo.inspeccion_id)}
                                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                                                            >
                                                                Ver detalle
                                                                <ChevronRight className="h-3.5 w-3.5" />
                                                            </Link>
                                                        )}
                                                        {estado === 'pendiente' && vehiculo.puede_diligenciar && (
                                                            <Link
                                                                href={route('flota.inspecciones-5s.create', {
                                                                    modulacion_item_id: vehiculo.modulacion_item_id,
                                                                    fecha: vehiculo.fecha,
                                                                })}
                                                                className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-primary px-3 text-xs font-medium text-primary-foreground transition-colors hover:bg-primary/90"
                                                            >
                                                                Diligenciar
                                                                <ChevronRight className="h-3.5 w-3.5" />
                                                            </Link>
                                                        )}
                                                        {estado === 'pendiente' && !vehiculo.puede_diligenciar && (
                                                            <span className="text-xs text-muted-foreground">
                                                                Solo el conductor diligencia
                                                            </span>
                                                        )}
                                                        {estado === 'vencida' && (
                                                            <span className="text-xs text-muted-foreground">Plazo vencido</span>
                                                        )}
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
            </div>
        </AppLayout>
    );
}

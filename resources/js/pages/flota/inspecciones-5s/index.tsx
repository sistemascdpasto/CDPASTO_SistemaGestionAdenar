import { Badge } from '@/components/ui/badge';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    ChevronRight,
    ClipboardCheck,
    Clock,
    Truck,
    Users,
    XCircle,
} from 'lucide-react';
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
        iconoBg: 'bg-green-100 text-green-600 dark:bg-green-900/40 dark:text-green-400',
        badge: 'Realizada',
        badgeClass:
            'bg-green-100 text-green-700 border-green-200 dark:bg-green-900/30 dark:text-green-400 dark:border-green-800',
        borde: 'border-green-200 dark:border-green-800',
    },
    pendiente: {
        icono: <Truck className="h-5 w-5" />,
        iconoBg: 'bg-amber-100 text-amber-600 dark:bg-amber-900/40 dark:text-amber-400',
        badge: 'Pendiente',
        badgeClass:
            'bg-amber-50 text-amber-700 border-amber-200 dark:bg-amber-900/20 dark:text-amber-400 dark:border-amber-800',
        borde: 'border-sidebar-border/70 dark:border-sidebar-border',
    },
    vencida: {
        icono: <XCircle className="h-5 w-5" />,
        iconoBg: 'bg-red-100 text-red-600 dark:bg-red-900/40 dark:text-red-400',
        badge: 'No realizada',
        badgeClass:
            'bg-red-50 text-red-700 border-red-200 dark:bg-red-900/20 dark:text-red-400 dark:border-red-800',
        borde: 'border-red-200 dark:border-red-800',
    },
} as const;

// ─── Tarjeta de vehículo ──────────────────────────────────────────────────────

function TarjetaVehiculo({ vehiculo }: { vehiculo: VehiculoAsignado }) {
    const [expandido, setExpandido] = useState(false);
    const estado = estadoDeVehiculo(vehiculo);
    const cfg = ESTADO_CONFIG[estado];

    return (
        <div className={`rounded-xl border bg-card shadow-sm transition-all ${cfg.borde}`}>
            {/* Cabecera */}
            <div className="flex items-center gap-4 px-5 py-4">
                {/* Ícono estado */}
                <div
                    className={`flex h-11 w-11 shrink-0 items-center justify-center rounded-full ${cfg.iconoBg}`}
                >
                    {cfg.icono}
                </div>

                {/* Info principal */}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono text-base font-semibold tracking-wide">
                            {vehiculo.placa}
                        </span>
                        {vehiculo.placa_adicional && (
                            <span className="font-mono text-xs text-muted-foreground">
                                + {vehiculo.placa_adicional}
                            </span>
                        )}
                        <Badge variant="outline" className="px-1.5 py-0 text-[10px]">
                            {vehiculo.centro}
                        </Badge>
                        <Badge
                            variant="outline"
                            className={`px-2 py-0 text-[10px] font-semibold ${cfg.badgeClass}`}
                        >
                            {cfg.badge}
                        </Badge>
                    </div>

                    {/* Subtexto según estado */}
                    {estado === 'completada' && vehiculo.inspeccion_realizada_por && (
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Realizada por{' '}
                            <span className="font-medium text-foreground">
                                {vehiculo.inspeccion_realizada_por}
                            </span>
                        </p>
                    )}
                    {estado === 'vencida' && (
                        <p className="mt-0.5 flex items-center gap-1 text-xs text-red-600 dark:text-red-400">
                            <AlertTriangle className="h-3 w-3" />
                            No fue realizada el {formatFecha(vehiculo.fecha)}
                        </p>
                    )}
                    {estado === 'pendiente' && (
                        <p className="mt-0.5 text-xs text-muted-foreground">
                            Jornada de hoy · pendiente de diligenciar
                        </p>
                    )}
                </div>

                {/* Acciones */}
                <div className="flex shrink-0 items-center gap-2">
                    {/* Botón ver tripulación */}
                    <button
                        onClick={() => setExpandido((v) => !v)}
                        className="flex h-8 w-8 items-center justify-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                        title="Ver tripulación"
                    >
                        <Users className="h-4 w-4" />
                    </button>

                    {estado === 'completada' && (
                        <Link
                            href={route('flota.inspecciones-5s.show', vehiculo.inspeccion_id!)}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-sidebar-border/70 px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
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
                        <span className="inline-flex h-8 items-center rounded-lg border border-amber-200 px-3 text-xs font-medium text-amber-700 dark:border-amber-800 dark:text-amber-400">
                            Solo el conductor diligencia
                        </span>
                    )}

                    {estado === 'vencida' && (
                        <span className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-red-200 px-3 text-xs font-medium text-red-500 dark:border-red-800 dark:text-red-400 cursor-not-allowed opacity-70">
                            Plazo vencido
                        </span>
                    )}
                </div>
            </div>

            {/* Tripulación expandible */}
            {expandido && vehiculo.tripulantes.length > 0 && (
                <div className="border-t border-sidebar-border/40 px-5 py-3 dark:border-sidebar-border/30">
                    <p className="mb-2 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                        Tripulación asignada
                    </p>
                    <ul className="space-y-1">
                        {vehiculo.tripulantes.map((t, i) => (
                            <li key={i} className="flex items-center gap-2 text-xs">
                                <span className="font-medium">{t.nombres}</span>
                                {t.cargo && (
                                    <span className="text-muted-foreground">— {t.cargo}</span>
                                )}
                                {t.cedula && (
                                    <span className="ml-auto font-mono text-muted-foreground">
                                        {t.cedula}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

// ─── Página ───────────────────────────────────────────────────────────────────

export default function Inspecciones5sIndex({
    vehiculos_asignados,
    hoy,
    sin_colaborador,
    colaborador_nombre,
}: Props) {
    const { props } = usePage<{ flash?: { error?: string; success?: string } }>();
    const flashError = props.flash?.error;

    const completadas = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'completada');
    const pendientes  = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'pendiente');
    const vencidas    = vehiculos_asignados.filter((v) => estadoDeVehiculo(v) === 'vencida');

    // Orden: pendientes primero (requieren acción), luego completadas, luego vencidas
    const ordenados = [...pendientes, ...completadas, ...vencidas];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Inspección 5S de Vehículos" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Encabezado */}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-semibold text-foreground">
                            <ClipboardCheck className="h-5 w-5 text-primary" />
                            Inspección 5S de Vehículos
                        </h1>
                        {colaborador_nombre && (
                            <p className="mt-0.5 text-sm text-muted-foreground">
                                Hola,{' '}
                                <span className="font-medium text-foreground">
                                    {colaborador_nombre}
                                </span>
                                . Estos son tus vehículos asignados hoy.
                            </p>
                        )}
                    </div>

                    {/* Fecha de hoy */}
                    <div className="flex items-center gap-1.5 rounded-lg border border-sidebar-border/70 bg-card px-3 py-1.5 text-sm text-muted-foreground dark:border-sidebar-border">
                        <Clock className="h-3.5 w-3.5" />
                        <span className="capitalize">{getDiaSemana(hoy)}</span>
                        <span>·</span>
                        <span>{formatFecha(hoy)}</span>
                    </div>
                </div>

                {/* Flash de error (ej. intentó abrir formulario de otra fecha) */}
                {flashError && (
                    <div className="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                        {flashError}
                    </div>
                )}

                {/* Sin colaborador vinculado */}
                {sin_colaborador && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 px-5 py-4 text-sm text-amber-800 dark:border-amber-800 dark:bg-amber-900/20 dark:text-amber-200">
                        Tu usuario no tiene un colaborador vinculado. Contacta al administrador para configurar tu perfil.
                    </div>
                )}

                {/* Resumen de contadores */}
                {!sin_colaborador && vehiculos_asignados.length > 0 && (
                    <div className="grid grid-cols-3 gap-3">
                        {/* Completadas */}
                        <div className="flex flex-col gap-0.5 rounded-xl border border-green-200 bg-green-50 px-4 py-3 dark:border-green-800 dark:bg-green-900/20">
                            <span className="text-2xl font-bold text-green-600 dark:text-green-400">
                                {completadas.length}
                            </span>
                            <span className="text-xs text-green-700 dark:text-green-400">
                                Realizada{completadas.length !== 1 ? 's' : ''}
                            </span>
                        </div>
                        {/* Pendientes */}
                        <div className="flex flex-col gap-0.5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 dark:border-amber-800 dark:bg-amber-900/20">
                            <span className="text-2xl font-bold text-amber-600 dark:text-amber-400">
                                {pendientes.length}
                            </span>
                            <span className="text-xs text-amber-700 dark:text-amber-400">
                                Pendiente{pendientes.length !== 1 ? 's' : ''}
                            </span>
                        </div>
                        {/* Vencidas */}
                        <div className="flex flex-col gap-0.5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 dark:border-red-800 dark:bg-red-900/20">
                            <span className="text-2xl font-bold text-red-600 dark:text-red-400">
                                {vencidas.length}
                            </span>
                            <span className="text-xs text-red-700 dark:text-red-400">
                                No realizada{vencidas.length !== 1 ? 's' : ''}
                            </span>
                        </div>
                    </div>
                )}

                {/* Sin vehículos */}
                {!sin_colaborador && vehiculos_asignados.length === 0 && (
                    <div className="flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-sidebar-border/70 py-14 text-center dark:border-sidebar-border">
                        <Truck className="h-10 w-10 text-muted-foreground/40" />
                        <div>
                            <p className="font-medium text-foreground">Sin vehículos asignados</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                No tienes vehículos programados en la planeación para hoy,{' '}
                                <span className="font-medium">{formatFecha(hoy)}</span>.
                            </p>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Si crees que es un error, verifica la planeación en el módulo Reparto.
                        </p>
                    </div>
                )}

                {/* Lista de tarjetas (pendientes → completadas → vencidas) */}
                {ordenados.length > 0 && (
                    <div className="space-y-3">
                        {/* Separador "Pendientes hoy" si las hay */}
                        {pendientes.length > 0 && (
                            <>
                                <p className="text-xs font-semibold uppercase tracking-wide text-amber-600 dark:text-amber-400">
                                    Pendientes de hoy
                                </p>
                                {pendientes.map((v) => (
                                    <TarjetaVehiculo key={v.modulacion_item_id} vehiculo={v} />
                                ))}
                            </>
                        )}

                        {/* Separador "Realizadas" */}
                        {completadas.length > 0 && (
                            <>
                                <p className="text-xs font-semibold uppercase tracking-wide text-green-600 dark:text-green-400">
                                    Realizadas
                                </p>
                                {completadas.map((v) => (
                                    <TarjetaVehiculo key={v.modulacion_item_id} vehiculo={v} />
                                ))}
                            </>
                        )}

                        {/* Separador "No realizadas" (vencidas) */}
                        {vencidas.length > 0 && (
                            <>
                                <p className="mt-2 text-xs font-semibold uppercase tracking-wide text-red-600 dark:text-red-400">
                                    No realizadas en su día
                                </p>
                                {vencidas.map((v) => (
                                    <TarjetaVehiculo key={v.modulacion_item_id} vehiculo={v} />
                                ))}
                            </>
                        )}
                    </div>
                )}

                {/* Acceso al historial (admin/flota) */}
                <div className="flex justify-end pt-2">
                    <Link
                        href={route('flota.inspecciones-5s.historial')}
                        className="inline-flex items-center gap-1.5 text-xs text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        <Clock className="h-3.5 w-3.5" />
                        Ver historial completo
                    </Link>
                </div>
            </div>
        </AppLayout>
    );
}

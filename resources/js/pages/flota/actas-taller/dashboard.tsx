import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import {
    CalendarDays, ClipboardList, Timer, Trophy, Truck,
} from 'lucide-react';
import { useState } from 'react';
import { Bar, BarChart, CartesianGrid, Cell, LabelList, Pie, PieChart, ResponsiveContainer, Scatter, ScatterChart, Tooltip, XAxis, YAxis } from 'recharts';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Actas de Taller', href: '/modules/flota/actas-taller' },
    { title: 'Dashboard', href: '/modules/flota/actas-taller/dashboard' },
];

const COLORS = ['#15803d', '#0891b2', '#d97706', '#dc2626', '#7c3aed', '#db2777'];
type Centro = 'UD' | 'UC';

function formatoMes(mes: string): string {
    const [anio, numeroMes] = mes.split('-').map(Number);
    return new Intl.DateTimeFormat('es-CO', { month: 'short', year: 'numeric' })
        .format(new Date(anio, numeroMes - 1, 1));
}

interface DashboardKpis {
    vehiculos_en_taller: number;
    actas_creadas: number;
    actas_finalizadas: number;
    pct_cumplimiento: number;
    tiempo_promedio: number;
    taller_mejor: { taller: string; promedio: number } | null;
}

interface VehiculoActas {
    placa: string;
    total: number;
    actas: {
        id: number;
        numero_acta: string;
        fecha_entrega: string | null;
        motivo_ingreso: string | null;
    }[];
    conductores: string[];
}

function KpiCard({ label, value, sub, icon: Icon, color }: {
    label: string; value: string | number; sub?: string; icon: React.ElementType; color: string;
}) {
    return (
        <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border p-4 flex flex-col gap-1.5 shared-card">
            <div className="flex items-start justify-between gap-2">
                <p className="text-[10px] font-semibold text-muted-foreground">{label}</p>
                <div className="flex size-7 shrink-0 items-center justify-center rounded-full bg-muted">
                    <Icon className="size-3.5" style={{ color }} />
                </div>
            </div>
            <p className="text-3xl font-extrabold tabular-nums leading-none" style={{ color }}>{value}</p>
            {sub && <p className="text-[10px] text-muted-foreground leading-snug">{sub}</p>}
        </div>
    );
}

export default function ActasTallerDashboard({ kpis, actas_por_mes, actas_por_estado, vehiculos_mas_actas, vehiculos, filters }: {
    kpis: DashboardKpis;
    actas_por_mes: { mes: string; total: number }[];
    actas_por_estado: { estado: string; total: number }[];
    vehiculos_mas_actas: VehiculoActas[];
    vehiculos: string[];
    filters: { desde: string; hasta: string; centro: Centro; placa?: string };
}) {
    const [desde, setDesde] = useState(filters.desde);
    const [hasta, setHasta] = useState(filters.hasta);
    const [placa, setPlaca] = useState(filters.placa ?? '');
    const mismoMes = desde.slice(0, 7) === hasta.slice(0, 7);
    const periodo = mismoMes
        ? new Intl.DateTimeFormat('es-CO', { month: 'long', year: 'numeric' }).format(new Date(`${desde}T12:00:00`))
        : `${desde} — ${hasta}`;

    const aplicar = () => router.get(
        route('flota.actas-taller.dashboard'),
        { desde, hasta, placa, centro: filters.centro },
        { preserveState: true },
    );
    const cambiarCentro = (centro: Centro) => {
        setPlaca('');
        router.get(
            route('flota.actas-taller.dashboard'),
            { desde, hasta, placa: '', centro },
            { preserveState: true, replace: true },
        );
    };
    const indicadores = [
        { label: 'Vehículos a taller', value: kpis.vehiculos_en_taller, color: '#15803d' },
        { label: 'Actas creadas', value: kpis.actas_creadas, color: '#0891b2' },
        { label: 'Actas finalizadas', value: kpis.actas_finalizadas, color: '#15803d' },
        { label: '% Cumplimiento', value: `${kpis.pct_cumplimiento}%`, color: kpis.pct_cumplimiento >= 80 ? '#15803d' : '#d97706' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Dashboard — Actas de Taller" />
            <div className="flex flex-col gap-5 px-4 pb-10 sm:px-6">

                {/* Título */}
                <div className="flex flex-wrap items-start justify-between gap-3 shared-card page-title-card px-8 py-6">
                    <div>
                        <h1 className="text-2xl font-bold text-foreground sm:text-3xl">
                            Dashboard — Actas de Taller
                        </h1>
                        <p className="mt-0.5 text-sm text-muted-foreground">
                            Resumen e indicadores de gestión
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <Link href={route('flota.actas-taller.index', { centro: filters.centro })}>
                                <ClipboardList className="size-4" /> Actas
                            </Link>
                        </Button>
                    </div>
                    <div className="mt-5 grid w-full grid-cols-2 gap-x-4 gap-y-3 border-t border-sidebar-border/70 pt-4 dark:border-sidebar-border sm:grid-cols-4">
                        {indicadores.map(indicador => (
                            <div key={indicador.label} className="flex min-w-0 flex-col gap-1">
                                <p className="truncate text-[10px] font-semibold text-muted-foreground">{indicador.label}</p>
                                <p className="text-xl font-extrabold tabular-nums leading-none" style={{ color: indicador.color }}>
                                    {indicador.value}
                                </p>
                            </div>
                        ))}
                    </div>
                </div>

                {/* Filtro de fechas */}
                <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border px-4 py-3 shared-card">
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Centro</Label>
                            <div className="flex items-center gap-1 rounded-lg border border-sidebar-border/70 bg-muted p-1 dark:border-sidebar-border">
                                {(['UD', 'UC'] as Centro[]).map((centro) => (
                                    <button
                                        key={centro}
                                        type="button"
                                        onClick={() => cambiarCentro(centro)}
                                        className={`rounded-md px-3 py-1 text-xs font-medium transition-colors ${
                                            filters.centro === centro
                                                ? 'bg-background text-foreground shadow-sm'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {centro}
                                    </button>
                                ))}
                            </div>
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Placa</Label>
                            <select
                                value={placa}
                                onChange={event => setPlaca(event.target.value)}
                                className="h-8 w-36 rounded-lg border border-sidebar-border/70 bg-card px-2 text-xs text-foreground focus:outline-none focus:ring-1 focus:ring-ring dark:border-sidebar-border"
                            >
                                <option value="">Todas las placas</option>
                                {vehiculos.map(vehiculo => <option key={vehiculo} value={vehiculo}>{vehiculo}</option>)}
                            </select>
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Desde</Label>
                            <Input type="date" value={desde} className="h-8 text-xs w-36" onChange={e => setDesde(e.target.value)} />
                        </div>
                        <div className="grid gap-1">
                            <Label className="text-[10px] font-semibold text-muted-foreground">Hasta</Label>
                            <Input type="date" value={hasta} className="h-8 text-xs w-36" onChange={e => setHasta(e.target.value)} />
                        </div>
                        <Button size="sm" onClick={aplicar} className="h-8 bg-green-700 hover:bg-green-800 text-white">
                            Aplicar
                        </Button>
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <KpiCard label="Tiempo promedio de solución" value={`${kpis.tiempo_promedio} días`} sub="Según actas finalizadas" icon={Timer} color="#15803d" />
                    <div className="rounded-xl border border-sidebar-border/70 bg-card p-4 shadow-sm dark:border-sidebar-border shared-card">
                        <div className="flex items-center justify-between gap-2">
                            <p className="truncate text-[10px] font-semibold text-muted-foreground">
                                {kpis.taller_mejor?.taller ?? 'Taller con menor tiempo'}
                            </p>
                            <Trophy className="size-4 shrink-0 text-amber-500" />
                        </div>
                        {kpis.taller_mejor ? (
                            <>
                                <p className="mt-1 text-xl font-extrabold tabular-nums leading-none text-foreground">
                                    {kpis.taller_mejor.promedio} días
                                </p>
                                <p className="mt-1 text-[10px] text-muted-foreground">Menor tiempo promedio de finalización</p>
                            </>
                        ) : (
                            <p className="mt-1 text-sm text-muted-foreground">Sin datos de actas finalizadas</p>
                        )}
                    </div>
                </div>

                <div className="grid gap-5 lg:grid-cols-2">
                    <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                        <div className="mb-4 flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <p className="flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                    <CalendarDays className="size-4" /> Actas por vehículo
                                </p>
                                <p className="mt-0.5 text-[11px] capitalize text-muted-foreground">
                                    {periodo}{placa ? ` · Placa ${placa}` : ''}
                                </p>
                            </div>
                            <span className="text-xs text-muted-foreground">{kpis.actas_creadas} actas</span>
                        </div>
                        {vehiculos_mas_actas.length > 0 ? (() => {
                            // Paleta de colores por día — cada día del mes tiene su color
                            const paleta = ['#15803d','#0891b2','#d97706','#dc2626','#7c3aed',
                                '#db2777','#0d9488','#b45309','#1d4ed8','#4f46e5',
                                '#be185d','#0369a1','#15803d','#92400e','#065f46',
                                '#1e3a5f','#6b21a8','#9f1239','#064e3b','#1e40af',
                                '#713f12','#312e81','#881337','#134e4a','#1e3a8a',
                                '#4a1942','#1c1917','#14532d','#450a0a','#1e1b4b','#365314'];

                            const placas = vehiculos_mas_actas.map(v => v.placa);

                            // Construir todos los puntos: { x: día, y: índice de placa, fecha, placa }
                            const puntos = vehiculos_mas_actas.flatMap((v, yi) =>
                                v.actas.map(acta => {
                                    const raw = acta.fecha_entrega ?? '';
                                    const partes = raw.match(/(\d{2})\/(\d{2})\/(\d{4})/);
                                    const dia = partes ? parseInt(partes[1], 10) : 0;
                                    return { x: dia, y: yi, placa: v.placa, fecha: raw };
                                })
                            );

                            const altura = Math.max(180, placas.length * 36);

                            return (
                                <ResponsiveContainer width="100%" height={altura}>
                                    <ScatterChart margin={{ top: 8, right: 16, bottom: 8, left: 8 }}>
                                        <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
                                        <XAxis
                                            type="number"
                                            dataKey="x"
                                            domain={[1, 31]}
                                            ticks={Array.from({ length: 31 }, (_, i) => i + 1)}
                                            tick={{ fontSize: 9, fill: '#6b7280' }}
                                            tickLine={false}
                                            label={{ value: 'Día del mes', position: 'insideBottom', offset: -4, fontSize: 9, fill: '#9ca3af' }}
                                        />
                                        <YAxis
                                            type="number"
                                            dataKey="y"
                                            domain={[-0.5, placas.length - 0.5]}
                                            ticks={placas.map((_, i) => i)}
                                            tickFormatter={(i: number) => placas[i] ?? ''}
                                            tick={{ fontSize: 9, fontWeight: 700, fontFamily: 'monospace', fill: '#15803d' }}
                                            tickLine={false}
                                            width={90}
                                        />
                                        <Tooltip
                                            contentStyle={{ fontSize: 11, borderRadius: 8 }}
                                            formatter={(_: unknown, name: unknown, props: { payload?: { placa?: string; fecha?: string } }) =>
                                                [props.payload?.fecha ?? '—', props.payload?.placa ?? '']
                                            }
                                            labelFormatter={() => ''}
                                        />
                                        <Scatter
                                            data={puntos}
                                            shape={(props: { cx?: number; cy?: number; payload?: { x?: number } }) => {
                                                const dia = (props.payload?.x ?? 1) - 1;
                                                return (
                                                    <circle
                                                        cx={props.cx}
                                                        cy={props.cy}
                                                        r={8}
                                                        fill={paleta[dia % paleta.length]}
                                                        opacity={0.9}
                                                    />
                                                );
                                            }}
                                        />
                                    </ScatterChart>
                                </ResponsiveContainer>
                            );
                        })() : <p className="py-8 text-center text-sm text-muted-foreground">Sin datos</p>}
                    </div>

                    {/* Actas por estado */}
                    <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                        <p className="mb-4 flex items-center gap-1.5 text-sm font-semibold text-foreground"><ClipboardList className="size-4" /> Actas por estado</p>
                        {actas_por_estado.length > 0 ? (
                            <div className="flex items-center gap-4">
                                <ResponsiveContainer width="50%" height={200}>
                                    <PieChart>
                                        <Pie data={actas_por_estado} dataKey="total" nameKey="estado" cx="50%" cy="50%" outerRadius={80}>
                                            {actas_por_estado.map((_, i) => <Cell key={i} fill={COLORS[i % COLORS.length]} />)}
                                        </Pie>
                                        <Tooltip contentStyle={{ fontSize: 11, borderRadius: 8 }} formatter={(v: unknown, n: unknown) => [`${v}`, n]} />
                                    </PieChart>
                                </ResponsiveContainer>
                                <div className="flex-1 space-y-1.5">
                                    {actas_por_estado.map((item, i) => (
                                        <div key={i} className="flex items-center justify-between gap-2">
                                            <div className="flex items-center gap-1.5">
                                                <div className="size-2.5 rounded-full shrink-0" style={{ background: COLORS[i % COLORS.length] }} />
                                                <p className="text-[11px] text-muted-foreground truncate max-w-[100px]">{item.estado}</p>
                                            </div>
                                            <p className="text-[11px] font-bold text-foreground">{item.total}</p>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        ) : <p className="text-sm text-center text-muted-foreground py-8">Sin datos</p>}
                    </div>
                </div>

                {/* Vehículos con más actas */}
                {vehiculos_mas_actas.length > 0 && (
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden shared-card">
                        <div className="border-b border-sidebar-border/70 px-5 py-3 dark:border-sidebar-border">
                            <p className="flex items-center gap-1.5 text-sm font-semibold text-foreground"><Truck className="size-4" /> Vehículos con más actas</p>
                        </div>
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b border-sidebar-border/70 bg-muted dark:border-sidebar-border dark:bg-muted">
                                        <th className="px-5 py-2.5 text-left text-[11px] font-semibold text-foreground">Placa</th>
                                        <th className="px-5 py-2.5 text-right text-[11px] font-semibold text-foreground">Actas</th>
                                        <th className="px-5 py-2.5 text-left text-[11px] font-semibold text-foreground">Actas</th>
                                        <th className="px-5 py-2.5 text-left text-[11px] font-semibold text-foreground">Novedades</th>
                                        <th className="px-5 py-2.5 text-left text-[11px] font-semibold text-foreground">Conductores del período</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border">
                                    {vehiculos_mas_actas.map(v => (
                                        <tr key={v.placa} className="align-top hover:bg-muted/30">
                                            <td className="px-5 py-3 font-mono font-bold text-green-700 dark:text-green-400">{v.placa}</td>
                                            <td className="px-5 py-3 text-right tabular-nums font-semibold text-foreground">{v.total}</td>
                                            <td className="px-5 py-3 text-xs text-foreground">
                                                <div className="space-y-2">
                                                    {v.actas.map(acta => (
                                                        <div key={acta.id}>
                                                            <p className="font-medium">{acta.fecha_entrega ?? '—'}</p>
                                                            <p className="text-[10px] text-muted-foreground">{acta.numero_acta}</p>
                                                        </div>
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="px-5 py-3 text-xs text-foreground">
                                                <div className="space-y-2">
                                                    {v.actas.map(acta => (
                                                        <p key={acta.id}>{acta.motivo_ingreso || '—'}</p>
                                                    ))}
                                                </div>
                                            </td>
                                            <td className="px-5 py-3 text-xs text-foreground">
                                                {v.conductores.length > 0
                                                    ? <div className="flex flex-wrap gap-1.5">{v.conductores.map(conductor => (
                                                        <span key={conductor} className="rounded-full bg-muted px-2 py-1">{conductor}</span>
                                                    ))}</div>
                                                    : 'Sin conductores registrados para este período.'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

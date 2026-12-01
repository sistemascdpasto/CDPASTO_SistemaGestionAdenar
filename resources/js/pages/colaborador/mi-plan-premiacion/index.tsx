import AppLayout from '@/layouts/app-layout';
import HeadingSmall from '@/components/heading-small';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import {
    Award,
    CalendarDays,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    ShieldCheck,
    Sparkles,
    Star,
    Trophy,
    Users,
    Truck,
    Wrench,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

// ─── Breadcrumbs ──────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Portal', href: '/portal' },
    { title: 'Mi Plan Premiación', href: '/portal/mi-plan-premiacion' },
];

// ─── Tipos ────────────────────────────────────────────────────────────────────

interface ColaboradorInfo {
    id: number;
    nombre_completo: string;
    cedula: string;
    cargo: string;
    area: string;
    imagen: string | null;
    aci_realizadas: number;
}

interface Metrica {
    valor: number | null;
    label: string;
    aplica?: boolean;
    pilar: 'Seguridad' | 'Gente' | 'Reparto' | 'Flota';
    peso: number;
    titulo: string;
    meta_desc: string;
    /** Promedio real del mes (para rechazos, adherencia, rmd). */
    promedio?: number | null;
    /** Número de días con registro en el mes. */
    dias?: number | null;
}

interface HistorialAci {
    mes: string;
    total: number;
    pct: number;
    cumple: boolean;
}

interface Props {
    colaborador: ColaboradorInfo;
    metricas: Record<string, Metrica>;
    historial_aci: HistorialAci[];
    mes: number;
    anio: number;
    disponible?: boolean;
}

// ─── Constantes ───────────────────────────────────────────────────────────────

const MESES_NOMBRES = [
    'Enero','Febrero','Marzo','Abril','Mayo','Junio',
    'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre',
];
const MESES_CORTOS = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];

const PILAR_CONFIG = {
    Seguridad: { border: 'border-emerald-200 dark:border-emerald-800/50', surface: 'bg-emerald-50/70 dark:bg-emerald-950/20', row: 'border-emerald-100 bg-emerald-50/50 dark:border-emerald-900/30 dark:bg-emerald-950/15', track: 'bg-emerald-100 dark:bg-emerald-900/40', text: 'text-emerald-700 dark:text-emerald-400', bar: 'bg-emerald-300', Icon: ShieldCheck, max: 35 },
    Gente:     { border: 'border-amber-200 dark:border-amber-800/50',     surface: 'bg-amber-50/70 dark:bg-amber-950/20',     row: 'border-amber-100 bg-amber-50/50 dark:border-amber-900/30 dark:bg-amber-950/15',     track: 'bg-amber-100 dark:bg-amber-900/40',     text: 'text-amber-700 dark:text-amber-400',     bar: 'bg-amber-300',   Icon: Users,       max: 15 },
    Reparto:   { border: 'border-rose-200 dark:border-rose-800/50',       surface: 'bg-rose-50/70 dark:bg-rose-950/20',       row: 'border-rose-100 bg-rose-50/50 dark:border-rose-900/30 dark:bg-rose-950/15',       track: 'bg-rose-100 dark:bg-rose-900/40',       text: 'text-rose-700 dark:text-rose-400',       bar: 'bg-rose-300',    Icon: Truck,       max: 35 },
    Flota:     { border: 'border-blue-200 dark:border-blue-800/50',       surface: 'bg-blue-50/70 dark:bg-blue-950/20',       row: 'border-blue-100 bg-blue-50/50 dark:border-blue-900/30 dark:bg-blue-950/15',       track: 'bg-blue-100 dark:bg-blue-900/40',       text: 'text-blue-700 dark:text-blue-400',       bar: 'bg-blue-300',    Icon: Wrench,      max: 15 },
} as const;

// ─── Helpers ──────────────────────────────────────────────────────────────────

function chipCls(valor: number | null): string {
    if (valor === null) return 'bg-muted text-muted-foreground dark:bg-muted dark:text-muted-foreground';
    if (valor >= 95)   return 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300';
    if (valor >= 50)   return 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400';
    return 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-300';
}

function barColor(valor: number | null): string {
    if (valor === null) return 'bg-muted';
    if (valor >= 95)    return 'bg-emerald-300';
    if (valor >= 50)    return 'bg-amber-300';
    return 'bg-rose-300';
}

function estadoLabel(valor: number | null): string {
    if (valor === null) return 'Sin dato';
    if (valor >= 100)  return 'Meta cumplida';
    if (valor >= 50)   return 'En progreso';
    return 'Por mejorar';
}

// Estado por niveles de rechazos (misma fórmula de compensación variable diaria):
//   < 2.0% → Meta cumplida (100%)
//   2.0%–2.39% → 80% del valor (naranja)
//   ≥ 2.4% → Perdido (rojo)
function estadoRechazos(promedio: number | null): string {
    if (promedio === null) return 'Sin dato';
    if (promedio < 2.0)    return 'Meta cumplida';
    if (promedio < 2.4)    return '80% del valor';
    return 'Perdido';
}

// ─── Componentes base ─────────────────────────────────────────────────────────

function Card({ children, className = '' }: { children: React.ReactNode; className?: string }) {
    return (
        <div className={`rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border shared-card ${className}`}>
            {children}
        </div>
    );
}

function Barra({ pct, color }: { pct: number; color: string }) {
    const [w, setW] = useState(0);
    useEffect(() => {
        const t = setTimeout(() => setW(Math.min(pct, 100)), 150);
        return () => clearTimeout(t);
    }, [pct]);
    return (
        <div className="h-1.5 w-full rounded-full bg-muted overflow-hidden">
            <div className={`h-full rounded-full transition-all duration-700 ease-out ${color}`} style={{ width: `${w}%` }} />
        </div>
    );
}

function FilaMetrica({ metrica }: { metrica: Metrica }) {
    const esRechazos = metrica.titulo === 'Rechazos';
    const cumple = metrica.valor !== null && metrica.valor >= 95;
    const configPilar = PILAR_CONFIG[metrica.pilar];
    const PilarIcon = configPilar.Icon;
    // Promedio real del mes (rechazos, adherencia, rmd) mostrado junto al resultado
    const promedioStr = metrica.promedio != null
        ? `Promedio: ${metrica.promedio.toFixed(2)}%${metrica.dias ? ` · ${metrica.dias} día${metrica.dias !== 1 ? 's' : ''}` : ''}`
        : null;
    const estado = esRechazos && metrica.promedio != null
        ? estadoRechazos(metrica.promedio)
        : estadoLabel(metrica.valor);
    return (
        <div className={`flex items-start gap-3 rounded-lg border px-3 py-3 ${configPilar.row}`}>
            <div className={`flex size-8 shrink-0 items-center justify-center rounded-full ${cumple ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : `${configPilar.track} ${configPilar.text}`}`}>
                <PilarIcon className="size-4" />
            </div>
            <div className="flex-1 min-w-0">
                <div className="flex items-center justify-between gap-2 flex-wrap">
                    <div>
                        <p className="text-xs font-semibold text-foreground leading-snug">
                            {metrica.titulo}
                        </p>
                        {metrica.meta_desc && (
                            <p className="text-[10px] text-muted-foreground">{metrica.meta_desc}</p>
                        )}
                    </div>
                    <span className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-[10px] font-semibold ${chipCls(metrica.valor)}`}>
                        {estado}
                    </span>
                </div>
                <div className="mt-1.5">
                    <Barra pct={metrica.valor ?? 0} color={barColor(metrica.valor)} />
                </div>
                <p className="mt-1 text-[10px] text-muted-foreground">
                    Resultado: <strong className="text-muted-foreground">{metrica.label}</strong>
                    {promedioStr && (
                        <span className="ml-2 text-muted-foreground/70">({promedioStr})</span>
                    )}
                </p>
            </div>
        </div>
    );
}

// ─── Página ───────────────────────────────────────────────────────────────────

export default function MiPlanPremiacion({ colaborador, metricas, historial_aci, mes, anio, disponible = true }: Props) {

    const metricasList = Object.values(metricas).filter((metrica) => metrica.aplica !== false);
    const cumplidas    = metricasList.filter(m => m.valor !== null && m.valor >= 95);
    const porMejorar   = metricasList.filter(m => m.valor !== null && m.valor < 95);
    const estrellas    = cumplidas.length;
    const totalPesos   = metricasList.length;

    // Resultados por pilar
    const pilares = ['Seguridad', 'Gente', 'Reparto', 'Flota'] as const;
    const resultadoPilares = pilares.map(pilar => {
        const items  = metricasList.filter(m => m.pilar === pilar);
        const puntos = pilar === 'Flota'
            ? items.length > 0 && items.every(m => m.valor !== null && m.valor >= 100)
                ? PILAR_CONFIG.Flota.max
                : 0
            : items.reduce((acc, m) => acc + (m.valor !== null ? (Math.min(m.valor, 100) / 100) * m.peso : 0), 0);
        return { pilar, puntos: Math.min(puntos, PILAR_CONFIG[pilar].max), max: PILAR_CONFIG[pilar].max };
    }).filter(({ pilar }) => metricasList.some((metrica) => metrica.pilar === pilar));
    const columnasPilarClass: Record<number, string> = {
        1: 'sm:grid-cols-1',
        2: 'sm:grid-cols-2',
        3: 'sm:grid-cols-2 lg:grid-cols-3',
        4: 'sm:grid-cols-2 lg:grid-cols-4',
    };
    const calificacionTotal = resultadoPilares.reduce((acc, p) => acc + p.puntos, 0);

    // Selector de mes
    const [calOpen, setCalOpen]               = useState(false);
    const [anioCalendario, setAnioCalendario] = useState(anio);
    const [cargando, setCargando]             = useState(false);
    const calRef = useRef<HTMLDivElement>(null);

    const mesActual = { mes: new Date().getMonth() + 1, anio: new Date().getFullYear() };

    useEffect(() => {
        const handler = (e: MouseEvent) => {
            if (calRef.current && !calRef.current.contains(e.target as Node)) setCalOpen(false);
        };
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, []);

    const cambiarMes = (newMes: number, newAnio: number) => {
        setCalOpen(false);
        setCargando(true);
        router.get(route('portal.mi-plan-premiacion'), { mes: newMes, anio: newAnio }, {
            preserveState: true,
            onFinish: () => setCargando(false),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Mi Plan Premiación" />
            <div className="flex flex-col gap-4 px-4 pb-10 sm:px-6">

                <HeadingSmall
                    title="Plan Premiación"
                    pageTitle
                    icon={Award}
                    titleAside={
                        <span className="text-2xl font-bold tracking-tight text-foreground sm:text-3xl">
                            — {colaborador.nombre_completo}
                        </span>
                    }
                    underTitle={
                        <div className="mt-1 flex flex-col gap-1">
                            <p className="text-xs text-muted-foreground">
                                {colaborador.cargo} · Cédula: {colaborador.cedula}
                            </p>
                            {disponible && (
                                <div className="flex flex-wrap items-center gap-0.5">
                                    {Array.from({ length: totalPesos }).map((_, i) => (
                                        <Star
                                            key={i}
                                            className={`size-3.5 transition-all duration-300 ${i < estrellas ? 'fill-amber-300 text-amber-300' : 'fill-amber-100 text-amber-200'}`}
                                            style={{ transitionDelay: `${i * 40}ms` }}
                                        />
                                    ))}
                                    <span className="ml-2 text-xs font-bold text-muted-foreground">{estrellas}/{totalPesos}</span>
                                </div>
                            )}
                        </div>
                    }
                    topRight={disponible ? (
                        <div className="text-right">
                            <p className="text-[10px] font-medium text-muted-foreground">Calificación Total</p>
                            <p className="text-4xl font-black tabular-nums text-black dark:text-white">
                                {calificacionTotal.toFixed(1)}%
                            </p>
                        </div>
                    ) : undefined}
                    footerRight={disponible ? (
                        <div className="relative flex items-center gap-2" ref={calRef}>
                            <label className="flex items-center gap-1 text-[11px] font-medium text-muted-foreground sm:text-xs">
                                <CalendarDays className="size-3.5 text-green-700 dark:text-green-400" />
                                Período de consulta
                            </label>
                            <button
                                type="button"
                                onClick={() => setCalOpen((open) => !open)}
                                disabled={cargando}
                                className="flex items-center gap-2 rounded-md border border-green-300 bg-background px-3 py-1.5 text-xs font-semibold text-green-700 transition hover:bg-green-50 disabled:opacity-50 dark:border-brand-green-light/50 dark:text-brand-green-light dark:hover:bg-brand-green-light/10"
                            >
                                <CalendarDays className="size-3.5 shrink-0" />
                                {MESES_NOMBRES[mes - 1]} {anio}
                                <ChevronDown className={`size-3.5 transition-transform ${calOpen ? 'rotate-180' : ''}`} />
                            </button>

                            {calOpen && (
                                <div className="absolute right-0 top-full z-50 mt-2 w-72 overflow-hidden rounded-xl border border-sidebar-border/70 bg-popover shadow-md dark:border-sidebar-border">
                                    <div className="flex items-center justify-between bg-green-50 px-3 py-2.5 dark:bg-green-900/20">
                                        <button
                                            type="button"
                                            onClick={() => setAnioCalendario((year) => year - 1)}
                                            className="flex size-7 items-center justify-center rounded-lg transition hover:bg-muted"
                                        >
                                            <ChevronLeft className="size-4 text-green-700" />
                                        </button>
                                        <span className="text-sm font-bold text-green-800 dark:text-green-300">{anioCalendario}</span>
                                        <button
                                            type="button"
                                            onClick={() => setAnioCalendario((year) => year + 1)}
                                            className="flex size-7 items-center justify-center rounded-lg transition hover:bg-muted"
                                        >
                                            <ChevronRight className="size-4 text-green-700" />
                                        </button>
                                    </div>
                                    <div className="grid grid-cols-4 gap-1.5 p-3">
                                        {MESES_NOMBRES.map((nombre, idx) => {
                                            const seleccionado = idx + 1 === mes && anioCalendario === anio;
                                            const esActual = idx + 1 === mesActual.mes && anioCalendario === mesActual.anio;
                                            return (
                                                <button
                                                    key={idx}
                                                    type="button"
                                                    onClick={() => cambiarMes(idx + 1, anioCalendario)}
                                                    title={nombre}
                                                    className={`rounded-xl py-2 text-xs font-semibold transition-all ${
                                                        seleccionado
                                                            ? 'bg-green-700 text-white shadow'
                                                            : esActual
                                                              ? 'border border-amber-300 bg-amber-50 text-amber-700 dark:bg-amber-900/20 dark:text-amber-300'
                                                              : 'bg-muted text-muted-foreground hover:bg-green-50 hover:text-green-700 dark:bg-muted dark:text-muted-foreground'
                                                    }`}
                                                >
                                                    {MESES_CORTOS[idx]}
                                                </button>
                                            );
                                        })}
                                    </div>
                                    <div className="flex gap-2 border-t border-sidebar-border/70 px-3 py-2 dark:border-sidebar-border">
                                        <button
                                            type="button"
                                            onClick={() => cambiarMes(mesActual.mes, mesActual.anio)}
                                            className="flex-1 rounded-lg bg-amber-50 py-1.5 text-[11px] font-semibold text-amber-700 transition hover:bg-amber-100 dark:bg-amber-900/20 dark:text-amber-300"
                                        >
                                            Mes actual
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setCalOpen(false)}
                                            className="flex-1 rounded-lg bg-muted py-1.5 text-[11px] font-semibold text-muted-foreground transition hover:bg-muted/60 dark:bg-muted dark:text-muted-foreground"
                                        >
                                            Cerrar
                                        </button>
                                    </div>
                                </div>
                            )}
                        </div>
                    ) : undefined}
                />

                {disponible ? (
                    <>
                {/* ══ TARJETAS POR PILAR ══ */}
                <div className={`grid grid-cols-1 gap-3 ${columnasPilarClass[resultadoPilares.length] ?? 'sm:grid-cols-1'}`}>
                    {resultadoPilares.map(({ pilar, puntos, max }) => {
                        const cfg = PILAR_CONFIG[pilar];
                        return (
                            <div key={pilar} className={`rounded-xl border p-5 ${cfg.border} ${cfg.surface}`}>
                                <div className="flex items-center justify-between mb-1">
                                    <cfg.Icon className={`size-4 ${cfg.text}`} />
                                    <span className="text-[10px] font-bold text-black dark:text-white">{pilar}</span>
                                </div>
                                <p className="text-2xl font-black tabular-nums text-black dark:text-white">
                                    {Number(puntos.toFixed(1))}%
                                </p>
                                <div className={`mt-2 h-1.5 w-full rounded-full overflow-hidden ${cfg.track}`}>
                                    <div className={`h-full rounded-full transition-all duration-700 ${cfg.bar}`}
                                        style={{ width: `${Math.min((puntos / max) * 100, 100)}%` }} />
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* ══ MÉTRICAS ══ */}
                <div className="grid gap-4 md:grid-cols-2">

                    {/* Metas cumplidas */}
                    <Card className="overflow-hidden border-emerald-200/80 bg-emerald-50/30 dark:border-emerald-800/30 dark:bg-emerald-950/10">
                        <div className="flex items-center justify-between border-b border-sidebar-border/70 px-4 py-3 dark:border-sidebar-border">
                            <div className="flex items-center gap-2">
                                <div className="flex size-7 items-center justify-center rounded-full bg-emerald-100 dark:bg-emerald-900/30">
                                    <Star className="size-3.5 text-emerald-700 dark:text-emerald-300" />
                                </div>
                                <p className="text-sm font-semibold text-foreground">Buenas prácticas laborales</p>
                            </div>
                            <span className="inline-flex items-center rounded-full border border-brand-green/40 px-2.5 py-0.5 text-[10px] font-semibold text-brand-green dark:text-brand-green-light">
                                {cumplidas.length}/{totalPesos}
                            </span>
                        </div>
                        <div className="flex flex-col gap-2 px-4 py-3">
                            {cumplidas.length > 0 ? cumplidas.map((m, i) => (
                                <FilaMetrica key={i} metrica={m} />
                            )) : (
                                <p className="py-6 text-center text-sm text-muted-foreground">Sin metas cumplidas aún este mes.</p>
                            )}
                        </div>
                    </Card>

                    {/* Por mejorar + sin dato */}
                    <div className="flex flex-col gap-4">
                        {porMejorar.length > 0 && (
                            <Card className="overflow-hidden border-rose-200/80 bg-rose-50/30 dark:border-rose-800/30 dark:bg-rose-950/10">
                                <div className="flex items-center justify-between border-b border-sidebar-border/70 px-4 py-3 dark:border-sidebar-border">
                                    <div className="flex items-center gap-2">
                                        <div className="flex size-7 items-center justify-center rounded-full bg-rose-100 dark:bg-rose-900/30">
                                            <Award className="size-3.5 text-rose-700 dark:text-rose-300" />
                                        </div>
                                        <p className="text-sm font-semibold text-foreground">Oportunidades de mejora</p>
                                    </div>
                                    <span className="inline-flex items-center rounded-full border border-red-500/30 px-2.5 py-0.5 text-[10px] font-semibold text-red-700 dark:text-red-300">
                                        {porMejorar.length}
                                    </span>
                                </div>
                                <div className="flex flex-col gap-2 px-4 py-3">
                                    {porMejorar.map((m, i) => <FilaMetrica key={i} metrica={m} />)}
                                </div>
                            </Card>
                        )}

                    </div>
                </div>

                {/* ══ HISTORIAL ACI ══ */}
                {historial_aci.length > 0 && (
                    <Card className="p-5">
                        <div className="flex items-center gap-2 mb-4">
                            <div className="flex size-7 items-center justify-center rounded-full bg-green-700">
                                <ShieldCheck className="size-3.5 text-white" />
                            </div>
                            <div>
                                <p className="text-sm font-semibold text-foreground">Mi historial ACI — últimos 6 meses</p>
                                <p className="text-[10px] text-muted-foreground">Cantidad de ACI realizadas por mes</p>
                            </div>
                        </div>
                        <div className="grid grid-cols-3 gap-2 sm:grid-cols-6">
                            {historial_aci.map((h, i) => (
                                <div key={i} className={`rounded-xl border p-2.5 text-center ${
                                    h.cumple
                                        ? 'border-green-300 bg-green-50 dark:border-green-700 dark:bg-green-900/20'
                                        : h.total > 0
                                            ? 'border-amber-100 bg-amber-50/50 dark:border-amber-900/30'
                                            : 'border-sidebar-border/70 bg-muted dark:border-sidebar-border opacity-60'
                                }`}>
                                    <p className="text-[10px] text-muted-foreground leading-none">{h.mes}</p>
                                    <p className={`mt-1 text-lg font-black tabular-nums ${h.cumple ? 'text-green-700 dark:text-green-400' : 'text-muted-foreground'}`}>
                                        {h.total}
                                    </p>
                                    <p className="text-[9px] text-muted-foreground">
                                        {h.total === 1 ? 'ACI' : 'ACIs'}
                                    </p>
                                    {h.cumple && <Star className="size-3 fill-amber-400 text-amber-400" />}
                                </div>
                            ))}
                        </div>
                    </Card>
                )}

                {/* ══ RECONOCIMIENTOS ══ */}
                <Card className="p-5">
                    <div className="flex items-center gap-2 mb-4">
                        <div className="flex size-7 items-center justify-center rounded-full border border-emerald-200 bg-emerald-50 dark:border-emerald-800/50 dark:bg-emerald-900/20">
                            <Trophy className="size-3.5 text-emerald-700 dark:text-emerald-300" />
                        </div>
                        <p className="text-sm font-semibold text-foreground">
                            Mis reconocimientos — {MESES_NOMBRES[mes - 1]} {anio}
                        </p>
                    </div>

                    {/* Grid de estrellas */}
                    <div className="flex flex-wrap gap-1.5 mb-4">
                        {Array.from({ length: totalPesos }).map((_, i) => (
                            <div key={i} className={`flex size-9 items-center justify-center rounded-xl border-2 transition-all duration-500 ${
                                i < estrellas
                                    ? 'border-amber-200 bg-amber-50/70 shadow-sm dark:border-amber-800/50 dark:bg-amber-900/15'
                                    : 'border-sky-100 bg-sky-50/60 dark:border-sky-800/30 dark:bg-sky-900/10'
                            }`} style={{ transitionDelay: `${i * 40}ms` }}>
                                <Star className={i < estrellas ? 'size-4 fill-amber-300 text-amber-300' : 'size-4 text-sky-300'} />
                            </div>
                        ))}
                    </div>

                    {/* Insignias */}
                    <div className="grid grid-cols-1 gap-3">
                        <div className={`rounded-xl border p-3 transition-all ${
                            cumplidas.length > 0
                                ? 'border-emerald-200 bg-emerald-50 dark:border-emerald-800/40 dark:bg-emerald-900/10'
                                : 'border-emerald-100 bg-emerald-50/50 opacity-60 dark:border-emerald-900/30 dark:bg-emerald-900/5'
                        }`}>
                            <Sparkles className={`size-6 ${cumplidas.length > 0 ? 'text-emerald-500' : 'text-emerald-300'}`} />
                            <p className="mt-1.5 text-xs font-bold text-foreground">
                                {cumplidas.length} meta{cumplidas.length !== 1 ? 's' : ''} cumplida{cumplidas.length !== 1 ? 's' : ''}
                            </p>
                            <p className="text-[10px] text-muted-foreground">Indicadores que alcanzaron el 100%</p>
                        </div>
                    </div>

                    {calificacionTotal >= 70 && (
                        <div className="mt-4 flex items-center justify-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 py-3 text-center text-emerald-800 dark:border-emerald-800/50 dark:bg-emerald-900/20 dark:text-emerald-200">
                            <Trophy className="size-4" />
                            <p className="text-sm font-bold">¡Felicitaciones! Alcanzaste la meta del Plan Premiación</p>
                        </div>
                    )}
                </Card>
                    </>
                ) : (
                    <Card className="p-5">
                        <p className="text-sm text-muted-foreground">
                            El Plan Premiación está disponible para colaboradores del área Operativa asignados a UC o UD.
                        </p>
                    </Card>
                )}

            </div>
        </AppLayout>
    );
}

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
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
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    BarElement,
    CategoryScale,
    Chart as ChartJS,
    Filler,
    Legend,
    LinearScale,
    LineElement,
    PointElement,
    Tooltip,
} from 'chart.js';
import {
    AlertTriangle,
    AlertCircle,
    CalendarDays,
    Calendar,
    Check,
    CheckCircle2,
    ChevronsUpDown,
    Clock,
    Fingerprint,
    Download,
    Eye,
    FileSpreadsheet,
    Filter,
    LoaderCircle,
    MapPin,
    RefreshCw,
    TrendingDown,
    TrendingUp,
    Users,
    DollarSign,
    X,
    Target,
    Truck,
} from 'lucide-react';
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Bar, Line } from 'react-chartjs-2';
import ChartDataLabels from 'chartjs-plugin-datalabels';

ChartJS.register(CategoryScale, LinearScale, BarElement, PointElement, LineElement, Filler, Tooltip, Legend, ChartDataLabels);

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Reparto', href: '/modules/reparto' },
    { title: 'Compensación Variable Diaria', href: '/modules/reparto/compensacion-variable-diaria' },
];

// ─── Paleta (tomada de Mi Compensación Diaria · vista colaborador VERDE) ─────
const COLOR_MODULO  = '#047857';
const COLOR_SUCCESS = '#047857';
const COLOR_WARNING = '#f59e0b';
const COLOR_CRITICAL= '#dc2626';
const COLOR_BLUE    = '#3b82f6';
const COLOR_PURPLE  = '#8b5cf6';
const COLOR_CYAN    = '#0891b2';
const COLOR_ROSE    = '#059669';

export interface CompensacionDiariaRow {
    id: number;
    fecha: string | null;
    centro: 'UC' | 'UD' | null;
    anio: number | null;
    mes: string | null;
    placa: string | null;
    transporte: string | null;
    rr: string | null;
    cedula: string | null;
    nombre_completo: string | null;
    cargo: string | null;
    rechazos: number;
    cal_rechazos: number;
    cal_rechazos_2: number;
    valor_x_dia: number;
    valor_var: number;
    valor_perdido: number;
    porcentaje_variable: string | null;
    porcentaje_variable_no_cum: string | null;
    meta_1: number;
    meta_2: number;
}

interface PaginationLink { url: string | null; label: string; active: boolean; }

interface Paginator {
    data: CompensacionDiariaRow[];
    links: PaginationLink[];
    total: number;
    current_page: number;
    per_page: number;
}

interface IndicadoresGlobales {
    total_registros: number;
    total_rechazos: number;
    total_cal_rechazos: number;
    total_cal_rechazos_2: number;
    total_valor_x_dia: number;
    total_valor_var: number;
    total_valor_perdido: number;
    total_meta_1: number;
    total_meta_2: number;
    prom_rechazos: number;
    colaboradores_unicos: number;
    vehiculos_unicos: number;
}

interface TotalesPorDia {
    fechas: string[];
    rechazos: number[];
    valor_x_dia: number[];
    valor_var: number[];
    valor_perdido: number[];
}

interface TotalesMensuales {
    meses: string[];
    rechazos: number[];
    valor_var: number[];
    valor_perdido: number[];
    meta_1: number[];
    meta_2: number[];
}

interface Catalogos {
    cargos: string[];
}

interface BarEntry { nombre: string; valor: number; }

interface IndicadoresPorCargo {
    conductores: BarEntry[];
    responsables: BarEntry[];
    auxiliares: BarEntry[];
}

interface FiltrosReales {
    fecha_desde?: string;
    fecha_hasta?: string;
    anio?: number | string;
    mes?: string | string[];
    buscar_colaborador?: string;
    cedula?: string | string[];
    nombre_completo?: string | string[];
    cargo?: string | string[];
    placa?: string | string[];
    transporte?: string | string[];
    rr?: string | string[];
    centro_plan?: string;
}

function formatCurrency(amount: number): string {
    return new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(amount || 0);
}

function formatDate(d: string | null): string {
    if (!d) return '-';
    const dt = new Date(d);
    if (isNaN(dt.getTime())) return d;
    return dt.toLocaleDateString('es-CO', { day: '2-digit', month: '2-digit', year: 'numeric' });
}

// ─── Mini sparkline SVG (estilo Adherencia al Tiempo) ────────────────────────
function Spark({ data, color = COLOR_SUCCESS, h = 32, w = 100 }: { data: number[]; color?: string; h?: number; w?: number }) {
    if (data.length < 2) return null;
    const min = Math.min(...data), max = Math.max(...data), range = max - min || 1;
    const pts = data.map((v, i) =>
        `${(i / (data.length - 1)) * w},${h - ((v - min) / range) * (h - 4) - 2}`
    ).join(' ');
    return (
        <svg width={w} height={h} viewBox={`0 0 ${w} ${h}`} className="overflow-visible">
            {/* polyline */}<polyline points={pts} fill="none" stroke={color} strokeWidth="1.8" strokeLinejoin="round" strokeLinecap="round" />
        </svg>
    );
}

const COLUMNAS: [keyof CompensacionDiariaRow, string, boolean][] = [
    ['fecha', 'Fecha', true],
    ['anio', 'Año', false],
    ['placa', 'Placa', true],
    ['transporte', 'Transporte', false],
    ['cedula', 'Cédula', true],
    ['nombre_completo', 'Nombre Completo', true],
    ['cargo', 'Cargo', true],
    ['rechazos', 'Rechazos', true],
    ['valor_x_dia', 'Valor x Día', true],
    ['valor_perdido', 'Valor Perdido', true],
    ['meta_1', 'Meta 100% (< 2,0%)', false],
    ['meta_2', 'Meta 80% (< 2,4%)', true],
    ['valor_var', 'Valor Ganado', true],
];

const MESES_ES: Record<number, string> = {
    1: 'Enero', 2: 'Febrero', 3: 'Marzo', 4: 'Abril',
    5: 'Mayo', 6: 'Junio', 7: 'Julio', 8: 'Agosto',
    9: 'Septiembre', 10: 'Octubre', 11: 'Noviembre', 12: 'Diciembre',
};



// ─── KpiCard (estilo Adherencia al Tiempo, colores paleta CV) ────────────────
function KpiCard({ label, value, sub, icon: Icon, color, spark, sparkColor }:
    { label: string; value: string; sub?: string; icon?: React.ElementType; color: string; spark?: number[]; sparkColor?: string }) {
    return (
        <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-4 flex flex-col justify-between gap-2 shared-card">
            <div className="flex items-start justify-between">
                <p className="text-[11px] font-semibold text-muted-foreground leading-tight">{label}</p>
                {Icon && <Icon className="h-4 w-4 shrink-0" style={{ color }} />}
            </div>
            <p className="text-2xl font-extrabold" style={{ color }}>{value}</p>
            {sub && <p className="text-[10px] text-muted-foreground">{sub}</p>}
            {spark && spark.length > 1 && (
                <div className="mt-1">
                    <Spark data={spark} color={sparkColor ?? color} h={28} w={90} />
                </div>
            )}
        </div>
    );
}

// ─── Gráficas (versión compacta · 3 en una fila) ─────────────────────────────
function GraficoBarrasValorDiario({ data }: { data: TotalesPorDia }) {
    const labels = (data?.fechas || []).map(f => {
        const dt = new Date(f);
        return isNaN(dt.getTime()) ? f : `${dt.getDate()}/${dt.getMonth() + 1}`;
    });
    const chartData = {
        labels,
        datasets: [
            { label: 'Valor Variable ($)', data: data?.valor_var || [], backgroundColor: `${COLOR_SUCCESS}b3`, borderColor: COLOR_SUCCESS, borderWidth: 1 },
            { label: 'Valor Perdido ($)', data: data?.valor_perdido || [], backgroundColor: `${COLOR_CRITICAL}a6`, borderColor: COLOR_CRITICAL, borderWidth: 1 },
        ],
    };

    if ((data?.fechas || []).length === 0) {
        return (
            <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
                <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                    <TrendingUp className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_SUCCESS }} />
                    Valor Variable vs Perdido
                </h3>
                <p className="text-[9px] text-muted-foreground mb-2">Comparativa diaria</p>
                <div className="h-36 flex items-center justify-center text-muted-foreground text-xs">Sin datos</div>
            </div>
        );
    }

    return (
        <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
            <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                <TrendingUp className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_SUCCESS }} />
                Valor Variable vs Perdido
            </h3>
            <p className="text-[9px] text-muted-foreground mb-2">Comparativa diaria</p>
            <div style={{ height: 160 }}>
                <Bar data={chartData} options={{
                    responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, datalabels: { display: false } },
                    scales: {
                        x: { ticks: { color: '#9ca3af', font: { size: 8 } }, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { color: '#9ca3af', font: { size: 8 }, callback: (v: string | number) => '$' + Number(v).toLocaleString('es-CO', { maximumFractionDigits: 0, notation: 'compact' }), maxTicksLimit: 5 }, grid: { color: 'rgba(0,0,0,.04)' } }
                    }
                }} />
            </div>
        </div>
    );
}

function GraficoLineaRechazos({ data }: { data: TotalesPorDia }) {
    const labels = (data?.fechas || []).map(f => {
        const dt = new Date(f);
        return isNaN(dt.getTime()) ? f : `${dt.getDate()}/${dt.getMonth() + 1}`;
    });
    const chartData = {
        labels,
        datasets: [{
            label: '% Rechazos',
            data: data?.rechazos || [],
            borderColor: COLOR_WARNING,
            backgroundColor: `${COLOR_WARNING}26`,
            borderWidth: 2, tension: 0.4, fill: true, pointRadius: 2,
        }],
    };

    if ((data?.fechas || []).length === 0) {
        return (
            <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
                <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                    <TrendingDown className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_WARNING }} />
                    Tendencia Rechazos
                </h3>
                <p className="text-[9px] text-muted-foreground mb-2">Evolución diaria</p>
                <div className="h-36 flex items-center justify-center text-muted-foreground text-xs">Sin datos</div>
            </div>
        );
    }

    return (
        <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
            <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                <TrendingDown className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_WARNING }} />
                Tendencia Rechazos
            </h3>
            <p className="text-[9px] text-muted-foreground mb-2">Evolución diaria</p>
            <div style={{ height: 160 }}>
                <Line data={chartData} options={{
                    responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, datalabels: { display: false } },
                    scales: {
                        x: { ticks: { color: '#9ca3af', font: { size: 8 } }, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { color: '#9ca3af', font: { size: 8 }, callback: (v: string | number) => `${v}%`, maxTicksLimit: 5 }, grid: { color: 'rgba(0,0,0,.04)' } }
                    }
                }} />
            </div>
        </div>
    );
}

function GraficoBarrasMensual({ data }: { data: TotalesMensuales }) {
    const labels = data?.meses || [];
    const chartData = {
        labels,
        datasets: [
            { label: 'Valor Var ($)', data: data?.valor_var || [], backgroundColor: `${COLOR_MODULO}b3`, borderColor: COLOR_MODULO, borderWidth: 1 },
            { label: 'Meta 1 (< 2,0%)', data: data?.meta_1 || [], backgroundColor: `${COLOR_SUCCESS}80`, borderColor: COLOR_SUCCESS, borderWidth: 1 },
            { label: 'Meta 2 (< 2,4%)', data: data?.meta_2 || [], backgroundColor: `${COLOR_PURPLE}80`, borderColor: COLOR_PURPLE, borderWidth: 1 },
        ],
    };

    const hayDatos = (data?.valor_var || []).some(v => v > 0) || (data?.meta_1 || []).some(v => v > 0) || (data?.meta_2 || []).some(v => v > 0);

    if (!hayDatos) {
        return (
            <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
                <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                    <CalendarDays className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_MODULO }} />
                    Totales Mensuales vs Metas
                </h3>
                <p className="text-[9px] text-muted-foreground mb-2">Acumulado mensual</p>
                <div className="h-36 flex items-center justify-center text-muted-foreground text-xs">Sin datos</div>
            </div>
        );
    }

    return (
        <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-3 shared-card">
            <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                <CalendarDays className="h-3.5 w-3.5 shrink-0" style={{ color: COLOR_MODULO }} />
                Totales Mensuales vs Metas
            </h3>
            <p className="text-[9px] text-muted-foreground mb-2">Acumulado mensual</p>
            <div style={{ height: 160 }}>
                <Bar data={chartData} options={{
                    responsive: true, maintainAspectRatio: false,
                    plugins: { legend: { display: false }, datalabels: { display: false } },
                    scales: {
                        x: { ticks: { color: '#6b7280', font: { size: 8 } }, grid: { display: false } },
                        y: { beginAtZero: true, ticks: { color: '#9ca3af', font: { size: 8 }, callback: (v: string | number) => '$' + Number(v).toLocaleString('es-CO', { maximumFractionDigits: 0, notation: 'compact' }), maxTicksLimit: 5 }, grid: { color: 'rgba(0,0,0,.04)' } }
                    }
                }} />
            </div>
        </div>
    );
}

// ─── Filtros (estilo Adherencia al Tiempo) ────────────────────────────────────
function MultiSelectSearchable({ label, placeholder, selectedValues, options, onChange }:
    { label: string; placeholder?: string; selectedValues?: string | string[]; options?: (string | number)[]; onChange: (vals: string[]) => void; }) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const selectedArr = useMemo(() => {
        if (!selectedValues) return [] as string[];
        return Array.isArray(selectedValues) ? selectedValues.map(String) : String(selectedValues).split(',').map(s => s.trim()).filter(Boolean);
    }, [selectedValues]);
    const filtered = useMemo(() => {
        const opts = (options || []).map(String);
        if (!search) return opts;
        return opts.filter(o => o.toLowerCase().includes(search.toLowerCase()));
    }, [options, search]);
    const toggle = (val: string) => {
        const next = selectedArr.includes(val) ? selectedArr.filter(v => v !== val) : [...selectedArr, val];
        onChange(next);
    };
    return (
        <div className="relative grid gap-1">
            <Label className="text-[10px] font-bold text-muted-foreground flex items-center gap-1">
                <Filter className="h-3 w-3 inline shrink-0" style={{ color: COLOR_MODULO }} />
                {label}
            </Label>
            <button type="button" onClick={() => setOpen(!open)}
                className="h-8 w-full rounded-lg border border-sidebar-border/70 dark:border-sidebar-border bg-card px-2 text-left text-xs flex items-center justify-between gap-1 hover:border-border focus:ring-1 focus:outline-none"
                style={{ '--tw-ring-color': COLOR_MODULO } as React.CSSProperties}>
                <span className={`truncate ${selectedArr.length ? 'text-foreground' : 'text-muted-foreground'}`}>
                    {selectedArr.length ? `${selectedArr.length} seleccionado(s)` : placeholder || 'Todos...'}
                </span>
                <ChevronsUpDown className="size-3 text-muted-foreground shrink-0" />
            </button>
            {open && (
                <>
                    <div className="fixed inset-0 z-10" onClick={() => { setOpen(false); setSearch(''); }} />
                    <div className="absolute z-20 mt-1 w-full rounded-xl border border-sidebar-border/70 dark:border-sidebar-border bg-card shadow-md max-h-60 overflow-y-auto">
                        <div className="sticky top-0 p-1.5 bg-card border-b border-sidebar-border/70 dark:border-sidebar-border">
                            <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Buscar..."
                                className="w-full rounded-lg border border-sidebar-border/70 dark:border-sidebar-border bg-transparent px-2 py-1 text-[11px] focus:outline-none" />
                        </div>
                        <div className="py-1">
                            {filtered.length === 0 && <div className="px-2 py-1.5 text-[11px] text-muted-foreground">Sin resultados</div>}
                            {filtered.map((opt) => (
                                <div key={opt} onClick={() => toggle(opt)}
                                    className={`cursor-pointer px-3 py-1 text-[11px] flex items-center gap-2 ${selectedArr.includes(opt)
                                        ? 'text-foreground'
                                        : 'hover:bg-muted/60 text-foreground'}`}
                                    style={selectedArr.includes(opt) ? { background: `${COLOR_MODULO}10` } : {}}>
                                    <span className="flex h-3 w-3 items-center justify-center rounded-sm border border-input"
                                        style={selectedArr.includes(opt) ? { background: COLOR_MODULO, borderColor: COLOR_MODULO, color: '#fff' } : {}}>
                                        {selectedArr.includes(opt) && <Check className="size-2.5" />}
                                    </span>
                                    <span className="truncate">{opt}</span>
                                </div>
                            ))}
                        </div>
                    </div>
                </>
            )}
        </div>
    );
}

// ─── Descarga: canvas nativo puro (sin html2canvas) ──────────────────────────
// Dibuja encabezado (título, subtítulo, total) + copia el canvas de Chart.js
// en un offscreen a 4× con fondo blanco → sin dependencia de colores CSS modernos.
function descargarCardNativa(
    chartCanvasRef: React.RefObject<HTMLDivElement | null>,
    titulo: string,
    subtitulo: string,
    total: string,
    color: string,
    nombre: string,
) {
    const wrapper = chartCanvasRef.current;
    if (!wrapper) return;
    const srcCanvas = wrapper.querySelector('canvas');
    if (!srcCanvas) return;

    const ESCALA    = 4;
    const PAD_H     = 40 * ESCALA;   // padding horizontal a cada lado
    const PAD_BOT   = 20 * ESCALA;   // padding inferior
    const H_HEADER  = 80 * ESCALA;   // zona de encabezado

    // Ancho del offscreen: gráfica + padding a ambos lados
    const CHART_W   = srcCanvas.width  * ESCALA;
    const CHART_H   = srcCanvas.height * ESCALA;
    const W         = CHART_W + PAD_H * 2;
    const H         = CHART_H + H_HEADER + PAD_BOT;

    const off = document.createElement('canvas');
    off.width  = W;
    off.height = H;

    const ctx = off.getContext('2d');
    if (!ctx) return;

    // ── Fondo blanco completo ──
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);

    // ── Franja sutil en encabezado ──
    ctx.fillStyle = `${color}18`;
    ctx.fillRect(0, 0, W, H_HEADER);

    // ── Acento lateral ──
    ctx.fillStyle = color;
    ctx.fillRect(0, 0, 6 * ESCALA, H_HEADER);

    // ── Título (negro, negrita) ──
    ctx.fillStyle = '#000000';
    ctx.font = `bold ${13 * ESCALA}px Inter, system-ui, sans-serif`;
    ctx.textAlign = 'left';
    ctx.fillText(titulo, PAD_H + 8 * ESCALA, 28 * ESCALA);

    // ── Subtítulo (gris oscuro) ──
    ctx.fillStyle = '#374151';
    ctx.font = `${10 * ESCALA}px Inter, system-ui, sans-serif`;
    ctx.fillText(subtitulo, PAD_H + 8 * ESCALA, 46 * ESCALA);

    // ── Total (color del rol) ──
    ctx.fillStyle = color;
    ctx.font = `bold ${11 * ESCALA}px Inter, system-ui, sans-serif`;
    ctx.fillText(total, PAD_H + 8 * ESCALA, 66 * ESCALA);

    // ── Gráfica centrada (con padding lateral) ──
    ctx.drawImage(srcCanvas, PAD_H, H_HEADER, CHART_W, CHART_H);

    // ── Borde gris claro ──
    ctx.strokeStyle = '#e5e7eb';
    ctx.lineWidth   = 2 * ESCALA;
    ctx.strokeRect(1, 1, W - 2, H - 2);

    const url  = off.toDataURL('image/png', 1.0);
    const link = document.createElement('a');
    link.href     = url;
    link.download = `${nombre}.png`;
    link.click();
}

function GraficoBarrasHorizontalesPorRol({
    titulo,
    subtitulo,
    entries,
    color,
    icon: Icon,
    nombreArchivo,
    fixedChartHeight,
}: {
    titulo: string;
    subtitulo: string;
    entries: BarEntry[];
    color: string;
    icon: React.ElementType;
    nombreArchivo: string;
    fixedChartHeight?: number;
}) {
    // ref sobre el div que envuelve el <Bar> (solo el canvas de Chart.js)
    const chartWrapperRef = useRef<HTMLDivElement | null>(null);
    const [descargando, setDescargando] = useState(false);

    const totalFormateado = new Intl.NumberFormat('es-CO', {
        style: 'currency', currency: 'COP', maximumFractionDigits: 0,
    }).format(entries.reduce((s, e) => s + e.valor, 0));

    const handleDescargar = () => {
        setDescargando(true);
        // Pequeño timeout para que el spinner se pinte antes de bloquear el hilo
        setTimeout(() => {
            try {
                descargarCardNativa(
                    chartWrapperRef,
                    titulo,
                    subtitulo,
                    `Total: ${totalFormateado}`,
                    color,
                    nombreArchivo,
                );
            } finally {
                setDescargando(false);
            }
        }, 50);
    };

    if (entries.length === 0) {
        return (
            <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-4 shared-card">
                <h3 className="text-[11px] font-bold text-muted-foreground mb-0.5 flex items-center gap-1.5">
                    <Icon className="h-3.5 w-3.5 shrink-0" style={{ color }} />
                    {titulo}
                </h3>
                <p className="text-[9px] text-muted-foreground mb-2">{subtitulo}</p>
                <div className="h-36 flex items-center justify-center text-muted-foreground text-xs">Sin datos</div>
            </div>
        );
    }

    const sorted = [...entries].sort((a, b) => b.valor - a.valor).slice(0, 15);
    const max = sorted[0]?.valor || 1;

    const chartData = {
        labels: sorted.map(e => {
            const parts = e.nombre.trim().split(' ');
            if (parts.length >= 2) return `${parts[0]} ${parts[1]}`;
            return e.nombre;
        }),
        datasets: [{
            label: 'Valor Ganado ($)',
            data: sorted.map(e => e.valor),
            backgroundColor: color,
            borderColor: color,
            borderWidth: 0,
            borderRadius: 4,
        }],
    };

    const chartHeight = fixedChartHeight ?? Math.max(180, sorted.length * 30);

    return (
        <div className="bg-card rounded-xl border border-sidebar-border/70 dark:border-sidebar-border shadow-sm p-4 shared-card">
            {/* Header: título + controles */}
            <div className="flex items-start justify-between mb-0.5">
                <h3 className="text-[11px] font-bold text-muted-foreground flex items-center gap-1.5">
                    <Icon className="h-3.5 w-3.5 shrink-0" style={{ color }} />
                    {titulo}
                </h3>
                <div className="flex items-center gap-1.5">
                    <span className="text-[9px] font-semibold px-1.5 py-0.5 rounded-full" style={{ background: `${color}25`, color }}>
                        {sorted.length} personas
                    </span>
                    <button
                        type="button"
                        title="Descargar imagen de esta gráfica"
                        onClick={handleDescargar}
                        disabled={descargando}
                        className="flex items-center justify-center h-5 w-5 rounded hover:bg-muted/70 transition-colors disabled:opacity-50"
                        style={{ color: '#9ca3af' }}
                        onMouseEnter={e => { if (!descargando) e.currentTarget.style.color = color; }}
                        onMouseLeave={e => (e.currentTarget.style.color = '#9ca3af')}
                    >
                        {descargando
                            ? <LoaderCircle className="h-3.5 w-3.5 animate-spin" />
                            : <Download className="h-3.5 w-3.5" />
                        }
                    </button>
                </div>
            </div>
            <p className="text-[9px] text-muted-foreground mb-1">{subtitulo}</p>
            <p className="text-xs font-extrabold mb-3" style={{ color }}>
                Total: {totalFormateado}
            </p>
            {/* ref solo sobre el wrapper del canvas de Chart.js */}
            <div ref={chartWrapperRef} style={{ height: chartHeight }}>
                <Bar
                    data={chartData}
                    plugins={[ChartDataLabels]}
                    options={{
                        indexAxis: 'y' as const,
                        responsive: true,
                        maintainAspectRatio: false,
                        layout: { padding: { right: 72 } },
                        plugins: {
                            legend: { display: false },
                            tooltip: { enabled: false },
                            datalabels: {
                                anchor: 'end',
                                align: 'end',
                                clip: false,
                                color: '#000000',
                                font: { size: 9, weight: 'bold' as const },
                                formatter: (value: number) =>
                                    new Intl.NumberFormat('es-CO', {
                                        style: 'currency',
                                        currency: 'COP',
                                        maximumFractionDigits: 0,
                                    }).format(value),
                            },
                        },
                        scales: {
                            x: {
                                beginAtZero: true,
                                max: max * 1.75,
                                display: false,
                                grid: { display: false },
                            },
                            y: {
                                ticks: {
                                    color: '#000000',
                                    font: { size: 9 },
                                    crossAlign: 'far' as const,
                                },
                                grid: { display: false },
                            },
                        },
                    }}
                />
            </div>
        </div>
    );
}

// Guards defensivos fuera del componente (constantes)
const DEFAULT_PAGINATOR: Paginator = { data: [], links: [], total: 0, current_page: 1, per_page: 25 };
const DEFAULT_INDICADORES: IndicadoresGlobales = { total_registros: 0, total_rechazos: 0, total_cal_rechazos: 0, total_cal_rechazos_2: 0, total_valor_x_dia: 0, total_valor_var: 0, total_valor_perdido: 0, total_meta_1: 0, total_meta_2: 0, prom_rechazos: 0, colaboradores_unicos: 0, vehiculos_unicos: 0 };
const DEFAULT_TOTALES_DIA: TotalesPorDia = { fechas: [], rechazos: [], valor_x_dia: [], valor_var: [], valor_perdido: [] };
const DEFAULT_TOTALES_MES: TotalesMensuales = { meses: [], rechazos: [], valor_var: [], valor_perdido: [], meta_1: [], meta_2: [] };
const DEFAULT_CATALOGOS: Catalogos = { cargos: [] };
const DEFAULT_INDICADORES_CARGO: IndicadoresPorCargo = { conductores: [], responsables: [], auxiliares: [] };

export default function CompensacionVariableDiariaIndex() {
    const pageProps = usePage<Record<string, unknown>>().props || {};

    console.log('CompensacionVariableDiariaIndex pageProps:', pageProps);

    const data: Paginator = (pageProps.data as Paginator) ?? DEFAULT_PAGINATOR;
    const indicadores: IndicadoresGlobales = (pageProps.indicadores as IndicadoresGlobales) ?? DEFAULT_INDICADORES;
    const indicadoresPorCargo: IndicadoresPorCargo = (pageProps.indicadores_por_cargo as IndicadoresPorCargo) ?? DEFAULT_INDICADORES_CARGO;
    const totales_por_dia: TotalesPorDia = (pageProps.totales_por_dia as TotalesPorDia) ?? DEFAULT_TOTALES_DIA;
    const totales_mensuales: TotalesMensuales = (pageProps.totales_mensuales as TotalesMensuales) ?? DEFAULT_TOTALES_MES;
    const filters: FiltrosReales = pageProps.filters || {};
    const catalogos: Catalogos = (pageProps.catalogos as Catalogos) || DEFAULT_CATALOGOS;
    // El controlador usa ->with('status', [...]) que el middleware comparte como pageProps.status
    const statusAlert = (pageProps.status as { type: string, message: string }) || null;

    console.log('CompensacionVariableDiariaIndex data:', { data, indicadores, totales_por_dia, totales_mensuales, filters, catalogos });

    const LS_HIDE_COLS = 'cvd_hidden_cols_v1';
    const [hiddenCols, setHiddenCols] = useState<Set<string>>(() => {
        try { const s = localStorage.getItem(LS_HIDE_COLS); return s ? new Set(JSON.parse(s)) : new Set(COLUMNAS.filter(([,, h]) => !h).map(([k]) => k)); } catch { return new Set(); }
    });
    useEffect(() => { try { localStorage.setItem(LS_HIDE_COLS, JSON.stringify(Array.from(hiddenCols))); } catch { /* empty */ } }, [hiddenCols]);
    const toggleCol = (k: string) => { const next = new Set(hiddenCols); if (next.has(k)) next.delete(k); else next.add(k); setHiddenCols(next); };
    const [colsModalOpen, setColsModalOpen] = useState(false);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [selectedRow, setSelectedRow] = useState<CompensacionDiariaRow | null>(null);
    const [historialRow, setHistorialRow] = useState<CompensacionDiariaRow[]>([]);
    const [historialPag, setHistorialPag] = useState(1);
    const HIST_PER_PAGE = 15;
    const [calcularModalOpen, setCalcularModalOpen] = useState(false);

    const hoy = new Date();
    const anioActual = hoy.getFullYear();
    const mesActual = hoy.getMonth() + 1;
    const [calcularForm, setCalcularForm] = useState({ anio: anioActual, mes: mesActual });

    useEffect(() => {
        if (calcularModalOpen) {
            setCalcularForm({ anio: anioActual, mes: mesActual });
        }
    }, [calcularModalOpen, anioActual, mesActual]);

    const aniosDisponibles = useMemo(() => {
        const arr: number[] = [];
        for (let y = anioActual - 3; y <= anioActual + 1; y++) arr.push(y);
        return arr;
    }, [anioActual]);

    const periodoSeleccionado = useMemo(() => {
        const m = MESES_ES[calcularForm.mes] || `Mes ${calcularForm.mes}`;
        return `${m} de ${calcularForm.anio}`;
    }, [calcularForm]);

    const { processing: processingCalcular } = useForm({});

    const handleCalcular = () => {
        router.post(route('reparto.compensacion-variable-diaria.calcular'), {
            anio: calcularForm.anio,
            mes: calcularForm.mes,
            ...(centroPlan ? { centro_plan: centroPlan } : {}),
        }, {
            onSuccess: () => setCalcularModalOpen(false),
        });
    };

    const parseFilterArray = (val: string | string[] | undefined): string[] => {
        if (!val) return [];
        if (Array.isArray(val)) return val;
        return val.split(',').map((s) => s.trim()).filter(Boolean);
    };

    const hoyDate = new Date();
    const primerDiaMes = `${hoyDate.getFullYear()}-${String(hoyDate.getMonth() + 1).padStart(2, '0')}-01`;
    const ultimoDiaMes = new Date(hoyDate.getFullYear(), hoyDate.getMonth() + 1, 0).toISOString().split('T')[0];

    const [formFilters, setFormFilters] = useState<FiltrosReales & { anio?: number | string; mes?: string | string[]; cedula?: string | string[]; nombre_completo?: string | string[]; cargo?: string | string[]; placa?: string | string[]; transporte?: string | string[]; }>({
        fecha_desde: (filters.fecha_desde as string) || primerDiaMes,
        fecha_hasta: (filters.fecha_hasta as string) || ultimoDiaMes,
        buscar_colaborador: (filters.buscar_colaborador as string) || '',
        cargo: parseFilterArray(filters.cargo),
        cedula: parseFilterArray(filters.cedula),
        nombre_completo: parseFilterArray(filters.nombre_completo),
        placa: parseFilterArray(filters.placa),
        transporte: parseFilterArray(filters.transporte),
    });
    const centroPlan = filters.centro_plan === 'UC' || filters.centro_plan === 'UD'
        ? filters.centro_plan
        : '';
    const filtersKey = JSON.stringify(filters);
    useEffect(() => {
        setFormFilters(prev => ({
            ...prev,
            fecha_desde: (filters.fecha_desde as string) || primerDiaMes,
            fecha_hasta: (filters.fecha_hasta as string) || ultimoDiaMes,
            buscar_colaborador: (filters.buscar_colaborador as string) || '',
            cargo: parseFilterArray(filters.cargo),
            cedula: parseFilterArray(filters.cedula),
            nombre_completo: parseFilterArray(filters.nombre_completo),
            placa: parseFilterArray(filters.placa),
            transporte: parseFilterArray(filters.transporte),
        }));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [filtersKey]);

    const handleCentroChange = (nextCentro: 'UC' | 'UD') => {
        if (centroPlan === nextCentro) return;

        const cleanParams: Record<string, string> = {};
        Object.entries(formFilters).forEach(([k, v]) => {
            if (Array.isArray(v)) {
                if (v.length > 0) cleanParams[k] = v.join(',');
            } else if (v !== '' && v !== null && v !== undefined) {
                cleanParams[k] = String(v);
            }
        });
        cleanParams['centro_plan'] = nextCentro;

        router.get(route('reparto.compensacion-variable-diaria.index'), cleanParams, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const executeFilterQuery = (filtersObj: typeof formFilters) => {
        const cleanParams: Record<string, string> = {};
        Object.entries(filtersObj).forEach(([k, v]) => {
            if (Array.isArray(v)) {
                if (v.length > 0) cleanParams[k] = v.join(',');
            } else if (v !== '' && v !== null && v !== undefined) {
                cleanParams[k] = String(v);
            }
        });
        if (centroPlan) cleanParams['centro_plan'] = centroPlan;
        router.get(route('reparto.compensacion-variable-diaria.index'), cleanParams, {
            preserveState: true, preserveScroll: true, replace: true,
        });
    };

    const limpiarFiltros = () => {
        const vacio = {
            fecha_desde: '', fecha_hasta: '',
            buscar_colaborador: '',
            cargo: [], cedula: [], nombre_completo: [], placa: [], transporte: [],
        };
        setFormFilters(vacio);
        router.get(
            route('reparto.compensacion-variable-diaria.index'),
            centroPlan ? { centro_plan: centroPlan } : {},
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const handleMultiSelectChange = (key: keyof typeof formFilters) => (vals: string[]) => {
        const updated = { ...formFilters, [key]: vals };
        setFormFilters(updated);
        executeFilterQuery(updated);
    };
    const handleDateInputChange = (key: 'fecha_desde' | 'fecha_hasta') => (v: string) => {
        const updated = { ...formFilters, [key]: v };
        setFormFilters(updated);
        executeFilterQuery(updated);
    };
    const handleBuscarColaboradorChange = (value: string) => {
        const updated = { ...formFilters, buscar_colaborador: value };
        setFormFilters(updated);
        executeFilterQuery(updated);
    };
    const handlePlacaChange = (value: string) => {
        const updated = { ...formFilters, placa: value ? [value] : [] };
        setFormFilters(updated);
        executeFilterQuery(updated);
    };

    const handleOpenDetail = async (row: CompensacionDiariaRow) => {
        setSelectedRow(row);
        setDrawerOpen(true);
        setHistorialRow([]);
        setHistorialPag(1);
        try {
            const res = await fetch(route('reparto.compensacion-variable-diaria.detalle', {
                id: row.id,
                centro_plan: centroPlan,
            }));
            const json = await res.json();
            if (json?.historial) setHistorialRow(json.historial);
        } catch { setHistorialRow([row]); }
    };

    const totalRegistros   = Number(indicadores?.total_registros   ?? 0) || 0;
    const totalValorVar    = Number(indicadores?.total_valor_var    ?? 0) || 0;
    const totalValorPerd   = Number(indicadores?.total_valor_perdido?? 0) || 0;
    const _totalRechazos    = Number(indicadores?.total_rechazos     ?? 0) || 0;
    const _promRechazos     = Number(indicadores?.prom_rechazos      ?? 0) || 0;
    const colsUnicos       = Number(indicadores?.colaboradores_unicos?? 0) || 0;
    const vehUnicos        = Number(indicadores?.vehiculos_unicos   ?? 0) || 0;
    const visibleCols = COLUMNAS.filter(([k]) => !hiddenCols.has(k));
    const _sparklineValorVar = totales_por_dia.valor_var || [];

    // Los gráficos usan todos los registros del filtro, no solo la página visible de la tabla.
    const conductoresData = indicadoresPorCargo.conductores;
    const responsablesData = indicadoresPorCargo.responsables;
    const auxiliaresData = indicadoresPorCargo.auxiliares;

    // Altura compartida: todas las cards de gráficas de rol usan la misma
    const alturaPorRol = useMemo(() => {
        const alturas = [conductoresData, responsablesData, auxiliaresData].map(
            arr => Math.max(180, Math.min(arr.length, 15) * 30)
        );
        return Math.max(...alturas);
    }, [conductoresData, responsablesData, auxiliaresData]);

    const hasFilters = (formFilters.fecha_desde || formFilters.fecha_hasta || formFilters.buscar_colaborador ||
        (formFilters.cargo as string[])?.length > 0 ||
        (formFilters.cedula as string[])?.length > 0 || (formFilters.nombre_completo as string[])?.length > 0 ||
        (formFilters.placa as string[])?.length > 0 || (formFilters.transporte as string[])?.length > 0 ||
        Boolean(centroPlan));

    // ─── RENDER ────────────────────────────────────────────────────────────────
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Compensación Variable Diaria" />

            <div className="bg-muted/40 min-h-screen w-full overflow-x-hidden">
                <div className="mx-auto box-border w-full max-w-full min-w-0 space-y-4 p-3 sm:p-4 md:p-5 lg:p-6 2xl:max-w-[1600px]">
                    {/* HERO / TÍTULO */}
                    <Card className="page-title-card px-8 py-6">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            {/* Icono + título + stats */}
                            <div className="flex items-center gap-3">
                                <div
                                    className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                    style={{ backgroundImage: 'var(--brand-green-gradient)' }}
                                >
                                    <CalendarDays className="h-7 w-7 text-white" />
                                </div>
                                <div className="min-w-0">
                                    <h1 className="text-foreground text-2xl font-bold tracking-tight sm:text-3xl">Compensación Variable Diaria</h1>
                                    {/* Stats debajo del título */}
                                    <div className="mt-1 flex items-center gap-4">
                                        <div className="text-left">
                                            <p className="text-muted-foreground text-[9px] font-semibold">Total ganado</p>
                                            <p
                                                className="text-base leading-tight font-extrabold tabular-nums"
                                                style={{ color: 'var(--color-brand-green)' }}
                                            >
                                                {new Intl.NumberFormat('es-CO', {
                                                    style: 'currency',
                                                    currency: 'COP',
                                                    maximumFractionDigits: 0,
                                                }).format(totalValorVar)}
                                            </p>
                                            <p className="text-muted-foreground text-[9px]">valor variable</p>
                                        </div>
                                        <div className="bg-border h-8 w-px" />
                                        <div className="text-left">
                                            <p className="text-muted-foreground text-[9px] font-semibold">Valor perdido</p>
                                            <p
                                                className="text-base leading-tight font-extrabold tabular-nums"
                                                style={{ color: totalValorPerd > 0 ? '#dc2626' : 'var(--color-brand-green)' }}
                                            >
                                                {new Intl.NumberFormat('es-CO', {
                                                    style: 'currency',
                                                    currency: 'COP',
                                                    maximumFractionDigits: 0,
                                                }).format(totalValorPerd)}
                                            </p>
                                            <p className="text-muted-foreground text-[9px]">
                                                {totalValorPerd > 0 ? 'por incumplimiento' : 'sin pérdidas'}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {/* Botones de acción */}
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="border-border bg-muted/50 inline-flex items-center rounded-lg border p-0.5">
                                    {(['UC', 'UD'] as const).map((centro) => (
                                        <button
                                            key={centro}
                                            type="button"
                                            onClick={() => handleCentroChange(centro)}
                                            className={`rounded-md px-3 py-1.5 text-xs font-bold transition-all ${
                                                centroPlan === centro
                                                    ? 'bg-brand-green text-white shadow-sm'
                                                    : 'text-muted-foreground hover:text-foreground hover:bg-background'
                                            }`}
                                            aria-pressed={centroPlan === centro}
                                        >
                                            {centro}
                                        </button>
                                    ))}
                                </div>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        setColsModalOpen(true);
                                    }}
                                >
                                    <Eye className="mr-1 h-3.5 w-3.5 sm:mr-1.5" />
                                    <span className="hidden sm:inline">Columnas</span>
                                    <span className="sm:hidden">Col.</span>
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={!centroPlan}
                                    onClick={() => {
                                        if (!centroPlan) return;
                                        const params: Record<string, unknown> = {};
                                        Object.entries(formFilters).forEach(([key, value]) => {
                                            if (Array.isArray(value)) {
                                                if (value.length > 0) params[key] = value.join(',');
                                            } else if (value !== '' && value !== null && value !== undefined) {
                                                params[key] = value;
                                            }
                                        });
                                        params.centro_plan = centroPlan;
                                        window.location.href = route('reparto.compensacion-variable-diaria.exportar', params);
                                    }}
                                >
                                    <Download className="mr-1 h-3.5 w-3.5 sm:mr-1.5" />
                                    <span className="hidden sm:inline">Exportar</span>
                                    <span className="sm:hidden">Exp.</span>
                                </Button>
                                <Button
                                    size="sm"
                                    className="font-semibold"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        setCalcularModalOpen(true);
                                    }}
                                >
                                    <RefreshCw className="mr-1 h-3.5 w-3.5 sm:mr-1.5" />
                                    <span className="hidden sm:inline">Calcular</span>
                                    <span className="sm:hidden">Cal.</span>
                                </Button>
                            </div>
                        </div>
                    </Card>

                    {statusAlert && (
                        <div
                            className={`flex items-start gap-3 rounded-xl border-2 p-4 text-sm font-medium shadow-md ${
                                statusAlert.type === 'success' ? 'text-emerald-800 dark:text-emerald-200' : 'text-rose-800 dark:text-rose-200'
                            }`}
                            style={
                                statusAlert.type === 'success'
                                    ? { background: `${COLOR_SUCCESS}18`, borderColor: COLOR_SUCCESS }
                                    : { background: '#dc26261a', borderColor: '#dc2626' }
                            }
                        >
                            <div
                                className="flex size-8 shrink-0 items-center justify-center rounded-full"
                                style={{ background: statusAlert.type === 'success' ? `${COLOR_SUCCESS}25` : '#dc262625' }}
                            >
                                {statusAlert.type === 'success' ? (
                                    <CheckCircle2 className="size-5" style={{ color: COLOR_SUCCESS }} />
                                ) : (
                                    <AlertTriangle className="size-5" style={{ color: '#dc2626' }} />
                                )}
                            </div>
                            <div className="flex min-w-0 flex-col gap-0.5">
                                <span className="text-sm font-bold" style={{ color: statusAlert.type === 'success' ? COLOR_SUCCESS : '#dc2626' }}>
                                    {statusAlert.type === 'success' ? 'Cálculo completado' : 'Error en el cálculo'}
                                </span>
                                <span className="text-xs font-normal opacity-90">{statusAlert.message}</span>
                            </div>
                        </div>
                    )}

                    {/* FILTROS */}
                    <div className="border-border/70 bg-card relative z-30 box-border w-full rounded-2xl border px-6 py-5 shadow-sm">
                        <div className="mb-3 flex items-center justify-between">
                            <span className="text-foreground flex items-center gap-1.5 text-xs font-semibold">
                                <Filter className="text-brand-green dark:text-brand-green-light h-3.5 w-3.5" />
                                Filtros de búsqueda
                            </span>
                            {hasFilters && (
                                <button
                                    type="button"
                                    onClick={limpiarFiltros}
                                    className="inline-flex items-center gap-1 text-xs font-medium text-red-600 hover:text-red-700 hover:underline"
                                >
                                    <X className="h-3.5 w-3.5" />
                                    Limpiar
                                </button>
                            )}
                        </div>
                        <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 sm:gap-3 lg:grid-cols-5">
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center text-[11px] font-medium">
                                    <Calendar className="text-muted-foreground/70 mr-1 inline h-3 w-3" />
                                    F. Desde
                                </Label>
                                <Input
                                    type="date"
                                    value={formFilters.fecha_desde || ''}
                                    className="h-8 rounded-lg text-xs"
                                    onChange={(e) => handleDateInputChange('fecha_desde')(e.target.value)}
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center text-[11px] font-medium">
                                    <Calendar className="text-muted-foreground/70 mr-1 inline h-3 w-3" />
                                    F. Hasta
                                </Label>
                                <Input
                                    type="date"
                                    value={formFilters.fecha_hasta || ''}
                                    className="h-8 rounded-lg text-xs"
                                    onChange={(e) => handleDateInputChange('fecha_hasta')(e.target.value)}
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center text-[11px] font-medium">
                                    <Users className="text-muted-foreground/70 mr-1 inline h-3 w-3" />
                                    Colaborador
                                </Label>
                                <Input
                                    value={formFilters.buscar_colaborador || ''}
                                    onChange={(e) => handleBuscarColaboradorChange(e.target.value)}
                                    placeholder="Cédula, nombre..."
                                    className="h-8 rounded-lg text-xs"
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center text-[11px] font-medium">
                                    <MapPin className="text-muted-foreground/70 mr-1 inline h-3 w-3" />
                                    Placa
                                </Label>
                                <Input
                                    value={parseFilterArray(formFilters.placa).join(', ')}
                                    onChange={(e) => handlePlacaChange(e.target.value)}
                                    placeholder="Placa..."
                                    className="h-8 rounded-lg text-xs"
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center text-[11px] font-medium">
                                    <FileSpreadsheet className="text-muted-foreground/70 mr-1 inline h-3 w-3" />
                                    Cargo
                                </Label>
                                <MultiSelectSearchable
                                    label=""
                                    placeholder="Todos los cargos"
                                    selectedValues={formFilters.cargo}
                                    options={catalogos.cargos}
                                    onChange={handleMultiSelectChange('cargo')}
                                />
                            </div>
                        </div>
                    </div>

                    {!centroPlan && (
                        <div className="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-medium text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-200">
                            Selecciona UC o UD para consultar los registros y habilitar la exportación.
                        </div>
                    )}

                    {/* ══ LAYOUT PRINCIPAL: 3 gráficas en fila + tabla ══ */}
                    <div className="box-border w-full min-w-0 space-y-5">
                        {/* GRÁFICAS · 3 compactas, responsive, con más espacio entre ellas */}
                        <div className="grid w-full min-w-0 grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="box-border w-full min-w-0">
                                <GraficoBarrasValorDiario data={totales_por_dia} />
                            </div>
                            <div className="box-border w-full min-w-0">
                                <GraficoLineaRechazos data={totales_por_dia} />
                            </div>
                            <div className="box-border w-full min-w-0">
                                <GraficoBarrasMensual data={totales_mensuales} />
                            </div>
                        </div>

                        {/* GRÁFICAS POR ROL · barras horizontales */}
                        <div className="grid w-full min-w-0 grid-cols-1 gap-4 lg:grid-cols-3">
                            <div className="box-border w-full min-w-0">
                                <GraficoBarrasHorizontalesPorRol
                                    titulo="Conductores"
                                    subtitulo="Valor variable ganado por conductor"
                                    entries={conductoresData}
                                    color="#3b82f6"
                                    icon={Truck}
                                    nombreArchivo="compensacion-conductores"
                                    fixedChartHeight={alturaPorRol}
                                />
                            </div>
                            <div className="box-border w-full min-w-0">
                                <GraficoBarrasHorizontalesPorRol
                                    titulo="Responsables de Reparto"
                                    subtitulo="Valor variable ganado por responsable"
                                    entries={responsablesData}
                                    color="#f59e0b"
                                    icon={Users}
                                    nombreArchivo="compensacion-responsables"
                                    fixedChartHeight={alturaPorRol}
                                />
                            </div>
                            <div className="box-border w-full min-w-0">
                                <GraficoBarrasHorizontalesPorRol
                                    titulo="Auxiliares"
                                    subtitulo="Valor variable ganado por auxiliar"
                                    entries={auxiliaresData}
                                    color="#9ca3af"
                                    icon={Users}
                                    nombreArchivo="compensacion-auxiliares"
                                    fixedChartHeight={alturaPorRol}
                                />
                            </div>
                        </div>

                        {/* Tabla paginada */}
                        <SharedTableCard>
                            <SharedTableToolbar className="flex-col sm:flex-row">
                                <div className="shared-table-heading">
                                    <AlertCircle className="shared-table-title-icon h-8 w-10" />
                                    <h2 className="shared-table-title">Detalle variable diaria</h2>
                                    {(data?.total ?? 0) > 0 && (
                                        <Badge className="ml-2 border border-emerald-400/40 bg-emerald-500/20 text-[10px] whitespace-nowrap text-emerald-900 sm:text-xs dark:text-emerald-100">
                                            {((data?.current_page ?? 1) - 1) * (data?.per_page ?? 15) + 1}–
                                            {Math.min((data?.current_page ?? 1) * (data?.per_page ?? 15), data?.total ?? 0)} / {data?.total ?? 0}
                                        </Badge>
                                    )}
                                </div>
                                <div className="flex items-center gap-2 self-end text-xs sm:self-auto">
                                    <span className="text-[11px] font-medium">Mostrar:</span>
                                    <select
                                        defaultValue={data?.per_page ?? 15}
                                        onChange={(e) =>
                                            router.get(
                                                route('reparto.compensacion-variable-diaria.index'),
                                                {
                                                    ...formFilters,
                                                    ...(centroPlan ? { centro_plan: centroPlan } : {}),
                                                    per_page: e.target.value,
                                                },
                                                { preserveState: true, preserveScroll: true, replace: true },
                                            )
                                        }
                                        className="shared-table-page-size"
                                    >
                                        <option value="10">10 registros</option>
                                        <option value="25">25 registros</option>
                                        <option value="50">50 registros</option>
                                        <option value="100">100 registros</option>
                                        <option value="200">200 registros</option>
                                    </select>
                                </div>
                            </SharedTableToolbar>
                            <Table className="w-full text-[10px] whitespace-nowrap sm:text-xs">
                                <TableHeader className="sticky top-0 z-10">
                                    <TableRow className="shared-table-head-row">
                                        <TableHead className="shared-table-head-cell w-10 text-center whitespace-nowrap">#</TableHead>
                                        {visibleCols.map(([k, label]) => (
                                            <TableHead key={k as string} className="shared-table-head-cell whitespace-nowrap">
                                                {label}
                                            </TableHead>
                                        ))}
                                        <TableHead className="shared-table-head-cell w-10 text-center">
                                            <Eye className="inline size-3.5" />
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {(data?.data || []).length === 0 &&
                                        (() => {
                                            // Precarga: generar filas para cada día del mes actual (o filtrado)
                                            const hoy = new Date();
                                            let year = hoy.getFullYear();
                                            let month = hoy.getMonth(); // 0-indexed
                                            if (formFilters.fecha_desde) {
                                                const d = new Date(formFilters.fecha_desde + 'T00:00:00');
                                                year = d.getFullYear();
                                                month = d.getMonth();
                                            }
                                            const diasEnMes = new Date(year, month + 1, 0).getDate();
                                            const dias: string[] = [];
                                            for (let d = 1; d <= diasEnMes; d++) {
                                                dias.push(`${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`);
                                            }
                                            return dias.map((fecha, idx) => (
                                                <TableRow
                                                    key={fecha}
                                                    className="border-b border-emerald-100/60 opacity-60 dark:border-emerald-900/30"
                                                >
                                                    <TableCell className="text-muted-foreground w-10 border-r border-emerald-100/60 px-2 py-1.5 text-center text-[10px] sm:px-3">
                                                        {idx + 1}
                                                    </TableCell>
                                                    {visibleCols.map(([k]) => (
                                                        <TableCell
                                                            key={k as string}
                                                            className="text-muted-foreground px-2 py-1.5 text-[10px] whitespace-nowrap sm:px-3"
                                                        >
                                                            {k === 'fecha' ? formatDate(fecha) : '—'}
                                                        </TableCell>
                                                    ))}
                                                    <TableCell className="w-10 px-2 py-1.5" />
                                                </TableRow>
                                            ));
                                        })()}
                                    {(data?.data || []).map((row, idx) => (
                                        <TableRow
                                            key={row.id}
                                            className="cursor-pointer border-b border-emerald-100/80 transition-colors hover:bg-emerald-50/70 dark:border-emerald-900/40 dark:hover:bg-emerald-950/40"
                                            onClick={() => handleOpenDetail(row)}
                                        >
                                            <TableCell className="w-10 border-r border-emerald-100/80 px-2 py-1.5 text-center text-[10px] font-semibold text-emerald-700 select-none sm:px-3 sm:py-2 sm:text-xs dark:border-emerald-900/40 dark:text-emerald-400">
                                                {((data?.current_page ?? 1) - 1) * (data?.per_page ?? 15) + idx + 1}
                                            </TableCell>
                                            {visibleCols.map(([k]) => {
                                                const val = row[k as keyof CompensacionDiariaRow];
                                                let display: React.ReactNode = val === null || val === undefined || val === '' ? '-' : String(val);
                                                // Lee cal_rechazos del backend: 1.0 = ganó 100% | 0.8 = ganó 80% | 0.0 = ganó 0%
                                                // Misma lógica que CompensacionVariableDiariaImportService.php
                                                const calRechazos = Number(row.cal_rechazos) || 0;
                                                const pct100 = calRechazos >= 1.0;
                                                const pct80 = calRechazos >= 0.8 && calRechazos < 1.0;
                                                const pct0 = calRechazos === 0;
                                                const _labelPct = pct100 ? '100%' : pct80 ? '80%' : '0%';
                                                const colorRechazos = pct0 ? COLOR_CRITICAL : pct80 ? COLOR_WARNING : COLOR_SUCCESS;
                                                const isMoney = ['valor_x_dia', 'valor_var'].includes(k as string);
                                                if (isMoney) display = formatCurrency(Number(val) || 0);
                                                if (k === 'valor_perdido') {
                                                    // valor_perdido viene calculado del backend: valor_x_dia − valor_var
                                                    const perdido = Number(val) || 0;
                                                    const colorPerdido = pct100 ? COLOR_SUCCESS : pct80 ? COLOR_WARNING : COLOR_CRITICAL;
                                                    display = (
                                                        <span className="text-[10px] font-semibold" style={{ color: colorPerdido }}>
                                                            {formatCurrency(perdido)}
                                                        </span>
                                                    );
                                                }
                                                if (k === 'fecha') display = formatDate(val as string | null);
                                                if (k === 'cedula' || k === 'placa')
                                                    display = (
                                                        <Badge
                                                            variant="outline"
                                                            className="px-1.5 py-0.5 text-[10px]"
                                                            style={
                                                                k === 'placa'
                                                                    ? { borderColor: `${COLOR_BLUE}55`, color: COLOR_BLUE }
                                                                    : { borderColor: `${COLOR_MODULO}55`, color: COLOR_MODULO }
                                                            }
                                                        >
                                                            {(val as string) || '-'}
                                                        </Badge>
                                                    );
                                                if (k === 'rechazos') {
                                                    const v = Number(val);
                                                    display =
                                                        val !== null && val !== undefined && val !== '' ? (
                                                            <span className="font-semibold" style={{ color: colorRechazos }}>
                                                                {v}%
                                                            </span>
                                                        ) : (
                                                            '-'
                                                        );
                                                }
                                                if (k === 'meta_1') {
                                                    // Meta 1 = valor_x_dia × 1.0 (lo que ganaría al 100%)
                                                    const m1 = Number(val) || 0;
                                                    display =
                                                        m1 > 0 ? (
                                                            <span className="text-[10px] font-semibold" style={{ color: COLOR_SUCCESS }}>
                                                                {formatCurrency(m1)}
                                                            </span>
                                                        ) : (
                                                            <span className="text-muted-foreground/40 text-[10px]">—</span>
                                                        );
                                                }
                                                if (k === 'meta_2') {
                                                    // Meta 2 = valor_x_dia × 0.8 (lo que ganaría al 80%)
                                                    const m2 = Number(val) || 0;
                                                    display =
                                                        m2 > 0 ? (
                                                            <span className="text-[10px] font-semibold" style={{ color: COLOR_WARNING }}>
                                                                {formatCurrency(m2)}
                                                            </span>
                                                        ) : (
                                                            <span className="text-muted-foreground/40 text-[10px]">—</span>
                                                        );
                                                }
                                                return (
                                                    <TableCell
                                                        key={k as string}
                                                        className="text-foreground px-2 py-1.5 text-[10px] whitespace-nowrap sm:px-3 sm:py-2 sm:text-xs"
                                                    >
                                                        {display}
                                                    </TableCell>
                                                );
                                            })}
                                            <TableCell
                                                className="w-10 px-2 py-1.5"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    handleOpenDetail(row);
                                                }}
                                            >
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    className="h-6 w-6 p-0 hover:bg-emerald-100 dark:hover:bg-emerald-900"
                                                    style={{ color: COLOR_MODULO }}
                                                >
                                                    <Eye className="size-3.5" />
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {/* Total fila */}
                                    {(data?.data || []).length > 0 &&
                                        (() => {
                                            const rows = data?.data || [];
                                            const totalGanado = rows.reduce((s, r) => s + (Number(r.valor_var) || 0), 0);
                                            return (
                                                <TableRow className="border-t-2 border-emerald-400/60 bg-emerald-50/80 font-bold dark:border-emerald-600/60 dark:bg-emerald-950/40">
                                                    <TableCell className="w-10 border-r border-emerald-200/80 px-2 py-2 text-center text-[10px] text-emerald-700 sm:px-3 sm:text-xs dark:border-emerald-800/80 dark:text-emerald-300">
                                                        Σ
                                                    </TableCell>
                                                    {visibleCols.map(([k]) => (
                                                        <TableCell
                                                            key={k as string}
                                                            className="px-2 py-2 text-[10px] whitespace-nowrap sm:px-3 sm:text-xs"
                                                        >
                                                            {k === 'valor_var' ? (
                                                                <span className="text-[11px] font-extrabold" style={{ color: COLOR_SUCCESS }}>
                                                                    {formatCurrency(totalGanado)}
                                                                </span>
                                                            ) : k === 'nombre_completo' ? (
                                                                <span className="text-[10px] font-semibold text-emerald-700 dark:text-emerald-300">
                                                                    {rows.length} registros
                                                                </span>
                                                            ) : null}
                                                        </TableCell>
                                                    ))}
                                                    <TableCell className="w-10 px-2 py-2" />
                                                </TableRow>
                                            );
                                        })()}
                                </TableBody>
                            </Table>
                            <SharedTableFooter>
                                <div>
                                    Pág {data?.current_page} · Total {data?.total} registros
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    {(data?.links || []).slice(1, -1).map((l, i) => (
                                        <Link
                                            key={i}
                                            href={l.url || '#'}
                                            className={`rounded-md border px-2.5 py-1 text-[11px] ${l.active ? 'border-transparent text-white' : 'bg-card border-sidebar-border/70 dark:border-sidebar-border hover:bg-muted/60'} ${!l.url ? 'pointer-events-none opacity-40' : ''}`}
                                            preserveState
                                            preserveScroll
                                            style={l.active ? { background: COLOR_MODULO } : {}}
                                        >
                                            {l.label.replace(/&laquo;|&raquo;/g, '')}
                                        </Link>
                                    ))}
                                </div>
                            </SharedTableFooter>
                        </SharedTableCard>
                    </div>

                    {/* FOOTER */}
                    <footer className="text-muted-foreground border-sidebar-border/70 dark:border-sidebar-border space-y-1 border-t pt-2 text-[10px]">
                        <div>
                            <b className="text-muted-foreground">Fuente</b> · Tabla compensaciones_variables_diarias — generada desde Eventos de
                            Tripulación.
                        </div>
                        <div>
                            <b className="text-muted-foreground">Cálculo</b> · Valor x Día = valor_cvd del cargo ÷ 26 · % ganado: 100% si rechazos{' '}
                            {'<'} 2,0% · 80% si {'<'} 2,4% · 0% si ≥ 2,4% · Valor Perdido = Valor x Día − Valor Variable.
                        </div>
                        <div>
                            <b className="text-muted-foreground">Alcance</b> · {totalRegistros.toLocaleString()} registros · {colsUnicos}{' '}
                            colaboradores · {vehUnicos} vehículos
                        </div>
                        <div className="flex items-center gap-1">
                            <span className="inline-block h-1.5 w-1.5 animate-pulse rounded-full" style={{ background: COLOR_MODULO }} />
                            Recalculable manualmente con el botón <b>"Calcular desde Eventos"</b>
                        </div>
                    </footer>
                </div>
            </div>

            {/* Dialog Columnas */}
            <Dialog open={colsModalOpen} onOpenChange={setColsModalOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="text-sm font-bold">Personalizar Columnas</DialogTitle>
                    </DialogHeader>
                    <div className="grid max-h-[60vh] grid-cols-2 gap-2 overflow-y-auto py-2">
                        {COLUMNAS.map(([k, label]) => (
                            <label key={k as string} className="hover:bg-muted/60 flex cursor-pointer items-center gap-2 rounded px-2 py-1 text-xs">
                                <input
                                    type="checkbox"
                                    checked={!hiddenCols.has(k as string)}
                                    onChange={() => toggleCol(k as string)}
                                    className="border-input rounded"
                                    style={{ accentColor: COLOR_MODULO }}
                                />
                                <span>{label}</span>
                            </label>
                        ))}
                    </div>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline" size="sm">
                                Cerrar
                            </Button>
                        </DialogClose>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Dialog Calcular */}
            <Dialog open={calcularModalOpen} onOpenChange={setCalcularModalOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2 text-sm font-bold">
                            <RefreshCw className="size-4" style={{ color: COLOR_MODULO }} />
                            Calcular Compensación Variable Diaria
                        </DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center gap-1 text-[11px] font-bold">
                                    <Calendar className="h-3 w-3 shrink-0" style={{ color: COLOR_MODULO }} />
                                    Mes
                                </Label>
                                <select
                                    value={calcularForm.mes}
                                    onChange={(e) => setCalcularForm({ ...calcularForm, mes: Number(e.target.value) })}
                                    className="border-sidebar-border/70 dark:border-sidebar-border bg-card h-9 w-full rounded-lg border px-2 text-xs focus:ring-1 focus:outline-none"
                                    style={{ '--tw-ring-color': COLOR_MODULO } as React.CSSProperties}
                                >
                                    {Object.entries(MESES_ES).map(([num, nombre]) => (
                                        <option key={num} value={Number(num)}>
                                            {nombre}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid gap-1">
                                <Label className="text-muted-foreground flex items-center gap-1 text-[11px] font-bold">
                                    <CalendarDays className="h-3 w-3 shrink-0" style={{ color: COLOR_MODULO }} />
                                    Año
                                </Label>
                                <select
                                    value={calcularForm.anio}
                                    onChange={(e) => setCalcularForm({ ...calcularForm, anio: Number(e.target.value) })}
                                    className="border-sidebar-border/70 dark:border-sidebar-border bg-card h-9 w-full rounded-lg border px-2 text-xs focus:ring-1 focus:outline-none"
                                    style={{ '--tw-ring-color': COLOR_MODULO } as React.CSSProperties}
                                >
                                    {aniosDisponibles.map((y) => (
                                        <option key={y} value={y}>
                                            {y}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>

                        <p className="text-muted-foreground text-xs">
                            El sistema calculará automáticamente la compensación variable diaria para{' '}
                            <strong style={{ color: COLOR_MODULO }}>{periodoSeleccionado}</strong>, usando los datos de{' '}
                            <strong>Eventos de Tripulación</strong> del período seleccionado.
                        </p>

                        <div
                            className="space-y-1 rounded-xl border p-3 text-[11px]"
                            style={{ background: `${COLOR_MODULO}0d`, borderColor: `${COLOR_MODULO}33`, color: COLOR_MODULO }}
                        >
                            <p className="font-semibold">El sistema calculará automáticamente:</p>
                            <p>· Valor del día (valor_cvd del cargo ÷ 26)</p>
                            <p>· 100% del valor si rechazos {'<'} 2,0%</p>
                            <p>· 80% del valor si rechazos {'<'} 2,4%</p>
                            <p>· 0% si rechazos ≥ 2,4%</p>
                            <p>· Valor Variable y Valor Perdido</p>
                            <p>· Cargo desde la planeación (eventos de tripulación)</p>
                        </div>
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button type="button" variant="outline" size="sm">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button size="sm" style={{ backgroundColor: COLOR_MODULO }} onClick={handleCalcular} disabled={processingCalcular}>
                            {processingCalcular ? (
                                <>
                                    <LoaderCircle className="mr-1 size-3.5 animate-spin" />
                                    Calculando...
                                </>
                            ) : (
                                <>
                                    <RefreshCw className="mr-1 size-3.5" />
                                    Calcular {periodoSeleccionado}
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Sheet detalle */}
            <Sheet open={drawerOpen} onOpenChange={setDrawerOpen}>
                <SheetContent side="right" className="w-full overflow-y-auto p-4 sm:max-w-xl sm:p-6 md:max-w-2xl lg:max-w-3xl xl:max-w-4xl">
                    <SheetHeader className="border-sidebar-border/70 dark:border-sidebar-border border-b pb-2">
                        <SheetTitle className="text-foreground text-base font-bold">Detalle del Registro</SheetTitle>
                    </SheetHeader>
                    {selectedRow && (
                        <div className="mt-4 space-y-4">
                            <div
                                className="rounded-xl p-4 text-white shadow-md"
                                style={{ backgroundImage: `linear-gradient(135deg, ${COLOR_MODULO}, ${COLOR_ROSE})` }}
                            >
                                <div className="text-[10px] font-bold" style={{ color: '#ffffffcc' }}>
                                    {selectedRow.cargo || 'Cargo no especificado'}
                                </div>
                                <div className="mt-0.5 text-lg font-extrabold sm:text-xl">{selectedRow.nombre_completo || '(Sin nombre)'}</div>
                                <div className="mt-3 flex flex-wrap gap-2.5 text-[11px] font-medium sm:gap-4" style={{ color: '#ffffffdd' }}>
                                    <span className="flex items-center gap-1 rounded-md bg-white/10 px-2 py-0.5">
                                        <Calendar className="size-3" /> {formatDate(selectedRow.fecha)}
                                    </span>
                                    <span className="flex items-center gap-1 rounded-md bg-white/10 px-2 py-0.5">
                                        <Truck className="size-3" /> {selectedRow.placa || '-'}
                                    </span>
                                    <span className="flex items-center gap-1 rounded-md bg-white/10 px-2 py-0.5">
                                        <Fingerprint className="size-3" /> {selectedRow.cedula || '-'}
                                    </span>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-4">
                                <KpiCard
                                    label="Rechazos"
                                    value={`${selectedRow.rechazos || 0}%`}
                                    icon={AlertTriangle}
                                    color={
                                        Number(selectedRow.rechazos || 0) >= 2.4
                                            ? COLOR_CRITICAL
                                            : Number(selectedRow.rechazos || 0) >= 2.0
                                              ? COLOR_WARNING
                                              : COLOR_SUCCESS
                                    }
                                />
                                <KpiCard
                                    label="Valor x Día"
                                    value={formatCurrency(Number(selectedRow.valor_x_dia) || 0)}
                                    icon={DollarSign}
                                    color={COLOR_CYAN}
                                />
                                <KpiCard
                                    label="Valor Variable"
                                    value={formatCurrency(Number(selectedRow.valor_var) || 0)}
                                    icon={TrendingUp}
                                    color={COLOR_SUCCESS}
                                />
                                <KpiCard
                                    label="Valor Perdido"
                                    value={formatCurrency(Number(selectedRow.valor_perdido) || 0)}
                                    icon={TrendingDown}
                                    color={COLOR_CRITICAL}
                                />
                                <KpiCard label="% Variable" value={selectedRow.porcentaje_variable || '-'} icon={Users} color={COLOR_BLUE} />
                                <KpiCard label="% No Cum" value={selectedRow.porcentaje_variable_no_cum || '-'} icon={Clock} color={COLOR_PURPLE} />
                                <KpiCard
                                    label="% Ganado"
                                    value={formatCurrency(Number(selectedRow.cal_rechazos) || 0)}
                                    icon={DollarSign}
                                    color={COLOR_WARNING}
                                />
                                <KpiCard
                                    label="Meta 1 (100%)"
                                    value={formatCurrency(Number(selectedRow.meta_1) || 0)}
                                    icon={Target}
                                    color={COLOR_SUCCESS}
                                    sub="Si rechazos < 2,0%"
                                />
                                <KpiCard
                                    label="Meta 2 (80%)"
                                    value={formatCurrency(Number(selectedRow.meta_2) || 0)}
                                    icon={Target}
                                    color={COLOR_BLUE}
                                    sub="Si rechazos < 2,4%"
                                />
                            </div>

                            {historialRow.length > 0 &&
                                (() => {
                                    const totalPages = Math.ceil(historialRow.length / HIST_PER_PAGE);
                                    const paginated = historialRow.slice((historialPag - 1) * HIST_PER_PAGE, historialPag * HIST_PER_PAGE);
                                    const totalValVar = historialRow.reduce((s, h) => s + (Number(h.valor_var) || 0), 0);
                                    const totalValPerd = historialRow.reduce((s, h) => s + (Number(h.valor_perdido) || 0), 0);
                                    const promRech =
                                        historialRow.length > 0
                                            ? historialRow.reduce((s, h) => s + (Number(h.rechazos) || 0), 0) / historialRow.length
                                            : 0;
                                    return (
                                        <div className="border-sidebar-border/70 dark:border-sidebar-border bg-card shared-card rounded-xl border p-3 shadow-sm sm:p-4">
                                            <div className="mb-3 flex items-center justify-between">
                                                <span className="text-muted-foreground text-[11px] font-bold">
                                                    Todos los registros {selectedRow?.anio ?? ''} — {historialRow.length} día
                                                    {historialRow.length !== 1 ? 's' : ''}
                                                </span>
                                                <span className="text-muted-foreground text-[10px]">
                                                    Pág {historialPag}/{totalPages}
                                                </span>
                                            </div>
                                            <div className="overflow-x-auto">
                                                <Table className="w-full">
                                                    <TableHeader>
                                                        <TableRow className="bg-muted/50">
                                                            <TableHead className="px-2 py-1.5 text-[10px]">Fecha</TableHead>
                                                            <TableHead className="px-2 py-1.5 text-[10px]">Placa</TableHead>
                                                            <TableHead className="px-2 py-1.5 text-[10px]">Rechazos</TableHead>
                                                            <TableHead className="px-2 py-1.5 text-[10px]">Valor Var</TableHead>
                                                            <TableHead className="px-2 py-1.5 text-[10px]">% Var</TableHead>
                                                        </TableRow>
                                                    </TableHeader>
                                                    <TableBody>
                                                        {paginated.map((h) => (
                                                            <TableRow key={h.id} className="hover:bg-muted/60">
                                                                <TableCell className="px-2 py-1.5 text-[11px]">{formatDate(h.fecha)}</TableCell>
                                                                <TableCell className="px-2 py-1.5 text-[11px]">{h.placa || '-'}</TableCell>
                                                                <TableCell
                                                                    className="px-2 py-1.5 text-[11px] font-semibold"
                                                                    style={{
                                                                        color:
                                                                            Number(h.rechazos || 0) >= 2.4
                                                                                ? COLOR_CRITICAL
                                                                                : Number(h.rechazos || 0) >= 2.0
                                                                                  ? COLOR_WARNING
                                                                                  : COLOR_SUCCESS,
                                                                    }}
                                                                >
                                                                    {h.rechazos !== null && h.rechazos !== undefined ? `${h.rechazos}%` : '-'}
                                                                </TableCell>
                                                                <TableCell className="px-2 py-1.5 text-[11px]">
                                                                    {formatCurrency(Number(h.valor_var) || 0)}
                                                                </TableCell>
                                                                <TableCell className="px-2 py-1.5 text-[11px]">
                                                                    {h.porcentaje_variable || '-'}
                                                                </TableCell>
                                                            </TableRow>
                                                        ))}
                                                    </TableBody>
                                                    {/* Fila de totales */}
                                                    <tfoot>
                                                        <tr className="bg-muted/40 border-t-2 font-bold">
                                                            <td className="text-muted-foreground px-2 py-2 text-[10px] font-bold" colSpan={2}>
                                                                TOTAL {historialRow.length} días
                                                            </td>
                                                            <td
                                                                className="px-2 py-2 text-[11px] font-bold"
                                                                style={{
                                                                    color:
                                                                        promRech >= 2.4
                                                                            ? COLOR_CRITICAL
                                                                            : promRech >= 2.0
                                                                              ? COLOR_WARNING
                                                                              : COLOR_SUCCESS,
                                                                }}
                                                            >
                                                                {promRech.toFixed(2)}% prom
                                                            </td>
                                                            <td className="px-2 py-2 text-[11px] font-bold" style={{ color: COLOR_SUCCESS }}>
                                                                {formatCurrency(totalValVar)}
                                                            </td>
                                                            <td className="px-2 py-2 text-[11px] font-bold" style={{ color: COLOR_CRITICAL }}>
                                                                {formatCurrency(totalValPerd)} perd
                                                            </td>
                                                        </tr>
                                                    </tfoot>
                                                </Table>
                                            </div>
                                            {/* Paginación */}
                                            {totalPages > 1 && (
                                                <div className="mt-3 flex items-center justify-center gap-1">
                                                    <button
                                                        onClick={() => setHistorialPag((p) => Math.max(1, p - 1))}
                                                        disabled={historialPag === 1}
                                                        className="bg-card hover:bg-muted/60 rounded-md border px-2.5 py-1 text-[10px] disabled:opacity-40"
                                                    >
                                                        ‹
                                                    </button>
                                                    {Array.from({ length: totalPages }, (_, i) => i + 1).map((p) => (
                                                        <button
                                                            key={p}
                                                            onClick={() => setHistorialPag(p)}
                                                            className={`rounded-md border px-2.5 py-1 text-[10px] ${p === historialPag ? 'border-transparent text-white' : 'bg-card hover:bg-muted/60'}`}
                                                            style={p === historialPag ? { background: COLOR_MODULO } : {}}
                                                        >
                                                            {p}
                                                        </button>
                                                    ))}
                                                    <button
                                                        onClick={() => setHistorialPag((p) => Math.min(totalPages, p + 1))}
                                                        disabled={historialPag === totalPages}
                                                        className="bg-card hover:bg-muted/60 rounded-md border px-2.5 py-1 text-[10px] disabled:opacity-40"
                                                    >
                                                        ›
                                                    </button>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })()}
                        </div>
                    )}
                </SheetContent>
            </Sheet>
        </AppLayout>
    );
}

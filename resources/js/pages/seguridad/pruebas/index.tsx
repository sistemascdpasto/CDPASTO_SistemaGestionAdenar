import { IconActionButton } from '@/components/icon-action-button';
import { SafeImage } from '@/components/safe-image';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import * as XLSX from 'xlsx-js-style';
import { DropdownMenu, DropdownMenuContent, DropdownMenuLabel, DropdownMenuRadioGroup, DropdownMenuRadioItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Eye, FileSpreadsheet, FileText, ListFilter, Pencil, Plus, Truck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Seguridad', href: '/modules/seguridad' },
    { title: 'Pruebas de Alcoholemia', href: '/modules/seguridad/pruebas' },
];

const TIPO_LABELS: Record<string, string> = {
    pre_ruta: 'Pre Ruta',
    ruta: 'Ruta',
    post_ruta: 'Post Ruta',
    jl: 'JL',
    segundo_viaje: 'Segundo viaje',
    movilizador: 'Movilizador',
    administrativo: 'Administrativo',
};

type TipoPrueba = keyof typeof TIPO_LABELS;
const FLUJO_PRE_POST = 'flujo_pre_post';

interface PruebaRow {
    id: number;
    tipo: string;
    resultado: string | null;
    es_positivo: boolean;
    estado: string;
    fecha_hora: string;
    fecha_prueba: string | null;
    firma_path: string | null;
    colaborador_id: number | null;
    pertenece_planeacion?: boolean;
    tipo_prueba_planeado: TipoPrueba | null;
    ruta_asignada?: string | null;
    colaborador: { nombres: string; apellidos: string; cedula: string; cargo?: string } | null;
    alcoholimetro: { codigo: string } | null;
    responsable: { name: string } | null;
}

interface PendingCollaborator {
    key: string;
    fecha?: string;
    colaborador_id: number | null;
    cedula: string | null;
    nombres: string;
    nombre_completo: string;
    cargo: string;
    ruta_asignada: string;
    fecha_geovictoria: string | null;
    entrada_geovictoria: string | null;
    salida_geovictoria: string | null;
    tipo_prueba_planeado: TipoPrueba | null;
    tipo_pendiente: TipoPrueba | null;
    placa?: string | null;
    ud?: string | null;
    estado_cobertura: string;
}

interface PlaneacionResumen {
    fecha: string;
    total_planeados: number;
    total_realizados: number;
    total_pendientes: number;
    pre_ruta_realizados: number;
    pre_ruta_requeridos: number;
    pre_ruta_completa: boolean;
    post_ruta_realizados: number;
    post_ruta_requeridos: number;
    post_ruta_completa: boolean;
    otros_realizados: number;
    otros_requeridos: number;
    total_realizados_suma: number;
    total_requeridos_suma: number;
    esta_completa: boolean;
}

interface CoberturaResumen {
    fecha: string;
    planeacion_existe: boolean;
    total_planeados: number;
    total_realizados: number;
    total_pendientes: number;
    total_adicionales: number;
    total_pruebas: number;
    porcentaje_cobertura: number;
    resumen_texto: string;
    pendientes: PendingCollaborator[];
    pendientes_pre_ruta: PendingCollaborator[];
    pendientes_post_ruta: PendingCollaborator[];
    pendientes_otras: PendingCollaborator[];
    realizados: PendingCollaborator[];
    todos_planeados: PendingCollaborator[];
    planeaciones: PlaneacionResumen[];
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PruebasPaginator {
    data: PruebaRow[];
    links: PaginationLink[];
    total: number;
}

interface Filters {
    fecha: string;
    estado: string;
    tipo: string;
    origen_planeacion: string;
    fecha_desde: string;
    fecha_hasta: string;
    colaborador: string;
    resultado: string;
}

export default function PruebasIndex({
    pruebas,
    cobertura,
    fechaConsulta,
    filters,
}: {
    pruebas: PruebasPaginator;
    cobertura: CoberturaResumen;
    fechaConsulta: string;
    filters: Filters;
}) {
    const [form, setForm] = useState(filters);
    const [activeTab, setActiveTab] = useState<'pruebas' | 'pendientes' | 'planeados'>('pruebas');
    const [localTiposPlaneados, setLocalTiposPlaneados] = useState<Record<string, TipoPrueba | null>>({});
    const debouncedForm = useDebouncedValue(form, 400);
    const isFirstRender = useRef(true);

    const planeacionCompleta = cobertura.planeacion_existe && cobertura.total_planeados > 0 && cobertura.total_pendientes === 0;
    const planeacionFechaSeleccionada = cobertura.planeaciones.find(
        (planeacion) => planeacion.fecha === (form.fecha || fechaConsulta),
    );
    const pruebasPendientes = [
        ...cobertura.pendientes_pre_ruta,
        ...cobertura.pendientes_post_ruta,
        ...cobertura.pendientes_otras,
    ].sort((a, b) => (b.fecha ?? '').localeCompare(a.fecha ?? '') || a.nombre_completo.localeCompare(b.nombre_completo))
    .filter((item) => {
        // Filtro por colaborador (nombre o cédula) — aplicado en cliente
        if (form.colaborador) {
            const q = form.colaborador.toLowerCase();
            const matchNombre = item.nombre_completo.toLowerCase().includes(q);
            const matchCedula = (item.cedula ?? '').toLowerCase().includes(q);
            if (!matchNombre && !matchCedula) return false;
        }
        // Filtro por tipo de prueba — aplicado en cliente
        if (form.tipo) {
            const tipoPendiente = item.tipo_pendiente ?? item.tipo_prueba_planeado;
            if (tipoPendiente !== form.tipo) return false;
        }
        // Nota: fecha_desde / fecha_hasta ya los filtra el backend en CoberturaPlaneacionService
        return true;
    });

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        router.get(route('seguridad.pruebas.index'), { ...debouncedForm }, { preserveState: true, replace: true });
    }, [debouncedForm]);

    const exportUrl = (ruta: string) => route(ruta, { ...form });

    const handleExportPendientes = () => {
        if (pruebasPendientes.length === 0) {
            alert('No hay pendientes para exportar con los filtros actuales.');
            return;
        }

        const wb = XLSX.utils.book_new();
        const AZUL_OSCURO = '1F3864';
        const AZUL_CLARO = 'D9E1F2';
        const AMARILLO = 'FFF2CC';
        const BORDE = {
            top: { style: 'thin', color: { rgb: 'FF000000' } },
            bottom: { style: 'thin', color: { rgb: 'FF000000' } },
            left: { style: 'thin', color: { rgb: 'FF000000' } },
            right: { style: 'thin', color: { rgb: 'FF000000' } },
        } as const;

        const estiloEncabezado: XLSX.CellStyle = {
            fill: { patternType: 'solid', fgColor: { rgb: AZUL_OSCURO } },
            font: { bold: true, color: { rgb: 'FFFFFF' }, sz: 11, name: 'Calibri' },
            alignment: { horizontal: 'center', vertical: 'center', wrapText: true },
            border: BORDE,
        };
        const estiloDato: XLSX.CellStyle = {
            fill: { patternType: 'solid', fgColor: { rgb: AZUL_CLARO } },
            font: { sz: 10, name: 'Calibri', color: { rgb: '000000' } },
            alignment: { horizontal: 'left', vertical: 'center', wrapText: true },
            border: BORDE,
        };
        const estiloPendiente: XLSX.CellStyle = {
            fill: { patternType: 'solid', fgColor: { rgb: AMARILLO } },
            font: { sz: 10, name: 'Calibri', color: { rgb: 'B8860B' }, bold: true },
            alignment: { horizontal: 'center', vertical: 'center' },
            border: BORDE,
        };

        const encabezados = [
            'Fecha Planeada',
            'Colaborador',
            'Prueba Pendiente',
            'Fecha GeoVictoria',
            'Entrada',
            'Salida',
            'Cédula',
            'Cargo',
            'Asignación de Ruta',
            'Estado',
        ];

        const ws: XLSX.WorkSheet = {};
        const setCell = (r: number, c: number, v: unknown, s: XLSX.CellStyle) => {
            const addr = XLSX.utils.encode_cell({ r, c });
            ws[addr] = { t: 's', v: String(v ?? ''), s };
        };

        // Encabezados fila 0
        encabezados.forEach((label, c) => setCell(0, c, label, estiloEncabezado));

        // Filas de datos
        pruebasPendientes.forEach((item, rowIndex) => {
            const r = rowIndex + 1;
            setCell(r, 0, item.fecha || form.fecha || fechaConsulta, estiloDato);
            setCell(r, 1, item.nombre_completo, estiloDato);
            setCell(r, 2, item.tipo_pendiente ? (TIPO_LABELS[item.tipo_pendiente] ?? item.tipo_pendiente) : '—', estiloDato);
            setCell(r, 3, item.fecha_geovictoria || '—', estiloDato);
            setCell(r, 4, item.entrada_geovictoria || '—', estiloDato);
            setCell(r, 5, item.salida_geovictoria || '—', estiloDato);
            setCell(r, 6, item.cedula || '—', estiloDato);
            setCell(r, 7, item.cargo || '—', estiloDato);
            setCell(r, 8, item.ruta_asignada || '—', estiloDato);
            setCell(r, 9, 'Pendiente', estiloPendiente);
        });

        ws['!ref'] = XLSX.utils.encode_range({ s: { r: 0, c: 0 }, e: { r: pruebasPendientes.length, c: encabezados.length - 1 } });
        ws['!cols'] = [
            { wch: 14 }, // Fecha Planeada
            { wch: 32 }, // Colaborador
            { wch: 18 }, // Prueba Pendiente
            { wch: 16 }, // Fecha GeoVictoria
            { wch: 10 }, // Entrada
            { wch: 10 }, // Salida
            { wch: 14 }, // Cédula
            { wch: 22 }, // Cargo
            { wch: 28 }, // Asignación de Ruta
            { wch: 12 }, // Estado
        ];
        ws['!rows'] = [
            { hpt: 28 },
            ...pruebasPendientes.map(() => ({ hpt: 20 })),
        ];

        XLSX.utils.book_append_sheet(wb, ws, 'Pendientes Planeación');

        const fechaNombre = form.fecha_desde || form.fecha || fechaConsulta;
        XLSX.writeFile(wb, `Pendientes_Planeacion_${fechaNombre}.xlsx`);
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pruebas de Alcoholemia" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between shared-card page-title-card px-8 py-6">
                    <h1 className="text-3xl font-bold tracking-tight text-foreground">Pruebas de Alcoholemia</h1>
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" asChild>
                            <a href={exportUrl('seguridad.pruebas.exportar-pdf')}>
                                <FileText className="size-4" />
                                Exportar PDF
                            </a>
                        </Button>
                        <Button type="button" variant="outline" asChild={activeTab !== 'pendientes'} onClick={activeTab === 'pendientes' ? handleExportPendientes : undefined}>
                            {activeTab === 'pendientes' ? (
                                <>
                                    <FileSpreadsheet className="size-4" />
                                    Exportar Excel
                                </>
                            ) : (
                                <a href={exportUrl('seguridad.pruebas.exportar-excel')}>
                                    <FileSpreadsheet className="size-4" />
                                    Exportar Excel
                                </a>
                            )}
                        </Button>
                        <Button asChild className="bg-emerald-600 hover:bg-emerald-700 text-white">
                            <Link href={route('seguridad.pruebas.create')}>
                                <Plus className="size-4" />
                                Registrar prueba
                            </Link>
                        </Button>
                    </div>
                </div>

                {/* Panel Unificado: Resumen de Cobertura + Filtros de Búsqueda */}
                <div className="flex flex-col gap-4 rounded-xl border border-sidebar-border/70 p-4 sm:p-5 dark:border-sidebar-border">
                    {/* Barra de Cobertura */}
                    <div className="rounded-lg border border-emerald-300/70 bg-emerald-50/50 p-3.5 shadow-xs dark:border-emerald-700/50 dark:bg-emerald-950/20">
                        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-end gap-2 mb-2">
                            <div className="flex items-center gap-2">
                                {planeacionCompleta && (
                                    <Button size="sm" variant="outline" className="h-7 text-xs border-emerald-600 text-emerald-700 hover:bg-emerald-50 dark:border-emerald-500 dark:text-emerald-300" asChild>
                                        <Link href={route('reparto.modulacion.index', { fecha: form.fecha || fechaConsulta, readOnly: true })}>
                                            <Truck className="size-3.5 mr-1" />
                                            Ver Detalles de la Ruta
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        </div>
                        <div className="flex items-center gap-3">
                            <div className="h-3 flex-1 overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                                <div
                                    className="h-full bg-emerald-600 transition-all duration-500 dark:bg-emerald-500"
                                    style={{ width: `${Math.min(100, cobertura.porcentaje_cobertura)}%` }}
                                />
                            </div>
                            <span className="shrink-0 text-xs font-bold text-emerald-700 dark:text-emerald-400 bg-emerald-100 dark:bg-emerald-900/60 px-2.5 py-1 rounded-full">
                                Cobertura: {Math.round(cobertura.porcentaje_cobertura)}%
                            </span>
                        </div>
                        {planeacionFechaSeleccionada && (
                            <div className="mt-3 grid gap-2 rounded-md border border-emerald-200 bg-white/70 p-3 text-xs dark:border-emerald-800 dark:bg-slate-950/30 sm:grid-cols-2">
                                <p>
                                    <span className="font-semibold">Pre Ruta:</span>{' '}
                                    {planeacionFechaSeleccionada.pre_ruta_requeridos === 0
                                        ? <span className="text-muted-foreground">no requerida</span>
                                        : planeacionFechaSeleccionada.pre_ruta_completa
                                        ? <span className="font-semibold text-emerald-700 dark:text-emerald-400">completa ({planeacionFechaSeleccionada.pre_ruta_realizados}/{planeacionFechaSeleccionada.pre_ruta_requeridos})</span>
                                        : <span className="text-muted-foreground">pendiente ({planeacionFechaSeleccionada.pre_ruta_realizados}/{planeacionFechaSeleccionada.pre_ruta_requeridos})</span>}
                                </p>
                                <p>
                                    <span className="font-semibold">Post Ruta:</span>{' '}
                                    {planeacionFechaSeleccionada.post_ruta_requeridos === 0
                                        ? <span className="text-muted-foreground">no requerida</span>
                                        : planeacionFechaSeleccionada.post_ruta_completa
                                        ? <span className="font-semibold text-emerald-700 dark:text-emerald-400">completa ({planeacionFechaSeleccionada.post_ruta_realizados}/{planeacionFechaSeleccionada.post_ruta_requeridos})</span>
                                        : <span className="text-muted-foreground">pendiente ({planeacionFechaSeleccionada.post_ruta_realizados}/{planeacionFechaSeleccionada.post_ruta_requeridos})</span>}
                                </p>
                                <p className="font-bold text-emerald-700 dark:text-emerald-400 sm:col-span-2">
                                    Cobertura: {Math.round(cobertura.porcentaje_cobertura)}%
                                </p>
                                {planeacionFechaSeleccionada.pre_ruta_completa && planeacionFechaSeleccionada.post_ruta_requeridos > 0 && (
                                    <p className="font-medium sm:col-span-2" role="status">
                                        {planeacionFechaSeleccionada.post_ruta_completa
                                            ? 'Se realizaron todas las pruebas Post Ruta planeadas.'
                                            : `Pre Ruta completa. Faltan ${planeacionFechaSeleccionada.total_planeados - planeacionFechaSeleccionada.post_ruta_realizados} pruebas Post Ruta.`}
                                    </p>
                                )}
                            </div>
                        )}
                        {!planeacionFechaSeleccionada && (
                            <span></span>
                        )}
                    </div>

                    {/* Filtros de Búsqueda */}
                    <form className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="colaborador">Colaborador o cédula</Label>
                            <Input
                                id="colaborador"
                                value={form.colaborador}
                                onChange={(e) => setForm({ ...form, colaborador: e.target.value })}
                                placeholder="Buscar..."
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label>Rango de fechas</Label>
                            <div className="flex flex-wrap items-center gap-1.5">
                                <Input
                                    id="fecha_desde"
                                    type="date"
                                    value={form.fecha_desde}
                                    onChange={(e) => setForm({ ...form, fecha_desde: e.target.value, fecha: e.target.value })}
                                    className="min-w-0 flex-1 basis-32"
                                />
                                <span className="text-muted-foreground text-xs shrink-0">—</span>
                                <Input
                                    id="fecha_hasta"
                                    type="date"
                                    value={form.fecha_hasta}
                                    onChange={(e) => setForm({ ...form, fecha_hasta: e.target.value })}
                                    className="min-w-0 flex-1 basis-32"
                                />
                            </div>
                        </div>
                        <div className="grid gap-1.5">
                            <Label>Tipo de prueba</Label>
                            <Select value={form.tipo || 'todos'} onValueChange={(value) => setForm({ ...form, tipo: value === 'todos' ? '' : value })}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todos</SelectItem>
                                    <SelectItem value="pre_ruta">Pre Ruta</SelectItem>
                                    <SelectItem value="ruta">Ruta</SelectItem>
                                    <SelectItem value="post_ruta">Post Ruta</SelectItem>
                                    <SelectItem value="jl">JL</SelectItem>
                                    <SelectItem value="segundo_viaje">Segundo viaje</SelectItem>
                                    <SelectItem value="movilizador">Movilizador</SelectItem>
                                    <SelectItem value="administrativo">Administrativo</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label>Resultado</Label>
                            <Select value={form.resultado || 'todos'} onValueChange={(value) => setForm({ ...form, resultado: value === 'todos' ? '' : value })}>
                                <SelectTrigger>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="todos">Todos</SelectItem>
                                    <SelectItem value="positivo">Positivo</SelectItem>
                                    <SelectItem value="negativo">Negativo</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                    </form>
                </div>

                {/* Tabs de Navegación de Vistas */}
                <div className="flex border-b border-sidebar-border/70 dark:border-sidebar-border">
                    <button
                        type="button"
                        onClick={() => setActiveTab('pruebas')}
                        className={`px-4 py-2.5 text-sm font-medium border-b-2 transition-colors flex items-center gap-2 ${
                            activeTab === 'pruebas'
                                ? 'border-primary text-primary font-semibold'
                                : 'border-transparent text-muted-foreground hover:text-foreground'
                        }`}
                    >
                        Todas las Pruebas
                        <Badge variant="secondary" className="ml-1 text-xs">
                            {pruebas.total}
                        </Badge>
                    </button>

                    <button
                        type="button"
                        onClick={() => setActiveTab('pendientes')}
                        className={`px-4 py-2.5 text-sm font-medium border-b-2 transition-colors flex items-center gap-2 ${
                            activeTab === 'pendientes'
                                ? 'border-red-500 text-red-600 font-semibold'
                                : 'border-transparent text-muted-foreground hover:text-foreground'
                        }`}
                    >
                        Pendientes de la Planeación
                        <Badge className="ml-1 text-xs bg-red-500 text-white hover:bg-red-600">
                            {pruebasPendientes.length}
                        </Badge>
                    </button>

                    {cobertura.total_planeados > 0 && (
                        <button
                            type="button"
                            onClick={() => setActiveTab('planeados')}
                            className={`px-4 py-2.5 text-sm font-medium border-b-2 transition-colors flex items-center gap-2 ${
                                activeTab === 'planeados'
                                    ? 'border-emerald-500 text-emerald-600 font-semibold'
                                    : 'border-transparent text-muted-foreground hover:text-foreground'
                            }`}
                        >
                            Planeación Completa
                            <Badge className="ml-1 text-xs bg-emerald-600 text-white">
                                {cobertura.planeaciones ? cobertura.planeaciones.length : cobertura.total_planeados}
                            </Badge>
                        </button>
                    )}
                </div>

                {/* Vista: Pendientes de la Planeación (Histórico Completo) */}
                {activeTab === 'pendientes' && (
                    <div className="overflow-x-auto rounded-lg border border-sidebar-border/70 dark:border-sidebar-border">

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-12 text-center text-gray-500 font-bold text-black dark:text-white">#</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Fecha planeada</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Colaborador</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Prueba pendiente</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Fecha Geovictoria</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Entrada</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Salida</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Cédula</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Cargo</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Asignación de ruta</TableHead>
                                    <TableHead className="text-gray-500 font-bold text-black dark:text-white">Estado</TableHead>
                                    <TableHead className="text-right text-gray-500 font-bold text-black dark:text-white">Acción</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {pruebasPendientes.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={12} className="text-muted-foreground py-8 text-center">
                                            🎉 ¡Excelente! No hay pruebas Pre Ruta ni Post Ruta pendientes de la planeación.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    pruebasPendientes.map((item, index) => (
                                        <TableRow key={`${item.key}-${item.tipo_pendiente}`}>
                                            <TableCell className="text-center font-medium text-muted-foreground">{index + 1}</TableCell>
                                            <TableCell className="whitespace-nowrap font-medium">
                                                {item.fecha || form.fecha || fechaConsulta}
                                            </TableCell>
                                            <TableCell className="font-medium text-foreground capitalize">{item.nombre_completo.toLowerCase()}</TableCell>
                                            <TableCell>{item.tipo_pendiente ? TIPO_LABELS[item.tipo_pendiente] : '—'}</TableCell>
                                            <TableCell>{item.fecha_geovictoria || '—'}</TableCell>
                                            <TableCell>{item.entrada_geovictoria || '—'}</TableCell>
                                            <TableCell>{item.salida_geovictoria || '—'}</TableCell>
                                            <TableCell>{item.cedula || '—'}</TableCell>
                                            <TableCell className="capitalize">{(item.cargo || '—').toLowerCase()}</TableCell>
                                            <TableCell className="capitalize">{(item.ruta_asignada || '—').toLowerCase()}</TableCell>
                                            <TableCell>
                                                <span className="text-sm font-semibold text-red-600 dark:text-red-400">
                                                    Pendiente
                                                </span>
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Link
                                                    href={route('seguridad.pruebas.create', {
                                                        colaborador_id: item.colaborador_id,
                                                        fecha: item.fecha || form.fecha || fechaConsulta,
                                                        ruta_asignada: item.ruta_asignada,
                                                        tipo: item.tipo_pendiente ?? item.tipo_prueba_planeado ?? 'pre_ruta',
                                                    })}
                                                    className="inline-flex items-center justify-center h-8 w-8 rounded-md border border-input bg-background hover:bg-accent transition-colors text-emerald-600 hover:text-emerald-700"
                                                    title="Registrar prueba"
                                                >
                                                    <Plus className="size-4" />
                                                </Link>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {/* Vista: Planeación Completa (Resumen por Fecha: Pre Ruta y Post Ruta) */}
                {activeTab === 'planeados' && (
                    <div className="rounded-lg border border-sidebar-border/70 dark:border-sidebar-border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-12 text-center font-bold text-black dark:text-white">#</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Fecha de la ruta</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Población planeada</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Pre ruta</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Post ruta</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Otros tipos</TableHead>
                                    <TableHead className="font-bold text-black dark:text-white">Estado cobertura</TableHead>
                                    <TableHead className="text-right font-bold text-black dark:text-white">Acción</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {!cobertura.planeaciones || cobertura.planeaciones.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={8} className="text-muted-foreground py-8 text-center">
                                            No hay registros de planeación de ruta en el histórico.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    cobertura.planeaciones.map((plan, index) => (
                                        <TableRow key={plan.fecha}>
                                            <TableCell className="text-center font-medium text-muted-foreground">{index + 1}</TableCell>
                                            <TableCell className="font-semibold text-foreground whitespace-nowrap">
                                                {plan.fecha}
                                            </TableCell>
                                            <TableCell>
                                                {plan.total_planeados} colaboradores
                                            </TableCell>
                                            <TableCell>
                                                {plan.pre_ruta_requeridos === 0 ? (
                                                    <span className="text-muted-foreground">No requerida</span>
                                                ) : plan.pre_ruta_completa ? (
                                                    <span className="font-medium text-emerald-600 dark:text-emerald-400">
                                                        {plan.pre_ruta_realizados}/{plan.pre_ruta_requeridos} — Completa
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        {plan.pre_ruta_realizados}/{plan.pre_ruta_requeridos}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {plan.post_ruta_requeridos === 0 ? (
                                                    <span className="text-muted-foreground">No requerida</span>
                                                ) : plan.post_ruta_completa ? (
                                                    <span className="font-medium text-emerald-600 dark:text-emerald-400">
                                                        {plan.post_ruta_realizados}/{plan.post_ruta_requeridos} — Completa
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        {plan.post_ruta_realizados}/{plan.post_ruta_requeridos}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {plan.otros_requeridos === 0 ? (
                                                    <span className="text-muted-foreground">—</span>
                                                ) : plan.otros_realizados >= plan.otros_requeridos ? (
                                                    <span className="font-medium text-emerald-600 dark:text-emerald-400">
                                                        {plan.otros_realizados}/{plan.otros_requeridos} — Completa
                                                    </span>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        {plan.otros_realizados}/{plan.otros_requeridos}
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {plan.esta_completa ? (
                                                    <span className="font-semibold text-emerald-600 dark:text-emerald-400">
                                                        {plan.total_realizados_suma}/{plan.total_requeridos_suma} — Completa
                                                    </span>
                                                ) : (
                                                    <span className="font-semibold text-red-600 dark:text-red-400">
                                                        {plan.total_realizados_suma}/{plan.total_requeridos_suma} — En proceso
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Button size="sm" variant="outline" className="h-8 text-xs border-red-500 text-red-600 hover:bg-red-50 dark:border-red-400 dark:text-red-400" asChild>
                                                    <Link href={route('reparto.modulacion.index', { fecha: plan.fecha, readOnly: true })}>
                                                        <Truck className="size-3.5 mr-1" />
                                                        Ver Detalles de la Ruta
                                                    </Link>
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {/* Vista: Todas las Pruebas */}
                {activeTab === 'pruebas' && (
                    <>
                        <div className="rounded-lg border border-sidebar-border/70 dark:border-sidebar-border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-12 text-center font-bold text-black dark:text-white">#</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Fecha</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Colaborador</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Tipo</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Planeación / Ruta</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Dispositivo</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Resultado</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Responsable</TableHead>
                                        <TableHead className="font-bold text-black dark:text-white">Firma</TableHead>
                                        <TableHead className="text-right font-bold text-black dark:text-white">Acciones</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {pruebas.data.length === 0 && (
                                        <TableRow>
                                            <TableCell colSpan={10} className="text-muted-foreground py-6 text-center">
                                                No se encontraron pruebas de alcoholemia.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {pruebas.data.map((prueba, index) => {
                                        const reqKey = prueba.colaborador_id && prueba.fecha_prueba ? `${prueba.colaborador_id}_${prueba.fecha_prueba}` : null;
                                        const tipoPlaneadoActual = reqKey && localTiposPlaneados[reqKey] !== undefined
                                            ? localTiposPlaneados[reqKey]
                                            : prueba.tipo_prueba_planeado;
                                        const displayTipo = (prueba.pertenece_planeacion && tipoPlaneadoActual)
                                            ? tipoPlaneadoActual
                                            : prueba.tipo;

                                        return (
                                            <TableRow key={prueba.id}>
                                                <TableCell className="text-center font-medium text-muted-foreground">{index + 1}</TableCell>
                                                <TableCell className="whitespace-nowrap">{new Date(prueba.fecha_hora).toLocaleString()}</TableCell>
                                                <TableCell className="capitalize">
                                                    {prueba.colaborador ? `${prueba.colaborador.nombres} ${prueba.colaborador.apellidos}`.toLowerCase() : '—'}
                                                </TableCell>
                                                <TableCell>{TIPO_LABELS[displayTipo] ?? displayTipo}</TableCell>
                                                <TableCell className="capitalize">{prueba.ruta_asignada ? prueba.ruta_asignada.toLowerCase() : '—'}</TableCell>
                                                <TableCell>{prueba.alcoholimetro?.codigo ?? '—'}</TableCell>
                                                <TableCell>
                                                    {prueba.estado === 'programada' ? (
                                                        <Badge variant="secondary">Programada</Badge>
                                                    ) : prueba.es_positivo ? (
                                                        <span className="font-bold text-red-600 dark:text-red-400">
                                                            {prueba.resultado} — Positivo
                                                        </span>
                                                    ) : (
                                                        <span className="text-emerald-700 dark:text-emerald-400 font-medium">
                                                            Negativo
                                                        </span>
                                                    )}
                                                </TableCell>
                                                <TableCell className="capitalize">{prueba.responsable?.name ? prueba.responsable.name.toLowerCase() : '—'}</TableCell>
                                                <TableCell>
                                                    {prueba.firma_path ? (
                                                        <SafeImage
                                                            src={`/storage/${prueba.firma_path}`}
                                                            alt="Firma"
                                                            className="h-8 w-16 rounded border border-sidebar-border/70 bg-white object-contain dark:border-sidebar-border"
                                                        />
                                                    ) : (
                                                        <span className="text-muted-foreground">—</span>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <div className="flex justify-end gap-1">
                                                        {prueba.pertenece_planeacion && prueba.colaborador_id && prueba.fecha_prueba && (
                                                            <DropdownMenu>
                                                                <DropdownMenuTrigger asChild>
                                                                    <button
                                                                        type="button"
                                                                        title="Tipo requerido"
                                                                        className="inline-flex items-center justify-center h-8 w-8 rounded-md border border-input bg-background text-muted-foreground hover:bg-accent hover:text-accent-foreground transition-colors"
                                                                    >
                                                                        <ListFilter className="size-4" />
                                                                        <span className="sr-only">Tipo requerido</span>
                                                                    </button>
                                                                </DropdownMenuTrigger>
                                                                <DropdownMenuContent align="end" className="w-44">
                                                                    <DropdownMenuLabel className="text-xs text-muted-foreground font-normal">Tipo requerido</DropdownMenuLabel>
                                                                    <DropdownMenuSeparator />
                                                                    <DropdownMenuRadioGroup
                                                                        value={tipoPlaneadoActual ?? FLUJO_PRE_POST}
                                                                        onValueChange={(value) => {
                                                                            const val = value === FLUJO_PRE_POST ? null : (value as TipoPrueba);
                                                                            if (reqKey) {
                                                                                setLocalTiposPlaneados((prev) => ({ ...prev, [reqKey]: val }));
                                                                            }
                                                                            router.patch(
                                                                                route('seguridad.pruebas.planeacion.tipo', {
                                                                                    colaborador: prueba.colaborador_id,
                                                                                    fecha: prueba.fecha_prueba,
                                                                                }),
                                                                                { tipo: val },
                                                                                { preserveScroll: true, preserveState: true },
                                                                            );
                                                                        }}
                                                                    >
                                                                        <DropdownMenuRadioItem value={FLUJO_PRE_POST}>Pre y Post Ruta</DropdownMenuRadioItem>
                                                                        {(['ruta', 'jl', 'segundo_viaje', 'movilizador', 'administrativo'] as TipoPrueba[]).map((tipo) => (
                                                                            <DropdownMenuRadioItem key={tipo} value={tipo}>{TIPO_LABELS[tipo]}</DropdownMenuRadioItem>
                                                                        ))}
                                                                    </DropdownMenuRadioGroup>
                                                                </DropdownMenuContent>
                                                            </DropdownMenu>
                                                        )}
                                                        <IconActionButton icon={Eye} label="Ver" href={route('seguridad.pruebas.show', prueba.id)} />
                                                        <IconActionButton icon={Pencil} label="Editar" href={route('seguridad.pruebas.edit', prueba.id)} />
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>

                        {pruebas.links.length > 3 && (
                            <div className="flex flex-wrap gap-1">
                                {pruebas.links.map((link, index) => (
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
                    </>
                )}
            </div>
        </AppLayout>
    );
}

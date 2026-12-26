import GraficoBarrasMes from '@/components/gente/GraficoBarrasMes';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import InputError from '@/components/input-error';
import AppLayout from '@/layouts/app-layout';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { CheckCircle2, ChevronDown, Download, Filter, Medal, Search, ShieldCheck, Trophy, UserRound, Users, X } from 'lucide-react';
import { useState, useEffect, useRef } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Gente', href: '/modules/gente' },
    { title: 'Plan Premiación', href: '/modules/gente/plan-premiacion' },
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

const ANIO_ACTUAL = new Date().getFullYear();
const MES_ACTUAL  = new Date().getMonth() + 1; // 1-based

interface ColaboradorItem {
    id: number;
    cedula: string;
    nombre_completo: string;
    nombres: string;
    apellidos: string;
    cargo: string;
    area: string;
    aci_realizadas: number;
    meta: number;
    porcentaje: number;
    porcentaje_owd_ruta: number | null;
    porcentaje_owd_ruta_label: string;
    promedio_calificaciones: number | null;
    promedio_calificaciones_label: string;
    resultado: number | null;
    resultado_label: string;
    porcentaje_pausas_activas: number;
    porcentaje_pausas_activas_label: string;
    porcentaje_epp: number;
    porcentaje_epp_label: string;
    porcentaje_dpo: number;
    porcentaje_dpo_label: string;
    dpo_observacion: string | null;
    malas_marcaciones_manual: boolean | null;
    malas_marcaciones_observacion: string | null;
    malas_marcaciones_tiene_incidencia: boolean;
    porcentaje_ausentismo: number | null;
    porcentaje_ausentismo_label: string;
    ausentismo_es_manual: boolean;
    ausentismo_observacion: string | null;
    ausentismo_observacion_manual: string | null;
    porcentaje_llegadas_tarde: number;
    porcentaje_llegadas_tarde_label: string;
    porcentaje_malas_marcaciones: number;
    porcentaje_malas_marcaciones_label: string;
    resultado_asistencia: number | null;
    resultado_asistencia_label: string;
    porcentaje_rechazos: number | null;
    porcentaje_rechazos_label: string;
    dias_rechazos: number | null;
    porcentaje_sac: number;
    porcentaje_sac_label: string;
    porcentaje_adherencia_tiempo: number | null;
    porcentaje_adherencia_tiempo_label: string;
    promedio_rmd: number | null;
    promedio_rmd_label: string;
    porcentaje_checklist_pre: number | null;
    porcentaje_checklist_pre_label: string;
    promedio_checklist_pre: number | null;
    dias_checklist_pre_evaluables: number | null;
    dias_checklist_pre_cumplidos: number | null;
    puntos_checklist_pre: number | null;
    porcentaje_checklist_post: number | null;
    porcentaje_checklist_post_label: string;
    promedio_checklist_post: number | null;
    dias_checklist_post_evaluables: number | null;
    dias_checklist_post_cumplidos: number | null;
    puntos_checklist_post: number | null;
    porcentaje_novedades: number | null;
    peso_novedades: number | null;
    porcentaje_inspeccion_5s: number | null;
    porcentaje_inspeccion_5s_label: string;
    dias_5s_evaluables: number;
    dias_5s_cumplidos: number;
    dias_5s_incumplidos: number;
    dias_5s_excluidos: number;
    puntos_inspeccion_5s: number | null;
    novedades_es_manual: boolean;
    novedades_observacion: string | null;
    puntos_novedades: number | null;
    resultado_reparto: number;
    resultado_reparto_label: string;
    resultado_flota: number | null;
    resultado_flota_label: string;
    calificacion_total: number;
    calificacion_total_label: string;
    foto_url: string | null;
    faltantes: number;
    cumple: boolean;
    estado: 'meta_alcanzada' | 'en_progreso' | 'sin_participacion';
}

function ChecklistScoreCell({
    porcentaje,
    label,
    diasCumplidos,
    puntos,
    diasEvaluables,
    onShowDetalle,
}: {
    porcentaje: number | null;
    label: string;
    diasCumplidos: number | null;
    puntos: number | null;
    diasEvaluables: number | null;
    onShowDetalle: (diasCumplidos: number, diasPlaneados: number) => void;
}) {
    const esAplicable = puntos !== null;
    const colorClass = porcentaje === null
        ? 'text-muted-foreground'
        : porcentaje >= 100
          ? 'text-emerald-600 dark:text-emerald-400'
          : porcentaje >= 70
            ? 'text-amber-600 dark:text-amber-400'
            : 'text-red-600 dark:text-red-400';

    return (
        <TableCell className="px-2 py-1 text-right text-xs">
            {esAplicable ? (
                <button
                    type="button"
                    title="Ver días cumplidos de los días planeados"
                    aria-label={`Ver detalle de días: ${label}`}
                    onClick={(event) => {
                        event.stopPropagation();
                        onShowDetalle(diasCumplidos ?? 0, diasEvaluables ?? 0);
                    }}
                    className={`cursor-pointer tabular-nums underline-offset-2 hover:underline ${colorClass}`}
                >
                    {label}
                </button>
            ) : (
                <span className={`tabular-nums ${colorClass}`}>{label}</span>
            )}
        </TableCell>
    );
}

interface Resumen {
    meta_base: number;
    total_colaboradores: number;
    total_acis_mes: number;
    cumplen_meta: number;
    en_progreso: number;
    sin_participacion: number;
    promedio_porcentaje: number;
}

interface Filters {
    mes: number;
    anio: number;
    search: string;
    estado: string;
    cargo: string;
    centro: 'UC' | 'UD' | null;
}

interface Props {
    colaboradores: ColaboradorItem[];
    resumen: Resumen;
    top3: ColaboradorItem[];
    peores2?: ColaboradorItem[];
    cargos?: string[];
    filters: Filters;
    periodo_minimo: { mes: number; anio: number };
    peso_componente_flota: number;
    puede_editar?: boolean;
    modo_gente: 'actual' | 'manual' | 'automatico';
}

function CentroSelector({
    centro,
    onChange,
}: {
    centro: 'UC' | 'UD' | null;
    onChange: (centro: 'UC' | 'UD') => void;
}) {
    return (
        <div className="inline-flex items-center rounded-lg border border-border bg-muted/50 p-0.5">
            {(['UC', 'UD'] as const).map((centroOption) => (
                <button
                    key={centroOption}
                    type="button"
                    onClick={() => onChange(centroOption)}
                    className={`px-3 py-1.5 rounded-md text-xs font-bold transition-all ${
                        centro === centroOption
                            ? 'bg-emerald-600 text-white shadow-sm'
                            : 'text-muted-foreground hover:text-foreground hover:bg-background'
                    }`}
                    aria-pressed={centro === centroOption}
                >
                    {centroOption}
                </button>
            ))}
        </div>
    );
}

const parseCargosFilter = (filterStr?: string): string[] => {
    if (!filterStr || filterStr === 'todos') return [];
    return filterStr.split(',').map((s) => s.trim()).filter(Boolean);
};


export default function PlanPremiacionIndex({ colaboradores, top3: _top3, peores2: _peores2 = [], cargos = [], filters, periodo_minimo, peso_componente_flota, puede_editar = false, modo_gente }: Props) {
    const [mes, setMes] = useState<number>(filters.mes || new Date().getMonth() + 1);
    const [anio, setAnio] = useState<number>(filters.anio || new Date().getFullYear());
    const aniosDisponibles = Array.from(
        { length: Math.max(0, ANIO_ACTUAL - periodo_minimo.anio + 1) },
        (_, index) => periodo_minimo.anio + index,
    );
    const [search, setSearch] = useState<string>(filters.search || '');
    const debouncedSearch = useDebouncedValue(search);
    const isFirstSearch = useRef(true);
    const [formulasAbiertas, setFormulasAbiertas] = useState<boolean>(false);
    const [podioVisible, setPodioVisible] = useState<boolean>(true);
    const [showColPicker, setShowColPicker] = useState(false);
    const [estado] = useState<string>(filters.estado || 'todos');
    const [selectedCargos, setSelectedCargos] = useState<string[]>(parseCargosFilter(filters.cargo));
    const [centro, setCentro] = useState<'UC' | 'UD' | null>(
        filters.centro === 'UC' || filters.centro === 'UD' ? filters.centro : null
    );
    const puedeEditarGente = puede_editar && modo_gente !== 'automatico';
    const [dpoEditando, setDpoEditando] = useState<ColaboradorItem | null>(null);
    const [ausentismoEditando, setAusentismoEditando] = useState<ColaboradorItem | null>(null);
    const [marcacionesEditando, setMarcacionesEditando] = useState<ColaboradorItem | null>(null);
    const [novedadesEditando, setNovedadesEditando] = useState<ColaboradorItem | null>(null);
    const [novedadesRestableciendo, setNovedadesRestableciendo] = useState(false);
    const [detalleDias, setDetalleDias] = useState<{ cumplidos: number; planeados: number } | null>(null);
    const dpoForm = useForm({
        colaborador_id: 0,
        mes,
        anio,
        centro: 'UC',
        dpo_ok: true,
        dpo_observacion: '',
    });
    const ausentismoForm = useForm({
        colaborador_id: 0,
        mes,
        anio,
        manual: true,
        ausentismo_ok: true,
        ausentismo_observacion: '',
    });
    const marcacionesForm = useForm({
        colaborador_id: 0,
        mes,
        anio,
        centro: 'UC',
        malas_marcaciones_ok: true,
        malas_marcaciones_observacion: '',
    });
    const novedadesForm = useForm({
        colaborador_id: 0,
        mes,
        anio,
        centro: 'UC' as 'UC' | 'UD',
        manual: true,
        novedades_ok: true,
        novedades_observacion: '',
    });

    // Paginación
    const [currentPage, setCurrentPage] = useState<number>(1);
    const [pageSize, setPageSize] = useState<number>(20);
    const [_pageSizeInput, setPageSizeInput] = useState<string>('20');

    // Columnas visibles
    type ColKey = 'aci' | 'owd' | 'calificaciones' | 'pausas_activas' | 'epp' | 'res_seguridad'
                | 'dpo' | 'ausentismo' | 'llegadas_tarde' | 'marcaciones' | 'res_gente'
                | 'rechazos' | 'sac' | 'adherencia_tiempo' | 'rmd' | 'res_reparto'
                | 'cl_pre' | 'cl_post' | 'inspeccion_5s' | 'novedades' | 'res_flota'
                | 'total';

    const columnasSeguridad: { key: ColKey; label: string; pilar: string }[] = centro === 'UD'
        ? [
            { key: 'pausas_activas', label: 'Pausas Activas (17,5%)', pilar: 'SEGURIDAD' },
            { key: 'epp',            label: 'EPP (17,5%)',            pilar: 'SEGURIDAD' },
            { key: 'res_seguridad',  label: 'Resultado Seguridad',    pilar: 'SEGURIDAD' },
        ]
        : centro === 'UC' ? [
            { key: 'aci',            label: '% ACI (10%)',            pilar: 'SEGURIDAD' },
            { key: 'owd',            label: '% OWD Ruta (15%)',       pilar: 'SEGURIDAD' },
            { key: 'calificaciones', label: '% Calificaciones (10%)', pilar: 'SEGURIDAD' },
            { key: 'res_seguridad',  label: 'Resultado Seguridad',    pilar: 'SEGURIDAD' },
        ] : [];

    const columnasGente: { key: ColKey; label: string; pilar: string }[] = centro === 'UD'
        ? [
            { key: 'ausentismo',      label: 'Ausentismo (7,5%)',       pilar: 'GENTE' },
            { key: 'llegadas_tarde',  label: 'Llegadas Tarde (7,5%)',   pilar: 'GENTE' },
            { key: 'res_gente',       label: 'Resultado Gente',         pilar: 'GENTE' },
        ]
        : centro === 'UC' ? [
            { key: 'dpo',             label: '% DPO (5%)',              pilar: 'GENTE' },
            { key: 'ausentismo',      label: '% Aus. (5%)',              pilar: 'GENTE' },
            { key: 'marcaciones',     label: '% Marc. (5%)',             pilar: 'GENTE' },
            { key: 'res_gente',       label: 'Resultado Gente',         pilar: 'GENTE' },
        ] : [];

    const COLUMNAS_DEF: { key: ColKey; label: string; pilar: string }[] = [
        ...columnasSeguridad,
        ...columnasGente,
        { key: 'rechazos',          label: '% Rechazos (11%)',           pilar: 'REPARTO' },
        { key: 'sac',               label: '% SAC (8%)',                 pilar: 'REPARTO' },
        { key: 'adherencia_tiempo', label: '% Adherencia Tiempo (8%)',   pilar: 'REPARTO' },
        { key: 'rmd',               label: 'RMD (8%)',                   pilar: 'REPARTO' },
        { key: 'res_reparto',       label: 'Resultado Reparto',          pilar: 'REPARTO' },
        { key: 'cl_pre',            label: `CL Pre (${peso_componente_flota} pts)`,           pilar: 'FLOTA' },
        { key: 'cl_post',           label: `CL Post (${peso_componente_flota} pts)`,          pilar: 'FLOTA' },
        { key: 'inspeccion_5s',     label: `Inspección 5S (${peso_componente_flota} pts)`,    pilar: 'FLOTA' },
        { key: 'novedades',         label: `Novedades (${peso_componente_flota} pts conductor / 15 pts manual no conductor)`, pilar: 'FLOTA' },
        { key: 'res_flota',         label: 'Resultado Flota (máx. 15 pts)', pilar: 'FLOTA' },
        { key: 'total',             label: 'TOTAL',                      pilar: 'TOTAL' },
    ];

    const columnStorageKey = (centroDestino: 'UC' | 'UD') => `plan-premiacion:cols-visibles:${centroDestino}:v6`;
    const STORAGE_KEY = centro ? columnStorageKey(centro) : null;
    const allKeys = COLUMNAS_DEF.map(c => c.key);

    const readVisibleColumns = (centroDestino: 'UC' | 'UD'): Set<ColKey> => {
        const validKeys: ColKey[] = centroDestino === 'UD'
            ? ['pausas_activas', 'epp', 'res_seguridad', 'ausentismo', 'llegadas_tarde', 'res_gente', 'rechazos', 'sac', 'adherencia_tiempo', 'rmd', 'res_reparto', 'cl_pre', 'cl_post', 'inspeccion_5s', 'novedades', 'res_flota', 'total']
            : ['aci', 'owd', 'calificaciones', 'res_seguridad', 'dpo', 'ausentismo', 'marcaciones', 'res_gente', 'rechazos', 'sac', 'adherencia_tiempo', 'rmd', 'res_reparto', 'cl_pre', 'cl_post', 'inspeccion_5s', 'novedades', 'res_flota', 'total'];
        const defaultKeys: ColKey[] = centroDestino === 'UD'
            ? ['pausas_activas', 'epp', 'res_seguridad', 'ausentismo', 'llegadas_tarde', 'res_gente', 'res_reparto', 'cl_pre', 'cl_post', 'inspeccion_5s', 'novedades', 'res_flota', 'total']
            : ['aci', 'owd', 'calificaciones', 'res_seguridad', 'dpo', 'ausentismo', 'marcaciones', 'res_gente', 'res_reparto', 'cl_pre', 'cl_post', 'inspeccion_5s', 'novedades', 'res_flota', 'total'];

        try {
            const stored = localStorage.getItem(columnStorageKey(centroDestino));
            if (stored) {
                const parsed: ColKey[] = JSON.parse(stored);
                const valid = parsed.filter(k => validKeys.includes(k));
                if (valid.length > 0) return new Set(valid);
            }
        } catch {
            // Si hay algún error de parseo, usar default
        }

        return new Set(defaultKeys);
    };

    const [colsVisibles, setColsVisibles] = useState<Set<ColKey>>(() =>
        centro ? readVisibleColumns(centro) : new Set<ColKey>()
    );

    useEffect(() => {
        if (STORAGE_KEY) {
            localStorage.setItem(STORAGE_KEY, JSON.stringify([...colsVisibles]));
        }
    }, [colsVisibles, STORAGE_KEY]);

    const toggleCol = (key: ColKey) => {
        setColsVisibles(prev => {
            const next = new Set(prev);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }
            return next;
        });
    };

    const cv = (key: ColKey) => colsVisibles.has(key);

    // Recalcular colSpan de pilares según columnas visibles
    const colSpanSeguridad = centro === 'UD'
        ? [cv('pausas_activas'), cv('epp'), cv('res_seguridad')].filter(Boolean).length
        : [cv('aci'), cv('owd'), cv('calificaciones'), cv('res_seguridad')].filter(Boolean).length;
    const colSpanGente     = centro === 'UD'
        ? [cv('ausentismo'), cv('llegadas_tarde'), cv('res_gente')].filter(Boolean).length
        : [cv('dpo'), cv('ausentismo'), cv('marcaciones'), cv('res_gente')].filter(Boolean).length;
    const colSpanReparto   = [cv('rechazos'), cv('sac'), cv('adherencia_tiempo'), cv('rmd'), cv('res_reparto')].filter(Boolean).length;
    const colSpanFlota     = [cv('cl_pre'), cv('cl_post'), cv('inspeccion_5s'), cv('novedades'), cv('res_flota')].filter(Boolean).length;

    const totalPages = Math.max(1, Math.ceil(colaboradores.length / pageSize));
    const safePage = Math.min(currentPage, totalPages);
    const paginatedColabs = colaboradores.slice((safePage - 1) * pageSize, safePage * pageSize);


    const handleFilter = (newMes = mes, newAnio = anio, newSearch = search, newEstado = estado, newCargos = selectedCargos, newCentro = centro, preserveState = false) => {
        setCurrentPage(1);
        const cargoParam = newCargos.length > 0 ? newCargos.join(',') : '';
        router.get(
            '/modules/gente/plan-premiacion',
            {
                mes: newMes,
                anio: newAnio,
                search: newSearch,
                estado: newEstado === 'todos' ? '' : newEstado,
                cargo: cargoParam,
                meses_checklist: String(newMes),
                centro: newCentro,
            },
            { preserveState, replace: true },
        );
    };

    useEffect(() => {
        if (isFirstSearch.current) {
            isFirstSearch.current = false;
            return;
        }
        handleFilter(mes, anio, debouncedSearch, estado, selectedCargos, centro, true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [debouncedSearch]);

    const handleSearchChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        setSearch(e.target.value);
    };

    const handleMesChange = (val: string) => {
        const m = parseInt(val, 10);
        setMes(m);
        handleFilter(m, anio, search, estado, selectedCargos);
    };

    const handleAnioChange = (val: string) => {
        const a = parseInt(val, 10);
        setAnio(a);
        const mesInicial = a === periodo_minimo.anio ? periodo_minimo.mes : 1;
        const mesFinal = Math.min(
            Math.max(mes, mesInicial),
            a === ANIO_ACTUAL ? MES_ACTUAL : 12,
        );
        if (mesFinal !== mes) setMes(mesFinal);
        handleFilter(mesFinal, a, search, estado, selectedCargos);
    };

    const handleToggleCargo = (cargoItem: string) => {
        let next: string[];
        if (cargoItem === 'todos') {
            next = [];
        } else if (selectedCargos.includes(cargoItem)) {
            next = selectedCargos.filter((c) => c !== cargoItem);
        } else {
            next = [...selectedCargos, cargoItem];
        }
        setSelectedCargos(next);
        handleFilter(mes, anio, search, estado, next);
    };

    const handleCentroChange = (newCentro: 'UC' | 'UD') => {
        if (newCentro === centro) return;
        setCentro(newCentro);
        setShowColPicker(false);
        setColsVisibles(readVisibleColumns(newCentro));
        setSelectedCargos([]);
        setSearch('');
        setCurrentPage(1);
        handleFilter(mes, anio, '', estado, [], newCentro);
    };

    const handleModoGenteChange = (modo: string) => {
        if (!puede_editar || !centro || !['actual', 'manual', 'automatico'].includes(modo)) return;

        router.post(
            route('gente.plan-premiacion.configurar-gente'),
            { centro, mes, anio, modo_gente: modo },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setDpoEditando(null);
                    setAusentismoEditando(null);
                    setMarcacionesEditando(null);
                },
            },
        );
    };

    const abrirEdicionNovedades = (colaborador: ColaboradorItem, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puede_editar || !centro) return;

        novedadesForm.clearErrors();
        novedadesForm.setData({
            colaborador_id: colaborador.id,
            mes,
            anio,
            centro,
            manual: true,
            novedades_ok: colaborador.porcentaje_novedades === null || colaborador.porcentaje_novedades >= 100,
            novedades_observacion: colaborador.novedades_observacion ?? '',
        });
        setNovedadesEditando(colaborador);
    };

    const guardarNovedades = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        novedadesForm.post(route('gente.plan-premiacion.actualizar-novedades'), {
            preserveScroll: true,
            onSuccess: () => setNovedadesEditando(null),
        });
    };

    const restablecerNovedadesAutomatico = () => {
        if (!novedadesEditando || !centro) return;

        novedadesForm.clearErrors();
        router.post(
            route('gente.plan-premiacion.actualizar-novedades'),
            {
                colaborador_id: novedadesEditando.id,
                mes,
                anio,
                centro,
                manual: false,
            },
            {
                preserveScroll: true,
                onStart: () => setNovedadesRestableciendo(true),
                onFinish: () => setNovedadesRestableciendo(false),
                onSuccess: () => setNovedadesEditando(null),
            },
        );
    };

    const handleToggleAusentismoUd = (colaboradorId: number, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puedeEditarGente || centro !== 'UD') return;
        router.post(
            '/modules/gente/plan-premiacion/toggle-gente',
            {
                colaborador_id: colaboradorId,
                mes,
                anio,
                centro: 'UD',
                tipo: 'ausentismo',
            },
            { preserveScroll: true }
        );
    };

    const handleToggleLlegadasTarde = (colaboradorId: number, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puedeEditarGente || centro !== 'UD') return;
        router.post(
            '/modules/gente/plan-premiacion/toggle-gente',
            { colaborador_id: colaboradorId, mes, anio, tipo: 'llegadas_tarde', centro },
            { preserveScroll: true }
        );
    };

    const handleToggleSeguridad = (colaboradorId: number, tipo: 'pausas_activas' | 'epp', e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puede_editar || centro !== 'UD') return;
        router.post(
            '/modules/gente/plan-premiacion/toggle-seguridad',
            { colaborador_id: colaboradorId, mes, anio, tipo, centro },
            { preserveScroll: true }
        );
    };

    const abrirEdicionDpo = (colaborador: ColaboradorItem, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puedeEditarGente || centro !== 'UC') return;

        dpoForm.clearErrors();
        dpoForm.setData({
            colaborador_id: colaborador.id,
            mes,
            anio,
            centro: 'UC',
            dpo_ok: colaborador.porcentaje_dpo >= 100,
            dpo_observacion: colaborador.dpo_observacion ?? '',
        });
        setDpoEditando(colaborador);
    };

    const guardarDpo = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        dpoForm.post(route('gente.plan-premiacion.actualizar-dpo'), {
            preserveScroll: true,
            onSuccess: () => setDpoEditando(null),
        });
    };

    const abrirEdicionAusentismo = (colaborador: ColaboradorItem, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puedeEditarGente || centro !== 'UC') return;

        ausentismoForm.clearErrors();
        ausentismoForm.setData({
            colaborador_id: colaborador.id,
            mes,
            anio,
            manual: true,
            ausentismo_ok: colaborador.porcentaje_ausentismo >= 100,
            ausentismo_observacion: colaborador.ausentismo_observacion_manual ?? '',
        });
        setAusentismoEditando(colaborador);
    };

    const guardarAusentismo = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        ausentismoForm.post(route('gente.plan-premiacion.actualizar-ausentismo'), {
            preserveScroll: true,
            onSuccess: () => setAusentismoEditando(null),
        });
    };

    const restablecerAusentismoAutomatico = () => {
        if (!ausentismoEditando) return;

        router.post(
            route('gente.plan-premiacion.actualizar-ausentismo'),
            {
                colaborador_id: ausentismoEditando.id,
                mes,
                anio,
                manual: false,
            },
            {
                preserveScroll: true,
                onSuccess: () => setAusentismoEditando(null),
            },
        );
    };

    const abrirEdicionMarcaciones = (colaborador: ColaboradorItem, e: React.MouseEvent) => {
        e.stopPropagation();
        if (!puedeEditarGente || centro !== 'UC') return;

        marcacionesForm.clearErrors();
        marcacionesForm.setData({
            colaborador_id: colaborador.id,
            mes,
            anio,
            centro: 'UC',
            malas_marcaciones_ok: colaborador.malas_marcaciones_manual ?? true,
            malas_marcaciones_observacion: colaborador.malas_marcaciones_observacion ?? '',
        });
        setMarcacionesEditando(colaborador);
    };

    const guardarMarcaciones = (e: React.FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        marcacionesForm.post(route('gente.plan-premiacion.actualizar-marcaciones'), {
            preserveScroll: true,
            onSuccess: () => setMarcacionesEditando(null),
        });
    };

    const getCargoLabel = () => {
        if (selectedCargos.length === 0) return 'Todos los Cargos';
        if (selectedCargos.length === 1) return selectedCargos[0];
        return `${selectedCargos.length} Cargos seleccionados`;
    };

    const cargoParam = selectedCargos.length > 0 ? selectedCargos.join(',') : '';
    const exportUrl = [
        `/modules/gente/plan-premiacion/exportar`,
        `?mes=${mes}`,
        `&anio=${anio}`,
        `&meses_checklist=${mes}`,
        `&centro=${centro}`,
        search ? `&search=${encodeURIComponent(search)}` : '',
        estado && estado !== 'todos' ? `&estado=${encodeURIComponent(estado)}` : '',
        cargoParam ? `&cargo=${encodeURIComponent(cargoParam)}` : '',
    ].join('');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Plan Premiación - Módulo Gente" />

            <Dialog open={detalleDias !== null} onOpenChange={(open) => {
                if (!open) setDetalleDias(null);
            }}>
                <DialogContent className="sm:max-w-sm">
                    <DialogHeader>
                        <DialogTitle>Días planeados</DialogTitle>
                        <DialogDescription>
                            {detalleDias && `${detalleDias.cumplidos} ${detalleDias.cumplidos === 1 ? 'día cumplido' : 'días cumplidos'} de ${detalleDias.planeados} ${detalleDias.planeados === 1 ? 'día planeado' : 'días planeados'}.`}
                        </DialogDescription>
                    </DialogHeader>
                </DialogContent>
            </Dialog>

            <Dialog
                open={dpoEditando !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDpoEditando(null);
                        dpoForm.clearErrors();
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Editar DPO manual</DialogTitle>
                        <DialogDescription>
                            {dpoEditando?.nombre_completo} · {mes}/{anio} · Este indicador aporta 5% al resultado de Gente.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={guardarDpo} className="space-y-4">
                        <InputError message={dpoForm.errors.mes} />
                        <div className="grid gap-2">
                            <label htmlFor="dpo-estado" className="text-sm font-medium">Resultado DPO</label>
                            <Select
                                value={dpoForm.data.dpo_ok ? '100' : '0'}
                                onValueChange={(value) => dpoForm.setData('dpo_ok', value === '100')}
                                disabled={dpoForm.processing}
                            >
                                <SelectTrigger id="dpo-estado">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="100">100% — Cumple</SelectItem>
                                    <SelectItem value="0">0% — No cumple</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={dpoForm.errors.dpo_ok} />
                        </div>
                        <div className="grid gap-2">
                            <label htmlFor="dpo-observacion" className="text-sm font-medium">Observación (opcional)</label>
                            <Textarea
                                id="dpo-observacion"
                                value={dpoForm.data.dpo_observacion}
                                onChange={(event) => dpoForm.setData('dpo_observacion', event.target.value)}
                                maxLength={2000}
                                rows={4}
                                disabled={dpoForm.processing}
                            />
                            <InputError message={dpoForm.errors.dpo_observacion} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={dpoForm.processing}
                                onClick={() => setDpoEditando(null)}
                            >
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={dpoForm.processing}>
                                {dpoForm.processing ? 'Guardando...' : 'Guardar DPO'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={ausentismoEditando !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setAusentismoEditando(null);
                        ausentismoForm.clearErrors();
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Editar Ausentismo manual</DialogTitle>
                        <DialogDescription>
                            {ausentismoEditando?.nombre_completo} · {mes}/{anio} · El resultado manual prevalece sobre Planeación y GeoVictoria para este mes.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={guardarAusentismo} className="space-y-4">
                        <InputError message={ausentismoForm.errors.mes} />
                        <div className="grid gap-2">
                            <label htmlFor="plan-ausentismo-estado" className="text-sm font-medium">Resultado manual</label>
                            <Select
                                value={ausentismoForm.data.ausentismo_ok ? '100' : '0'}
                                onValueChange={(value) => ausentismoForm.setData('ausentismo_ok', value === '100')}
                                disabled={ausentismoForm.processing}
                            >
                                <SelectTrigger id="plan-ausentismo-estado">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="100">100% — Cumple</SelectItem>
                                    <SelectItem value="0">0% — No cumple</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={ausentismoForm.errors.ausentismo_ok} />
                        </div>
                        <div className="grid gap-2">
                            <label htmlFor="plan-ausentismo-observacion" className="text-sm font-medium">Observación (opcional)</label>
                            <Textarea
                                id="plan-ausentismo-observacion"
                                value={ausentismoForm.data.ausentismo_observacion}
                                onChange={(event) => ausentismoForm.setData('ausentismo_observacion', event.target.value)}
                                maxLength={2000}
                                rows={4}
                                disabled={ausentismoForm.processing}
                            />
                            <InputError message={ausentismoForm.errors.ausentismo_observacion} />
                        </div>
                        <DialogFooter>
                            {ausentismoEditando?.ausentismo_es_manual && modo_gente !== 'manual' && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    disabled={ausentismoForm.processing}
                                    onClick={restablecerAusentismoAutomatico}
                                >
                                    Restablecer automático
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                disabled={ausentismoForm.processing}
                                onClick={() => setAusentismoEditando(null)}
                            >
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={ausentismoForm.processing}>
                                {ausentismoForm.processing ? 'Guardando...' : 'Guardar Ausentismo'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={marcacionesEditando !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setMarcacionesEditando(null);
                        marcacionesForm.clearErrors();
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Editar Malas Marcaciones</DialogTitle>
                        <DialogDescription>
                            {marcacionesEditando?.nombre_completo} · {mes}/{anio} · Este indicador aporta 5% al resultado de Gente.
                            {marcacionesEditando?.malas_marcaciones_manual === null
                                ? marcacionesEditando?.malas_marcaciones_tiene_incidencia
                                    ? ' GeoVictoria detectó una incidencia; sin captura manual, el resultado es 0%.'
                                    : ' Sin captura manual ni incidencias, el resultado es 100%.'
                                : ' El valor manual guardado prevalece sobre las incidencias de GeoVictoria.'}
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={guardarMarcaciones} className="space-y-4">
                        <InputError message={marcacionesForm.errors.mes} />
                        <div className="grid gap-2">
                            <label htmlFor="marcaciones-estado" className="text-sm font-medium">Resultado manual</label>
                            <Select
                                value={marcacionesForm.data.malas_marcaciones_ok ? '100' : '0'}
                                onValueChange={(value) => marcacionesForm.setData('malas_marcaciones_ok', value === '100')}
                                disabled={marcacionesForm.processing}
                            >
                                <SelectTrigger id="marcaciones-estado">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="100">100% — Cumple</SelectItem>
                                    <SelectItem value="0">0% — No cumple</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={marcacionesForm.errors.malas_marcaciones_ok} />
                        </div>
                        <div className="grid gap-2">
                            <label htmlFor="marcaciones-observacion" className="text-sm font-medium">Observación (opcional)</label>
                            <Textarea
                                id="marcaciones-observacion"
                                value={marcacionesForm.data.malas_marcaciones_observacion}
                                onChange={(event) => marcacionesForm.setData('malas_marcaciones_observacion', event.target.value)}
                                maxLength={2000}
                                rows={4}
                                disabled={marcacionesForm.processing}
                            />
                            <InputError message={marcacionesForm.errors.malas_marcaciones_observacion} />
                        </div>
                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                disabled={marcacionesForm.processing}
                                onClick={() => setMarcacionesEditando(null)}
                            >
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={marcacionesForm.processing}>
                                {marcacionesForm.processing ? 'Guardando...' : 'Guardar Marcaciones'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={novedadesEditando !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setNovedadesEditando(null);
                        novedadesForm.clearErrors();
                    }
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Editar Novedades manual</DialogTitle>
                        <DialogDescription>
                            {novedadesEditando?.nombre_completo} · {mes}/{anio} · Este valor reemplaza la regla actual de Novedades para este período.
                        </DialogDescription>
                    </DialogHeader>
                    <form onSubmit={guardarNovedades} className="space-y-4">
                        <InputError message={novedadesForm.errors.mes} />
                        <div className="grid gap-2">
                            <label htmlFor="plan-novedades-estado" className="text-sm font-medium">Resultado manual</label>
                            <Select
                                value={novedadesForm.data.novedades_ok ? '100' : '0'}
                                onValueChange={(value) => novedadesForm.setData('novedades_ok', value === '100')}
                                disabled={novedadesForm.processing || novedadesRestableciendo}
                            >
                                <SelectTrigger id="plan-novedades-estado">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="100">100% — Cumple</SelectItem>
                                    <SelectItem value="0">0% — No cumple</SelectItem>
                                </SelectContent>
                            </Select>
                            <InputError message={novedadesForm.errors.novedades_ok} />
                        </div>
                        <div className="grid gap-2">
                            <label htmlFor="plan-novedades-observacion" className="text-sm font-medium">Observación (opcional)</label>
                            <Textarea
                                id="plan-novedades-observacion"
                                value={novedadesForm.data.novedades_observacion}
                                onChange={(event) => novedadesForm.setData('novedades_observacion', event.target.value)}
                                maxLength={2000}
                                rows={4}
                                disabled={novedadesForm.processing || novedadesRestableciendo}
                            />
                            <InputError message={novedadesForm.errors.novedades_observacion} />
                        </div>
                        <DialogFooter>
                            {novedadesEditando?.novedades_es_manual && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    disabled={novedadesForm.processing || novedadesRestableciendo}
                                    onClick={restablecerNovedadesAutomatico}
                                >
                                    Restablecer automático
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                disabled={novedadesForm.processing || novedadesRestableciendo}
                                onClick={() => setNovedadesEditando(null)}
                            >
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={novedadesForm.processing || novedadesRestableciendo}>
                                {novedadesForm.processing ? 'Guardando...' : 'Guardar Novedades'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <div className="space-y-6 p-6">
                {/* Header Banner */}
                {/* ── Card Título ───────────────────────────────────────────────── */}
                <div className="rounded-2xl border border-border/70 bg-card shadow-sm px-8 py-6 shared-card page-title-card">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <div className="flex items-center gap-3">
                            <div
                                className="flex h-14 w-14 sm:h-16 sm:w-16 items-center justify-center rounded-2xl shadow-sm shrink-0"
                                style={{ background: 'var(--brand-green-gradient)' }}
                            >
                                <Trophy className="h-7 w-7 text-white" />
                            </div>
                            <div>
                                <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-foreground">
                                    Plan Premiación
                                </h1>
                                
                            </div>
                        </div>
                        <div className="flex flex-col gap-2 items-end shrink-0">
                            {/* Botones de acción */}
                            <div className="flex flex-wrap items-center gap-2">
                                <CentroSelector centro={centro} onChange={handleCentroChange} />
                                {/* Selector de columnas */}
                                <div className="relative">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setShowColPicker((visible) => !visible)}
                                        disabled={!centro}
                                        aria-expanded={showColPicker}
                                        aria-label={centro ? `Columnas de ${centro}` : 'Selecciona UC o UD para ver las columnas'}
                                        className="h-8 text-xs text-green-700 border-green-300 hover:bg-green-50 dark:border-green-800 dark:text-green-400 dark:hover:bg-green-950/30"
                                    >
                                        Columnas
                                    </Button>
                                    {showColPicker && (
                                        <>
                                            <div className="fixed inset-0 z-40" aria-hidden="true" onClick={() => setShowColPicker(false)} />
                                            <div className="absolute right-0 left-0 sm:left-auto sm:w-72 top-full mt-1 z-50 bg-card border rounded-lg shadow-md p-3 w-full sm:w-72 max-h-[60vh] sm:max-h-[70vh] overflow-y-auto">
                                                <p className="text-xs font-semibold text-muted-foreground mb-2">
                                                    Mostrar / ocultar columnas ({centro})
                                                </p>
                                                <div className="space-y-1">
                                                    {['SEGURIDAD', 'GENTE', 'REPARTO', 'FLOTA', 'TOTAL'].map((pilar) => {
                                                        const columnasPilar = COLUMNAS_DEF.filter((col) => col.pilar === pilar);
                                                        if (columnasPilar.length === 0) return null;

                                                        return (
                                                            <div key={pilar}>
                                                                <p className="text-[10px] font-bold text-foreground py-1">{pilar}</p>
                                                                {columnasPilar.map((col) => (
                                                                    <label
                                                                        key={col.key}
                                                                        className="flex items-center gap-2 text-xs sm:text-sm cursor-pointer rounded px-1 py-0.5 hover:bg-muted/60"
                                                                    >
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={cv(col.key)}
                                                                            onChange={() => toggleCol(col.key)}
                                                                            className="h-3.5 w-3.5 accent-emerald-600"
                                                                        />
                                                                        <span className="truncate">{col.label}</span>
                                                                    </label>
                                                                ))}
                                                            </div>
                                                        );
                                                    })}
                                                </div>
                                                <div className="border-t mt-2 pt-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => setColsVisibles(new Set(allKeys))}
                                                        className="w-full rounded text-[11px] text-foreground hover:text-foreground underline text-center py-0.5 transition-colors"
                                                    >
                                                        Mostrar todas
                                                    </button>
                                                </div>
                                            </div>
                                        </>
                                    )}
                                </div>

                                {/* Exportar */}
                                {centro && (
                                    <Button
                                        asChild
                                        size="sm"
                                        className="h-8 text-xs border-green-300 text-green-700 hover:bg-green-50 dark:border-green-800 dark:text-green-400 dark:hover:bg-green-950/30"
                                        variant="outline"
                                    >
                                        <a href={exportUrl} target="_blank" rel="noopener noreferrer">
                                            <Download className="h-3.5 w-3.5 mr-1 sm:mr-1.5" />
                                            <span className="hidden sm:inline">Exportar Excel</span>
                                            <span className="sm:hidden">Exp.</span>
                                        </a>
                                    </Button>
                                )}
                            </div>

                            {/* Botón fórmulas */}
                            <button
                                type="button"
                                onClick={() => setFormulasAbiertas(v => !v)}
                                disabled={!centro}
                                className="flex items-center gap-1.5 text-[11px] font-semibold text-emerald-700 dark:text-emerald-400 hover:text-emerald-900 dark:hover:text-emerald-200 transition-colors"
                            >
                                <ChevronDown className={`h-3.5 w-3.5 transition-transform duration-200 ${formulasAbiertas ? 'rotate-180' : ''}`} />
                                {formulasAbiertas ? 'Ocultar fórmulas' : 'Ver fórmulas de cálculo'}
                            </button>
                        </div>
                    </div>
                </div>

                {/* ── Fórmulas de cálculo ───────────────────────────────────────── */}
                {centro && formulasAbiertas && (
                    <div className="rounded-2xl border border-border/70 bg-card shadow-sm overflow-hidden text-[11px] shared-card">
                        <table className="w-full">
                            <thead className="sticky top-0 bg-muted dark:bg-muted/80 z-10">
                                <tr className="border-b border-border/60">
                                    <th className="text-left px-4 py-2.5 font-semibold text-foreground">Indicador</th>
                                    <th className="text-center px-3 py-2.5 font-semibold text-foreground w-16">Peso</th>
                                    <th className="text-left px-4 py-2.5 font-semibold text-foreground">Regla</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr className="bg-emerald-50/60 dark:bg-emerald-950/20">
                                    <td colSpan={3} className="px-4 py-1.5 font-bold text-[10px] text-emerald-700 dark:text-emerald-400 flex items-center gap-1">
                                        <ShieldCheck className="h-3 w-3" /> Seguridad — 35 pts
                                    </td>
                                </tr>
                                {centro === 'UD' ? (
                                    <>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-emerald-700 dark:text-emerald-400">Pausas Activas</td><td className="px-3 py-1.5 text-center text-foreground">17,5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 0% y cambia a 100%</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-emerald-700 dark:text-emerald-400">EPP</td><td className="px-3 py-1.5 text-center text-foreground">17,5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 0% y cambia a 100%</td></tr>
                                    </>
                                ) : (
                                    <>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-emerald-700 dark:text-emerald-400">ACI</td><td className="px-3 py-1.5 text-center text-foreground">10%</td><td className="px-4 py-1.5 text-foreground">Realizadas ÷ 4 × 100</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-emerald-700 dark:text-emerald-400">OWD Ruta</td><td className="px-3 py-1.5 text-center text-foreground">15%</td><td className="px-4 py-1.5 text-foreground">Sin NO OK = 100% | Con NO OK = 0%</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-emerald-700 dark:text-emerald-400">Calificaciones</td><td className="px-3 py-1.5 text-center text-foreground">10%</td><td className="px-4 py-1.5 text-foreground">Promedio de notas por módulo</td></tr>
                                    </>
                                )}
                                <tr className="bg-amber-50/60 dark:bg-amber-950/20">
                                    <td colSpan={3} className="px-4 py-1.5 font-bold text-[10px] text-amber-600 dark:text-amber-400 flex items-center gap-1">
                                        <Users className="h-3 w-3" /> Gente — 15 pts
                                    </td>
                                </tr>
                                {centro === 'UD' ? (
                                    <>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-amber-600 dark:text-amber-400">Ausentismo</td><td className="px-3 py-1.5 text-center text-foreground">7,5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 100% y cambia a 0%</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-amber-600 dark:text-amber-400">Llegadas Tarde</td><td className="px-3 py-1.5 text-center text-foreground">7,5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 100% y cambia a 0%</td></tr>
                                    </>
                                ) : (
                                    <>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-amber-600 dark:text-amber-400">DPO</td><td className="px-3 py-1.5 text-center text-foreground">5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 100% y se puede cambiar a 0%</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-amber-600 dark:text-amber-400">Ausentismo</td><td className="px-3 py-1.5 text-center text-foreground">5%</td><td className="px-4 py-1.5 text-foreground">Manual · inicia en 100% y cambia a 0%</td></tr>
                                        <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-amber-600 dark:text-amber-400">Marcaciones</td><td className="px-3 py-1.5 text-center text-foreground">5%</td><td className="px-4 py-1.5 text-foreground">Sin corrección = 100% | Con corrección = 0%</td></tr>
                                    </>
                                )}
                                <tr className="bg-rose-50/60 dark:bg-rose-950/20">
                                    <td colSpan={3} className="px-4 py-1.5 font-bold text-[10px] text-rose-700 dark:text-rose-400 flex items-center gap-1">
                                        <Medal className="h-3 w-3" /> Reparto — 35 pts
                                    </td>
                                </tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-rose-700 dark:text-rose-400">Rechazos</td><td className="px-3 py-1.5 text-center text-foreground">11%</td><td className="px-4 py-1.5 text-foreground">&lt;2.0%=100% · 2.0–2.39%=80% · ≥2.4%=0%</td></tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-rose-700 dark:text-rose-400">SAC</td><td className="px-3 py-1.5 text-center text-foreground">8%</td><td className="px-4 py-1.5 text-foreground">Sin casos = 100% | Con casos = 0%</td></tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-rose-700 dark:text-rose-400">Adherencia Tiempo</td><td className="px-3 py-1.5 text-center text-foreground">8%</td><td className="px-4 py-1.5 text-foreground">≥ 83% = 100% | &lt; 83% = 0%</td></tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-rose-700 dark:text-rose-400">RMD</td><td className="px-3 py-1.5 text-center text-foreground">8%</td><td className="px-4 py-1.5 text-foreground">Promedio ≥ 4 = 100% | &lt; 4 = 0%</td></tr>
                                <tr className="bg-blue-50/60 dark:bg-blue-950/20">
                                    <td colSpan={3} className="px-4 py-1.5 font-bold text-[10px] text-blue-700 dark:text-blue-400 flex items-center gap-1">
                                        <CheckCircle2 className="h-3 w-3" /> Flota — 15 pts (solo conductores)
                                    </td>
                                </tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-blue-700 dark:text-blue-400">Checklist Pre</td><td className="px-3 py-1.5 text-center text-foreground">{peso_componente_flota} pts</td><td className="px-4 py-1.5 text-foreground">Cada día asignado: realizado = 100; omitido o sin registro = 0. Días sin asignación no cuentan; promedio mensual × {peso_componente_flota}.</td></tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-blue-700 dark:text-blue-400">Checklist Post</td><td className="px-3 py-1.5 text-center text-foreground">{peso_componente_flota} pts</td><td className="px-4 py-1.5 text-foreground">Mismo cálculo diario que Pre; se suma junto con Pre, Novedades y 5S.</td></tr>
                                <tr className="border-b border-border/40 hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-blue-700 dark:text-blue-400">Novedades (Pérdidas o daños)</td><td className="px-3 py-1.5 text-center text-foreground">{peso_componente_flota} pts / 15 pts</td><td className="px-4 py-1.5 text-foreground">Manual: conductores aportan hasta {peso_componente_flota} puntos; si se asigna a un no conductor, aporta los 15 puntos de Flota. Sin asignación manual para no conductor = N/A y se excluye.</td></tr>
                                <tr className="hover:bg-muted/30"><td className="px-4 py-1.5 font-semibold text-blue-700 dark:text-blue-400">Inspección 5S</td><td className="px-3 py-1.5 text-center text-foreground">{peso_componente_flota} pts</td><td className="px-4 py-1.5 text-foreground">Porcentaje 5S × {peso_componente_flota}; sin días evaluables = 0 puntos, sin redistribución.</td></tr>
                            </tbody>
                        </table>
                    </div>
                )}

                {centro && (
                    <div className="rounded-2xl border border-border/70 bg-card shadow-sm px-6 py-5 shared-card">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h2 className="text-sm font-semibold text-foreground">Configuración de Gente · {centro} · {MESES[mes - 1]?.label} {anio}</h2>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {modo_gente === 'automatico'
                                        ? 'Se aplican las reglas actuales del módulo y se conservan las capturas manuales guardadas.'
                                        : modo_gente === 'manual'
                                          ? 'Los indicadores manuales se pueden editar por colaborador con los valores establecidos en cada módulo.'
                                          : 'Se conserva el comportamiento actual de cada indicador.'}
                                </p>
                            </div>
                            <div className="w-full sm:w-64">
                                <label className="mb-1 block text-[11px] font-medium text-foreground">Modo de cálculo para este mes</label>
                                <Select value={modo_gente} onValueChange={handleModoGenteChange} disabled={!puede_editar}>
                                    <SelectTrigger>
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="actual">Configuración actual</SelectItem>
                                        <SelectItem value="manual">Manual</SelectItem>
                                        <SelectItem value="automatico">Automático</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                    </div>
                )}

                {/* ── Filtros ───────────────────────────────────────────────────── */}
                <div className="rounded-2xl border border-border/70 bg-card shadow-sm px-6 py-5 shared-card">
                    <div className="flex items-center justify-between mb-3">
                        <span className="text-xs font-semibold text-foreground flex items-center gap-1.5">
                            <Filter className="h-3.5 w-3.5 text-green-700 dark:text-green-400" />
                            Filtros de búsqueda
                        </span>
                        {(search || selectedCargos.length > 0) && (
                            <button
                                type="button"
                                onClick={() => { setSearch(''); setSelectedCargos([]); }}
                                className="inline-flex items-center gap-1 text-xs font-medium text-red-600 hover:text-red-700 dark:text-red-400 hover:underline cursor-pointer transition-colors"
                            >
                                <X className="h-3.5 w-3.5" />
                                Limpiar filtros
                            </button>
                        )}
                    </div>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4 w-full">
                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-foreground">Año</label>
                            <Select value={String(anio)} onValueChange={handleAnioChange}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccionar Año" />
                                </SelectTrigger>
                                <SelectContent>
                                    {aniosDisponibles.map((a) => (
                                        <SelectItem key={a} value={String(a)}>{a}</SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div>
                            <label className="mb-1                
 block text-[11px] font-medium text-foreground">Mes</label>
                            <Select value={String(mes)} onValueChange={handleMesChange}>
                                <SelectTrigger>
                                    <SelectValue placeholder="Seleccionar Mes" />
                                </SelectTrigger>
                                <SelectContent>
                                    {MESES.filter((m) =>
                                        (anio > periodo_minimo.anio || m.value >= periodo_minimo.mes)
                                        && (anio < ANIO_ACTUAL || m.value <= MES_ACTUAL)
                                    ).map((m) => (
                                        <SelectItem key={m.value} value={String(m.value)}>{m.label}</SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div>
                            <label className="mb-1 block text-[11px] font-medium text-foreground">Buscar Colaborador</label>
                            <div className="relative">
                                <Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
                                <Input
                                    type="text"
                                    placeholder="Nombre, apellido, cédula..."
                                    value={search}
                                    onChange={handleSearchChange}
                                    className="pl-9"
                                />
                            </div>
                        </div>

                        {cargos.length > 0 && (
                            <div>
                                <label className="mb-1 block text-[11px] font-medium text-foreground">Cargo</label>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button variant="outline" className="w-full justify-between text-sm font-normal truncate">
                                            <span className="truncate">{getCargoLabel()}</span>
                                            <ChevronDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="start" className="w-64 max-h-72 overflow-y-auto">
                                        <DropdownMenuCheckboxItem
                                            checked={selectedCargos.length === 0}
                                            onCheckedChange={() => handleToggleCargo('todos')}
                                            className="text-xs font-medium"
                                        >
                                            Todos los Cargos
                                        </DropdownMenuCheckboxItem>
                                        <DropdownMenuSeparator />
                                        {cargos.map((c) => (
                                            <DropdownMenuCheckboxItem
                                                key={c}
                                                checked={selectedCargos.includes(c)}
                                                onCheckedChange={() => handleToggleCargo(c)}
                                                className="text-xs"
                                            >
                                                {c}
                                            </DropdownMenuCheckboxItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        )}
                    </div>
                </div>


                {/* ── Podio por Cargo ──────────────────────────────────────────── */}
                {colaboradores.length > 0 && (() => {
                    const CARGOS_PODIO = [
                        { key: 'Conductor',              label: 'Conductores' },
                        { key: 'Responsable de Reparto', label: 'Responsables de Reparto' },
                        { key: 'Auxiliar de Reparto',    label: 'Auxiliares de Reparto' },
                    ];

                    const topPorCargo = CARGOS_PODIO.map(({ key, label }) => {
                        const filtered = colaboradores
                            .filter(c => c.cargo.toLowerCase().includes(key.toLowerCase()))
                            .sort((a, b) => b.calificacion_total - a.calificacion_total)
                            .slice(0, 2);
                        return { label, ganadores: filtered };
                    });

                    if (!topPorCargo.some(g => g.ganadores.length > 0)) return null;

                    const Reconocimiento = ({ item, puesto }: { item: ColaboradorItem; puesto: 1 | 2 }) => {
                        const primero = puesto === 1;
                        return (
                            <div className="rounded-xl border border-border/60 p-3">
                                <div className="flex items-center gap-3">
                                    {item.foto_url ? (
                                        <img
                                            src={item.foto_url}
                                            alt={item.nombre_completo}
                                            className="h-20 w-20 shrink-0 rounded-full object-cover border-2 border-white shadow-sm"
                                            onError={e => { (e.currentTarget as HTMLImageElement).style.display = 'none'; }}
                                        />
                                    ) : (
                                        <div className="h-20 w-20 shrink-0 rounded-full bg-white dark:bg-muted flex items-center justify-center shadow-sm">
                                            <UserRound className="h-10 w-10 text-slate-400" />
                                        </div>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className={`text-base font-bold ${primero ? 'text-green-700 dark:text-green-400' : 'text-orange-700 dark:text-orange-400'}`}>
                                                {primero ? '1.er lugar' : '2.º lugar'}
                                            </span>
                                            {primero
                                                ? <Trophy className="h-6 w-6" style={{ color: '#b39c18ea' }} />
                                                : <Medal  className="h-6 w-6" style={{ color: '#5f6066' }} />
                                            }
                                        </div>
                                        <p className="font-semibold text-sm text-foreground truncate">{item.nombre_completo}</p>
                                        <div className="flex items-center justify-between gap-2 mt-2">
                                            
                                            <span className={`text-sm font-bold ${primero ? 'text-green-700 dark:text-green-400' : 'text-orange-700 dark:text-orange-400'}`}>
                                                {item.calificacion_total_label}
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        );
                    };

                    return (
                        <div className="rounded-2xl border border-border/70 bg-card shadow-sm px-6 py-6 shared-card">
                            <div className="flex items-center justify-between gap-2 mb-5">
                                <div className="flex items-center gap-2">
                                    <span className="text-base font-semibold text-foreground">Líderes de Rendimiento</span>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setPodioVisible(v => !v)}
                                    className="flex items-center gap-1 text-xs text-foreground hover:text-foreground transition-colors"
                                >
                                    <ChevronDown className={`h-4 w-4 transition-transform duration-200 ${podioVisible ? 'rotate-180' : ''}`} />
                                    {podioVisible ? 'Ocultar' : 'Mostrar'}
                                </button>
                            </div>
                            {podioVisible && (
                            <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                                {topPorCargo.map(({ label, ganadores }) => (
                                    <div key={label} className="rounded-xl border border-border/60 bg-background p-3 space-y-3 shared-card">
                                        <h3 className="text-sm font-bold text-foreground">{label}</h3>
                                        {ganadores[0]
                                            ? <Reconocimiento item={ganadores[0]} puesto={1} />
                                            : <div className="rounded-xl border border-border/40 bg-muted/30 px-4 py-5 text-center text-xs text-foreground">Sin datos</div>
                                        }
                                        {ganadores[1]
                                            ? <Reconocimiento item={ganadores[1]} puesto={2} />
                                            : <div className="rounded-xl border border-border/40 bg-muted/30 px-4 py-5 text-center text-xs text-foreground">Sin datos</div>
                                        }
                                    </div>
                                ))}
                            </div>
                            )}
                        </div>
                    );
                })()}

                {/* Gráfico de Barras del Mes */}
                {centro && <GraficoBarrasMes colaboradores={colaboradores} mes={mes} anio={anio} />}

                {/* Tabla Principal */}
                <Card>
                    <CardHeader className="p-0">
                        <div
                            className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 px-4 py-3 border-b border-emerald-200/80 dark:border-emerald-800/80 rounded-t-lg"
                            style={{ background: 'linear-gradient(135deg, rgba(16,185,129,0.12) 0%, rgba(5,150,105,0.18) 100%)', backdropFilter: 'blur(8px)' }}
                        >
                            {/* Izquierda: ícono + título + badge de registros */}
                            <div className="flex items-center gap-2">
                                <span className="text-sm font-extrabold text-emerald-950 dark:text-white tracking-wide">
                                    Ranking de Desempeño
                                </span>
                                <div className="inline-flex items-center rounded-full px-2.5 py-0.5 font-semibold ml-2 text-[10px] sm:text-xs whitespace-nowrap bg-emerald-500/20 text-emerald-900 dark:text-emerald-100 border border-emerald-400/40">
                                    {colaboradores.length === 0
                                        ? '0 registros'
                                        : `${(safePage - 1) * pageSize + 1}–${Math.min(safePage * pageSize, colaboradores.length)} / ${colaboradores.length}`
                                    }
                                </div>
                            </div>

                            {/* Derecha: selector de registros por página */}
                            <div className="flex items-center gap-2 self-end sm:self-auto text-xs text-emerald-900 dark:text-emerald-200">
                                <span className="text-[11px] font-medium text-emerald-800 dark:text-emerald-300">Mostrar:</span>
                                <select
                                    value={pageSize}
                                    onChange={(e) => { const n = Number(e.target.value); setPageSize(n); setPageSizeInput(String(n)); setCurrentPage(1); }}
                                    className="h-7 rounded-lg border border-emerald-300/80 dark:border-emerald-700 bg-white/90 dark:bg-card px-2 text-xs font-semibold text-emerald-950 dark:text-emerald-100 shadow-sm focus:outline-none focus:ring-1 focus:ring-emerald-500 cursor-pointer"
                                >
                                    {[10, 20, 50, 100, 200].map(n => (
                                        <option key={n} value={n}>{n} registros</option>
                                    ))}
                                </select>
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent>
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    {/* Fila 1: Grupos de Pilares con Porcentajes */}
                                    <TableRow className="border-b border-sidebar-border/70 bg-muted">
                                        <TableHead rowSpan={2} className="align-middle font-bold text-foreground bg-card">Nombre</TableHead>
                                        <TableHead rowSpan={2} className="align-middle font-bold text-foreground bg-card">Cargo</TableHead>

                                        {colSpanSeguridad > 0 && (
                                            <TableHead colSpan={colSpanSeguridad} className="text-center font-bold text-emerald-800 dark:text-emerald-300 bg-emerald-100/70 dark:bg-emerald-950/60 border-x border-emerald-200 dark:border-emerald-800/50 py-2 text-xs">
                                                SEGURIDAD 35%
                                            </TableHead>
                                        )}
                                        {colSpanGente > 0 && (
                                            <TableHead colSpan={colSpanGente} className="text-center font-bold text-amber-800 dark:text-amber-300 bg-amber-100/70 dark:bg-amber-950/60 border-x border-amber-200 dark:border-amber-800/50 py-2 text-xs">
                                                GENTE 15%
                                            </TableHead>
                                        )}
                                        {colSpanReparto > 0 && (
                                            <TableHead colSpan={colSpanReparto} className="text-center font-bold text-rose-800 dark:text-rose-300 bg-rose-100/70 dark:bg-rose-950/60 border-x border-rose-200 dark:border-rose-800/50 py-2 text-xs">
                                                REPARTO 35%
                                            </TableHead>
                                        )}
                                        {colSpanFlota > 0 && (
                                            <TableHead colSpan={colSpanFlota} className="text-center font-bold text-blue-800 dark:text-blue-300 bg-blue-100/70 dark:bg-blue-950/60 border-x border-blue-200 dark:border-blue-800/50 py-2 text-xs">
                                                FLOTA 15%
                                            </TableHead>
                                        )}
                                        {cv('total') && (
                                            <TableHead rowSpan={2} className="text-center font-bold text-foreground bg-card border-x border-border/50 py-2 text-xs align-middle">
                                                TOTAL
                                            </TableHead>
                                        )}
                                    </TableRow>

                                    {/* Fila 2: Subcolumnas de Métricas */}
                                    <TableRow className="border-b border-sidebar-border/70 bg-muted/40 text-[11px]">
                                        {cv('pausas_activas') && <TableHead className="w-24 px-2 text-right bg-emerald-50/40 dark:bg-emerald-950/20 whitespace-nowrap">Pausas Activas <span className="text-emerald-600 font-bold">(17,5%)</span></TableHead>}
                                        {cv('epp')            && <TableHead className="w-20 px-2 text-right bg-emerald-50/40 dark:bg-emerald-950/20 whitespace-nowrap">EPP <span className="text-emerald-600 font-bold">(17,5%)</span></TableHead>}
                                        {cv('aci')            && <TableHead className="w-20 px-2 text-right bg-emerald-50/40 dark:bg-emerald-950/20 whitespace-nowrap">% ACI <span className="text-emerald-600 font-bold">(10%)</span></TableHead>}
                                        {cv('owd')            && <TableHead className="w-20 px-2 text-right bg-emerald-50/40 dark:bg-emerald-950/20 whitespace-nowrap">% OWD <span className="text-emerald-600 font-bold">(15%)</span></TableHead>}
                                        {cv('calificaciones') && <TableHead className="w-20 px-2 text-right bg-emerald-50/40 dark:bg-emerald-950/20 whitespace-nowrap">% Calif. <span className="text-emerald-600 font-bold">(10%)</span></TableHead>}
                                        {cv('res_seguridad')  && <TableHead className="w-20 px-2 text-right font-bold text-emerald-700 dark:text-emerald-400 bg-emerald-100/50 dark:bg-emerald-900/30 whitespace-nowrap">Resultado</TableHead>}

                                        {cv('dpo')            && <TableHead className="w-20 px-2 text-right bg-amber-50/40 dark:bg-amber-950/20 whitespace-nowrap">% DPO <span className="text-amber-600 font-bold">(5%)</span></TableHead>}
                                        {cv('ausentismo')     && <TableHead className="w-24 px-2 text-right bg-amber-50/40 dark:bg-amber-950/20 whitespace-nowrap">{centro === 'UD' ? 'Ausentismo' : '% Aus.'} <span className="text-amber-600 font-bold">{centro === 'UD' ? '(7,5%)' : '(5%)'}</span></TableHead>}
                                        {cv('llegadas_tarde') && <TableHead className="w-28 px-2 text-right bg-amber-50/40 dark:bg-amber-950/20 whitespace-nowrap">Llegadas Tarde <span className="text-amber-600 font-bold">(7,5%)</span></TableHead>}
                                        {cv('marcaciones')    && <TableHead className="w-20 px-2 text-right bg-amber-50/40 dark:bg-amber-950/20 whitespace-nowrap">% Marc. <span className="text-amber-600 font-bold">(5%)</span></TableHead>}
                                        {cv('res_gente')      && <TableHead className="w-20 px-2 text-right font-bold text-amber-700 dark:text-amber-400 bg-amber-100/50 dark:bg-amber-900/30 whitespace-nowrap">Resultado</TableHead>}

                                        {cv('rechazos')           && <TableHead className="w-20 px-2 text-right bg-rose-50/40 dark:bg-rose-950/20 whitespace-nowrap">% Rech. <span className="text-rose-600 font-bold">(11%)</span></TableHead>}
                                        {cv('sac')                && <TableHead className="w-20 px-2 text-right bg-rose-50/40 dark:bg-rose-950/20 whitespace-nowrap">% SAC <span className="text-rose-600 font-bold">(8%)</span></TableHead>}
                                        {cv('adherencia_tiempo')  && <TableHead className="w-20 px-2 text-right bg-rose-50/40 dark:bg-rose-950/20 whitespace-nowrap">% Adh. <span className="text-rose-600 font-bold">(8%)</span></TableHead>}
                                        {cv('rmd')                && <TableHead className="w-16 px-2 text-right bg-rose-50/40 dark:bg-rose-950/20 whitespace-nowrap">RMD <span className="text-rose-600 font-bold">(8%)</span></TableHead>}
                                        {cv('res_reparto')        && <TableHead className="w-20 px-2 text-right font-bold text-rose-700 dark:text-rose-400 bg-rose-100/50 dark:bg-rose-900/30 whitespace-nowrap">Resultado</TableHead>}

                                        {cv('cl_pre')    && <TableHead className="w-28 px-2 text-right bg-blue-50/40 dark:bg-blue-950/20 whitespace-nowrap">CL Pre <span className="text-blue-600 font-bold">({peso_componente_flota} pts)</span></TableHead>}
                                        {cv('cl_post')   && <TableHead className="w-28 px-2 text-right bg-blue-50/40 dark:bg-blue-950/20 whitespace-nowrap">CL Post <span className="text-blue-600 font-bold">({peso_componente_flota} pts)</span></TableHead>}
                                        {cv('inspeccion_5s') && <TableHead className="w-28 px-2 text-right bg-blue-50/40 dark:bg-blue-950/20 whitespace-nowrap">Insp. 5S <span className="text-blue-600 font-bold">({peso_componente_flota} pts)</span></TableHead>}
                                        {cv('novedades') && <TableHead className="w-48 px-2 text-right bg-blue-50/40 dark:bg-blue-950/20 whitespace-normal">Novedades (Pérdidas o daños) <span className="text-blue-600 font-bold">({peso_componente_flota} pts conductor / 15 pts manual)</span></TableHead>}
                                        {cv('res_flota') && <TableHead className="w-28 px-2 text-right font-bold text-blue-700 dark:text-blue-400 bg-blue-100/50 dark:bg-blue-900/30 whitespace-nowrap">Resultado <span className="text-blue-600">(15 pts)</span></TableHead>}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {colaboradores.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={2 + colsVisibles.size} className="py-8 text-center text-foreground">
                                                {centro
                                                    ? 'No se encontraron colaboradores para el filtro seleccionado.'
                                                    : 'Selecciona UC o UD para cargar los datos.'}
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        paginatedColabs.map((colab) => (
                                            <TableRow key={colab.id} className="hover:bg-amber-50/50 dark:hover:bg-amber-950/10 transition-colors">
                                                <TableCell className="font-semibold text-foreground">
                                                    {colab.nombre_completo}
                                                </TableCell>

                                                <TableCell className="text-foreground">
                                                    {colab.cargo}
                                                </TableCell>

                                                {cv('pausas_activas') && (
                                                <TableCell className="px-2 py-1 text-right text-xs" onClick={(e) => e.stopPropagation()}>
                                                    <button
                                                        type="button"
                                                        disabled={!puede_editar}
                                                        onClick={(e) => handleToggleSeguridad(colab.id, 'pausas_activas', e)}
                                                        title={puede_editar ? `Haz clic para cambiar a ${colab.porcentaje_pausas_activas >= 100 ? '0%' : '100%'}` : undefined}
                                                        className={`text-foreground ${puede_editar ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_pausas_activas_label}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {cv('epp') && (
                                                <TableCell className="px-2 py-1 text-right text-xs" onClick={(e) => e.stopPropagation()}>
                                                    <button
                                                        type="button"
                                                        disabled={!puede_editar}
                                                        onClick={(e) => handleToggleSeguridad(colab.id, 'epp', e)}
                                                        title={puede_editar ? `Haz clic para cambiar a ${colab.porcentaje_epp >= 100 ? '0%' : '100%'}` : undefined}
                                                        className={`text-foreground ${puede_editar ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_epp_label}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {/* % ACI */}
                                                {cv('aci') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.aci_realizadas}/4</span>
                                                </TableCell>
                                                )}

                                                {/* % OWD Ruta */}
                                                {cv('owd') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.porcentaje_owd_ruta !== null ? colab.porcentaje_owd_ruta_label : 'N/A'}</span>
                                                </TableCell>
                                                )}

                                                {/* % Calificaciones Módulos */}
                                                {cv('calificaciones') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.promedio_calificaciones !== null ? colab.promedio_calificaciones_label : 'N/A'}</span>
                                                </TableCell>
                                                )}

                                                {/* Resultado Seguridad */}
                                                {cv('res_seguridad') && (
                                                <TableCell className="px-2 py-1 text-right text-xs bg-emerald-50/30 dark:bg-emerald-950/10">
                                                    {colab.resultado !== null ? (
                                                        <span className={`font-black ${
                                                            colab.resultado >= 24.5 ? 'text-emerald-600 dark:text-emerald-400'
                                                            : colab.resultado >= 14  ? 'text-amber-600 dark:text-amber-400'
                                                            : 'text-red-600 dark:text-red-400'
                                                        }`}>{colab.resultado_label}</span>
                                                    ) : <span className="text-foreground">N/A</span>}
                                                </TableCell>
                                                )}

                                                {/* DPO manual */}
                                                {cv('dpo') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <button
                                                        type="button"
                                                        disabled={!puedeEditarGente}
                                                        onClick={(event) => abrirEdicionDpo(colab, event)}
                                                        title={colab.dpo_observacion || (puedeEditarGente ? 'Editar DPO y observación' : undefined)}
                                                        className={`text-foreground ${puedeEditarGente ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_dpo_label}
                                                        {colab.dpo_observacion && (
                                                            <span className="ml-1 text-[10px] text-muted-foreground">Obs.</span>
                                                        )}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {/* Ausentismo UC se captura manualmente por mes; UD conserva su toggle */}
                                                {cv('ausentismo') && (
                                                <TableCell className="px-2 py-1 text-right text-xs" onClick={(e) => e.stopPropagation()}>
                                                    {centro === 'UD' ? (
                                                        <button
                                                            type="button"
                                                            disabled={!puedeEditarGente}
                                                            onClick={(e) => handleToggleAusentismoUd(colab.id, e)}
                                                            title={puedeEditarGente ? `Haz clic para cambiar a ${colab.porcentaje_ausentismo >= 100 ? '0%' : '100%'}` : undefined}
                                                            className={`text-foreground ${puedeEditarGente ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                        >
                                                            {colab.porcentaje_ausentismo_label}
                                                        </button>
                                                    ) : (
                                                        <button
                                                            type="button"
                                                            disabled={!puedeEditarGente}
                                                            onClick={(event) => abrirEdicionAusentismo(colab, event)}
                                                            title={colab.ausentismo_observacion || (colab.ausentismo_es_manual
                                                                ? 'Editar resultado manual de Ausentismo'
                                                                : 'Editar manualmente; sin cambios se conserva el cálculo de Planeación y GeoVictoria')}
                                                            className={`text-foreground ${puedeEditarGente ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                        >
                                                            {colab.porcentaje_ausentismo_label}
                                                            {colab.ausentismo_observacion && (
                                                                <span className="ml-1 inline-block max-w-48 whitespace-normal text-left text-[10px] text-muted-foreground" title={colab.ausentismo_observacion}>
                                                                    {colab.ausentismo_observacion}
                                                                </span>
                                                            )}
                                                            {colab.ausentismo_es_manual && (
                                                                <span className="ml-1 text-[10px] text-muted-foreground">Manual</span>
                                                            )}
                                                        </button>
                                                    )}
                                                </TableCell>
                                                )}

                                                {cv('llegadas_tarde') && (
                                                <TableCell className="px-2 py-1 text-right text-xs" onClick={(e) => e.stopPropagation()}>
                                                    <button
                                                        type="button"
                                                        disabled={!puedeEditarGente}
                                                        onClick={(e) => handleToggleLlegadasTarde(colab.id, e)}
                                                        title={puedeEditarGente ? `Haz clic para cambiar a ${colab.porcentaje_llegadas_tarde >= 100 ? '0%' : '100%'}` : undefined}
                                                        className={`text-foreground ${puedeEditarGente ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_llegadas_tarde_label}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {/* % Malas Marcaciones */}
                                                {cv('marcaciones') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <button
                                                        type="button"
                                                        disabled={!puedeEditarGente || centro !== 'UC'}
                                                        onClick={(event) => abrirEdicionMarcaciones(colab, event)}
                                                        title={colab.malas_marcaciones_observacion || (puedeEditarGente ? 'Editar Malas Marcaciones y observación' : undefined)}
                                                        className={`text-foreground ${puedeEditarGente && centro === 'UC' ? 'cursor-pointer underline-offset-2 hover:underline' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_malas_marcaciones_label}
                                                        {colab.malas_marcaciones_observacion && (
                                                            <span className="ml-1 text-[10px] text-muted-foreground">Obs.</span>
                                                        )}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {/* Resultado Gente */}
                                                {cv('res_gente') && (
                                                <TableCell className="px-2 py-1 text-right text-xs bg-amber-50/30 dark:bg-amber-950/10">
                                                    {colab.resultado_asistencia !== null && colab.resultado_asistencia !== undefined ? (
                                                        <span className={`font-black ${
                                                            colab.resultado_asistencia >= 10.5 ? 'text-emerald-600 dark:text-emerald-400'
                                                            : colab.resultado_asistencia >= 6   ? 'text-amber-600 dark:text-amber-400'
                                                            : 'text-red-600 dark:text-red-400'
                                                        }`}>{colab.resultado_asistencia_label}</span>
                                                    ) : <span className="text-foreground">N/A</span>}
                                                </TableCell>
                                                )}

                                                {/* % Rechazos */}
                                                {cv('rechazos') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    {colab.porcentaje_rechazos !== null && colab.porcentaje_rechazos !== undefined ? (
                                                        <span className="text-foreground">{colab.porcentaje_rechazos_label}</span>
                                                    ) : <span className="text-foreground">N/A</span>}
                                                </TableCell>
                                                )}

                                                {/* % SAC */}
                                                {cv('sac') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.porcentaje_sac_label}</span>
                                                </TableCell>
                                                )}

                                                {/* % Adherencia Tiempo */}
                                                {cv('adherencia_tiempo') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.porcentaje_adherencia_tiempo !== null && colab.porcentaje_adherencia_tiempo !== undefined ? colab.porcentaje_adherencia_tiempo_label : 'N/A'}</span>
                                                </TableCell>
                                                )}

                                                {/* RMD */}
                                                {cv('rmd') && (
                                                <TableCell className="px-2 py-1 text-right text-xs">
                                                    <span className="text-foreground">{colab.promedio_rmd !== null && colab.promedio_rmd !== undefined ? colab.promedio_rmd_label : 'N/A'}</span>
                                                </TableCell>
                                                )}

                                                {/* Resultado Reparto */}
                                                {cv('res_reparto') && (
                                                <TableCell className="px-2 py-1 text-right text-xs bg-rose-50/30 dark:bg-rose-950/10">
                                                    <span className={`font-black ${
                                                        colab.resultado_reparto >= 24.5 ? 'text-emerald-600 dark:text-emerald-400'
                                                        : colab.resultado_reparto >= 10  ? 'text-amber-600 dark:text-amber-400'
                                                        : 'text-red-600 dark:text-red-400'
                                                    }`}>{colab.resultado_reparto_label}</span>
                                                </TableCell>
                                                )}
                                                {/* Checklist Pre */}
                                                {cv('cl_pre') && (
                                                    <ChecklistScoreCell
                                                        porcentaje={colab.porcentaje_checklist_pre}
                                                        label={colab.porcentaje_checklist_pre_label}
                                                        diasCumplidos={colab.dias_checklist_pre_cumplidos}
                                                        puntos={colab.puntos_checklist_pre}
                                                        diasEvaluables={colab.dias_checklist_pre_evaluables}
                                                        onShowDetalle={(cumplidos, planeados) => setDetalleDias({ cumplidos, planeados })}
                                                    />
                                                )}

                                                {/* Checklist Post */}
                                                {cv('cl_post') && (
                                                    <ChecklistScoreCell
                                                        porcentaje={colab.porcentaje_checklist_post}
                                                        label={colab.porcentaje_checklist_post_label}
                                                        diasCumplidos={colab.dias_checklist_post_cumplidos}
                                                        puntos={colab.puntos_checklist_post}
                                                        diasEvaluables={colab.dias_checklist_post_evaluables}
                                                        onShowDetalle={(cumplidos, planeados) => setDetalleDias({ cumplidos, planeados })}
                                                    />
                                                )}

                                                {/* Inspección 5S */}
                                                {cv('inspeccion_5s') && (
                                                    <ChecklistScoreCell
                                                        porcentaje={colab.porcentaje_inspeccion_5s}
                                                        label={colab.porcentaje_inspeccion_5s_label}
                                                        diasCumplidos={colab.dias_5s_cumplidos}
                                                        puntos={colab.puntos_inspeccion_5s}
                                                        diasEvaluables={colab.dias_5s_evaluables}
                                                        onShowDetalle={(cumplidos, planeados) => setDetalleDias({ cumplidos, planeados })}
                                                    />
                                                )}

                                                {cv('novedades') && (
                                                <TableCell className="px-2 py-1 text-right text-xs" onClick={(e) => e.stopPropagation()}>
                                                    <button
                                                        type="button"
                                                        disabled={!puede_editar}
                                                        onClick={(event) => abrirEdicionNovedades(colab, event)}
                                                        title={colab.novedades_observacion || (puede_editar
                                                            ? colab.novedades_es_manual
                                                                ? 'Editar resultado manual de Novedades'
                                                                : 'Configurar Novedades manualmente'
                                                            : undefined)}
                                                        className={`text-foreground ${puede_editar ? 'cursor-pointer hover:underline underline-offset-2' : 'cursor-default'}`}
                                                    >
                                                        {colab.porcentaje_novedades === null ? 'N/A' : `${colab.porcentaje_novedades}%`}
                                                        {colab.novedades_es_manual && (
                                                            <span className="ml-1 text-[10px] text-muted-foreground">
                                                                Manual
                                                            </span>
                                                        )}
                                                        {colab.novedades_observacion && (
                                                            <span className="ml-1 text-[10px] text-muted-foreground">Obs.</span>
                                                        )}
                                                        {colab.porcentaje_novedades !== null && (
                                                            <span className="ml-1 text-[10px] text-muted-foreground">
                                                                ({(colab.puntos_novedades ?? 0).toLocaleString('es-CO', { maximumFractionDigits: 2 })}/{(colab.peso_novedades ?? peso_componente_flota).toLocaleString('es-CO')} pts)
                                                            </span>
                                                        )}
                                                    </button>
                                                </TableCell>
                                                )}

                                                {/* Resultado Flota */}
                                                {cv('res_flota') && (
                                                <TableCell className="px-2 py-1 text-right text-xs bg-blue-50/30 dark:bg-blue-950/10">
                                                    {colab.resultado_flota !== null ? (
                                                        <span className={`font-black ${
                                                            colab.resultado_flota >= 10.5 ? 'text-emerald-600 dark:text-emerald-400'
                                                            : colab.resultado_flota >= 6   ? 'text-amber-600 dark:text-amber-400'
                                                            : 'text-red-600 dark:text-red-400'
                                                        }`}>{colab.resultado_flota_label}</span>
                                                    ) : <span className="text-muted-foreground">N/A</span>}
                                                </TableCell>
                                                )}

                                                {/* Calificación Total */}
                                                {cv('total') && (
                                                <TableCell className="px-2 py-1 text-right text-xs bg-purple-50/40 dark:bg-purple-950/20">
                                                    <div className="flex flex-col items-end gap-0.5">
                                                        <span className={`font-black text-sm ${
                                                            colab.calificacion_total >= 90 ? 'text-emerald-600 dark:text-emerald-400'
                                                            : colab.calificacion_total >= 50 ? 'text-orange-600 dark:text-orange-400'
                                                            : 'text-red-600 dark:text-red-400'
                                                        }`}>{colab.calificacion_total_label}</span>
                                                        <span className="text-[10px] text-foreground">
                                                            {colab.calificacion_total >= 90 ? 'Sobresaliente' : colab.calificacion_total >= 50 ? 'En camino' : 'Por mejorar'}
                                                        </span>
                                                    </div>
                                                </TableCell>
                                                )}
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {/* Paginación */}
                        {totalPages > 1 && (
                            <div
                                className="flex justify-center px-4 py-3 border-t border-emerald-200/80 dark:border-emerald-800/80 rounded-b-lg"
                                style={{ background: 'linear-gradient(135deg, rgba(16,185,129,0.08) 0%, rgba(5,150,105,0.14) 100%)', backdropFilter: 'blur(8px)' }}
                            >
                                <div className="flex gap-1 flex-wrap justify-center">
                                    {/* Previous */}
                                    <button
                                        onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
                                        disabled={safePage === 1}
                                        className="inline-flex items-center justify-center h-7 sm:h-8 min-w-[1.75rem] sm:min-w-[2rem] px-2 text-xs rounded-md font-medium border border-emerald-200/80 dark:border-emerald-800 bg-background text-black dark:text-white hover:bg-emerald-50 dark:hover:bg-emerald-950/60 disabled:opacity-50 disabled:pointer-events-none"
                                    >
                                        <span>« Anterior</span>
                                    </button>

                                    {/* Números */}
                                    {Array.from({ length: totalPages }, (_, i) => i + 1)
                                        .filter(p => p === 1 || p === totalPages || Math.abs(p - safePage) <= 2)
                                        .reduce<(number | '...')[]>((acc, p, idx, arr) => {
                                            if (idx > 0 && p - (arr[idx - 1] as number) > 1) acc.push('...');
                                            acc.push(p);
                                            return acc;
                                        }, [])
                                        .map((p, idx) =>
                                            p === '...' ? (
                                                <span key={`ellipsis-${idx}`} className="inline-flex items-center justify-center h-7 sm:h-8 px-1 text-sm text-black dark:text-white select-none">…</span>
                                            ) : (
                                                <button
                                                    key={p}
                                                    onClick={() => setCurrentPage(p as number)}
                                                    className={`inline-flex items-center justify-center h-7 sm:h-8 min-w-[1.75rem] sm:min-w-[2rem] px-2 text-xs rounded-md font-medium ${
                                                        safePage === p
                                                            ? 'bg-emerald-600 text-white border border-emerald-700 shadow-sm hover:bg-emerald-700'
                                                            : 'border border-emerald-200/80 dark:border-emerald-800 bg-background text-black dark:text-white hover:bg-emerald-50 dark:hover:bg-emerald-950/60'
                                                    }`}
                                                >
                                                    {p}
                                                </button>
                                            )
                                        )}

                                    {/* Next */}
                                    <button
                                        onClick={() => setCurrentPage(p => Math.min(totalPages, p + 1))}
                                        disabled={safePage === totalPages}
                                        className="inline-flex items-center justify-center h-7 sm:h-8 min-w-[1.75rem] sm:min-w-[2rem] px-2 text-xs rounded-md font-medium border border-emerald-200/80 dark:border-emerald-800 bg-background text-black dark:text-white hover:bg-emerald-50 dark:hover:bg-emerald-950/60 disabled:opacity-50 disabled:pointer-events-none"
                                    >
                                        <span>Siguiente »</span>
                                    </button>
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}


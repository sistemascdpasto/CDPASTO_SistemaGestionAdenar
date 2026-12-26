import { CameraCaptureDialog } from '@/components/camera-capture-dialog';
import { FirmaPad, type FirmaPadHandle } from '@/components/firma-pad';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    CalendarDays,
    Camera,
    CheckCircle2,
    ClipboardCheck,
    FileSpreadsheet,
    LoaderCircle,
    Search,
    Sparkles,
    Trash2,
    Upload,
    User,
    XCircle,
} from 'lucide-react';
import { type FormEvent, type ReactNode, type Ref, useEffect, useRef, useState } from 'react';

// ─── Tipos y constantes ────────────────────────────────────────────────────

const CRITERIO_KEYS = ['s1_c1', 's1_c2', 's2_c1', 's2_c2', 's3_c1', 's3_c2', 's3_c3', 's4_c1', 's4_c2', 's5_c1', 's5_c2'] as const;

type CriterioKey = (typeof CRITERIO_KEYS)[number];

type CriterioData = {
    resultado: boolean;
    accion_correctiva: string;
};

interface CriterioDefinicion {
    key: CriterioKey;
    etapa: string;
    descripcion: string;
}

interface Tripulante {
    nombres: string;
    cedula: string;
    cargo: string;
}

interface EvidenciaExistente {
    path: string;
    url: string;
}

interface AsignacionHistorial {
    colaborador: string;
    tipo: 'original' | 'rescate';
    estado: string;
    tiene_evidencia: boolean;
    asignado_en: string | null;
    es_responsable_actual: boolean;
}

interface Props {
    inspeccion_id?: number;
    asignacion_id?: number | null;
    es_rescate?: boolean;
    modulacion_id: number;
    modulacion_item_id: number;
    placa: string;
    placa_adicional: string | null;
    centro: string;
    fecha: string;
    tripulantes: Tripulante[];
    criterios?: Partial<Record<CriterioKey, CriterioData>>;
    catalogo_criterios: CriterioDefinicion[];
    evidencias_existentes?: EvidenciaExistente[];
    observaciones_generales?: string;
    responsable_nombre: string;
    responsable_cedula?: string | null;
    conductor_rescate_id?: number | null;
    conductor_rescate_nombre?: string | null;
    conductores_rescate?: Array<{ id: number; nombres: string; cargo: string }>;
    asignaciones_historial?: AsignacionHistorial[];
    kilometraje_actual?: number | null;
    kilometraje_anterior?: number | null;
    kilometros_recorridos_dia?: number | null;
    firma_conductor_url?: string | null;
    nombre_firma_conductor?: string;
    puede_firmar_conductor?: boolean;
    firma_flota_url?: string | null;
    nombre_firma_flota?: string;
    puede_firmar_flota?: boolean;
    es_colaborador: boolean;
    kilometraje_requerido?: boolean;
    solo_lectura?: boolean;
    inspeccion_pendiente?: boolean;
    puede_ver_historial?: boolean;
    flash?: {
        success?: string | null;
        rescate_success?: string | null;
    };
}

type FormData = {
    modulacion_id: number;
    modulacion_item_id: number;
    fecha: string;
    criterios: Record<CriterioKey, CriterioData>;
    kilometraje_actual: string;
    observaciones_generales: string;
    conductor_rescate_id?: string;
    evidencias: File[];
    evidencias_eliminar: string[];
    firma_conductor: File | null;
    firma_flota: File | null;
    _method?: 'put';
};

// ─── Utilidades ────────────────────────────────────────────────────────────

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

function formatVehiculo(placa: string, adicional: string | null): string {
    return adicional ? `${placa} + ${adicional}` : placa;
}

// ─── Hook: formulario ──────────────────────────────────────────────────────

function criteriosIniciales(criterios: Props['criterios']): FormData['criterios'] {
    return Object.fromEntries(
        CRITERIO_KEYS.map((key) => [key, criterios?.[key] ?? { resultado: true, accion_correctiva: '' }]),
    ) as FormData['criterios'];
}

function useInspeccionForm(props: Props) {
    const { inspeccion_id, solo_lectura, puede_firmar_conductor, puede_firmar_flota } = props;
    const firmaConductorRef = useRef<FirmaPadHandle>(null);
    const firmaFlotaRef = useRef<FirmaPadHandle>(null);

    const form = useForm<FormData>({
        modulacion_id: props.modulacion_id,
        modulacion_item_id: props.modulacion_item_id,
        fecha: props.fecha,
        criterios: criteriosIniciales(props.criterios),
        kilometraje_actual: String(props.kilometraje_actual ?? ''),
        observaciones_generales: props.observaciones_generales ?? '',
        ...(props.conductores_rescate !== undefined ? { conductor_rescate_id: String(props.conductor_rescate_id ?? '') } : {}),
        evidencias: [],
        evidencias_eliminar: [],
        firma_conductor: null,
        firma_flota: null,
    });
    const { data, setData, post, transform, errors, clearErrors, setDefaults } = form;
    const setDefaultsRef = useRef(setDefaults);

    useEffect(() => {
        setDefaultsRef.current = setDefaults;
    }, [setDefaults]);

    // Al montar, Inertia puede inyectar errores de sesión de un submit anterior.
    useEffect(() => {
        clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        const kilometraje = String(props.kilometraje_actual ?? '');
        setData('kilometraje_actual', kilometraje);
        setDefaultsRef.current('kilometraje_actual', kilometraje);
    }, [inspeccion_id, props.kilometraje_actual, setData]);

    const actualizarCriterio = (key: CriterioKey, cambios: Partial<CriterioData>) => {
        setData('criterios', { ...data.criterios, [key]: { ...data.criterios[key], ...cambios } });
        clearErrors();
    };

    // Al marcar "Sí" se borra la acción correctiva.
    const cambiarResultado = (key: CriterioKey, resultado: boolean) =>
        actualizarCriterio(key, resultado ? { resultado, accion_correctiva: '' } : { resultado });

    const errorAccionCorrectiva = (key: CriterioKey) => (errors as Record<string, string | undefined>)[`criterios.${key}.accion_correctiva`];

    const handleSubmit = async (e: FormEvent) => {
        e.preventDefault();
        if (solo_lectura) return;

        const [firmaConductor, firmaFlota] = await Promise.all([
            puede_firmar_conductor ? firmaConductorRef.current?.getFile() : null,
            puede_firmar_flota ? firmaFlotaRef.current?.getFile() : null,
        ]);

        transform((formData) => ({
            ...formData,
            // Entero si hay valor; null si está vacío.
            kilometraje_actual:
                props.es_rescate === true || (props.conductores_rescate !== undefined && formData.conductor_rescate_id)
                    ? null
                    : formData.kilometraje_actual === ''
                      ? null
                      : parseInt(formData.kilometraje_actual, 10),
            ...(!inspeccion_id && formData.conductor_rescate_id !== undefined
                ? {
                      conductor_rescate_id: formData.conductor_rescate_id === '' ? null : parseInt(formData.conductor_rescate_id, 10),
                  }
                : {}),
            firma_conductor: firmaConductor ?? formData.firma_conductor,
            firma_flota: firmaFlota ?? formData.firma_flota,
            ...(inspeccion_id ? { _method: 'put' } : {}),
        }));

        const options = { forceFormData: true };

        if (inspeccion_id) {
            const rutaActualizar =
                props.asignacion_id != null
                    ? route('flota.inspecciones-5s.asignaciones.update', [inspeccion_id, props.asignacion_id])
                    : route('flota.inspecciones-5s.update', inspeccion_id);
            post(rutaActualizar, options);
        } else {
            post(route('flota.inspecciones-5s.store'), options);
        }
    };

    return {
        ...form,
        firmaConductorRef,
        firmaFlotaRef,
        cambiarResultado,
        actualizarCriterio,
        errorAccionCorrectiva,
        handleSubmit,
    };
}

type InspeccionForm = ReturnType<typeof useInspeccionForm>;

// ─── Hook: evidencias ──────────────────────────────────────────────────────

const MAX_EVIDENCIAS = 5;

type Foto = {
    key: string;
    url: string;
    alt: string;
    guardada: boolean;
    eliminar: () => void;
};

function useEvidencias({ data, setData }: InspeccionForm, existentes: EvidenciaExistente[]) {
    const [previews, setPreviews] = useState<{ url: string; name: string }[]>([]);
    const activas = existentes.filter(({ path }) => !data.evidencias_eliminar.includes(path));
    const total = activas.length + data.evidencias.length;

    const agregar = (files: File[]) => {
        const nuevos = files.slice(0, Math.max(0, MAX_EVIDENCIAS - total));

        setPreviews((prev) => [...prev, ...nuevos.map((f) => ({ url: URL.createObjectURL(f), name: f.name }))]);
        setData('evidencias', [...data.evidencias, ...nuevos]);
    };

    const quitarGuardada = (path: string) => setData('evidencias_eliminar', [...data.evidencias_eliminar, path]);

    const quitarNueva = (index: number) => {
        setData(
            'evidencias',
            data.evidencias.filter((_, i) => i !== index),
        );
        setPreviews((prev) => prev.filter((_, i) => i !== index));
    };

    // Guardadas y nuevas con la misma forma, para pintarlas con un solo componente.
    const fotos: Foto[] = [
        ...activas.map(({ path, url }, i) => ({
            key: path,
            url,
            alt: `Evidencia guardada ${i + 1}`,
            guardada: true,
            eliminar: () => quitarGuardada(path),
        })),
        ...previews.map(({ url, name }, i) => ({
            key: url,
            url,
            alt: name,
            guardada: false,
            eliminar: () => quitarNueva(i),
        })),
    ];

    return { fotos, total, agregar };
}

// ─── Sección y errores ─────────────────────────────────────────────────────

function Seccion({
    titulo,
    descripcion,
    className = '',
    children,
}: {
    titulo: ReactNode;
    descripcion?: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={`border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm ${className}`}>
            <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                <p className="text-foreground flex items-center gap-1.5 text-sm font-semibold">{titulo}</p>
                {descripcion && <p className="text-muted-foreground mt-0.5 text-xs">{descripcion}</p>}
            </div>
            {children}
        </div>
    );
}

function MensajeError({ mensaje }: { mensaje?: string }) {
    return mensaje ? <p className="text-[11px] text-red-500">{mensaje}</p> : null;
}

// ─── Encabezado ────────────────────────────────────────────────────────────

function Encabezado({ titulo, props }: { titulo: string; props: Props }) {
    const { inspeccion_id, placa, placa_adicional, centro, fecha } = props;

    return (
        <div className="border-border/70 bg-card shared-card page-title-card rounded-2xl border px-4 py-5 shadow-sm sm:px-8 sm:py-6">
            <div className="mb-4 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex min-w-0 items-start gap-3 sm:items-center">
                    <div
                        className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                        style={{ background: 'var(--brand-green-gradient)' }}
                    >
                        <ClipboardCheck className="h-7 w-7 text-white" />
                    </div>
                    <div className="min-w-0">
                        <h1 className="text-foreground text-xl leading-tight font-bold tracking-tight break-words sm:text-3xl">{titulo}</h1>
                        <p className="text-muted-foreground mt-0.5 text-sm break-words">
                            {formatVehiculo(placa, placa_adicional)} · {centro} · {formatFecha(fecha)}
                        </p>
                    </div>
                </div>
                {inspeccion_id && (
                    <a
                        href={route('flota.inspecciones-5s.exportar-excel', inspeccion_id)}
                        className="brand-green-gradient inline-flex shrink-0 items-center justify-center gap-1.5 rounded-md border border-emerald-700 px-3 py-1.5 text-xs font-medium text-white transition hover:brightness-110"
                    >
                        <FileSpreadsheet className="h-3.5 w-3.5" />
                        Descargar Excel
                    </a>
                )}
            </div>
        </div>
    );
}

// ─── Inspección pendiente ──────────────────────────────────────────────────

function Tripulacion({ tripulantes }: { tripulantes: Tripulante[] }) {
    if (tripulantes.length === 0) {
        return <span className="text-muted-foreground text-sm">Sin tripulación registrada</span>;
    }

    return tripulantes.map((tripulante, index) => (
        <div key={`${tripulante.nombres}-${index}`} className="min-w-0">
            <p className="text-foreground text-sm">{tripulante.nombres}</p>
            {tripulante.cargo && <p className="text-muted-foreground mt-1 text-xs">{tripulante.cargo}</p>}
        </div>
    ));
}

function InspeccionPendiente({ fecha, centro, placa, placa_adicional, tripulantes }: Props) {
    const datos = [
        { label: 'Fecha', valor: formatFecha(fecha) },
        { label: 'Centro', valor: centro },
        { label: 'Vehículo', valor: formatVehiculo(placa, placa_adicional), className: 'font-mono' },
    ];

    return (
        <div className="space-y-5">
            <Card>
                <CardHeader>
                    <div>
                        <p className="text-foreground text-sm font-semibold">Inspección pendiente</p>
                        <p className="text-muted-foreground mt-1 text-sm">Aún no existe un registro de inspección para esta jornada.</p>
                    </div>
                </CardHeader>
                <CardContent className="space-y-5">
                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        {datos.map(({ label, valor, className = '' }) => (
                            <div key={label}>
                                <p className="text-muted-foreground text-xs">{label}</p>
                                <p className={`text-foreground mt-1 text-sm ${className}`}>{valor}</p>
                            </div>
                        ))}
                    </div>
                    <div>
                        <p className="text-foreground text-sm font-semibold">Tripulación programada</p>
                        <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <Tripulacion tripulantes={tripulantes} />
                        </div>
                    </div>
                </CardContent>
            </Card>
            <div className="flex justify-end">
                <Button type="button" variant="outline" onClick={() => router.visit(route('flota.inspecciones-5s.historial'))}>
                    Volver al historial
                </Button>
            </div>
        </div>
    );
}

// ─── Resumen ───────────────────────────────────────────────────────────────

function ResumenInspeccion({
    props,
    form,
    busquedaConductor,
    setBusquedaConductor,
}: {
    props: Props;
    form: InspeccionForm;
    busquedaConductor: string;
    setBusquedaConductor: (value: string) => void;
}) {
    const { responsable_nombre, fecha, centro, placa, placa_adicional } = props;
    const cargoConductor = props.tripulantes[0]?.cargo;
    const tripulantesAdicionales = props.tripulantes.slice(1);
    const { kilometraje_requerido = true, solo_lectura = false, kilometraje_anterior = null, kilometros_recorridos_dia = null } = props;
    const { data, setData, errors, clearErrors } = form;
    const rescateSeleccionado =
        props.es_rescate === true || (props.conductores_rescate !== undefined && Boolean(data.conductor_rescate_id));

    const total = CRITERIO_KEYS.length;
    const puntaje = Object.values(data.criterios).filter(({ resultado }) => resultado).length;

    return (
        <Seccion
            titulo={
                <>
                    <User className="text-muted-foreground h-4 w-4" />
                    Realizó la inspección
                </>
            }
            className="lg:col-start-3 lg:row-start-1"
        >
            <div className="grid gap-4 p-5">
                <div>
                    <p className="text-foreground text-sm font-medium">{responsable_nombre || '—'}</p>
                    {cargoConductor && <p className="text-muted-foreground mt-0.5 text-xs">{cargoConductor}</p>}
                    {tripulantesAdicionales.length > 0 && (
                        <div className="mt-2">
                            <p className="text-muted-foreground text-xs">Tripulación</p>
                            <div className="mt-1 grid gap-1">
                                <Tripulacion tripulantes={tripulantesAdicionales} />
                            </div>
                        </div>
                    )}
                </div>
                {props.conductores_rescate !== undefined && props.asignacion_id == null && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="conductor_rescate_id">Conductor de rescate</Label>
                        <div className="relative">
                            <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2" />
                            <Input
                                id="conductor_rescate_id"
                                list="conductores_rescate_sugerencias"
                                value={busquedaConductor}
                                onChange={(event) => {
                                    const texto = event.currentTarget.value;
                                    setBusquedaConductor(texto);

                                    if (texto === '') {
                                        setData('conductor_rescate_id', '');
                                        return;
                                    }

                                    const coincidencia = props.conductores_rescate?.find(
                                        (conductor) => `${conductor.nombres} · ${conductor.cargo}`.toLocaleLowerCase() === texto.toLocaleLowerCase(),
                                    );

                                    setData('conductor_rescate_id', coincidencia ? String(coincidencia.id) : '');
                                }}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                    }
                                }}
                                placeholder="Buscar por nombre del conductor..."
                                disabled={solo_lectura}
                                autoComplete="off"
                                className="pl-9"
                            />
                            <datalist id="conductores_rescate_sugerencias">
                                {props.conductores_rescate.map((conductor) => (
                                    <option key={conductor.id} value={`${conductor.nombres} · ${conductor.cargo}`} />
                                ))}
                            </datalist>
                        </div>
                        <MensajeError mensaje={errors.conductor_rescate_id} />
                        {props.inspeccion_id && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={!form.data.conductor_rescate_id || form.processing}
                                onClick={() => {
                                    if (!form.data.conductor_rescate_id) return;
                                    router.post(
                                        route('flota.inspecciones-5s.rescates.store', props.inspeccion_id),
                                        { conductor_rescate_id: Number(form.data.conductor_rescate_id) },
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => {
                                                form.setData('conductor_rescate_id', '');
                                                setBusquedaConductor('');
                                            },
                                        },
                                    );
                                }}
                            >
                                Registrar rescate
                            </Button>
                        )}
                        {props.asignaciones_historial && props.asignaciones_historial.length > 0 && (
                            <div className="rounded-md border p-3 text-sm">
                                <p className="mb-2 font-semibold">Conductores de esta inspección</p>
                                <ul className="space-y-1">
                                    {props.asignaciones_historial.map((asignacion, index) => (
                                        <li key={`${asignacion.tipo}-${index}`} className="flex flex-wrap justify-between gap-2">
                                            <span>
                                                {asignacion.colaborador} · {asignacion.tipo === 'original' ? 'Original' : 'Rescate'}
                                                {asignacion.es_responsable_actual ? ' · Responsable actual' : ''}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {asignacion.estado === 'realizada'
                                                    ? 'Realizada'
                                                    : asignacion.estado === 'no_aplica'
                                                      ? 'No aplica'
                                                      : 'Pendiente'}
                                                {' · '}
                                                {asignacion.tiene_evidencia ? 'Con evidencia' : 'Sin evidencia'}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                )}
                <div className="grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <p className="text-muted-foreground text-xs">Fecha</p>
                        <p className="text-foreground inline-flex items-center gap-1.5 font-normal">
                            <CalendarDays className="h-3.5 w-3.5" />
                            {formatFecha(fecha)}
                        </p>
                    </div>
                    <div>
                        <p className="text-muted-foreground text-xs">Centro</p>
                        <p className="text-foreground font-normal">{centro}</p>
                    </div>
                    <div className="col-span-2">
                        <p className="text-muted-foreground text-xs">Vehículo</p>
                        <p className="text-foreground font-mono font-normal">{formatVehiculo(placa, placa_adicional)}</p>
                    </div>
                </div>
                <div className="grid gap-4 md:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="kilometraje_actual">Kilometraje actual (km)</Label>
                        <Input
                            id="kilometraje_actual"
                            type="number"
                            min={kilometraje_anterior ?? 0}
                            step={1}
                            required={kilometraje_requerido && !solo_lectura && !rescateSeleccionado}
                            disabled={solo_lectura || rescateSeleccionado}
                            placeholder={rescateSeleccionado ? 'No aplica al registrar un rescate' : kilometraje_requerido ? undefined : 'Opcional'}
                            value={data.kilometraje_actual}
                            onChange={(e) => {
                                setData('kilometraje_actual', e.currentTarget.value);
                                clearErrors('kilometraje_actual');
                            }}
                            aria-invalid={Boolean(errors.kilometraje_actual)}
                        />
                        <MensajeError mensaje={errors.kilometraje_actual} />
                        {kilometraje_anterior !== null && (
                            <p className="text-xs text-slate-500">Kilometraje anterior: {kilometraje_anterior.toLocaleString('es-CO')} km</p>
                        )}
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="kilometros_recorridos_dia">Kilómetros recorridos hoy (MyGeotab)</Label>
                        <Input
                            id="kilometros_recorridos_dia"
                            type="text"
                            readOnly
                            value={
                                kilometros_recorridos_dia === null
                                    ? 'Sin datos registrados'
                                    : `${kilometros_recorridos_dia.toLocaleString('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} km`
                            }
                            className="bg-muted"
                        />
                    </div>
                </div>
                <div className="flex items-center justify-between gap-3 border-t pt-3">
                    <div>
                        <p className="text-muted-foreground text-xs">Puntaje 5S</p>
                        <p className="text-foreground text-sm font-semibold">
                            {puntaje}/{total} · {Math.round((puntaje / total) * 100)}%
                        </p>
                    </div>
                    <div className="flex gap-1" aria-label={`${puntaje} de ${total} criterios cumplidos`}>
                        {CRITERIO_KEYS.map((key, i) => (
                            <span key={key} className={`h-2 w-2 rounded-full ${i < puntaje ? 'bg-emerald-600' : 'bg-muted'}`} />
                        ))}
                    </div>
                </div>
            </div>
        </Seccion>
    );
}

// ─── Criterios 5S ──────────────────────────────────────────────────────────

const OPCIONES = [
    {
        valor: true,
        texto: 'Sí',
        Icono: CheckCircle2,
        activo: 'brand-green-gradient border-transparent text-white hover:brightness-110',
        inactivo: 'border-input bg-background text-muted-foreground hover:border-primary/50 hover:text-primary',
    },
    {
        valor: false,
        texto: 'No',
        Icono: XCircle,
        activo: 'border-red-500 bg-red-500 text-white dark:border-red-600 dark:bg-red-600',
        inactivo: 'border-input bg-background text-muted-foreground hover:border-red-400 hover:text-red-600',
    },
];

function CriteriosTable({ catalogo, form, soloLectura }: { catalogo: CriterioDefinicion[]; form: InspeccionForm; soloLectura: boolean }) {
    return (
        <Seccion
            titulo="Criterios 5S de la tripulación"
            descripcion="Responda Sí si el criterio se cumple satisfactoriamente. Si responde No, escriba el hallazgo."
            className="min-w-0 lg:col-span-2 lg:col-start-1"
        >
            <div className="w-full min-w-0 overflow-x-auto">
                <Table className="min-w-[960px]">
                    <TableHeader>
                        <TableRow>
                            <TableHead className="w-14 text-center">N.º</TableHead>
                            <TableHead className="w-44">Etapa 5S</TableHead>
                            <TableHead>Criterio de inspección</TableHead>
                            <TableHead className="w-36">Resultado</TableHead>
                            <TableHead className="min-w-60">Acción correctiva</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {catalogo.map(({ key, etapa, descripcion }, index) => {
                            const criterio = form.data.criterios[key];

                            return (
                                <TableRow key={key}>
                                    <TableCell className="text-center tabular-nums">{index + 1}</TableCell>
                                    <TableCell className="font-semibold">{etapa}</TableCell>
                                    <TableCell className="text-foreground min-w-72 text-sm">{descripcion}</TableCell>
                                    <TableCell>
                                        <div className="flex shrink-0 gap-1.5">
                                            {OPCIONES.map(({ valor, texto, Icono, activo, inactivo }) => (
                                                <button
                                                    key={texto}
                                                    type="button"
                                                    disabled={soloLectura}
                                                    aria-pressed={criterio.resultado === valor}
                                                    onClick={() => form.cambiarResultado(key, valor)}
                                                    className={`flex h-8 items-center gap-1 rounded-md border px-2.5 text-[11px] font-medium transition-colors ${
                                                        criterio.resultado === valor ? activo : inactivo
                                                    }`}
                                                >
                                                    <Icono className="h-3 w-3" />
                                                    {texto}
                                                </button>
                                            ))}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {!criterio.resultado && (
                                            <>
                                                <Textarea
                                                    placeholder="Describa la acción correctiva"
                                                    value={criterio.accion_correctiva}
                                                    disabled={soloLectura}
                                                    onChange={(e) => form.actualizarCriterio(key, { accion_correctiva: e.target.value })}
                                                    className="min-h-[72px] resize-none text-sm"
                                                    maxLength={2000}
                                                    aria-required="true"
                                                    required
                                                />
                                                <MensajeError mensaje={form.errorAccionCorrectiva(key)} />
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </div>
        </Seccion>
    );
}

// ─── Evidencias fotográficas ───────────────────────────────────────────────

function Miniatura({ foto, onAmpliar, onEliminar }: { foto: Foto; onAmpliar: () => void; onEliminar?: () => void }) {
    return (
        <div className="group border-sidebar-border/70 relative h-24 w-24 overflow-hidden rounded-md border">
            <button type="button" aria-label={`Ampliar ${foto.alt}`} onClick={onAmpliar} className="h-full w-full">
                <img src={foto.url} alt={foto.alt} className="h-full w-full object-cover" />
            </button>
            {foto.guardada && <span className="absolute right-1 bottom-1 rounded bg-black/70 px-1.5 py-0.5 text-[10px] text-white">Guardada</span>}
            {onEliminar && (
                <button
                    type="button"
                    aria-label={`Eliminar ${foto.alt}`}
                    onClick={onEliminar}
                    className="absolute top-1 right-1 flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-white opacity-100 transition-opacity focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100"
                >
                    <Trash2 className="h-3 w-3" />
                </button>
            )}
        </div>
    );
}

function Evidencias({ form, existentes, soloLectura }: { form: InspeccionForm; existentes: EvidenciaExistente[]; soloLectura: boolean }) {
    const inputRef = useRef<HTMLInputElement>(null);
    const [porEliminar, setPorEliminar] = useState<Foto | null>(null);
    const [ampliada, setAmpliada] = useState<string | null>(null);
    const [camaraAbierta, setCamaraAbierta] = useState(false);
    const { fotos, total, agregar } = useEvidencias(form, existentes);

    const confirmarEliminacion = () => {
        porEliminar?.eliminar();
        setPorEliminar(null);
    };

    return (
        <Seccion titulo="Evidencias fotográficas">
            <div className="space-y-3 p-5">
                {total > 0 && (
                    <div className="flex flex-wrap gap-3">
                        {fotos.map((foto) => (
                            <Miniatura
                                key={foto.key}
                                foto={foto}
                                onAmpliar={() => setAmpliada(foto.url)}
                                onEliminar={soloLectura ? undefined : () => setPorEliminar(foto)}
                            />
                        ))}
                    </div>
                )}

                {!soloLectura && total < MAX_EVIDENCIAS && (
                    <>
                        <input
                            ref={inputRef}
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            multiple
                            className="hidden"
                            onChange={(e) => {
                                agregar(Array.from(e.target.files ?? []));
                                e.target.value = ''; // permite volver a elegir la misma foto
                            }}
                        />
                        <div className="grid gap-2 sm:grid-cols-2">
                            <button
                                type="button"
                                onClick={() => setCamaraAbierta(true)}
                                className="border-sidebar-border/70 text-muted-foreground hover:border-primary/50 hover:text-primary dark:border-sidebar-border flex w-full items-center justify-center gap-2 rounded-lg border border-dashed py-4 text-sm transition-colors"
                            >
                                <Camera className="h-4 w-4" />
                                Tomar foto
                            </button>
                            <button
                                type="button"
                                onClick={() => inputRef.current?.click()}
                                className="border-sidebar-border/70 text-muted-foreground hover:border-primary/50 hover:text-primary dark:border-sidebar-border flex w-full items-center justify-center gap-2 rounded-lg border border-dashed py-4 text-sm transition-colors"
                            >
                                <Upload className="h-4 w-4" />
                                Agregar desde dispositivo{total > 0 ? ` (${total}/${MAX_EVIDENCIAS})` : ''}
                            </button>
                        </div>
                    </>
                )}

                {form.errors.evidencias && (
                    <p className="flex items-center gap-1 text-[11px] text-red-500">
                        <AlertCircle className="h-3.5 w-3.5" />
                        {form.errors.evidencias}
                    </p>
                )}
            </div>

            <CameraCaptureDialog
                open={camaraAbierta}
                onOpenChange={setCamaraAbierta}
                onCapture={(file) => agregar([file])}
                titulo="Tomar fotografía de evidencia"
            />

            {ampliada && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 p-4" onClick={() => setAmpliada(null)}>
                    <img
                        src={ampliada}
                        alt="Evidencia fotográfica"
                        className="max-h-[90vh] max-w-full rounded-lg object-contain"
                        onClick={(event) => event.stopPropagation()}
                    />
                </div>
            )}

            <AlertDialog open={porEliminar !== null} onOpenChange={(open) => !open && setPorEliminar(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>¿Eliminar esta fotografía?</AlertDialogTitle>
                        <AlertDialogDescription>
                            La fotografía se quitará del formulario. Si ya estaba guardada, se eliminará permanentemente al guardar los cambios.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancelar</AlertDialogCancel>
                        <AlertDialogAction
                            type="button"
                            onClick={confirmarEliminacion}
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                        >
                            Eliminar fotografía
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </Seccion>
    );
}

// ─── Firmas ────────────────────────────────────────────────────────────────

interface CampoFirmaProps {
    titulo: string;
    url?: string | null;
    puedeFirmar: boolean;
    padRef: Ref<FirmaPadHandle>;
    fileName: string;
    helpText?: string;
    alt: string;
    textoVacio: string;
    nombreId: string;
    nombreLabel: string;
    nombre: string;
    placeholder?: string;
    error?: string;
}

// Muestra la firma guardada, el panel para firmar o el aviso de que falta.
function AreaFirma({ url, puedeFirmar, padRef, fileName, helpText, alt, textoVacio }: CampoFirmaProps) {
    if (url && !puedeFirmar) {
        return <img src={url} alt={alt} className="border-input h-[150px] w-full rounded-md border bg-white object-contain" />;
    }

    if (puedeFirmar) {
        return (
            <div className="grid gap-3">
                {url && <img src={url} alt={alt} className="border-input h-[150px] w-full rounded-md border bg-white object-contain" />}
                <FirmaPad
                    ref={padRef}
                    label=""
                    fileName={fileName}
                    expandable
                    helpText={url ? 'Dibuje una nueva firma para reemplazar la registrada.' : (helpText ?? '')}
                    canvasClassName="h-[150px] w-full"
                />
            </div>
        );
    }

    return (
        <div className="border-input bg-muted/30 text-muted-foreground flex h-[150px] items-center justify-center rounded-md border border-dashed text-sm">
            {textoVacio}
        </div>
    );
}

function CampoFirma(props: CampoFirmaProps) {
    return (
        <div className="grid content-start gap-3">
            <Label>{props.titulo}</Label>
            <AreaFirma {...props} />
            <div className="grid gap-1.5">
                <Label htmlFor={props.nombreId}>{props.nombreLabel}</Label>
                <Input id={props.nombreId} value={props.nombre} readOnly placeholder={props.placeholder} />
            </div>
            <MensajeError mensaje={props.error} />
        </div>
    );
}

function Firmas({ props, form }: { props: Props; form: InspeccionForm }) {
    const { puede_firmar_conductor = false, puede_firmar_flota = false } = props;
    const descripcion = props.es_colaborador ? undefined : puede_firmar_flota ? 'La revisión quedará registrada con la firma de Flota.' : undefined;

    return (
        <Seccion titulo="Firmas" descripcion={descripcion}>
            <div className={`grid gap-6 p-5 ${props.es_colaborador ? '' : 'md:grid-cols-2'}`}>
                <CampoFirma
                    titulo="Firma del conductor"
                    url={props.firma_conductor_url}
                    puedeFirmar={puede_firmar_conductor}
                    padRef={form.firmaConductorRef}
                    fileName="firma-conductor.png"
                    alt="Firma del conductor"
                    textoVacio="Sin firma registrada"
                    nombreId="nombre_firma_conductor"
                    nombreLabel="Nombre del conductor"
                    nombre={props.nombre_firma_conductor ?? ''}
                    error={form.errors.firma_conductor}
                />
                {!props.es_colaborador && (
                    <CampoFirma
                        titulo="Firma de revisado por Flota"
                        url={props.firma_flota_url}
                        puedeFirmar={puede_firmar_flota}
                        padRef={form.firmaFlotaRef}
                        fileName="firma-revision-flota.png"
                        alt="Firma de revisión de Flota"
                        textoVacio="Pendiente de revisión por Flota"
                        nombreId="nombre_firma_flota"
                        nombreLabel="Nombre del revisor de Flota"
                        nombre={props.nombre_firma_flota ?? ''}
                        placeholder="Se asignará al firmar"
                        error={form.errors.firma_flota}
                    />
                )}
            </div>
        </Seccion>
    );
}

// ─── Botones ───────────────────────────────────────────────────────────────

function Acciones({ props, processing }: { props: Props; processing: boolean }) {
    const { inspeccion_id, fecha, solo_lectura, puede_ver_historial } = props;
    const irAInspecciones = () => router.visit(route('flota.inspecciones-5s.index', { fecha }));
    const irAHistorial = () => router.visit(route('flota.inspecciones-5s.historial'));

    if (solo_lectura) {
        return (
            <div className="flex flex-wrap items-center justify-end gap-3">
                <Button type="button" variant="outline" onClick={puede_ver_historial ? irAHistorial : irAInspecciones}>
                    {puede_ver_historial ? 'Volver al historial' : 'Volver a inspecciones'}
                </Button>
            </div>
        );
    }

    return (
        <div className="flex flex-wrap items-center justify-end gap-3">
            <Button type="button" variant="outline" onClick={irAInspecciones}>
                Cancelar
            </Button>
            <Button type="submit" disabled={processing} className="gap-2">
                {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                {inspeccion_id ? 'Actualizar inspección' : 'Guardar inspección'}
            </Button>
        </div>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────

const TEXTOS = {
    detalle: { breadcrumb: 'Detalle', pestana: 'Detalle', titulo: 'Detalle de inspección 5S' },
    editar: { breadcrumb: 'Editar', pestana: 'Editar', titulo: 'Editar inspección 5S' },
    crear: { breadcrumb: 'Diligenciar', pestana: 'Inspección', titulo: 'Formulario de Inspección 5S' },
};

function modoDe({ solo_lectura, inspeccion_id }: Props): keyof typeof TEXTOS {
    if (solo_lectura) return 'detalle';

    return inspeccion_id ? 'editar' : 'crear';
}

export default function Inspeccion5sCreate(props: Props) {
    const { solo_lectura = false, inspeccion_pendiente = false, evidencias_existentes = [] } = props;
    const form = useInspeccionForm(props);
    const [exitoAbierto, setExitoAbierto] = useState(Boolean(props.flash?.success));
    const [rescateAbierto, setRescateAbierto] = useState(Boolean(props.flash?.rescate_success));
    const conductorRescateSeleccionado = props.conductores_rescate?.find(
        (conductor) => String(conductor.id) === (form.data.conductor_rescate_id ?? ''),
    );
    const [busquedaConductor, setBusquedaConductor] = useState(
        conductorRescateSeleccionado ? `${conductorRescateSeleccionado.nombres} · ${conductorRescateSeleccionado.cargo}` : '',
    );
    const textos = TEXTOS[modoDe(props)];
    const titulo = solo_lectura && inspeccion_pendiente ? 'Jornada pendiente de inspección 5S' : textos.titulo;

    useEffect(() => {
        if (props.flash?.success) setExitoAbierto(true);
    }, [props.flash?.success]);

    useEffect(() => {
        if (props.flash?.rescate_success) setRescateAbierto(true);
    }, [props.flash?.rescate_success]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Flota', href: '/modules/flota' },
        { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
        { title: textos.breadcrumb, href: '#' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${textos.pestana} 5S — ${props.placa}`} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <Encabezado titulo={titulo} props={props} />

                {inspeccion_pendiente ? (
                    <InspeccionPendiente {...props} />
                ) : (
                    <form
                        onSubmit={form.handleSubmit}
                        onKeyDown={(event) => {
                            if (
                                event.key === 'Enter'
                                && event.target instanceof HTMLInputElement
                                && event.target.id === 'conductor_rescate_id'
                            ) {
                                event.preventDefault();
                            }
                        }}
                        className="space-y-5"
                    >
                        <div className="grid gap-5 lg:grid-cols-3">
                            <ResumenInspeccion
                                props={props}
                                form={form}
                                busquedaConductor={busquedaConductor}
                                setBusquedaConductor={setBusquedaConductor}
                            />
                            <CriteriosTable catalogo={props.catalogo_criterios} form={form} soloLectura={solo_lectura} />
                        </div>

                        <Evidencias form={form} existentes={evidencias_existentes} soloLectura={solo_lectura} />

                        <Seccion titulo="Observaciones generales">
                            <div className="p-5">
                                <Textarea
                                    placeholder="Observaciones adicionales sobre el estado del vehículo, novedades de la jornada, etc."
                                    value={form.data.observaciones_generales}
                                    onChange={(e) => form.setData('observaciones_generales', e.target.value)}
                                    disabled={solo_lectura}
                                    className="min-h-[96px] resize-none text-sm"
                                    maxLength={2000}
                                />
                                <MensajeError mensaje={form.errors.observaciones_generales} />
                            </div>
                        </Seccion>

                        <Firmas props={props} form={form} />
                        <Acciones props={props} processing={form.processing} />
                    </form>
                )}
            </div>
            <AlertDialog open={exitoAbierto} onOpenChange={setExitoAbierto}>
                <AlertDialogContent className="w-[calc(100%-2rem)] max-w-sm gap-5 rounded-xl text-center">
                    <AlertDialogHeader className="items-center text-center">
                        <div className="relative mb-1 flex size-16 items-center justify-center" aria-hidden="true">
                            <Sparkles className="absolute -top-1 left-0 size-4 animate-pulse text-emerald-500" />
                            <Sparkles className="absolute top-0 right-0 size-3 animate-pulse text-emerald-400" />
                            <Sparkles className="absolute right-0 bottom-0 size-4 animate-pulse text-emerald-600" />
                            <div className="flex size-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-400">
                                <CheckCircle2 className="size-7" />
                            </div>
                        </div>
                        <AlertDialogTitle className="text-xl">¡Formulario Guardado!</AlertDialogTitle>
                        <AlertDialogDescription className="break-words">
                            {props.flash?.success ?? 'El formulario 5S se ha registrado exitosamente.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter className="sm:justify-center">
                        <AlertDialogAction>Continuar</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
            <AlertDialog open={rescateAbierto} onOpenChange={setRescateAbierto}>
                <AlertDialogContent className="w-[calc(100%-2rem)] max-w-sm gap-5 rounded-xl text-center">
                    <AlertDialogHeader className="items-center text-center">
                        <div className="mb-1 flex size-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-900/40 dark:text-emerald-400">
                            <User className="size-6" />
                        </div>
                        <AlertDialogTitle className="text-xl">Conductor de rescate registrado</AlertDialogTitle>
                        <AlertDialogDescription className="break-words">
                            {props.flash?.rescate_success ?? 'El conductor quedó agregado a esta inspección.'}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter className="sm:justify-center">
                        <AlertDialogAction>Continuar</AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </AppLayout>
    );
}

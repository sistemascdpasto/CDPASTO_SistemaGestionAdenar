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
    CheckCircle2,
    ChevronLeft,
    ClipboardCheck,
    FileSpreadsheet,
    LoaderCircle,
    Trash2,
    Upload,
    Users,
    XCircle,
} from 'lucide-react';
import { useRef, useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface Tripulante {
    nombres: string;
    cedula: string;
    cargo: string;
}

type CriterioKey = 's1_c1' | 's1_c2' | 's2_c1' | 's2_c2' | 's3_c1' | 's3_c2' | 's3_c3' | 's4_c1' | 's4_c2' | 's5_c1' | 's5_c2';

type CriterioData = {
    resultado: boolean;
    accion_correctiva: string;
};

interface CriterioDefinicion {
    key: CriterioKey;
    etapa: string;
    descripcion: string;
}

interface EvidenciaExistente {
    path: string;
    url: string;
}

type EvidenciaAEliminar = { tipo: 'guardada'; path: string } | { tipo: 'nueva'; index: number };

interface Props {
    inspeccion_id?: number;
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
    kilometraje_actual?: number | null;
    firma_conductor_url?: string | null;
    nombre_firma_conductor?: string;
    puede_firmar_conductor?: boolean;
    firma_flota_url?: string | null;
    nombre_firma_flota?: string;
    puede_firmar_flota?: boolean;
}

type FormData = {
    modulacion_id: number;
    modulacion_item_id: number;
    fecha: string;
    criterios: Record<CriterioKey, CriterioData>;
    kilometraje_actual: string;
    observaciones_generales: string;
    evidencias: File[];
    evidencias_eliminar: string[];
    firma_conductor: File | null;
    firma_flota: File | null;
};

// ─── Constantes ────────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
    { title: 'Diligenciar', href: '#' },
];

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

// ─── Componente ítem 5S ────────────────────────────────────────────────────────

function Item5S({
    numero,
    s,
    criterio,
    errorAccion,
    onChangeResultado,
    onChangeAccion,
}: {
    numero: number;
    s: CriterioDefinicion;
    criterio: CriterioData;
    errorAccion?: string;
    onChangeResultado: (resultado: boolean) => void;
    onChangeAccion: (accion: string) => void;
}) {
    return (
        <TableRow>
            <TableCell className="text-center tabular-nums">{numero}</TableCell>
            <TableCell className="font-semibold">{s.etapa}</TableCell>
            <TableCell className="text-foreground min-w-72 text-sm">{s.descripcion}</TableCell>
            <TableCell>
                <div className="flex shrink-0 gap-1.5">
                    <button
                        type="button"
                        aria-pressed={criterio.resultado}
                        onClick={() => onChangeResultado(true)}
                        className={`flex h-8 items-center gap-1 rounded-md border px-2.5 text-[11px] font-medium transition-colors ${
                            criterio.resultado
                                ? 'brand-green-gradient border-transparent text-white hover:brightness-110'
                                : 'border-input bg-background text-muted-foreground hover:border-primary/50 hover:text-primary'
                        }`}
                    >
                        <CheckCircle2 className="h-3 w-3" />
                        Sí
                    </button>
                    <button
                        type="button"
                        aria-pressed={!criterio.resultado}
                        onClick={() => onChangeResultado(false)}
                        className={`flex h-8 items-center gap-1 rounded-md border px-2.5 text-[11px] font-medium transition-colors ${
                            !criterio.resultado
                                ? 'border-red-500 bg-red-500 text-white dark:border-red-600 dark:bg-red-600'
                                : 'border-input bg-background text-muted-foreground hover:border-red-400 hover:text-red-600'
                        }`}
                    >
                        <XCircle className="h-3 w-3" />
                        No
                    </button>
                </div>
            </TableCell>
            <TableCell>
                {!criterio.resultado ? (
                    <Textarea
                        placeholder="Describa la acción correctiva"
                        value={criterio.accion_correctiva}
                        onChange={(e) => onChangeAccion(e.target.value)}
                        className="min-h-[72px] resize-none text-sm"
                        maxLength={2000}
                        aria-required="true"
                        required
                    />
                ) : null}
                {!criterio.resultado && errorAccion && <p className="mt-1 text-[11px] text-red-500">{errorAccion}</p>}
            </TableCell>
        </TableRow>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sCreate({
    inspeccion_id,
    modulacion_id,
    modulacion_item_id,
    placa,
    placa_adicional,
    centro,
    fecha,
    tripulantes,
    criterios,
    catalogo_criterios,
    evidencias_existentes = [],
    observaciones_generales,
    responsable_nombre,
    kilometraje_actual,
    firma_conductor_url,
    nombre_firma_conductor = '',
    puede_firmar_conductor = false,
    firma_flota_url,
    nombre_firma_flota = '',
    puede_firmar_flota = false,
}: Props) {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const firmaConductorRef = useRef<FirmaPadHandle>(null);
    const firmaFlotaRef = useRef<FirmaPadHandle>(null);
    const [previews, setPreviews] = useState<{ url: string; name: string }[]>([]);
    const [evidenciaAEliminar, setEvidenciaAEliminar] = useState<EvidenciaAEliminar | null>(null);

    const { data, setData, post, put, transform, processing, errors, clearErrors } = useForm<FormData>({
        modulacion_id,
        modulacion_item_id,
        fecha,
        criterios: {
            s1_c1: criterios?.s1_c1 ?? { resultado: true, accion_correctiva: '' },
            s1_c2: criterios?.s1_c2 ?? { resultado: true, accion_correctiva: '' },
            s2_c1: criterios?.s2_c1 ?? { resultado: true, accion_correctiva: '' },
            s2_c2: criterios?.s2_c2 ?? { resultado: true, accion_correctiva: '' },
            s3_c1: criterios?.s3_c1 ?? { resultado: true, accion_correctiva: '' },
            s3_c2: criterios?.s3_c2 ?? { resultado: true, accion_correctiva: '' },
            s3_c3: criterios?.s3_c3 ?? { resultado: true, accion_correctiva: '' },
            s4_c1: criterios?.s4_c1 ?? { resultado: true, accion_correctiva: '' },
            s4_c2: criterios?.s4_c2 ?? { resultado: true, accion_correctiva: '' },
            s5_c1: criterios?.s5_c1 ?? { resultado: true, accion_correctiva: '' },
            s5_c2: criterios?.s5_c2 ?? { resultado: true, accion_correctiva: '' },
        },
        kilometraje_actual: kilometraje_actual == null ? '' : String(kilometraje_actual),
        observaciones_generales: observaciones_generales ?? '',
        evidencias: [],
        evidencias_eliminar: [],
        firma_conductor: null,
        firma_flota: null,
    });
    const evidenciasActivas = evidencias_existentes.filter((evidencia) => !data.evidencias_eliminar.includes(evidencia.path));
    const totalEvidencias = evidenciasActivas.length + (data.evidencias?.length ?? 0);

    // Puntaje en tiempo real
    const puntaje = Object.values(data.criterios).filter((criterio) => criterio.resultado).length;

    const cambiarResultado = (key: CriterioKey, resultado: boolean) => {
        setData('criterios', {
            ...data.criterios,
            [key]: {
                resultado,
                accion_correctiva: resultado ? '' : data.criterios[key].accion_correctiva,
            },
        });
        clearErrors();
    };

    const cambiarAccionCorrectiva = (key: CriterioKey, accion_correctiva: string) => {
        setData('criterios', {
            ...data.criterios,
            [key]: { ...data.criterios[key], accion_correctiva },
        });
        clearErrors();
    };

    const errorAccionCorrectiva = (key: CriterioKey) => Object.entries(errors).find(([field]) => field === `criterios.${key}.accion_correctiva`)?.[1];

    const handleFiles = (files: FileList | null) => {
        if (!files) return;

        const nuevos = Array.from(files).slice(0, Math.max(0, 5 - totalEvidencias));

        const nuevasPreviews = nuevos.map((f) => ({ url: URL.createObjectURL(f), name: f.name }));
        setPreviews((prev) => [...prev, ...nuevasPreviews]);
        setData('evidencias', [...(data.evidencias ?? []), ...nuevos]);
    };

    const eliminarEvidencia = (index: number) => {
        const nuevas = (data.evidencias ?? []).filter((_, i) => i !== index);
        const nuevasPrev = previews.filter((_, i) => i !== index);
        setData('evidencias', nuevas);
        setPreviews(nuevasPrev);
    };

    const eliminarEvidenciaExistente = (path: string) => {
        setData('evidencias_eliminar', [...data.evidencias_eliminar, path]);
    };

    const confirmarEliminacionEvidencia = () => {
        if (!evidenciaAEliminar) return;

        if (evidenciaAEliminar.tipo === 'guardada') {
            eliminarEvidenciaExistente(evidenciaAEliminar.path);
        } else {
            eliminarEvidencia(evidenciaAEliminar.index);
        }

        setEvidenciaAEliminar(null);
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        const [firmaConductor, firmaFlota] = await Promise.all([
            puede_firmar_conductor ? firmaConductorRef.current?.getFile() : null,
            puede_firmar_flota ? firmaFlotaRef.current?.getFile() : null,
        ]);
        transform((formData) => ({
            ...formData,
            firma_conductor: firmaConductor ?? formData.firma_conductor,
            firma_flota: firmaFlota ?? formData.firma_flota,
        }));
        const options = { forceFormData: true };

        if (inspeccion_id) {
            put(route('flota.inspecciones-5s.update', inspeccion_id), options);
        } else {
            post(route('flota.inspecciones-5s.store'), options);
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${inspeccion_id ? 'Editar' : 'Inspección'} 5S — ${placa}`} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                <Card className="page-title-card brand-green-gradient border-0 text-white">
                    <CardHeader className="p-0">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex items-center gap-3">
                                <button
                                    type="button"
                                    aria-label="Volver a inspecciones"
                                    onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha }))}
                                    className="flex h-8 w-8 items-center justify-center rounded-lg border border-white/35 text-white transition-colors hover:bg-white/10"
                                >
                                    <ChevronLeft className="h-4 w-4" />
                                </button>
                                <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl border border-white/25 bg-white/10 shadow-sm">
                                    <ClipboardCheck className="h-6 w-6 text-white" />
                                </div>
                                <div>
                                    <h1 className="text-xl font-semibold tracking-tight text-white">
                                        {inspeccion_id ? 'Editar inspección 5S' : 'Formulario de Inspección 5S'}
                                    </h1>
                                </div>
                            </div>
                            {inspeccion_id && (
                                <a
                                    href={route('flota.inspecciones-5s.exportar-excel', inspeccion_id)}
                                    className="brand-green-gradient inline-flex items-center justify-center gap-1.5 rounded-md border border-white/35 px-3 py-1.5 text-xs font-medium text-white transition hover:brightness-110"
                                >
                                    <FileSpreadsheet className="h-3.5 w-3.5" />
                                    Descargar Excel
                                </a>
                            )}
                        </div>
                    </CardHeader>
                    <CardContent className="mt-4 border-t border-white/30 p-0 pt-3">
                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-xs text-white/85">
                                <span className="inline-flex items-center gap-1.5">
                                    <CalendarDays className="h-4 w-4" />
                                    <span className="font-medium text-white">{formatFecha(fecha)}</span>
                                </span>
                                <span>
                                    Placa:{' '}
                                    <span className="font-mono font-semibold text-white">
                                        {placa}
                                        {placa_adicional ? ` + ${placa_adicional}` : ''}
                                    </span>
                                </span>
                                <span>
                                    Centro: <span className="font-semibold text-white">{centro}</span>
                                </span>
                            </div>
                            <div className="flex items-center justify-between gap-4 text-white sm:justify-end">
                                <div className="text-right">
                                    <p className="text-xs font-semibold">Puntaje 5S: {puntaje}/11</p>
                                    <p className="text-[11px] text-white/80">{Math.round((puntaje / 11) * 100)}% de cumplimiento</p>
                                </div>
                                <div className="flex gap-1" aria-label={`${puntaje} de 11 criterios cumplidos`}>
                                    {Array.from({ length: 11 }, (_, i) => i + 1).map((n) => (
                                        <div key={n} className={`h-1.5 w-1.5 rounded-full ${n <= puntaje ? 'bg-white' : 'bg-white/35'}`} />
                                    ))}
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <form onSubmit={handleSubmit} className="space-y-5">
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Información de la jornada</p>
                        </div>
                        <div className="grid gap-6 p-5 md:grid-cols-[1fr_16rem]">
                            <div className="grid content-start gap-2">
                                <div className="flex items-center gap-1.5">
                                    <Users className="text-muted-foreground h-3.5 w-3.5" />
                                    <p className="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase">Tripulación</p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {tripulantes.length > 0 ? (
                                        tripulantes.map((tripulante, index) => (
                                            <div
                                                key={`${tripulante.cedula}-${index}`}
                                                className="border-sidebar-border/60 bg-muted/40 flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs"
                                            >
                                                <span className="font-medium">{tripulante.nombres}</span>
                                                {tripulante.cargo && <span className="text-muted-foreground">· {tripulante.cargo}</span>}
                                            </div>
                                        ))
                                    ) : (
                                        <span className="text-muted-foreground text-sm">Sin tripulación registrada</span>
                                    )}
                                </div>
                            </div>
                            <div className="grid content-start gap-1.5">
                                <Label htmlFor="kilometraje_actual">Kilometraje actual (km)</Label>
                                <Input
                                    id="kilometraje_actual"
                                    type="number"
                                    min={0}
                                    step={1}
                                    required
                                    value={data.kilometraje_actual}
                                    onChange={(e) => {
                                        setData('kilometraje_actual', e.currentTarget.value);
                                        clearErrors('kilometraje_actual');
                                    }}
                                    aria-invalid={Boolean(errors.kilometraje_actual)}
                                />
                                {errors.kilometraje_actual && <p className="text-[11px] text-red-500">{errors.kilometraje_actual}</p>}
                            </div>
                        </div>
                    </div>

                    {/* Las 5S */}
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Criterios 5S</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">
                                Responda Sí si el criterio se cumple satisfactoriamente. Si responde No, escriba el hallazgo.
                            </p>
                        </div>
                        <div className="overflow-x-auto">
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
                                    {catalogo_criterios.map((s, index) => (
                                        <Item5S
                                            key={s.key}
                                            numero={index + 1}
                                            s={s}
                                            criterio={data.criterios[s.key]}
                                            errorAccion={errorAccionCorrectiva(s.key)}
                                            onChangeResultado={(resultado) => cambiarResultado(s.key, resultado)}
                                            onChangeAccion={(accion) => cambiarAccionCorrectiva(s.key, accion)}
                                        />
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    </div>

                    {/* Observaciones generales */}
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Observaciones generales</p>
                        </div>
                        <div className="p-5">
                            <Textarea
                                placeholder="Observaciones adicionales sobre el estado del vehículo, novedades de la jornada, etc."
                                value={data.observaciones_generales}
                                onChange={(e) => setData('observaciones_generales', e.target.value)}
                                className="min-h-[96px] resize-none text-sm"
                                maxLength={2000}
                            />
                            {errors.observaciones_generales && <p className="mt-1 text-[11px] text-red-500">{errors.observaciones_generales}</p>}
                        </div>
                    </div>

                    {/* Evidencias fotográficas */}
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Evidencias fotográficas</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">
                                Opcional. Máximo 5 fotos (JPG, PNG, WEBP · máx. 5 MB cada una). Para el Excel, las tres primeras se asignan por orden:
                                interior, exterior y zona de carga.
                            </p>
                        </div>
                        <div className="space-y-3 p-5">
                            {/* Previews */}
                            {totalEvidencias > 0 && (
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-5">
                                    {evidenciasActivas.map((evidencia, i) => (
                                        <div
                                            key={evidencia.path}
                                            className="group border-sidebar-border/70 relative aspect-square overflow-hidden rounded-lg border"
                                        >
                                            <img src={evidencia.url} alt={`Evidencia guardada ${i + 1}`} className="h-full w-full object-cover" />
                                            <span className="absolute right-1 bottom-1 rounded bg-black/70 px-1.5 py-0.5 text-[10px] text-white">
                                                Guardada
                                            </span>
                                            <button
                                                type="button"
                                                aria-label={`Eliminar evidencia guardada ${i + 1}`}
                                                onClick={() => setEvidenciaAEliminar({ tipo: 'guardada', path: evidencia.path })}
                                                className="absolute top-1 right-1 flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-white opacity-100 transition-opacity focus:opacity-100 sm:opacity-0 sm:group-hover:opacity-100"
                                            >
                                                <Trash2 className="h-3 w-3" />
                                            </button>
                                        </div>
                                    ))}
                                    {previews.map((p, i) => (
                                        <div
                                            key={`nueva-${i}`}
                                            className="group border-sidebar-border/70 relative aspect-square overflow-hidden rounded-lg border"
                                        >
                                            <img src={p.url} alt={p.name} className="h-full w-full object-cover" />
                                            <button
                                                type="button"
                                                aria-label={`Eliminar foto nueva ${i + 1}`}
                                                onClick={() => setEvidenciaAEliminar({ tipo: 'nueva', index: i })}
                                                className="absolute top-1 right-1 flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-white opacity-0 transition-opacity group-hover:opacity-100"
                                            >
                                                <Trash2 className="h-3 w-3" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {/* Botón de carga */}
                            {totalEvidencias < 5 && (
                                <>
                                    <input
                                        ref={fileInputRef}
                                        type="file"
                                        accept="image/jpeg,image/png,image/webp"
                                        multiple
                                        className="hidden"
                                        onChange={(e) => handleFiles(e.target.files)}
                                    />
                                    <button
                                        type="button"
                                        onClick={() => fileInputRef.current?.click()}
                                        className="border-sidebar-border/70 text-muted-foreground hover:border-primary/50 hover:text-primary dark:border-sidebar-border flex w-full items-center justify-center gap-2 rounded-lg border border-dashed py-6 text-sm transition-colors"
                                    >
                                        <Upload className="h-4 w-4" />
                                        Agregar foto{totalEvidencias > 0 ? ` (${totalEvidencias}/5)` : ''}
                                    </button>
                                </>
                            )}

                            {errors.evidencias && (
                                <p className="flex items-center gap-1 text-[11px] text-red-500">
                                    <AlertCircle className="h-3.5 w-3.5" />
                                    {errors.evidencias}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border rounded-xl border px-5 py-4 shadow-sm">
                        <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">Responsable del diligenciamiento</p>
                        <p className="text-foreground mt-1 text-sm font-semibold">{responsable_nombre}</p>
                    </div>

                    {/* Firmas */}
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border overflow-hidden rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Firmas</p>
                            <p className="text-muted-foreground mt-0.5 text-xs">La firma de revisión se completa posteriormente por Flota.</p>
                        </div>
                        <div className="grid gap-6 p-5 md:grid-cols-2">
                            <div className="grid content-start gap-3">
                                <Label>Firma del conductor</Label>
                                {firma_conductor_url ? (
                                    <img
                                        src={firma_conductor_url}
                                        alt="Firma del conductor"
                                        className="border-input h-[150px] w-full rounded-md border bg-white object-contain"
                                    />
                                ) : puede_firmar_conductor ? (
                                    <FirmaPad
                                        ref={firmaConductorRef}
                                        label=""
                                        fileName="firma-conductor.png"
                                        helpText="Firme aquí."
                                        canvasClassName="h-[150px] w-full"
                                    />
                                ) : (
                                    <div className="border-input bg-muted/30 text-muted-foreground flex h-[150px] items-center justify-center rounded-md border border-dashed text-sm">
                                        Sin firma registrada
                                    </div>
                                )}
                                <div className="grid gap-1.5">
                                    <Label htmlFor="nombre_firma_conductor">Nombre del conductor</Label>
                                    <Input id="nombre_firma_conductor" value={nombre_firma_conductor} readOnly />
                                </div>
                                {errors.firma_conductor && <p className="text-[11px] text-red-500">{errors.firma_conductor}</p>}
                            </div>
                            <div className="grid content-start gap-3">
                                <Label>Firma de revisado por Flota</Label>
                                {firma_flota_url ? (
                                    <img
                                        src={firma_flota_url}
                                        alt="Firma de revisión de Flota"
                                        className="border-input h-[150px] w-full rounded-md border bg-white object-contain"
                                    />
                                ) : puede_firmar_flota ? (
                                    <FirmaPad
                                        ref={firmaFlotaRef}
                                        label=""
                                        fileName="firma-revision-flota.png"
                                        helpText="Firme aquí para registrar la revisión."
                                        canvasClassName="h-[150px] w-full"
                                    />
                                ) : (
                                    <div className="border-input bg-muted/30 text-muted-foreground flex h-[150px] items-center justify-center rounded-md border border-dashed text-sm">
                                        Pendiente de revisión por Flota
                                    </div>
                                )}
                                <div className="grid gap-1.5">
                                    <Label htmlFor="nombre_firma_flota">Nombre del revisor de Flota</Label>
                                    <Input id="nombre_firma_flota" value={nombre_firma_flota} readOnly placeholder="Se asignará al firmar" />
                                </div>
                                {errors.firma_flota && <p className="text-[11px] text-red-500">{errors.firma_flota}</p>}
                            </div>
                        </div>
                    </div>

                    {/* Botones */}
                    <div className="flex flex-wrap items-center justify-end gap-3">
                        <Button type="button" variant="outline" onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha }))}>
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing} className="gap-2">
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            {inspeccion_id ? 'Actualizar inspección' : 'Guardar inspección'}
                        </Button>
                    </div>
                </form>

                <AlertDialog open={evidenciaAEliminar !== null} onOpenChange={(open) => !open && setEvidenciaAEliminar(null)}>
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
                                onClick={confirmarEliminacionEvidencia}
                                className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                            >
                                Eliminar fotografía
                            </AlertDialogAction>
                        </AlertDialogFooter>
                    </AlertDialogContent>
                </AlertDialog>
            </div>
        </AppLayout>
    );
}

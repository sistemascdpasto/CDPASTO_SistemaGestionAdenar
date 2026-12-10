import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, ChevronLeft, ClipboardCheck, LoaderCircle, Trash2, Truck, Upload, Users, XCircle } from 'lucide-react';
import { useRef, useState } from 'react';

// ─── Types ────────────────────────────────────────────────────────────────────

interface Tripulante {
    nombres: string;
    cedula: string;
    cargo: string;
}

type CriterioKey = 'seiri' | 'seiton' | 'seiso' | 'seiketsu' | 'shitsuke';

type CriterioData = {
    resultado: boolean;
    accion_correctiva: string;
};

interface Props {
    inspeccion_id?: number;
    modulacion_id: number;
    modulacion_item_id: number;
    placa: string;
    placa_adicional: string | null;
    centro: string;
    fecha: string;
    tripulantes: Tripulante[];
    criterios?: Record<CriterioKey, CriterioData>;
    observaciones_generales?: string;
    responsable_nombre: string;
}

type FormData = {
    modulacion_id: number;
    modulacion_item_id: number;
    fecha: string;
    criterios: Record<CriterioKey, CriterioData>;
    observaciones_generales: string;
    evidencias: File[];
};

// ─── Constantes ────────────────────────────────────────────────────────────────

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Inspección 5S', href: '/modules/flota/inspecciones-5s' },
    { title: 'Diligenciar', href: '#' },
];

const CINCO_S: {
    key: CriterioKey;
    label: string;
    descripcion: string;
}[] = [
    {
        key: 'seiri',
        label: 'Clasificar (Seiri)',
        descripcion: '¿El vehículo contiene únicamente los elementos necesarios para la jornada?',
    },
    {
        key: 'seiton',
        label: 'Ordenar (Seiton)',
        descripcion: '¿Cada elemento tiene un lugar definido y está en su lugar?',
    },
    {
        key: 'seiso',
        label: 'Limpiar (Seiso)',
        descripcion: '¿El vehículo se encuentra limpio por dentro y por fuera?',
    },
    {
        key: 'seiketsu',
        label: 'Estandarizar (Seiketsu)',
        descripcion: '¿Se mantienen los estándares de señalización, EPP y dotación requeridos?',
    },
    {
        key: 'shitsuke',
        label: 'Sostener (Shitsuke)',
        descripcion: '¿El colaborador conoce y aplica los estándares de forma autónoma?',
    },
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
    responsableNombre,
    errorAccion,
    onChangeResultado,
    onChangeAccion,
}: {
    numero: number;
    s: (typeof CINCO_S)[0];
    criterio: CriterioData;
    responsableNombre: string;
    errorAccion?: string;
    onChangeResultado: (resultado: boolean) => void;
    onChangeAccion: (accion: string) => void;
}) {
    return (
        <TableRow>
            <TableCell className="text-center tabular-nums">{numero}</TableCell>
            <TableCell className="font-semibold">{s.label}</TableCell>
            <TableCell className="text-muted-foreground min-w-72 text-sm">{s.descripcion}</TableCell>
            <TableCell>
                <div className="flex shrink-0 gap-1.5">
                    <button
                        type="button"
                        aria-pressed={criterio.resultado}
                        onClick={() => onChangeResultado(true)}
                        className={`flex h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium transition-colors ${
                            criterio.resultado
                                ? 'border-green-500 bg-green-500 text-white dark:border-green-600 dark:bg-green-600'
                                : 'border-input bg-background text-muted-foreground hover:border-green-400 hover:text-green-600'
                        }`}
                    >
                        <CheckCircle2 className="h-3.5 w-3.5" />
                        Sí
                    </button>
                    <button
                        type="button"
                        aria-pressed={!criterio.resultado}
                        onClick={() => onChangeResultado(false)}
                        className={`flex h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium transition-colors ${
                            !criterio.resultado
                                ? 'border-red-500 bg-red-500 text-white dark:border-red-600 dark:bg-red-600'
                                : 'border-input bg-background text-muted-foreground hover:border-red-400 hover:text-red-600'
                        }`}
                    >
                        <XCircle className="h-3.5 w-3.5" />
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
                ) : (
                    <span className="text-muted-foreground text-sm">No requiere acción</span>
                )}
                {errorAccion && <p className="mt-1 text-[11px] text-red-500">{errorAccion}</p>}
            </TableCell>
            <TableCell className="min-w-40 text-sm">{responsableNombre}</TableCell>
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
    observaciones_generales,
    responsable_nombre,
}: Props) {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [previews, setPreviews] = useState<{ url: string; name: string }[]>([]);

    const { data, setData, post, put, processing, errors } = useForm<FormData>({
        modulacion_id,
        modulacion_item_id,
        fecha,
        criterios: {
            seiri: criterios?.seiri ?? { resultado: true, accion_correctiva: '' },
            seiton: criterios?.seiton ?? { resultado: true, accion_correctiva: '' },
            seiso: criterios?.seiso ?? { resultado: true, accion_correctiva: '' },
            seiketsu: criterios?.seiketsu ?? { resultado: true, accion_correctiva: '' },
            shitsuke: criterios?.shitsuke ?? { resultado: true, accion_correctiva: '' },
        },
        observaciones_generales: observaciones_generales ?? '',
        evidencias: [],
    });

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
    };

    const cambiarAccionCorrectiva = (key: CriterioKey, accion_correctiva: string) => {
        setData('criterios', {
            ...data.criterios,
            [key]: { ...data.criterios[key], accion_correctiva },
        });
    };

    const errorAccionCorrectiva = (key: CriterioKey) => Object.entries(errors).find(([field]) => field === `criterios.${key}.accion_correctiva`)?.[1];

    const puntajeColor =
        puntaje >= 5 ? 'text-green-600 dark:text-green-400' : puntaje >= 3 ? 'text-amber-600 dark:text-amber-400' : 'text-red-600 dark:text-red-400';

    const handleFiles = (files: FileList | null) => {
        if (!files) return;

        const nuevos = Array.from(files).slice(0, 5 - (data.evidencias?.length ?? 0));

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

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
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
                {/* Encabezado */}
                <div className="flex flex-wrap items-center gap-3">
                    <button
                        onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha }))}
                        className="border-sidebar-border/70 text-muted-foreground hover:bg-muted hover:text-foreground flex h-8 w-8 items-center justify-center rounded-lg border transition-colors"
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <div>
                        <h1 className="text-foreground flex items-center gap-2 text-xl font-semibold">
                            <ClipboardCheck className="text-primary h-5 w-5" />
                            {inspeccion_id ? 'Editar inspección 5S' : 'Formulario de Inspección 5S'}
                        </h1>
                        <p className="text-muted-foreground text-sm">{formatFecha(fecha)}</p>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="space-y-5">
                    {/* Info del vehículo */}
                    <div className="border-sidebar-border/70 bg-card dark:border-sidebar-border rounded-xl border shadow-sm">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border border-b px-5 py-3.5">
                            <p className="text-foreground text-sm font-semibold">Vehículo</p>
                        </div>
                        <div className="flex flex-wrap items-center gap-4 px-5 py-4">
                            <div className="bg-muted flex h-10 w-10 items-center justify-center rounded-full">
                                <Truck className="text-muted-foreground h-5 w-5" />
                            </div>
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-mono text-lg font-semibold tracking-wide">{placa}</span>
                                    {placa_adicional && <span className="text-muted-foreground font-mono text-sm">+ {placa_adicional}</span>}
                                    <Badge variant="outline" className="px-1.5 text-[10px]">
                                        {centro}
                                    </Badge>
                                </div>
                                <p className="text-muted-foreground text-xs">Fecha de jornada: {formatFecha(fecha)}</p>
                            </div>

                            {/* Puntaje en vivo */}
                            <div className="ml-auto text-right">
                                <p className={`text-2xl font-bold ${puntajeColor}`}>{puntaje}/5</p>
                                <p className="text-muted-foreground text-xs">Puntaje actual</p>
                            </div>
                        </div>

                        {/* Tripulación */}
                        {tripulantes.length > 0 && (
                            <div className="border-sidebar-border/40 dark:border-sidebar-border/30 border-t px-5 py-3">
                                <div className="mb-2 flex items-center gap-1.5">
                                    <Users className="text-muted-foreground h-3.5 w-3.5" />
                                    <p className="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase">Tripulación</p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {tripulantes.map((t, i) => (
                                        <div
                                            key={i}
                                            className="border-sidebar-border/60 bg-muted/40 flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs"
                                        >
                                            <span className="font-medium">{t.nombres}</span>
                                            {t.cargo && <span className="text-muted-foreground">· {t.cargo}</span>}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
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
                                        <TableHead className="min-w-40">Responsable</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {CINCO_S.map((s, index) => (
                                        <Item5S
                                            key={s.key}
                                            numero={index + 1}
                                            s={s}
                                            criterio={data.criterios[s.key]}
                                            responsableNombre={responsable_nombre}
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
                            <p className="text-muted-foreground mt-0.5 text-xs">Opcional. Máximo 5 fotos (JPG, PNG, WEBP · máx. 5 MB cada una).</p>
                        </div>
                        <div className="space-y-3 p-5">
                            {/* Previews */}
                            {previews.length > 0 && (
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-5">
                                    {previews.map((p, i) => (
                                        <div
                                            key={i}
                                            className="group border-sidebar-border/70 relative aspect-square overflow-hidden rounded-lg border"
                                        >
                                            <img src={p.url} alt={p.name} className="h-full w-full object-cover" />
                                            <button
                                                type="button"
                                                onClick={() => eliminarEvidencia(i)}
                                                className="absolute top-1 right-1 flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-white opacity-0 transition-opacity group-hover:opacity-100"
                                            >
                                                <Trash2 className="h-3 w-3" />
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {/* Botón de carga */}
                            {(data.evidencias?.length ?? 0) < 5 && (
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
                                        Agregar foto{(data.evidencias?.length ?? 0) > 0 ? ` (${data.evidencias?.length}/5)` : ''}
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

                    {/* Resumen antes de guardar */}
                    <div
                        className={`rounded-xl border px-5 py-4 ${
                            puntaje === 5
                                ? 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-900/20'
                                : puntaje >= 3
                                  ? 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-900/20'
                                  : 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-900/20'
                        }`}
                    >
                        <div className="flex items-center justify-between">
                            <div>
                                <p className="text-foreground text-sm font-semibold">
                                    Puntaje 5S: {puntaje}/5 ({Math.round((puntaje / 5) * 100)}%)
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {puntaje === 5
                                        ? 'Excelente — todos los criterios se cumplen.'
                                        : puntaje >= 3
                                          ? 'Regular — hay criterios que mejorar.'
                                          : 'Crítico — se requiere acción inmediata.'}
                                </p>
                            </div>
                            <div className="flex gap-1.5">
                                {[1, 2, 3, 4, 5].map((n) => (
                                    <div
                                        key={n}
                                        className={`h-2.5 w-2.5 rounded-full ${
                                            n <= puntaje
                                                ? puntaje === 5
                                                    ? 'bg-green-500'
                                                    : puntaje >= 3
                                                      ? 'bg-amber-500'
                                                      : 'bg-red-500'
                                                : 'bg-muted'
                                        }`}
                                    />
                                ))}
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
            </div>
        </AppLayout>
    );
}

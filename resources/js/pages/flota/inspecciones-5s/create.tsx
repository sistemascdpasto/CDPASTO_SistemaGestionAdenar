import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    ChevronLeft,
    ClipboardCheck,
    LoaderCircle,
    Trash2,
    Truck,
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

interface Props {
    modulacion_id: number;
    modulacion_item_id: number;
    placa: string;
    placa_adicional: string | null;
    centro: string;
    fecha: string;
    tripulantes: Tripulante[];
}

type FormData = {
    modulacion_id: number;
    modulacion_item_id: number;
    fecha: string;
    seiri_ok: boolean;
    seiri_observacion: string;
    seiton_ok: boolean;
    seiton_observacion: string;
    seiso_ok: boolean;
    seiso_observacion: string;
    seiketsu_ok: boolean;
    seiketsu_observacion: string;
    shitsuke_ok: boolean;
    shitsuke_observacion: string;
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
    key: 'seiri' | 'seiton' | 'seiso' | 'seiketsu' | 'shitsuke';
    label: string;
    descripcion: string;
    color: string;
}[] = [
    {
        key: 'seiri',
        label: 'Clasificar (Seiri)',
        descripcion: '¿El vehículo contiene únicamente los elementos necesarios para la jornada?',
        color: 'blue',
    },
    {
        key: 'seiton',
        label: 'Ordenar (Seiton)',
        descripcion: '¿Cada elemento tiene un lugar definido y está en su lugar?',
        color: 'purple',
    },
    {
        key: 'seiso',
        label: 'Limpiar (Seiso)',
        descripcion: '¿El vehículo se encuentra limpio por dentro y por fuera?',
        color: 'green',
    },
    {
        key: 'seiketsu',
        label: 'Estandarizar (Seiketsu)',
        descripcion: '¿Se mantienen los estándares de señalización, EPP y dotación requeridos?',
        color: 'orange',
    },
    {
        key: 'shitsuke',
        label: 'Sostener (Shitsuke)',
        descripcion: '¿El colaborador conoce y aplica los estándares de forma autónoma?',
        color: 'rose',
    },
];

function formatFecha(fecha: string): string {
    const [y, m, d] = fecha.split('-');
    return `${d}/${m}/${y}`;
}

// ─── Componente ítem 5S ────────────────────────────────────────────────────────

function Item5S({
    s,
    ok,
    observacion,
    errorOk,
    errorObs,
    onChangeOk,
    onChangeObs,
}: {
    s: (typeof CINCO_S)[0];
    ok: boolean;
    observacion: string;
    errorOk?: string;
    errorObs?: string;
    onChangeOk: (val: boolean) => void;
    onChangeObs: (val: string) => void;
}) {
    const colorMap: Record<string, string> = {
        blue:   'border-blue-200   bg-blue-50   dark:border-blue-800   dark:bg-blue-900/20',
        purple: 'border-purple-200 bg-purple-50 dark:border-purple-800 dark:bg-purple-900/20',
        green:  'border-green-200  bg-green-50  dark:border-green-800  dark:bg-green-900/20',
        orange: 'border-orange-200 bg-orange-50 dark:border-orange-800 dark:bg-orange-900/20',
        rose:   'border-rose-200   bg-rose-50   dark:border-rose-800   dark:bg-rose-900/20',
    };

    return (
        <div className={`rounded-xl border p-5 ${colorMap[s.color]}`}>
            <div className="mb-3 flex items-start justify-between gap-3">
                <div>
                    <p className="text-sm font-semibold text-foreground">{s.label}</p>
                    <p className="mt-0.5 text-xs text-muted-foreground">{s.descripcion}</p>
                </div>

                {/* Toggle Sí / No */}
                <div className="flex shrink-0 gap-1.5">
                    <button
                        type="button"
                        onClick={() => onChangeOk(true)}
                        className={`flex h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium transition-colors ${
                            ok
                                ? 'border-green-500 bg-green-500 text-white dark:border-green-600 dark:bg-green-600'
                                : 'border-input bg-background text-muted-foreground hover:border-green-400 hover:text-green-600'
                        }`}
                    >
                        <CheckCircle2 className="h-3.5 w-3.5" />
                        Sí
                    </button>
                    <button
                        type="button"
                        onClick={() => onChangeOk(false)}
                        className={`flex h-9 items-center gap-1.5 rounded-lg border px-3 text-xs font-medium transition-colors ${
                            !ok
                                ? 'border-red-500 bg-red-500 text-white dark:border-red-600 dark:bg-red-600'
                                : 'border-input bg-background text-muted-foreground hover:border-red-400 hover:text-red-600'
                        }`}
                    >
                        <XCircle className="h-3.5 w-3.5" />
                        No
                    </button>
                </div>
            </div>

            {/* Observación (obligatoria si marcó No) */}
            {!ok && (
                <div className="mt-2">
                    <Textarea
                        placeholder="Describa el hallazgo o la condición encontrada…"
                        value={observacion}
                        onChange={(e) => onChangeObs(e.target.value)}
                        className="min-h-[72px] resize-none text-sm"
                        maxLength={500}
                    />
                    {errorObs && <p className="mt-1 text-[11px] text-red-500">{errorObs}</p>}
                </div>
            )}

            {errorOk && <p className="mt-1 text-[11px] text-red-500">{errorOk}</p>}
        </div>
    );
}

// ─── Página ────────────────────────────────────────────────────────────────────

export default function Inspeccion5sCreate({
    modulacion_id,
    modulacion_item_id,
    placa,
    placa_adicional,
    centro,
    fecha,
    tripulantes,
}: Props) {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [previews, setPreviews] = useState<{ url: string; name: string }[]>([]);

    const { data, setData, post, processing, errors } = useForm<FormData>({
        modulacion_id,
        modulacion_item_id,
        fecha,
        seiri_ok: true,
        seiri_observacion: '',
        seiton_ok: true,
        seiton_observacion: '',
        seiso_ok: true,
        seiso_observacion: '',
        seiketsu_ok: true,
        seiketsu_observacion: '',
        shitsuke_ok: true,
        shitsuke_observacion: '',
        observaciones_generales: '',
        evidencias: [],
    });

    // Puntaje en tiempo real
    const puntaje = [
        data.seiri_ok,
        data.seiton_ok,
        data.seiso_ok,
        data.seiketsu_ok,
        data.shitsuke_ok,
    ].filter(Boolean).length;

    const puntajeColor =
        puntaje >= 5
            ? 'text-green-600 dark:text-green-400'
            : puntaje >= 3
              ? 'text-amber-600 dark:text-amber-400'
              : 'text-red-600 dark:text-red-400';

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
        post(route('flota.inspecciones-5s.store'), {
            forceFormData: true,
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Inspección 5S — ${placa}`} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4 md:p-6">
                {/* Encabezado */}
                <div className="flex flex-wrap items-center gap-3">
                    <button
                        onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha }))}
                        className="flex h-8 w-8 items-center justify-center rounded-lg border border-sidebar-border/70 text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    >
                        <ChevronLeft className="h-4 w-4" />
                    </button>
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-semibold text-foreground">
                            <ClipboardCheck className="h-5 w-5 text-primary" />
                            Formulario de Inspección 5S
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {formatFecha(fecha)}
                        </p>
                    </div>
                </div>

                <form onSubmit={handleSubmit} className="space-y-5">
                    {/* Info del vehículo */}
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border">
                        <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                            <p className="text-sm font-semibold text-foreground">Vehículo</p>
                        </div>
                        <div className="flex flex-wrap items-center gap-4 px-5 py-4">
                            <div className="flex h-10 w-10 items-center justify-center rounded-full bg-muted">
                                <Truck className="h-5 w-5 text-muted-foreground" />
                            </div>
                            <div>
                                <div className="flex items-center gap-2">
                                    <span className="font-mono text-lg font-semibold tracking-wide">{placa}</span>
                                    {placa_adicional && (
                                        <span className="font-mono text-sm text-muted-foreground">+ {placa_adicional}</span>
                                    )}
                                    <Badge variant="outline" className="text-[10px] px-1.5">
                                        {centro}
                                    </Badge>
                                </div>
                                <p className="text-xs text-muted-foreground">Fecha de jornada: {formatFecha(fecha)}</p>
                            </div>

                            {/* Puntaje en vivo */}
                            <div className="ml-auto text-right">
                                <p className={`text-2xl font-bold ${puntajeColor}`}>{puntaje}/5</p>
                                <p className="text-xs text-muted-foreground">Puntaje actual</p>
                            </div>
                        </div>

                        {/* Tripulación */}
                        {tripulantes.length > 0 && (
                            <div className="border-t border-sidebar-border/40 px-5 py-3 dark:border-sidebar-border/30">
                                <div className="flex items-center gap-1.5 mb-2">
                                    <Users className="h-3.5 w-3.5 text-muted-foreground" />
                                    <p className="text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">
                                        Tripulación
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {tripulantes.map((t, i) => (
                                        <div key={i} className="flex items-center gap-1.5 rounded-full border border-sidebar-border/60 bg-muted/40 px-3 py-1 text-xs">
                                            <span className="font-medium">{t.nombres}</span>
                                            {t.cargo && (
                                                <span className="text-muted-foreground">· {t.cargo}</span>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Las 5S */}
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                        <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                            <p className="text-sm font-semibold text-foreground">Criterios 5S</p>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                Responda Sí si el criterio se cumple satisfactoriamente. Si responde No, escriba el hallazgo.
                            </p>
                        </div>
                        <div className="space-y-3 p-5">
                            {CINCO_S.map((s) => (
                                <Item5S
                                    key={s.key}
                                    s={s}
                                    ok={data[`${s.key}_ok`] as boolean}
                                    observacion={data[`${s.key}_observacion`] as string}
                                    errorOk={errors[`${s.key}_ok`]}
                                    errorObs={errors[`${s.key}_observacion`]}
                                    onChangeOk={(val) => setData(`${s.key}_ok`, val)}
                                    onChangeObs={(val) => setData(`${s.key}_observacion`, val)}
                                />
                            ))}
                        </div>
                    </div>

                    {/* Observaciones generales */}
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                        <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                            <p className="text-sm font-semibold text-foreground">Observaciones generales</p>
                        </div>
                        <div className="p-5">
                            <Textarea
                                placeholder="Observaciones adicionales sobre el estado del vehículo, novedades de la jornada, etc."
                                value={data.observaciones_generales}
                                onChange={(e) => setData('observaciones_generales', e.target.value)}
                                className="min-h-[96px] resize-none text-sm"
                                maxLength={2000}
                            />
                            {errors.observaciones_generales && (
                                <p className="mt-1 text-[11px] text-red-500">{errors.observaciones_generales}</p>
                            )}
                        </div>
                    </div>

                    {/* Evidencias fotográficas */}
                    <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden">
                        <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                            <p className="text-sm font-semibold text-foreground">Evidencias fotográficas</p>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                Opcional. Máximo 5 fotos (JPG, PNG, WEBP · máx. 5 MB cada una).
                            </p>
                        </div>
                        <div className="p-5 space-y-3">
                            {/* Previews */}
                            {previews.length > 0 && (
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 md:grid-cols-5">
                                    {previews.map((p, i) => (
                                        <div key={i} className="group relative aspect-square overflow-hidden rounded-lg border border-sidebar-border/70">
                                            <img
                                                src={p.url}
                                                alt={p.name}
                                                className="h-full w-full object-cover"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => eliminarEvidencia(i)}
                                                className="absolute right-1 top-1 flex h-6 w-6 items-center justify-center rounded-full bg-red-500 text-white opacity-0 transition-opacity group-hover:opacity-100"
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
                                        className="flex w-full items-center justify-center gap-2 rounded-lg border border-dashed border-sidebar-border/70 py-6 text-sm text-muted-foreground transition-colors hover:border-primary/50 hover:text-primary dark:border-sidebar-border"
                                    >
                                        <Upload className="h-4 w-4" />
                                        Agregar foto{(data.evidencias?.length ?? 0) > 0 ? ` (${data.evidencias?.length}/5)` : ''}
                                    </button>
                                </>
                            )}

                            {errors.evidencias && (
                                <p className="text-[11px] text-red-500 flex items-center gap-1">
                                    <AlertCircle className="h-3.5 w-3.5" />
                                    {errors.evidencias}
                                </p>
                            )}
                        </div>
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
                                <p className="text-sm font-semibold text-foreground">
                                    Puntaje 5S: {puntaje}/5 ({Math.round((puntaje / 5) * 100)}%)
                                </p>
                                <p className="text-xs text-muted-foreground">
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
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => router.visit(route('flota.inspecciones-5s.index', { fecha }))}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing} className="gap-2">
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            Guardar inspección
                        </Button>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}

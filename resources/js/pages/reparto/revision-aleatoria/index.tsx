import { EvidenciaUploader, type PickedFile } from '@/components/evidencia-uploader';
import { ImageLightbox } from '@/components/image-lightbox';
import InputError from '@/components/input-error';
import { Ruleta } from '@/components/reparto/ruleta';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarDays,
    CheckCircle2,
    ChevronRight,
    ClipboardList,
    History,
    LoaderCircle,
    Plus,
    Settings,
    Sparkles,
    Truck,
    User,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { ProductoSearchSelect, type ProductoOption } from './producto-search-select';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Reparto', href: '/modules/reparto' },
    { title: 'Revisión Aleatoria', href: '/modules/reparto/revision-aleatoria' },
];

interface RuletaOption {
    id: number;
    placa?: string;
    nombre?: string;
}

interface Causal {
    id: number;
    nombre: string;
    requiere_especificacion: boolean;
}

interface NovedadDetalle {
    id: number;
    sku: string | null;
    producto: string;
    cantidad_revisada: number | null;
    cantidad_revisada_unidad: string | null;
    cantidad_novedad: number;
    causal: string | null;
    causal_especificacion: string | null;
    observacion: string | null;
    evidencias: { id: number; url: string }[];
}

interface RevisionHoy {
    id: number;
    numero_del_dia: number;
    fecha: string;
    fecha_formateada: string;
    vehiculo: { id: number; placa: string } | null;
    vehiculo_seleccionado_en: string | null;
    responsable: { id: number; nombre: string } | null;
    responsable_seleccionado_en: string | null;
    resultado: 'sin_novedades' | 'con_novedades' | null;
    finalizada_en: string | null;
    usuario: string | null;
    total_novedades: number;
    novedades: NovedadDetalle[];
}

interface NovedadFormState {
    sku: string;
    producto: string;
    modo_producto: 'catalogo' | 'otro';
    cantidad_revisada: string;
    cantidad_revisada_unidad: string;
    cantidad_novedad: string;
    causal_id: string;
    causal_especificacion: string;
    observacion: string;
    evidenciasPicked: PickedFile[];
    [key: string]: string | PickedFile[];
}

interface FinalizarForm {
    resultado: 'sin_novedades' | 'con_novedades' | '';
    novedades: NovedadFormState[];
    [key: string]: string | NovedadFormState[];
}

function novedadVacia(): NovedadFormState {
    return {
        sku: '',
        producto: '',
        modo_producto: 'catalogo',
        cantidad_revisada: '',
        cantidad_revisada_unidad: '',
        cantidad_novedad: '',
        causal_id: '',
        causal_especificacion: '',
        observacion: '',
        evidenciasPicked: [],
    };
}

export default function RevisionAleatoriaIndex({
    revision,
    revisionesHoy,
    limiteDiario,
    vehiculosActivos,
    responsablesActivos,
    causales,
}: {
    revision: RevisionHoy | null;
    revisionesHoy: RevisionHoy[];
    limiteDiario: number;
    vehiculosActivos: RuletaOption[];
    responsablesActivos: RuletaOption[];
    causales: Causal[];
}) {
    const { auth } = usePage<SharedData>().props;
    const [girandoVehiculo, setGirandoVehiculo] = useState(false);
    const [girandoResponsable, setGirandoResponsable] = useState(false);
    const [cargandoVehiculo, setCargandoVehiculo] = useState(false);
    const [cargandoResponsable, setCargandoResponsable] = useState(false);
    const [mostrarFormularioSku, setMostrarFormularioSku] = useState(false);
    const [imagenAmpliada, setImagenAmpliada] = useState<string | null>(null);

    const form = useForm<FinalizarForm>({
        resultado: '',
        novedades: [novedadVacia()],
    });

    // La página no se desmonta entre una revisión y la siguiente del mismo
    // día (Inertia solo actualiza las props), así que sin esto el formulario
    // de novedades —incluidas las fotos ya elegidas— seguiría arrastrando
    // los datos de la revisión anterior al abrir la 2ª o 3ª del día.
    const idRevisionAnterior = useRef(revision?.id);
    useEffect(() => {
        if (revision?.id !== idRevisionAnterior.current) {
            idRevisionAnterior.current = revision?.id;
            setMostrarFormularioSku(false);
            form.setData({ resultado: '', novedades: [novedadVacia()] });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [revision?.id]);

    const vehiculoItems = vehiculosActivos.map((v) => ({ id: v.id, label: v.placa ?? '' }));
    const responsableItems = responsablesActivos.map((r) => ({ id: r.id, label: r.nombre ?? '' }));

    const sortearVehiculo = () => {
        setCargandoVehiculo(true);
        router.post(
            route('reparto.revision-aleatoria.seleccionar-vehiculo'),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setGirandoVehiculo(true),
                onFinish: () => setCargandoVehiculo(false),
            },
        );
    };

    const sortearResponsable = () => {
        setCargandoResponsable(true);
        router.post(
            route('reparto.revision-aleatoria.seleccionar-responsable'),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setGirandoResponsable(true),
                onFinish: () => setCargandoResponsable(false),
            },
        );
    };

    const agregarNovedad = () => form.setData('novedades', [...form.data.novedades, novedadVacia()]);
    const quitarNovedad = (index: number) => form.setData('novedades', form.data.novedades.filter((_, i) => i !== index));
    const actualizarNovedad = (index: number, campo: keyof NovedadFormState, valor: string | PickedFile[]) => {
        const copia = [...form.data.novedades];
        copia[index] = { ...copia[index], [campo]: valor };
        form.setData('novedades', copia);
    };
    const seleccionarProducto = (index: number, producto: ProductoOption) => {
        const copia = [...form.data.novedades];
        copia[index] = { ...copia[index], sku: producto.sku, producto: producto.descripcion };
        form.setData('novedades', copia);
    };

    const finalizarSinNovedades = () => {
        form.transform(() => ({ resultado: 'sin_novedades', novedades: [] }));
        form.post(route('reparto.revision-aleatoria.finalizar'), { preserveScroll: true });
    };

    const enviarConNovedades: React.FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            resultado: 'con_novedades',
            novedades: data.novedades.map((n) => ({
                sku: n.sku || null,
                producto: n.producto,
                modo_producto: n.modo_producto,
                cantidad_revisada: n.cantidad_revisada || null,
                cantidad_revisada_unidad: n.cantidad_revisada_unidad || null,
                cantidad_novedad: n.cantidad_novedad,
                causal_id: n.causal_id,
                causal_especificacion: n.causal_especificacion || null,
                observacion: n.observacion || null,
                evidencias: n.evidenciasPicked.map((p) => p.file),
            })),
        }));
        form.post(route('reparto.revision-aleatoria.finalizar'), { preserveScroll: true, forceFormData: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Revisión Aleatoria" />
            <div className="flex flex-col gap-5 px-4 pb-10 sm:px-6">
                <div className="flex flex-wrap items-start justify-between gap-3 shared-card page-title-card px-8 py-6">
                    <div>
                        <h1 className="text-2xl font-bold text-foreground sm:text-3xl">Revisión Aleatoria Diaria</h1>
                        <p className="mt-0.5 flex items-center gap-1.5 text-sm text-muted-foreground">
                            <CalendarDays className="size-4" />{' '}
                            {revision?.fecha_formateada ?? revisionesHoy[0]?.fecha_formateada ?? new Date().toLocaleDateString('es-CO')}
                            <span className="font-semibold text-foreground">
                                · {revisionesHoy.length} de {limiteDiario} revisiones de hoy
                            </span>
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <Link href={route('reparto.revision-aleatoria.historial')}>
                                <History className="size-4" /> Historial
                            </Link>
                        </Button>
                        <Button variant="outline" size="sm" asChild className="gap-1.5">
                            <Link href={route('reparto.revision-aleatoria.indicadores')}>
                                <ClipboardList className="size-4" /> Indicadores
                            </Link>
                        </Button>
                        {auth.isAdmin && (
                            <Button variant="outline" size="sm" asChild className="gap-1.5">
                                <Link href={route('reparto.revision-responsables.index')}>
                                    <Settings className="size-4" /> Configurar
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>

                {/* Revisiones de hoy ya finalizadas: vista de solo lectura */}
                {revisionesHoy
                    .filter((r) => r.finalizada_en)
                    .map((revisionFinalizada) => (
                        <div key={revisionFinalizada.id} className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border shared-card">
                            <div
                                className={`flex items-center gap-2 rounded-t-xl px-5 py-3 ${
                                    revisionFinalizada.resultado === 'con_novedades'
                                        ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300'
                                        : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300'
                                }`}
                            >
                                {revisionFinalizada.resultado === 'con_novedades' ? (
                                    <AlertTriangle className="size-5" />
                                ) : (
                                    <CheckCircle2 className="size-5" />
                                )}
                                <p className="text-sm font-bold">
                                    Revisión {revisionFinalizada.numero_del_dia} de {limiteDiario} —{' '}
                                    {revisionFinalizada.resultado === 'con_novedades'
                                        ? `finalizada, ${revisionFinalizada.total_novedades} novedad(es) encontrada(s)`
                                        : 'finalizada sin novedades'}
                                </p>
                            </div>
                            <div className="grid gap-3 p-5 sm:grid-cols-2 lg:grid-cols-4">
                                <ResumenDato label="Vehículo" valor={revisionFinalizada.vehiculo?.placa ?? '—'} icon={Truck} />
                                <ResumenDato label="Responsable" valor={revisionFinalizada.responsable?.nombre ?? '—'} icon={User} />
                                <ResumenDato label="Hora finalización" valor={revisionFinalizada.finalizada_en ?? '—'} icon={CalendarDays} />
                                <ResumenDato label="Registrado por" valor={revisionFinalizada.usuario ?? '—'} icon={User} />
                            </div>
                            {revisionFinalizada.novedades.length > 0 && (
                                <div className="space-y-3 border-t border-sidebar-border/70 p-5 dark:border-sidebar-border">
                                    {revisionFinalizada.novedades.map((n, i) => (
                                        <div key={n.id} className="rounded-lg border border-sidebar-border/70 p-3 dark:border-sidebar-border">
                                            <p className="text-xs font-bold text-foreground">
                                                Novedad {i + 1} — {n.producto} {n.sku && <span className="text-muted-foreground">({n.sku})</span>}
                                            </p>
                                            <p className="mt-1 text-xs text-muted-foreground">
                                                Cantidad con novedad en unidades: <strong className="text-foreground">{n.cantidad_novedad}</strong>{' '}
                                                · Causal: <strong className="text-foreground">{n.causal}</strong>
                                                {n.causal_especificacion && ` — ${n.causal_especificacion}`}
                                            </p>
                                            {n.observacion && <p className="mt-1 text-xs text-muted-foreground italic">"{n.observacion}"</p>}
                                            {n.evidencias.length > 0 && (
                                                <div className="mt-2 flex flex-wrap gap-2">
                                                    {n.evidencias.map((e) => (
                                                        <button key={e.id} type="button" onClick={() => setImagenAmpliada(e.url)}>
                                                            <img src={e.url} className="h-16 w-16 rounded-md border border-border object-cover" />
                                                        </button>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    ))}

                {/* Ya se completaron todas las revisiones del día */}
                {!revision && revisionesHoy.length >= limiteDiario && (
                    <div className="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/20 dark:text-emerald-300">
                        <CheckCircle2 className="size-5" />
                        <p className="text-sm font-bold">Ya se completaron las {limiteDiario} revisiones aleatorias de hoy.</p>
                    </div>
                )}

                {/* Flujo en progreso o por iniciar, mientras no se llegue al límite diario */}
                {(revision || revisionesHoy.length < limiteDiario) && (
                    <div className="flex flex-col gap-5">
                        {/* Paso 1: vehículo */}
                        <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                            <p className="mb-3 flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                <Truck className="size-4" /> 1. Selección del vehículo
                            </p>
                            <Ruleta
                                items={vehiculoItems}
                                resultadoId={revision?.vehiculo?.id ?? null}
                                girando={girandoVehiculo}
                                onTerminarGiro={() => setGirandoVehiculo(false)}
                            />
                            <div className="mt-3 flex items-center justify-between">
                                {revision?.vehiculo && !girandoVehiculo ? (
                                    <p className="flex items-center gap-1.5 text-sm font-bold text-emerald-700 dark:text-emerald-400">
                                        <CheckCircle2 className="size-4" /> Vehículo seleccionado: {revision.vehiculo.placa}
                                    </p>
                                ) : (
                                    <span />
                                )}
                                {!revision?.vehiculo && (
                                    <Button onClick={sortearVehiculo} disabled={cargandoVehiculo || vehiculoItems.length === 0} className="gap-1.5">
                                        {cargandoVehiculo ? <LoaderCircle className="size-4 animate-spin" /> : <Sparkles className="size-4" />}
                                        Seleccionar vehículo
                                    </Button>
                                )}
                            </div>
                        </div>

                        {/* Paso 2: responsable */}
                        {revision?.vehiculo && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                                <p className="mb-3 flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                    <User className="size-4" /> 2. Selección del responsable
                                </p>
                                <Ruleta
                                    items={responsableItems}
                                    resultadoId={revision.responsable?.id ?? null}
                                    girando={girandoResponsable}
                                    onTerminarGiro={() => setGirandoResponsable(false)}
                                    colorFlecha="#0369a1"
                                />
                                <div className="mt-3 flex items-center justify-between">
                                    {revision.responsable && !girandoResponsable ? (
                                        <p className="flex items-center gap-1.5 text-sm font-bold text-sky-700 dark:text-sky-400">
                                            <CheckCircle2 className="size-4" /> Responsable seleccionado: {revision.responsable.nombre}
                                        </p>
                                    ) : (
                                        <span />
                                    )}
                                    {!revision.responsable && (
                                        <Button
                                            onClick={sortearResponsable}
                                            disabled={cargandoResponsable || responsableItems.length === 0}
                                            className="gap-1.5 bg-sky-700 hover:bg-sky-800"
                                        >
                                            {cargandoResponsable ? <LoaderCircle className="size-4 animate-spin" /> : <Sparkles className="size-4" />}
                                            Seleccionar responsable
                                        </Button>
                                    )}
                                </div>
                            </div>
                        )}

                        {/* Paso 3: resumen + iniciar SKU */}
                        {revision?.vehiculo && revision.responsable && !girandoVehiculo && !girandoResponsable && !mostrarFormularioSku && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                                <p className="mb-3 flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                    <ClipboardList className="size-4" /> Revisión diaria
                                </p>
                                <div className="grid gap-2 text-sm sm:grid-cols-2">
                                    <p>
                                        <span className="text-muted-foreground">Fecha:</span> <strong>{revision.fecha_formateada}</strong>
                                    </p>
                                    <p>
                                        <span className="text-muted-foreground">Hora:</span> <strong>{revision.responsable_seleccionado_en}</strong>
                                    </p>
                                    <p>
                                        <span className="text-muted-foreground">Placa:</span> <strong>{revision.vehiculo.placa}</strong>
                                    </p>
                                    <p>
                                        <span className="text-muted-foreground">Responsable:</span> <strong>{revision.responsable.nombre}</strong>
                                    </p>
                                </div>
                                <Button onClick={() => setMostrarFormularioSku(true)} className="mt-4 gap-1.5">
                                    <ChevronRight className="size-4" /> Iniciar revisión SKU
                                </Button>
                            </div>
                        )}

                        {/* Paso 4: formulario SKU */}
                        {revision?.vehiculo && revision.responsable && mostrarFormularioSku && (
                            <div className="rounded-xl border border-sidebar-border/70 bg-card p-5 shadow-sm dark:border-sidebar-border shared-card">
                                <p className="mb-4 flex items-center gap-1.5 text-sm font-semibold text-foreground">
                                    <ClipboardList className="size-4" /> Revisión SKU — {revision.vehiculo.placa} (revisión {revision.numero_del_dia}{' '}
                                    de {limiteDiario})
                                </p>

                                <div className="mb-5">
                                    <Label className="mb-2 block text-xs font-semibold text-muted-foreground">¿Se encontraron novedades?</Label>
                                    <div className="flex flex-col gap-2 sm:flex-row">
                                        <button
                                            type="button"
                                            onClick={() => form.setData('resultado', 'sin_novedades')}
                                            className={`flex flex-1 items-center gap-2 rounded-lg border p-3 text-left transition-colors ${
                                                form.data.resultado === 'sin_novedades'
                                                    ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950/20'
                                                    : 'border-sidebar-border/70 dark:border-sidebar-border'
                                            }`}
                                        >
                                            <CheckCircle2 className="size-4 text-emerald-600" /> No hay novedades
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => form.setData('resultado', 'con_novedades')}
                                            className={`flex flex-1 items-center gap-2 rounded-lg border p-3 text-left transition-colors ${
                                                form.data.resultado === 'con_novedades'
                                                    ? 'border-amber-500 bg-amber-50 dark:bg-amber-950/20'
                                                    : 'border-sidebar-border/70 dark:border-sidebar-border'
                                            }`}
                                        >
                                            <AlertTriangle className="size-4 text-amber-600" /> Sí, hay novedades
                                        </button>
                                    </div>
                                </div>

                                {form.data.resultado === 'sin_novedades' && (
                                    <Button onClick={finalizarSinNovedades} disabled={form.processing} className="gap-1.5 bg-emerald-700 hover:bg-emerald-800">
                                        {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                                        Finalizar sin novedades
                                    </Button>
                                )}

                                {form.data.resultado === 'con_novedades' && (
                                    <form onSubmit={enviarConNovedades} className="space-y-4">
                                        {form.data.novedades.map((novedad, index) => (
                                            <NovedadFields
                                                key={index}
                                                index={index}
                                                novedad={novedad}
                                                causales={causales}
                                                onChange={actualizarNovedad}
                                                onSelectProducto={(producto) => seleccionarProducto(index, producto)}
                                                onSelectOtro={() => {
                                                    const copia = [...form.data.novedades];
                                                    copia[index] = { ...copia[index], modo_producto: 'otro', sku: '', producto: '' };
                                                    form.setData('novedades', copia);
                                                }}
                                                onBuscarEnCatalogo={() => {
                                                    const copia = [...form.data.novedades];
                                                    copia[index] = { ...copia[index], modo_producto: 'catalogo', sku: '', producto: '' };
                                                    form.setData('novedades', copia);
                                                }}
                                                onRemove={() => quitarNovedad(index)}
                                                puedeQuitar={form.data.novedades.length > 1}
                                                errors={form.errors}
                                            />
                                        ))}
                                        <Button type="button" variant="outline" onClick={agregarNovedad} className="gap-1.5">
                                            <Plus className="size-4" /> Agregar novedad
                                        </Button>
                                        <div>
                                            <Button type="submit" disabled={form.processing} className="gap-1.5 bg-amber-700 hover:bg-amber-800">
                                                {form.processing && <LoaderCircle className="size-4 animate-spin" />}
                                                Finalizar y guardar revisión
                                            </Button>
                                        </div>
                                    </form>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </div>
            <ImageLightbox src={imagenAmpliada} onClose={() => setImagenAmpliada(null)} />
        </AppLayout>
    );
}

function ResumenDato({ label, valor, icon: Icon }: { label: string; valor: string; icon: React.ElementType }) {
    return (
        <div className="rounded-lg border border-sidebar-border/70 bg-muted/30 p-3 dark:border-sidebar-border">
            <p className="flex items-center gap-1.5 text-[10px] font-semibold text-muted-foreground">
                <Icon className="size-3" /> {label}
            </p>
            <p className="mt-0.5 text-sm font-bold text-foreground">{valor}</p>
        </div>
    );
}

function NovedadFields({
    index,
    novedad,
    causales,
    onChange,
    onSelectProducto,
    onSelectOtro,
    onBuscarEnCatalogo,
    onRemove,
    puedeQuitar,
    errors,
}: {
    index: number;
    novedad: NovedadFormState;
    causales: Causal[];
    onChange: (index: number, campo: keyof NovedadFormState, valor: string | PickedFile[]) => void;
    onSelectProducto: (producto: ProductoOption) => void;
    onSelectOtro: () => void;
    onBuscarEnCatalogo: () => void;
    onRemove: () => void;
    puedeQuitar: boolean;
    errors: Partial<Record<string, string>>;
}) {
    const causalSeleccionada = causales.find((c) => String(c.id) === novedad.causal_id);

    return (
        <div className="rounded-lg border border-sidebar-border/70 p-4 dark:border-sidebar-border">
            <div className="mb-3 flex items-center justify-between">
                <p className="text-xs font-bold text-foreground">Novedad {index + 1}</p>
                {puedeQuitar && (
                    <Button type="button" variant="ghost" size="icon" className="size-6" onClick={onRemove}>
                        <X className="size-4" />
                    </Button>
                )}
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                {novedad.modo_producto === 'otro' ? (
                    <>
                        <div className="sm:col-span-2 flex items-center justify-between">
                            <p className="text-xs font-semibold text-foreground">Otro producto</p>
                            <Button type="button" variant="ghost" size="sm" onClick={onBuscarEnCatalogo}>
                                Buscar en catálogo
                            </Button>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor={`novedad-${index}-producto-otro`} className="text-xs">
                                Nombre del producto
                            </Label>
                            <Input
                                id={`novedad-${index}-producto-otro`}
                                value={novedad.producto}
                                maxLength={255}
                                onChange={(e) => onChange(index, 'producto', e.target.value)}
                                placeholder="Escribe el nombre del producto"
                                required
                            />
                            <InputError message={errors[`novedades.${index}.producto`]} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor={`novedad-${index}-sku-otro`} className="text-xs">
                                Código / SKU
                            </Label>
                            <Input
                                id={`novedad-${index}-sku-otro`}
                                value={novedad.sku}
                                maxLength={100}
                                onChange={(e) => onChange(index, 'sku', e.target.value)}
                                placeholder="Escribe el código del producto"
                                required
                            />
                            <InputError message={errors[`novedades.${index}.sku`]} />
                        </div>
                    </>
                ) : (
                    <div className="sm:col-span-2">
                        <ProductoSearchSelect
                            id={`novedad-${index}-producto`}
                            label="Producto"
                            valor={novedad.producto}
                            skuActual={novedad.sku}
                            onChange={(valor) => onChange(index, 'producto', valor)}
                            onSelect={onSelectProducto}
                            onSelectOtro={onSelectOtro}
                            error={errors[`novedades.${index}.producto`]}
                        />
                    </div>
                )}
                <div className="grid gap-1.5">
                    <Label className="text-xs">Cantidad revisada</Label>
                    <div className="flex gap-2">
                        <Input
                            type="number"
                            min={0}
                            className="flex-1"
                            value={novedad.cantidad_revisada}
                            onChange={(e) => onChange(index, 'cantidad_revisada', e.target.value)}
                            placeholder="Opcional"
                        />
                        <Select
                            value={novedad.cantidad_revisada_unidad}
                            onValueChange={(v) => onChange(index, 'cantidad_revisada_unidad', v)}
                        >
                            <SelectTrigger className="w-36">
                                <SelectValue placeholder="Unidad" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="caja_30">Caja x30</SelectItem>
                                <SelectItem value="sixpack">Sixpack</SelectItem>
                                <SelectItem value="paca_24">Paca x24</SelectItem>
                                <SelectItem value="unidades">Unidades</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <InputError message={errors[`novedades.${index}.cantidad_revisada_unidad`]} />
                </div>
                <div className="grid gap-1.5">
                    <Label className="text-xs">Cantidad con novedad en unidades</Label>
                    <Input
                        type="number"
                        min={1}
                        value={novedad.cantidad_novedad}
                        onChange={(e) => onChange(index, 'cantidad_novedad', e.target.value)}
                        required
                    />
                </div>
                <div className="grid gap-1.5 sm:col-span-2">
                    <Label className="text-xs">Causal</Label>
                    <Select value={novedad.causal_id} onValueChange={(v) => onChange(index, 'causal_id', v)}>
                        <SelectTrigger>
                            <SelectValue placeholder="Selecciona la causal" />
                        </SelectTrigger>
                        <SelectContent>
                            {causales.map((c) => (
                                <SelectItem key={c.id} value={String(c.id)}>
                                    {c.nombre}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                {causalSeleccionada?.requiere_especificacion && (
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label className="text-xs">Especifica el motivo</Label>
                        <Input
                            value={novedad.causal_especificacion}
                            onChange={(e) => onChange(index, 'causal_especificacion', e.target.value)}
                            required
                        />
                    </div>
                )}
                <div className="grid gap-1.5 sm:col-span-2">
                    <Label className="text-xs">Observación (opcional)</Label>
                    <Textarea
                        value={novedad.observacion}
                        onChange={(e) => onChange(index, 'observacion', e.target.value)}
                        className="min-h-16"
                    />
                </div>
                <div className="sm:col-span-2">
                    <EvidenciaUploader
                        files={novedad.evidenciasPicked}
                        onChange={(files) => onChange(index, 'evidenciasPicked', files)}
                        error={errors[`novedades.${index}.evidencias`]}
                    />
                </div>
            </div>
        </div>
    );
}

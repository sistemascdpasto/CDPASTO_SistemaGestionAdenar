import { EvidenciaUploader, type PickedFile } from '@/components/evidencia-uploader';
import { ImageLightbox } from '@/components/image-lightbox';
import { type FirmaPadHandle } from '@/components/firma-pad';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronDown, ChevronUp, LoaderCircle } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import NovedadesEditor, { type CampoNovedadBooleano, type CampoNovedadTexto, type NovedadLocal } from './components/NovedadesEditor';
import SeccionFirmas from './components/SeccionFirmas';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Actas de Taller', href: '/modules/flota/actas-taller' },
    { title: 'Nueva Acta', href: '/modules/flota/actas-taller/create' },
];

type Centro = 'UD' | 'UC';

interface ColaboradorOption {
    id: number;
    nombre_completo: string;
    cargo: string;
    cedula: string;
    celular: string;
}

interface VehiculoOption {
    id: number;
    placa: string;
}

interface Props {
    vehiculos: VehiculoOption[];
    centro: Centro;
    numero_acta: string;
    fecha_actual: string;
    hora_actual: string;
    usuario_nombre: string;
    usuario_identificacion: string;
    usuario_cargo: string;
    usuario_telefono: string;
    colaboradores: ColaboradorOption[];
    colaborador_actual_id: number | null;
}

function novedadVacia(): NovedadLocal {
    return {
        titulo: '', descripcion: '', categoria: '', prioridad: 'media',
        lugar_intervencion: 'Taller Interno', sistemas_requieren_intervencion: '',
        estado: 'pendiente', responsable: '',
        fecha_reporte: new Date().toISOString().split('T')[0],
        fecha_solucion: '', observacion_solucion: '',
        sustitucion_componentes: null, sustitucion_componentes_detalle: '',
        ajustes_calibraciones: null, ajustes_calibraciones_detalle: '',
        prueba_funcionamiento: null, prueba_funcionamiento_detalle: '',
        evidencias: [], evidenciasGuardadas: [],
    };
}

// ─── Helpers locales ──────────────────────────────────────────────────────────

function Campo({ label, required, error, children, className }: {
    label: string; required?: boolean; error?: string; children: React.ReactNode; className?: string;
}) {
    return (
        <div className={`grid gap-1.5${className ? ` ${className}` : ''}`}>
            <Label className="text-xs font-medium text-foreground">
                {label}{required && <span className="ml-0.5 text-red-500">*</span>}
            </Label>
            {children}
            {error && <p className="text-[11px] text-red-500">{error}</p>}
        </div>
    );
}

function Seccion({ titulo, children, defaultOpen = true }: {
    titulo: string; children: React.ReactNode; defaultOpen?: boolean;
}) {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden shared-card">
            <button type="button" onClick={() => setOpen(v => !v)}
                className="flex w-full items-center justify-between px-5 py-3.5 text-left hover:bg-muted/60 transition-colors">
                <p className="text-sm font-semibold text-foreground">{titulo}</p>
                {open ? <ChevronUp className="size-4 text-muted-foreground" /> : <ChevronDown className="size-4 text-muted-foreground" />}
            </button>
            {open && <div className="border-t border-sidebar-border/70 dark:border-sidebar-border px-5 py-4">{children}</div>}
        </div>
    );
}

// ─── Página ───────────────────────────────────────────────────────────────────

export default function ActasTallerCreate({
    vehiculos, centro, numero_acta, fecha_actual, hora_actual,
    usuario_nombre, usuario_identificacion, usuario_cargo, usuario_telefono,
    colaboradores, colaborador_actual_id,
}: Props) {

    // Campos del acta
    const [centroActual, setCentroActual] = useState<Centro>(centro);
    const [vehiculoId,     setVehiculoId]     = useState('');
    const [colaboradorId,  setColaboradorId]  = useState(colaborador_actual_id ? String(colaborador_actual_id) : '');
    const [fechaIngreso,   setFechaIngreso]   = useState(fecha_actual);
    const [horaIngreso,    setHoraIngreso]    = useState(hora_actual);
    const [fechaEstimada,  setFechaEstimada]  = useState('');
    const [kilometraje,    setKilometraje]    = useState('');
    const [combustible,    setCombustible]    = useState('');
    const [telefonoEntrega,setTelefonoEntrega]= useState(usuario_telefono);
    // Novedades
    const [novedades, setNovedades] = useState<NovedadLocal[]>(() => [novedadVacia()]);
    const [evidenciasGenerales, setEvidenciasGenerales] = useState<PickedFile[]>([]);
    const [processing, setProcessing] = useState(false);
    const [errors,     setErrors]     = useState<Record<string, string>>({});
    const [imagenAmpliada, setImagenAmpliada] = useState<string | null>(null);
    const [nombreRecibe, setNombreRecibe] = useState('');
    const firmaEntregaRef = useRef<FirmaPadHandle>(null);
    const firmaRecibeRef  = useRef<FirmaPadHandle>(null);

    useEffect(() => {
        setCentroActual(centro);
        setVehiculoId('');
        const colaboradorInicial = colaboradores.find(item => item.id === colaborador_actual_id);
        setColaboradorId(colaboradorInicial ? String(colaboradorInicial.id) : '');
    }, [centro, colaborador_actual_id, colaboradores]);

    const colaboradorSeleccionado = colaboradores.find(item => String(item.id) === colaboradorId);

    const seleccionarColaborador = (id: string) => {
        setColaboradorId(id);
    };

    const cambiarCentro = (nuevoCentro: Centro) => {
        if (nuevoCentro === centroActual) return;

        router.get(route('flota.actas-taller.create'), { centro: nuevoCentro }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const actualizarNovedad = (i: number, campo: CampoNovedadTexto, valor: string) =>
        setNovedades(prev => { const c = [...prev]; c[i] = { ...c[i], [campo]: valor }; return c; });
    const actualizarBooleanoNovedad = (i: number, campo: CampoNovedadBooleano, valor: boolean) =>
        setNovedades(prev => { const c = [...prev]; c[i] = { ...c[i], [campo]: valor }; return c; });
    const actualizarObservacion = (i: number, valor: string) =>
        setNovedades(prev => { const c = [...prev]; c[i] = { ...c[i], observacion_solucion: valor }; return c; });
    const agregarNovedad = () => setNovedades(prev => [...prev, novedadVacia()]);
    const agregarEvidencia = (i: number, file: File) => {
        const preview = URL.createObjectURL(file);
        setNovedades(prev => { const c = [...prev]; c[i] = { ...c[i], evidencias: [...c[i].evidencias, { file, preview, etiqueta: '' }] }; return c; });
    };
    const quitarEvidencia = (i: number, ei: number) =>
        setNovedades(prev => { const c = [...prev]; c[i] = { ...c[i], evidencias: c[i].evidencias.filter((_, idx) => idx !== ei) }; return c; });

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});

        const fd = new FormData();
        fd.append('centro',                 centroActual);
        fd.append('vehiculo_id',             vehiculoId);
        fd.append('fecha_ingreso',           fechaIngreso);
        fd.append('hora_ingreso',            horaIngreso);
        fd.append('fecha_estimada_solucion', fechaEstimada);
        fd.append('kilometraje_entrada',     kilometraje);
        fd.append('combustible',             combustible);
        fd.append('colaborador_id',          colaboradorId);
        fd.append('nombre_entrega',          usuario_nombre);
        fd.append('telefono_entrega',        telefonoEntrega);
        novedades.forEach((nov, i) => {
            ([
                'titulo',
                'descripcion',
                'categoria',
                'lugar_intervencion',
                'sistemas_requieren_intervencion',
                'prioridad',
                'responsable',
                'fecha_reporte',
                'fecha_solucion',
                'sustitucion_componentes_detalle',
                'ajustes_calibraciones_detalle',
                'prueba_funcionamiento_detalle',
            ] as const)
                .forEach(k => fd.append(`novedades[${i}][${k}]`, nov[k] ?? ''));
            fd.append(`novedades[${i}][estado]`, nov.estado);
            fd.append(`novedades[${i}][observacion_solucion]`, nov.observacion_solucion ?? '');
            (['sustitucion_componentes', 'ajustes_calibraciones', 'prueba_funcionamiento'] as const)
                .forEach(k => fd.append(`novedades[${i}][${k}]`, nov[k] === null ? '' : nov[k] ? '1' : '0'));
            nov.evidencias.forEach((ev, ei) => {
                fd.append(`evidencias_novedad[${i}][${ei}]`, ev.file);
                fd.append(`etiquetas_novedad[${i}][${ei}]`,  ev.etiqueta);
            });
        });

        evidenciasGenerales.forEach((ev, i) => {
            fd.append(`evidencias[${i}]`, ev.file);
        });

        // Firmas como base64
        const [firmaEntregaFile, firmaRecibeFile] = await Promise.all([
            firmaEntregaRef.current?.getFile(),
            firmaRecibeRef.current?.getFile(),
        ]);
        if (firmaEntregaFile) {
            const reader = new FileReader();
            await new Promise<void>(res => { reader.onload = () => res(); reader.readAsDataURL(firmaEntregaFile); });
            fd.append('firma_entrega', reader.result as string);
        }
        if (firmaRecibeFile) {
            const reader = new FileReader();
            await new Promise<void>(res => { reader.onload = () => res(); reader.readAsDataURL(firmaRecibeFile); });
            fd.append('firma_recibe', reader.result as string);
        }
        fd.append('nombre_recibe', nombreRecibe);

        router.post(route('flota.actas-taller.store'), fd, {
            forceFormData: true,
            onError:  (errs) => { setErrors(errs); setProcessing(false); },
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="ACTA DE MANTENIMIENTO" />
            <form onSubmit={submit} encType="multipart/form-data">
                <div className="flex flex-col gap-5 px-4 pb-10 sm:px-6">

                    {/* Título */}
                    <div className="shared-card page-title-card px-8 py-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <h1 className="text-2xl font-bold text-foreground sm:text-3xl">ACTA DE MANTENIMIENTO</h1>
                                <p className="mt-0.5 text-sm text-muted-foreground">Nº {numero_acta}</p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <div className="flex items-center gap-2">
                                    <Label className="text-xs font-semibold text-muted-foreground">Estado del acta</Label>
                                    <Select value="en_taller" disabled>
                                        <SelectTrigger className="h-8 w-36 text-xs">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="en_taller">Pendiente</SelectItem>
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>
                        </div>
                        <div className="mt-4 flex flex-wrap items-center gap-3 border-t border-sidebar-border/70 pt-4 dark:border-sidebar-border">
                            <p className="text-xs font-semibold text-muted-foreground">Centro del vehículo</p>
                            <div className="flex items-center gap-1 rounded-lg border border-sidebar-border/70 bg-muted p-1 dark:border-sidebar-border">
                                {(['UD', 'UC'] as Centro[]).map((opcion) => (
                                    <button
                                        key={opcion}
                                        type="button"
                                        onClick={() => cambiarCentro(opcion)}
                                        className={`rounded-md px-4 py-1.5 text-sm font-medium transition-colors ${
                                            centroActual === opcion
                                                ? 'bg-background text-foreground shadow-sm'
                                                : 'text-muted-foreground hover:text-foreground'
                                        }`}
                                    >
                                        {opcion}
                                    </button>
                                ))}
                            </div>
                        </div>
                    </div>

                    <Seccion titulo="Encargado">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <Campo label="Usuario que ingresa">
                                <Input value={usuario_nombre} readOnly className="h-9 text-sm" />
                            </Campo>
                            <Campo label="Identificación">
                                <Input value={usuario_identificacion} readOnly className="h-9 text-sm" />
                            </Campo>
                            <Campo label="Cargo">
                                <Input value={usuario_cargo} readOnly className="h-9 text-sm" />
                            </Campo>
                            <Campo label="Teléfono / Celular" error={errors['telefono_entrega']}>
                                <Input value={telefonoEntrega} onChange={e => setTelefonoEntrega(e.target.value)}
                                    className="h-9 text-sm" placeholder="Celular..." />
                            </Campo>
                        </div>
                    </Seccion>

                    {/* Información del vehículo */}
                    <Seccion titulo="Información del acta">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <Campo label="Quien reporta" error={errors['colaborador_id']} className="min-w-0">
                                <select value={colaboradorId} onChange={e => seleccionarColaborador(e.target.value)}
                                    className="h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm focus:outline-none focus:ring-1 focus:ring-ring">
                                    <option value="">Seleccionar colaborador</option>
                                    {colaboradores.map(colaborador => (
                                        <option key={colaborador.id} value={colaborador.id}>
                                            {colaborador.nombre_completo}
                                        </option>
                                    ))}
                                </select>
                            </Campo>
                            <Campo label="Cargo del colaborador" className="min-w-0">
                                <Input value={colaboradorSeleccionado?.cargo ?? ''} readOnly className="h-9 min-w-0 text-sm" />
                            </Campo>
                            <Campo label="Placa" required error={errors['vehiculo_id'] ?? errors['placa']}>
                                <select value={vehiculoId} onChange={e => setVehiculoId(e.target.value)}
                                    className="h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm focus:outline-none focus:ring-1 focus:ring-ring">
                                    <option value="">Seleccionar placa</option>
                                    {vehiculos.map(v => <option key={v.id} value={v.id}>{v.placa}</option>)}
                                </select>
                            </Campo>
                            <Campo label="Fecha de ingreso" required error={errors['fecha_ingreso'] ?? errors['fecha_entrega']}>
                                <Input type="date" required value={fechaIngreso}
                                    onChange={e => setFechaIngreso(e.target.value)} className="h-9 text-sm" />
                            </Campo>
                            <Campo label="Hora de ingreso" required error={errors['hora_ingreso']}>
                                <Input type="time" required value={horaIngreso}
                                    onChange={e => setHoraIngreso(e.target.value)} className="h-9 text-sm" />
                            </Campo>
                            <Campo label="Kilometraje entrada" error={errors['kilometraje_entrada']}>
                                <Input type="number" min={0} value={kilometraje}
                                    onChange={e => setKilometraje(e.target.value)} className="h-9 text-sm" placeholder="Ej: 125000" />
                            </Campo>
                            <Campo label="Combustible (%)" error={errors['combustible']}>
                                <Input type="number" min={0} max={100} value={combustible}
                                    onChange={e => setCombustible(e.target.value)} className="h-9 text-sm" placeholder="0-100" />
                            </Campo>
                            <Campo label="Fecha estimada solución" error={errors['fecha_estimada_solucion']}>
                                <Input type="datetime-local" value={fechaEstimada}
                                    onChange={e => setFechaEstimada(e.target.value)} className="h-9 text-sm" />
                            </Campo>
                        </div>
                    </Seccion>

                    {/* Novedades */}
                    <Seccion titulo="Novedades Reportadas">
                        <NovedadesEditor
                            novedades={novedades}
                            onActualizar={actualizarNovedad}
                            onActualizarBooleano={actualizarBooleanoNovedad}
                            onActualizarObservacion={actualizarObservacion}
                            onAgregarEvidencia={agregarEvidencia}
                            onAgregarNovedad={agregarNovedad}
                            onQuitarEvidencia={quitarEvidencia}
                            evidenciaGeneral={
                                <EvidenciaUploader
                                files={evidenciasGenerales}
                                onChange={setEvidenciasGenerales}
                                onPreview={setImagenAmpliada}
                                label="Fotografías de la novedad"
                                labelClassName="text-xs font-bold text-foreground"
                                marcaAgua={{
                                    fecha: new Date().toLocaleDateString('es-CO', { day: '2-digit', month: '2-digit', year: 'numeric' }),
                                    hora:  new Date().toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }),
                                    lugar: 'Taller',
                                }}
                                />
                            }
                            errors={errors}
                        />
                    </Seccion>

                    {/* Firmas */}
                    <Seccion titulo="Firmas">
                        <SeccionFirmas
                            mode="edit"
                            nombreEntrega={usuario_nombre}
                            firmaEntregaRef={firmaEntregaRef}
                            nombreRecibe={nombreRecibe}
                            onNombreRecibe={setNombreRecibe}
                            firmaRecibeRef={firmaRecibeRef}
                            errors={errors}
                        />
                    </Seccion>

                    {/* Botones */}
                    <div className="flex justify-end gap-3 pt-2">
                        <Button variant="outline" size="sm" asChild>
                            <Link href={route('flota.actas-taller.index', { centro: centroActual })}>Cancelar</Link>
                        </Button>
                        <Button type="submit" size="sm" disabled={processing}
                            className="gap-1.5 bg-green-700 hover:bg-green-800 text-white px-6">
                            {processing && <LoaderCircle className="size-4 animate-spin" />}
                            Guardar Acta
                        </Button>
                    </div>

                </div>
            </form>
            <ImageLightbox src={imagenAmpliada} onClose={() => setImagenAmpliada(null)} />
        </AppLayout>
    );
}

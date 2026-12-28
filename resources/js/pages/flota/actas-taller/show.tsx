import { EvidenciaUploader, type PickedFile } from '@/components/evidencia-uploader';
import { ImageLightbox } from '@/components/image-lightbox';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { Download, LoaderCircle, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import NovedadesEditor, { type CampoNovedadBooleano, type CampoNovedadTexto, type NovedadLocal } from './components/NovedadesEditor';
import SeccionFirmas from './components/SeccionFirmas';
import { type FirmaPadHandle } from '@/components/firma-pad';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Flota', href: '/modules/flota' },
    { title: 'Actas de Taller', href: '/modules/flota/actas-taller' },
    { title: 'Detalle', href: '#' },
];

const ESTADO_BADGE: Record<string, string> = {
    en_taller: 'text-red-600',
    cerrada:   'text-green-600',
    cancelada: 'text-muted-foreground',
};

// ─── Helpers ──────────────────────────────────────────────────────────────────

function Campo({ label, required, error, children }: {
    label: string; required?: boolean; error?: string; children: React.ReactNode;
}) {
    return (
        <div className="grid gap-1.5">
            <Label className="text-xs font-medium text-foreground">
                {label}{required && <span className="ml-0.5 text-red-500">*</span>}
            </Label>
            {children}
            {error && <p className="text-[11px] text-red-500">{error}</p>}
        </div>
    );
}

function CampoLectura({ label, value }: { label: string; value: string | number | null | undefined }) {
    return (
        <Campo label={label}>
            <Input value={value == null || value === '' ? '—' : String(value)} readOnly className="h-9 text-sm" />
        </Campo>
    );
}

function SeccionCard({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <div className="rounded-xl border border-sidebar-border/70 bg-card shadow-sm dark:border-sidebar-border overflow-hidden shared-card">
            <div className="border-b border-sidebar-border/70 px-5 py-3.5 dark:border-sidebar-border">
                <p className="text-sm font-semibold text-foreground">{title}</p>
            </div>
            <div className="px-5 py-4">{children}</div>
        </div>
    );
}

// ─── Mapeo novedad del backend → NovedadLocal ─────────────────────────────────

interface BackendNovedad {
    id?: number;
    titulo?: string;
    descripcion?: string;
    categoria?: string;
    lugar_intervencion?: string | null;
    sistemas_requieren_intervencion?: string | null;
    prioridad?: string;
    estado?: string;
    responsable?: string;
    fecha_reporte?: string;
    fecha_solucion?: string;
    observacion_solucion?: string;
    sustitucion_componentes?: boolean | null;
    sustitucion_componentes_detalle?: string | null;
    ajustes_calibraciones?: boolean | null;
    ajustes_calibraciones_detalle?: string | null;
    prueba_funcionamiento?: boolean | null;
    prueba_funcionamiento_detalle?: string | null;
    evidencias?: { id: number; url: string; etiqueta?: string; nombre?: string }[];
}

function toLocal(nov: BackendNovedad): NovedadLocal {
    return {
        id:                   nov.id ?? null,
        titulo:               nov.titulo ?? '',
        descripcion:          nov.descripcion ?? nov.titulo ?? '',
        categoria:            nov.categoria ?? '',
        lugar_intervencion:   nov.lugar_intervencion ?? '',
        sistemas_requieren_intervencion: nov.sistemas_requieren_intervencion ?? '',
        prioridad:            nov.prioridad ?? 'media',
        estado:               nov.estado ?? 'pendiente',
        responsable:          nov.responsable ?? '',
        fecha_reporte:        nov.fecha_reporte ?? '',
        fecha_solucion:       nov.fecha_solucion ?? '',
        observacion_solucion: nov.observacion_solucion ?? '',
        sustitucion_componentes: nov.sustitucion_componentes ?? null,
        sustitucion_componentes_detalle: nov.sustitucion_componentes_detalle ?? '',
        ajustes_calibraciones: nov.ajustes_calibraciones ?? null,
        ajustes_calibraciones_detalle: nov.ajustes_calibraciones_detalle ?? '',
        prueba_funcionamiento: nov.prueba_funcionamiento ?? null,
        prueba_funcionamiento_detalle: nov.prueba_funcionamiento_detalle ?? '',
        evidencias:           [],
        evidenciasGuardadas:  nov.evidencias ?? [],
    };
}

// ─── Página ───────────────────────────────────────────────────────────────────

interface Props { 
    centro: 'UD' | 'UC';
    acta_creada?: boolean;
    editar?: boolean;
    acta: {
        id: number;
        numero_acta: string;
        vehiculo_id?: number | null;
        placa?: string;
        fecha_entrega_raw?: string;
        fecha_entrega?: string;
        hora_entrega?: string;
        fecha_estimada_solucion_raw?: string;
        fecha_estimada_solucion?: string;
        kilometraje_entrada?: string | number;
        combustible?: string | number;
        motivo_ingreso?: string;
        quien_reporta?: string;
        colaborador?: { nombre_completo: string; cargo: string } | null;
        estado_acta?: string;
        nombre_entrega?: string;
        identificacion_entrega?: string;
        cargo_entrega?: string;
        telefono_entrega?: string;
        novedades?: BackendNovedad[];
        taller?: string;
        fecha_cierre?: string;
        evidencias?: { id: number; url: string; etiqueta?: string }[];
        firma_entrega?: string | null;
        firma_recibe?:  string | null;
        nombre_recibe?: string | null;
    }; 
    vehiculos: { id: number; placa: string }[];
    colaboradores: Record<string, unknown>[]; 
}

export default function ActasTallerShow({ acta, vehiculos, centro, acta_creada = false, editar = false }: Props) {

    const esFinalizada = acta.estado_acta === 'cerrada';
    const [editando,        setEditando]        = useState(false);
    const [processing,      setProcessing]      = useState(false);
    const [errors,          setErrors]          = useState<Record<string, string>>({});

    useEffect(() => {
        if (acta_creada || editar) {
            setEditando(true);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
            setEditando(false);
        }
    }, [acta_creada, editar]);

    // Campos editables
    const [vehiculoId,    setVehiculoId]    = useState(String(
        acta.vehiculo_id ?? vehiculos.find(vehiculo => vehiculo.placa === acta.placa)?.id ?? '',
    ));
    const [fechaEntrega,  setFechaEntrega]  = useState(acta.fecha_entrega_raw ?? acta.fecha_entrega ?? '');
    const [fechaEstimada, setFechaEstimada] = useState(acta.fecha_estimada_solucion_raw ?? acta.fecha_estimada_solucion ?? '');
    const [kilometraje,   setKilometraje]   = useState(String(acta.kilometraje_entrada ?? ''));
    const [combustible,   setCombustible]   = useState(String(acta.combustible ?? ''));
    const [motivoIngreso, setMotivoIngreso] = useState(acta.motivo_ingreso ?? '');
    const [quienReporta,  setQuienReporta]  = useState(acta.quien_reporta ?? '');
    const [estadoActa,    setEstadoActa]    = useState(acta.estado_acta ?? 'en_taller');
    const [nombreEntrega, setNombreEntrega] = useState(acta.nombre_entrega ?? '');
    const [novedades,     setNovedades]     = useState<NovedadLocal[]>((acta.novedades ?? []).map(toLocal));
    const [evidenciasGenerales, setEvidenciasGenerales] = useState<PickedFile[]>([]);
    const [imagenAmpliada, setImagenAmpliada] = useState<string | null>(null);
    const [nombreRecibe,  setNombreRecibe]  = useState(acta.nombre_recibe ?? '');
    const firmaEntregaRef = useRef<FirmaPadHandle>(null);
    const firmaRecibeRef  = useRef<FirmaPadHandle>(null);

    // Novedades helpers
    const actualizarNovedad    = (i: number, campo: CampoNovedadTexto, valor: string) =>
        setNovedades(p => { const c = [...p]; c[i] = { ...c[i], [campo]: valor }; return c; });
    const actualizarBooleanoNovedad = (i: number, campo: CampoNovedadBooleano, valor: boolean) =>
        setNovedades(p => { const c = [...p]; c[i] = { ...c[i], [campo]: valor }; return c; });
    const actualizarObservacion = (i: number, valor: string) =>
        setNovedades(p => { const c = [...p]; c[i] = { ...c[i], observacion_solucion: valor }; return c; });
    const agregarEvidencia     = (i: number, file: File) => {
        const preview = URL.createObjectURL(file);
        setNovedades(p => { const c = [...p]; c[i] = { ...c[i], evidencias: [...c[i].evidencias, { file, preview, etiqueta: '' }] }; return c; });
    };
    const quitarEvidencia      = (i: number, ei: number) =>
        setNovedades(p => { const c = [...p]; c[i] = { ...c[i], evidencias: c[i].evidencias.filter((_, idx) => idx !== ei) }; return c; });

    const cancelarEdicion = () => {
        // Restaura valores originales
        setVehiculoId(String(
            acta.vehiculo_id ?? vehiculos.find(vehiculo => vehiculo.placa === acta.placa)?.id ?? '',
        ));
        setFechaEntrega(acta.fecha_entrega_raw ?? acta.fecha_entrega ?? '');
        setFechaEstimada(acta.fecha_estimada_solucion_raw ?? acta.fecha_estimada_solucion ?? '');
        setKilometraje(String(acta.kilometraje_entrada ?? ''));
        setCombustible(String(acta.combustible ?? ''));
        setMotivoIngreso(acta.motivo_ingreso ?? '');
        setQuienReporta(acta.quien_reporta ?? '');
        setEstadoActa(acta.estado_acta ?? 'en_taller');
        setNombreEntrega(acta.nombre_entrega ?? '');
        setNovedades((acta.novedades ?? []).map(toLocal));
        setEvidenciasGenerales([]);
        setNombreRecibe(acta.nombre_recibe ?? '');
        firmaEntregaRef.current?.clear();
        firmaRecibeRef.current?.clear();
        setErrors({});
        setEditando(false);
    };

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});

        const fd = new FormData();
        fd.append('_method',                 'PUT');
        fd.append('vehiculo_id',             vehiculoId);
        fd.append('fecha_entrega',           fechaEntrega);
        fd.append('fecha_estimada_solucion', fechaEstimada);
        fd.append('kilometraje_entrada',     kilometraje);
        fd.append('combustible',             combustible);
        fd.append('motivo_ingreso',          motivoIngreso);
        fd.append('quien_reporta',           quienReporta);
        fd.append('estado_acta',             estadoActa);
        fd.append('nombre_entrega',          nombreEntrega);
        novedades.forEach((nov, i) => {
            if (nov.id) fd.append(`novedades[${i}][id]`, String(nov.id));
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
            fd.append(`novedades[${i}][estado]`,               nov.estado);
            fd.append(`novedades[${i}][observacion_solucion]`, nov.observacion_solucion ?? '');
            (['sustitucion_componentes', 'ajustes_calibraciones', 'prueba_funcionamiento'] as const)
                .forEach(k => fd.append(`novedades[${i}][${k}]`, nov[k] === null ? '' : nov[k] ? '1' : '0'));
            nov.evidencias.forEach((ev, ei) => {
                fd.append(`evidencias_novedad[${i}][${ei}]`, ev.file);
                fd.append(`etiquetas_novedad[${i}][${ei}]`,  ev.etiqueta);
            });
        });

        evidenciasGenerales.forEach((ev, i) => {
            fd.append(`evidencias_nuevas[${i}]`, ev.file);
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

        router.post(route('flota.actas-taller.update', acta.id), fd, {
            forceFormData: true,
            onError:  (errs) => { setErrors(errs); setProcessing(false); },
            onFinish: () => setProcessing(false),
        });
    };

    // ── Render ────────────────────────────────────────────────────────────────

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Acta ${acta.numero_acta}`} />
            <form onSubmit={submit}>
                <div className="flex flex-col gap-5 px-4 pb-10 sm:px-6">

                    {/* Cabecera */}
                    <div className="shared-card page-title-card px-8 py-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <div className="flex items-center gap-2">
                                    <h1 className="text-2xl font-bold text-foreground">Acta {acta.numero_acta}</h1>
                                    <span className={`text-xs font-bold ${ESTADO_BADGE[estadoActa] ?? 'text-muted-foreground'}`}>
                                        {estadoActa === 'cerrada' ? 'Finalizada' : estadoActa === 'en_taller' ? 'Pendiente' : 'Cancelada'}
                                    </span>
                                </div>
                                <p className="mt-0.5 text-sm text-muted-foreground">Gestión de mantenimiento · Centro {centro} · Vehículo {acta.placa}</p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Button variant="outline" size="sm" asChild className="gap-1.5">
                                    <a href={route('flota.actas-taller.exportar-acta-pdf', acta.id)}>
                                        <Download className="size-3.5" /> Descargar PDF
                                    </a>
                                </Button>
                                <Button variant="outline" size="sm" asChild className="gap-1.5">
                                    <a href={route('flota.actas-taller.exportar-acta-excel', acta.id)}>
                                        <Download className="size-3.5" /> Descargar Excel
                                    </a>
                                </Button>
                                {!esFinalizada && editando && (
                                    <div className="grid gap-1">
                                        <Label className="text-[10px] font-semibold text-muted-foreground">Estado del acta</Label>
                                        <Select value={estadoActa} onValueChange={setEstadoActa}>
                                            <SelectTrigger className="h-8 w-36 text-xs">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="en_taller">Pendiente</SelectItem>
                                                <SelectItem value="cerrada">Finalizada</SelectItem>
                                                {estadoActa === 'cancelada' && (
                                                    <SelectItem value="cancelada" disabled>Cancelada (histórica)</SelectItem>
                                                )}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>

                    <SeccionCard title="Encargado">
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <CampoLectura label="Usuario que ingresa" value={acta.nombre_entrega} />
                            <CampoLectura label="Identificación" value={acta.identificacion_entrega} />
                            <CampoLectura label="Cargo" value={acta.cargo_entrega} />
                            <CampoLectura label="Teléfono / Celular" value={acta.telefono_entrega} />
                        </div>
                    </SeccionCard>

                    {/* Información del vehículo */}
                    <SeccionCard title="Información del acta">
                        {editando ? (
                            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <Campo label="Placa" required error={errors['vehiculo_id'] ?? errors['placa']}>
                                    <select value={vehiculoId} onChange={e => setVehiculoId(e.target.value)}
                                        className="h-9 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm focus:outline-none focus:ring-1 focus:ring-ring">
                                        <option value="">Seleccionar placa</option>
                                        {vehiculos.map(v => <option key={v.id} value={v.id}>{v.placa}</option>)}
                                    </select>
                                </Campo>
                                <Campo label="Fecha de reporte" required error={errors['fecha_entrega']}>
                                    <Input type="datetime-local" value={fechaEntrega}
                                        onChange={e => setFechaEntrega(e.target.value)} className="h-9 text-sm" />
                                </Campo>
                                <Campo label="Kilometraje entrada" error={errors['kilometraje_entrada']}>
                                    <Input type="number" min={0} value={kilometraje}
                                        onChange={e => setKilometraje(e.target.value)} className="h-9 text-sm" placeholder="Ej: 125000" />
                                </Campo>
                                <Campo label="Combustible (%)" error={errors['combustible']}>
                                    <Input type="number" min={0} max={100} value={combustible}
                                        onChange={e => setCombustible(e.target.value)} className="h-9 text-sm" placeholder="0-100" />
                                </Campo>
                                <Campo label="Motivo de ingreso" error={errors['motivo_ingreso']}>
                                    <Input value={motivoIngreso} onChange={e => setMotivoIngreso(e.target.value)}
                                        className="h-9 text-sm" placeholder="Describe el motivo..." />
                                </Campo>
                                <Campo label="Quien reporta" error={errors['quien_reporta']}>
                                    <Input value={quienReporta} onChange={e => setQuienReporta(e.target.value)}
                                        className="h-9 text-sm" placeholder="Nombre de quien reporta..." />
                                </Campo>
                                <Campo label="Fecha estimada solución" error={errors['fecha_estimada_solucion']}>
                                    <Input type="datetime-local" value={fechaEstimada}
                                        onChange={e => setFechaEstimada(e.target.value)} className="h-9 text-sm" />
                                </Campo>
                            </div>
                        ) : (
                            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <CampoLectura label="Placa" value={acta.placa} />
                                <CampoLectura label="Fecha de ingreso" value={acta.fecha_entrega_raw?.slice(0, 10) ?? acta.fecha_entrega?.slice(0, 10)} />
                                <CampoLectura label="Hora de ingreso" value={acta.hora_entrega ?? acta.fecha_entrega?.slice(11, 16)} />
                                <CampoLectura
                                    label="Kilometraje entrada"
                                    value={acta.kilometraje_entrada == null ? null : `${Number(acta.kilometraje_entrada).toLocaleString()} km`}
                                />
                                <CampoLectura
                                    label="Combustible"
                                    value={acta.combustible == null ? null : `${acta.combustible}%`}
                                />
                                <CampoLectura label="Taller" value={acta.taller} />
                                <CampoLectura label="Motivo de ingreso" value={acta.motivo_ingreso} />
                                <CampoLectura label="Quien reporta" value={acta.colaborador?.nombre_completo ?? acta.quien_reporta} />
                                <CampoLectura label="Cargo del colaborador" value={acta.colaborador?.cargo} />
                                <CampoLectura label="Fecha estimada solución" value={acta.fecha_estimada_solucion} />
                                {acta.fecha_cierre && <CampoLectura label="Fecha de cierre" value={acta.fecha_cierre} />}
                            </div>
                        )}
                    </SeccionCard>

                    {/* Novedades */}
                    <SeccionCard title="Novedades Reportadas">
                        <NovedadesEditor
                            novedades={novedades}
                            readOnly={!editando}
                            onActualizar={actualizarNovedad}
                            onActualizarBooleano={actualizarBooleanoNovedad}
                            onActualizarObservacion={actualizarObservacion}
                            onAgregarEvidencia={agregarEvidencia}
                            onQuitarEvidencia={quitarEvidencia}
                            onVerEvidencia={setImagenAmpliada}
                            evidenciaGeneral={editando ? (
                                <div className="grid gap-2">
                                    {(acta.evidencias?.length ?? 0) > 0 && (
                                        <>
                                            <p className="text-xs font-semibold text-foreground">Fotos guardadas</p>
                                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                                {acta.evidencias!.map(ev => (
                                                    <div key={ev.id} className="relative group">
                                                        <img
                                                            src={ev.url}
                                                            alt={ev.etiqueta ?? 'Evidencia'}
                                                            className="aspect-square w-full cursor-pointer rounded-xl border border-sidebar-border/70 object-cover shadow-sm"
                                                            onClick={() => setImagenAmpliada(ev.url)}
                                                        />
                                                        <button
                                                            type="button"
                                                            onClick={() => {
                                                                if (window.confirm('¿Desea eliminar esta fotografía? Esta acción no se puede deshacer.')) {
                                                                    router.delete(route('flota.actas-taller.evidencias.destroy', { actasTaller: acta.id, evidencia: ev.id }), {
                                                                        preserveScroll: true,
                                                                    });
                                                                }
                                                            }}
                                                            className="absolute -top-1.5 -right-1.5 flex h-5 w-5 items-center justify-center rounded-full bg-red-500 text-white shadow hover:bg-red-600"
                                                            aria-label="Eliminar foto"
                                                        >
                                                            <X className="h-3 w-3" />
                                                        </button>
                                                        {ev.etiqueta && <p className="mt-1 text-center text-[10px] text-muted-foreground">{ev.etiqueta}</p>}
                                                    </div>
                                                ))}
                                            </div>
                                        </>
                                    )}
                                    <EvidenciaUploader
                                        files={evidenciasGenerales}
                                        onChange={setEvidenciasGenerales}
                                        onPreview={setImagenAmpliada}
                                        label="Agregar más fotos generales"
                                        marcaAgua={{
                                            fecha: new Date().toLocaleDateString('es-CO', { day: '2-digit', month: '2-digit', year: 'numeric' }),
                                            hora:  new Date().toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }),
                                            lugar: acta.taller ?? 'Taller',
                                        }}
                                    />
                                </div>
                            ) : (acta.evidencias?.length ?? 0) > 0 ? (
                                <div className="grid gap-2">
                                    <p className="text-xs font-semibold text-foreground">Fotos generales del acta</p>
                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                                        {acta.evidencias!.map(ev => (
                                            <button key={ev.id} type="button" onClick={() => setImagenAmpliada(ev.url)}>
                                                <img src={ev.url} alt={ev.etiqueta ?? 'Evidencia'}
                                                    className="h-28 w-full cursor-pointer rounded-xl border border-sidebar-border/70 object-cover shadow-sm" />
                                                {ev.etiqueta && <p className="mt-1 text-center text-[10px] text-muted-foreground">{ev.etiqueta}</p>}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                            ) : undefined}
                            errors={errors}
                        />
                    </SeccionCard>

                    {/* ── Firmas ─────────────────────────────────────────── */}
                    <SeccionCard title="Firmas">
                        {editando ? (
                            <SeccionFirmas
                                mode="edit"
                                nombreEntrega={acta.nombre_entrega ?? ''}
                                firmaEntregaRef={firmaEntregaRef}
                                nombreRecibe={nombreRecibe}
                                onNombreRecibe={setNombreRecibe}
                                firmaRecibeRef={firmaRecibeRef}
                                errors={errors}
                            />
                        ) : (
                            <SeccionFirmas
                                mode="read"
                                nombreEntrega={acta.nombre_entrega}
                                firmaEntrega={acta.firma_entrega}
                                nombreRecibe={acta.nombre_recibe}
                                firmaRecibe={acta.firma_recibe}
                            />
                        )}
                    </SeccionCard>

                    <div className="flex flex-wrap items-center justify-between gap-3 pt-2">
                        <Button variant="outline" size="sm" asChild>
                            <Link href={route('flota.actas-taller.index', { centro })}>← Volver</Link>
                        </Button>
                        {editando && (
                            <div className="flex justify-end gap-3">
                                <Button type="button" variant="outline" size="sm" onClick={cancelarEdicion} className="gap-1.5">
                                    <X className="size-4" /> Cancelar
                                </Button>
                                <Button type="submit" size="sm" disabled={processing}
                                    className="gap-1.5 bg-green-700 hover:bg-green-800 text-white">
                                    {processing && <LoaderCircle className="size-4 animate-spin" />}
                                    Guardar cambios
                                </Button>
                            </div>
                        )}
                    </div>

                </div>
            </form>
            <ImageLightbox src={imagenAmpliada} onClose={() => setImagenAmpliada(null)} />

        </AppLayout>
    );
}

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { PillToggle, SeccionCard } from '@/pages/seguridad/colaboradores/colaborador-form-fields';
import { router, useForm } from '@inertiajs/react';
import { SelectSimpleConOtro } from './components/select-con-otro';
import {
    ArrowLeft,
    ArrowRight,
    Briefcase,
    Building2,
    FileText,
    GraduationCap,
    LoaderCircle,
    QrCode,
    Trash2,
    Umbrella,
    X,
} from 'lucide-react';
import { QRCodeSVG } from 'qrcode.react';
import { FormEventHandler, useState } from 'react';
import { type WizardCatalogos } from './catalogos';
import { CargoCombobox } from './components/cargo-combobox';
import { ExternalSelect } from './components/external-select';
import { SimpleFileField } from './components/simple-file-field';
import { type ColaboradorRecord, type Paso3FormData } from './types';
import { errorDeArchivo } from './utils';
import { PerfilCargoSelect } from './components/perfil-cargo-select';

const getHoyLocalISO = () => {
    const d = new Date();
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

const hoyISO = getHoyLocalISO();

function sumarUnDia(fecha: string): string {
    const date = new Date(`${fecha}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + 1);
    return date.toISOString().slice(0, 10);
}

function mostrarFecha(fecha: string): string {
    const [year, month, day] = fecha.split('-');
    return `${day}/${month}/${year}`;
}

/**
 * Restringe el selector a "hoy en adelante" para fechas nuevas, pero sin
 * bloquear una fecha histórica que el colaborador ya tenía guardada — si no,
 * reabrir un contrato o unas vacaciones ya vencidas impide avanzar el wizard.
 */
function minDateFor(valorGuardado: unknown): string {
    const valor = typeof valorGuardado === 'string' ? valorGuardado : null;
    return valor && valor < hoyISO ? valor : hoyISO;
}

type HistorialCargo = {
    id: number;
    cargo: string;
    area?: string | null;
    perfil_nombre?: string | null;
    perfil?: string | null;
    fecha_inicio: string;
    fecha_fin: string | null;
    estado: 'ACTIVO' | 'INACTIVO';
};

type HistorialContrato = {
    id: number;
    tipo_contrato: string;
    tipo_contrato_otro: string | null;
    fecha_inicio: string | null;
    fecha_fin: string | null;
    estado: string;
    cantidad_prorrogas?: number;
    cantidad_archivos?: number;
    puede_editar: boolean;
    puede_eliminar: boolean;
};

function confirmarEliminacionContrato(contrato: HistorialContrato): boolean {
    const prorrogas = contrato.cantidad_prorrogas ?? 0;
    const archivos = contrato.cantidad_archivos ?? 0;

    return confirm(
        `¿Eliminar definitivamente este contrato, sus ${prorrogas} prórrogas y ${archivos} archivos asociados? Esta acción no se puede deshacer.`,
    );
}

interface Paso3Props {
    colaborador: ColaboradorRecord;
    catalogos: WizardCatalogos;
    historialCargos: HistorialCargo[];
    onBack: () => void;
    redirectTo?: string;
    historialContratos?: HistorialContrato[];
    esReingreso?: boolean;
    fechaLimiteNuevoContrato?: string | null;
    estadoSolicitado?: boolean;
}

export function Paso3InformacionPuesto({
    colaborador,
    catalogos,
    historialCargos,
    onBack,
    redirectTo,
    historialContratos = [],
    esReingreso = false,
    fechaLimiteNuevoContrato,
    estadoSolicitado,
}: Paso3Props) {
    const contratoPrincipal = historialContratos[0] ?? null;
    const puedeEditarContratoPrincipal = !contratoPrincipal || contratoPrincipal.puede_editar;
    const cargoInicial = (colaborador.cargo as string) ?? '';
    const areaPorDefecto = catalogos.areasOpciones.find((area) => area === 'OPERATIVA')
        ?? catalogos.areasOpciones[0]
        ?? '';
    const areaInicial =
        (colaborador.area as string | null)?.trim().toLocaleUpperCase() ??
        catalogos.areasPorCargo[cargoInicial]?.trim().toLocaleUpperCase() ??
        areaPorDefecto;
    const estadoInicial = estadoSolicitado ?? Boolean(colaborador.is_active);
    const [esNuevoContrato, setEsNuevoContrato] = useState(
        (redirectTo === 'contratos' && historialContratos.length > 0) ||
            esReingreso ||
            (estadoInicial && estadoInicial !== Boolean(colaborador.is_active)),
    );
    const [nuevoFechaInicio, setNuevoFechaInicio] = useState('');
    const [nuevoFechaFin, setNuevoFechaFin] = useState('');
    const [nuevoTipoContrato, setNuevoTipoContrato] = useState('');
    const [nuevoTipoContratoOtro, setNuevoTipoContratoOtro] = useState('');
    const [deseaCambioCargoArea, setDeseaCambioCargoArea] = useState(false);
    const [cargoBaseEditado, setCargoBaseEditado] = useState(false);
    const [contratosEditables, setContratosEditables] = useState<HistorialContrato[]>(historialContratos.slice(1));
    const [cargosEditables, setCargosEditables] = useState<HistorialCargo[]>(historialCargos);

  const { data, setData, post, processing, errors, transform } = useForm<Paso3FormData>({
    is_active: estadoInicial,
    area: areaInicial,
    area_otro: (colaborador.area_otro as string) ?? '',
    cargo: cargoInicial,
    perfil_nombre:
        historialCargos.length === 0 && catalogos.perfilesCargos[cargoInicial] ? cargoInicial : '',
    perfil: historialCargos.length === 0 ? (catalogos.perfilesCargos[cargoInicial] ?? '') : '',
    cargo_fecha_inicio:
        historialCargos.length === 0
            ? (contratoPrincipal?.fecha_inicio ?? (colaborador.fecha_ingreso_empresa as string) ?? '')
            : '',

    sena_especialidad: (colaborador.sena_especialidad as string) ?? '',
    sena_numero_grupo: colaborador.sena_numero_grupo?.toString() ?? '',
    sena_institucion: (colaborador.sena_institucion as string) ?? '',
    sena_nit: (colaborador.sena_nit as string) ?? '',
    sena_centro_formacion: (colaborador.sena_centro_formacion as string) ?? '',
    documento_sena_carta_presentacion: [],

    centro: (colaborador.centro as string) ?? '',
    perfil_configuracion: (colaborador.perfil_configuracion as string) ?? '',
    centro_otro: '',
    centro_trabajo: (colaborador.centro_trabajo as string) ?? '',
    centro_trabajo_otro: '',
    fecha_ingreso_empresa: contratoPrincipal?.fecha_inicio ?? (colaborador.fecha_ingreso_empresa as string) ?? '',
    fecha_retiro_empresa: contratoPrincipal?.fecha_fin ?? (colaborador.fecha_retiro_empresa as string) ?? '',
    fecha_finalizacion: '',
    motivo_retiro: (colaborador.motivo_retiro as string) ?? '',
    motivo_retiro_observaciones: (colaborador.motivo_retiro_observaciones as string) ?? '',
    tipo_contrato: (colaborador.tipo_contrato as string) ?? '',
    tipo_contrato_otro: (colaborador.tipo_contrato_otro as string) ?? '',

    codigo_qr_skap: (colaborador.codigo_qr_skap as string) ?? '',

    vacaciones_aplica: (colaborador.vacaciones_aplica as Paso3FormData['vacaciones_aplica']) ?? '',
    vacaciones_fecha_desde: (colaborador.vacaciones_fecha_desde as string) ?? '',
    vacaciones_fecha_hasta: (colaborador.vacaciones_fecha_hasta as string) ?? '',
    vacaciones_pagadas_fecha_desde: (colaborador.vacaciones_pagadas_fecha_desde as string) ?? '',
    vacaciones_pagadas_fecha_hasta: (colaborador.vacaciones_pagadas_fecha_hasta as string) ?? '',
});

    const cambioEstado = data.is_active !== Boolean(colaborador.is_active);
    const setContratoField = (id: number, field: keyof HistorialContrato, value: string) => {
        setContratosEditables((prev) => prev.map((c) => (c.id === id ? { ...c, [field]: value } : c)));

        if (id === contratoPrincipal?.id && field === 'fecha_inicio') {
            setData('fecha_ingreso_empresa', value);
        } else if (id === contratoPrincipal?.id && field === 'fecha_fin') {
            setData('fecha_retiro_empresa', value);
        }
    };

    const setCargoField = (id: number, field: keyof HistorialCargo, value: string) => {
        setCargosEditables((prev) => {
            const updated = prev.map((c) => (c.id === id ? { ...c, [field]: value } : c));
            const activo = updated.find((c) => c.estado === 'ACTIVO') ?? updated[updated.length - 1];
            if (activo && id === activo.id) {
                if (field === 'cargo') setData('cargo', value);
                if (field === 'area') setData('area', value as Paso3FormData['area']);
                if (field === 'perfil_nombre') setData('perfil_nombre', value);
                if (field === 'perfil') setData('perfil', value);
            }
            return updated;
        });
    };

    const cambiarAreaBase = (area: string) => {
        setData('area', area as Paso3FormData['area']);
        if (data.cargo && catalogos.areasPorCargo[data.cargo] !== area) {
            setData('cargo', '');
            setData('perfil_nombre', '');
            setData('perfil', '');
        }
        setCargoBaseEditado(true);
    };

    const setFechaContratoPrincipal = (field: 'fecha_inicio' | 'fecha_fin', value: string) => {
        if (contratoPrincipal) {
            setContratoField(contratoPrincipal.id, field, value);
            return;
        }

        setData(field === 'fecha_inicio' ? 'fecha_ingreso_empresa' : 'fecha_retiro_empresa', value);
    };

    // Muestra la sección SENA solo cuando el tipo de contrato es de aprendiz
    const tipoContratoActivo = nuevoTipoContrato || data.tipo_contrato || '';
    const esAprendizSena = tipoContratoActivo.toUpperCase().includes('APRENDIZ');
    const fechaRetiroColaborador = data.fecha_retiro_empresa || (colaborador.fecha_retiro_empresa as string | null);
    const mostrarMotivoRetiro = Boolean(fechaRetiroColaborador && fechaRetiroColaborador <= hoyISO);
    const fechaMinimaReingreso = fechaLimiteNuevoContrato ? sumarUnDia(fechaLimiteNuevoContrato) : undefined;

    const existing = (key: string) => (colaborador?.[key] as { path: string; fecha: string | null }[]) ?? [];

    const perfilNombreGuardado = (
        nombreGuardado: string | null | undefined,
        cargo: string,
        observaciones: string | null | undefined,
    ) => {
        if (nombreGuardado) return nombreGuardado;
        if (observaciones && catalogos.perfilesCargos[cargo] === observaciones) return cargo;

        return Object.entries(catalogos.perfilesCargos).find(([, value]) => value === observaciones)?.[0] ?? '';
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        const contratoActivoSinInicio = historialContratos.find((contrato) => {
            if (contrato.estado !== 'activo' || !contrato.fecha_inicio) return false;
            if (contrato.id === contratoPrincipal?.id) return !data.fecha_ingreso_empresa;

            return !contratosEditables.find((editable) => editable.id === contrato.id)?.fecha_inicio;
        });

        if (contratoActivoSinInicio && !confirmarEliminacionContrato(contratoActivoSinInicio)) return;

        const registrarCargoInicial =
            cargosEditables.length === 0 && cargoBaseEditado && !deseaCambioCargoArea && !esNuevoContrato;
        transform((formData) => ({
            ...formData,
            _method: 'PATCH',
            redirect_to: redirectTo ?? '',
            es_nuevo_contrato: esNuevoContrato ? '1' : '0',
            fecha_finalizacion: cambioEstado && !formData.is_active ? formData.fecha_finalizacion : '',
            registrar_cargo_inicial: registrarCargoInicial ? '1' : '0',
            perfil_nombre: formData.perfil_nombre ?? '',
            nuevo_fecha_inicio: esNuevoContrato ? nuevoFechaInicio : '',
            nuevo_fecha_fin: esNuevoContrato ? nuevoFechaFin : '',
            nuevo_tipo_contrato: esNuevoContrato ? nuevoTipoContrato : '',
            nuevo_tipo_contrato_otro: esNuevoContrato ? nuevoTipoContratoOtro : '',
            nuevo_area: esNuevoContrato ? (formData.area ?? '') : '',
            nuevo_cargo: esNuevoContrato ? (formData.cargo ?? '') : '',
            forzar_nuevo_cargo: deseaCambioCargoArea ? '1' : '0',
            cargo_fecha_inicio: deseaCambioCargoArea
                ? !esNuevoContrato
                    ? (contratoPrincipal?.fecha_inicio ?? formData.fecha_ingreso_empresa ?? '')
                    : nuevoFechaInicio
                : esNuevoContrato
                  ? nuevoFechaInicio
                  : registrarCargoInicial
                    ? (contratoPrincipal?.fecha_inicio ?? formData.fecha_ingreso_empresa ?? '')
                    : '',
            perfil: formData.perfil ?? '',
            contratos_editados: JSON.stringify(
                contratosEditables.filter((contrato) => contrato.puede_editar),
            ),
            cargos_editados: JSON.stringify(cargosEditables),
        }));
        post(route('gente.colaboradores.paso3.update', colaborador.id), { forceFormData: true });
    };

    return (
        <form onSubmit={submit} className="grid gap-6">
            {/* 1. CENTRO: Centro de trabajo y ubicación */}
            <SeccionCard icon={Building2} titulo="Centro" subtitulo="Centro de trabajo y ubicación" tono="azul">
                <div className="grid gap-4 sm:grid-cols-2">
                    <SelectSimpleConOtro
                        id="centro"
                        label="Centro"
                        options={catalogos.centrosOpciones}
                        value={data.centro}
                        otroValue={data.centro_otro}
                        onValueChange={(value) => setData('centro', value)}
                        onOtroChange={(value) => setData('centro_otro', value)}
                        otroPlaceholder="Escribe el centro"
                        error={errors.centro}
                        otroError={errors.centro_otro}
                        disabled={processing}
                    />
                    <SelectSimpleConOtro
                        id="centro_trabajo"
                        label="Centro de trabajo"
                        options={catalogos.centrosTrabajOpciones}
                        value={data.centro_trabajo}
                        otroValue={data.centro_trabajo_otro}
                        onValueChange={(value) => setData('centro_trabajo', value)}
                        onOtroChange={(value) => setData('centro_trabajo_otro', value)}
                        otroPlaceholder="Escribe el centro de trabajo"
                        error={errors.centro_trabajo}
                        otroError={errors.centro_trabajo_otro}
                        disabled={processing}
                    />
                </div>
            </SeccionCard>

            <SeccionCard icon={Briefcase} titulo="Perfil" subtitulo="Perfil asignado al colaborador" tono="azul">
                <div>
                    <Label htmlFor="perfil_configuracion">Perfil</Label>
                    <Select value={data.perfil_configuracion} onValueChange={(value) => setData('perfil_configuracion', value)} disabled={processing}>
                        <SelectTrigger id="perfil_configuracion">
                            <SelectValue placeholder="Selecciona un perfil" />
                        </SelectTrigger>
                        <SelectContent>
                            {catalogos.perfilOpciones.map((perfil) => (
                                <SelectItem key={perfil} value={perfil}>
                                    {perfil}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={errors.perfil_configuracion} />
                </div>
            </SeccionCard>

            {/* 2. CONTRATO: Tipo de contrato, fechas y condiciones */}
            <SeccionCard icon={FileText} titulo="Contrato" subtitulo="Tipo de contrato, fechas y condiciones" tono="azul">
                <div className="space-y-4">
                    {cambioEstado && (
                        <div className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700/50 dark:bg-amber-950/20 dark:text-amber-200">
                            {data.is_active
                                ? 'El reingreso creará un contrato y un cargo nuevos; la fecha de inicio debe ser posterior a la finalización anterior.'
                                : 'Al guardar, el contrato quedará finalizado y el colaborador inactivo. Registra la fecha real de finalización.'}
                        </div>
                    )}
                    {/* Contrato 1 */}
                    <div className="grid gap-4 rounded-lg border p-4 sm:grid-cols-3">
                        <div className="flex items-center justify-between border-b pb-2 sm:col-span-3">
                            <span className="text-foreground text-xs font-bold">Contrato 1</span>
                            {contratoPrincipal?.puede_eliminar && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-muted-foreground hover:text-destructive h-7 gap-1 px-2 text-xs"
                                    title="Eliminar Contrato 1"
                                    onClick={() => {
                                        if (!confirmarEliminacionContrato(contratoPrincipal)) return;
                                        router.delete(
                                            route('gente.contratos.historial.destroy', {
                                                colaborador: colaborador.id,
                                                contrato: contratoPrincipal.id,
                                            }),
                                            {
                                                preserveScroll: true,
                                                preserveState: false,
                                            },
                                        );
                                    }}
                                    disabled={processing}
                                >
                                    <Trash2 className="size-3.5" />
                                    Eliminar
                                </Button>
                            )}
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="fecha_ingreso_empresa">Fecha inicio</Label>
                            <Input
                                id="fecha_ingreso_empresa"
                                type="date"
                                value={data.fecha_ingreso_empresa ?? ''}
                                onChange={(e) => setFechaContratoPrincipal('fecha_inicio', e.target.value)}
                                disabled={processing || !puedeEditarContratoPrincipal}
                            />
                            <InputError message={errors.fecha_ingreso_empresa} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="fecha_retiro_empresa">Fecha fin de contrato</Label>
                            <Input
                                id="fecha_retiro_empresa"
                                type="date"
                                value={data.fecha_retiro_empresa ?? ''}
                                onChange={(e) => setFechaContratoPrincipal('fecha_fin', e.target.value)}
                                disabled={processing || !puedeEditarContratoPrincipal}
                            />
                            <InputError message={errors.fecha_retiro_empresa} />
                        </div>

                        {cambioEstado && !data.is_active && (
                            <div className="grid gap-2 sm:col-span-3">
                                <Label htmlFor="fecha_finalizacion">Fecha real de finalización</Label>
                                <Input
                                    id="fecha_finalizacion"
                                    type="date"
                                    value={data.fecha_finalizacion}
                                    onChange={(e) => setData('fecha_finalizacion', e.target.value)}
                                    max={hoyISO}
                                    disabled={processing}
                                    required
                                />
                                <InputError message={errors.fecha_finalizacion} />
                            </div>
                        )}

                        <div className="grid gap-2 sm:col-span-3">
                            <SelectSimpleConOtro
                                id="tipo_contrato"
                                label="Tipo de contrato"
                                required={
                                    historialContratos.length === 0 &&
                                    !esNuevoContrato &&
                                    (redirectTo === 'contratos' || Boolean(data.fecha_ingreso_empresa || data.fecha_retiro_empresa))
                                }
                                options={catalogos.tiposContrato}
                                value={data.tipo_contrato}
                                otroValue={data.tipo_contrato_otro ?? ''}
                                onValueChange={(value) => setData('tipo_contrato', value)}
                                onOtroChange={(value) => setData('tipo_contrato_otro', value)}
                                otroPlaceholder="Escribe el tipo de contrato"
                                error={errors.tipo_contrato}
                                otroError={errors.tipo_contrato_otro}
                                disabled={processing || !puedeEditarContratoPrincipal}
                            />
                        </div>

                        {mostrarMotivoRetiro && (
                            <>
                                <div className="grid gap-2 sm:col-span-3">
                                    <Label htmlFor="motivo_retiro">Motivo de retiro</Label>
                                    <Select
                                        value={data.motivo_retiro}
                                        onValueChange={(value) => setData('motivo_retiro', value)}
                                        disabled={processing}
                                    >
                                        <SelectTrigger id="motivo_retiro">
                                            <SelectValue placeholder="Selecciona el motivo" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {catalogos.motivosRetiro.map((motivo) => (
                                                <SelectItem key={motivo} value={motivo}>
                                                    {motivo}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={errors.motivo_retiro} />
                                </div>
                                <div className="grid gap-2 sm:col-span-3">
                                    <Label htmlFor="motivo_retiro_observaciones">Observaciones</Label>
                                    <Textarea
                                        id="motivo_retiro_observaciones"
                                        value={data.motivo_retiro_observaciones ?? ''}
                                        onChange={(e) => setData('motivo_retiro_observaciones', e.target.value)}
                                        placeholder="Observaciones sobre el motivo de retiro..."
                                        disabled={processing}
                                        rows={3}
                                    />
                                    <InputError message={errors.motivo_retiro_observaciones} />
                                </div>
                            </>
                        )}
                    </div>

                    {/* Historial de contratos posteriores (Contrato 2, 3...) */}
                    {contratosEditables.length > 0 && (
                        <div className="space-y-4">
                            {contratosEditables.map((c, i) => (
                                <div key={c.id} className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                                    <div className="flex items-center justify-between border-b pb-2 sm:col-span-2">
                                        <span className="text-foreground text-xs font-bold">Contrato {i + 2}</span>
                                        {c.puede_eliminar && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="text-muted-foreground hover:text-destructive h-7 gap-1 px-2 text-xs"
                                                title={`Eliminar Contrato ${i + 2}`}
                                                onClick={() => {
                                                    if (!confirmarEliminacionContrato(c)) return;
                                                    setContratosEditables((prev) =>
                                                        prev.filter((item) => item.id !== c.id),
                                                    );
                                                    router.delete(
                                                        route('gente.contratos.historial.destroy', {
                                                            colaborador: colaborador.id,
                                                            contrato: c.id,
                                                        }),
                                                        {
                                                            preserveScroll: true,
                                                            preserveState: false,
                                                        },
                                                    );
                                                }}
                                                disabled={processing}
                                            >
                                                <Trash2 className="size-3.5" />
                                                Eliminar
                                            </Button>
                                        )}
                                    </div>
                                    <div className="grid gap-2">
                                        <Label>Fecha inicio</Label>
                                        <Input
                                            type="date"
                                            value={c.fecha_inicio ?? ''}
                                            onChange={(e) => setContratoField(c.id, 'fecha_inicio', e.target.value)}
                                            disabled={processing || !c.puede_editar}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label>Fecha finalización</Label>
                                        <Input
                                            type="date"
                                            value={c.fecha_fin ?? ''}
                                            onChange={(e) => setContratoField(c.id, 'fecha_fin', e.target.value)}
                                            disabled={processing || !c.puede_editar}
                                        />
                                    </div>
                                    <div className="grid gap-2 sm:col-span-2">
                                        <SelectSimpleConOtro
                                            id={`tipo_contrato_historial_${c.id}`}
                                            label="Tipo de contrato"
                                            options={catalogos.tiposContrato}
                                            value={c.tipo_contrato}
                                            otroValue={c.tipo_contrato_otro ?? ''}
                                            onValueChange={(v) => setContratoField(c.id, 'tipo_contrato', v)}
                                            onOtroChange={(v) => setContratoField(c.id, 'tipo_contrato_otro', v)}
                                            otroPlaceholder="Escribe el tipo de contrato"
                                            disabled={processing || !c.puede_editar}
                                        />
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    {/* Checkbox agregar nuevo contrato */}
                    {historialContratos.length > 0 && (!cambioEstado || data.is_active) && (
                        <div className="flex items-center gap-2 rounded-lg border border-dashed border-amber-300 bg-amber-50/50 px-3 py-2 sm:col-span-2 dark:border-amber-700/40 dark:bg-amber-950/10">
                            <Checkbox
                                id="es_nuevo_contrato"
                                checked={esNuevoContrato}
                                onCheckedChange={(checked) => {
                                    setEsNuevoContrato(checked === true);
                                }}
                                disabled={processing || esReingreso || cambioEstado}
                            />
                            <Label htmlFor="es_nuevo_contrato" className="cursor-pointer text-sm font-medium text-amber-800 dark:text-amber-300">
                                {esReingreso
                                    ? 'Registrar nuevo contrato por reingreso'
                                    : '¿Desea agregar nuevo contrato?'}
                            </Label>
                        </div>
                    )}

                    {esNuevoContrato && (
                        <div className="space-y-4 rounded-xl border border-amber-200 bg-amber-50/20 p-4 sm:col-span-2 dark:border-amber-800/30 dark:bg-amber-950/10">
                            <p className="text-xs font-semibold tracking-wider text-amber-900 uppercase dark:text-amber-200">
                                Datos del nuevo contrato
                            </p>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="nuevo_fecha_inicio">Fecha inicio</Label>
                                    <Input
                                        id="nuevo_fecha_inicio"
                                        type="date"
                                        value={nuevoFechaInicio ?? ''}
                                        onChange={(e) => setNuevoFechaInicio(e.target.value)}
                                        min={esReingreso ? fechaMinimaReingreso : undefined}
                                        disabled={processing}
                                    />
                                    {esReingreso && fechaLimiteNuevoContrato && fechaMinimaReingreso && (
                                        <p className="text-muted-foreground text-xs">
                                            Fecha límite del contrato anterior: {mostrarFecha(fechaLimiteNuevoContrato)}. El nuevo contrato debe iniciar desde el{' '}
                                            {mostrarFecha(fechaMinimaReingreso)}.
                                        </p>
                                    )}
                                    <InputError message={errors.nuevo_fecha_inicio} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="nuevo_fecha_fin">Fecha fin de contrato</Label>
                                    <Input
                                        id="nuevo_fecha_fin"
                                        type="date"
                                        value={nuevoFechaFin ?? ''}
                                        onChange={(e) => setNuevoFechaFin(e.target.value)}
                                        disabled={processing}
                                    />
                                    <InputError message={errors.nuevo_fecha_fin} />
                                </div>

                                <div className="grid gap-2 sm:col-span-2">
                                    <SelectSimpleConOtro
                                        id="nuevo_tipo_contrato"
                                        label="Tipo de contrato (nuevo)"
                                        required
                                        options={catalogos.tiposContrato}
                                        value={nuevoTipoContrato}
                                        otroValue={nuevoTipoContratoOtro ?? ''}
                                        onValueChange={setNuevoTipoContrato}
                                        onOtroChange={setNuevoTipoContratoOtro}
                                        otroPlaceholder="Escribe el tipo de contrato"
                                        error={errors.nuevo_tipo_contrato}
                                        otroError={errors.nuevo_tipo_contrato_otro}
                                        disabled={processing}
                                    />
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            </SeccionCard>

            {/* 3. CARGO Y ÁREA: Debajo de las tarjetas Centro y Contrato */}
            <SeccionCard icon={Briefcase} titulo="Cargo y Área" subtitulo="Área, dependencia, cargo y cambio de asignación" tono="verde">
                <div className="grid gap-4">
                    {/* Campos editables de los cargos registrados */}
                    {cargosEditables.length > 0 ? (
                        <div className="space-y-4">
                            <InputError message={errors.cargos_editados} />
                            {cargosEditables.map((c, i) => (
                                <div key={c.id} className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                                    <div className="flex items-center justify-between border-b pb-2 sm:col-span-2">
                                        <div className="flex items-center gap-2">
                                            <span className="text-foreground text-xs font-bold">Cargo {i + 1}</span>
                                            <span
                                                className={
                                                    c.estado === 'ACTIVO'
                                                        ? 'rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300'
                                                        : 'bg-muted text-muted-foreground rounded-full px-2 py-0.5 text-[11px] font-semibold'
                                                }
                                            >
                                                {c.estado === 'ACTIVO' ? 'Activo' : 'Inactivo'}
                                            </span>
                                        </div>
                                        {cargosEditables.length > 1 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                className="text-muted-foreground hover:text-destructive h-7 gap-1 px-2 text-xs"
                                                title={`Eliminar Cargo ${i + 1}`}
                                                onClick={() => {
                                                    if (!confirm(`¿Eliminar el registro de Cargo ${i + 1} ("${c.cargo}")?`)) return;
                                                    setCargosEditables((prev) => prev.filter((item) => item.id !== c.id));
                                                    router.delete(
                                                        route('gente.colaboradores.cargos.destroy', { colaborador: colaborador.id, cargo: c.id }),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    );
                                                }}
                                                disabled={processing}
                                            >
                                                <Trash2 className="size-3.5" />
                                                Eliminar
                                            </Button>
                                        )}
                                    </div>

                                    <div className="grid gap-2">
                                        <Label>Área o dependencia</Label>
                                        <Select
                                            value={c.area?.trim().toLocaleUpperCase() ?? catalogos.areasPorCargo[c.cargo]?.trim().toLocaleUpperCase() ?? areaPorDefecto}
                                            onValueChange={(value) => {
                                                setCargoField(c.id, 'area', value);
                                                if (c.cargo && catalogos.areasPorCargo[c.cargo] !== value) {
                                                    setCargoField(c.id, 'cargo', '');
                                                    setCargoField(c.id, 'perfil_nombre', '');
                                                    setCargoField(c.id, 'perfil', '');
                                                }
                                            }}
                                            disabled={processing}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Selecciona el área" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {catalogos.areasOpciones.map((area) => <SelectItem key={area} value={area}>{area}</SelectItem>)}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label>Cargo</Label>
                                        <CargoCombobox
                                            id={`cargo_hist_${c.id}`}
                                            value={c.cargo}
                                            onChange={(value) => {
                                                setCargoField(c.id, 'cargo', value);
                                                const perfil = catalogos.perfilesCargos[value] ?? '';
                                                setCargoField(c.id, 'perfil_nombre', perfil ? value : '');
                                                setCargoField(c.id, 'perfil', perfil);
                                            }}
                                            cargos={catalogos.cargos}
                                            area={c.area?.trim().toLocaleUpperCase() ?? catalogos.areasPorCargo[c.cargo]?.trim().toLocaleUpperCase() ?? areaPorDefecto}
                                            areasPorCargo={catalogos.areasPorCargo}
                                            disabled={processing}
                                        />
                                        {catalogos.perfilesCargos[c.cargo] && (
                                            <p className="text-muted-foreground bg-muted/50 rounded-md px-3 py-2 text-xs leading-relaxed whitespace-pre-line">
                                                {catalogos.perfilesCargos[c.cargo]}
                                            </p>
                                        )}
                                    </div>

                                    <div className="grid gap-2 sm:col-span-2">
                                        <Label htmlFor={`perfil_cargo_${c.id}`}>Perfil / Funciones del cargo</Label>
                                        <PerfilCargoSelect
                                            id={`perfil_cargo_${c.id}`}
                                            value={perfilNombreGuardado(c.perfil_nombre, c.cargo, c.perfil)}
                                            perfilesCargos={catalogos.perfilesCargos}
                                            onChange={(nombre, observaciones) => {
                                                setCargoField(c.id, 'perfil_nombre', nombre);
                                                setCargoField(c.id, 'perfil', observaciones);
                                            }}
                                            disabled={processing}
                                        />
                                        {c.perfil && (
                                            <p className="text-muted-foreground bg-muted/50 rounded-md px-3 py-2 text-xs leading-relaxed whitespace-pre-line">
                                                {c.perfil}
                                            </p>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        /* Si no hay registros de historial de cargos aún, mostrar card con el mismo estilo */
                        <div className="grid gap-4 rounded-lg border p-4 sm:grid-cols-2">
                            <div className="border-b pb-2 sm:col-span-2">
                                <span className="text-foreground text-xs font-bold">Cargo 1</span>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="area">Área o dependencia</Label>
                                <Select
                                    value={data.area}
                                    onValueChange={(value) => {
                                        cambiarAreaBase(value);
                                    }}
                                    disabled={processing}
                                >
                                    <SelectTrigger id="area">
                                        <SelectValue placeholder="Selecciona el área" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {catalogos.areasOpciones.map((area) => <SelectItem key={area} value={area}>{area}</SelectItem>)}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.area} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="cargo">Cargo</Label>
                                <CargoCombobox
                                    id="cargo"
                                    value={data.cargo ?? ''}
                                    onChange={(value) => {
                                        setData('cargo', value);
                                        const perfil = catalogos.perfilesCargos[value] ?? '';
                                        setData('perfil_nombre', perfil ? value : '');
                                        setData('perfil', perfil);
                                        setCargoBaseEditado(true);
                                    }}
                                    cargos={catalogos.cargos}
                                    area={data.area}
                                    areasPorCargo={catalogos.areasPorCargo}
                                    disabled={processing}
                                />
                                <InputError message={errors.cargo} />
                            </div>
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="cargo_base_perfil">Perfil / Funciones del cargo</Label>
                                <PerfilCargoSelect
                                    id="cargo_base_perfil"
                                    value={perfilNombreGuardado(data.perfil_nombre, data.cargo, data.perfil)}
                                    perfilesCargos={catalogos.perfilesCargos}
                                    onChange={(nombre, observaciones) => {
                                        setData('perfil_nombre', nombre);
                                        setData('perfil', observaciones);
                                        setCargoBaseEditado(true);
                                    }}
                                    disabled={processing}
                                />
                                {data.perfil && (
                                    <p className="text-muted-foreground bg-muted/50 rounded-md px-3 py-2 text-xs leading-relaxed whitespace-pre-line">
                                        {data.perfil}
                                    </p>
                                )}
                                <InputError message={errors.perfil} />
                            </div>
                        </div>
                    )}

                    {/* Checkbox para cambio de cargo y/o área */}
                    <div className="flex items-center gap-2 rounded-lg border border-dashed border-emerald-300 bg-emerald-50/50 p-3 dark:border-emerald-700/40 dark:bg-emerald-950/10">
                        <Checkbox
                            id="desea_cambio_cargo_area"
                            checked={deseaCambioCargoArea}
                            onCheckedChange={(checked) => {
                                const isChecked = checked === true;
                                setDeseaCambioCargoArea(isChecked);
                                if (!isChecked) {
                                    setData((prev) => ({
                                        ...prev,
                                        cargo_fecha_inicio: '',
                                    }));
                                }
                            }}
                            disabled={processing}
                        />
                        <div>
                            <Label
                                htmlFor="desea_cambio_cargo_area"
                                className="cursor-pointer text-sm font-semibold text-emerald-900 dark:text-emerald-200"
                            >
                                ¿Desea realizar un cambio de cargo y/o área?
                            </Label>
                        </div>
                    </div>

                    {/* Si está activo el check, mostrar los campos para el nuevo cargo y su fecha efectiva */}
                    {deseaCambioCargoArea && (
                        <div className="grid gap-4 border-l-2 border-emerald-400 pl-3 sm:grid-cols-2 dark:border-emerald-500/40">
                            {!esNuevoContrato && (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor="nueva_area_cambio">Nueva área o dependencia</Label>
                                        <Select
                                            value={data.area}
                                            onValueChange={cambiarAreaBase}
                                            disabled={processing}
                                        >
                                            <SelectTrigger id="nueva_area_cambio">
                                                <SelectValue placeholder="Selecciona el área" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {catalogos.areasOpciones.map((area) => <SelectItem key={area} value={area}>{area}</SelectItem>)}
                                            </SelectContent>
                                        </Select>
                                        <InputError message={errors.area} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="nuevo_cargo_cambio">Nuevo cargo</Label>
                                        <CargoCombobox
                                            id="nuevo_cargo_cambio"
                                            value={data.cargo ?? ''}
                                            onChange={(value) => {
                                                setData('cargo', value);
                                                const perfil = catalogos.perfilesCargos[value] ?? '';
                                                setData('perfil_nombre', perfil ? value : '');
                                                setData('perfil', perfil);
                                            }}
                                            cargos={catalogos.cargos}
                                            area={data.area}
                                            areasPorCargo={catalogos.areasPorCargo}
                                            disabled={processing}
                                        />
                                        {catalogos.perfilesCargos[data.cargo ?? ''] && (
                                            <p className="text-muted-foreground bg-muted/50 rounded-md px-3 py-2 text-xs leading-relaxed whitespace-pre-line">
                                                {catalogos.perfilesCargos[data.cargo ?? '']}
                                            </p>
                                        )}
                                        <InputError message={errors.cargo} />
                                    </div>

                                    {/* Perfil del cambio de cargo */}
                                    <div className="grid gap-2">
                                        <Label htmlFor="nuevo_cargo_cambio_perfil">Perfil / Funciones del cargo</Label>
                                        <PerfilCargoSelect
                                            id="nuevo_cargo_cambio_perfil"
                                            value={perfilNombreGuardado(data.perfil_nombre, data.cargo, data.perfil)}
                                            perfilesCargos={catalogos.perfilesCargos}
                                            onChange={(nombre, observaciones) => {
                                                setData('perfil_nombre', nombre);
                                                setData('perfil', observaciones);
                                            }}
                                            disabled={processing}
                                        />
                                        {data.perfil && (
                                            <div className="relative">
                                                <p className="text-muted-foreground bg-muted/50 rounded-md px-3 py-2 pr-8 text-xs leading-relaxed whitespace-pre-line">
                                                    {data.perfil}
                                                </p>
                                                <button
                                                    type="button"
                                                    className="text-muted-foreground hover:text-destructive absolute top-1.5 right-1.5 rounded p-0.5"
                                                    title="Quitar perfil"
                                                    onClick={() => {
                                                        setData('perfil_nombre', '');
                                                        setData('perfil', '');
                                                    }}
                                                >
                                                    <X className="size-3.5" />
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </>
                            )}

                            {!esNuevoContrato ? (
                                <div className="rounded-lg bg-muted/40 p-2 text-xs text-muted-foreground sm:col-span-2">
                                    La fecha efectiva del cambio se calculará automáticamente a partir de la fecha del contrato vigente.
                                </div>
                            ) : (
                                <div className="rounded-lg bg-emerald-50/50 p-2 text-xs text-emerald-800 sm:col-span-2 dark:bg-emerald-950/20 dark:text-emerald-300">
                                    Se aplicará el nuevo cargo y área con la fecha de inicio del nuevo contrato (
                                    {nuevoFechaInicio || 'indicada en la tarjeta Contrato'}). No se requiere fecha adicional.
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </SeccionCard>

            {/* 4. INFORMACIÓN APRENDIZ SENA */}
            {esAprendizSena && (
                <SeccionCard
                    icon={GraduationCap}
                    titulo="Información aprendiz "
                    tono="verde"
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="sena_especialidad">Especialidad o programa de formación</Label>
                            <Input
                                id="sena_especialidad"
                                value={data.sena_especialidad ?? ''}
                                onChange={(e) => setData('sena_especialidad', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.sena_especialidad} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="sena_numero_grupo">Número de grupo</Label>
                            <Input
                                id="sena_numero_grupo"
                                type="number"
                                value={data.sena_numero_grupo ?? ''}
                                onChange={(e) => setData('sena_numero_grupo', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.sena_numero_grupo} />
                        </div>
                        <ExternalSelect
                            label="Institución de formación"
                            value={data.sena_institucion ?? ''}
                            onValueChange={(value) => setData('sena_institucion', value)}
                            fetchUrl={route('gente.colaboradores.referencias.instituciones-sena')}
                            error={errors.sena_institucion}
                            disabled={processing}
                        />
                        <div className="grid gap-2">
                            <Label htmlFor="sena_nit">NIT</Label>
                            <Input
                                id="sena_nit"
                                value={data.sena_nit ?? ''}
                                onChange={(e) => setData('sena_nit', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.sena_nit} />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="sena_centro_formacion">Centro de formación</Label>
                            <Input
                                id="sena_centro_formacion"
                                value={data.sena_centro_formacion ?? ''}
                                onChange={(e) => setData('sena_centro_formacion', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.sena_centro_formacion} />
                        </div>
                    </div>
                    <div className="mt-4">
                        <SimpleFileField
                            label="Carta de presentación"
                            files={data.documento_sena_carta_presentacion}
                            existing={existing('documento_sena_carta_presentacion')}
                            onChange={(files) => setData('documento_sena_carta_presentacion', files)}
                            error={errorDeArchivo(errors, 'documento_sena_carta_presentacion')}
                            disabled={processing}
                        />
                    </div>
                </SeccionCard>
            )}

            {/* 5. CÓDIGO QR SKAP */}
            <SeccionCard icon={QrCode} titulo="Código QR SKAP" tono="verde">
                <div className="flex flex-col items-center gap-4 sm:flex-row sm:items-start">
                    <div className="grid w-full max-w-xs gap-2">
                        <Label htmlFor="codigo_qr_skap">Número de código</Label>
                        <Input
                            id="codigo_qr_skap"
                            value={data.codigo_qr_skap ?? ''}
                            onChange={(e) => setData('codigo_qr_skap', e.target.value)}
                            disabled={processing}
                        />
                        <InputError message={errors.codigo_qr_skap} />
                    </div>
                    <div className="border-border bg-card flex flex-col items-center gap-2 rounded-xl border p-3 shared-card">
                        {data.codigo_qr_skap ? (
                            <QRCodeSVG value={data.codigo_qr_skap} size={100} />
                        ) : (
                            <div className="text-muted-foreground flex size-[100px] items-center justify-center text-center text-xs">Sin código</div>
                        )}
                    </div>
                </div>
            </SeccionCard>

            {/* 6. VACACIONES */}
            <SeccionCard icon={Umbrella} titulo="Vacaciones" tono="azul">
                <div className="grid gap-4">
                    <PillToggle
                        label="Vacaciones"
                        value={data.vacaciones_aplica}
                        onChange={(value) => setData('vacaciones_aplica', value)}
                        disabled={processing}
                        options={[
                            { value: 'no_aplica', label: 'No aplica' },
                            { value: 'aplica', label: 'Aplica' },
                        ]}
                    />
                    {data.vacaciones_aplica === 'aplica' && (
                        <div className="grid gap-4 border-l-2 border-emerald-300 pl-4 sm:grid-cols-2 dark:border-emerald-500/30">
                            <div className="grid gap-2">
                                <Label htmlFor="vacaciones_fecha_desde">Fecha desde</Label>
                                <Input
                                    id="vacaciones_fecha_desde"
                                    type="date"
                                    min={minDateFor(colaborador.vacaciones_fecha_desde)}
                                    value={data.vacaciones_fecha_desde ?? ''}
                                    onChange={(e) => setData('vacaciones_fecha_desde', e.target.value)}
                                    disabled={processing}
                                />
                                <InputError message={errors.vacaciones_fecha_desde} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="vacaciones_fecha_hasta">Fecha hasta</Label>
                                <Input
                                    id="vacaciones_fecha_hasta"
                                    type="date"
                                    min={minDateFor(colaborador.vacaciones_fecha_hasta)}
                                    value={data.vacaciones_fecha_hasta ?? ''}
                                    onChange={(e) => setData('vacaciones_fecha_hasta', e.target.value)}
                                    disabled={processing}
                                />
                                <InputError message={errors.vacaciones_fecha_hasta} />
                            </div>
                        </div>
                    )}
                    <div className="border-border grid gap-2 border-t pt-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="vacaciones_pagadas_fecha_desde">Vacaciones pagadas — desde</Label>
                            <Input
                                id="vacaciones_pagadas_fecha_desde"
                                type="date"
                                min={minDateFor(colaborador.vacaciones_pagadas_fecha_desde)}
                                value={data.vacaciones_pagadas_fecha_desde ?? ''}
                                onChange={(e) => setData('vacaciones_pagadas_fecha_desde', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.vacaciones_pagadas_fecha_desde} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="vacaciones_pagadas_fecha_hasta">Vacaciones pagadas — hasta</Label>
                            <Input
                                id="vacaciones_pagadas_fecha_hasta"
                                type="date"
                                min={minDateFor(colaborador.vacaciones_pagadas_fecha_hasta)}
                                value={data.vacaciones_pagadas_fecha_hasta ?? ''}
                                onChange={(e) => setData('vacaciones_pagadas_fecha_hasta', e.target.value)}
                                disabled={processing}
                            />
                            <InputError message={errors.vacaciones_pagadas_fecha_hasta} />
                        </div>
                    </div>
                </div>
            </SeccionCard>

            <div className="flex justify-between">
                <Button type="button" variant="outline" onClick={onBack} disabled={processing}>
                    <ArrowLeft className="size-4" />
                    Anterior
                </Button>
                <Button type="submit" disabled={processing}>
                    {processing && <LoaderCircle className="size-4 animate-spin" />}
                    {esReingreso ? 'Confirmar reingreso' : 'Siguiente'}
                    <ArrowRight className="size-4" />
                </Button>
            </div>
        </form>
    );
}

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { LoaderCircle, Pencil, Plus, Trash2 } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

/* ── Tipos ─────────────────────────────────────────────────────────────── */

interface OpcionItem {
    id: number;
    nombre: string;
    es_personalizado: boolean;
}

interface CategoriaData {
    etiqueta: string;
    opciones: OpcionItem[];
}

interface CargoItem {
    id: number;
    nombre: string;
    area: string | null;
    valor_cvd: number | null;
}

interface PerfilItem {
    id: number;
    nombre: string;
    observaciones: string;
}

interface Props {
    tiposDocumento: OpcionItem[];
    opcionesPorCategoria: Record<string, CategoriaData>;
    cargos: CargoItem[];
    perfilesCargos: PerfilItem[];
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Gente', href: '/modules/gente' },
    { title: 'Configuración del formulario', href: '/modules/gente/configuracion-catalogo' },
];

/* ── Componente de tabla reutilizable ──────────────────────────────────── */

function TablaOpciones({
    titulo,
    opciones,
    categoria,
    rutaStore,
    rutaUpdate,
    rutaDestroy,
    campoExtra,
}: {
    titulo: string;
    opciones: OpcionItem[];
    categoria?: string;
    rutaStore: string;
    rutaUpdate: (id: number) => string;
    rutaDestroy: (id: number) => string;
    campoExtra?: { label: string; name: string; tipo: 'input' | 'textarea' };
}) {
    const [editando, setEditando] = useState<OpcionItem | null>(null);
    const [errorEliminar, setErrorEliminar] = useState<string | null>(null);
    const [crearAbierto, setCrearAbierto] = useState(false);

    const formCrear = useForm<Record<string, string>>({
        nombre: '',
        ...(categoria ? { categoria } : {}),
        ...(campoExtra ? { [campoExtra.name]: '' } : {}),
    });
    const formEditar = useForm<Record<string, string>>({ nombre: '', ...(campoExtra ? { [campoExtra.name]: '' } : {}) });

    const handleCrear: FormEventHandler = (e) => {
        e.preventDefault();
        formCrear.post(rutaStore, {
            preserveScroll: true,
            onSuccess: () => {
                formCrear.reset();
                setCrearAbierto(false);
            },
        });
    };

    const handleEditar: FormEventHandler = (e) => {
        e.preventDefault();
        if (!editando) return;
        formEditar.patch(rutaUpdate(editando.id), {
            preserveScroll: true,
            onSuccess: () => setEditando(null),
        });
    };

    const handleEliminar = (opcion: OpcionItem) => {
        const detalle = titulo === 'ARL'
            ? 'Si está asignada a colaboradores, primero tendrás que cambiar su ARL.'
            : titulo === 'Área / Dependencia'
                ? 'OPERATIVA y ADMINISTRATIVA no se pueden eliminar mientras estén asignadas.'
                : titulo === 'Centro'
                    ? 'UC y UD no se pueden eliminar mientras tengan registros asociados.'
                    : 'Los registros que la usaban quedarán sin ese valor.';
        if (!confirm(`¿Eliminar "${opcion.nombre}"? ${detalle}`)) return;
        setErrorEliminar(null);
        router.delete(rutaDestroy(opcion.id), {
            preserveScroll: true,
            onError: (errors) => {
                setErrorEliminar(errors.opcionCatalogo ?? 'No se pudo eliminar la opción.');
            },
        });
    };

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <h3 className="text-sm font-semibold text-foreground">{titulo}</h3>

                {/* Botón agregar */}
                <Dialog open={crearAbierto} onOpenChange={setCrearAbierto}>
                    <DialogTrigger asChild>
                        <Button size="sm" variant="outline" className="gap-1.5">
                            <Plus className="size-3.5" />
                            Agregar
                        </Button>
                    </DialogTrigger>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>Agregar opción — {titulo}</DialogTitle>
                            <DialogDescription className="text-xs">
                                {titulo === 'Área / Dependencia'
                                    ? 'Solo se admiten OPERATIVA y ADMINISTRATIVA para mantener los cálculos.'
                                    : 'La nueva opción quedará disponible inmediatamente en los formularios.'}
                            </DialogDescription>
                        </DialogHeader>
                        <form onSubmit={handleCrear} className="space-y-4 pt-2">
                            <div className="grid gap-2">
                                <Label htmlFor={`crear_nombre_${titulo}`}>Nombre</Label>
                                <Input
                                    id={`crear_nombre_${titulo}`}
                                    value={formCrear.data.nombre}
                                    onChange={(e) => formCrear.setData('nombre', e.target.value)}
                                    maxLength={100}
                                    disabled={formCrear.processing}
                                    autoFocus
                                />
                                <InputError message={formCrear.errors.nombre} />
                                <InputError message={formCrear.errors.categoria} />
                            </div>
                            {campoExtra && (
                                <div className="grid gap-2">
                                    <Label htmlFor={`crear_extra_${titulo}`}>{campoExtra.label}</Label>
                                    {campoExtra.tipo === 'textarea' ? (
                                        <Textarea
                                            id={`crear_extra_${titulo}`}
                                            value={formCrear.data[campoExtra.name] ?? ''}
                                            onChange={(e) => formCrear.setData(campoExtra.name, e.target.value)}
                                            rows={4}
                                            disabled={formCrear.processing}
                                        />
                                    ) : (
                                        <Input
                                            id={`crear_extra_${titulo}`}
                                            value={formCrear.data[campoExtra.name] ?? ''}
                                            onChange={(e) => formCrear.setData(campoExtra.name, e.target.value)}
                                            disabled={formCrear.processing}
                                        />
                                    )}
                                    <InputError message={formCrear.errors[campoExtra.name]} />
                                </div>
                            )}
                            <DialogFooter className="gap-2 pt-2">
                                <DialogClose asChild>
                                    <Button type="button" variant="outline" size="sm" disabled={formCrear.processing}>Cancelar</Button>
                                </DialogClose>
                                <Button type="submit" size="sm" disabled={formCrear.processing || !formCrear.data.nombre.trim()}>
                                    {formCrear.processing && <LoaderCircle className="mr-2 size-4 animate-spin" />}
                                    Guardar
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>

            {errorEliminar && (
                <p role="alert" className="rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                    {errorEliminar}
                </p>
            )}

            <div className="overflow-hidden rounded-xl border border-border">
                <Table>
                    <TableHeader>
                        <TableRow className="bg-muted/40">
                            <TableHead className="font-semibold">Nombre</TableHead>
                            {campoExtra && <TableHead className="font-semibold">{campoExtra.label}</TableHead>}
                            <TableHead className="w-24 text-right font-semibold">Acciones</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {opciones.length === 0 && (
                            <TableRow>
                                <TableCell colSpan={campoExtra ? 3 : 2} className="py-6 text-center text-xs text-muted-foreground">
                                    Sin opciones registradas.
                                </TableCell>
                            </TableRow>
                        )}
                        {opciones.map((op) => (
                            <TableRow key={op.id}>
                                <TableCell className="font-medium text-sm">{op.nombre}</TableCell>
                                {campoExtra && (
                                    <TableCell className="text-xs text-muted-foreground max-w-xs truncate">
                                        {(op as unknown as Record<string, string>)[campoExtra.name] ?? '—'}
                                    </TableCell>
                                )}
                                <TableCell className="text-right">
                                    <div className="flex justify-end gap-1">
                                        {/* Botón editar */}
                                        <Dialog open={editando?.id === op.id} onOpenChange={(open) => {
                                            if (open) {
                                                setEditando(op);
                                                formEditar.setData('nombre', op.nombre);
                                                if (campoExtra) {
                                                    const val = (op as unknown as Record<string, string>)[campoExtra.name] ?? '';
                                                    formEditar.setData(campoExtra.name, val);
                                                }
                                            } else {
                                                setEditando(null);
                                            }
                                        }}>
                                            <DialogTrigger asChild>
                                                <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-foreground" title="Editar">
                                                    <Pencil className="size-3.5" />
                                                </Button>
                                            </DialogTrigger>
                                            <DialogContent className="sm:max-w-md">
                                                <DialogHeader>
                                                    <DialogTitle>Editar — {titulo}</DialogTitle>
                                                    <DialogDescription className="text-xs">
                                                        {titulo === 'Área / Dependencia'
                                                            ? 'Solo se admiten OPERATIVA y ADMINISTRATIVA. Las áreas asignadas no se pueden renombrar.'
                                                            : titulo === 'Centro'
                                                                ? 'UC y UD no se pueden renombrar mientras tengan registros asociados.'
                                                                : 'Al guardar se actualizarán los registros y formularios que usen esta opción.'}
                                                    </DialogDescription>
                                                </DialogHeader>
                                                <form onSubmit={handleEditar} className="space-y-4 pt-2">
                                                    <div className="grid gap-2">
                                                        <Label>Nombre</Label>
                                                        <Input
                                                            value={formEditar.data.nombre}
                                                            onChange={(e) => formEditar.setData('nombre', e.target.value)}
                                                            maxLength={100}
                                                            disabled={formEditar.processing}
                                                            autoFocus
                                                        />
                                                        <InputError message={formEditar.errors.nombre} />
                                                    </div>
                                                    {campoExtra && (
                                                        <div className="grid gap-2">
                                                            <Label>{campoExtra.label}</Label>
                                                            {campoExtra.tipo === 'textarea' ? (
                                                                <Textarea
                                                                    value={formEditar.data[campoExtra.name] ?? ''}
                                                                    onChange={(e) => formEditar.setData(campoExtra.name, e.target.value)}
                                                                    rows={4}
                                                                    disabled={formEditar.processing}
                                                                />
                                                            ) : (
                                                                <Input
                                                                    value={formEditar.data[campoExtra.name] ?? ''}
                                                                    onChange={(e) => formEditar.setData(campoExtra.name, e.target.value)}
                                                                    disabled={formEditar.processing}
                                                                />
                                                            )}
                                                            <InputError message={formEditar.errors[campoExtra.name]} />
                                                        </div>
                                                    )}
                                                    <DialogFooter className="gap-2 pt-2">
                                                        <DialogClose asChild>
                                                            <Button type="button" variant="outline" size="sm" disabled={formEditar.processing}>Cancelar</Button>
                                                        </DialogClose>
                                                        <Button type="submit" size="sm" disabled={formEditar.processing || !formEditar.data.nombre.trim()}>
                                                            {formEditar.processing && <LoaderCircle className="mr-2 size-4 animate-spin" />}
                                                            Guardar cambios
                                                        </Button>
                                                    </DialogFooter>
                                                </form>
                                            </DialogContent>
                                        </Dialog>

                                        {/* Botón eliminar */}
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-7 text-muted-foreground hover:text-destructive"
                                            title="Eliminar"
                                            onClick={() => handleEliminar(op)}
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    </div>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
        </div>
    );
}

/* ── Tabla especializada para Cargos (incluye valor_cvd numérico) ──────── */

function TablaCargos({ cargos, areas }: { cargos: CargoItem[]; areas: string[] }) {
    const [editando, setEditando] = useState<CargoItem | null>(null);
    const [errorEliminar, setErrorEliminar] = useState<string | null>(null);

    const formEditar = useForm<{ nombre: string; area: string; valor_cvd: string }>({
        nombre: '',
        area: '',
        valor_cvd: '',
    });

    const handleEditar: FormEventHandler = (e) => {
        e.preventDefault();
        if (!editando) return;
        formEditar.patch(route('gente.cargos.update', editando.id), {
            preserveScroll: true,
            onSuccess: () => setEditando(null),
        });
    };

    const handleEliminar = (cargo: CargoItem) => {
        if (!confirm(`¿Eliminar el cargo "${cargo.nombre}"? Los registros históricos quedarán sin ese cargo, pero sus valores calculados se conservarán.`)) return;
        setErrorEliminar(null);
        router.delete(route('gente.cargos.destroy', cargo.id), {
            preserveScroll: true,
            onError: (errors) => setErrorEliminar(errors.cargo ?? 'No se pudo eliminar el cargo.'),
        });
    };

    return (
        <div className="overflow-hidden rounded-xl border border-border">
            {errorEliminar && (
                <p role="alert" className="border-b border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                    {errorEliminar}
                </p>
            )}
            <Table>
                <TableHeader>
                    <TableRow className="bg-muted/40">
                        <TableHead className="font-semibold">Nombre del cargo</TableHead>
                        <TableHead className="font-semibold w-36">Área</TableHead>
                        <TableHead className="font-semibold w-52">
                            Valor CVD
                            <span className="ml-1 text-[10px] font-normal text-muted-foreground">(COP/mes)</span>
                        </TableHead>
                        <TableHead className="w-24 text-right font-semibold">Acciones</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {cargos.length === 0 && (
                        <TableRow>
                            <TableCell colSpan={3} className="py-6 text-center text-xs text-muted-foreground">
                                Sin cargos registrados.
                            </TableCell>
                        </TableRow>
                    )}
                    {cargos.map((cargo) => (
                        <TableRow key={cargo.id}>
                            <TableCell className="font-medium text-sm">{cargo.nombre}</TableCell>
                            <TableCell className="text-sm">
                                {cargo.area
                                    ? <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ${cargo.area.trim().toLocaleUpperCase() === 'OPERATIVA' ? 'bg-blue-50 text-blue-700 dark:bg-blue-950/40 dark:text-blue-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300'}`}>{cargo.area.trim().toLocaleUpperCase()}</span>
                                    : <span className="text-xs text-muted-foreground">— sin área</span>
                                }
                            </TableCell>
                            <TableCell className="text-sm tabular-nums">
                                {cargo.valor_cvd != null
                                    ? new Intl.NumberFormat('es-CO', { style: 'currency', currency: 'COP', maximumFractionDigits: 0 }).format(cargo.valor_cvd)
                                    : <span className="text-xs text-muted-foreground">— sin valor CVD</span>
                                }
                            </TableCell>
                            <TableCell className="text-right">
                                <div className="flex justify-end gap-1">
                                    {/* Editar */}
                                    <Dialog
                                        open={editando?.id === cargo.id}
                                        onOpenChange={(open) => {
                                            if (open) {
                                                setEditando(cargo);
                                                formEditar.setData({
                                                    nombre: cargo.nombre,
                                                    area: cargo.area?.trim().toLocaleUpperCase() ?? '',
                                                    valor_cvd: cargo.valor_cvd != null ? String(cargo.valor_cvd) : '',
                                                });
                                            } else {
                                                setEditando(null);
                                            }
                                        }}
                                    >
                                        <DialogTrigger asChild>
                                            <Button variant="ghost" size="icon" className="size-7 text-muted-foreground hover:text-foreground" title="Editar">
                                                <Pencil className="size-3.5" />
                                            </Button>
                                        </DialogTrigger>
                                        <DialogContent className="sm:max-w-md">
                                            <DialogHeader>
                                                <DialogTitle>Editar cargo</DialogTitle>
                                                <DialogDescription className="text-xs">
                                                    El valor CVD es el monto mensual (COP) que se divide entre 26 días para calcular la compensación variable diaria.
                                                </DialogDescription>
                                            </DialogHeader>
                                            <form onSubmit={handleEditar} className="space-y-4 pt-2">
                                                <div className="grid gap-2">
                                                    <Label>Nombre del cargo</Label>
                                                    <Input
                                                        value={formEditar.data.nombre}
                                                        onChange={(e) => formEditar.setData('nombre', e.target.value)}
                                                        maxLength={100}
                                                        disabled={formEditar.processing}
                                                        autoFocus
                                                    />
                                                    <InputError message={formEditar.errors.nombre} />
                                                </div>
                                                <div className="grid gap-2">
                                                    <Label>Área</Label>
                                                    <Select
                                                        value={formEditar.data.area}
                                                        onValueChange={(v) => formEditar.setData('area', v)}
                                                        disabled={formEditar.processing}
                                                    >
                                                        <SelectTrigger>
                                                            <SelectValue placeholder="Selecciona el área" />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            {areas.map((area) => <SelectItem key={area} value={area}>{area}</SelectItem>)}
                                                        </SelectContent>
                                                    </Select>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        Al guardar, se actualizará el área de los colaboradores activos y de su cargo activo. El historial anterior se conserva.
                                                    </p>
                                                    <InputError message={formEditar.errors.area} />
                                                </div>
                                                <div className="grid gap-2">
                                                    <Label>
                                                        Valor CVD mensual
                                                        <span className="ml-1 text-xs font-normal text-muted-foreground">(COP — dejar vacío si no aplica)</span>
                                                    </Label>
                                                    <div className="relative">
                                                        <span className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted-foreground">$</span>
                                                        <Input
                                                            type="number"
                                                            min={0}
                                                            step={1000}
                                                            className="pl-6"
                                                            placeholder="Ej: 120000"
                                                            value={formEditar.data.valor_cvd}
                                                            onChange={(e) => formEditar.setData('valor_cvd', e.target.value)}
                                                            disabled={formEditar.processing}
                                                        />
                                                    </div>
                                                    <p className="text-[11px] text-muted-foreground">
                                                        {formEditar.data.valor_cvd && !isNaN(Number(formEditar.data.valor_cvd)) && Number(formEditar.data.valor_cvd) > 0
                                                            ? <>Valor x día: <strong>${(Number(formEditar.data.valor_cvd) / 26).toLocaleString('es-CO', { maximumFractionDigits: 2 })}</strong></>
                                                            : 'El cargo no participará en el cálculo de CVD.'
                                                        }
                                                    </p>
                                                    <InputError message={formEditar.errors.valor_cvd} />
                                                </div>
                                                <DialogFooter className="gap-2 pt-2">
                                                    <DialogClose asChild>
                                                        <Button type="button" variant="outline" size="sm" disabled={formEditar.processing}>Cancelar</Button>
                                                    </DialogClose>
                                                    <Button type="submit" size="sm" disabled={formEditar.processing || !formEditar.data.nombre.trim()}>
                                                        {formEditar.processing && <LoaderCircle className="mr-2 size-4 animate-spin" />}
                                                        Guardar cambios
                                                    </Button>
                                                </DialogFooter>
                                            </form>
                                        </DialogContent>
                                    </Dialog>

                                    {/* Eliminar */}
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="size-7 text-muted-foreground hover:text-destructive"
                                        title="Eliminar"
                                        onClick={() => handleEliminar(cargo)}
                                    >
                                        <Trash2 className="size-3.5" />
                                    </Button>
                                </div>
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

/* ── Página principal ──────────────────────────────────────────────────── */

export default function ConfiguracionCatalogo({
    tiposDocumento,
    opcionesPorCategoria,
    cargos,
    perfilesCargos,
}: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Configuración del formulario" />
            <div className="flex h-full flex-1 flex-col gap-8 rounded-xl p-4">

                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground shared-card page-title-card px-8 py-6">
                        Configuración del formulario de colaboradores
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Administra las opciones de los campos con "Agregar otro". Los cambios se reflejan de inmediato en los formularios.
                    </p>
                </div>

                {/* ── Tipos de documento ── */}
                <section className="space-y-4 rounded-2xl border border-border bg-card p-5 shadow-xs shared-card">
                    <h2 className="border-l-4 border-emerald-500 pl-3 text-xs font-bold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">
                        Tipos de documento
                    </h2>
                    <TablaOpciones
                        titulo="Tipos de documento"
                        opciones={tiposDocumento}
                        rutaStore={route('gente.tipos-documento.store')}
                        rutaUpdate={(id) => route('gente.tipos-documento.update', id)}
                        rutaDestroy={(id) => route('gente.tipos-documento.destroy', id)}
                    />
                </section>

                {/* ── Opciones de catálogo por categoría ── */}
                {Object.entries(opcionesPorCategoria).map(([categoria, { etiqueta, opciones }]) => (
                    <section key={categoria} className="space-y-4 rounded-2xl border border-border bg-card p-5 shadow-xs shared-card">
                        <h2 className="border-l-4 border-emerald-500 pl-3 text-xs font-bold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">
                            {etiqueta}
                        </h2>
                        <TablaOpciones
                            titulo={etiqueta}
                            opciones={opciones}
                            categoria={categoria}
                            rutaStore={route('gente.opciones-catalogo.store')}
                            rutaUpdate={(id) => route('gente.opciones-catalogo.update', id)}
                            rutaDestroy={(id) => route('gente.opciones-catalogo.destroy', id)}
                        />
                    </section>
                ))}

                {/* ── Cargos ── */}
                <section className="space-y-4 rounded-2xl border border-border bg-card p-5 shadow-xs shared-card">
                    <h2 className="border-l-4 border-emerald-500 pl-3 text-xs font-bold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">
                        Cargos
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        Asocia cada cargo con su área; esa relación determina qué cargos se pueden seleccionar en el formulario de colaboradores. También puedes configurar el valor mensual de compensación variable diaria (CVD).
                    </p>
                    <TablaCargos
                        cargos={cargos}
                        areas={opcionesPorCategoria.area?.opciones.map((opcion) => opcion.nombre) ?? []}
                    />
                </section>

                {/* ── Perfiles / Funciones de cargo ── */}
                <section className="space-y-4 rounded-2xl border border-border bg-card p-5 shadow-xs shared-card">
                    <h2 className="border-l-4 border-emerald-500 pl-3 text-xs font-bold uppercase tracking-widest text-emerald-700 dark:text-emerald-400">
                        Perfiles / Funciones del cargo
                    </h2>
                    <TablaOpciones
                        titulo="Perfiles"
                        opciones={perfilesCargos.map((p) => ({ id: p.id, nombre: p.nombre, es_personalizado: true, observaciones: p.observaciones }))}
                        rutaStore={route('gente.perfiles-cargos.store')}
                        rutaUpdate={(id) => route('gente.perfiles-cargos.update', id)}
                        rutaDestroy={(id) => route('gente.perfiles-cargos.destroy', id)}
                        campoExtra={{ label: 'Funciones / Observaciones', name: 'observaciones', tipo: 'textarea' }}
                    />
                </section>

            </div>
        </AppLayout>
    );
}

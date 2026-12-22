import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { CheckCircle2, Clock, Download, FileSpreadsheet, Search, Trash2, Upload, Users, X } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Reparto', href: '/modules/reparto' },
    { title: 'SAC', href: '/modules/reparto/sac' },
];

const MESES = [
    { value: '1', label: 'Enero' },
    { value: '2', label: 'Febrero' },
    { value: '3', label: 'Marzo' },
    { value: '4', label: 'Abril' },
    { value: '5', label: 'Mayo' },
    { value: '6', label: 'Junio' },
    { value: '7', label: 'Julio' },
    { value: '8', label: 'Agosto' },
    { value: '9', label: 'Septiembre' },
    { value: '10', label: 'Octubre' },
    { value: '11', label: 'Noviembre' },
    { value: '12', label: 'Diciembre' },
];

const nombreMes = (valor: string | null) => MESES.find((mes) => mes.value === String(Number(valor)))?.label ?? valor ?? '';

interface SacRow {
    id: number;
    anio: string | null;
    numero_caso_estandar: string | null;
    nombre_cuenta: string | null;
    nombre_contacto: string | null;
    fecha: string | null;
    descripcion: string | null;
    fecha_resuelto: string | null;
    comentario: string | null;
    aplica: string | null;
    mes: string | null;
    subcategoria: string | null;
    motivo_queja: string | null;
    placa: string | null;
    responsable: string | null;
    documento_transporte: string | null;
    plan_accion: string | null;
    tiempo_cierre_caso: string | null;
    porcentaje_si_no: string | null;
    cumplimiento_cierre: string | null;
    ytd: string | null;
    hora: string | null;
    created_at: string;
}

interface Kpis {
    total: number;
    resueltos: number;
    con_documento: number;
    porcentaje_con_documento: number;
}

interface Options {
    anios: string[];
    meses: string[];
    subcategorias: string[];
    responsables: string[];
}

interface Filters {
    search: string;
    mes: string;
    anio: string;
    subcategoria: string;
    responsable: string;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface Props {
    registros: PaginatedData<SacRow>;
    kpis: Kpis;
    options: Options;
    filters: Filters;
}

export default function SacIndex({ registros, kpis, options, filters }: Props) {
    const [search, setSearch] = useState(filters?.search || '');
    const [mes, setMes] = useState(filters?.mes || 'todos');
    const [anio, setAnio] = useState(filters?.anio || 'todos');
    const [subcategoria, setSubcategoria] = useState(filters?.subcategoria || 'todas');
    const [responsable, setResponsable] = useState(filters?.responsable || 'todos');
    const [isImportOpen, setIsImportOpen] = useState(false);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [importMes, setImportMes] = useState(String(new Date().getMonth() + 1));
    const [importAnio, setImportAnio] = useState(String(new Date().getFullYear()));
    const [isSubmitting, setIsSubmitting] = useState(false);

    const safeKpis = {
        total: kpis?.total ?? 0,
        resueltos: kpis?.resueltos ?? 0,
        con_documento: kpis?.con_documento ?? 0,
        porcentaje_con_documento: kpis?.porcentaje_con_documento ?? 0,
    };

    const safeOptions = {
        anios: options?.anios || [],
        meses: options?.meses || [],
        subcategorias: options?.subcategorias || [],
        responsables: options?.responsables || [],
    };

    const safeRegistros = registros?.data || [];

    const handleFilter = (newSearch = search, newMes = mes, newAnio = anio, newSub = subcategoria, newResp = responsable) => {
        const query: Record<string, string> = {};
        if (newSearch) query.search = newSearch;
        if (newMes && newMes !== 'todos') query.mes = newMes;
        if (newAnio && newAnio !== 'todos') query.anio = newAnio;
        if (newSub && newSub !== 'todas') query.subcategoria = newSub;
        if (newResp && newResp !== 'todos') query.responsable = newResp;

        router.get('/modules/reparto/sac', query, {
            preserveState: true,
            replace: true,
        });
    };

    const resetFilters = () => {
        setSearch('');
        setMes('todos');
        setAnio('todos');
        setSubcategoria('todas');
        setResponsable('todos');
        router.get('/modules/reparto/sac', {}, { preserveState: true, replace: true });
    };

    const handleImportSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!importFile) return;

        setIsSubmitting(true);
        const formData = new FormData();
        formData.append('archivo', importFile);
        formData.append('mes', importMes);
        formData.append('anio', importAnio);

        router.post('/modules/reparto/sac/importar', formData, {
            forceFormData: true,
            onSuccess: () => {
                setIsImportOpen(false);
                setImportFile(null);
                setIsSubmitting(false);
            },
            onError: () => {
                setIsSubmitting(false);
            },
        });
    };

    const handleLimpiar = () => {
        if (confirm('¿Está seguro de que desea eliminar TODOS los registros de SAC? Esta acción no se puede deshacer.')) {
            router.post('/modules/reparto/sac/limpiar');
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="SAC - Servicio al Cliente" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4 md:p-6">
                {/* Encabezado y Acciones */}
                <div className="shared-card page-title-card flex flex-col gap-4 px-8 py-6 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-foreground text-2xl font-bold tracking-tight">SAC - Servicio al Cliente</h1>
                        <p className="text-muted-foreground text-sm">
                            Gestión de casos SAC relacionados con el documento de transporte y la tripulación de Modulación.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" size="sm" onClick={() => window.open('/modules/reparto/sac/plantilla', '_blank')}>
                            <Download className="mr-2 h-4 w-4" />
                            Plantilla Excel
                        </Button>

                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                window.open(
                                    `/modules/reparto/sac/exportar?search=${search}&mes=${mes === 'todos' ? '' : mes}&anio=${anio === 'todos' ? '' : anio}&subcategoria=${subcategoria === 'todas' ? '' : subcategoria}&responsable=${responsable === 'todos' ? '' : responsable}`,
                                    '_blank',
                                )
                            }
                        >
                            <FileSpreadsheet className="mr-2 h-4 w-4 text-emerald-600" />
                            Exportar CSV
                        </Button>

                        <Button size="sm" className="bg-amber-600 text-white hover:bg-amber-700" onClick={() => setIsImportOpen(true)}>
                            <Upload className="mr-2 h-4 w-4" />
                            Importar Excel
                        </Button>

                        {safeKpis.total > 0 && (
                            <Button variant="destructive" size="sm" onClick={handleLimpiar}>
                                <Trash2 className="mr-2 h-4 w-4" />
                                Limpiar Registros
                            </Button>
                        )}
                    </div>
                </div>

                {/* Tarjetas de KPIs */}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-muted-foreground text-sm font-medium">Total Casos</CardTitle>
                            <FileSpreadsheet className="h-4 w-4 text-amber-500" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">{safeKpis.total}</div>
                            <p className="text-muted-foreground text-xs">Casos registrados en SAC</p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-muted-foreground text-sm font-medium">Casos Resueltos</CardTitle>
                            <CheckCircle2 className="h-4 w-4 text-emerald-500" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold text-emerald-600">{safeKpis.resueltos}</div>
                            <p className="text-muted-foreground text-xs">Con fecha de solución registrada</p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-muted-foreground text-sm font-medium">Casos con documento</CardTitle>
                            <FileSpreadsheet className="h-4 w-4 text-blue-500" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold text-blue-600">{safeKpis.con_documento}</div>
                            <p className="text-muted-foreground text-xs">Con documento de transporte registrado</p>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between pb-2">
                            <CardTitle className="text-muted-foreground text-sm font-medium">% con documento</CardTitle>
                            <Users className="h-4 w-4 text-purple-500" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold text-purple-600">{safeKpis.porcentaje_con_documento}%</div>
                            <p className="text-muted-foreground text-xs">Aplica a la tripulación de Modulación</p>
                        </CardContent>
                    </Card>
                </div>

                {/* Filtros */}
                <Card>
                    <CardContent className="pt-6">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-6">
                            <div className="lg:col-span-2">
                                <div className="relative">
                                    <Search className="text-muted-foreground absolute top-2.5 left-2.5 h-4 w-4" />
                                    <Input
                                        placeholder="Buscar caso, cuenta, contacto, placa..."
                                        value={search}
                                        onChange={(e) => {
                                            setSearch(e.target.value);
                                            handleFilter(e.target.value);
                                        }}
                                        className="pl-9"
                                    />
                                </div>
                            </div>

                            <div>
                                <Select
                                    value={anio}
                                    onValueChange={(val) => {
                                        setAnio(val);
                                        handleFilter(search, mes, val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Año" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todos">Todos los años</SelectItem>
                                        {safeOptions.anios.map((a) => (
                                            <SelectItem key={a} value={a}>
                                                {a}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div>
                                <Select
                                    value={mes}
                                    onValueChange={(val) => {
                                        setMes(val);
                                        handleFilter(search, val, anio);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Mes" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todos">Todos los meses</SelectItem>
                                        {safeOptions.meses.map((m) => (
                                            <SelectItem key={m} value={m}>
                                                {nombreMes(m)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div>
                                <Select
                                    value={subcategoria}
                                    onValueChange={(val) => {
                                        setSubcategoria(val);
                                        handleFilter(search, mes, anio, val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Subcategoría" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todas">Todas las subcategorías</SelectItem>
                                        {safeOptions.subcategorias.map((s) => (
                                            <SelectItem key={s} value={s}>
                                                {s}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="flex items-center gap-2">
                                <Select
                                    value={responsable}
                                    onValueChange={(val) => {
                                        setResponsable(val);
                                        handleFilter(search, mes, anio, subcategoria, val);
                                    }}
                                >
                                    <SelectTrigger>
                                        <SelectValue placeholder="Responsable" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todos">Todos los responsables</SelectItem>
                                        {safeOptions.responsables.map((r) => (
                                            <SelectItem key={r} value={r}>
                                                {r}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>

                                {(search || mes !== 'todos' || anio !== 'todos' || subcategoria !== 'todas' || responsable !== 'todos') && (
                                    <Button variant="ghost" size="sm" onClick={resetFilters} title="Limpiar filtros">
                                        <X className="h-4 w-4" />
                                    </Button>
                                )}
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {/* Tabla de Registros */}
                <Card>
                    <CardContent className="p-0">
                        <div className="overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow className="bg-muted dark:bg-muted">
                                        <TableHead className="w-[120px]">Caso / Fecha</TableHead>
                                        <TableHead>Cuenta & Contacto</TableHead>
                                        <TableHead>Motivo / Subcategoría</TableHead>
                                        <TableHead>Placa & Docto</TableHead>
                                        <TableHead>Responsable (Excel)</TableHead>
                                        <TableHead>Aplicación</TableHead>
                                        <TableHead>Cierre / Cumplimiento</TableHead>
                                        <TableHead className="max-w-[200px]">Detalle</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {safeRegistros.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={8} className="text-muted-foreground h-32 text-center">
                                                No se encontraron registros de SAC con los filtros aplicados.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        safeRegistros.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell className="align-top font-medium">
                                                    <div className="font-semibold text-amber-700 dark:text-amber-400">
                                                        {row.numero_caso_estandar || `#${row.id}`}
                                                    </div>
                                                    <div className="text-muted-foreground text-xs">{row.fecha || 'Sin fecha'}</div>
                                                    {row.anio && (
                                                        <Badge variant="outline" className="mt-1 text-[10px]">
                                                            {row.anio} {row.mes ? `- ${nombreMes(row.mes)}` : ''}
                                                        </Badge>
                                                    )}
                                                </TableCell>

                                                <TableCell className="align-top">
                                                    <div className="text-foreground font-medium">{row.nombre_cuenta || '-'}</div>
                                                    {row.nombre_contacto && (
                                                        <div className="text-muted-foreground text-xs">Contacto: {row.nombre_contacto}</div>
                                                    )}
                                                </TableCell>

                                                <TableCell className="align-top">
                                                    <div className="text-sm font-medium">{row.motivo_queja || '-'}</div>
                                                    {row.subcategoria && (
                                                        <div className="text-xs text-amber-600 dark:text-amber-400">{row.subcategoria}</div>
                                                    )}
                                                </TableCell>

                                                <TableCell className="align-top">
                                                    {row.placa && (
                                                        <Badge variant="secondary" className="font-mono text-xs">
                                                            {row.placa}
                                                        </Badge>
                                                    )}
                                                    {row.documento_transporte && (
                                                        <div className="text-muted-foreground mt-0.5 text-xs">{row.documento_transporte}</div>
                                                    )}
                                                </TableCell>

                                                <TableCell className="align-top text-sm">
                                                    {row.responsable || <span className="text-muted-foreground italic">No especificado</span>}
                                                </TableCell>

                                                <TableCell className="align-top">
                                                    {row.documento_transporte ? (
                                                        <Badge variant="outline" className="text-emerald-700 dark:text-emerald-400">
                                                            Vincula por documento
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="outline" className="bg-muted text-muted-foreground border-border">
                                                            Sin documento
                                                        </Badge>
                                                    )}
                                                </TableCell>

                                                <TableCell className="align-top">
                                                    <div className="space-y-1 text-xs">
                                                        {row.fecha_resuelto ? (
                                                            <div className="font-medium text-emerald-600">Resuelto: {row.fecha_resuelto}</div>
                                                        ) : (
                                                            <div className="flex items-center gap-1 text-amber-600">
                                                                <Clock className="h-3 w-3" /> Pendiente
                                                            </div>
                                                        )}
                                                        {row.tiempo_cierre_caso && (
                                                            <div className="text-muted-foreground">Tiempo: {row.tiempo_cierre_caso}h</div>
                                                        )}
                                                        {row.cumplimiento_cierre && (
                                                            <Badge className="bg-blue-600 text-[10px]">{row.cumplimiento_cierre}</Badge>
                                                        )}
                                                    </div>
                                                </TableCell>

                                                <TableCell className="max-w-[200px] align-top">
                                                    {row.descripcion && (
                                                        <p className="text-foreground line-clamp-2 text-xs" title={row.descripcion}>
                                                            {row.descripcion}
                                                        </p>
                                                    )}
                                                    {row.comentario && (
                                                        <p
                                                            className="text-muted-foreground mt-1 line-clamp-1 text-[11px] italic"
                                                            title={row.comentario}
                                                        >
                                                            {row.comentario}
                                                        </p>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                    </CardContent>
                </Card>

                {/* Paginación */}
                {registros && registros.last_page > 1 && (
                    <div className="flex items-center justify-between pt-2">
                        <p className="text-muted-foreground text-xs">
                            Mostrando {registros.data.length} de {registros.total} registros (Página {registros.current_page} de {registros.last_page}
                            )
                        </p>
                        <div className="flex items-center gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={!registros.prev_page_url}
                                onClick={() => registros.prev_page_url && router.get(registros.prev_page_url)}
                            >
                                Anterior
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={!registros.next_page_url}
                                onClick={() => registros.next_page_url && router.get(registros.next_page_url)}
                            >
                                Siguiente
                            </Button>
                        </div>
                    </div>
                )}
            </div>

            {/* Modal de Importación Excel */}
            <Dialog open={isImportOpen} onOpenChange={setIsImportOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Upload className="h-5 w-5 text-amber-600" />
                            Importar Excel de SAC
                        </DialogTitle>
                        <DialogDescription>
                            Seleccione el mes y año de la Modulación y cargue el archivo. Esa selección será el período de calificación. Cada
                            caso se asignará a toda la tripulación que tenga el mismo documento de transporte en ese período.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleImportSubmit} className="space-y-4 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-2">
                                <label className="text-sm font-medium">Mes de Modulación</label>
                                <Select value={importMes} onValueChange={setImportMes}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Seleccione mes" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {MESES.map((mes) => (
                                            <SelectItem key={mes.value} value={mes.value}>
                                                {mes.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-2">
                                <label htmlFor="sac-import-year" className="text-sm font-medium">
                                    Año de Modulación
                                </label>
                                <Input
                                    id="sac-import-year"
                                    type="number"
                                    min={2000}
                                    max={2099}
                                    required
                                    value={importAnio}
                                    onChange={(e) => setImportAnio(e.target.value)}
                                />
                            </div>
                        </div>
                        <div className="border-border flex flex-col items-center justify-center rounded-lg border-2 border-dashed p-6 text-center transition-colors hover:border-amber-500">
                            <FileSpreadsheet className="text-muted-foreground mb-2 h-10 w-10" />
                            <label htmlFor="sac-file-input" className="cursor-pointer text-sm font-medium text-amber-600 hover:text-amber-700">
                                {importFile ? importFile.name : 'Haga clic para seleccionar archivo'}
                            </label>
                            <p className="text-muted-foreground mt-1 text-xs">Soporta .xlsx, .xls o .csv (Max 20MB)</p>
                            <input
                                id="sac-file-input"
                                type="file"
                                accept=".xlsx,.xls,.csv"
                                className="hidden"
                                onChange={(e) => setImportFile(e.target.files?.[0] || null)}
                            />
                        </div>

                        <DialogFooter className="gap-2 sm:gap-0">
                            <Button type="button" variant="outline" onClick={() => setIsImportOpen(false)}>
                                Cancelar
                            </Button>
                            <Button type="submit" disabled={!importFile || isSubmitting} className="bg-amber-600 text-white hover:bg-amber-700">
                                {isSubmitting ? 'Procesando...' : 'Iniciar Importación'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import {
    SharedTableCard,
    SharedTableFooter,
    SharedTableToolbar,
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Download, GraduationCap, Search, Trash2, Upload } from 'lucide-react';
import { useState } from 'react';
import { ImportarCalificacionesDialog } from './importar-dialog';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Gente', href: '/modules/gente' },
    { title: 'Calificaciones', href: '/modules/gente/calificaciones' },
];

interface CalificacionRow {
    id: number;
    colaborador_id: number | null;
    identificacion: string;
    colaborador: string | null;
    cargo: string | null;
    centro_distribucion: string | null;
    mes: number | null;
    anio: number | null;
    modulo_id_externo: string | null;
    modulo: string;
    nota_modulo: number | string | null;
    created_at: string;
}

interface Resumen {
    total_registros: number;
    total_modulos: number;
    promedio_nota: number;
}

interface Catalogos {
    modulos: string[];
}

interface Filters {
    search: string;
    modulo: string;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface Props {
    calificaciones: PaginatedData<CalificacionRow>;
    resumen: Resumen;
    catalogos: Catalogos;
    filtros: Filters;
}

export default function CalificacionesIndex({ calificaciones, resumen, catalogos, filtros }: Props) {
    const [search, setSearch] = useState(filtros.search || '');
    const [modulo, setModulo] = useState(filtros.modulo || 'todos');

    const handleFilter = (newSearch = search, newModulo = modulo) => {
        router.get(
            '/modules/gente/calificaciones',
            {
                search: newSearch,
                modulo: newModulo === 'todos' ? '' : newModulo,
            },
            { preserveState: true, replace: true },
        );
    };

    const handleSearchChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        const val = e.target.value;
        setSearch(val);
        handleFilter(val, modulo);
    };

    const handleModuloChange = (val: string) => {
        setModulo(val);
        handleFilter(search, val);
    };

    const handleLimpiar = () => {
        if (confirm('¿Estás seguro de que deseas eliminar todas las calificaciones importadas?')) {
            router.post('/modules/gente/calificaciones/limpiar');
        }
    };

    const exportUrl = `/modules/gente/calificaciones/exportar?modulo=${modulo === 'todos' ? '' : modulo}`;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Calificaciones de Módulos - Gente" />

            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <div className="border-border/70 bg-card rounded-2xl border px-8 pt-6 pb-4 shadow-sm shared-card page-title-card py-6">
                    <div className="mb-4 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex shrink-0 items-center gap-3">
                            <div
                                className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl shadow-sm sm:h-16 sm:w-16"
                                style={{ background: 'var(--brand-green-gradient)' }}
                            >
                                <GraduationCap className="h-7 w-7 text-white" />
                            </div>
                            <div>
                                <h1 className="text-foreground text-2xl font-bold tracking-tight sm:text-3xl">
                                    Calificaciones de Módulos
                                </h1>
                                <p className="text-muted-foreground mt-0.5 text-sm">
                                    Registro y consulta de notas obtenidas por colaboradores en cada módulo.
                                </p>
                            </div>
                        </div>
                        <div className="flex shrink-0 flex-wrap items-center gap-2">
                            <ImportarCalificacionesDialog
                                trigger={
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className="h-8 border-amber-300 text-xs text-amber-700 hover:bg-amber-50"
                                    >
                                        <Upload className="mr-1.5 size-3.5" />
                                        <span className="hidden sm:inline">Importar Excel</span>
                                        <span className="sm:hidden">Importar</span>
                                    </Button>
                                }
                            />
                            <Button asChild variant="outline" size="sm" className="h-8 border-amber-300 text-xs text-amber-700 hover:bg-amber-50">
                                <a href={exportUrl} target="_blank" rel="noopener noreferrer">
                                    <Download className="mr-1.5 size-3.5" />
                                    <span className="hidden sm:inline">Exportar CSV</span>
                                    <span className="sm:hidden">Exportar</span>
                                </a>
                            </Button>
                            {resumen.total_registros > 0 && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="h-8 text-rose-600 hover:bg-rose-50 hover:text-rose-700 dark:hover:bg-rose-950/30"
                                    onClick={handleLimpiar}
                                    aria-label="Limpiar calificaciones"
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            )}
                        </div>
                    </div>

                    <div className="border-border/50 border-t" />
                    <div className="border-border/50 mt-4 border-t" />

                    <div className="flex flex-wrap items-center gap-x-6 gap-y-2 pt-3">
                        <div className="flex flex-col items-center">
                            <span className="text-foreground text-sm font-bold">{resumen.total_registros}</span>
                            <span className="text-muted-foreground text-[11px]">Registros</span>
                        </div>
                        <div className="flex flex-col items-center">
                            <span className="text-foreground text-sm font-bold">{resumen.total_modulos}</span>
                            <span className="text-muted-foreground text-[11px]">Módulos</span>
                        </div>
                        <div className="bg-border/60 h-5 w-px" />
                        <div className="flex flex-col items-center">
                            <span className="text-foreground text-sm font-bold">{resumen.promedio_nota}</span>
                            <span className="text-muted-foreground text-[11px]">Promedio general</span>
                        </div>
                    </div>
                </div>

                {/* Filtros */}
                <Card>
                    <CardHeader className="pb-4">
                        <CardTitle className="text-base font-semibold">Filtros y Búsqueda</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-2">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-muted-foreground">Buscar</label>
                                <div className="relative">
                                    <Search className="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
                                    <Input
                                        type="text"
                                        placeholder="Nombre, cédula, módulo..."
                                        value={search}
                                        onChange={handleSearchChange}
                                        className="pl-9"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-muted-foreground">Módulo</label>
                                <Select value={modulo} onValueChange={handleModuloChange}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Todos los Módulos" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todos">Todos los Módulos</SelectItem>
                                        {catalogos.modulos.map((m) => (
                                            <SelectItem key={m} value={m}>
                                                {m}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <SharedTableCard>
                    <SharedTableToolbar className="flex-col sm:flex-row">
                        <div className="shared-table-heading">
                            <GraduationCap className="shared-table-title-icon h-5 w-5" />
                            <h2 className="shared-table-title">Calificaciones</h2>
                            <span className="ml-2 inline-flex items-center rounded-full border border-emerald-400/40 bg-emerald-500/20 px-2.5 py-0.5 text-[10px] font-semibold whitespace-nowrap text-emerald-900 sm:text-xs dark:text-emerald-100">
                                {calificaciones.from ?? 0}–{calificaciones.to ?? 0} / {calificaciones.total}
                            </span>
                        </div>
                    </SharedTableToolbar>
                    <div className="max-w-full overflow-x-auto">
                        <Table className="w-full whitespace-nowrap">
                            <TableHeader>
                                <TableRow className="shared-table-head-row">
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Colaborador</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Cargo</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Centro Distribución</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Período</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">ID Módulo</TableHead>
                                    <TableHead className="shared-table-head-cell whitespace-nowrap">Módulo</TableHead>
                                    <TableHead className="shared-table-head-cell text-right whitespace-nowrap">Nota Módulo</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {calificaciones.data.length === 0 ? (
                                    <TableRow>
                                        <TableCell colSpan={7} className="py-8 text-center text-muted-foreground">
                                            No se encontraron calificaciones con los filtros seleccionados.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    calificaciones.data.map((row) => {
                                        const notaNum = row.nota_modulo !== null ? Number(row.nota_modulo) : null;
                                        return (
                                            <TableRow key={row.id} className="divide-border/60 divide-x text-sm">
                                                <TableCell>
                                                    <div>
                                                        <div className="font-semibold text-foreground">{row.colaborador ?? 'Sin nombre'}</div>
                                                        <div className="text-xs text-muted-foreground">C.C. {row.identificacion}</div>
                                                    </div>
                                                </TableCell>
                                                <TableCell className="font-medium">{row.cargo ?? '—'}</TableCell>
                                                <TableCell>{row.centro_distribucion ?? '—'}</TableCell>
                                                <TableCell>{row.mes && row.anio ? `${String(row.mes).padStart(2, '0')}/${row.anio}` : 'Sin período'}</TableCell>
                                                <TableCell className="font-mono text-xs text-muted-foreground">{row.modulo_id_externo ?? '—'}</TableCell>
                                                <TableCell className="font-medium">{row.modulo}</TableCell>
                                                <TableCell className="text-right font-bold">
                                                    {notaNum !== null ? (
                                                        <span className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-extrabold ${
                                                            notaNum >= 80 || notaNum >= 8.0 || notaNum >= 4.0
                                                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                                                                : notaNum >= 60 || notaNum >= 6.0 || notaNum >= 3.0
                                                                  ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                                                                  : 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300'
                                                        }`}>
                                                            {row.nota_modulo}
                                                        </span>
                                                    ) : (
                                                        <span className="text-muted-foreground text-xs font-normal">S/N</span>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <SharedTableFooter>
                        <span>
                            Página {calificaciones.current_page} de {calificaciones.last_page} · {calificaciones.total} registros
                        </span>
                        {calificaciones.last_page > 1 && (
                            <div className="flex items-center gap-2">
                                {calificaciones.prev_page_url && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => router.get(calificaciones.prev_page_url!, {}, { preserveState: true })}
                                    >
                                        Anterior
                                    </Button>
                                )}
                                {calificaciones.next_page_url && (
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => router.get(calificaciones.next_page_url!, {}, { preserveState: true })}
                                    >
                                        Siguiente
                                    </Button>
                                )}
                            </div>
                        )}
                    </SharedTableFooter>
                </SharedTableCard>
            </div>
        </AppLayout>
    );
}

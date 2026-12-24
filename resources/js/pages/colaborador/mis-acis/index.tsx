import HeadingSmall from '@/components/heading-small';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ClipboardList, ShieldAlert } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Mis ACI', href: '/portal/mis-acis' },
];

interface AciReportado {
    id: number;
    folio: string;
    fecha_incidente: string | null;
    hora_incidente: string | null;
    ubicacion: string | null;
    area: string | null;
    subarea: string | null;
    zona: string | null;
    subzona: string | null;
    clasificacion: string | null;
    tipo_riesgo: string | null;
    descripcion_ubicacion: string | null;
}

interface AciInvolucrado {
    id: number;
    folio: string;
    fecha_incidente: string | null;
    hora_incidente: string | null;
    reporte_de: string | null;
    descripcion: string | null;
    posible_solucion: string | null;
    descripcion_ubicacion: string | null;
    descripcion_tipo_riesgo: string | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface Paginador<T> {
    data: T[];
    links: PaginationLink[];
    total: number;
}

function formatearFecha(fecha: string | null): string {
    if (!fecha) return '—';

    return new Date(`${fecha.slice(0, 10)}T00:00:00`).toLocaleDateString('es-CO');
}

function formatearHora(hora: string | null): string {
    return hora ? hora.slice(0, 5) : '—';
}

function Campo({ label, valor }: { label: string; valor: string | null }) {
    return (
        <div className="min-w-0">
            <dt className="text-muted-foreground text-xs font-medium">{label}</dt>
            <dd className="text-foreground mt-1 text-sm break-words whitespace-pre-wrap">{valor || '—'}</dd>
        </div>
    );
}

function Paginacion({ paginador }: { paginador: Paginador<unknown> }) {
    if (paginador.links.length <= 3) return null;

    return (
        <div className="flex flex-wrap gap-1">
            {paginador.links.map((link, index) => (
                <Button key={index} variant={link.active ? 'default' : 'outline'} size="sm" disabled={!link.url} asChild={!!link.url}>
                    {link.url ? (
                        <Link href={link.url} preserveScroll dangerouslySetInnerHTML={{ __html: link.label }} />
                    ) : (
                        <span dangerouslySetInnerHTML={{ __html: link.label }} />
                    )}
                </Button>
            ))}
        </div>
    );
}

export default function MisAcis({ reportados, involucrados }: { reportados: Paginador<AciReportado>; involucrados: Paginador<AciInvolucrado> }) {
    const [vista, setVista] = useState<'reportados' | 'involucrados'>('reportados');

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Mis ACI" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <HeadingSmall
                    title="Mis reportes ACI"
                    description="Consulta los ACI que reportaste y la información disponible cuando apareces como persona involucrada."
                    pageTitle
                />

                <div className="flex flex-wrap gap-2" role="group" aria-label="Tipo de reportes ACI">
                    <Button
                        type="button"
                        variant={vista === 'reportados' ? 'default' : 'outline'}
                        aria-pressed={vista === 'reportados'}
                        onClick={() => setVista('reportados')}
                    >
                        <ClipboardList className="size-4" />
                        ACI que reportaste
                        <Badge variant={vista === 'reportados' ? 'secondary' : 'outline'}>{reportados.total}</Badge>
                    </Button>
                    <Button
                        type="button"
                        variant={vista === 'involucrados' ? 'default' : 'outline'}
                        aria-pressed={vista === 'involucrados'}
                        onClick={() => setVista('involucrados')}
                    >
                        <ShieldAlert className="size-4" />
                        ACI donde apareces involucrado
                        <Badge variant={vista === 'involucrados' ? 'secondary' : 'outline'}>{involucrados.total}</Badge>
                    </Button>
                </div>

                {vista === 'reportados' && (
                    <Card className="shared-card">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <ClipboardList className="text-primary size-5" />
                                ACI que reportaste
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="border-sidebar-border/70 dark:border-sidebar-border overflow-x-auto rounded-lg border">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Folio</TableHead>
                                            <TableHead>Fecha del incidente</TableHead>
                                            <TableHead>Hora</TableHead>
                                            <TableHead>Ubicación</TableHead>
                                            <TableHead>Clasificación</TableHead>
                                            <TableHead>Tipo de riesgo</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {reportados.data.length === 0 ? (
                                            <TableRow>
                                                <TableCell colSpan={6} className="text-muted-foreground py-8 text-center">
                                                    No tienes ACI reportados.
                                                </TableCell>
                                            </TableRow>
                                        ) : (
                                            reportados.data.map((aci) => {
                                                const ubicacion = [
                                                    aci.ubicacion,
                                                    aci.zona,
                                                    aci.subzona,
                                                    aci.area,
                                                    aci.subarea,
                                                    aci.descripcion_ubicacion,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ');

                                                return (
                                                    <TableRow key={aci.id}>
                                                        <TableCell className="font-medium">{aci.folio}</TableCell>
                                                        <TableCell>{formatearFecha(aci.fecha_incidente)}</TableCell>
                                                        <TableCell>{formatearHora(aci.hora_incidente)}</TableCell>
                                                        <TableCell className="max-w-sm whitespace-normal">{ubicacion || '—'}</TableCell>
                                                        <TableCell>
                                                            {aci.clasificacion ? <Badge variant="outline">{aci.clasificacion}</Badge> : '—'}
                                                        </TableCell>
                                                        <TableCell>{aci.tipo_riesgo ?? '—'}</TableCell>
                                                    </TableRow>
                                                );
                                            })
                                        )}
                                    </TableBody>
                                </Table>
                            </div>
                            <Paginacion paginador={reportados} />
                        </CardContent>
                    </Card>
                )}

                {vista === 'involucrados' && (
                    <Card className="shared-card">
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <ShieldAlert className="text-primary size-5" />
                                ACI donde apareces como persona involucrada
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            {involucrados.data.length === 0 ? (
                                <p className="text-muted-foreground rounded-lg border py-8 text-center text-sm">
                                    No tienes ACI registrados como persona involucrada.
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {involucrados.data.map((aci) => (
                                        <article key={aci.id} className="border-sidebar-border/70 dark:border-sidebar-border rounded-xl border p-4">
                                            <div className="mb-4 flex flex-wrap items-center gap-2">
                                                <Badge variant="outline">{aci.folio}</Badge>
                                                <span className="text-muted-foreground text-xs">
                                                    Fecha del incidente: {formatearFecha(aci.fecha_incidente)}
                                                </span>
                                                <span className="text-muted-foreground text-xs">
                                                    Hora del accidente: {formatearHora(aci.hora_incidente)}
                                                </span>
                                            </div>
                                            <dl className="grid gap-4 sm:grid-cols-2">
                                                <Campo label="Reporte" valor={aci.reporte_de} />
                                                <Campo label="Descripción" valor={aci.descripcion} />
                                                <Campo label="Posible solución" valor={aci.posible_solucion} />
                                                <Campo label="Descripción de la ubicación" valor={aci.descripcion_ubicacion} />
                                                <Campo label="Descripción del tipo de riesgo" valor={aci.descripcion_tipo_riesgo} />
                                            </dl>
                                        </article>
                                    ))}
                                </div>
                            )}
                            <Paginacion paginador={involucrados} />
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}

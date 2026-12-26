import HeadingSmall from '@/components/heading-small';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Mis Evaluaciones OWD', href: '/portal/mis-evaluaciones-owd' },
];

interface Colaborador {
    id: number;
    nombres: string;
    apellidos: string;
    cedula: string;
}

interface Pregunta {
    id: number;
    fecha: string | null;
    qr: string | null;
    proceso: string | null;
    actividad: string | null;
    tarea: string | null;
    puntuacion: string | null;
    requiere_plan_accion: boolean;
    plan_accion: {
        estado: string;
        fecha_vencimiento: string | null;
        observaciones: string | null;
    } | null;
}

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface PreguntasPaginator {
    data: Pregunta[];
    links: PaginationLink[];
    total: number;
}

function formatearFecha(fecha: string | null): string {
    if (!fecha) return '—';

    return new Date(`${fecha.slice(0, 10)}T00:00:00`).toLocaleDateString('es-CO');
}

function insigniaPuntuacion(puntuacion: string | null) {
    const variant = puntuacion === 'OK' ? 'default' : puntuacion === 'Not Applicable' ? 'secondary' : 'destructive';

    return <Badge variant={variant}>{puntuacion || 'Sin puntuación'}</Badge>;
}

export default function MisEvaluacionesOwd({ colaborador, preguntas }: { colaborador: Colaborador; preguntas: PreguntasPaginator }) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Mis Evaluaciones OWD" />
            <div className="flex h-full flex-1 flex-col gap-6 rounded-xl p-4">
                <HeadingSmall
                    title="Mis Evaluaciones OWD"
                    description={`Consulta tus evaluaciones de trabajo seguro, ${colaborador.nombres} ${colaborador.apellidos}.`}
                    pageTitle
                />

                <Card className="shared-card">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <ClipboardCheck className="text-primary size-5" />
                            Historial de tareas evaluadas
                            <Badge variant="secondary">{preguntas.total}</Badge>
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="border-sidebar-border/70 dark:border-sidebar-border overflow-x-auto rounded-lg border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Fecha</TableHead>
                                        <TableHead>QR</TableHead>
                                        <TableHead>Proceso</TableHead>
                                        <TableHead>Actividad</TableHead>
                                        <TableHead>Tarea</TableHead>
                                        <TableHead>Puntuación</TableHead>
                                        <TableHead>Plan de acción</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {preguntas.data.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={7} className="text-muted-foreground py-8 text-center">
                                                Aún no hay evaluaciones OWD asociadas a tu registro de colaborador.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        preguntas.data.map((pregunta) => (
                                            <TableRow key={pregunta.id}>
                                                <TableCell>{formatearFecha(pregunta.fecha)}</TableCell>
                                                <TableCell>{pregunta.qr ?? '—'}</TableCell>
                                                <TableCell>{pregunta.proceso ?? '—'}</TableCell>
                                                <TableCell>{pregunta.actividad ?? '—'}</TableCell>
                                                <TableCell>{pregunta.tarea ?? '—'}</TableCell>
                                                <TableCell>{insigniaPuntuacion(pregunta.puntuacion)}</TableCell>
                                                <TableCell className="min-w-52">
                                                    {pregunta.plan_accion ? (
                                                        <div className="space-y-1">
                                                            <Badge variant={pregunta.plan_accion.estado === 'Completado' ? 'default' : 'secondary'}>
                                                                {pregunta.plan_accion.estado}
                                                            </Badge>
                                                            {pregunta.plan_accion.fecha_vencimiento && (
                                                                <p className="text-muted-foreground text-xs">
                                                                    Vence: {formatearFecha(pregunta.plan_accion.fecha_vencimiento)}
                                                                </p>
                                                            )}
                                                            {pregunta.plan_accion.observaciones && (
                                                                <p className="text-muted-foreground max-w-sm text-xs whitespace-pre-wrap">
                                                                    {pregunta.plan_accion.observaciones}
                                                                </p>
                                                            )}
                                                        </div>
                                                    ) : pregunta.requiere_plan_accion ? (
                                                        <Badge variant="outline">Sin plan registrado</Badge>
                                                    ) : (
                                                        <span className="text-muted-foreground">No requiere</span>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {preguntas.links.length > 3 && (
                            <div className="flex flex-wrap gap-1">
                                {preguntas.links.map((link, index) => (
                                    <Button
                                        key={index}
                                        variant={link.active ? 'default' : 'outline'}
                                        size="sm"
                                        disabled={!link.url}
                                        asChild={!!link.url}
                                    >
                                        {link.url ? (
                                            <Link href={link.url} preserveScroll dangerouslySetInnerHTML={{ __html: link.label }} />
                                        ) : (
                                            <span dangerouslySetInnerHTML={{ __html: link.label }} />
                                        )}
                                    </Button>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}

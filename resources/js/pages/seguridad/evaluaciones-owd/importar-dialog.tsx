import InputError from '@/components/input-error';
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
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { LoaderCircle, Upload } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

const MESES = [
    { value: 1, label: 'Enero' },
    { value: 2, label: 'Febrero' },
    { value: 3, label: 'Marzo' },
    { value: 4, label: 'Abril' },
    { value: 5, label: 'Mayo' },
    { value: 6, label: 'Junio' },
    { value: 7, label: 'Julio' },
    { value: 8, label: 'Agosto' },
    { value: 9, label: 'Septiembre' },
    { value: 10, label: 'Octubre' },
    { value: 11, label: 'Noviembre' },
    { value: 12, label: 'Diciembre' },
];

interface ImportarEvaluacionesOwdForm {
    archivos: File[];
    mes: number;
    anio: number;
    [key: string]: File[] | number;
}

export function ImportarEvaluacionesOwdDialog({ trigger }: { trigger: React.ReactNode }) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm<ImportarEvaluacionesOwdForm>({
        archivos: [],
        mes: new Date().getMonth() + 1,
        anio: new Date().getFullYear(),
    });
    const mesSeleccionado = MESES.find((mes) => mes.value === data.mes)?.label ?? 'Mes inválido';

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('seguridad.evaluaciones-owd.importar'), {
            forceFormData: true,
            onSuccess: () => {
                reset();
                setOpen(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <Upload className="size-5 text-emerald-600 dark:text-emerald-400" />
                        Importar Evaluaciones OWD desde Excel
                    </DialogTitle>
                    <DialogDescription>
                        Sube uno o varios archivos con el formato "REPORTE OWD" (hoja "Data OWD"). Cada fila es una pregunta evaluada; las que
                        coincidan en QR Safety, fecha de evaluación, proceso, actividad, tarea y versión con una ya importada se cuentan como
                        duplicadas y no se vuelven a guardar. Las filas cuyo QR Safety no coincida con ningún colaborador se guardan igual, para no
                        perder información, pero se reportan aparte. Solo se importarán las filas con fecha del mes y año seleccionados.
                    </DialogDescription>
                </DialogHeader>
                <form className="space-y-4" onSubmit={submit}>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-2">
                            <Label htmlFor="owd-mes">Mes de carga</Label>
                            <Select value={String(data.mes)} onValueChange={(value) => setData('mes', Number(value))} disabled={processing}>
                                <SelectTrigger id="owd-mes">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {MESES.map((mes) => (
                                        <SelectItem key={mes.value} value={String(mes.value)}>
                                            {mes.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.mes} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="owd-anio">Año</Label>
                            <Input
                                id="owd-anio"
                                type="number"
                                min={2000}
                                max={2100}
                                value={data.anio}
                                onChange={(event) => setData('anio', Number(event.target.value))}
                                disabled={processing}
                            />
                            <InputError message={errors.anio} />
                        </div>
                    </div>

                    <div
                        aria-live="polite"
                        className="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
                    >
                        Se importarán evaluaciones de{' '}
                        <strong>
                            {mesSeleccionado} {data.anio}
                        </strong>
                        ; las filas de otros períodos se omitirán.
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="archivos">Archivo(s) Excel (.xlsx)</Label>
                        <input
                            id="archivos"
                            type="file"
                            accept=".xlsx,.xls"
                            multiple
                            className="text-sm"
                            onChange={(e) => setData('archivos', Array.from(e.target.files ?? []))}
                            disabled={processing}
                        />
                        <InputError message={errors.archivos} />
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={processing || data.archivos.length === 0 || data.anio < 2000 || data.anio > 2100}>
                            {processing && <LoaderCircle className="size-4 animate-spin" />}
                            Importar {mesSeleccionado} {data.anio}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

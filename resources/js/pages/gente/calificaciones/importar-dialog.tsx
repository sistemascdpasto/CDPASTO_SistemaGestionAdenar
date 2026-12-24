import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { FileSpreadsheet, LoaderCircle, Upload } from 'lucide-react';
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

interface ImportarForm {
    archivo: File | null;
    mes: number;
    anio: number;
    [key: string]: File | number | null;
}

export function ImportarCalificacionesDialog({ trigger }: { trigger: React.ReactNode }) {
    const [open, setOpen] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm<ImportarForm>({
        archivo: null,
        mes: new Date().getMonth() + 1,
        anio: new Date().getFullYear(),
    });
    const mesSeleccionado = MESES.find((mes) => mes.value === data.mes)?.label ?? 'Mes inválido';

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/modules/gente/calificaciones/importar', {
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
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2 text-base font-bold">
                        <Upload className="h-5 w-5 text-amber-600 dark:text-amber-400" />
                        Importar Calificaciones desde Excel
                    </DialogTitle>
                    <DialogDescription className="text-xs text-muted-foreground">
                        Selecciona el archivo Excel (.xlsx, .xls) o CSV con las columnas:
                        <br />
                        <span className="font-semibold text-foreground">
                            COLABORADOR, IDENTIFICACIÓN, MÓDULO, ID, CARGO, CENTRO DISTRIBUCIÓN, NOTA MÓDULO
                        </span>
                        <br />
                        La identificación debe coincidir con la cédula registrada del colaborador.
                    </DialogDescription>
                </DialogHeader>

                <form className="space-y-4 pt-2" onSubmit={submit}>
                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-2">
                            <label htmlFor="calificaciones-mes" className="text-sm font-medium">Mes de carga</label>
                            <Select
                                value={String(data.mes)}
                                onValueChange={(value) => setData('mes', Number(value))}
                                disabled={processing}
                            >
                                <SelectTrigger id="calificaciones-mes">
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
                            <label htmlFor="calificaciones-anio" className="text-sm font-medium">Año</label>
                            <Input
                                id="calificaciones-anio"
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

                    <div aria-live="polite" className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                        Este archivo se cargará para <strong>{mesSeleccionado} {data.anio}</strong>.
                    </div>

                    <div className="rounded-lg border border-dashed border-border p-4 text-center">
                        <FileSpreadsheet className="mx-auto h-8 w-8 text-amber-500" />
                        <div className="mt-2 text-xs text-muted-foreground">Formato aceptado: .xlsx, .xls, .csv</div>
                        <input
                            id="archivo"
                            type="file"
                            accept=".xlsx,.xls,.csv"
                            className="mt-3 block w-full text-xs text-muted-foreground file:mr-4 file:rounded-md file:border-0 file:bg-amber-50 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-amber-700 hover:file:bg-amber-100 dark:file:bg-amber-950 dark:file:text-amber-300"
                            onChange={(e) => setData('archivo', e.target.files?.[0] ?? null)}
                        />
                        <InputError message={errors.archivo} className="mt-2" />
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            className="bg-amber-600 text-white hover:bg-amber-700"
                            disabled={processing || !data.archivo || data.mes < 1 || data.mes > 12 || data.anio < 2000 || data.anio > 2100}
                        >
                            {processing && <LoaderCircle className="mr-2 h-4 w-4 animate-spin" />}
                            Importar {mesSeleccionado} {data.anio}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

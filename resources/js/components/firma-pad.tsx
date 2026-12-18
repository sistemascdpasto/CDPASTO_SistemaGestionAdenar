import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { PenLine } from 'lucide-react';
import { forwardRef, useEffect, useImperativeHandle, useRef, useState } from 'react';

export interface FirmaPadHandle {
    getFile: () => Promise<File | null>;
    /** Dibuja una imagen ya guardada en el canvas, como si el usuario la hubiera trazado — permite reutilizar una firma existente en vez de volver a firmar. */
    loadFromUrl: (url: string) => Promise<void>;
    clear: () => void;
}

interface FirmaPadProps {
    label?: string;
    fileName?: string;
    helpText?: string;
    canvasClassName?: string;
    expandable?: boolean;
}

export const FirmaPad = forwardRef<FirmaPadHandle, FirmaPadProps>(function FirmaPad(
    {
        label = 'Firma (opcional)',
        fileName = 'firma.png',
        helpText = 'Dibuja tu firma aquí.',
        canvasClassName = '',
        expandable = false,
    },
    ref,
) {
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const drawing = useRef(false);
    const [hasSignature, setHasSignature] = useState(false);
    const [firmaGuardada, setFirmaGuardada] = useState<string | null>(null);
    const [dialogAbierto, setDialogAbierto] = useState(false);
    const [firmaBorrador, setFirmaBorrador] = useState(false);

    const getContext = () => canvasRef.current?.getContext('2d') ?? null;

    const posFromEvent = (e: React.PointerEvent<HTMLCanvasElement>) => {
        const canvas = canvasRef.current!;
        const rect = canvas.getBoundingClientRect();
        return {
            x: ((e.clientX - rect.left) / rect.width) * canvas.width,
            y: ((e.clientY - rect.top) / rect.height) * canvas.height,
        };
    };

    const start = (e: React.PointerEvent<HTMLCanvasElement>) => {
        drawing.current = true;
        const ctx = getContext();
        const { x, y } = posFromEvent(e);
        ctx?.beginPath();
        ctx?.moveTo(x, y);
    };

    const move = (e: React.PointerEvent<HTMLCanvasElement>) => {
        if (!drawing.current) return;
        const ctx = getContext();
        if (!ctx) return;
        const { x, y } = posFromEvent(e);
        ctx.lineWidth = expandable ? 6 : 2;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111827';
        ctx.lineTo(x, y);
        ctx.stroke();
        setHasSignature(true);
        if (expandable) setFirmaBorrador(true);
    };

    const end = () => {
        drawing.current = false;
    };

    const limpiarLienzo = () => {
        const canvas = canvasRef.current;
        const ctx = getContext();
        if (canvas && ctx) ctx.clearRect(0, 0, canvas.width, canvas.height);
        if (expandable) {
            setFirmaBorrador(false);
        } else {
            setHasSignature(false);
        }
    };

    const limpiar = () => {
        limpiarLienzo();
        if (expandable) {
            setFirmaGuardada(null);
            setHasSignature(false);
        }
    };

    useEffect(() => {
        if (!expandable || !dialogAbierto) return;

        const canvas = canvasRef.current;
        const ctx = getContext();
        if (!canvas || !ctx) return;

        ctx.clearRect(0, 0, canvas.width, canvas.height);
        setFirmaBorrador(Boolean(firmaGuardada));

        if (firmaGuardada) {
            const image = new Image();
            image.onload = () => {
                const scale = Math.min(canvas.width / image.width, canvas.height / image.height);
                const x = (canvas.width - image.width * scale) / 2;
                const y = (canvas.height - image.height * scale) / 2;
                ctx.drawImage(image, x, y, image.width * scale, image.height * scale);
            };
            image.src = firmaGuardada;
        }
    }, [dialogAbierto, expandable, firmaGuardada]);

    useImperativeHandle(ref, () => ({
        getFile: () =>
            new Promise((resolve) => {
                if (expandable) {
                    if (!firmaGuardada) {
                        resolve(null);
                        return;
                    }

                    const image = new Image();
                    image.onload = () => {
                        const canvas = document.createElement('canvas');
                        canvas.width = 1200;
                        canvas.height = 500;
                        const ctx = canvas.getContext('2d');
                        if (!ctx) {
                            resolve(null);
                            return;
                        }

                        const scale = Math.min(canvas.width / image.width, canvas.height / image.height);
                        const x = (canvas.width - image.width * scale) / 2;
                        const y = (canvas.height - image.height * scale) / 2;
                        ctx.drawImage(image, x, y, image.width * scale, image.height * scale);
                        canvas.toBlob((blob) => {
                            resolve(blob ? new File([blob], fileName, { type: 'image/png' }) : null);
                        }, 'image/png');
                    };
                    image.onerror = () => resolve(null);
                    image.src = firmaGuardada;
                    return;
                }

                const canvas = canvasRef.current;
                if (!canvas || !hasSignature) {
                    resolve(null);
                    return;
                }
                canvas.toBlob((blob) => {
                    resolve(blob ? new File([blob], fileName, { type: 'image/png' }) : null);
                }, 'image/png');
            }),
        loadFromUrl: (url: string) =>
            new Promise<void>((resolve) => {
                if (expandable) {
                    const image = new Image();
                    image.crossOrigin = 'anonymous';
                    image.onload = () => {
                        const canvas = document.createElement('canvas');
                        canvas.width = 1200;
                        canvas.height = 500;
                        const ctx = canvas.getContext('2d');
                        if (!ctx) {
                            resolve();
                            return;
                        }

                        const scale = Math.min(canvas.width / image.width, canvas.height / image.height);
                        const x = (canvas.width - image.width * scale) / 2;
                        const y = (canvas.height - image.height * scale) / 2;
                        ctx.drawImage(image, x, y, image.width * scale, image.height * scale);
                        setFirmaGuardada(canvas.toDataURL('image/png'));
                        setHasSignature(true);
                        resolve();
                    };
                    image.onerror = () => resolve();
                    image.src = url;
                    return;
                }

                const canvas = canvasRef.current;
                const ctx = getContext();
                if (!canvas || !ctx) {
                    resolve();
                    return;
                }
                const img = new Image();
                img.crossOrigin = 'anonymous';
                img.onload = () => {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    const scale = Math.min(canvas.width / img.width, canvas.height / img.height);
                    const x = (canvas.width - img.width * scale) / 2;
                    const y = (canvas.height - img.height * scale) / 2;
                    ctx.drawImage(img, x, y, img.width * scale, img.height * scale);
                    setHasSignature(true);
                    resolve();
                };
                img.onerror = () => resolve();
                img.src = url;
            }),
        clear: limpiar,
    }));

    const guardarFirma = () => {
        const canvas = canvasRef.current;
        const firma = firmaBorrador && canvas ? canvas.toDataURL('image/png') : null;
        setFirmaGuardada(firma);
        setHasSignature(Boolean(firma));
        setDialogAbierto(false);
    };

    const cambiarDialog = (open: boolean) => {
        setDialogAbierto(open);
        if (!open) {
            setFirmaBorrador(Boolean(firmaGuardada));
            setHasSignature(Boolean(firmaGuardada));
        }
    };

    if (expandable) {
        return (
            <div className="grid gap-2">
                {(label || hasSignature) && (
                    <div className="flex items-center justify-between">
                        {label && <Label className="text-foreground text-xs font-medium">{label}</Label>}
                    </div>
                )}
                <button
                    type="button"
                    onClick={() => setDialogAbierto(true)}
                    className="border-input flex min-h-32 w-full flex-col items-center justify-center gap-2 overflow-hidden rounded-md border bg-white p-3 text-sm text-slate-700 transition hover:border-primary"
                >
                    {firmaGuardada ? (
                        <img src={firmaGuardada} alt="Firma registrada" className="h-24 w-full object-contain" />
                    ) : (
                        <PenLine className="h-6 w-6" />
                    )}
                    <span>{hasSignature ? 'Editar firma' : 'Firmar'}</span>
                </button>
                {helpText && <p className="text-muted-foreground text-xs">{helpText}</p>}

                <Dialog open={dialogAbierto} onOpenChange={cambiarDialog}>
                    <DialogContent className="sm:max-w-4xl">
                        <DialogHeader>
                            <DialogTitle>{label || 'Firmar'}</DialogTitle>
                        </DialogHeader>
                        <canvas
                            ref={canvasRef}
                            width={1200}
                            height={500}
                            className="border-input h-64 w-full touch-none rounded-md border bg-white sm:h-80"
                            onPointerDown={start}
                            onPointerMove={move}
                            onPointerUp={end}
                            onPointerLeave={end}
                        />
                        {helpText && <p className="text-muted-foreground text-xs">{helpText}</p>}
                        <DialogFooter className="flex-row justify-between sm:justify-between">
                            <Button type="button" variant="outline" onClick={limpiarLienzo} disabled={!firmaBorrador}>
                                Limpiar
                            </Button>
                            <Button type="button" onClick={guardarFirma}>
                                Guardar
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </div>
        );
    }

    return (
        <div className="grid gap-2">
            {(label || hasSignature) && (
                <div className="flex items-center justify-between">
                    {label && <Label className="text-foreground text-xs font-medium">{label}</Label>}
                    {hasSignature && (
                        <Button type="button" variant="ghost" size="sm" onClick={limpiar}>
                            Limpiar
                        </Button>
                    )}
                </div>
            )}
            <canvas
                ref={canvasRef}
                width={400}
                height={150}
                className={`border-input touch-none rounded-md border bg-white ${canvasClassName}`}
                onPointerDown={start}
                onPointerMove={move}
                onPointerUp={end}
                onPointerLeave={end}
            />
            {helpText && <p className="text-muted-foreground text-xs">{helpText}</p>}
        </div>
    );
});

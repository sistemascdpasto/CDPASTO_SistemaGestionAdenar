import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { forwardRef, useImperativeHandle, useRef, useState } from 'react';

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
}

export const FirmaPad = forwardRef<FirmaPadHandle, FirmaPadProps>(function FirmaPad(
    { label = 'Firma (opcional)', fileName = 'firma.png', helpText = 'Dibuja tu firma aquí.', canvasClassName = '' },
    ref,
) {
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const drawing = useRef(false);
    const [hasSignature, setHasSignature] = useState(false);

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
        ctx.lineWidth = 2;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111827';
        ctx.lineTo(x, y);
        ctx.stroke();
        setHasSignature(true);
    };

    const end = () => {
        drawing.current = false;
    };

    const limpiar = () => {
        const canvas = canvasRef.current;
        const ctx = getContext();
        if (canvas && ctx) ctx.clearRect(0, 0, canvas.width, canvas.height);
        setHasSignature(false);
    };

    useImperativeHandle(ref, () => ({
        getFile: () =>
            new Promise((resolve) => {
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
            <div className="relative">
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
                {helpText && !hasSignature && (
                    <p className="text-muted-foreground pointer-events-none absolute inset-0 flex items-center justify-center text-xs">
                        {helpText}
                    </p>
                )}
            </div>
        </div>
    );
});

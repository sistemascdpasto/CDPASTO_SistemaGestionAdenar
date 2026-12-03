import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Camera, FlipHorizontal2, RefreshCw, Timer, TriangleAlert, Video, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';

const OPCIONES_TIMER = [5, 10, 15] as const;
type OpcionTimer = (typeof OPCIONES_TIMER)[number];
type FacingMode  = 'environment' | 'user'; // trasera | frontal

interface DispositivoCamara {
    deviceId: string;
    label: string;
    isVirtual: boolean;
}

function esCamaraVirtual(label: string): boolean {
    const l = label.toLowerCase();
    return (
        l.includes('virtual') ||
        l.includes('obs') ||
        l.includes('vcam') ||
        l.includes('droidcam') ||
        l.includes('manycam') ||
        l.includes('snap camera') ||
        l.includes('unity') ||
        l.includes('ndi')
    );
}

/**
 * Diálogo para tomar una fotografía con la cámara del dispositivo y devolverla
 * como `File` (JPEG). Incluye temporizador configurable: 5, 10 o 15 segundos,
 * detección y omisión de cámaras virtuales, y selector de cámara.
 */
export function CameraCaptureDialog({
    open,
    onOpenChange,
    onCapture,
    titulo = 'Tomar fotografía',
    marcaAgua,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCapture: (file: File) => void;
    titulo?: string;
    /** Si se pasa, se sobreimprime en la esquina inferior derecha de la foto */
    marcaAgua?: { fecha: string; hora: string; lugar: string };
}) {
    const videoRef         = useRef<HTMLVideoElement>(null);
    const streamRef        = useRef<MediaStream | null>(null);
    const fallbackInputRef = useRef<HTMLInputElement>(null);
    const countdownRef     = useRef<ReturnType<typeof setTimeout> | null>(null);

    const [error,              setError]              = useState<string | null>(null);
    const [listo,              setListo]              = useState(false);
    const [cuenta,             setCuenta]             = useState<number | null>(null);
    const [segundosSel,        setSegundosSel]        = useState<OpcionTimer>(5);
    const [camara,             setCamara]             = useState<FacingMode>('user');
    const [dispositivos,       setDispositivos]       = useState<DispositivoCamara[]>([]);
    const [selectedDeviceId,   setSelectedDeviceId]   = useState<string>('');
    const [direccionGps,       setDireccionGps]       = useState<string>('');

    const detener = useCallback(() => {
        streamRef.current?.getTracks().forEach((t) => t.stop());
        streamRef.current = null;
        setListo(false);
        setCuenta(null);
        if (countdownRef.current) { clearTimeout(countdownRef.current); countdownRef.current = null; }
    }, []);

    const iniciar = useCallback(async (deviceIdToUse?: string, facing: FacingMode = camara) => {
        setError(null);
        setListo(false);
        setCuenta(null);

        // Detener stream anterior si existe
        streamRef.current?.getTracks().forEach((t) => t.stop());
        streamRef.current = null;

        if (!navigator.mediaDevices?.getUserMedia) {
            setError('Este dispositivo o navegador no permite usar la cámara. Puedes adjuntar una foto desde el archivo.');
            return;
        }

        try {
            let targetId = deviceIdToUse || selectedDeviceId;

            // Si aún no tenemos targetId, buscar si ya podemos enumerar dispositivos físicos
            if (!targetId && navigator.mediaDevices.enumerateDevices) {
                try {
                    const allDevs = await navigator.mediaDevices.enumerateDevices();
                    const vDevs = allDevs.filter((d) => d.kind === 'videoinput');
                    const realCam = vDevs.find((d) => d.label && !esCamaraVirtual(d.label));
                    if (realCam && realCam.deviceId) {
                        targetId = realCam.deviceId;
                    }
                } catch {
                    // ignorar y seguir con constraints básicas
                }
            }

            const constraints: MediaStreamConstraints = {
                video: targetId
                    ? { deviceId: { exact: targetId } }
                    : { facingMode: { ideal: facing } },
                audio: false,
            };

            const stream = await navigator.mediaDevices.getUserMedia(constraints);
            streamRef.current = stream;

            if (videoRef.current) {
                videoRef.current.srcObject = stream;
                try {
                    await videoRef.current.play();
                } catch (playErr) {
                    console.warn('Video play interrupted:', playErr);
                }
                setListo(true);
            }

            // Enumerar todos los dispositivos de video disponibles
            if (navigator.mediaDevices.enumerateDevices) {
                const devs = await navigator.mediaDevices.enumerateDevices();
                const videoInputs: DispositivoCamara[] = devs
                    .filter((d) => d.kind === 'videoinput')
                    .map((d, index) => ({
                        deviceId: d.deviceId,
                        label: d.label || `Cámara ${index + 1}`,
                        isVirtual: esCamaraVirtual(d.label || ''),
                    }));

                setDispositivos(videoInputs);

                const activeTrack = stream.getVideoTracks()[0];
                const activeLabel = activeTrack?.label || '';
                const activeTrackSettings = activeTrack?.getSettings?.();
                const currentActiveId = activeTrackSettings?.deviceId || targetId || (videoInputs[0]?.deviceId ?? '');

                // Si la cámara activa es virtual y hay una cámara física disponible, cambiar automáticamente
                if (esCamaraVirtual(activeLabel)) {
                    const camaraFisica = videoInputs.find((d) => !d.isVirtual && d.deviceId);
                    if (camaraFisica && camaraFisica.deviceId !== currentActiveId) {
                        setSelectedDeviceId(camaraFisica.deviceId);
                        void iniciar(camaraFisica.deviceId, facing);
                        return;
                    }
                }

                if (currentActiveId) {
                    setSelectedDeviceId(currentActiveId);
                }
            }
        } catch {
            setError('No se pudo acceder a la cámara. Revisa los permisos del navegador o selecciona otra cámara.');
        }
    }, [camara, selectedDeviceId]);

    useEffect(() => {
        if (open) {
            void iniciar();
        } else {
            detener();
        }
        return () => detener();
    }, [open, iniciar, detener]);

    // ── Geolocalización GPS para marca de agua ────────────────────────────────
    useEffect(() => {
        if (!open || !marcaAgua) return;
        if (!navigator.geolocation) return;
        navigator.geolocation.getCurrentPosition(
            async (pos) => {
                const { latitude, longitude } = pos.coords;
                try {
                    const res = await fetch(
                        `https://nominatim.openstreetmap.org/reverse?lat=${latitude}&lon=${longitude}&format=json&addressdetails=1`,
                        { headers: { 'Accept-Language': 'es' } }
                    );
                    const data = await res.json() as { display_name?: string; address?: Record<string, string> };
                    // Construir dirección legible: calle + número + ciudad
                    const a = data.address ?? {};
                    const calle = a['road'] ?? a['pedestrian'] ?? a['neighbourhood'] ?? '';
                    const num   = a['house_number'] ?? '';
                    const ciudad = a['city'] ?? a['town'] ?? a['village'] ?? a['county'] ?? '';
                    const depto  = a['state'] ?? '';
                    const partes = [calle + (num ? ' # ' + num : ''), ciudad, depto].filter(Boolean);
                    setDireccionGps(partes.join(', ') || data.display_name?.split(',').slice(0, 3).join(',') || '');
                } catch {
                    setDireccionGps(`${latitude.toFixed(5)}, ${longitude.toFixed(5)}`);
                }
            },
            () => { /* sin permiso — se usa el lugar pasado por prop */ },
            { timeout: 8000, maximumAge: 60000 }
        );
    }, [open, marcaAgua]);

    // ── Captura real ──────────────────────────────────────────────────────────
    const capturar = useCallback(() => {
        const video = videoRef.current;
        if (!video || !video.videoWidth) return;
        const MAX_LADO = 1920;
        const escala = Math.min(1, MAX_LADO / Math.max(video.videoWidth, video.videoHeight));
        const canvas = document.createElement('canvas');
        canvas.width  = Math.round(video.videoWidth  * escala);
        canvas.height = Math.round(video.videoHeight * escala);
        const ctx = canvas.getContext('2d');
        if (!ctx) return;
        ctx.drawImage(video, 0, 0, canvas.width, canvas.height);

        // ── Marca de agua estilo overlay (solo cuando se usa la cámara) ──────────
        if (marcaAgua) {
            const ahora  = new Date();
            const hora   = ahora.toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit', hour12: false });
            const fecha  = ahora.toLocaleDateString('es-CO', { day: '2-digit', month: '2-digit', year: 'numeric' });
            const dia    = ahora.toLocaleDateString('es-CO', { weekday: 'short' });
            const lugar  = direccionGps || marcaAgua.lugar;

            const W = canvas.width;
            const H = canvas.height;

            // Fondo semitransparente en la franja inferior
            const franjaH = Math.round(H * 0.18);
            ctx.fillStyle = 'rgba(0,0,0,0.52)';
            ctx.fillRect(0, H - franjaH, W, franjaH);

            // Separador vertical
            const sepX   = Math.round(W * 0.32);
            const padV   = Math.round(franjaH * 0.12);
            ctx.fillStyle = 'rgba(255,255,255,0.35)';
            ctx.fillRect(sepX, H - franjaH + padV, 2, franjaH - padV * 2);

            // Hora (izquierda, muy grande)
            const horaSize = Math.round(franjaH * 0.5);
            ctx.font      = `bold ${horaSize}px monospace`;
            ctx.fillStyle = '#ffffff';
            ctx.textAlign     = 'left';
            ctx.textBaseline  = 'middle';
            ctx.fillText(hora, Math.round(W * 0.03), H - franjaH / 2);

            // Fecha y día (derecha arriba)
            const fechaSize = Math.round(franjaH * 0.22);
            ctx.font = `${fechaSize}px monospace`;
            ctx.textAlign    = 'left';
            ctx.textBaseline = 'top';
            ctx.fillText(fecha, sepX + Math.round(W * 0.02), H - franjaH + padV);
            ctx.font = `bold ${fechaSize}px monospace`;
            ctx.fillText(dia.charAt(0).toUpperCase() + dia.slice(1), sepX + Math.round(W * 0.02), H - franjaH + padV + fechaSize + 4);

            // Dirección (abajo, ancho completo)
            const dirSize = Math.round(franjaH * 0.19);
            ctx.font = `${dirSize}px sans-serif`;
            ctx.textAlign    = 'left';
            ctx.textBaseline = 'bottom';
            // Truncar si es muy largo
            const maxW = W - Math.round(W * 0.04);
            let dirText = lugar;
            while (ctx.measureText(dirText).width > maxW && dirText.length > 10) {
                dirText = dirText.slice(0, -4) + '…';
            }
            ctx.fillText(dirText, Math.round(W * 0.02), H - Math.round(franjaH * 0.08));
        }

        canvas.toBlob(
            (blob) => {
                if (!blob) return;
                onCapture(new File([blob], `foto-${Date.now()}.jpg`, { type: 'image/jpeg' }));
                onOpenChange(false);
            },
            'image/jpeg',
            0.85,
        );
    }, [onCapture, onOpenChange, marcaAgua, direccionGps]);

    // ── Cuenta regresiva ──────────────────────────────────────────────────────
    const iniciarTemporizador = () => {
        if (!listo) return;
        setCuenta(segundosSel);
    };

    useEffect(() => {
        if (cuenta === null) return;
        if (cuenta === 0) {
            setCuenta(null);
            capturar();
            return;
        }
        countdownRef.current = setTimeout(() => setCuenta((c) => (c !== null ? c - 1 : null)), 1000);
        return () => { if (countdownRef.current) clearTimeout(countdownRef.current); };
    }, [cuenta, capturar]);

    const cancelarTemporizador = () => {
        if (countdownRef.current) { clearTimeout(countdownRef.current); countdownRef.current = null; }
        setCuenta(null);
    };

    const cambiarCamara = () => {
        if (dispositivos.length > 1) {
            // Ciclar a la siguiente cámara disponible
            const currentIndex = dispositivos.findIndex((d) => d.deviceId === selectedDeviceId);
            const nextIndex = (currentIndex + 1) % dispositivos.length;
            const nextDev = dispositivos[nextIndex];
            if (nextDev) {
                setSelectedDeviceId(nextDev.deviceId);
                void iniciar(nextDev.deviceId);
                return;
            }
        }
        const nueva: FacingMode = camara === 'environment' ? 'user' : 'environment';
        setCamara(nueva);
        void iniciar(undefined, nueva);
    };

    const desdeArchivo = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (file) { onCapture(file); onOpenChange(false); }
        e.target.value = '';
    };

    const enConteo = cuenta !== null;

    // Arco SVG para la cuenta regresiva
    const radio  = 54;
    const circum = 2 * Math.PI * radio;
    const pct    = enConteo && cuenta !== null ? (cuenta / segundosSel) * 100 : 0;
    const dash   = (pct / 100) * circum;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{titulo}</DialogTitle>
                </DialogHeader>

                <div className="grid gap-3">
                    {error ? (
                        <div className="flex items-start gap-2 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">
                            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" />
                            <div className="flex-1">
                                <p>{error}</p>
                            </div>
                        </div>
                    ) : (
                        <div className="relative overflow-hidden rounded-lg border border-border bg-black">
                            <video ref={videoRef} playsInline autoPlay muted className="aspect-video w-full object-cover" />

                            {/* Botón cambiar cámara — esquina superior derecha */}
                            {listo && !enConteo && dispositivos.length > 1 && (
                                <button
                                    type="button"
                                    onClick={cambiarCamara}
                                    title="Cambiar a la siguiente cámara"
                                    className="absolute right-2 top-2 flex size-8 items-center justify-center rounded-full bg-black/50 text-white backdrop-blur-sm transition hover:bg-black/70"
                                >
                                    <FlipHorizontal2 className="size-4" />
                                </button>
                            )}

                            {/* Overlay cuenta regresiva */}
                            {enConteo && (
                                <div className="absolute inset-0 flex flex-col items-center justify-center bg-black/50">
                                    <div className="relative flex items-center justify-center">
                                        <svg width="128" height="128" viewBox="0 0 128 128">
                                            <circle cx="64" cy="64" r={radio} fill="none" stroke="rgba(255,255,255,0.2)" strokeWidth="8" />
                                            <circle
                                                cx="64" cy="64" r={radio}
                                                fill="none"
                                                stroke="white"
                                                strokeWidth="8"
                                                strokeLinecap="round"
                                                strokeDasharray={`${dash} ${circum}`}
                                                transform="rotate(-90 64 64)"
                                                style={{ transition: 'stroke-dasharray 0.9s linear' }}
                                            />
                                        </svg>
                                        <div className="absolute flex flex-col items-center">
                                            <span className="text-5xl font-extrabold leading-none text-white drop-shadow-lg">
                                                {cuenta}
                                            </span>
                                            <span className="mt-0.5 text-xs font-medium text-white/70">seg</span>
                                        </div>
                                    </div>
                                    <p className="mt-2 text-sm font-medium text-white/80">Preparándose para capturar…</p>
                                </div>
                            )}
                        </div>
                    )}

                    <input ref={fallbackInputRef} type="file" accept="image/*" capture="environment" className="hidden" onChange={desdeArchivo} />

                    {/* Selector de cámara si hay más de una */}
                    {dispositivos.length > 1 && !enConteo && (
                        <div className="flex items-center gap-2">
                            <Video className="size-3.5 shrink-0 text-muted-foreground" />
                            <span className="text-xs text-muted-foreground">Dispositivo:</span>
                            <select
                                value={selectedDeviceId}
                                onChange={(e) => {
                                    const id = e.target.value;
                                    setSelectedDeviceId(id);
                                    void iniciar(id);
                                }}
                                className="h-8 flex-1 rounded-md border border-input bg-background px-2 text-xs text-foreground focus:outline-none focus:ring-1 focus:ring-emerald-500"
                            >
                                {dispositivos.map((d) => (
                                    <option key={d.deviceId} value={d.deviceId}>
                                        {d.label} {d.isVirtual ? ' (Cámara Virtual)' : ''}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    {/* Selector de duración del temporizador */}
                    {!error && !enConteo && (
                        <div className="flex items-center gap-2">
                            <Timer className="size-3.5 shrink-0 text-muted-foreground" />
                            <span className="text-xs text-muted-foreground">Temporizador:</span>
                            <div className="flex gap-1">
                                {OPCIONES_TIMER.map((s) => (
                                    <button
                                        key={s}
                                        type="button"
                                        onClick={() => setSegundosSel(s)}
                                        className={`rounded-md px-2.5 py-1 text-xs font-semibold transition-colors ${
                                            segundosSel === s
                                                ? 'bg-primary text-primary-foreground'
                                                : 'bg-muted text-muted-foreground hover:bg-muted/80'
                                        }`}
                                    >
                                        {s}s
                                    </button>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="flex flex-wrap justify-end gap-2">
                        <Button type="button" variant="outline" onClick={() => fallbackInputRef.current?.click()} disabled={enConteo}>
                            Adjuntar desde archivo
                        </Button>

                        {error ? (
                            <Button type="button" variant="secondary" onClick={() => void iniciar()}>
                                <RefreshCw className="size-4" />
                                Reintentar cámara
                            </Button>
                        ) : enConteo ? (
                            <Button type="button" variant="destructive" onClick={cancelarTemporizador}>
                                <X className="size-4" />
                                Cancelar ({cuenta}s)
                            </Button>
                        ) : (
                            <>
                                {/* Iniciar temporizador con el tiempo seleccionado */}
                                <Button type="button" variant="secondary" onClick={iniciarTemporizador} disabled={!listo}
                                    title={`Captura automática en ${segundosSel} segundos`}>
                                    <Timer className="size-4" />
                                    {segundosSel}s
                                </Button>

                                {/* Captura inmediata */}
                                <Button type="button" onClick={capturar} disabled={!listo}>
                                    <Camera className="size-4" />
                                    Capturar
                                </Button>
                            </>
                        )}
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

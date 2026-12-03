import { FirmaPad, type FirmaPadHandle } from '@/components/firma-pad';
import { Input } from '@/components/ui/input';

// ─── Modo edición (create / show editable) ────────────────────────────────────

interface EditProps {
    mode: 'edit';
    // Quien entrega
    nombreEntrega: string;
    firmaEntregaRef: React.RefObject<FirmaPadHandle | null>;
    // Quien recibe
    nombreRecibe: string;
    onNombreRecibe: (v: string) => void;
    firmaRecibeRef: React.RefObject<FirmaPadHandle | null>;
    errors?: Record<string, string>;
}

// ─── Modo lectura (show / detalle) ────────────────────────────────────────────

interface ReadProps {
    mode: 'read';
    nombreEntrega?: string | null;
    firmaEntrega?:  string | null;
    nombreRecibe?:  string | null;
    firmaRecibe?:   string | null;
}

type Props = EditProps | ReadProps;

// ─── Sub-componentes ─────────────────────────────────────────────────────────

function FirmaSlot({ titulo, children }: { titulo: string; children: React.ReactNode }) {
    return (
        <div className="flex flex-col items-center gap-3 flex-1 min-w-0">
            <p className="text-xs font-semibold text-muted-foreground uppercase tracking-wide text-center">
                {titulo}
            </p>
            {children}
        </div>
    );
}

/** Canvas vacío en modo edición — el nombre se escribe debajo */
function SlotEdicion({
    titulo,
    firmaPadRef,
    fileName,
    nombreValor,
    onNombreChange,
    nombreReadOnly,
    errorNombre,
}: {
    titulo: string;
    firmaPadRef: React.RefObject<FirmaPadHandle | null>;
    fileName: string;
    nombreValor: string;
    onNombreChange?: (v: string) => void;
    nombreReadOnly?: boolean;
    errorNombre?: string;
}) {
    return (
        <FirmaSlot titulo={titulo}>
            <FirmaPad
                ref={firmaPadRef}
                label=""
                fileName={fileName}
                helpText="Firme aquí"
                canvasClassName="w-full"
            />
            <div className="w-full max-w-[400px]">
                <Input
                    value={nombreValor}
                    readOnly={nombreReadOnly}
                    onChange={e => onNombreChange?.(e.target.value)}
                    className="h-8 text-center text-sm font-semibold"
                    placeholder="Nombre completo..."
                />
                {errorNombre && <p className="mt-1 text-center text-[11px] text-red-500">{errorNombre}</p>}
            </div>
        </FirmaSlot>
    );
}

/** Imagen guardada en modo lectura — nombre debajo de la imagen */
function SlotLectura({ titulo, src, nombre }: { titulo: string; src?: string | null; nombre?: string | null }) {
    return (
        <FirmaSlot titulo={titulo}>
            {src ? (
                <img src={src} alt={`Firma ${titulo}`}
                    className="h-[150px] w-full max-w-[400px] rounded-md border border-input bg-white object-contain" />
            ) : (
                <div className="flex h-[150px] w-full max-w-[400px] items-center justify-center rounded-md border border-dashed border-input bg-white">
                    <p className="text-xs text-muted-foreground">Sin firma</p>
                </div>
            )}
            <p className="text-sm font-semibold text-foreground text-center">
                {nombre ?? '—'}
            </p>
        </FirmaSlot>
    );
}

// ─── Componente principal ─────────────────────────────────────────────────────

export default function SeccionFirmas(props: Props) {
    if (props.mode === 'edit') {
        const {
            nombreEntrega, firmaEntregaRef,
            nombreRecibe, onNombreRecibe, firmaRecibeRef,
            errors = {},
        } = props;

        return (
            <div className="flex flex-col sm:flex-row gap-8 justify-center">
                <SlotEdicion
                    titulo="Firma de quien entrega"
                    firmaPadRef={firmaEntregaRef}
                    fileName="firma_entrega.png"
                    nombreValor={nombreEntrega}
                    nombreReadOnly
                />
                <SlotEdicion
                    titulo="Firma de quien recibe"
                    firmaPadRef={firmaRecibeRef}
                    fileName="firma_recibe.png"
                    nombreValor={nombreRecibe}
                    onNombreChange={onNombreRecibe}
                    errorNombre={errors['nombre_recibe']}
                />
            </div>
        );
    }

    // mode === 'read'
    const { nombreEntrega, firmaEntrega, nombreRecibe, firmaRecibe } = props;
    return (
        <div className="flex flex-col sm:flex-row gap-8 justify-center">
            <SlotLectura titulo="Firma de quien entrega" src={firmaEntrega} nombre={nombreEntrega} />
            <SlotLectura titulo="Firma de quien recibe" src={firmaRecibe}  nombre={nombreRecibe} />
        </div>
    );
}

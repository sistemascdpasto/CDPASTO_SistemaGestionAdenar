import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FirmaPad, type FirmaPadHandle } from '@/components/firma-pad';

// ─── Modo edición (create / show editable) ────────────────────────────────────

interface EditProps {
    mode: 'edit';
    nombreRecibe: string;
    onNombreRecibe: (v: string) => void;
    firmaRecibeRef:  React.RefObject<FirmaPadHandle | null>;
    errors?: Record<string, string>;
}

// ─── Modo lectura (show) ──────────────────────────────────────────────────────

interface ReadProps {
    mode: 'read';
    nombreRecibe?:    string | null;
    firmaRecibe?:     string | null;
}

type Props = EditProps | ReadProps;

// ─── Helpers ─────────────────────────────────────────────────────────────────

function FirmaSlot({ titulo, children }: { titulo: string; children: React.ReactNode }) {
    return (
        <div className="grid gap-3">
            <p className="text-[11px] font-semibold text-muted-foreground">{titulo}</p>
            {children}
        </div>
    );
}

function CampoFirma({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div className="grid gap-1.5">
            <Label className="text-xs font-medium text-foreground">{label}</Label>
            {children}
        </div>
    );
}

function FirmaImagen({ src, nombre }: {
    src?: string | null; nombre?: string | null;
}) {
    return (
        <>
            {nombre && (
                <div className="grid gap-0.5">
                    <p className="text-sm font-semibold text-foreground">{nombre}</p>
                </div>
            )}
            {src ? (
                <img src={src} alt="Firma"
                    className="h-[150px] w-full max-w-[400px] rounded-md border border-input bg-white object-contain" />
            ) : (
                <div className="flex h-[150px] w-full max-w-[400px] items-center justify-center rounded-md border border-dashed border-input bg-white">
                    <p className="text-xs text-muted-foreground">Sin firma</p>
                </div>
            )}
        </>
    );
}

// ─── Componente principal ─────────────────────────────────────────────────────

export default function SeccionFirmas(props: Props) {
    if (props.mode === 'edit') {
        const {
            nombreRecibe, onNombreRecibe,
            firmaRecibeRef, errors = {},
        } = props;

        return (
            <div className="mx-auto grid w-full max-w-xl gap-3">
                <FirmaSlot titulo="Responsable del taller">
                    <FirmaPad
                        ref={firmaRecibeRef}
                        label=""
                        fileName="firma_recibe.png"
                        helpText=""
                        canvasClassName="mx-auto"
                    />
                    <CampoFirma label="Nombre del responsable">
                        <Input value={nombreRecibe} onChange={e => onNombreRecibe(e.target.value)}
                            className="h-9 text-sm" placeholder="Nombre completo..." />
                        {errors['nombre_recibe'] && <p className="text-[11px] text-red-500">{errors['nombre_recibe']}</p>}
                    </CampoFirma>
                </FirmaSlot>
            </div>
        );
    }

    // mode === 'read'
    const { nombreRecibe, firmaRecibe } = props;
    return (
        <div className="mx-auto grid w-full max-w-xl gap-3">
            <FirmaSlot titulo="Responsable del taller">
                <FirmaImagen src={firmaRecibe} nombre={nombreRecibe} />
            </FirmaSlot>
        </div>
    );
}

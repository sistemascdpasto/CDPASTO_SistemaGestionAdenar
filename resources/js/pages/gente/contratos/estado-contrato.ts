export type EstadoContrato = 'finalizado' | 'inactivo' | 'sin_fecha' | 'vencido' | 'por_vencer' | 'vigente';

type PresentacionEstadoContrato = {
    label: string;
    variant: 'default' | 'destructive' | 'secondary' | 'outline';
};

export function presentarEstadoContrato(estado: EstadoContrato, dias: number | null): PresentacionEstadoContrato {
    switch (estado) {
        case 'finalizado':
            return { label: 'Inactivo', variant: 'secondary' };
        case 'inactivo':
            return { label: 'Inactivo', variant: 'secondary' };
        case 'sin_fecha':
            return { label: 'Sin fecha fin', variant: 'secondary' };
        case 'vencido':
            return { label: 'Vencido', variant: 'destructive' };
        case 'por_vencer':
            return { label: dias === null ? 'Por vencer' : `Vence en ${dias}d`, variant: 'outline' };
        case 'vigente':
            return { label: 'Vigente', variant: 'default' };
    }
}

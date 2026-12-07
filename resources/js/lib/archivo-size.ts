export function validarPesoArchivos(archivos: File[], maximoMb: number, tipo: string): boolean {
    const limiteBytes = maximoMb * 1024 * 1024;
    const excedidos = archivos.filter((archivo) => archivo.size > limiteBytes);

    if (excedidos.length === 0) return true;

    window.alert(
        `El tamaño máximo para ${tipo} es de ${maximoMb} MB. Archivos que exceden el límite: ${excedidos.map((archivo) => archivo.name).join(', ')}`,
    );

    return false;
}

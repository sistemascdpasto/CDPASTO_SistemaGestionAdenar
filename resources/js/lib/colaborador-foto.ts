export function urlFotoColaborador(colaboradorId: number, portal = false): string {
    return route(portal ? 'portal.mi-plan-padrinos.foto' : 'gente.colaboradores.foto', colaboradorId);
}

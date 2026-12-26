import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import {
    capacitacionesSubmodule,
    colaboradoresReadOnlySubmodule,
    geovictoriaAsistenciaReadOnlySubmodule,
    isSubmoduleAccessible,
    modules,
    type ModuleDef,
    type SubModuleDef,
} from '@/data/modules';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    BellRing,
    Calendar,
    ClipboardCheck,
    ClipboardList,
    Clock,
    DollarSign,
    Fuel,
    GraduationCap,
    HeartPulse,
    KeyRound,
    LayoutGrid,
    ListChecks,
    Route,
    Star,
    Stethoscope,
    TestTube,
    Trophy,
    User,
    UserCheck,
    UserCog,
} from 'lucide-react';
import AppLogo from './app-logo';

const footerNavItems: NavItem[] = [];

function buildSubNavItems(
    submodules: SubModuleDef[],
    moduleSlug: string,
    color: string,
    userRoles: string[],
    isAdmin: boolean,
    accessibleSubmodules: Record<string, string[]>,
): NavItem[] {
    return submodules
        .filter((sub) => !sub.allowedRoles || sub.allowedRoles.some((r) => userRoles.includes(r)))
        .flatMap((sub): NavItem[] => {
            if (sub.submodules) {
                const items = buildSubNavItems(sub.submodules, moduleSlug, color, userRoles, isAdmin, accessibleSubmodules);
                return items.length > 0 ? [{ title: sub.title, url: '#', icon: sub.icon, color, items }] : [];
            }
            if (!isSubmoduleAccessible(sub, moduleSlug, isAdmin, accessibleSubmodules)) return [];
            return [
                {
                    title: sub.title,
                    url: sub.href ?? (sub.slug ? `/modules/${sub.moduleSlugOverride ?? moduleSlug}/${sub.slug}` : `/modules/${moduleSlug}`),
                    icon: sub.icon,
                    color,
                    shared: sub.shared,
                },
            ];
        })
        .sort((a, b) => a.title.localeCompare(b.title, 'es'));
}

export function AppSidebar() {
    const { auth } = usePage<SharedData>().props;

    // Colaboradores es propiedad de Gente (crear/editar/importar/eliminar).
    // Seguridad, Reparto y Flota conservan acceso de solo lectura, así que
    // ven el mismo enlace inyectado como submódulo dentro de SU PROPIA
    // sección — no una sección "Gente" ajena — mientras no tengan el rol
    // Gente (que ya trae la entrada real en su propia sección) ni sean
    // Administrador (que ve todos los módulos completos igual).
    const showColaboradoresReadOnlyLink =
        !auth.isAdmin && !auth.roles.includes('Gente') && ['Seguridad', 'Reparto', 'Flota'].some((role) => auth.roles.includes(role));

    // Asistencia GeoVictoria vive bajo Gente (ver routes/gente.php), pero
    // Reparto también tiene acceso de solo lectura: se inyecta el mismo
    // enlace en SU propia sección, igual que se hace con Colaboradores,
    // pero solo para Reparto (no Seguridad/Flota, que no lo necesitan).
    const showGeovictoriaReadOnlyLink = !auth.isAdmin && !auth.roles.includes('Gente') && auth.roles.includes('Reparto');

    // Capacitaciones es transversal: se inyecta como submódulo dentro de la
    // sección de cada pilar visible en vez de vivir suelto en el sidebar.
    const inyectarSubmodulos = (mod: ModuleDef): ModuleDef => {
        const inyectados: SubModuleDef[] = [];
        if (showColaboradoresReadOnlyLink && mod.slug !== 'gente') {
            inyectados.push(colaboradoresReadOnlySubmodule);
        }
        if (showGeovictoriaReadOnlyLink && mod.slug === 'reparto') {
            inyectados.push(geovictoriaAsistenciaReadOnlySubmodule);
        }
        return { ...mod, submodules: [...inyectados, ...mod.submodules, capacitacionesSubmodule] };
    };

    const visibleModules: ModuleDef[] = (auth.isAdmin ? modules : modules.filter((mod) => auth.accessibleModules.includes(mod.slug))).map(
        inyectarSubmodulos,
    );

    const moduleNavItems = visibleModules
        .map((mod) => ({
            title: mod.title,
            url: `/modules/${mod.slug}`,
            icon: mod.icon,
            color: mod.accent,
            items: buildSubNavItems(
                mod.submodules,
                mod.slug,
                mod.accent,
                auth.isAdmin ? ['Administrador'] : auth.roles,
                auth.isAdmin,
                auth.accessibleSubmodules,
            ),
        }))
        // Un pilar sin ningún submódulo propio otorgado (solo quedaría Capacitaciones,
        // que es transversal) no se muestra: el usuario no tiene nada que hacer ahí.
        .filter((item) => auth.isAdmin || item.items.some((sub) => !sub.shared))
        .sort((a, b) => a.title.localeCompare(b.title, 'es'));

    const colaboradorNavItems: NavItem[] = auth.isColaborador
        ? [
              { title: '5 Por Qué', url: '/cinco-porques', icon: ListChecks, color: '#D4102A' },
              { title: 'Alertas', url: '/portal/alertas', icon: BellRing, color: '#3F7A22' },
              { title: 'Condición de Salud', url: '/portal/condicion-salud', icon: HeartPulse, color: '#3F7A22' },
              { title: 'Encuesta de Morbilidad', url: '/portal/encuesta-morbilidad', icon: Stethoscope, color: '#3F7A22' },
              {
                  title: 'Medición de Tiempos en Inventario',
                  url: '/modules/reparto/medicion-tiempos-inventario/create',
                  icon: Clock,
                  color: '#D4102A',
              },
              { title: 'Mi Compensación Diaria', url: '/portal/mi-compensacion', icon: Calendar, color: '#0891B2' },
              { title: 'Mi Compensación Variable', url: '/portal/mi-compensacion-variable', icon: DollarSign, color: '#15803d' },
              ...(auth.accessibleSubmodules.seguridad?.includes('mis-acis')
                  ? [{ title: 'Mis ACI', url: '/portal/mis-acis', icon: ClipboardList, color: '#3F7A22' }]
                  : []),
              ...(auth.accessibleSubmodules.seguridad?.includes('mis-evaluaciones-owd')
                  ? [{ title: 'Mis Evaluaciones OWD', url: '/portal/mis-evaluaciones-owd', icon: ClipboardList, color: '#3F7A22' }]
                  : []),
              { title: 'Mi Perfil', url: '/portal/perfil', icon: User, color: '#3F7A22' },
              { title: 'Mi Plan Padrinos', url: '/modules/gente/plan-padrinos/parejas', icon: UserCheck, color: '#7C3AED' },
              { title: 'Mi Plan Premiación', url: '/portal/mi-plan-premiacion', icon: Trophy, color: '#D97706' },
              { title: 'Mis Capacitaciones', url: '/portal/capacitaciones', icon: GraduationCap, color: '#0D9488' },
              { title: 'Mis Estrellas del Camión', url: '/portal/mis-indicadores-reparto', icon: Star, color: '#D4102A' },
              { title: 'Mis Incidencias GeoVictoria', url: '/portal/mis-incidencias-geovictoria', icon: AlertTriangle, color: '#D4102A' },
              { title: 'Mis Planeaciones de Ruta', url: '/portal/mis-rutas-reparto', icon: Route, color: '#D4102A' },
              { title: 'Mis Pruebas', url: '/portal/pruebas', icon: TestTube, color: '#3F7A22' },
              { title: 'Mis Tanqueadas', url: '/portal/mis-tanqueadas', icon: Fuel, color: '#2B6CB0' },
              { title: 'Inspección 5S', url: '/modules/flota/inspecciones-5s', icon: ClipboardCheck, color: '#2B6CB0' },
          ]
        : [];

    const mainNavItems: NavItem[] = [
        {
            title: 'Dashboard',
            url: '/dashboard',
            icon: LayoutGrid,
        },
        ...moduleNavItems,
        ...colaboradorNavItems,
        ...(auth.isAdmin
            ? [
                  {
                      title: 'Gestión de Usuarios',
                      url: '/admin/users',
                      icon: UserCog,
                      color: '#6B21A8',
                  },
                  {
                      title: 'Credenciales MyGeotab',
                      url: '/admin/mygeotab-credenciales',
                      icon: KeyRound,
                      color: '#6B21A8',
                  },
              ]
            : []),
    ];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/dashboard" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}

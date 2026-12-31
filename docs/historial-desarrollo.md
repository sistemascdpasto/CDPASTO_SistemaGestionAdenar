# Historial de desarrollo — ADENAR (Sistema de Gestión CDPASTO)

Cronograma reconstruido a partir del log de git (484 commits) y de las fechas de las
migraciones de base de datos (`database/migrations`). Actualizado al 2026-12-29.

> Nota sobre fuentes: el historial de git del repositorio comienza el **2026-09-08**,
> pero las migraciones más antiguas están fechadas el **2026-07-31**. El desarrollo de
> julio y agosto existe en el código (migraciones, HUs embebidas) pero no tiene commits
> asociados en la rama actual.

## Cifras generales

| Métrica | Valor |
|---|---|
| Commits registrados | 484 |
| Primer commit del repo | 2026-09-08 |
| Último commit | 2026-12-29 |
| Commits por mes | Sep 120 · Oct 139 · Nov 109 · Dic 116 |
| Primera migración | 2026-07-31 (roles/permisos Spatie) |

## Fase 0 — Base (31 jul – 8 ago, solo en migraciones)

- Andamiaje Laravel 11 + Inertia/React; roles y permisos Spatie (31 jul).
- Núcleo de Seguridad: alcoholímetros, pruebas de alcoholemia, condiciones de salud, alertas.
- Maestro `colaboradores` con wizard de 4 pasos (HU01/HU02), foto y documentos por campo.
- Núcleo de Reparto (modulación, items, novedades) y de Flota (vehículos, actas de taller, combustible).
- Evaluaciones médicas, evaluaciones OWD y encuestas de morbilidad (13–14 ago).
- Alertas de vencimiento de contratos (HU03, finales de agosto).

## Septiembre 2026 (120 commits) — Estabilización y ampliación

- Fixes de dashboards de Reparto (Resumen Ejecutivo) y exportaciones Excel.
- Plan Premiación: checklist binario Aprobado/No Aprobado y toggles manuales por pilar.
- Portal de capacitaciones del colaborador (portado de EasyOL: hero configurable + carrusel).
- Compensación variable diaria (cálculo, cards y vista para colaboradores).
- Restyle general del frontend en tandas 1–14 (línea estética, sin emojis, micro-labels).
- Fixes de layout: header sticky, eliminación de scroll horizontal.
- Seguridad/SEO/perf: HTTPS y cabeceras, robots.txt (con reversión del bucle de ForceHttps).
- GeoVictoria: asistencia, salidas después de 18:30, marcaciones cruzadas con alcoholemia.
- Alcoholemia: filtros de faltantes y de positivas; guardado de documentos del dispositivo.
- Reparto: catálogo de clientes, Selección Aleatoria (SKU, ruleta, 3 revisiones/día).
- Intervención de planeación de ruta en la vista de alcoholemia (personal que sale a ruta).
- Agentes Nexus de monitoreo/auditoría; exámenes 7/30/90 días; criterios de Plan Padrino.
- Personalización de submódulos por usuario (`users.modulos_personalizados`).

## Octubre 2026 (139 commits) — Mes de mayor volumen

- Colaboradores: columnas de autonomía/nivel técnico; cambios en campos del alta.
- DPO Academy ligada a un periodo mensual según fecha de carga; SAC robustecido.
- PWA instalable (íconos en alta resolución, manifest fuera del precache).
- Planeación: guardado por ruta para no perder información/horarios; excel por placas;
  precargado de rutas del día anterior por placa.
- Flota: Ocupación de Carga (+análisis y paginación), registro fotográfico de actas,
  módulo de Extintores (vencimientos por placa), sincronización de kilómetros con
  MyGeotab (credenciales rotables), vouchers de tanqueo con extracción Gemini,
  analítica km/gl con meta estándar 11, vehículos detenidos con alertas.
- Seguridad: módulo Dotación y EPP con firma (precarga la firma de alcoholemia).
- Portal del colaborador: rediseño completo del dashboard con gráficas reales;
  Mis Incidencias GeoVictoria.
- Autenticación: passkeys (huella/Face ID), reconocimiento facial con liveness y
  servicio facial en Python (`.venv_facial2`).
- Unificación del sistema de Alertas por pilar (Seguridad/Gente/Flota/Reparto).
- **27–29 oct: nace el módulo de Contratos** (primera versión de Mary), reconciliado
  con las alertas por pilar.
- Eliminación de borradores de colaboradores; estado del usuario reflejado en su colaborador.

## Noviembre 2026 (109 commits) — Consolidación de Contratos

- Preavisos y documentos de contrato alineados a las fechas de las prórrogas.
- Historial de contratos, activaciones y cargos en la vista de Contratos.
- Alertas de contratos próximos a vencer (umbral de 35 días) y marcado en el Excel.
- Filtros de contratos (vigencia/estado) y `calcularEstadoContrato` desambiguado.
- Botón "finalizar contrato" que desactiva al colaborador; PDFs de preaviso,
  carta laboral y carta laboral con funciones.
- Historial de cargos aplicado a Modulación: cada planeación conserva el cargo vigente
  en el momento de su creación (snapshot).
- Formato de fechas día/mes/año; ajustes de fechas de edición por id de contrato.
- Actualizaciones de seguridad de dependencias Laravel.

## Diciembre 2026 (116 commits) — Inspecciones 5S y cierre del año

- Inspecciones 5S con evaluación individual por conductor: asignaciones separadas,
  respuestas/evidencias/firmas por asignación, acceso restringido al conductor propio
  (Administración y Flota pueden abrir todas).
- Rescates derivados exclusivamente del check "Rescate" en Novedades de Modulación;
  el conductor de rescate ve y diligencia las pendientes de su centro y día;
  calificación individual por conductor y por día; respaldo para registros históricos.
- Migración de rescate y limpieza de código residual.
- Límite de cálculo desde el 18/12/2026; migración que elimina inspecciones 5S
  anteriores a esa fecha (conserva las del día 18 en adelante).
- Actas de taller: relación normalizada acta–vehículo, nuevos campos/estilo y
  PDF con fotografías y firmas.
- ACIS: vista "Mis ACIS" para colaboradores y personalización de submódulos para el rol.
- OWD reestructurado: calificación por código QR del evaluador; una fila por pareja
  evaluador/evaluado por mes con detalle de fechas.
- Calificaciones de Seguridad subidas mes a mes validando por identificación.
- Limpieza de vistas: ausentismo en Gente, "consultar QR" e indicadores de ACI.
- Eliminación de datos de planeación anteriores a octubre (corte de línea base).

## Último commit registrado

2026-12-29 — Límite del 18/12/2026 aplicado en servidor y filtros del historial;
migración `2026_12_29_080000_delete_5s_inspections_before_december_18_2026`.

## Lectura resumida

Julio–agosto levantaron los cuatro pilares con el maestro de colaboradores; septiembre
estabilizó y unificó visualmente; octubre fue el mes de mayor volumen (Flota, portal del
colaborador, biometría, MyGeotab) y vio nacer Contratos; noviembre consolidó Contratos;
diciembre cerró con inspecciones 5S por conductor y depuración de datos.

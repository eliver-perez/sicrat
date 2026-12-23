# Territorio en SICRAT

Territorio aparece después de Estructura en el menú principal. Usa OpenStreetMap para consultar estados, municipios, distritos federales, distritos locales, secciones electorales y localidades. Las divisiones sin cartografía autorizada aparecen deshabilitadas. La búsqueda acepta los nombres y las claves oficiales. Los distritos y municipios con vínculos oficiales ofrecen **Ver secciones**. La ruta sobre el mapa permite volver a la vista del distrito o municipio.

## Configuración

El Superadministrador habilita **Territorio** por organización y elección en **Configuración electoral → Módulos** y otorga **Consultar Territorio** (`territorio.ver`) mediante los permisos por tipo de usuario o los permisos individuales.

En **Configuración electoral → Cartografía territorial**, selecciona una organización para autorizar sus estados y fijar versiones por fuente cuando corresponda. Puedes autorizar estados antes de importar cartografía. Una elección puede heredar la lista o reducirla. Para configurar una cuenta, búscala por nombre o usuario y elígela en **Cuenta**. Una restricción individual se aplica a todas las elecciones de esa cuenta en la organización.

Una selección explícitamente vacía deja el ámbito sin estados. La ausencia de una selección de elección o cuenta hereda el ámbito superior. Reducir una lista en la organización surte efecto inmediatamente en todas sus elecciones y cuentas. La migración 047 conserva la configuración registrada y deja el módulo deshabilitado hasta su habilitación administrativa. Las organizaciones que dependían del acceso implícito deben autorizar sus estados. Las selecciones anteriores de una elección quedan limitadas a los estados que autoriza su organización.

El inventario de fuentes y versiones muestra el corte, las capas, los vínculos, la validación y la importación. Las importaciones, activaciones, publicaciones históricas y verificaciones de integridad se realizan con el flujo existente de `bin/geometries.php`. El explorador resuelve las capas de las versiones activas o de una edición publicada que el Superadministrador haya fijado. Cuando se usa una edición histórica, el mapa muestra su periodo. La edición electoral histórica de Nuevo León corresponde al proceso 2023–2024. La disponibilidad electoral de Tamaulipas se determina en el inventario.

El mapa de responsabilidades de Estructura comparte los estados autorizados y conserva sus permisos operativos. La asignación, el historial y las zonas personalizadas de una elección se administran en Estructura. Las zonas personalizadas pertenecen a su elección.

## Consultas nominales por sección

La consulta nominal sigue en **Personas**, desde el filtro de sección de la tabla y el mapa operativo con los permisos correspondientes. La lista requiere `personas.ver` y aplica el alcance de Personas sobre la organización y la elección. La modalidad administrativa específica de `GET /api/persons?territory=1&section=…` exige además una sección activa en la elección y una participación o incorporación activa a la estructura para cada persona listada. Territorio muestra geometrías, nombres y relaciones oficiales. No expone el UUID de la sección ni enlaza con el directorio nominal.

Las publicaciones agregadas existentes se consultan en **Estadísticas e indicadores → Distribución territorial** con sus permisos y umbrales de publicación. La instalación actual no cuenta con una publicación autorizada por sección electoral para mostrar en la ficha de Territorio.

# SICRAT RC2 · Alta masiva con resolución, provisionales y descartes

Rama `preproduccion-20261217`; base `19b4413`. PWA **`104d358bd1fbade6`**, 292 activos públicos. No se crea una etiqueta RC ni se despliega al VPS.

## Comportamiento entregado

Se reemplazó la paginación artesanal de Alta masiva por **[DataTables 2.3.7](https://cdn.datatables.net/2.3.7/)**, distribuida localmente con su licencia MIT e incluida en el manifiesto PWA. La revisión previa no encontró una integración DataTables en SICRAT. Se usa su procesamiento por servidor, ordenamiento y paginador: 10/25/50 filas, búsqueda con debounce de 300 ms, categorías y conteos generales independientes de la página. Nunca se insertan las 3,156 filas simultáneamente en el DOM. Búsqueda, cursor, categoría, orden y página se conservan al revisar y guardar; si desaparece la última página, se ajusta a la última válida.

El ojo utiliza `SicratUI.icon('eye')`, el adaptador Lucide existente, con tooltip y nombre accesible «Revisar sección». Abre un formulario en la misma pantalla, con entidad, número y edición de origen, municipio y distritos oficiales, evidencias y causa. Los tres destinos operativos son buscables mediante `SicratSearch`, admiten «Sin asignar» y muestran nombres, sin IDs internos en las etiquetas. Se muestran sugerencias municipales verificadas por entidad y nombre normalizado; también se puede seleccionar otro municipio válido de la entidad con justificación. Los distritos se validan contra la edición autorizada y deben corresponder al distrito oficial existente.

La resolución exige justificación, vista previa calculada por el servidor, cantidad exacta, listado de afectadas y confirmación. Después de guardar se recalculan tabla, categorías y botón de alta. Los errores reales del servidor se muestran al operador. La selección de catálogo, decisiones y estado de la tabla se recuperan al recargar dentro de la misma pestaña. Los archivos deben volver a seleccionarse tras una recarga por las restricciones del navegador; las decisiones se recuperan al seleccionar el mismo archivo y configuración en esa operación.

## Cómo resolver las 24 de El Carmen

1. Seleccionar organización y elección → Secciones → Alta masiva → Nuevo León → catálogo estatal → Vista previa → En revisión.
2. Abrir el ojo de **0219**. Comprobar municipio INE **010 CARMEN**, distrito local **04**, federal **13** y edición `ine-pef-2026-2027-octubre`.
3. Buscar y seleccionar **El Carmen** en el catálogo operativo real. Conservar los distritos **04** y **13**, que ya se presentan cuando tienen correspondencia válida.
4. Marcar «Todas las secciones compatibles», justificar y pedir la vista previa. En el escenario homogéneo muestra exactamente **24**, sin depender de números consecutivos.
5. Confirmar la propuesta y guardar. Las 24 salen de revisión; posteriormente confirmar su alta en la elección seleccionada.

El grupo utiliza entidad, edición y la misma tupla de relaciones oficiales municipal/local/federal. Excluye causas adicionales, filas contradictorias del archivo y conflictos físicos. Una resolución individual conserva prioridad sobre la compartida. El grupo se persiste en **una fila** de `geo_secciones_resoluciones`; las relaciones INE y `geo_territorial_areas` no se reescriben. Una equivalencia compartida se hereda por esa tupla en la edición, también en otros contextos autorizados; nunca habilita por sí sola secciones en otra organización o elección. Una sección con conflicto físico sigue bloqueada aunque exista esa equivalencia.

La consulta de sólo lectura de la base local configurada confirmó dos municipios llamados El Carmen, IDs **932 y 3336**, ambos sin clave. Esa base no tiene el esquema territorial instalado. **No se consultó ni modificó el VPS, ni se supone que sus IDs coincidan.** Los selectores y sugerencias se consultan en cada instalación. Los homónimos se distinguen por clave cuando existe, orden de registro y número de secciones operativas; no se elige automáticamente el menor ID. El ensayo oficial usa municipios de su propia base desechable.

## Provisionales y descartes

Desde el ojo, «Preparar registro provisional» solicita confirmación y deja la sección lista para el siguiente botón de alta. La confirmación crea o reutiliza su sección física y habilita sólo la elección seleccionada, con `provisional=1`, área y edición oficiales de origen. Un municipio o distrito desconocido se guarda como **SQL NULL**, sin `0`, municipios ficticios ni geometrías inventadas. Se conservan los distritos que sí se conocen. La tabla distingue «En revisión», «Descartada» y «Provisional · Pendiente de completar».

La administración normal de Secciones muestra «Pendiente de completar» y permite guardar municipio y distritos válidos con justificación y revisión vigente. La identidad oficial se conserva incluso después de completar. Si falta una relación oficial necesaria o algún destino sigue sin asignar, puede guardarse el avance, pero el registro permanece provisional. Las restricciones existentes para editar un maestro físico compartido y para conservar actas históricas siguen aplicándose: si pertenece a varias elecciones, su corrección física requiere Superadministrador. No se crean responsabilidades automáticamente. Los provisionales quedan excluidos de los selectores de responsabilidades de Estructura, de asignaciones territoriales de usuarios y de la asociación territorial verificada.

«Descartar de esta alta» solicita confirmación y permite justificación opcional. Persiste por operación, selección, usuario, versión y elección; no es una exclusión global. «Revertir decisión» permite recuperarla antes de confirmar. El INE permanece disponible y no se elimina ninguna relación oficial. La confirmación incluye válidas y provisionales autorizadas, excluye descartadas y bloqueadas e informa registradas, provisionales, existentes, descartadas y pendientes.

Por seguridad, un conflicto físico que no pueda representarse sin alterar datos compartidos, una ambigüedad oficial o un archivo contradictorio no se convierte silenciosamente en provisional: se explica el bloqueo y queda disponible el descarte. Se puede corregir el origen del conflicto o volver a seleccionar un archivo consistente.

## Seguridad y persistencia

Las resoluciones compartidas mantienen el permiso existente `catalogs.create` y la comprobación explícita de Superadministrador. Un usuario con `secciones.ver` puede abrir la vista previa y consultar el diagnóstico sin acciones de escritura. Un operador con `secciones.administrar` puede consultar, descartar y dar de alta provisionalmente sin modificar equivalencias compartidas. Se valida organización y elección activas, edición publicada/autorizada/vigente, entidad de municipios, catálogo y correspondencia de distritos, contexto, firma de vista previa, token de revisión, cantidades y CSRF.

Las escrituras bloquean contexto, edición y registros físicos dentro de una transacción. Las revisiones obsoletas se rechazan; la repetición de un alta no duplica secciones ni habilitaciones. Una repetición de resolución con una revisión vieja se rechaza sin repetir escrituras. Se auditan decisiones, resoluciones individuales/grupales, altas provisionales y correcciones, con actor, fecha UTC, contexto, valores anteriores/nuevos y justificación. El fallo deliberado de auditoría del ensayo revierte también la equivalencia grupal.

## Migración mínima necesaria

Aplicar **`20270102_052_secciones_resoluciones.php`** mediante `php database/migrate.php` antes de usar esta versión:

- `secciones_electorales.municipio` pasa de `NOT NULL` a `NULL`, conservando su clave foránea. Era la restricción real que impedía provisionales sin municipio ficticio.
- `secciones_procesos` incorpora estado provisional, área/edición de origen y un índice de pendientes por elección. Los registros anteriores mantienen `provisional=0`.
- `geo_secciones_resoluciones` separa las equivalencias operativas de las relaciones oficiales; una clave de alcance admite resolución individual o compartida.
- `secciones_altas_decisiones` conserva decisiones privadas de una operación y selección, con usuario, contexto y justificación.

No modifica las geometrías, relaciones INE, paquetes ni ediciones históricas. No cambia las huellas de migraciones anteriores. La migración fue ejecutada y repetida en esquemas de pruebas de ambos motores; no se ejecutó sobre la base operativa local ni sobre el VPS.

## Validación y evidencia

Los ensayos usan bases con nombre aleatorio `sicrat_phase1_test_*`, servidor HTTP local y perfiles Chrome desechables. Se importa exclusivamente el paquete que ya estaba disponible, sin reconstruirlo ni descargarlo otra vez. Los nuevos fixtures provisionales utilizan secciones sintéticas 9106/9107 de una edición QA para no confundirse con las secciones oficiales.

| Entorno | Resultado final |
|---|---|
| MariaDB 10.4.21 | **267 comprobaciones HTTP/BD aprobadas** y Chrome sin excepciones JavaScript |
| MySQL 8.0.46 | **267 comprobaciones HTTP/BD aprobadas** y Chrome sin excepciones JavaScript |
| PWA | **16 comprobaciones** de políticas y deltas aprobadas; compilación reproducible `104d358bd1fbade6` |
| Sintaxis y diff | PHP/JavaScript de los archivos afectados válidos; `git diff --check` sin errores |

Ejecuciones finales: MariaDB `sicrat_phase1_test_286c8700d399`; MySQL `sicrat_phase1_test_5081aa6b97c4`. Las bases se eliminaron al terminar; sus artefactos temporales se conservaron. Ver **`SICRAT-RC2-alta-masiva-evidencias.zip`** para capturas, valores SQL y auditorías de ambas ejecuciones.

Cobertura funcional:

| Comprobación | Evidencia del ensayo |
|---|---|
| DataTable real, 10/25/50, orden y búsqueda | Chrome comprueba `DataTable.isDataTable`, cambio de página y orden descendente; máximo 50 filas en DOM |
| Foco y cursor | Escritura real con `Input.insertText`, debounce y borrado; foco y posición de cursor comprobados |
| Responsive | Chrome a 1280 y 390 px, sin desbordamiento de la página; tabla con desplazamiento horizontal |
| Ojo y formulario | SVG Lucide visible; apertura, búsqueda y selección real de municipio y ambos distritos |
| Guardado individual | Persistencia SQL, cambio inmediato de 24 a 23 pendientes y rechazo de la revisión obsoleta |
| Grupo exacto de 24 | Vista previa de servidor enumera 24; una fila compartida las deja registrables |
| Conflictos adicionales | Exclusión del grupo de una sección física incompatible y de una fila contradictoria del archivo |
| Validación de equivalencias | Rechazo de municipio de otra entidad, distrito incompatible, ID inexistente, `0`, cantidad y token manipulados |
| Atomicidad | Trigger de prueba fuerza error al auditar y se comprueba ausencia de escrituras parciales |
| Provisional | HTTP/SQL comprueba municipio NULL, distrito federal desconocido NULL y los tres campos NULL cuando faltan todas las relaciones; Chrome confirma alta provisional |
| Corrección posterior | HTTP y Chrome guardan municipio/distritos desde administración y retiran el estado pendiente cuando procede |
| Descarte y reversión | Confirmaciones nativas de Chrome, recarga y restauración persistente de la decisión |
| Confirmación final | Chrome registra las 3,156 del escenario homogéneo y recarga conservando filtro y orden |
| Aislamiento, permisos y auditoría | Solicitudes con operador sin permiso compartido; contextos alternos, repetición de altas y auditorías SQL |

Los JSON `evidencia-resolucion.json` y `evidencia-provisional.json` incluyen conteos antes/después, valores consultados directamente de SQL y auditorías con actor y fecha. En el escenario oficial documentan **3,132 nuevas / 24 pendientes → 3,156 registrables / 0 pendientes**, una equivalencia compartida y **3,156 habilitaciones**. En el provisional documentan municipio `null` antes, municipio del catálogo real después y `provisional=0` sólo al completar con relaciones oficiales suficientes.

El ensayo heredado con tres conflictos físicos **intencionales** sigue distinguiendo 3,153 compatibles y tres pendientes. No se atribuyen esos tres conflictos al VPS. El escenario homogéneo separado conserva 3,156 oficiales, 3,132 inicialmente nuevas y 24 pendientes; después de resolver, las 3,156 se pueden dar de alta.

Reproducción:

```sh
php tests/integration.php --section-batch --electoral-official --browser
DB_PORT=34152 DB_USERNAME=root DB_PASSWORD='' php tests/integration.php --section-batch --electoral-official --browser
node tests/pwa-unit.js
php bin/build-pwa.php
```

Usar las credenciales y puertos del laboratorio; `integration.php` sólo acepta loopback y genera/elimina su propia base, nunca escribe en `DB_DATABASE` operativa. Los directorios temporales informados por cada ejecución conservan diagnóstico de las 24, capturas y logs. La entrega adjunta un archivo de evidencias con las capturas y diagnóstico de las ejecuciones finales.

Huellas INE conservadas:

- `manifest.json`: `4d713af892fed22b7ed7e5a0bb74abbab5258d5d9f64140da96ec8e971ba647e`.
- `relations.json.gz`: `b85da6ff831ab86f972480f79a318658806a10720af0f67f7af1ff122284deb7`.

La actualización del VPS queda para el procedimiento habitual de versiones independientes. Esta entrega requiere la migración 052 y los activos PWA nuevos; no requiere volver a importar ni activar el paquete INE.

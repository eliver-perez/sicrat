# SICRAT RC2 · Tabla y resolución de Alta masiva

Rama `preproduccion-20261217`, base `c89a10f`. PWA `127d70ae0d62e41b`.

## Diagnóstico de las 24 secciones

Se consultaron individualmente las relaciones del paquete existente `ine-pef-2026-2027-octubre`. Las 24 secciones tienen destinos oficiales completos y pertenecen al municipio electoral **010, CARMEN**, distrito local **04** y federal **13**. No falta un distrito ni es necesario alterar una relación oficial.

`Territory/Catalog::link()` normaliza acentos y abreviaturas Doctor/General, pero conserva el artículo inicial. Por ello, **CARMEN** no coincide con **El Carmen** en `municipios`, dejando sin vínculo operativo el municipio electoral y, por herencia, sus 24 secciones. La condición anterior de `SectionBatch` agrupaba esa falta de equivalencia con relaciones ambiguas y distritos ausentes en un único mensaje.

| Sección | Municipio INE | Distrito local | Distrito federal | Causa reproducida |
|---|---|---|---|---|
| 0219 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 2437 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3061 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3062 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3063 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3064 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3065 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3066 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3067 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3068 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3069 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3070 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3071 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3072 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3073 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3074 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3075 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3076 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3077 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3078 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3079 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3080 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3081 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |
| 3082 | 010 · CARMEN | 04 | 13 | Falta de equivalencia municipal |

La consulta de sólo lectura del catálogo operativo local encontró **dos** candidatos llamados El Carmen: IDs **932 y 3336**, ambos sin clave. No se seleccionó uno arbitrariamente. Esta base local carece del esquema territorial instalado en el VPS; sus IDs no deben copiarse al VPS.

**Conteos y límite de la evidencia:** las 24 tienen una equivalencia nominal verificable con El Carmen. En el ensayo con un único municipio operativo, las 24 reciben una propuesta única y pueden resolverse por grupo, previa confirmación y justificación. En el catálogo local con dos candidatos, **0 admiten elegir automáticamente un ID y 24 requieren selección humana explícita**; esa selección puede confirmarse una sola vez para el grupo compatible. No se consultó la base del VPS: sus cantidades exactas de candidatos y eventuales conflictos físicos se recalculan al abrir «Revisar». Los datos oficiales sí se cotejaron para cada una de las 24.

## Comportamiento implementado

Una sola tabla reutiliza `createPagination`, el patrón existente de SICRAT. La página inicial contiene 10 filas; admite 25 y 50. Búsqueda por sección, nombre o clave municipal y distritos, con categorías Todas, Nuevas, Ya registradas, Duplicadas y En revisión. El servidor devuelve exclusivamente las filas de la página solicitada a esta interfaz; no quedan acordeones ni párrafos con miles de números. El contrato anterior de API se conserva para consumidores que no solicitan la tabla paginada.

El resumen distingue catálogo oficial, registrables, nuevas, existentes, duplicadas y pendientes. Los filtros cambian la tabla y conservan los conteos generales y la firma de confirmación. El recálculo posterior a una resolución mantiene búsqueda, categoría y página; ajusta la última página si deja de existir.

«Revisar» presenta edición autorizada, corte, relaciones oficiales con su evidencia, municipio operativo, registro físico, causa y alternativas con ID y clave. Distingue relación municipal ausente, equivalencia ausente, entidad incorrecta, distrito local/federal ausente, ambigüedad, diferencias del archivo y conflicto físico. Si falta información oficial suficiente, mantiene el registro en revisión y explica la limitación.

Las propuestas municipales exigen la misma entidad y nombre normalizado, con acentos, artículo inicial y abreviaturas comunes. Los distritos completos del paquete ya tienen representación numérica operativa. No se inventan equivalencias para distritos oficiales ausentes ni se reescriben distritos de registros físicos incompatibles.

## Resolución y auditoría

Se reutilizan **`geo_territorial_areas.municipio`** como equivalencia operativa explícita de cada sección y **`AuditService` / `auditoria`** para el historial. No se utiliza `geo_territorial_equivalencias` para enlazar un ID de `municipios`: esa tabla representa equivalencias entre áreas de ediciones territoriales y su destino tiene otra clave foránea.

El vínculo por sección permite aplicar una corrección individual y excluir del grupo secciones con diferencias adicionales. La resolución grupal exige misma edición, mismo destino municipal oficial, mismos distritos, misma causa y mismo candidato operativo. No utiliza cercanía numérica. También excluye una sección si otra fila del archivo introduce un conflicto adicional para ella.

Antes de escribir se muestra cantidad y criterio; se exige destino explícito, justificación de al menos 15 caracteres y confirmación. El servidor vuelve a calcular candidatos y afectadas, verifica contexto y firma de revisión, valida cantidad y bloquea los registros. Una revisión obsoleta se rechaza. La transacción registra actor, fecha UTC, valores anteriores, destino nuevo, secciones, edición, criterio y justificación; cualquier error revierte la operación.

La equivalencia operativa pertenece al catálogo compartido de esa edición. Por ello, su escritura exige el permiso **existente** `catalogs.create` (Superadministrador), además del acceso a Secciones y su contexto. La interfaz explica ese alcance. Administradores de Secciones pueden consultar el diagnóstico; la resolución no amplía sus permisos de catálogo. No se modifican relaciones oficiales, polígonos, originales ni otras ediciones.

El alta continúa habilitando exclusivamente `secciones_procesos` para la organización y elección seleccionadas, incluido Superadministrador. Las pendientes quedan excluidas, las duplicadas se omiten y repetir la confirmación no duplica habilitaciones. El resultado informa registradas en la operación, previamente existentes, omitidas y pendientes. Después de confirmar, la tabla se recalcula.

## Validación

Esquemas desechables, sin escrituras en la base operativa local ni en el VPS. Se importó el paquete **ya existente** sólo en esos esquemas para probar las relaciones reales. No se reconstruyó ni modificó el paquete.

| Entorno | Resultado |
|---|---|
| MariaDB 10.4.21 | 176 comprobaciones HTTP/BD aprobadas |
| MySQL 8.0.46 | 176 comprobaciones HTTP/BD aprobadas |
| Chrome, ambos motores | Caso oficial de 3,156 secciones; paginación 10/25/50, cambio de página, búsqueda, categorías y máximo de 50 filas en DOM; sin excepciones JavaScript |
| Chrome 1280 y 390 px | Búsqueda y tabla responsive, revisión y resolución individual/grupal |
| Políticas y deltas PWA | 16 comprobaciones aprobadas |

Se reprodujeron exactamente 3,156 oficiales, 3,132 nuevas y 24 pendientes en una elección vacía. El ensayo confirmó las 3,132 excluyendo pendientes, repitió sin duplicados, diagnosticó cada pendiente, resolvió una individualmente y un grupo, excluyó un conflicto físico adicional y conflictos del archivo, rechazó candidatos y cantidades manipuladas y revisiones obsoletas, comprobó candidatos múltiples y confirmó las 24 restantes sin duplicación. Se comparó la totalidad de relaciones oficiales antes/después. Se verificaron auditoría y aislamiento entre organizaciones/elecciones.

La matriz heredada también conserva tres conflictos físicos **intencionales de sus fixtures**, por lo que ese ensayo distinto informa 3,153 compatibles y tres pendientes. Esos tres no se atribuyen al VPS ni al paquete oficial. Las preparaciones y restauraciones de fixtures sólo ocurren en la base desechable.

Comandos usados, con variables de conexión del laboratorio:

```sh
php tests/integration.php --section-batch --electoral-official --browser
DB_PORT=34152 DB_USERNAME=root DB_PASSWORD='' php tests/integration.php --section-batch --electoral-official --browser
node tests/pwa-unit.js
php bin/build-pwa.php
```

Cada ejecución conserva `diagnostico-24.json` y capturas de Chrome en su directorio temporal. La compilación produjo 289 activos públicos y PWA `127d70ae0d62e41b`. No se requieren migraciones adicionales a las existentes en la base de esta entrega.

## Integridad y aplicación

Huella del manifiesto existente, conservada: `4d713af892fed22b7ed7e5a0bb74abbab5258d5d9f64140da96ec8e971ba647e`.

Huella de `relations.json.gz`, conservada: `b85da6ff831ab86f972480f79a318658806a10720af0f67f7af1ff122284deb7`.

Los cambios quedan confirmados en la rama solicitada. No se crean etiquetas RC, no se despliega al VPS y no se requiere volver a importar ni activar cartografía. Al aplicar la versión por el procedimiento habitual, abrir la elección correcta → Secciones → Alta masiva → catálogo estatal → En revisión → Revisar. Comprobar el candidato real del VPS, documentar su selección y confirmar la resolución individual o el grupo mostrado. El alta de las válidas sigue disponible antes de resolver pendientes.

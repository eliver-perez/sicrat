# SICRAT · Etapa 6B · Infraestructura territorial multiestado

**Fecha de verificación local: 15 de diciembre de 2026.**

## Resumen y cobertura

La Etapa 6B incorpora paquetes versionados, una API de cartografía por entidad y división, un selector compartido sobre Leaflet y la administración dentro de Configuración electoral. Los paquetes de INEGI de **Tamaulipas y Nuevo León** quedaron preparados, importados y activados en bases desechables. La edición electoral oficial **2023–2024 de Nuevo León** quedó publicada como histórica en las pruebas. La cobertura electoral **2026–2027 de ambas entidades sigue pendiente**, al igual que una base vectorial electoral utilizable de Tamaulipas para la entrega. El selector muestra la disponibilidad real de sus divisiones.

## Fuentes, cortes y descargas

| Fuente y producto | Corte o edición verificable | Archivos utilizados |
|---|---|---|
| INEGI, Marco Geoestadístico, Encuesta Intercensal 2025 | Edición 2026. Evento de referencia 2025-11-14, documentado en la ficha y los metadatos del ZIP. Descarga 2026-12-15 | [Nuevo León](https://www.inegi.org.mx/contenidos/productos/prod_serv/contenidos/espanol/bvinegi/productos/geografia/marcogeo/794551196649/19_nuevoleon.zip), [Tamaulipas](https://www.inegi.org.mx/contenidos/productos/prod_serv/contenidos/espanol/bvinegi/productos/geografia/marcogeo/794551196649/28_tamaulipas.zip), [Aguascalientes, prueba de ampliación](https://www.inegi.org.mx/contenidos/productos/prod_serv/contenidos/espanol/bvinegi/productos/geografia/marcogeo/794551196649/01_aguascalientes.zip) |
| INEGI, Catálogo Único y servicio vectorial | Copia histórica de la Etapa 6. El 2026-12-14 corresponde a extracción, con corte vectorial sin comprobar. Los atributos poblacionales proceden del Censo 2020 | [Área estatal 28](https://gaia.inegi.org.mx/wscatgeo/v2/geo/mgee/28), [Municipios 28](https://gaia.inegi.org.mx/wscatgeo/v2/geo/mgem/28), [Catálogo Tamaulipas](https://gaia.inegi.org.mx/wscatgeo/v2/mgem/28), [Catálogo Nuevo León](https://gaia.inegi.org.mx/wscatgeo/v2/mgem/19) |
| Cartografía electoral publicada por IEEPCNL | Producto para el proceso 2023–2024. La hoja oficial de secciones identifica 2023-11-30 en su nombre. El ZIP tiene marcas de diciembre de 2023 y carece de un corte vectorial inequívoco en sus metadatos | [Shapefile](https://www.ieepcnl.mx/data/info/geografia/2024/CE_FORMATO_SHAPEFILE_2024.zip), [Listado de secciones](https://www.ieepcnl.mx/data/info/geografia/2024/LISTADO%20DE%20SECCIONES%202024.xlsx), [Listado de municipios](https://www.ieepcnl.mx/data/info/geografia/2024/LISTADO%20DE%20MUNICIPIOS%202024.xlsx) |
| INE, SIGE 8 y Marco Geográfico Electoral 2026–2027 | El SIGE anuncia corte vectorial del 2026-10-15 y corte de catálogos del 2026-10-19. El acuerdo INE/CG526/2026 identifica el proceso aplicable | [SIGE 8](https://cartografia.ine.mx/sige8/), [Mapas digitales](https://cartografia.ine.mx/sige8/mapas/mapas-digitales), [Acuerdo INE/CG526/2026](https://repositoriodocumental.ine.mx/xmlui/handle/123456789/189757) |

Se consultaron [Marco Geoestadístico](https://www.inegi.org.mx/temas/mg/), [ficha técnica del producto](https://www.inegi.org.mx/app/biblioteca/ficha.html?upc=794551196649), [Servicio Web del Catálogo Único](https://www.inegi.org.mx/servicios/catalogounico/) y [AGEEML](https://www.inegi.org.mx/app/ageeml/). Para el marco electoral se consultaron [INE Especializados](https://portal.ine.mx/voto-y-elecciones/especializados/), [cartografía de IEEPCNL](https://www.ieepcnl.mx/info/geografia/) y [Geografía Electoral de IETAM](https://www.ietam.org.mx/PortalN/Paginas/GeografiaEl/Geografia_Electoral.aspx).

En la red local, el servidor `cartografia.ine.mx` agotó el tiempo de conexión TLS en los intentos directos, y el acceso al enlace de la resolución alternativa INE/AG-RRA-113/2026 devolvió HTTP 403. La consulta al directorio de SiCE remitió al mismo dominio del SIGE. Los [mapas del proceso de IETAM](https://ietam.org.mx/PortalN/Paginas/Procesos/PE2026/Materiales_Didacticos/GUIA_PARA_LAS_Y_LOS_OBSERVADORES_ELECTORALES-Vo.Bo.pdf#page=109) sirven como referencia visual. Los vectores y catálogos validados del corte electoral vigente siguen pendientes de adquisición para los estados 19 y 28.

## Capas y cantidades

Los conteos esperados provienen de claves únicas de los CSV de INEGI, del catálogo de localidades amanzanadas más el inventario DBF de referencias puntuales, y de los XLSX/DBF electorales publicados por IEEPCNL. Los DBF de entidad y distritos federales de la edición histórica son parte de la misma base vectorial oficial. Los conteos y las claves correspondientes coincidieron en los paquetes importados.

| Entidad, fuente y versión | Capa | Esperadas | Importadas | Observación |
|---|---|---:|---:|---|
| Tamaulipas · INEGI · Etapa 6 | Entidad y municipios | 1 + 43 | 1 + 43 | Versión histórica retenida. Los 43 vínculos se verificaron con un catálogo de prueba cargado con las claves oficiales |
| Tamaulipas · INEGI · EIC 2025 | Entidad | 1 | 1 | Corte 2025-11-14 |
| Tamaulipas · INEGI · EIC 2025 | Municipios | 43 | 43 | Claves AGEM |
| Tamaulipas · INEGI · EIC 2025 | Localidades | 13,960 | 13,960 | 1,314 polígonos y 12,646 referencias puntuales |
| Nuevo León · INEGI · EIC 2025 | Entidad | 1 | 1 | Corte 2025-11-14 |
| Nuevo León · INEGI · EIC 2025 | Municipios | 51 | 51 | Claves AGEM |
| Nuevo León · INEGI · EIC 2025 | Localidades | 10,810 | 10,810 | 1,109 polígonos y 9,701 referencias puntuales |
| Nuevo León · IEEPCNL · 2023–2024 | Entidad electoral | 1 | 1 | Consulta histórica |
| Nuevo León · IEEPCNL · 2023–2024 | Municipios electorales | 51 | 51 | Consulta histórica |
| Nuevo León · IEEPCNL · 2023–2024 | Distritos locales | 26 | 26 | Catálogo de secciones 2024 |
| Nuevo León · IEEPCNL · 2023–2024 | Distritos federales | 14 | 14 | Inventario DBF de la cartografía publicada |
| Nuevo León · IEEPCNL · 2023–2024 | Secciones | 2,912 | 2,912 | Consulta histórica |
| Tamaulipas y Nuevo León · INE · 2026–2027 | Municipios electorales, distritos locales y federales, secciones | Pendiente de catálogos del corte | Pendiente | Cubrir con BGED y catálogos validados del mismo proceso |

### Relaciones y vínculos

Tamaulipas registra 27,963 relaciones verificadas en la edición nueva de INEGI, Nuevo León 21,671 y la versión histórica electoral de Nuevo León 11,739. La sección histórica `0356` conserva el municipio electoral `019`, el distrito local `18` y el distrito federal `01`. La comparación del origen tabular y vectorial abarcó las 2,912 secciones. Las referencias geoestadísticas de localidades se tomaron de las claves oficiales del producto. Cuando una relación carece de destino comprobado, el modelo conserva su clave y evidencia como pendiente. La activación electoral exige relaciones verificadas hacia municipio y ambos distritos en todas las secciones.

Los municipios electorales y las AGEM tienen claves, versiones, procedencias y polígonos propios. La similitud de una clave o nombre por sí sola no establece equivalencia geométrica. La vinculación con el catálogo interno comprueba entidad, clave y nombre municipal, y requiere un único candidato. Para una sección interna también exige coincidencia de municipio y ambos distritos. Las correspondencias transversales o entre cortes se importan con evidencia oficial por registro. La entrega carece de una tabla oficial de equivalencias entre el corte electoral histórico y los paquetes INEGI incorporados. Los conteos de vínculos del panel son diagnósticos y dependen del catálogo existente de cada instalación.

## Arquitectura, integridad y almacenamiento

La migración 022 amplía el esquema con versiones por fuente y entidad, áreas tipadas, relaciones, equivalencias, punteros activos y preferencias de organización y elección. La identidad pública usa `fuente + entidad + versión + tipo + clave oficial`, incluidos los ceros iniciales. Un corte puede registrar fecha de extracción, fecha del catálogo, vigencia, proceso electoral y evidencia oficial. Las áreas conservan nombre, archivo de origen, huella y geometría. La Etapa 6 conserva sus claves, polígonos y referencias. La API nueva lee los polígonos históricos desde la tabla de origen.

Se eligieron InnoDB, JSON y campos binarios sin dependencias GIS en PHP. El índice por versión, tipo y extensión limita el conjunto que requiere comprobación. Los paquetes nuevos guardan la geometría exacta derivada en WGS84, comprimida por área, y una vista ligera si difiere. Las extensiones espaciales de MySQL y MariaDB requieren tratar por separado sus semánticas de SRID y límites. Para este alcance se usaron extensión, validación local de topología y un servicio punto-polígono portable. Los ZIP originales permanecen fuera de `public/`. Los manifiestos versionados permiten verificar esos originales y las representaciones derivadas por SHA-256. La copia local se encuentra en `storage/private/cartografia/`. Este directorio privado está excluido de Git.

| Paquete local | Originales comprimidos | Paquete completo aproximado | Manifiesto |
|---|---:|---:|---|
| `package-19` | 93,268,146 bytes | 94.5 MiB | [Huella de Nuevo León INEGI](database/geometries/specifications/package-19-verificado.json) |
| `package-28` | 74,573,183 bytes | 75.9 MiB | [Huella de Tamaulipas INEGI](database/geometries/specifications/package-28-verificado.json) |
| `package-19-ine` | 88,658,611 bytes | 90.8 MiB | [Huella del histórico IEEPCNL](database/geometries/specifications/package-19-ine-verificado.json) |
| `package-01` | Paquete oficial usado para la ampliación | 37.8 MiB | Conservado en la copia local de prueba |

## Preparación y validación geométrica

La preparación local lee GeoJSON, ZIP Shapefile con `.prj` y atributos DBF, y catálogos CSV, JSON o XLSX. Usa Shapely 2.1 con GEOS 3.12 o posterior, pyproj, pyshp y openpyxl cuando corresponda. El IEEPCNL documenta WGS84 / UTM 14N en el `.prj`. En INEGI se leyó la proyección Cónica Conforme de Lambert y sus parámetros desde el `.prj`. `pyproj` transforma a WGS84 con orden fijo longitud/latitud. Se verifican tipos, interiores, anillos, límites, topología, duplicados, catálogos, relaciones e integridad. Se valida el límite de la entidad contra su propia fuente y versión.

La única discrepancia de contención aceptada para las dos entidades fue Espinazo (`190370026`) en Nuevo León. El catálogo oficial señala que la localidad rebasa su municipio y la comprobación detectó que un 2.264 % del polígono queda fuera de la tolerancia cartográfica estatal de 0.00015°. Se conserva el original junto con el registro de excepción. Los tres paquetes de entrega registran cero reparaciones geométricas. Una reparación futura exige habilitación explícita al preparar el paquete y se documenta en el derivado. Durante la preparación se cotejaron claves y ubicaciones de ejemplo, como la cabecera de Monterrey y la sección `0356`, con el catálogo y las capas oficiales. Las visualizaciones publicadas para el corte vigente quedan pendientes de contraste vectorial.

### Generalización y detalle

Se ensayó simplificación conjunta de coberturas con tolerancias específicas por capa. El procedimiento compara validez, huecos, islas, área, distancia al original y cobertura. Cuando falla alguna condición, conserva la geometría exacta transformada. Las localidades usan puntos oficiales sólo cuando carecen de polígono en el producto. El mapa solicita el detalle de un territorio seleccionado y la extensión visible de las capas densas. La consulta de pertenencia usa la geometría exacta, comprueba anillos y multipolígonos, y distingue borde ambiguo, interior, exterior y precisión insuficiente.

| Capa de referencia | Vértices exactos | Vértices de vista |
|---|---:|---:|
| Tamaulipas, límite estatal | 35,644 | 9,471 |
| Tamaulipas, municipios INEGI | 65,496 | 32,883 |
| Nuevo León, límite estatal INEGI | 25,725 | 3,081 |
| Nuevo León, municipios INEGI | 82,770 | 82,770 |
| Nuevo León histórico, distritos locales y federales | 25,459 + 16,617 | 25,459 + 16,617 |
| Nuevo León histórico, secciones | 262,354 | 262,354 |

## Administración, componente e integración

**Configuración electoral → Cartografía territorial** muestra entidad, fuente, versiones, estado, corte vectorial y tabular, inventario, vínculos internos, relaciones, validación, tamaño y fecha de importación. El Super Administrador controla entidades y preferencias de versión por organización y elección. La configuración electoral hereda la organización salvo que se aplique una selección explícita. La importación se ejecuta mediante CLI. La publicación histórica está disponible por una operación explícita independiente. Activar una edición cambia el valor predeterminado para contextos sin versión fijada y conserva las referencias anteriores.

El selector permite elegir división y versión, buscar por clave o nombre, seleccionar polígonos no consecutivos desde la lista o el mapa, retirar selecciones, marcar resultados de búsqueda y limpiar. Los contornos complementarios trazados quedan fuera de la detección de clics. La leyenda indica su estilo. El mapa admite opacidad, etiquetas por zoom, centrado por entidad o selección, reinicio y pantalla completa donde el navegador la soporte. La ficha muestra procedencia, versión, corte, relaciones públicas y cantidad de secciones vinculadas cuando existe. El componente usa Leaflet, SicratMaps, SicratUI y Lucide. Chrome se probó con temas claro y oscuro.

Distribución territorial ofrece la cartografía de referencia junto a la coropleta municipal existente. Las publicaciones y sus exportaciones conservan cohortes, bandas y permisos. En Personas, Estructura, Eventos, Encuestas, Tareas, Metas, Peticiones, Incidencias, Interacciones, Jornada y Casillas, la cartografía se abre dentro del módulo con sus permisos actuales. Jornada y Casillas conservan resultados, validaciones, evidencias e identificadores. Los segmentos dibujados en el mapa se usan para consulta cartográfica y sus fichas contienen únicamente atributos territoriales públicos.

Geocodificación conserva la revisión, procedencia, cuotas y los proveedores de la Etapa 2. Para ubicaciones públicas autorizadas, la comprobación territorial utiliza la precisión GPS guardada y el punto verificado. Una precisión ausente o superior a 150 m genera estado insuficiente. Las versiones fijadas por el contexto se respetan y se informa la fuente junto al resultado. El contraste orientativo de Etapa 6 permanece disponible con su identificación. Ninguna comprobación espacial consume una consulta de proveedor.

La API autentica antes de entregar geometría o responder a `If-None-Match`. Usa compresión HTTP, un ETag derivado de la representación, revalidación bajo la sesión y carga por versión, entidad, división y extensión. La caché privada contiene geometrías públicas. La API cartográfica devuelve atributos territoriales públicos. Las consultas de publicaciones congeladas conservan sus propias cohortes y conteos.

## Instalación y ampliación local

1. Seleccionar una conexión local desechable y ejecutar `php database/migrate.php` con la configuración de esa base. La migración 022 se ejecuta después de la 021.
2. Usar los paquetes originales preparados de `storage/private/cartografia/` o reproducirlos con los manifiestos de preparación de `database/geometries/specifications/`. Para reproducirlos, instalar `shapely>=2.1,<3`, `pyproj>=3.6,<4`, `pyshp>=2.3,<3` y `openpyxl>=3.1,<4` en un entorno Python local. Poner la receta junto a los originales con los nombres que indica el manifiesto. Registrar la fecha real de extracción al preparar una edición nueva.
3. Ejecutar la validación, la simulación y la importación con los comandos siguientes. La transacción ofrece reintento completo y evita que una importación fallida cambie la versión activa.

```bash
python3 bin/prepare-geometries.py --spec /ruta/19-inegi-eic.json --output /ruta/package-19
php bin/geometries.php validate storage/private/cartografia/package-19
php bin/geometries.php dry-run storage/private/cartografia/package-19
php bin/geometries.php import storage/private/cartografia/package-19
php bin/geometries.php activate 19 INEGI mg-eic-2025-edicion-2026
php bin/geometries.php import storage/private/cartografia/package-28
php bin/geometries.php activate 28 INEGI mg-eic-2025-edicion-2026
php bin/geometries.php import storage/private/cartografia/package-19-ine
php bin/geometries.php publish-history 19 INE ieepcnl-pe-2023-2024
php bin/build-pwa.php
```

Para incorporar otra entidad, definir la clave estatal, fuentes, capas, CRS y campos del catálogo en otra receta. Aguascalientes se incorporó con ese procedimiento en las pruebas y publicó 1 entidad, 11 municipios y 2,999 localidades. Los controladores, vistas, JavaScript y consultas usados fueron los mismos. Para un corte nuevo, conservar el identificador anterior y preparar otra versión. Revisar el inventario y las claves afectadas antes de activar y aportar documentación oficial para cada equivalencia. La posible reasignación de registros históricos requiere su propia decisión metodológica. Los comandos se ejecutaron en bases de prueba desechables y no se aplicaron a instalaciones de SICRAT en uso. El SQL base se conserva tal como estaba.

## Pruebas y rendimiento

La suite territorial pasó con PHP 8.3.36 y MySQL 8.0.46 o MariaDB 10.4.21. Incluyó instalación de migraciones, simulación, reintento, comprobación de SHA-256, conservación del histórico, conteos por capa, ambas fuentes, publicación histórica, catálogos, precisión de puntos, aislamiento por contexto, permisos, ETag y compresión HTTP. Se regeneraron los activos PWA con `bin/build-pwa.php`.

Chrome emuló 320, 390, 768, 1280 y 1920 px en ambos temas. Se probaron clics sobre polígonos y su sincronización con la lista, búsqueda, áreas no consecutivas, retiro individual, selección total y limpieza, capas complementarias, cambio de entidad/división/versión, respuesta HTTP tardía, centrado, liberación de Leaflet y el panel de administración. También se abrió la cartografía en Casillas. Las teselas de OpenStreetMap y los proveedores de geocodificación se bloquearon en el ensayo de navegador para medir los archivos locales. Las vistas móviles son emulaciones de Chrome.

Mediciones de MySQL 8 en el servidor HTTP local de pruebas, en milisegundos. Son muestras funcionales de respuestas completas de capa, salvo las capas densas, que usan una extensión visible. Los tamaños comprimidos corresponden a gzip calculado sobre la respuesta y contrastado contra la transferencia HTTP en la consulta municipal de Nuevo León.

| Capa | Geometrías en la respuesta | JSON, bytes | gzip, bytes | Respuesta, ms |
|---|---:|---:|---:|---:|
| Tamaulipas · Estado INEGI | 1 | 374,511 | 151,144 | 21.4 |
| Tamaulipas · Municipios INEGI | 43 | 1,303,924 | 522,101 | 59.7 |
| Tamaulipas · Localidades en una extensión de prueba | 31 | 21,075 | 7,582 | 13.6 |
| Nuevo León · Estado INEGI | 1 | 123,065 | 50,427 | 13.8 |
| Nuevo León · Municipios INEGI | 51 | 3,300,694 | 1,259,623 | 225.4 |
| Nuevo León · Localidades en una extensión de prueba | 42 | 97,102 | 35,656 | 22.8 |
| Nuevo León histórico · Municipios electorales | 51 | 2,020,557 | 807,247 | 92.3 |
| Nuevo León histórico · Distritos locales | 26 | 1,024,565 | 392,752 | 49.0 |
| Nuevo León histórico · Distritos federales | 14 | 668,634 | 253,778 | 34.5 |
| Nuevo León histórico · Secciones, ventana metropolitana | 1,452 | 2,688,564 | 665,731 | 154.8 |

El navegador observó el primer mapa municipal dibujado en aproximadamente 206 ms para Tamaulipas y 324 ms para Nuevo León. El *heap* JavaScript al final del recorrido fue de aproximadamente 29 MiB e incluye el resto de la página. Los números no son un perfil aislado de interpretación GeoJSON y renderizado. La lista del histórico de Nuevo León verificó las 2,912 secciones y dibujó el área visible con Canvas. La prueba metropolitana se limitó por extensión. Quedaron pendientes un perfil de carga concurrente en un servidor con múltiples trabajadores y una medición separada de descarga, interpretación y renderizado para cada escala, además de las capas electorales vigentes.

### Regresiones ejecutadas

Se verificó además el flujo de los comandos CLI sobre una base desechable independiente y la pertenencia por GPS de una sede pública ficticia. La comprobación excluyó una referencia domiciliaria administrativa con las mismas coordenadas.

| Suite | Motor | Resultado |
|---|---|---|
| Estadísticas, Dashboard, cartografía y pruebas base | MySQL 8.0.46 | 396 comprobaciones HTTP y BD, más 30 de Chrome |
| Estadísticas, Dashboard, cartografía y pruebas base | MariaDB 10.4.21 | 395 comprobaciones HTTP y BD |
| Etapa 2 · Personas, Estructura, Casillas y geocodificación | MariaDB 10.4.21 | 903 comprobaciones HTTP y BD |
| Etapa 3 · Eventos y brigadas | MariaDB 10.4.21 | 1,022 comprobaciones HTTP y BD |
| Etapa 4 · Encuestas, Tareas y Metas | MariaDB 10.4.21 | 1,017 comprobaciones HTTP y BD |
| Etapa 5 · Peticiones, Incidencias e Interacciones | MariaDB 10.4.21 | 1,063 comprobaciones HTTP y BD |
| Regresión histórica ampliada, incluyendo Jornada, permisos, exportaciones, respaldos y restauración | MariaDB 10.4.21 | 3,283 comprobaciones HTTP y BD |
| PWA | MySQL 8.0.46 | 151 comprobaciones HTTP y BD, 72 de navegador, 40 de persistencia. Suite unitaria adicional de 16 comprobaciones |

## Capturas y seguimiento

El [ZIP de capturas](SICRAT-Etapa6B-capturas.zip) contiene vistas de los municipios de ambas entidades, de las divisiones electorales históricas disponibles de Nuevo León, del detalle de una sección, capas complementarias, selección múltiple, buscador, administración, Estadísticas, Casillas y temas en móviles emulados. Todas usan límites oficiales y cuentas operativas ficticias. Las capturas de distritos y secciones de Tamaulipas y las del corte 2026–2027 siguen pendientes del material oficial verificable.

Para la revisión previa a la Etapa 7 quedan tres puntos. Obtener la BGED y los catálogos de 2026–2027 para contrastar sus fechas y claves con el acuerdo del INE. Registrar equivalencias explícitas para las áreas afectadas por redistritación y reseccionamiento conforme a la evidencia publicada. Repetir la matriz de rendimiento con ambas capas seccionales vigentes antes de fijar presupuestos de descarga y memoria. El trabajo de esta entrega se limitó a la infraestructura territorial local y sus regresiones.

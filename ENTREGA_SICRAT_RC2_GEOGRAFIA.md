# SICRAT RC2 · Geografía e importaciones masivas

Rama **preproduccion-20261217** · Base `b23ddeb` con esquema 050 y PWA `6e1a00426d2477ca` · Nueva PWA **4f1c4fee83033295** · [12 capturas con datos ficticios y mediciones por archivo](SICRAT-RC2-geografia-capturas.zip).

La única migración nueva es [20261229_051_geografia_postal.php](database/migrations/20261229_051_geografia_postal.php). La 051 permite colonias por municipio con localidad opcional, agrega índices, procedencia, equivalencias, referencias oficiales, revisión por lote, componentes originales de domicilio y opciones de plantilla. Reutiliza el historial de fusiones geográficas y completa la plantilla de permisos. El catálogo se carga por separado. Los resultados corresponden a bases de laboratorio independientes de la instalación de pruebas.

## Actualizar la instalación de pruebas

Respaldar la base y el almacenamiento privado con su revisión actual, pausar escrituras y trabajadores y comprobar el destino de `.env`. Usar PHP CLI con las dependencias del proyecto, PDO MySQL, mbstring, cURL y ZIP. Desde la raíz de la copia de pruebas, una vez que esté disponible el commit entregado en esa copia o en su remoto, ejecutar lo siguiente.

```sh
git switch preproduccion-20261217
# Si la rama se distribuye por origin, tras publicar allí el commit:
git pull --ff-only origin preproduccion-20261217
git log -1 --format=%H -- database/migrations/20261229_051_geografia_postal.php
php database/migrate.php
php database/migrate.php
php bin/build-pwa.php
```

Verificar el hash entregado antes de migrar. La segunda ejecución debe quedar al día. Los cambios de estructura pueden confirmar transacciones implícitamente. Para revertir, restaurar la copia de la base junto con su código anterior. Reactivar los trabajadores y renovar la sesión para que se recalculen los permisos. Cerrar las ventanas de la PWA y volver a abrir con conexión para recibir los nuevos activos.

## Descargar y cargar el catálogo

Correos de México publica el [Catálogo Nacional de Códigos Postales](https://www.correosdemexico.gob.mx/SSLServicios/ConsultaCP/CodigoPostal_Exportar.aspx). El aviso del TXT limita la gratuidad al uso particular y prohíbe la comercialización total o parcial y la distribución a terceros. La entrega incluye el descargador y el cargador. Guardar los datos de uso interno en una carpeta privada externa al sitio. El descargador obtiene también las claves y nombres municipales del [Catálogo Único de INEGI](https://www.inegi.org.mx/servicios/catalogounico.html) mediante el servicio `https://gaia.inegi.org.mx/wscatgeo/v2/mgem/{entidad}`.

Este ejemplo descarga el país completo una vez, permite habilitar primero Nuevo León y después ampliar la cobertura. Conservar juntos el ZIP, el manifiesto `.zip.json` y los JSON de INEGI. Usar una carpeta nueva por edición. La variable `edicion` debe coincidir con la fecha que imprime el descargador.

```sh
umask 077
paquete="$HOME/sicrat-postal/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$paquete"
php bin/download-postal.php "$paquete"
edicion=$(php -r '$f = glob($argv[1]."/sepomex-00-*.zip.json")[0]; echo json_decode(file_get_contents($f),true,512,JSON_THROW_ON_ERROR)["date"];' "$paquete")
archivo="$paquete/sepomex-00-$edicion.zip"
php bin/postal.php check "$archivo" "$edicion" 19
php bin/postal.php load "$archivo" "$edicion" 19
```

Verificar el resumen de `check` antes de cada `load`. Para la carga nacional usar el mismo paquete y omitir el filtro estatal. La segunda ejecución de `load` comprueba la reutilización, con cero altas en la misma base sin cambios intermedios.

```sh
php bin/postal.php check "$archivo" "$edicion"
php bin/postal.php load "$archivo" "$edicion"
php bin/postal.php load "$archivo" "$edicion"
```

Para descargar exclusivamente Nuevo León ejecutar `php bin/download-postal.php "$paquete" 19` en una carpeta nueva y usar el archivo `sepomex-19-AAAA-MM-DD.zip` con el argumento final `19` en ambos pasos. Para una edición posterior, descargar de nuevo, comprobar el resumen y revisar las diferencias después de cargar. `check` revierte las escrituras de datos, aunque los contadores autoincrementales pueden avanzar. El cargador reserva la base para una sola carga postal a la vez, valida las huellas del manifiesto cuando está presente y registra edición, clave de fuente y archivo. Las discrepancias conservan los datos locales y se pueden anotar en **Administración → Catálogos · Geografía → Diferencias de SEPOMEX**. Una nota documenta la revisión. La correspondencia municipal exige verificar la clave y el registro de destino antes de repetir la carga.

### Cobertura medida

Edición **2026-12-29**. SHA-256 del ZIP nacional `8332f607e86d07447ac22b8448c555c00561d23a885bc27cfcaded9cc7d57635`. El portal entrega la edición disponible al descargar, por lo que una fecha posterior puede dar otros totales.

| Ámbito | Municipios vinculados | Referencias de origen | Vinculadas | Colonias o asentamientos distintos vinculados | CP distintos vinculados | En revisión |
|---|---:|---:|---:|---:|---:|---:|
| Nacional | 2,474 | 159,634 | 159,446 | 158,407 | 31,825 | 188 |
| Nuevo León | 51 | 5,486 | 5,486 | 5,466 | 1,086 | 0 |
| Monterrey | 1 | 821 | 821 | 818 | 217 | 0 |

- En el laboratorio se conservaron las 32 entidades, 2,400 municipios, 31 localidades y 45 colonias previas. Se incorporaron 80 municipios identificados con INEGI y 158,362 asentamientos nuevos. El resultado fue de 2,480 municipios locales, 31 localidades, 158,407 colonias y 158,407 asociaciones colonia–CP. Varias claves de origen pueden identificar el mismo nombre y CP en el mismo municipio. El origen postal conserva cada referencia.
- La fuente contiene 2,478 claves municipales y 31,846 CP distintos. Quedaron pendientes 21 CP en 188 referencias de Oaxaca. San Juan Mixtepec tiene 70 referencias en el distrito 08 y una en el 26. San Pedro Mixtepec tiene 116 en el distrito 22 y una en el 26. El catálogo previo carece de la distinción por distrito. Las claves 20208, 20209, 20318 y 20319 permiten localizar las diferencias. Se conservó el texto de origen para conciliación.
- En MySQL se ensayó primero Nuevo León y después el país. En MariaDB se hizo la carga nacional desde el catálogo inicial. La repetición en ambos motores añadió cero municipios y cero colonias. Una base con altas propias puede mostrar más coincidencias o diferencias. La carga postal conserva las localidades geoestadísticas existentes y las divisiones electorales.

## Operación para los 15 archivos

1. Abrir **Personas → Importar personas** o el importador de participantes del evento en **Eventos y brigadas**. Mapear columnas y guardar una plantilla por formato. Para los archivos de Monterrey elegir **Nuevo León → Monterrey**, usar predeterminados para ausencias y activar la creación de faltantes y el llenado de CP sólo cuando corresponda. El sistema respeta los municipios explícitos válidos y señala contradicciones.
2. En la previsualización abrir **Revisar referencias geográficas del lote**. Cada grupo reúne la misma referencia normalizada en su contexto. Se puede vincular, corregir el municipio, crear una colonia o dejar la referencia pendiente. La coincidencia por similitud sólo sugiere revisión. La resolución grupal se aplica al lote. El superadministrador puede guardar una equivalencia municipal con CP opcional para archivos posteriores.
3. Confirmar las decisiones de identidad por separado. Una duda geográfica conserva los datos originales y permite registrar la persona, participación y asistencia cuando la identidad está resuelta. Las asistencias históricas conservan la fecha del evento. La reimportación aplica los controles de identidad y participación de RC2. En Eventos, mantener en ejecución el trabajador del sistema. Para procesar un turno manual usar `php bin/worker.php --type=eventos_importacion --max=30 --seconds=45` y consultar el resultado del lote.
4. Revisar los conteos de altas, vinculaciones, conflictos y asistencias antes de continuar con el siguiente lote. La prueba de laboratorio empleó archivos sintéticos. Los originales de la ronda anterior quedaron fuera del material disponible en esta sesión.

## Captura y catálogos

**Personas → ficha → Domicilio** integra estado, municipio, colonia, localidad opcional, calle, números, referencias y CP. El contexto electoral sugiere valores cuando es inequívoco. Estado y municipio se eligen de catálogo. El selector consulta hasta 50 coincidencias por página y presenta nombre y CP, incluido `[Sin CP]`. Admite búsqueda por CP y altas de colonia o localidad desde la misma ficha. El CP particular conserva sus cinco posiciones y admite sólo CP, colonia sin CP y discrepancias con aviso. El CP vacío se guarda como NULL. La edición del domicilio conserva la independencia del catálogo.

**Administración → Catálogos · Geografía** también está en **Configuración electoral → Geografía**. Permite consultar estados, municipios, localidades, colonias y códigos, filtrar y paginar. El superadministrador edita, desactiva y define equivalencias en cada registro. Para fusionar, seleccionar de 2 a 50 registros del mismo municipio, elegir principal y campos, revisar domicilios, asociaciones, referencias y colisiones, y confirmar. Si hay CP distintos se exige justificación. Se reasignan las relaciones, se conserva el CP de cada domicilio y se registra el historial y la auditoría. Las colonias incompatibles se concilian antes de fusionar sus localidades.

## Permisos y fusión de Personas

La migración completa las filas faltantes del tipo base **Administrador de organización** para usuarios actuales y futuros. Aplica el ámbito de organización o elección, las excepciones del usuario y del proceso y la habilitación de módulos. Conserva las restricciones expresas, los privilegios globales reservados y el acceso especial a información protegida. La captura de referencias aprovecha el alta o edición autorizada de Personas y la importación usa los permisos del lote. El mantenimiento del catálogo compartido sigue reservado al superadministrador mediante `catalogs.create`.

En **Personas**, abrir **Posibles duplicados** o marcar de 2 a 20 fichas y pulsar **Fusionar personas**. Comparar las fichas, resolver discrepancias y confirmar la operación irreversible. **Historial de fusiones** muestra las decisiones previas. La selección y las tres acciones dependen de `personas.ver`, `personas.editar` y `personas.fusionar` con alcance de organización y acceso a los procesos relacionados. Si una sesión anterior oculta los controles, renovarla y consultar **Configuración electoral → Roles y permisos** para verificar las excepciones y el alcance. Se reutiliza el comparador de RC2, ahora con el municipio disponible aunque falte localidad.

## Geocodificación existente

En **Configuración electoral → Geocodificación**, el superadministrador puede seleccionar organización, ver las ubicaciones autorizadas, configurar modalidad automática o proveedor específico (Geoapify o LocationIQ), comprobar disponibilidad, consultar consumo, reservas, saldo y límites compartidos, solicitar búsquedas, consultar avances, pausar, reanudar, cancelar, revisar sugerencias sobre el mapa, confirmar, descartar y verificar posiciones manuales o GPS. La configuración de credenciales pertenece al servidor. Una organización sin ubicaciones autorizadas, un proveedor sin credenciales o una cuota agotada pueden impedir el inicio de búsquedas.

El origen de los trabajos es el registro de instalaciones, sedes y referencias públicas o domicilios administrativos autorizados por organización. Los datos sintéticos requieren la opción de pruebas del servicio. **Personas** conserva la captura particular separada. Importar o guardar domicilios consulta el catálogo local y evita transmitir información personal a proveedores. Las verificaciones de esta entrega utilizaron el flujo de prueba, sin consumo comercial de proveedores.

```sh
php bin/geocoding.php admitir "$org_uuid" "$superadmin_id" "$json_revisado"
php bin/worker.php --type=geocodificacion --max=10 --seconds=45
php bin/geocoding.php conciliar "$org_uuid" "$superadmin_id" "$trabajo_uuid" "$remoto_verificado"
```

Definir las variables para el trabajo autorizado antes de ejecutar cada comando. El primer comando da de alta ubicaciones revisadas. La conciliación sólo se usa si un envío quedó en estado incierto y se comprobó el identificador remoto. Esto evita reenvíos que consuman cuota.

## Mediciones locales

Cada importador procesó 19,000 filas sintéticas independientes distribuidas en 15 XLSX. Las hojas contenían 11,347, 1,261, 1,319, 323, 313, 146, 267 y ocho veces 503 filas. Se rotaron anchos de 29, 32 y 34 columnas con nombre, apellido, teléfono, colonia y CP mapeados. Se verificaron 19,000 domicilios asociados por corrida y 19,000 asistencias en Eventos. La prueba comenzó con una colonia conocida y usó 30 nombres de alta repetidos entre archivos. El [CSV del paquete](SICRAT-RC2-geografia-capturas.zip) conserva el desglose por archivo.

Tiempos en segundos. La revisión incluye previsualización, detección de identidad y resolución geográfica. La decisión mide la escritura de las selecciones programadas. En Personas las altas fueron automáticas. El procesamiento mide la confirmación y la ejecución del lote, incluidos los trabajos de Eventos. El total excluye la construcción de datos sintéticos y las pausas de un operador.

| Motor | Flujo | Filas | Carga y mapeo | Revisión | Decisión | Procesamiento | Total |
|---|---|---:|---:|---:|---:|---:|---:|
| MySQL | Personas | 19,000 | 3.03 | 97.83 | — | 57.81 | 158.67 |
| MySQL | Personas | 11,347 | 1.73 | 80.26 | — | 38.29 | 120.28 |
| MariaDB | Personas | 19,000 | 3.37 | 117.14 | — | 57.58 | 178.09 |
| MariaDB | Personas | 11,347 | 1.91 | 93.48 | — | 33.90 | 129.29 |
| MySQL | Eventos | 19,000 | 3.94 | 74.64 | 10.71 | 234.47 | 323.76 |
| MySQL | Eventos | 11,347 | 2.51 | 62.09 | 7.15 | 194.22 | 265.97 |
| MariaDB | Eventos | 19,000 | 3.55 | 87.60 | 12.86 | 289.88 | 393.88 |
| MariaDB | Eventos | 11,347 | 1.86 | 68.60 | 8.33 | 234.83 | 313.62 |

En una prueba separada con el catálogo nacional, el selector de Monterrey tardó en promedio lo siguiente por consulta local, con 100 repeticiones de cada búsqueda y una consulta conjunta de asociaciones por página.

- 64100: 1 fila 2.08 ms/consulta
- San Bernabé: 31 fila 1.95 ms/consulta
- SAN BERNABE: 31 fila 1.87 ms/consulta
- COL. SAN BERNABE: 31 fila 1.71 ms/consulta

Resolver 19,000 veces la misma referencia reutilizando los resultados por bloques de 100 tomó **0.199 s**. Este último tiempo mide exclusivamente la resolución geográfica repetida. La mezcla de nombres únicos y duplicados reales, la red y la cantidad de conflictos afectan la duración del lote. Las mediciones de extremo a extremo usaron el catálogo sintético del ensayo de volumen. El ajuste final para mostrar varios CP asociados se comprobó con la consulta nacional y las pruebas funcionales.

## Verificación y reproducción

MySQL 8.0.46 y MariaDB 10.4.21, con Chrome de escritorio en modo sin interfaz y emulación de ancho móvil. Cada suite usó un esquema local desechable. Las cantidades incluyen preparativos compartidos.

| Prueba por motor | HTTP y base | Chrome |
|---|---:|---|
| Domicilios, geografía, identidad, asistencia, plantillas y permisos | 1,371 | 45 verificaciones |
| Personas, catálogo previo, fusión y regresiones de la etapa 2 | 996 | 35 verificaciones |
| 19,000 registros en Personas | 1,776 | |
| 19,000 participantes en Eventos | 20,588 | |
| PWA | 157 | 40 de persistencia y 84 de navegador |

Chrome cubrió 390 y 1280 px, temas claro y oscuro, alta integrada, conservación del CP, editor geográfico, referencias agrupadas, fusión de Personas y geocodificación. En PWA se repitió la prueba de MySQL en serie tras incidencias intermitentes de arranque y almacenamiento del perfil temporal de Chrome. La última ejecución pasó en ambos motores. La generación de activos y las 16 comprobaciones unitarias de PWA también pasaron.

Los siete controles históricos de RC2 reprodujeron las variantes de 29, 32 y 34 columnas con 20 filas por archivo, posiciones distintas de teléfono, CURP y calle, registros incompletos, conflictos y duplicados. Se verificó la fecha de asistencia, la complementación y la repetición del primer archivo con cero altas y cero vínculos nuevos. Se comprobaron además homónimos por CP, localidad opcional, captura con ceros iniciales, fusión con referencias, conservación de domicilios, alias, agrupación, restricciones electorales, privilegios exclusivos y aislamiento de lotes. El ensayo de volumen mide altas nuevas y referencias repetidas. La validación con los quince archivos originales queda pendiente de disponer de ellos.

```sh
php tests/integration.php --etapa3 --geography --rc2 --browser
php tests/integration.php --etapa2 --browser
php tests/integration.php --etapa3 --geography-people
php tests/integration.php --etapa3 --geography-volume
php tests/integration.php --pwa
node tests/pwa-unit.js
```

Ejecutar secuencialmente en cada motor local con el usuario de laboratorio autorizado para crear y retirar bases temporales. Para el catálogo usar la secuencia de comprobación y carga anterior sobre un esquema de laboratorio migrado. La medición de cobertura corresponde al catálogo inicial del proyecto y a la edición indicada.

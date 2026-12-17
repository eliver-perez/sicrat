# SICRAT · Etapa 2

Informe de implementación y verificación local del 13 de diciembre de 2026.

## Personas, fotografías y domicilios

- Alta rápida, edición y consulta comparten la presentación de la fotografía. La ficha permite elegir una imagen, capturarla mediante el control de cámara de dispositivos compatibles y ajustar posición y zoom del recorte cuadrado. La imagen sigue siendo opcional. En edición, guardar la fotografía conserva los demás cambios pendientes del formulario.
- El servidor valida los bytes y dimensiones de entrada. GD genera variantes WebP cuadradas de hasta 512 y 128 píxeles, sin ampliar imágenes pequeñas. JPEG aplica la orientación EXIF antes del recorte. La recodificación elimina metadatos, incluido GPS. HEIC y HEIF usan el decodificador nativo en macOS o un ImageMagick con libheif configurado en el servidor, con límites de dimensiones y tiempo. SVG y otros formatos quedan fuera del conjunto admitido.
- La referencia vigente reside en `personas.fotografia`. El contenido usa `archivos`, `archivos_variantes`, rutas aleatorias bajo `archivos/fotografias` y autorización al servir `/media/`. Alta, sustitución y retiro registran auditoría. La sustitución confirma primero la referencia nueva y retira después las variantes anteriores. El mantenimiento limpia los restos de operaciones interrumpidas bajo el bloqueo de almacenamiento compartido con los respaldos. El respaldo completo incluye las variantes y su referencia de base de datos.
- Los permisos existentes `personas.crear`, `personas.editar` y `personas.ver` gobiernan la fotografía con el alcance de la ficha. El listado de archivos generales, las exportaciones y el contenido persistido por la PWA omiten las fotografías. Una respuesta de ficha en línea puede incluir la referencia protegida.
- La ruta Estado → Municipio → Localidad → Colonia admite una localidad aunque no haya colonias. El código postal se puede escribir o elegir entre valores del catálogo. El formulario sólo incorpora una sugerencia postal cuando el usuario la elige y el campo está vacío. La importación admite nombres exactos de catálogo y usa municipio, estado o CP para resolver coincidencias ambiguas. Devuelve un error de revisión cuando subsiste más de una coincidencia.
- Los domicilios históricos conservan la colonia, el CP y las coordenadas. La lectura obtiene la localidad histórica desde la relación existente cuando falta el nuevo campo. Un cambio de calle, exterior, localidad, colonia o CP marca la ubicación previa para revisión. El alta o edición explícita distingue GPS y selección manual, y la importación identifica su origen. Los puntos históricos conservan procedencia desconocida.

## Geocodificación y revisión

La evaluación anterior encontró 583 consultas duplicadas potenciales por proveedor en las 3,000 filas sintéticas. En las referencias escolares, el primer candidato quedó a 100 m o menos en 13 de 36 casos con Geoapify y en 7 de 36 con LocationIQ. LocationIQ reconoció más referencias rurales. La muestra de domicilios sintéticos aportó evidencia insuficiente de precisión a nivel inmueble. Estos resultados fundamentaron el orden inicial, la deduplicación y la revisión de candidatos.

```mermaid
flowchart LR
    A[Catálogo de ubicaciones autorizadas] --> B[Trabajo por organización]
    B --> C[Cola de Servicios del sistema]
    C --> D[Cuota de la instalación]
    D --> E[Adaptadores Geoapify y LocationIQ]
    E --> F[Validación y propuestas]
    F --> G[Revisión explícita en Leaflet]
    G --> H[Coordenadas con origen y verificación]
```

- La sección **Configuración electoral → Geocodificación** utiliza el permiso existente de Super Administrador. La activación, configuración, cuotas y verificación de conexión son propias de la instalación. Los registros del catálogo y sus trabajos se consultan por organización.
- La admisión se realiza desde el servidor con `bin/geocoding.php` y una fuente pública HTTPS revisada. El catálogo admite instalaciones, sedes, referencias públicas y domicilios administrativos aprobados. Las pruebas sintéticas requieren la variable explícita del entorno de ensayo. La API web recibe referencias de ese catálogo y valida organización, propósito y versión antes de consultar. Los módulos de Personas y de actividad electoral carecen de una acción de geocodificación.
- `Address` retiene los componentes originales y construye una consulta de texto libre normalizada. La consulta externa contiene únicamente componentes geográficos. Omite número interior, referencias libres, nombres, identificadores y datos de contacto o electorales. La huella distingue los componentes útiles para validar el resultado.
- `Provider` y `BatchProvider` encapsulan el transporte de cada servicio. Los candidatos comparten coordenadas, componentes, geometría, evidencia, atribución y estado de la consulta. El clasificador revisa país, estado, municipio, localidad, colonia, calle, exterior y CP, y ordena los candidatos por evidencia. Conserva por separado las señales de confianza declaradas por cada proveedor. Reconoce inmueble, número aproximado, calle, colonia, localidad, municipio, ambigua, incorrecta, sin resultado y error.
- Una propuesta de inmueble requiere señales de precisión del proveedor y coincidencia territorial y de calle y exterior. La revisión muestra la dirección original, la interpretada, las coincidencias, discrepancias, precisión, proveedor y el punto sugerido. La persona operadora puede actualizar una consulta, usar el alternativo, marcar un punto manual, verificarlo con evidencia, confirmar una propuesta de inmueble o descartarla. La confirmación comprueba la versión vigente y conserva coordenadas manuales, GPS o preexistentes.
- El catálogo de ubicaciones separa origen, precisión y verificación. Conserva latitud, longitud, proveedor, fecha de obtención, persona que verificó, evidencia y atribución cuando corresponden. Los jobs y las sugerencias viven en tablas independientes. No se descargan polígonos en cada consulta. Esta versión compara componentes y alias territoriales, sin incorporar una máscara municipal versionada.

## Proveedores, cuotas y cola

| Proveedor | Tope inicial en 24 h | Por segundo | Por minuto | Unidad |
|---|---:|---:|---:|---|
| Geoapify | 3,000 | 5 | Según la configuración autorizada | Créditos |
| LocationIQ | 5,000 | 2 | 60 | Solicitudes |

- El modo automático inicia con Geoapify y usa LocationIQ ante falta de coincidencia territorial, indisponibilidad o agotamiento. El administrador puede invertir la prioridad o elegir un único proveedor. Las consultas nuevas reutilizan una propuesta vigente antes de llamar a la API. La caducidad de caché y propuestas es de 24 horas desde la llamada original, incluso si se reutiliza el resultado.
- `ProviderBudget` reserva unidades en InnoDB antes de cada solicitud. Los intentos y fallos inciertos se cargan de manera conservadora, con un margen inicial del 10 %. La cuota se calcula sobre ventanas móviles de un segundo, un minuto cuando aplica y 24 horas. Las credenciales compartidas por organizaciones utilizan el mismo diario. La interfaz muestra consumo estimado local, reservas, disponibilidad, última consulta, última comprobación y último error. El saldo del proveedor figura como sin confirmar.
- Geoapify contabiliza una unidad por consulta, media por entrada de lote, una por el alta y una por cada sondeo. El alta reserva una unidad para el primer sondeo posterior y la cancelación libera la reserva sin usar. LocationIQ procesa llamadas individuales. Los errores de red, la autenticación y las respuestas HTTP tienen estados propios. Las esperas de cuota mantienen el trabajo pendiente, los fallos transitorios tienen reintentos acotados y `Retry-After` se respeta cuando está disponible.
- El trabajo usa la cola `trabajos`, la entrega idempotente por generación y paso, el lease existente y un bloqueo por organización durante el envío. Admite pausa, reanudación, recuperación y cancelación. Un lote confirmado guarda el identificador del proveedor y reanuda su sondeo al reiniciar. Un alta con acuse incierto queda en conciliación para revisión del identificador remoto y evita reenviarse automáticamente. Una cancelación local puede ocurrir después de que el proveedor haya aceptado la solicitud.
- El progreso muestra entradas seleccionadas, consultas únicas y evitadas, pendientes, procesadas, coincidencias útiles o aproximadas, casos de revisión, ausencia de coincidencia, errores y consumo. La deduplicación y el caché se limitan a la organización. El diario conserva el consumo y los estados. Las respuestas completas de los proveedores quedan fuera del almacenamiento persistente.

## Mapas y licencias

`SicratMaps` extiende el componente existente que usan Personas, Estructura y Casillas. Conserva su interfaz anterior y expone inicialización, coordenadas, marcadores, selección, captura GPS, atribución, redimensionamiento y limpieza. Las propuestas se distinguen con marcadores ámbar. La lectura de un punto registrado usa las coordenadas disponibles y la capa cartográfica de OpenStreetMap. Se mantienen los filtros y la agrupación preexistentes.

Geoapify permite el uso comercial Free con atribución y condiciones del plan, y admite el almacenamiento de coordenadas con las licencias de las fuentes utilizadas. LocationIQ Free permite uso comercial limitado con el enlace de atribución correspondiente. LocationIQ distingue datos de respuesta que se pueden conservar de un caché consulta-respuesta con límite de 48 horas en Free. SICRAT conserva la evidencia y la atribución de la ubicación confirmada y limita las propuestas a los campos necesarios para revisar. Las claves se leen en servidor. Las consultas de esta etapa se limitaron a referencias públicas y registros sintéticos. [Geoapify precios](https://www.geoapify.com/pricing/) · [Geoapify créditos](https://www.geoapify.com/pricing-details/) · [Geoapify lotes](https://apidocs.geoapify.com/docs/geocoding/batch/) · [Geoapify almacenamiento](https://www.geoapify.com/geocoding-api/) · [Geoapify términos](https://www.geoapify.com/terms-and-conditions/) · [Geoapify privacidad](https://www.geoapify.com/privacy-policy/) · [LocationIQ precios](https://www.locationiq.com/pricing) · [LocationIQ términos](https://locationiq.com/static/tos.html) · [LocationIQ tratamiento de datos](https://locationiq.com/dpa) · [OpenStreetMap uso de teselas](https://operations.osmfoundation.org/policies/tiles/)

## Migraciones e instalación

| Migración | Cambios |
|---|---|
| `20261213_016_personas_geografia.php` | Localidad opcional en `personas_domicilios`, origen y revisión de coordenadas, y referencia de fotografía en `personas` |
| `20261213_017_geocodificacion.php` | Configuración y consumo por proveedor, ubicaciones autorizadas, trabajos, destinos, consultas y caché temporal |

La instalación local usa MariaDB 10.4.21. Antes de esta etapa el registro de esa instalación omitía las migraciones `011`, `014` y `015`. La consulta de sólo lectura encontró dos entradas para cada una de Arcabuz, Guardados de Arriba, Los Guerra y San Antonio de Reyna en Miguel Alemán, todas sin colonias vinculadas. La migración anterior `011` ya cuenta con la deduplicación del catálogo y su propio registro de trazabilidad. Las pruebas aplicaron las migraciones en bases desechables de ambos motores, sin aplicar cambios en la base habitual ni editar `database.sql`.

1. Configurar disco privado y PHP con GD, EXIF, fileinfo, PDO MySQL y cURL. Las pruebas se ejecutaron con PHP 8.5.7. Ajustar `post_max_size` y `upload_max_filesize` para admitir el máximo de fotografía configurado.
2. Configurar las variables de entorno del servicio web y de los procesos de cola. Ejecutar `php database/migrate.php` en la instalación local revisada. Ejecutar `php bin/build-pwa.php` cuando cambien los activos estáticos.
3. Abrir Geocodificación con una cuenta de Super Administrador. Revisar límites y comprobar la conexión de cada proveedor.
4. Admitir ubicaciones con `php bin/geocoding.php admitir <UUID organización> <ID administrador> <archivo JSON>`. Cada entrada contiene `key`, `name`, `purpose`, `source` y `address`. Los propósitos públicos son `instalacion_publica`, `sede_publica`, `referencia_publica` y `domicilio_administrativo`. El objeto de domicilio usa `street`, `exterior_number`, `neighborhood`, `locality`, `municipality`, `state`, `postal_code` y `country`. Municipio y estado son obligatorios, y el país predeterminado es México. Se pueden incluir latitud y longitud de importación autorizada en el registro, con verificación pendiente.
5. Ejecutar el worker y el scheduler habituales. Para ensayar sólo esta cola, usar `php bin/worker.php --type=geocodificacion --max=20 --seconds=60`. Para un alta incierta, identificar el trabajo en el proveedor y usar `php bin/geocoding.php conciliar <UUID organización> <ID administrador> <UUID trabajo> <ID remoto comprobado>`.

| Variable | Uso |
|---|---|
| `GEOAPIFY_API_KEY`, `LOCATIONIQ_ACCESS_TOKEN` | Credenciales de servidor |
| `GEOAPIFY_MAX_DAILY`, `GEOAPIFY_MAX_SECOND`, `GEOAPIFY_MAX_MINUTE` | Topes efectivos de Geoapify, con valores iniciales 3000, 5 y 0 |
| `LOCATIONIQ_MAX_DAILY`, `LOCATIONIQ_MAX_SECOND`, `LOCATIONIQ_MAX_MINUTE` | Topes efectivos de LocationIQ, con valores iniciales 5000, 2 y 60 |
| `PERSON_PHOTO_MAX_BYTES`, `PERSON_PHOTO_MAX_PIXELS`, `PERSON_PHOTO_MAX_EDGE` | Límites de entrada de 10 MiB, 24 millones de píxeles y 12,000 píxeles por lado |
| `PERSON_PHOTO_MAGICK_BINARY` | Ruta absoluta opcional a ImageMagick con soporte HEIC/HEIF |
| `PRIVATE_STORAGE_PATH`, `BACKUP_STORAGE_PATH` | Almacenamiento privado ya existente |
| `GEOCODING_SYNTHETIC_ENABLED` | Habilitación exclusiva de instalaciones de prueba para admitir y usar datos sintéticos |

El archivo `.env.geocoding-test` se utilizó directamente en el ensayo puntual. La aplicación utiliza sus variables de entorno habituales.

## Verificación y consultas reales

| Ensayo real | Resultado | Consumo local estimado |
|---|---|---:|
| Geoapify, referencia pública Arcabuz | Ocho candidatos. Coincidencia a nivel localidad | 1 crédito |
| LocationIQ, entrada sintética de Guardados de Arriba | Un candidato. Coincidencia a nivel localidad | 1 solicitud |
| Geoapify, lote de dos referencias públicas | Un alta y un sondeo. Dos resultados correlacionados con sus entradas | 3 créditos |

Los ensayos reales utilizaron los nuevos adaptadores y sumaron **4 créditos estimados de Geoapify y 1 solicitud estimada de LocationIQ**. El saldo de proveedor no se consultó.

| Entorno | Resultado |
|---|---|
| MariaDB 10.4.21 | 1,132 comprobaciones HTTP y de base de datos, incluidas 82 específicas de esta etapa y la restauración de una persona con su fotografía |
| MySQL 8.0.46 | 1,133 comprobaciones HTTP y de base de datos, incluidas 84 específicas de esta etapa y la restauración de una persona con su fotografía |
| Simulación masiva de Etapa 1 en MySQL 8 | 200 filas del lote sintético, 197 consultas únicas y tres evitadas. Respuestas simuladas y consumo externo cero |
| Chrome de Etapa 2 | 31 comprobaciones, con ficha y configuración a 320, 390, 768, 1280 y 1920 píxeles en temas claro y oscuro. Incluyó selección manual, GPS emulado, actualización de marcadores y apertura y cierre del mapa |
| Regresión de Personas, Estructura y sus mapas | 1,226 comprobaciones HTTP y de base de datos y 238 en Chrome, con alcances, filtros, agrupación y navegación de la ficha |
| PWA en MariaDB y Chrome | 151 comprobaciones HTTP y de base de datos, 72 en el flujo de Chrome y 40 de persistencia tras cerrar y volver a abrir sin red |
| Pruebas unitarias existentes | 29 comprobaciones PHP, 16 de frontend de la Fase 2 histórica y 16 de política y deltas PWA |

La prueba de fotografías verificó creación con y sin foto, actualización, retiro, contenido inválido, tamaños excesivos, orientación por píxeles, metadatos, miniaturas, aislamiento, fallo de disco y restauración de versiones normal y miniatura con su referencia. Las pruebas geográficas cubrieron coincidencias contradictorias y ambiguas, límites concurrentes, 429, 5xx, autenticación, timeout, alternancia, pausa y reanudación, cancelación, deduplicación, ID remoto y protección del punto existente.

[Capturas de navegador de la Etapa 2](docs/SICRAT-Etapa2-capturas.zip). El ZIP contiene 22 capturas generadas con datos ficticios.

Las cámaras de teléfonos y tabletas requieren prueba en un dispositivo físico. La prueba de Chrome usa selección de archivo y una imagen sintética. La conversión HEIC procesó una imagen sintética de 800 × 600 con el decodificador nativo de macOS. En Linux, la disponibilidad depende de que el binario ImageMagick tenga soporte HEIC/HEIF.

## Archivos y cambios de compatibilidad

| Área | Archivos principales |
|---|---|
| Personas y catálogos | `PersonIdentityController.php`, `PersonIdentityService.php`, `PersonIdentityRepository.php`, `PersonImportService.php`, `LocationController.php`, `LocationService.php`, `LocationRepository.php`, vistas de Personas y scripts de ficha, alta e importación |
| Fotografía y respaldos | `PersonPhotoService.php`, `FileService.php`, `ResourceRegistry.php`, `ImageProcessor.php`, `HeicImage.php`, `BackupArchive.php`, `RestoreService.php`, `persons/photo.js` y `persons-context.css` |
| Geocodificación y mapas | `app/Services/Geocoding/`, `GeocodingController.php`, `app/Routes/api.php`, `QueueService.php`, `WorkerService.php`, `bin/geocoding.php`, vistas y scripts de Administración, mapa compartido, iconos Lucide y Servicios |
| Validación y PWA | `tests/etapa2.php`, `tests/etapa2-browser.js`, `tests/etapa2-quota-writer.php`, integración y adaptador de pruebas frontend, `pwa/network.js` y manifiesto de activos |

MySQL almacena JSON con un orden de claves distinto al del ZIP. La verificación de respaldos ahora compara el manifiesto preservando tipos y orden de listas, y la restauración coteja claves ordenadas antes de verificar cada hash. Se confirmó el problema con las pruebas existentes de Servicios del sistema.

### Hallazgo ajeno a la etapa

`node tests/frontend.js` se detiene en el adaptador de DOM de Usuarios porque su objeto `document` carece de `querySelectorAll`. El script de Usuarios y esa prueba permanecen fuera de los cambios de esta etapa.

<details>
<summary>Inventario de archivos del repositorio</summary>

**Creados**

- `INFORME_ETAPA2_SICRAT.md`
- `app/Controllers/GeocodingController.php`
- `app/Services/Common/HeicImage.php`
- `app/Services/Geocoding/Address.php`
- `app/Services/Geocoding/BatchProvider.php`
- `app/Services/Geocoding/Batches.php`
- `app/Services/Geocoding/Candidate.php`
- `app/Services/Geocoding/Classifier.php`
- `app/Services/Geocoding/Coordinates.php`
- `app/Services/Geocoding/Geoapify.php`
- `app/Services/Geocoding/Geocoder.php`
- `app/Services/Geocoding/HttpProvider.php`
- `app/Services/Geocoding/LocationIQ.php`
- `app/Services/Geocoding/Locations.php`
- `app/Services/Geocoding/Provider.php`
- `app/Services/Geocoding/ProviderBudget.php`
- `app/Services/Geocoding/ProviderFailure.php`
- `app/Services/PersonPhotoService.php`
- `app/Views/administration/geocoding.php`
- `bin/geocoding.php`
- `database/migrations/20261213_016_personas_geografia.php`
- `database/migrations/20261213_017_geocodificacion.php`
- `public/assets/js/administration/geocoding.js`
- `public/assets/js/persons/photo.js`
- `tests/etapa2-browser.js`
- `tests/etapa2-quota-writer.php`
- `tests/etapa2.php`

**Modificados**

- `README.md`
- `app/Controllers/LocationController.php`
- `app/Controllers/PersonIdentityController.php`
- `app/Repositories/LocationRepository.php`
- `app/Repositories/PersonIdentityRepository.php`
- `app/Routes/api.php`
- `app/Services/Common/BackupArchive.php`
- `app/Services/Common/FileService.php`
- `app/Services/Common/ImageProcessor.php`
- `app/Services/Common/QueueService.php`
- `app/Services/Common/ResourceRegistry.php`
- `app/Services/Common/RestoreService.php`
- `app/Services/Common/WorkerService.php`
- `app/Services/LocationService.php`
- `app/Services/PersonIdentityService.php`
- `app/Services/PersonImportService.php`
- `app/Views/administration/index.php`
- `app/Views/persons/detail.php`
- `app/Views/persons/index.php`
- `public/assets/css/persons-context.css`
- `public/assets/js/administration/index.js`
- `public/assets/js/lucide-components.js`
- `public/assets/js/persons/identity.js`
- `public/assets/js/persons/import.js`
- `public/assets/js/persons/index.js`
- `public/assets/js/persons/map.js`
- `public/assets/js/pwa/network.js`
- `public/assets/js/services/index.js`
- `public/assets/js/ux.js`
- `public/pwa-assets.js`
- `tests/README.md`
- `tests/integration.php`
- `tests/persons-structure-browser.js`
- `tests/phase2-frontend.js`
- `tests/phase3-browser.js`
- `tests/pwa-browser.js`

</details>

## Siguiente etapa

Los siguientes módulos pueden consumir el catálogo de ubicaciones autorizadas y el componente Leaflet mediante referencias de organización. Incorporar un marco territorial versionado de INEGI permitiría corroborar coincidencias limítrofes. Completar las pruebas de cámara y captura GPS en Android e iOS con la infraestructura elegida para HEIC.

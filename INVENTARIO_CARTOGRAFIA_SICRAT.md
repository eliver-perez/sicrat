# Inventario de cartografía SICRAT

Los directorios locales residen en `storage/private/cartografia/`. La huella SHA-256 identifica los bytes del manifiesto que usa la base para cada versión. El tamaño indica los archivos validados por el CLI según ese manifiesto.

| Paquete | Entidad y fuente | Versión | Corte | Bytes | SHA-256 del manifiesto | Uso |
|---|---|---|---|---:|---|---|
| `package-01` | Aguascalientes (01) · INEGI | `mg-eic-2025-edicion-2026` | 2025-11-14 | 39,601,247 | `5a9ced627e12d5455b5ed7e8e571da905938206a5338b09483405bf01e693fa4` | Sólo prueba |
| `package-19` | Nuevo León (19) · INEGI | `mg-eic-2025-edicion-2026` | 2025-11-14 | 99,092,594 | `539e4092da69d2a571e3cc360822c06a7d71e5f1a0b828d0509eab67b32243d4` | INEGI de entrega · activación explícita |
| `package-19-ine` | Nuevo León (19) · INE | `ieepcnl-pe-2023-2024` | Vectorial sin corte confirmado · tabular 2023-11-30 | 95,251,209 | `76d585724a077dbd3cb0f26730033a369e78f5ec6a372f7f6d3f35aa8a9abd03` | Electoral histórico 2023–2024 · publicación histórica |
| `package-28` | Tamaulipas (28) · INEGI | `mg-eic-2025-edicion-2026` | 2025-11-14 | 79,549,775 | `a5b5afebda80ffd6ef56d71a7260dd8d2fac64159c7d076ad4348c9ab61fdb3d` | INEGI de entrega · activación explícita |

## Originales y dependencias

**`package-01`**. Capas estado, municipio, localidad. Referencia registrada en el manifiesto. [Fuente](https://www.inegi.org.mx/app/biblioteca/ficha.html?upc=794551196649)

- `01_aguascalientes.zip`, SHA-256 del original `cf7ac4dc3ef8ec4f3dbd7a7ab1b356177a83d41898d3d6d12caced7dbe1bcf00`. La huella del archivo derivado o comprimido figura en `files`.

**`package-19`**. Capas estado, municipio, localidad. Referencia registrada en el manifiesto. [Fuente](https://www.inegi.org.mx/app/biblioteca/ficha.html?upc=794551196649)

- `19_nuevoleon.zip`, SHA-256 del original `e0543ec80cdf6fb9741ffc23c77e88a84e7a3b2ce258b4c717ce0a9666f71ee9`. La huella del archivo derivado o comprimido figura en `files`.

**`package-19-ine`**. Capas estado, municipio_electoral, distrito_federal, distrito_local, seccion. Referencia registrada en el manifiesto. [Fuente](https://www.ieepcnl.mx/info/geografia/)

- `ieepcnl-2024.zip`, SHA-256 del original `e4a21ba3e9f87e5e494a55dc52de35c3feffa6ae30279521a14eaa5c7df2f79e`. La huella del archivo derivado o comprimido figura en `files`.
- `ieepcnl-secciones-2024.xlsx`, SHA-256 del original `f38f920efd4b1baf07e7865e9f6b100a1eea8497b7fa957233b1c9bd6aa89a5b`. La huella del archivo derivado o comprimido figura en `files`.
- `ieepcnl-municipios-2024.xlsx`, SHA-256 del original `2349db8110d814dcbfc255502732724ab6c071dcd775f6621b225a9b327515b0`. La huella del archivo derivado o comprimido figura en `files`.

**`package-28`**. Capas estado, municipio, localidad. Referencia registrada en el manifiesto. [Fuente](https://www.inegi.org.mx/app/biblioteca/ficha.html?upc=794551196649)

- `28_tamaulipas.zip`, SHA-256 del original `bdd56a94e9078b51f43a0ce27077d970fb3e87c41566bbd0cc19f36d2ad8e64a`. La huella del archivo derivado o comprimido figura en `files`.

Los paquetes comparten `relations.json.gz`, sus capas NDJSON comprimidas y un catálogo de claves oficiales. Los catálogos internos y vínculos existentes se contrastan en `dry-run`. La copia heredada bajo `database/geometries/tamaulipas/` conserva compatibilidad con referencias de la Etapa 6. Su catálogo versionado incluye los hashes de las geometrías. La aplicación almacena las versiones y relaciones importadas en BD.

La migración 040 añade marcas UTC para la importación, la primera publicación y el cambio de versión activa. El inventario administrativo muestra esas marcas con zona explícita. Las reejecuciones conservan la procedencia original de cada marca y los cortes, extracciones y vigencias conservan sus días documentales. [Política temporal](POLITICA_TEMPORAL_SICRAT.md)

## Incorporación

```sh
php bin/geometries.php validate "$paquete"
php bin/geometries.php dry-run "$paquete"
php bin/geometries.php import "$paquete"
php bin/geometries.php activate 28 INEGI mg-eic-2025-edicion-2026
php bin/geometries.php activate 19 INEGI mg-eic-2025-edicion-2026
```

La publicación histórica de Nuevo León usa `php bin/geometries.php publish-history 19 INE ieepcnl-pe-2023-2024`. Conservar las fechas diferenciadas del material vectorial y tabular. Comparar el hash del original y el hash del manifiesto con cada entrada `cartography` del respaldo, y verificar originales y derivados después de la transferencia. El respaldo ordinario guarda la geometría importada en el SQL y el identificador de cada paquete. La copia de los originales externos se conserva fuera del ZIP operativo y se verifica en la recuperación de infraestructura.

## Capas electorales vigentes pendientes

Queda pendiente incorporar la cartografía electoral oficial 2026–2027 de Tamaulipas (28) y Nuevo León (19). En Tamaulipas queda pendiente además una base vectorial electoral verificable para las divisiones de entrega. Nuevo León 2023–2024 sólo cubre la consulta histórica. La disponibilidad real por división se muestra en el selector. Incorporar futuras ediciones mediante los mismos comandos tras cotejar publicación oficial, claves, corte, relaciones y vigencia.

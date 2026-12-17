# Registro del punto de control local de SICRAT

El 17 de diciembre de 2026, en la zona America/Monterrey, se creó el punto de control autorizado de la Etapa 7B.

| Referencia | Valor |
|---|---|
| Rama local | `preproduccion-20261217` |
| Commit | `d1c2d1d37c60c09bb9a4e22181b64a7278197e1f` |
| Mensaje | Preservar el cierre local de SICRAT Etapa 7B |
| Árbol Git | `b558e62b55fc2c79d535c6abf1861e6f38fdec42` |
| Etiqueta anotada | `refs/tags/sicrat-preproduccion-20261217` |
| Objeto de la etiqueta | `11a48afbe1dab21b7ce93358fb3997bdaeefa301` |
| Commit resuelto por la etiqueta | `d1c2d1d37c60c09bb9a4e22181b64a7278197e1f` |
| Padre, `main` y referencia local `origin/main` | `35db272b52e1cf45e89a000f8a5dc1a75ce9368f` |

El delta confirmado coincide con las 321 rutas del manifiesto, incluidas 166 rutas modificadas y 155 nuevas. Se compararon los bytes y los modos de las rutas seleccionadas y de las rutas cotejadas con sus objetos Git. Coincidieron las 740 huellas del árbol validado, las 46 del esquema y las 277 de activos PWA. La compilación PWA conserva el identificador `32b35adc5cbb0ead`. Se aplicaron las dos excepciones de espacios finales documentadas en la propuesta para conservar los bytes de los activos validados. [Propuesta aprobada](PREPARACION_PREPRODUCCION_SICRAT.md) · [Manifiesto](MANIFIESTO_VERSION_PREPRODUCCION_SICRAT.json)

Los nueve ZIP de evidencias pasaron el cotejo SHA-256 y CRC. Coincidieron los 276 SHA-256 internos del ZIP de cierre. Los cuatro paquetes cartográficos modernos y las tres piezas de compatibilidad de Tamaulipas pasaron el cotejo de huellas. Estos archivos quedaron en sus ubicaciones locales, fuera de las 942 rutas del árbol Git. [Inventario cartográfico](INVENTARIO_CARTOGRAFIA_SICRAT.md)

Después del commit quedaron cero cambios preparados. Este registro y los cambios posteriores de aprovisionamiento quedan en el árbol de trabajo para revisión. La rama y la etiqueta se crearon localmente, sin push ni merge.

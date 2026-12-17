# Validación de actualización de la PWA de SICRAT

## Compilaciones verificadas

| Compilación | Procedencia y esquema | Revisión de activos |
|---|---|---|
| Anterior | Commit `35db272b52e1cf45e89a000f8a5dc1a75ce9368f` del 21 de noviembre de 2026. Migraciones 001–015. Árbol completo extraído mediante `git archive` a un directorio de ensayo independiente | `11f66203af0c705d` |
| Consolidada de ensayo | Árbol local de Etapa 7B del 16 de diciembre de 2026. Incluye los módulos, migraciones 016–045 y activos acumulados de las etapas previas y de 7B | `410cee90de87ad1f` |

| Archivo | SHA-256 anterior | SHA-256 de Etapa 7B |
|---|---|---|
| `service-worker.js` | `8df03ac558d030ece149120459e2c0ef24cdb68b53e3c22be8d6a1f4f815192a` | `31cb5b2d1397b7412e8e815681315395e90b8cb536843d0adb481cb4c557f0bf` |
| `pwa-assets.js` | `33002e2cd88471b98305169796a700d613bd20ed0f444cedeb4ed7825f791826` | `d095fea76ec6347efb137306ec4691b670cc7c37388bde97bfbca6de2dd83b38` |

La revisión y las huellas se verificaron sobre las respuestas publicadas en loopback. El ZIP contiene las huellas del manifiesto web, del worker y de los activos de ambos árboles.

## Ejecución local

PHP 8.3.36, Chrome de escritorio 159.0.8154.108, MySQL 8.0.46 y MariaDB 10.4.21. Cada motor usó una base exclusiva de ensayo, un origen loopback estable, cookies de prueba y un perfil temporal. El ensayo instaló la aplicación mediante Chrome DevTools Protocol sobre pipe y comprobó el modo `standalone`. [Protocolo de instalación de Chrome](https://chromedevtools.github.io/devtools-protocol/tot/PWA/)

1. Extraer el commit histórico en un directorio independiente y preparar las dependencias fijadas por su `composer.lock`.
2. Preparar el segundo árbol con sus activos. Ejecutar `php bin/build-pwa.php` con PHP 8.3. Registrar versión y SHA-256.
3. Con `SICRAT_PWA_PREVIOUS` apuntando al árbol anterior, ejecutar `php tests/integration.php --pwa-release-upgrade` contra el motor local desechable.
4. El ensayo inicia el backend histórico, instala la app a partir de su página pública, entra en la ventana instalada, activa una elección y guarda consultas ficticias. Abre otra pestaña bajo el worker vigente y deja una edición en el formulario real de alta rápida.
5. Ejecuta las migraciones pendientes en la misma base y cambia el árbol servido por el origen. Interrumpe la descarga de un recurso esencial y observa la instalación fallida. Restablece la conectividad para completar la detección, instalación, espera y activación del nuevo worker.
6. Comprueba la misma concesión al recuperar consultas sin red. Reconecta para verificar la sesión, el cambio electoral, la revocación y el cambio de cuenta. Desinstala la app de ensayo mediante el mismo perfil.

## Resultados

**31 comprobaciones en Chrome y 52 HTTP/BD por motor.** Ambas corridas registraron `installing`, `installed`, `activating` y `activated`. La interrupción dejó la revisión previa activa. Tras el relevo quedó la caché `sicrat-static-410cee90de87ad1f`. Las regresiones de PWA y persistencia ejecutaron 84 comprobaciones de PWA, 40 de persistencia, 26 de Dashboard y 33 de creación de cuentas en Chrome por motor. Los JSON de actualización registran la desinstalación de las aplicaciones de ensayo.

| Escenario | Comprobación |
|---|---|
| A · Actualización normal | App instalada desde el commit anterior. Worker y manifiesto del árbol nuevo, sesión válida, misma base migrada y navegación funcional |
| B · Dos vistas | Pestaña adicional bajo el worker anterior durante el relevo. Aviso tardío de bloqueo sin pérdida ni renovación de la concesión activa |
| C · Formulario abierto | El campo editado permaneció durante el relevo del controlador. El ensayo conservó el valor del formulario durante el cambio |
| D · Interrupción | Fallo controlado al bajar un icono del núcleo. Conservación de la versión previa y activación posterior con los bytes verificados |
| E · Concesión | Las marcas de última validación y vencimiento se conservaron a través de la recuperación sin red. La diferencia siguió siendo 43 200 000 ms. Un cambio de zona civil emulada mantuvo el vencimiento |
| F · Revocación | La sesión ficticia fue destruida en la base mientras el cliente estaba desconectado. El perfil siguió vigente localmente hasta la reconexión, cuando se bloqueó y la app volvió a autenticación |
| G · Cuenta y ámbito | Cierre de sesión y cambio de cuenta a otro ámbito organizacional. El segundo perfil sólo accedió a sus datos de prueba |
| H · Elección | La segunda elección produjo otro perfil. La recuperación offline rechazó pedir de forma explícita la concesión previa |

## Correcciones y evidencia

El worker comprueba los hashes del núcleo antes de completar su instalación. Si falla la verificación o la descarga, retira la caché parcial. Los recursos estáticos cargados bajo demanda también se cotejan antes de guardarse. La autorización de nuevas vistas durante una navegación aplica a respuestas HTML. Una recuperación repetida del cliente que ya está autorizado conserva su concesión, con las verificaciones de vigencia y de autorización que corresponden. La recuperación iniciada por otra vista sigue sujeta al control de exclusión.

El sondeo público de conectividad responde sin inicializar sesión PHP. Durante la regresión de navegador se observó un 401 tras un login correcto. La comprobación HTTP confirma que el sondeo acepta una cookie anterior sin emitir una nueva, incluso cuando coincide con el inicio de sesión.

Los primeros intentos expusieron problemas del ejecutor y de navegación. La instalación requería pipe y una página pública. Chrome entrega un destino de tipo pestaña al lanzar una app, y el ejecutor adjunta su documento antes de evaluarlo. Una prueba abrió la app mientras la pestaña original aún mantenía la sesión, lo que hizo competir las dos vistas por el perfil. El flujo final instala antes de iniciar sesión y valida desde la ventana instalada. El ejecutor espera el nuevo documento al verificar la revocación. Se conservaron los fallos observados en el resumen de evidencias.

La regresión 045 reprodujo en ambos motores un conflicto entre la reconexión de una pestaña y la apertura del perfil en otra. El worker secuencia la transferencia después de la validación que esté en curso y verifica el nuevo contexto con el servidor. La prueba final retiene la consulta de contexto de la primera pestaña mientras inicia la apertura en la segunda. La suite también repite diez bloqueos tardíos de la pestaña previa por motor.

El ZIP contiene `pwa/mysql/resultado.json`, `pwa/mariadb/resultado.json` y capturas de cada motor de la compilación anterior, el formulario durante el relevo y la recuperación offline. Los perfiles de prueba se excluyeron de la entrega.

## Dispositivos físicos

Repetir el protocolo en Android/Chrome y iPhone/Safari con instalación real, dos pestañas, un formulario editado, pérdida de red y reanudación. Medir el plazo original desde la última validación, verificar calendario y reloj del dispositivo, probar cambio de cuenta y ámbito, y cotejar permisos de cámara, GPS y HEIC como parte de preproducción.

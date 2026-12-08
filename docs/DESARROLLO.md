# Desarrollo de WP Booking

Documento técnico para quien mantiene o audita el plugin: cómo está montado el entorno local, qué
contiene cada carpeta, cómo se ejecutan las pruebas y el validador, cómo se empaqueta y por qué el
código toma algunas decisiones que no son obvias. Versión del plugin: 1.1.0.

## Entorno local

El repositorio incluye un entorno completo que no necesita derechos de administrador, ni Docker, ni
una instalación de MySQL en el sistema. Todo lo generado está ignorado por git.

| Componente | Ruta | Versión verificada |
| --- | --- | --- |
| PHP portátil (NTS, Windows x64) | `.tools/php/php.exe` | 8.4.28 |
| WordPress (es_ES) | `wp/` | 7.1 |
| SQLite para WordPress (drop-in oficial) | `wp/wp-content/db.php` | sqlite-database-integration 3.2.0 |
| WP-CLI | `.tools/wp-cli.phar` | 3.0.1 |
| PHPUnit | `.tools/phpunit.phar` | 11.5.58 |
| Plugin | `plugin/wp-booking/`, enlazado en `wp/wp-content/plugins/wp-booking` | 1.1.0 |

El plugin vive fuera de `wp/` y se sirve mediante un enlace de directorio (junction en Windows), de
modo que el código versionado nunca se mezcla con el núcleo de WordPress. `dev/router.php` tiene en
cuenta esa ruta para que los assets del plugin no acaben como 404.

La base de datos local es SQLite: el archivo está en `wp/wp-content/database/` y su ruta exacta se
declara en `wp/wp-content/database/db-path.php`. **SQLite es solo el entorno de desarrollo**; la
ruta de producción es MySQL o MariaDB.

### Arrancar y detener

```
dev\start.cmd
```

Sirve el sitio en `http://localhost:8080` con el servidor embebido de PHP y el router del
repositorio. Panel: `http://localhost:8080/wp-admin/`. Se detiene con `Ctrl+C` o con:

```
dev\stop.cmd
```

Cuenta de administración local: **admin / Admin.Local.2026**. Es una credencial de desarrollo y
solo existe en la base de datos local; no debe reutilizarse en ningún otro sitio.

### WP-CLI, pruebas y validación

```
dev\wp.cmd plugin list
dev\wp.cmd option get siteurl
dev/test.sh
dev/wp.sh plugin check wp-booking --format=json --exclude-directories=bin,dist
```

`dev/wp.cmd` y `dev/wp.sh` son el mismo wrapper para Windows y para shells POSIX: ejecutan
`.tools/php/php.exe` con `.tools/wp-cli.phar` y `--path=wp`. `dev/test.sh` ejecuta PHPUnit con la
configuración de `plugin/tests/phpunit.xml`.

## Estructura de carpetas

```
plugin/wp-booking/          el plugin: es lo que se publica
  wp-booking.php            cabecera, comprobación de requisitos y arranque
  uninstall.php             limpieza al desinstalar
  readme.txt                ficha del plugin para el listado de WordPress
  includes/
    class-wpb-*.php         bootstrap, esquema, ajustes, capacidades, fechas, correo,
                            notificaciones, recordatorios, portal, Stripe, iCal, webhooks
    admin/                  menú, pantallas, listado de reservas, calendario y métricas
    domain/                 servicio de reservas, repositorios y motor de disponibilidad
    rest/                   controladores de wp-booking/v1
    views/                  plantillas de correo y del portal
  assets/                   CSS y JS propios, y FullCalendar vendorizado
  languages/                POT y traducción es_ES (.po y .mo)
  bin/build-zip.sh          empaquetado reproducible
  dist/                     ZIP generado (ignorado por git)
plugin/tests/               suite PHPUnit (no se empaqueta)
dev/                        scripts del entorno local y router
odd/tasks/                  especificación, tareas y bitácora del proyecto
wp/                         WordPress local (ignorado por git)
.tools/                     PHP, WP-CLI y PHPUnit (ignorado por git)
```

Dentro de `includes/` no hay un framework: cada clase tiene una responsabilidad y se carga con el
autoloader propio del plugin.

## Modelo de datos

El plugin crea ocho tablas con el prefijo del sitio (`$wpdb->prefix`, por defecto `wp_`) y el
prefijo propio `wpb_`. Nada se guarda en las tablas del núcleo.

| Tabla | Contenido |
| --- | --- |
| `wpb_services` | Servicios: nombre, descripción, duración, precio en céntimos, márgenes antes y después, capacidad y estado. |
| `wpb_resources` | Recursos: nombre, descripción, correo, zona horaria y estado. |
| `wpb_bookings` | Reservas: recurso, servicio, cliente, inicio y fin, ventana ampliada por los márgenes (`block_start`/`block_end`), estado, estado de pago, importe, token y notas. |
| `wpb_slot_locks` | Hueco ocupado por una reserva. Clave única `(resource_id, start_at)`: es la última defensa contra la doble reserva. |
| `wpb_booking_events` | Historial de cada reserva: evento, autor, mensaje y fecha. |
| `wpb_schedules` | Horario semanal por recurso y día de la semana, con hora de apertura y cierre. |
| `wpb_exceptions` | Excepciones por fecha: cierre completo o ventana propia. Clave única `(resource_id, exception_date)`. |
| `wpb_notifications` | Cola de correos: tipo, destinatario, estado, intentos, fecha programada, fecha de envío y último error. |

Índices principales: `wpb_bookings` tiene `period (resource_id, block_start, block_end)`, `status`,
`customer_email` y `token`; `wpb_slot_locks` tiene la clave única `slot (resource_id, start_at)` y
el índice `booking (booking_id)`; `wpb_notifications` indexa `due (status, scheduled_at)`.

Las tablas se crean y se actualizan con `dbDelta` desde `WPB_Schema`. La versión del esquema se
guarda en la opción `wpb_db_version` (actual: `1.5.0`) y se compara en cada carga, porque
WordPress no dispara los hooks de activación al actualizar un plugin. La migración incluye dos
pasos que `dbDelta` no puede resolver por sí sola: retirar el índice único antiguo de `bookings`
(dejaba bloqueado un hueco cancelado) y rellenar `wpb_slot_locks` para las reservas que ya
existían.

Opciones propias del plugin: `wpb_general_settings` (un único array con todos los ajustes),
`wpb_db_version`, `wpb_rewrite_version`, `wpb_slot_lock_error`, `wpb_webhook_url` y
`wpb_webhook_last_error`. El destino del webhook saliente se guarda en `wpb_webhook_url`; de
momento se define por opción y no tiene campo en la pantalla de Ajustes.

## Pruebas y validación

```
./dev/test.sh
```

Ejecuta la suite completa contra la instalación local real: misma base de datos, mismo plugin
activo. No hay una base de datos de test aparte a propósito, para que lo que se prueba sea el
plugin tal y como queda enganchado en WordPress. Un test concreto se selecciona con
`./dev/test.sh --filter <nombre>`.

Resultado observado: **43 tests, todos correctos** (PHPUnit 11.5.58, PHP 8.4.28). El total de
aserciones depende de la hora del día —la prueba de huecos futuros recorre los que quedan en la
jornada—, así que la cifra oscila; lo que importa es que no falla ninguna.

La suite se reparte en `plugin/tests/` por área: reglas de reserva y máquina de estados
(`test-booking-rules.php`), disponibilidad (`test-availability.php`), fechas y cambio de hora
(`test-datetime.php`), API REST (`test-rest-api.php`) e integraciones —firma de Stripe, token del
portal y escape de iCal— (`test-integrations.php`). Los archivos `test-*.php` contienen traits
porque PHPUnit 11 deriva el nombre de la clase del nombre del archivo; `TestCase.php` los compone
en la clase que PHPUnit descubre.

```
./dev/wp.sh plugin check wp-booking --format=json --exclude-directories=bin,dist
```

Plugin Check analiza el plugin con los criterios de WordPress.org. La salida es una lista JSON por
archivo con una entrada por hallazgo (`line`, `column`, `type`, `code`, `message`). La puerta pasa
cuando ninguna entrada es de tipo `ERROR`. Resultado observado: **0 errores y 169 avisos** en 16
archivos. Los avisos son consultas directas a tablas propias, lectura de datos de formulario
señalada por el analizador y el término restringido del nombre.

```
./plugin/wp-booking/bin/build-zip.sh
```

Genera el ZIP instalable y linta cada archivo que va a incluir. Resultado observado: 68 archivos,
223.700 bytes (219 KiB), con la carpeta `wp-booking/` en la raíz del archivo.

## Reconstruir el entorno desde cero

Los binarios y WordPress no están versionados; se descargan una vez en `.tools/` y `wp/`.

```bash
mkdir -p .tools && cd .tools
curl -fL -o php.zip https://downloads.php.net/~windows/releases/php-8.4.28-nts-Win32-vs17-x64.zip
curl -fL -o wordpress-es_ES.zip https://es.wordpress.org/latest-es_ES.zip
curl -fL -o wp-cli.phar https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
curl -fL -o sqlite.zip https://downloads.wordpress.org/plugin/sqlite-database-integration.zip
```

1. Extraiga `php.zip` en `.tools/php/` y cree `.tools/php/php.ini` a partir del `php.ini`
   de ejemplo de PHP, con las extensiones que necesita WordPress y la CLI (curl, mbstring, gd,
   zip, sqlite3, pdo_sqlite) y `memory_limit` suficiente.
2. Extraiga `wordpress-es_ES.zip` en `wp/`.
3. Extraiga `sqlite.zip` en `wp/wp-content/plugins/`.
4. Copie `wp/wp-content/plugins/sqlite-database-integration/db.copy` a
   `wp/wp-content/db.php`. Es el drop-in que sustituye MySQL por SQLite.
5. Coloque PHPUnit 11 en `.tools/phpunit.phar` (la suite usa la versión 11.5).
6. Enlace el plugin dentro del WordPress local, sin administrador:
   `mklink /J "wp\wp-content\plugins\wp-booking" "plugin\wp-booking"` (cmd de Windows).
7. Instale WordPress y active el plugin:

```
dev\wp.cmd core install --url=http://localhost:8080 --title="WP Booking — Desarrollo local" ^
  --admin_user=admin --admin_password=<contraseña local> --admin_email=<correo local> --locale=es_ES
dev\wp.cmd plugin activate wp-booking
dev\wp.cmd plugin activate plugin-check
```

La contraseña que se elija aquí es la del administrador local. La del entorno actual es la que se
indica más arriba y no debe reutilizarse fuera de este repositorio.

Con el sitio en marcha, `dev\wp.cmd option get siteurl` tiene que devolver
`http://localhost:8080` y `dev\wp.cmd plugin list` debe mostrar `wp-booking` activo.

## Empaquetado

`plugin/wp-booking/bin/build-zip.sh` lee la versión de la cabecera del archivo principal —única
fuente de verdad— y escribe `plugin/wp-booking/dist/wp-booking-<versión>.zip`. El archivo tiene una
sola carpeta de nivel superior, `wp-booking/`, así que se sube tal cual desde
**Plugins › Añadir nuevo › Subir plugin**.

El script linta con `php -l` cada archivo antes de añadirlo y deja fuera `bin/`, `dist/`, `tests/`,
`node_modules/`, la metadata de control de versiones, cualquier ZIP suelto y el source map de
FullCalendar. Necesita PHP en línea de comandos con la extensión `ZipArchive`; no necesita `zip`.
La carpeta `dist/` está ignorada por git, por lo que el ZIP no se publica en el repositorio.

## Traducciones

El dominio de texto es `wp-booking` y las traducciones viven en `languages/`, declarado en la
cabecera `Domain Path`. `load_plugin_textdomain()` se ejecuta en `init`.

- `wp-booking.pot`: plantilla con las 297 cadenas extraídas del código.
- `wp-booking-es_ES.po` y `.mo`: traducción al español con las 297 cadenas traducidas, plurales
  incluidos.

El flujo es el habitual de WP-CLI:

```
./dev/wp.sh i18n make-pot plugin/wp-booking plugin/wp-booking/languages/wp-booking.pot
./dev/wp.sh i18n make-mo plugin/wp-booking/languages/wp-booking-es_ES.po
```

`make-mo` es obligatorio después de tocar el `.po`: WordPress carga el `.mo`, no el `.po`. Las
cabeceras del POT y del `.po` conservan la metadata de la generación anterior (incluido
`Project-Id-Version: WP Booking 1.0.0`); conviene actualizarlas la próxima vez que se regenere el
catálogo.

## Simulador de Stripe (solo local)

El repositorio no incluye Stripe. Para poder ver el flujo de pago sin una cuenta existe un
mu-plugin de demostración que vive únicamente en el WordPress local, ignorado por git:

```
wp/wp-content/mu-plugins/wpb-fake-stripe.php
```

No forma parte del plugin, no se empaqueta y no se publica. Hace tres cosas:

1. Intercepta la llamada del plugin a `api.stripe.com/v1/checkout/sessions` con el filtro
   `pre_http_request` y devuelve una sesión falsa con una URL local.
2. Sirve esa página de checkout simulada, marcada como "simulado en local", con el importe y los
   botones de pago y cancelación.
3. Al pulsar "Pagar", construye un evento `checkout.session.completed` y lo entrega al webhook del
   plugin con la firma HMAC calculada con el secreto configurado en Ajustes. La firma se verifica de
   verdad: el simulador no salta la comprobación.

Para usarlo hay que activar Stripe en Ajustes, dejar el modo en prueba y guardar una clave secreta
y un secreto de webhook de prueba (el plugin solo comprueba que la clave no esté vacía). Para
eliminarlo, borre el archivo: es el único componente de la demostración. Las claves de prueba que
haya guardado en Ajustes siguen almacenadas y conviene borrarlas.

## Decisiones de diseño

**UTC en la base de datos.** Todas las fechas y horas se guardan en UTC (`Y-m-d H:i:s`) y se
convierten a la zona horaria del sitio solo al mostrarlas. Así un cambio de hora o un cliente en
otro país no desplaza una cita. `WPB_Datetime` concentra las conversiones; la zona del sitio es la
de WordPress.

**Intervalos semiabiertos.** Una cita que termina a las 09:45 libera el hueco a las 09:45. El test
de solapamiento es `block_start < nuevo_fin AND block_end > nuevo_inicio`, no una comparación de
identificadores ni de horas de inicio. Los márgenes del servicio (`buffer_before_min` y
`buffer_after_min`) se suman a la ventana bloqueada, de modo que una limpieza de 15 minutos impide
reservar justo después de la cita.

**Doble protección contra la doble reserva.** Ninguna de las dos capas basta sola:

- La comprobación de solapamiento corre **dentro** de una transacción y después de bloquear la fila
  del recurso (`SELECT ... FOR UPDATE` en MySQL; en SQLite el driver abre las transacciones con
  `BEGIN IMMEDIATE` y serializa a los escritores). Sin ese bloqueo, dos peticiones pueden leer
  "libre" antes de que ninguna escriba.
- `wpb_slot_locks` tiene una clave única `(resource_id, start_at)`. Si dos procesos llegan a la vez
  con la misma hora de inicio, la segunda inserción falla en la base de datos.

La clave única vive en su propia tabla y no en `bookings` porque una reserva cancelada debe seguir
existiendo como historial pero dejar de ocupar el hueco: al cancelar se borra el lock, no la
reserva.

**Un único punto de escritura.** Las altas, los cambios de estado de la cita y las
reprogramaciones pasan siempre por `WPB_Booking_Service`, venga la petición del panel, de la API
REST o del portal. Ese servicio valida los datos, comprueba las reglas, aplica la máquina de
estados y escribe el historial. La excepción es el estado de pago: Stripe lo escribe en el
repositorio desde el webhook firmado, con una transición idempotente, porque el cobro no depende
de la agenda.

**El flush de rewrite rules va en `wp_loaded`.** El portal y el feed iCal se registran en `init`.
Si el flush se hiciera en el hook de activación, `init` ya habría pasado en esa petición y el
conjunto de reglas guardado no incluiría las del plugin: las URL del portal y de iCal responderían
404 hasta el siguiente flush. Por eso la activación solo borra el marcador `wpb_rewrite_version` y
el plugin hace un flush suave (`flush_rewrite_rules( false )`) en `wp_loaded`, una sola vez por
versión.

**Cola de notificaciones en lugar de `wp-cron` directo.** `wp_mail()` devuelve "entregado a PHP", no
"entregado". Cada aviso se guarda como fila en `wpb_notifications` con estado, intentos y fecha
programada; los fallos se ven en el historial de la reserva y se reintentan hasta tres veces con
espera creciente.

**Token del portal sin cuentas.** Cada reserva recibe un token de 20 bytes aleatorios
(`bin2hex( random_bytes( 20 ) )`, 40 caracteres hexadecimales). La URL solo permite operar sobre
esa reserva. El token no caduca: es una decisión de simplicidad con una consecuencia conocida —si
el enlace se filtra, hay que cancelar la reserva.

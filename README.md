# WP Booking

**Gestión de citas y reservas para negocios, dentro de WordPress.**

WP Booking reúne en un solo lugar los servicios que ofrece un negocio, los recursos que los
prestan —profesionales, salas o equipos— y las citas del negocio. La agenda conoce la
disponibilidad real de cada recurso: no permite que dos citas ocupen la misma hora, envía los
avisos sin intervención manual y da al cliente un enlace para gestionar su propia cita. Todo
queda en la base de datos del sitio, sin depender de una plataforma externa.

## Qué resuelve

- **Evita las reservas duplicadas.** Antes de guardar una cita se comprueba la disponibilidad del
  recurso y se rechaza cualquier solapamiento, incluso cuando dos peticiones llegan a la vez.
- **Sustituye la agenda dispersa.** Servicios, profesionales y horarios de apertura viven en un
  único calendario, con excepciones, festivos y márgenes entre citas.
- **Reduce el trabajo manual de avisos.** Confirmaciones, cancelaciones y recordatorios se encolan
  y se envían solos, con el estado de cada envío a la vista.
- **Devuelve el control al cliente.** Cada reserva tiene un enlace privado para consultarla,
  reprogramarla, cancelarla o pagarla sin llamar por teléfono.

## Funciones

**Agenda y disponibilidad**
- Horario semanal por recurso, con excepciones por fecha y festivos.
- Duración variable por servicio y márgenes configurables antes y después de la cita.
- Cálculo de huecos libres a partir de la duración real del servicio.
- Calendario de semana, día y mes; las horas se guardan en UTC y se muestran en la zona horaria
  del sitio.

**Reservas y estados**
- Alta, edición y borrado desde el panel, con búsqueda y filtro por estado.
- Flujo pendiente → confirmada → completada, con cancelada y no presentado como estados finales.
- Historial de cada cambio, con el autor y la fecha.
- Rechazo de solapamientos, también en peticiones simultáneas.

**Avisos automáticos**
- Correos al negocio y al cliente al crear, confirmar, cancelar y reprogramar una cita.
- Recordatorio configurable en horas antes de la cita (24 por defecto).
- Cola con estado visible y hasta tres intentos por mensaje.

**Portal del cliente y cobros**
- Página privada por token, sin cuenta: consultar, reprogramar o cancelar la propia cita.
- Cobro opcional con Stripe Checkout por el importe del servicio.
- Acceso "Pagar ahora" en el portal y "Cobrar" en el detalle de la reserva.
- El pago solo se confirma con el webhook firmado de Stripe.

**Integraciones y datos**
- API REST `wp-booking/v1` para servicios, recursos, disponibilidad, calendario y reservas.
- Feed iCal de solo lectura por recurso, con URL firmada, para Outlook, Google Calendar o Apple
  Calendar.
- Webhook saliente en los eventos de la reserva: creación, cambio de estado, reprogramación y
  borrado.
- Métricas de ocupación, ingresos, no presentados y cancelaciones por periodo.
- Ocho tablas propias creadas y actualizadas con `dbDelta`; no se escribe en las tablas del núcleo.

## Capturas

![Panel de WP Booking](docs/capturas/01-panel.png)

*Panel: reservas, ingresos, tasa de no presentados y ocupación del periodo seleccionado.*

![Lista de reservas](docs/capturas/02-reservas.png)

*Reservas: búsqueda, filtro por estado y formulario de alta desde el panel.*

![Detalle de una reserva](docs/capturas/03-detalle.png)

*Detalle de la reserva: estado, importe, acciones e historial de cambios.*

![Calendario semanal](docs/capturas/04-calendario.png)

*Calendario semanal por recurso, con las vistas de semana, día y mes.*

![Servicios](docs/capturas/05-servicios.png)

*Servicios: duración, precio, márgenes antes y después de la cita y capacidad.*

![Recursos](docs/capturas/06-recursos.png)

*Recursos: alta de un profesional, una sala o un equipo, con su zona horaria y su estado.*

![Ajustes](docs/capturas/07-ajustes.png)

*Ajustes: datos del negocio, avisos automáticos, recordatorios y claves de Stripe.*

![Portal del cliente](docs/capturas/08-portal.png)

*Portal del cliente: datos de la cita, pago, reprogramación y cancelación desde un enlace por token.*

![Pago con tarjeta](docs/capturas/09-checkout.png)

*Pago con tarjeta: pasarela de prueba simulada en local; en producción la sesión la abre Stripe.*

![Portal después del pago](docs/capturas/10-portal-pagado.png)

*Portal después del pago: la reserva queda confirmada y el botón de pago desaparece.*

## Presentación en PDF

La presentación visual del plugin, con el recorrido por las pantallas, está en
[docs/WP-Booking-presentacion.pdf](docs/WP-Booking-presentacion.pdf).

## Cómo se instala

El plugin se instala como un único ZIP que contiene todo lo necesario: no hay paso de compilación,
ni dependencias que instalar, ni servicio externo que contratar.

El paquete se genera en `plugin/wp-booking/dist/wp-booking-1.1.0.zip` con:

```bash
./plugin/wp-booking/bin/build-zip.sh
```

El script solo necesita PHP en la línea de comandos. Lee la versión de la cabecera del plugin,
comprueba la sintaxis de cada archivo que va a empaquetar y escribe un ZIP con una única carpeta
`wp-booking/` en la raíz, listo para subir tal cual. El ZIP no se versiona en el repositorio.

1. En el panel de WordPress, vaya a **Plugins › Añadir nuevo › Subir plugin**.
2. Seleccione el ZIP y pulse **Instalar ahora**.
3. Active el plugin y abra **WP Booking** en el menú lateral. El orden natural es crear primero
   los recursos y los servicios, y después las citas.

Requisitos: PHP 7.4 o superior y WordPress 6.5 o superior. No se necesita Composer, ni Node, ni una
compilación de assets.

## Seguridad y datos

**Datos.** El plugin crea ocho tablas propias con el prefijo del sitio (`{prefijo}_wpb_*`) y no
escribe en las tablas del núcleo. Los datos personales de cada reserva —nombre, correo y
teléfono— permanecen en la base de datos del sitio. No se envía información a terceros salvo que
se activen los cobros con Stripe o se configure un webhook saliente; ambas cosas están desactivadas
por defecto.

**Permisos.** Las pantallas y las acciones se comprueban por capacidad, no por rol:
`manage_wpb_bookings` para gestionar citas, servicios y recursos, y `manage_options` para los
ajustes. La capacidad se concede a los administradores al activar el plugin y se retira al
desinstalarlo.

**Consultas.** El acceso a la base de datos usa `$wpdb->prepare` y listas de columnas cerradas; no
se interpola entrada del usuario en SQL.

**Portal.** No hay cuentas de cliente: cada reserva recibe un token aleatorio de 40 caracteres
hexadecimales, y el enlace de gestión solo permite ver y modificar esa reserva. El token no
caduca; si un enlace se filtra, la forma de anularlo es cancelar la reserva.

**Calendario iCal.** El feed de un recurso se sirve en una URL firmada con una clave derivada del
secreto del sitio, así que no se puede adivinar enumerando identificadores. Publica el servicio y
la hora de cada cita, nunca el nombre ni los datos de contacto del cliente.

**HTTPS.** El portal y el panel manejan datos personales: el sitio debe servirse por HTTPS.

## Estado del proyecto

Versión 1.1.0. El producto se mantiene estable en el entorno local y pasa sus propias puertas de
calidad.

**Verificado en este repositorio**
- 43 pruebas automatizadas sobre las reglas de reserva, la máquina de estados, la
  disponibilidad, las zonas horarias, la API REST, la firma del webhook de Stripe y el token del
  portal.
- Plugin Check: 0 errores y 169 avisos de análisis estático (consultas directas a tablas propias,
  lectura de datos de formulario y el término restringido del nombre).
- Traducción al español (es_ES) con las 297 cadenas del catálogo.

**Límites conocidos**
- La entrega de correo depende de `wp_mail` y del SMTP del servidor. El plugin encola y reintenta
  los envíos, pero no incluye un servidor de correo.
- Stripe necesita las claves de la cuenta del negocio. El flujo de pago está probado contra una
  pasarela simulada en local, no contra Stripe en producción.
- La verificación se ha hecho sobre SQLite, la base de datos del entorno local. La ruta de
  producción es MySQL o MariaDB y no se ejercita en este repositorio.
- El enlace del portal no caduca: si una reserva se comparte por error, la forma de anularlo es
  cancelar la cita (el portal deja de mostrarla).
- El nombre "WP Booking" no es aceptable para WordPress.org, porque el prefijo "WP" está
  reservado. El plugin está pensado para uso privado o corporativo.
- No hay formulario público de reserva en esta versión: las citas se crean desde el panel o a
  través de la API REST, y el cliente gestiona la suya desde el portal.

En conjunto, el producto es apto para uso interno y despliegues controlados. Antes de una puesta
en producción abierta al público conviene resolver los límites anteriores y repetir la validación
sobre MySQL o MariaDB.

## Documentación técnica

La documentación para quien mantiene el plugin —entorno local, estructura de carpetas, tablas,
pruebas, empaquetado, traducciones y decisiones de diseño— está en
[docs/DESARROLLO.md](docs/DESARROLLO.md).

## Licencia

Distribuido bajo la licencia GPL-2.0-or-later. Los términos y el enlace al texto canónico están
en [LICENSE](LICENSE).

FullCalendar, incluido en `assets/vendor/fullcalendar`, se distribuye con licencia MIT y su propio
`LICENSE.md` junto al paquete.

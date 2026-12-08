# Por qué está hecho así

Documento de apoyo para la demostración. Cada apartado es una pregunta que una empresa suele hacer
al ver el plugin, con la razón primero y el coste de haberlo hecho al revés después. Las primeras
frases se pueden decir tal cual en una reunión; la última de cada apartado está pensada para quien
conoce el stack. Todas las afirmaciones se pueden comprobar en el código de `plugin/wp-booking/` y
en la documentación del repositorio.

## 1. ¿Para qué Stripe y no cobrar en el local?

Porque el importe del servicio se cobra en la página de Stripe y la tarjeta no llega nunca al sitio:
el plugin solo guarda el estado del pago, nunca el número de la tarjeta. Si se cobrara solo en el
local, la cita perdida no le costaría nada al cliente y el no-show seguiría siendo gratis, que es
justo lo que un pago anticipado intenta evitar. Si se guardaran las tarjetas aquí, el negocio
tendría la custodia de esos datos y las obligaciones que trae; y si la confirmación dependiera de
que alguien mire el panel, una reserva pagada un domingo seguiría pendiente el lunes. Técnicamente:
se abre una sesión de Checkout con `wp_remote_post` y se redirige al cliente, y el cobro se confirma
únicamente desde el webhook firmado, con transición idempotente. Matiz importante: el importe
cobrado es el precio completo del servicio; el plugin no calcula señales ni pagos parciales.

## 2. ¿Por qué una cola de correo y no wp_mail directo?

Porque `wp_mail()` devuelve "entregado a PHP", no "entregado": contesta que sí en cuanto WordPress
pasa el mensaje al transporte, y el fallo real (SMTP caído, puerto cerrado, correo que acaba en
spam) aparece después y sin testigo. Si el envío ocurriera dentro de la petición que guarda la cita,
un servidor de correo lento haría dudar si la reserva existe, y el reintento acabaría repitiendo el
aviso o chocando con el hueco que la propia reserva ya ocupa. Con cola, cada aviso es una fila con
estado, intentos y último error, se reintenta hasta tres veces con espera creciente, el recordatorio
es otra fila con fecha futura y el historial de la reserva deja escrito si el correo salió o falló.
Técnicamente: tabla `wpb_notifications` con índice `due (status, scheduled_at)`, procesada cada
cinco minutos en lotes de 20, con un primer intento inmediato después de escribir la reserva.

## 3. ¿Por qué tablas propias y no entradas de WordPress (CPT)?

Porque la pregunta que hace la agenda no es "¿qué entradas hay?" sino "¿qué citas se solapan con
esta franja en este recurso?", y eso es una consulta por rango, no una lista de entradas. Con
entradas habría que guardar el inicio y el fin en `postmeta` y cada comprobación sería un join
contra una tabla de metadatos genérica; con tablas propias es un índice. Y hay una regla que la base
de datos solo puede imponer cuando el hueco es una columna: la clave única `(resource_id,
start_at)`. Técnicamente: ocho tablas con el prefijo del sitio, creadas y migradas con `dbDelta`,
con `period (resource_id, block_start, block_end)` para el solapamiento, y sin una sola cita guardada
en las tablas del núcleo.

## 4. ¿Qué pasa si dos clientes reservan a la misma vez?

Porque el solapamiento se comprueba dentro de una transacción y después de bloquear la fila del
recurso: la segunda petición espera, entra cuando la primera ha terminado y ve su reserva, así que
se rechaza con un conflicto en vez de escribir una cita encima de otra. Si la comprobación corriera
antes de la transacción, las dos leerían "libre" antes de que ninguna escribiera; es el fallo que
apareció en este proyecto y el que la clave única no tapa cuando las horas no son idénticas. La
clave única `(resource_id, start_at)` queda como última defensa: si dos peticiones llegan al mismo
instante exacto, la segunda inserción falla en la base de datos y el cliente lee que el hueco se
acaba de ocupar, no un error de SQL. Técnicamente: `START TRANSACTION` y `SELECT ... FOR UPDATE`
sobre la fila del recurso en MySQL; en SQLite ese bloqueo se omite porque el motor ya serializa a
los escritores.

## 5. ¿Por qué una API REST si ya hay panel?

Porque el panel es una forma de entrar, no la única: la misma lógica sirve para una web que no use
el tema del sitio, una aplicación móvil o el CRM que ya tenga el negocio. Si cada integración
escribiera en las tablas por su cuenta, las reglas (horario, solape, estados) vivirían en tres
sitios y bastaría una para saltarse la agenda. Con la API, toda escritura pasa por el mismo
servicio, así que una cita creada desde fuera se valida igual que una creada en el panel.
Técnicamente: espacio de nombres `wp-booking/v1` con cinco controladores, `permission_callback`,
argumentos validados, paginación y los códigos 400/401/404/409 que decide el dominio; lectura
pública de servicios, recursos y disponibilidad, escritura solo con credenciales.

## 6. ¿Por qué el portal no pide cuenta?

Porque el cliente que reserva una vez no va a crear una cuenta para cancelar una cita, y cada paso
extra pierde reservas. Si hubiera cuenta, habría contraseñas, recuperaciones y soporte para gente
que entra dos veces al año, y ese soporte lo pagaría el negocio. En su lugar, cada reserva tiene un
token aleatorio de 160 bits y el enlace solo permite operar sobre esa reserva: no hay nada que
adivinar ni que enumerar. Técnicamente: `bin2hex(random_bytes(20))`, 40 caracteres hexadecimales en
una columna con índice, y la URL `/wpb-portal/<token>/` carga una sola reserva.

## 7. ¿Por qué iCal además de la app?

Porque el profesional ya vive en su calendario (Google Calendar, Outlook o el del móvil) y no va a
abrir WordPress para ver su día. Sin el feed, alguien tendría que copiar las citas a mano o el
profesional consultaría dos agendas, y dos agendas acaban siempre en una cita perdida. Suscribirse
no pide instalar nada ni crear cuentas: el profesional pega una URL en su calendario y deja de mirar
el panel. Técnicamente: `/wpb-ical/<recurso>/?key=<firma>` devuelve `text/calendar`, solo lectura,
con una ventana fija de 30 días atrás y 180 adelante; publica el servicio y la hora, nunca el nombre
ni el contacto del cliente, y la URL se obtiene con `feed_url()` porque el panel todavía no ofrece un
botón para copiarla.

## 8. ¿Por qué se guarda en UTC?

Porque la base de datos no tiene que saber en qué huso horario estaba el negocio el día que se creó
la cita: UTC es el único valor que no cambia. Si se guardara la hora local, el cambio de horario de
marzo y octubre desplazaría una hora las citas ya guardadas, y los informes de dos sedes en husos
distintos no se podrían sumar. La hora local se reconstruye solo al mostrarla, en la zona del sitio.
Técnicamente: columnas `datetime` en UTC (`Y-m-d H:i:s`), todas las conversiones en `WPB_Datetime`,
y los márgenes y el solapamiento se comparan siempre en UTC.

## 9. ¿Por qué SQLite en local y MySQL en producción?

Porque la demostración tiene que arrancar en un portátil sin instalar nada: ni MySQL ni derechos de
administrador, y WordPress corre con el drop-in oficial de SQLite. La alternativa era pedir una
instalación antes de enseñar la primera pantalla, que es donde se pierde media demostración. El
código es el mismo salvo una instrucción de bloqueo que solo existe en MySQL. Técnicamente: todo el
acceso pasa por `$wpdb` y por `START TRANSACTION`/`COMMIT`/`ROLLBACK`, y el drop-in emula MySQL, así
que la introspección del esquema usa `DESCRIBE` y `SHOW INDEX`, no `PRAGMA`.

## 10. ¿Qué pasa si el negocio crece a varias sedes?

Porque una sede ya es un recurso: cada profesional, sala o equipo tiene su horario, sus excepciones
y su calendario, y las citas se reparten entre ellos sin tocar código. Si mañana hay dos locales, se
crean dos recursos (uno por sede) y cada uno lleva su agenda; lo que no existe es una entidad "sede"
que agrupe recursos, ni un informe consolidado por local. El límite es de modelo, no de tamaño: las
métricas son por recurso, la moneda es una sola para todo el sitio y la zona horaria del recurso se
guarda pero las conversiones usan la del sitio, así que una sede en otro huso hoy no se resuelve
sola. Técnicamente: `resources` no tiene columna de sede; agrupar sedes exige una tabla nueva o una
convención de nombres, y eso es trabajo de otra versión.

## 11. ¿Qué NO haría con este plugin todavía?

- **Cobrar de verdad sin SMTP propio.** La entrega depende de `wp_mail()` y del servidor. El plugin
  encola y reintenta, pero no trae servidor de correo: sin un SMTP acreditado los avisos pueden
  acabar en spam o no salir, y el negocio se entera tarde.
- **Poner claves reales de Stripe sin recorrer antes el flujo completo.** El pago está probado
  contra una pasarela simulada en local, no contra Stripe en producción.
- **Ponerlo en producción sobre MySQL sin repetir la validación.** La verificación se ha hecho
  sobre SQLite. La ruta de MySQL está escrita, no ejercitada.
- **Publicarlo en WordPress.org.** "WP" está reservado como prefijo y el nombre no pasaría la
  revisión. Es un plugin para uso privado o corporativo.
- **Confiar en el enlace del portal como secreto permanente.** El token no caduca: si se filtra, la
  forma de anularlo es cancelar la reserva.
- **Compartir el enlace iCal como si fuera una página pública.** La URL lleva una firma que no se
  puede adivinar, pero quien la tenga ve las horas y el servicio de esa agenda, y hoy no se puede
  revocar sin cambiar la sal de autenticación del sitio.
- **Abrir la reserva al público sin formulario.** En esta versión no hay formulario público: las
  citas se crean desde el panel o por la API, así que un cliente no puede reservar solo.

## 12. ¿Cuánto trabajo es mantenerlo?

Porque el mantenimiento es pequeño y acotado: ocho tablas propias, ninguna cita fuera de ellas y un
esquema con versión que se comprueba en cada carga, no solo al activar. Las migraciones son
versionadas: `dbDelta` crea y ajusta, y dos pasos explícitos cubren lo que no sabe hacer (retirar el
índice antiguo de reservas y rellenar la tabla de huecos), con la versión marcada solo si el relleno
funcionó. La red de seguridad son 43 pruebas automatizadas y el validador oficial con 0 errores; sus
169 avisos son consultas directas a tablas propias, lecturas de formulario que el analizador no
puede seguir y el término reservado del nombre. Técnicamente: cada cambio de esquema exige subir
`WPB_Schema::VERSION` y añadir su migración; el resto es PHP clásico, sin dependencias que
actualizar.

## Cómo lo demuestro en 5 minutos

1. **Crear un servicio.** WP Booking › Servicios: nombre, duración (por ejemplo 45 minutos), precio y
   márgenes antes y después. Ese precio es el que se cobrará si se activa Stripe.
2. **Crear un recurso.** WP Booking › Recursos: el profesional, la sala o el equipo. Al crearlo
   recibe de serie un horario de lunes a viernes de 09:00 a 18:00, así que ya se puede reservar.
3. **Reservar.** WP Booking › Reservas, alta con cliente, servicio, recurso y una hora futura dentro
   del horario. El panel contesta con el número de reserva creada.
4. **Intentar el solape.** La misma hora y el mismo recurso otra vez: el alta se rechaza con un
   conflicto y el mensaje nombra la reserva que ocupa el hueco. No se ha escrito nada.
5. **Abrir el portal.** El enlace va en el correo de confirmación; también se puede componer
   `/wpb-portal/<token>/` con el token de la reserva. Ahí se ven los datos y se puede reprogramar o
   cancelar.
6. **Pagar.** Con Stripe activado en Ajustes y en modo prueba, el portal muestra "Pagar ahora" y
   lleva a la pasarela; en local responde el simulador del repositorio, que firma el webhook de
   verdad.
7. **Ver la confirmación.** Al volver, el portal avisa de que el pago se ha recibido, la reserva
   queda confirmada, el botón de pago desaparece y el historial anota el evento de pago.

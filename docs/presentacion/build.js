const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../..');
const capDir = path.join(root, 'docs/capturas');

const b64 = (name) => 'data:image/png;base64,' + fs.readFileSync(path.join(capDir, name)).toString('base64');

const css = `
@page { size: A4; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body { font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1d2327;
	-webkit-print-color-adjust: exact; print-color-adjust: exact; }
.page { width: 210mm; height: 297mm; padding: 16mm 18mm; page-break-after: always;
	position: relative; display: flex; flex-direction: column; overflow: hidden; }
.page:last-child { page-break-after: auto; }
.brand { font-size: 10pt; letter-spacing: .14em; text-transform: uppercase; color: #2271b1; font-weight: 700; }
.rule { height: 3px; width: 46px; background: #2271b1; margin: 10px 0 0; }
h1 { font-size: 40pt; line-height: 1.05; margin: 0 0 12px; letter-spacing: -.02em; }
h2 { font-size: 22pt; line-height: 1.15; margin: 0 0 6px; letter-spacing: -.01em; }
h3 { font-size: 12.5pt; margin: 0 0 4px; }
p { font-size: 11pt; line-height: 1.55; margin: 0 0 10px; color: #3c434a; }
.lead { font-size: 14pt; line-height: 1.5; color: #1d2327; }
.muted { color: #697386; font-size: 9.5pt; line-height: 1.55; }
.kicker { font-size: 9pt; text-transform: uppercase; letter-spacing: .12em; color: #697386; font-weight: 700; margin-bottom: 14px; }
.shot { flex: 1; display: flex; align-items: center; justify-content: center; margin: 14px 0 12px; min-height: 0; }
.shot img { max-width: 100%; max-height: 100%; object-fit: contain; border: 1px solid #dcdcde; border-radius: 6px; box-shadow: 0 2px 10px rgba(16,24,40,.08); }
.caption { font-size: 10.5pt; line-height: 1.5; color: #3c434a; border-left: 3px solid #2271b1; padding-left: 12px; }
.footer { position: absolute; left: 18mm; right: 18mm; bottom: 9mm; display: flex; justify-content: space-between; font-size: 8.5pt; color: #8c8f94; }
.step { display: flex; gap: 14px; padding: 11px 0; border-bottom: 1px solid #eef1f4; }
.step:last-child { border-bottom: 0; }
.num { flex: 0 0 30px; height: 30px; border-radius: 50%; background: #2271b1; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 11pt; }
.step h3 { margin-bottom: 2px; font-size: 12pt; }
.step p { margin: 0; font-size: 10pt; }
.cols { display: flex; gap: 24px; }
.col { flex: 1; }
.big { font-size: 26pt; font-weight: 700; color: #2271b1; letter-spacing: -.02em; }
.card { border: 1px solid #dcdcde; border-radius: 8px; padding: 14px 16px; }
.tag { display: inline-block; font-size: 9pt; border: 1px solid #c3c4c7; border-radius: 999px; padding: 5px 11px; color: #3c434a; margin: 0 8px 8px 0; }
.note { background: #f6f8fa; border: 1px solid #e3e8ee; border-radius: 8px; padding: 13px 15px; font-size: 9.5pt; color: #3c434a; line-height: 1.55; }
`;

const page = (inner, foot) =>
	'<section class="page">' + inner + (foot ? '<div class="footer"><span>WP Booking 1.1.0</span><span>' + foot + '</span></div>' : '') + '</section>';

const screens = [
	['01-panel.png', 'Panel', 'Métricas del periodo: citas, ingresos, tasa de ausencias y ocupación real, calculada desde el horario de apertura de cada recurso.'],
	['02-reservas.png', 'Reservas', 'Listado con búsqueda, filtro por estado y acciones por fila. Cada cambio queda registrado con su autor y su hora.'],
	['03-detalle.png', 'Detalle de una reserva', 'Datos del cliente, importe e historial completo: creación, avisos enviados, cambios de estado y cobro.'],
	['04-calendario.png', 'Calendario', 'Vista semanal de las citas sobre los huecos reales de cada recurso, con filtro por profesional o sala.'],
	['05-servicios.png', 'Servicios', 'Qué vende el negocio: duración, precio y el margen de limpieza o desplazamiento que bloquea la agenda.'],
	['06-recursos.png', 'Recursos', 'Quién presta el servicio: personas o salas, cada una con su horario semanal y sus excepciones por festivo.'],
	['07-ajustes.png', 'Ajustes', 'Datos del negocio, avisos automáticos y cobro con Stripe. Las claves sólo se sobrescriben si se escriben de nuevo.'],
	['08-portal.png', 'Portal del cliente', 'Enlace privado por reserva, sin crear cuenta: el cliente consulta su cita, la mueve, la cancela o paga.'],
	['09-checkout.png', 'Pago', 'Pasarela de pago. La confirmación llega por webhook firmado y es idempotente: reenviar el aviso no duplica el cobro.'],
	['10-portal-pagado.png', 'Reserva confirmada', 'Tras el pago la reserva queda pagada y confirmada, y el cliente ve el estado en el mismo enlace.'],
];

const parts = [];

parts.push(page(
	'<div class="brand">WP Booking</div><div class="rule"></div>' +
	'<div style="flex:1;display:flex;flex-direction:column;justify-content:center;">' +
	'<h1>Gestión de citas<br/>dentro de WordPress</h1>' +
	'<p class="lead" style="max-width:135mm;">Los servicios que vende el negocio, las personas o salas que los prestan y las citas de cada día, en un solo calendario que no permite dos reservas a la misma hora.</p>' +
	'<div style="margin-top:24px;">' +
	'<span class="tag">Versión 1.1.0</span><span class="tag">PHP 7.4+</span><span class="tag">WordPress 6.5+</span><span class="tag">Español incluido</span><span class="tag">43 pruebas automatizadas</span>' +
	'</div></div><p class="muted">Documentación visual del plugin.</p>'
));

parts.push(page(
	'<div class="kicker">El problema</div><h2>Tres formas de perder una cita</h2>' +
	'<div class="cols" style="margin-top:18px;">' +
	'<div class="col card"><h3>Doble reserva</h3><p class="muted">Dos clientes en el mismo hueco porque el sistema comprueba «¿está libre?» y escribe «reservado» en dos pasos separados.</p></div>' +
	'<div class="col card"><h3>Avisos a mano</h3><p class="muted">Alguien tiene que llamar o escribir a cada cliente para confirmar y para recordar la cita.</p></div>' +
	'<div class="col card"><h3>La agenda en un cuaderno</h3><p class="muted">La disponibilidad real vive en la cabeza de una persona, no en un sistema que se pueda consultar.</p></div>' +
	'</div><div style="margin-top:28px;"><div class="kicker">La respuesta</div>' +
	'<p class="lead">Un calendario que conoce el horario real de cada recurso, rechaza el solapamiento antes de guardar y avisa por correo sin que nadie lo pida.</p></div>',
	'El problema'
));

parts.push(page(
	'<div class="kicker">Cómo funciona</div><h2>El recorrido de una reserva</h2>' +
	'<div class="step"><div class="num">1</div><div><h3>Llega la petición</h3><p>Desde el panel, desde el portal del cliente o desde la API REST. Las tres entradas aplican las mismas reglas.</p></div></div>' +
	'<div class="step"><div class="num">2</div><div><h3>Se valida y se calcula el hueco</h3><p>Duración del servicio más el margen de limpieza. Las horas se guardan en UTC y se muestran en la zona horaria del negocio.</p></div></div>' +
	'<div class="step"><div class="num">3</div><div><h3>Se abre una transacción</h3><p>Se bloquea el recurso, se comprueba que no haya solapamiento y, sólo entonces, se escribe. Si algo falla, no queda rastro.</p></div></div>' +
	'<div class="step"><div class="num">4</div><div><h3>Se avisa</h3><p>El correo al cliente y al negocio entra en una cola con reintentos. El cobro y los webhooks salen del mismo evento.</p></div></div>' +
	'<div class="note" style="margin-top:22px;">La comprobación y la escritura ocurren en la misma unidad atómica. Ésa es la diferencia entre una demo y un producto: con dos peticiones simultáneas, la segunda espera y ve la primera.</div>',
	'Cómo funciona'
));

screens.forEach((s, i) => {
	parts.push(page(
		'<div class="kicker">Pantalla ' + (i + 1) + ' de 10</div><h2>' + s[1] + '</h2>' +
		'<div class="shot"><img src="' + b64(s[0]) + '" alt="' + s[1] + '" /></div>' +
		'<div class="caption">' + s[2] + '</div>',
		(i + 1) + ' / 10'
	));
});

parts.push(page(
	'<div class="kicker">Calidad</div><h2>Lo que está comprobado</h2>' +
	'<div class="cols" style="margin-top:16px;">' +
	'<div class="col"><div class="big">43</div><p class="muted">pruebas automatizadas sobre las reglas del negocio: solapamientos, márgenes, horarios, zona horaria, permisos y firma de pagos.</p></div>' +
	'<div class="col"><div class="big">0</div><p class="muted">errores en el validador oficial de plugins de WordPress.</p></div></div>' +
	'<div class="cols" style="margin-top:4px;">' +
	'<div class="col"><div class="big">8</div><p class="muted">tablas propias con migraciones versionadas.</p></div>' +
	'<div class="col"><div class="big">13</div><p class="muted">rutas de API con permisos por ruta.</p></div></div>' +
	'<div class="note" style="margin-top:24px;"><strong>Lo que aún depende del servidor:</strong> el envío real de correo necesita SMTP configurado, el cobro necesita las claves de Stripe del negocio, y la instalación se ha verificado en local sobre SQLite; MySQL es la ruta de producción.</div>',
	'Calidad'
));

parts.push(page(
	'<div class="brand">WP Booking</div><div class="rule"></div>' +
	'<div style="flex:1;display:flex;flex-direction:column;justify-content:center;">' +
	'<h2 style="margin-top:20px;">Un plugin, un ZIP, cualquier WordPress</h2>' +
	'<p class="lead">Se instala como cualquier plugin: Plugins → Añadir nuevo → Subir plugin. No requiere compilar, ni servicios externos, ni una plataforma adicional.</p>' +
	'<p class="muted" style="margin-top:20px;">Código y documentación: github.com/adrigm06/WP-Booking</p></div>'
));

const html = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8" />' +
	'<title>WP Booking - Presentación</title><style>' + css + '</style></head><body>' +
	parts.join('\n') + '</body></html>';

fs.writeFileSync(path.join(root, 'docs/presentacion/presentacion.html'), html);
console.log('HTML:', (Buffer.byteLength(html) / 1048576).toFixed(2), 'MB · páginas:', parts.length);

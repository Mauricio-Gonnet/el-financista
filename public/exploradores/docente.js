// Planilla y controles del docente.
'use strict';

let codigo = (new URLSearchParams(location.search).get('g') || '').toUpperCase().replace(/[^A-Z]/g, '');
let claseElegida = Number(new URLSearchParams(location.search).get('clase')) || null; // viene de la página de grupos
let P = null, seguimiento = null, comentar = null, rondaVista = 0;

const conSesion = (fn) => async () => {
  try { return await fn(); } catch (e) { if (e.sesion) { entrar(); return null; } throw e; }
};

function entrar() {
  seguimiento?.parar();
  P = null;
  pedirClave(() => (codigo ? abrir(codigo) : inicio()));
}

// ---------------------------------------------------------------- inicio
const FASES = { espera: 'Esperando equipos', tirar: 'En juego', responder: 'En juego', resultados: 'En juego', fin: 'Terminada' };

const inicio = conSesion(async () => {
  seguimiento?.parar();
  P = null;
  codigo = '';
  history.replaceState(null, '', 'docente.html');
  const { partidas, clases, video } = await api('listar');
  const conGrupos = clases.filter((c) => c.grupos);
  const propuesta = conGrupos.find((c) => c.id === claseElegida)?.id ?? conGrupos[0]?.id ?? 0;
  const propio = video?.startsWith('subidas/');
  const sel = (n, t, ops, def) => `<label>${t}<select name="${n}">${ops.map(([v, x]) => `<option value="${v}" ${v === def ? 'selected' : ''}>${x}</option>`).join('')}</select></label>`;
  app.innerHTML = `<header class="barra"><h1>Exploradores del Sistema Solar</h1>${manual('', 'Manual para estudiantes')}<button id="salir">Salir</button></header>${menu('docente.html')}<div class="cuerpo"><div class="columnas">
    <form class="panel" id="crear"><h2>Partida nueva</h2>${sel('clase', 'Clase', [...conGrupos.map((c) => [c.id, `${esc(c.nombre)} (${c.grupos} ${c.grupos === 1 ? 'grupo' : 'grupos'})`]), [0, 'Sin clase: cada equipo escribe sus nombres']], propuesta)}<div class="tres">${sel('dados', 'Dados', [[2, '2 dados'], [1, '1 dado']], 2)}${sel('vueltas', 'Vueltas al Sol', [5, 4, 3, 2, 1].map((n) => [n, n]), 5)}${sel('segundos', 'Segundos por pregunta', [30, 45, 60, 90].map((n) => [n, n]), 45)}</div>
      <p class="gris" id="conclase"></p><p class="gris" id="estima"></p><button class="sol grande">Crear partida</button></form>
    <div class="panel"><h2>Grupos y calificaciones</h2><p>Cargá los estudiantes de cada grupo, calificá las presentaciones y mirá las notas finales.</p><button id="clases">Abrir grupos y notas</button></div>
    <div class="panel"><h2>Video de introducción</h2>${video ? `<video src="${esc(video)}" controls preload="metadata" style="width:100%;border-radius:8px;background:#000"></video>` : '<p>Todavía no hay un video. Mientras tanto, el proyector muestra la portada con el código para entrar.</p>'}
      <input type="file" id="archivo" accept="video/mp4,video/webm,.mp4,.webm" hidden><progress id="avance" max="1" value="0" hidden></progress><div class="fila"><button id="subir">${video ? 'Cambiar el video' : 'Subir un video'}</button>${propio ? '<button class="vacio" id="quitar">Quitar</button>' : ''}</div><p class="gris">${propio ? 'Si lo quitás, vuelve el video que trae el juego. ' : 'Este video viene con el juego. '}MP4 o WebM, hasta 500 MB.</p></div>
    <div class="panel"><h2>Preguntas y respuestas</h2><p>Todas las preguntas del juego, por categoría, con las opciones y la respuesta correcta.</p><button id="preguntas">Descargar el PDF</button><p class="gris">Los estudiantes no lo ven: solo se descarga con tu usuario y contraseña.</p></div>
    <div class="panel"><h2>Partidas</h2>${partidas.length ? `<ul class="partidas">${partidas.map((p) => `<li><span><b>${p.codigo}</b> ${FASES[p.fase]}${p.clase ? `, ${esc(p.clase)}` : ''}<br><small class="gris">${p.equipos} ${p.equipos === 1 ? 'equipo' : 'equipos'}, ${p.ronda} rondas, ${p.creada.slice(8, 10)}/${p.creada.slice(5, 7)} ${p.creada.slice(11, 16)}</small></span><button data-abrir="${p.codigo}">Abrir</button><button class="vacio" data-borrar="${p.codigo}">Borrar</button></li>`).join('')}</ul>` : '<p class="gris">Todavía no hay partidas.</p>'}<p class="gris">Al borrar una partida se borran también los nombres que tiene. Los grupos y las notas de la clase no se tocan.</p></div>${panelImagenes()}</div></div>`;
  const f = document.getElementById('crear');
  const estimar = () => {
    const rondas = Math.round(f.vueltas.value * 32 / (3.5 * f.dados.value) * 0.92);
    document.getElementById('estima').textContent = `Unas ${rondas} rondas: entre ${Math.round(rondas * 1.5 / 5) * 5} y ${Math.ceil(rondas * (f.segundos.value / 60 + 1.75) / 5) * 5} minutos de juego.`;
    document.getElementById('conclase').textContent = Number(f.clase.value) ? 'Los equipos ya tienen sus nombres. Al terminar, la energía pasa sola a la nota de cada grupo.' : 'Esta partida no pasa notas a ninguna clase.';
  };
  f.oninput = estimar;
  estimar();
  f.onsubmit = (ev) => {
    ev.preventDefault();
    hacer(f.querySelector('.sol'), async () => {
      const r = await api('crear', { clase: Number(f.clase.value), cfg: { dados: Number(f.dados.value), vueltas: Number(f.vueltas.value), segundos: Number(f.segundos.value) } });
      abrir(r.codigo);
    });
  };
  document.getElementById('clases').onclick = () => { location.href = 'clases.html'; };
  document.getElementById('preguntas').onclick = () => { location.href = 'api.php?a=preguntas'; };
  document.getElementById('salir').onclick = () => hacer(null, async () => { await api('salir', {}); entrar(); });
  app.querySelectorAll('[data-abrir]').forEach((b) => { b.onclick = () => abrir(b.dataset.abrir); });
  app.querySelectorAll('[data-borrar]').forEach((b) => { b.onclick = () => borrar(b, b.dataset.borrar); });
  conectarImagenes(inicio);
  const archivo = document.getElementById('archivo');
  document.getElementById('subir').onclick = () => archivo.click();
  archivo.onchange = () => archivo.files[0] && hacer(document.getElementById('subir'), () => subirVideo(archivo.files[0]));
  const quitar = document.getElementById('quitar');
  if (quitar) quitar.onclick = () => confirm('¿Quitar el video de introducción?') && hacer(quitar, async () => { await api('video_quitar', {}); await inicio(); });
});

async function subirVideo(f) {
  if (f.size > 500 * 1024 * 1024) throw new Error('El video pesa más de 500 MB.');
  const barra = document.getElementById('avance'), parte = 1024 * 1024;
  barra.hidden = false;
  for (let desde = 0; desde < f.size; desde += parte) {
    const fin = desde + parte >= f.size;
    const r = await fetch(`api.php?a=video_parte&desde=${desde}&fin=${fin ? 1 : 0}`, { method: 'POST', headers: { 'Content-Type': 'application/octet-stream' }, body: f.slice(desde, desde + parte) });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) { barra.hidden = true; throw new Error(d.error || 'No se pudo subir el video.'); }
    barra.value = Math.min(1, (desde + parte) / f.size);
  }
  await inicio();
  aviso('Video guardado.');
}

const borrar = (b, g) => confirm(`¿Borrar la partida ${g}? Se pierden los resultados y los nombres de la partida. Descargá antes el PDF si lo necesitás. Las notas de la clase quedan guardadas.`)
  && hacer(b, async () => { await api('borrar', { g }); await inicio(); });

// ---------------------------------------------------------------- partida
function abrir(g) {
  codigo = g;
  history.replaceState(null, '', `docente.html?g=${g}`);
  seguimiento?.parar();
  seguimiento = seguir({ g, rol: 'docente' }, (p, d) => { P = p; P.video = d.video; dibujar(); }, (e) => { if (e.sesion) entrar(); else { aviso(e.message, true); inicio(); } });
}

const control = async (que, extra = {}) => { await api('control', { g: codigo, que, ...extra }); await seguimiento.ya(); };

function encabezado(titulo, datos = '', principal = '') {
  return `<header class="barra"><h1>${titulo}</h1>${datos}${principal}<button data-ir="proyector">Abrir proyector</button><button data-ir="inicio">Partidas</button></header>`;
}

function filas() {
  const fin = P.fase === 'fin', abierta = P.fase === 'tirar' || P.fase === 'responder';
  const cab = fin ? ['Puesto', 'Equipo', 'Integrantes', 'Energía', 'Aciertos', 'Tiempo medio', 'Lugares', '']
    : ['Puesto', 'Equipo', 'Está en', 'Pregunta', 'Respondió', 'Tiempo', 'Cambio', 'Energía', 'Disponible', 'Lugares', 'Aciertos', ''];
  const num = /^(Energía|Aciertos|Tiempo|Tiempo medio|Lugares|Cambio|Disponible)$/;
  return `<div class="planilla" tabindex="0"><table><thead><tr>${cab.map((c) => `<th class="${num.test(c) ? 'n' : ''}">${c}</th>`).join('')}</tr></thead><tbody>${P.ranking.map((id, n) => {
    const q = P.equipos[id], j = P.jugada[id];
    const inicioFila = `<td>${n + 1}</td><td>${equipo(id)}</td>`;
    if (fin) return `<tr>${inicioFila}<td>${q.integrantes.map(esc).join(', ')}</td><td class="n e">${q.total}</td><td class="n">${q.aciertos} de ${q.preguntas}</td><td class="n">${seg(q.medio)}</td><td class="n">${q.lugares}</td><td><button data-pdf="${id}">Descargar PDF</button></td></tr>`;
    const s = !abierta && j?.solucion;
    const resp = s ? `<div class="resp">${marca(j.ok, j.respondio)}${esc(j.dijo ?? 'Sin responder')}</div>` : P.fase === 'responder' ? (j?.respondio ? 'Respondió' : 'Pensando…') : (j ? 'Tiró' : 'Por tirar');
    return `<tr class="${s && comentar === id ? 'marca' : ''}">${inicioFila}<td>${esc(D.casilleros[j ? j.casillero : q.pasos % 32].nombre)}</td><td>${s ? esc(s.texto) : ''}</td><td>${resp}</td><td class="n">${s ? seg(j.tiempo) : ''}</td><td class="n"><b>${s ? signo(j.cambio) : ''}</b></td><td class="n e">${q.total}</td><td class="n">${q.energia}</td><td class="n">${q.lugares}</td><td class="n">${q.aciertos} de ${q.preguntas}</td><td><div class="fila" style="flex-wrap:nowrap;gap:6px">${s ? `<button data-comentar="${id}">Comentar</button>` : ''}<button class="vacio" data-equipo="${id}" aria-label="Opciones de ${esc(D.equipos[id].nombre)}">⋯</button></div></td></tr>`;
  }).join('')}</tbody></table></div>`;
}

function dibujar() {
  if (document.querySelector('dialog[open]')) return; // no tapar lo que se está editando
  if (P.ronda !== rondaVista) { rondaVista = P.ronda; comentar = null; }
  const modo = (ops) => `<div class="modo">${ops.map(([v, t]) => `<button data-mostrar="${v}" aria-pressed="${P.pantalla === v}">${t}</button>`).join('')}</div>`;
  const ids = Object.keys(P.equipos);
  const faltan = P.fase === 'espera' && P.previstos ? Object.keys(P.previstos).filter((id) => !P.equipos[id]) : [];
  let html;
  if (P.fase === 'espera') {
    html = `${encabezado(`Partida ${codigo}${P.clase ? `, ${esc(P.clase.nombre)}` : ''}`)}<div class="cuerpo"><div class="columnas"><div class="panel"><h2>Para entrar</h2><div class="fila" style="flex-wrap:nowrap"><div class="qr" style="width:150px;flex:none">${qr(direccion(codigo))}</div><div>${esc(corta())}<div class="codigo">${codigo}</div></div></div>
      <p class="gris">En la computadora del proyector abrí <b>${esc(corta())}/proyector.html</b> y escribí el código, o tocá Abrir proyector.</p></div>
      <div class="panel"><h2>${ids.length ? `Equipos: ${ids.length} de ${P.previstos ? Object.keys(P.previstos).length : 8}` : 'Todavía no entró ningún equipo'}</h2><ul class="partidas">${ids.map((id) => `<li><span>${equipo(id)}<small class="gris">${P.equipos[id].integrantes.map(esc).join(', ')}</small></span><button class="vacio" data-equipo="${id}">Opciones</button></li>`).join('')}${faltan.map((id) => `<li><span>${equipo(id)}<small class="gris">${P.previstos[id].integrantes.map(esc).join(', ')}</small></span><b class="gris">Falta entrar</b></li>`).join('')}</ul></div>
      <div class="panel">${P.video ? `<h2>Qué muestra el proyector</h2>${modo([['portada', 'Portada'], ['video', 'Video en grande']])}` : ''}<h2>${P.cfg.vueltas} ${P.cfg.vueltas === 1 ? 'vuelta' : 'vueltas'} al Sol, ${P.cfg.dados === 1 ? 'un dado' : 'dos dados'}, ${P.cfg.segundos} segundos</h2><button class="sol grande" data-c="ronda" ${ids.length ? '' : 'disabled'}>Empezar la partida</button><p class="gris">Después de empezar no pueden entrar equipos nuevos.</p></div></div></div>`;
  } else if (P.fase === 'fin') {
    html = `${encabezado('Fin de la partida', `<span>${P.ronda} rondas</span>`)}<div class="cuerpo">${filas()}<div class="controles"><div><h2>Qué muestra el proyector</h2>${modo([['podio', 'Podio'], ['resultados', 'Resultados'], ['repaso', 'Repaso']])}</div><div class="principal"><button class="sol" data-pdf="">Descargar el PDF de todos los equipos</button>${P.clase ? `<button id="notas">Ver las notas de ${esc(P.clase.nombre)}</button><p class="gris">La energía ya pasó a la nota de cada grupo.</p>` : ''}</div>
      <div><button class="vacio" id="borrar">Borrar partida y nombres</button><p class="gris">Para corregir un nombre, tocá el equipo:</p><div class="fila">${ids.map((id) => `<button class="vacio" data-equipo="${id}">${esc(D.equipos[id].nombre)}</button>`).join('')}</div></div></div></div>`;
  } else {
    const res = P.fase === 'resultados';
    if (res && !comentar) comentar = P.ranking.find((id) => P.jugada[id].respondio && !P.jugada[id].ok) || P.ranking.find((id) => !P.jugada[id].ok) || P.ranking[0];
    const j = res && P.jugada[comentar], deciden = res ? ids.filter((id) => P.jugada[id].oferta?.costo != null) : [];
    const listos = ids.filter((id) => (P.fase === 'tirar' ? P.jugada[id] : P.jugada[id]?.respondio)).length;
    html = `${encabezado('Planilla del docente', `<span>${res ? `Acertaron ${ids.filter((id) => P.jugada[id].ok).length} de ${ids.length}` : `${P.fase === 'tirar' ? 'Tiraron' : 'Respondieron'} ${listos} de ${ids.length}`}</span><span>Ronda ${P.ronda}</span>${res ? '' : '<span data-cuenta></span>'}`, res ? `<button class="sol" data-c="${P.ultima ? 'terminar' : 'ronda'}">${P.ultima ? 'Ver el podio' : `Empezar la ronda ${P.ronda + 1}`}</button>` : `<button class="sol" data-c="pausa">${P.pausa ? 'Seguir' : 'Pausar'}</button>`)}<div class="cuerpo">${filas()}<div class="controles">
      <div class="comentar">${j ? `<span class="gris">Para comentar con la clase</span><h2>${esc(j.solucion.texto)}</h2><p><b>${esc(j.solucion.correcta)}.</b> ${esc(j.solucion.explica)}</p>${j.ok ? '' : `<p>${esc(D.equipos[comentar].nombre)} ${j.dijo ? `respondió: ${esc(j.dijo)}` : 'no llegó a responder'}.</p>`}<button class="enlace" data-destacar="${comentar}">Mostrar en el proyector</button>` : `<h2>${P.fase === 'tirar' ? 'Los equipos están tirando' : 'Los equipos están respondiendo'}</h2><p>Las respuestas aparecen acá cuando termine la ronda.</p>`}</div>
      <div>${res ? `<h2>Qué muestra el proyector</h2>${modo([['resultados', 'Resultados'], ['tablero', 'Tablero']])}` : (P.fase === 'responder' ? '<button class="vacio" data-c="cerrar">Cerrar las respuestas ya</button>' : '')}</div>
      <div class="principal"><button class="vacio" id="terminar">Terminar partida</button>${res ? `<p class="gris">${deciden.length ? `Están decidiendo: ${deciden.map((id) => D.equipos[id].nombre).join(', ')}.` : 'Ya decidieron todos.'}</p>` : ''}</div></div></div>`;
  }
  const tabla = app.querySelector('.planilla'), izq = tabla?.scrollLeft || 0;
  app.innerHTML = html;
  if (izq) app.querySelector('.planilla')?.scrollTo(izq, 0);
  conectar();
  tic();
}

function conectar() {
  const al = (s, fn) => app.querySelectorAll(s).forEach((b) => { b.onclick = () => fn(b); });
  al('[data-c]', (b) => hacer(b, () => control(b.dataset.c)));
  al('[data-mostrar]', (b) => hacer(b, () => control('mostrar', { pantalla: b.dataset.mostrar })));
  al('[data-destacar]', (b) => hacer(b, () => control('destacar', { equipo: b.dataset.destacar })));
  al('[data-comentar]', (b) => { comentar = b.dataset.comentar; dibujar(); });
  al('[data-equipo]', (b) => opciones(b.dataset.equipo));
  al('[data-pdf]', (b) => { location.href = `api.php?a=informe&g=${codigo}&equipo=${b.dataset.pdf}`; });
  al('[data-ir]', (b) => (b.dataset.ir === 'inicio' ? hacer(b, inicio) : window.open(`proyector.html?g=${codigo}`, 'exploradores-proyector')));
  al('#terminar', (b) => confirm(P.fase === 'resultados' ? '¿Terminar la partida y mostrar el podio?' : '¿Terminar ahora? Esta ronda no se cuenta.') && hacer(b, () => control('terminar')));
  al('#notas', () => { location.href = `clases.html?c=${P.clase.id}&v=notas`; });
  al('#borrar', (b) => borrar(b, codigo));
}

function opciones(id) {
  const d = document.createElement('dialog');
  const q = P.equipos[id];
  d.innerHTML = `<form class="campos"><h2>${esc(D.equipos[id].nombre)}</h2>${[...q.integrantes, ''].slice(0, 8).map((n, i) => `<label>Integrante ${i + 1}<input type="text" maxlength="60" value="${esc(n)}"></label>`).join('')}
    <button class="sol">Guardar nombres</button>${P.fase === 'fin' ? '' : '<button type="button" class="vacio" id="liberar">Usar otro teléfono</button>'}${P.fase === 'espera' ? '<button type="button" class="vacio" id="sacar">Quitar el equipo</button>' : ''}<button type="button" class="enlace" id="cerrar">Cancelar</button></form>`;
  document.body.append(d);
  const listo = async (fn) => { await fn(); d.close(); };
  d.onclose = () => { d.remove(); dibujar(); };
  d.querySelector('form').onsubmit = (ev) => { ev.preventDefault(); hacer(d.querySelector('.sol'), () => listo(() => control('nombres', { equipo: id, nombres: [...d.querySelectorAll('input')].map((i) => i.value) }))); };
  d.querySelector('#cerrar').onclick = () => d.close();
  const l = d.querySelector('#liberar'), s = d.querySelector('#sacar');
  if (l) l.onclick = () => hacer(l, () => listo(async () => { await control('liberar', { equipo: id }); aviso(`Ahora otro teléfono puede entrar con el código ${codigo} y elegir ${D.equipos[id].nombre}.`); }));
  if (s) s.onclick = () => hacer(s, () => listo(() => control('quitar', { equipo: id })));
  d.showModal();
}

function tic() {
  const c = app.querySelector('[data-cuenta]');
  if (!c || !P?.termina) return;
  const t = P.pausa || ahora();
  c.textContent = P.pausa ? 'En pausa' : t < P.inicia ? 'Viajando…' : `Quedan ${Math.max(0, Math.ceil((P.termina - t) / 1000))} s`;
}
setInterval(tic, 250);

Promise.all([api('datos'), api('sesion')]).then(([d, s]) => {
  D = d;
  if (!s.docente) entrar(); else if (codigo) abrir(codigo); else inicio();
}).catch((e) => { app.innerHTML = `<p class="cargando">${esc(e.message)}</p>`; });

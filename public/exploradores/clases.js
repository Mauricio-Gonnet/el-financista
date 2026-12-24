// Grupos y calificaciones: solo con la sesión del docente.
'use strict';

const donde = new URLSearchParams(location.search);
let id = Number(donde.get('c')) || null;
let vista = ['grupos', 'calificar', 'prueba', 'notas'].includes(donde.get('v')) ? donde.get('v') : null;
let C = null, K = null, R = null, OPC = []; // clase, criterios, rúbrica y criterios que pueden quedar en blanco
let elegido = null; // equipo que se está calificando
let editado = false; // hay cambios sin guardar en la lista de grupos
const FALTA = { individual: 'la nota individual', canva: 'el Canva', grupo: 'el trabajo del grupo', juego: 'el juego', prueba: 'la prueba escrita' };

const num = (n) => (n == null ? '–' : String(n).replace('.', ','));
const cuantos = (n, uno, varios) => `${n} ${n === 1 ? uno : varios}`;
const lista = (a) => (a.length > 1 ? `${a.slice(0, -1).join(', ')} y ${a.at(-1)}` : a[0] ?? '');
const equipos = () => Object.keys(D.equipos).filter((eq) => C.grupos[eq]);
const falla = (e) => { if (e.sesion) { pedirClave(retomar); return; } throw e; };
const conSesion = (fn) => async (...a) => { try { return await fn(...a); } catch (e) { return falla(e); } };

// ---------------------------------------------------------------- guardado
// Cada nota se guarda al tocarla. Si se corta el Wi-Fi, espera acá y se reintenta sola.
let cola = [], enviando = false, espera;

function guardar(op) {
  cola.push(op);
  estado();
  enviar();
}

async function enviar() {
  if (enviando) return;
  clearTimeout(espera);
  enviando = true;
  try {
    while (cola.length) {
      const r = await api('clase_cambiar', { id, ...cola[0] });
      cola.shift();
      if (!cola.length) recibir(r);
    }
  } catch (e) {
    if (e.red) espera = setTimeout(enviar, 3000);
    else if (e.sesion) pedirClave(retomar);
    else {
      cola.shift();
      aviso(e.message, true);
      if (cola.length) espera = setTimeout(enviar, 0);
      else await api('clase', null, { id }).then(recibir).catch(() => {});
    }
  } finally {
    enviando = false;
    estado();
  }
}

function estado() {
  const el = document.getElementById('estado');
  if (el) el.textContent = cola.length ? (enviando ? 'Guardando…' : `Sin conexión: ${cuantos(cola.length, 'cambio', 'cambios')} sin guardar`) : 'Todo guardado';
}

const ausentes = (c) => Object.values(c.grupos).flatMap((g) => g.estudiantes.filter((s) => s.ausente).map((s) => s.id)).join();

/** Toma la clase que mandó el servidor. Si es de una versión más nueva que esta página, primero hay que recargar. */
function recibir({ clase, app: version }) {
  if (recargarSiCambio(version)) return;
  const otra = clase.armado !== C.armado || ausentes(clase) !== ausentes(C);
  C = clase;
  if (vista === 'calificar' && !otra) refrescar();
  else if (vista !== 'grupos' && vista !== 'prueba') dibujar();
}

addEventListener('beforeunload', (ev) => { if (cola.length || editado) ev.preventDefault(); });
document.addEventListener('visibilitychange', () => {
  if (document.hidden || !C || cola.length || enviando || vista === 'grupos' || vista === 'prueba' || document.activeElement?.matches('input, textarea')) return;
  const mia = id;
  api('clase', null, { id }).then((r) => { if (id === mia && C && !cola.length) recibir(r); }).catch(() => {});
});

// ---------------------------------------------------------------- lista de clases
const retomar = async () => { if (C) { dibujar(); await enviar(); } else if (id) await abrir(id, vista); else await inicio(); };
const descartar = () => !editado || confirm('Hay cambios en los grupos sin guardar. ¿Salir igual?');
const irse = () => descartar() && (!cola.length || (aviso('Esperá a que se guarden las notas.', true), false));

const inicio = conSesion(async () => {
  const { clases } = await api('listar');
  id = C = vista = elegido = null;
  editado = false;
  history.replaceState(null, '', 'clases.html');
  app.innerHTML = `<header class="barra"><h1>Grupos y calificaciones</h1><button id="salir">Salir</button></header>${menu('clases.html')}<div class="cuerpo"><div class="columnas">
    <div class="panel"><h2>Clases</h2>${clases.length ? `<ul class="partidas">${clases.map((c) => `<li><span><b>${esc(c.nombre)}</b><br><small class="gris">${cuantos(c.grupos, 'grupo', 'grupos')}, ${cuantos(c.estudiantes, 'estudiante', 'estudiantes')}</small></span><button data-abrir="${c.id}">Abrir</button><button class="vacio" data-borrar="${c.id}" aria-label="Borrar ${esc(c.nombre)}">Borrar</button></li>`).join('')}</ul>` : '<p>Todavía no hay clases. Creá la primera y después cargá sus grupos.</p>'}</div>
    <form class="panel"><h2>Clase nueva</h2><label>Nombre<input type="text" name="nombre" maxlength="60" placeholder="Por ejemplo, 1º 3" autocomplete="off" required></label><button class="sol grande">Crear clase</button><p class="gris">Los nombres y las notas solo se ven con tu usuario y contraseña.</p></form></div></div>`;
  const f = app.querySelector('form');
  f.onsubmit = (ev) => { ev.preventDefault(); hacer(f.querySelector('button'), conSesion(async () => { const r = await api('clase_crear', { nombre: f.nombre.value }); await abrir(r.id, 'grupos'); })); };
  document.getElementById('salir').onclick = (ev) => hacer(ev.target, async () => { await api('salir', {}); pedirClave(retomar); });
  app.querySelectorAll('[data-abrir]').forEach((b) => { b.onclick = () => hacer(b, () => abrir(Number(b.dataset.abrir))); });
  app.querySelectorAll('[data-borrar]').forEach((b) => {
    const c = clases.find((x) => x.id === Number(b.dataset.borrar));
    b.onclick = () => confirm(`¿Borrar la clase ${c.nombre}? Se borran sus ${cuantos(c.estudiantes, 'estudiante', 'estudiantes')} y todas las notas. No se puede deshacer.`)
      && hacer(b, conSesion(async () => { await api('clase_borrar', { id: c.id }); await inicio(); }));
  });
});

const abrir = conSesion(async (n, v = null) => {
  id = n;
  let r;
  try {
    r = await api('clase', null, { id });
  } catch (e) {
    if (!e.falta) throw e;
    aviso(e.message, true);
    await inicio();
    return;
  }
  if (recargarSiCambio(r.app)) return;
  C = r.clase;
  K = r.criterios;
  R = r.rubrica;
  OPC = r.opcionales;
  ir(v ?? (equipos().length ? 'calificar' : 'grupos'));
});

// ---------------------------------------------------------------- una clase
function ir(v) {
  const antes = vista;
  vista = v;
  editado = false;
  try {
    dibujar();
  } catch (e) {
    // Sin esto la pestaña quedaba marcada por dentro y no respondía más.
    vista = antes;
    console.error(e);
    aviso('No se pudo abrir esa parte. Recargá la página.', true);
    return;
  }
  scrollTo(0, 0);
}

function dibujar() {
  if (vista !== 'grupos' && !equipos().length) vista = 'grupos';
  history.replaceState(null, '', `clases.html?c=${id}&v=${vista}`);
  const hay = equipos().length;
  app.innerHTML = `<header class="barra"><h1>${esc(C.nombre)}</h1><span id="estado" role="status"></span><button id="volver">Clases</button></header>
    <div class="cuerpo"><nav class="modo" aria-label="Secciones">${[['grupos', 'Grupos'], ['calificar', 'Calificar'], ['prueba', 'Prueba'], ['notas', 'Notas']].map(([v, t]) => `<button data-v="${v}" aria-pressed="${vista === v}" ${v !== 'grupos' && !hay ? 'disabled' : ''}>${t}</button>`).join('')}</nav>${{ grupos, calificar, prueba, notas }[vista]()}</div>`;
  document.getElementById('volver').onclick = (ev) => irse() && hacer(ev.target, inicio);
  app.querySelectorAll('[data-v]').forEach((b) => { b.onclick = () => b.dataset.v !== vista && descartar() && ir(b.dataset.v); });
  ({ grupos: conectarGrupos, calificar: conectarCalificar, prueba: conectarPrueba, notas: conectarNotas })[vista]();
  estado();
}

// ---------------------------------------------------------------- grupos
const campo = (n, s = {}) => `<label>Estudiante ${n}<input type="text" data-id="${s.id ?? ''}" maxlength="60" autocomplete="off" autocapitalize="words" value="${esc(s.nombre)}"></label>`;

function grupos() {
  return `<p>Cada grupo es un equipo del juego, de 2 a 4 estudiantes. Los que dejes sin nombres no se crean. Podés pegar una lista: cada renglón va a un estudiante.</p>
    <form id="grupos"><div class="columnas">${Object.keys(D.equipos).map((eq, i) => {
    const g = C.grupos[eq], est = g?.estudiantes ?? [];
    return `<fieldset class="panel" data-eq="${eq}"><legend class="oculto">${esc(D.equipos[eq].nombre)}</legend>${equipo(eq)}<label>Tema<input type="text" name="tema" list="temas" maxlength="60" autocomplete="off" value="${esc(g ? g.tema : D.planetas[i]?.nombre)}"></label>
      ${Array.from({ length: Math.max(4, est.length) }, (_, n) => campo(n + 1, est[n])).join('')}<button type="button" class="enlace" data-mas>Agregar estudiante</button></fieldset>`;
  }).join('')}</div><datalist id="temas">${D.planetas.map((p) => `<option value="${esc(p.nombre)}">`).join('')}</datalist>
    <div class="fijo"><button class="sol grande">Guardar los grupos</button></div></form>
    <form class="panel" id="nombre"><label>Nombre de la clase<input type="text" name="nombre" maxlength="60" value="${esc(C.nombre)}" required></label><button>Cambiar el nombre</button></form>`;
}

function conectarGrupos() {
  const f = document.getElementById('grupos');
  const tarjetas = [...f.querySelectorAll('[data-eq]')];
  const campos = (t) => [...t.querySelectorAll('[data-id]')];
  const agregar = (t) => {
    const n = campos(t).length;
    if (n < 8) t.querySelector('[data-mas]').insertAdjacentHTML('beforebegin', campo(n + 1));
    t.querySelector('[data-mas]').hidden = n >= 7;
    return campos(t)[n];
  };
  f.oninput = () => { editado = true; };
  f.onpaste = (ev) => {
    const el = ev.target;
    const nombres = ev.clipboardData.getData('text').split(/\r?\n/).map((s) => s.trim()).filter(Boolean);
    if (!el.matches('[data-id]') || nombres.length < 2) return;
    ev.preventDefault();
    const t = el.closest('[data-eq]'), desde = campos(t).indexOf(el);
    nombres.forEach((n, i) => { const c = campos(t)[desde + i] ?? agregar(t); if (c) c.value = n.slice(0, 60); });
    if (desde + nombres.length > 8) aviso('Entraron los primeros 8 de ese grupo. Los demás van en otro.', true);
    editado = true;
  };
  tarjetas.forEach((t) => { t.querySelector('[data-mas]').onclick = () => agregar(t)?.focus(); });
  f.onsubmit = (ev) => {
    ev.preventDefault();
    const datos = Object.fromEntries(tarjetas.map((t) => [t.dataset.eq, { tema: t.querySelector('[name=tema]').value, estudiantes: campos(t).map((c) => ({ id: c.dataset.id, nombre: c.value })) }]));
    const quedan = new Set(Object.values(datos).flatMap((g) => g.estudiantes.filter((s) => s.nombre.trim()).map((s) => s.id)));
    const pierden = equipos().flatMap((eq) => C.grupos[eq].estudiantes).filter((s) => !quedan.has(s.id) && (Object.keys(s.notas).length || s.prueba != null)).map((s) => s.nombre);
    const sin = equipos().filter((eq) => !datos[eq].estudiantes.some((s) => s.nombre.trim()) && (Object.keys(C.grupos[eq].notas).length || C.grupos[eq].juego)).map((eq) => `el grupo ${D.equipos[eq].nombre}`);
    if ((pierden.length || sin.length) && !confirm(`Se van a borrar las notas de ${lista([...pierden, ...sin])}. ¿Seguir?`)) return;
    hacer(f.querySelector('.sol'), conSesion(async () => {
      const r = await api('clase_cambiar', { id, que: 'grupos', armado: C.armado, grupos: datos });
      editado = false;
      if (recargarSiCambio(r.app)) return;
      C = r.clase;
      aviso(`Guardado: ${cuantos(equipos().length, 'grupo', 'grupos')}.`);
      ir(equipos().length ? 'calificar' : 'grupos');
    }));
  };
  const n = document.getElementById('nombre');
  n.onsubmit = (ev) => {
    ev.preventDefault();
    hacer(n.querySelector('button'), conSesion(async () => {
      const r = await api('clase_cambiar', { id, que: 'nombre', nombre: n.nombre.value });
      C.nombre = r.clase.nombre;
      app.querySelector('.barra h1').textContent = C.nombre;
      aviso('Nombre cambiado.');
    }));
  };
}

// ---------------------------------------------------------------- calificar
const puntaje = (criterio, texto, estudiante = '', quien = '') => `<div class="criterio"><div class="cabeza"><span>${esc(texto)}${OPC.includes(criterio) ? ' <small>si no hubo, dejala en blanco</small>' : ''}</span><button type="button" class="enlace" data-rubrica aria-label="Ver los niveles de ${esc(quien ? `${texto}, ${quien}` : texto)}">Ver niveles</button></div><div class="puntaje" role="group" aria-label="${esc(quien ? `${texto}, ${quien}` : texto)}" data-criterio="${criterio}" data-estudiante="${estudiante}">${Array.from({ length: 10 }, (_, i) => `<button type="button" data-n="${i + 1}">${i + 1}</button>`).join('')}</div><p class="nivel" aria-live="polite"></p></div>`;
const criterios = (bloque, ...a) => Object.entries(K[bloque].criterios).map(([k, t]) => puntaje(k, t, ...a)).join('');
const exigidos = (bloque) => Object.keys(K[bloque].criterios).filter((k) => !OPC.includes(k));
const puestas = (bloque, notas) => exigidos(bloque).filter((k) => notas[k]).length;
const nivelDe = (n) => Math.ceil(n / 2) - 1;
const nombreCorto = (eq) => esc(D.equipos[eq].nombre);

function calificar() {
  if (!C.grupos[elegido]) elegido = equipos()[0];
  const g = C.grupos[elegido];
  return `<div class="grupos" role="group" aria-label="Grupos">${equipos().map((eq) => `<button data-grupo="${eq}" aria-pressed="${eq === elegido}">${nave(eq)}<span>${nombreCorto(eq)}<small data-avance="${eq}"></small></span></button>`).join('')}</div>
    <h2>${nombreCorto(elegido)}${g.tema ? `: ${esc(g.tema)}` : ''}</h2><p class="gris">Tocá una nota para ponerla. Tocala otra vez para borrarla.</p>
    <h2>Nota individual de cada estudiante</h2><p>Es el promedio de sus criterios y vale el ${C.pesos.individual}&nbsp;% de la nota final.${C.pesos.prueba ? ` La prueba escrita vale el ${C.pesos.prueba}&nbsp;%.` : ''} Quien no asistió hace una prueba escrita más larga, que vale por las dos.</p>
    <div class="columnas anchas">${g.estudiantes.map((s) => `<section class="panel"><div class="titulo"><h2>${esc(s.nombre)}</h2><button type="button" class="vacio" data-ausente="${s.id}" aria-pressed="${s.ausente}" aria-label="No asistió, ${esc(s.nombre)}">No asistió</button></div>
      <div class="individual"><span>Nota individual<small data-faltan="${s.id}"></small></span><b data-parte="${s.id}"></b></div>${s.ausente ? `<button type="button" data-sinprueba="${s.id}">Tampoco hizo la prueba: vale 1</button>` : criterios('individual', s.id, s.nombre)}<p class="gris" data-final="${s.id}"></p></section>`).join('')}</div>
    <h2>Notas de todo el grupo</h2>
    <div class="columnas anchas">${['canva', 'grupo'].map((b) => `<section class="panel"><div class="titulo"><h2>${K[b].nombre}</h2><b data-parte="${b}"></b></div>${criterios(b)}</section>`).join('')}
      <section class="panel"><div class="titulo"><h2>${K.juego.nombre}</h2><b data-parte="juego"></b></div><p id="energia"></p><label>Corregir la nota a mano<input type="text" inputmode="decimal" id="corregir" autocomplete="off" placeholder="Del 1 al 10"></label><p class="gris">Dejala vacía para usar la que sale de la energía.</p></section>
      <section class="panel"><label>Observaciones<textarea id="obs" rows="4" maxlength="1000"></textarea></label></section></div>`;
}

const notasDe = (p) => (p.dataset.estudiante ? C.grupos[elegido].estudiantes.find((s) => s.id === p.dataset.estudiante) : C.grupos[elegido]).notas;

/** Pone una nota; si ya era esa, la borra. */
function ponerNota(p, n) {
  const { criterio, estudiante } = p.dataset, notas = notasDe(p);
  const nota = notas[criterio] === n ? null : n;
  if (nota === null) delete notas[criterio]; else notas[criterio] = nota;
  refrescar();
  guardar({ que: 'nota', equipo: elegido, estudiante, criterio, nota });
}

/** Los cinco niveles de un criterio. Se puede poner la nota desde acá. */
function verNiveles(p) {
  const { criterio } = p.dataset, puesta = notasDe(p)[criterio];
  const d = document.createElement('dialog');
  d.className = 'niveles';
  d.innerHTML = `<h2>${esc(p.getAttribute('aria-label'))}</h2><ol>${R.niveles.map((v, i) => `<li><div><b>${v.nombre}</b><p>${esc(R.criterios[criterio][i])}</p></div>${v.notas.map((n) => `<button type="button" data-n="${n}" aria-pressed="${n === puesta}">${n}</button>`).join('')}</li>`).reverse().join('')}</ol><button type="button" class="vacio" id="cerrar">Cerrar</button>`;
  document.body.append(d);
  d.onclose = () => d.remove();
  d.onclick = (ev) => { if (ev.target === d) d.close(); };
  d.querySelector('#cerrar').onclick = () => d.close();
  d.querySelectorAll('[data-n]').forEach((b) => { b.onclick = () => { if (Number(b.dataset.n) !== puesta) ponerNota(p, Number(b.dataset.n)); d.close(); }; });
  d.showModal();
}

/** Actualiza notas y promedios sin volver a dibujar, para no mover la pantalla mientras se califica. */
function refrescar() {
  const g = C.grupos[elegido];
  const poner = (s, t) => { const el = app.querySelector(s); if (el) el.textContent = t; };
  for (const eq of equipos()) {
    const x = C.grupos[eq], presentes = x.estudiantes.filter((s) => !s.ausente);
    const total = exigidos('canva').length + exigidos('grupo').length + presentes.length * exigidos('individual').length;
    const n = puestas('canva', x.notas) + puestas('grupo', x.notas) + presentes.reduce((a, s) => a + puestas('individual', s.notas), 0);
    poner(`[data-avance="${eq}"]`, n === total ? 'Completo' : `${n} de ${total} notas`);
  }
  app.querySelectorAll('.puntaje').forEach((p) => {
    const notas = notasDe(p), n = notas[p.dataset.criterio];
    const texto = p.nextElementSibling;
    texto.innerHTML = n ? `<b>${R.niveles[nivelDe(n)].nombre}.</b> ${esc(R.criterios[p.dataset.criterio][nivelDe(n)])}` : '';
    p.querySelectorAll('button').forEach((b) => b.setAttribute('aria-pressed', n === Number(b.dataset.n)));
  });
  for (const s of g.estudiantes) {
    const faltan = s.ausente ? 0 : exigidos('individual').length - puestas('individual', s.notas);
    const usados = Object.keys(K.individual.criterios).filter((k) => s.notas[k]).length;
    poner(`[data-parte="${s.id}"]`, faltan ? '–' : num(s.individual));
    poner(`[data-faltan="${s.id}"]`, faltan ? `${faltan === 1 ? 'Falta' : 'Faltan'} ${cuantos(faltan, 'criterio', 'criterios')} para calcularla` : s.ausente ? (s.sinPrueba ? 'No asistió ni hizo la prueba' : s.prueba == null ? 'No asistió: falta la prueba de 36 preguntas' : 'No asistió: es la nota de su prueba escrita') : `Promedio de ${usados} criterios`);
    const sin = app.querySelector(`[data-sinprueba="${s.id}"]`);
    if (sin) { sin.hidden = s.prueba != null && !s.sinPrueba; sin.setAttribute('aria-pressed', s.sinPrueba); }
    poner(`[data-final="${s.id}"]`, s.final == null ? `Para la nota final falta ${lista(s.falta.map((k) => FALTA[k]))}.` : `Nota final: ${num(s.final)}`);
  }
  for (const k of ['canva', 'grupo', 'juego']) poner(`[data-parte="${k}"]`, num(g.partes[k]));
  poner('#energia', g.juego ? `Juntaron ${g.juego.energia} de energía y el equipo con más juntó ${g.juego.maximo}: ${num(g.energiaNota)}.` : 'Todavía no jugaron. La nota aparece sola cuando termine la partida.');
  const c = document.getElementById('corregir'), o = document.getElementById('obs');
  if (document.activeElement !== c) c.value = g.corregida == null ? '' : num(g.corregida);
  if (document.activeElement !== o) o.value = g.obs;
}

function conectarCalificar() {
  refrescar();
  app.querySelectorAll('[data-grupo]').forEach((b) => { b.onclick = () => { elegido = b.dataset.grupo; dibujar(); app.querySelector(`[data-grupo="${elegido}"]`).focus({ preventScroll: true }); }; });
  app.querySelectorAll('.puntaje button').forEach((b) => {
    b.onclick = () => ponerNota(b.parentElement, Number(b.dataset.n));
  });
  app.querySelectorAll('[data-rubrica]').forEach((b) => { b.onclick = () => verNiveles(b.closest('.criterio').querySelector('.puntaje')); });
  const asistencia = (sid, cambio) => {
    const s = C.grupos[elegido].estudiantes.find((x) => x.id === sid);
    Object.assign(s, cambio(s));
    guardar({ que: 'asistencia', equipo: elegido, estudiante: sid, ausente: s.ausente, sinPrueba: s.sinPrueba });
  };
  app.querySelectorAll('[data-ausente]').forEach((b) => {
    b.onclick = () => {
      asistencia(b.dataset.ausente, (s) => ({ ausente: !s.ausente, sinPrueba: false, individual: null, final: null, falta: [s.ausente ? 'individual' : 'prueba'] }));
      dibujar();
      app.querySelector(`[data-ausente="${b.dataset.ausente}"]`).focus({ preventScroll: true });
    };
  });
  app.querySelectorAll('[data-sinprueba]').forEach((b) => { b.onclick = () => asistencia(b.dataset.sinprueba, (s) => ({ sinPrueba: !s.sinPrueba })); });
  const eq = elegido, c = document.getElementById('corregir'), o = document.getElementById('obs');
  c.onchange = () => {
    const t = c.value.trim().replace(',', '.'), nota = t === '' ? null : Number(t);
    if (nota !== null && !(nota >= 1 && nota <= 10)) { aviso('La nota tiene que ser del 1 al 10.', true); c.value = num(C.grupos[eq].corregida).replace('–', ''); return; }
    C.grupos[eq].corregida = nota;
    guardar({ que: 'corregir', equipo: eq, nota });
  };
  o.onchange = () => { C.grupos[eq].obs = o.value; guardar({ que: 'obs', equipo: eq, texto: o.value }); };
}

// ---------------------------------------------------------------- notas
function notas() {
  const cab = ['Equipo', 'Estudiante', 'Individual', 'Canva', 'Grupo', 'Juego', 'Prueba', 'Final'];
  return `<div class="planilla notas" tabindex="0"><table><thead><tr>${cab.map((c, i) => `<th class="${i > 1 ? 'n' : ''}">${c}</th>`).join('')}</tr></thead><tbody>${equipos().map((eq) => {
    const g = C.grupos[eq];
    return g.estudiantes.map((s, i) => `<tr>${i ? '' : `<td rowspan="${g.estudiantes.length}">${equipo(eq)}<small class="gris">${esc(g.tema)}</small></td>`}<td>${esc(s.nombre)}${s.ausente ? ' <span class="gris">(no asistió)</span>' : ''}</td><td class="n">${num(s.individual)}</td><td class="n">${num(g.partes.canva)}</td><td class="n">${num(g.partes.grupo)}</td><td class="n">${num(g.partes.juego)}</td><td class="n">${num(s.prueba)}</td><td class="n e">${num(s.final)}</td></tr>`).join('');
  }).join('')}</tbody></table></div><p class="gris">La nota final aparece cuando están todas las partes que tienen peso.${C.pesos.prueba ? '' : ' La prueba se muestra aparte: para que cuente, dale un peso acá abajo.'}</p>
    <div class="columnas"><div class="panel"><h2>Jugar con esta clase</h2><p>Los equipos entran con sus nombres ya cargados y la energía pasa sola a la nota.</p><button class="sol grande" id="jugar">Crear la partida</button></div>
    <div class="panel"><h2>Guardar las notas</h2><button id="pdf">Descargar en PDF</button><button id="csv">Descargar para Excel</button></div>
    <div class="panel"><h2>Rúbrica para corregir</h2><p>Los cinco niveles de cada criterio, en dos hojas.</p><button id="rubrica">Descargar la rúbrica en PDF</button></div>
    <form class="panel" id="pesos"><h2>Cuánto pesa cada parte</h2>${Object.entries(C.pesos).map(([k, p]) => `<label class="peso"><span>${K[k].nombre}</span><input type="number" name="${k}" min="0" max="100" step="1" inputmode="numeric" value="${p}" required><span>%</span></label>`).join('')}<p id="suma" role="status"></p><button>Guardar los pesos</button></form></div>`;
}

function conectarNotas() {
  document.getElementById('jugar').onclick = () => { if (!cola.length) location.href = `docente.html?clase=${id}`; };
  document.getElementById('pdf').onclick = () => { location.href = `api.php?a=clase_pdf&id=${id}`; };
  document.getElementById('csv').onclick = () => { location.href = `api.php?a=clase_csv&id=${id}`; };
  document.getElementById('rubrica').onclick = () => { location.href = `api.php?a=rubrica_pdf&id=${id}`; };
  const f = document.getElementById('pesos'), boton = f.querySelector('button');
  const leer = () => Object.fromEntries(Object.keys(C.pesos).map((k) => [k, Math.round(Number(f[k].value))]));
  f.oninput = () => {
    const s = Object.values(leer()).reduce((a, b) => a + b, 0);
    document.getElementById('suma').textContent = s === 100 ? 'Suman 100 %.' : `Suman ${s} %. Tienen que sumar 100 %.`;
    boton.disabled = s !== 100;
  };
  f.oninput();
  f.onsubmit = (ev) => {
    ev.preventDefault();
    hacer(boton, conSesion(async () => { const r = await api('clase_cambiar', { id, que: 'pesos', pesos: leer() }); recibir(r); aviso('Pesos guardados. Las notas ya están recalculadas.'); }));
  };
}

Promise.all([api('datos'), api('sesion')]).then(([d, s]) => {
  D = d;
  return s.docente ? retomar() : pedirClave(retomar);
}).catch((e) => { app.innerHTML = `<p class="cargando">${esc(e.message)}</p>`; });

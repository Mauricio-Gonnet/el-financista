// Prueba individual: armar las hojas de una clase, imprimirlas y corregirlas con la cámara. Usa el estado de clases.js.
'use strict';

let PR = null; // { pruebas, cuadros, puntaje, min, max, hoy } de la clase abierta
const MARCAS = [...LETRAS, '-', '*'];
const dia = (f) => f.split('-').reverse().join('/');
const bajar = (p, hojas = '') => { location.href = `api.php?${new URLSearchParams({ a: 'prueba_pdf', id: p.id, hojas })}`; };
const detalle = (r) => `${r.bien} bien, ${r.mal} mal, ${r.blanco} en blanco: ${num(r.puntos)} ${r.puntos === 1 ? 'punto' : 'puntos'}`;

const prueba = () => '<div id="pruebas"><p class="cargando">Cargando…</p></div>';

async function conectarPrueba() {
  const mia = id;
  try {
    const r = await conSesion(() => api('pruebas', null, { id: mia }))();
    if (!r || id !== mia || vista !== 'prueba') return;
    if (recargarSiCambio(r.app)) return;
    PR = r;
    dibujarPruebas();
  } catch (e) {
    const el = document.getElementById('pruebas');
    if (!el) return;
    el.innerHTML = `<div class="panel"><p>${esc(e.message)}</p><button>Probar de nuevo</button></div>`;
    el.querySelector('button').onclick = conectarPrueba;
  }
}

/** Reemplaza una prueba por la que devolvió el servidor y trae las notas nuevas de la clase. */
function recibirPrueba(p) {
  const i = PR.pruebas.findIndex((x) => x.id === p.id);
  if (i >= 0) PR.pruebas[i] = p;
  api('clase', null, { id }).then((r) => {
    if (document.querySelector('dialog[open]') ? r.app !== VERSION : recargarSiCambio(r.app)) return; // no cortar el escaneo
    if (C && r.clase.armado === C.armado) C = r.clase;
  }).catch(() => {});
}

function dibujarPruebas() {
  const el = document.getElementById('pruebas');
  if (!el) return;
  const alumnos = equipos().flatMap((eq) => C.grupos[eq].estudiantes);
  el.innerHTML = `${PR.pruebas.length ? '<button class="sol grande" id="escanear">Escanear hojas</button>' : ''}
    ${PR.pruebas.map((p) => {
    const hechas = p.hojas.filter((h) => h.resultado), deAlumno = (s) => p.hojas.find((h) => h.estudiante === s.id);
    const faltan = alumnos.filter((s) => !deAlumno(s)).length;
    // La asistencia cambió después de armar la prueba. Si la hoja ya está corregida, se decide estudiante por estudiante.
    const cambian = alumnos.filter((s) => deAlumno(s) && deAlumno(s).larga !== s.ausente && !deAlumno(s).resultado);
    const otra = (h) => { const s = alumnos.find((x) => x.id === h.estudiante); return s && h.resultado && s.ausente && !h.larga; };
    const arreglos = faltan + cambian.length;
    const promedio = hechas.reduce((a, h) => a + h.resultado.nota, 0) / hechas.length;
    return `<section class="panel" data-prueba="${p.id}"><div><h2>${esc(p.titulo)}</h2><p class="gris">${dia(p.fecha)}, ${p.n} preguntas${p.hojas.some((h) => h.larga) ? ` (${p.larga} para quien faltó al oral)` : ''}. ${hechas.length} de ${p.hojas.length} hojas corregidas${hechas.length ? `, promedio ${num(promedio.toFixed(1))}` : ''}.</p></div>
      <div class="fila"><button data-que="pdf">Imprimir todas (PDF)</button>${arreglos ? `<button class="sol" data-que="completar">Preparar ${cuantos(arreglos, 'hoja', 'hojas')}</button>` : ''}<button class="vacio" data-que="borrar">Borrar</button></div>
      ${cambian.length ? `<p>Cambió la asistencia al oral de ${esc(lista(cambian.map((s) => s.nombre)))}: ${cambian.length === 1 ? 'le toca' : 'les toca'} otra hoja.</p>` : ''}${faltan ? `<p>${faltan === 1 ? 'Hay 1 estudiante' : `Hay ${faltan} estudiantes`} sin hoja.</p>` : ''}
      <div class="planilla notas" tabindex="0"><table><thead><tr><th>Estudiante</th><th class="n">Nota</th><th></th><th>Respuestas</th><th>Hoja</th></tr></thead><tbody>${p.hojas.map((h) => `<tr><td class="nombre">${esc(h.nombre)}${h.larga ? ` <small class="gris">${h.cuantas} preguntas</small>` : ''}</td><td class="n e">${num(h.resultado?.nota)}</td><td class="n"><button data-ver="${h.n}">${h.resultado ? 'Ver' : 'Corregir a mano'}</button> <button data-hoja="${h.n}" aria-label="Imprimir la hoja de ${esc(h.nombre)}">Imprimir</button>${otra(h) ? ` <button data-cambiar="${h.estudiante}">Dar la de ${p.larga}</button>` : ''}</td><td>${h.resultado ? detalle(h.resultado) : 'Sin corregir'}</td><td>${p.id}-${h.n}</td></tr>`).join('')}</tbody></table></div></section>`;
  }).join('')}
    <form class="panel" id="nueva"><h2>Prueba nueva</h2><p>Sale una hoja distinta para cada estudiante de la clase, con su nombre y preguntas al azar del juego. Todas tienen la misma cantidad de preguntas, de los mismos temas y la misma dificultad.</p><p>Quien está marcado como No asistió en Calificar recibe la versión larga: 36 preguntas si los demás tienen 24.</p>
      <div class="columnas"><label>Título<input type="text" name="titulo" maxlength="60" value="Prueba individual" required></label><label>Fecha<input type="date" name="fecha" value="${PR.hoy}" required></label>
      <label>Cantidad de preguntas<input type="number" name="n" min="${PR.min}" max="${PR.max}" step="1" inputmode="numeric" value="${PR.max}" required></label>
      <label>Cada incorrecta resta<select name="mal">${[0, 0.25, 0.33, 0.5].map((v) => `<option value="${v}" ${v === PR.puntaje.mal ? 'selected' : ''}>${v ? num(v) : 'Nada'}</option>`).join('')}</select></label>
      <label>Puntaje para llegar al 5 (%)<input type="number" name="exigencia" min="30" max="90" step="1" inputmode="numeric" value="${PR.puntaje.exigencia}" required></label></div>
      <button class="${PR.pruebas.length ? '' : 'sol '}grande">Crear ${cuantos(alumnos.length, 'hoja', 'hojas')}</button><p class="gris">Imprimí en A4, doble faz por el borde largo. Cada estudiante usa una sola hoja.</p></form>`;

  const f = document.getElementById('nueva');
  f.onsubmit = (ev) => {
    ev.preventDefault();
    hacer(f.querySelector('button'), conSesion(async () => {
      sinPendientes();
      const r = await api('prueba_crear', { id, cfg: { titulo: f.titulo.value, fecha: f.fecha.value, n: Number(f.n.value), mal: Number(f.mal.value), exigencia: Number(f.exigencia.value) } });
      PR.pruebas.unshift(r.prueba);
      dibujarPruebas();
      scrollTo(0, 0);
      aviso(`Listo: ${cuantos(r.prueba.hojas.length, 'hoja', 'hojas')}. Ahora imprimilas.`);
    }));
  };
  const boton = document.getElementById('escanear');
  if (boton) boton.onclick = escanear;
  el.querySelectorAll('[data-prueba]').forEach((s) => {
    const p = PR.pruebas.find((x) => x.id === Number(s.dataset.prueba));
    const en = (q, fn) => s.querySelectorAll(q).forEach((b) => { b.onclick = () => fn(b); });
    en('[data-que=pdf]', () => bajar(p));
    en('[data-hoja]', (b) => bajar(p, b.dataset.hoja));
    en('[data-ver]', (b) => verHoja(p, p.hojas.find((h) => h.n === Number(b.dataset.ver))));
    en('[data-que=completar]', (b) => hacer(b, conSesion(async () => {
      await preparar(p);
    })));
    en('[data-cambiar]', (b) => confirm(`Esta prueba ya está corregida con la hoja de ${p.n} preguntas. ¿Dar la de ${p.larga}? La nota queda pendiente hasta que corrijas la nueva.`)
      && hacer(b, conSesion(() => preparar(p, b.dataset.cambiar))));
    en('[data-que=borrar]', (b) => confirm(`¿Borrar ${p.titulo} del ${dia(p.fecha)}? Se borran sus notas y las hojas impresas ya no se van a poder corregir.`)
      && hacer(b, conSesion(async () => { await api('prueba_borrar', { id: p.id }); PR.pruebas = PR.pruebas.filter((x) => x !== p); recibirPrueba(p); dibujarPruebas(); })));
  });
}

/** La asistencia se guarda sola, pero puede estar en camino: las hojas dependen de ella. */
function sinPendientes() {
  if (cola.length) throw new Error('Todavía se están guardando cambios. Probá de nuevo en unos segundos.');
}

/** Hace las hojas que faltan o cambiaron y baja solo las que hay que imprimir. */
async function preparar(p, estudiante = '') {
  sinPendientes();
  const r = await api('prueba_completar', { id: p.id, estudiante });
  recibirPrueba(r.prueba);
  dibujarPruebas();
  if (r.nuevas.length) bajar(p, r.nuevas.join());
  aviso([r.nuevas.length ? `Se baja un PDF con ${cuantos(r.nuevas.length, 'hoja nueva', 'hojas nuevas')} para imprimir.` : '', r.recuperadas.length ? `${r.recuperadas.length === 1 ? 'Vuelve a valer la hoja' : 'Vuelven a valer las hojas'} ${lista(r.recuperadas.map((n) => `${p.id}-${n}`))}.` : ''].filter(Boolean).join(' ') || 'Las hojas ya estaban al día.');
}

// ---------------------------------------------------------------- una hoja
/** Botones para cambiar lo marcado en algunas preguntas. */
const renglones = (h, marcas, cuales) => cuales.map((i) => `<div class="renglon"><span><b>${i + 1}</b> <small>correcta: ${h.clave[i]}</small></span><div role="group" aria-label="Respuesta marcada en la pregunta ${i + 1}">${MARCAS.map((m) => `<button type="button" data-i="${i}" data-m="${m}" aria-pressed="${marcas[i] === m}">${{ '-': 'Nada', '*': 'Varias' }[m] ?? m}</button>`).join('')}</div></div>`).join('');

/**
 * Muestra lo leído en una hoja dentro de $caja y lo guarda. Si hay dudas, primero pide que se confirmen.
 * lectura: { marcas, dudas, dibujo? }. pie son los botones de abajo.
 */
function revisar(caja, p, h, lectura, pie = '') {
  let marcas = [...lectura.marcas], guardadas = h.marcas;
  const dudas = lectura.dudas;
  const vieja = () => p.reemplazadas.some((x) => x.n === h.n) && p.hojas.find((x) => x.estudiante === h.estudiante);
  const iguales = () => !vieja() && marcas.join('') === guardadas;

  const guardar = async () => {
    let r;
    try {
      r = await api('prueba_corregir', { id: p.id, hoja: h.n, marcas: marcas.join('') });
    } catch (e) {
      if (!e.sesion) throw e;
      caja.closest('dialog').close();
      falla(e);
      return;
    }
    p = r.prueba;
    h = p.hojas.find((x) => x.n === h.n);
    guardadas = h.marcas;
    recibirPrueba(p);
    if (!r.enClase) aviso(`${h.nombre} ya no está en la clase: la nota queda solo en la prueba.`, true);
    dibujar();
  };

  function dibujar(abierto = false) {
    const listo = iguales();
    caja.innerHTML = `<div class="titulo"><h2>${esc(h.nombre)}</h2>${listo ? `<b class="nota">${num(h.resultado.nota)}</b>` : ''}</div>
      <p>${listo ? `${detalle(h.resultado)}. Guardada.` : `${dudas.length ? 'Mirá estas preguntas en la hoja y elegí lo que marcó. ' : ''}${guardadas ? `Tiene guardado un ${num(h.resultado.nota)}, con otras respuestas.` : 'Todavía sin guardar.'}${vieja() ? ` Ojo: esta hoja se había reemplazado por la ${p.id}-${vieja().n}. Si guardás, vale esta.` : ''}`}</p>
      <div class="lugar"></div>
      ${dudas.length ? `<div class="renglones">${renglones(h, marcas, dudas)}</div>` : ''}
      <button type="button" class="sol grande" data-guardar ${listo ? 'hidden' : ''}>${guardadas ? 'Reemplazar la nota' : 'Guardar la nota'}</button>
      <details ${abierto ? 'open' : ''}><summary>Todas las respuestas</summary><div class="renglones">${renglones(h, marcas, [...marcas.keys()].filter((i) => !dudas.includes(i)))}</div></details>${pie}`;
    if (lectura.dibujo) { caja.querySelector('.lugar').append(lectura.dibujo); pintar(lectura, h, marcas); }
    caja.querySelector('[data-guardar]').onclick = (ev) => hacer(ev.target, guardar);
    caja.querySelectorAll('[data-m]').forEach((b) => {
      b.onclick = () => {
        marcas[Number(b.dataset.i)] = b.dataset.m;
        dibujar(caja.querySelector('details').open);
        caja.querySelector(`[data-i="${b.dataset.i}"][data-m="${b.dataset.m}"]`).focus({ preventScroll: true });
      };
    });
    caja.dispatchEvent(new Event('dibujado'));
  }
  dibujar();
  // Sin dudas y sin nota anterior, se guarda sola. Si falla la conexión queda el botón.
  if (!dudas.length && !guardadas && !vieja() && lectura.dibujo) hacer(caja.querySelector('[data-guardar]'), guardar);
}

function dialogo(clase) {
  const d = document.createElement('dialog');
  d.className = clase;
  document.body.append(d);
  d.addEventListener('close', () => { d.remove(); dibujarPruebas(); });
  return d;
}

function verHoja(p, h) {
  const d = dialogo('hoja');
  d.innerHTML = '<div class="caja"></div>';
  const caja = d.querySelector('.caja');
  caja.addEventListener('dibujado', () => { caja.querySelector('details').open = true; caja.querySelector('[data-cerrar]').onclick = () => d.close(); });
  revisar(caja, p, h, { marcas: h.marcas ?? '-'.repeat(h.cuantas), dudas: [] }, '<button type="button" class="vacio" data-cerrar>Cerrar</button>');
  d.showModal();
}

// ---------------------------------------------------------------- cámara
/** Endereza el cuadro de respuestas para mostrarlo. */
function enderezar(origen, { esquinas, G }) {
  const e = 4, borde = 5, w = Math.round((G.ancho + 2 * borde) * e), h = Math.round((G.alto + 2 * borde) * e);
  const P = proyeccion(esquinas, G.ancho, G.alto), c = document.createElement('canvas');
  c.width = w; c.height = h;
  const s = origen.getContext('2d').getImageData(0, 0, origen.width, origen.height), o = new ImageData(w, h);
  const de = new Uint32Array(s.data.buffer), a = new Uint32Array(o.data.buffer).fill(0xFFFFFFFF);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const p = P(x / e - borde, y / e - borde), i = Math.round(p.x), j = Math.round(p.y);
    if (i >= 0 && j >= 0 && i < s.width && j < s.height) a[y * w + x] = de[j * s.width + i];
  }
  c.getContext('2d').putImageData(o, 0, 0);
  return { limpio: c, e, borde };
}

/** Redondea cada respuesta: lisa y azul si está bien, punteada y naranja si está mal, con la correcta en azul fino. */
function pintar(lectura, h, marcas) {
  const { G } = lectura, { limpio, e, borde } = lectura.base, c = lectura.dibujo, x = c.getContext('2d');
  c.width = limpio.width; c.height = limpio.height;
  x.drawImage(limpio, 0, 0);
  const aro = (i, k, color, ancho, raya) => {
    x.beginPath();
    x.strokeStyle = color; x.lineWidth = ancho; x.setLineDash(raya);
    x.arc((G.x + Math.floor(i / G.filas) * G.entreColumnas + k * G.entreBurbujas + borde) * e, (G.y + (i % G.filas) * G.entreFilas + borde) * e, (G.radio + 0.8) * e, 0, 7);
    x.stroke();
  };
  marcas.forEach((m, i) => {
    const bien = LETRAS.indexOf(h.clave[i]), k = LETRAS.indexOf(m);
    if (k >= 0) aro(i, k, k === bien ? '#0B6FA8' : '#D9480F', 5, k === bien ? [] : [6, 4]);
    if (k !== bien) aro(i, bien, '#0B6FA8', 2, []);
  });
}

function escanear() {
  const d = dialogo('escaner');
  d.innerHTML = `<div class="visor"><video playsinline muted></video><p class="guia" role="status">Abriendo la cámara…</p></div><div class="caja" hidden></div>
    <div class="fila acciones"><label class="boton">Usar una foto<input type="file" accept="image/*" class="oculto"></label><button type="button" data-cerrar>Terminar</button></div>`;
  const video = d.querySelector('video'), visor = d.querySelector('.visor'), cartel = d.querySelector('.guia'), caja = d.querySelector('.caja');
  const lienzo = document.createElement('canvas'), x = lienzo.getContext('2d', { willReadFrequently: true });
  let camara = null, vivo = true, mirando = false, reloj, vistas = [];
  d.addEventListener('close', () => { vivo = false; clearTimeout(reloj); camara?.getTracks().forEach((t) => t.stop()); });
  d.querySelector('[data-cerrar]').onclick = () => d.close();

  function leer(fuente, w, h, max) {
    const f = Math.min(1, max / Math.max(w, h));
    lienzo.width = Math.round(w * f);
    lienzo.height = Math.round(h * f);
    x.drawImage(fuente, 0, 0, lienzo.width, lienzo.height);
    return leerHoja(aGris(x.getImageData(0, 0, lienzo.width, lienzo.height).data), lienzo.width, lienzo.height, PR.cuadros);
  }

  async function mostrar(r) {
    mirando = false;
    clearTimeout(reloj);
    let p = PR.pruebas.find((q) => q.id === r.prueba);
    if (!p) {
      const o = await api('prueba', null, { id: r.prueba });
      p = o.prueba;
      aviso(`Esta hoja es de otra clase: ${o.clase}.`);
    }
    const h = [...p.hojas, ...p.reemplazadas].find((q) => q.n === r.hoja);
    if (!h) throw new Error('Esa hoja ya no está en la prueba.');
    if (!vivo) return;
    navigator.vibrate?.(60);
    visor.hidden = true;
    caja.hidden = false;
    caja.addEventListener('dibujado', () => { caja.querySelector('[data-otra]').onclick = seguirMirando; });
    revisar(caja, p, h, { marcas: r.marcas.slice(0, h.cuantas), dudas: r.dudas.filter((i) => i < h.cuantas), G: r.G, base: r.base, dibujo: document.createElement('canvas') }, '<button type="button" class="grande" data-otra>Siguiente hoja</button>');
    d.scrollTo(0, 0);
  }

  function seguirMirando() {
    caja.hidden = true;
    caja.innerHTML = '';
    visor.hidden = false;
    vistas = [];
    if (camara) { mirando = true; mirar(); } else cartel.textContent = 'Elegí la foto de la próxima hoja.';
  }

  async function mirar() {
    clearTimeout(reloj);
    if (!vivo || !mirando) return;
    if (video.readyState >= 2 && !document.hidden) {
      const r = leer(video, video.videoWidth, video.videoHeight, 1920);
      if (r) {
        r.base = enderezar(lienzo, r);
        if (vistas.length && (vistas[0].hoja !== r.hoja || vistas[0].prueba !== r.prueba)) vistas = [];
        const antes = vistas.at(-1);
        vistas.push(r);
        cartel.textContent = 'Leyendo, no muevas el teléfono…';
        // Dos lecturas seguidas iguales. Si no se ponen de acuerdo, vale la que tiene menos dudas.
        const buena = antes?.marcas === r.marcas ? (antes.dudas.length < r.dudas.length ? antes : r) : null;
        if ((buena && (!buena.dudas.length || vistas.length >= 5)) || vistas.length >= 8) {
          try { await mostrar(buena ?? vistas.reduce((a, b) => (b.dudas.length < a.dudas.length ? b : a))); return; } catch (e) {
            if (e.sesion) { d.close(); falla(e); return; }
            aviso(e.message, true);
            vistas = [];
            mirando = true;
          }
        }
      } else cartel.textContent = 'Apuntá al cuadro de respuestas, con los cuatro cuadrados negros a la vista.';
    }
    reloj = setTimeout(mirar, 120);
  }

  d.querySelector('input').onchange = async (ev) => {
    const archivo = ev.target.files[0];
    ev.target.value = '';
    if (!archivo) return;
    const antes = mirando;
    mirando = false;
    try {
      const img = await createImageBitmap(archivo).catch(() => { throw new Error('No se pudo abrir esa foto.'); });
      const r = leer(img, img.width, img.height, 2000);
      if (!r) throw new Error('No se encontró el cuadro. Tienen que verse los cuatro cuadrados negros y la tira de casillas, con buena luz.');
      r.base = enderezar(lienzo, r);
      await mostrar(r);
    } catch (e) {
      if (e.sesion) { d.close(); falla(e); return; }
      aviso(e.message, true);
      if (antes) { mirando = true; mirar(); }
    }
  };

  d.showModal();
  (navigator.mediaDevices?.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false }) ?? Promise.reject(new Error()))
    .then(async (s) => {
      if (!vivo) { s.getTracks().forEach((t) => t.stop()); return; }
      camara = s;
      video.srcObject = s;
      await video.play();
      if (caja.hidden) { mirando = true; mirar(); }
    })
    .catch(() => { cartel.textContent = 'No se pudo usar la cámara. Dale permiso en el navegador o tocá Usar una foto.'; });
}

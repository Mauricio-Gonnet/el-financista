// Proyector: portada, tablero, respuestas, resultados y podio.
'use strict';

const ANCHO = 1600, ALTO = 900;
const codigo = (new URLSearchParams(location.search).get('g') || '').toUpperCase().replace(/[^A-Z]/g, '');
let P = null, info = {}, seguimiento = null;
let vista = '';
let vistos = {}; // pasos que ya mostró cada nave
let videoSaltado = null;

function ajustar() {
  const e = document.getElementById('escena');
  if (!e) return;
  const k = Math.min(innerWidth / ANCHO, innerHeight / ALTO);
  e.style.transform = `scale(${k}) translate(-50%, -50%)`;
}
addEventListener('resize', ajustar);

function escena(html) {
  app.innerHTML = `<div id="escena">${html}</div><div class="mando" id="mando"></div>`;
  ajustar();
}

const cab = (t, d) => `<div class="cab"><h1>${t}</h1><div>${d}</div></div>`;
const ronda = () => `<span>Ronda ${P.ronda}</span>`;

function sistema() {
  const r = [95, 140, 190, 245, 330, 425, 510, 590], t = [8, 13, 14, 11, 34, 28, 20, 20], a = [-38, 24, -14, 40, -20, 17, -33, 4];
  return `<svg class="astro" role="img" aria-label="El Sol y los ocho planetas en orden" width="690" height="600" viewBox="0 0 690 600"><circle cx="-10" cy="300" r="66" fill="#FFC247"/>${D.planetas.map((p, i) => {
    const x = -10 + r[i] * Math.cos(a[i] * Math.PI / 180), y = 300 + r[i] * Math.sin(a[i] * Math.PI / 180);
    const foto = D.imagenes[`planeta-${i + 1}`], lado = [24, 34, 38, 29, 92, 116, 58, 56][i];
    return `<circle cx="-10" cy="300" r="${r[i]}" fill="none" stroke="#54609A" stroke-width="1.5"/>${p.nombre === 'Saturno' && !foto ? `<ellipse cx="${x}" cy="${y}" rx="50" ry="13" fill="none" stroke="${p.color}" stroke-width="5" transform="rotate(-18 ${x} ${y})"/>` : ''}${foto ? `<image href="${esc(foto)}" x="${x - lado / 2}" y="${y - lado / 2}" width="${lado}" height="${lado}"/>` : `<circle cx="${x}" cy="${y}" r="${t[i]}" fill="${p.color}"/>`}<text x="${x}" y="${i ? (foto ? y + (p.nombre === 'Saturno' ? 30 : lado / 2) : y + t[i]) + 22 : y - 18}" text-anchor="middle" fill="#fff" font-size="19" font-weight="700" stroke="#131A3A" stroke-width="6" paint-order="stroke">${p.nombre}</text>`;
  }).join('')}</svg>`;
}

// ---------------------------------------------------------------- tablero
function celda(i) { // fila y columna, de 0 a 8; se avanza en el sentido de las agujas del reloj
  if (i <= 8) return [8, 8 - i];
  if (i <= 16) return [16 - i, 0];
  if (i <= 24) return [0, i - 16];
  return [i - 24, 8];
}

function casillero(c, i) {
  const [f, k] = celda(i), l = P.lugares[i], pos = `grid-row:${f + 1};grid-column:${k + 1}`;
  if (c.tipo !== 'lugar') return `<div class="cas ${i ? 'esp' : 'sol'}" style="${pos}"><div class="nom"><div>${c.nombre}${i ? '' : '<small>Salida</small>'}</div></div></div>`;
  return `<div class="cas" style="${pos}"><div class="f" style="background:${colorDe(c.tema)}">${c.tema}${l ? `<span style="background:${D.equipos[l.equipo].color}">${D.equipos[l.equipo].nombre}</span>` : ''}</div><div class="nom">${c.nombre}${l?.etapa ? `<span class="obras">${[1, 2, 3].slice(0, l.etapa).map((n) => etapa(n)).join('')}</span>` : ''}</div></div>`;
}

function lado() {
  const viaje = P.fase === 'tirar' || P.fase === 'responder';
  const renglones = P.ranking.map((id, n) => {
    const q = P.equipos[id], j = P.jugada[id];
    let der = `<b>${q.total}</b>`;
    if (viaje) {
      der = j ? `<span class="va">${D.casilleros[j.casillero].nombre}</span>${j.dados.map((x) => dado(x, 38)).join('')}` : '<span class="va">Tirando…</span>';
    } else if (j && P.fase === 'resultados') {
      der = `<span class="va">${marca(j.ok, j.respondio)}</span><b style="margin:0;width:62px;text-align:right">${q.total}</b>`;
    }
    return `<div class="ren"><span style="width:24px">${n + 1}</span>${nave(id)}<span>${esc(D.equipos[id].nombre)}</span>${der}</div>`;
  }).join('');
  return `<div class="tit"><h1>Ronda ${P.ronda}</h1><span>${viaje ? 'Tiran los dados' : `${rayo('#FFC247')} Energía`}</span></div>${renglones}
    <div class="leyenda">${[1, 2, 3].map((n) => `<span>${etapa(n, '#fff')} ${ETAPAS[n]}</span>`).join('')}</div>`;
}

function tablero() {
  if (vista !== 'tablero') {
    vista = 'tablero';
    escena(`<div class="tablero"><div id="cas" style="display:contents"></div><div class="centro">${sistema()}<div class="lado" id="lado"></div></div><div id="naves"></div></div>`);
  }
  document.getElementById('cas').innerHTML = D.casilleros.map(casillero).join('');
  document.getElementById('lado').innerHTML = lado();
  const capa = document.getElementById('naves');
  for (const id of Object.keys(P.equipos)) {
    if (!capa.querySelector(`[data-n="${id}"]`)) capa.insertAdjacentHTML('beforeend', `<div class="ficha-nave" data-n="${id}">${nave(id)}</div>`);
  }
  ubicar();
}

function ubicar() {
  const capa = document.getElementById('naves');
  if (!capa) return;
  const w = (ANCHO - 32 - 56) / 9, h = (ALTO - 32 - 56) / 9, por = {};
  for (const id of Object.keys(P.equipos)) (por[vistos[id] % 32] ??= []).push(id);
  for (const [i, ids] of Object.entries(por)) {
    const [f, k] = celda(Number(i));
    const salto = Math.min(28, (w - 48) / Math.max(1, ids.length - 1));
    ids.forEach((id, n) => {
      const lado = D.imagenes[`nave-${id}`] ? 48 : 38;
      const x = 16 + k * (w + 7) + w - lado - n * salto, y = 16 + f * (h + 7) + h - lado + 1;
      const ficha = capa.querySelector(`[data-n="${id}"]`);
      ficha.style.transform = `translate(${x}px, ${y}px)`;
      ficha.classList.toggle('derecha', i >= 16); // la nave mira hacia donde avanza
    });
  }
}

// Las naves avanzan de a un casillero.
setInterval(() => {
  if (!P) return;
  let cambio = false;
  for (const [id, q] of Object.entries(P.equipos)) {
    if (vistos[id] === undefined || vistos[id] > q.pasos) { vistos[id] = q.pasos; cambio = true; }
    if (vistos[id] < q.pasos) { vistos[id] = quieto.matches || vista !== 'tablero' ? q.pasos : vistos[id] + 1; cambio = true; }
  }
  if (cambio) ubicar();
}, 300);

// ---------------------------------------------------------------- pantallas
function portada() {
  const ids = Object.keys(P.equipos);
  if (info.video) {
    if (vista !== `portada${info.video}`) {
      vista = `portada${info.video}`;
      escena(`<div class="oscura inicio"><h1>Exploradores del Sistema Solar</h1><div class="dos">
        <div class="cine"><video src="${esc(info.video)}" ${info.video.startsWith('intro.mp4') ? 'poster="intro.jpg"' : ''} playsinline controls preload="metadata"></video><button class="sol" type="button">▶ Ver el video</button></div>
        <div class="entrada"><p>Escaneen el código o entren a <b>${esc(corta()).replace('/', '<wbr>/')}</b></p><div class="qr">${qr(direccion(codigo))}</div><p>y escriban<span class="codigo">${codigo}</span></p></div></div>
        <div class="presentes" id="presentes"></div></div>`);
      const v = app.querySelector('.cine video'), b = app.querySelector('.cine button');
      b.onclick = () => v.play();
      v.onplay = () => { b.hidden = true; };
      v.onpause = () => { b.hidden = false; };
      v.onended = () => v.load(); // vuelve a la imagen inicial
    }
  } else if (vista !== 'portada') {
    vista = 'portada';
    escena(`<div class="oscura">${sistema()}<div class="portada-texto"><h1>Exploradores del Sistema Solar</h1>
      <div class="entrada"><div class="qr">${qr(direccion(codigo))}</div><div>Escaneen el código o entren a<br><b>${esc(corta())}</b><br>y escriban<div class="codigo">${codigo}</div></div></div>
      <div class="presentes" id="presentes"></div></div></div>`);
  }
  document.getElementById('presentes').innerHTML = ids.length ? ids.map(equipo).join('') : '<span>Esperando a los equipos…</span>';
}

function video() {
  if (vista === `video${P.pantallaEn}`) return;
  vista = `video${P.pantallaEn}`;
  const esta = P.pantallaEn;
  escena(`<video id="video" src="${esc(info.video)}" playsinline></video><button class="saltar" id="saltar">Saltar video</button>`);
  const v = document.getElementById('video'), b = document.getElementById('saltar');
  const cerrar = () => { videoSaltado = esta; dibujar(); if (info.docente) control('mostrar', { pantalla: 'portada' }); };
  v.onended = v.onerror = cerrar;
  b.onclick = cerrar;
  v.play().catch(() => { // el navegador pide un toque antes de reproducir con sonido
    b.textContent = 'Reproducir video';
    b.onclick = () => { v.play(); b.textContent = 'Saltar video'; b.onclick = cerrar; };
  });
}

function respondiendo() {
  const ids = Object.keys(P.equipos), n = ids.filter((id) => P.jugada[id]?.respondio).length;
  if (vista !== 'responder') {
    vista = 'responder';
    escena(`${cab('Cada equipo responde en su teléfono', ronda())}<div class="respondiendo"><div class="reloj"><div><svg viewBox="0 0 340 340" aria-hidden="true"><circle cx="170" cy="170" r="150" fill="#FFC247" stroke="#C9D2E4" stroke-width="22"/><circle id="arco" cx="170" cy="170" r="150" fill="none" stroke="#131A3A" stroke-width="22" transform="rotate(-90 170 170)"/></svg><p><b id="seg"></b>segundos</p></div><span id="cuantos"></span></div><div class="fichas ${ids.length <= 4 ? 'pocos' : ''}" id="fichas"></div></div>`);
  }
  document.getElementById('cuantos').textContent = `${n} de ${ids.length} respondieron`;
  document.getElementById('fichas').innerHTML = ids.map((id) => {
    const r = P.jugada[id]?.respondio;
    return `<div class="ficha ${r ? 'lista' : ''}">${equipo(id)}<div class="gris">${D.casilleros[P.jugada[id].casillero].nombre}</div><div class="est">${r ? marca(true).replace('#0B6FA8', '#131A3A') + 'Respondió' : 'Pensando…'}</div></div>`;
  }).join('');
}

function que(id, j) {
  const h = j.hechos.filter((x) => !/^(Acertó|Respondió rápido)$/.test(x.texto));
  const cobros = h.filter((x) => x.texto.startsWith('Cobró'));
  const otros = h.filter((x) => !x.texto.startsWith('Cobró')).map((x) => x.texto + (x.texto.startsWith('Pagó') ? `: ${-x.n}` : ''));
  if (cobros.length) otros.push(cobros.length === 1 ? cobros[0].texto : `Cobró a ${cobros.length} equipos`);
  // Lo decidido en esta ronda es lo más nuevo: va primero.
  return esc(otros.reverse().slice(0, 2).join('. ')) || (j.ok ? 'Sumó por acertar' : 'Sin cambios');
}

function resultados() {
  vista = 'resultados';
  const bien = P.ranking.filter((id) => P.jugada[id]?.ok).length;
  escena(`${cab('Resultados de la ronda', `<span>Acertaron ${bien} de ${P.ranking.length}</span>${ronda()}`)}<div class="tabla ronda"><div class="enc"><span>Puesto</span><span></span><span>Equipo</span><span>Respuesta</span><span>Tiempo</span><span>Qué pasó</span><span class="d">Cambio</span><span class="d">Energía</span></div>${P.ranking.map((id, n) => {
    const j = P.jugada[id], antes = P.puestos.indexOf(id), m = P.ronda > 1 && antes >= 0 ? antes - n : 0;
    return `<div class="${n ? '' : 'primero'}"><span class="p">${n + 1}</span><span class="${m > 0 ? 'sube' : m < 0 ? 'baja' : 'gris'}">${m > 0 ? `▲ ${m}` : m < 0 ? `▼ ${-m}` : '='}</span>${equipo(id)}<span class="eq" style="font-size:31px">${marca(j.ok, j.respondio)}${j.ok ? 'Bien' : j.respondio ? 'Mal' : 'Sin responder'}</span><span>${seg(j.tiempo)}</span><span class="que">${que(id, j)}</span><span class="d">${signo(j.cambio)}</span><span class="t">${P.equipos[id].total}</span></div>`;
  }).join('')}</div><p class="pie">${P.ultima ? '¡Se completaron las vueltas al Sol! Ahora viene el podio.' : 'La energía cuenta la disponible más la invertida en lugares y construcciones.'}</p>`);
}

function comentario() {
  vista = 'comentario';
  const q = P.destacada;
  escena(`${cab(q.tema === 'General' ? 'Sistema Solar' : q.tema, ronda())}<div class="comenta"><h2>${esc(q.texto)}</h2><div class="r">${marca(true)}${esc(q.correcta)}</div><p>${esc(q.explica)}</p></div>`);
}

function final() {
  vista = 'final';
  if (P.pantalla === 'repaso' && P.falladas.length) {
    escena(`${cab('Para repasar', '<span>Lo que más costó</span>')}<div class="repaso">${P.falladas.map((q) => `<div style="border-top:10px solid ${colorDe(q.tema)}"><b>${esc(q.texto)}</b><span><strong>${esc(q.correcta)}.</strong> ${esc(q.explica)}</span></div>`).join('')}</div>`);
  } else if (P.pantalla === 'resultados') {
    escena(`${cab('Resultados finales', `<span>${P.ronda} rondas</span>`)}<div class="tabla final"><div class="enc"><span>Puesto</span><span>Equipo</span><span class="d">Aciertos</span><span class="d">Porcentaje</span><span class="d">Tiempo medio</span><span class="d">Energía</span></div>${P.ranking.map((id, n) => {
      const q = P.equipos[id];
      return `<div class="${n ? '' : 'primero'}"><span class="p">${n + 1}</span>${equipo(id)}<span class="d">${q.aciertos} de ${q.preguntas}</span><span class="d">${q.preguntas ? Math.round(q.aciertos / q.preguntas * 100) : 0} %</span><span class="d">${seg(q.medio)}</span><span class="t">${q.total}</span></div>`;
    }).join('')}</div><p class="pie">El puesto se define por la energía total.</p>`);
  } else {
    const altos = [430, 310, 220];
    escena(`<div class="oscura" style="flex-direction:column"><div class="cab" style="justify-content:center"><h1 style="font-size:58px;padding-top:26px">¡Misión cumplida!</h1></div><div class="podio">${[1, 0, 2].filter((n) => P.ranking[n]).map((n) => {
      const id = P.ranking[n], q = P.equipos[id];
      return `<div>${nave(id)}<span class="n">${esc(D.equipos[id].nombre)}</span><span class="m">${q.total} de energía, ${q.aciertos} aciertos</span><div class="esc" style="height:${altos[n]}px">${n + 1}</div></div>`;
    }).join('')}</div></div>`);
  }
}

function dibujar() {
  if (!P) return;
  if (P.fase === 'espera') {
    if (P.pantalla === 'video' && info.video && videoSaltado !== P.pantallaEn) video(); else portada();
  } else if (P.fase === 'tirar' || (P.fase === 'responder' && ahora() < P.inicia)) tablero();
  else if (P.fase === 'responder') respondiendo();
  else if (P.fase === 'resultados') {
    if (P.pantalla === 'tablero') tablero();
    else if (P.pantalla === 'pregunta' && P.destacada) comentario();
    else resultados();
  } else final();
  document.querySelector('.cartel')?.remove();
  if (P.pausa) document.getElementById('escena').insertAdjacentHTML('beforeend', '<div class="cartel">Pausa</div>');
  mando();
  tic();
}

/** Botones chicos sobre el proyector, solo si en esta computadora se entró como docente. */
async function control(que, extra = {}) {
  await hacer(null, () => api('control', { g: codigo, que, ...extra }));
  seguimiento.ya();
}
function mando() {
  const m = document.getElementById('mando');
  if (!m || !info.docente || vista.startsWith('video')) return;
  const b = [];
  if (P.fase === 'espera') {
    if (info.video) b.push(['Ver el video', 'mostrar', { pantalla: 'video' }]);
    if (Object.keys(P.equipos).length) b.push(['Empezar', 'ronda']);
  }
  if (P.fase === 'responder') b.push([P.pausa ? 'Seguir' : 'Pausar', 'pausa']);
  if (P.fase === 'resultados') {
    b.push(P.pantalla === 'tablero' ? ['Resultados', 'mostrar', { pantalla: 'resultados' }] : ['Tablero', 'mostrar', { pantalla: 'tablero' }]);
    b.push(P.ultima ? ['Ver el podio', 'terminar'] : [`Ronda ${P.ronda + 1}`, 'ronda']);
  }
  if (P.fase === 'fin') b.push(['Podio', 'mostrar', { pantalla: 'podio' }], ['Resultados', 'mostrar', { pantalla: 'resultados' }], ['Repaso', 'mostrar', { pantalla: 'repaso' }]);
  b.push(['Pantalla completa']);
  m.classList.add('activo');
  m.innerHTML = b.map(([t]) => `<button type="button">${t}</button>`).join('');
  m.querySelectorAll('button').forEach((el, i) => { el.onclick = () => (b[i][1] ? hacer(el, () => control(b[i][1], b[i][2])) : pantallaCompleta()); });
}

function tic() {
  if (!P) return;
  if (P.fase === 'responder' && vista === 'tablero' && !P.pausa && ahora() >= P.inicia) { dibujar(); return; }
  const s = document.getElementById('seg');
  if (!s || vista !== 'responder') return;
  const falta = Math.max(0, P.termina - (P.pausa || ahora())), largo = 2 * Math.PI * 150;
  s.textContent = Math.ceil(falta / 1000);
  document.getElementById('arco').setAttribute('stroke-dasharray', `${Math.min(1, falta / (P.cfg.segundos * 1000)) * largo} ${largo}`);
}
setInterval(tic, 200);
document.addEventListener('dblclick', pantallaCompleta);

function pedirCodigo(mensaje) {
  vista = 'codigo';
  escena(`${cab('Exploradores del Sistema Solar', '')}<div class="ingresar"><form><h1>Proyectar una partida</h1>${mensaje ? `<p style="font-size:26px">${esc(mensaje)}</p>` : ''}<label style="font-size:24px">Código de la partida<input type="text" name="g" maxlength="4" autocomplete="off" required style="text-transform:uppercase;font-size:44px;min-height:80px;letter-spacing:.15em"></label><button class="sol grande">Proyectar</button></form></div>`);
  app.querySelector('form').onsubmit = (ev) => { ev.preventDefault(); location.search = `?g=${encodeURIComponent(ev.target.g.value.toUpperCase())}`; };
}

api('datos').then((d) => {
  D = d;
  if (!codigo) { pedirCodigo(''); return; }
  seguimiento = seguir({ g: codigo }, (p, extra) => { P = p; info = extra; dibujar(); }, (e) => { P = null; pedirCodigo(e.message); });
}).catch((e) => { app.innerHTML = `<p class="cargando" style="color:#fff">${esc(e.message)}</p>`; });

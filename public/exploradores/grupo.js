// Teléfono del grupo: ingreso, dado, pregunta y resultado.
'use strict';

const LLAVE = (g) => `exploradores:${g}`;
let codigo = (new URLSearchParams(location.search).get('g') || '').toUpperCase().replace(/[^A-Z]/g, '');
let seguimiento = null;
let P = null, yo = null;
let elegida = null, enviada = false, rondaVista = 0;
let nombres = ['', '', '', ''];
let ingreso = null; // equipo que se está eligiendo
let ultima = '';

const recordar = (g, c) => { try { localStorage.setItem(LLAVE(g), c); } catch { /* sin almacenamiento */ } };
const recordada = (g) => { try { return localStorage.getItem(LLAVE(g)) || ''; } catch { return ''; } };
let clave = codigo ? recordada(codigo) : '';

const barra = (t) => `<header class="barra"><div class="quien">${t}</div></header>`;

function pedirCodigo(mensaje = '') {
  app.innerHTML = `${barra('Exploradores del Sistema Solar')}<form class="cuerpo"><h1>Entrar a la partida</h1>${mensaje ? `<p>${esc(mensaje)}</p>` : ''}
    <label>Código que muestra el proyector<input type="text" name="g" maxlength="4" autocomplete="off" autocapitalize="characters" required style="text-transform:uppercase;letter-spacing:.15em;font-weight:700"></label>
    <div class="abajo"><button class="sol grande">Seguir</button>${D ? manual('gris centrado') : ''}<a class="gris centrado" href="docente.html">Soy docente</a></div></form>`;
  app.querySelector('form').onsubmit = (ev) => {
    ev.preventDefault();
    codigo = ev.target.g.value.toUpperCase().replace(/[^A-Z]/g, '');
    if (!codigo) return;
    history.replaceState(null, '', `?g=${codigo}`);
    clave = recordada(codigo);
    empezar();
  };
}

function empezar() {
  seguimiento?.parar();
  ultima = '';
  seguimiento = seguir({ g: codigo, t: clave }, (p, d) => {
    P = p;
    yo = p.equipos[d.yo] ? d.yo : null;
    if (P.ronda !== rondaVista) { rondaVista = P.ronda; elegida = null; enviada = false; }
    dibujar();
  }, (e) => pedirCodigo(e.message));
}

// ---------------------------------------------------------------- ingreso
function dibujarIngreso() {
  const ocupados = (id) => P.equipos[id] && !P.equipos[id].liberado;
  if (P.fase === 'fin') { pedirCodigo('Esa partida ya terminó.'); seguimiento.parar(); return; }
  if (P.fase !== 'espera' && !Object.values(P.equipos).some((q) => q.liberado)) {
    app.innerHTML = `${barra(`Partida ${codigo}`)}<div class="cuerpo"><h1>La partida ya empezó</h1><p>Si este teléfono reemplaza a otro, pidan al docente que habilite su equipo.</p></div>`;
    return;
  }
  if (ingreso && document.getElementById('nombres')) return; // no borrar lo que están escribiendo
  if (ingreso && !ocupados(ingreso)) { dibujarNombres(); return; }
  app.innerHTML = `${barra('Exploradores del Sistema Solar')}<div class="cuerpo"><h1>Elijan su equipo</h1><div class="elegir">${Object.keys(P.previstos ?? D.equipos).map((id) => {
    const libre = P.fase === 'espera' ? !ocupados(id) : P.equipos[id]?.liberado;
    return `<button type="button" data-eq="${id}" ${libre ? '' : 'disabled'}>${nave(id)}<span>${esc(D.equipos[id].nombre)}${libre ? (P.previstos?.[id].tema ? `<small>${esc(P.previstos[id].tema)}</small>` : '') : '<small>Ocupado</small>'}</span></button>`;
  }).join('')}</div>${manual('gris centrado')}</div>`;
  app.querySelectorAll('[data-eq]').forEach((b) => {
    b.onclick = () => {
      ingreso = b.dataset.eq;
      if (P.equipos[ingreso]?.liberado) hacer(b, unir); else dibujarNombres();
    };
  });
}

function dibujarNombres() {
  const eq = D.equipos[ingreso];
  if (P.previstos) {
    const tema = P.previstos[ingreso].tema;
    app.innerHTML = `<header class="barra" style="background:${eq.color}">${nave(ingreso)}<div class="quien">${esc(eq.nombre)}</div></header>
      <form class="cuerpo" id="nombres"><h1>¿Son el equipo ${esc(eq.nombre)}?</h1>${tema ? `<p>Su tema: <b>${esc(tema)}</b></p>` : ''}<p class="gris">El docente ya cargó los nombres. Los van a ver al entrar.</p>
      <div class="abajo"><button class="sol grande">Sí, entrar a la partida</button><button type="button" class="enlace" id="otro">Elegir otro equipo</button></div></form>`;
    const f = document.getElementById('nombres');
    document.getElementById('otro').onclick = () => { ingreso = null; f.remove(); dibujarIngreso(); };
    f.onsubmit = (ev) => { ev.preventDefault(); hacer(f.querySelector('.sol'), unir); };
    return;
  }
  app.innerHTML = `<header class="barra" style="background:${eq.color}">${nave(ingreso)}<div class="quien">${esc(eq.nombre)}</div></header>
    <form class="cuerpo" id="nombres"><div><h1>¿Quiénes juegan?</h1><p class="gris">Nombre y apellido de cada integrante. Solo los ve el docente.</p></div>
    <div class="campos">${nombres.map((n, i) => `<label>Integrante ${i + 1}<input type="text" maxlength="60" autocomplete="off" autocapitalize="words" placeholder="Nombre y apellido" value="${esc(n)}"></label>`).join('')}</div>
    ${nombres.length < 8 ? '<button type="button" class="vacio" id="mas">Agregar integrante</button>' : ''}
    <div class="abajo"><button class="sol grande">Entrar a la partida</button><button type="button" class="enlace" id="otro">Elegir otro equipo</button></div></form>`;
  const f = document.getElementById('nombres');
  const leer = () => { nombres = [...f.querySelectorAll('input')].map((i) => i.value); };
  f.oninput = leer;
  document.getElementById('mas')?.addEventListener('click', () => { leer(); nombres.push(''); dibujarNombres(); [...document.querySelectorAll('#nombres input')].at(-1).focus(); });
  document.getElementById('otro').onclick = () => { leer(); ingreso = null; f.remove(); dibujarIngreso(); };
  f.onsubmit = (ev) => { ev.preventDefault(); leer(); hacer(f.querySelector('.sol'), unir); };
}

async function unir() {
  try {
    const r = await api('unir', { g: codigo, equipo: ingreso, nombres });
    clave = r.clave;
    recordar(codigo, clave);
    ingreso = null;
    app.innerHTML = '<p class="cargando">Entrando…</p>';
    empezar();
  } catch (e) {
    if (/ocupado/.test(e.message)) { ingreso = null; document.getElementById('nombres')?.remove(); dibujarIngreso(); }
    throw e;
  }
}

// ---------------------------------------------------------------- juego
const jugar = async (que, extra = {}) => { await api('jugar', { g: codigo, t: clave, que, ...extra }); await seguimiento.ya(); };

function cabecera() {
  const q = P.equipos[yo], eq = D.equipos[yo];
  const vuelta = Math.min(P.cfg.vueltas, Math.floor(q.pasos / 32) + 1);
  return `<header class="barra" style="background:${eq.color}">${nave(yo)}<div class="quien">${esc(eq.nombre)}<small>${P.ronda ? `Ronda ${P.ronda}, vuelta ${vuelta} de ${P.cfg.vueltas}` : `Partida ${codigo}`}</small></div>
    <div class="energia">${rayo()} ${q.energia}<small>disponible</small></div></header>${P.pausa ? '<div class="pausa">Partida en pausa</div>' : ''}`;
}

function destino(j) {
  const c = D.casilleros[j.casillero], l = P.lugares[j.casillero];
  let t = 'Casillero especial: si aciertan, ganan energía extra.';
  if (c.tipo === 'lugar') {
    if (!l) t = `Nadie lo exploró todavía. Si aciertan, pueden explorarlo por ${c.precio} de energía.`;
    else if (l.equipo === yo) t = l.etapa < 3 ? `Es de ustedes. Si aciertan, pueden construir ${['una sonda', 'un robot', 'una base'][l.etapa]}.` : 'Su base está completa. Si aciertan, produce energía.';
    else t = `Lo exploró ${esc(D.equipos[l.equipo].nombre)}. Si aciertan, pagan la mitad.`;
  }
  return `<div class="tarjeta"><div class="franja" style="background:${colorDe(c.tema)}">${c.tipo === 'lugar' ? c.tema : 'Especial'}</div><div class="dentro"><div class="lugar">${esc(c.nombre)}</div>${t}</div></div>`;
}

function dibujar() {
  if (!yo) { dibujarIngreso(); return; }
  const q = P.equipos[yo], j = P.jugada[yo];
  let cuerpo = '', tipo = P.fase;
  if (P.fase === 'espera') {
    cuerpo = `<h1>Ya están en la partida</h1><p>Miren el proyector. El docente empieza cuando estén todos los equipos.</p><div class="tarjeta"><div class="dentro"><b>Integrantes</b><br>${q.integrantes.map(esc).join('<br>')}</div></div>
      <div class="tarjeta"><div class="dentro"><b>Cómo se juega</b><br>Tiran, avanzan por el Sistema Solar y responden una pregunta. Si aciertan, ganan energía y pueden explorar el lugar.</div></div>`;
  } else if (P.fase === 'tirar' && !j) {
    cuerpo = `<h1 style="text-align:center">¡Les toca tirar!</h1><div class="dados">${Array.from({ length: P.cfg.dados }, (_, i) => dado(5 - i, 130)).join('')}</div><p style="text-align:center" class="gris">Están en ${esc(D.casilleros[q.pasos % 32].nombre)}.</p><div class="abajo"><p class="gris" style="text-align:center">Si no tiran, se tira solo en <b data-cuenta></b></p><button class="sol grande" id="tirar">Tirar ${P.cfg.dados > 1 ? 'los dados' : 'el dado'}</button></div>`;
  } else if (P.fase === 'tirar' || (P.fase === 'responder' && ahora() < P.inicia)) {
    tipo = 'viaje';
    cuerpo = `<h1 style="text-align:center">Avanzan ${j.hasta - j.desde}</h1><div class="dados rueda">${j.dados.map((n) => dado(n, 110)).join('')}</div>${j.vueltas ? '<p style="text-align:center"><b>¡Completaron una vuelta al Sol!</b></p>' : ''}${destino(j)}
      <div class="abajo"><p style="text-align:center;font-size:24px">${P.fase === 'tirar' ? 'Esperando a los demás equipos…' : 'La pregunta empieza en <b data-cuenta></b>'}</p></div>`;
  } else if (P.fase === 'responder') {
    const c = D.casilleros[j.casillero];
    const reloj = `<div><div class="tiempo"><span>${c.tipo === 'lugar' ? `${c.tema}, ` : ''}${esc(c.nombre)}</span><b data-cuenta></b></div><div class="linea"><i data-linea></i></div></div>`;
    if (j.respondio) {
      tipo = 'enviada';
      cuerpo = `${reloj}<h1>Respuesta enviada</h1><p>El resultado aparece cuando terminen todos los equipos.</p><div class="tarjeta"><div class="dentro">${esc(j.pregunta.texto)}<br><b>${esc(j.pregunta.opciones.find((o) => o.id === j.elegida)?.texto)}</b></div></div>`;
    } else {
      cuerpo = `${reloj}<h1 class="pregunta">${esc(j.pregunta.texto)}</h1><div class="opciones ${j.pregunta.tipo}">${j.pregunta.opciones.map((o) => `<button type="button" data-op="${o.id}" aria-pressed="${elegida === o.id}">${esc(o.texto)}</button>`).join('')}</div>
        <div class="abajo"><p class="gris">Pónganse de acuerdo antes de enviar: después no se puede cambiar.</p><button class="sol grande" id="enviar" ${elegida === null ? 'disabled' : ''}>Enviar respuesta</button></div>`;
    }
  } else if (P.fase === 'resultados') {
    cuerpo = resultado(q, j);
  } else {
    const puesto = P.ranking.indexOf(yo) + 1;
    cuerpo = `<h1>¡Terminó el viaje!</h1><div class="par"><div class="dato">Puesto<b>${puesto} de ${P.ranking.length}</b></div><div class="dato">Energía total<b>${q.total}</b></div><div class="dato">Aciertos<b>${q.aciertos} de ${q.preguntas}</b></div><div class="dato">Lugares<b>${q.lugares}</b></div></div><p>Miren el podio en el proyector.</p>`;
  }
  const html = cabecera() + `<div class="cuerpo">${cuerpo}</div>`;
  if (html === ultima) return;
  const arriba = tipo !== app.dataset.tipo;
  ultima = html;
  app.dataset.tipo = tipo;
  app.innerHTML = html;
  if (arriba) scrollTo(0, 0);
  const tirar = document.getElementById('tirar');
  if (tirar) tirar.onclick = () => hacer(tirar, () => jugar('tirar'));
  app.querySelectorAll('[data-op]').forEach((b) => {
    b.onclick = () => {
      elegida = Number(b.dataset.op);
      app.querySelectorAll('[data-op]').forEach((o) => o.setAttribute('aria-pressed', o === b));
      document.getElementById('enviar').disabled = false;
    };
  });
  const enviar = document.getElementById('enviar');
  if (enviar) enviar.onclick = () => responder(enviar);
  app.querySelectorAll('[data-si]').forEach((b) => { b.onclick = () => hacer(b, () => jugar('decidir', { si: b.dataset.si === '1' })); });
  tic();
}

function responder(boton) {
  if (enviada || elegida === null) return;
  enviada = true;
  hacer(boton, () => jugar('responder', { opcion: elegida }).catch((e) => { enviada = false; throw e; }));
}

function resultado(q, j) {
  const c = D.casilleros[j.casillero], puesto = P.ranking.indexOf(yo) + 1, o = j.oferta;
  let pie = '<p class="gris" style="text-align:center">Esperen la próxima ronda.</p>';
  if (o?.costo != null) {
    pie = `<div class="ofrece">${o.tipo === 'construir' ? etapa(o.etapa) : ''}<h2>${o.tipo === 'explorar' ? `¿Exploran ${esc(c.nombre)}?` : `¿Construyen ${['', 'una sonda', 'un robot', 'una base'][o.etapa]} en ${esc(c.nombre)}?`}</h2></div><p class="gris">${o.tipo === 'explorar' ? 'Los equipos que caigan ahí les van a pagar energía.' : 'Los demás van a pagar más al caer ahí.'} Lo que invierten sigue contando para el puesto.</p>
      <button class="sol grande" data-si="1">${o.tipo === 'explorar' ? 'Explorar' : 'Construir'} por ${o.costo}</button><button class="vacio" data-si="0">Ahora no</button>`;
  } else if (o?.tipo === 'esperar') {
    pie = `<p style="text-align:center">${esc(D.equipos[o.por].nombre)} respondió más rápido y decide primero si explora ${esc(c.nombre)}.</p>`;
  } else if (o?.tipo === 'ocupado') {
    pie = `<p style="text-align:center">${esc(D.equipos[o.por].nombre)} respondió más rápido y exploró ${esc(c.nombre)}.</p>`;
  } else if (j.decision === 'si') {
    pie = `<p style="text-align:center"><b>${esc(j.hechos.at(-1).texto)}.</b> Esperen la próxima ronda.</p>`;
  }
  const h = j.hechos.filter((x) => x.n !== null);
  return `<div class="veredicto">${marca(j.ok, j.respondio)}<div><h1>${j.ok ? '¡Bien!' : j.respondio ? 'Esta vez no' : 'Se terminó el tiempo'}</h1>${j.respondio ? `Respondieron en ${j.tiempo} ${j.tiempo === 1 ? 'segundo' : 'segundos'}` : 'No llegaron a responder'}</div></div>
    <div class="tarjeta"><div class="dentro"><span class="gris">${esc(j.solucion.texto)}</span><br><b>${esc(j.solucion.correcta)}.</b> ${esc(j.solucion.explica)}</div></div>
    ${h.length ? `<ul class="hechos">${h.map((x) => `<li><span>${esc(x.texto)}</span><b>${signo(x.n)}</b></li>`).join('')}</ul>` : ''}
    <div class="par"><div class="dato">Energía total<b>${q.total}</b></div><div class="dato">Puesto<b>${puesto} de ${P.ranking.length}</b></div></div><div class="abajo">${pie}</div>`;
}

/** Relojes: se actualizan sin volver a dibujar la pantalla. */
function tic() {
  if (!P || !yo) return;
  const viaje = app.dataset.tipo === 'viaje';
  if (viaje && P.fase === 'responder' && !P.pausa && ahora() >= P.inicia) { dibujar(); return; }
  const t = P.pausa || ahora();
  const fin = viaje ? P.inicia : P.termina;
  if (!fin) return;
  const s = Math.max(0, Math.ceil((fin - t) / 1000));
  app.querySelectorAll('[data-cuenta]').forEach((e) => { e.textContent = `${s} s`; });
  const l = app.querySelector('[data-linea]');
  if (l) l.style.width = `${Math.max(0, Math.min(100, (fin - t) / (P.cfg.segundos * 10)))}%`;
  // Si se acaba el tiempo con una opción marcada, se envía esa.
  if (P.fase === 'responder' && !viaje && !P.pausa && !enviada && elegida !== null && fin - t < 250) responder(document.getElementById('enviar'));
}
setInterval(tic, 200);

api('datos').then((d) => { D = d; if (codigo) empezar(); else pedirCodigo(); }).catch((e) => { app.innerHTML = `<p class="cargando">${esc(e.message)}</p>`; });

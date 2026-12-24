// Utilidades compartidas por el teléfono, el proyector y la planilla del docente.
'use strict';

const VERSION = '1.9';
const app = document.getElementById('app');
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const quieto = matchMedia('(prefers-reduced-motion: reduce)');
let D = null; // tablero: casilleros, planetas y equipos
let desfase = 0; // reloj del servidor menos el de este dispositivo

const ahora = () => Date.now() + desfase;

async function api(a, datos, parametros = {}) {
  const q = new URLSearchParams({ a, ...parametros });
  const op = datos ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(datos) } : {};
  let r, d;
  try {
    r = await fetch(`api.php?${q}`, { ...op, cache: 'no-store' });
    d = await r.json();
  } catch {
    throw Object.assign(new Error('No hay conexión. Probá de nuevo.'), { red: true });
  }
  if (!r.ok) throw Object.assign(new Error(d.error || 'Algo salió mal.'), d);
  return d;
}

let avisoT;
function aviso(texto, error = false) {
  const el = document.getElementById('aviso');
  el.textContent = texto;
  el.className = error ? 'error' : '';
  el.hidden = false;
  clearTimeout(avisoT);
  avisoT = setTimeout(() => { el.hidden = true; }, 4500);
}

/** Ejecuta una acción de un botón sin permitir el doble toque y muestra el error si falla. */
async function hacer(boton, fn) {
  if (boton) boton.disabled = true;
  try {
    return await fn();
  } catch (e) {
    aviso(e.message, true);
  } finally {
    if (boton) boton.disabled = false;
  }
}

/** Pregunta el estado todo el tiempo y avisa solo cuando cambia. */
function seguir(parametros, alCambiar, alPerder) {
  let v = 0, t, vivo = true, vuelta = 0, fallas = 0;
  async function ir() {
    clearTimeout(t);
    const mia = ++vuelta;
    const salida = Date.now();
    try {
      const d = await api('estado', null, { ...parametros, v });
      if (!vivo || mia !== vuelta) return;
      const llegada = Date.now();
      const nuevo = d.ahora - (salida + llegada) / 2;
      desfase = v === 0 || Math.abs(nuevo - desfase) > 1500 ? nuevo : desfase * 0.8 + nuevo * 0.2;
      fallas = 0;
      if (!d.igual) {
        if (d.app !== VERSION && sessionStorage.getItem('exp:recarga') !== d.app) {
          sessionStorage.setItem('exp:recarga', d.app);
          location.reload();
          return;
        }
        v = d.v;
        alCambiar(d.partida, d);
      }
    } catch (e) {
      if (!vivo || mia !== vuelta) return;
      if (e.falta || e.sesion) { vivo = false; alPerder(e); return; }
      if (++fallas === 3) aviso('Sin conexión. Reintentando…', true);
    }
    t = setTimeout(ir, document.hidden ? 4000 : 1200);
  }
  document.addEventListener('visibilitychange', () => { if (vivo && !document.hidden) ir(); });
  ir();
  return { ya: ir, reiniciar() { v = 0; return ir(); }, parar() { vivo = false; clearTimeout(t); } };
}

const nave = (id) => `<span class="nave ${D.imagenes[`nave-${id}`] ? 'foto' : ''}" style="background:${D.equipos[id].color}" aria-hidden="true">${D.imagenes[`nave-${id}`] ? `<img src="${esc(D.imagenes[`nave-${id}`])}" alt=""><i>${id}</i>` : id}</span>`;
const equipo = (id) => `<span class="eq">${nave(id)}<span>${esc(D.equipos[id].nombre)}</span></span>`;
const rayo = (c = 'currentColor') => `<svg class="rayo" viewBox="0 0 24 24" aria-hidden="true"><path d="M13.5 1.5L4 14h6.5L9 22.5 20 9.5h-7z" fill="${c}"/></svg>`;
const signo = (n) => (n > 0 ? `+${n}` : n < 0 ? `−${-n}` : '0');
const colorDe = (tema) => D.planetas.find((p) => p.nombre === tema)?.color || '#D5DDEE';
const seg = (n) => (n == null ? '–' : `${n} s`);

/** Bien, mal o sin responder: se distinguen por forma, no solo por color. */
function marca(ok, respondio = true) {
  const tipo = ok ? 0 : respondio ? 1 : 2;
  const fondo = ['<circle cx="14" cy="14" r="14" fill="#0B6FA8"/>', '<rect width="28" height="28" rx="5" fill="#B4400B"/>', '<circle cx="14" cy="14" r="14" fill="#5B6585"/>'][tipo];
  const dibujo = ['M7 14.5l5 5L21 9.5', 'M9 9l10 10M19 9L9 19', 'M14 7.5V14.5L18.5 17'][tipo];
  return `<svg class="ic" viewBox="0 0 28 28" aria-hidden="true">${fondo}<path d="${dibujo}" stroke="#fff" stroke-width="3.2" fill="none"/></svg>`;
}

function dado(n, tam = 110) {
  const p = { 1: [[1, 1]], 2: [[0, 0], [2, 2]], 3: [[0, 0], [1, 1], [2, 2]], 4: [[0, 0], [2, 0], [0, 2], [2, 2]], 5: [[0, 0], [2, 0], [1, 1], [0, 2], [2, 2]], 6: [[0, 0], [2, 0], [0, 1], [2, 1], [0, 2], [2, 2]] }[n] || [];
  return `<svg class="dado" width="${tam}" height="${tam}" viewBox="0 0 100 100" role="img" aria-label="Dado: ${n}"><rect x="3" y="3" width="94" height="94" rx="16" fill="#fff" stroke="#131A3A" stroke-width="5"/>${p.map(([x, y]) => `<circle cx="${26 + x * 24}" cy="${26 + y * 24}" r="8.5" fill="#131A3A"/>`).join('')}</svg>`;
}

const ETAPAS = ['', 'Sonda', 'Robot', 'Base'];
function etapa(n, c = '#131A3A') {
  if (D.imagenes[`etapa-${n}`]) return `<img class="obra" src="${esc(D.imagenes[`etapa-${n}`])}" alt="${ETAPAS[n]}">`;
  const d = ['', '<path d="M9 8h6v8H9zM1 9h6v6H1zM17 9h6v6h-6zM11 3h2v5h-2z"/>', '<path d="M5 9h11v6H5zM15 4h5v4h-5zM17 8h1v2h-1z"/><circle cx="6" cy="18" r="3"/><circle cx="12" cy="18" r="3"/><circle cx="18" cy="18" r="3"/>', '<path d="M2 20a10 10 0 0 1 20 0zM11 3h2v7h-2zM13 3l6 2-6 3z"/>'][n];
  return d ? `<svg viewBox="0 0 24 24" fill="${c}" role="img" aria-label="${ETAPAS[n]}">${d}</svg>` : '';
}

function qr(texto) {
  const q = qrcode(0, 'M');
  q.addData(texto);
  q.make();
  return q.createSvgTag({ cellSize: 4, margin: 0, scalable: true });
}

/** Pide el usuario del docente y sigue con lo que se estaba haciendo. */
function pedirClave(alEntrar) {
  app.innerHTML = `<header class="barra"><h1>Exploradores del Sistema Solar</h1></header><form class="panel angosto"><h2>Entrar como docente</h2><p class="gris">Es el mismo usuario y contraseña de la administración de El Financista.</p>
    <label>Usuario<input type="text" name="usuario" autocomplete="username" autocapitalize="none" required></label><label>Contraseña<input type="password" name="clave" autocomplete="current-password" required></label><button class="sol grande">Entrar</button></form>`;
  const f = app.querySelector('form');
  f.onsubmit = (ev) => {
    ev.preventDefault();
    hacer(f.querySelector('button'), async () => { await api('entrar', { usuario: f.usuario.value, clave: f.clave.value }); await alEntrar(); });
  };
}

const direccion = (codigo) => new URL(codigo ? `./?g=${codigo}` : './', location.href).href;
const corta = () => (location.host + new URL('./', location.href).pathname).replace(/\/$/, '');
const manual = (clase = '', texto = 'Manual del juego') => (D.manual ? `<a class="${clase}" href="${esc(D.manual)}" target="_blank" rel="noopener">${texto}</a>` : '');
/** El juego puede abrirse en financista.…/exploradores o en su propio subdominio exploradores.…, que apunta a esta misma carpeta. */
const financista = () => (location.hostname.startsWith('exploradores.') ? `https://${location.hostname.replace('exploradores.', 'financista.')}/admin.php` : '../admin.php');
/** Secciones de la administración de Exploradores. */
const menu = (aca) => `<nav class="menu" aria-label="Administración">${[['admin/', 'Inicio'], ['docente.html', 'Partidas'], ['clases.html', 'Grupos y notas'], [financista(), 'El Financista']].map(([d, t]) => `<a href="${d}" ${d === aca ? 'aria-current="page"' : ''}>${t}</a>`).join('')}</nav>`;
const pantallaCompleta = () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.())?.catch?.(() => {});

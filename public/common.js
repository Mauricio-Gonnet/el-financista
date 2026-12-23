// Utilidades compartidas entre el teléfono y la tele.
'use strict';

const API = 'api.php';
const APP_VERSION = '1.8';

/** Si el servidor ya tiene otra versión del juego, recarga la página una vez para tomarla. */
function checkAppVersion(server) {
  if (!server || server === APP_VERSION) return;
  try {
    const key = 'fin:reloaded-for';
    if (sessionStorage.getItem(key) === server) return;
    sessionStorage.setItem(key, server);
    location.reload();
  } catch { /* sin almacenamiento: no recargar para no entrar en un bucle */ }
}

// Imágenes que no existen: no se vuelven a pedir en cada actualización.
const MISSING = new Set();
function img(src, cls, fallback) {
  if (!src) return fallback || '';
  const abs = new URL(src, location.href).href;
  if (MISSING.has(abs)) return fallback || '';
  const fb = fallback ? `this.insertAdjacentHTML('afterend', ${JSON.stringify(fallback).replace(/"/g, '&quot;')});` : '';
  return `<img class="${cls || ''}" src="${src}" onerror="MISSING.add(this.src);${fb}this.remove()" alt="">`;
}

const BARRIO_COLORS = {
  celeste: '#4fc3f7', naranja: '#fb8c00', blanco_marco_negro: '#fafafa', verde: '#2e7d32',
  rojo_naranja: '#e64a19', amarillo: '#fdd835', rosado: '#ec407a', marron: '#795548',
};

async function api(params, body) {
  const url = API + '?' + new URLSearchParams(params).toString();
  const res = await fetch(url, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {});
  const json = await res.json().catch(() => ({ error: 'Respuesta inválida del servidor.' }));
  if (!res.ok || json.error) {
    const err = new Error(json.error || 'Error ' + res.status);
    err.status = res.status;
    throw err;
  }
  return json;
}

function money(n) {
  return 'N$ ' + Math.round(n).toLocaleString('es-UY');
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function slug(s) {
  return s.normalize('NFKD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
}

/** Juego de datos (tablero, empresas, tarjetas) con índices útiles. */
class GameData {
  constructor(d) {
    this.d = d;
    this.cells = {};
    d.tablero.forEach(c => { this.cells[c.n] = c; });
    this.companies = {};
    d.empresas.forEach(e => { this.companies[e.id] = e; });
    this.cards = {};
    ['fortuna', 'futuro'].forEach(deck => d.tarjetas[deck].forEach(c => { this.cards[c.id] = { ...c, mazo: deck }; }));
    this.files = d.img_files ? new Set(d.img_files) : null;
    this.custom = d.img_custom || {};
  }
  /** Dirección real de una imagen: la subida desde la administración, la del juego, o null si no hay. */
  url(path) {
    const name = path.replace(/^img\//, '');
    if (this.custom[name]) return `img/subidas/${name}?t=${this.custom[name]}`;
    if (this.files && !this.files.has(name)) return null;
    return path;
  }
  name(n) {
    const c = this.cells[n];
    if (c.tipo === 'empresa') return this.companies[c.ref].nombre;
    if (c.tipo === 'fortuna') return 'Fortuna';
    if (c.tipo === 'futuro') return 'Futuro';
    return c.nombre || String(n);
  }
  color(n) {
    const c = this.cells[n];
    if (c.tipo === 'lote') return BARRIO_COLORS[this.d.barrios[c.barrio].color] || '#999';
    if (c.tipo === 'empresa') return '#455a64';
    if (c.tipo === 'banco_acciones') return '#00695c';
    if (c.tipo === 'fortuna') return '#29b6f6';
    if (c.tipo === 'futuro') return '#d81b60';
    return '#6d4c41';
  }
  subtitle(n) {
    const c = this.cells[n];
    if (c.tipo === 'lote') return 'Barrio ' + c.barrio;
    if (c.tipo === 'empresa') return 'Empresa';
    if (c.tipo === 'banco_acciones') return '4 acciones de ' + money(c.valor_accion);
    return '';
  }
  price(n) {
    const c = this.cells[n];
    if (c.tipo === 'lote') return c.precio;
    if (c.tipo === 'empresa') return this.companies[c.ref].precio_compra;
    return c.precio || 0;
  }
  image(n) { return this.url(this.imagePath(n)); }
  imagePath(n) {
    const c = this.cells[n];
    const nn = String(n).padStart(2, '0');
    if (c.tipo === 'lote') return `img/lote-${nn}-${slug(c.nombre)}.jpg`;
    if (c.tipo === 'empresa') return `img/empresa-${nn}-${c.ref.replace(/_/g, '-')}.jpg`;
    if (c.tipo === 'banco_acciones') return 'img/banco-20-industrial-americano.jpg';
    if (c.tipo === 'fortuna') return 'img/dorso-fortuna.jpg';
    if (c.tipo === 'futuro') return 'img/dorso-futuro.jpg';
    return `img/casillero-${nn}-${slug(c.nombre || '')}.jpg`.replace('casillero-28-impuesto-a-las-ganancias-elevadas', 'casillero-28-impuesto');
  }
  cardImage(id) {
    const card = this.cards[id];
    const file = id === 'cobro_jugadores' ? 'cobro' : id.replace(/_/g, '-');
    return this.url(`img/${card.mazo}-${file}.jpg`);
  }
  /** Foto completa del lote en su estado actual: lote-04-vacio.jpg, lote-04-1casa.jpg … lote-04-palacio.jpg */
  lotStateImage(n, prop) {
    const nn = String(n).padStart(2, '0');
    let st = 'vacio';
    if (prop && prop.palace) st = 'palacio';
    else if (prop && prop.houses) st = prop.houses === 1 ? '1casa' : `${prop.houses}casas`;
    return this.url(`img/lote-${nn}-${st}.jpg`);
  }
  buildingImage(n, palace) {
    const c = this.cells[n];
    return this.url(`img/${palace ? 'palacio' : 'casa'}-${slug(c.barrio)}.png`);
  }
}

/**
 * Tarjeta visual de un casillero: imagen (si existe) con las casas o el palacio encima.
 * Si la imagen no está, muestra un fondo del color del barrio.
 */
function cellCard(gd, n, prop, opts = {}) {
  const c = gd.cells[n];
  const color = gd.color(n);
  const owner = opts.owner;
  let buildings = '';
  if (prop && c.tipo === 'lote') {
    if (prop.palace) {
      buildings = `<div class="plots palace"><div class="plot">${img(gd.buildingImage(n, true), '', palaceSvg(color))}</div></div>`;
    } else if (prop.houses > 0) {
      let h = '';
      for (let k = 0; k < prop.houses; k++) {
        h += `<div class="plot p${k + 1}">${img(gd.buildingImage(n, false), '', houseSvg(color))}</div>`;
      }
      buildings = `<div class="plots">${h}</div>`;
    }
  }
  const badge = prop && (prop.mortgaged || prop.pledged) ? `<div class="badge">${prop.mortgaged ? 'Hipotecada' : 'Con préstamo'}</div>` : '';
  return `
    <div class="cell-card ${opts.big ? 'big' : ''}" style="--c:${color}">
      <div class="cell-img">
        ${c.tipo === 'lote' ? lotSceneSvg(color, n) : `<div class="cell-ph"><span>${CELL_ICONS[c.tipo] || ''}</span>${esc(gd.name(n))}</div>`}${img(gd.image(n), 'bg')}
        ${buildings}${c.tipo === 'lote' ? img(gd.lotStateImage(n, prop), 'bg state') : ''}${badge}
      </div>
      <div class="cell-info">
        <div class="cell-num">${n}</div>
        <div>
          <div class="cell-name">${esc(gd.name(n))}</div>
          <div class="cell-sub">${esc(gd.subtitle(n))}${owner ? ` · de <b style="color:${owner.color}">${esc(owner.name)}</b>` : ''}</div>
        </div>
      </div>
    </div>`;
}

// ---------------------------------------------------------------- dado

const PIPS = { 1: [5], 2: [3, 7], 3: [3, 5, 7], 4: [1, 3, 7, 9], 5: [1, 3, 5, 7, 9], 6: [1, 3, 4, 6, 7, 9] };
function pipsHtml(v) {
  return (PIPS[v] || []).map(k => `<i style="grid-area:${Math.ceil(k / 3)}/${(k - 1) % 3 + 1}"></i>`).join('');
}
function dieHtml(v, cls = '', shown = v) {
  return `<span class="die ${cls}" data-v="${v}">${pipsHtml(shown)}</span>`;
}
function randomFace() { return 1 + Math.floor(Math.random() * 6); }

let diceRollingUntil = 0;
function diceHtml(dice) {
  if (!dice) return '';
  const rolling = Date.now() < diceRollingUntil;
  return `<span class="dice">${dice.map(v => rolling ? dieHtml(v, 'rolling', randomFace()) : dieHtml(v)).join('')}</span>`;
}

/**
 * Anima el dado cuando aparece una tirada nueva en los eventos.
 * big: muestra además un dado grande en el centro de la pantalla.
 * La primera llamada solo registra la última tirada (no anima al abrir la pantalla).
 */
let lastRollSeq = null;
function animateDice(events, big) {
  const rolls = (events || []).filter(e => e.type === 'roll');
  const last = rolls[rolls.length - 1];
  const seq = last ? last.seq : 0;
  if (lastRollSeq === null || seq <= lastRollSeq) { lastRollSeq = Math.max(lastRollSeq || 0, seq); return; }
  lastRollSeq = seq;
  const final = last.data && last.data.dice ? last.data.dice : [];
  const duration = 1200;
  diceRollingUntil = Date.now() + duration;
  let overlay = null;
  if (big && final.length) {
    document.querySelectorAll('.dice-overlay').forEach(o => o.remove());
    overlay = document.createElement('div');
    overlay.className = 'dice-overlay';
    overlay.innerHTML = final.map(v => dieHtml(v, 'big rolling', randomFace())).join('');
    document.body.appendChild(overlay);
  }
  const tick = setInterval(() => {
    const done = Date.now() >= diceRollingUntil;
    document.querySelectorAll('.die.rolling').forEach((d) => {
      d.innerHTML = pipsHtml(done ? Number(d.dataset.v) : randomFace());
      if (done) { d.classList.remove('rolling'); d.classList.add('landed'); }
    });
    if (done) {
      clearInterval(tick);
      if (overlay) setTimeout(() => overlay.remove(), 1600);
    }
  }, 80);
}

/** Sondea el estado cada segundo y llama a onState cuando cambia. */
function startPolling(params, onState, onError) {
  let v = -1;
  let stopped = false;
  async function tick() {
    if (stopped) return;
    try {
      const res = await api({ a: 'state', ...params(), v });
      if (!res.same) {
        checkAppVersion(res.app);
        v = res.v;
        onState(res);
      }
    } catch (e) {
      onError && onError(e);
    }
    setTimeout(tick, document.hidden ? 4000 : 1000);
  }
  tick();
  return { stop: () => { stopped = true; }, refresh: () => { v = -1; } };
}

function qrSvg(text, size = 220) {
  const qr = qrcode(0, 'M');
  qr.addData(text);
  qr.make();
  return qr.createSvgTag({ cellSize: Math.max(2, Math.floor(size / (qr.getModuleCount() + 8))), margin: 4, scalable: true });
}

function joinUrl(code) {
  return new URL('index.html?join=' + code, location.href).href;
}

// ---------------------------------------------------------------- tablero

const SHORT_NAMES = {
  seguros_estado: 'Bco. Seguros', ancap: 'ANCAP', frigorifico: 'Frigorífico', naviera: 'Naviera',
  ilpe: 'ILPE', cutcsa: 'CUTCSA', pluna: 'PLUNA',
};
const CELL_ICONS = { salida: '🏁', fortuna: '🍀', futuro: '⏳', oficina_reclutadora: '⛔', impuesto: '💸', banco_acciones: '🏦', empresa: '🏭' };

/** Posición de cada casillero en una grilla de 13 columnas por 9 filas, como el tablero original. */
function boardPos(n) {
  if (n === 0) return [9, 1];
  if (n <= 7) return [9 - n, 1];          // lado izquierdo, de abajo hacia arriba
  if (n === 8) return [1, 1];
  if (n <= 19) return [1, n - 7];          // arriba, de izquierda a derecha
  if (n === 20) return [1, 13];
  if (n <= 27) return [n - 19, 13];        // lado derecho, de arriba hacia abajo
  if (n === 28) return [9, 13];
  return [9, 41 - n];                       // abajo, de derecha a izquierda (39 junto a la Salida)
}

/**
 * Tablero digital: casilleros con color de barrio, dueño, casas o palacio y las fichas.
 * center es el HTML que va en el medio del tablero.
 */
/** Estilo del tablero digital: 'original' (como el tablero físico) o 'clasico' (cuadrado, texto hacia afuera). */
function boardStyle() { return localStorage.getItem('fin:boardstyle') || 'original'; }
function toggleBoardStyle() { localStorage.setItem('fin:boardstyle', boardStyle() === 'clasico' ? 'original' : 'clasico'); }
function boardStyleLabel() { return boardStyle() === 'clasico' ? 'Ver el tablero original' : 'Ver el tablero clásico'; }

function boardHtml(gd, g, center = '') {
  const classic = boardStyle() === 'clasico';
  const tokens = {};
  g.players.filter(p => !p.bankrupt).forEach(p => { (tokens[p.pos] = tokens[p.pos] || []).push(p); });
  const current = g.status === 'playing' ? g.players[g.turn] : null;
  let cells = '';
  for (let n = 0; n < 40; n++) {
    const c = gd.cells[n];
    const [row, col] = boardPos(n);
    const side = n === 0 || n === 8 || n === 20 || n === 28 ? 'corner' : n < 8 ? 'left' : n < 20 ? 'top' : n < 28 ? 'right' : 'bottom';
    const prop = g.props[n];
    const owner = prop ? g.players.find(p => p.id === prop.owner) : null;
    const name = c.tipo === 'empresa' ? SHORT_NAMES[c.ref] : c.tipo === 'banco_acciones' ? 'Bco. Industrial' : gd.name(n);
    const price = gd.price(n);
    let build = '';
    if (prop && prop.palace) build = '<span class="b-build">🏛️</span>';
    else if (prop && prop.houses) build = `<span class="b-build">${'🏠'.repeat(prop.houses)}</span>`;
    const icon = c.tipo !== 'lote' ? `<span class="b-icon">${CELL_ICONS[c.tipo] || ''}</span>` : '';
    const strip = c.tipo === 'lote' ? `<span class="b-strip" style="background:${gd.color(n)}"></span>` : '';
    const toks = (tokens[n] || []).map(p => `<span class="b-tok ${current && current.id === p.id ? 'cur' : ''}" style="background:${p.color}" title="${esc(p.name)}">${esc(p.name.slice(0, 1).toUpperCase())}</span>`).join('');
    const inner = `${strip}<span class="b-num">${n}</span>${icon}<span class="b-name">${esc(name)}</span>
      ${price && !prop ? `<span class="b-price">${money(price)}</span>` : ''}${build}
      ${owner ? `<span class="b-owner">${esc(owner.name)}</span>` : ''}`;
    cells += `<div class="b-cell ${side} c${n} ${g.lastCell === n ? 'last' : ''} ${prop && (prop.mortgaged || prop.pledged) ? 'mort' : ''}" style="grid-row:${row};grid-column:${col};${owner ? `--own:${owner.color}` : ''}" title="${esc(gd.name(n))}">
      ${classic ? `<div class="b-in">${inner}</div>` : inner}
      <span class="b-toks">${toks}</span>
    </div>`;
  }
  const deck = (k, icon, label) => `<div class="b-deck ${k}"><div class="b-cardback"><span>${icon}</span><b>${label}</b></div></div>`;
  const logo = `<div class="b-deco">${deck('fortuna', '🍀', 'FORTUNA')}${classic ? '<div class="b-logo">EL FINANCISTA</div>' : ''}${deck('futuro', '⏳', 'FUTURO')}</div>`;
  return `<div class="board ${classic ? 'classic' : ''}">${cells}<div class="b-center">${logo}${center}</div></div>`;
}

// ---------------------------------------------------------------- sonido

const MONEY_EVENTS = ['rent', 'buy', 'build', 'tax', 'pay', 'transfer', 'receive', 'salida', 'mortgage', 'unmortgage', 'policy'];
const AUDIO = { ctx: null };

/** Sonido de caja registradora, sintetizado (no necesita archivos). */
function cashRegister() {
  try {
    if (!AUDIO.ctx) AUDIO.ctx = new (window.AudioContext || window.webkitAudioContext)();
    const ctx = AUDIO.ctx;
    if (ctx.state === 'suspended') ctx.resume();
    const t = ctx.currentTime + 0.02;
    // "ka": golpe del cajón
    const len = 0.12;
    const buf = ctx.createBuffer(1, Math.floor(ctx.sampleRate * len), ctx.sampleRate);
    const d = buf.getChannelData(0);
    for (let i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / d.length, 3);
    const noise = ctx.createBufferSource();
    noise.buffer = buf;
    const bp = ctx.createBiquadFilter();
    bp.type = 'bandpass'; bp.frequency.value = 1800; bp.Q.value = 1.2;
    const ng = ctx.createGain();
    ng.gain.value = 0.6;
    noise.connect(bp).connect(ng).connect(ctx.destination);
    noise.start(t);
    // "ching": campanita con dos notas
    [[2093, 0.10], [2637, 0.16], [3136, 0.16]].forEach(([f, dt]) => {
      const o = ctx.createOscillator();
      const g = ctx.createGain();
      o.type = 'sine';
      o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, t + dt);
      g.gain.exponentialRampToValueAtTime(0.25, t + dt + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, t + dt + 0.9);
      o.connect(g).connect(ctx.destination);
      o.start(t + dt);
      o.stop(t + dt + 1);
    });
  } catch { /* sin sonido */ }
}
// Los navegadores solo permiten sonido después de un toque: lo habilitamos con el primero.
document.addEventListener('pointerdown', () => {
  try {
    if (!AUDIO.ctx) AUDIO.ctx = new (window.AudioContext || window.webkitAudioContext)();
    if (AUDIO.ctx.state === 'suspended') AUDIO.ctx.resume();
  } catch { /* sin sonido */ }
});

// ---------------------------------------------------------------- lote ilustrado

/** Escena del lote dibujada (se usa mientras no estén las fotos generadas). */
function lotSceneSvg(color, n) {
  // Siluetas de fondo distintas según el casillero, para que no se vean todas iguales.
  let skyline = '';
  let x = 0;
  let seed = n * 7 + 3;
  const rnd = () => { seed = (seed * 9301 + 49297) % 233280; return seed / 233280; };
  while (x < 320) {
    const w = 18 + rnd() * 30;
    const h = 20 + rnd() * 45;
    skyline += `<rect x="${x.toFixed(1)}" y="${(92 - h).toFixed(1)}" width="${w.toFixed(1)}" height="${h.toFixed(1)}" fill="#9fb3c8" opacity="${(0.55 + rnd() * 0.3).toFixed(2)}"/>`;
    x += w + 2;
  }
  return `<svg class="scene" viewBox="0 0 320 180" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
    <defs><linearGradient id="sky${n}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#bfe3f7"/><stop offset="1" stop-color="#eaf6fb"/></linearGradient></defs>
    <rect width="320" height="180" fill="url(#sky${n})"/>
    <circle cx="270" cy="28" r="14" fill="#ffe082"/>
    ${skyline}
    <rect y="90" width="320" height="90" fill="#9ccc65"/>
    <rect y="150" width="320" height="30" fill="#78909c"/>
    <rect y="146" width="320" height="5" fill="#cfd8dc"/>
    <g fill="#eceff1">${[10, 60, 110, 160, 210, 260, 310].map(px => `<rect x="${px}" y="163" width="24" height="3"/>`).join('')}</g>
    <polygon points="98,98 222,98 248,144 72,144" fill="#7cb342" stroke="${color}" stroke-width="3"/>
    <g fill="#2e7d32">${[20, 44, 280, 302].map(px => `<circle cx="${px}" cy="110" r="11"/><rect x="${px - 2}" y="112" width="4" height="16" fill="#6d4c41"/>`).join('')}</g>
  </svg>`;
}

function houseSvg(roof) {
  return `<svg class="bld" viewBox="0 0 60 56" aria-hidden="true">
    <ellipse cx="30" cy="53" rx="24" ry="3" fill="rgba(0,0,0,.25)"/>
    <rect x="9" y="24" width="42" height="28" fill="#fff8e1" stroke="#5d4037" stroke-width="1.5"/>
    <polygon points="4,26 30,5 56,26" fill="${roof}" stroke="#5d4037" stroke-width="1.5"/>
    <rect x="25" y="34" width="10" height="18" fill="#8d6e63"/>
    <rect x="13" y="30" width="9" height="8" fill="#81d4fa" stroke="#5d4037"/>
    <rect x="38" y="30" width="9" height="8" fill="#81d4fa" stroke="#5d4037"/>
    <rect x="40" y="8" width="5" height="10" fill="#8d6e63"/>
  </svg>`;
}

function palaceSvg(accent) {
  let win = '';
  for (let r = 0; r < 6; r++) for (let c = 0; c < 4; c++) win += `<rect x="${24 + c * 14}" y="${30 + r * 14}" width="7" height="9" fill="#b3e5fc"/>`;
  return `<svg class="bld palace" viewBox="0 0 110 130" aria-hidden="true">
    <ellipse cx="55" cy="126" rx="50" ry="4" fill="rgba(0,0,0,.25)"/>
    <rect x="16" y="22" width="78" height="104" fill="#f5f0e1" stroke="#5d4037" stroke-width="2"/>
    <rect x="12" y="16" width="86" height="8" fill="${accent}" stroke="#5d4037" stroke-width="1.5"/>
    <polygon points="38,16 55,2 72,16" fill="${accent}" stroke="#5d4037" stroke-width="1.5"/>
    ${win}
    <rect x="46" y="110" width="18" height="16" fill="#6d4c41"/>
    <rect x="4" y="96" width="14" height="30" fill="#fff8e1" stroke="#5d4037"/>
    <rect x="92" y="96" width="14" height="30" fill="#fff8e1" stroke="#5d4037"/>
  </svg>`;
}

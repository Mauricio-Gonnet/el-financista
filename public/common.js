// Utilidades compartidas entre el teléfono y la tele.
'use strict';

const API = 'api.php';
const APP_VERSION = '1.9';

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
      if (overlay) setTimeout(() => overlay.remove(), 500);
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
    const toks = (tokens[n] || []).map(p => `<span class="b-tok ${current && current.id === p.id ? 'cur' : ''} ${isWalking(p.id) ? 'walking' : ''}" data-pid="${esc(p.id)}" style="background:${p.color}" title="${esc(p.name)}">${p.bot ? '🤖' : esc(p.name.slice(0, 1).toUpperCase())}</span>`).join('');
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

// ---------------------------------------------------------------- v1.9: animaciones de la partida

/** Más sonidos sintetizados: aviso de turno, obra y carta. */
function tone(freqs, opts = {}) {
  try {
    if (!AUDIO.ctx) AUDIO.ctx = new (window.AudioContext || window.webkitAudioContext)();
    const ctx = AUDIO.ctx;
    if (ctx.state === 'suspended') ctx.resume();
    const t0 = ctx.currentTime + 0.02;
    freqs.forEach(([f, dt, len], k) => {
      const o = ctx.createOscillator();
      const g = ctx.createGain();
      o.type = opts.type || 'sine';
      o.frequency.value = f;
      g.gain.setValueAtTime(0.0001, t0 + dt);
      g.gain.exponentialRampToValueAtTime(opts.vol || 0.22, t0 + dt + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, t0 + dt + (len || 0.4));
      o.connect(g).connect(ctx.destination);
      o.start(t0 + dt);
      o.stop(t0 + dt + (len || 0.4) + 0.05);
    });
  } catch { /* sin sonido */ }
}
function turnChime() { tone([[784, 0, 0.35], [988, 0.14, 0.35], [1319, 0.28, 0.6]]); }
function warnBeep() { tone([[880, 0, 0.15], [880, 0.22, 0.15]], { type: 'square', vol: 0.08 }); }
function flipSound() { tone([[520, 0, 0.08], [780, 0.06, 0.12]], { type: 'triangle', vol: 0.12 }); }
/** Martillazos y serrucho, para la obra en vivo. */
function constructionSound() {
  try {
    if (!AUDIO.ctx) AUDIO.ctx = new (window.AudioContext || window.webkitAudioContext)();
    const ctx = AUDIO.ctx;
    if (ctx.state === 'suspended') ctx.resume();
    const t0 = ctx.currentTime + 0.02;
    [0, 0.28, 0.56, 1.1, 1.38].forEach((dt) => {
      const len = 0.09;
      const buf = ctx.createBuffer(1, Math.floor(ctx.sampleRate * len), ctx.sampleRate);
      const d = buf.getChannelData(0);
      for (let i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / d.length, 6);
      const src = ctx.createBufferSource();
      src.buffer = buf;
      const lp = ctx.createBiquadFilter();
      lp.type = 'lowpass'; lp.frequency.value = 900;
      const g = ctx.createGain();
      g.gain.value = 0.9;
      src.connect(lp).connect(g).connect(ctx.destination);
      src.start(t0 + dt);
      const o = ctx.createOscillator();
      const og = ctx.createGain();
      o.frequency.setValueAtTime(180, t0 + dt);
      o.frequency.exponentialRampToValueAtTime(60, t0 + dt + 0.12);
      og.gain.setValueAtTime(0.35, t0 + dt);
      og.gain.exponentialRampToValueAtTime(0.0001, t0 + dt + 0.14);
      o.connect(og).connect(ctx.destination);
      o.start(t0 + dt);
      o.stop(t0 + dt + 0.15);
    });
  } catch { /* sin sonido */ }
}

/** Fichas que están caminando: no se dibujan en su casillero hasta que llegan. */
const WALKING = {};
function isWalking(pid) { return WALKING[pid] && Date.now() < WALKING[pid]; }
/** true mientras hay animaciones pendientes (para no adelantar la carta antes de que llegue la ficha). */
function fxBusy() { return FX.busy || Object.keys(WALKING).some(isWalking); }

/** Cola de animaciones: se muestran una detrás de otra, en el orden en que pasaron. */
const FX = { seq: null, queue: [], busy: false };
function fxPush(fn) {
  FX.queue.push(fn);
  if (!FX.busy) fxNext();
}
function fxNext() {
  const fn = FX.queue.shift();
  if (!fn) {
    FX.busy = false;
    if (typeof window.fxIdle === 'function') window.fxIdle();
    return;
  }
  FX.busy = true;
  let ms = 0;
  try { ms = fn() || 0; } catch { ms = 0; }
  setTimeout(fxNext, ms);
}
const DICE_MS = 1750;
const STEP_MS = 230;

/**
 * Procesa los eventos nuevos y arma las animaciones.
 * ctx: { tv: true } en la tele; { me: id } en el teléfono.
 * Hay que llamarla ANTES de dibujar (para esconder la ficha que va a caminar) y las animaciones
 * arrancan después, cuando el tablero ya está en pantalla.
 */
function fxEvents(gd, res, ctx) {
  const evs = res.events || [];
  const lastSeq = evs.length ? evs[evs.length - 1].seq : 0;
  if (FX.seq === null) { FX.seq = lastSeq; return; }
  const fresh = evs.filter(e => e.seq > FX.seq);
  FX.seq = Math.max(FX.seq, lastSeq);
  if (!fresh.length) return;
  const players = res.game.players;
  const name = id => (players.find(p => p.id === id) || {}).name || '';
  fresh.forEach((e) => {
    const d = e.data || {};
    if (e.type === 'roll' && d.player !== undefined && d.from !== undefined) {
      const steps = (d.to - d.from + 40) % 40;
      WALKING[d.player] = Date.now() + DICE_MS + steps * STEP_MS + 400;
      fxPush(() => DICE_MS);
      fxPush(() => walkToken(d.player, d.from, steps, players));
    } else if (e.type === 'card' && d.card) {
      if (ctx.tv || d.player === ctx.me) fxPush(() => flipCard(gd, d.card));
    } else if ((e.type === 'build' || (e.type === 'buy' && (d.houses || d.palace))) && d.cell !== undefined) {
      if (ctx.tv || d.player === ctx.me) fxPush(() => liveBuild(gd, d, name(d.player)));
    }
    let flow = moneyFlow(e);
    // En el teléfono, "cobra de cada jugador": si no cobro yo, veo salir mis billetes.
    if (flow && flow.all && !ctx.tv && flow.to !== ctx.me) flow = { from: ctx.me, to: flow.to, amount: flow.amount };
    if (flow && (ctx.tv || flow.from === ctx.me || flow.to === ctx.me)) {
      fxPush(() => flyMoney(flow, ctx));
    }
  });
}

/** De dónde a dónde va la plata en un evento: id de jugador, 'bank' o 'all' (todos los demás). */
function moneyFlow(e) {
  const d = e.data || {};
  const amount = d.amount || d.moneyFrom || d.moneyTo || 0;
  if (e.type === 'trade') {
    if (d.moneyFrom) return { from: d.from, to: d.to, amount: d.moneyFrom };
    if (d.moneyTo) return { from: d.to, to: d.from, amount: d.moneyTo };
    return null;
  }
  if (!amount) return null;
  if (d.from && d.to) return { from: d.from, to: d.to, amount };
  if (d.flow === 'out') return { from: d.player, to: 'bank', amount };
  if (d.flow === 'in') return { from: 'bank', to: d.player, amount };
  if (d.flow === 'all') return { from: 'all', to: d.player, amount, all: true };
  return null;
}

function cellRect(n) {
  const el = document.querySelector(`.board .b-cell.c${n}`);
  return el ? el.getBoundingClientRect() : null;
}

/** La ficha avanza casillero por casillero. Devuelve cuánto dura. */
function walkToken(pid, from, steps, players) {
  const p = players.find(x => x.id === pid);
  const start = cellRect(from);
  if (!p || !start || steps <= 0) { delete WALKING[pid]; revealToken(pid); return 0; }
  const tok = document.createElement('div');
  tok.className = 'walker';
  tok.style.background = p.color;
  tok.textContent = p.bot ? '🤖' : p.name.slice(0, 1).toUpperCase();
  const size = Math.max(18, Math.min(46, start.width * 0.55));
  tok.style.width = tok.style.height = size + 'px';
  tok.style.fontSize = (size * 0.5) + 'px';
  const place = (r) => {
    tok.style.left = (r.left + r.width / 2 - size / 2) + 'px';
    tok.style.top = (r.top + r.height / 2 - size / 2) + 'px';
  };
  place(start);
  document.body.appendChild(tok);
  for (let k = 1; k <= steps; k++) {
    setTimeout(() => {
      const r = cellRect((from + k) % 40);
      if (r) place(r);
      tok.classList.remove('hop');
      void tok.offsetWidth;
      tok.classList.add('hop');
      if (k === steps) setTimeout(() => { tok.remove(); delete WALKING[pid]; revealToken(pid); }, STEP_MS + 120);
    }, k * STEP_MS);
  }
  return steps * STEP_MS + 350;
}
function revealToken(pid) {
  document.querySelectorAll(`.b-tok[data-pid="${CSS.escape(pid)}"]`).forEach(t => t.classList.remove('walking'));
}

/** La carta de Fortuna o Futuro aparece boca abajo y se da vuelta. */
function flipCard(gd, id) {
  const c = gd.cards[id];
  if (!c) return 0;
  document.querySelectorAll('.card-overlay').forEach(o => o.remove());
  const ov = document.createElement('div');
  ov.className = 'card-overlay';
  const back = gd.url(`img/dorso-${c.mazo}.jpg`);
  ov.innerHTML = `<div class="flip ${c.mazo}">
    <div class="flip-face flip-back">${back ? `<img src="${back}" alt="">` : ''}<span>${c.mazo === 'fortuna' ? '🍀 FORTUNA' : '⏳ FUTURO'}</span></div>
    <div class="flip-face flip-front">${img(gd.cardImage(id), 'flip-img')}<div class="flip-body"><small>${c.mazo === 'fortuna' ? '🍀 Fortuna' : '⏳ Futuro'}</small><b>${esc(c.titulo)}</b><p>${esc(c.texto)}</p></div></div>
  </div>`;
  ov.onclick = () => ov.remove();
  document.body.appendChild(ov);
  setTimeout(() => { ov.classList.add('turned'); flipSound(); }, 700);
  setTimeout(() => ov.classList.add('leaving'), 4800);
  setTimeout(() => ov.remove(), 5400);
  return 2600;
}

/** Obra en vivo: la foto del lote pasa del estado anterior al nuevo. */
function liveBuild(gd, d, who) {
  const before = d.before || { houses: 0, palace: false };
  const after = { houses: d.houses || 0, palace: !!d.palace };
  const a = gd.lotStateImage(d.cell, before);
  const b = gd.lotStateImage(d.cell, after);
  const label = after.palace ? 'Palacio' : `${after.houses} ${after.houses === 1 ? 'casa' : 'casas'}`;
  document.querySelectorAll('.build-overlay').forEach(o => o.remove());
  const ov = document.createElement('div');
  ov.className = 'build-overlay';
  ov.innerHTML = `<div class="build-box">
    <div class="build-pics">${a ? `<img class="b-old" src="${a}" alt="">` : ''}${b ? `<img class="b-new" src="${b}" alt="">` : `<div class="b-new b-emoji">${after.palace ? '🏛️' : '🏠'.repeat(Math.max(1, after.houses))}</div>`}
      <div class="dust"></div><div class="crane">🏗️</div></div>
    <div class="build-cap"><b>${esc(gd.name(d.cell))}</b> · ${esc(label)}${who ? ` · obra de ${esc(who)}` : ''}</div>
  </div>`;
  ov.onclick = () => ov.remove();
  document.body.appendChild(ov);
  constructionSound();
  setTimeout(() => ov.classList.add('done'), 1500);
  setTimeout(() => ov.classList.add('leaving'), 4200);
  setTimeout(() => ov.remove(), 4800);
  return 2200;
}

/** Billetes que vuelan de quien paga a quien cobra. */
function flyMoney(flow, ctx) {
  const pt = (who, fallbackY) => {
    let el = null;
    if (who === 'bank') el = document.querySelector('[data-bank]');
    else if (ctx.tv) el = document.querySelector(`[data-pid-row="${CSS.escape(who)}"]`);
    else if (who === ctx.me) el = document.getElementById('mymoney');
    if (el) {
      const r = el.getBoundingClientRect();
      if (r.width) return [r.left + r.width / 2, r.top + r.height / 2];
    }
    return [window.innerWidth / 2, fallbackY * window.innerHeight];
  };
  const sources = flow.from === 'all'
    ? [...document.querySelectorAll('[data-pid-row]')].filter(el => el.dataset.pidRow !== flow.to).map(el => { const r = el.getBoundingClientRect(); return [r.left + r.width / 2, r.top + r.height / 2]; })
    : [pt(flow.from, flow.from === 'bank' ? 0.45 : 0.75)];
  if (!sources.length) sources.push([window.innerWidth / 2, window.innerHeight * 0.75]);
  const [tx, ty] = pt(flow.to, flow.to === 'bank' ? 0.45 : 0.75);
  const n = Math.min(8, 3 + Math.floor(Math.log10(Math.max(10, flow.amount))));
  const label = document.createElement('div');
  label.className = 'fly-amount';
  label.textContent = money(flow.amount);
  label.style.left = tx + 'px';
  label.style.top = ty + 'px';
  sources.forEach(([sx, sy], si) => {
    for (let k = 0; k < n; k++) {
      const b = document.createElement('div');
      b.className = 'bill';
      b.textContent = '💵';
      b.style.left = sx + 'px';
      b.style.top = sy + 'px';
      document.body.appendChild(b);
      const delay = k * 90 + si * 60;
      const midX = (sx + tx) / 2 + (Math.random() - 0.5) * 120;
      const midY = Math.min(sy, ty) - 60 - Math.random() * 60;
      b.animate([
        { transform: 'translate(-50%,-50%) scale(.6) rotate(0deg)', left: sx + 'px', top: sy + 'px', opacity: 0 },
        { opacity: 1, offset: 0.1 },
        { transform: 'translate(-50%,-50%) scale(1.1) rotate(180deg)', left: midX + 'px', top: midY + 'px', offset: 0.5 },
        { transform: 'translate(-50%,-50%) scale(.7) rotate(360deg)', left: tx + 'px', top: ty + 'px', opacity: 0.2 },
      ], { duration: 900, delay, easing: 'ease-in-out', fill: 'forwards' });
      setTimeout(() => b.remove(), 900 + delay + 50);
    }
  });
  setTimeout(() => { document.body.appendChild(label); setTimeout(() => label.remove(), 1400); }, 700);
  return 700;
}

// ---------------------------------------------------------------- v1.9: reloj por turno

/** Diferencia entre el reloj del servidor y el del dispositivo, en segundos. */
let CLOCK_SKEW = 0;
function syncClock(res) { if (res && res.now) CLOCK_SKEW = res.now - Date.now() / 1000; }
function timeLeft(g) {
  if (!g || g.status !== 'playing' || !g.turnSeconds || !g.turnStarted) return null;
  return Math.ceil(g.turnStarted + g.turnSeconds - (Date.now() / 1000 + CLOCK_SKEW));
}
function timerHtml(g) {
  const cur = g.players[g.turn];
  if (cur && cur.bot) return '';
  const left = timeLeft(g);
  return left === null ? '' : `<span class="timer ${left <= 10 ? 'low' : ''}" data-timer>${fmtClock(left)}</span>`;
}
function fmtClock(s) {
  if (s <= 0) return '⏰ 0:00';
  return `⏱ ${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}
/** Actualiza los relojes en pantalla cada segundo. onTick(left) se llama con los segundos que quedan. */
function startTimerLoop(getGame, onTick) {
  setInterval(() => {
    const g = getGame();
    const left = timeLeft(g);
    document.querySelectorAll('[data-timer]').forEach((el) => {
      el.textContent = left === null ? '' : fmtClock(left);
      el.classList.toggle('low', left !== null && left <= 10);
      el.classList.toggle('over', left !== null && left <= 0);
    });
    if (onTick && left !== null) onTick(left);
  }, 1000);
}

// ---------------------------------------------------------------- v1.9: resumen final

function summaryHtml(gd, res) {
  const g = res.game;
  const st = g.stats || {};
  const hist = st.worth || [];
  const players = g.players;
  let chart = '';
  if (hist.length >= 2) {
    const W = 640, H = 260, L = 64, R = 90, T = 14, B = 30;
    const maxV = Math.max(1, ...hist.flatMap(h => Object.values(h.w)));
    const x = k => L + (k / (hist.length - 1)) * (W - L - R);
    const y = v => T + (1 - Math.max(0, v) / maxV) * (H - T - B);
    const ticks = [0, 0.25, 0.5, 0.75, 1].map(f => Math.round(maxV * f));
    const grid = ticks.map(v => `<line x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" class="grid"/><text x="${L - 6}" y="${y(v) + 4}" text-anchor="end">${(v / 1000).toLocaleString('es-UY', { maximumFractionDigits: 0 })} mil</text>`).join('');
    const step = Math.max(1, Math.ceil(hist.length / 8));
    const xl = hist.map((h, k) => (k % step === 0 || k === hist.length - 1) ? `<text x="${x(k)}" y="${H - 10}" text-anchor="middle">${h.r}</text>` : '').join('');
    const ends = [];
    const lines = players.map((p) => {
      const pts = hist.map((h, k) => `${x(k).toFixed(1)},${y(h.w[p.id] || 0).toFixed(1)}`).join(' ');
      const lastV = hist[hist.length - 1].w[p.id] || 0;
      ends.push({ p, y: y(lastV) });
      return `<polyline points="${pts}" fill="none" stroke="${p.color}" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>`;
    }).join('');
    // Nombres al final de cada línea, separados para que no se encimen.
    ends.sort((a, b) => a.y - b.y);
    for (let k = 1; k < ends.length; k++) if (ends[k].y - ends[k - 1].y < 14) ends[k].y = ends[k - 1].y + 14;
    const labels = ends.map(e => `<text x="${W - R + 6}" y="${e.y + 4}" fill="${e.p.color}" class="lbl">${esc(e.p.name)}</text>`).join('');
    chart = `<figure class="sum-chart"><figcaption>Patrimonio por ronda</figcaption>
      <svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Evolución del patrimonio de cada jugador">${grid}${xl}${lines}${labels}
      <text x="${(L + W - R) / 2}" y="${H}" text-anchor="middle" class="axis">ronda</text></svg></figure>`;
  }
  const facts = [];
  const rentIn = st.rentIn || {};
  const topRent = Object.entries(rentIn).sort((a, b) => b[1] - a[1])[0];
  if (topRent) {
    const p = players.find(x => x.id === topRent[0]);
    if (p) facts.push(['💰', 'Cobró más rentas', `${esc(p.name)} · ${money(topRent[1])}`]);
  }
  const topCell = Object.entries(st.rentCell || {}).sort((a, b) => b[1] - a[1])[0];
  if (topCell) facts.push(['🏆', 'Propiedad más rentable', `${esc(gd.name(Number(topCell[0])))} · ${money(topCell[1])}`]);
  let peak = null;
  hist.forEach(h => Object.entries(h.w).forEach(([id, v]) => { if (!peak || v > peak.v) peak = { id, v, r: h.r }; }));
  if (peak) {
    const p = players.find(x => x.id === peak.id);
    if (p) facts.push(['📈', 'Mayor patrimonio alcanzado', `${esc(p.name)} · ${money(peak.v)} en la ronda ${peak.r}`]);
  }
  facts.push(['🔁', 'Rondas jugadas', String(g.round)]);
  const ranking = (res.ranking || []).map((r, k) => `<div class="sum-rank p${k + 1}"><span class="pos">${k + 1}</span><span class="dot" style="background:${r.color}"></span><b>${esc(r.name)}</b><span>${r.bankrupt ? 'En quiebra' : money(r.worth)}</span></div>`).join('');
  return `<div class="summary">
    <div class="sum-ranking">${ranking}</div>
    ${chart}
    <div class="sum-facts">${facts.map(([ic, t, v]) => `<div class="fact"><span>${ic}</span><div><small>${t}</small><b>${v}</b></div></div>`).join('')}</div>
  </div>`;
}

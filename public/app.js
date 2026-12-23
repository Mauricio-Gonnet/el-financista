// Pantalla del jugador (teléfono).
'use strict';

const $app = document.getElementById('app');
const $money = document.getElementById('mymoney');
const params = new URLSearchParams(location.search);
let gd = null;
let res = null;       // última respuesta de estado
let session = null;   // { code, token, player }
let tab = 'props';
let poller = null;
let lastToastSeq = 0;
// Borrador de la oferta de trueque que se está armando.
let trade = { to: '', give: [], get: [], giveMoney: '', getMoney: '', giveShares: 0, getShares: 0 };

function loadSession(code) {
  try { return JSON.parse(localStorage.getItem('fin:' + code)); } catch { return null; }
}
function saveSession(s) {
  try {
    localStorage.setItem('fin:' + s.code, JSON.stringify(s));
    localStorage.setItem('fin:last', s.code);
  } catch { /* navegador sin almacenamiento: la sesión queda solo en memoria */ }
}

function toast(msg, err) {
  const t = document.getElementById('toast');
  t.textContent = msg;
  t.className = 'toast' + (err ? ' err' : '');
  t.hidden = false;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => { t.hidden = true; }, err ? 4500 : 3000);
}

async function act(action, args = {}, btn) {
  if (btn) btn.disabled = true;
  try {
    await api({ a: 'act' }, { g: session.code, t: session.token, action, args });
    poller.refresh();
  } catch (e) {
    toast(e.message, true);
  } finally {
    if (btn) btn.disabled = false;
  }
}

// ---------------------------------------------------------------- inicio

function renderHome(prefill, fromQr) {
  $money.textContent = '';
  let last = null;
  try { last = localStorage.getItem('fin:last'); } catch { /* sin almacenamiento */ }
  const joinForm = `
    <section class="panel">
      <h2>${fromQr ? `Entrar a la partida ${esc(prefill)}` : 'Unirse a una partida'}</h2>
      <form id="join">
        ${fromQr ? `<input type="hidden" name="code" value="${esc(prefill)}">` : `<label>Código de la partida<input name="code" maxlength="5" autocapitalize="characters" value="${esc(prefill || '')}" required></label>`}
        <label>Tu nombre<input name="name" maxlength="20" required ${fromQr ? 'autofocus' : ''}></label>
        <button class="primary big">Entrar</button>
      </form>
    </section>`;
  const createForm = `
    <section class="panel">
      <h2>Crear una partida nueva</h2>
      <p class="muted">Quien la crea es el anfitrión: empieza la partida y puede corregir errores.</p>
      <form id="create">
        <label>Tu nombre<input name="name" maxlength="20" required></label>
        <button>Crear partida</button>
      </form>
    </section>`;
  $app.innerHTML = fromQr
    ? `${joinForm}<p class="center muted"><a href="./" id="other">¿Querés crear otra partida?</a></p>`
    : `${joinForm}${createForm}${last && loadSession(last) ? `<p class="center"><a href="?g=${esc(last)}">Volver a la partida ${esc(last)}</a></p>` : ''}`;
  const other = document.getElementById('other');
  if (other) other.onclick = (ev) => { ev.preventDefault(); history.replaceState(null, '', './'); renderHome(); };
  if (!document.getElementById('create')) {
    document.getElementById('join').onsubmit = joinSubmit;
    return;
  }
  document.getElementById('join').onsubmit = joinSubmit;
  document.getElementById('create').onsubmit = async (ev) => {
    ev.preventDefault();
    const f = new FormData(ev.target);
    const btn = ev.target.querySelector('button');
    btn.disabled = true;
    try {
      const r = await api({ a: 'create' }, { name: f.get('name') });
      session = { code: r.code, token: r.token, player: r.player };
      saveSession(session);
      history.replaceState(null, '', '?g=' + r.code);
      enterGame();
    } catch (e) { toast(e.message, true); btn.disabled = false; }
  };
}

/** Sale de la partida (porque terminó o porque la borraron) y vuelve al inicio. */
function leaveGame(msg) {
  if (poller) poller.stop();
  poller = null;
  if (session) {
    try {
      localStorage.removeItem('fin:' + session.code);
      if (localStorage.getItem('fin:last') === session.code) localStorage.removeItem('fin:last');
    } catch { /* sin almacenamiento */ }
  }
  session = null;
  res = null;
  history.replaceState(null, '', './');
  renderHome();
  if (msg) toast(msg);
}

async function joinSubmit(ev) {
  ev.preventDefault();
  const f = new FormData(ev.target);
  const btn = ev.target.querySelector('button');
  btn.disabled = true;
  try {
    const code = String(f.get('code')).toUpperCase().trim();
    const r = await api({ a: 'join' }, { g: code, name: f.get('name') });
    session = { code: r.code, token: r.token, player: r.player };
    saveSession(session);
    history.replaceState(null, '', '?g=' + r.code);
    enterGame();
  } catch (e) { toast(e.message, true); btn.disabled = false; }
}

function enterGame() {
  if (poller) poller.stop();
  poller = startPolling(() => ({ g: session.code, t: session.token }), (r) => { res = r; syncClock(r); fxEvents(gd, r, { me: r.me }); render(); }, (e) => {
    if (e.status === 404) leaveGame('Esa partida ya no existe (la borró el anfitrión).');
    else toast(e.message, true);
  });
  requestWakeLock();
}

async function requestWakeLock() {
  try { if ('wakeLock' in navigator) await navigator.wakeLock.request('screen'); } catch { /* opcional */ }
}
document.addEventListener('visibilitychange', () => { if (!document.hidden && session) requestWakeLock(); });

// ---------------------------------------------------------------- render

function me() { return res.game.players.find(p => p.id === res.me); }
function playerById(id) { return res.game.players.find(p => p.id === id); }

let deferred = false;
function render() {
  const el = document.activeElement;
  if (el && $app.contains(el) && el.closest('form') && ['INPUT', 'SELECT'].includes(el.tagName)) {
    deferred = true; // no borrar lo que el jugador está escribiendo
    return;
  }
  deferred = false;
  // Guardar dónde quedó cada carrusel, para no volver al principio en cada actualización.
  const scrolls = {};
  $app.querySelectorAll('.carousel').forEach(el => { scrolls[el.dataset.key] = el.scrollLeft; });
  const pageY = window.scrollY;
  renderInner();
  $app.querySelectorAll('.carousel').forEach(el => { if (scrolls[el.dataset.key]) el.scrollLeft = scrolls[el.dataset.key]; });
  window.scrollTo(0, pageY);
}

function renderInner() {
  const g = res.game;
  const p = me();
  if (!p) {
    $app.innerHTML = `<section class="panel"><p>No estás en esta partida.</p><a href="./">Volver al inicio</a></section>`;
    return;
  }
  $money.innerHTML = `<span class="dot" style="background:${p.color}"></span>${esc(p.name)} · <b>${money(p.money)}</b>`;
  $money.classList.toggle('neg', p.money < 0);
  notifyNew();
  animateDice(res.events, true);

  if (g.status === 'lobby') return renderLobby(g, p);
  if (g.status === 'finished') return renderFinished();

  const current = g.players[g.turn];
  const myTurn = current.id === p.id;
  const lastCell = g.lastCell !== null && g.lastCell !== undefined ? g.lastCell : null;
  const owner = lastCell !== null && g.props[lastCell] ? playerById(g.props[lastCell].owner) : null;

  $app.innerHTML = `
    <section class="turn ${myTurn ? 'mine' : ''}" style="--pc:${current.color}">
      <span class="avatar">${esc(current.name.slice(0, 1).toUpperCase())}</span>
      <div class="turn-who"><small>${myTurn ? 'Es tu turno' : 'Turno de'}</small><b>${myTurn ? esc(p.name) : esc(current.name)}</b></div>
      ${timerHtml(g)}
      <div class="turn-die">${diceHtml(g.dice)}</div>
    </section>
    ${myTurn ? `<section class="panel action">${actionPanel(g, p)}</section>` : (p.jail > 0 ? `<section class="panel"><p>Estás en la Oficina Reclutadora: te quedan ${p.jail} ronda(s) y no cobrás nada.</p>${p.cards.includes('exencion') ? '<button data-act="use_exemption">Usar mi exención</button>' : ''}</section>` : '')}
    ${lastCell !== null ? cellCard(gd, lastCell, g.props[lastCell], { owner }) : ''}
    ${g.lastCard && myTurn && !fxBusy() ? cardHtml(g.lastCard) : ''}
    <h2 class="tab-title">${TABS[tab] ? TABS[tab][2] : ''}</h2>
    <section class="panel">${tabContent(g, p)}</section>
    <nav class="tabs">
      ${tabBtn('board')}${tabBtn('props')}${tabBtn('trade', (g.offers || []).filter(o => o.to === p.id).length)}${tabBtn('bank')}${tabBtn('hist')}${tabBtn('players')}${p.host ? tabBtn('host') : ''}
    </nav>`;
  bind();
}

const TABS = {
  board: ['🗺️', 'Tablero', 'Tablero'],
  props: ['🏠', 'Bienes', 'Mis propiedades'],
  trade: ['🤝', 'Trueques', 'Trueques'],
  bank: ['🏦', 'Banco', 'Banco'],
  hist: ['🧾', 'Historial', 'Movimientos'],
  players: ['👥', 'Jugadores', 'Jugadores'],
  host: ['⚙️', 'Anfitrión', 'Anfitrión'],
};
function tabBtn(id, badge) {
  const [icon, label] = TABS[id];
  return `<button class="tab ${tab === id ? 'on' : ''}" data-tab="${id}" ${id === 'bank' ? 'data-bank' : ''}><span class="tab-ic">${icon}</span><span class="tab-lb">${label}</span>${badge ? `<span class="tab-badge">${badge}</span>` : ''}</button>`;
}

function cardHtml(id) {
  const c = gd.cards[id];
  return `<div class="game-card ${c.mazo}">
    ${img(gd.cardImage(id))}
    <div class="game-card-body"><div class="deck">${c.mazo === 'fortuna' ? '🍀 Fortuna' : '⏳ Futuro'}</div><b>${esc(c.titulo)}</b><p>${esc(c.texto)}</p></div>
  </div>`;
}

function actionPanel(g, p) {
  const pend = g.pending;
  if (g.phase === 'roll') {
    if (p.jail > 0) {
      return `<p>Estás en la Oficina Reclutadora. Te quedan ${p.jail} ronda(s) sin tirar.</p>
        ${p.cards.includes('exencion') ? '<button class="primary" data-act="use_exemption">Usar mi exención</button>' : ''}
        <button data-act="roll">Pasar el turno</button>`;
    }
    if (p.money < 0) return `<p class="neg">Tenés saldo negativo. Hipotecá en "Mis propiedades" o declarate en quiebra.</p>`;
    return `<button class="primary big" data-act="roll">🎲 Tirar el dado</button>`;
  }
  if (g.phase === 'decide' && pend) {
    if (pend.type === 'buy') return buyPanel(pend.cell, p);
    if (pend.type === 'buy_shares') {
      const left = 4 - Object.values(g.shares).reduce((a, b) => a + b, 0);
      const val = gd.cells[20].valor_accion;
      let b = '';
      for (let q = 1; q <= left; q++) b += `<button data-act="buy" data-args='{"qty":${q}}' ${p.money < q * val ? 'disabled' : ''}>Comprar ${q} (${money(q * val)})</button>`;
      return `<p>Quedan ${left} acciones del Banco Industrial Americano.</p><div class="choices">${b}</div><button class="ghost" data-act="decline">No comprar</button>`;
    }
    if (pend.type === 'build') return buildPanel(pend.cell, g, p);
    if (pend.type === 'card') {
      const c = gd.cards[pend.card];
      const label = c.efecto.tipo === 'exencion_oficina' ? `Quedármela por ${money(c.efecto.costo_guardar)}` : `Aceptar el préstamo (recibo ${money(c.efecto.monto - c.efecto.interes)})`;
      return `<p><b>${esc(c.titulo)}</b></p><button class="primary" data-act="card_choice" data-args='{"accept":true}'>${label}</button><button class="ghost" data-act="card_choice" data-args='{"accept":false}'>No, gracias</button>`;
    }
    if (pend.type === 'extra_roll') return `<p>Tenés un tiro adicional.</p><button class="primary" data-act="card_choice" data-args='{"accept":true}'>🎲 Tirar de nuevo</button><button class="ghost" data-act="card_choice" data-args='{"accept":false}'>Seguir sin tirar</button>`;
    if (pend.type === 'exemption') return `<p>Tenés la exención de la Oficina Reclutadora.</p><button class="primary" data-act="use_exemption">Usarla ahora</button><button class="ghost" data-act="decline">Guardarla</button>`;
  }
  return `<button class="primary big" data-act="end_turn">Terminar turno</button>`;
}

function buyPanel(n, p) {
  const c = gd.cells[n];
  if (c.tipo !== 'lote') {
    const price = gd.price(n);
    return `<p>${esc(gd.name(n))} está libre.</p><button class="primary" data-act="buy" ${p.money < price ? 'disabled' : ''}>Comprar por ${money(price)}</button><button class="ghost" data-act="decline">No comprar</button>`;
  }
  const opts = [[0, false, 'Solo el lote'], [1, false, 'Con 1 casa'], [2, false, 'Con 2 casas'], [3, false, 'Con 3 casas'], [0, true, 'Con palacio']];
  const b = opts.map(([h, pal, label]) => {
    const cost = c.precio + (pal ? 5 : h) * c.costo_casa;
    return `<button data-act="buy" data-args='${JSON.stringify({ houses: h, palace: pal })}' ${p.money < cost ? 'disabled' : ''}>${label}<small>${money(cost)}</small></button>`;
  }).join('');
  return `<p>${esc(c.nombre)} está libre. ¿Comprás?</p><div class="choices">${b}</div><button class="ghost" data-act="decline">No comprar</button>`;
}

function buildPanel(n, g, p) {
  const c = gd.cells[n];
  const prop = g.props[n];
  let b = '';
  for (let k = 1; k <= 4 - prop.houses; k++) {
    b += `<button data-act="build" data-args='{"houses":${k}}' ${p.money < k * c.costo_casa ? 'disabled' : ''}>+${k} ${k === 1 ? 'casa' : 'casas'}<small>${money(k * c.costo_casa)}</small></button>`;
  }
  const pc = (5 - prop.houses) * c.costo_casa;
  b += `<button data-act="build" data-args='{"palace":true}' ${p.money < pc ? 'disabled' : ''}>Palacio<small>${money(pc)}</small></button>`;
  return `<p>Estás en tu lote ${esc(c.nombre)} (${prop.houses} ${prop.houses === 1 ? 'casa' : 'casas'}). ¿Construís?</p><div class="choices">${b}</div><button class="ghost" data-act="skip_build">No construir</button>`;
}

function tabContent(g, p) {
  if (tab === 'board') {
    return `<div class="board-wrap">${boardHtml(gd, g, '<div class="b-title">El Financista</div>')}</div>
      <button class="board-style" data-board-style>${boardStyleLabel()}</button>`;
  }
  if (tab === 'props') {
    const mine = Object.entries(g.props).filter(([, pr]) => pr.owner === p.id).map(([n]) => Number(n)).sort((x, y) => x - y);
    const shares = g.shares[p.id] || 0;
    if (!mine.length && !shares) return '<p class="muted">Todavía no tenés propiedades.</p>';
    // Agrupar por barrio (en el orden del tablero) y las empresas aparte.
    const groups = [];
    const byKey = {};
    mine.forEach(n => {
      const c = gd.cells[n];
      const key = c.tipo === 'lote' ? c.barrio : 'Empresas';
      if (!byKey[key]) { byKey[key] = []; groups.push(key); }
      byKey[key].push(n);
    });
    if (shares) { groups.push('Banco Industrial'); byKey['Banco Industrial'] = []; }
    const info = key => {
      if (key === 'Empresas') return { color: '#455a64', sub: `${byKey[key].length}` };
      if (key === 'Banco Industrial') return { color: '#00695c', sub: `${shares} acc.` };
      const total = gd.d.barrios[key].lotes.length;
      return { color: BARRIO_COLORS[gd.d.barrios[key].color], sub: `${byKey[key].length}/${total}${byKey[key].length === total ? ' ✓' : ''}` };
    };
    const chips = groups.map((key, k) => `<button class="gchip" data-goto="${k}" style="--c:${info(key).color}">${esc(key)} <small>${info(key).sub}</small></button>`).join('');
    const pages = groups.map(key => {
      const body = key === 'Banco Industrial'
        ? `<p>Tenés <b>${shares}</b> ${shares === 1 ? 'acción' : 'acciones'} del Banco Industrial Americano. Cobrás dividendos cuando otro jugador cae en el casillero 20.</p>`
        : byKey[key].map(n => propCard(g, n)).join('');
      const full = key !== 'Empresas' && key !== 'Banco Industrial' && byKey[key].length === gd.d.barrios[key].lotes.length;
      return `<div class="page"><h3 class="group-head" style="--c:${info(key).color}">${esc(key)}${full ? ' <small class="muted">· barrio completo, renta doble sin edificar</small>' : ''}</h3>${body}</div>`;
    }).join('');
    return `<div class="gchips">${chips}</div><div class="carousel" data-key="props">${pages}</div>
      ${groups.length > 1 ? '<p class="muted center">Deslizá hacia el costado para pasar de barrio.</p>' : ''}`;
  }
  if (tab === 'trade') return tradeTab(g, p);
  if (tab === 'bank') {
    const pols = gd.d.polizas.map(pol => {
      const left = g.policiesLeft[pol.id];
      const has = p.policies[pol.id];
      return `<div class="row"><div><b>${esc(pol.nombre)}</b><br><small class="muted">${esc(pol.cubre)} · quedan ${left}</small></div>
        ${has ? '<span class="ok">La tenés</span>' : `<button data-act="buy_policy" data-args='{"type":"${pol.id}"}' ${left <= 0 || p.money < pol.costo ? 'disabled' : ''}>Comprar ${money(pol.costo)}</button>`}</div>`;
    }).join('');
    const others = g.players.filter(x => x.id !== p.id && !x.bankrupt).map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('');
    return `<h3>Pólizas</h3>${pols}
      ${p.loan ? `<p>Debés al banco ${money(p.loan)} del préstamo de Fortuna (se descuenta al final).</p>` : ''}
      ${p.cards.length ? `<p>Tus tarjetas: ${p.cards.map(id => esc(gd.cards[id].titulo)).join(', ')}</p>` : ''}
      <h3>Pagar</h3>
      <form id="transfer">
        <label>A quién<select name="to"><option value="bank">Al banco</option>${others}</select></label>
        <label>Monto<input name="amount" type="number" min="1" inputmode="numeric" required></label>
        <label>Concepto<input name="concept" maxlength="60" placeholder="Ej.: venta de un lote"></label>
        <button>Pagar</button>
      </form>`;
  }
  if (tab === 'hist') {
    return (res.history || []).map(h => `<div class="ev">${esc(h.text)}</div>`).join('') || '<p class="muted">Sin movimientos todavía.</p>';
  }
  if (tab === 'players') {
    return g.players.map(pl => {
      const props = Object.values(g.props).filter(pr => pr.owner === pl.id).length;
      const right = pl.id === p.id ? `${money(pl.money)}<br><small class="muted">Tu patrimonio ${money(res.worth)}</small>` : `<small class="muted">${props} ${props === 1 ? 'propiedad' : 'propiedades'}</small>`;
      return `<div class="row"><div><span class="dot" style="background:${pl.color}"></span><b>${pl.bot ? '🤖 ' : ''}${esc(pl.name)}</b>${pl.host ? ' (anfitrión)' : ''}<br><small class="muted">${pl.bankrupt ? 'En quiebra' : `Casillero ${pl.pos}: ${esc(gd.name(pl.pos))}${pl.jail ? ' · en la Oficina' : ''}`}</small></div><div class="right">${right}</div></div>`;
    }).join('') + '<p class="muted">El dinero de cada jugador es secreto hasta el final.</p>';
  }
  if (tab === 'host') {
    const opts = g.players.filter(x => !x.bankrupt).map(x => `<option value="${x.id}">${esc(x.name)}</option>`).join('');
    return `<p>Abrí la vista de la tele en la compu: <a href="tv.html?g=${g.code}" target="_blank">tv.html?g=${g.code}</a></p>
      <button data-undo data-confirm="¿Deshacer la última jugada?">Deshacer la última jugada</button>
      <h3>Reloj por turno</h3>
      ${timerSelect(g)}
      <h3>Ajuste manual</h3>
      <form id="adjust">
        <label>Jugador<select name="player">${opts}</select></label>
        <label>Monto (negativo para descontar)<input name="amount" type="number" inputmode="numeric" required></label>
        <label>Motivo<input name="reason" maxlength="80" required></label>
        <button>Aplicar ajuste</button>
      </form>
      <h3>Quiebra</h3>
      <form id="bankrupt"><label>Jugador<select name="player">${opts}</select></label><button class="danger">Declarar en quiebra</button></form>
      <h3>Terminar</h3>
      <button class="danger" data-act="finish" data-confirm="¿Terminar la partida y mostrar el ganador?">Terminar la partida</button>
      <h3>Empezar de nuevo</h3>
      <p class="muted">Borra esta partida para todos (teléfonos y tele) sin mostrar ganador.</p>
      <button class="danger" data-delete>Borrar la partida</button>`;
  }
  return '';
}

function propCard(g, n) {
  const pr = g.props[n];
  const c = gd.cells[n];
  const isCo = c.tipo === 'empresa';
  const locked = isCo ? pr.pledged : pr.mortgaged;
  let btn;
  if (isCo) {
    const co = gd.companies[c.ref];
    btn = locked ? `<button data-act="unmortgage" data-args='{"cell":${n}}'>Cancelar préstamo (${money(Math.round(co.prestamo.monto * 1.1))})</button>`
      : `<button data-act="mortgage" data-args='{"cell":${n}}' data-confirm="¿Tomar un préstamo sobre ${esc(co.nombre)}?">Préstamo de ${money(co.prestamo.monto)}</button>`;
  } else {
    btn = locked ? `<button data-act="unmortgage" data-args='{"cell":${n}}'>Levantar hipoteca (${money(Math.round(c.hipoteca * 1.1))})</button>`
      : `<button data-act="mortgage" data-args='{"cell":${n}}' data-confirm="¿Hipotecar ${esc(c.nombre)}? Si tiene casas, el banco las recompra a la mitad.">Hipotecar (${money(c.hipoteca)})</button>`;
  }
  const label = locked ? 'No cobra' : `${isCo ? 'Dividendo' : 'Renta'}: <b>${money(res.rents[n])}</b>`;
  return `<div class="slide">${cellCard(gd, n, pr)}<div class="prop-row"><span>${label}</span>${btn}</div></div>`;
}

function renderLobby(g, p) {
  const url = joinUrl(g.code);
  $app.innerHTML = `
    <section class="panel center">
      <h2>Partida ${esc(g.code)}</h2>
      <div class="qr">${qrSvg(url)}</div>
      <p class="muted">Los demás escanean este código o entran con el código <b>${esc(g.code)}</b>.</p>
    </section>
    <section class="panel">
      <h3>Jugadores (${g.players.length})</h3>
      ${g.players.map(x => `<div class="row"><div><span class="dot" style="background:${x.color}"></span>${x.bot ? '🤖 ' : ''}${esc(x.name)}${x.host ? ' (anfitrión)' : ''}</div>${p.host && !x.host ? `<button class="ghost" data-act="remove_player" data-args='${JSON.stringify({ player: x.id })}'>Quitar</button>` : ''}</div>`).join('')}
      ${p.host ? `<button data-act="add_bot" ${g.players.length >= 12 ? 'disabled' : ''}>🤖 Agregar un jugador automático</button>
        <p class="muted small">El jugador automático tira, compra y construye solo. Sirve para jugar o probar con menos gente.</p>
        <h3>Reloj por turno</h3>${timerSelect(g)}
        ${g.players.length < 2 ? '<p class="hint">Hacen falta al menos 2 jugadores. Cuando los demás entren, van a aparecer acá solos.</p>' : ''}<button class="primary big" data-act="start" ${g.players.length < 2 ? 'disabled' : ''}>Empezar la partida</button>
        <p class="muted">En la compu de la tele abrí <a href="tv.html?g=${g.code}" target="_blank">tv.html?g=${g.code}</a>.</p>
        <button class="danger" data-delete>Borrar la partida</button>` : '<p class="muted">Esperando a que el anfitrión empiece…</p>'}
    </section>`;
  bind();
}

function renderFinished() {
  $app.innerHTML = `<section class="panel"><h2>Fin de la partida</h2>
    ${summaryHtml(gd, res)}
    <p><a href="./" data-leave>Nueva partida</a></p>${me() && me().host ? '<button class="danger" data-delete>Borrar la partida</button>' : ''}</section>`;
  bind();
}

function notifyNew() {
  const evs = res.events || [];
  const fresh = evs.filter(e => e.seq > lastToastSeq);
  if (lastToastSeq && fresh.length) {
    const mine = fresh.filter(e => e.data && (e.data.to === res.me || e.data.from === res.me) && e.type === 'rent');
    if (mine.length) toast(mine[mine.length - 1].text);
    const paid = fresh.some(e => MONEY_EVENTS.includes(e.type) && e.data && [e.data.player, e.data.from, e.data.to].includes(res.me));
    if (paid) cashRegister();
    const g = res.game;
    if (g.status === 'playing' && g.players[g.turn].id === res.me && fresh.some(e => e.type === 'turn')) yourTurn();
    const offer = fresh.filter(e => e.type === 'offer' && e.data && e.data.to === res.me).pop();
    if (offer) { toast(offer.text + ' Mirá la pestaña Trueques.'); turnChime(); if (navigator.vibrate) navigator.vibrate([80, 60, 80]); }
    const done = fresh.filter(e => (e.type === 'trade' || e.type === 'offer_no') && e.data && (e.data.from === res.me || e.data.to === res.me)).pop();
    if (done && !offer) toast(done.text);
  }
  if (evs.length) lastToastSeq = evs[evs.length - 1].seq;
}

function bind() {
  bindV19();
  const car = $app.querySelector('.carousel');
  if (car) {
    const mark = () => {
      const k = Math.round(car.scrollLeft / car.clientWidth);
      $app.querySelectorAll('.gchip').forEach((c, i) => c.classList.toggle('on', i === k));
    };
    car.addEventListener('scroll', () => { clearTimeout(car.t); car.t = setTimeout(mark, 80); });
    setTimeout(mark, 0);
    $app.querySelectorAll('[data-goto]').forEach(b => { b.onclick = () => car.scrollTo({ left: Number(b.dataset.goto) * car.clientWidth, behavior: 'smooth' }); });
  }
  $app.querySelectorAll('[data-tab]').forEach(b => { b.onclick = () => { tab = b.dataset.tab; render(); window.scrollTo({ top: document.querySelector('.tab-title').offsetTop - 70, behavior: 'smooth' }); }; });
  $app.querySelectorAll('[data-act]').forEach(b => {
    b.onclick = () => {
      if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
      act(b.dataset.act, b.dataset.args ? JSON.parse(b.dataset.args) : {}, b);
    };
  });
  const bs = $app.querySelector('[data-board-style]');
  if (bs) bs.onclick = () => { toggleBoardStyle(); render(); };
  const del = $app.querySelector('[data-delete]');
  if (del) del.onclick = async () => {
    if (!confirm('¿Borrar la partida ' + session.code + ' para todos? No se puede recuperar.')) return;
    del.disabled = true;
    try { await api({ a: 'delete' }, { g: session.code, t: session.token }); leaveGame('Partida borrada.'); } catch (e) { toast(e.message, true); del.disabled = false; }
  };
  const leave = $app.querySelector('[data-leave]');
  if (leave) leave.onclick = (ev) => { ev.preventDefault(); leaveGame(); };
  const undo = $app.querySelector('[data-undo]');
  if (undo) undo.onclick = async () => {
    if (!confirm(undo.dataset.confirm)) return;
    undo.disabled = true;
    try { await api({ a: 'undo' }, { g: session.code, t: session.token }); poller.refresh(); } catch (e) { toast(e.message, true); }
    undo.disabled = false;
  };
  const forms = { transfer: f => ({ to: f.get('to'), amount: Number(f.get('amount')), concept: f.get('concept') }), adjust: f => ({ player: f.get('player'), amount: Number(f.get('amount')), reason: f.get('reason') }), bankrupt: f => ({ player: f.get('player') }) };
  Object.entries(forms).forEach(([id, build]) => {
    const form = document.getElementById(id);
    if (!form) return;
    form.onsubmit = (ev) => {
      ev.preventDefault();
      if (id === 'bankrupt' && !confirm('¿Declarar la quiebra? No se puede deshacer fácilmente.')) return;
      act(id, build(new FormData(form)), form.querySelector('button'));
    };
  });
}

$app.addEventListener('focusout', () => setTimeout(() => {
  if (deferred && !($app.contains(document.activeElement) && document.activeElement.closest('form'))) render();
}, 50));

// ---------------------------------------------------------------- arranque

window.fxIdle = () => { if (res && session) render(); };

(async function main() {
  try {
    gd = new GameData(await api({ a: 'data' }));
  } catch (e) {
    $app.innerHTML = `<section class="panel"><p class="neg">${esc(e.message)}</p></section>`;
    return;
  }
  const code = (params.get('g') || params.get('join') || '').toUpperCase();
  if (code && loadSession(code)) {
    session = loadSession(code);
    history.replaceState(null, '', '?g=' + code);
    enterGame();
  } else {
    renderHome(code, !!params.get('join'));
  }
})();

// ---------------------------------------------------------------- v1.9: turno, reloj y trueques

/** Aviso de turno: sonido, vibración y un cartel grande. */
function yourTurn() {
  turnChime();
  if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
  document.querySelectorAll('.turn-flash').forEach(o => o.remove());
  const el = document.createElement('div');
  el.className = 'turn-flash';
  el.innerHTML = '<span>🎲</span>¡Es tu turno!';
  el.onclick = () => el.remove();
  setTimeout(() => document.body.appendChild(el), DICE_MS);
  setTimeout(() => el.remove(), DICE_MS + 2600);
}

let warnedAt = null;
startTimerLoop(() => (res ? res.game : null), (left) => {
  const g = res.game;
  if (!g || g.players[g.turn].id !== res.me) return;
  const key = g.turnStarted;
  if (left === 10 && warnedAt !== key + ':10') { warnedAt = key + ':10'; warnBeep(); }
  if (left === 0 && warnedAt !== key + ':0') {
    warnedAt = key + ':0';
    warnBeep();
    if (navigator.vibrate) navigator.vibrate([300, 100, 300]);
    toast('Se terminó tu tiempo. Terminá el turno.', true);
  }
});

function timerSelect(g) {
  const opts = [[0, 'Sin reloj'], [60, '1 minuto'], [90, '1 minuto y medio'], [120, '2 minutos'], [180, '3 minutos']];
  return `<label>Tiempo para cada turno<select data-timer-select>${opts.map(([v, l]) => `<option value="${v}" ${Number(g.turnSeconds || 0) === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
    <p class="muted small">Cuando se termina, suena un aviso en el teléfono de quien juega. No se pierde el turno.</p>`;
}

function propsOf(g, id) {
  return Object.entries(g.props).filter(([, pr]) => pr.owner === id).map(([n]) => Number(n)).sort((a, b) => a - b);
}
function propLabel(g, n) {
  const pr = g.props[n];
  const extra = pr.palace ? ' · palacio' : pr.houses ? ` · ${pr.houses} ${pr.houses === 1 ? 'casa' : 'casas'}` : '';
  return `${esc(gd.name(n))}<small>${extra}${pr.mortgaged ? ' · hipotecada' : ''}${pr.pledged ? ' · con préstamo' : ''}</small>`;
}
function sideHtml(side) {
  const parts = side.cells.map(n => `<span class="tchip" style="--c:${gd.color(n)}">${esc(gd.name(n))}</span>`);
  if (side.shares) parts.push(`<span class="tchip" style="--c:#00695c">${side.shares} ${side.shares === 1 ? 'acción' : 'acciones'}</span>`);
  if (side.money) parts.push(`<span class="tchip money">${money(side.money)}</span>`);
  return parts.length ? parts.join(' ') : '<span class="muted">nada</span>';
}

function tradeTab(g, p) {
  const offers = g.offers || [];
  const name = id => esc((playerById(id) || {}).name || '');
  const incoming = offers.filter(o => o.to === p.id).map(o => `<div class="offer in">
      <div class="offer-head">🤝 <b>${name(o.from)}</b> te ofrece un trueque</div>
      <div class="offer-sides"><div><small>Te da</small>${sideHtml(o.give)}</div><div><small>A cambio de</small>${sideHtml(o.get)}</div></div>
      <button class="primary" data-act="accept_offer" data-args='{"id":${o.id}}' data-confirm="¿Aceptar el trueque con ${name(o.from)}?">Aceptar</button>
      <button class="ghost" data-act="reject_offer" data-args='{"id":${o.id}}'>Rechazar</button>
    </div>`).join('');
  const outgoing = offers.filter(o => o.from === p.id).map(o => `<div class="offer out">
      <div class="offer-head">⏳ Esperando a <b>${name(o.to)}</b></div>
      <div class="offer-sides"><div><small>Vos das</small>${sideHtml(o.give)}</div><div><small>Pedís</small>${sideHtml(o.get)}</div></div>
      <button class="ghost" data-act="cancel_offer" data-args='{"id":${o.id}}'>Retirar la oferta</button>
    </div>`).join('');

  const others = g.players.filter(x => x.id !== p.id && !x.bankrupt);
  if (!others.some(x => x.id === trade.to)) trade.to = others.length ? others[0].id : '';
  const other = playerById(trade.to);
  const list = (id, key) => {
    const cells = propsOf(g, id);
    if (!cells.length) return '<p class="muted small">Sin propiedades.</p>';
    return cells.map(n => `<label class="tpick"><input type="checkbox" name="${key}" value="${n}" ${trade[key].includes(n) ? 'checked' : ''}><span class="sw" style="background:${gd.color(n)}"></span><span>${propLabel(g, n)}</span></label>`).join('');
  };
  const myShares = g.shares[p.id] || 0;
  const theirShares = other ? g.shares[other.id] || 0 : 0;
  const sharesSel = (key, max) => max ? `<label>Acciones del Banco Industrial<select name="${key}">${Array.from({ length: max + 1 }, (_, k) => `<option value="${k}" ${Number(trade[key]) === k ? 'selected' : ''}>${k}</option>`).join('')}</select></label>` : '';
  const form = others.length ? `<form id="offer" class="trade-form">
      <label>Con quién<select name="to" data-trade-to>${others.map(x => `<option value="${x.id}" ${x.id === trade.to ? 'selected' : ''}>${x.bot ? '🤖 ' : ''}${esc(x.name)}</option>`).join('')}</select></label>
      <div class="trade-cols">
        <fieldset><legend>Vos das</legend>${list(p.id, 'give')}
          <label>Dinero<input name="giveMoney" type="number" min="0" step="100" inputmode="numeric" value="${esc(trade.giveMoney)}" placeholder="0"></label>
          ${sharesSel('giveShares', myShares)}</fieldset>
        <fieldset><legend>Pedís a ${other ? esc(other.name) : ''}</legend>${other ? list(other.id, 'get') : ''}
          <label>Dinero<input name="getMoney" type="number" min="0" step="100" inputmode="numeric" value="${esc(trade.getMoney)}" placeholder="0"></label>
          ${sharesSel('getShares', theirShares)}</fieldset>
      </div>
      <p class="muted small">Las casas y palacios pasan con el lote. Las hipotecas también.</p>
      <button class="primary big">Enviar la oferta</button>
    </form>` : '<p class="muted">No hay otros jugadores para negociar.</p>';
  return `${incoming ? `<h3>Ofertas para vos</h3>${incoming}` : ''}
    ${outgoing ? `<h3>Tus ofertas</h3>${outgoing}` : ''}
    <h3>Nueva oferta</h3>${form}`;
}

function readTradeForm(form) {
  const f = new FormData(form);
  trade.to = String(f.get('to') || trade.to);
  trade.give = f.getAll('give').map(Number);
  trade.get = f.getAll('get').map(Number);
  trade.giveMoney = String(f.get('giveMoney') || '');
  trade.getMoney = String(f.get('getMoney') || '');
  trade.giveShares = Number(f.get('giveShares') || 0);
  trade.getShares = Number(f.get('getShares') || 0);
}

function bindV19() {
  const sel = $app.querySelector('[data-timer-select]');
  if (sel) sel.onchange = () => act('set_timer', { seconds: Number(sel.value) }, sel);
  const form = document.getElementById('offer');
  if (!form) return;
  form.addEventListener('change', (ev) => {
    const changedTo = ev.target.name === 'to';
    readTradeForm(form);
    if (changedTo) { trade.get = []; trade.getMoney = ''; trade.getShares = 0; ev.target.blur(); renderInner(); }
  });
  form.addEventListener('input', () => readTradeForm(form));
  form.onsubmit = async (ev) => {
    ev.preventDefault();
    readTradeForm(form);
    const args = {
      to: trade.to,
      give: { cells: trade.give, money: Number(trade.giveMoney || 0), shares: trade.giveShares },
      get: { cells: trade.get, money: Number(trade.getMoney || 0), shares: trade.getShares },
    };
    const btn = form.querySelector('button');
    btn.disabled = true;
    try {
      await api({ a: 'act' }, { g: session.code, t: session.token, action: 'offer', args });
      trade = { to: trade.to, give: [], get: [], giveMoney: '', getMoney: '', giveShares: 0, getShares: 0 };
      document.activeElement && document.activeElement.blur();
      toast('Oferta enviada.');
      poller.refresh();
    } catch (e) { toast(e.message, true); btn.disabled = false; }
  };
}

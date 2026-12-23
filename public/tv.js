// Vista pública para la tele: muestra lo que pasa en la partida, sin el tablero.
'use strict';

const $tv = document.getElementById('tv');
const code = (new URLSearchParams(location.search).get('g') || '').toUpperCase();
let gd = null;
let res = null;
let lastSeq = 0;
let banner = null;

const HIGHLIGHT = ['trade', 'offer', 'rent', 'buy', 'build', 'card', 'policy', 'tax', 'salida', 'mortgage', 'jail', 'bankrupt', 'finish', 'double', 'pay', 'receive'];

function playerById(id) { return res.game.players.find(p => p.id === id); }

function render() {
  const g = res.game;
  const fresh = (res.events || []).filter(e => e.seq > lastSeq);
  if (lastSeq && fresh.length) {
    const hl = fresh.filter(e => HIGHLIGHT.includes(e.type));
    if (hl.length) banner = { text: hl[hl.length - 1].text, type: hl[hl.length - 1].type, at: Date.now() };
    if (fresh.some(e => MONEY_EVENTS.includes(e.type))) cashRegister();
  }
  if (res.events && res.events.length) lastSeq = res.events[res.events.length - 1].seq;
  animateDice(res.events, true);

  if (g.status === 'lobby') return renderLobby(g);
  if (g.status === 'finished') return renderFinished();

  const cur = g.players[g.turn];
  const n = g.lastCell;
  const owner = n !== null && n !== undefined && g.props[n] ? playerById(g.props[n].owner) : null;
  const scene = n !== null && n !== undefined ? cellCard(gd, n, g.props[n], { owner, big: true }) : `<div class="welcome">Que empiece el juego</div>`;
  const card = g.lastCard && !fxBusy() ? (() => {
    const c = gd.cards[g.lastCard];
    return `<div class="game-card big ${c.mazo}">${img(gd.cardImage(g.lastCard))}<div class="game-card-body"><div class="deck">${c.mazo === 'fortuna' ? 'Fortuna' : 'Futuro'}</div><b>${esc(c.titulo)}</b><p>${esc(c.texto)}</p></div></div>`;
  })() : '';
  const showBanner = banner && Date.now() - banner.at < 8000;

  const turnBar = `<div class="tv-turn" style="--pc:${cur.color}">
          <span class="dot big" style="background:${cur.color}"></span>
          <span>Turno de <b>${cur.bot ? '🤖 ' : ''}${esc(cur.name)}</b>${cur.jail ? ' · en la Oficina Reclutadora' : ''}</span>
          ${timerHtml(g)}
          <span class="tv-dice">${diceHtml(g.dice)}</span>
        </div>`;
  const sceneHtml = `<div class="tv-scene ${card ? 'with-card' : ''}">${scene}${card}</div>`;
  const bannerHtml = showBanner ? `<div class="tv-banner ${banner.type}">${esc(banner.text)}</div>` : '';
  const boardMode = mode() === 'board';
  const main = boardMode
    ? `<section class="tv-board-main">${boardHtml(gd, g, turnBar + sceneHtml + bannerHtml)}</section>`
    : `<section class="tv-main">${turnBar}${sceneHtml}${bannerHtml}</section>`;

  $tv.innerHTML = `
    <div class="tv-grid">
      ${main}
      <aside class="tv-side">
        <h3>Jugadores <span class="tv-bank" data-bank>🏦 Banco</span></h3>
        ${g.players.map(p => {
          const props = Object.values(g.props).filter(pr => pr.owner === p.id).length;
          return `<div class="tv-rank ${p.bankrupt ? 'out' : ''} ${p.id === cur.id ? 'cur' : ''}" data-pid-row="${esc(p.id)}"><span class="pos">${p.id === cur.id ? '▶' : ''}</span><span class="dot" style="background:${p.color}"></span><span class="nm">${p.bot ? '🤖 ' : ''}${esc(p.name)}${p.jail ? ' ⛔' : ''}${p.doubleRolls ? ' ×2' : ''}</span><span class="cash">${props} prop.</span><span class="worth">${p.bankrupt ? 'En quiebra' : `Casillero ${p.pos}: ${esc(gd.name(p.pos))}`}</span></div>`;
        }).join('')}
        ${boardMode ? '' : `<h3>Barrios</h3><div class="barrios">${barrios(g)}</div>`}
        <h3>Últimos movimientos</h3>
        <div class="feed">${(res.events || []).slice(-(boardMode ? 10 : 7)).reverse().map(e => `<div class="ev">${esc(e.text)}</div>`).join('')}</div>
      </aside>
    </div>
    ${soundOn() ? '' : '<button class="tv-sound" onclick="enableSound()">🔊 Activar sonido</button>'}
    ${boardMode ? `<button class="tv-style" onclick="toggleBoardStyle();render()">${boardStyleLabel()}</button>` : ''}
    <button class="tv-toggle" onclick="toggleMode()">${boardMode ? 'Ver solo la escena' : 'Ver el tablero'}</button>`;
}

function soundOn() { return AUDIO.ctx && AUDIO.ctx.state === 'running'; }
function enableSound() { cashRegister(); render(); }

function mode() { return localStorage.getItem('fin:tvmode') || 'board'; }
function toggleMode() {
  localStorage.setItem('fin:tvmode', mode() === 'board' ? 'scene' : 'board');
  render();
}

function barrios(g) {
  return Object.entries(gd.d.barrios).map(([name, b]) => {
    const lots = b.lotes.map(n => {
      const pr = g.props[n];
      const owner = pr ? playerById(pr.owner) : null;
      const label = pr ? (pr.palace ? '🏛' : (pr.houses ? '🏠'.repeat(pr.houses) : '')) : '';
      return `<span class="lot ${pr && pr.mortgaged ? 'mort' : ''}" style="background:${owner ? owner.color : 'transparent'}" title="${esc(gd.name(n))}">${label}</span>`;
    }).join('');
    return `<div class="barrio" style="--c:${BARRIO_COLORS[b.color]}"><span class="bname">${esc(name)}</span>${lots}</div>`;
  }).join('');
}

function renderLobby(g) {
  $tv.innerHTML = `
    <div class="tv-lobby">
      <h1>El Financista</h1>
      <div class="qr big">${qrSvg(joinUrl(g.code), 360)}</div>
      <p>Escaneá el código con el teléfono o entrá con el código</p>
      <div class="code">${esc(g.code)}</div>
      <div class="lobby-players">${g.players.map(p => `<span class="chip" style="--pc:${p.color}">${p.bot ? '🤖 ' : ''}${esc(p.name)}</span>`).join('')}</div>
    </div>`;
}

function renderFinished() {
  $tv.innerHTML = `<div class="tv-lobby tv-final"><h1>¡Fin de la partida!</h1>${summaryHtml(gd, res)}</div>`;
}

window.fxIdle = () => { if (res) render(); };

(async function main() {
  if (!code) {
    $tv.innerHTML = '<div class="tv-lobby"><h1>El Financista</h1><p>Abrí esta pantalla desde el teléfono del anfitrión (pestaña Anfitrión) o agregá ?g=CÓDIGO a la dirección.</p></div>';
    return;
  }
  gd = new GameData(await api({ a: 'data' }));
  startTimerLoop(() => (res ? res.game : null));
  startPolling(() => ({ g: code }), (r) => { res = r; syncClock(r); fxEvents(gd, r, { tv: true }); render(); }, (e) => {
    $tv.innerHTML = e.status === 404
      ? '<div class="tv-lobby"><h1>El Financista</h1><p>Esta partida fue borrada. Abrí la pantalla de la partida nueva desde el teléfono del anfitrión.</p></div>'
      : `<div class="tv-lobby"><p>${esc(e.message)}</p></div>`;
  });
  setInterval(() => { if (res && banner && Date.now() - banner.at >= 8000 && Date.now() - banner.at < 9500) render(); }, 1000);
})();

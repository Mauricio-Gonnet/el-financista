// Imágenes del juego: el docente sube una lámina y acá se separa en piezas, sin fondo.
'use strict';

const LAMINAS = {
  naves: { titulo: 'Naves', columnas: 4, filas: 2, piezas: () => Object.keys(D.equipos).map((id) => [`nave-${id}`, D.equipos[id].nombre, D.equipos[id].color]) },
  etapas: { titulo: 'Construcciones', columnas: 3, filas: 1, piezas: () => [1, 2, 3].map((n) => [`etapa-${n}`, ETAPAS[n], '#fff']) },
};

const muestra = (piezas, url) => `<div class="piezas">${piezas.map(([n, t, c], i) => `<figure><span style="background:${c}">${url(n, i) ? `<img src="${esc(url(n, i))}" alt="">` : '–'}</span><figcaption>${esc(t)}</figcaption></figure>`).join('')}</div>`;

function panelImagenes() {
  return `<div class="panel"><h2>Naves y construcciones</h2><p>Subí la lámina completa: el juego la corta sola y saca el fondo.</p>${Object.entries(LAMINAS).map(([k, l]) => {
    const p = l.piezas(), hay = p.some(([n]) => D.imagenes[n]);
    return `<h3>${l.titulo}</h3>${hay ? muestra(p, (n) => D.imagenes[n]) : '<p class="gris">Todavía se usan los dibujos simples.</p>'}<input type="file" accept="image/*" data-lamina="${k}" hidden><div class="fila"><button type="button" data-subir="${k}">${hay ? 'Cambiar' : 'Subir la lámina'}</button>${p.some(([n]) => D.imagenes[n]?.startsWith('subidas/')) ? `<button type="button" class="vacio" data-sacar="${k}">Quitar</button>` : ''}</div>`;
  }).join('')}</div>`;
}

function conectarImagenes(alCambiar) {
  const refrescar = async () => { D = await api('datos'); await alCambiar(); };
  app.querySelectorAll('[data-subir]').forEach((b) => {
    const entrada = app.querySelector(`[data-lamina="${b.dataset.subir}"]`);
    b.onclick = () => entrada.click();
    entrada.onchange = () => entrada.files[0] && hacer(b, async () => {
      const l = LAMINAS[b.dataset.subir];
      const piezas = await cortar(entrada.files[0], l.columnas, l.filas);
      entrada.value = '';
      confirmar(l, piezas, refrescar);
    });
  });
  app.querySelectorAll('[data-sacar]').forEach((b) => {
    b.onclick = () => confirm('¿Quitar estas imágenes?') && hacer(b, async () => { await api('imagen_quitar', { lamina: b.dataset.sacar }); await refrescar(); });
  });
}

function confirmar(l, piezas, refrescar) {
  const d = document.createElement('dialog'), nombres = l.piezas();
  d.innerHTML = `<form class="campos"><h2>¿Se cortaron bien?</h2>${muestra(nombres, (n, i) => piezas[i].toDataURL())}<p class="gris">Si alguna salió cortada o con restos de fondo, cancelá y generá otra lámina.</p><button class="sol">Guardar</button><button type="button" class="enlace">Cancelar</button></form>`;
  document.body.append(d);
  d.onclose = () => d.remove();
  d.querySelector('.enlace').onclick = () => d.close();
  d.querySelector('form').onsubmit = (ev) => {
    ev.preventDefault();
    hacer(d.querySelector('.sol'), async () => {
      for (const [i, [nombre]] of nombres.entries()) {
        const cuerpo = await new Promise((r) => { piezas[i].toBlob(r, 'image/png'); });
        const r = await fetch(`api.php?a=imagen&nombre=${nombre}`, { method: 'POST', headers: { 'Content-Type': 'application/octet-stream' }, body: cuerpo });
        const x = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(x.error || 'No se pudo guardar la imagen.');
      }
      d.close();
      await refrescar();
      aviso('Imágenes guardadas.');
    });
  };
  d.showModal();
}

/** Corta una lámina en columnas × filas piezas. Devuelve un canvas cuadrado y transparente por pieza. */
async function cortar(archivo, columnas, filas) {
  const foto = await createImageBitmap(archivo).catch(() => { throw new Error('Ese archivo no es una imagen.'); });
  const k = Math.min(1, 1800 / Math.max(foto.width, foto.height)), w = Math.round(foto.width * k), h = Math.round(foto.height * k);
  const c = Object.assign(document.createElement('canvas'), { width: w, height: h }), x = c.getContext('2d', { willReadFrequently: true });
  x.drawImage(foto, 0, 0, w, h);
  const im = x.getImageData(0, 0, w, h), p = im.data;
  sacarFondo(p, w, h);

  // Cada mancha separada va entera al lugar donde está su centro, aunque se pase un poco de su cuadro.
  const de = new Int32Array(w * h).fill(-1), manchas = [];
  for (let i = 0; i < w * h; i++) {
    if (de[i] >= 0 || p[i * 4 + 3] < 60) continue;
    const m = { n: 0, sx: 0, sy: 0 }, pila = [i];
    de[i] = manchas.length;
    while (pila.length) {
      const q = pila.pop(), qx = q % w, qy = (q - qx) / w;
      m.n++; m.sx += qx; m.sy += qy;
      for (const [r, vale] of [[q - 1, qx > 0], [q + 1, qx < w - 1], [q - w, qy > 0], [q + w, qy < h - 1]]) {
        if (vale && de[r] < 0 && p[r * 4 + 3] >= 60) { de[r] = manchas.length; pila.push(r); }
      }
    }
    manchas.push(m);
  }
  const minimo = w * h / (columnas * filas) * 0.0015; // lo más chico es suciedad del fondo
  const cajas = Array.from({ length: columnas * filas }, () => ({ x0: w, y0: h, x1: -1, y1: -1 }));
  for (const m of manchas) m.lugar = m.n < minimo ? -1 : Math.min(filas - 1, Math.floor(m.sy / m.n / h * filas)) * columnas + Math.min(columnas - 1, Math.floor(m.sx / m.n / w * columnas));
  for (let i = 0; i < w * h; i++) {
    const g = de[i] < 0 ? -1 : manchas[de[i]].lugar;
    if (g < 0) continue;
    const b = cajas[g], px = i % w, py = (i - px) / w;
    b.x0 = Math.min(b.x0, px); b.x1 = Math.max(b.x1, px); b.y0 = Math.min(b.y0, py); b.y1 = Math.max(b.y1, py);
  }
  const faltan = cajas.filter((b) => b.x1 < 0).length;
  if (faltan) throw new Error(`La lámina tiene que mostrar ${columnas * filas} piezas separadas en ${filas === 1 ? 'una fila' : `${filas} filas`}. No encontré ${faltan}.`);
  return cajas.map((b, g) => {
    const bw = b.x1 - b.x0 + 1, bh = b.y1 - b.y0 + 1, pieza = new ImageData(bw, bh);
    for (let y = 0; y < bh; y++) {
      for (let q = 0; q < bw; q++) {
        const i = (y + b.y0) * w + q + b.x0, o = (y * bw + q) * 4, dueno = de[i];
        if (dueno >= 0 && manchas[dueno].lugar !== g) continue;
        for (let n = 0; n < 4; n++) pieza.data[o + n] = p[i * 4 + n];
      }
    }
    const t = Object.assign(document.createElement('canvas'), { width: bw, height: bh });
    t.getContext('2d').putImageData(pieza, 0, 0);
    const s = Object.assign(document.createElement('canvas'), { width: 320, height: 320 }), e = 312 / Math.max(bw, bh), sx = s.getContext('2d');
    sx.imageSmoothingQuality = 'high';
    sx.drawImage(t, (320 - bw * e) / 2, (320 - bh * e) / 2, bw * e, bh * e);
    return s;
  });
}

/** Vuelve transparente el fondo: verde liso, o cualquier color parejo pegado al borde. */
function sacarFondo(p, w, h) {
  const borde = [];
  for (let q = 0; q < w; q += 3) borde.push(q, (h - 1) * w + q);
  for (let y = 0; y < h; y += 3) borde.push(y * w, y * w + w - 1);
  const medio = (n) => borde.map((i) => p[i * 4 + n]).sort((a, b) => a - b)[borde.length >> 1];
  const [r, g, b, a] = [0, 1, 2, 3].map(medio);
  if (a < 30) return; // ya viene sin fondo
  if (g - Math.max(r, b) > 60) {
    for (let i = 0; i < p.length; i += 4) {
      const otro = Math.max(p[i], p[i + 2]), verde = (p[i + 1] - otro) / Math.max(1, p[i + 1]);
      p[i + 3] = Math.round(255 * Math.max(0, Math.min(1, (0.5 - verde) / 0.35)));
      if (p[i + 1] > otro) p[i + 1] = otro; // reflejo verde en los bordes
    }
    return;
  }
  const pila = borde.slice(), visto = new Uint8Array(w * h);
  while (pila.length) {
    const i = pila.pop();
    if (visto[i]) continue;
    visto[i] = 1;
    if (Math.hypot(p[i * 4] - r, p[i * 4 + 1] - g, p[i * 4 + 2] - b) > 48) continue;
    p[i * 4 + 3] = 0;
    const q = i % w;
    if (q > 0) pila.push(i - 1);
    if (q < w - 1) pila.push(i + 1);
    if (i >= w) pila.push(i - w);
    if (i < w * (h - 1)) pila.push(i + w);
  }
}

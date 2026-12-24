// Lector de las hojas de la prueba individual: busca los cuatro cuadrados negros, endereza el cuadro y mira cada burbuja.
// Trabaja en el teléfono, sin subir la foto a ningún lado. Las medidas (G) vienen de src/Exploradores/Prueba.php.
'use strict';

const LETRAS = 'ABCD';
const MINIMO_ANILLO = 0.09; // con las esquinas bien da más de 0,14; con una equivocada, menos de 0,05

/** Pasa los píxeles RGBA a gris. */
function aGris(rgba) {
  const g = new Uint8Array(rgba.length / 4);
  for (let i = 0, j = 0; i < g.length; i++, j += 4) g[i] = (rgba[j] * 77 + rgba[j + 1] * 150 + rgba[j + 2] * 29) >> 8;
  return g;
}

/** Marca lo que es más oscuro que su alrededor, para que una sombra no moleste. */
function binarizar(g, w, h) {
  const s = new Uint32Array((w + 1) * (h + 1));
  for (let y = 0; y < h; y++) {
    let f = 0;
    for (let x = 0; x < w; x++) {
      f += g[y * w + x];
      s[(y + 1) * (w + 1) + x + 1] = s[y * (w + 1) + x + 1] + f;
    }
  }
  const r = Math.round(Math.max(w, h) / 16), b = new Uint8Array(w * h);
  for (let y = 0; y < h; y++) {
    const y0 = Math.max(0, y - r), y1 = Math.min(h, y + r + 1);
    for (let x = 0; x < w; x++) {
      const x0 = Math.max(0, x - r), x1 = Math.min(w, x + r + 1);
      const m = (s[y1 * (w + 1) + x1] - s[y0 * (w + 1) + x1] - s[y1 * (w + 1) + x0] + s[y0 * (w + 1) + x0]) / ((y1 - y0) * (x1 - x0));
      if (g[y * w + x] < m * 0.72) b[y * w + x] = 1;
    }
  }
  return b;
}

/** Manchas negras macizas con forma de cuadrado, en cualquier posición. */
function cuadrados(b, w, h) {
  const pila = new Int32Array(w * h), out = [], minimo = w * h * 0.00012, maximo = w * h * 0.02;
  for (let i = 0; i < b.length; i++) {
    if (b[i] !== 1) continue;
    let n = 0, fin = 0, sx = 0, sy = 0, sxx = 0, syy = 0, borde = false;
    pila[fin++] = i;
    b[i] = 2;
    while (n < fin) {
      const p = pila[n++], x = p % w, y = (p - x) / w;
      sx += x; sy += y; sxx += x * x; syy += y * y;
      if (x < 3 || y < 3 || x > w - 4 || y > h - 4) { borde = true; continue; }
      for (const q of [p - 1, p + 1, p - w, p + w]) if (b[q] === 1) { b[q] = 2; pila[fin++] = q; }
    }
    if (borde || n < minimo || n > maximo) continue;
    const cx = sx / n, cy = sy / n, inercia = sxx / n - cx * cx + syy / n - cy * cy;
    // Un cuadrado macizo da 1; una letra, un anillo o una raya dan bastante menos.
    if (n / (6 * inercia) > 0.82) out.push({ x: cx, y: cy, n });
  }
  return out.sort((p, q) => q.n - p.n).slice(0, 14);
}

/** Transformación que lleva (0,0) (a,0) (a,b) (0,b) a los cuatro puntos dados. */
function proyeccion(p, a, b) {
  const dx1 = p[1].x - p[2].x, dx2 = p[3].x - p[2].x, dy1 = p[1].y - p[2].y, dy2 = p[3].y - p[2].y;
  const sx = p[0].x - p[1].x + p[2].x - p[3].x, sy = p[0].y - p[1].y + p[2].y - p[3].y;
  const det = dx1 * dy2 - dx2 * dy1;
  const g = (sx * dy2 - dx2 * sy) / det, h = (dx1 * sy - sx * dy1) / det;
  const m = [p[1].x - p[0].x + g * p[1].x, p[3].x - p[0].x + h * p[3].x, p[0].x, p[1].y - p[0].y + g * p[1].y, p[3].y - p[0].y + h * p[3].y, p[0].y, g, h];
  return (x, y) => {
    const u = x / a, v = y / b, d = m[6] * u + m[7] * v + 1;
    return { x: (m[0] * u + m[1] * v + m[2]) / d, y: (m[3] * u + m[4] * v + m[5]) / d };
  };
}

const largo = (p, q) => Math.hypot(p.x - q.x, p.y - q.y);

/** Grupos de cuatro cuadrados que pueden ser las esquinas, en el orden de las agujas del reloj. */
function esquinas(c, G) {
  const out = [];
  for (let i = 0; i < c.length; i++) for (let j = i + 1; j < c.length; j++) for (let k = j + 1; k < c.length; k++) for (let l = k + 1; l < c.length; l++) {
    const q = [c[i], c[j], c[k], c[l]];
    if (q[0].n > q[3].n * 3.5) break; // están ordenados por tamaño
    const mx = (q[0].x + q[1].x + q[2].x + q[3].x) / 4, my = (q[0].y + q[1].y + q[2].y + q[3].y) / 4;
    q.sort((p, r) => Math.atan2(p.y - my, p.x - mx) - Math.atan2(r.y - my, r.x - mx));
    let convexo = true;
    for (let t = 0; t < 4; t++) {
      const [p, r, s] = [q[t], q[(t + 1) % 4], q[(t + 2) % 4]];
      if ((r.x - p.x) * (s.y - r.y) - (r.y - p.y) * (s.x - r.x) <= 0) convexo = false;
    }
    if (!convexo) continue;
    if (largo(q[0], q[1]) + largo(q[2], q[3]) < largo(q[1], q[2]) + largo(q[3], q[0])) q.push(q.shift());
    const a = largo(q[0], q[1]), a2 = largo(q[2], q[3]), b = largo(q[1], q[2]), b2 = largo(q[3], q[0]);
    if (Math.max(a, a2) > 1.6 * Math.min(a, a2) || Math.max(b, b2) > 1.6 * Math.min(b, b2)) continue;
    const forma = (a + a2) / (b + b2) / (G.ancho / G.alto);
    if (forma < 0.55 || forma > 1.8) continue;
    // El tamaño de los cuadrados tiene que corresponder al del cuadro.
    const area = (q[0].n + q[1].n + q[2].n + q[3].n) / 4, esperada = ((a + a2) / 2) * ((b + b2) / 2) * (G.marca * G.marca) / (G.ancho * G.alto);
    if (area < esperada * 0.55 || area > esperada * 1.8) continue;
    out.push(q, [q[2], q[3], q[0], q[1]]);
  }
  return out;
}

function control(datos) {
  let r = 0x3FF;
  for (let i = 21; i >= 0; i--) {
    const b = ((datos >> i) & 1) ^ (r >> 9);
    r = (r << 1) & 0x3FF;
    if (b) r ^= 0x233;
  }
  return r;
}

const mediana = (a) => [...a].sort((x, y) => x - y)[a.length >> 1];

/**
 * Lee una imagen en gris. Gs son los cuadros posibles: el común y el de la versión larga.
 * Devuelve null si no hay una hoja completa, o { prueba, hoja, marcas, dudas, esquinas, G }.
 * marcas tiene un lugar por burbuja del cuadro: A a D, '-' en blanco, '*' más de una. dudas son los números de pregunta (desde 0) que conviene mirar.
 */
function leerHoja(g, w, h, Gs) {
  const punto = (p) => {
    const x = Math.min(w - 2, Math.max(0, p.x)), y = Math.min(h - 2, Math.max(0, p.y)), i = x | 0, j = y | 0, u = x - i, v = y - j, k = j * w + i;
    return (g[k] * (1 - u) + g[k + 1] * u) * (1 - v) + (g[k + w] * (1 - u) + g[k + w + 1] * u) * v;
  };
  const disco = (P, x, y, r) => {
    let s = punto(P(x, y));
    for (let i = 0; i < 6; i++) s += punto(P(x + r * 0.5 * Math.cos(i * 1.047), y + r * 0.5 * Math.sin(i * 1.047)));
    for (let i = 0; i < 12; i++) s += punto(P(x + r * Math.cos(i * 0.5236), y + r * Math.sin(i * 0.5236)));
    return s / 19;
  };
  const manchas = cuadrados(binarizar(g, w, h), w, h);
  for (const [larga, G] of Gs.entries()) for (const q of esquinas(manchas, G)) {
    const P = proyeccion(q, G.ancho, G.alto);
    // Cada cuadrado tiene que medir lo que corresponde en su lugar; una burbuja rellena cerca de una esquina es más chica.
    const medidas = [[0, 0], [G.ancho, 0], [G.ancho, G.alto], [0, G.alto]].map(([x, y], i) => {
      const [a, b, c, d] = [[-1, -1], [1, -1], [1, 1], [-1, 1]].map(([u, v]) => P(x + u * G.marca / 2, y + v * G.marca / 2));
      return q[i].n / (Math.abs((c.x - a.x) * (d.y - b.y) - (c.y - a.y) * (d.x - b.x)) / 2);
    });
    if (Math.min(...medidas) < 0.65 || Math.max(...medidas) > 1.5) continue;
    // La tira de casillas. El papel de comparación se toma justo arriba de cada casilla.
    const negro = mediana([[0, 0], [G.ancho, 0], [G.ancho, G.alto], [0, G.alto]].map(([x, y]) => disco(P, x, y, 2)));
    const bits = [], papeles = [];
    for (let i = 0; i < G.casillas; i++) {
      const x = G.tiraX + (i + 0.5) * G.casilla, blanco = disco(P, x, G.alto - G.tiraAlto / 2 - 2.6, 0.9);
      if (blanco - negro < 30) break;
      papeles.push(blanco);
      bits.push((blanco - disco(P, x, G.alto, 0.9)) / (blanco - negro) > 0.5 ? 1 : 0);
    }
    if (bits.length !== G.casillas || !bits[0] || !bits.at(-1)) continue;
    const datos = parseInt(bits.slice(1, 23).join(''), 2);
    if (parseInt(bits.slice(23, 33).join(''), 2) !== control(datos)) continue;
    // El número de hoja dice qué versión es: desde 128, la larga.
    if (((datos & 0xFF) >= 128 ? 1 : 0) !== larga) continue;

    const contraste = 1 - negro / mediana(papeles);
    const filas = [], anillos = [], sombra = new Set();
    for (let i = 0; i < G.columnas * G.filas; i++) {
      const x0 = G.x + Math.floor(i / G.filas) * G.entreColumnas, y0 = G.y + (i % G.filas) * G.entreFilas;
      // Si el papel está un poco curvo, las burbujas quedan corridas: se busca dónde calzan mejor los cuatro anillos.
      let mejor = Infinity, ox = 0, oy = 0;
      for (let dy = -1.6; dy <= 1.61; dy += 0.4) for (let dx = -1.6; dx <= 1.61; dx += 0.4) {
        let s = (dx * dx + dy * dy) * 6;
        for (let k = 0; k < 4; k++) for (let t = 0; t < 12; t++) s += punto(P(x0 + dx + k * G.entreBurbujas + G.radio * Math.cos(t * 0.5236), y0 + dy + G.radio * Math.sin(t * 0.5236)));
        if (s < mejor) { mejor = s; ox = dx; oy = dy; }
      }
      // Qué tan claro se ve cada anillo: del lado de afuera hay papel y en la línea, tinta.
      for (let k = 0; k < 4; k++) {
        let linea = 0, afuera = 0;
        for (let t = 0; t < 12; t++) {
          const c = Math.cos(t * 0.5236), n = Math.sin(t * 0.5236), x = x0 + ox + k * G.entreBurbujas, y = y0 + oy;
          linea += punto(P(x + G.radio * c, y + G.radio * n));
          afuera += punto(P(x + G.radio * 1.4 * c, y + G.radio * 1.4 * n));
        }
        anillos.push(1 - linea / afuera);
      }
      // El papel se compara alrededor de cada burbuja, porque puede haber una sombra que corte la hoja.
      filas.push([0, 1, 2, 3].map((k) => {
        const x = x0 + ox + k * G.entreBurbujas, y = y0 + oy, dx = G.entreBurbujas / 2, dy = G.entreFilas / 2;
        const cerca = [[-dx, 0], [dx, 0], [0, -dy], [0, dy], [-dx, -dy], [dx, dy], [-dx, dy], [dx, -dy]].map(([u, v]) => disco(P, x + u, y + v, 0.5));
        const centro = disco(P, x, y, G.radio * 0.62), oscuro = (papel) => (1 - centro / Math.max(1, papel)) / contraste;
        if (oscuro(mediana(cerca)) > 0.09 && oscuro(Math.min(...cerca)) < 0.07) sombra.add(i);
        return oscuro(mediana(cerca));
      }));
    }
    // Si los anillos no están donde deberían, se tomó otra cosa por esquina. Las 12 primeras preguntas están siempre.
    const calza = mediana(anillos.slice(0, 48));
    if (calza < MINIMO_ANILLO) continue;
    // Lo que oscurece la letra impresa dentro de una burbuja vacía.
    const vacia = Math.max(0, Math.min(0.15, mediana(filas.map((f) => Math.min(...f)))));
    const dudas = [];
    const marcas = filas.map((f, i) => {
      const orden = [0, 1, 2, 3].sort((a, b) => f[b] - f[a]), a = f[orden[0]] - vacia, b = f[orden[1]] - vacia;
      if (a < 0.09) { if (a > 0.05) dudas.push(i); return '-'; }
      if (a < 0.14 || sombra.has(i) || (b > 0.07 && b > a * 0.3)) dudas.push(i);
      if (b > 0.13 && b > a * 0.6) return '*';
      return LETRAS[orden[0]];
    }).join('');
    return { prueba: datos >> 8, hoja: datos & 0xFF, marcas, dudas, esquinas: q, niveles: filas, calza, G };
  }
  return null;
}

if (typeof module !== 'undefined') module.exports = { aGris, leerHoja };

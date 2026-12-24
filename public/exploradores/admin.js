// Administración de Exploradores: reúne todo lo del docente. La página está en admin/ y toma las direcciones desde exploradores/.
'use strict';

const cuantos = (n, uno, varios) => `${n} ${n === 1 ? uno : varios}`;
const pdf = (nombre, archivo, detalle = '') => `<li><span><b>${esc(nombre)}</b>${detalle ? `<br><small class="gris">${detalle}</small>` : ''}</span><a class="boton" href="${esc(archivo)}" target="_blank" rel="noopener" aria-label="Abrir ${esc(nombre)}">Abrir</a><button class="vacio" data-copiar="${esc(archivo)}" aria-label="Copiar el enlace de ${esc(nombre)}">Copiar enlace</button></li>`;

async function inicio() {
  let r;
  try {
    r = await api('listar');
  } catch (e) {
    if (e.sesion) { pedirClave(inicio); return; }
    throw e;
  }
  const { partidas, clases, planetas } = r;
  const recientes = partidas.slice(0, 3);
  app.innerHTML = `<header class="barra"><h1>Administración de Exploradores</h1><button id="salir">Salir</button></header>${menu('admin/')}<div class="cuerpo"><div class="columnas anchas">
    <section class="panel"><h2>Partidas y proyector</h2><p>Creá la partida, manejala desde acá y abrí el proyector para la clase.</p><a class="boton sol" href="docente.html">Crear una partida</a>
      ${recientes.length ? `<ul class="partidas">${recientes.map((p) => `<li><span><b>${p.codigo}</b>${p.clase ? ` ${esc(p.clase)}` : ''}<br><small class="gris">${cuantos(p.equipos, 'equipo', 'equipos')}, ${p.fase === 'fin' ? 'terminada' : p.fase === 'espera' ? 'esperando equipos' : 'en juego'}</small></span><a class="boton" href="docente.html?g=${p.codigo}" aria-label="Abrir la partida ${p.codigo}">Abrir</a></li>`).join('')}</ul>${partidas.length > 3 ? `<a href="docente.html">Ver las ${partidas.length} partidas</a>` : ''}` : ''}
      <p class="gris">En Partidas también cambiás el video de introducción y las imágenes de las naves.</p></section>
    <section class="panel"><h2>Grupos, notas y prueba</h2>${clases.length ? `<p>Elegí qué querés hacer con cada clase.</p><ul class="clases">${clases.map((c) => `<li><b>${esc(c.nombre)}</b> <small class="gris">${cuantos(c.grupos, 'grupo', 'grupos')}, ${cuantos(c.estudiantes, 'estudiante', 'estudiantes')}</small><div class="fila">${[['grupos', 'Grupos'], ...(c.grupos ? [['calificar', 'Calificar'], ['prueba', 'Prueba para escanear'], ['notas', 'Notas']] : [])].map(([v, t]) => `<a class="boton" href="clases.html?c=${c.id}&v=${v}">${t}</a>`).join('')}</div></li>`).join('')}</ul><a href="clases.html">Crear o borrar clases</a>` : '<p>Empezá por crear una clase y cargar sus grupos. Después podés calificar las presentaciones, imprimir la prueba de cada estudiante y corregirla con la cámara.</p><a class="boton sol" href="clases.html">Crear la primera clase</a>'}
      <p class="gris">Los nombres y las notas solo se ven con tu usuario y contraseña.</p></section>
    <section class="panel"><h2>Para los estudiantes</h2><p>Abrí cada PDF para imprimirlo o copiá el enlace para mandárselo.</p><ul class="partidas">${D.manual ? pdf('Manual del juego', D.manual.split('?')[0], 'Para leer antes de jugar') : ''}${planetas.map((p) => pdf(p.nombre, p.archivo, 'Hoja de la presentación oral')).join('')}</ul></section>
    <section class="panel"><h2>Preguntas y respuestas</h2><p>Todas las preguntas del juego, por categoría, con las opciones y la respuesta correcta.</p><a class="boton" href="api.php?a=preguntas">Descargar el PDF</a><p class="gris">Los estudiantes no lo ven: solo se descarga con tu usuario y contraseña.</p></section>
    <section class="panel"><h2>Actualizar Exploradores</h2><p id="version" role="status">Buscando si hay una versión nueva…</p><button id="actualizar">Actualizar ahora</button><p class="gris">No borra las clases, las notas, las partidas ni lo que subiste. Mejor no actualizar durante una partida.</p></section></div></div>`;
  document.getElementById('salir').onclick = (ev) => hacer(ev.target, async () => { await api('salir', {}); pedirClave(inicio); });
  const version = document.getElementById('version');
  api('version').then((v) => { if (v.nueva) version.closest('.panel').style.order = -1; version.innerHTML = v.nueva ? `<b>Hay una versión nueva</b>${v.fecha ? ` del ${v.fecha}` : ''}. Tenés la ${esc(v.app)}.` : `✓ Ya tenés la última versión, la ${esc(v.app)}.`; }).catch((e) => { version.textContent = `No se pudo consultar: ${e.message}`; });
  document.getElementById('actualizar').onclick = (ev) => hacer(ev.target, async () => {
    ev.target.textContent = 'Actualizando…';
    try {
      const { archivos } = await api('actualizar', {});
      sessionStorage.setItem('exp:actualizado', archivos);
      location.reload();
    } finally { ev.target.textContent = 'Actualizar ahora'; }
  });
  if (sessionStorage.getItem('exp:actualizado')) { sessionStorage.removeItem('exp:actualizado'); aviso('Listo: Exploradores quedó actualizado.'); }
  app.querySelectorAll('[data-copiar]').forEach((b) => {
    b.onclick = async () => {
      const enlace = new URL(b.dataset.copiar, document.baseURI).href;
      try { await navigator.clipboard.writeText(enlace); aviso('Enlace copiado.'); } catch { prompt('Copiá este enlace:', enlace); }
    };
  });
}

api('datos').then((d) => { D = d; return inicio(); }).catch((e) => { app.innerHTML = `<p class="cargando">${esc(e.message)}</p>`; });

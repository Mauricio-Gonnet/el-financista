<?php
declare(strict_types=1);

// Página de administración: actualizar el juego desde GitHub con un clic.

use Financista\Store;
use Financista\Updater;

require __DIR__ . '/../src/Updater.php';
require __DIR__ . '/../src/Engine.php';
require __DIR__ . '/../src/Store.php';
require __DIR__ . '/../src/Images.php';
require __DIR__ . '/../src/Exploradores/Sesion.php';

use Financista\Images;

$root = dirname(__DIR__);
$config = is_file($root . '/config.php') ? require $root . '/config.php' : [];
date_default_timezone_set($config['timezone'] ?? 'America/Montevideo');

session_name('financista_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

$explorers = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/exploradores/';

$msg = '';
$err = '';
$configured = !empty($config['admin_user']) && !empty($config['admin_pass_hash']);

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrfOk = isset($_POST['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);

if ($configured && ($_POST['do'] ?? '') === 'login' && $csrfOk) {
    $ok = hash_equals((string)$config['admin_user'], (string)($_POST['user'] ?? ''))
        && password_verify((string)($_POST['pass'] ?? ''), (string)$config['admin_pass_hash']);
    if ($ok) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
    } else {
        sleep(2);
        $err = 'Usuario o contraseña incorrectos.';
    }
}
if (($_POST['do'] ?? '') === 'logout' && $csrfOk) {
    $_SESSION = [];
    session_destroy();
    \Exploradores\Sesion::cerrar($explorers);
    header('Location: admin.php');
    exit;
}

$logged = !empty($_SESSION['admin']);
$updater = new Updater($root, (string)($config['github_repo'] ?? 'Mauricio-Gonnet/el-financista'), (string)($config['github_token'] ?? ''));
$latest = null;

// Las páginas del docente de Exploradores se abren con esta misma sesión, sin volver a pedir la contraseña.
$go = ['clases' => 'clases.html', 'docente' => 'docente.html'][(string)($_GET['ir'] ?? '')] ?? null;
if ($logged && $go !== null) {
    \Exploradores\Sesion::abrir($config, $explorers);
    header("Location: exploradores/$go");
    exit;
}

if ($logged && ($_GET['pdf'] ?? '') === 'preguntas') {
    require $root . '/src/Exploradores/Juego.php';
    require $root . '/src/Exploradores/Cuestionario.php';
    \Exploradores\Cuestionario::crear(\Exploradores\Juego::cargar($root))->Output('D', \Exploradores\Cuestionario::ARCHIVO);
    exit;
}

if ($logged && $csrfOk && ($_POST['do'] ?? '') === 'update') {
    try {
        @set_time_limit(180);
        $n = $updater->update();
        $msg = "Listo: se actualizaron $n archivos. Recargá el juego en los teléfonos y en la tele.";
    } catch (Throwable $e) {
        $err = 'No se pudo actualizar: ' . $e->getMessage();
    }
}
if ($logged && $csrfOk && ($_POST['do'] ?? '') === 'upload') {
    try {
        $f = $_FILES['zip'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('No llegó ningún archivo.');
        }
        $n = Updater::installZip($f['tmp_name'], $root);
        @unlink($root . '/.commit');
        $msg = "Listo: se instalaron $n archivos del zip.";
    } catch (Throwable $e) {
        $err = 'No se pudo instalar el zip: ' . $e->getMessage();
    }
}
$games = null;
$statusNames = ['lobby' => 'Esperando jugadores', 'playing' => 'En juego', 'finished' => 'Terminada'];
if ($logged && !empty($config['db_dsn'])) {
    if (($_POST['do'] ?? '') === 'delete') {
        $view = 'partidas';
    }
    try {
        $store = new Store($config);
        if ($csrfOk && ($_POST['do'] ?? '') === 'delete') {
            $codes = array_filter(array_map('strval', (array)($_POST['codes'] ?? [])));
            $n = 0;
            foreach ($codes as $c) {
                $n += $store->delete(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c))) ? 1 : 0;
            }
            $msg = $n === 1 ? 'Se borró 1 partida.' : "Se borraron $n partidas.";
        }
        $games = $store->listGames();
    } catch (Throwable $e) {
        $err = $err ?: 'No se pudo leer la base de datos: ' . $e->getMessage();
    }
}
if ($logged) {
    try {
        $latest = $updater->latest();
    } catch (Throwable $e) {
        $err = $err ?: 'No se pudo consultar GitHub: ' . $e->getMessage();
    }
}
$installed = $updater->installed();

// ---- imágenes
$view = in_array($_GET['v'] ?? '', ['partidas', 'imagenes'], true) ? $_GET['v'] : 'inicio';
$gameData = json_decode((string)file_get_contents($root . '/data/financista.json'), true) ?: [];
$images = new Images(__DIR__);
if ($logged && $csrfOk && in_array($_POST['do'] ?? '', ['img_upload', 'img_delete'], true)) {
    $view = 'imagenes';
    $name = basename((string)($_POST['name'] ?? ''));
    try {
        if (!Images::validName($name, $gameData)) {
            throw new RuntimeException('Lugar de imagen desconocido.');
        }
        if ($_POST['do'] === 'img_delete') {
            $images->delete($name);
            $msg = 'Se quitó la imagen subida; vuelve a verse la original.';
        } else {
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException($f && $f['error'] === UPLOAD_ERR_INI_SIZE ? 'La imagen es demasiado grande para el servidor.' : 'No llegó ninguna imagen.');
            }
            $w = $name !== '' && str_starts_with($name, 'lote-') ? 1152 : 1280;
            $h = $w === 1152 ? 864 : 720;
            $images->save($f['tmp_name'], $name, $w, $h);
            $msg = 'Imagen guardada: ' . $name;
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}
$repoFiles = array_flip($images->repoFiles());
$customFiles = $images->customFiles();
$openGroup = (string)($_POST['group'] ?? $_GET['g'] ?? '');
?><!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>El Financista · Administración</title>
  <link rel="stylesheet" href="style.css?v=<?= h(trim((string)@file_get_contents($root . '/VERSION'))) ?>">
</head>
<body class="phone admin">
  <header class="topbar"><div class="brand">Administración</div><?php if ($logged): ?><form method="post" class="adm-logout"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="logout"><button class="ghost">Salir</button></form><?php endif; ?></header>
  <main>
    <?php if ($msg): ?><div class="adm-msg ok"><?= h($msg) ?></div><?php endif; ?>
    <?php if ($err): ?><div class="adm-msg neg"><?= h($err) ?></div><?php endif; ?>

    <?php if (!$configured): ?>
      <section class="panel"><p>Falta configurar el usuario de administración en <code>config.php</code> (<code>admin_user</code> y <code>admin_pass_hash</code>).</p></section>
    <?php elseif (!$logged): ?>
      <section class="panel adm-login">
        <h2>Entrar</h2>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="login">
          <label>Usuario<input name="user" autocomplete="username" required></label>
          <label>Contraseña<input name="pass" type="password" autocomplete="current-password" required></label>
          <button class="primary big">Entrar</button>
        </form>
      </section>
    <?php else: ?>
      <nav class="adm-nav">
        <a href="?v=inicio" class="<?= $view === 'inicio' ? 'on' : '' ?>">⟳ Actualizar</a>
        <a href="?v=partidas" class="<?= $view === 'partidas' ? 'on' : '' ?>">🎲 Partidas<?= $games ? ' (' . count($games) . ')' : '' ?></a>
        <a href="?v=imagenes" class="<?= $view === 'imagenes' ? 'on' : '' ?>">🖼️ Imágenes</a>
      </nav>

      <?php if ($view === 'inicio'): ?>
      <section class="panel">
        <h2>Actualizar el juego</h2>
        <div class="adm-versions">
          <div><small>Instalada</small><b><?= $installed ? h(substr($installed, 0, 7)) : '—' ?></b></div>
          <div><small>En GitHub</small><b><?= $latest ? h(substr($latest['sha'], 0, 7)) : '—' ?></b></div>
        </div>
        <?php if ($latest): ?>
          <p class="muted adm-commit"><?= h($latest['message']) ?><br><?= h($latest['date'] ? date('d/m/Y H:i', strtotime($latest['date'])) : '') ?></p>
          <?php if ($installed === $latest['sha']): ?><p class="adm-uptodate">✓ Ya tenés la última versión.</p><?php endif; ?>
        <?php endif; ?>
        <form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Actualizando…'">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="update">
          <button class="primary big">Actualizar ahora</button>
        </form>
        <p class="muted">Baja la última versión desde GitHub. No toca <code>config.php</code>, la base de datos, las partidas ni las imágenes que subas acá.</p>
      </section>
      <section class="panel">
        <h3>Exploradores del Sistema Solar</h3>
        <p><a href="?ir=clases" target="_blank"><b>Grupos, calificaciones y prueba individual</b></a> · <a href="?ir=docente" target="_blank">Crear y dirigir partidas</a> · <a href="?pdf=preguntas">Descargar las preguntas y respuestas (PDF)</a></p>
        <p class="muted">En Grupos y calificaciones cargás los estudiantes, ponés las notas de las presentaciones y ves el promedio final. En la pestaña Prueba imprimís una prueba distinta para cada estudiante y la corregís con la cámara. Solo se ve con tu usuario y contraseña.</p>
        <p class="muted">El PDF tiene todas las preguntas por categoría, con las opciones y la respuesta correcta. Solo se descarga con la sesión de administración iniciada.</p>
      </section>
      <section class="panel">
        <h3>Accesos</h3>
        <p><a href="./" target="_blank">Abrir el juego</a> · <a href="tv.html" target="_blank">Pantalla de la tele</a></p>
        <details><summary>Instalar desde un zip (avanzado)</summary>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="upload">
            <label>Archivo zip<input type="file" name="zip" accept=".zip" required></label>
            <button>Subir e instalar</button>
          </form>
        </details>
      </section>

      <?php elseif ($view === 'partidas'): ?>
      <section class="panel">
        <h2>Partidas</h2>
        <?php if ($games === null): ?>
          <p class="muted">No se pudo leer la lista de partidas.</p>
        <?php elseif (!$games): ?>
          <p class="muted">No hay partidas guardadas.</p>
        <?php else: ?>
          <form method="post" onsubmit="return confirm('¿Borrar las partidas marcadas? No se pueden recuperar.')">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <input type="hidden" name="do" value="delete">
            <label class="adm-check adm-all"><input type="checkbox" onclick="this.form.querySelectorAll('input[name=&quot;codes[]&quot;]').forEach(c => c.checked = this.checked)"><span>Marcar todas</span></label>
            <?php foreach ($games as $gm): ?>
              <label class="adm-check adm-game">
                <input type="checkbox" name="codes[]" value="<?= h($gm['code']) ?>">
                <span><b><?= h($gm['code']) ?></b> <em class="st st-<?= h($gm['status']) ?>"><?= h($statusNames[$gm['status']] ?? $gm['status']) ?></em><br>
                  <small class="muted"><?= h(implode(', ', $gm['players'])) ?> · <?= h(date('d/m H:i', strtotime($gm['updated_at']))) ?></small></span>
              </label>
            <?php endforeach; ?>
            <button class="danger">Borrar las marcadas</button>
          </form>
          <p class="muted">Borrar una partida la elimina para todos. Los teléfonos y la tele vuelven al inicio solos.</p>
        <?php endif; ?>
      </section>

      <?php else: ?>
      <section class="panel">
        <h2>Imágenes</h2>
        <p class="muted">Tocá un recuadro para subir o cambiar su foto. Se recorta sola al formato correcto (4:3 los lotes, 16:9 lo demás) y se ve en el juego al recargar. <b>✓</b> = subida por vos · <b>•</b> = la del juego · vacío = falta.</p>
      </section>
      <?php foreach (Images::slots($gameData) as $group => $items):
        $done = 0;
        foreach ($items as $it) { $done += (isset($customFiles[$it['name']]) || isset($repoFiles[$it['name']])) ? 1 : 0; }
        $gid = 'g' . substr(md5($group), 0, 8); ?>
      <details class="panel adm-group" id="<?= $gid ?>" <?= $openGroup === $gid ? 'open' : '' ?>>
        <summary><span><?= h($group) ?></span><span class="adm-count <?= $done === count($items) ? 'full' : '' ?>"><?= $done ?>/<?= count($items) ?></span></summary>
        <div class="adm-grid <?= str_starts_with($group, "Lote ") ? "adm-lots" : "" ?>">
          <?php foreach ($items as $it):
            $src = isset($customFiles[$it['name']]) ? 'img/subidas/' . $it['name'] . '?t=' . $customFiles[$it['name']] : (isset($repoFiles[$it['name']]) ? 'img/' . $it['name'] : '');
            $kind = isset($customFiles[$it['name']]) ? 'custom' : ($src ? 'repo' : 'missing'); ?>
            <form method="post" enctype="multipart/form-data" class="adm-slot <?= $kind ?>">
              <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
              <input type="hidden" name="do" value="img_upload">
              <input type="hidden" name="name" value="<?= h($it['name']) ?>">
              <input type="hidden" name="group" value="<?= $gid ?>">
              <label class="adm-thumb" style="aspect-ratio:<?= $it['w'] ?>/<?= $it['h'] ?>">
                <?php if ($src): ?><img src="<?= h($src) ?>" alt="" loading="lazy"><?php else: ?><span>＋</span><?php endif; ?>
                <input type="file" name="file" accept="image/*" onchange="this.form.classList.add('busy');this.form.submit()">
              </label>
              <div class="adm-slot-label"><?= $kind === 'custom' ? '✓ ' : ($kind === 'repo' ? '• ' : '') ?><?= h($it['label']) ?></div>
              <?php if ($kind === 'custom'): ?><button class="ghost adm-undo" name="do" value="img_delete" formnovalidate onclick="return confirm('¿Quitar la foto subida?')">Quitar</button><?php endif; ?>
            </form>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
      <?php endif; ?>
    <?php endif; ?>
  </main>
  <?php if ($openGroup): ?><script>document.getElementById(<?= json_encode($openGroup) ?>)?.scrollIntoView();</script><?php endif; ?>
</body>
</html>

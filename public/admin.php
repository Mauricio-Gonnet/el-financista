<?php
declare(strict_types=1);

// Página de administración: actualizar el juego desde GitHub con un clic.

use Financista\Store;
use Financista\Updater;

require __DIR__ . '/../src/Updater.php';
require __DIR__ . '/../src/Engine.php';
require __DIR__ . '/../src/Store.php';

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
    header('Location: admin.php');
    exit;
}

$logged = !empty($_SESSION['admin']);
$updater = new Updater($root, (string)($config['github_repo'] ?? 'Mauricio-Gonnet/el-financista'), (string)($config['github_token'] ?? ''));
$latest = null;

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
?><!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>El Financista · Administración</title>
  <link rel="stylesheet" href="style.css">
</head>
<body class="phone">
  <header class="topbar"><div class="brand">El Financista · Administración</div></header>
  <main>
    <?php if ($msg): ?><section class="panel ok"><?= h($msg) ?></section><?php endif; ?>
    <?php if ($err): ?><section class="panel neg"><?= h($err) ?></section><?php endif; ?>

    <?php if (!$configured): ?>
      <section class="panel"><p>Falta configurar el usuario de administración en <code>config.php</code> (<code>admin_user</code> y <code>admin_pass_hash</code>).</p></section>
    <?php elseif (!$logged): ?>
      <section class="panel">
        <h2>Entrar</h2>
        <form method="post">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="login">
          <label>Usuario<input name="user" autocomplete="username" required></label>
          <label>Contraseña<input name="pass" type="password" autocomplete="current-password" required></label>
          <button class="primary">Entrar</button>
        </form>
      </section>
    <?php else: ?>
      <section class="panel">
        <h2>Actualizar el juego</h2>
        <p>Versión instalada: <b><?= $installed ? h(substr($installed, 0, 7)) : 'desconocida' ?></b></p>
        <?php if ($latest): ?>
          <p>Última versión en GitHub: <b><?= h(substr($latest['sha'], 0, 7)) ?></b><br>
          <small class="muted"><?= h($latest['message']) ?> · <?= h($latest['date'] ? date('d/m/Y H:i', strtotime($latest['date'])) : '') ?></small></p>
          <?php if ($installed === $latest['sha']): ?>
            <p class="ok">Ya tenés la última versión.</p>
          <?php endif; ?>
        <?php endif; ?>
        <form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Actualizando…'">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="update">
          <button class="primary big">Actualizar ahora</button>
        </form>
        <p class="muted">Baja la última versión desde GitHub y reemplaza los archivos del juego. No toca <code>config.php</code>, la base de datos ni las partidas.</p>
      </section>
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
            <p><label class="inline"><input type="checkbox" onclick="this.form.querySelectorAll('input[name=&quot;codes[]&quot;]').forEach(c => c.checked = this.checked)"> Marcar todas</label></p>
            <?php foreach ($games as $gm): ?>
              <label class="row game-row">
                <span><input type="checkbox" name="codes[]" value="<?= h($gm['code']) ?>">
                  <b><?= h($gm['code']) ?></b> · <?= h($statusNames[$gm['status']] ?? $gm['status']) ?><br>
                  <small class="muted"><?= h(implode(', ', $gm['players'])) ?> · última jugada <?= h(date('d/m/Y H:i', strtotime($gm['updated_at']))) ?></small></span>
              </label>
            <?php endforeach; ?>
            <button class="danger">Borrar las marcadas</button>
          </form>
          <p class="muted">Borrar una partida la elimina para todos. Los teléfonos y la tele vuelven al inicio solos.</p>
        <?php endif; ?>
      </section>
      <section class="panel">
        <h3>Instalar desde un zip (opcional)</h3>
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
          <input type="hidden" name="do" value="upload">
          <label>Archivo zip<input type="file" name="zip" accept=".zip" required></label>
          <button>Subir e instalar</button>
        </form>
      </section>
      <section class="panel center">
        <a href="./">Ir al juego</a>
        <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="logout"><button class="ghost">Salir</button></form>
      </section>
    <?php endif; ?>
  </main>
</body>
</html>

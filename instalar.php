<?php
// Instalador de El Financista. Va en financista/public/instalar.php.
// Baja el juego desde GitHub, crea config.php y se borra solo.
declare(strict_types=1);
$root = dirname(__DIR__);
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function get($url, $token) {
    $hd = ['User-Agent: el-financista-installer', 'Accept: application/vnd.github+json'];
    if ($token !== '') $hd[] = 'Authorization: Bearer ' . $token;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => $hd, CURLOPT_TIMEOUT => 120]);
    $b = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $e = curl_error($ch); curl_close($ch);
    if ($b === false) throw new Exception("No se pudo conectar con GitHub: $e");
    if ($code >= 400) throw new Exception("GitHub respondió $code. Revisá el repositorio y el token.");
    return $b;
}
$err = ''; $done = false;
if (is_file("$root/config.php")) { $err = 'El juego ya está instalado. Borrá este archivo (instalar.php) y usá admin.php para actualizar.'; }
elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $p = array_map('trim', $_POST);
        foreach (['repo', 'db', 'dbuser', 'dbpass', 'user', 'pass'] as $k) if (($p[$k] ?? '') === '') throw new Exception('Completá todos los campos.');
        if (strlen($p['pass']) < 8) throw new Exception('La contraseña de administración necesita al menos 8 caracteres.');
        $dsn = "mysql:host=localhost;dbname={$p['db']};charset=utf8mb4";
        new PDO($dsn, $p['dbuser'], $p['dbpass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $c = json_decode(get("https://api.github.com/repos/{$p['repo']}/commits/main", $p['token'] ?? ''), true);
        $zipFile = "$root/.install.zip";
        file_put_contents($zipFile, get("https://api.github.com/repos/{$p['repo']}/zipball/{$c['sha']}", $p['token'] ?? ''));
        $za = new ZipArchive();
        if ($za->open($zipFile) !== true) throw new Exception('La descarga no es un zip válido.');
        $prefix = explode('/', $za->getNameIndex(0))[0] . '/';
        for ($i = 0; $i < $za->numFiles; $i++) {
            $rel = substr($za->getNameIndex($i), strlen($prefix));
            if ($rel === '' || $rel === false || str_ends_with($rel, '/') || str_contains($rel, '..') || $rel === 'config.php') continue;
            if (!is_dir(dirname("$root/$rel"))) mkdir(dirname("$root/$rel"), 0755, true);
            $data = $za->getFromIndex($i);
            // Conservar reglas de cPanel (por ejemplo la versión de PHP) si ya hay un .htaccess
            if (basename($rel) === '.htaccess' && is_file("$root/$rel") && !str_contains($old = file_get_contents("$root/$rel"), 'El Financista') && !str_contains($old, 'Require all denied')) $data = rtrim($old) . "\n\n" . $data;
            file_put_contents("$root/$rel", $data);
        }
        $za->close(); unlink($zipFile);
        $cfg = [
            'db_dsn' => $dsn, 'db_user' => $p['dbuser'], 'db_pass' => $p['dbpass'],
            'timezone' => 'America/Montevideo', 'debug' => false,
            'admin_user' => $p['user'], 'admin_pass_hash' => password_hash($p['pass'], PASSWORD_DEFAULT),
            'github_repo' => $p['repo'], 'github_token' => $p['token'] ?? '',
        ];
        file_put_contents("$root/config.php", "<?php\n// Generado por el instalador.\nreturn " . var_export($cfg, true) . ";\n");
        file_put_contents("$root/.commit", $c['sha']);
        @unlink(__FILE__);
        $done = true;
    } catch (Throwable $e) { $err = $e->getMessage(); }
}
?><!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Instalar El Financista</title>
<style>body{font-family:system-ui,sans-serif;max-width:480px;margin:30px auto;padding:0 16px;background:#f3f1ea}h1{color:#1b5e20}label{display:block;margin:10px 0;color:#555}input{display:block;width:100%;padding:10px;font-size:16px;margin-top:4px;box-sizing:border-box}button{padding:12px 18px;font-size:16px;background:#2e7d32;color:#fff;border:0;border-radius:8px}.err{color:#c62828;font-weight:600}.ok{color:#2e7d32;font-weight:600}</style></head><body>
<h1>Instalar El Financista</h1>
<?php if ($done): ?>
<p class="ok">¡Listo! El juego quedó instalado y este instalador se borró solo.</p>
<p><a href="./">Abrir el juego</a> · <a href="admin.php">Administración (para actualizar)</a></p>
<?php else: ?>
<?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
<?php if (!is_file("$root/config.php")): ?>
<form method="post">
<label>Repositorio de GitHub<input name="repo" value="<?= h($_POST['repo'] ?? 'Mauricio-Gonnet/el-financista') ?>"></label>
<label>Token de GitHub (solo si el repositorio es privado)<input name="token" type="password" value=""></label>
<label>Nombre de la base de datos<input name="db" value="<?= h($_POST['db'] ?? 'material_financista') ?>"></label>
<label>Usuario de la base<input name="dbuser" value="<?= h($_POST['dbuser'] ?? 'material_financista') ?>"></label>
<label>Contraseña de la base<input name="dbpass" type="password"></label>
<label>Usuario de administración (lo elegís ahora)<input name="user" value="<?= h($_POST['user'] ?? 'mauricio') ?>"></label>
<label>Contraseña de administración (mínimo 8 caracteres)<input name="pass" type="password"></label>
<button>Instalar</button>
</form>
<?php endif; endif; ?>
</body></html>

<?php
declare(strict_types=1);

// Cada juego se actualiza sin tocar los archivos del otro. Uso: php tests/UpdaterTest.php
require __DIR__ . '/../src/Updater.php';

use Financista\Updater;

$n = 0;
function ok(bool $si, string $que): void
{
    global $n;
    if (!$si) {
        fwrite(STDERR, "MAL: $que\n");
        exit(1);
    }
    $n++;
}

$archivos = ['public/admin.php', 'public/.htaccess', 'public/exploradores/api.php', 'src/Engine.php', 'src/Updater.php', 'src/Exploradores/Juego.php', 'data/exploradores/preguntas.json', 'data/financista.json', 'config.php', '.commit', '.commit-exploradores'];
$zip = tempnam(sys_get_temp_dir(), 'upd');
$za = new ZipArchive();
$za->open($zip, ZipArchive::OVERWRITE);
foreach ($archivos as $f) {
    $za->addFromString("repo-abc/$f", 'nuevo');
}
$za->close();

$casos = [
    'financista' => ['public/admin.php', 'public/.htaccess', 'src/Engine.php', 'src/Updater.php', 'data/financista.json'],
    'exploradores' => ['public/exploradores/api.php', 'src/Updater.php', 'src/Exploradores/Juego.php', 'data/exploradores/preguntas.json'],
    '' => array_slice($archivos, 0, 8),
];
foreach ($casos as $juego => $esperados) {
    $raiz = sys_get_temp_dir() . '/upd' . bin2hex(random_bytes(5));
    mkdir($raiz);
    ok(Updater::installZip($zip, $raiz, $juego ?: null) === count($esperados), "cantidad de archivos ($juego)");
    foreach ($archivos as $f) {
        ok(is_file("$raiz/$f") === in_array($f, $esperados, true), "$f ($juego)");
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $x) {
        $x->isDir() ? rmdir((string)$x) : unlink((string)$x);
    }
    rmdir($raiz);
}
unlink($zip);

// Los dos juegos juntos cubren todos los archivos, y solo comparten el actualizador.
foreach (array_slice($archivos, 0, 8) as $f) {
    $veces = (int)Updater::belongs($f, 'financista') + (int)Updater::belongs($f, 'exploradores');
    ok($veces === ($f === 'src/Updater.php' ? 2 : 1), "$f es de un solo juego");
}
echo "$n comprobaciones bien.\n";

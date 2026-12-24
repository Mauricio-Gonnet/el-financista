<?php
declare(strict_types=1);

namespace Financista;

/**
 * Baja la última versión de uno de los dos juegos desde GitHub y la copia sobre la instalación,
 * sin tocar config.php ni la base de datos.
 */
final class Updater
{
    /** Archivos que nunca se pisan al actualizar. */
    private const KEEP = ['config.php', '.commit', '.commit-exploradores'];
    /** Carpetas de Exploradores: todo lo demás es de El Financista. Cada juego se actualiza sin tocar los archivos del otro. */
    private const EXPLORADORES = ['public/exploradores/', 'src/Exploradores/', 'data/exploradores/'];
    /** Lo usan los dos juegos: se instala con cualquiera. No quitar ni cambiar sus métodos públicos sin pensar en el juego que queda viejo. */
    private const COMUN = 'src/Updater.php';

    /** @param string $juego 'financista' o 'exploradores' */
    public function __construct(private string $root, private string $repo, private string $token = '', private string $juego = 'financista')
    {
    }

    /** ¿Este archivo se instala al actualizar $juego? Con null se instala todo. */
    public static function belongs(string $rel, ?string $juego): bool
    {
        if ($juego === null || $rel === self::COMUN) {
            return true;
        }
        $explorers = false;
        foreach (self::EXPLORADORES as $dir) {
            $explorers = $explorers || str_starts_with($rel, $dir);
        }
        return $explorers === ($juego === 'exploradores');
    }

    /** ¿Hay cambios de este juego entre lo instalado y $sha? Ante la duda, sí. */
    public function pending(string $sha): bool
    {
        $have = $this->installed();
        if ($have === $sha) {
            return false;
        }
        if ($have === null || !preg_match('/^[0-9a-f]{40}$/', $have)) {
            return true;
        }
        try {
            $d = json_decode($this->get("https://api.github.com/repos/{$this->repo}/compare/$have...$sha", 'application/vnd.github+json'), true);
        } catch (\RuntimeException) {
            return true;
        }
        // Si la instalada no es anterior a la nueva, o la lista viene cortada, no se puede saber.
        if (($d['status'] ?? '') !== 'ahead' || !is_array($d['files'] ?? null) || count($d['files']) >= 300) {
            return true;
        }
        foreach ($d['files'] as $f) {
            $rel = (string)$f['filename'];
            if ($rel !== self::COMUN && self::belongs($rel, $this->juego) && !preg_match('#^tests/|^[^/]+\.md$|^instalar\.php$#', $rel)) {
                return true;
            }
        }
        return false;
    }

    /** Último commit de la rama principal: ['sha','message','date']. */
    public function latest(): array
    {
        $json = $this->get("https://api.github.com/repos/{$this->repo}/commits/main", 'application/vnd.github+json');
        $d = json_decode($json, true);
        if (!isset($d['sha'])) {
            throw new \RuntimeException('GitHub no devolvió la versión: ' . ($d['message'] ?? 'respuesta inesperada'));
        }
        return [
            'sha' => $d['sha'],
            'message' => strtok((string)$d['commit']['message'], "\n"),
            'date' => $d['commit']['committer']['date'] ?? '',
        ];
    }

    public function installed(): ?string
    {
        return $this->mark($this->juego) ?? $this->mark('financista');
    }

    private function markFile(string $juego): string
    {
        return $this->root . '/.commit' . ($juego === 'exploradores' ? '-exploradores' : '');
    }

    private function mark(string $juego): ?string
    {
        $f = $this->markFile($juego);
        return is_file($f) ? trim((string)file_get_contents($f)) : null;
    }

    /** Baja e instala. Devuelve la cantidad de archivos copiados. */
    public function update(): int
    {
        $latest = $this->latest();
        $zip = $this->root . "/.update-{$this->juego}.zip";
        file_put_contents($zip, $this->get("https://api.github.com/repos/{$this->repo}/zipball/{$latest['sha']}", 'application/vnd.github+json'));
        try {
            $n = self::installZip($zip, $this->root, $this->juego);
        } finally {
            @unlink($zip);
        }
        // Mientras Exploradores no tenga marca propia usa la general: hay que guardársela antes de cambiarla.
        if ($this->juego === 'financista' && $this->mark('exploradores') === null && $this->mark('financista') !== null) {
            file_put_contents($this->markFile('exploradores'), $this->mark('financista'));
        }
        file_put_contents($this->markFile($this->juego), $latest['sha']);
        return $n;
    }

    /**
     * Un .htaccess que ya existe en el servidor puede tener reglas de cPanel (por ejemplo la versión de PHP).
     * Se conservan y solo se reemplaza el bloque del juego.
     */
    public static function mergeHtaccess(string $current, string $ours): string
    {
        $begin = '# BEGIN El Financista';
        $end = '# END El Financista';
        if (!str_contains($ours, $begin)) {
            $ours = "$begin\n" . rtrim($ours) . "\n$end\n";
        }
        $pattern = '/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '\R?/s';
        if (preg_match($pattern, $current)) {
            return preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $ours), $current, 1);
        }
        if (str_contains($current, 'Require all denied') && str_contains($ours, 'Require all denied')) {
            return $ours; // archivos de protección propios del juego
        }
        return rtrim($current) . ($current === '' ? '' : "\n\n") . $ours;
    }

    /** Copia el contenido de un zip (con o sin carpeta raíz) sobre $root: todo, o solo los archivos de $juego. */
    public static function installZip(string $zipPath, string $root, ?string $juego = null): int
    {
        $za = new \ZipArchive();
        if ($za->open($zipPath) !== true) {
            throw new \RuntimeException('El archivo descargado no es un zip válido.');
        }
        // Detectar la carpeta raíz común (GitHub agrega "usuario-repo-sha/").
        $prefix = null;
        for ($i = 0; $i < $za->numFiles; $i++) {
            $name = $za->getNameIndex($i);
            $first = explode('/', $name)[0] . '/';
            $prefix = $prefix === null ? $first : ($prefix === $first ? $prefix : '');
        }
        $hasSrc = $za->locateName('src/Engine.php') !== false;
        if ($hasSrc) {
            $prefix = '';
        }
        $count = 0;
        for ($i = 0; $i < $za->numFiles; $i++) {
            $name = $za->getNameIndex($i);
            $rel = $prefix ? substr($name, strlen($prefix)) : $name;
            if ($rel === '' || $rel === false || str_ends_with($rel, '/')) {
                continue;
            }
            if (str_contains($rel, '..') || str_starts_with($rel, '/') || str_starts_with($rel, '.git')) {
                continue;
            }
            if (in_array($rel, self::KEEP, true) || str_ends_with($rel, '.sqlite') || !self::belongs($rel, $juego)) {
                continue;
            }
            $dest = $root . '/' . $rel;
            if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true)) {
                throw new \RuntimeException("No se pudo crear la carpeta de $rel.");
            }
            $data = $za->getFromIndex($i);
            if ($data !== false && basename($rel) === '.htaccess' && is_file($dest)) {
                $data = self::mergeHtaccess((string)file_get_contents($dest), $data);
            }
            if ($data === false || file_put_contents($dest, $data) === false) {
                throw new \RuntimeException("No se pudo escribir $rel.");
            }
            $count++;
        }
        $za->close();
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        return $count;
    }

    private function get(string $url, string $accept): string
    {
        $headers = ['User-Agent: el-financista-updater', "Accept: $accept"];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 120,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                throw new \RuntimeException("No se pudo conectar con GitHub: $err");
            }
        } else {
            $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 120]]);
            $body = @file_get_contents($url, false, $ctx);
            $code = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
                    $code = (int)$m[1];
                }
            }
            if ($body === false) {
                throw new \RuntimeException('No se pudo conectar con GitHub.');
            }
        }
        if ($code === 404) {
            throw new \RuntimeException('GitHub no encuentra el repositorio. Si es privado, revisá el token.');
        }
        if ($code >= 400) {
            throw new \RuntimeException("GitHub respondió con error $code.");
        }
        return (string)$body;
    }
}

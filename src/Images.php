<?php
declare(strict_types=1);

namespace Financista;

/**
 * Imágenes del juego. Las que vienen en GitHub están en public/img/;
 * las que sube el administrador van a public/img/subidas/ y tienen prioridad.
 * Las actualizaciones nunca tocan public/img/subidas/.
 */
final class Images
{
    public const LOT_STATES = ['vacio' => 'Vacío', '1casa' => '1 casa', '2casas' => '2 casas', '3casas' => '3 casas', '4casas' => '4 casas', 'palacio' => 'Palacio'];

    public function __construct(private string $publicDir)
    {
    }

    public function customDir(): string
    {
        return $this->publicDir . '/img/subidas';
    }

    /** Lugares de imagen del juego, agrupados. Cada uno: name, label, w, h. */
    public static function slots(array $data): array
    {
        $groups = [];
        $companies = [];
        foreach ($data['empresas'] as $e) {
            $companies[$e['id']] = $e['nombre'];
        }
        foreach ($data['tablero'] as $c) {
            $nn = str_pad((string)$c['n'], 2, '0', STR_PAD_LEFT);
            if ($c['tipo'] === 'lote') {
                $g = "Lote {$c['n']} · {$c['nombre']} ({$c['barrio']})";
                foreach (self::LOT_STATES as $st => $label) {
                    $groups[$g][] = ['name' => "lote-$nn-$st.jpg", 'label' => $label, 'w' => 1152, 'h' => 864];
                }
            } elseif ($c['tipo'] === 'empresa') {
                $groups['Empresas y banco'][] = ['name' => "empresa-$nn-" . str_replace('_', '-', $c['ref']) . '.jpg', 'label' => "{$c['n']}. " . ($companies[$c['ref']] ?? $c['ref']), 'w' => 1280, 'h' => 720];
            } elseif ($c['tipo'] === 'banco_acciones') {
                $groups['Empresas y banco'][] = ['name' => 'banco-20-industrial-americano.jpg', 'label' => '20. Banco Industrial', 'w' => 1280, 'h' => 720];
            }
        }
        $groups['Casilleros especiales'] = [
            ['name' => 'casillero-00-salida.jpg', 'label' => '0. Salida', 'w' => 1280, 'h' => 720],
            ['name' => 'casillero-08-oficina-reclutadora.jpg', 'label' => '8. Oficina Reclutadora', 'w' => 1280, 'h' => 720],
            ['name' => 'casillero-28-impuesto.jpg', 'label' => '28. Impuesto', 'w' => 1280, 'h' => 720],
            ['name' => 'dorso-fortuna.jpg', 'label' => 'Fortuna (dorso)', 'w' => 1280, 'h' => 720],
            ['name' => 'dorso-futuro.jpg', 'label' => 'Futuro (dorso)', 'w' => 1280, 'h' => 720],
        ];
        foreach (['fortuna' => 'Tarjetas de Fortuna', 'futuro' => 'Tarjetas de Futuro'] as $deck => $g) {
            foreach ($data['tarjetas'][$deck] as $card) {
                $file = $card['id'] === 'cobro_jugadores' ? 'cobro' : str_replace('_', '-', $card['id']);
                $groups[$g][] = ['name' => "$deck-$file.jpg", 'label' => $card['titulo'], 'w' => 1280, 'h' => 720];
            }
        }
        // Los lotes al final, en orden del tablero
        $lots = array_filter($groups, static fn ($k) => str_starts_with($k, 'Lote '), ARRAY_FILTER_USE_KEY);
        return array_diff_key($groups, $lots) + $lots;
    }

    /** Nombres de las imágenes que vienen con el juego. */
    public function repoFiles(): array
    {
        $out = [];
        foreach (glob($this->publicDir . '/img/*.jpg') ?: [] as $f) {
            $out[] = basename($f);
        }
        return $out;
    }

    /** Imágenes subidas: nombre => fecha (para que el navegador tome la nueva). */
    public function customFiles(): array
    {
        $out = [];
        foreach (glob($this->customDir() . '/*.jpg') ?: [] as $f) {
            $out[basename($f)] = filemtime($f);
        }
        return $out;
    }

    public static function validName(string $name, array $data): bool
    {
        foreach (self::slots($data) as $items) {
            foreach ($items as $s) {
                if ($s['name'] === $name) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Recorta al formato del lugar (sin deformar), achica y guarda como JPEG. */
    public function save(string $tmpPath, string $name, int $w, int $h): void
    {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('El servidor no tiene la extensión GD para procesar imágenes.');
        }
        $raw = file_get_contents($tmpPath);
        $src = $raw === false ? false : @imagecreatefromstring($raw);
        if (!$src) {
            throw new \RuntimeException('El archivo no es una imagen válida (JPG, PNG o WEBP).');
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $target = $w / $h;
        if ($sw / $sh > $target) {
            $cw = (int)round($sh * $target);
            $ch = $sh;
        } else {
            $cw = $sw;
            $ch = (int)round($sw / $target);
        }
        $sx = (int)(($sw - $cw) / 2);
        $sy = (int)(($sh - $ch) / 2);
        $dst = imagecreatetruecolor($w, $h);
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $w, $h, $cw, $ch);
        if (!is_dir($this->customDir()) && !mkdir($this->customDir(), 0755, true)) {
            throw new \RuntimeException('No se pudo crear la carpeta de imágenes.');
        }
        imageinterlace($dst, true);
        if (!imagejpeg($dst, $this->customDir() . '/' . $name, 82)) {
            throw new \RuntimeException('No se pudo guardar la imagen.');
        }
    }

    public function delete(string $name): void
    {
        $f = $this->customDir() . '/' . basename($name);
        if (is_file($f)) {
            unlink($f);
        }
    }
}

<?php
declare(strict_types=1);

namespace Exploradores;

use PDO;

/**
 * Partidas y clases de Exploradores. Usa la misma base que El Financista, pero con sus propias
 * tablas (exp_partidas, exp_clases y exp_pruebas): nunca lee ni escribe las tablas fin_*.
 */
final class Almacen
{
    private PDO $db;
    private bool $sqlite;

    public function __construct(array $config, private Juego $juego)
    {
        $this->sqlite = str_starts_with($config['db_dsn'], 'sqlite:');
        $this->db = new PDO($config['db_dsn'], $config['db_user'] ?? null, $config['db_pass'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (!$this->sqlite) {
            $this->db->exec('SET NAMES utf8mb4');
        }
    }

    public function preparar(): void
    {
        $this->db->exec($this->sqlite
            ? 'CREATE TABLE IF NOT EXISTS exp_partidas (id INTEGER PRIMARY KEY AUTOINCREMENT, codigo TEXT UNIQUE NOT NULL, estado TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1, vence INTEGER NULL, creada TEXT NOT NULL, cambiada TEXT NOT NULL)'
            : 'CREATE TABLE IF NOT EXISTS exp_partidas (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                codigo VARCHAR(8) NOT NULL UNIQUE,
                estado MEDIUMTEXT NOT NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1,
                vence BIGINT NULL,
                creada DATETIME NOT NULL,
                cambiada DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->db->exec($this->sqlite
            ? 'CREATE TABLE IF NOT EXISTS exp_clases (id INTEGER PRIMARY KEY AUTOINCREMENT, datos TEXT NOT NULL, creada TEXT NOT NULL, cambiada TEXT NOT NULL)'
            : 'CREATE TABLE IF NOT EXISTS exp_clases (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                datos MEDIUMTEXT NOT NULL,
                creada DATETIME NOT NULL,
                cambiada DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->db->exec($this->sqlite
            ? 'CREATE TABLE IF NOT EXISTS exp_pruebas (id INTEGER PRIMARY KEY AUTOINCREMENT, clase INTEGER NOT NULL, datos TEXT NOT NULL, creada TEXT NOT NULL, cambiada TEXT NOT NULL)'
            : 'CREATE TABLE IF NOT EXISTS exp_pruebas (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                clase INT UNSIGNED NOT NULL,
                datos MEDIUMTEXT NOT NULL,
                creada DATETIME NOT NULL,
                cambiada DATETIME NOT NULL,
                KEY clase (clase)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    private static function json(array $e): string
    {
        return json_encode($e, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function crear(array $cfg, ?array $clase = null): string
    {
        $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $hay = $this->db->prepare('SELECT 1 FROM exp_partidas WHERE codigo = ?');
        do {
            $codigo = '';
            for ($i = 0; $i < 4; $i++) {
                $codigo .= $letras[random_int(0, strlen($letras) - 1)];
            }
            $hay->execute([$codigo]);
        } while ($hay->fetchColumn());
        $ya = date('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO exp_partidas (codigo, estado, version, creada, cambiada) VALUES (?, ?, 1, ?, ?)')
            ->execute([$codigo, self::json($this->juego->nueva($codigo, $cfg, $clase)), $ya, $ya]);
        return $codigo;
    }

    /** @return array{version:int,vence:?int}|null */
    public function marca(string $codigo): ?array
    {
        try {
            $st = $this->db->prepare('SELECT version, vence FROM exp_partidas WHERE codigo = ?');
            $st->execute([$codigo]);
        } catch (\PDOException $x) {
            if ($x->getCode() === '42S02' || str_contains($x->getMessage(), 'no such table')) {
                return null; // todavía no se creó ninguna partida
            }
            throw $x;
        }
        $f = $st->fetch();
        return $f ? ['version' => (int)$f['version'], 'vence' => $f['vence'] === null ? null : (int)$f['vence']] : null;
    }

    /** @return array{estado:array,version:int}|null */
    public function leer(string $codigo): ?array
    {
        $st = $this->db->prepare('SELECT estado, version FROM exp_partidas WHERE codigo = ?');
        $st->execute([$codigo]);
        $f = $st->fetch();
        return $f ? ['estado' => json_decode($f['estado'], true), 'version' => (int)$f['version']] : null;
    }

    /**
     * Cambia el estado con la fila bloqueada, para que dos teléfonos no se pisen.
     * $fn recibe el estado por referencia; si devuelve false no se guarda nada.
     */
    public function cambiar(string $codigo, callable $fn): void
    {
        $this->enTransaccion(function () use ($codigo, $fn): void {
            $st = $this->db->prepare('SELECT id, estado FROM exp_partidas WHERE codigo = ?' . ($this->sqlite ? '' : ' FOR UPDATE'));
            $st->execute([$codigo]);
            $f = $st->fetch();
            if (!$f) {
                throw new Error('No existe una partida con ese código.');
            }
            $e = json_decode($f['estado'], true);
            if ($fn($e) !== false) {
                $this->db->prepare('UPDATE exp_partidas SET estado = ?, version = version + 1, vence = ?, cambiada = ? WHERE id = ?')
                    ->execute([self::json($e), $this->juego->vence($e), date('Y-m-d H:i:s'), $f['id']]);
            }
        });
    }

    private function enTransaccion(callable $fn): void
    {
        $this->db->exec($this->sqlite ? 'BEGIN IMMEDIATE' : 'START TRANSACTION');
        try {
            $fn();
            $this->db->exec('COMMIT');
        } catch (\Throwable $x) {
            $this->db->exec('ROLLBACK');
            throw $x;
        }
    }

    public function borrar(string $codigo): void
    {
        $this->db->prepare('DELETE FROM exp_partidas WHERE codigo = ?')->execute([$codigo]);
    }

    public function listar(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT codigo, estado, creada FROM exp_partidas ORDER BY id DESC LIMIT 100') as $f) {
            $e = json_decode($f['estado'], true);
            $out[] = ['codigo' => $f['codigo'], 'fase' => $e['fase'], 'ronda' => $e['ronda'], 'equipos' => count($e['equipos']), 'clase' => $e['clase']['nombre'] ?? null, 'creada' => $f['creada']];
        }
        return $out;
    }

    // ------------------------------------------------------------------ clases

    public function crearClase(array $c): int
    {
        $ya = date('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO exp_clases (datos, creada, cambiada) VALUES (?, ?, ?)')->execute([self::json($c), $ya, $ya]);
        return (int)$this->db->lastInsertId();
    }

    public function leerClase(int $id): ?array
    {
        $st = $this->db->prepare('SELECT datos FROM exp_clases WHERE id = ?');
        $st->execute([$id]);
        $f = $st->fetch();
        return $f ? json_decode($f['datos'], true) : null;
    }

    /** Cambia una clase con la fila bloqueada y devuelve cómo quedó. */
    public function cambiarClase(int $id, callable $fn): array
    {
        $c = null;
        $this->enTransaccion(function () use ($id, $fn, &$c): void {
            $c = $this->guardarClase($id, $fn) ?? throw new Error('Esa clase ya no existe.');
        });
        return $c;
    }

    /** Para usar dentro de cambiar(): la partida y la clase se guardan juntas. Devuelve null si la clase no existe. */
    public function guardarClase(int $id, callable $fn): ?array
    {
        $st = $this->db->prepare('SELECT datos FROM exp_clases WHERE id = ?' . ($this->sqlite ? '' : ' FOR UPDATE'));
        $st->execute([$id]);
        $f = $st->fetch();
        if (!$f) {
            return null;
        }
        $c = json_decode($f['datos'], true);
        $fn($c);
        $this->db->prepare('UPDATE exp_clases SET datos = ?, cambiada = ? WHERE id = ?')->execute([self::json($c), date('Y-m-d H:i:s'), $id]);
        return $c;
    }

    public function borrarClase(int $id): void
    {
        $this->enTransaccion(function () use ($id): void {
            $this->db->prepare('DELETE FROM exp_pruebas WHERE clase = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM exp_clases WHERE id = ?')->execute([$id]);
        });
    }

    // -------------------------------------------------------- pruebas individuales

    public function crearPrueba(array $p): int
    {
        $ya = date('Y-m-d H:i:s');
        $this->db->prepare('INSERT INTO exp_pruebas (clase, datos, creada, cambiada) VALUES (?, ?, ?, ?)')->execute([$p['clase'], self::json($p), $ya, $ya]);
        return (int)$this->db->lastInsertId();
    }

    public function leerPrueba(int $id): ?array
    {
        $st = $this->db->prepare('SELECT datos FROM exp_pruebas WHERE id = ?');
        $st->execute([$id]);
        $f = $st->fetch();
        return $f ? json_decode($f['datos'], true) : null;
    }

    /** @return array<int,array> las pruebas de una clase, la más nueva primero */
    public function pruebasDe(int $clase): array
    {
        $st = $this->db->prepare('SELECT id, datos FROM exp_pruebas WHERE clase = ? ORDER BY id DESC');
        $st->execute([$clase]);
        $out = [];
        foreach ($st as $f) {
            $out[(int)$f['id']] = json_decode($f['datos'], true);
        }
        return $out;
    }

    /** Cambia una prueba y su clase juntas, con las dos filas bloqueadas. $fn recibe la prueba y la clase. */
    public function cambiarPrueba(int $id, callable $fn): array
    {
        $p = null;
        $this->enTransaccion(function () use ($id, $fn, &$p): void {
            $st = $this->db->prepare('SELECT datos FROM exp_pruebas WHERE id = ?' . ($this->sqlite ? '' : ' FOR UPDATE'));
            $st->execute([$id]);
            $f = $st->fetch();
            if (!$f) {
                throw new Error('Esa prueba ya no existe.');
            }
            $p = json_decode($f['datos'], true);
            $this->guardarClase($p['clase'], function (array &$c) use ($fn, &$p): void {
                $fn($p, $c);
            }) ?? throw new Error('Esa clase ya no existe.');
            $this->db->prepare('UPDATE exp_pruebas SET datos = ?, cambiada = ? WHERE id = ?')->execute([self::json($p), date('Y-m-d H:i:s'), $id]);
        });
        return $p;
    }

    public function borrarPrueba(int $id): void
    {
        $this->cambiarPrueba($id, function (array &$p, array &$c) use ($id): void {
            foreach ($p['hojas'] as $h) {
                Clase::recibirPrueba($c, $id, $h['estudiante'], null);
            }
        });
        $this->db->prepare('DELETE FROM exp_pruebas WHERE id = ?')->execute([$id]);
    }

    public function listarClases(): array
    {
        $out = [];
        foreach ($this->db->query('SELECT id, datos FROM exp_clases ORDER BY id DESC') as $f) {
            $c = json_decode($f['datos'], true);
            $out[] = ['id' => (int)$f['id'], 'nombre' => $c['nombre'], 'grupos' => count($c['grupos']),
                'estudiantes' => array_sum(array_map(static fn ($g) => count($g['estudiantes']), $c['grupos']))];
        }
        return $out;
    }
}

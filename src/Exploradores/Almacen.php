<?php
declare(strict_types=1);

namespace Exploradores;

use PDO;

/**
 * Partidas de Exploradores. Usa la misma base que El Financista, pero con su propia
 * tabla (exp_partidas): nunca lee ni escribe las tablas fin_*.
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
    }

    private static function json(array $e): string
    {
        return json_encode($e, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function crear(array $cfg): string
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
            ->execute([$codigo, self::json($this->juego->nueva($codigo, $cfg)), $ya, $ya]);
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
        if ($this->sqlite) {
            $this->db->exec('BEGIN IMMEDIATE');
        } else {
            $this->db->beginTransaction();
        }
        try {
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
            $out[] = ['codigo' => $f['codigo'], 'fase' => $e['fase'], 'ronda' => $e['ronda'], 'equipos' => count($e['equipos']), 'creada' => $f['creada']];
        }
        return $out;
    }
}

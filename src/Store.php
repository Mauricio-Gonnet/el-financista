<?php
declare(strict_types=1);

namespace Financista;

use PDO;

/**
 * Guarda partidas y jugadas en MariaDB/MySQL (o SQLite para probar en local).
 * Cada jugada guarda el estado resultante, para poder deshacer.
 */
final class Store
{
    private PDO $db;
    private bool $sqlite;

    public function __construct(array $config)
    {
        $dsn = $config['db_dsn'];
        $this->sqlite = str_starts_with($dsn, 'sqlite:');
        $this->db = new PDO($dsn, $config['db_user'] ?? null, $config['db_pass'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if (!$this->sqlite) {
            $this->db->exec("SET NAMES utf8mb4");
        }
        $this->migrate();
    }

    private function migrate(): void
    {
        if ($this->sqlite) {
            $this->db->exec('CREATE TABLE IF NOT EXISTS fin_games (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE NOT NULL, state TEXT NOT NULL, tokens TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
            $this->db->exec('CREATE TABLE IF NOT EXISTS fin_events (id INTEGER PRIMARY KEY AUTOINCREMENT, game_id INTEGER NOT NULL, seq INTEGER NOT NULL, type TEXT NOT NULL, text TEXT NOT NULL, data TEXT NOT NULL, state_before TEXT, created_at TEXT NOT NULL)');
            $this->db->exec('CREATE INDEX IF NOT EXISTS fin_events_game ON fin_events (game_id, seq)');
            return;
        }
        $this->db->exec('CREATE TABLE IF NOT EXISTS fin_games (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(8) NOT NULL UNIQUE,
            state MEDIUMTEXT NOT NULL,
            tokens TEXT NOT NULL,
            version INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->db->exec('CREATE TABLE IF NOT EXISTS fin_events (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            game_id INT UNSIGNED NOT NULL,
            seq INT UNSIGNED NOT NULL,
            type VARCHAR(20) NOT NULL,
            text VARCHAR(500) NOT NULL,
            data TEXT NOT NULL,
            state_before MEDIUMTEXT NULL,
            created_at DATETIME NOT NULL,
            INDEX fin_events_game (game_id, seq)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    }

    public function create(string $code, array $state, array $tokens): void
    {
        $now = date('Y-m-d H:i:s');
        $st = $this->db->prepare('INSERT INTO fin_games (code, state, tokens, version, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?)');
        $st->execute([$code, json_encode($state, JSON_UNESCAPED_UNICODE), json_encode($tokens), $now, $now]);
    }

    public function exists(string $code): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM fin_games WHERE code = ?');
        $st->execute([$code]);
        return (bool)$st->fetchColumn();
    }

    /** Lectura sin bloqueo, para el sondeo de las pantallas. */
    public function load(string $code): ?array
    {
        $st = $this->db->prepare('SELECT id, state, tokens, version FROM fin_games WHERE code = ?');
        $st->execute([$code]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        return [
            'id' => (int)$row['id'],
            'state' => json_decode($row['state'], true),
            'tokens' => json_decode($row['tokens'], true),
            'version' => (int)$row['version'],
        ];
    }

    public function version(string $code): ?int
    {
        $st = $this->db->prepare('SELECT version FROM fin_games WHERE code = ?');
        $st->execute([$code]);
        $v = $st->fetchColumn();
        return $v === false ? null : (int)$v;
    }

    /**
     * Ejecuta $fn(estado, tokens) dentro de una transacción con la fila bloqueada.
     * $fn devuelve [estado nuevo, tokens nuevos, eventos].
     */
    public function mutate(string $code, callable $fn): array
    {
        $this->db->beginTransaction();
        try {
            $lock = $this->sqlite ? '' : ' FOR UPDATE';
            $st = $this->db->prepare("SELECT id, state, tokens, version FROM fin_games WHERE code = ?$lock");
            $st->execute([$code]);
            $row = $st->fetch();
            if (!$row) {
                throw new GameError('No existe una partida con ese código.');
            }
            $before = $row['state'];
            [$state, $tokens, $events] = $fn(json_decode($before, true), json_decode($row['tokens'], true));
            $version = (int)$row['version'];
            $now = date('Y-m-d H:i:s');
            $ins = $this->db->prepare('INSERT INTO fin_events (game_id, seq, type, text, data, state_before, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($events as $k => $e) {
                $version++;
                // Solo la primera jugada de cada acción guarda el estado previo (para deshacer la acción entera).
                $ins->execute([$row['id'], $version, $e['type'], mb_substr($e['text'], 0, 500), json_encode($e['data'], JSON_UNESCAPED_UNICODE), $k === 0 ? $before : null, $now]);
            }
            if (!$events) {
                $version++;
            }
            $up = $this->db->prepare('UPDATE fin_games SET state = ?, tokens = ?, version = ?, updated_at = ? WHERE id = ?');
            $up->execute([json_encode($state, JSON_UNESCAPED_UNICODE), json_encode($tokens), $version, $now, $row['id']]);
            $this->db->commit();
            return ['state' => $state, 'tokens' => $tokens, 'version' => $version];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Vuelve al estado anterior a la última acción. */
    public function undo(string $code): array
    {
        $this->db->beginTransaction();
        try {
            $lock = $this->sqlite ? '' : ' FOR UPDATE';
            $st = $this->db->prepare("SELECT id, version FROM fin_games WHERE code = ?$lock");
            $st->execute([$code]);
            $game = $st->fetch();
            $st = $this->db->prepare('SELECT id, seq, state_before FROM fin_events WHERE game_id = ? AND state_before IS NOT NULL ORDER BY seq DESC LIMIT 1');
            $st->execute([$game['id']]);
            $last = $st->fetch();
            if (!$last) {
                throw new GameError('No hay nada para deshacer.');
            }
            $state = json_decode($last['state_before'], true);
            if (($state['status'] ?? '') === 'lobby') {
                throw new GameError('No se puede deshacer antes del comienzo.');
            }
            $this->db->prepare('DELETE FROM fin_events WHERE game_id = ? AND seq >= ?')->execute([$game['id'], $last['seq']]);
            $version = (int)$game['version'] + 1;
            $now = date('Y-m-d H:i:s');
            $this->db->prepare('INSERT INTO fin_events (game_id, seq, type, text, data, state_before, created_at) VALUES (?, ?, ?, ?, ?, NULL, ?)')
                ->execute([$game['id'], $version, 'undo', 'El anfitrión deshizo la última jugada.', '{}', $now]);
            $this->db->prepare('UPDATE fin_games SET state = ?, version = ?, updated_at = ? WHERE id = ?')
                ->execute([json_encode($state, JSON_UNESCAPED_UNICODE), $version, $now, $game['id']]);
            $this->db->commit();
            return $state;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function events(int $gameId, int $since, int $limit = 40): array
    {
        $st = $this->db->prepare('SELECT seq, type, text, data, created_at FROM fin_events WHERE game_id = ? AND seq > ? ORDER BY seq DESC LIMIT ' . (int)$limit);
        $st->execute([$gameId, $since]);
        $rows = array_reverse($st->fetchAll());
        foreach ($rows as &$r) {
            $r['seq'] = (int)$r['seq'];
            $r['data'] = json_decode($r['data'], true);
        }
        return $rows;
    }

    public function playerEvents(int $gameId, string $playerId, int $limit = 60): array
    {
        $st = $this->db->prepare('SELECT seq, type, text, data, created_at FROM fin_events WHERE game_id = ? ORDER BY seq DESC LIMIT 500');
        $st->execute([$gameId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $d = json_decode($r['data'], true) ?: [];
            if (in_array($playerId, [$d['player'] ?? null, $d['from'] ?? null, $d['to'] ?? null], true)) {
                $out[] = ['seq' => (int)$r['seq'], 'type' => $r['type'], 'text' => $r['text']];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }
        return $out;
    }

    /** Borra una partida con todas sus jugadas. */
    public function delete(string $code): bool
    {
        $st = $this->db->prepare('SELECT id FROM fin_games WHERE code = ?');
        $st->execute([$code]);
        $id = $st->fetchColumn();
        if ($id === false) {
            return false;
        }
        $this->db->prepare('DELETE FROM fin_events WHERE game_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM fin_games WHERE id = ?')->execute([$id]);
        return true;
    }

    /** Lista de partidas para la administración, la más reciente primero. */
    public function listGames(): array
    {
        $rows = $this->db->query('SELECT code, state, created_at, updated_at FROM fin_games ORDER BY updated_at DESC')->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $state = json_decode($r['state'], true) ?: [];
            $out[] = [
                'code' => $r['code'],
                'status' => $state['status'] ?? '?',
                'players' => array_map(static fn ($p) => $p['name'], $state['players'] ?? []),
                'created_at' => $r['created_at'],
                'updated_at' => $r['updated_at'],
            ];
        }
        return $out;
    }

    public function cleanup(int $days = 60): void
    {
        $limit = date('Y-m-d H:i:s', time() - $days * 86400);
        $st = $this->db->prepare('SELECT id FROM fin_games WHERE updated_at < ?');
        $st->execute([$limit]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->db->prepare('DELETE FROM fin_events WHERE game_id = ?')->execute([$id]);
            $this->db->prepare('DELETE FROM fin_games WHERE id = ?')->execute([$id]);
        }
    }
}

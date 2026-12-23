<?php
declare(strict_types=1);

use Financista\Engine;
use Financista\GameError;
use Financista\Store;

require __DIR__ . '/../src/Engine.php';
require __DIR__ . '/../src/Store.php';
require __DIR__ . '/../src/Images.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$configFile = __DIR__ . '/../config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    echo json_encode(['error' => 'Falta config.php. Copiá config.example.php como config.php y completá los datos de la base.']);
    exit;
}
$config = require $configFile;
date_default_timezone_set($config['timezone'] ?? 'America/Montevideo');

function out(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function input(): array
{
    $raw = file_get_contents('php://input');
    $body = $raw ? json_decode($raw, true) : null;
    return array_merge($_GET, is_array($body) ? $body : []);
}

function newCode(Store $store): string
{
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = '';
        for ($i = 0; $i < 5; $i++) {
            $code .= $letters[random_int(0, strlen($letters) - 1)];
        }
    } while ($store->exists($code));
    return $code;
}

/**
 * Lo que puede ver cada pantalla. Las propiedades son públicas (están en la mesa),
 * pero el dinero, las tarjetas, las pólizas y los préstamos solo los ve su dueño.
 */
function publicState(array $state, ?string $viewer): array
{
    $state['decks'] = ['fortuna' => count($state['decks']['fortuna']), 'futuro' => count($state['decks']['futuro'])];
    $state['policiesLeft'] = ['incendio' => 4, 'accidentes' => 4];
    foreach ($state['players'] as $p) {
        foreach ($p['policies'] as $type => $has) {
            $state['policiesLeft'][$type] -= $has ? 1 : 0;
        }
    }
    // Cada uno ve solo las ofertas de trueque en las que participa.
    $state['offers'] = array_values(array_filter($state['offers'] ?? [], fn ($o) => $viewer !== null && ($o['from'] === $viewer || $o['to'] === $viewer)));
    if ($state['status'] === 'finished') {
        return $state;
    }
    foreach ($state['players'] as &$p) {
        if ($p['id'] !== $viewer) {
            $p['money'] = null;
            $p['loan'] = null;
            $p['cards'] = [];
            $p['policies'] = null;
        }
    }
    unset($p);
    return $state;
}

/**
 * Si le toca a un jugador automático, hace una jugada suya.
 * Se llama mientras alguien mira la partida, con una pausa para que se vean el dado y la ficha.
 */
function runBot(Store $store, Engine $engine, string $code): void
{
    $game = $store->load($code);
    if ($game === null) {
        return;
    }
    $ready = function (array $state) use ($engine): ?array {
        $act = $engine->botAction($state);
        $wait = ($state['lastAction'] ?? '') === 'roll' ? 4 : 2;
        return $act && time() - (int)($state['at'] ?? 0) >= $wait ? $act : null;
    };
    if (!$ready($game['state'])) {
        return;
    }
    try {
        $store->mutate($code, function (array $state, array $tokens) use ($engine, $ready) {
            $act = $ready($state);
            if (!$act) {
                throw new GameError('Otro pedido ya hizo esta jugada.');
            }
            $bot = $state['players'][$state['turn']]['id'];
            // Si la jugada elegida no se puede, prueba salidas seguras para que el robot nunca trabe la partida.
            foreach ([$act, ['decline', []], ['skip_build', []], ['end_turn', []], ['bankrupt', []]] as [$action, $args]) {
                try {
                    [$next, $events] = $engine->apply($state, $bot, $action, $args);
                    return [$next, $tokens, $events];
                } catch (GameError $e) {
                    continue;
                }
            }
            throw new GameError('El robot no tiene jugada.');
        });
    } catch (GameError $e) {
        // Otro teléfono ya movió al robot, o la jugada no corresponde: se intenta en el próximo sondeo.
    }
}

try {
    $data = json_decode((string)file_get_contents(__DIR__ . '/../data/financista.json'), true);
    $engine = new Engine($data);
    $store = new Store($config);
    $in = input();
    $a = (string)($in['a'] ?? '');
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($in['g'] ?? '')));
    $token = (string)($in['t'] ?? '');

    switch ($a) {
        case 'data':
            $images = new \Financista\Images(__DIR__);
            $data['img_files'] = $images->repoFiles();
            $data['img_custom'] = (object)$images->customFiles();
            out($data);

        case 'create':
            $code = newCode($store);
            $id = bin2hex(random_bytes(6));
            $tok = bin2hex(random_bytes(16));
            [$state, $events] = $engine->apply(Engine::newState($code), null, 'join', ['name' => $in['name'] ?? '', 'id' => $id]);
            $store->create($code, $state, [$tok => $id]);
            if (random_int(1, 50) === 1) {
                $store->cleanup();
            }
            out(['code' => $code, 'token' => $tok, 'player' => $id]);

        case 'join':
            $id = bin2hex(random_bytes(6));
            $tok = bin2hex(random_bytes(16));
            $store->mutate($code, function (array $state, array $tokens) use ($engine, $in, $id, $tok) {
                [$state, $events] = $engine->apply($state, null, 'join', ['name' => $in['name'] ?? '', 'id' => $id]);
                $tokens[$tok] = $id;
                return [$state, $tokens, $events];
            });
            out(['code' => $code, 'token' => $tok, 'player' => $id]);

        case 'state':
            $since = (int)($in['v'] ?? -1);
            $version = $store->version($code);
            if ($version === null) {
                out(['error' => 'No existe una partida con ese código.'], 404);
            }
            runBot($store, $engine, $code);
            $version = $store->version($code);
            if ($version === $since) {
                out(['v' => $version, 'same' => true]);
            }
            $game = $store->load($code);
            $me = $game['tokens'][$token] ?? null;
            $state = $game['state'];
            $payload = [
                'app' => trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')),
                'now' => time(),
                'v' => $game['version'],
                'game' => publicState($state, $me),
                'me' => $me,
                'events' => $store->events($game['id'], max(0, $game['version'] - 40)),
                'rents' => $engine->rentTable($state),
                'ranking' => $state['status'] === 'finished' ? $engine->ranking($state) : null,
            ];
            if ($me !== null) {
                $payload['worth'] = $engine->worth($state, $me);
                $payload['history'] = $store->playerEvents($game['id'], $me);
            }
            out($payload);

        case 'act':
            $game = $store->load($code);
            if ($game === null) {
                out(['error' => 'No existe una partida con ese código.'], 404);
            }
            $me = $game['tokens'][$token] ?? null;
            if ($me === null) {
                out(['error' => 'No estás en esta partida.'], 403);
            }
            $action = (string)($in['action'] ?? '');
            $args = is_array($in['args'] ?? null) ? $in['args'] : [];
            if (in_array($action, ['join'], true)) {
                out(['error' => 'Acción no permitida.'], 400);
            }
            $res = $store->mutate($code, function (array $state, array $tokens) use ($engine, $me, $action, $args) {
                [$state, $events] = $engine->apply($state, $me, $action, $args);
                return [$state, $tokens, $events];
            });
            out(['ok' => true, 'v' => $res['version']]);

        case 'delete':
            $game = $store->load($code);
            if ($game === null) {
                out(['ok' => true]);
            }
            $me = $game['tokens'][$token] ?? null;
            $isHost = false;
            foreach ($game['state']['players'] as $p) {
                $isHost = $isHost || ($p['id'] === $me && $p['host']);
            }
            if (!$isHost) {
                out(['error' => 'Solo el anfitrión puede borrar la partida.'], 403);
            }
            $store->delete($code);
            out(['ok' => true]);

        case 'undo':
            $game = $store->load($code);
            $me = $game['tokens'][$token] ?? null;
            $isHost = false;
            foreach ($game['state']['players'] as $p) {
                $isHost = $isHost || ($p['id'] === $me && $p['host']);
            }
            if (!$isHost) {
                out(['error' => 'Solo el anfitrión puede deshacer.'], 403);
            }
            $store->undo($code);
            out(['ok' => true]);

        default:
            out(['error' => 'Pedido desconocido.'], 400);
    }
} catch (GameError $e) {
    out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('[financista] ' . $e);
    out(['error' => 'Error del servidor. Probá de nuevo.' . (!empty($config['debug']) ? ' ' . $e->getMessage() : '')], 500);
}

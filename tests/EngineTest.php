<?php
declare(strict_types=1);

// Pruebas del motor de reglas: php tests/EngineTest.php

use Financista\Engine;
use Financista\GameError;

require __DIR__ . '/../src/Engine.php';

$data = json_decode(file_get_contents(__DIR__ . '/../data/financista.json'), true);
$fails = 0;
$count = 0;

function check(bool $cond, string $msg): void
{
    global $fails, $count;
    $count++;
    if (!$cond) {
        $fails++;
        echo "FALLA: $msg\n";
    }
}

/** Generador controlado: devuelve los valores de la cola, o el mínimo si está vacía. */
function rigged(array &$queue): callable
{
    return function (int $a, int $b) use (&$queue): int {
        $v = array_shift($queue);
        return $v === null ? $a : max($a, min($b, $v));
    };
}

function setup(array $data, array &$queue, int $players = 2): array
{
    $e = new Engine($data, rigged($queue));
    $s = Engine::newState('TEST');
    $names = ['Ana', 'Beto', 'Carla', 'Dani'];
    for ($k = 0; $k < $players; $k++) {
        [$s] = $e->apply($s, null, 'join', ['name' => $names[$k], 'id' => "p$k"]);
    }
    [$s] = $e->apply($s, 'p0', 'start');
    return [$e, $s];
}

function money(array $s, int $k): int
{
    return $s['players'][$k]['money'];
}

// --- inicio
$q = [];
[$e, $s] = setup($data, $q);
check(money($s, 0) === 28000 && money($s, 1) === 28000, 'con 2 jugadores cada uno recibe 28.000');
check(count($s['decks']['fortuna']) === 10 && count($s['decks']['futuro']) === 10, 'mazos de 10 tarjetas');
check(count(array_unique($s['decks']['fortuna'])) === 7, 'Fortuna tiene las 7 tarjetas distintas');

// --- compra con casas y renta
$q = [4]; // dado 4 = casillero 4 (Av. Brasil)
[$s] = $e->apply($s, 'p0', 'roll');
check($s['players'][0]['pos'] === 4 && $s['pending']['type'] === 'buy', 'Ana cae en Av. Brasil y puede comprar');
[$s] = $e->apply($s, 'p0', 'buy', ['houses' => 2]);
check(money($s, 0) === 28000 - 3700 - 600, 'compra lote + 2 casas');
check($s['props'][4]['houses'] === 2, 'el lote queda con 2 casas');
[$s] = $e->apply($s, 'p0', 'end_turn');
$q = [4];
[$s] = $e->apply($s, 'p1', 'roll');
check(money($s, 1) === 28000 - 660 && money($s, 0) === 28000 - 4300 + 660, 'Beto paga renta de 2 casas (660)');

// --- no se puede terminar el turno con saldo negativo, y no es tu turno
try {
    $e->apply($s, 'p0', 'roll');
    check(false, 'no debería poder tirar fuera de turno');
} catch (GameError) {
    check(true, '');
}

// --- duplicación por barrio completo solo sin edificar
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][25] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['props'][26] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['props'][27] = ['owner' => 'p0', 'houses' => 1, 'palace' => false, 'mortgaged' => false];
$rents = $e->rentTable($s);
$base25 = $data['tablero'][25]['renta']['base'];
check($rents[25] === 2 * $base25, 'barrio completo duplica la renta del lote sin edificar');
check($rents[27] === $data['tablero'][27]['renta']['casa1'], 'barrio completo no duplica lotes con casas');

// --- palacio: costo y uno por barrio
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][1] = ['owner' => 'p0', 'houses' => 4, 'palace' => false, 'mortgaged' => false];
$s['players'][0]['pos'] = 1;
$s['phase'] = 'decide';
$s['pending'] = ['type' => 'build', 'cell' => 1];
[$s] = $e->apply($s, 'p0', 'build', ['palace' => true]);
check($s['props'][1]['palace'] === true && money($s, 0) === 28000 - 220, 'con 4 casas el palacio cuesta 1 casa');
$s['props'][2] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['phase'] = 'decide';
$s['pending'] = ['type' => 'build', 'cell' => 2];
try {
    $e->apply($s, 'p0', 'build', ['palace' => true]);
    check(false, 'no debería permitir dos palacios en Aguada');
} catch (GameError) {
    check(true, '');
}

// --- stock de 12 casas por jugador
$q = [];
[$e, $s] = setup($data, $q);
foreach ([4, 6, 7] as $n) {
    $s['props'][$n] = ['owner' => 'p0', 'houses' => 4, 'palace' => false, 'mortgaged' => false];
}
$s['props'][10] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['phase'] = 'decide';
$s['pending'] = ['type' => 'build', 'cell' => 10];
try {
    $e->apply($s, 'p0', 'build', ['houses' => 1]);
    check(false, 'no debería pasar de 12 casas');
} catch (GameError) {
    check(true, '');
}

// --- Oficina Reclutadora: dos ruedas sin tirar ni cobrar
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][4] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['players'][0]['pos'] = 2;
$q = [6]; // 2 -> 8
[$s] = $e->apply($s, 'p0', 'roll');
check($s['players'][0]['jail'] === 2, 'Ana queda 2 ruedas en la Oficina');
[$s] = $e->apply($s, 'p0', 'end_turn');
$q = [4]; // Beto cae en Av. Brasil de Ana
[$s] = $e->apply($s, 'p1', 'roll');
check(money($s, 1) === 28000 && money($s, 0) === 28000, 'Ana no cobra renta en la Oficina');
[$s] = $e->apply($s, 'p1', 'end_turn');
[$s] = $e->apply($s, 'p0', 'roll'); // pierde turno
check($s['turn'] === 1 && $s['players'][0]['jail'] === 1, 'Ana pierde su turno');

// --- Salida
$q = [];
[$e, $s] = setup($data, $q);
$s['players'][0]['pos'] = 38;
$q = [3]; // 38 -> 1
[$s] = $e->apply($s, 'p0', 'roll');
check(money($s, 0) === 28400, 'pasar por la Salida cobra 400');

// --- impuesto 10% del precio de compra
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][37] = ['owner' => 'p0', 'houses' => 3, 'palace' => false, 'mortgaged' => true];
$s['props'][29] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['players'][0]['pos'] = 24;
$q = [4];
[$s] = $e->apply($s, 'p0', 'roll');
check(money($s, 0) === 28000 - 1000, 'impuesto = 10% de (5.000 + 5.000)');

// --- tarjetas: incendio con y sin póliza
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][4] = ['owner' => 'p0', 'houses' => 3, 'palace' => false, 'mortgaged' => false];
$s['props'][1] = ['owner' => 'p0', 'houses' => 0, 'palace' => true, 'mortgaged' => false];
$s['decks']['fortuna'] = ['incendio', 'incendio'];
$q = [5]; // 0 -> 5 Fortuna
[$s] = $e->apply($s, 'p0', 'roll');
check(money($s, 0) === 28000 - 3500, 'incendio: 3 casas x 500 + 1 palacio x 2.000');
$s2 = $s;
$s2['players'][0]['policies']['incendio'] = true;
$s2['players'][0]['pos'] = 0;
$s2['phase'] = 'roll';
$m = money($s2, 0);
$q = [5];
[$s2] = $e->apply($s2, 'p0', 'roll');
check(money($s2, 0) === $m, 'la póliza contra incendios exime del pago');

// --- patente solo con empresas industriales
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][29] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false]; // Naviera
$s['decks']['fortuna'] = ['patente'];
$q = [5];
[$s] = $e->apply($s, 'p0', 'roll');
check(money($s, 0) === 28000, 'Naviera no es industrial: no paga patente');

// --- préstamo optativo
$q = [];
[$e, $s] = setup($data, $q);
$s['decks']['fortuna'] = ['prestamo'];
$q = [5];
[$s] = $e->apply($s, 'p0', 'roll');
[$s] = $e->apply($s, 'p0', 'card_choice', ['accept' => true]);
check(money($s, 0) === 28000 + 22500 && $s['players'][0]['loan'] === 25000, 'préstamo: recibe 22.500 netos y debe 25.000');
check($e->worth($s, 'p0') === 28000 - 2500, 'el préstamo se resta del patrimonio');

// --- empresas: monopolio de transporte
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][29] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$s['props'][36] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
check($e->rentTable($s)[36] === 2500, 'CUTCSA con 2 de transporte cobra dividendo parcial');
$s['props'][39] = ['owner' => 'p0', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
check($e->rentTable($s)[36] === 3100, 'CUTCSA con las 3 de transporte cobra dividendo total');

// --- hipoteca con recompra y levantamiento con 10%
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][4] = ['owner' => 'p0', 'houses' => 2, 'palace' => false, 'mortgaged' => false];
[$s] = $e->apply($s, 'p0', 'mortgage', ['cell' => 4]);
check(money($s, 0) === 28000 + 220 + 300, 'hipoteca 220 + recompra de 2 casas a la mitad (300)');
[$s] = $e->apply($s, 'p0', 'unmortgage', ['cell' => 4]);
check(money($s, 0) === 28000 + 520 - 242, 'levantar hipoteca cuesta 220 + 10%');

// --- acciones del Banco Industrial
$q = [];
[$e, $s] = setup($data, $q);
$s['shares'] = ['p0' => 2];
$s['turn'] = 1;
$s['players'][1]['pos'] = 16;
$q = [4];
[$s] = $e->apply($s, 'p1', 'roll');
check(money($s, 1) === 28000 - 2000 && money($s, 0) === 30000, 'cae en el 20: paga 1.000 por acción');
check($s['pending']['type'] === 'buy_shares', 'puede comprar las acciones que quedan');

// --- quiebra
$q = [];
[$e, $s] = setup($data, $q, 3);
$s['props'][4] = ['owner' => 'p1', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
[$s, $ev] = $e->apply($s, 'p1', 'bankrupt');
check($s['players'][1]['bankrupt'] && !isset($s['props'][4]), 'al quebrar sus propiedades quedan libres');

// --- trueques
$q = [];
[$e, $s] = setup($data, $q, 3);
$s['props'][4] = ['owner' => 'p0', 'houses' => 2, 'palace' => false, 'mortgaged' => false];
$s['props'][6] = ['owner' => 'p1', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
[$s] = $e->apply($s, 'p0', 'offer', ['to' => 'p1', 'give' => ['cells' => [4]], 'get' => ['cells' => [6], 'money' => 1000]]);
check(count($s['offers']) === 1, 'la oferta queda abierta');
try { $e->apply($s, 'p2', 'accept_offer', ['id' => 1]); check(false, 'otro jugador no puede aceptar'); } catch (GameError) { check(true, ''); }
$m0 = money($s, 0);
$m1 = money($s, 1);
[$s, $ev] = $e->apply($s, 'p1', 'accept_offer', ['id' => 1]);
check($s['props'][4]['owner'] === 'p1' && $s['props'][4]['houses'] === 2 && $s['props'][6]['owner'] === 'p0', 'los lotes cambian de dueño con sus casas');
check(money($s, 0) === $m0 + 1000 && money($s, 1) === $m1 - 1000, 'el dinero pasa de uno a otro');
check(!$s['offers'] && end($ev)['type'] === 'trade', 'el trueque cierra la oferta');
try { $e->apply($s, 'p0', 'offer', ['to' => 'p1', 'give' => ['cells' => [4]]]); check(false, 'no se ofrece lo ajeno'); } catch (GameError) { check(true, ''); }
[$s] = $e->apply($s, 'p0', 'offer', ['to' => 'p2', 'give' => ['money' => 500]]);
[$s] = $e->apply($s, 'p0', 'cancel_offer', ['id' => 2]);
check(!$s['offers'], 'se puede retirar una oferta');

// --- jugador automático
$q = [];
$e = new Engine($data, rigged($q), fn () => 1000);
$s = Engine::newState('TEST');
[$s] = $e->apply($s, null, 'join', ['name' => 'Ana', 'id' => 'p0']);
[$s] = $e->apply($s, 'p0', 'add_bot');
check(count($s['players']) === 2 && $s['players'][1]['bot'], 'el anfitrión agrega un robot');
[$s] = $e->apply($s, 'p0', 'start');
check($s['turnStarted'] === 1000 && count($s['stats']['worth']) === 1, 'reloj y patrimonio inicial');
[$s] = $e->apply($s, 'p0', 'set_timer', ['seconds' => 90]);
check($s['turnSeconds'] === 90, 'reloj por turno');
check($e->botAction($s) === null, 'el robot no juega en turno ajeno');
$q = [2];
[$s] = $e->apply($s, 'p0', 'roll');
[$s] = $e->apply($s, 'p0', 'decline');
[$s] = $e->apply($s, 'p0', 'end_turn');
$bot = $s['players'][1]['id'];
$steps = 0;
$q = [4];
while (($act = $e->botAction($s)) && $steps < 10) {
    [$s] = $e->apply($s, $bot, $act[0], $act[1]);
    $steps++;
}
check($s['turn'] === 0 && ($s['props'][4]['owner'] ?? null) === $bot, 'el robot tira, compra y pasa el turno');
check(count($s['stats']['worth']) === 2, 'se guarda el patrimonio de cada ronda');
[$s] = $e->apply($s, 'p0', 'offer', ['to' => $bot, 'give' => ['money' => 100], 'get' => ['cells' => [4]]]);
check($s['props'][4]['owner'] === $bot && !$s['offers'], 'el robot rechaza una oferta mala');
[$s] = $e->apply($s, 'p0', 'offer', ['to' => $bot, 'give' => ['money' => 6000], 'get' => ['cells' => [4]]]);
check($s['props'][4]['owner'] === 'p0', 'el robot acepta una oferta buena');

// --- estadísticas de rentas
$q = [];
[$e, $s] = setup($data, $q);
$s['props'][4] = ['owner' => 'p1', 'houses' => 0, 'palace' => false, 'mortgaged' => false];
$q = [4];
[$s] = $e->apply($s, 'p0', 'roll');
check(($s['stats']['rentIn']['p1'] ?? 0) > 0 && ($s['stats']['rentCell']['4'] ?? 0) > 0, 'se cuentan las rentas cobradas');
[$s] = $e->apply($s, 'p0', 'finish');
check($s['status'] === 'finished' && count($s['stats']['worth']) >= 1, 'al terminar queda el patrimonio final');

echo ($fails === 0 ? "OK" : "$fails fallas") . " ($count comprobaciones)\n";
exit($fails === 0 ? 0 : 1);

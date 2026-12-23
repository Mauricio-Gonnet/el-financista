<?php
declare(strict_types=1);

namespace Financista;

final class GameError extends \RuntimeException {}

/**
 * Motor de reglas de El Financista.
 *
 * Trabaja sobre un array de estado y devuelve eventos. No toca la base de datos:
 * Store guarda el estado y los eventos que produce cada acción.
 */
final class Engine
{
    private array $data;
    private array $cells = [];      // n => casillero
    private array $companies = [];  // id => empresa
    private array $cards = [];      // id => tarjeta (de ambos mazos)
    /** @var callable(int,int):int */
    private $rand;
    /** @var callable():int */
    private $clock;

    private array $state = [];
    private array $events = [];

    public function __construct(array $data, ?callable $rand = null, ?callable $clock = null)
    {
        $this->data = $data;
        foreach ($data['tablero'] as $c) {
            $this->cells[$c['n']] = $c;
        }
        foreach ($data['empresas'] as $e) {
            $this->companies[$e['id']] = $e;
        }
        foreach (['fortuna', 'futuro'] as $deck) {
            foreach ($data['tarjetas'][$deck] as $card) {
                $card['mazo'] = $deck;
                $this->cards[$card['id']] = $card;
            }
        }
        $this->rand = $rand ?? static fn (int $a, int $b): int => random_int($a, $b);
        $this->clock = $clock ?? static fn (): int => time();
    }

    // ------------------------------------------------------------------ partida

    public static function newState(string $code): array
    {
        return [
            'code' => $code,
            'status' => 'lobby',
            'players' => [],
            'turn' => 0,
            'phase' => 'roll',
            'dice' => null,
            'pending' => null,
            'props' => [],
            'shares' => [],
            'decks' => ['fortuna' => [], 'futuro' => []],
            'lastCell' => null,
            'lastCard' => null,
            'round' => 1,
            'offers' => [],
            'offerSeq' => 0,
            'turnSeconds' => 0,
            'turnStarted' => 0,
            'at' => 0,
            'stats' => ['worth' => [], 'rentIn' => [], 'rentCell' => []],
        ];
    }

    /**
     * Aplica una acción. Devuelve [estado nuevo, eventos].
     * $actor es el id del jugador que la pide (null = sin token).
     */
    public function apply(array $state, ?string $actor, string $action, array $args = []): array
    {
        $this->state = $state;
        $this->events = [];

        match ($action) {
            'join' => $this->join($args),
            'start' => $this->start($actor),
            'roll' => $this->roll($actor),
            'buy' => $this->buy($actor, $args),
            'decline' => $this->decline($actor),
            'build' => $this->build($actor, $args),
            'skip_build' => $this->skipBuild($actor),
            'card_choice' => $this->cardChoice($actor, $args),
            'use_exemption' => $this->useExemption($actor),
            'end_turn' => $this->endTurn($actor),
            'mortgage' => $this->mortgage($actor, $args),
            'unmortgage' => $this->unmortgage($actor, $args),
            'buy_policy' => $this->buyPolicy($actor, $args),
            'transfer' => $this->transfer($actor, $args),
            'adjust' => $this->adjust($actor, $args),
            'bankrupt' => $this->bankrupt($actor, $args),
            'finish' => $this->finish($actor),
            'add_bot' => $this->addBot($actor),
            'remove_player' => $this->removePlayer($actor, $args),
            'set_timer' => $this->setTimer($actor, $args),
            'offer' => $this->offer($actor, $args),
            'accept_offer' => $this->acceptOffer($actor, $args),
            'reject_offer' => $this->rejectOffer($actor, $args),
            'cancel_offer' => $this->cancelOffer($actor, $args),
            default => throw new GameError('Acción desconocida.'),
        };
        $this->state['at'] = ($this->clock)();
        $this->state['lastAction'] = $action;

        return [$this->state, $this->events];
    }

    private function join(array $args): void
    {
        if ($this->state['status'] !== 'lobby') {
            throw new GameError('La partida ya empezó.');
        }
        $name = trim((string)($args['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 20) {
            throw new GameError('Escribí un nombre de hasta 20 letras.');
        }
        foreach ($this->state['players'] as $p) {
            if (mb_strtolower($p['name']) === mb_strtolower($name)) {
                throw new GameError('Ya hay un jugador con ese nombre.');
            }
        }
        if (count($this->state['players']) >= 12) {
            throw new GameError('La partida está llena.');
        }
        $colors = ['#e53935', '#1e88e5', '#43a047', '#fdd835', '#8e24aa', '#fb8c00', '#00acc1', '#6d4c41', '#d81b60', '#546e7a', '#7cb342', '#3949ab'];
        $id = (string)$args['id'];
        $this->state['players'][] = [
            'id' => $id,
            'name' => $name,
            'color' => $colors[count($this->state['players'])],
            'host' => count($this->state['players']) === 0,
            'money' => 0,
            'pos' => 0,
            'jail' => 0,
            'cards' => [],
            'policies' => ['incendio' => false, 'accidentes' => false],
            'loan' => 0,
            'doubleRolls' => 0,
            'bankrupt' => false,
            'bot' => !empty($args['bot']),
        ];
        $this->event('join', "$name se sumó a la partida.");
    }

    private function start(?string $actor): void
    {
        $this->requireHost($actor);
        if ($this->state['status'] !== 'lobby') {
            throw new GameError('La partida ya empezó.');
        }
        $n = count($this->state['players']);
        if ($n < 2) {
            throw new GameError('Hacen falta al menos 2 jugadores.');
        }
        $table = $this->data['economia_inicial']['por_jugador'];
        $money = (int)($table[(string)$n] ?? 14000);
        foreach ($this->state['players'] as &$p) {
            $p['money'] = $money;
        }
        unset($p);
        $this->state['decks']['fortuna'] = $this->buildDeck('fortuna');
        $this->state['decks']['futuro'] = $this->buildDeck('futuro');
        $this->state['status'] = 'playing';
        $this->state['turn'] = 0;
        $this->state['phase'] = 'roll';
        $this->state['turnStarted'] = ($this->clock)();
        $this->state['stats'] = ['worth' => [], 'rentIn' => [], 'rentCell' => []];
        $this->snapshotWorth();
        $this->event('start', 'Empieza la partida. Cada jugador recibe ' . self::money($money) . '.');
    }

    private function buildDeck(string $deck): array
    {
        $ids = array_map(fn ($c) => $c['id'], $this->data['tarjetas'][$deck]);
        $total = (int)$this->data['tarjetas']['mazo']['cartas_por_mazo'];
        $cards = $ids;
        while (count($cards) < $total) {
            $cards[] = $ids[($this->rand)(0, count($ids) - 1)];
        }
        // Fisher-Yates con el generador inyectado
        for ($i = count($cards) - 1; $i > 0; $i--) {
            $j = ($this->rand)(0, $i);
            [$cards[$i], $cards[$j]] = [$cards[$j], $cards[$i]];
        }
        return $cards;
    }

    // ------------------------------------------------------------------ turno

    private function roll(?string $actor): void
    {
        $this->requireTurn($actor, ['roll']);
        $i = $this->state['turn'];
        $p = &$this->state['players'][$i];

        if ($p['money'] < 0) {
            throw new GameError('Tenés saldo negativo. Hipotecá o vendé antes de tirar.');
        }
        if ($p['jail'] > 0) {
            $p['jail']--;
            $left = $p['jail'];
            $this->event('jail', "{$p['name']} sigue en la Oficina Reclutadora y no tira." . ($left > 0 ? " Le queda $left ronda." : ' Es su última ronda.'));
            unset($p);
            $this->state['phase'] = 'end';
            $this->advanceTurn();
            return;
        }

        // Un solo dado, de 1 a 6
        $sum = ($this->rand)(1, 6);
        $this->state['dice'] = [$sum];
        $from = $p['pos'];
        $to = ($from + $sum) % 40;
        $p['pos'] = $to;
        $name = $p['name'];
        unset($p);

        $this->event('roll', "$name saca $sum y va al casillero $to: " . $this->cellName($to) . '.', ['dice' => [$sum], 'from' => $from, 'to' => $to, 'player' => $actor]);

        if ($from + $sum >= 40) {
            $salida = (int)$this->data['salida_cobro'];
            $this->receive($i, $salida, 'Salida', false);
            $this->event('salida', "$name pasa por la Salida y cobra " . self::money($salida) . '.', ['player' => $actor, 'amount' => $salida, 'flow' => 'in']);
        }

        // La duplicación de cobros dura mientras tiran los tres jugadores siguientes
        foreach ($this->state['players'] as $k => &$other) {
            if ($k !== $i && $other['doubleRolls'] > 0) {
                $other['doubleRolls']--;
            }
        }
        unset($other);

        $this->state['lastCell'] = $to;
        $this->state['lastCard'] = null;
        $this->resolveCell($i, $to);
    }

    private function resolveCell(int $i, int $n): void
    {
        $cell = $this->cells[$n];
        $p = $this->state['players'][$i];
        $this->state['phase'] = 'end';
        $this->state['pending'] = null;

        switch ($cell['tipo']) {
            case 'lote':
            case 'empresa':
                $prop = $this->state['props'][$n] ?? null;
                if ($prop === null) {
                    $this->state['pending'] = ['type' => 'buy', 'cell' => $n];
                    $this->state['phase'] = 'decide';
                } elseif ($prop['owner'] === $p['id']) {
                    if ($cell['tipo'] === 'lote' && !$prop['mortgaged'] && !$prop['palace']) {
                        $this->state['pending'] = ['type' => 'build', 'cell' => $n];
                        $this->state['phase'] = 'decide';
                    }
                } else {
                    $this->payRent($i, $n);
                }
                break;
            case 'banco_acciones':
                $this->payShareDividends($i);
                if ($this->sharesLeft() > 0) {
                    $this->state['pending'] = ['type' => 'buy_shares', 'cell' => $n];
                    $this->state['phase'] = 'decide';
                }
                break;
            case 'fortuna':
            case 'futuro':
                $this->drawCard($i, $cell['tipo']);
                break;
            case 'impuesto':
                $base = $this->purchaseValue($p['id']);
                $tax = (int)round($base * (int)$cell['porcentaje'] / 100);
                if ($tax > 0) {
                    $this->pay($i, null, $tax);
                    $this->event('tax', "{$p['name']} paga " . self::money($tax) . ' de impuesto a las ganancias elevadas (10% de ' . self::money($base) . ').', ['player' => $p['id'], 'amount' => $tax, 'flow' => 'out']);
                } else {
                    $this->event('tax', "{$p['name']} no tiene propiedades y no paga impuesto.");
                }
                break;
            case 'oficina_reclutadora':
                $rounds = (int)$this->data['reglas_casa']['oficina_reclutadora_rondas'];
                if ($this->hasCard($i, 'exencion')) {
                    $this->state['pending'] = ['type' => 'exemption', 'cell' => $n];
                    $this->state['phase'] = 'decide';
                }
                $this->state['players'][$i]['jail'] = $rounds;
                $this->event('jail', "{$p['name']} cae en la Oficina Reclutadora: queda $rounds ruedas sin tirar ni cobrar.", ['player' => $p['id']]);
                break;
            default:
                break;
        }
    }

    private function decline(?string $actor): void
    {
        $this->requireTurn($actor, ['decide']);
        $pending = $this->state['pending'];
        $p = $this->state['players'][$this->state['turn']];
        if (in_array($pending['type'], ['buy', 'buy_shares'], true)) {
            $this->event('decline', "{$p['name']} no compra " . $this->cellName($pending['cell']) . '. Queda libre.');
        }
        if ($pending['type'] === 'card') {
            $this->cardChoice($actor, ['accept' => false]);
            return;
        }
        if ($pending['type'] === 'extra_roll') {
            $this->event('extra_roll', "{$p['name']} no usa el tiro adicional.");
        }
        $this->state['pending'] = null;
        $this->state['phase'] = 'end';
    }

    private function endTurn(?string $actor): void
    {
        $this->requireTurn($actor, ['end']);
        $i = $this->state['turn'];
        if ($this->state['players'][$i]['money'] < 0) {
            throw new GameError('Tenés saldo negativo. Hipotecá, vendé o declarate en quiebra antes de terminar.');
        }
        $this->advanceTurn();
    }

    private function advanceTurn(): void
    {
        $n = count($this->state['players']);
        $i = $this->state['turn'];
        for ($k = 1; $k <= $n; $k++) {
            $next = ($i + $k) % $n;
            if (!$this->state['players'][$next]['bankrupt']) {
                if ($next <= $i) {
                    $this->state['round']++;
                    $this->snapshotWorth();
                }
                $this->state['turn'] = $next;
                break;
            }
        }
        $this->state['phase'] = 'roll';
        $this->state['pending'] = null;
        $this->state['turnStarted'] = ($this->clock)();
        $p = $this->state['players'][$this->state['turn']];
        $this->event('turn', "Turno de {$p['name']}.", ['player' => $p['id']]);
    }

    // ------------------------------------------------------------------ compras

    private function buy(?string $actor, array $args): void
    {
        $this->requireTurn($actor, ['decide']);
        $pending = $this->state['pending'];
        $i = $this->state['turn'];
        $p = $this->state['players'][$i];

        if ($pending['type'] === 'buy_shares') {
            $qty = (int)($args['qty'] ?? 1);
            if ($qty < 1 || $qty > $this->sharesLeft()) {
                throw new GameError('Cantidad de acciones no disponible.');
            }
            $cell = $this->cells[20];
            $cost = $qty * (int)$cell['valor_accion'];
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $this->state['shares'][$p['id']] = ($this->state['shares'][$p['id']] ?? 0) + $qty;
            $this->event('buy', "{$p['name']} compra $qty " . ($qty === 1 ? 'acción' : 'acciones') . ' del Banco Industrial Americano por ' . self::money($cost) . '.', ['player' => $p['id'], 'cell' => 20, 'amount' => $cost, 'flow' => 'out']);
            $this->state['pending'] = null;
            $this->state['phase'] = 'end';
            return;
        }

        if ($pending['type'] !== 'buy') {
            throw new GameError('No hay nada para comprar.');
        }
        $n = $pending['cell'];
        $cell = $this->cells[$n];

        if ($cell['tipo'] === 'empresa') {
            $company = $this->companies[$cell['ref']];
            $cost = (int)$company['precio_compra'];
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $this->state['props'][$n] = ['owner' => $p['id'], 'houses' => 0, 'palace' => false, 'mortgaged' => false];
            $this->event('buy', "{$p['name']} compra {$company['nombre']} por " . self::money($cost) . '.', ['player' => $p['id'], 'cell' => $n, 'amount' => $cost, 'flow' => 'out']);
        } else {
            $houses = (int)($args['houses'] ?? 0);
            $palace = !empty($args['palace']);
            if ($houses < 0 || $houses > 3) {
                throw new GameError('Al comprar se pueden agregar hasta 3 casas o un palacio.');
            }
            if ($palace) {
                $houses = 0;
            }
            $cost = (int)$cell['precio'];
            $buildCost = $palace ? 5 * (int)$cell['costo_casa'] : $houses * (int)$cell['costo_casa'];
            $this->checkStock($i, $n, $houses, $palace ? 1 : 0, 0);
            $this->requireMoney($i, $cost + $buildCost);
            $this->pay($i, null, $cost + $buildCost);
            $this->state['props'][$n] = ['owner' => $p['id'], 'houses' => $houses, 'palace' => $palace, 'mortgaged' => false];
            $extra = $palace ? ' con palacio' : ($houses > 0 ? " con $houses " . ($houses === 1 ? 'casa' : 'casas') : '');
            $this->event('buy', "{$p['name']} compra {$cell['nombre']}$extra por " . self::money($cost + $buildCost) . '.', ['player' => $p['id'], 'cell' => $n, 'houses' => $houses, 'palace' => $palace, 'before' => ['houses' => 0, 'palace' => false], 'amount' => $cost + $buildCost, 'flow' => 'out']);
        }
        $this->state['pending'] = null;
        $this->state['phase'] = 'end';
    }

    private function build(?string $actor, array $args): void
    {
        $this->requireTurn($actor, ['decide']);
        $pending = $this->state['pending'];
        if (($pending['type'] ?? '') !== 'build') {
            throw new GameError('Solo se edifica al caer en un lote propio.');
        }
        $i = $this->state['turn'];
        $p = $this->state['players'][$i];
        $n = $pending['cell'];
        $cell = $this->cells[$n];
        $prop = $this->state['props'][$n];
        $unit = (int)$cell['costo_casa'];

        if (!empty($args['palace'])) {
            // Palacio: pagar hasta completar el equivalente a 5 casas y devolver las casas.
            $cost = (5 - $prop['houses']) * $unit;
            $this->checkStock($i, $n, 0, 1, $prop['houses']);
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $returned = $prop['houses'];
            $this->state['props'][$n]['houses'] = 0;
            $this->state['props'][$n]['palace'] = true;
            $this->event('build', "{$p['name']} levanta un palacio en {$cell['nombre']} por " . self::money($cost) . ($returned ? " y devuelve $returned " . ($returned === 1 ? 'casa' : 'casas') . '.' : '.'), ['player' => $p['id'], 'cell' => $n, 'houses' => 0, 'palace' => true, 'before' => ['houses' => $returned, 'palace' => false], 'amount' => $cost, 'flow' => 'out']);
        } else {
            $add = (int)($args['houses'] ?? 1);
            if ($add < 1 || $prop['houses'] + $add > 4) {
                throw new GameError('Un lote admite hasta 4 casas.');
            }
            $cost = $add * $unit;
            $this->checkStock($i, $n, $add, 0, 0);
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $prevHouses = $prop['houses'];
            $this->state['props'][$n]['houses'] += $add;
            $total = $this->state['props'][$n]['houses'];
            $this->event('build', "{$p['name']} construye $add " . ($add === 1 ? 'casa' : 'casas') . " en {$cell['nombre']} por " . self::money($cost) . " (ahora tiene $total).", ['player' => $p['id'], 'cell' => $n, 'houses' => $total, 'palace' => false, 'before' => ['houses' => $prevHouses, 'palace' => false], 'amount' => $cost, 'flow' => 'out']);
        }
        $this->state['pending'] = null;
        $this->state['phase'] = 'end';
    }

    private function skipBuild(?string $actor): void
    {
        $this->requireTurn($actor, ['decide']);
        $this->state['pending'] = null;
        $this->state['phase'] = 'end';
    }

    private function checkStock(int $i, int $n, int $addHouses, int $addPalaces, int $returnHouses): void
    {
        $id = $this->state['players'][$i]['id'];
        $stock = $this->data['reglas_casa']['stock_por_jugador'];
        $houses = 0;
        $palaces = 0;
        foreach ($this->state['props'] as $prop) {
            if ($prop['owner'] === $id) {
                $houses += $prop['houses'];
                $palaces += $prop['palace'] ? 1 : 0;
            }
        }
        if ($houses - $returnHouses + $addHouses > $stock['casas']) {
            throw new GameError("No te quedan casas: cada jugador tiene {$stock['casas']}.");
        }
        if ($addPalaces > 0) {
            if ($palaces + $addPalaces > $stock['palacios']) {
                throw new GameError("No te quedan palacios: cada jugador tiene {$stock['palacios']}.");
            }
            $barrio = $this->cells[$n]['barrio'];
            foreach ($this->state['props'] as $m => $prop) {
                if ($prop['palace'] && ($this->cells[$m]['barrio'] ?? null) === $barrio) {
                    throw new GameError("Ya hay un palacio en $barrio: solo puede haber uno por barrio.");
                }
            }
        }
    }

    // ------------------------------------------------------------------ rentas

    public function rentFor(int $n): int
    {
        $cell = $this->cells[$n];
        $prop = $this->state['props'][$n];
        if ($cell['tipo'] === 'lote') {
            if ($prop['palace']) {
                return (int)$cell['renta']['palacio'];
            }
            if ($prop['houses'] > 0) {
                return (int)$cell['renta']['casa' . $prop['houses']];
            }
            $rent = (int)$cell['renta']['base'];
            if ($this->ownsWholeBarrio($prop['owner'], $cell['barrio'])) {
                $rent *= 2;
            }
            return $rent;
        }
        $company = $this->companies[$cell['ref']];
        return (int)$company['dividendo'][$this->companyLevel($prop['owner'], $company)];
    }

    private function companyLevel(string $owner, array $company): string
    {
        $group = $company['grupo'];
        if ($group === null) {
            return 'base';
        }
        $members = $this->data['grupos_empresas'][$group];
        $owned = 0;
        foreach ($this->state['props'] as $m => $prop) {
            $c = $this->cells[$m];
            if ($c['tipo'] === 'empresa' && in_array($c['ref'], $members, true) && $prop['owner'] === $owner) {
                $owned++;
            }
        }
        if ($owned >= count($members) && $company['dividendo']['total'] !== null) {
            return 'total';
        }
        if ($owned >= 2 && $company['dividendo']['parcial'] !== null) {
            return 'parcial';
        }
        return 'base';
    }

    private function ownsWholeBarrio(string $owner, string $barrio): bool
    {
        foreach ($this->data['barrios'][$barrio]['lotes'] as $m) {
            if (($this->state['props'][$m]['owner'] ?? null) !== $owner) {
                return false;
            }
        }
        return true;
    }

    private function payRent(int $i, int $n): void
    {
        $prop = $this->state['props'][$n];
        $cell = $this->cells[$n];
        $payer = $this->state['players'][$i];
        $o = $this->playerIndex($prop['owner']);
        $owner = $this->state['players'][$o];
        $name = $this->cellName($n);

        if ($owner['bankrupt']) {
            return;
        }
        if ($prop['mortgaged']) {
            $this->event('rent', "$name está hipotecada: {$payer['name']} no paga nada.");
            return;
        }
        if ($owner['jail'] > 0) {
            $this->event('rent', "{$owner['name']} está en la Oficina Reclutadora y no cobra la renta de $name.");
            return;
        }
        $amount = $this->rentFor($n);
        $doubled = $owner['doubleRolls'] > 0;
        if ($doubled) {
            $amount *= 2;
        }
        $kind = $cell['tipo'] === 'lote' ? 'renta' : 'dividendo';

        // Con prenda, el banco retiene su parte del dividendo.
        $toOwner = $amount;
        if ($cell['tipo'] === 'empresa' && $prop['mortgaged'] === false && !empty($prop['pledged'])) {
            $company = $this->companies[$cell['ref']];
            $level = $this->companyLevel($prop['owner'], $company);
            $bankCut = (int)$company['prestamo']['pago_al_banquero_por_dividendo'][$level] * ($doubled ? 2 : 1);
            $toOwner = $amount - $bankCut;
        }
        $this->pay($i, null, $amount);
        $this->receive($o, $toOwner, $kind, false);
        $this->addRentStat($owner['id'], $n, $toOwner);
        $this->event('rent', "{$payer['name']} paga " . self::money($amount) . " de $kind a {$owner['name']} por $name" . ($doubled ? ' (doble por tarjeta de Fortuna)' : '') . '.', ['from' => $payer['id'], 'to' => $owner['id'], 'amount' => $amount, 'cell' => $n]);
    }

    private function payShareDividends(int $i): void
    {
        $payer = $this->state['players'][$i];
        $cell = $this->cells[20];
        foreach ($this->state['shares'] as $holder => $qty) {
            if ($holder === $payer['id'] || $qty <= 0) {
                continue;
            }
            $o = $this->playerIndex($holder);
            $owner = $this->state['players'][$o];
            if ($owner['bankrupt']) {
                continue;
            }
            if ($owner['jail'] > 0) {
                $this->event('rent', "{$owner['name']} está en la Oficina Reclutadora y no cobra dividendos del Banco Industrial.");
                continue;
            }
            $per = $qty >= (int)$cell['acciones'] ? (int)$cell['dividendo_acciones']['las_cuatro'] : (int)$cell['dividendo_acciones']['una_a_tres'];
            $amount = $per * $qty * ($owner['doubleRolls'] > 0 ? 2 : 1);
            $this->pay($i, null, $amount);
            $this->receive($o, $amount, 'dividendo', false);
            $this->addRentStat($owner['id'], 20, $amount);
            $this->event('rent', "{$payer['name']} paga " . self::money($amount) . " de dividendos a {$owner['name']} por sus acciones del Banco Industrial.", ['from' => $payer['id'], 'to' => $owner['id'], 'amount' => $amount, 'cell' => 20]);
        }
    }

    private function sharesLeft(): int
    {
        return (int)$this->cells[20]['acciones'] - array_sum($this->state['shares']);
    }

    // ------------------------------------------------------------------ tarjetas

    private function drawCard(int $i, string $deck): void
    {
        $id = array_shift($this->state['decks'][$deck]);
        $card = $this->cards[$id];
        $p = $this->state['players'][$i];
        $this->state['lastCard'] = $id;
        $this->event('card', "{$p['name']} saca una tarjeta de " . ucfirst($deck) . ": {$card['titulo']}.", ['player' => $p['id'], 'card' => $id, 'deck' => $deck]);
        $e = $card['efecto'];
        $returnToDeck = true;

        switch ($e['tipo']) {
            case 'pagar':
                $this->pay($i, null, (int)$e['monto']);
                $this->event('pay', "{$p['name']} paga " . self::money((int)$e['monto']) . '.', ['player' => $p['id'], 'amount' => (int)$e['monto'], 'flow' => 'out']);
                break;
            case 'cobrar':
                if ($this->receive($i, (int)$e['monto'], 'tarjeta', true)) {
                    $this->event('receive', "{$p['name']} cobra " . self::money((int)$e['monto']) . '.', ['player' => $p['id'], 'amount' => (int)$e['monto'], 'flow' => 'in']);
                }
                break;
            case 'patente':
                $has = false;
                foreach ($this->state['props'] as $m => $prop) {
                    $c = $this->cells[$m];
                    if ($prop['owner'] === $p['id'] && $c['tipo'] === 'empresa' && in_array($c['ref'], $this->data['empresas_industriales'], true)) {
                        $has = true;
                    }
                }
                if ($has) {
                    $this->pay($i, null, (int)$e['monto']);
                    $this->event('pay', "{$p['name']} paga " . self::money((int)$e['monto']) . ' de patente industrial.', ['player' => $p['id'], 'amount' => (int)$e['monto'], 'flow' => 'out']);
                } else {
                    $this->event('pay', "{$p['name']} no tiene empresas industriales y no paga la patente.");
                }
                break;
            case 'incendio':
                [$houses, $palaces] = $this->buildingsOf($p['id']);
                $amount = $houses * (int)$e['por_casa'] + $palaces * (int)$e['por_palacio'];
                if ($amount === 0) {
                    $this->event('pay', "{$p['name']} no tiene edificaciones: el incendio no le cuesta nada.");
                } elseif ($p['policies']['incendio']) {
                    $this->event('policy', "Póliza aplicada: {$p['name']} está asegurado contra incendios y no paga " . self::money($amount) . '.', ['player' => $p['id']]);
                } else {
                    $this->pay($i, null, $amount);
                    $this->event('pay', "{$p['name']} paga " . self::money($amount) . " por el incendio ($houses casas y $palaces palacios).", ['player' => $p['id'], 'amount' => $amount, 'flow' => 'out']);
                }
                break;
            case 'accidentes':
                if (!$this->ownsAnything($p['id'])) {
                    $this->event('pay', "{$p['name']} no tiene propiedades y queda exento.");
                } elseif ($p['policies']['accidentes']) {
                    $this->event('policy', "Póliza aplicada: {$p['name']} tiene seguro de accidentes y no paga " . self::money((int)$e['monto']) . '.', ['player' => $p['id']]);
                } else {
                    $this->pay($i, null, (int)$e['monto']);
                    $this->event('pay', "{$p['name']} paga " . self::money((int)$e['monto']) . ' por no tener seguro de accidentes.', ['player' => $p['id'], 'amount' => (int)$e['monto'], 'flow' => 'out']);
                }
                break;
            case 'duplicar_cobros':
                $this->state['players'][$i]['doubleRolls'] = (int)$e['tiradas'];
                $this->event('double', "{$p['name']} cobra el doble de rentas y dividendos mientras tiran los 3 jugadores siguientes.", ['player' => $p['id']]);
                break;
            case 'cobrar_de_cada_jugador':
                $amount = (int)$e['monto'];
                if ($p['jail'] > 0) {
                    break;
                }
                foreach ($this->state['players'] as $k => $other) {
                    if ($k !== $i && !$other['bankrupt']) {
                        $this->pay($k, null, $amount);
                        $this->receive($i, $amount, 'tarjeta', false);
                    }
                }
                $this->event('receive', "{$p['name']} cobra " . self::money($amount) . ' de cada jugador.', ['player' => $p['id'], 'amount' => $amount, 'flow' => 'all']);
                break;
            case 'tiro_adicional':
                $this->state['pending'] = ['type' => 'extra_roll'];
                $this->state['phase'] = 'decide';
                break;
            case 'exencion_oficina':
            case 'prestamo_opcional':
                $this->state['pending'] = ['type' => 'card', 'card' => $id, 'deck' => $deck];
                $this->state['phase'] = 'decide';
                $returnToDeck = false; // se decide en cardChoice
                break;
        }
        if ($returnToDeck) {
            $this->state['decks'][$deck][] = $id;
        }
    }

    private function cardChoice(?string $actor, array $args): void
    {
        $this->requireTurn($actor, ['decide']);
        $pending = $this->state['pending'];
        $i = $this->state['turn'];
        $p = $this->state['players'][$i];
        $accept = !empty($args['accept']);

        if ($pending['type'] === 'extra_roll') {
            $this->state['pending'] = null;
            if ($accept) {
                $this->state['phase'] = 'roll';
                $this->event('extra_roll', "{$p['name']} usa su tiro adicional.");
            } else {
                $this->state['phase'] = 'end';
            }
            return;
        }
        if ($pending['type'] !== 'card') {
            throw new GameError('No hay ninguna tarjeta para decidir.');
        }
        $card = $this->cards[$pending['card']];
        $e = $card['efecto'];
        $keep = false;
        if ($accept && $e['tipo'] === 'exencion_oficina') {
            $cost = (int)$e['costo_guardar'];
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $this->state['players'][$i]['cards'][] = $card['id'];
            $keep = true;
            $this->event('card', "{$p['name']} se queda con la exención de la Oficina Reclutadora por " . self::money($cost) . '.');
        } elseif ($accept && $e['tipo'] === 'prestamo_opcional') {
            $net = (int)$e['monto'] - (int)$e['interes'];
            $this->receive($i, $net, 'préstamo', false);
            $this->state['players'][$i]['loan'] += (int)$e['monto'];
            $this->event('card', "{$p['name']} toma el préstamo: recibe " . self::money($net) . ' netos y debe ' . self::money((int)$e['monto']) . ' al final del juego.');
        } else {
            $this->event('card', "{$p['name']} no acepta la tarjeta y vuelve al mazo.");
        }
        if (!$keep) {
            $this->state['decks'][$pending['deck']][] = $card['id'];
        }
        $this->state['pending'] = null;
        $this->state['phase'] = 'end';
    }

    private function useExemption(?string $actor): void
    {
        $i = $this->playerIndex((string)$actor);
        $p = $this->state['players'][$i];
        if ($p['jail'] <= 0 || !$this->hasCard($i, 'exencion')) {
            throw new GameError('No tenés nada que eximir.');
        }
        $this->state['players'][$i]['jail'] = 0;
        $cards = $this->state['players'][$i]['cards'];
        array_splice($cards, array_search('exencion', $cards, true), 1);
        $this->state['players'][$i]['cards'] = $cards;
        $this->state['decks']['fortuna'][] = 'exencion';
        if (($this->state['pending']['type'] ?? '') === 'exemption') {
            $this->state['pending'] = null;
            $this->state['phase'] = 'end';
        }
        $this->event('card', "{$p['name']} usa su exención y sale de la Oficina Reclutadora.", ['player' => $p['id']]);
    }

    // ------------------------------------------------------------------ banco

    private function mortgage(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $i = $this->playerIndex((string)$actor);
        $p = $this->state['players'][$i];
        $n = (int)($args['cell'] ?? -1);
        $prop = $this->state['props'][$n] ?? null;
        if ($prop === null || $prop['owner'] !== $p['id']) {
            throw new GameError('Esa propiedad no es tuya.');
        }
        if ($prop['mortgaged'] || !empty($prop['pledged'])) {
            throw new GameError('Ya está hipotecada.');
        }
        $cell = $this->cells[$n];
        if ($cell['tipo'] === 'empresa') {
            $amount = (int)$this->companies[$cell['ref']]['prestamo']['monto'];
            $this->state['props'][$n]['pledged'] = true;
            $this->receive($i, $amount, 'prenda', false);
            $this->event('mortgage', "{$p['name']} toma un préstamo de " . self::money($amount) . " sobre {$this->companies[$cell['ref']]['nombre']}. El banco retiene parte del dividendo mientras dure.", ['player' => $p['id'], 'cell' => $n, 'amount' => $amount, 'flow' => 'in']);
            return;
        }
        // El banco recompra las edificaciones a la mitad de su costo.
        $pct = (int)$this->data['reglas_casa']['recompra_edificios_pct'];
        $units = $prop['palace'] ? 5 : $prop['houses'];
        $refund = (int)round($units * (int)$cell['costo_casa'] * $pct / 100);
        $amount = (int)$cell['hipoteca'];
        $this->state['props'][$n]['houses'] = 0;
        $this->state['props'][$n]['palace'] = false;
        $this->state['props'][$n]['mortgaged'] = true;
        $this->receive($i, $amount + $refund, 'hipoteca', false);
        $this->event('mortgage', "{$p['name']} hipoteca {$cell['nombre']} y recibe " . self::money($amount) . ($refund ? ', más ' . self::money($refund) . ' por la recompra de lo edificado' : '') . '.', ['player' => $p['id'], 'cell' => $n, 'houses' => 0, 'palace' => false, 'amount' => $amount + $refund, 'flow' => 'in']);
    }

    private function unmortgage(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $i = $this->playerIndex((string)$actor);
        $p = $this->state['players'][$i];
        $n = (int)($args['cell'] ?? -1);
        $prop = $this->state['props'][$n] ?? null;
        if ($prop === null || $prop['owner'] !== $p['id']) {
            throw new GameError('Esa propiedad no es tuya.');
        }
        $cell = $this->cells[$n];
        if ($cell['tipo'] === 'empresa') {
            if (empty($prop['pledged'])) {
                throw new GameError('Esa empresa no tiene préstamo.');
            }
            $base = (int)$this->companies[$cell['ref']]['prestamo']['monto'];
            $cost = (int)round($base * (100 + (int)$this->data['reglas_casa']['cancelar_prenda_recargo_pct']) / 100);
            $this->requireMoney($i, $cost);
            $this->pay($i, null, $cost);
            $this->state['props'][$n]['pledged'] = false;
            $this->event('unmortgage', "{$p['name']} cancela el préstamo de {$this->companies[$cell['ref']]['nombre']} pagando " . self::money($cost) . '.', ['player' => $p['id'], 'cell' => $n, 'amount' => $cost, 'flow' => 'out']);
            return;
        }
        if (!$prop['mortgaged']) {
            throw new GameError('Ese lote no está hipotecado.');
        }
        $cost = (int)round((int)$cell['hipoteca'] * (100 + (int)$this->data['reglas_casa']['levantar_hipoteca_recargo_pct']) / 100);
        $this->requireMoney($i, $cost);
        $this->pay($i, null, $cost);
        $this->state['props'][$n]['mortgaged'] = false;
        $this->event('unmortgage', "{$p['name']} levanta la hipoteca de {$cell['nombre']} pagando " . self::money($cost) . '.', ['player' => $p['id'], 'cell' => $n, 'amount' => $cost, 'flow' => 'out']);
    }

    private function buyPolicy(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $i = $this->playerIndex((string)$actor);
        $p = $this->state['players'][$i];
        $type = (string)($args['type'] ?? '');
        $policy = null;
        foreach ($this->data['polizas'] as $pol) {
            if ($pol['id'] === $type) {
                $policy = $pol;
            }
        }
        if ($policy === null) {
            throw new GameError('Póliza desconocida.');
        }
        if ($p['policies'][$type]) {
            throw new GameError('Ya tenés esa póliza.');
        }
        $sold = 0;
        foreach ($this->state['players'] as $other) {
            $sold += $other['policies'][$type] ? 1 : 0;
        }
        if ($sold >= (int)$policy['cantidad']) {
            throw new GameError('El banco no tiene más pólizas de ese tipo.');
        }
        $this->requireMoney($i, (int)$policy['costo']);
        $this->pay($i, null, (int)$policy['costo']);
        $this->state['players'][$i]['policies'][$type] = true;
        $this->event('policy', "{$p['name']} compra la {$policy['nombre']} por " . self::money((int)$policy['costo']) . '.', ['player' => $p['id'], 'amount' => (int)$policy['costo'], 'flow' => 'out']);
    }

    private function transfer(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $i = $this->playerIndex((string)$actor);
        $p = $this->state['players'][$i];
        $amount = (int)($args['amount'] ?? 0);
        if ($amount <= 0) {
            throw new GameError('El monto tiene que ser mayor que cero.');
        }
        $this->requireMoney($i, $amount);
        $to = (string)($args['to'] ?? 'bank');
        $concept = trim(mb_substr((string)($args['concept'] ?? ''), 0, 60));
        if ($to === 'bank') {
            $this->pay($i, null, $amount);
            $this->event('transfer', "{$p['name']} paga " . self::money($amount) . ' al banco' . ($concept ? " ($concept)" : '') . '.', ['from' => $p['id'], 'player' => $p['id'], 'amount' => $amount, 'flow' => 'out']);
            return;
        }
        $o = $this->playerIndex($to);
        if ($o === $i) {
            throw new GameError('No te podés pagar a vos mismo.');
        }
        if ($this->state['players'][$o]['jail'] > 0) {
            throw new GameError('Ese jugador está en la Oficina Reclutadora y no puede cobrar nada.');
        }
        $this->pay($i, null, $amount);
        $this->state['players'][$o]['money'] += $amount; // pago acordado entre jugadores
        $this->event('transfer', "{$p['name']} paga " . self::money($amount) . " a {$this->state['players'][$o]['name']}" . ($concept ? " ($concept)" : '') . '.', ['from' => $p['id'], 'to' => $to, 'amount' => $amount]);
    }

    private function adjust(?string $actor, array $args): void
    {
        $this->requireHost($actor);
        $o = $this->playerIndex((string)($args['player'] ?? ''));
        $delta = (int)($args['amount'] ?? 0);
        $reason = trim(mb_substr((string)($args['reason'] ?? ''), 0, 80));
        if ($delta === 0 || $reason === '') {
            throw new GameError('Indicá un monto distinto de cero y el motivo.');
        }
        $this->state['players'][$o]['money'] += $delta;
        $name = $this->state['players'][$o]['name'];
        $this->event('adjust', "Ajuste del anfitrión: " . ($delta > 0 ? '+' : '-') . self::money(abs($delta)) . " a $name ($reason).", ['player' => $this->state['players'][$o]['id']]);
    }

    private function bankrupt(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $target = (string)($args['player'] ?? $actor);
        if ($target !== $actor) {
            $this->requireHost($actor);
        }
        $o = $this->playerIndex($target);
        $p = $this->state['players'][$o];
        foreach ($this->state['props'] as $n => $prop) {
            if ($prop['owner'] === $p['id']) {
                unset($this->state['props'][$n]);
            }
        }
        unset($this->state['shares'][$p['id']]);
        foreach ($p['cards'] as $c) {
            $this->state['decks']['fortuna'][] = $c;
        }
        $this->state['offers'] = array_values(array_filter($this->state['offers'] ?? [], fn ($x) => $x['from'] !== $p['id'] && $x['to'] !== $p['id']));
        $this->state['players'][$o]['bankrupt'] = true;
        $this->state['players'][$o]['money'] = 0;
        $this->state['players'][$o]['cards'] = [];
        $this->state['players'][$o]['policies'] = ['incendio' => false, 'accidentes' => false];
        $this->event('bankrupt', "{$p['name']} quiebra. El banco paga sus deudas y sus propiedades vuelven a quedar libres.", ['player' => $p['id']]);

        $alive = array_filter($this->state['players'], fn ($x) => !$x['bankrupt']);
        if (count($alive) <= 1) {
            $this->finishGame();
            return;
        }
        if ($this->state['turn'] === $o) {
            $this->advanceTurn();
        }
    }

    private function finish(?string $actor): void
    {
        $this->requireHost($actor);
        $this->requirePlaying();
        $this->finishGame();
    }

    private function finishGame(): void
    {
        $this->snapshotWorth(true);
        $this->state['status'] = 'finished';
        $this->state['pending'] = null;
        $this->state['offers'] = [];
        $ranking = $this->ranking($this->state);
        $winner = $ranking[0];
        $this->event('finish', "Fin de la partida. Gana {$winner['name']} con un patrimonio de " . self::money($winner['worth']) . '.', ['ranking' => $ranking]);
    }

    // ------------------------------------------------------------------ jugadores automáticos y reloj

    private function addBot(?string $actor): void
    {
        $this->requireHost($actor);
        $bots = count(array_filter($this->state['players'], fn ($p) => !empty($p['bot'])));
        $this->join(['name' => 'Robot ' . ($bots + 1), 'id' => 'bot' . ($bots + 1) . '-' . ($this->rand)(1000, 9999), 'bot' => true]);
    }

    private function removePlayer(?string $actor, array $args): void
    {
        $this->requireHost($actor);
        if ($this->state['status'] !== 'lobby') {
            throw new GameError('Solo se pueden quitar jugadores antes de empezar.');
        }
        $o = $this->playerIndex((string)($args['player'] ?? ''));
        $p = $this->state['players'][$o];
        if ($p['host']) {
            throw new GameError('El anfitrión no se puede quitar.');
        }
        array_splice($this->state['players'], $o, 1);
        $colors = ['#e53935', '#1e88e5', '#43a047', '#fdd835', '#8e24aa', '#fb8c00', '#00acc1', '#6d4c41', '#d81b60', '#546e7a', '#7cb342', '#3949ab'];
        foreach ($this->state['players'] as $k => &$x) {
            $x['color'] = $colors[$k];
        }
        unset($x);
        $this->event('join', "{$p['name']} salió de la partida.");
    }

    private function setTimer(?string $actor, array $args): void
    {
        $this->requireHost($actor);
        $sec = (int)($args['seconds'] ?? 0);
        if (!in_array($sec, [0, 60, 90, 120, 180], true)) {
            throw new GameError('Tiempo por turno no válido.');
        }
        $this->state['turnSeconds'] = $sec;
        $this->state['turnStarted'] = ($this->clock)();
        $this->event('settings', $sec ? 'Reloj por turno: ' . $sec . ' segundos.' : 'Reloj por turno desactivado.');
    }

    /**
     * Próxima jugada del jugador automático que tiene el turno, o null si no le toca a un robot.
     * Devuelve [acción, argumentos].
     */
    public function botAction(array $state): ?array
    {
        if (($state['status'] ?? '') !== 'playing') {
            return null;
        }
        $this->state = $state;
        $i = $state['turn'];
        $p = $state['players'][$i];
        if (empty($p['bot']) || $p['bankrupt']) {
            return null;
        }
        $reserve = 3000;
        $phase = $state['phase'];
        $pend = $state['pending'];

        if ($p['money'] < 0 && $phase !== 'decide') {
            // Hipotecar lo más barato que tenga; si no queda nada, quiebra.
            $best = null;
            foreach ($state['props'] as $n => $prop) {
                if ($prop['owner'] !== $p['id'] || $prop['mortgaged'] || !empty($prop['pledged'])) {
                    continue;
                }
                $v = $this->cellValue((int)$n);
                if ($best === null || $v < $best[1]) {
                    $best = [(int)$n, $v];
                }
            }
            return $best ? ['mortgage', ['cell' => $best[0]]] : ['bankrupt', []];
        }
        if ($phase === 'roll') {
            return ['roll', []];
        }
        if ($phase === 'decide' && $pend) {
            switch ($pend['type']) {
                case 'buy':
                    $cell = $this->cells[$pend['cell']];
                    $cost = $cell['tipo'] === 'empresa' ? (int)$this->companies[$cell['ref']]['precio_compra'] : (int)$cell['precio'];
                    return $p['money'] - $cost >= $reserve ? ['buy', ['houses' => 0]] : ['decline', []];
                case 'buy_shares':
                    return $p['money'] - (int)$this->cells[20]['valor_accion'] >= $reserve ? ['buy', ['qty' => 1]] : ['decline', []];
                case 'build':
                    $unit = (int)$this->cells[$pend['cell']]['costo_casa'];
                    $prop = $state['props'][$pend['cell']];
                    [$houses] = $this->buildingsOf($p['id']);
                    $stock = (int)$this->data['reglas_casa']['stock_por_jugador']['casas'];
                    if ($prop['houses'] < 4 && $houses < $stock && $p['money'] - $unit >= $reserve * 2) {
                        return ['build', ['houses' => 1]];
                    }
                    return ['skip_build', []];
                case 'extra_roll':
                    return ['card_choice', ['accept' => true]];
                case 'exemption':
                    return ['use_exemption', []];
                case 'card':
                default:
                    return ['card_choice', ['accept' => false]];
            }
        }
        return ['end_turn', []];
    }

    // ------------------------------------------------------------------ trueques

    private function offer(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $i = $this->playerIndex((string)$actor);
        $o = $this->playerIndex((string)($args['to'] ?? ''));
        if ($i === $o) {
            throw new GameError('Elegí a otro jugador.');
        }
        $offer = [
            'id' => ++$this->state['offerSeq'],
            'from' => $this->state['players'][$i]['id'],
            'to' => $this->state['players'][$o]['id'],
            'give' => $this->tradeSide($args['give'] ?? []),
            'get' => $this->tradeSide($args['get'] ?? []),
        ];
        if ($this->sideEmpty($offer['give']) && $this->sideEmpty($offer['get'])) {
            throw new GameError('La oferta está vacía.');
        }
        $mine = array_filter($this->state['offers'] ?? [], fn ($x) => $x['from'] === $offer['from']);
        if (count($mine) >= 3) {
            throw new GameError('Ya tenés 3 ofertas abiertas. Cancelá alguna primero.');
        }
        $this->checkTrade($offer);
        $this->state['offers'][] = $offer;
        $from = $this->state['players'][$i];
        $to = $this->state['players'][$o];
        $this->event('offer', "{$from['name']} le ofrece un trueque a {$to['name']}.", ['from' => $from['id'], 'to' => $to['id'], 'offer' => $offer['id']]);

        if (!empty($to['bot'])) {
            $this->botAnswer($offer);
        }
    }

    private function botAnswer(array $offer): void
    {
        $value = fn (array $side) => $side['money'] + $side['shares'] * (int)$this->cells[20]['valor_accion']
            + array_sum(array_map(fn ($n) => $this->cellValue($n), $side['cells']));
        $o = $this->playerIndex($offer['to']);
        $receives = $value($offer['give']);
        $gives = $value($offer['get']);
        $cashAfter = $this->state['players'][$o]['money'] - $offer['get']['money'];
        if ($receives >= $gives * 1.15 && $cashAfter >= 0) {
            $this->acceptOffer($offer['to'], ['id' => $offer['id']]);
        } else {
            $this->rejectOffer($offer['to'], ['id' => $offer['id']]);
        }
    }

    private function tradeSide(mixed $side): array
    {
        $side = is_array($side) ? $side : [];
        $cells = array_values(array_unique(array_map('intval', is_array($side['cells'] ?? null) ? $side['cells'] : [])));
        sort($cells);
        $money = (int)($side['money'] ?? 0);
        $shares = (int)($side['shares'] ?? 0);
        if ($money < 0 || $shares < 0) {
            throw new GameError('Los montos no pueden ser negativos.');
        }
        foreach ($cells as $n) {
            if (!isset($this->cells[$n]) || !in_array($this->cells[$n]['tipo'], ['lote', 'empresa'], true)) {
                throw new GameError('Solo se pueden cambiar lotes y empresas.');
            }
        }
        return ['cells' => $cells, 'money' => $money, 'shares' => $shares];
    }

    private function sideEmpty(array $side): bool
    {
        return !$side['cells'] && !$side['money'] && !$side['shares'];
    }

    /** Comprueba que cada lado tenga lo que ofrece y que el que recibe tenga lugar para las construcciones. */
    private function checkTrade(array $offer): void
    {
        $i = $this->playerIndex($offer['from']);
        $o = $this->playerIndex($offer['to']);
        foreach ([[$i, $o, $offer['give']], [$o, $i, $offer['get']]] as [$a, $b, $side]) {
            $pa = $this->state['players'][$a];
            $pb = $this->state['players'][$b];
            if ($pa['bankrupt'] || $pb['bankrupt']) {
                throw new GameError('Un jugador en quiebra no puede hacer trueques.');
            }
            foreach ($side['cells'] as $n) {
                if (($this->state['props'][$n]['owner'] ?? null) !== $pa['id']) {
                    throw new GameError($this->cellName($n) . " ya no es de {$pa['name']}.");
                }
            }
            if ($side['money'] > 0 && $pa['money'] < $side['money']) {
                throw new GameError("{$pa['name']} no tiene " . self::money($side['money']) . '.');
            }
            if ($side['shares'] > ($this->state['shares'][$pa['id']] ?? 0)) {
                throw new GameError("{$pa['name']} no tiene esas acciones.");
            }
            if ($side['money'] > 0 && $pb['jail'] > 0) {
                throw new GameError("{$pb['name']} está en la Oficina Reclutadora y no puede cobrar dinero.");
            }
            // Las casas y palacios pasan con el lote: el que recibe tiene que tener lugar en su stock.
            $addH = 0;
            $addP = 0;
            foreach ($side['cells'] as $n) {
                $addH += $this->state['props'][$n]['houses'];
                $addP += $this->state['props'][$n]['palace'] ? 1 : 0;
            }
            [$h, $pal] = $this->buildingsOf($pb['id']);
            $stock = $this->data['reglas_casa']['stock_por_jugador'];
            if ($h + $addH > $stock['casas'] || $pal + $addP > $stock['palacios']) {
                throw new GameError("{$pb['name']} no tiene lugar para esas casas o palacios.");
            }
        }
    }

    private function findOffer(int $id): int
    {
        foreach ($this->state['offers'] ?? [] as $k => $x) {
            if ($x['id'] === $id) {
                return $k;
            }
        }
        throw new GameError('Esa oferta ya no está.');
    }

    private function acceptOffer(?string $actor, array $args): void
    {
        $this->requirePlaying();
        $k = $this->findOffer((int)($args['id'] ?? 0));
        $offer = $this->state['offers'][$k];
        if ($offer['to'] !== $actor) {
            throw new GameError('Esa oferta no es para vos.');
        }
        $this->checkTrade($offer);
        array_splice($this->state['offers'], $k, 1);
        $i = $this->playerIndex($offer['from']);
        $o = $this->playerIndex($offer['to']);
        foreach ([[$i, $o, $offer['give']], [$o, $i, $offer['get']]] as [$a, $b, $side]) {
            $idB = $this->state['players'][$b]['id'];
            foreach ($side['cells'] as $n) {
                $this->state['props'][$n]['owner'] = $idB;
            }
            if ($side['money'] > 0) {
                $this->state['players'][$a]['money'] -= $side['money'];
                $this->state['players'][$b]['money'] += $side['money'];
            }
            if ($side['shares'] > 0) {
                $idA = $this->state['players'][$a]['id'];
                $this->state['shares'][$idA] -= $side['shares'];
                if ($this->state['shares'][$idA] <= 0) {
                    unset($this->state['shares'][$idA]);
                }
                $this->state['shares'][$idB] = ($this->state['shares'][$idB] ?? 0) + $side['shares'];
            }
        }
        $pend = $this->state['pending'] ?? null;
        if ($pend && isset($pend['cell']) && in_array($pend['cell'], array_merge($offer['give']['cells'], $offer['get']['cells']), true)) {
            $this->state['pending'] = null;
            $this->state['phase'] = 'end';
        }
        // Las ofertas que dependían de algo que ya cambió de dueño quedan sin efecto.
        $this->state['offers'] = array_values(array_filter($this->state['offers'], function ($x) {
            try {
                $this->checkTrade($x);
                return true;
            } catch (GameError) {
                return false;
            }
        }));
        $from = $this->state['players'][$i];
        $to = $this->state['players'][$o];
        $this->event('trade', "Trueque: {$from['name']} entrega " . $this->sideText($offer['give']) . " y {$to['name']} entrega " . $this->sideText($offer['get']) . '.', [
            'from' => $from['id'], 'to' => $to['id'], 'offer' => $offer['id'],
            'cells' => array_merge($offer['give']['cells'], $offer['get']['cells']),
            'moneyFrom' => $offer['give']['money'], 'moneyTo' => $offer['get']['money'],
        ]);
    }

    private function rejectOffer(?string $actor, array $args): void
    {
        $k = $this->findOffer((int)($args['id'] ?? 0));
        $offer = $this->state['offers'][$k];
        if ($offer['to'] !== $actor) {
            throw new GameError('Esa oferta no es para vos.');
        }
        array_splice($this->state['offers'], $k, 1);
        $from = $this->state['players'][$this->playerIndex($offer['from'])];
        $to = $this->state['players'][$this->playerIndex($offer['to'])];
        $this->event('offer_no', "{$to['name']} rechaza el trueque de {$from['name']}.", ['from' => $from['id'], 'to' => $to['id'], 'offer' => $offer['id']]);
    }

    private function cancelOffer(?string $actor, array $args): void
    {
        $k = $this->findOffer((int)($args['id'] ?? 0));
        $offer = $this->state['offers'][$k];
        if ($offer['from'] !== $actor) {
            throw new GameError('Esa oferta no es tuya.');
        }
        array_splice($this->state['offers'], $k, 1);
        $from = $this->state['players'][$this->playerIndex($offer['from'])];
        $this->event('offer_no', "{$from['name']} retira su oferta de trueque.", ['from' => $from['id'], 'to' => $offer['to'], 'offer' => $offer['id']]);
    }

    private function sideText(array $side): string
    {
        $parts = array_map(fn ($n) => $this->cellName($n), $side['cells']);
        if ($side['shares']) {
            $parts[] = $side['shares'] . ($side['shares'] === 1 ? ' acción' : ' acciones') . ' del Banco Industrial';
        }
        if ($side['money']) {
            $parts[] = self::money($side['money']);
        }
        if (!$parts) {
            return 'nada';
        }
        $last = array_pop($parts);
        return $parts ? implode(', ', $parts) . " y $last" : $last;
    }

    /** Valor de compra de un casillero más lo edificado (para el robot y las estadísticas). */
    private function cellValue(int $n): int
    {
        $cell = $this->cells[$n];
        if ($cell['tipo'] === 'empresa') {
            return (int)$this->companies[$cell['ref']]['precio_compra'];
        }
        $prop = $this->state['props'][$n] ?? ['houses' => 0, 'palace' => false];
        return (int)$cell['precio'] + ($prop['palace'] ? 5 : $prop['houses']) * (int)$cell['costo_casa'];
    }

    // ------------------------------------------------------------------ estadísticas

    private function snapshotWorth(bool $force = false): void
    {
        $current = $this->state;
        $row = ['r' => $this->state['round'], 'w' => []];
        foreach ($current['players'] as $p) {
            $row['w'][$p['id']] = $this->worth($current, $p['id']);
        }
        $this->state = $current;
        $hist = $this->state['stats']['worth'] ?? [];
        if ($force && $hist && end($hist)['r'] === $row['r']) {
            array_pop($hist);
        }
        $hist[] = $row;
        $this->state['stats']['worth'] = array_slice($hist, -300);
    }

    private function addRentStat(string $owner, int $n, int $amount): void
    {
        if (!isset($this->state['stats'])) {
            $this->state['stats'] = ['worth' => [], 'rentIn' => [], 'rentCell' => []];
        }
        $this->state['stats']['rentIn'][$owner] = ($this->state['stats']['rentIn'][$owner] ?? 0) + $amount;
        $this->state['stats']['rentCell'][(string)$n] = ($this->state['stats']['rentCell'][(string)$n] ?? 0) + $amount;
    }

    // ------------------------------------------------------------------ cálculos públicos

    /** Patrimonio: efectivo + valor de compra + edificaciones + acciones + pólizas - hipotecas - préstamos. */
    public function worth(array $state, string $id): int
    {
        $this->state = $state;
        $i = $this->playerIndex($id);
        $p = $state['players'][$i];
        if ($p['bankrupt']) {
            return 0;
        }
        $total = $p['money'] - $p['loan'];
        foreach ($state['props'] as $n => $prop) {
            if ($prop['owner'] !== $id) {
                continue;
            }
            $cell = $this->cells[$n];
            if ($cell['tipo'] === 'empresa') {
                $company = $this->companies[$cell['ref']];
                $total += (int)$company['precio_compra'] - (!empty($prop['pledged']) ? (int)$company['prestamo']['monto'] : 0);
            } else {
                $total += (int)$cell['precio'] + ($prop['palace'] ? 5 : $prop['houses']) * (int)$cell['costo_casa'];
                $total -= $prop['mortgaged'] ? (int)$cell['hipoteca'] : 0;
            }
        }
        $total += ($state['shares'][$id] ?? 0) * (int)$this->cells[20]['valor_accion'];
        foreach ($this->data['polizas'] as $pol) {
            $total += $p['policies'][$pol['id']] ? (int)$pol['costo'] : 0;
        }
        return $total;
    }

    public function ranking(array $state): array
    {
        $rows = [];
        foreach ($state['players'] as $p) {
            $rows[] = ['id' => $p['id'], 'name' => $p['name'], 'color' => $p['color'], 'worth' => $this->worth($state, $p['id']), 'bankrupt' => $p['bankrupt']];
        }
        usort($rows, fn ($a, $b) => $b['worth'] <=> $a['worth']);
        return $rows;
    }

    public function rentTable(array $state): array
    {
        $this->state = $state;
        $out = [];
        foreach ($state['props'] as $n => $prop) {
            $out[$n] = $this->rentFor((int)$n);
        }
        return $out;
    }

    // ------------------------------------------------------------------ ayudas

    private function pay(int $i, ?int $to, int $amount): void
    {
        $this->state['players'][$i]['money'] -= $amount;
        if ($to !== null) {
            $this->state['players'][$to]['money'] += $amount;
        }
    }

    /** Cobro desde el banco o de otro jugador. En la Oficina Reclutadora no se cobra nada. */
    private function receive(int $i, int $amount, string $concept, bool $announceBlock): bool
    {
        $p = $this->state['players'][$i];
        if ($p['jail'] > 0 && in_array($concept, ['renta', 'dividendo', 'tarjeta'], true)) {
            if ($announceBlock) {
                $this->event('jail', "{$p['name']} está en la Oficina Reclutadora y no puede cobrar.");
            }
            return false;
        }
        $this->state['players'][$i]['money'] += $amount;
        return true;
    }

    private function requireMoney(int $i, int $amount): void
    {
        if ($this->state['players'][$i]['money'] < $amount) {
            throw new GameError('No te alcanza el dinero (' . self::money($amount) . ').');
        }
    }

    private function requirePlaying(): void
    {
        if ($this->state['status'] !== 'playing') {
            throw new GameError('La partida no está en juego.');
        }
    }

    private function requireTurn(?string $actor, array $phases): void
    {
        $this->requirePlaying();
        $p = $this->state['players'][$this->state['turn']];
        if ($p['id'] !== $actor) {
            throw new GameError('No es tu turno.');
        }
        if (!in_array($this->state['phase'], $phases, true)) {
            throw new GameError('Esa acción no corresponde ahora.');
        }
    }

    private function requireHost(?string $actor): void
    {
        foreach ($this->state['players'] as $p) {
            if ($p['id'] === $actor && $p['host']) {
                return;
            }
        }
        throw new GameError('Solo el anfitrión puede hacer eso.');
    }

    private function playerIndex(string $id): int
    {
        foreach ($this->state['players'] as $k => $p) {
            if ($p['id'] === $id) {
                return $k;
            }
        }
        throw new GameError('Jugador desconocido.');
    }

    private function hasCard(int $i, string $card): bool
    {
        return in_array($card, $this->state['players'][$i]['cards'], true);
    }

    private function buildingsOf(string $id): array
    {
        $houses = 0;
        $palaces = 0;
        foreach ($this->state['props'] as $prop) {
            if ($prop['owner'] === $id) {
                $houses += $prop['houses'];
                $palaces += $prop['palace'] ? 1 : 0;
            }
        }
        return [$houses, $palaces];
    }

    private function ownsAnything(string $id): bool
    {
        foreach ($this->state['props'] as $prop) {
            if ($prop['owner'] === $id) {
                return true;
            }
        }
        return ($this->state['shares'][$id] ?? 0) > 0;
    }

    private function purchaseValue(string $id): int
    {
        $total = 0;
        foreach ($this->state['props'] as $n => $prop) {
            if ($prop['owner'] !== $id) {
                continue;
            }
            $cell = $this->cells[$n];
            $total += $cell['tipo'] === 'empresa' ? (int)$this->companies[$cell['ref']]['precio_compra'] : (int)$cell['precio'];
        }
        return $total;
    }

    public function cellName(int $n): string
    {
        $c = $this->cells[$n];
        return match ($c['tipo']) {
            'empresa' => $this->companies[$c['ref']]['nombre'],
            'fortuna' => 'Fortuna',
            'futuro' => 'Futuro',
            default => $c['nombre'] ?? (string)$n,
        };
    }

    private function event(string $type, string $text, array $data = []): void
    {
        $this->events[] = ['type' => $type, 'text' => $text, 'data' => $data];
    }

    public static function money(int $amount): string
    {
        return 'N$ ' . number_format($amount, 0, ',', '.');
    }
}

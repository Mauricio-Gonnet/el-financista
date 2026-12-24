<?php
declare(strict_types=1);

// Pruebas de las reglas de Exploradores: php tests/ExploradoresTest.php
use Exploradores\Error;
use Exploradores\Juego;

require __DIR__ . '/../src/Exploradores/Juego.php';
$n = 0;
function ok(bool $c, string $m): void
{
    global $n;
    $n++;
    if (!$c) {
        fwrite(STDERR, "FALLÓ: $m\n");
        exit(1);
    }
}
function falla(callable $f, string $m): void
{
    try {
        $f();
    } catch (Error) {
        ok(true, $m);
        return;
    }
    ok(false, $m);
}
$j = Juego::cargar(dirname(__DIR__));
$armar = function (array $eqs, array $cfg = []) use ($j): array {
    $e = $j->nueva('ABCD', $cfg);
    foreach ($eqs as $q) {
        $j->unir($e, $q, ["Ana de $q", '  Luis   Paz '], "clave$q");
    }
    return $e;
};
/** Contesta bien o mal según $bien, a los $seg segundos. */
$contestar = function (array &$e, string $eq, bool $bien, int $seg) use ($j): void {
    $p = $j->pregunta($e['jugada'][$eq]['pregunta']);
    $j->responder($e, $eq, $bien ? $p['ok'] : ($p['ok'] + 1) % count($p['op']), $e['inicia'] + $seg * 1000 - 500);
};

// Ingreso
$e = $armar(['Ca', 'Or']);
ok($e['equipos']['Ca']['integrantes'] === ['Ana de Ca', 'Luis Paz'], 'limpia los nombres');
falla(fn () => $j->unir($e, 'Ca', ['X'], 'z'), 'equipo ocupado');
falla(fn () => $j->unir($e, 'Ve', ['  '], 'z'), 'exige nombres');
falla(fn () => $j->unir($e, 'Zz', ['X'], 'z'), 'equipo inexistente');
$e['equipos']['Ca']['liberado'] = true;
$j->unir($e, 'Ca', [], 'nueva');
ok(!isset($e['claves']['claveCa']) && $e['claves']['nueva'] === 'Ca' && count($e['equipos']['Ca']['integrantes']) === 2, 'cambio de teléfono');

// Explorar: 1 + 2 = casillero 3 (Mercurio, 20)
$e = $armar(['Ca', 'Or']);
$j->abrirRonda($e, 1000);
$j->tirar($e, 'Ca', 1000, [1, 2]);
ok($e['fase'] === 'tirar', 'espera al otro equipo');
$j->tirar($e, 'Or', 1500, [1, 2]);
ok($e['fase'] === 'responder' && $e['inicia'] === 7500 && $e['termina'] === 52500, '45 segundos después del viaje');
ok($j->pregunta($e['jugada']['Ca']['pregunta'])['tema'] === 'Mercurio', 'pregunta del planeta');
ok($e['jugada']['Ca']['pregunta'] !== $e['jugada']['Or']['pregunta'], 'preguntas distintas');
falla(fn () => $j->responder($e, 'Ca', 0, 7000), 'no se puede antes de tiempo');
$v = json_encode($j->vista($e, 'proyector'), JSON_UNESCAPED_UNICODE);
ok(!str_contains($v, 'Ana') && !str_contains($v, 'opciones') && !str_contains($v, 'clave'), 'el proyector no muestra nombres, preguntas ni claves');
$v = json_encode($j->vista($e, 'Ca'), JSON_UNESCAPED_UNICODE);
ok(str_contains($v, 'Ana de Ca') && !str_contains($v, 'Ana de Or') && !str_contains($v, 'correcta') && !str_contains($v, 'explica'), 'cada equipo ve lo suyo, sin la solución');
$contestar($e, 'Ca', true, 10);
$contestar($e, 'Or', true, 20);
ok($e['fase'] === 'resultados', 'cierra cuando respondieron todos');
ok($e['equipos']['Ca']['energia'] === 213 && $e['equipos']['Or']['energia'] === 212, 'premio por acierto y rapidez');
ok($j->oferta($e, 'Ca')['tipo'] === 'explorar' && $j->oferta($e, 'Or')['tipo'] === 'esperar', 'prioridad del más rápido');
falla(function () use ($j, $e) { $j->decidir($e, 'Or', true); }, 'el otro espera');
$j->decidir($e, 'Ca', true);
ok($e['equipos']['Ca']['energia'] === 193 && $e['equipos']['Ca']['invertida'] === 20, 'explorar cuesta 20');
ok(Juego::resumen($e['equipos']['Ca'])['total'] === 213, 'explorar no baja el total');
ok($j->oferta($e, 'Or')['tipo'] === 'ocupado', 'el lugar quedó ocupado');

// Pago en lugar ajeno: completo y mitad
foreach ([[false, 192, 8], [true, 207, 4]] as [$bien, $espera, $cobra]) {
    $f = $armar(['Ca', 'Or']);
    $f['lugares'][3] = ['equipo' => 'Ca', 'etapa' => 0];
    $j->abrirRonda($f, 0);
    $j->tirar($f, 'Or', 0, [1, 2]);
    $j->tirar($f, 'Ca', 0, [2, 2]);
    $contestar($f, 'Or', $bien, 30);
    $contestar($f, 'Ca', false, 30);
    ok($f['equipos']['Or']['energia'] === $espera && $f['equipos']['Ca']['energia'] === 200 + $cobra, 'pago ' . ($bien ? 'a la mitad' : 'completo'));
}
// Construir, vuelta al Sol, recarga y tiempo vencido
$f = $armar(['Ca', 'Or'], ['vueltas' => 2]);
$f['lugares'][3] = ['equipo' => 'Ca', 'etapa' => 2];
$f['equipos']['Ca']['pasos'] = 30;
$f['equipos']['Or']['energia'] = 5;
$j->abrirRonda($f, 0);
$j->tirar($f, 'Ca', 0, [2, 3]);
$j->tirar($f, 'Or', 0, [1, 2]);
$contestar($f, 'Ca', true, 44);
ok(!$j->avanzar($f, $f['termina']) && $j->avanzar($f, $f['termina'] + 2000), 'cierra al vencer el tiempo');
ok($f['equipos']['Ca']['energia'] === 200 + 40 + 10 + 5, 'vuelta + acierto + cobro de lo que había');
ok($f['equipos']['Or']['energia'] === 25, 'recarga solar');
ok($f['equipos']['Or']['registro'][0]['elegida'] === null && !$f['equipos']['Or']['registro'][0]['ok'], 'sin responder');
$j->decidir($f, 'Ca', true);
ok($f['lugares'][3]['etapa'] === 3 && $f['equipos']['Ca']['invertida'] === 40, 'construye la base');
// Pausa
$j->abrirRonda($f, 100000);
$j->pausar($f, 101000);
ok($j->vence($f) === null, 'en pausa no vence');
$j->pausar($f, 151000);
ok($f['termina'] === 170000, 'la pausa corre el plazo');
// Tiran solos los que no tiraron
ok($j->avanzar($f, 170000) && $f['fase'] === 'responder' && count($f['jugada']) === 2, 'tira solo');

// Partidas completas con 8 equipos: termina, sin repetir y la energía cierra.
$todos = array_keys($j->tablero['equipos']);
$rondas = [];
$rep = $primero = 0;
$dec = 0;
for ($g = 0; $g < 200; $g++) {
    $e = $armar($todos);
    $sabe = [];
    foreach ($todos as $i => $q) {
        $sabe[$q] = 40 + $i * 7; // de 40 % a 89 %
    }
    while (!$e['ultima']) {
        $j->abrirRonda($e, 0);
        foreach ($todos as $q) {
            $j->tirar($e, $q, 0);
        }
        foreach ($todos as $q) {
            $contestar($e, $q, random_int(1, 100) <= $sabe[$q], random_int(8, 44));
        }
        foreach ($j->ranking($e) as $q) {
            $o = $j->oferta($e, $q);
            if (isset($o['costo']) && $e['equipos'][$q]['energia'] - $o['costo'] > 30) {
                $j->decidir($e, $q, true);
                $dec++;
            }
        }
        foreach ($e['equipos'] as $q => $x) {
            ok($x['energia'] >= 0, 'energía negativa');
            $inv = 0;
            foreach ($e['lugares'] as $c => $l) {
                if ($l['equipo'] === $q) {
                    $inv += $j->tablero['casilleros'][$c]['precio'] + array_sum(array_slice($j->tablero['reglas']['costoEtapa'], 0, $l['etapa'] + 1));
                }
            }
            ok($inv === $x['invertida'], 'la invertida coincide con los lugares');
        }
    }
    falla(function () use ($j, $e) { $j->abrirRonda($e, 0); }, 'no sigue después de la última vuelta');
    $j->terminar($e);
    $rondas[] = $e['ronda'];
    $rep += count($e['usadas']) - count(array_unique($e['usadas']));
    foreach ($e['equipos'] as $x) {
        $ids = array_column($x['registro'], 'pregunta');
        ok(count($ids) === count(array_unique($ids)), 'un equipo no repite preguntas');
    }
    $pos = array_search('Ap', $j->ranking($e), true);
    $primero += $pos < 3 ? 1 : 0;
}
ok(count($j->vista($e, 'docente')['falladas']) === 6, 'repaso');

// PDF de preguntas: están todas y la correcta sigue siendo la misma al mezclar las opciones.
require __DIR__ . '/../src/Exploradores/Cuestionario.php';
$pdf = \Exploradores\Cuestionario::crear($j);
$pdf->SetCompression(false);
$pdf = $pdf->Output('S');
ok(str_starts_with($pdf, '%PDF') && str_contains($pdf, '(' . count($j->preguntas()) . '.)'), 'el PDF tiene todas las preguntas');
foreach ($j->preguntas() as $p) {
    $op = \Exploradores\Cuestionario::opciones($p);
    ok(count($op) === count($p['op']) && $op[$p['ok']] === $p['op'][$p['ok']], 'opciones del PDF');
}
sort($rondas);
printf("%d comprobaciones bien. Rondas: %d a %d (mediana %d). Repetidas por partida: %.1f. El que más sabe queda en el podio: %d%%. Tamaño: %d KB\n",
    $n, $rondas[0], end($rondas), $rondas[100], $rep / 200, $primero / 2, strlen(json_encode($e)) / 1024);

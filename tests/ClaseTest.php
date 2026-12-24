<?php
declare(strict_types=1);

// Pruebas de grupos y calificaciones: php tests/ClaseTest.php
// Con EXP_DSN, EXP_USER y EXP_PASS se prueba contra una base MariaDB vacía; si no, en memoria.
use Exploradores\Almacen;
use Exploradores\Clase;
use Exploradores\Error;
use Exploradores\Juego;

foreach (['Juego', 'Almacen', 'Clase', 'PlanillaNotas', 'Rubrica'] as $f) {
    require __DIR__ . "/../src/Exploradores/$f.php";
}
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
$juego = Juego::cargar(dirname(__DIR__));
$equipos = array_keys($juego->tablero['equipos']);
$lista = static fn (string ...$nombres): array => array_map(static fn ($x) => ['id' => '', 'nombre' => $x], $nombres);

// Grupos
falla(fn () => Clase::nueva('  '), 'exige nombre');
$c = Clase::nueva('  1º   3 ');
ok($c['nombre'] === '1º 3', 'limpia el nombre');
Clase::armar($c, ['Ca' => ['tema' => 'Mercurio', 'estudiantes' => $lista('Ana Uno', '', ' Beto  Dos ')], 'Or' => ['tema' => 'Tierra', 'estudiantes' => $lista('Caro Tres')],
    'Ve' => ['tema' => 'Júpiter', 'estudiantes' => $lista('', ' ')], 'Zz' => ['estudiantes' => $lista('Nadie')]], 0, $equipos);
ok(array_keys($c['grupos']) === ['Ca', 'Or'], 'solo grupos con estudiantes y equipos que existen');
[$ana, $beto] = array_keys($c['grupos']['Ca']['estudiantes']);
ok($c['grupos']['Ca']['estudiantes'][$beto]['nombre'] === 'Beto Dos', 'limpia los nombres');
falla(fn () => Clase::armar($c, [], 0, $equipos), 'una página vieja no borra grupos');
falla(fn () => Clase::armar($c, ['Ca' => ['estudiantes' => $lista(...array_fill(0, 9, 'X'))]], 1, $equipos), 'hasta 8 estudiantes');

// Notas: el ejemplo que se le mostró al docente, 9 en lo grupal y 2 en lo individual (oral y prueba) da 5,5
Clase::recibirPrueba($c, 1, $ana, 2.0);
Clase::recibirPrueba($c, 1, $beto, 9.0);
$poner = function (string $est, int $nota) use (&$c): void {
    foreach (['dominio', 'claridad', 'participacion', 'respuestas'] as $k) {
        Clase::calificar($c, 'Ca', $est, $k, $nota);
    }
};
$poner($ana, 2);
$poner($beto, 9);
foreach (['contenido', 'diseno', 'orden'] as $k) {
    Clase::calificar($c, 'Ca', '', $k, 9);
}
Clase::corregir($c, 'Ca', 9);
$v = Clase::vista($c)['grupos']->Ca;
ok($v['estudiantes'][0]['final'] === null && $v['estudiantes'][0]['falta'] === ['grupo'], 'sin nota final si falta un criterio');
Clase::calificar($c, 'Ca', '', 'tiempo', 9);
$v = Clase::vista($c)['grupos']->Ca;
ok($v['estudiantes'][0]['final'] === 5.5 && $v['estudiantes'][1]['final'] === 9.0, 'nota final con los pesos');
foreach ([0, 11, 7.5, '8'] as $mala) {
    falla(function () use (&$c, $ana, $mala) { Clase::calificar($c, 'Ca', $ana, 'dominio', $mala); }, 'nota fuera de escala');
}
falla(function () use (&$c) { Clase::calificar($c, 'Ca', '', 'dominio', 5); }, 'un criterio individual no es del grupo');
falla(function () use (&$c, $ana) { Clase::calificar($c, 'Or', $ana, 'dominio', 5); }, 'estudiante de otro grupo');
falla(function () use (&$c) { Clase::corregir($c, 'Ca', 10.5); }, 'corrección fuera de escala');

// Editar los grupos conserva las notas
Clase::armar($c, ['Ca' => ['tema' => 'Marte', 'estudiantes' => [['id' => $beto, 'nombre' => 'Beto D.'], ['id' => $ana, 'nombre' => 'Ana Uno'], ['id' => $ana, 'nombre' => 'Repetida']]]], 1, $equipos);
$g = $c['grupos']['Ca'];
ok($g['estudiantes'][$beto]['notas']['dominio'] === 9 && $g['notas']['orden'] === 9 && count($g['estudiantes']) === 3 && !isset($c['grupos']['Or']), 'conserva las notas al editar');
ok(end($g['estudiantes'])['notas'] === [], 'un estudiante nuevo empieza sin notas');

// Pesos
falla(function () use (&$c) { Clase::pesos($c, ['individual' => 60, 'canva' => 20, 'grupo' => 15, 'juego' => 15]); }, 'suman 100');
falla(function () use (&$c) { Clase::pesos($c, ['individual' => 120, 'canva' => -20, 'grupo' => 0, 'juego' => 0]); }, 'sin negativos');
// Las clases que pasaron por la nota directa (v1.12) recuperan el peso individual y la ignoran
$vieja = $c;
$vieja['pesos'] = ['directa' => 40, 'individual' => 10, 'canva' => 20, 'grupo' => 15, 'juego' => 15, 'prueba' => 0];
$vieja['grupos']['Ca']['estudiantes'][$beto]['notas']['directa'] = 1;
$v = Clase::vista($vieja);
ok($v['pesos'] == Clase::PESOS && $v['grupos']->Ca['estudiantes'][0]['final'] === 9.0 && !isset($v['grupos']->Ca['estudiantes'][0]['notas']->directa), 'sin nota directa');
ok(Clase::pesosDe(['pesos' => ['individual' => 50, 'canva' => 20, 'grupo' => 15, 'juego' => 15]]) === Clase::PESOS, 'una clase de la primera versión');
$x = $c;
Clase::pesos($x, ['individual' => 50, 'canva' => 20, 'grupo' => 15, 'juego' => 15, 'prueba' => 0]);
ok(Clase::pesosDe($x)['prueba'] === 0, 'si el docente elige que la prueba no cuente, se respeta');
ok(Clase::pesosDe(['pesos' => ['individual' => 60, 'canva' => 10, 'grupo' => 15, 'juego' => 15]]) === ['individual' => 60, 'canva' => 10, 'grupo' => 15, 'juego' => 15, 'prueba' => 0], 'una clase vieja con otros pesos no cambia');

// Respuesta a preguntas puede quedar en blanco
$x = $c;
Clase::calificar($x, 'Ca', $beto, 'claridad', 6);
Clase::calificar($x, 'Ca', $beto, 'respuestas', null);
$s = Clase::vista($x)['grupos']->Ca['estudiantes'][0];
ok($s['individual'] === 8.0 && $s['final'] === 8.6, 'promedia los otros tres');
Clase::calificar($x, 'Ca', $beto, 'dominio', null);
ok(Clase::vista($x)['grupos']->Ca['estudiantes'][0]['falta'] === ['individual'], 'los demás criterios son obligatorios');

// No asistió: la prueba escrita vale por la nota individual y por la prueba
Clase::recibirPrueba($x, 1, $beto, null);
Clase::asistencia($x, 'Ca', $beto, true, false);
$s = Clase::vista($x)['grupos']->Ca['estudiantes'];
ok($s[0]['final'] === null && $s[0]['falta'] === ['prueba'] && $s[1]['final'] === 5.5, 'queda pendiente y no cambia la nota de los demás');
Clase::asistencia($x, 'Ca', $beto, true, true);
$s = Clase::vista($x)['grupos']->Ca['estudiantes'][0];
ok($s['sinPrueba'] && $s['individual'] === 1.0 && $s['final'] === 5.0, 'sin prueba vale 1');
Clase::recibirPrueba($x, 7, $beto, 7.0);
$s = Clase::vista($x)['grupos']->Ca['estudiantes'][0];
ok(!$s['sinPrueba'] && $s['individual'] === 7.0 && $s['final'] === 8.0, 'si después hace la prueba, vale la prueba');
Clase::armar($x, ['Ca' => ['estudiantes' => [['id' => $beto, 'nombre' => 'Beto D.']]]], 2, $equipos);
ok(Clase::vista($x)['grupos']->Ca['estudiantes'][0]['ausente'], 'editar los grupos conserva la ausencia');
ok(str_contains(\Exploradores\PlanillaNotas::csv($juego, $x), 'No asistió'), 'la planilla lo dice');
Clase::asistencia($x, 'Ca', $beto, false, false);
ok(Clase::vista($x)['grupos']->Ca['estudiantes'][0]['notas']->claridad === 6, 'desmarcar recupera los criterios');
falla(function () use (&$x) { Clase::asistencia($x, 'Ca', 'nadie', true, false); }, 'estudiante inexistente');
Clase::pesos($c, ['individual' => 60, 'canva' => 20, 'grupo' => 20, 'juego' => 0]);
Clase::corregir($c, 'Ca', null);
ok(Clase::vista($c)['grupos']->Ca['estudiantes'][1]['final'] === 4.8, 'un bloque con peso 0 no hace falta');

// Energía a nota
Clase::armar($c, ['Ca' => ['estudiantes' => [['id' => $ana, 'nombre' => 'Ana Uno']]], 'Or' => ['tema' => '=1+1', 'estudiantes' => $lista('=Caro')]], 2, $equipos);
Clase::recibirJuego($c, 'ABCD', ['Ca' => 430, 'Or' => 520, 'Ve' => 100], '2026-12-24');
ok(Clase::notaEnergia($c['grupos']['Ca']['juego']) === 8.3 && Clase::notaEnergia($c['grupos']['Or']['juego']) === 10.0, 'en proporción al que más juntó');
ok(Clase::notaEnergia(['energia' => 10, 'maximo' => 500]) === 1.0 && Clase::notaEnergia(['energia' => 0, 'maximo' => 0]) === 1.0, 'mínimo 1');
Clase::corregir($c, 'Ca', 7.25);
$v = Clase::vista($c)['grupos']->Ca;
ok($v['partes']['juego'] === 7.3 && $v['energiaNota'] === 8.3, 'la corrección a mano manda');

// Planillas
$csv = \Exploradores\PlanillaNotas::csv($juego, $c);
ok(str_contains($csv, "'=Caro") && str_contains($csv, "'=1+1") && str_contains($csv, '7,3'), 'CSV sin fórmulas y con coma decimal');
ok(str_starts_with((new \Exploradores\PlanillaNotas($juego, $c, '24/12/2026'))->crear()->Output('S'), '%PDF'), 'PDF de notas');

// Rúbrica: cinco niveles que cubren del 1 al 10 y un texto distinto en cada criterio
$r = \Exploradores\Rubrica::leer(dirname(__DIR__));
ok(array_merge(...array_column($r['niveles'], 'notas')) === range(1, 10), 'los niveles cubren todas las notas');
$claves = array_merge(...array_map('array_keys', array_column(Clase::CRITERIOS, 'criterios')));
ok(array_keys($r['criterios']) === [...$claves, 'juego'], 'la rúbrica tiene todos los criterios');
foreach ($r['criterios'] as $k => $textos) {
    ok(count(array_unique($textos)) === 5, "cinco niveles en $k");
}
$pdf = (new \Exploradores\Rubrica($r))->crear(Clase::PESOS);
ok($pdf->PageNo() === 2, 'la rúbrica entra en dos hojas');

// Partida con los grupos de una clase
$e = $juego->nueva('ABCD', [], ['id' => 1, 'nombre' => '1º 3', 'grupos' => Clase::previstos($c)]);
falla(function () use ($juego, &$e) { $juego->unir($e, 'Ve', ['Intruso'], 'k'); }, 'un equipo fuera de la clase no entra');
$tele = json_encode($juego->vista($e, 'proyector'), JSON_UNESCAPED_UNICODE);
ok(!str_contains($tele, 'Ana') && !str_contains($tele, '1º 3') && str_contains($tele, 'previstos'), 'los teléfonos y el proyector no ven nombres previstos');
ok(str_contains(json_encode($juego->vista($e, 'docente')), 'Ana Uno'), 'el docente sí');
$juego->unir($e, 'Ca', ['Otro nombre'], 'k');
ok($e['equipos']['Ca']['integrantes'] === ['Ana Uno'], 'los nombres salen de la clase');
ok(!isset($juego->vista($juego->nueva('ABCD', []), 'docente')['previstos']), 'sin clase, como siempre');

// Base de datos
$dsn = getenv('EXP_DSN') ?: 'sqlite::memory:';
$a = new Almacen(['db_dsn' => $dsn, 'db_user' => getenv('EXP_USER') ?: null, 'db_pass' => getenv('EXP_PASS') ?: null], $juego);
$a->preparar();
$a->preparar();
$id = $a->crearClase($c);
ok($a->leerClase($id) == $c && $a->leerClase($id + 99) === null, 'guarda y lee');
$codigo = $a->crear([], ['id' => $id, 'nombre' => 'x', 'grupos' => Clase::previstos($c)]);
try {
    $a->cambiar($codigo, function (array &$e) use ($a, $id): void {
        $a->guardarClase($id, function (array &$c): void { $c['nombre'] = 'no'; });
        throw new Error('corte');
    });
} catch (Error) {
}
ok($a->leerClase($id)['nombre'] === '1º 3', 'si falla la partida, la clase no cambia');
$a->cambiar($codigo, fn (array &$e) => $a->guardarClase($id, fn (array &$c) => Clase::recibirJuego($c, 'WXYZ', ['Or' => 300], '2026-12-25')));
$a->borrar($codigo);
ok($a->leerClase($id)['grupos']['Or']['juego']['partida'] === 'WXYZ', 'la nota queda aunque se borre la partida');
ok($a->guardarClase($id + 99, fn () => null) === null, 'una clase borrada no traba la partida');
falla(fn () => $a->cambiarClase($id + 99, fn () => null), 'clase inexistente');
ok($a->listarClases()[0]['estudiantes'] === 2, 'lista');
$a->borrarClase($id);
ok($a->leerClase($id) === null, 'borra');
echo "$n comprobaciones bien.\n";

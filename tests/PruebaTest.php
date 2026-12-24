<?php
declare(strict_types=1);

// Pruebas de la prueba individual: php tests/PruebaTest.php
// Con EXP_DSN, EXP_USER y EXP_PASS se prueba contra una base MariaDB vacía; si no, en memoria.
use Exploradores\Almacen;
use Exploradores\Clase;
use Exploradores\Error;
use Exploradores\HojaPrueba;
use Exploradores\Juego;
use Exploradores\Prueba;

foreach (['Juego', 'Almacen', 'Clase', 'HojaPrueba'] as $f) {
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
$grupos = [];
foreach ($equipos as $i => $eq) {
    $grupos[$eq] = ['tema' => '', 'estudiantes' => array_map(fn ($k) => ['id' => '', 'nombre' => "Estudiante $i $k"], range(1, 4))];
}
$c = Clase::nueva('1º 3');
$pdf = new HojaPrueba();
$entra = [$pdf, 'entra'];
$cfg = ['fecha' => '2026-12-24'];
falla(fn () => Prueba::nueva($juego, 1, $c, $cfg, $entra), 'una clase sin estudiantes');
Clase::armar($c, $grupos, 0, $equipos);
foreach ([['n' => 11], ['n' => 25], ['mal' => 2], ['exigencia' => 10], ['fecha' => 'ayer']] as $malo) {
    falla(fn () => Prueba::nueva($juego, 1, $c, $malo + $cfg, $entra), 'datos no válidos: ' . json_encode($malo));
}

// Cualquier cantidad entre 12 y 24: igual para todos, en dos carillas, con los mismos temas y niveles
foreach ([12, 16, 17, 24] as $cuantas) {
    $p = Prueba::nueva($juego, 1, $c, ['n' => $cuantas] + $cfg, $entra);
    ok(count($p['hojas']) === 32, 'una hoja por estudiante');
    $reparto = [];
    foreach ($p['hojas'] as $num => $h) {
        $ids = array_column($h['items'], 0);
        ok(count(array_unique($ids)) === $cuantas, 'sin preguntas repetidas');
        $t = array_map(fn ($id) => $juego->pregunta($id)['tema'] . $juego->pregunta($id)['nivel'], $ids);
        sort($t);
        $reparto[implode(',', $t)] = 1;
        ok($pdf->entra(Prueba::preguntas($p, $num)), 'entra en la hoja');
        foreach (str_split(Prueba::clave($p, $num)) as $i => $l) {
            $q = $juego->pregunta($ids[$i]);
            ok(Prueba::preguntas($p, $num)[$i]['op'][strpos('ABCD', $l)] === $q['op'][$q['ok']], 'la clave señala la correcta');
        }
    }
    ok(count($reparto) === 1, 'todas las hojas tienen los mismos temas y niveles');
}
ok(count(array_unique(array_map(fn ($k) => Prueba::clave($p, $k), array_keys($p['hojas'])))) > 30, 'las claves son distintas');
$salida = (new HojaPrueba())->crear(5, $p, '1º 3', array_keys($p['hojas']));
ok($salida->PageNo() === 64 && str_starts_with($salida->Output('S'), '%PDF'), 'dos carillas por estudiante');

// Tira de casillas: el lector (escaner.js) tiene que calcular el mismo control
$tira = Prueba::tira(5, 7);
ok(strlen($tira) === Prueba::CUADRO['casillas'] && bindec(substr($tira, 1, 14)) === 5 && bindec(substr($tira, 15, 8)) === 7 && bindec(substr($tira, 23, 10)) === Prueba::control((5 << 8) | 7), 'la tira lleva prueba, hoja y control');
falla(fn () => Prueba::tira(1, 256), 'hoja fuera de rango');

// Nota: 55 % es 5, todo bien es 10
ok(Prueba::nota(13.2, 24, 55) === 5.0 && Prueba::nota(24, 24, 55) === 10.0 && Prueba::nota(0, 24, 55) === 1.0 && Prueba::nota(-3, 24, 55) === 1.0, 'escala');
ok(Prueba::nota(12.5, 23, 55) === 4.9, 'por debajo de la exigencia nunca es 5');
$clave = Prueba::clave($p, 1);
$otra = fn (string $l): string => $l === 'A' ? 'B' : 'A';
$marcas = $otra($clave[0]) . '*-' . substr($clave, 3);
Prueba::corregir($p, 1, $marcas, '2026-12-24');
$r = Prueba::resultado($p, 1);
ok($r['bien'] === 21 && $r['mal'] === 2 && $r['blanco'] === 1 && $r['puntos'] === 20.5, 'cuenta bien, mal y en blanco');
falla(function () use (&$p) { Prueba::corregir($p, 1, 'ABC', '2026-12-24'); }, 'largo equivocado');
falla(function () use (&$p, $clave) { Prueba::corregir($p, 99, $clave, '2026-12-24'); }, 'hoja que no existe');

// Base de datos: la nota pasa a la clase y se saca al borrar la prueba
$dsn = getenv('EXP_DSN') ?: 'sqlite::memory:';
$a = new Almacen(['db_dsn' => $dsn, 'db_user' => getenv('EXP_USER') ?: null, 'db_pass' => getenv('EXP_PASS') ?: null], $juego);
$a->preparar();
$a->preparar();
$clase = $a->crearClase($c);
$id = $a->crearPrueba(['clase' => $clase, 'hojas' => $p['hojas']] + $p);
ok($a->leerPrueba($id) == ['clase' => $clase] + $p, 'guarda y lee');
$est = $p['hojas'][2]['estudiante'];
$eq = $p['hojas'][2]['equipo'];
$q = $a->cambiarPrueba($id, function (array &$p, array &$c) use ($id): void {
    Prueba::corregir($p, 2, Prueba::clave($p, 2), '2026-12-24');
    Clase::recibirPrueba($c, $id, $p['hojas'][2]['estudiante'], Prueba::resultado($p, 2)['nota']);
});
$ver = fn (): array => array_column(((array)Clase::vista($a->leerClase($clase))['grupos'])[$eq]['estudiantes'], null, 'id')[$est];
ok(Prueba::resultado($q, 2)['nota'] === 10.0 && $ver()['prueba'] === 10.0, 'la nota llega a la clase');
ok(!in_array('prueba', $ver()['falta'], true), 'con peso 0 no hace falta para la nota final');
$c2 = $a->leerClase($clase);
$g2 = $grupos;
$g2[$eq]['estudiantes'] = [['id' => $est, 'nombre' => 'Otro nombre'], ['id' => '', 'nombre' => 'Nuevo']];
Clase::armar($c2, $g2, 1, $equipos);
ok($c2['grupos'][$eq]['estudiantes'][$est]['pruebas'][$id] == 10, 'editar los grupos conserva la nota');
ok(Clase::recibirPrueba($c2, $id, 'nadie', 5.0) === false, 'un estudiante que ya no está');
Clase::pesos($c2, ['directa' => 30, 'individual' => 10, 'canva' => 20, 'grupo' => 15, 'juego' => 15, 'prueba' => 10]);
ok($c2['pesos']['prueba'] === 10, 'se le puede dar peso');
unset($c2['pesos']['prueba']);
ok(Clase::vista($c2)['pesos']['prueba'] === 0, 'una clase vieja no tiene peso para la prueba');
$antes = count($p['hojas']);
ok(Prueba::completar($juego, $p, $c, $entra) === 0, 'no repite hojas');
$c['grupos'][$eq]['estudiantes']['enuevo'] = ['nombre' => 'Llegó tarde', 'notas' => []];
ok(Prueba::completar($juego, $p, $c, $entra) === 1 && $p['hojas'][$antes + 1]['nombre'] === 'Llegó tarde' && $p['hojas'][1]['marcas'] === $marcas, 'agrega solo las que faltan');
$a->borrarPrueba($id);
ok($a->leerPrueba($id) === null && $ver()['prueba'] === null, 'al borrarla se va la nota');
falla(fn () => $a->cambiarPrueba($id, fn () => null), 'prueba inexistente');
$id = $a->crearPrueba(['clase' => $clase, 'hojas' => $p['hojas']] + $p);
$a->borrarClase($clase);
ok($a->pruebasDe($clase) === [] && $a->leerPrueba($id) === null, 'borrar la clase borra sus pruebas');
echo "$n comprobaciones bien.\n";
